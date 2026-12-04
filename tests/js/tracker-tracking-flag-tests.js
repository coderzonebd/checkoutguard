/**
 * Checkout tracking flag on the browser side (assets/js/tracker.js).
 *
 * Runs the real tracker.js in a small fake jQuery/DOM (no browser, no
 * network) and checks:
 *   - tracking_enabled "" (setting off): no cg_save_checkout_data request,
 *     but the device fingerprint field is still added to the checkout form
 *     and the staff live ratio lookup still asks the server;
 *   - tracking_enabled "1" or missing: the save request is sent (control).
 *   node tests/js/tracker-tracking-flag-tests.js [plugin_dir]
 */
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const dir = process.argv[2] || path.join(__dirname, '..', '..');
const src = fs.readFileSync(path.join(dir, 'assets/js/tracker.js'), 'utf8');
const results = [];
function ok(id, name, pass, detail) { results.push([id, name, pass ? 'PASS' : 'FAIL', detail]); }

const FORM_SEL_PART = 'form.checkout';
const PHONE = '01700000000';

// One run of tracker.js with the given localized params.
function run(params) {
    const posts = [];
    const appended = [];
    const handlers = [];
    const values = { '#billing_first_name': 'QA', '#billing_phone': PHONE };

    function coll(sel, el) {
        const isForm = typeof sel === 'string' && sel.indexOf(FORM_SEL_PART) !== -1;
        const hasVal = typeof sel === 'string' && Object.prototype.hasOwnProperty.call(values, sel);
        const c = {
            length: isForm || hasVal || el ? 1 : 0,
            val() { return el ? el.value : (hasVal ? values[sel] : undefined); },
            on(events, a, b) { handlers.push({ events, sel: typeof a === 'string' ? a : null, fn: typeof a === 'function' ? a : b }); return c; },
            each(fn) { if (isForm) { fn.call({ form: true }, 0, {}); } return c; },
            find() { return coll(null); },
            append(html) { appended.push(String(html)); return c; },
            siblings() { return coll(null); }, closest() { return coll(null); }, next() { return coll(null); },
            after() { return c; }, html() { return c; }, show() { return c; }, hide() { return c; },
            attr() { return c; }, prop() { return c; }, is() { return false; }, trigger() { return c; },
        };
        return c;
    }
    function $(arg) {
        if (typeof arg === 'function') { arg($); return; }
        if (arg && arg.form) { return coll(FORM_SEL_PART); }
        if (arg && arg.phone) { return coll(null, arg); }
        return coll(arg);
    }
    $.post = function (url, data) {
        posts.push(data && data.action);
        const p = { done() { return p; }, fail() { return p; }, always() { return p; } };
        return p;
    };
    $.ajaxPrefilter = function () {};

    const store = {};
    const sandbox = {
        jQuery: $,
        cg_checkout_params: params,
        document: { body: {}, cookie: '', addEventListener() {} },
        localStorage: { getItem: (k) => store[k] || null, setItem: (k, v) => { store[k] = String(v); }, removeItem: (k) => { delete store[k]; } },
        navigator: { userAgent: 'qa', language: 'en', hardwareConcurrency: 4, platform: 'qa', plugins: [] },
        screen: { width: 1, height: 1, colorDepth: 24 },
        // Timers run at once: the 1.5 s first send and the debounces.
        setTimeout: (fn) => { fn(); return 0; },
        clearTimeout: () => {},
        location: { hostname: 'example.test' },
        Math, Date, JSON, String, Number, Array, Object, parseInt, encodeURIComponent,
    };
    sandbox.window = sandbox;
    vm.runInNewContext(src, sandbox, { filename: 'tracker.js' });

    // Fire every body-level field handler once (input/change/blur on a field).
    handlers.filter((h) => h.sel && /billing_first_name/.test(h.sel)).forEach((h) => h.fn.call({}, {}));
    // A phone input event on the delegated live ratio handler.
    handlers.filter((h) => h.sel && /billing_phone/.test(h.sel) && /input/.test(h.events)).forEach((h) => h.fn.call({ phone: true, value: PHONE }, {}));
    return { posts, appended };
}

const base = { ajax_url: '/wp-admin/admin-ajax.php', save_data_nonce: 'n', live_ratio_enabled: '1', live_ratio_check_nonce: 'r' };
const count = (a, v) => a.filter((x) => x === v).length;

let r;
try {
    r = run(Object.assign({}, base, { tracking_enabled: '' }));
    ok('J1', 'tracking off: no cg_save_checkout_data request', count(r.posts, 'cg_save_checkout_data') === 0, 'posts=' + JSON.stringify(r.posts));
    ok('J2', 'tracking off: fingerprint field still added to the checkout form', r.appended.some((h) => /name="cg_device_fingerprint"/.test(h)), 'appended=' + r.appended.length);
    ok('J3', 'tracking off: staff live ratio lookup still sent', count(r.posts, 'cg_live_ratio_check') >= 1, 'posts=' + JSON.stringify(r.posts));

    r = run(Object.assign({}, base, { tracking_enabled: '1' }));
    ok('J4', 'tracking on: save request sent (control)', count(r.posts, 'cg_save_checkout_data') >= 1, 'posts=' + JSON.stringify(r.posts));

    r = run(Object.assign({}, base));
    ok('J5', 'tracking_enabled missing (older cached params): save request sent', count(r.posts, 'cg_save_checkout_data') >= 1, 'posts=' + JSON.stringify(r.posts));
} catch (e) {
    ok('RUN', 'tracker.js ran in the fake DOM', false, String(e && e.stack || e).split('\n').slice(0, 3).join(' | '));
}

results.forEach((x) => console.log(x.join(' | ')));
const fail = results.filter((x) => x[2] !== 'PASS').length;
console.log('SUMMARY ' + (results.length - fail) + '/' + results.length + ' PASS');
process.exitCode = fail ? 1 : 0;
