<?php
/**
 * P1: the "Checkout tracking" setting (enable_checkout_tracking) is honoured
 * by the incomplete-checkout save handler. On dev 6df8b47 the flag is only
 * read by the settings page: cg_handle_save_checkout_data() ignores it, so
 * with tracking turned off a row is still written and HQ still gets
 * /sites/increment-usage.
 * Rule: when the option holds an explicit false (false, 0, "0", ""), the
 * handler answers 200 {skipped: true} without touching the table and without
 * any HTTP call. A missing key means on. The tracker script is still loaded
 * (it also adds the device fingerprint field and runs the staff live ratio
 * lookup) and gets tracking_enabled; the live ratio endpoint keeps working.
 * The browser side is covered by tests/js/tracker-tracking-flag-tests.js.
 *
 * Run on a local test site with WooCommerce only (never production):
 *   wp eval-file tests/qa/checkout-tracking-flag-tests.php
 * HTTP is answered by a pre_http_request filter in this process; nothing
 * leaves the machine. Rows and options made here are removed. Placeholder
 * values only.
 */
if (!defined('ABSPATH')) {
    exit;
}
global $wpdb;
$GLOBALS['QA_T'] = $wpdb->prefix . 'cg_incomplete_checkouts';
$GLOBALS['QA_LRC'] = 'cg_lrc_' . md5('127.0.0.1');
$GLOBALS['QA_ORIG'] = ['cg_plugin_options' => get_option('cg_plugin_options', null), 'cg_api_cache' => get_transient('cg_api_cache'), 'lrc' => get_transient($GLOBALS['QA_LRC']), 'status' => get_option('cg_license_status', null)];
$GLOBALS['QA_WAIT'] = get_transient(CG_COURIER_TIMEOUT_WAIT_TRANSIENT);
// Options the registration path (A block) may change or delete.
$GLOBALS['QA_OPTS'] = [];
foreach ([CG_REGISTER_GATE_OPTION, CG_REGISTER_MANUAL_GATE_OPTION, CG_REGISTER_ALREADY_REGISTERED_OPTION, 'cg_status_next_allowed_at'] as $k) {
    $GLOBALS['QA_OPTS'][$k] = get_option($k, null);
}
register_shutdown_function(function () {
    qa_restore();
});
$GLOBALS['QA_USER_ORIG'] = get_current_user_id();
$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
$GLOBALS['QA_ADMIN'] = (int) ($admins[0] ?? 1);
$GLOBALS['QA_LOG'] = [];
$GLOBALS['QA_PUSH'] = [];
add_filter('pre_http_request', function ($pre, $args, $url) {
    $GLOBALS['QA_LOG'][] = preg_replace('#^.*?/api/v1#', '', (string) parse_url($url, PHP_URL_PATH));
    if (strpos($url, '/sites/settings') !== false) {
        $GLOBALS['QA_PUSH'][] = json_decode((string) ($args['body'] ?? ''), true);
    }
    // Courier lookups get a 422: an error, so nothing is cached for the
    // placeholder number, and a 4xx starts no site-wide courier wait.
    $code = strpos($url, 'courier') !== false ? 422 : 200;
    $ok = strpos($url, '/sites/register') !== false ? '{"status":"success","api_key":"qa-tf-key-reg"}' : '{"status":"success"}';
    return ['headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary([]), 'body' => $code === 200 ? $ok : '{"error":"qa down"}', 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
}, PHP_INT_MAX, 3);
$GLOBALS['QA_WARN'] = [];
// The plugin dir may be a symlink; PHP reports the real path of each file.
$GLOBALS['QA_PLUGIN_REAL'] = (string) realpath(WP_PLUGIN_DIR . '/checkoutguard');
set_error_handler(function ($no, $str, $file, $line) {
    if (strpos($file, 'checkoutguard') !== false || ($GLOBALS['QA_PLUGIN_REAL'] !== '' && strpos($file, $GLOBALS['QA_PLUGIN_REAL'] . '/') === 0)) {
        $GLOBALS['QA_WARN'][] = "$str @ " . basename($file) . ":$line";
    }
    return false;
});
class QA_TF_Die extends Exception {}
add_filter('wp_doing_ajax', '__return_true', PHP_INT_MAX);
add_filter('wp_die_ajax_handler', function () {
    return function ($msg = '') {
        throw new QA_TF_Die(is_string($msg) ? $msg : '');
    };
}, PHP_INT_MAX);
$GLOBALS['QA_TAG'] = 'qatf' . wp_rand(10000, 99999);

function qa_set_flag($value, $extra = []) {
    $o = is_array($GLOBALS['QA_ORIG']['cg_plugin_options']) ? $GLOBALS['QA_ORIG']['cg_plugin_options'] : [];
    $o['api_key'] = 'qa-tf-key';
    if ($value === 'absent') {
        unset($o['enable_checkout_tracking']);
    } else {
        $o['enable_checkout_tracking'] = $value;
    }
    $o = array_merge($o, $extra);
    update_option('cg_plugin_options', $o);
    // A fresh, allowing plan cache, so a save is limited by the flag only.
    set_transient('cg_api_cache', ['status' => 'active', 'plan_slug' => 'qa', 'limits' => ['checkouts' => -1], 'usage' => ['checkouts' => 0], 'settings' => []], DAY_IN_SECONDS);
    update_option('cg_license_status', 'active');
}
function qa_rows() {
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$GLOBALS['QA_T']} WHERE device_fingerprint LIKE %s", $GLOBALS['QA_TAG'] . '%'));
}
// One guest save with placeholder values; returns the decoded JSON answer.
function qa_save($i) {
    wp_set_current_user(0);
    $_POST = $_REQUEST = [
        'nonce' => wp_create_nonce('cg_save_checkout_data_nonce'),
        'device_fingerprint' => $GLOBALS['QA_TAG'] . 'n' . $i,
        'billing_first_name' => 'QA',
        'billing_phone' => '0170000000' . $i,
        'billing_email' => 'qa-tf-' . $i . '@example.invalid',
    ];
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $GLOBALS['QA_LOG'] = [];
    ob_start();
    try {
        cg_handle_save_checkout_data();
    } catch (QA_TF_Die $e) {
    }
    $raw = (string) ob_get_clean();
    $_POST = $_REQUEST = [];
    return json_decode($raw, true);
}
$GLOBALS['R'] = [];
function ok($id, $name, $pass, $detail) { $GLOBALS['R'][] = [$id, $name, $pass ? 'PASS' : 'FAIL', $detail]; }

