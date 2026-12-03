<?php
/**
 * P2: an incomplete-checkout row gives usage back only when its increment
 * was counted by HQ. On dev 53bb888 the save handler inserts the row and
 * calls /sites/increment-usage without looking at the answer, so a row whose
 * increment HQ refused (429, any non-2xx, HQ down) is kept, and the order
 * cleanup, the Recover button and the manual invoice later send a decrement
 * for it: HQ usage goes below what was really counted.
 * Rule: cg_incomplete_checkouts.usage_counted is 1 only after a 2xx answer to
 * the increment; cleanup, Recover and manual invoice decrement only rows
 * with usage_counted = 1. Rows from before the column (NULL or the column
 * default) count as 1, the 1.5.0 behaviour. The local usage copy goes up
 * only after a 2xx answer.
 *
 * Run on a local test site with WooCommerce only (never production):
 *   wp eval-file tests/qa/incomplete-usage-counted-tests.php
 * HTTP is answered by a pre_http_request filter in this process; nothing
 * leaves the machine. Rows, orders, products, options and cron events made
 * here are removed.
 *
 * The usage_counted column is not removed. Loading the plugin at schema
 * 1.5.1 migrates the site (init), so after a run here the table keeps the
 * column and cg_db_version is 1.5.1. Code without this change then passes
 * C0 and C3 on that database. To repeat a red run on 1.5.0 code, start from
 * a 1.5.0 database: drop usage_counted from cg_incomplete_checkouts and set
 * cg_db_version back to 1.5.0 on the local test site.
 */
