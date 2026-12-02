<?php
/**
 * Shared fraud reports (beta).
 *
 * Design: Fraud-Report tech design v2.2 (b073bf78), section 1.
 *
 *   - Nothing is sent unless the merchant turns on cg_fraud_share_optin
 *     (default off). Then a merchant may report an order's phone from the
 *     order screen, and every new order's phone is checked once against
 *     reports from other stores (/sites/fraud-check). HQ decides whether this
 *     site may look up; the plugin does not check the plan for that.
 *   - The check runs after the order exists (checkout_order_processed and the
 *     Store API equivalent), never in checkout_process: an order is never
 *     blocked. Timeout 1.5 s, fail-open. Only the HTTP code is logged.
 *   - A flagged order gets an order note and a warning in the meta box. With
 *     cg_fraud_autohold (Pro only, default off) it is also put on hold. The
 *     hold is set through the gateway status filters (COD and
 *     payment_complete); a third-party gateway that calls update_status()
 *     directly is caught once by the woocommerce_order_status_changed
 *     fallback. A manager who releases the order is not overruled.
 *   - No HMAC key lives in the plugin. The raw phone never goes to a log,
 *     an order note or a transient name.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('CG_FRAUD_CHECK_TIMEOUT')) {
    define('CG_FRAUD_CHECK_TIMEOUT', 1.5);
}
if (!defined('CG_FRAUD_CACHE_TTL')) {
    define('CG_FRAUD_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
}

/**
 * The merchant opted in to sharing (reports and lookups).
 *
 * @return bool
 */
function cg_fraud_share_enabled()
{
    return (string) get_option('cg_fraud_share_optin', '0') === '1';
}

/**
 * Auto-hold is on and may act right now: opt-in, the setting and a Pro plan.
 * The plan is read again each time because it may change between the lookup
 * and the payment (Z-N3).
 *
 * @return bool
 */
function cg_fraud_autohold_active()
{
    return cg_fraud_share_enabled()
        && (string) get_option('cg_fraud_autohold', '0') === '1'
        && function_exists('cg_is_pro_plan') && cg_is_pro_plan();
}

/**
 * The phone used for reports and lookups (billing, else shipping), normalized.
 *
 * @param WC_Order $order
 * @return string '' when there is none.
 */
function cg_fraud_order_phone($order)
{
    if (!($order instanceof WC_Order)) {
        return '';
    }
    $phone = $order->get_billing_phone();
    if (empty($phone) && method_exists($order, 'get_shipping_phone')) {
        $phone = $order->get_shipping_phone();
    }
    return cg_normalize_phone_number((string) $phone);
}

/**
 * Transient name for a cached lookup. Never contains the number itself.
 */
function cg_fraud_cache_key($phone)
{
    return 'cg_fc_' . wp_hash($phone);
}

/**
 * Writes only the HTTP code (or the transport error code) to the debug log.
 * The phone and the request body never go there (Z-N2).
 */
function cg_fraud_debug_log($endpoint, $code)
{
    if (defined('WP_DEBUG') && WP_DEBUG) {
        error_log(sprintf('[CheckoutGuard] fraud %s -> %s', $endpoint, $code));
    }
}

/**
 * Caps the HTTP timeout of the fraud-check request at CG_FRAUD_CHECK_TIMEOUT.
 * Added only around that one call.
 */
function cg_fraud_check_http_args($args, $url)
{
    if (strpos((string) $url, '/api/v1/sites/fraud-check') !== false) {
        $args['timeout'] = CG_FRAUD_CHECK_TIMEOUT;
    }
    return $args;
}

/**
 * HTTP code of a cg_call_hq_api() result, for logging.
 */
function cg_fraud_result_code($result)
{
    if (is_wp_error($result)) {
        $data = $result->get_error_data();
        if (is_array($data) && !empty($data['status'])) {
            return (string) (int) $data['status'];
        }
        return sanitize_key($result->get_error_code());
    }
    return '200';
}

/**
 * Asks HQ whether the phone was reported by enough other stores.
 * Kept apart from the courier checks: no usage counting, not part of
 * cg_perform_all_api_calls() (F9).
 *
 * @param string $phone Normalized phone.
 * @return bool|null True/false, or null when the answer is unknown (no
 *                   opt-in, no phone, timeout, 4xx/5xx). Null is not cached.
 */
