/* A voluntary cart action. WooCommerce owns the nonce, validation and totals. */
export function mount(holder, offer, buttonClass, onClick) {
    const sameOrigin = raw => {
        if (typeof raw !== 'string' || !raw || raw.length > 2048) return null;
        const url = new URL(raw, location.href);
        return url.origin === location.origin ? url : null;
    };
    const cartUrl = sameOrigin(offer.cart), applyUrl = sameOrigin(offer.apply);
    if (!holder.isConnected || holder.hasChildNodes() || !cartUrl || !applyUrl
        || typeof offer.code !== 'string' || !offer.code || offer.code.length > 200
        || !['label', 'pending', 'applied', 'already', 'rejected', 'unavailable']
            .every(key => typeof offer[key] === 'string' && offer[key].length <= 240)) return;
    const button = document.createElement('button');
    const output = document.createElement('span');
    button.type = 'button';
    button.className = buttonClass;
    button.textContent = offer.label;
    output.setAttribute('role', 'status');
    holder.append(button, output);
    const included = cart => Array.isArray(cart?.coupons)
        && cart.coupons.some(item => item.code === offer.code);

    button.addEventListener('click', async event => {
        if (!event.isTrusted || button.disabled) return;
        button.disabled = true;
        output.textContent = offer.pending;
        onClick?.(button);
        const visible = () => holder.isConnected && !document.hidden && holder.getClientRects().length > 0;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 10000);
        const options = { credentials: 'same-origin', cache: 'no-store', redirect: 'error',
            referrerPolicy: 'no-referrer', signal: controller.signal };
        async function apply() {
            if (!visible()) return;
            const existing = await fetch(cartUrl, options);
            if (!existing.ok) throw new Error();
            if (included(await existing.json())) {
                output.textContent = offer.already;
                return;
            }
            const nonce = existing.headers.get('Nonce');
            if (!nonce) throw new Error();
            if (!visible()) return;
            const response = await fetch(applyUrl, { ...options, method: 'POST',
                headers: { 'Content-Type': 'application/json', Nonce: nonce },
                body: JSON.stringify({ code: offer.code }) });
            let cart = null;
            try { cart = await response.json(); } catch {}
            if (response.ok && included(cart)) {
                output.textContent = offer.applied;
                try {
                    window.wp?.data?.dispatch('wc/store/cart')?.invalidateResolutionForStoreSelector?.('getCartData');
                    const classic = window.jQuery?.(document.body);
                    classic?.trigger('wc_fragment_refresh').trigger('update_checkout');
                    if (document.querySelector('.woocommerce-cart-form')) classic?.trigger('wc_update_cart');
                } catch { /* The cart is already updated. */ }
                document.body.dispatchEvent(new Event('tickloom:cart-changed', { bubbles: true }));
            } else {
                output.textContent = response.status >= 400 && response.status < 500 && typeof cart?.code === 'string'
                    ? offer.rejected : offer.unavailable;
            }
        }
        try {
            if (navigator.locks?.request) {
                await navigator.locks.request('tickloom:woo-coupon', { signal: controller.signal }, apply);
            } else {
                await apply();
            }
        } catch {
            output.textContent = offer.unavailable;
        } finally {
            clearTimeout(timeout);
            if (output.textContent === offer.pending) output.textContent = '';
            button.disabled = false;
        }
    });
    return button;
}
