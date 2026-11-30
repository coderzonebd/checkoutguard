<?php
/**
 * IP CIDR block tests (1.4.3): the IP blocklist accepts IPv4 and IPv6
 * CIDR ranges, the checkout blocks every address inside an active range,
 * and the add / import paths store the range normalized to its network
 * address and refuse ranges that are malformed, wider than /16 (IPv4) or /32
 * (IPv6), or cover a protected IP. cg_ip_is_blocked() also drives the order
 * meta box, the order popup, the single-order screen script data and the
 * auto-block duplicate check.
 *
 * Run on a local test site only (never production):
 *   wp eval-file tests/qa/ip-cidr-block-tests.php
 * It inserts rows into {prefix}cg_blocked_ips and {prefix}cg_checkout_attempts
 * with test addresses (RFC 5737 / RFC 3849 documentation ranges) and deletes
 * them again at the end. No HQ call.
 */
if (!defined('ABSPATH')) {
    exit;
}
$GLOBALS['R'] = ['pass' => 0, 'fail' => 0];
function cidr_check($id, $cond, $detail = '') {
    $GLOBALS['R'][$cond ? 'pass' : 'fail']++;
    echo ($cond ? 'PASS ' : 'FAIL ') . $id . ($detail !== '' ? ' - ' . $detail : ''), "\n";
}
class Cidr_Test_Die extends Exception {}

global $wpdb;
$T = $wpdb->prefix . 'cg_blocked_ips';
$GLOBALS['cidr_vals'] = [];
function cidr_insert($value, $expires_at = null) {
    global $wpdb;
    $row = ['ip_address' => $value, 'reason' => 'cidr-test', 'created_at' => current_time('mysql')];
    if ($expires_at !== null) {
        $row['expires_at'] = $expires_at;
    }
    $wpdb->insert($wpdb->prefix . 'cg_blocked_ips', $row);
    $GLOBALS['cidr_vals'][] = $value;
    return (int) $wpdb->insert_id;
}
function cidr_cleanup() {
    global $wpdb;
    foreach (array_unique($GLOBALS['cidr_vals']) as $v) {
        $wpdb->delete($wpdb->prefix . 'cg_blocked_ips', ['ip_address' => $v]);
    }
    $wpdb->query("DELETE FROM {$wpdb->prefix}cg_blocked_ips WHERE reason LIKE 'cidr-%'");
    $wpdb->query("DELETE FROM {$wpdb->prefix}cg_checkout_attempts WHERE email LIKE 'cidr-%@example.test'");
    $GLOBALS['cidr_vals'] = [];
}
// No HQ call from this test, on any site.
add_filter('pre_http_request', function ($pre, $args, $url) {
    return new WP_Error('cidr_test_offline', 'HTTP disabled in ip-cidr-block-tests');
}, 1, 3);
cidr_cleanup();