function cg_fraud_check_phone($phone)
{
    if (!cg_fraud_share_enabled() || $phone === '') {
        return null;
    }
    $key = cg_fraud_cache_key($phone);
    $cached = get_transient($key);
    if ($cached === 'y' || $cached === 'n') {
        return $cached === 'y';
    }

    add_filter('http_request_args', 'cg_fraud_check_http_args', PHP_INT_MAX, 2);
    try {
        $result = cg_call_hq_api('/sites/fraud-check', ['phone' => $phone], 'POST');
    } finally {
        remove_filter('http_request_args', 'cg_fraud_check_http_args', PHP_INT_MAX);
    }

    if (is_wp_error($result) || !is_array($result) || !array_key_exists('flagged', $result) || !is_bool($result['flagged'])) {
        cg_fraud_debug_log('check', is_wp_error($result) ? cg_fraud_result_code($result) : 'bad-body');
        return null;
    }
    set_transient($key, $result['flagged'] ? 'y' : 'n', CG_FRAUD_CACHE_TTL);
    return $result['flagged'];
}

/**
 * Order note text. No number and no report count in it.
 */
function cg_fraud_note_text($held)
{
    if ($held) {
        return __('CheckoutGuard (beta): this phone was reported as fraud by multiple stores in the last 90 days; order placed on hold for manual review.', 'checkoutguard');
    }
    return __('CheckoutGuard (beta): this phone was reported as fraud by multiple stores in the last 90 days. Please review before shipping.', 'checkoutguard');
}

/**
 * Adds the order note once per order. The meta is stored by the caller's save.
 */
function cg_fraud_add_note($order, $held)
{
    if (!($order instanceof WC_Order) || $order->get_meta('_cg_fraud_noted', true) === '1') {
        return;
    }
    $order->add_order_note(cg_fraud_note_text($held));
    $order->update_meta_data('_cg_fraud_noted', '1');
}

/**
 * True when the order was flagged and the hold was not applied yet.
 */
function cg_fraud_hold_pending($order)
{
    return $order instanceof WC_Order
        && $order->get_meta('_cg_fraud_flagged', true) === '1'
        && $order->get_meta('_cg_fraud_hold_applied', true) !== '1';
}

/**
 * Lookup after the order is created, before process_payment().
 * Classic: woocommerce_checkout_order_processed($order_id, $posted, $order).
 * Blocks:  woocommerce_store_api_checkout_order_processed($order).
 */
function cg_fraud_lookup_order($order_or_id, $posted = null, $order = null)
{
    if (!($order instanceof WC_Order)) {
        $order = ($order_or_id instanceof WC_Order) ? $order_or_id : wc_get_order($order_or_id);
    }
    if (!($order instanceof WC_Order) || !cg_fraud_share_enabled()) {
        return;
    }
    if ($order->get_meta('_cg_fraud_flagged', true) === '1') {
        return;
    }
    $flagged = cg_fraud_check_phone(cg_fraud_order_phone($order));
    if ($flagged !== true) {
        return;
    }
    $order->update_meta_data('_cg_fraud_flagged', '1');
    if (!cg_fraud_autohold_active()) {
        // No hold will be set: the merchant gets the review note now. With
        // auto-hold the note is written when the hold is applied.
        cg_fraud_add_note($order, false);
    }
    // The gateway loads its own instance with wc_get_order(); without this
    // save the status filters would not see the flag (HPOS, Z-B1).
    $order->save();
}

/**
 * Applies the hold from a gateway status filter.
 *
 * @return string
 */
function cg_fraud_hold_status($status, $order)
{
    if (!cg_fraud_hold_pending($order) || !cg_fraud_autohold_active()) {
        return $status;
    }
    $order->update_meta_data('_cg_fraud_hold_applied', '1');
    cg_fraud_add_note($order, true);
    return 'on-hold';
}

/**
 * COD sets processing in process_payment(): on-hold instead.
 * Runs before the ratio hold (20); both answer on-hold for the same order.
 */
