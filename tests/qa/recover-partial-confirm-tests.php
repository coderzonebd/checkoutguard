<?php
/**
 * Recover when some cart products no longer exist (partial recover).
 *
 * Before anything is created the admin sees what will be left out (read-only
 * preview + confirm dialog). Without confirmation no order is made; with it
 * the order holds the remaining lines, gets one private note and the admin
 * gets a one-time warning. The customer gets only WooCommerce's normal order
 * email, once, with nothing about left-out items. If every product is gone
 * no order is made and the message says so (#44).
 *
 * Run on a local test site only (never production):
 *   wp eval-file tests/qa/recover-partial-confirm-tests.php
 * HTTP is answered by a pre_http_request filter in this process; nothing
 * leaves the machine. Mail is caught by pre_wp_mail and never sent. Rows,
 * orders and products made here are removed.
 */
if (!defined('ABSPATH')) {
    exit;
}
global $wpdb;
$GLOBALS['QA_T'] = $wpdb->prefix . 'cg_incomplete_checkouts';
$GLOBALS['QA_ORIG_CACHE'] = get_transient('cg_api_cache');
$GLOBALS['QA_HTTP'] = 0;
add_filter('pre_http_request', function () {
    $GLOBALS['QA_HTTP']++;
    return ['headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary([]), 'body' => '{"status":"success"}', 'response' => ['code' => 200, 'message' => ''], 'cookies' => [], 'filename' => null];
}, PHP_INT_MAX, 3);
$GLOBALS['QA_MAIL'] = [];
add_filter('pre_wp_mail', function ($null, $atts) {
    $GLOBALS['QA_MAIL'][] = $atts;
    return true;
}, PHP_INT_MAX, 2);
$GLOBALS['QA_WARN'] = [];
$GLOBALS['QA_PLUGIN_DIR'] = realpath(dirname(__DIR__, 2));
set_error_handler(function ($no, $str, $file, $line) {
    if (strpos($file, 'checkoutguard') !== false || strpos((string) realpath($file), $GLOBALS['QA_PLUGIN_DIR']) === 0) {
        $GLOBALS['QA_WARN'][] = "$str @ " . basename($file) . ":$line";
    }
    return false;
});
$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
$GLOBALS['QA_ADMIN'] = (int) ($admins[0] ?? 1);
wp_set_current_user($GLOBALS['QA_ADMIN']);
if (!function_exists('cg_recover_order_from_entry')) {
    require_once CG_INCLUDES_DIR . 'ajax/ajax-checkouts.php';
}
$GLOBALS['QA_ROWS'] = [];
$GLOBALS['QA_NEW_ORDERS'] = [];
$GLOBALS['QA_PRODUCTS'] = [];
$GLOBALS['R'] = [];
function ok($id, $name, $pass, $detail) { $GLOBALS['R'][] = [$id, $name, $pass ? 'PASS' : 'FAIL', $detail]; }
function qa_fn($name) { return function_exists($name); }

function qa_order_ids() {
    $statuses = array_merge(array_keys(wc_get_order_statuses()), ['trash', 'auto-draft', 'draft']);
    return array_map('intval', wc_get_orders(['limit' => -1, 'return' => 'ids', 'status' => $statuses, 'type' => 'shop_order']));
}
function qa_entry($cart, $cart_value = 0) {
    global $wpdb;
    $wpdb->insert($GLOBALS['QA_T'], [
        'session_id' => 'qaprt' . wp_rand(100000, 999999),
        'first_name' => 'QA', 'email' => 'qaprt@example.test', 'phone' => '01700000000',
        'cart_details' => is_string($cart) ? $cart : wp_json_encode($cart), 'cart_value' => $cart_value,
        'status' => 'incomplete',
    ]);
    $id = (int) $wpdb->insert_id;
    $GLOBALS['QA_ROWS'][] = $id;
    return $id;
}
function qa_row($entry_id) {
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$GLOBALS['QA_T']} WHERE id = %d", $entry_id), ARRAY_A);
}
function qa_product($name, $price, $stock = null) {
    $p = new WC_Product_Simple();
    $p->set_name($name); $p->set_regular_price((string) $price); $p->set_status('publish');
    if ($stock !== null) { $p->set_manage_stock(true); $p->set_stock_quantity($stock); }
    $id = $p->save();
    $GLOBALS['QA_PRODUCTS'][] = $id;
    return $id;
}
function qa_stock($pid) { wc_delete_product_transients($pid); $p = wc_get_product($pid); return $p ? $p->get_stock_quantity() : null; }
function qa_recover($entry_id, $confirm = false) {
    $before = qa_order_ids();
    $r = $confirm ? cg_recover_order_from_entry($entry_id, true) : cg_recover_order_from_entry($entry_id);
    $new = array_values(array_diff(qa_order_ids(), $before));
    $GLOBALS['QA_NEW_ORDERS'] = array_merge($GLOBALS['QA_NEW_ORDERS'], $new);
    return [$r, $new];
}
function qa_notice() {
    if (!function_exists('cg_render_partial_recover_notice')) { return null; }
    ob_start(); cg_render_partial_recover_notice(); return ob_get_clean();
}
// Calls an AJAX handler the way admin-ajax.php does; wp_die() is turned
// into an exception so the test keeps running, and the output is returned.
class QA_Die extends Exception {}
function qa_ajax($fn, $post) {
    $_POST = $post; $_REQUEST = $post;
    add_filter('wp_doing_ajax', '__return_true', PHP_INT_MAX);
    $h = function () { return function ($msg = '') { throw new QA_Die(is_scalar($msg) ? (string) $msg : ''); }; };
    add_filter('wp_die_ajax_handler', $h, PHP_INT_MAX);
    ob_start();
    $died = null;
    try { $fn(); } catch (QA_Die $d) { $died = $d->getMessage(); }
    $out = ob_get_clean();
    remove_filter('wp_die_ajax_handler', $h, PHP_INT_MAX);
    remove_filter('wp_doing_ajax', '__return_true', PHP_INT_MAX);
    $_POST = []; $_REQUEST = [];
    return [$out, $died];
}