// ─── 1. Parsing and matching ───
cidr_check('M1 v4 inside /24', cg_ip_in_cidr('203.0.113.77', '203.0.113.0/24'));
cidr_check('M2 v4 outside /24', !cg_ip_in_cidr('203.0.114.1', '203.0.113.0/24'));
cidr_check('M3 v4 /32 exact', cg_ip_in_cidr('198.51.100.9', '198.51.100.9/32') && !cg_ip_in_cidr('198.51.100.10', '198.51.100.9/32'));
cidr_check('M4 v4 /20 boundary', cg_ip_in_cidr('198.51.111.255', '198.51.96.0/20') && !cg_ip_in_cidr('198.51.112.0', '198.51.96.0/20'));
cidr_check('M5 v4 non-octet /27', cg_ip_in_cidr('203.0.113.31', '203.0.113.0/27') && !cg_ip_in_cidr('203.0.113.32', '203.0.113.0/27'));
cidr_check('M6 v6 inside /48', cg_ip_in_cidr('2001:db8:abcd:12::1', '2001:db8:abcd::/48'));
cidr_check('M7 v6 outside /48', !cg_ip_in_cidr('2001:db8:abce::1', '2001:db8:abcd::/48'));
cidr_check('M8 v6 /64 different notation', cg_ip_in_cidr('2001:0DB8:0000:0001:0000:0000:0000:0001', '2001:db8:0:1::/64'));
cidr_check('M9 v6 /127 boundary', cg_ip_in_cidr('2001:db8::1', '2001:db8::/127') && !cg_ip_in_cidr('2001:db8::2', '2001:db8::/127'));
cidr_check('M10 family mismatch never matches', !cg_ip_in_cidr('203.0.113.5', '2001:db8::/32') && !cg_ip_in_cidr('2001:db8::5', '203.0.113.0/24'));
cidr_check('M11 v4-mapped v6 address matches v4 range', cg_ip_in_cidr('::ffff:203.0.113.8', '203.0.113.0/24'));
cidr_check('M12 malformed ranges never match',
    !cg_ip_in_cidr('203.0.113.5', '203.0.113.0/33') && !cg_ip_in_cidr('203.0.113.5', '203.0.113.0/') &&
    !cg_ip_in_cidr('203.0.113.5', '203.0.113.0/2x') && !cg_ip_in_cidr('203.0.113.5', 'nonsense/24') &&
    !cg_ip_in_cidr('2001:db8::5', '2001:db8::/129') && !cg_ip_in_cidr('not-an-ip', '203.0.113.0/24'));
cidr_check('M14 v6 /128 exact', cg_ip_in_cidr('2001:db8::7', '2001:db8::7/128') && !cg_ip_in_cidr('2001:db8::8', '2001:db8::7/128'));
cidr_check('M15 v6 /64 boundary', cg_ip_in_cidr('2001:8f8:1e37:15ef:ffff:ffff:ffff:ffff', '2001:8f8:1e37:15ef::/64') && !cg_ip_in_cidr('2001:8f8:1e37:15f0::', '2001:8f8:1e37:15ef::/64'));
cidr_check('M16 v4 /8', cg_ip_in_cidr('45.255.1.1', '45.0.0.0/8') && !cg_ip_in_cidr('46.0.0.1', '45.0.0.0/8'));
cidr_check('M13 no slash compares one address', cg_ip_in_cidr('2001:db8::1', '2001:0db8::0001') && !cg_ip_in_cidr('203.0.113.1', '203.0.113.2'));

