/** Offline mini-DOM behavior for the settings page's production clipboard glue. */
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const root = process.argv[2] || path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const source = fs.readFileSync(path.join(root, 'src/Admin/PaynowSettings.php'), 'utf8');
const match = source.match(/<script>([\s\S]*?)<\/script>/);
if (!match) {
    console.log(JSON.stringify({ pass: 0, failed: ['production clipboard script exists'] }));
    process.exit(1);
}
const script = match[1].replace(/<\?php echo wp_json_encode\([\s\S]*?\); \?>/, JSON.stringify({ copied: 'Copied', failed: 'Copy failed' }));
let pass = 0;
const failed = [];
function check(label, ok) {
    if (ok) { ++pass; console.log('[PASS] ' + label); }
    else { failed.push(label); console.log('[FAIL] ' + label); }
}
async function scenario(mode, clickIndex = 0, missing = false) {
    const copied = [];
    const selected = [];
    const focused = [];
    const ids = ['paynow-store-callback-url', 'paynow-status-callback-url', 'paynow-map-url'];
    const values = [
        'https://example.invalid/wp-json/ys-ecommerce/v1/paynow/store-callback',
        'https://example.invalid/?rest_route=/ys-ecommerce/v1/paynow/status-callback&token=' + 't'.repeat(48),
        'https://example.invalid/wp-json/ys-ecommerce-headless/v1/stores/paynow/map-url'
    ];
    const elements = new Map();
    const buttons = ids.map((id, i) => {
        elements.set(id, { value: values[i], focus() { focused.push('input:' + id); }, select() { selected.push(id); }, setSelectionRange(start, end) { selected.push([start, end]); } });
        elements.set(id + '-feedback', { textContent: '' });
        return { listeners: {}, getAttribute(key) { return key === 'data-paynow-copy-target' ? id : null; }, addEventListener(event, fn) { this.listeners[event] = fn; }, focus() { focused.push('button:' + id); } };
    });
    if (missing) { elements.delete(ids[clickIndex] + '-feedback'); }
    const navigator = {};
    if (mode !== 'no-api') {
        navigator.clipboard = { writeText(value) {
            if (mode === 'sync-error') { throw new Error('synthetic clipboard rejection'); }
            copied.push(value);
            return mode === 'rejected' ? Promise.reject(new Error('synthetic clipboard rejection')) : Promise.resolve();
        } };
    }
    const context = {
        document: { querySelectorAll() { return buttons; }, getElementById(id) { return elements.get(id); }, execCommand(command) { selected.push(command); return mode !== 'failed'; } },
        navigator,
        window: { isSecureContext: mode !== 'failed' },
    };
    vm.runInNewContext(script, context, { timeout: 1000 });
    buttons[clickIndex].listeners.click();
    await Promise.resolve(); await Promise.resolve(); await Promise.resolve();
    return { copied, selected, focused, expected: values[clickIndex], feedback: elements.get(ids[clickIndex] + '-feedback')?.textContent, id: ids[clickIndex] };
}

for (let i = 0; i < 3; i++) {
    const r = await scenario('success', i);
    check('copy entry ' + i + ' sends exact complete URL', r.copied.length === 1 && r.copied[0] === r.expected);
    check('copy entry ' + i + ' reports success and returns focus', r.feedback === 'Copied' && r.focused.at(-1) === 'button:' + r.id);
    check('copy entry ' + i + ' avoids fallback on success', r.selected.length === 0);
}
for (const mode of ['rejected', 'no-api', 'sync-error']) {
    const r = await scenario(mode, 1);
    check(mode + ' uses existing input fallback', r.selected.includes(r.id) && r.selected.includes('copy'));
    check(mode + ' fallback selects full URL including token', r.selected.some(v => Array.isArray(v) && v[0] === 0 && v[1] === r.expected.length));
    check(mode + ' reports copied and restores button focus', r.feedback === 'Copied' && r.focused.at(-1) === 'button:' + r.id);
}
const blocked = await scenario('failed');
check('failed browser copy gives failure feedback', blocked.feedback === 'Copy failed');
check('insecure context does not call Clipboard API', blocked.copied.length === 0);
const absent = await scenario('success', 0, true);
check('missing feedback target performs zero clipboard calls', absent.copied.length === 0 && absent.selected.length === 0);
check('clipboard glue does not request network or native dialogs', !/\b(?:fetch|XMLHttpRequest|alert|confirm|prompt)\s*\(/.test(script));
console.log(JSON.stringify({ pass, failed }));
process.exit(failed.length ? 1 : 0);