// H: which stored values mean "off". Only false, 0, "0" and "" do; a missing
// key or null means on. "0.0" is on too: the match is strict, not PHP's
// loose ==.
$cases = [['false', false, false], ['0', 0, false], ['"0"', '0', false], ['""', '', false], ['missing', 'absent', true], ['null', null, true], ['true', true, true], ['1', 1, true], ['"1"', '1', true], ['"0.0"', '0.0', true]];
// Before the fix the helper does not exist: report FAIL instead of a fatal.
function qa_helper($options = null) {
    return function_exists('cg_is_checkout_tracking_enabled') ? cg_is_checkout_tracking_enabled($options) : 'missing helper';
}
$bad = [];
foreach ($cases as $c) {
    qa_set_flag($c[1]);
    if (qa_helper() !== $c[2]) {
        $bad[] = $c[0];
    }
}
ok('H1', 'helper: false/0/"0"/"" off; missing/null/true/1/"1"/"0.0" on', $bad === [], 'wrong for: ' . implode(',', $bad));
ok('H2', 'helper: options passed in are used, not the database', qa_helper(['enable_checkout_tracking' => '0']) === false && qa_helper([]) === true && qa_helper('') === true, '');

// F1: tracking explicitly off -> no row, no HQ call, 200 {skipped: true}.
qa_set_flag(false);
$before = qa_rows();
$j = qa_save(1);
ok('F1', 'flag false: save writes no row, sends no HQ request, answers success + skipped', qa_rows() === $before && $GLOBALS['QA_LOG'] === [] && !empty($j['success']) && ($j['data']['skipped'] ?? null) === true, 'rows=' . (qa_rows() - $before) . ' http=' . json_encode($GLOBALS['QA_LOG']) . ' answer=' . json_encode($j));

// F2: a second save for the same visitor while off -> still nothing.
$j = qa_save(1);
ok('F2', 'flag false: repeated save stays a no-op', qa_rows() === $before && $GLOBALS['QA_LOG'] === [], 'rows=' . (qa_rows() - $before) . ' http=' . json_encode($GLOBALS['QA_LOG']));