$keep = qa_product('QA kept product', 100, 10);
$gone_a = 999999901; $gone_b = 999999902;
$partial_cart = [
    ['product_id' => $keep, 'variation_id' => 0, 'quantity' => 1, 'name' => 'QA kept product', 'line_total' => 100],
    ['product_id' => $gone_a, 'variation_id' => 0, 'quantity' => 1, 'name' => 'Gone Shirt', 'line_total' => 200],
    ['product_id' => $gone_b, 'variation_id' => 0, 'quantity' => 2, 'name' => 'Gone Cap', 'line_total' => 300],
];

// P1: the preview is read-only and reports the left-out lines and totals.
$e = qa_entry($partial_cart, 600);
$row0 = qa_row($e); $o0 = qa_order_ids(); $s0 = qa_stock($keep); $h0 = $GLOBALS['QA_HTTP']; $m0 = count($GLOBALS['QA_MAIL']);
$pv = qa_fn('cg_recover_preview_entry') ? cg_recover_preview_entry($e) : null;
$d = $pv['data'] ?? [];
$names = array_column($d['skipped'] ?? [], 'name');
$same = qa_row($e) === $row0 && qa_order_ids() === $o0 && qa_stock($keep) === $s0 && $GLOBALS['QA_HTTP'] === $h0 && count($GLOBALS['QA_MAIL']) === $m0;
ok('P1', 'preview: read-only (orders, stock, entry, HTTP, mail unchanged), lists 2 left-out lines and both totals',
    !empty($pv['success']) && $same && ($d['skipped_count'] ?? -1) === 2 && ($d['kept_count'] ?? -1) === 1 && $names === ['Gone Shirt', 'Gone Cap'] && array_column($d['skipped'], 'quantity') === [1, 2] && (float) $d['cart_total'] === 600.0 && (float) $d['order_total'] === 100.0,
    'pv=' . json_encode($pv) . ' unchanged=' . var_export($same, true));