function cg_fraud_cod_status($status, $order = null)
{
    return cg_fraud_hold_status($status, $order);
}
add_filter('woocommerce_cod_process_payment_order_status', 'cg_fraud_cod_status', 15, 2);

/**
 * Online gateways and free orders: payment_complete(). WooCommerce also runs
 * this filter on every status change (maybe_set_date_paid), so it only acts
 * inside payment_complete(), using the same guard as the ratio hold.
 */
function cg_fraud_payment_complete_status($status, $order_id = 0, $order = null)
{
    if (!$order_id || !function_exists('cg_ratio_hold_paying') || !cg_ratio_hold_paying($order_id)) {
        return $status;
    }
    if (!($order instanceof WC_Order)) {
        $order = wc_get_order($order_id);
    }
    return cg_fraud_hold_status($status, $order);
}
add_filter('woocommerce_payment_complete_order_status', 'cg_fraud_payment_complete_status', 15, 3);

/**
 * Fallback for gateways that call update_status('processing') themselves
 * (bKash, Nagad, SSLCommerz IPN), where neither filter runs (Z-B1, option a).
 * One-shot: _cg_fraud_hold_applied is stored before the status changes (N-b),
 * so a manager who releases the order later is not overruled. checkout-draft
 * is a start state too, for the Store API (N-a).
 */
function cg_fraud_status_changed($order_id, $from, $to, $order = null)
{
    static $running = false;
    if ($running) {
        return;
    }
    if (!($order instanceof WC_Order)) {
        $order = wc_get_order($order_id);
    }
    if (!cg_fraud_hold_pending($order)) {
        return;
    }
    $from_start = in_array($from, ['pending', 'failed', 'checkout-draft'], true);
    if ($from_start && in_array($to, ['processing', 'completed'], true) && cg_fraud_autohold_active()) {
        $running = true;
        try {
            $order->update_meta_data('_cg_fraud_hold_applied', '1');
            cg_fraud_add_note($order, true);
            $order->save();
            $order->update_status('on-hold');
        } finally {
            $running = false;
        }
        return;
    }
    // The order left the start states without a hold (auto-hold was switched
    // off or the plan changed after the lookup, or the gateway set on-hold
    // itself): the merchant still gets the review note once.
    if ($from_start && $order->get_meta('_cg_fraud_noted', true) !== '1') {
        cg_fraud_add_note($order, false);
        $order->save_meta_data();
    }
}
add_action('woocommerce_order_status_changed', 'cg_fraud_status_changed', 15, 4);

add_action('woocommerce_checkout_order_processed', 'cg_fraud_lookup_order', 20, 3);
add_action('woocommerce_store_api_checkout_order_processed', 'cg_fraud_lookup_order', 20, 1);

/* ------------------------------------------------------------------------
 * Report (order screen)
 * --------------------------------------------------------------------- */

/**
 * The only reason codes a report may carry. Free text is never sent, so a
 * merchant cannot put a phone number or a name into the shared service.
 *
 * @return array<string,string> code => label
 */
function cg_fraud_reason_codes()
{
    return [
        'fake_order' => __('Fake order', 'checkoutguard'),
        'cod_refused' => __('COD refused on delivery', 'checkoutguard'),
        'unreachable' => __('Customer unreachable', 'checkoutguard'),
        'returned' => __('Parcel returned', 'checkoutguard'),
        'abusive' => __('Abusive customer', 'checkoutguard'),
        'other' => __('Other', 'checkoutguard'),
    ];
}

/**
 * True only for one of the six reason codes, matched strictly (no type
 * juggling, no case folding, no trimming, no mapping). Anything else is
 * refused before any request is made.
 */
function cg_fraud_valid_reason($reason)
{
    return in_array($reason, array_keys(cg_fraud_reason_codes()), true);
}

/**
 * Sends a report for the order's phone. Free and paid sites may report.
 *
 * @return true|WP_Error
 */
