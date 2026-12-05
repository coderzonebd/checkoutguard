<?php
/**
 * HQ settings in a verified GET /sites/status must never wipe local options.
 * On dev 53bb888 cg_sync_with_hq() writes all four options whenever a
 * settings key is present (admin-settings-page.php:102-110): settings: []
 * (or any key left out) turns checkout tracking, fraud blocker and courier
 * service off and resets data retention to 90. Rule: only a key that HQ
 * actually sends (not null) is applied; a missing key, an empty settings
 * object or a settings value that is not an object leaves the local value
 * as it is. An explicit false from HQ is still applied.
 *
 * Run on a local machine only (never production), plain PHP CLI, no WordPress:
 *   php tests/qa/hq-settings-no-overwrite-tests.php [plugin_dir]
 * WordPress functions and HTTP are stubbed in memory; nothing leaves the
 * machine. The signing keypair is made fresh by this test (libsodium); no
 * real HQ key is used.
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
if (!function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "libsodium missing\n");
    exit(2);
}
$KP = sodium_crypto_sign_keypair();
$SK = sodium_crypto_sign_secretkey($KP);
define('ABSPATH', '/tmp/');
define('MINUTE_IN_SECONDS', 60); define('HOUR_IN_SECONDS', 3600); define('DAY_IN_SECONDS', 86400); define('WEEK_IN_SECONDS', 604800);
define('CG_HQ_PUBLIC_KEY', base64_encode(sodium_crypto_sign_publickey($KP)));
define('CG_HEADQUARTERS_URL', 'http://hq.invalid');
define('CG_PRODUCT_SLUG', 'checkoutguard');
define('CG_COURIER_AUTH_REJECT_TRANSIENT', 'cg_courier_auth_reject'); // checkoutguard.php defines it; utils.php reads it on every HQ answer
if (!defined('CG_VERSION')) { define('CG_VERSION', '0.0.0-qa'); } // checkoutguard.php defines it; utils.php may send it as X-CG-Version
$GLOBALS['__opt'] = []; $GLOBALS['__tr'] = []; $GLOBALS['__resp'] = null; $GLOBALS['__hits'] = [];
function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['__opt']) ? $GLOBALS['__opt'][$k] : $d; }
// With __sanitize set, cg_plugin_options goes through the register_setting()
// sanitize callback, as it does in wp-admin (admin_init, also on admin-ajax).
$GLOBALS['__sanitize'] = false;
function update_option($k, $v, $a = null) { if ($k === 'cg_plugin_options' && $GLOBALS['__sanitize']) { $v = cg_sanitize_and_sync_settings($v); } $GLOBALS['__opt'][$k] = $v; return true; }
function delete_option($k) { unset($GLOBALS['__opt'][$k]); return true; }
function get_transient($k) { return $GLOBALS['__tr'][$k] ?? false; }
function set_transient($k, $v, $t = 0) { $GLOBALS['__tr'][$k] = $v; return true; }
function delete_transient($k) { unset($GLOBALS['__tr'][$k]); return true; }
function add_action(...$a) {} function add_filter(...$a) {}
function __($s, $d = null) { return $s; } function esc_html($s) { return $s; } function esc_html__($s, $d = null) { return $s; }
function wp_date($f, $ts) { return gmdate($f, $ts); }
function apply_filters($h, $v) { return $v; }
function wp_cache_delete(...$a) {}
function wp_next_scheduled(...$a) { return false; } function wp_schedule_single_event(...$a) { return true; } function wp_clear_scheduled_hook(...$a) { return 0; }
function maybe_unserialize($v) { if (!is_string($v)) return $v; $u = @unserialize($v); return ($u !== false || $v === 'b:0;') ? $u : $v; }
function sanitize_key($k) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $k)); }
function sanitize_text_field($s) { return trim((string) $s); }
function sanitize_textarea_field($s) { return trim((string) $s); }
function current_time($t, $gmt = 0) { return $t === 'mysql' ? gmdate('Y-m-d H:i:s') : time(); }
function get_site_url() { return 'https://shop.example.test'; }
function wp_rand($a = 0, $b = 0) { return random_int($a, $b); }
function absint($v) { return abs((int) $v); }
function is_wp_error($v) { return $v instanceof WP_Error; }
class WP_Error { public $c; public $m; function __construct($c = '', $m = '') { $this->c = $c; $this->m = $m; } function get_error_message() { return $this->m; } function get_error_code() { return $this->c; } }
function wp_remote_request($url, $args) {
    $GLOBALS['__hits'][] = parse_url($url, PHP_URL_PATH);
    $r = $GLOBALS['__resp'];
    if (!$r || strpos($url, '/sites/status') === false) return new WP_Error('qa_blocked', 'blocked in test');
    return ['code' => $r[0], 'body' => $r[1], 'headers' => []];
}
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function wp_remote_retrieve_body($r) { return $r['body']; }
function wp_remote_retrieve_header($r, $h) { return ''; }
class StubWpdb { public $options = 'wp_options'; public $prefix = 'wp_';
  function prepare($q, ...$a) { return $a[0] ?? $q; }
  function get_var($name) { if (!array_key_exists($name, $GLOBALS['__opt'])) return null; $v = $GLOBALS['__opt'][$name]; return (is_array($v) || is_object($v)) ? serialize($v) : (string) $v; }
  function query($q) { return 0; } function insert(...$a) { return 1; } }
$GLOBALS['wpdb'] = new StubWpdb();

$dir = $argv[1] ?? dirname(__DIR__, 2);
require $dir . '/includes/utils.php';
require $dir . '/includes/site-key.php';
require $dir . '/includes/admin/admin-settings-page.php';
$pass = 0; $fail = 0;
// Any PHP warning or notice raised by the code under test is a failure (W).
$GLOBALS['__warn'] = [];
set_error_handler(function ($no, $str) { $GLOBALS['__warn'][] = $str; return true; });
function ok($name, $cond, $info = '') { global $pass, $fail; if ($cond) { $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name  $info\n"; } }

// Placeholder key for the stubbed options only; never a real key.
$K = CG_SITEKEY_PREFIX . 'test_placeholder_s';
// Local values that differ from every HQ default, so an overwrite shows.
$LOCAL = ['api_key' => $K, 'enable_checkout_tracking' => true, 'enable_fraud_blocker' => true, 'enable_courier_service' => true, 'data_retention_policy' => 30, 'qa_other' => 'keep'];
$payload = function ($extra = []) { return array_merge(['status' => 'active', 'plan' => 'pro', 'plan_slug' => 'pro', 'iat' => time()], $extra); };
$signed = function ($p) use ($SK) { $ps = json_encode($p); return ['payload_string' => $ps, 'signature' => base64_encode(sodium_crypto_sign_detached($ps, $SK))]; };
$reset = function () use ($LOCAL) { $GLOBALS['__opt'] = ['cg_plugin_options' => $LOCAL]; $GLOBALS['__tr'] = []; };
$sync = function ($p) use ($signed) { $GLOBALS['__resp'] = [200, json_encode($signed($p))]; return cg_sync_with_hq(); };
$o = function () { return get_option('cg_plugin_options', []); };
$same = function ($exp) use ($o) { $a = $o(); ksort($a); ksort($exp); return $a === $exp; };

// S1 no settings key at all: local options untouched.
$reset(); $r = $sync($payload());
ok('S1 signed status without settings: options unchanged', $r === true && $same($LOCAL), json_encode($o()));
// S2 settings: [] (empty object or list): nothing is switched off.
$reset(); $r = $sync($payload(['settings' => []]));
ok('S2 signed status with settings: []: options unchanged', $r === true && $same($LOCAL), json_encode($o()));
$reset(); $GLOBALS['__resp'] = [200, json_encode($signed(['status' => 'active', 'plan' => 'pro', 'plan_slug' => 'pro', 'iat' => time(), 'settings' => new stdClass()]))]; $r = cg_sync_with_hq();
ok('S2b signed status with settings: {}: options unchanged', $r === true && $same($LOCAL), json_encode($o()));
// S3 only one key sent: that key is applied, the others keep the local value.
$reset(); $r = $sync($payload(['settings' => ['checkout_tracking_enabled' => false]]));
ok('S3 only checkout_tracking_enabled=false: tracking off, others unchanged', $r === true && $same(array_merge($LOCAL, ['enable_checkout_tracking' => false])), json_encode($o()));
$reset(); $r = $sync($payload(['settings' => ['data_retention_days' => 365]]));
ok('S3b only data_retention_days=365: retention 365, flags unchanged', $r === true && $same(array_merge($LOCAL, ['data_retention_policy' => 365])), json_encode($o()));
// S4 all keys sent with explicit false: they are applied (an explicit off still works).
$reset(); $r = $sync($payload(['settings' => ['checkout_tracking_enabled' => false, 'fraud_blocker_enabled' => false, 'courier_service_enabled' => false, 'data_retention_days' => 90]]));
ok('S4 all four keys, flags false: all applied, other options kept', $r === true && $same(array_merge($LOCAL, ['enable_checkout_tracking' => false, 'enable_fraud_blocker' => false, 'enable_courier_service' => false, 'data_retention_policy' => 90])), json_encode($o()));
// S5 all keys on from an all-off site: applied.
$GLOBALS['__opt'] = ['cg_plugin_options' => array_merge($LOCAL, ['enable_checkout_tracking' => false, 'enable_fraud_blocker' => false, 'enable_courier_service' => false])]; $GLOBALS['__tr'] = [];
$r = $sync($payload(['settings' => ['checkout_tracking_enabled' => true, 'fraud_blocker_enabled' => true, 'courier_service_enabled' => true, 'data_retention_days' => 30]]));
ok('S5 all four keys, flags true: all applied', $r === true && $same($LOCAL), json_encode($o()));
// S6 settings that is not an object (string, number, true, null): options unchanged.
foreach (['S6a' => 'x', 'S6b' => 1, 'S6c' => true, 'S6d' => null] as $id => $v) {
    $reset(); $r = $sync($payload(['settings' => $v]));
    ok("$id settings = " . json_encode($v) . ': options unchanged', $r === true && $same($LOCAL), json_encode($o()));
}
// S7 unknown keys only: options unchanged.
$reset(); $r = $sync($payload(['settings' => ['some_future_flag' => true]]));
ok('S7 settings with unknown keys only: options unchanged', $r === true && $same($LOCAL), json_encode($o()));
// S8 a key sent as null counts as missing: local value kept.
$reset(); $r = $sync($payload(['settings' => ['fraud_blocker_enabled' => null, 'data_retention_days' => null]]));
ok('S8 keys sent as null: treated as missing, options unchanged', $r === true && $same($LOCAL), json_encode($o()));
// S9 retention must be one of the offered values (0, 30, 90, 365); a
// numeric string is accepted as its integer, anything else keeps the local value.
foreach (['S9a' => ['365', 365], 'S9b' => [0, 0], 'S9c' => ['0', 0]] as $id => $c) {
    $reset(); $r = $sync($payload(['settings' => ['data_retention_days' => $c[0]]]));
    ok("$id data_retention_days = " . json_encode($c[0]) . ": retention {$c[1]} (int)", $r === true && $same(array_merge($LOCAL, ['data_retention_policy' => $c[1]])), json_encode($o()));
}
foreach (['S9d' => 60, 'S9e' => -90, 'S9e2' => '90.5', 'S9f' => 'abc', 'S9g' => 7.5, 'S9h' => '90x', 'S9i' => true, 'S9j' => [90]] as $id => $v) {
    $reset(); $r = $sync($payload(['settings' => ['data_retention_days' => $v, 'fraud_blocker_enabled' => false]]));
    ok("$id data_retention_days = " . json_encode($v) . ': retention kept, other key applied', $r === true && $same(array_merge($LOCAL, ['enable_fraud_blocker' => false])), json_encode($o()));
}
// S10 a signed sync in wp-admin context, where every update_option() of
// cg_plugin_options runs the settings sanitize callback (not a form submit):
// a tracking key HQ does not send keeps the local state, also when it is missing.
$GLOBALS['__sanitize'] = true;
$trk = function () use ($o) { $a = $o(); return array_key_exists('enable_checkout_tracking', $a) ? json_encode($a['enable_checkout_tracking']) : 'missing'; };
foreach (['missing' => null, 'true' => true, 'false' => false] as $st => $v) {
    foreach (['S10a' => ['settings' => ['data_retention_days' => 365]], 'S10b' => ['settings' => ['fraud_blocker_enabled' => false]]] as $id => $extra) {
        $loc = $LOCAL; unset($loc['enable_checkout_tracking']); if ($v !== null) { $loc['enable_checkout_tracking'] = $v; }
        $GLOBALS['__opt'] = ['cg_plugin_options' => $loc]; $GLOBALS['__tr'] = [];
        $r = $sync($payload($extra));
        ok("$id sanitize on, tracking $st, HQ sends no tracking key: tracking stays $st", $r === true && $trk() === $st, $trk());
    }
}
$GLOBALS['__opt'] = ['cg_plugin_options' => array_diff_key($LOCAL, ['enable_checkout_tracking' => 1])]; $GLOBALS['__tr'] = [];
$r = $sync($payload(['settings' => ['checkout_tracking_enabled' => false]]));
ok('S10c sanitize on, tracking missing, HQ sends false: tracking false', $r === true && $trk() === 'false', $trk());
$GLOBALS['__sanitize'] = false;
ok('W no PHP warnings or notices during the syncs', empty($GLOBALS['__warn']), json_encode(array_slice($GLOBALS['__warn'] ?? [], 0, 3)));
ok('Z only /sites/status was answered, nothing left the machine', array_unique($GLOBALS['__hits']) === ['/api/v1/sites/status'], json_encode(array_count_values($GLOBALS['__hits'])));
echo "RESULT $pass/" . ($pass + $fail) . "\n";
exit($fail ? 1 : 0);