// P1b: the preview AJAX handler checks the nonce and the capability.
if (qa_fn('cg_recover_preview_ajax_handler')) {
    list($out, $died) = qa_ajax('cg_recover_preview_ajax_handler', ['entry_id' => (string) $e, 'nonce' => 'bad-nonce']);
    // check_ajax_referer() stops with -1 before any JSON is sent.
    $bad_nonce = $died === '-1' && $out === '';
    $sub = wp_insert_user(['user_login' => 'qaprt_sub_' . wp_rand(1000, 9999), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
    wp_set_current_user($sub);
    list($out2, $died2) = qa_ajax('cg_recover_preview_ajax_handler', ['entry_id' => (string) $e, 'nonce' => wp_create_nonce('cg_recover_order_nonce')]);
    wp_set_current_user($GLOBALS['QA_ADMIN']);
    require_once ABSPATH . 'wp-admin/includes/user.php';
    wp_delete_user($sub);
    $no_cap = strpos((string) $out2, '"success":false') !== false && strpos((string) $out2, 'permission') !== false;
    ok('P1b', 'preview AJAX: bad nonce dies, user without manage_woocommerce gets an error', $bad_nonce && $no_cap && qa_row($e) === $row0, 'nonce_out=' . substr((string) $out, 0, 80) . ' died=' . var_export($died, true) . ' cap_out=' . substr((string) $out2, 0, 160));
} else {
    ok('P1b', 'preview AJAX: bad nonce dies, user without manage_woocommerce gets an error', false, 'cg_recover_preview_ajax_handler missing');
}

// P2: Recover without confirmation on a partial cart creates nothing.
list($r, $new) = qa_recover($e);
ok('P2', 'partial cart, not confirmed: needs_confirm, no order, stock and entry unchanged, no mail',
    empty($r['success']) && !empty($r['data']['needs_confirm']) && count($new) === 0 && qa_stock($keep) === $s0 && qa_row($e) === $row0 && count($GLOBALS['QA_MAIL']) === $m0,
    'r=' . json_encode($r) . ' new=' . json_encode($new) . ' stock=' . var_export(qa_stock($keep), true));

// P3: confirmed: 1 order with the kept line, 1 private note, one-time notice,
// one customer email with nothing about left-out items.
delete_transient('cg_partial_recover_notice_' . $GLOBALS['QA_ADMIN']);
$GLOBALS['QA_CNOTE'] = 0;
$cn = function () { $GLOBALS['QA_CNOTE']++; };
add_action('woocommerce_new_customer_note', $cn);
$m0 = count($GLOBALS['QA_MAIL']);
list($r, $new) = qa_recover($e, true);
remove_action('woocommerce_new_customer_note', $cn);
$order = count($new) === 1 ? wc_get_order($new[0]) : null;
$lines = $order ? count($order->get_items()) : -1;
$private = []; $customer = [];
if ($order) {
    foreach (wc_get_order_notes(['order_id' => $order->get_id()]) as $n) {
        if ($n->customer_note) { $customer[] = $n->content; } else { $private[] = $n->content; }
    }
}
$expect = 'Partial recover: 2 item(s) unavailable (Gone Shirt ×1, Gone Cap ×2). Cart total ' . wc_format_decimal(600, wc_get_price_decimals()) . ' → order total ' . wc_format_decimal(100, wc_get_price_decimals()) . '.';
$has_note = count(array_filter($private, function ($c) use ($expect) { return $c === $expect; })) === 1;
$row = qa_row($e);
ok('P3', 'confirmed: 1 order, 1 line, exact private partial note, entry recovered, admin_notes has the note',
    !empty($r['success']) && count($new) === 1 && $lines === 1 && $has_note && $row['status'] === 'recovered' && strpos((string) $row['admin_notes'], $expect) !== false && qa_stock($keep) === $s0 - 1,
    'r=' . json_encode($r) . " lines=$lines private=" . json_encode($private) . ' status=' . $row['status']);

$cust_mail = array_values(array_filter(array_slice($GLOBALS['QA_MAIL'], $m0), function ($m) {
    $to = is_array($m['to']) ? implode(',', $m['to']) : (string) $m['to'];
    return strpos($to, 'qaprt@example.test') !== false;
}));
$bad_words = false;
foreach ($cust_mail as $m) {
    $txt = strtolower($m['subject'] . ' ' . $m['message']);
    if (strpos($txt, 'not added') !== false || strpos($txt, 'unavailable') !== false || strpos($txt, 'partial recover') !== false || strpos($txt, 'gone shirt') !== false) { $bad_words = true; }
}
ok('P3m', 'customer: exactly 1 email, no customer note, nothing about left-out items',
    count($cust_mail) === 1 && !$bad_words && $GLOBALS['QA_CNOTE'] === 0 && count($customer) === 0,
    'customer_mails=' . count($cust_mail) . ' subjects=' . json_encode(array_column($cust_mail, 'subject')) . ' bad_words=' . var_export($bad_words, true) . ' customer_note_hooks=' . $GLOBALS['QA_CNOTE'] . ' customer_notes=' . count($customer));

$n1 = qa_notice(); $n2 = qa_notice();
ok('P3n', 'admin warning notice shows once, then never again',
    $order && is_string($n1) && strpos($n1, 'notice-warning') !== false && strpos($n1, 'Order #' . $order->get_id()) !== false && strpos($n1, '2 products were not found') !== false && $n2 === '',
    'n1=' . var_export($n1, true) . ' n2=' . var_export($n2, true));

// P4: every product exists: no dialog needed, no partial note, no notice.
$e4 = qa_entry([['product_id' => $keep, 'variation_id' => 0, 'quantity' => 3, 'name' => 'QA kept product', 'line_total' => 300]], 300);
$pv4 = qa_fn('cg_recover_preview_entry') ? cg_recover_preview_entry($e4) : null;
delete_transient('cg_partial_recover_notice_' . $GLOBALS['QA_ADMIN']);
list($r, $new) = qa_recover($e4);
$o4 = count($new) === 1 ? wc_get_order($new[0]) : null;
$partial = 0;
if ($o4) { foreach (wc_get_order_notes(['order_id' => $o4->get_id()]) as $n) { if (strpos($n->content, 'Partial recover') === 0) { $partial++; } } }
ok('P4', 'all products exist (qty 3): preview skipped_count 0, preview order_total = real order total 300, order created without confirm, no partial note, no notice',
    ($pv4['data']['skipped_count'] ?? -1) === 0 && (float) ($pv4['data']['order_total'] ?? -1) === 300.0 && $o4 && (float) $o4->get_total() === 300.0 && !empty($r['success']) && count($new) === 1 && $partial === 0 && qa_notice() === '' && ($r['data']['skipped_items'] ?? -1) === 0,
    'pv=' . json_encode($pv4['data'] ?? null) . ' r=' . json_encode($r) . " partial=$partial");

// P5: every product is gone (#44): no order, the message says so plainly,
// even with confirm_partial. An empty cart keeps its own message.
$e5 = qa_entry([['product_id' => $gone_a, 'variation_id' => 0, 'quantity' => 1, 'name' => 'Gone Shirt', 'line_total' => 200]], 200);
list($r, $new) = qa_recover($e5, true);
$msg = (string) ($r['data']['message'] ?? '');
$e5b = qa_entry('[]');
list($rb, $newb) = qa_recover($e5b);
ok('P5', '#44 all products gone: no order, message "None of the products ... no order was created"; empty cart keeps its message',
    empty($r['success']) && count($new) === 0 && $msg === 'None of the products in this cart exist any more, so no order was created.' && qa_row($e5)['status'] === 'incomplete'
    && empty($rb['success']) && count($newb) === 0 && ($rb['data']['message'] ?? '') === 'No cart items found in the incomplete checkout entry.',
    'msg=' . var_export($msg, true) . ' empty_msg=' . var_export($rb['data']['message'] ?? '', true));

// P6: a hostile name is plain text everywhere: tags stripped in the preview
// and the note, escaped in the notice.
$e6 = qa_entry([
    ['product_id' => $keep, 'variation_id' => 0, 'quantity' => 1, 'name' => 'QA kept product', 'line_total' => 100],
    ['product_id' => $gone_a, 'variation_id' => 0, 'quantity' => 1, 'name' => '<script>alert(1)</script>Bad & "Co" <img src=x onerror=alert(2)>', 'line_total' => 50],
], 150);
$pv6 = qa_fn('cg_recover_preview_entry') ? cg_recover_preview_entry($e6) : null;
$n6 = (string) ($pv6['data']['skipped'][0]['name'] ?? '');
delete_transient('cg_partial_recover_notice_' . $GLOBALS['QA_ADMIN']);
list($r, $new) = qa_recover($e6, true);
$o6 = count($new) === 1 ? wc_get_order($new[0]) : null;
$note6 = '';
if ($o6) { foreach (wc_get_order_notes(['order_id' => $o6->get_id()]) as $n) { if (strpos($n->content, 'Partial recover') === 0) { $note6 = $n->content; } } }
$notice6 = (string) qa_notice();
ok('P6', 'hostile product name: no tags in preview or note, notice has no raw markup',
    $n6 !== '' && stripos($n6, '<script') === false && stripos($n6, '<img') === false && strpos($n6, 'Bad &') !== false
    && $note6 !== '' && stripos($note6, '<script') === false && stripos($note6, '<img') === false
    && stripos($notice6, '<script') === false && stripos($notice6, 'onerror') === false && strpos($notice6, 'notice-warning') !== false,
    'preview_name=' . var_export($n6, true) . ' note=' . var_export($note6, true));

// cleanup
foreach (array_unique($GLOBALS['QA_NEW_ORDERS']) as $oid) { $o = wc_get_order($oid); if ($o) { $o->delete(true); } }
foreach ($GLOBALS['QA_PRODUCTS'] as $pid) { wp_delete_post($pid, true); }
foreach ($GLOBALS['QA_ROWS'] as $id) { $wpdb->delete($GLOBALS['QA_T'], ['id' => $id]); }
delete_transient('cg_partial_recover_notice_' . $GLOBALS['QA_ADMIN']);
if ($GLOBALS['QA_ORIG_CACHE'] === false) { delete_transient('cg_api_cache'); } else { set_transient('cg_api_cache', $GLOBALS['QA_ORIG_CACHE'], DAY_IN_SECONDS); }
restore_error_handler();
$R = $GLOBALS['R'];
foreach ($R as $r) echo implode(' | ', $r), "\n";
echo 'warnings_total=' . count($GLOBALS['QA_WARN']) . "\n"; foreach (array_unique($GLOBALS['QA_WARN']) as $w) echo "  W: $w\n";
$f = count(array_filter($R, function ($r) { return $r[2] !== 'PASS'; })) + (count($GLOBALS['QA_WARN']) ? 1 : 0);
echo "SUMMARY " . (count($R) - $f) . '/' . count($R) . " PASS\n";
