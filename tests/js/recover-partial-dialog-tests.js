/**
 * Partial-recover confirm dialog: product names are checkout data and must
 * be shown as plain text, never parsed as HTML.
 *
 * Runs the real cgConfirm module from assets/js/admin-tracker.js in a small
 * fake DOM (no browser, no network) and checks the recover click handler.
 *   node tests/js/recover-partial-dialog-tests.js [plugin_dir]
 */
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const dir = process.argv[2] || path.join(__dirname, '..', '..');
const src = fs.readFileSync(path.join(dir, 'assets/js/admin-tracker.js'), 'utf8');
const results = [];
function ok(id, name, pass, detail) { results.push([id, name, pass ? 'PASS' : 'FAIL', detail]); }

const htmlWrites = [];
function el(tag) {
    const e = {
        tagName: tag, children: [], style: {}, className: '', _text: '', parentNode: null,
        appendChild(c) { c.parentNode = e; e.children.push(c); return c; },
        removeChild(c) { e.children = e.children.filter((x) => x !== c); c.parentNode = null; },
        addEventListener() {}, removeEventListener() {}, setAttribute() {}, focus() {}, select() {},
        get textContent() { return e._text; },
        set textContent(v) { e._text = String(v); },
        get innerHTML() { return e._text; },
        set innerHTML(v) { htmlWrites.push({ tag, value: String(v) }); e._text = String(v); },
    };
    return e;
}
const body = el('body');
const document = { body, createElement: el, addEventListener() {}, removeEventListener() {} };
const sandbox = { document, setTimeout: () => 0, Promise };
sandbox.window = sandbox;

// 2B is the cgConfirm module; run it alone.
const start = src.indexOf('/* --- 2B.');
const end = src.indexOf('/* --- 2C.');
ok('J0', 'cgConfirm module found in admin-tracker.js', start >= 0 && end > start, `start=${start} end=${end}`);
vm.runInNewContext(src.slice(start, end), sandbox);

const hostile = '<img src=x onerror=alert(1)><script>alert(2)</script> & "Co"';
const msg = 'These products no longer exist and will not be added:\n• ' + hostile + ' ×1\n\nCart total: $600.00\nNew order total: $100.00';
sandbox.cgConfirm.show({ title: 'Some products were not found', message: msg, preLine: true, confirmText: 'Create order with the rest', cancelText: 'Cancel', danger: true });
const overlay = body.children[body.children.length - 1];
const dialog = overlay && overlay.children[0];
const p = dialog && dialog.children.find((c) => c.className === 'cg-confirm-dialog__message');
ok('J1', 'dialog message is set as text: hostile name kept verbatim, no innerHTML write',
    !!p && p.textContent === msg && htmlWrites.length === 0,
    `innerHTML_writes=${JSON.stringify(htmlWrites)}`);
ok('J2', 'preLine keeps the line breaks (white-space: pre-line); buttons have the spec labels',
    !!p && p.style.whiteSpace === 'pre-line' && overlay._confirmBtn.textContent === 'Create order with the rest' && overlay._cancelBtn.textContent === 'Cancel',
    `ws=${p && p.style.whiteSpace} confirm=${overlay && overlay._confirmBtn.textContent}`);

// The recover click handler: names reach the page only through cgConfirm.
const h0 = src.indexOf("$(document).on('click', '.cg-recover-order'");
const h1 = src.indexOf('$(document).on(', h0 + 10);
const handler = h0 >= 0 ? src.slice(h0, h1 > h0 ? h1 : undefined) : '';
ok('J3', 'recover handler: preview first, names only via cgConfirm, no HTML sinks, confirm_partial sent',
    handler.includes("action: 'cg_recover_preview'") && handler.includes('cgConfirm.show(') && handler.includes("confirm_partial: '1'")
    && !/innerHTML|\.html\(|\.append\(|Html\(|allowHtml/.test(handler),
    `handler_len=${handler.length}`);

for (const r of results) console.log(r.join(' | '));
const f = results.filter((r) => r[2] !== 'PASS').length;
console.log(`SUMMARY ${results.length - f}/${results.length} PASS`);
process.exitCode = f ? 1 : 0;
