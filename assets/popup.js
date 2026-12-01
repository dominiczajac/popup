(() => {
    'use strict';
    const root = document.getElementById('tickloom-popup-root');
    if (!root || typeof HTMLDialogElement === 'undefined' || !HTMLDialogElement.prototype.showModal) return;
    const labels = JSON.parse(root.dataset.copy);
    const preview = root.dataset.preview ? JSON.parse(root.dataset.preview) : null;
    const idPattern = /^[1-9][0-9]{0,15}$/;
    const validId = id => idPattern.test(id) && Number.isSafeInteger(Number(id));
    const fragmentId = hash => /^#tickloom-popup-([1-9][0-9]{0,15})$/.exec(hash)?.[1];
    const text = (value, size) => typeof value === 'string' && value.length <= size;
    const http = value => text(value, 2048) && /^https?:\/\//i.test(value);
    let dialog, heading, body, closeButton;
    let session = null;
    let pending = null;
    let refreshTimer, expiryTimer;
    let lastHash;

    function el(tag, className = '', value = '') {
        const node = document.createElement(tag);
        node.className = className;
        node.textContent = value;
        return node;
    }

    function button(label, action, className) {
        const node = el('button', className, label);
        node.type = 'button';
        node.addEventListener('click', action);
        return node;
    }

    function stop() {
        clearTimeout(refreshTimer);
        clearTimeout(expiryTimer);
        pending?.abort();
        pending = null;
    }

    function close(restoreFocus = true) {
        if (!session) return;
        const { trigger } = session;
        session = null;
        stop();
        if (dialog.open) dialog.close();
        body.replaceChildren();
        if (!restoreFocus) return;
        if (trigger?.isConnected && !dialog.contains(trigger)) {
            trigger.focus({ preventScroll: true });
        }
        if (document.activeElement !== trigger || !trigger?.isConnected) {
            const fallback = document.querySelector('main') || document.body;
            const tabindex = fallback.getAttribute('tabindex');
            fallback.tabIndex = -1;
            fallback.focus({ preventScroll: true });
            if (tabindex === null) fallback.removeAttribute('tabindex');
            else fallback.setAttribute('tabindex', tabindex);
        }
    }

    function setup() {
        dialog = el('dialog', 'tickloom-popup-dialog');
        dialog.setAttribute('aria-labelledby', 'tickloom-popup-heading');
        heading = el('h2', 'tickloom-popup-heading');
        heading.id = 'tickloom-popup-heading';
        heading.tabIndex = -1;
        closeButton = button(labels.close, () => close(), 'tickloom-popup-close');
        const header = el('div', 'tickloom-popup-header');
        header.append(heading, closeButton);
        body = el('div', 'tickloom-popup-body');
        dialog.append(header, body);
        dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
        dialog.addEventListener('close', () => { if (!dialog.open) close(); });
        document.body.append(dialog);
    }

    function state(label, retry = false) {
        const restoreInside = body.contains(document.activeElement);
        session.signature = '';
        heading.textContent = label;
        body.replaceChildren();
        if (retry) body.append(button(labels.retry, () => refresh(), 'tickloom-popup-action'));
        if (restoreInside) heading.focus({ preventScroll: true });
    }

    function validPresentation(offer) {
        return offer && text(offer.heading, 320) && offer.heading.trim() && text(offer.message, 10000)
            && text(offer.ctaLabel, 240) && (offer.ctaLabel ? http(offer.ctaUrl) : offer.ctaUrl === '')
            && text(offer.coupon, 256) && typeof offer.newTab === 'boolean'
            && ['simple', 'image', 'coupon'].includes(offer.preset) && ['compact', 'standard', 'wide'].includes(offer.size)
            && (offer.accent === '' || /^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i.test(offer.accent))
            && (offer.image === null || (offer.image && http(offer.image.src) && text(offer.image.alt, 2048)
                && [offer.image.width, offer.image.height].every(n => Number.isInteger(n) && n >= 1 && n <= 2560)));
    }

    function render(offer, revision) {
        const signature = JSON.stringify([revision, offer]);
        if (session.signature === signature) return;
        session.signature = signature;
        const restoreInside = body.contains(document.activeElement);
        heading.textContent = offer.heading;
        dialog.dataset.size = offer.size;
        dialog.dataset.preset = offer.preset;
        if (offer.accent) dialog.style.setProperty('--tickloom-popup-accent', offer.accent);
        else dialog.style.removeProperty('--tickloom-popup-accent');
        const content = el('div', 'tickloom-popup-content');
        if (offer.message) {
            const message = el('div', 'tickloom-popup-message');
            // The resolver and the authenticated preview use the same narrow server allowlist.
            message.innerHTML = offer.message;
            content.append(message);
        }
        if (offer.coupon) {
            const coupon = el('div', 'tickloom-popup-coupon');
            const code = el('code', 'tickloom-popup-code', offer.coupon);
            const status = el('span', 'tickloom-popup-copy-status');
            status.setAttribute('role', 'status');
            const copy = button(labels.copy, async () => {
                let message;
                try {
                    await navigator.clipboard.writeText(offer.coupon);
                    message = labels.copied;
                } catch {
                    if (!code.isConnected) return;
                    const range = document.createRange();
                    range.selectNodeContents(code);
                    const selection = window.getSelection();
                    selection?.removeAllRanges();
                    selection?.addRange(range);
                    message = labels.manual;
                }
                if (status.isConnected) status.textContent = message;
            }, 'tickloom-popup-action');
            coupon.append(code, copy, status);
            content.append(coupon);
        }
        if (offer.ctaLabel) {
            const link = el('a', 'tickloom-popup-action', offer.ctaLabel);
            link.href = offer.ctaUrl;
            if (offer.newTab) {
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
            }
            content.append(link);
        }
        body.replaceChildren(content);
        if (offer.image) {
            const image = el('img', 'tickloom-popup-image');
            image.alt = offer.image.alt;
            image.width = offer.image.width;
            image.height = offer.image.height;
            image.decoding = 'async';
            image.referrerPolicy = 'no-referrer';
            image.src = offer.image.src;
            body.prepend(image);
        }
        if (restoreInside || document.activeElement === heading) heading.focus({ preventScroll: true });
    }

    function endpoint(id) {
        const source = new URL(root.dataset.resolver, location.href);
        const url = new URL(location.origin);
        url.pathname = source.pathname;
        url.search = source.search;
        const path = url.searchParams.get('rest_route');
        const suffix = /\/0\/resolve(?=\/?$)/;
        if (path && suffix.test(path)) url.searchParams.set('rest_route', path.replace(suffix, '/' + id + '/resolve'));
        else if (!path && suffix.test(url.pathname)) url.pathname = url.pathname.replace(suffix, '/' + id + '/resolve');
        else throw new Error('Invalid resolver URL');
        return url;
    }

    async function refresh() {
        if (!session || pending || document.hidden || !dialog.open || preview) return;
        clearTimeout(refreshTimer);
        const active = session;
        if (!active.signature) state(labels.loading);
        const controller = new AbortController();
        pending = controller;
        const current = () => session === active && pending === controller && dialog.open && !document.hidden;
        const start = performance.now();
        const timeout = setTimeout(() => controller.abort(), 8000);
        try {
            const token = Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
            const url = endpoint(active.id);
            url.searchParams.set('request_token', token);
            const response = await fetch(url, { credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
                redirect: 'error', signal: controller.signal });
            if (!response.ok) throw new Error('Resolver unavailable');
            const data = await response.json();
            if (!current()) return;
            if (data.schemaVersion !== 1 || data.popupId !== active.id || data.requestToken !== token
                || ![data.serverNow, data.validUntil].every(Number.isSafeInteger) || data.serverNow < 1
                || data.validUntil <= data.serverNow || data.validUntil > data.serverNow + 60) throw new Error('Invalid resolver response');
            // The server truncates to seconds. Reserve that second and the full round-trip.
            const remaining = start + (data.validUntil - data.serverNow - 1) * 1000 - performance.now();
            clearTimeout(expiryTimer);
            if (data.state === 'unavailable' || (data.state === 'active' && remaining <= 0)) {
                state(labels.unavailable);
                return;
            }
            if (data.state !== 'active' || !Number.isSafeInteger(data.revision) || data.revision < 1
                || !validPresentation(data.presentation)) throw new Error('Invalid offer');
            render(data.presentation, data.revision);
            expiryTimer = setTimeout(() => state(labels.unavailable), remaining);
            if (remaining > 10000) refreshTimer = setTimeout(refresh, remaining - 8000);
        } catch {
            if (current()) {
                clearTimeout(expiryTimer);
                state(labels.error, true);
            }
        } finally {
            clearTimeout(timeout);
            if (pending === controller) pending = null;
        }
    }

    function open(id, trigger) {
        if (session?.id === id && dialog.open) return true;
        if ([...document.querySelectorAll('dialog[open], [role="dialog"][aria-modal="true"]')]
            .some(node => node !== dialog && node.getClientRects().length)) return false;
        if (!dialog) setup();
        stop();
        session = { id, trigger, signature: '' };
        state(labels.loading);
        if (!dialog.open) {
            try { dialog.showModal(); } catch { session = null; return false; }
        }
        heading.focus({ preventScroll: true });
        if (preview) render(preview, 1);
        else refresh();
        return true;
    }

    if (preview) {
        if (validPresentation(preview)) {
            document.addEventListener('click', event => {
                const trigger = event.target.closest?.('[data-tickloom-popup-preview]');
                if (trigger) open(0, trigger);
            });
        }
        return;
    }

    if (!root.dataset.resolver || !window.crypto?.getRandomValues || !window.AbortController || !window.fetch) return;
    document.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest?.('a[href]');
        if (!link || link.hasAttribute('download') || (link.target && link.target.toLowerCase() !== '_self')) return;
        // A second click on the current fragment does not emit hashchange.
        const id = link.dataset.tickloomPopup ?? (link.href === location.href ? fragmentId(location.hash) : null);
        if (validId(id) && open(Number(id), link)) event.preventDefault();
    });
    function fragment() {
        const hash = location.hash;
        if (hash === lastHash) return;
        lastHash = hash;
        const id = fragmentId(hash);
        if (id && validId(id)) open(Number(id), document.activeElement);
    }
    document.addEventListener('visibilitychange', () => {
        if (!session) return;
        if (document.hidden) {
            stop();
            state(labels.loading);
        } else {
            refresh();
        }
    });
    addEventListener('hashchange', fragment);
    addEventListener('pagehide', () => close(false));
    fragment();
})();
