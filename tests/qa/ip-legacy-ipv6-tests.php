<?php
/**
 * Legacy IPv6 blocklist rows (1.4.4): rows written before 1.4.3 kept the
 * address exactly as typed (long form, leading zeros, upper case, IPv4-mapped).
 * 1.4.3 stores new values canonical and looks them up by exact string, so a
 * legacy row does not match the canonical address a request arrives with.
 *
 * Expected after the 1.4.4 fix:
 *  - cg_ip_is_blocked() canonicalizes its input and matches legacy rows;
 *  - add / import / auto-block see a legacy row as already blocked (no second
 *    row, no extra usage);
 *  - unblock by value removes a legacy row;
 *  - the upgrade migration rewrites legacy rows canonical and dedupes them.
 *
 * Run on a local throwaway test site only (never production):
 *   wp eval-file tests/qa/ip-legacy-ipv6-tests.php
 * Uses RFC 3849 / RFC 5737 documentation addresses only, deletes its rows at
 * the end, restores cg_db_version, cg_plugin_options, cg_api_cache and
 * cg_ipv6_legacy_dupes_removed.
 * No HQ call.
 */
if (!defined('ABSPATH')) {
    exit;
}
$GLOBALS['LG'] = ['pass' => 0, 'fail' => 0];
function lg_check($id, $cond, $detail = '') {
    $GLOBALS['LG'][$cond ? 'pass' : 'fail']++;
    echo ($cond ? 'PASS ' : 'FAIL ') . $id . ($detail !== '' ? ' - ' . $detail : ''), "\n";
}
class Lg_Test_Die extends Exception {}

global $wpdb;
$T = $wpdb->prefix . 'cg_blocked_ips';
$LG_REASON = 'qa-legacy-v6';
// Every value this test may write, in every spelling, for cleanup.
$GLOBALS['lg_vals'] = [];
function lg_insert($value) {
    global $wpdb;
    $wpdb->insert($wpdb->prefix . 'cg_blocked_ips', [
        'ip_address' => $value, 'reason' => 'qa-legacy-v6', 'created_at' => current_time('mysql'),
    ]);
    $GLOBALS['lg_vals'][] = $value;
    return (int) $wpdb->insert_id;
}
function lg_cleanup() {
    global $wpdb;
    $t = $wpdb->prefix . 'cg_blocked_ips';
    foreach (array_unique($GLOBALS['lg_vals']) as $v) {
        $wpdb->query($wpdb->prepare("DELETE FROM {$t} WHERE BINARY ip_address = %s", $v));
    }
    $wpdb->query("DELETE FROM {$t} WHERE reason LIKE 'qa-legacy-%'");
    $wpdb->query("DELETE FROM {$t} WHERE ip_address LIKE '2001:db8:44:%' OR ip_address LIKE '2001:0db8:0044:%' OR ip_address LIKE '%203.0.113.4_' OR ip_address LIKE '::ffff:cb00:712%'");
    $wpdb->query("DELETE FROM {$wpdb->prefix}cg_checkout_attempts WHERE email LIKE 'qa-lg-%@example.test'");
}
$count = function ($v) use ($T) {
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$T} WHERE BINARY ip_address = %s", $v));
};
// Rows of one address in any spelling (compares the binary form).
$rows_of = function ($ip) use ($T) {
    global $wpdb;
    $want = cg_ip_to_bin($ip);
    $n = 0;
    foreach ((array) $wpdb->get_col("SELECT ip_address FROM {$T} WHERE ip_address NOT LIKE '%/%'") as $v) {
        if ($want !== false && cg_ip_to_bin($v) === $want) {
            $n++;
        }
    }
    return $n;
};
$blocked = function ($ip) {
    return cg_ip_is_blocked($ip) > 0;
};
add_filter('pre_http_request', function () {
    return new WP_Error('lg_test_offline', 'HTTP disabled in ip-legacy-ipv6-tests');
}, 1, 3);

$opt_before = get_option('cg_plugin_options', '__none__');
$dbv_before = get_option('cg_db_version', '__none__');
$dup_before = get_option('cg_ipv6_legacy_dupes_removed', '__none__');
$cache_before = get_transient('cg_api_cache');
set_transient('cg_api_cache', ['limits' => ['fraud_ips' => 1000], 'usage' => ['fraud_ips' => 0]], HOUR_IN_SECONDS);
$usage = function () {
    return (int) (get_transient('cg_api_cache')['usage']['fraud_ips'] ?? -1);
};
lg_cleanup();