function cg_fraud_report_order($order, $reason = 'other')
{
    if (!cg_fraud_share_enabled()) {
        return new WP_Error('cg_fraud_optin', __('Turn on fraud report sharing in Fraud Blocker > Settings first.', 'checkoutguard'));
    }
    $phone = cg_fraud_order_phone($order);
    if ($phone === '') {
        return new WP_Error('cg_fraud_no_phone', __('This order has no phone number.', 'checkoutguard'));
    }
    if (!cg_fraud_valid_reason($reason)) {
        return new WP_Error('cg_fraud_bad_reason', __('Choose a reason from the list.', 'checkoutguard'));
    }
    $result = cg_call_hq_api('/sites/fraud-report', [
        'phone' => $phone,
        'reason' => $reason,
        'order_ref' => (string) $order->get_order_number(),
    ], 'POST');
    if (is_wp_error($result) || empty($result['ok'])) {
        $code = is_wp_error($result) ? cg_fraud_result_code($result) : 'bad-body';
        cg_fraud_debug_log('report', $code);
        if ($code === '429') {
            return new WP_Error('cg_fraud_limit', __('Report limit reached for today. Please try again tomorrow.', 'checkoutguard'));
        }
        if ($code === '403') {
            return new WP_Error('cg_fraud_not_eligible', __('This site cannot send fraud reports yet (the site must be verified and at least 14 days old).', 'checkoutguard'));
        }
        return new WP_Error('cg_fraud_failed', __('The report could not be sent. Please try again later.', 'checkoutguard'));
    }
    // A new report changes the answer for this phone.
    delete_transient(cg_fraud_cache_key($phone));
    $order->update_meta_data('_cg_fraud_reported_at', time());
    $order->save_meta_data();
    $order->add_order_note(__('CheckoutGuard (beta): reported as fraud by this store.', 'checkoutguard'), 0, true);
    return true;
}

function cg_fraud_report_ajax()
{
    check_ajax_referer('cg_fraud_report', 'nonce');
    if (!current_user_can('edit_shop_orders')) {
        wp_send_json_error(['message' => __('You do not have permission to do this.', 'checkoutguard')], 403);
    }
    $order = wc_get_order(absint($_POST['order_id'] ?? 0));
    if (!($order instanceof WC_Order)) {
        wp_send_json_error(['message' => __('Order not found.', 'checkoutguard')], 404);
    }
    if ((int) $order->get_meta('_cg_fraud_reported_at', true) > 0) {
        wp_send_json_error(['message' => __('This order was already reported by this store.', 'checkoutguard')]);
    }
    // Raw value, unslashed only: no sanitize_key() or lowercasing before the strict match.
    $reason = isset($_POST['reason']) ? wp_unslash($_POST['reason']) : null;
    if (!is_string($reason) || !cg_fraud_valid_reason($reason)) {
        wp_send_json_error(['message' => __('Choose a reason from the list.', 'checkoutguard')], 400);
    }
    $done = cg_fraud_report_order($order, $reason);
    if (is_wp_error($done)) {
        wp_send_json_error(['message' => $done->get_error_message()]);
    }
    wp_send_json_success(['message' => __('Reported. Thank you.', 'checkoutguard')]);
}
add_action('wp_ajax_cg_fraud_report', 'cg_fraud_report_ajax');

function cg_fraud_add_meta_box()
{
    foreach (['shop_order', 'woocommerce_page_wc-orders'] as $screen) {
        add_meta_box('cg_fraud_report_meta_box', __('Shared Fraud Reports (Beta)', 'checkoutguard'), 'cg_fraud_render_meta_box', $screen, 'side', 'default');
    }
}
add_action('add_meta_boxes', 'cg_fraud_add_meta_box');

