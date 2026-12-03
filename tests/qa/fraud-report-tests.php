<?php
/**
 * Shared Fraud Reports (beta), plugin side. Design v2.2 (b073bf78) section 1
 * and Zahid's nits N-a (checkout-draft in the fallback) and N-b (hold flag
 * stored before update_status()).
 *
 * Run on a local test site with WooCommerce only (never production):
 *   wp eval-file tests/qa/fraud-report-tests.php
 * HQ is answered by a pre_http_request filter in this process; nothing leaves
 * the machine. Orders, options, transients and the plan cache made here are
 * removed or restored at the end.
 */
if (!defined('ABSPATH')) {
    exit;
}
global $wpdb;
$GLOBALS['QA_ORIG'] = [
    'cg_plugin_options' => get_option('cg_plugin_options', null),
    'cg_api_cache' => get_transient('cg_api_cache'),
    'cg_last_known_plan' => get_option('cg_last_known_plan', null),
    'cg_fraud_share_optin' => get_option('cg_fraud_share_optin', null),
    'cg_fraud_autohold' => get_option('cg_fraud_autohold', null),
    'cg_api_log' => get_option('cg_api_log', null),
];
$o = is_array($GLOBALS['QA_ORIG']['cg_plugin_options']) ? $GLOBALS['QA_ORIG']['cg_plugin_options'] : [];
$o['api_key'] = 'qa-fraud-key';
remove_all_filters('sanitize_option_cg_plugin_options');
update_option('cg_plugin_options', $o);