// ─── 1. Lookup: canonical row, request in another spelling (no migration needed) ───
lg_insert('2001:db8:44:2::1');
lg_check('R1 upper-case request matches', $blocked('2001:DB8:44:2::1'));
lg_check('R2 long-form request matches', $blocked('2001:db8:44:2:0:0:0:1'));
lg_check('R3 leading-zero request matches', $blocked('2001:0db8:0044:0002:0000:0000:0000:0001'));
lg_insert('203.0.113.44');
lg_check('R4 mapped dotted request matches IPv4 row (1.4.3 already)', $blocked('::ffff:203.0.113.44') && $blocked('::FFFF:203.0.113.44'));
lg_check('R5 mapped hex request matches IPv4 row (203.0.113.44)', $blocked('::ffff:cb00:712c'));
lg_check('R6 control: unrelated address not blocked', !$blocked('2001:db8:44:2::2') && !$blocked('203.0.113.49'));

// ─── 2. Zone id: never stored, never fatal ───
$n = cg_normalize_ip_block_value('2001:db8:44:3::1%eth0');
lg_check('Z1 value with zone id refused on add/import', is_wp_error($n), is_wp_error($n) ? $n->get_error_code() : (string) $n);
lg_insert('2001:db8:44:3::1');
$warn = [];
set_error_handler(function ($no, $str) use (&$warn) {
    $warn[] = $str;
    return true;
});
$z = cg_ip_is_blocked('2001:db8:44:3::1%eth0');
restore_error_handler();
lg_check('Z2 request with zone id: no warning (result reported, not judged)', $warn === [], 'result=' . (int) $z . ' ' . implode(' | ', $warn));

// ─── 3. Rows written by 1.4.2, then the upgrade migration runs ───
lg_cleanup();
update_option('cg_plugin_options', is_array($opt_before) ? $opt_before : []);
lg_insert('2001:db8:44:1:0:0:0:99');                        // L1 long form
lg_insert('2001:0db8:0044:0001:0000:0000:0000:0098');       // L2 leading zeros
lg_insert('2001:DB8:44:1::9A');                             // L3 upper case
lg_insert('::ffff:203.0.113.41');                           // L4 mapped dotted
lg_insert('::ffff:cb00:712a');                              // L5 mapped hex (203.0.113.42)
lg_insert('::FFFF:203.0.113.43');                           // L6 mapped upper case
lg_insert('2001:db8:44:5:0:0:0:3');                         // G3 long form ...
lg_insert('2001:db8:44:5::3');                              // ... and its canonical twin
lg_insert('2001:db8:44:5::4');                              // G4 already canonical
lg_insert('2001:db8:44:5::/64');                            // G6 range, must stay
lg_insert('2001:db8:44:4:0:0:0:1');                         // A1
lg_insert('2001:DB8:44:4::2');                              // I1
lg_insert('2001:db8:44:4:0:0:0:5');                         // B1
lg_insert('2001:db8:44:4:0:0:0:6');                         // U1
update_option('cg_db_version', '1.4.2');
cg_maybe_run_migrations();
lg_check('G0 db version bumped', get_option('cg_db_version') === CG_VERSION, (string) get_option('cg_db_version'));

lg_check('L1 long-form row blocks the short form', $blocked('2001:db8:44:1::99'));
lg_check('L2 leading-zero row blocks the short form', $blocked('2001:db8:44:1::98'));
lg_check('L3 upper-case row blocks the lower-case form', $blocked('2001:db8:44:1::9a'));
lg_check('L4 mapped dotted row blocks the IPv4 address', $blocked('203.0.113.41'));
lg_check('L5 mapped hex row blocks the IPv4 address (203.0.113.42)', $blocked('203.0.113.42'));
lg_check('L6 upper-case mapped row blocks the IPv4 address', $blocked('203.0.113.43'));
lg_check('L7 control: unrelated address not blocked', !$blocked('2001:db8:44:1::97') && !$blocked('203.0.113.49'));

lg_check('G1 long form rewritten canonical', $count('2001:db8:44:1::99') === 1 && $count('2001:db8:44:1:0:0:0:99') === 0);
lg_check('G2 leading zeros / upper case rewritten canonical', $count('2001:db8:44:1::98') === 1 && $count('2001:db8:44:1::9a') === 1 && $count('2001:DB8:44:1::9A') === 0);
lg_check('G3 long form + canonical twin deduped to one row', $rows_of('2001:db8:44:5::3') === 1 && $count('2001:db8:44:5::3') === 1);
lg_check('G4 canonical row untouched', $count('2001:db8:44:5::4') === 1);
lg_check('G5 mapped rows: one row each', $rows_of('203.0.113.41') === 1 && $rows_of('203.0.113.42') === 1 && $rows_of('203.0.113.43') === 1);
lg_check('G6 range row untouched', $count('2001:db8:44:5::/64') === 1);
$snap = $wpdb->get_col("SELECT ip_address FROM {$T} WHERE reason = 'qa-legacy-v6' ORDER BY ip_address");
update_option('cg_db_version', '1.4.2');
cg_maybe_run_migrations();
lg_check('G7 migration is idempotent (second run changes nothing)', $wpdb->get_col("SELECT ip_address FROM {$T} WHERE reason = 'qa-legacy-v6' ORDER BY ip_address") === $snap);