// F2b: each explicit-false form stops the save.
$bad = [];
foreach ([['0', 0], ['"0"', '0'], ['""', '']] as $k => $c) {
    qa_set_flag($c[1]);
    $j = qa_save(10 + $k);
    if (qa_rows() !== $before || $GLOBALS['QA_LOG'] !== [] || ($j['data']['skipped'] ?? null) !== true) {
        $bad[] = $c[0];
    }
}
ok('F2b', 'flag 0 / "0" / "": save skipped too', $bad === [], 'wrong for: ' . implode(',', $bad));

// F4: key missing -> on, the save is stored.
qa_set_flag('absent');
$j = qa_save(4);
ok('F4', 'flag missing: save is stored (tracking on by default)', qa_rows() >= 1 && !empty($j['success']) && !empty($j['data']['record_id']) && empty($j['data']['skipped']), 'rows=' . qa_rows() . ' answer=' . json_encode($j));
$wpdb->query($wpdb->prepare("DELETE FROM {$GLOBALS['QA_T']} WHERE device_fingerprint LIKE %s", $GLOBALS['QA_TAG'] . '%'));

// E: the tracker script is loaded either way and carries tracking_enabled.
add_filter('cg_is_checkout_context', '__return_true', PHP_INT_MAX);
function qa_enqueue_params() {
    wp_dequeue_script('cg-checkout-tracker');
    wp_deregister_script('cg-checkout-tracker');
    cg_enqueue_checkout_assets();
    $data = (string) wp_scripts()->get_data('cg-checkout-tracker', 'data');
    $enq = wp_script_is('cg-checkout-tracker', 'enqueued');
    return [$enq, preg_match('/"tracking_enabled":"([^"]*)"/', $data, $m) ? $m[1] : null];
}
qa_set_flag(false);
list($enq, $te) = qa_enqueue_params();
ok('E1', 'flag false: tracker.js still enqueued, tracking_enabled ""', $enq && $te === '', 'enqueued=' . var_export($enq, true) . ' tracking_enabled=' . var_export($te, true));
qa_set_flag('absent');
list($enq, $te) = qa_enqueue_params();
ok('E2', 'flag missing: tracker.js enqueued, tracking_enabled "1"', $enq && $te === '1', 'enqueued=' . var_export($enq, true) . ' tracking_enabled=' . var_export($te, true));
remove_filter('cg_is_checkout_context', '__return_true', PHP_INT_MAX);
wp_dequeue_script('cg-checkout-tracker');

// S: the settings page shows what the runtime does: a missing key renders
// the toggle checked (saving the page unchanged keeps tracking on).
function qa_toggle_checked($render) {
    ob_start();
    $render();
    $html = (string) ob_get_clean();
    if (!preg_match_all('/<input[^>]*name=["\']cg_plugin_options\[enable_checkout_tracking\]["\'][^>]*>/', $html, $m)) {
        return null;
    }
    $out = [];
    foreach ($m[0] as $tag) {
        $out[] = (bool) preg_match('/\bchecked\b/', $tag);
    }
    return $out;
}
$field = function () { cg_render_enable_checkout_tracking_field(); };
$tab = function () { cg_render_settings_tab(); };
wp_set_current_user($GLOBALS['QA_ADMIN']);
qa_set_flag('absent');
$a = qa_toggle_checked($field); $b = qa_toggle_checked($tab);
ok('S1', 'flag missing: settings field and module card are checked', $a === [true] && is_array($b) && $b !== [] && !in_array(false, $b, true), 'field=' . json_encode($a) . ' card=' . json_encode($b));
qa_set_flag(false);
$a = qa_toggle_checked($field); $b = qa_toggle_checked($tab);
ok('S2', 'flag false: settings field and module card are unchecked', $a === [false] && is_array($b) && $b !== [] && !in_array(true, $b, true), 'field=' . json_encode($a) . ' card=' . json_encode($b));
wp_set_current_user(0);

// P: the settings HQ stores follow the same rule as the runtime, so a
// missing key is pushed as on and the next sync cannot bring back a false
// the owner never chose.
$p = [];
foreach ([['missing', []], ['false', ['enable_checkout_tracking' => false]], ['"0"', ['enable_checkout_tracking' => '0']], ['true', ['enable_checkout_tracking' => true]]] as $c) {
    $p[$c[0]] = cg_get_hq_synced_settings($c[1])['checkout_tracking_enabled'];
}
ok('P1', 'HQ payload: missing key -> true, false / "0" -> false, true -> true', $p === ['missing' => true, 'false' => false, '"0"' => false, 'true' => true], json_encode($p));

