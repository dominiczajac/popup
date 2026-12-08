/* Loaded only when a published popup has a WooCommerce add-to-cart trigger. */
export function mount({ candidates, viewer, canOpen, device, request, open }) {
    const queue = [], seen = new Set();
    let pending = false, again = false, timer;

    function retry() {
        if (!canOpen()) return;
        while (queue.length) {
            const receipt = queue[0];
            const next = candidates.find(item => !receipt.attempted.has(item.id)
                && item.devices.includes(device())
                && (item.cartAdd === receipt.product || item.cartAdd === receipt.variation));
            if (!next) {
                queue.shift();
                continue;
            }
            receipt.attempted.add(next.id);
            if (open(next.id, receipt)) return;
        }
    }

    async function check() {
        if (!viewer || document.hidden) return;
        if (pending) {
            again = true;
            return;
        }
        pending = true;
        try {
            const url = new URL(viewer, location.href);
            if (url.origin !== location.origin) return;
            url.searchParams.set('cart_receipts', '1');
            const response = await request(url, { credentials: 'same-origin', headers: { 'X-Tickloom-Cart': '1' } });
            if (!response.ok) return;
            const data = await response.json();
            if (typeof data.nonce !== 'string' || !data.nonce || data.nonce.length > 32
                || !Array.isArray(data.cartReceipts)) return;
            for (const item of data.cartReceipts) {
                if (!/^[0-9a-f]{32}$/.test(item.token || '') || !Number.isSafeInteger(item.product)
                    || item.product < 1 || !Number.isSafeInteger(item.variation) || item.variation < 0
                    || seen.has(item.token)) continue;
                seen.add(item.token);
                queue.push({ token: item.token, product: item.product, variation: item.variation,
                    nonce: data.nonce, attempted: new Set() });
            }
            retry();
        } catch {
        } finally {
            pending = false;
            if (again) {
                again = false;
                schedule();
            }
        }
    }

    function schedule() {
        clearTimeout(timer);
        timer = setTimeout(check, 80);
    }

    document.body.addEventListener('wc-blocks_added_to_cart', schedule, true);
    const listenClassic = () => window.jQuery?.(document.body).on('added_to_cart.tickloomPopups', schedule);
    if (window.jQuery) listenClassic();
    else window.addEventListener('load', listenClassic, { once: true });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { retry(); schedule(); } });
    check();
    return { retry };
}