if (!defined('ABSPATH')) {
    exit;
}
if (!defined('CG_USAGE_DECREMENT_HOOK')) {
    define('CG_USAGE_DECREMENT_HOOK', 'cg_send_usage_decrements');
}
global $wpdb;
$GLOBALS['QA_T'] = $wpdb->prefix . 'cg_incomplete_checkouts';
$GLOBALS['QA_ORIG'] = ['cg_plugin_options' => get_option('cg_plugin_options', null), 'cg_api_cache' => get_transient('cg_api_cache'), 'cg_db_version' => get_option('cg_db_version', null)];
$GLOBALS['QA_LOG'] = [];
// Answer per path: an HTTP code, or 'down' for a connection error.
$GLOBALS['QA_INC'] = 200;
add_filter('pre_http_request', function ($pre, $args, $url) {
    $path = preg_replace('#^.*?/api/v1#', '', (string) parse_url($url, PHP_URL_PATH));
    $body = json_decode((string) ($args['body'] ?? ''), true);
    $GLOBALS['QA_LOG'][] = $path . ':' . (is_array($body) ? (string) ($body['action_type'] ?? '') : '');
    $code = $path === '/sites/increment-usage' ? $GLOBALS['QA_INC'] : 200;
    // Runs once while the increment request is in flight (C14).
    if ($path === '/sites/increment-usage' && !empty($GLOBALS['QA_DURING_INC'])) {
        $during = $GLOBALS['QA_DURING_INC'];
        $GLOBALS['QA_DURING_INC'] = null;
        $during();
    }
    if ($code === 'down') {
        return new WP_Error('http_request_failed', 'cURL error 7: Failed to connect');
    }
    $b = $code >= 300 ? '{"error":"qa_limit","message":"qa refused"}' : '{"status":"success"}';
    return ['headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary([]), 'body' => $b, 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
}, PHP_INT_MAX, 3);
$GLOBALS['QA_WARN'] = [];
set_error_handler(function ($no, $str, $file, $line) {
    if (strpos($file, 'checkoutguard') !== false) {
        $GLOBALS['QA_WARN'][] = "$str @ " . basename($file) . ":$line";
    }
    return false;
});
class QA_UC_Die extends Exception {}
add_filter('wp_doing_ajax', '__return_true', PHP_INT_MAX);
add_filter('wp_die_ajax_handler', function () {
    return function ($msg = '') {
        throw new QA_UC_Die(is_string($msg) ? $msg : '');
    };
}, PHP_INT_MAX);
$o = is_array($GLOBALS['QA_ORIG']['cg_plugin_options']) ? $GLOBALS['QA_ORIG']['cg_plugin_options'] : [];
$o['api_key'] = 'qa-uc-key';
$o['enable_checkout_tracking'] = true;
update_option('cg_plugin_options', $o);
$GLOBALS['QA_TAG'] = 'qauc' . wp_rand(10000, 99999);
$GLOBALS['QA_ORDERS'] = [];
$GLOBALS['QA_PRODUCTS'] = [];

function qa_events() {
    $out = [];
    foreach ((array) _get_cron_array() as $ts => $hooks) {
        foreach ((array) ($hooks[CG_USAGE_DECREMENT_HOOK] ?? []) as $ev) {
            $out[] = ['ts' => (int) $ts, 'args' => $ev['args']];
        }
    }
    return $out;
}
function qa_queued() {
    $n = 0;
    foreach (qa_events() as $e) {
        $n += (int) ($e['args'][1] ?? 0);
    }
    return $n;
}
function qa_reset($inc = 200) {
    foreach (qa_events() as $e) {
        wp_unschedule_event($e['ts'], CG_USAGE_DECREMENT_HOOK, $e['args']);
    }
    set_transient('cg_api_cache', ['usage' => ['checkouts' => 10, 'contact_reveals' => 0], 'limits' => ['checkouts' => 100, 'contact_reveals' => 0]], DAY_IN_SECONDS);
    $GLOBALS['QA_LOG'] = [];
    $GLOBALS['QA_INC'] = $inc;
}
function qa_usage() {
    $c = get_transient('cg_api_cache');
    return (int) ($c['usage']['checkouts'] ?? -1);
}
function qa_dec_calls() {
    return count(array_filter($GLOBALS['QA_LOG'], function ($p) { return $p === '/sites/decrement-usage:checkouts'; }));
}
function qa_has_col() {
    global $wpdb;
    return !empty($wpdb->get_results("SHOW COLUMNS FROM {$GLOBALS['QA_T']} LIKE 'usage_counted'"));
}
function qa_cust($sfx) {
    return ['fp' => $GLOBALS['QA_TAG'] . "fp$sfx", 'phone' => '017' . wp_rand(10000000, 99999999), 'email' => $GLOBALS['QA_TAG'] . "$sfx@example.test"];
}
function qa_session(array $c) {
    if (function_exists('WC') && WC() && !WC()->session && function_exists('wc_load_cart')) {
        wc_load_cart();
    }
    if (function_exists('WC') && WC() && WC()->session) {
        $p = new ReflectionProperty(get_class(WC()->session), '_customer_id');
        $p->setAccessible(true);
        $p->setValue(WC()->session, 't_' . $c['fp']);
    }
}
// One tracker save for a new customer: returns the new row (array) or null.
function qa_save(array $c) {
    global $wpdb;
    $_POST = [
        'action' => 'cg_save_checkout_data',
        'nonce' => wp_create_nonce('cg_save_checkout_data_nonce'),
        'billing_first_name' => 'QA',
        'billing_phone' => $c['phone'],
        'billing_email' => $c['email'],
        'device_fingerprint' => $c['fp'],
    ];
    $_REQUEST = $_POST;
    unset($_COOKIE['cg_device_fp']);
    qa_session($c);
    ob_start();
    try {
        cg_handle_save_checkout_data();
    } catch (QA_UC_Die $e) {
    }
    ob_end_clean();
    $_POST = $_REQUEST = [];
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$GLOBALS['QA_T']} WHERE device_fingerprint = %s ORDER BY id DESC LIMIT 1", $c['fp']), ARRAY_A);
}
function qa_counted($row) {
    return is_array($row) && array_key_exists('usage_counted', $row) ? $row['usage_counted'] : 'no-column';
}
// A row written the way 1.5.0 wrote it (no usage_counted value).
function qa_legacy_row(array $c, $cart = '[]') {
    global $wpdb;
    $wpdb->insert($GLOBALS['QA_T'], ['session_id' => 't_' . $c['fp'], 'email' => $c['email'], 'phone' => cg_normalize_phone_number($c['phone']), 'first_name' => 'QA', 'device_fingerprint' => $c['fp'], 'status' => 'incomplete', 'cart_details' => $cart]);
    return (int) $wpdb->insert_id;
}
function qa_order($email, $via = '') {
    // The WC session of the last tracker save must not match the order.
    qa_session(['fp' => $GLOBALS['QA_TAG'] . 'nosession']);
    $order = wc_create_order();
    $order->set_billing_email($email);
    if ($via !== '') {
        $order->set_created_via($via);
    }
    $order->save();
    $order = wc_get_order($order->get_id());
    $order->delete_meta_data('_cg_incomplete_cleaned');
    $order->save_meta_data();
    $GLOBALS['QA_ORDERS'][] = $order->get_id();
    return $order->get_id();
}
function qa_rows_of($email) {
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$GLOBALS['QA_T']} WHERE email = %s AND status <> 'recovered'", $email));
}
function qa_product() {
    $p = new WC_Product_Simple();
    $p->set_name('QA usage counted'); $p->set_regular_price('100'); $p->set_status('publish');
    $id = $p->save();
    $GLOBALS['QA_PRODUCTS'][] = $id;
    return $id;
}
function qa_set_cart($row_id, $pid) {
    global $wpdb;
    $wpdb->update($GLOBALS['QA_T'], ['cart_details' => wp_json_encode([['product_id' => $pid, 'variation_id' => 0, 'quantity' => 1, 'name' => 'QA usage counted', 'line_total' => 100]]), 'cart_value' => 100], ['id' => $row_id]);
}
$GLOBALS['R'] = [];
function ok($id, $name, $pass, $detail) { $GLOBALS['R'][] = [$id, $name, $pass ? 'PASS' : 'FAIL', $detail]; }