// P2: real push. Key missing, the owner changes another synced setting
// (fraud blocker): HQ gets checkout_tracking_enabled = true.
qa_set_flag('absent');
$o = get_option('cg_plugin_options');
$o['enable_fraud_blocker'] = empty($o['enable_fraud_blocker']);
$GLOBALS['QA_PUSH'] = [];
update_option('cg_plugin_options', $o);
$sent = $GLOBALS['QA_PUSH'];
ok('P2', 'key missing + other synced change: pushed checkout_tracking_enabled is true', count($sent) === 1 && ($sent[0]['settings']['checkout_tracking_enabled'] ?? null) === true, 'pushed=' . json_encode($sent));

// P3: key missing -> explicit false is a real change: pushed as false.
$o = get_option('cg_plugin_options');
$o['enable_checkout_tracking'] = false;
$GLOBALS['QA_PUSH'] = [];
update_option('cg_plugin_options', $o);
$sent = $GLOBALS['QA_PUSH'];
ok('P3', 'key missing -> explicit false: pushed checkout_tracking_enabled is false', count($sent) === 1 && ($sent[0]['settings']['checkout_tracking_enabled'] ?? null) === false, 'pushed=' . json_encode($sent));

// U: the settings form (options.php, option_page cg_settings, valid nonce).
// An unchecked box is not in the POST; the sanitize callback stores an
// explicit false and the runtime then stays off.
function qa_form_post($page = 'cg_settings', $nonce = null) {
    $_POST = $_REQUEST = ['option_page' => $page, '_wpnonce' => $nonce === null ? wp_create_nonce('cg_settings-options') : $nonce];
}
qa_set_flag(true);
wp_set_current_user($GLOBALS['QA_ADMIN']);
qa_form_post();
$san = cg_sanitize_and_sync_settings(['data_retention_policy' => 90, 'enable_fraud_blocker' => '1']);
update_option('cg_plugin_options', $san);
$before = qa_rows();
$j = qa_save(30);
ok('U1', 'form save with the box unchecked: stored false, then the save is skipped', ($san['enable_checkout_tracking'] ?? 'missing') === false && cg_is_checkout_tracking_enabled() === false && qa_rows() === $before && ($j['data']['skipped'] ?? null) === true, 'stored=' . json_encode($san['enable_checkout_tracking'] ?? 'missing') . ' rows=' . (qa_rows() - $before) . ' answer=' . json_encode($j));
wp_set_current_user($GLOBALS['QA_ADMIN']);
qa_form_post();
$san = cg_sanitize_and_sync_settings(['data_retention_policy' => 90, 'enable_checkout_tracking' => '1']);
$_POST = $_REQUEST = [];
ok('U2', 'form save with the box checked: stored true (control)', ($san['enable_checkout_tracking'] ?? 'missing') === true, 'stored=' . json_encode($san['enable_checkout_tracking'] ?? 'missing'));

// R1: live ratio lookup (shop staff, courier on) still runs with tracking off:
// it is not refused and it asks HQ.
qa_set_flag(false, ['enable_courier_service' => true]);
delete_transient($GLOBALS['QA_LRC']);
delete_transient(CG_COURIER_TIMEOUT_WAIT_TRANSIENT);
wp_set_current_user($GLOBALS['QA_ADMIN']);
$_POST = $_REQUEST = ['nonce' => wp_create_nonce('cg_live_ratio_check_nonce'), 'phone_number' => '0170' . wp_rand(1000000, 9999999)];
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$GLOBALS['QA_LOG'] = [];
ob_start();
try {
    cg_live_ratio_check_handler();
} catch (QA_TF_Die $e) {
}
$raw = (string) ob_get_clean();
$_POST = $_REQUEST = [];
wp_set_current_user(0);
$wait_after = get_transient(CG_COURIER_TIMEOUT_WAIT_TRANSIENT);
ok('R1b', 'R1 leaves no courier wait behind', $wait_after === false, 'wait=' . var_export($wait_after, true));
ok('R1', 'flag false: live ratio endpoint still runs (asks HQ, not "Not available")', $GLOBALS['QA_LOG'] !== [] && strpos($raw, 'Not available') === false, 'http=' . json_encode($GLOBALS['QA_LOG']) . ' answer=' . substr($raw, 0, 120));