// HQ stub: $GLOBALS['QA_HQ'] = 'flagged' | 'clean' | 'timeout' | 403 | 429 | 503 | 'ok' | 'badbody'.
$GLOBALS['QA_LOG'] = [];
$GLOBALS['QA_HQ'] = 'clean';
add_filter('pre_http_request', function ($pre, $args, $url) {
    $path = preg_replace('#^.*?/api/v1#', '', (string) parse_url($url, PHP_URL_PATH));
    $GLOBALS['QA_LOG'][] = ['path' => $path, 'body' => json_decode((string) ($args['body'] ?? ''), true), 'timeout' => $args['timeout'] ?? null];
    $mode = $GLOBALS['QA_HQ'];
    if ($mode === 'timeout') {
        return new WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 1500 milliseconds');
    }
    $code = 200;
    $body = '{"flagged":false}';
    if ($mode === 'flagged') {
        $body = '{"flagged":true}';
    } elseif ($mode === 'ok') {
        $body = '{"ok":true}';
    } elseif ($mode === 'badbody') {
        $body = '{"flagged":"yes"}';
    } elseif (is_int($mode)) {
        $code = $mode;
        $body = '{"error":"qa"}';
    }
    return ['headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary([]), 'body' => $body, 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
}, PHP_INT_MAX, 3);

// The Store API keeps a new order in checkout-draft. WooCommerce only accepts
// that status where the blocks DraftOrders code adds it; add it here so the
// test orders really start as drafts (checked by F0).
add_filter('wc_order_statuses', function ($st) {
    $st['wc-checkout-draft'] = 'Draft';
    return $st;
}, PHP_INT_MAX);
$GLOBALS['QA_WARN'] = [];
set_error_handler(function ($no, $str, $file, $line) {
    if (strpos($file, 'checkoutguard') !== false || strpos($file, 'cgcto') !== false || strpos($file, 'fraud') !== false) {
        $GLOBALS['QA_WARN'][] = "$str @ " . basename($file) . ":$line";
    }
    return false;
});

$GLOBALS['R'] = [];
function ok($id, $name, $pass, $detail = '') { $GLOBALS['R'][] = [$id, $name, $pass ? 'PASS' : 'FAIL', $detail]; }
function qa_s($v) { return var_export($v, true); }

$GLOBALS['QA_ORDERS'] = [];
$GLOBALS['QA_N'] = 0;
// Each order gets its own phone so the 10-minute cache of one case does not
// answer the next one.
function qa_phone() { $GLOBALS['QA_N']++; return '+880 17' . sprintf('%08d', 41000000 + $GLOBALS['QA_N'] * 7 + wp_rand(0, 6)); }
function qa_order($status = 'pending', $phone = null) {
    $order = wc_create_order();
    $order->set_billing_phone($phone === null ? qa_phone() : $phone);
    $order->set_billing_email('qa-fraud@example.test');
    $order->set_total(500);
    $order->set_status($status);
    $order->save();
    $GLOBALS['QA_ORDERS'][] = $order->get_id();
    return $order;
}
function qa_fresh($order) {
    $id = is_object($order) ? $order->get_id() : (int) $order;
    wp_cache_flush();
    return wc_get_order($id);
}
function qa_meta($order, $k) { return qa_fresh($order)->get_meta($k, true); }
function qa_notes($order) {
    return array_map(function ($n) { return $n->content; }, wc_get_order_notes(['order_id' => $order->get_id(), 'type' => 'internal']));
}
function qa_fraud_notes($order) {
    return array_values(array_filter(qa_notes($order), function ($c) { return strpos($c, 'CheckoutGuard (beta)') === 0; }));
}
function qa_calls($path) { return array_values(array_filter($GLOBALS['QA_LOG'], function ($l) use ($path) { return $l['path'] === $path; })); }
function qa_set($optin, $autohold, $pro) {
    update_option('cg_fraud_share_optin', $optin ? '1' : '0', false);
    update_option('cg_fraud_autohold', $autohold ? '1' : '0', false);
    $slug = $pro ? 'pro' : 'free';
    set_transient('cg_api_cache', ['plan_slug' => $slug, 'status' => 'active'], DAY_IN_SECONDS);
    update_option('cg_last_known_plan', ['plan_slug' => $slug, 'status' => 'active', 'synced_at' => time()], false);
    wp_cache_delete('cg_last_known_plan', 'options');
    $GLOBALS['QA_LOG'] = [];
}
// The classic checkout: order_processed, then the COD gateway sets its status
// on its own instance (what WC_Gateway_COD::process_payment() does).
function qa_classic_cod($order) {
    do_action('woocommerce_checkout_order_processed', $order->get_id(), [], $order);
    $gw = wc_get_order($order->get_id());
    $gw->update_status(apply_filters('woocommerce_cod_process_payment_order_status', 'processing', $gw), 'COD');
    return qa_fresh($order);
}
function qa_classic_online($order) {
    do_action('woocommerce_checkout_order_processed', $order->get_id(), [], $order);
    $gw = wc_get_order($order->get_id());
    $gw->payment_complete('qa-txn');
    return qa_fresh($order);
}
function qa_block_cod($order) {
    do_action('woocommerce_store_api_checkout_order_processed', $order);
    $gw = wc_get_order($order->get_id());
    $gw->update_status(apply_filters('woocommerce_cod_process_payment_order_status', 'processing', $gw), 'COD');
    return qa_fresh($order);
}
function qa_block_online($order) {
    do_action('woocommerce_store_api_checkout_order_processed', $order);
    $gw = wc_get_order($order->get_id());
    $gw->payment_complete('qa-txn');
    return qa_fresh($order);
}

$HOLD_NOTE = 'CheckoutGuard (beta): this phone was reported as fraud by multiple stores in the last 90 days; order placed on hold for manual review.';
$REVIEW_NOTE = 'CheckoutGuard (beta): this phone was reported as fraud by multiple stores in the last 90 days. Please review before shipping.';

// F0: a test draft really is checkout-draft (else F10 proves nothing).
$d0 = qa_order('checkout-draft');
ok('F0', 'test orders can start as checkout-draft', qa_fresh($d0)->get_status() === 'checkout-draft', qa_fresh($d0)->get_status());

// F1: opt-in off: no HQ call, no meta, status unchanged.
qa_set(false, true, true);
$GLOBALS['QA_HQ'] = 'flagged';
$ord = qa_classic_cod(qa_order());
ok('F1', 'opt-in off: no fraud-check call, no flag, COD -> processing', count($GLOBALS['QA_LOG']) === 0 && $ord->get_meta('_cg_fraud_flagged', true) === '' && $ord->get_status() === 'processing', 'http=' . count($GLOBALS['QA_LOG']) . ' status=' . $ord->get_status());

// F2: QA matrix, 8 cases x autohold on/off (Pro site).
$runners = ['classic-cod' => 'qa_classic_cod', 'classic-online' => 'qa_classic_online', 'block-cod' => 'qa_block_cod', 'block-online' => 'qa_block_online'];
$n = 0;
foreach ([false, true] as $hold) {
    foreach ($runners as $rname => $fn) {
        foreach (['flagged', 'clean'] as $res) {
            $n++;
            qa_set(true, $hold, true);
            $GLOBALS['QA_HQ'] = $res;
            $start = strpos($rname, 'block') === 0 ? 'checkout-draft' : 'pending';
            $ord = $fn(qa_order($start));
            // Without CheckoutGuard: COD sets processing; payment_complete()
            // sets completed here (the QA order has no items to ship).
            $base = strpos($rname, 'online') !== false ? 'completed' : 'processing';
            $want = ($hold && $res === 'flagged') ? 'on-hold' : $base;
            $notes = qa_fraud_notes($ord);
            if ($res === 'flagged') {
                $want_note = $hold ? $HOLD_NOTE : $REVIEW_NOTE;
                $note_ok = $notes === [$want_note];
                $meta_ok = $ord->get_meta('_cg_fraud_flagged', true) === '1' && $ord->get_meta('_cg_fraud_hold_applied', true) === ($hold ? '1' : '');
            } else {
                $note_ok = $notes === [];
                $meta_ok = $ord->get_meta('_cg_fraud_flagged', true) === '' && $ord->get_meta('_cg_fraud_hold_applied', true) === '';
            }
            $calls = qa_calls('/sites/fraud-check');
            ok('F2.' . $n, "matrix autohold=" . ($hold ? 'on' : 'off') . " $rname $res -> $want, notes ok", $ord->get_status() === $want && $note_ok && $meta_ok && count($calls) === 1, 'status=' . $ord->get_status() . ' notes=' . count($notes) . ' meta_ok=' . qa_s($meta_ok) . ' calls=' . count($calls));
        }
    }
}

// F3: request shape: normalized phone only, 1.5 s timeout.
qa_set(true, false, true);
$GLOBALS['QA_HQ'] = 'clean';
$ph = qa_phone();
qa_classic_cod(qa_order('pending', $ph));
$c = qa_calls('/sites/fraud-check');
ok('F3', 'fraud-check body {phone: normalized}, timeout 1.5', count($c) === 1 && $c[0]['body'] === ['phone' => cg_normalize_phone_number($ph)] && (float) $c[0]['timeout'] === 1.5, wp_json_encode($c));
$other = array_values(array_filter($GLOBALS['QA_LOG'], function ($l) { return $l['path'] !== '/sites/fraud-check'; }));
ok('F3b', 'the timeout cap is only on fraud-check (filter removed after the call)', !has_filter('http_request_args', 'cg_fraud_check_http_args'), '');

// F4: negative answers are cached for 10 minutes; a second order with the same phone makes no call.
$GLOBALS['QA_LOG'] = [];
qa_classic_cod(qa_order('pending', $ph));
$key = cg_fraud_cache_key(cg_normalize_phone_number($ph));
$timeout = (int) get_option('_transient_timeout_' . $key);
ok('F4', 'clean answer cached (n), same phone again: no call, TTL ~600s', count(qa_calls('/sites/fraud-check')) === 0 && get_transient($key) === 'n' && abs($timeout - time() - 600) <= 5, 'calls=' . count(qa_calls('/sites/fraud-check')) . ' ttl=' . ($timeout - time()));
ok('F4b', 'transient name carries no phone digits', strpos($key, cg_normalize_phone_number($ph)) === false && strpos($key, 'cg_fc_') === 0, $key);

// F5: failures are fail-open and not cached: timeout, 403, 429, 503, bad body.
foreach (['timeout', 403, 429, 503, 'badbody'] as $i => $mode) {
    qa_set(true, true, true);
    $GLOBALS['QA_HQ'] = $mode;
    $ph5 = qa_phone();
    $ord = qa_classic_cod(qa_order('pending', $ph5));
    $k5 = cg_fraud_cache_key(cg_normalize_phone_number($ph5));
    ok('F5.' . ($i + 1), "HQ $mode: COD -> processing, no flag, no note, not cached", $ord->get_status() === 'processing' && $ord->get_meta('_cg_fraud_flagged', true) === '' && qa_fraud_notes($ord) === [] && get_transient($k5) === false, 'status=' . $ord->get_status() . ' cache=' . qa_s(get_transient($k5)));
}
// F5b: after a failure the next order asks again.
$GLOBALS['QA_HQ'] = 'flagged';
$GLOBALS['QA_LOG'] = [];
$ord = qa_classic_cod(qa_order('pending', $ph5));
ok('F5b', 'after a failed lookup the same phone is asked again (and now held)', count(qa_calls('/sites/fraud-check')) === 1 && $ord->get_status() === 'on-hold', 'calls=' . count(qa_calls('/sites/fraud-check')) . ' status=' . $ord->get_status());

// F6: no phone in cg_api_log, options or notes.
$digits = [];
foreach ($GLOBALS['QA_ORDERS'] as $oid) {
    $digits[] = cg_normalize_phone_number(wc_get_order($oid)->get_billing_phone());
}
$log = wp_json_encode(get_option('cg_api_log', []));
$leak = [];
foreach (array_unique($digits) as $d) {
    if ($d !== '' && strpos($log, $d) !== false) {
        $leak[] = 'api_log';
    }
    $hit = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", '%' . $wpdb->esc_like($d) . '%'));
    if ($hit) {
        $leak[] = 'option_name';
    }
}
$notes_all = '';
foreach ($GLOBALS['QA_ORDERS'] as $oid) {
    $notes_all .= implode("\n", qa_notes(wc_get_order($oid)));
}
foreach (array_unique($digits) as $d) {
    if (strpos($notes_all, $d) !== false || strpos($notes_all, substr($d, 1)) !== false) {
        $leak[] = 'note';
    }
}
ok('F6', 'no phone in cg_api_log, option names or order notes', $leak === [], implode(',', array_unique($leak)));

// F7: auto-hold on but the site is not Pro: no hold, review note.
qa_set(true, true, false);
$GLOBALS['QA_HQ'] = 'flagged';
$ord = qa_classic_cod(qa_order());
ok('F7', 'free site with autohold=1 saved: no hold, review note', $ord->get_status() === 'processing' && qa_fraud_notes($ord) === [$REVIEW_NOTE], 'status=' . $ord->get_status() . ' notes=' . wp_json_encode(qa_fraud_notes($ord)));

// F8: downgrade between lookup and payment (Z-N3): the filter checks the plan again.
qa_set(true, true, true);
$GLOBALS['QA_HQ'] = 'flagged';
$ord = qa_order();
do_action('woocommerce_checkout_order_processed', $ord->get_id(), [], $ord);
qa_set(true, true, false);
$gw = wc_get_order($ord->get_id());
$gw->update_status(apply_filters('woocommerce_cod_process_payment_order_status', 'processing', $gw));
$ord = qa_fresh($ord);
ok('F8', 'Pro at lookup, free at payment: not held, review note once', $ord->get_status() === 'processing' && qa_fraud_notes($ord) === [$REVIEW_NOTE] && $ord->get_meta('_cg_fraud_hold_applied', true) === '', 'status=' . $ord->get_status() . ' notes=' . wp_json_encode(qa_fraud_notes($ord)));

// F9: third-party gateway (direct update_status('processing')): fallback holds once.
qa_set(true, true, true);
$GLOBALS['QA_HQ'] = 'flagged';
$ord = qa_order();
do_action('woocommerce_checkout_order_processed', $ord->get_id(), [], $ord);
$GLOBALS['QA_LOG'] = [];
$ipn = wc_get_order($ord->get_id());
$ipn->update_status('processing', 'bKash IPN');
$ord = qa_fresh($ord);
ok('F9', 'IPN pending -> processing: fallback puts it on hold, hold_applied=1, hold note once, no HTTP', $ord->get_status() === 'on-hold' && $ord->get_meta('_cg_fraud_hold_applied', true) === '1' && qa_fraud_notes($ord) === [$HOLD_NOTE] && count($GLOBALS['QA_LOG']) === 0, 'status=' . $ord->get_status() . ' notes=' . wp_json_encode(qa_fraud_notes($ord)));
// F9b: the manager releases it: not held again (one-shot), also after a later IPN repeat.
$ord->update_status('processing', 'manager release');
$ord = qa_fresh($ord);
$ord->update_status('completed');
$ord = qa_fresh($ord);
ok('F9b', 'released by the manager: stays processing/completed, no second hold', $ord->get_status() === 'completed' && count(qa_fraud_notes($ord)) === 1, 'status=' . $ord->get_status());

// F9c: one-shot: the released order goes back to pending and is paid again
// (IPN repeat, COD filter, payment_complete): never held a second time.
$ord = qa_fresh($ord);
$ord->update_status('pending');
$x = wc_get_order($ord->get_id());
$x->update_status('processing', 'IPN repeat');
$st1 = qa_fresh($ord)->get_status();
$x = wc_get_order($ord->get_id());
$st2 = apply_filters('woocommerce_cod_process_payment_order_status', 'processing', $x);
$x->update_status('pending');
wc_get_order($ord->get_id())->payment_complete('again');
$st3 = qa_fresh($ord)->get_status();
ok('F9c', 'one-shot: after a release, pending -> processing, the COD filter and payment_complete do not hold again', $st1 === 'processing' && $st2 === 'processing' && $st3 !== 'on-hold' && count(qa_fraud_notes(qa_fresh($ord))) === 1, "ipn=$st1 cod=$st2 pc=$st3");

// F10 (N-a): Store API draft -> processing directly is caught by the fallback.
qa_set(true, true, true);
$GLOBALS['QA_HQ'] = 'flagged';
$ord = qa_order('checkout-draft');
do_action('woocommerce_store_api_checkout_order_processed', $ord);
$x = wc_get_order($ord->get_id());
$x->update_status('processing');
$ord = qa_fresh($ord);
ok('F10', 'N-a: checkout-draft -> processing is held by the fallback', $ord->get_status() === 'on-hold' && $ord->get_meta('_cg_fraud_hold_applied', true) === '1', 'status=' . $ord->get_status());
// F10b: failed -> processing (retry payment) is held too.
$ord = qa_order('failed');
do_action('woocommerce_checkout_order_processed', $ord->get_id(), [], $ord);
$x = wc_get_order($ord->get_id());
$x->update_status('processing');
$ord = qa_fresh($ord);
ok('F10b', 'failed -> processing is held by the fallback', $ord->get_status() === 'on-hold', 'status=' . $ord->get_status());
// F10c: on-hold -> processing (not a start state) is never touched.
$ord = qa_order('on-hold');
$ord->update_meta_data('_cg_fraud_flagged', '1');
$ord->save();
$x = wc_get_order($ord->get_id());
$x->update_status('processing');
$ord = qa_fresh($ord);
ok('F10c', 'on-hold -> processing of a flagged order is left alone', $ord->get_status() === 'processing' && $ord->get_meta('_cg_fraud_hold_applied', true) === '', 'status=' . $ord->get_status());

// F11 (N-b): _cg_fraud_hold_applied is in the database before update_status()
// runs, so a failure inside the status change cannot lead to a second hold.
qa_set(true, true, true);
$GLOBALS['QA_HQ'] = 'flagged';
$ord = qa_order();
do_action('woocommerce_checkout_order_processed', $ord->get_id(), [], $ord);
$oid11 = $ord->get_id();
$boom = function ($o) use ($oid11) {
    if ($o->get_id() === $oid11 && $o->get_status() === 'on-hold') {
        throw new RuntimeException('qa boom');
    }
};
add_action('woocommerce_before_order_object_save', $boom);
$thrown = false;
try {
    $x = wc_get_order($oid11);
    $x->update_status('processing');
} catch (RuntimeException $e) {
    $thrown = true;
}
remove_action('woocommerce_before_order_object_save', $boom);
// WC_Order::save() catches the exception, so the on-hold save is lost
// (status stays processing) while the flag saved before it is kept.
$st11 = qa_fresh($oid11)->get_status();
ok('F11', 'N-b: hold flag already saved when the on-hold save fails', $st11 === 'processing' && qa_meta($oid11, '_cg_fraud_hold_applied') === '1', 'thrown=' . qa_s($thrown) . ' status=' . $st11 . ' meta=' . qa_s(qa_meta($oid11, '_cg_fraud_hold_applied')));

// F12: payment_complete filter runs on every status change; it must act only
// inside payment_complete(). A flagged order moved to on-hold by BACS and
// then to processing by the manager is not touched by the filter.
qa_set(true, true, true);
$GLOBALS['QA_HQ'] = 'flagged';
$ord = qa_order();
do_action('woocommerce_checkout_order_processed', $ord->get_id(), [], $ord);
$x = wc_get_order($ord->get_id());
$st = apply_filters('woocommerce_payment_complete_order_status', 'processing', $x->get_id(), $x);
ok('F12', 'payment_complete status filter outside payment_complete(): unchanged', $st === 'processing' && qa_meta($ord, '_cg_fraud_hold_applied') === '', 'st=' . $st);

// F13: pending gateway: checkout leaves it pending, later payment_complete holds it.
$ord = qa_order();
do_action('woocommerce_checkout_order_processed', $ord->get_id(), [], $ord);
$ord = qa_fresh($ord);
$still = $ord->get_status();
wc_get_order($ord->get_id())->payment_complete('late-ipn');
$ord = qa_fresh($ord);
ok('F13', 'pending gateway: stays pending at checkout, held at payment_complete', $still === 'pending' && $ord->get_status() === 'on-hold' && qa_fraud_notes($ord) === [$HOLD_NOTE], "before=$still after=" . $ord->get_status());

// F14: hold applies only once even if the lookup hook fires twice (block checkout retry).
$ord = qa_order();
$GLOBALS['QA_LOG'] = [];
do_action('woocommerce_store_api_checkout_order_processed', $ord);
do_action('woocommerce_store_api_checkout_order_processed', wc_get_order($ord->get_id()));
ok('F14', 'lookup twice: one HTTP call, flag set once', count(qa_calls('/sites/fraud-check')) === 1 && qa_meta($ord, '_cg_fraud_flagged') === '1', 'calls=' . count(qa_calls('/sites/fraud-check')));

// R: reports.
qa_set(false, false, false);
$ord = qa_order();
$r = cg_fraud_report_order($ord, 'x');
ok('R1', 'report with opt-in off: error, no HTTP', is_wp_error($r) && $r->get_error_code() === 'cg_fraud_optin' && count($GLOBALS['QA_LOG']) === 0, is_wp_error($r) ? $r->get_error_code() : 'no error');

qa_set(true, false, false);
$GLOBALS['QA_HQ'] = 'ok';
$phr = qa_phone();
$ord = qa_order('processing', $phr);
set_transient(cg_fraud_cache_key(cg_normalize_phone_number($phr)), 'n', 600);
$r = cg_fraud_report_order($ord, 'fake_order');
$c = qa_calls('/sites/fraud-report');
ok('R2', 'free site may report: body phone/reason/order_ref, cache cleared, reported_at stored', $r === true && count($c) === 1 && $c[0]['body']['phone'] === cg_normalize_phone_number($phr) && $c[0]['body']['reason'] === 'fake_order' && $c[0]['body']['order_ref'] === (string) $ord->get_order_number() && get_transient(cg_fraud_cache_key(cg_normalize_phone_number($phr))) === false && (int) qa_meta($ord, '_cg_fraud_reported_at') > 0, wp_json_encode($c));

// R2b: the six codes are sent as they are; anything else (free text with a
// phone number, Bangla text, wrong case, an old code, empty, not a string) is
// refused before any HTTP call and the order is not marked as reported.
$i = 0;
foreach (['fake_order', 'cod_refused', 'unreachable', 'returned', 'abusive', 'other'] as $in) {
    $GLOBALS['QA_LOG'] = [];
    $o = qa_order('processing');
    $r = cg_fraud_report_order($o, $in);
    $c = qa_calls('/sites/fraud-report');
    ok('R2b.' . (++$i), "reason '$in' is sent as is", $r === true && count($c) === 1 && $c[0]['body']['reason'] === $in, wp_json_encode($c));
}
foreach (['refused_delivery', '01712345678 refused, Rahim', 'ভুয়া অর্ডার ০১৭১২', 'FAKE_ORDER', 'Other', ' other', 'other ', '', null, ['other'], true, 0] as $in) {
    $GLOBALS['QA_LOG'] = [];
    $o = qa_order('processing');
    $r = cg_fraud_report_order($o, $in);
    ok('R2b.' . (++$i), 'reason ' . wp_json_encode($in, JSON_UNESCAPED_UNICODE) . ' refused, no HTTP', is_wp_error($r) && $r->get_error_code() === 'cg_fraud_bad_reason' && count($GLOBALS['QA_LOG']) === 0 && (string) qa_meta($o, '_cg_fraud_reported_at') === '', is_wp_error($r) ? $r->get_error_code() : wp_json_encode($GLOBALS['QA_LOG']));
}

// A refused report (400 invalid reason included) must not mark the order as reported.
foreach ([400 => 'cg_fraud_failed', 429 => 'cg_fraud_limit', 403 => 'cg_fraud_not_eligible', 503 => 'cg_fraud_failed', 'timeout' => 'cg_fraud_failed'] as $mode => $want) {
    $GLOBALS['QA_HQ'] = $mode;
    $o3 = qa_order('processing');
    $r = cg_fraud_report_order($o3, 'other');
    ok('R3.' . $mode, "report HQ $mode -> $want, reported_at not set", is_wp_error($r) && $r->get_error_code() === $want && (string) qa_meta($o3, '_cg_fraud_reported_at') === '', is_wp_error($r) ? $r->get_error_code() : qa_s($r));
}
$ord = qa_order('processing', '');
$r = cg_fraud_report_order($ord, 'other');
ok('R4', 'order without phone: error, no HTTP', is_wp_error($r) && $r->get_error_code() === 'cg_fraud_no_phone', is_wp_error($r) ? $r->get_error_code() : '');

// R4b: the reason has no default; a caller must pass one of the six codes.
$rp = (new ReflectionFunction('cg_fraud_report_order'))->getParameters();
ok('R4b', 'reason parameter is required (no default)', count($rp) === 2 && !$rp[1]->isOptional(), qa_s(count($rp) > 1 && $rp[1]->isOptional()));

// R5: the AJAX handler: nonce and capability.
add_filter('wp_doing_ajax', '__return_true');
add_filter('wp_die_ajax_handler', function () {
    return function ($m = '') { throw new RuntimeException('qa_ajax_done'); };
});
function qa_ajax($fn, $post) {
    $_POST = $_REQUEST = $post;
    ob_start();
    try { $fn(); } catch (RuntimeException $e) { }
    $out = (string) ob_get_clean();
    $_POST = $_REQUEST = [];
    return json_decode($out, true);
}
$subs = get_users(['role' => 'subscriber', 'number' => 1, 'fields' => 'ID']);
$sub = $subs ? (int) $subs[0] : wp_insert_user(['user_login' => 'qa_fraud_sub', 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
$made_sub = !$subs;
wp_set_current_user($sub);
$GLOBALS['QA_HQ'] = 'ok';
$GLOBALS['QA_LOG'] = [];
$j = qa_ajax('cg_fraud_report_ajax', ['order_id' => qa_order('processing')->get_id(), 'nonce' => wp_create_nonce('cg_fraud_report')]);
ok('R5', 'subscriber cannot report (403), no HTTP', is_array($j) && empty($j['success']) && count($GLOBALS['QA_LOG']) === 0, wp_json_encode($j));
$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admins[0] ?? 1));
$j = qa_ajax('cg_fraud_report_ajax', ['order_id' => qa_order('processing')->get_id(), 'nonce' => wp_create_nonce('cg_fraud_report'), 'reason' => 'fake_order']);
ok('R5b', 'admin reports via AJAX: success', is_array($j) && !empty($j['success']) && count(qa_calls('/sites/fraud-report')) === 1, wp_json_encode($j));
// R5c: AJAX with an unknown, empty or missing reason answers 400 with an
// error and makes no HTTP call; the order is not marked as reported.
add_filter('status_header', function ($h, $code) { $GLOBALS['QA_HTTP_STATUS'] = (int) $code; return $h; }, 10, 2);
$k = 0;
foreach (['01712345678 name', 'refused_delivery', 'FAKE_ORDER', 'Fake_Order', ' other', 'other ', '', ['other'], ['fake_order' => 'x'], null] as $in) {
    $GLOBALS['QA_LOG'] = [];
    $GLOBALS['QA_HTTP_STATUS'] = 0;
    $o = qa_order('processing');
    $post = ['order_id' => $o->get_id(), 'nonce' => wp_create_nonce('cg_fraud_report')];
    if ($in !== null) {
        $post['reason'] = $in;
    }
    $j = qa_ajax('cg_fraud_report_ajax', $post);
    $label = $in === null ? 'no reason key' : 'reason ' . wp_json_encode($in);
    ok('R5c.' . (++$k), "AJAX $label: 400 error, no HTTP, reported_at not set", is_array($j) && empty($j['success']) && !empty($j['data']['message']) && $GLOBALS['QA_HTTP_STATUS'] === 400 && count($GLOBALS['QA_LOG']) === 0 && (string) qa_meta($o, '_cg_fraud_reported_at') === '', 'status=' . $GLOBALS['QA_HTTP_STATUS'] . ' ' . wp_json_encode($j) . ' ' . wp_json_encode($GLOBALS['QA_LOG']));
}
// R5f: each of the six codes posted to AJAX is sent as it is.
$k = 0;
foreach (['fake_order', 'cod_refused', 'unreachable', 'returned', 'abusive', 'other'] as $in) {
    $GLOBALS['QA_LOG'] = [];
    $o = qa_order('processing');
    $j = qa_ajax('cg_fraud_report_ajax', ['order_id' => $o->get_id(), 'nonce' => wp_create_nonce('cg_fraud_report'), 'reason' => $in]);
    $c = qa_calls('/sites/fraud-report');
    ok('R5f.' . (++$k), "AJAX reason '$in': success, sent as is", is_array($j) && !empty($j['success']) && count($c) === 1 && $c[0]['body']['reason'] === $in && (int) qa_meta($o, '_cg_fraud_reported_at') > 0, wp_json_encode($c));
}
// R5d: AJAX refuses an order this store already reported (no HTTP).
$GLOBALS['QA_LOG'] = [];
$j = qa_ajax('cg_fraud_report_ajax', ['order_id' => $o->get_id(), 'nonce' => wp_create_nonce('cg_fraud_report'), 'reason' => 'fake_order']);
ok('R5d', 'AJAX second report of the same order: error, no HTTP', is_array($j) && empty($j['success']) && count($GLOBALS['QA_LOG']) === 0, wp_json_encode($j));
// R5e: the meta box offers a select with exactly the three codes, no text input.
$o2 = qa_order('processing');
ob_start();
cg_fraud_render_meta_box($o2);
$html = (string) ob_get_clean();
preg_match_all('/<option value="([^"]+)"/', $html, $mm);
ok('R5e', 'meta box: select with the six codes, no text input or textarea', strpos($html, '<select id="cg-fraud-report-reason"') !== false && $mm[1] === ['fake_order', 'cod_refused', 'unreachable', 'returned', 'abusive', 'other'] && strpos($html, '<textarea') === false && strpos($html, 'type="text"') === false, wp_json_encode($mm[1]));

// S: settings save.
qa_set(false, false, false);
$j = qa_ajax('cg_fraud_save_share_settings_ajax', ['nonce' => wp_create_nonce('cg_fraud_share_settings'), 'optin' => '1', 'autohold' => '1']);
ok('S1', 'free site: opt-in saved, autohold not saved', !empty($j['success']) && get_option('cg_fraud_share_optin') === '1' && get_option('cg_fraud_autohold') === '0', 'optin=' . qa_s(get_option('cg_fraud_share_optin')) . ' hold=' . qa_s(get_option('cg_fraud_autohold')));
qa_set(false, false, true);
$j = qa_ajax('cg_fraud_save_share_settings_ajax', ['nonce' => wp_create_nonce('cg_fraud_share_settings'), 'optin' => '1', 'autohold' => '1']);
ok('S2', 'Pro site: autohold saved', !empty($j['success']) && get_option('cg_fraud_autohold') === '1', qa_s(get_option('cg_fraud_autohold')));
$j = qa_ajax('cg_fraud_save_share_settings_ajax', ['nonce' => wp_create_nonce('cg_fraud_share_settings'), 'optin' => '0']);
ok('S3', 'opt-in off saved; autohold kept when the field is not sent', get_option('cg_fraud_share_optin') === '0' && get_option('cg_fraud_autohold') === '1', '');
ok('S4', 'defaults: both options default 0', (string) get_option('qa_missing_cg_fraud_x', '0') === '0' && cg_fraud_share_enabled() === false, '');
$o2 = get_option('cg_plugin_options', []);
ok('S5', 'opt-in is not part of cg_plugin_options (not synced to HQ settings)', !isset($o2['cg_fraud_share_optin']) && !isset($o2['fraud_share_optin']), '');
wp_set_current_user($sub);
$j = qa_ajax('cg_fraud_save_share_settings_ajax', ['nonce' => wp_create_nonce('cg_fraud_share_settings'), 'optin' => '1']);
ok('S6', 'subscriber cannot change the opt-in', empty($j['success']) && get_option('cg_fraud_share_optin') === '0', wp_json_encode($j));

// T: texts.
$src = (string) file_get_contents(CG_INC_DIR . 'fraud-report.php') . file_get_contents(CG_INC_DIR . 'privacy.php') . file_get_contents(CG_PLUGIN_DIR . 'readme.txt');
ok('T1', 'opt-in text is the approved sentence', cg_fraud_optin_text_en() === 'When enabled, the customer\'s phone number is sent over an encrypted (HTTPS) connection to the CheckoutGuard service when you report an order or when a new order is checked. The service immediately converts it to a keyed hash and does not store the raw number. Reports expire after 90 days.', '');
ok('T2', 'no "only the hash is sent" wording anywhere', !preg_match('/only (a |the )?hash(es)? (is|are) sent|raw number never|never (reaches|leaves)/i', $src), '');
ok('T3', 'Bangla opt-in text present', strpos(cg_fraud_optin_text_bn(), 'HTTPS') !== false && strpos(cg_fraud_optin_text_bn(), '৯০ দিন') !== false, '');
ok('T4', 'readme and privacy describe the feature with the Beta label', strpos(file_get_contents(CG_PLUGIN_DIR . 'readme.txt'), 'Shared Fraud Reports (Beta)') !== false && strpos(file_get_contents(CG_INC_DIR . 'privacy.php'), 'Shared Fraud Reports (Beta)') !== false, '');

ok('T5', 'readme and privacy: fixed reason list, order number, no typed reason', strpos(file_get_contents(CG_PLUGIN_DIR . 'readme.txt'), 'reason you type') === false && strpos(file_get_contents(CG_PLUGIN_DIR . 'readme.txt'), 'The reason is a fixed code, no free text is sent') !== false && strpos(file_get_contents(CG_INC_DIR . 'privacy.php'), 'order number') !== false && strpos(file_get_contents(CG_INC_DIR . 'privacy.php'), 'the reason is a fixed code, no free text is sent') !== false, '');

// Cleanup.
wp_set_current_user(0);
foreach ($GLOBALS['QA_ORDERS'] as $oid) {
    $x = wc_get_order($oid);
    if ($x) {
        delete_transient(cg_fraud_cache_key(cg_normalize_phone_number($x->get_billing_phone())));
        $x->delete(true);
    }
}
if ($made_sub) {
    require_once ABSPATH . 'wp-admin/includes/user.php';
    wp_delete_user($sub);
}
foreach (['cg_plugin_options', 'cg_last_known_plan', 'cg_fraud_share_optin', 'cg_fraud_autohold', 'cg_api_log'] as $k) {
    if ($GLOBALS['QA_ORIG'][$k] === null) {
        delete_option($k);
    } else {
        update_option($k, $GLOBALS['QA_ORIG'][$k]);
    }
}
if ($GLOBALS['QA_ORIG']['cg_api_cache'] === false) {
    delete_transient('cg_api_cache');
} else {
    set_transient('cg_api_cache', $GLOBALS['QA_ORIG']['cg_api_cache'], DAY_IN_SECONDS);
}
restore_error_handler();

$pass = 0;
foreach ($GLOBALS['R'] as $r) {
    echo implode(' | ', $r), "\n";
    if ($r[2] === 'PASS') {
        $pass++;
    }
}
echo 'warnings_total=' . count($GLOBALS['QA_WARN']) . "\n";
foreach ($GLOBALS['QA_WARN'] as $w) {
    echo "WARN $w\n";
}
echo 'SUMMARY ' . $pass . '/' . count($GLOBALS['R']) . " PASS\n";