// ─── 2. Normalising a value for the blocklist ───
$n = function ($v) {
    $r = cg_normalize_ip_block_value($v);
    return is_wp_error($r) ? 'ERR:' . $r->get_error_code() : $r;
};
cidr_check('N1 single v4 unchanged', $n('203.0.113.5') === '203.0.113.5');
cidr_check('N2 v4 /24 kept', $n('203.0.113.0/24') === '203.0.113.0/24');
cidr_check('N3 v6 canonical lower-case compressed', $n('2001:0DB8:ABCD:0000::/48') === '2001:db8:abcd::/48', $n('2001:0DB8:ABCD:0000::/48'));
cidr_check('N4 surrounding spaces trimmed', $n(' 198.51.100.0/24 ') === '198.51.100.0/24');
cidr_check('N5 v4 host bits normalized to network', $n('203.0.113.7/24') === '203.0.113.0/24', $n('203.0.113.7/24'));
cidr_check('N6 v6 host bits normalized to network', $n('2001:8f8:1e37:15ef:abcd::1/64') === '2001:8f8:1e37:15ef::/64', $n('2001:8f8:1e37:15ef:abcd::1/64'));
cidr_check('N7 /27 normalized', $n('203.0.113.45/27') === '203.0.113.32/27', $n('203.0.113.45/27'));
cidr_check('N8 v4 /16 allowed, /32 kept', $n('45.6.7.8/16') === '45.6.0.0/16' && $n('203.0.113.9/32') === '203.0.113.9/32', $n('45.6.7.8/16'));
cidr_check('N9 v4 /15 and /8 too wide', $n('45.6.0.0/15') === 'ERR:cg_ip_too_wide' && $n('45.0.0.0/8') === 'ERR:cg_ip_too_wide' && $n('44.0.0.0/7') === 'ERR:cg_ip_too_wide');
// Founder fixtures (two real /64 ranges).
cidr_check('N9b founder /64 ranges kept as stored', $n('2001:8f8:1e37:15ef::/64') === '2001:8f8:1e37:15ef::/64' && $n('2001:8f8:1755:24f1::/64') === '2001:8f8:1755:24f1::/64');
cidr_check('V1 v4-mapped single IP stored as IPv4', $n('::ffff:198.51.100.7') === '198.51.100.7' && $n('::FFFF:203.0.113.9') === '203.0.113.9');
cidr_check('V2 v4-mapped protected single IP refused', $n('::ffff:127.0.0.1') === 'ERR:cg_ip_protected' && $n('::ffff:10.9.8.7') === 'ERR:cg_ip_protected' && $n('::ffff:104.16.0.1') === 'ERR:cg_ip_protected');
cidr_check('V3 single IP stored canonical', $n('2001:DB8:0:0::1') === '2001:db8::1' && $n(' 198.51.100.7 ') === '198.51.100.7');
cidr_check('V4 leading-zero prefix accepted and canonical', $n('203.0.113.0/024') === '203.0.113.0/24' && $n('2001:db8::/064') === '2001:db8::/64');
cidr_check('V5 Cloudflare 2a06:98c0::/29 covered (98c0-98c7), first address past it allowed', $n('2a06:98c7::/32') === 'ERR:cg_ip_protected' && $n('2a06:98c1:1::/48') === 'ERR:cg_ip_protected' && $n('2a06:98c8::/32') === '2a06:98c8::/32');
cidr_check('N9c founder /64 with host bits normalized', $n('2001:8F8:1755:24F1:9a:1:2:3/64') === '2001:8f8:1755:24f1::/64', $n('2001:8F8:1755:24F1:9a:1:2:3/64'));
cidr_check('N10 /0 rejected (v4 and v6)', $n('0.0.0.0/0') === 'ERR:cg_ip_too_wide' && $n('::/0') === 'ERR:cg_ip_too_wide');
cidr_check('N11 v6 /32 allowed, /128 kept', $n('2001:db8::/32') === '2001:db8::/32' && $n('2001:db8::7/128') === '2001:db8::7/128');
cidr_check('N12 v6 /31 too wide', $n('2001:db8::/31') === 'ERR:cg_ip_too_wide');
cidr_check('N13 malformed rejected',
    $n('203.0.113.0/33') === 'ERR:cg_ip_invalid' && $n('203.0.113.0/') === 'ERR:cg_ip_invalid' &&
    $n('203.0.113.0/-1') === 'ERR:cg_ip_invalid' && $n('203.0.113.0/24/1') === 'ERR:cg_ip_invalid' &&
    $n('abc/24') === 'ERR:cg_ip_invalid' && $n('2001:db8::/129') === 'ERR:cg_ip_invalid' && $n('999.1.1.1') === 'ERR:cg_ip_invalid');
cidr_check('N14 private range rejected', $n('10.20.0.0/16') === 'ERR:cg_ip_protected' && $n('192.168.1.0/24') === 'ERR:cg_ip_protected');
cidr_check('N15 loopback range rejected', $n('127.0.0.0/24') === 'ERR:cg_ip_protected' && $n('::/127') === 'ERR:cg_ip_protected');
cidr_check('N16 Cloudflare v4 overlap rejected', $n('104.18.0.0/16') === 'ERR:cg_ip_protected' && $n('173.245.48.0/24') === 'ERR:cg_ip_protected');
cidr_check('N17 Cloudflare v6 overlap rejected', $n('2606:4700:10::/48') === 'ERR:cg_ip_protected');
$_SERVER['SERVER_ADDR'] = '198.51.100.20';
cidr_check('N18 range with server IP rejected', $n('198.51.100.0/24') === 'ERR:cg_ip_protected');
unset($_SERVER['SERVER_ADDR']);
$admin = get_users(['role' => 'administrator', 'number' => 1]);
wp_set_current_user($admin ? $admin[0]->ID : 1);
$_SERVER['REMOTE_ADDR'] = '192.0.2.44';
cidr_check('N19 range with admin IP rejected', $n('192.0.2.0/24') === 'ERR:cg_ip_protected');
cidr_check('N20 single admin IP still rejected', $n('192.0.2.44') === 'ERR:cg_ip_protected');
cidr_check('N21 v4-mapped range stored as v4', $n('::ffff:203.0.113.0/120') === '203.0.113.0/24', $n('::ffff:203.0.113.0/120'));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