// A: every other write of cg_plugin_options in wp-admin. admin_init
// registers the setting, so its sanitize callback runs on each of them.
// A missing tracking key must stay missing (= on) and a stored value must
// stay as it was; only the settings form may turn tracking off.
function qa_tracking_state() {
    $o = get_option('cg_plugin_options');
    return is_array($o) && array_key_exists('enable_checkout_tracking', $o) ? $o['enable_checkout_tracking'] : 'missing';
}
// Sets the flag without the sanitize callback, so the start state is exact.
function qa_raw_flag($value, $unset = []) {
    remove_filter('sanitize_option_cg_plugin_options', 'cg_sanitize_and_sync_settings');
    qa_set_flag($value);
    $o = get_option('cg_plugin_options');
    foreach ($unset as $k) {
        unset($o[$k]);
    }
    update_option('cg_plugin_options', $o);
    add_filter('sanitize_option_cg_plugin_options', 'cg_sanitize_and_sync_settings');
}
cg_register_settings();
$writers = [
    'register' => function () {
        cg_register_site_with_hq(true);
    },
    'ajax-settings' => function () {
        $_POST = $_REQUEST = ['nonce' => wp_create_nonce('cg_save_page_settings_nonce'), 'fields' => ['fraud_velocity_enabled' => '1']];
        ob_start();
        try {
            cg_handle_save_page_settings();
        } catch (QA_TF_Die $e) {
        }
        ob_end_clean();
        $_POST = $_REQUEST = [];
    },
    'seed-defaults' => function () {
        cg_seed_duplicate_blocker_defaults();
    },
    'hq-update' => function () {
        $o = get_option('cg_plugin_options');
        $o['enable_fraud_blocker'] = true;
        cg_update_options_from_hq($o);
    },
];
$ids = ['register' => 'A1', 'ajax-settings' => 'A2', 'seed-defaults' => 'A3', 'hq-update' => 'A4'];
foreach ($writers as $name => $write) {
    $got = [];
    foreach (['missing' => 'absent', 'true' => true, 'false' => false] as $label => $start) {
        wp_set_current_user($GLOBALS['QA_ADMIN']);
        qa_raw_flag($start, $name === 'seed-defaults' ? ['duplicate_blocker_window'] : []);
        $o = get_option('cg_plugin_options');
        if ($name === 'register') {
            unset($o['api_key']);
            remove_filter('sanitize_option_cg_plugin_options', 'cg_sanitize_and_sync_settings');
            update_option('cg_plugin_options', $o);
            add_filter('sanitize_option_cg_plugin_options', 'cg_sanitize_and_sync_settings');
        }
        $marker = get_option('cg_plugin_options');
        $write();
        $after = get_option('cg_plugin_options');
        $wrote = $after !== $marker;
        $got[$label] = ($wrote ? '' : 'NOWRITE:') . json_encode(qa_tracking_state());
    }
    ok($ids[$name], $name . ' in wp-admin: tracking key missing stays missing, true stays true, false stays false', $got === ['missing' => '"missing"', 'true' => 'true', 'false' => 'false'], json_encode($got));
}

// FM: only the real settings form counts. A bad nonce, or another options
// page, is not the settings form: a missing key stays missing.
wp_set_current_user($GLOBALS['QA_ADMIN']);
qa_raw_flag('absent');
qa_form_post('cg_settings', 'qa-bad-nonce');
update_option('cg_plugin_options', ['data_retention_policy' => 90]);
$fm1 = qa_tracking_state();
qa_raw_flag('absent');
qa_form_post('cg_invoice_settings_group');
update_option('cg_plugin_options', ['data_retention_policy' => 90]);
$fm2 = qa_tracking_state();
qa_raw_flag(true);
qa_form_post();
update_option('cg_plugin_options', ['data_retention_policy' => 90]);
$fm3 = qa_tracking_state();
qa_raw_flag('absent');
$_POST = $_REQUEST = ['option_page' => 'cg_settings'];
update_option('cg_plugin_options', ['data_retention_policy' => 90]);
$fm4 = qa_tracking_state();
$_POST = $_REQUEST = [];
// A5: a write outside the form with only some keys (no tracking key in the
// new value): the stored tracking state is kept.
$a5 = [];
foreach (['missing' => 'absent', 'true' => true, 'false' => false] as $label => $start) {
    qa_raw_flag($start);
    update_option('cg_plugin_options', ['data_retention_policy' => 30]);
    $a5[$label] = json_encode(qa_tracking_state());
}
ok('FM1', 'cg_settings with a bad nonce is not the form: missing key stays missing', $fm1 === 'missing', json_encode($fm1));
ok('FM2', 'another options page (even with a cg_settings nonce) is not the form: missing key stays missing', $fm2 === 'missing', json_encode($fm2));
ok('FM3', 'real settings form save without the box (update_option path): false', $fm3 === false, json_encode($fm3));
ok('FM4', 'cg_settings without any nonce is not the form: missing key stays missing', $fm4 === 'missing', json_encode($fm4));
ok('A5', 'partial write without the tracking key outside the form: missing stays missing, true stays true, false stays false', $a5 === ['missing' => '"missing"', 'true' => 'true', 'false' => 'false'], json_encode($a5));
unregister_setting('cg_settings', 'cg_plugin_options');
wp_set_current_user(0);

