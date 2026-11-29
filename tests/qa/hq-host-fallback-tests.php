<?php
/**
 * HQ host move (czbd.app expires 2026-12-22 and is not renewed):
 * the plugin talks to li.coderzonebd.com. li.czbd.app is used only when the
 * new host cannot be reached at all (DNS / connect / TLS failure) and only
 * before CG_HQ_LEGACY_FALLBACK_UNTIL. Never after that date, never on a
 * timeout (customer paths must not wait twice), never on an HTTP answer
 * (including a redirect or an HTML page). HQ requests do not follow
 * redirects. Plugin analytics uses the same host constant and never falls back.
 *
 * Run on a local test site only (never production):
 *   wp eval-file tests/qa/hq-host-fallback-tests.php
 * HTTP is answered by a pre_http_request filter in this process; nothing
 * leaves the machine. Options are restored at the end.
 */
if (!defined('ABSPATH')) {
    exit;
}
$GLOBALS['QA_ORIG'] = [];
foreach (['cg_plugin_options', 'cg_license_status'] as $o) {
    $GLOBALS['QA_ORIG'][$o] = get_option($o, null);
}
$GLOBALS['QA_PASS'] = 0; $GLOBALS['QA_FAIL'] = 0;
function ok($id, $name, $cond, $detail = '') {
    if ($cond) { $GLOBALS['QA_PASS']++; echo "$id | PASS | $name\n"; }
    else { $GLOBALS['QA_FAIL']++; echo "$id | FAIL | $name | $detail\n"; }
}