// ─── 3. Lookup: exact address and ranges, expiry ───
cidr_cleanup();
$past = gmdate('Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS);
$future = gmdate('Y-m-d H:i:s', time() + 3 * DAY_IN_SECONDS);
$id4 = cidr_insert('203.0.113.0/24');
$id6 = cidr_insert('2001:db8:abcd::/48');
$idx = cidr_insert('198.51.100.0/24', $past);
$idf = cidr_insert('198.18.5.0/24', $future);
$ids = cidr_insert('192.0.2.200');
cidr_insert('192.0.2.150', $past);
cidr_check('L1 v4 range hit', cg_ip_is_blocked('203.0.113.99') === $id4);
cidr_check('L2 v6 range hit', cg_ip_is_blocked('2001:db8:abcd:ff::9') === $id6);
cidr_check('L3 outside every range', cg_ip_is_blocked('203.0.112.255') === 0 && cg_ip_is_blocked('2001:db8:abce::1') === 0);
cidr_check('L4 expired range ignored', cg_ip_is_blocked('198.51.100.7') === 0);
cidr_check('L5 not yet expired range used', cg_ip_is_blocked('198.18.5.200') === $idf);
cidr_check('L6 exact address still blocked', cg_ip_is_blocked('192.0.2.200') === $ids && cg_ip_is_blocked('192.0.2.201') === 0);
cidr_check('L6b expired exact address ignored', cg_ip_is_blocked('192.0.2.150') === 0);
$idf1 = cidr_insert('2001:8f8:1e37:15ef::/64');
$idf2 = cidr_insert('2001:8f8:1755:24f1::/64');
cidr_check('L8 founder /64 ranges hit', cg_ip_is_blocked('2001:8f8:1e37:15ef:1c2d:3e4f:5a6b:7c8d') === $idf1 && cg_ip_is_blocked('2001:8f8:1755:24f1::1') === $idf2);
cidr_check('L9 next /64 not hit', cg_ip_is_blocked('2001:8f8:1e37:15f0::1') === 0 && cg_ip_is_blocked('2001:8f8:1755:24f0:ffff:ffff:ffff:ffff') === 0);
cidr_check('L10 v4-mapped request hits exact IPv4 row', cg_ip_is_blocked('::ffff:192.0.2.200') === $ids && cg_ip_is_blocked('::ffff:192.0.2.201') === 0);
cidr_check('L7 invalid IP never matches', cg_ip_is_blocked('garbage') === 0 && cg_ip_is_blocked('') === 0);

// ─── 4. Checkout engine blocks a range ───
$opts_before = get_option('cg_plugin_options', '__none__');
$opts = is_array($opts_before) ? $opts_before : [];
$opts['enable_fraud_blocker'] = 1;
update_option('cg_plugin_options', $opts);
$k = 0;
$engine = function ($ip) use (&$k) {
    $k++;
    $ctx = new CG_Validation_Context([
        'ip'           => $ip,
        'email'        => 'cidr-' . $k . '-' . wp_rand() . '@example.test',
        'phone'        => '01' . str_pad((string) wp_rand(100000000, 999999999), 9, '0'),
        'order_source' => 'classic_checkout',
        'request_type' => 'classic',
    ]);
    return CG_Validation_Engine::validate($ctx);
};
$r = $engine('203.0.113.150');
cidr_check('C1 v4 range blocks checkout', $r->is_blocked() && $r->block_code === 'blocked_ip', $r->block_code);
$r = $engine('2001:db8:abcd:1::77');
cidr_check('C2 v6 range blocks checkout', $r->is_blocked() && $r->block_code === 'blocked_ip', $r->block_code);
$r = $engine('203.0.114.150');
cidr_check('C3 address outside range not IP-blocked', $r->block_code !== 'blocked_ip', $r->block_code);
$r = $engine('198.51.100.8');
cidr_check('C4 expired range does not block', $r->block_code !== 'blocked_ip', $r->block_code);
$r = $engine('::ffff:203.0.113.151');
cidr_check('C5 v4-mapped address blocked by v4 range', $r->is_blocked() && $r->block_code === 'blocked_ip', $r->block_code);
if ($opts_before === '__none__') {
    delete_option('cg_plugin_options');
} else {
    update_option('cg_plugin_options', $opts_before);
}

// ─── 4b. Auto-block: skip an address inside an active range ───
cidr_cleanup();
$ab_before = get_option('cg_plugin_options', '__none__');
$ab = is_array($ab_before) ? $ab_before : [];
$ab['fraud_auto_block_enabled'] = 1;
$ab['fraud_auto_block_attempts'] = 2;
$ab['fraud_auto_block_window'] = 60;
$ab['fraud_auto_block_duration'] = 1;
update_option('cg_plugin_options', $ab);
$ab_cache = get_transient('cg_api_cache');
set_transient('cg_api_cache', ['limits' => ['fraud_ips' => 1000], 'usage' => ['fraud_ips' => 0]], HOUR_IN_SECONDS);
$fail = function ($ip) {
    global $wpdb;
    for ($i = 0; $i < 2; $i++) {
        $wpdb->insert($wpdb->prefix . 'cg_checkout_attempts', [
            'ip_address' => $ip, 'email' => 'cidr-ab-' . $i . '@example.test',
            'attempt_result' => 'blocked', 'created_at' => current_time('mysql'),
        ]);
    }
};
$abrows = function ($ip) {
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}cg_blocked_ips WHERE ip_address = %s", $ip));
};
$abuse = function () {
    return (int) (get_transient('cg_api_cache')['usage']['fraud_ips'] ?? -1);
};
cidr_insert('2001:8f8:1755:24f1::/64');
$fail('2001:8f8:1755:24f1::50');
$u0 = $abuse();
cg_maybe_auto_block('2001:8f8:1755:24f1::50', '', '');
$GLOBALS['cidr_vals'][] = '2001:8f8:1755:24f1::50';
cidr_check('B1 auto-block skips an address inside an active range (no row, no usage)', $abrows('2001:8f8:1755:24f1::50') === 0 && $abuse() === $u0, $abrows('2001:8f8:1755:24f1::50') . ' ' . $u0 . '->' . $abuse());
$fail('198.51.100.61');
cg_maybe_auto_block('198.51.100.61', '', '');
$GLOBALS['cidr_vals'][] = '198.51.100.61';
cidr_check('B2 auto-block outside any range inserts one row as before', $abrows('198.51.100.61') === 1 && $abuse() === $u0 + 1, $abrows('198.51.100.61') . ' ' . $abuse());
cidr_insert('198.51.100.62', gmdate('Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS));
$fail('198.51.100.62');
$wpdb->last_error = '';
$ab_inserts = 0;
$ab_q = function ($q) use (&$ab_inserts) {
    if (stripos($q, 'INSERT INTO') !== false && stripos($q, 'cg_blocked_ips') !== false) {
        $ab_inserts++;
    }
    return $q;
};
add_filter('query', $ab_q);
cg_maybe_auto_block('198.51.100.62', '', '');
remove_filter('query', $ab_q);
$ab_err = $wpdb->last_error;
cidr_check('B3 expired exact row: no second insert attempt, no DB error', $ab_inserts === 0 && $ab_err === '' && $abrows('198.51.100.62') === 1 && $abuse() === $u0 + 1, $ab_inserts . ' [' . $ab_err . ']');
$wpdb->query("DELETE FROM {$wpdb->prefix}cg_checkout_attempts WHERE email LIKE 'cidr-ab-%@example.test'");
if ($ab_before === '__none__') {
    delete_option('cg_plugin_options');
} else {
    update_option('cg_plugin_options', $ab_before);
}
if ($ab_cache === false) {
    delete_transient('cg_api_cache');
} else {
    set_transient('cg_api_cache', $ab_cache, DAY_IN_SECONDS);
}

// ─── 5. Admin add (AJAX) and CSV import store the canonical range ───
cidr_cleanup();
// Plan limit cache with room for IP blocks, restored at the end.
$cache_before = get_transient('cg_api_cache');
set_transient('cg_api_cache', ['limits' => ['fraud_ips' => 1000], 'usage' => ['fraud_ips' => 0]], HOUR_IN_SECONDS);
add_filter('wp_doing_ajax', '__return_true');
add_filter('wp_die_ajax_handler', function () {
    return function ($message) {
        throw new Cidr_Test_Die((string) $message);
    };
});
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$ajax = function ($fn, $post) {
    $_POST = $post;
    $_REQUEST = $post;
    ob_start();
    try {
        $fn();
    } catch (Cidr_Test_Die $e) {
    }
    $out = ob_get_clean();
    $_POST = [];
    $_REQUEST = [];
    return json_decode($out, true);
};
$add = function ($value) use ($ajax) {
    return $ajax('cg_handle_add_blocked_item_ajax', [
        'nonce'      => wp_create_nonce('cg_fraud_blocker_nonce'),
        'block_type' => 'ip',
        'value'      => $value,
        'reason'     => 'cidr-ajax',
    ]);
};
$refused = function ($res, $needle) {
    return isset($res['success']) && $res['success'] === false && isset($res['data']['message'])
        && strpos($res['data']['message'], $needle) !== false;
};
$stored = function ($v) use ($T) {
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$T} WHERE BINARY ip_address = %s", $v));
};
$res = $add('2001:0DB8:00AA::/48');
cidr_check('A1 add v6 range succeeds', !empty($res['success']), json_encode($res));
cidr_check('A2 add stores canonical form', $stored('2001:db8:aa::/48') === 1 && $stored('2001:0DB8:00AA::/48') === 0);
$res = $add('203.0.113.9/24');
cidr_check('A3 add with host bits stores network', !empty($res['success']) && $stored('203.0.113.9/24') === 0 && $stored('203.0.113.0/24') === 1, json_encode($res['data']['message'] ?? ''));
cidr_check('A3b notice shows the normalized value', ($res['data']['message'] ?? '') === 'Blocked: 203.0.113.0/24', (string) ($res['data']['message'] ?? ''));
$res = $add('2001:8f8:1e37:15ef:abcd::1/64');
cidr_check('A3c founder /64 added normalized, notice shows it', !empty($res['success']) && $stored('2001:8f8:1e37:15ef::/64') === 1 && ($res['data']['message'] ?? '') === 'Blocked: 2001:8f8:1e37:15ef::/64', (string) ($res['data']['message'] ?? ''));
$res = $add('45.6.0.0/15');
cidr_check('A4a add v4 /15 refused', $refused($res, 'too wide') && $stored('45.6.0.0/15') === 0);
$res = $add('44.0.0.0/7');
cidr_check('A4 add too wide refused', $refused($res, 'too wide') && $stored('44.0.0.0/7') === 0);
$res = $add('0.0.0.0/0');
cidr_check('A4b add /0 refused', $refused($res, 'too wide') && $stored('0.0.0.0/0') === 0);
$res = $add('104.16.0.0/16');
cidr_check('A5 add Cloudflare range refused', $refused($res, 'cannot be blocked') && $stored('104.16.0.0/16') === 0);
$res = $add('203.0.113.12');
cidr_check('A6 add single IP still works', !empty($res['success']) && $stored('203.0.113.12') === 1, json_encode($res));
$res = $add('2001:db8:aa::/48');
cidr_check('A7 duplicate range refused', $refused($res, 'already in the blocklist'), json_encode($res));
// One range is one plan-limit entry.
$u0 = (int) (get_transient('cg_api_cache')['usage']['fraud_ips'] ?? -1);
$res = $add('198.51.100.0/24');
$u1 = (int) (get_transient('cg_api_cache')['usage']['fraud_ips'] ?? -1);
cidr_check('P1 a /24 range counts as one entry', !empty($res['success']) && $u1 === $u0 + 1, $u0 . '->' . $u1);
set_transient('cg_api_cache', ['limits' => ['fraud_ips' => $u1], 'usage' => ['fraud_ips' => $u1]], HOUR_IN_SECONDS);
$res = $add('198.18.0.0/24');
cidr_check('P2 range refused at plan limit', isset($res['success']) && $res['success'] === false && !empty($res['data']['limit_reached']) && $stored('198.18.0.0/24') === 0, json_encode($res['data'] ?? $res));
set_transient('cg_api_cache', ['limits' => ['fraud_ips' => 1000], 'usage' => ['fraud_ips' => 0]], HOUR_IN_SECONDS);

cidr_cleanup();
$csv = "ip,reason\n198.51.100.0/24,cidr-csv\n2001:DB8:BB::/48,cidr-csv\n203.0.113.5/24,cidr-csv\n10.0.0.0/16,cidr-csv\n0.0.0.0/0,cidr-csv\n198.51.100.77,cidr-csv\n10.9.8.7,cidr-csv\nnot-an-ip,cidr-csv\n127.0.0.1,cidr-csv\n104.16.0.1,cidr-csv\n45.6.0.0/15,cidr-csv\n::ffff:127.0.0.1,cidr-csv\n2001:8f8:1e37:15ef:1::9/64,cidr-csv\n";
$res = $ajax('cg_handle_import_blocklist', [
    'nonce'      => wp_create_nonce('cg_fraud_blocker_nonce'),
    'block_type' => 'ip',
    'csv_data'   => $csv,
]);
$GLOBALS['cidr_vals'] = array_merge($GLOBALS['cidr_vals'], ['198.51.100.0/24', '2001:db8:bb::/48', '198.51.100.77', '203.0.113.0/24', '2001:8f8:1e37:15ef::/64', '10.9.8.7', '127.0.0.1', '104.16.0.1']);
cidr_check('I1 import ok', !empty($res['success']) && (int) $res['data']['imported'] === 5 && (int) $res['data']['skipped'] === 8, json_encode($res['data'] ?? $res));
cidr_check('I2 valid ranges imported normalized', $stored('198.51.100.0/24') === 1 && $stored('2001:db8:bb::/48') === 1 && $stored('2001:DB8:BB::/48') === 0 && $stored('203.0.113.0/24') === 1 && $stored('203.0.113.5/24') === 0);
cidr_check('I3 bad ranges skipped', $stored('10.0.0.0/16') === 0 && $stored('0.0.0.0/0') === 0 && $stored('not-an-ip') === 0);
cidr_check('I4 valid single IP imported', $stored('198.51.100.77') === 1);
cidr_check('I5 protected single IPs skipped on import (private, loopback, Cloudflare)', $stored('10.9.8.7') === 0 && $stored('127.0.0.1') === 0 && $stored('104.16.0.1') === 0 && $stored('::ffff:127.0.0.1') === 0);
cidr_check('I6 v4 /15 skipped, founder /64 with host bits imported normalized', $stored('45.6.0.0/15') === 0 && $stored('2001:8f8:1e37:15ef::/64') === 1 && $stored('2001:8f8:1e37:15ef:1::9/64') === 0);
// ─── Unblock by value (order meta box / popup button) ───
$del = function ($v) use ($ajax) {
    return $ajax('cg_handle_delete_blocked_item_ajax', [
        'nonce'      => wp_create_nonce('cg_delete_blocked_item_nonce'),
        'block_type' => 'ip',
        'value'      => $v,
    ]);
};
$uu0 = (int) (get_transient('cg_api_cache')['usage']['fraud_ips'] ?? -1);
$r = $del('198.51.100.78');
cidr_check('U1 unblock of an IP inside a range: refused, names the range, range kept, usage unchanged', $refused($r, '198.51.100.0/24') && $stored('198.51.100.0/24') === 1 && (int) (get_transient('cg_api_cache')['usage']['fraud_ips'] ?? -1) === $uu0, json_encode($r));
$r = $del('198.51.100.77');
cidr_check('U2 unblock of an exact IP row works as before', !empty($r['success']) && $stored('198.51.100.77') === 0 && $stored('198.51.100.0/24') === 1, json_encode($r));
$uu1 = (int) (get_transient('cg_api_cache')['usage']['fraud_ips'] ?? -1);
$r = $del('203.0.112.50');
$r2 = $del('203.0.112.50');
cidr_check('U3 unblock of a value that is not stored: error, usage not decremented (repeat clicks)', $refused($r, 'not in the blocklist') && $refused($r2, 'not in the blocklist') && (int) (get_transient('cg_api_cache')['usage']['fraud_ips'] ?? -1) === $uu1, json_encode($r));

// ─── 6. Admin screens use the same lookup ───
cidr_cleanup();
cidr_insert('203.0.113.0/24');
$order = wc_create_order();
$order->set_customer_ip_address('203.0.113.60');
$order->save();
$order_miss = wc_create_order();
$order_miss->set_customer_ip_address('203.0.114.60');
$order_miss->save();
$render = function ($cb) {
    ob_start();
    $ret = $cb();
    $out = ob_get_clean();
    return (string) $out . (is_string($ret) ? $ret : '');
};
$h = $render(function () { return cg_render_popup_block_buttons('203.0.113.60', '', ''); });
$hm = $render(function () { return cg_render_popup_block_buttons('203.0.114.60', '', ''); });
$idx = cidr_insert('192.0.2.210');
$hx = $render(function () { return cg_render_popup_block_buttons('192.0.2.210', '', ''); });
cidr_check('S1 order popup: IP in range shows "Blocked by range", no Unblock button; miss shows neither', strpos($h, 'cg-blocked-by-range') !== false && strpos($h, '203.0.113.0/24') !== false && strpos($h, 'cg-popup-unblock-btn') === false && strpos($hm, 'cg-popup-unblock-btn') === false && strpos($hm, 'cg-blocked-by-range') === false);
cidr_check('S1b order popup: exact IP row keeps the Unblock button', strpos($hx, 'cg-popup-unblock-btn') !== false && strpos($hx, 'cg-blocked-by-range') === false);
$h = $render(function () use ($order) { return cg_render_fraud_blocker_meta_box_content($order); });
$hm = $render(function () use ($order_miss) { return cg_render_fraud_blocker_meta_box_content($order_miss); });
cidr_check('S2 order meta box: IP in range shows "Blocked by range", no Unblock button', strpos($h, 'cg-blocked-by-range') !== false && strpos($h, '203.0.113.0/24') !== false && substr_count($h, 'dashicons-unlock') === 0 && substr_count($hm, 'dashicons-unlock') === 0 && strpos($hm, 'cg-blocked-by-range') === false, substr_count($h, 'dashicons-unlock') . '/' . substr_count($hm, 'dashicons-unlock'));
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
$script_flag = function ($order_id) {
    global $wp_scripts;
    $wp_scripts = null;
    unset($GLOBALS['post']);
    $_GET = ['post' => $order_id];
    set_current_screen('shop_order');
    cg_enqueue_admin_assets('post.php');
    $data = (string) wp_scripts()->get_data('cg-admin-tracker', 'data');
    $_GET = [];
    // wp_localize_script() sends true as "1" and false as "".
    if (strpos($data, '"is_ip_blocked":"1"') !== false) {
        return 'true';
    }
    return strpos($data, '"is_ip_blocked":""') !== false ? 'false' : 'missing';
};
$f1 = $script_flag($order->get_id());
$f2 = $script_flag($order_miss->get_id());
cidr_check('S3 single-order screen flags IP in range', $f1 === 'true' && $f2 === 'false', $f1 . '/' . $f2);
$order->delete(true);
$order_miss->delete(true);

cidr_cleanup();
if ($cache_before === false) {
    delete_transient('cg_api_cache');
} else {
    set_transient('cg_api_cache', $cache_before, DAY_IN_SECONDS);
}
wp_set_current_user(0);
echo "\nRESULT pass=" . $GLOBALS['R']['pass'] . ' fail=' . $GLOBALS['R']['fail'] . "\n";
