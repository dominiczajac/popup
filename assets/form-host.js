const forms = new WeakMap();
window.addEventListener('message', event => {
    if (event.origin !== location.origin || event.data?.type !== 'tickloom-form-frame') return;
    const mounted = forms.get(event.source);
    if (!mounted || !mounted.frame.isConnected) return;
    const { frame, offer, close } = mounted;
    if (Number.isSafeInteger(event.data.height) && event.data.height >= 0) frame.height = Math.min(1600, Math.max(100, event.data.height));
    if (event.data.status !== 'success') return;
    forms.delete(event.source);
    if (offer.action === 'close') close();
    if (offer.action === 'code' && typeof offer.code === 'string') {
        const result = document.createElement('p');
        result.className = 'tickloom-form-result';
        result.setAttribute('role', 'status');
        result.tabIndex = -1;
        result.textContent = offer.codeLabel + ': ' + offer.code;
        frame.replaceWith(result);
        result.focus({ preventScroll: true });
    }
});

export function mount(container, offer, close) {
    if (!container.isConnected || typeof offer.url !== 'string') return;
    const url = new URL(offer.url, location.href);
    if (url.origin !== location.origin) return;
    const frame = document.createElement('iframe');
    frame.className = 'tickloom-provider-frame';
    frame.src = url.href;
    frame.title = offer.title;
    frame.height = 240;
    frame.loading = 'lazy';
    frame.referrerPolicy = 'no-referrer';
    frame.setAttribute('sandbox', 'allow-forms allow-scripts allow-same-origin');
    container.append(frame);
    forms.set(frame.contentWindow, { frame, offer, close });
}