// C0: the column exists, and a migration from an older schema adds it.
ok('C0', 'cg_incomplete_checkouts has usage_counted', qa_has_col(), 'column=' . (qa_has_col() ? 'yes' : 'no'));

// C1: increment refused (429): row saved, usage_counted = 0, local copy unchanged.
qa_reset(429);
$c1 = qa_cust('a');
$r1 = qa_save($c1);
ok('C1', 'increment 429: row kept, usage_counted=0, local usage unchanged', is_array($r1) && qa_counted($r1) === '0' && qa_usage() === 10, 'counted=' . var_export(qa_counted($r1), true) . ' usage=' . qa_usage() . ' log=' . implode(',', $GLOBALS['QA_LOG']));
// C2: HQ down: same.
qa_reset('down');
$c2 = qa_cust('b');
$r2 = qa_save($c2);
ok('C2', 'increment HQ down: row kept, usage_counted=0, local usage unchanged', is_array($r2) && qa_counted($r2) === '0' && qa_usage() === 10, 'counted=' . var_export(qa_counted($r2), true) . ' usage=' . qa_usage());
// C3: increment 200: usage_counted = 1, local copy +1.
qa_reset(200);
$c3 = qa_cust('c');
$r3 = qa_save($c3);
ok('C3', 'increment 200: usage_counted=1, local usage +1', is_array($r3) && qa_counted($r3) === '1' && qa_usage() === 11, 'counted=' . var_export(qa_counted($r3), true) . ' usage=' . qa_usage());

