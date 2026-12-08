const assert = require('node:assert/strict');
const { pathToFileURL } = require('node:url');
const path = require('node:path');

const handlers = {};
global.window = {
    jQuery: () => ({ on: (name, callback) => { handlers.classic = callback; } }),
    addEventListener: () => {},
};
global.document = {
    hidden: false,
    body: { addEventListener: (name, callback) => { handlers.blocks = callback; } },
    addEventListener: () => {},
};
global.location = { href: 'https://example.test/shop/', origin: 'https://example.test' };

async function main() {
const { mount } = await import(pathToFileURL(path.resolve('assets/cart-trigger.js')).href);
const token = 'a'.repeat(32);
let receipts = [];
let opened = false;
let calls = 0;
const seen = [];
const trigger = mount({
    candidates: [{ id: 8, cartAdd: 45, devices: ['desktop'] }],
    viewer: '/wp-admin/admin-ajax.php?action=tickloom_popups_viewer',
    canOpen: () => !opened,
    device: () => 'desktop',
    request: async (url, options) => {
        calls++;
        assert.equal(options.credentials, 'same-origin');
        assert.equal(options.headers['X-Tickloom-Cart'], '1');
        assert.equal(url.searchParams.has('cart_receipts'), false);
        return { ok: true, json: async () => ({ nonce: 'valid-nonce', cartReceipts: receipts }) };
    },
    open: (id, receipt) => { seen.push([id, receipt.product, receipt.variation]); opened = true; return true; },
});
await new Promise(resolve => setImmediate(resolve));
assert.deepEqual(seen, [], 'an old cart with no new server receipt cannot open the popup');
receipts = [{ token, product: 12, variation: 45 }];
handlers.classic();
handlers.blocks();
await new Promise(resolve => setTimeout(resolve, 120));
assert.deepEqual(seen, [[8, 12, 45]], 'a confirmed variation matches and classic/block signals deduplicate');
trigger.retry();
assert.equal(seen.length, 1, 'the same operation is not opened twice');
assert(calls >= 2);
console.log('PASS WooCommerce cart listener contract');
}
main().catch(error => { console.error(error); process.exitCode = 1; });