const QA_NEW = 'li.coderzonebd.com';
const QA_OLD = 'li.czbd.app';
// $GLOBALS['QA_PLAN'][host] = 'ok' | 'ok500' | 'r302' | 'html' | 'dns' | 'connect' | 'tls' | 'timeout'
$GLOBALS['QA_PLAN'] = [];
$GLOBALS['QA_LOG'] = [];
add_filter('pre_http_request', function ($pre, $args, $url) {
    $host = (string) parse_url($url, PHP_URL_HOST);
    $GLOBALS['QA_LOG'][] = ['host' => $host, 'path' => (string) parse_url($url, PHP_URL_PATH), 'args' => $args];
    $plan = $GLOBALS['QA_PLAN'][$host] ?? 'dns';
    switch ($plan) {
        case 'ok':
            return ['headers' => [], 'body' => wp_json_encode(['from' => $host]), 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
        case 'ok500':
            return ['headers' => [], 'body' => wp_json_encode(['message' => 'boom']), 'response' => ['code' => 500, 'message' => 'Internal Server Error'], 'cookies' => [], 'filename' => null];
        case 'r302':
            return ['headers' => ['location' => 'https://example.invalid/landing'], 'body' => '', 'response' => ['code' => 302, 'message' => 'Found'], 'cookies' => [], 'filename' => null];
        case 'html':
            return ['headers' => ['content-type' => 'text/html'], 'body' => '<html><body>parked</body></html>', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
        case 'connect':
            return new WP_Error('http_request_failed', 'cURL error 7: Failed to connect to ' . $host . ' port 443: Connection refused');
        case 'tls':
            return new WP_Error('http_request_failed', 'cURL error 60: SSL certificate problem: unable to get local issuer certificate');
        case 'timeout':
            return new WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 5001 milliseconds with 0 bytes received');
        default:
            return new WP_Error('http_request_failed', 'cURL error 6: Could not resolve host: ' . $host);
    }
}, PHP_INT_MAX, 3);

function qa_hosts() { return array_map(function ($x) { return $x['host']; }, $GLOBALS['QA_LOG']); }
function qa_run($plan, $now) {
    $GLOBALS['QA_PLAN'] = $plan; $GLOBALS['QA_LOG'] = [];
    $GLOBALS['cg_hq_now_override'] = $now;
    $r = cg_call_hq_api('/sites/courier-check', ['phone_number' => '01700000000'], 'POST', true);
    unset($GLOBALS['cg_hq_now_override']);
    return $r;
}

$opts = get_option('cg_plugin_options', []);
$opts = is_array($opts) ? $opts : [];
$opts['api_key'] = 'qa-test-key-not-real';
update_option('cg_plugin_options', $opts);

$until = defined('CG_HQ_LEGACY_FALLBACK_UNTIL') ? (int) CG_HQ_LEGACY_FALLBACK_UNTIL : 0;
$before = $until - DAY_IN_SECONDS;

// H0: constants.
ok('H0a', 'CG_HEADQUARTERS_URL is https://li.coderzonebd.com', CG_HEADQUARTERS_URL === 'https://' . QA_NEW, var_export(CG_HEADQUARTERS_URL, true));
ok('H0b', 'CG_HQ_LEGACY_URL is https://li.czbd.app', defined('CG_HQ_LEGACY_URL') && CG_HQ_LEGACY_URL === 'https://' . QA_OLD);
ok('H0c', 'fallback ends 2026-12-21T00:00:00Z (before the 2026-12-22 expiry)', $until === gmmktime(0, 0, 0, 12, 21, 2026), 'until=' . $until);

// H1: new host answers -> one request, to the new host.
$r = qa_run([QA_NEW => 'ok', QA_OLD => 'ok'], $before);
ok('H1', 'new host up: one request, to the new host', qa_hosts() === [QA_NEW] && is_array($r) && ($r['from'] ?? '') === QA_NEW, json_encode(qa_hosts()));

// H2: before the cutoff, new host unreachable -> same request repeated once on the old host.
foreach (['dns', 'connect', 'tls'] as $kind) {
    $r = qa_run([QA_NEW => $kind, QA_OLD => 'ok'], $before);
    $log = $GLOBALS['QA_LOG'];
    $same = count($log) === 2
        && $log[0]['path'] === $log[1]['path']
        && ($log[0]['args']['method'] ?? '') === ($log[1]['args']['method'] ?? '')
        && ($log[0]['args']['body'] ?? '') === ($log[1]['args']['body'] ?? '')
        && ($log[0]['args']['headers'] ?? []) === ($log[1]['args']['headers'] ?? []);
    ok("H2-$kind", "before cutoff, $kind failure on new host: falls back once to old host with the same request", qa_hosts() === [QA_NEW, QA_OLD] && $same && is_array($r) && ($r['from'] ?? '') === QA_OLD, json_encode(qa_hosts()));
}

// H3: a timeout never falls back (customer checkout must not wait twice).
$r = qa_run([QA_NEW => 'timeout', QA_OLD => 'ok'], $before);
ok('H3', 'before cutoff, timeout on new host: no fallback', qa_hosts() === [QA_NEW] && is_wp_error($r), json_encode(qa_hosts()));

// H4: an HTTP answer from the new host is final.
$r = qa_run([QA_NEW => 'ok500', QA_OLD => 'ok'], $before);
ok('H4', 'before cutoff, HTTP 500 from new host: no fallback', qa_hosts() === [QA_NEW] && is_wp_error($r), json_encode(qa_hosts()));

// H5: from the cutoff on, the old host is never contacted.
foreach ([$until, $until + 400 * DAY_IN_SECONDS] as $i => $t) {
    $r = qa_run([QA_NEW => 'dns', QA_OLD => 'ok'], $t);
    ok("H5-$i", 'at/after cutoff, new host unreachable: old host never contacted', qa_hosts() === [QA_NEW] && is_wp_error($r), json_encode(qa_hosts()));
}

// H6: both down -> the error names the new host's failure.
$r = qa_run([QA_NEW => 'dns', QA_OLD => 'connect'], $before);
ok('H6', 'both hosts down: error is returned (from the new host)', is_wp_error($r) && strpos($r->get_error_message(), QA_NEW) !== false, is_wp_error($r) ? $r->get_error_message() : 'not error');

// H7: real clock (no override) behaves like the date says.
$GLOBALS['QA_PLAN'] = [QA_NEW => 'dns', QA_OLD => 'ok']; $GLOBALS['QA_LOG'] = [];
cg_call_hq_api('/sites/status', [], 'GET', true);
$expect = time() < $until ? [QA_NEW, QA_OLD] : [QA_NEW];
ok('H7', 'real clock: fallback only while time() < cutoff', qa_hosts() === $expect, json_encode(qa_hosts()));

// H8: analytics goes to the host in CG_HEADQUARTERS_URL and never falls back,
// before or after the cutoff.
$GLOBALS['QA_PLAN'] = [QA_NEW => 'dns', QA_OLD => 'ok']; $GLOBALS['QA_LOG'] = [];
$GLOBALS['cg_hq_now_override'] = $before;
cg_send_plugin_analytics('weekly_analytics');
$a1 = $GLOBALS['QA_LOG'];
$GLOBALS['QA_LOG'] = [];
$GLOBALS['cg_hq_now_override'] = $until;
cg_send_plugin_analytics('weekly_analytics');
$a2 = $GLOBALS['QA_LOG'];
unset($GLOBALS['cg_hq_now_override']);
$const_host = (string) parse_url(CG_HEADQUARTERS_URL, PHP_URL_HOST);
$hosts1 = array_map(function ($x) { return $x['host']; }, $a1);
$hosts2 = array_map(function ($x) { return $x['host']; }, $a2);
ok('H8', 'analytics: one request to the CG_HEADQUARTERS_URL host, no fallback before or after cutoff', $hosts1 === [$const_host] && $hosts2 === [$const_host] && $const_host === QA_NEW && ($a1[0]['path'] ?? '') === '/api/v1/plugin-analytics/', json_encode([$hosts1, $hosts2]));
ok('H8r', 'analytics request is sent with redirection = 0', isset($a1[0]['args']) && array_key_exists('redirection', $a1[0]['args']) && (int) $a1[0]['args']['redirection'] === 0, json_encode($a1[0]['args']['redirection'] ?? null));

// R1: a redirect from the new host is not followed, is not a fallback trigger,
// and is returned as an error. The API key is never sent to the redirect target.
$r = qa_run([QA_NEW => 'r302', QA_OLD => 'ok'], $before);
$log = $GLOBALS['QA_LOG'];
$data = is_wp_error($r) ? $r->get_error_data() : null;
ok('R1', 'before cutoff, 302 from new host: no redirect follow, no fallback, error with status 302', qa_hosts() === [QA_NEW] && is_wp_error($r) && is_array($data) && (int) ($data['status'] ?? 0) === 302 && array_key_exists('redirection', $log[0]['args']) && (int) $log[0]['args']['redirection'] === 0, json_encode(['hosts' => qa_hosts(), 'redirection' => $log[0]['args']['redirection'] ?? null, 'err' => is_wp_error($r) ? $r->get_error_code() : gettype($r)]));
$GLOBALS['QA_PLAN'] = [QA_NEW => 'r302', QA_OLD => 'ok']; $GLOBALS['QA_LOG'] = [];
$GLOBALS['cg_hq_now_override'] = $before;
cg_call_hq_api('/sites/status', [], 'GET', true);
cg_call_hq_api('/sites/register', ['domain' => 'example.com'], 'POST', false);
unset($GLOBALS['cg_hq_now_override']);
$all_zero = true;
foreach ($GLOBALS['QA_LOG'] as $e) {
    if (!array_key_exists('redirection', $e['args']) || (int) $e['args']['redirection'] !== 0) { $all_zero = false; }
}
ok('R1b', 'every HQ API request (status, register) is sent with redirection = 0', count($GLOBALS['QA_LOG']) === 2 && $all_zero, json_encode(array_map(function ($e) { return $e['args']['redirection'] ?? null; }, $GLOBALS['QA_LOG'])));

// R2: an HTML page with HTTP 200 (e.g. what a followed redirect or a parking
// page would return) is not a fallback trigger, and the signed status sync
// treats it as an error (fail-closed, as in 1.4.2).
if (!function_exists('cg_fetch_hq_configuration')) {
    require_once CG_ADMIN_DIR . 'admin-settings-page.php';
}
update_option('cg_license_status', 'active');
$sentinel = ['qa_sentinel' => 'r2'];
set_transient('cg_api_cache', $sentinel, HOUR_IN_SECONDS);
$GLOBALS['QA_PLAN'] = [QA_NEW => 'html', QA_OLD => 'ok']; $GLOBALS['QA_LOG'] = [];
$GLOBALS['cg_hq_now_override'] = $before;
$cfg = cg_fetch_hq_configuration();
unset($GLOBALS['cg_hq_now_override']);
$st = (string) get_option('cg_license_status', '');
$cache_after = get_transient('cg_api_cache');
ok('R2', 'before cutoff, HTML 200 from new host: no fallback, status sync fails closed', qa_hosts() === [QA_NEW] && $cfg === false && strpos($st, 'failed: ') === 0, json_encode(['hosts' => qa_hosts(), 'cfg' => $cfg, 'status' => $st]));
ok('R2c', 'HTML 200: cg_api_cache is not written (never cached as Pro lost)', $cache_after === $sentinel, json_encode(['cache_untouched' => $cache_after === $sentinel]));

// R2d: a 302 on the signed status sync gives config false and does not
// write the plan cache either.
set_transient('cg_api_cache', $sentinel, HOUR_IN_SECONDS);
$GLOBALS['QA_PLAN'] = [QA_NEW => 'r302', QA_OLD => 'ok']; $GLOBALS['QA_LOG'] = [];
$GLOBALS['cg_hq_now_override'] = $before;
$cfg302 = cg_fetch_hq_configuration();
unset($GLOBALS['cg_hq_now_override']);
$cache302 = get_transient('cg_api_cache');
delete_transient('cg_api_cache');
ok('R2d', '302 on status sync: config false, no fallback, cg_api_cache not written', qa_hosts() === [QA_NEW] && $cfg302 === false && $cache302 === $sentinel, json_encode(['hosts' => qa_hosts(), 'cfg' => $cfg302, 'cache_untouched' => $cache302 === $sentinel]));

// H9: the old host name appears in plugin code only where the constant is defined.
$root = rtrim(CG_PLUGIN_DIR, '/');
$hits = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $p = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
    if (substr($p, -4) !== '.php' || strpos($p, 'tests/') === 0 || strpos($p, 'vendor/') === 0 || strpos($p, 'includes/vendor/') === 0) {
        continue;
    }
    foreach (file($f->getPathname()) as $n => $line) {
        if (stripos($line, 'czbd.app') !== false && strpos(ltrim($line), '//') !== 0 && strpos(ltrim($line), '*') !== 0) {
            $hits[] = $p . ':' . ($n + 1);
        }
    }
}
ok('H9', 'li.czbd.app only in the CG_HQ_LEGACY_URL define', count($hits) === 1 && strpos($hits[0], 'checkoutguard.php:') === 0, json_encode($hits));

foreach ($GLOBALS['QA_ORIG'] as $o => $v) {
    if ($v === null) { delete_option($o); } else { update_option($o, $v); }
}
$t = $GLOBALS['QA_PASS'] + $GLOBALS['QA_FAIL'];
echo "SUMMARY {$GLOBALS['QA_PASS']}/$t " . ($GLOBALS['QA_FAIL'] ? 'FAIL' : 'PASS') . "\n";