// C4: order cleanup, only an uncounted row: row deleted, no decrement queued.
qa_reset(429);
$c4 = qa_cust('d');
qa_save($c4);
qa_reset(200);
$o4 = qa_order($c4['email']);
cg_delete_incomplete_checkout_on_order_completion($o4);
ok('C4', 'order cleanup, uncounted row: deleted, 0 decrements queued, local usage unchanged', qa_rows_of($c4['email']) === 0 && qa_queued() === 0 && qa_usage() === 10, 'rows=' . qa_rows_of($c4['email']) . ' queued=' . qa_queued() . ' usage=' . qa_usage());
// C5: one counted and one uncounted row for the same customer: 1 decrement.
qa_reset(200);
$c5 = qa_cust('e');
qa_save($c5);
$c5b = $c5; $c5b['fp'] .= 'x'; $c5b['phone'] = '017' . wp_rand(10000000, 99999999);
$GLOBALS['QA_INC'] = 429;
qa_save($c5b);
qa_reset(200);
$o5 = qa_order($c5['email']);
cg_delete_incomplete_checkout_on_order_completion($o5);
ok('C5', 'order cleanup, 1 counted + 1 uncounted row: both deleted, 1 decrement queued', qa_rows_of($c5['email']) === 0 && qa_queued() === 1 && qa_usage() === 9, 'rows=' . qa_rows_of($c5['email']) . ' queued=' . qa_queued() . ' usage=' . qa_usage());
// C6: a row from before the column (no value written): counted, 1 decrement.
qa_reset(200);
$c6 = qa_cust('f');
qa_legacy_row($c6);
$o6 = qa_order($c6['email']);
cg_delete_incomplete_checkout_on_order_completion($o6);
ok('C6', 'order cleanup, row written without usage_counted: counted, 1 decrement queued', qa_rows_of($c6['email']) === 0 && qa_queued() === 1, 'rows=' . qa_rows_of($c6['email']) . ' queued=' . qa_queued());

// C7: Recover on an uncounted row: order created, no decrement at all.
$pid = qa_product();
qa_reset(429);
$c7 = qa_cust('g');
$r7 = qa_save($c7);
qa_set_cart((int) $r7['id'], $pid);
qa_reset(200);
qa_session(['fp' => $GLOBALS['QA_TAG'] . 'nosession']);
$res7 = cg_recover_order_from_entry((int) $r7['id']);
if (!empty($res7['data']['order_id'])) { $GLOBALS['QA_ORDERS'][] = (int) $res7['data']['order_id']; }
ok('C7', 'Recover, uncounted row: order created, 0 decrement calls, 0 queued', !empty($res7['success']) && qa_dec_calls() === 0 && qa_queued() === 0, 'success=' . var_export($res7['success'] ?? null, true) . ' calls=' . qa_dec_calls() . ' queued=' . qa_queued());
// C8: Recover on a counted row: exactly 1 decrement.
qa_reset(200);
$c8 = qa_cust('h');
$r8 = qa_save($c8);
qa_set_cart((int) $r8['id'], $pid);
qa_reset(200);
qa_session(['fp' => $GLOBALS['QA_TAG'] . 'nosession']);
$res8 = cg_recover_order_from_entry((int) $r8['id']);
if (!empty($res8['data']['order_id'])) { $GLOBALS['QA_ORDERS'][] = (int) $res8['data']['order_id']; }
ok('C8', 'Recover, counted row: order created, 1 decrement in all', !empty($res8['success']) && qa_dec_calls() + qa_queued() === 1, 'success=' . var_export($res8['success'] ?? null, true) . ' calls=' . qa_dec_calls() . ' queued=' . qa_queued());

