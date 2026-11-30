<?php
/**
 * Upgrade path 1.4.3 -> CG_VERSION for legacy single-IP blocklist rows.
 * A site already on 1.4.3 still holds rows written by 1.4.2 or earlier in
 * the spelling they were typed in. Asserts that CG_VERSION is newer than
 * 1.4.3 (so the migration runs on update) and that the upgrade rewrites
 * those rows canonical and removes duplicates.
 *
 * Run on a local throwaway test site only (never production):
 *   wp eval-file tests/qa/ip-legacy-upgrade-143-tests.php
 * RFC 3849 / RFC 5737 documentation addresses only; deletes its rows and
 * restores cg_db_version at the end. No HQ call.
 */
if (!defined('ABSPATH')) {
    exit;
}
$GLOBALS['UP'] = ['pass' => 0, 'fail' => 0];
function up_check($id, $cond, $detail = '') {
    $GLOBALS['UP'][$cond ? 'pass' : 'fail']++;
    echo ($cond ? 'PASS ' : 'FAIL ') . $id . ($detail !== '' ? ' - ' . $detail : ''), "\n";
}
add_filter('pre_http_request', function () {
    return new WP_Error('up_test_offline', 'HTTP disabled in ip-legacy-upgrade-143-tests');
}, 1, 3);

global $wpdb;
$T = $wpdb->prefix . 'cg_blocked_ips';
$cleanup = function () use ($wpdb, $T) {
    $wpdb->query("DELETE FROM {$T} WHERE reason = 'qa-upgrade-143'");
};
$exact = function ($v) use ($wpdb, $T) {
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$T} WHERE BINARY ip_address = %s", $v));
};
$ins = function ($v, $expires = null) use ($wpdb, $T) {
    $wpdb->insert($T, ['ip_address' => $v, 'reason' => 'qa-upgrade-143', 'expires_at' => $expires, 'created_at' => current_time('mysql')]);
};
$dbv_before = get_option('cg_db_version', '__none__');
$dup_before = get_option('cg_ipv6_legacy_dupes_removed', '__none__');
update_option('cg_ipv6_legacy_dupes_removed', 5, false);
$cleanup();

up_check('V1 CG_VERSION is newer than 1.4.3', version_compare(CG_VERSION, '1.4.3', '>'), CG_VERSION);

// Lock: a fresh lock held by another request skips the upgrade.
delete_option('cg_migration_lock');
add_option('cg_migration_lock', time(), '', 'no');
$ins('2001:db8:46:9:0:0:0:1');
update_option('cg_db_version', '1.4.3');
cg_maybe_run_migrations();
up_check('K1 fresh lock: upgrade skipped, version and row unchanged',
    get_option('cg_db_version') === '1.4.3' && $exact('2001:db8:46:9:0:0:0:1') === 1);
update_option('cg_migration_lock', time() - 11 * MINUTE_IN_SECONDS, false);
cg_maybe_run_migrations();
up_check('K2 stale lock: upgrade runs and releases the lock',
    get_option('cg_db_version') === CG_VERSION && $exact('2001:db8:46:9::1') === 1 && get_option('cg_migration_lock', '__none__') === '__none__');

$ins('2001:db8:46:1:0:0:0:1');
$ins('2001:0DB8:0046:0001::2');
$ins('::ffff:203.0.113.61');
$ins('2001:db8:46:2:0:0:0:3', '2031-01-01 00:00:00');
$ins('2001:db8:46:2::3', '2030-01-01 00:00:00');
$ins('2001:db8:46:3::/64');
update_option('cg_db_version', '1.4.3');
cg_maybe_run_migrations();

up_check('V2 db version moved past 1.4.3, lock released', get_option('cg_db_version') === CG_VERSION && get_option('cg_migration_lock', '__none__') === '__none__', (string) get_option('cg_db_version'));
up_check('U1 long form rewritten', $exact('2001:db8:46:1::1') === 1 && $exact('2001:db8:46:1:0:0:0:1') === 0);
up_check('U2 leading zeros / upper case rewritten', $exact('2001:db8:46:1::2') === 1);
up_check('U3 mapped row stored as IPv4', $exact('203.0.113.61') === 1 && $exact('::ffff:203.0.113.61') === 0);
up_check('U4 twin removed, later expiry kept',
    $exact('2001:db8:46:2::3') === 1 && $exact('2001:db8:46:2:0:0:0:3') === 0
    && $wpdb->get_var($wpdb->prepare("SELECT expires_at FROM {$T} WHERE ip_address = %s", '2001:db8:46:2::3')) === '2031-01-01 00:00:00');
up_check('U5 range row untouched', $exact('2001:db8:46:3::/64') === 1);
up_check('U6 rows block their canonical address',
    cg_ip_is_blocked('2001:db8:46:1::1') > 0 && cg_ip_is_blocked('2001:db8:46:1::2') > 0 && cg_ip_is_blocked('203.0.113.61') > 0);

$dupes = function () {
    return (int) get_option('cg_ipv6_legacy_dupes_removed', 0);
};
up_check('C1 removed duplicates added to the stored count (5 + 1)', $dupes() === 6, (string) $dupes());
$al = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'cg_ipv6_legacy_dupes_removed'));
up_check('C2 count option is not autoloaded', in_array($al, ['no', 'off'], true), (string) $al);
update_option('cg_db_version', '1.4.3');
cg_maybe_run_migrations();
up_check('C3 second run removes nothing and keeps the count', $dupes() === 6, (string) $dupes());

$cleanup();
delete_option('cg_migration_lock');
if ($dup_before === '__none__') {
    delete_option('cg_ipv6_legacy_dupes_removed');
} else {
    update_option('cg_ipv6_legacy_dupes_removed', $dup_before, false);
}
if ($dbv_before === '__none__') {
    delete_option('cg_db_version');
} else {
    update_option('cg_db_version', $dbv_before);
}
echo "\nRESULT pass=" . $GLOBALS['UP']['pass'] . ' fail=' . $GLOBALS['UP']['fail'] . "\n";