function cg_fraud_render_meta_box($post_or_order)
{
    $order = ($post_or_order instanceof WC_Order) ? $post_or_order : wc_get_order($post_or_order instanceof WP_Post ? $post_or_order->ID : 0);
    if (!($order instanceof WC_Order)) {
        return;
    }
    if ($order->get_meta('_cg_fraud_flagged', true) === '1') {
        $held = $order->get_meta('_cg_fraud_hold_applied', true) === '1';
        echo '<p class="cg-fraud-flagged" style="color:#b32d2e;"><strong>' . esc_html__('Warning', 'checkoutguard') . ':</strong> ' . esc_html(cg_fraud_note_text($held)) . '</p>';
    }
    if (!cg_fraud_share_enabled()) {
        echo '<p class="description">' . esc_html__('Fraud report sharing is off. It can be turned on in Fraud Blocker > Settings.', 'checkoutguard') . '</p>';
        return;
    }
    $reported = (int) $order->get_meta('_cg_fraud_reported_at', true);
    if ($reported > 0) {
        /* translators: %s: date */
        echo '<p>' . esc_html(sprintf(__('Reported by this store on %s.', 'checkoutguard'), wp_date(get_option('date_format'), $reported))) . '</p>';
        return;
    }
    if (cg_fraud_order_phone($order) === '') {
        echo '<p class="description">' . esc_html__('This order has no phone number.', 'checkoutguard') . '</p>';
        return;
    }
    ?>
    <div class="cg-fraud-report-box" data-order-id="<?php echo esc_attr($order->get_id()); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('cg_fraud_report')); ?>">
        <p><label for="cg-fraud-report-reason"><?php esc_html_e('Reason', 'checkoutguard'); ?></label>
            <select id="cg-fraud-report-reason" class="widefat">
                <?php foreach (cg_fraud_reason_codes() as $code => $label) : ?>
                    <option value="<?php echo esc_attr($code); ?>"><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select></p>
        <p><button type="button" class="button cg-fraud-report-btn"><?php esc_html_e('Report as fraud', 'checkoutguard'); ?></button></p>
        <p class="description"><?php esc_html_e('Only report an order you are sure is fraud (for example, a fake order or one refused on delivery on purpose). Reports expire after 90 days.', 'checkoutguard'); ?></p>
        <p class="cg-fraud-report-msg" role="status"></p>
    </div>
    <?php
}

function cg_fraud_admin_script($hook)
{
    $order_screen = in_array($hook, ['post.php', 'woocommerce_page_wc-orders'], true);
    $settings_screen = substr((string) $hook, -strlen('cg-fraud-blocker')) === 'cg-fraud-blocker';
    if (!$order_screen && !$settings_screen) {
        return;
    }
    wp_register_script('cg-fraud-report', false, ['jquery'], CG_VERSION, true);
    wp_enqueue_script('cg-fraud-report');
    $failed = wp_json_encode(__('The report could not be sent. Please try again later.', 'checkoutguard'));
    if ($order_screen) {
        $confirm = wp_json_encode(__('Report this order\'s phone number as fraud? Other stores using CheckoutGuard may see a warning for this phone for 90 days.', 'checkoutguard'));
        wp_add_inline_script('cg-fraud-report', "jQuery(function($){\$(document).on('click','.cg-fraud-report-btn',function(){var b=\$(this),box=b.closest('.cg-fraud-report-box'),m=box.find('.cg-fraud-report-msg');if(!window.confirm({$confirm})){return;}b.prop('disabled',true);\$.post(ajaxurl,{action:'cg_fraud_report',nonce:box.data('nonce'),order_id:box.data('order-id'),reason:box.find('#cg-fraud-report-reason').val()}).done(function(r){m.text(r&&r.data&&r.data.message?r.data.message:{$failed});if(!(r&&r.success)){b.prop('disabled',false);}}).fail(function(){m.text({$failed});b.prop('disabled',false);});});});");
    }
    if ($settings_screen) {
        wp_add_inline_script('cg-fraud-report', "jQuery(function($){\$('#cg-save-fraud-share').on('click',function(){var b=\$(this),m=\$('.cg-fraud-share-msg'),a=\$('#cg_fraud_autohold');b.prop('disabled',true);\$.post(ajaxurl,{action:'cg_fraud_save_share_settings',nonce:b.data('nonce'),optin:\$('#cg_fraud_share_optin').is(':checked')?1:0,autohold:a.length?(a.is(':checked')?1:0):''}).done(function(r){m.text(r&&r.data&&r.data.message?r.data.message:'');}).always(function(){b.prop('disabled',false);});});});");
    }
}
add_action('admin_enqueue_scripts', 'cg_fraud_admin_script');

/* ------------------------------------------------------------------------
 * Settings (Fraud Blocker > Settings)
 * --------------------------------------------------------------------- */

/**
 * The opt-in description, English and Bangla with the same meaning (B1).
 * Wording fixed by design B1; do not turn it into a hash-only claim.
 */