// C9: manual invoice keeps the newest row as recovered: uncounted -> no decrement.
qa_reset(429);
$c9 = qa_cust('i');
qa_save($c9);
qa_reset(200);
$o9 = qa_order($c9['email'], 'cg-manual-invoice');
cg_delete_incomplete_checkout_on_order_completion($o9);
ok('C9', 'manual invoice, uncounted row kept as recovered: 0 decrement calls, 0 queued', qa_dec_calls() === 0 && qa_queued() === 0, 'calls=' . qa_dec_calls() . ' queued=' . qa_queued());
// C10: manual invoice, counted row: 1 decrement.
qa_reset(200);
$c10 = qa_cust('j');
qa_save($c10);
qa_reset(200);
$o10 = qa_order($c10['email'], 'cg-manual-invoice');
cg_delete_incomplete_checkout_on_order_completion($o10);
ok('C10', 'manual invoice, counted row kept as recovered: 1 decrement in all', qa_dec_calls() + qa_queued() === 1, 'calls=' . qa_dec_calls() . ' queued=' . qa_queued());

// C14: the order is placed while the increment is in flight: the cleanup
// removes the still-uncounted row without a decrement, then HQ answers 2xx.
// HQ counted a row that no longer exists, so one decrement is queued and the
// local copy ends where it started.
qa_reset(200);
$c14 = qa_cust('n');
$GLOBALS['QA_DURING_INC'] = function () use ($c14) {
    $o14 = qa_order($c14['email']);
    cg_delete_incomplete_checkout_on_order_completion($o14);
    qa_session($c14);
};
$r14 = qa_save($c14);
$GLOBALS['QA_DURING_INC'] = null;
ok('C14', 'order placed during the increment: row gone, HQ 2xx, 1 decrement queued, local usage unchanged', $r14 === null && qa_rows_of($c14['email']) === 0 && qa_queued() === 1 && qa_usage() === 10, 'row=' . ($r14 === null ? 'gone' : 'kept') . ' queued=' . qa_queued() . ' usage=' . qa_usage() . ' calls=' . qa_dec_calls());
// C15: the update changes 0 rows but the row is still there (already marked
// counted by another request): HQ keeps the count, no decrement.
qa_reset(200);
$c15 = qa_cust('o');
$GLOBALS['QA_DURING_INC'] = function () use ($c15) {
    global $wpdb;
    $wpdb->query($wpdb->prepare("UPDATE {$GLOBALS['QA_T']} SET usage_counted = 1 WHERE device_fingerprint = %s", $c15['fp']));
};
$r15 = qa_save($c15);
$GLOBALS['QA_DURING_INC'] = null;
ok('C15', 'row already marked counted during the increment: row kept, 0 decrements queued', is_array($r15) && qa_counted($r15) === '1' && qa_queued() === 0 && qa_usage() === 11, 'counted=' . var_export(qa_counted($r15), true) . ' queued=' . qa_queued() . ' usage=' . qa_usage());