// F3 (control): tracking on -> the save is stored (a new row, or the
// visitor's row from a run of the old code is updated).
qa_set_flag(true);
$j = qa_save(2);
ok('F3', 'flag true: save is stored (control)', qa_rows() >= 1 && !empty($j['success']) && !empty($j['data']['record_id']), 'rows=' . qa_rows() . ' answer=' . json_encode($j));

// restore: also on a fatal or an early exit, so a broken run never leaves
// the tracking flag or the plan cache changed on the test site.
function qa_restore() {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    global $wpdb;
    $wpdb->query($wpdb->prepare("DELETE FROM {$GLOBALS['QA_T']} WHERE device_fingerprint LIKE %s", $GLOBALS['QA_TAG'] . '%'));
    foreach ((array) _get_cron_array() as $ts => $hooks) {
        foreach ($hooks as $hook => $evs) {
            foreach ($evs as $ev) {
                if (strpos(wp_json_encode($ev['args']), $GLOBALS['QA_TAG']) !== false) {
                    wp_unschedule_event($ts, $hook, $ev['args']);
                }
            }
        }
    }
    global $wp_registered_settings;
    if (isset($wp_registered_settings['cg_plugin_options'])) {
        unregister_setting('cg_settings', 'cg_plugin_options');
    }
    $_POST = $_REQUEST = [];
    foreach ($GLOBALS['QA_OPTS'] as $k => $v) {
        if ($v === null) {
            delete_option($k);
        } else {
            update_option($k, $v);
        }
    }
    if ($GLOBALS['QA_ORIG']['cg_plugin_options'] === null) {
        delete_option('cg_plugin_options');
    } else {
        update_option('cg_plugin_options', $GLOBALS['QA_ORIG']['cg_plugin_options']);
    }
    if ($GLOBALS['QA_ORIG']['cg_api_cache'] === false) {
        delete_transient('cg_api_cache');
    } else {
        set_transient('cg_api_cache', $GLOBALS['QA_ORIG']['cg_api_cache'], DAY_IN_SECONDS);
    }
    if ($GLOBALS['QA_ORIG']['lrc'] === false) {
        delete_transient($GLOBALS['QA_LRC']);
    } else {
        set_transient($GLOBALS['QA_LRC'], $GLOBALS['QA_ORIG']['lrc'], 10 * MINUTE_IN_SECONDS);
    }
    wp_set_current_user($GLOBALS['QA_USER_ORIG']);
    if ($GLOBALS['QA_ORIG']['status'] === null) {
        delete_option('cg_license_status');
    } else {
        update_option('cg_license_status', $GLOBALS['QA_ORIG']['status']);
    }
    if ($GLOBALS['QA_WAIT'] === false) {
        delete_transient(CG_COURIER_TIMEOUT_WAIT_TRANSIENT);
    } else {
        set_transient(CG_COURIER_TIMEOUT_WAIT_TRANSIENT, $GLOBALS['QA_WAIT'], CG_COURIER_TIMEOUT_WAIT_TTL);
    }
}
qa_restore();
ok('END', 'test rows removed', qa_rows() === 0, 'left=' . qa_rows());
restore_error_handler();
$R = $GLOBALS['R'];
foreach ($R as $r) echo implode(' | ', $r), "\n";
echo 'warnings_total=' . count($GLOBALS['QA_WARN']) . "\n"; foreach (array_unique($GLOBALS['QA_WARN']) as $w) echo "  W: $w\n";
$f = count(array_filter($R, function ($r) { return $r[2] !== 'PASS'; })) + (count($GLOBALS['QA_WARN']) ? 1 : 0);
echo "SUMMARY " . (count($R) - $f) . '/' . count($R) . " PASS\n";
