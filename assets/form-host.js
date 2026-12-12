const forms = new WeakMap();
window.addEventListener('message', event => {
    if (event.origin !== location.origin || event.data?.type !== 'tickloom-form-frame') return;
    const mounted = forms.get(event.source);
    if (!mounted || !mounted.frame.isConnected) return;
    const { frame, offer, close } = mounted;
    if (Number.isSafeInteger(event.data.height) && event.data.height >= 0) frame.height = Math.min(1600, Math.max(100, event.data.height));
    if (offer.provider === 'signups') {
        const detail = event.data.detail;
        if (event.data.status !== 'signup' || detail?.formId !== offer.formId
            || !['ok', 'pending_confirmation'].includes(detail.status)
            || !['subscribed', 'pending_confirmation', 'already_subscribed'].includes(detail.code)) return;
        const closeContainer = detail.closeContainer === true;
        document.dispatchEvent(new CustomEvent('tickloom:signup', { detail: {
            formId: offer.formId, status: detail.status, code: detail.code, source: offer.source, closeContainer,
            message: typeof detail.message === 'string' ? detail.message.slice(0, 1000) : '', hasAction: detail.hasAction === true,
        } }));
        if (closeContainer) close();
        return;
    }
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
    frame.referrerPolicy = 'no-referrer';
    frame.setAttribute('sandbox', 'allow-forms allow-scripts allow-same-origin');
    container.append(frame);
    forms.set(frame.contentWindow, { frame, offer, close });
}