function cg_fraud_optin_text_en()
{
    return __('When enabled, the customer\'s phone number is sent over an encrypted (HTTPS) connection to the CheckoutGuard service when you report an order or when a new order is checked. The service immediately converts it to a keyed hash and does not store the raw number. Reports expire after 90 days.', 'checkoutguard');
}

function cg_fraud_optin_text_bn()
{
    return 'চালু করলে, আপনি কোনো অর্ডার রিপোর্ট করলে বা নতুন অর্ডার যাচাই হলে গ্রাহকের ফোন নম্বর এনক্রিপ্টেড (HTTPS) সংযোগে CheckoutGuard সার্ভিসে পাঠানো হয়। সার্ভিস সাথে সাথে নম্বরটাকে একটা keyed hash-এ রূপান্তর করে এবং আসল নম্বর সংরক্ষণ করে না। রিপোর্টের মেয়াদ ৯০ দিন পরে শেষ হয়।';
}

function cg_fraud_render_settings()
{
    if (!current_user_can('manage_options')) {
        return;
    }
    $pro = function_exists('cg_is_pro_plan') && cg_is_pro_plan();
    ?>
    <div class="cg-inline-settings-panel cg-inline-settings-panel-tab cg-fraud-share-settings">
        <h3><?php esc_html_e('Shared Fraud Reports (Beta)', 'checkoutguard'); ?></h3>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><label for="cg_fraud_share_optin"><?php esc_html_e('Share fraud reports', 'checkoutguard'); ?></label></th>
                <td>
                    <label><input type="checkbox" id="cg_fraud_share_optin" value="1" <?php checked(cg_fraud_share_enabled()); ?>>
                    <?php esc_html_e('Report fraud orders and check new orders against reports from other stores.', 'checkoutguard'); ?></label>
                    <p class="description"><?php echo esc_html(cg_fraud_optin_text_en()); ?></p>
                    <p class="description" lang="bn"><?php echo esc_html(cg_fraud_optin_text_bn()); ?></p>
                </td>
            </tr>
            <?php if ($pro): ?>
            <tr>
                <th scope="row"><label for="cg_fraud_autohold"><?php esc_html_e('Hold reported orders', 'checkoutguard'); ?></label></th>
                <td>
                    <label><input type="checkbox" id="cg_fraud_autohold" value="1" <?php checked((string) get_option('cg_fraud_autohold', '0') === '1'); ?>>
                    <?php esc_html_e('Put new orders on hold for manual review when the phone was reported by multiple stores.', 'checkoutguard'); ?></label>
                    <p class="description"><?php esc_html_e('When this is off, such orders only get an order note and a warning on the order screen. Orders are never blocked at checkout.', 'checkoutguard'); ?></p>
                </td>
            </tr>
            <?php endif; ?>
        </table>
        <p>
            <button type="button" id="cg-save-fraud-share" class="button" data-nonce="<?php echo esc_attr(wp_create_nonce('cg_fraud_share_settings')); ?>"><?php esc_html_e('Save', 'checkoutguard'); ?></button>
            <span class="cg-fraud-share-msg" role="status"></span>
        </p>
    </div>
    <?php
}
add_action('cg_fraud_blocker_settings_after', 'cg_fraud_render_settings');

function cg_fraud_save_share_settings_ajax()
{
    check_ajax_referer('cg_fraud_share_settings', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => __('You do not have permission to do this.', 'checkoutguard')], 403);
    }
    update_option('cg_fraud_share_optin', !empty($_POST['optin']) ? '1' : '0', false);
    // Auto-hold is a Pro setting: a free site cannot turn it on, and a value
    // saved while Pro stays but does nothing after a downgrade.
    if (isset($_POST['autohold']) && $_POST['autohold'] !== '' && function_exists('cg_is_pro_plan') && cg_is_pro_plan()) {
        update_option('cg_fraud_autohold', !empty($_POST['autohold']) ? '1' : '0', false);
    }
    wp_send_json_success(['message' => __('Saved.', 'checkoutguard')]);
}
add_action('wp_ajax_cg_fraud_save_share_settings', 'cg_fraud_save_share_settings_ajax');