// ─── 4. After the upgrade: add / import / auto-block / unblock ───
$admin = get_users(['role' => 'administrator', 'number' => 1]);
wp_set_current_user($admin ? $admin[0]->ID : 1);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
add_filter('wp_doing_ajax', '__return_true');
add_filter('wp_die_ajax_handler', function () {
    return function ($message) {
        throw new Lg_Test_Die((string) $message);
    };
});
$ajax = function ($fn, $post) {
    $_POST = $post;
    $_REQUEST = $post;
    ob_start();
    try {
        $fn();
    } catch (Lg_Test_Die $e) {
    }
    $out = ob_get_clean();
    $_POST = [];
    $_REQUEST = [];
    return json_decode($out, true);
};
$u0 = $usage();
$res = $ajax('cg_handle_add_blocked_item_ajax', [
    'nonce' => wp_create_nonce('cg_fraud_blocker_nonce'), 'block_type' => 'ip',
    'value' => '2001:db8:44:4::1', 'reason' => 'qa-legacy-add',
]);
$GLOBALS['lg_vals'][] = '2001:db8:44:4::1';
lg_check('A1 add of the short form: refused as already blocked, one row, usage unchanged',
    empty($res['success']) && $rows_of('2001:db8:44:4::1') === 1 && $usage() === $u0,
    json_encode($res['data']['message'] ?? $res) . ' rows=' . $rows_of('2001:db8:44:4::1') . ' usage ' . $u0 . '->' . $usage());

$u0 = $usage();
$res = $ajax('cg_handle_import_blocklist', [
    'nonce' => wp_create_nonce('cg_fraud_blocker_nonce'), 'block_type' => 'ip',
    'csv_data' => "ip,reason\n2001:db8:44:4::2,qa-legacy-imp\n2001:db8:44:4:0:0:0:3,qa-legacy-imp\n",
]);
$GLOBALS['lg_vals'][] = '2001:db8:44:4::2';
$GLOBALS['lg_vals'][] = '2001:db8:44:4::3';
lg_check('I1 import of a legacy address: skipped, one row; new address imported once',
    $rows_of('2001:db8:44:4::2') === 1 && $rows_of('2001:db8:44:4::3') === 1 && $usage() === $u0 + 1,
    json_encode($res['data'] ?? $res) . ' rows=' . $rows_of('2001:db8:44:4::2') . ' usage ' . $u0 . '->' . $usage());

$ab_opts = is_array($opt_before) ? $opt_before : [];
$ab_opts['fraud_auto_block_enabled'] = 1;
$ab_opts['fraud_auto_block_attempts'] = 2;
$ab_opts['fraud_auto_block_window'] = 60;
$ab_opts['fraud_auto_block_duration'] = 1;
update_option('cg_plugin_options', $ab_opts);
for ($i = 0; $i < 2; $i++) {
    $wpdb->insert($wpdb->prefix . 'cg_checkout_attempts', [
        'ip_address' => '2001:db8:44:4::5', 'email' => 'qa-lg-' . $i . '@example.test',
        'attempt_result' => 'blocked', 'created_at' => current_time('mysql'),
    ]);
}
$u0 = $usage();
cg_maybe_auto_block('2001:db8:44:4::5', '', '');
$GLOBALS['lg_vals'][] = '2001:db8:44:4::5';
lg_check('B1 auto-block of an address with a legacy row: no new row, usage unchanged',
    $rows_of('2001:db8:44:4::5') === 1 && $usage() === $u0, 'rows=' . $rows_of('2001:db8:44:4::5') . ' usage ' . $u0 . '->' . $usage());

$res = $ajax('cg_handle_delete_blocked_item_ajax', [
    'nonce' => wp_create_nonce('cg_delete_blocked_item_nonce'), 'block_type' => 'ip', 'value' => '2001:db8:44:4::6',
]);
lg_check('U1 unblock by the short form removes the legacy row', !empty($res['success']) && $rows_of('2001:db8:44:4::6') === 0 && !$blocked('2001:db8:44:4::6'),
    json_encode($res['data']['message'] ?? $res) . ' rows=' . $rows_of('2001:db8:44:4::6'));

// ─── restore ───
lg_cleanup();
if ($opt_before === '__none__') {
    delete_option('cg_plugin_options');
} else {
    update_option('cg_plugin_options', $opt_before);
}
if ($dbv_before === '__none__') {
    delete_option('cg_db_version');
} else {
    update_option('cg_db_version', $dbv_before);
}
if ($dup_before === '__none__') {
    delete_option('cg_ipv6_legacy_dupes_removed');
} else {
    update_option('cg_ipv6_legacy_dupes_removed', $dup_before, false);
}
if ($cache_before === false) {
    delete_transient('cg_api_cache');
} else {
    set_transient('cg_api_cache', $cache_before, DAY_IN_SECONDS);
}
wp_set_current_user(0);
echo "\nRESULT pass=" . $GLOBALS['LG']['pass'] . ' fail=' . $GLOBALS['LG']['fail'] . "\n";