// C11: migration from 1.5.0 adds the column with existing rows counted.
if (defined('CG_DB_SCHEMA_VERSION') && version_compare(CG_DB_SCHEMA_VERSION, '1.5.0', '>')) {
    $c11 = qa_cust('k');
    if (qa_has_col()) {
        $wpdb->query("ALTER TABLE {$GLOBALS['QA_T']} DROP COLUMN usage_counted");
    }
    $id11 = qa_legacy_row($c11);
    // C12: before the migration (no column): Recover still gives usage back.
    if (function_exists('cg_checkouts_has_usage_counted')) { cg_checkouts_has_usage_counted(true); }
    $c12 = qa_cust('l');
    $id12 = qa_legacy_row($c12);
    qa_set_cart($id12, $pid);
    qa_reset(200);
    qa_session(['fp' => $GLOBALS['QA_TAG'] . 'nosession']);
    $w12 = count($GLOBALS['QA_WARN']);
    $res12 = cg_recover_order_from_entry($id12);
    if (!empty($res12['data']['order_id'])) { $GLOBALS['QA_ORDERS'][] = (int) $res12['data']['order_id']; }
    ok('C12', 'no column yet (before migration): Recover gives 1 use back, no warning', !empty($res12['success']) && qa_dec_calls() + qa_queued() === 1 && count($GLOBALS['QA_WARN']) === $w12, 'success=' . var_export($res12['success'] ?? null, true) . ' calls=' . qa_dec_calls() . ' queued=' . qa_queued() . ' warn=' . (count($GLOBALS['QA_WARN']) - $w12));
    update_option('cg_db_version', '1.5.0');
    delete_transient('cg_migration_retry_pause');
    if (function_exists('cg_checkouts_has_usage_counted')) { cg_checkouts_has_usage_counted(true); }
    cg_maybe_run_migrations();
    $v11 = $wpdb->get_var($wpdb->prepare("SELECT usage_counted FROM {$GLOBALS['QA_T']} WHERE id = %d", $id11));
    // C13: a row with usage_counted NULL counts (1.5.0 behaviour).
    $c13 = qa_cust('m');
    $id13 = qa_legacy_row($c13);
    $wpdb->query($wpdb->prepare("UPDATE {$GLOBALS['QA_T']} SET usage_counted = NULL WHERE id = %d", $id13));
    qa_set_cart($id13, $pid);
    qa_reset(200);
    qa_session(['fp' => $GLOBALS['QA_TAG'] . 'nosession']);
    $res13 = cg_recover_order_from_entry($id13);
    if (!empty($res13['data']['order_id'])) { $GLOBALS['QA_ORDERS'][] = (int) $res13['data']['order_id']; }
    ok('C13', 'usage_counted NULL: Recover gives 1 use back', !empty($res13['success']) && qa_dec_calls() + qa_queued() === 1, 'success=' . var_export($res13['success'] ?? null, true) . ' calls=' . qa_dec_calls() . ' queued=' . qa_queued());
    ok('C11', 'migration from 1.5.0: column added, existing row counted (1), db version bumped', qa_has_col() && $v11 === '1' && get_option('cg_db_version') === CG_DB_SCHEMA_VERSION, 'column=' . (qa_has_col() ? 'yes' : 'no') . ' value=' . var_export($v11, true) . ' ver=' . get_option('cg_db_version'));
} else {
    ok('C12', 'no column yet (before migration): Recover gives 1 use back, no warning', false, 'needs a schema above 1.5.0');
    ok('C13', 'usage_counted NULL: Recover gives 1 use back', false, 'needs a schema above 1.5.0');
    ok('C11', 'migration from 1.5.0: column added, existing row counted (1), db version bumped', false, 'CG_DB_SCHEMA_VERSION not above 1.5.0: ' . (defined('CG_DB_SCHEMA_VERSION') ? CG_DB_SCHEMA_VERSION : 'undefined'));
}
ok('W', 'no PHP warnings from the plugin', count($GLOBALS['QA_WARN']) === 0, implode(' ; ', array_slice($GLOBALS['QA_WARN'], 0, 3)));

// cleanup
qa_reset(200);
$wpdb->query($wpdb->prepare("DELETE FROM {$GLOBALS['QA_T']} WHERE device_fingerprint LIKE %s OR email LIKE %s", $wpdb->esc_like($GLOBALS['QA_TAG']) . '%', $wpdb->esc_like($GLOBALS['QA_TAG']) . '%'));
foreach ($GLOBALS['QA_ORDERS'] as $id) {
    $ord = wc_get_order($id);
    if ($ord) {
        $ord->delete(true);
    }
}
foreach ($GLOBALS['QA_PRODUCTS'] as $id) {
    $p = wc_get_product($id);
    if ($p) {
        $p->delete(true);
    }
}
foreach ((array) _get_cron_array() as $ts => $hooks) {
    foreach ((array) ($hooks[CG_USAGE_DECREMENT_HOOK] ?? []) as $ev) {
        wp_unschedule_event($ts, CG_USAGE_DECREMENT_HOOK, $ev['args']);
    }
}
foreach (['cg_plugin_options', 'cg_db_version'] as $k) {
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
