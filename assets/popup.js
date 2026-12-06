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
    const tablet = matchMedia('(min-width: 768px)');
    const desktop = matchMedia('(min-width: 1024px)');
    const devices = ['mobile', 'tablet', 'desktop'];
    const currentDevice = () => desktop.matches ? 'desktop' : tablet.matches ? 'tablet' : 'mobile';
    const candidates = JSON.parse(root.dataset.automatic || '[]');
    const delayed = candidates.filter(item => item.after > 0).sort((a, b) => a.after - b.after || a.id - b.id);
    const exits = candidates.filter(item => item.exit);
    const mobileExits = candidates.filter(item => item.mobileExit);
    const scrolled = candidates.filter(item => item.scroll > 0).sort((a, b) => a.scroll - b.scroll || a.id - b.id);
    const attempted = { delay: new Set(), exit: new Set(), mobile_exit: new Set(), scroll: new Set() };
    let automaticDone = false;
    let automaticTimer;
    let dialog, heading, body, controls, closeButton, progress;
    let session = null;
    let pending = null;
    let refreshTimer, expiryTimer, closingTimer;
    let lastHash;
    let mobileSample;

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
        clearTimeout(closingTimer);
        progress.hidden = true;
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
        progress = el('div', 'tickloom-popup-progress', labels.loading);
        progress.setAttribute('role', 'status');
        progress.hidden = true;
        dialog = el('dialog', 'tickloom-popup-dialog');
        dialog.setAttribute('aria-labelledby', 'tickloom-popup-heading');
        heading = el('h2', 'tickloom-popup-heading');
        heading.id = 'tickloom-popup-heading';
        heading.tabIndex = -1;
        closeButton = button(labels.close, () => close(), 'tickloom-popup-close');
        controls = el('div', 'tickloom-popup-controls');
        controls.append(closeButton);
        body = el('div', 'tickloom-popup-body');
        body.tabIndex = -1;
        dialog.append(controls, heading, body);
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && dialog.open && session?.escClose === false) {
                // Prevent a native close request even in browsers without the closedby attribute.
                event.preventDefault();
                event.stopPropagation();
            }
        }, { capture: true });
        dialog.addEventListener('cancel', event => {
            event.preventDefault();
            if (session?.escClose !== false) close();
        });
        dialog.addEventListener('close', () => { if (!dialog.open && session?.opened) close(); });
        const outside = event => {
            const rect = dialog.getBoundingClientRect();
            return event.target === dialog && (event.clientX < rect.left || event.clientX >= rect.right
                || event.clientY < rect.top || event.clientY >= rect.bottom);
        };
        let backdrop = false;
        dialog.addEventListener('pointerdown', event => { backdrop = outside(event); });
        dialog.addEventListener('click', event => {
            if (session?.backgroundClose !== false && backdrop && outside(event)) close();
            backdrop = false;
        });
        document.body.append(progress, dialog);
    }

    function conflictingModal() {
        return [...document.querySelectorAll('dialog[open], [role="dialog"][aria-modal="true"]')]
            .some(node => node !== dialog && node.getClientRects().length);
    }

    function focusContent() {
        const target = heading.hidden ? (body.querySelector('h2, h3, h4') || body) : heading;
        target.tabIndex = -1;
        target.focus({ preventScroll: true });
    }

    function show() {
        progress.hidden = true;
        if (dialog.open) return true;
        if (!conflictingModal()) {
            try {
                dialog.showModal();
                session.opened = true;
                automaticDone = true;
                removeEventListener('scroll', onScroll);
                focusContent();
                return true;
            } catch {
                // The document may no longer be active.
            }
        }
        close(false);
        return false;
    }

    function checkClosing() {
        clearTimeout(closingTimer);
        if (!session) return false;
        const next = Math.min(session.delayAt, session.countdownAt);
        if (!Number.isFinite(next)) return true;
        const remaining = next - performance.now();
        if (remaining <= 0) {
            close(dialog.open);
            return false;
        }
        closingTimer = setTimeout(checkClosing, Math.min(remaining, 2147483647));
        return true;
    }

    function dismiss() {
        const opened = dialog.open;
        const fallback = !opened ? session.fallback : '';
        close(opened);
        if (fallback) location.assign(fallback);
    }

    function state(label, retry = false) {
        const restoreInside = body.contains(document.activeElement);
        session.signature = '';
        dialog.removeAttribute('style');
        delete dialog.dataset.size;
        delete dialog.dataset.image;
        delete dialog.dataset.imageOnly;
        delete dialog.dataset.backdrop;
        delete dialog.dataset.closeX;
        delete dialog.dataset.closeY;
        dialog.removeAttribute('closedby');
        session.escClose = true;
        session.backgroundClose = true;
        controls.hidden = false;
        closeButton.hidden = false;
        if (dialog.firstElementChild !== controls) dialog.prepend(controls);
        dialog.removeAttribute('aria-label');
        dialog.setAttribute('aria-labelledby', heading.id);
        heading.hidden = false;
        heading.textContent = label;
        body.replaceChildren();
        if (retry) body.append(button(labels.retry, () => refresh(), 'tickloom-popup-action'));
        if (restoreInside) heading.focus({ preventScroll: true });
    }

    function validPresentation(offer) {
        const bounded = (value, min, max) => Number.isInteger(value) && value >= min && value <= max;
        const hex = value => typeof value === 'string' && /^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i.test(value);
        const cap = offer?.frequency;
        return offer && (cap === undefined || (cap && bounded(cap.limit, 1, 100) && [86400, 604800, 2592000].includes(cap.seconds)))
            && text(offer.message, 24000) && text(offer.closeLabel, 80) && typeof offer.hideClose === 'boolean'
            && ['auto', 'fixed'].includes(offer.sizeMode) && bounded(offer.width, 160, 2560)
            && bounded(offer.height, 0, 2560) && bounded(offer.padding, 0, 160) && bounded(offer.backdropOpacity, 0, 100)
            && (offer.borderRadius === undefined || bounded(offer.borderRadius, 0, 100))
            && (offer.backdropEffect === undefined || ['color', 'blur'].includes(offer.backdropEffect))
            && (offer.backdropBlur === undefined || bounded(offer.backdropBlur, 1, 24))
            && (offer.backgroundClose === undefined || typeof offer.backgroundClose === 'boolean')
            && (offer.escClose === undefined || typeof offer.escClose === 'boolean')
            && (offer.closeX === undefined || ['left', 'center', 'right'].includes(offer.closeX))
            && (offer.closeY === undefined || ['top', 'bottom'].includes(offer.closeY))
            && (offer.closeBackgroundOpacity === undefined || bounded(offer.closeBackgroundOpacity, 0, 100))
            && (offer.closeBorderWidth === undefined || bounded(offer.closeBorderWidth, 0, 12))
            && (offer.closeBorderColor === undefined || hex(offer.closeBorderColor))
            && bounded(offer.closeAfter, 0, 86400)
            && [offer.background, offer.foreground, offer.backdrop, offer.border, offer.closeBackground, offer.closeColor].every(hex);
    }

    function colorWithOpacity(hex, opacity) {
        const digits = hex.slice(1);
        const pairs = digits.length === 3 ? [...digits].map(digit => digit.repeat(2)) : digits.match(/../g);
        const channels = pairs.map(pair => Number.parseInt(pair, 16));
        return `rgba(${channels.join(', ')}, ${opacity / 100})`;
    }

    function applyCustomCss(styles = {}) {
        const supported = ['background-color', 'color', 'border-color', 'border-radius', 'border-width',
            'border-style', 'font-size', 'font-weight', 'letter-spacing', 'text-align', 'text-transform',
            'padding-block', 'padding-inline'];
        const appearanceProperties = {
            'padding-block': '--tickloom-popup-padding-block',
            'padding-inline': '--tickloom-popup-padding-inline',
            'border-radius': '--tickloom-popup-radius',
        };
        for (const [name, value] of Object.entries(styles ?? {})) {
            if (supported.includes(name) && typeof value === 'string' && /^[#a-z0-9-]{1,12}$/i.test(value)) {
                dialog.style.setProperty(appearanceProperties[name] ?? name, value);
            }
        }
    }

    function subscriptionForm(active, subscription) {
        const output = el('p', 'tickloom-popup-subscription-status');
        output.setAttribute('role', 'status');
        if (active.subscribed) {
            output.textContent = labels.subscribed;
            return output;
        }
        const form = el('form', 'tickloom-popup-subscription');
        const email = el('input');
        email.type = 'email';
        email.autocomplete = 'email';
        email.required = true;
        email.maxLength = 254;
        const address = el('label', '', labels.email);
        address.append(email);
        const consent = el('input');
        consent.type = 'checkbox';
        consent.required = true;
        const terms = el('label');
        terms.append(consent, ' ' + subscription.consent);
        form.append(address, terms);
        if (subscription.provider) form.append(el('p', '', subscription.provider));
        if (http(subscription.privacyUrl)) {
            const privacy = el('a', '', labels.privacy);
            privacy.href = subscription.privacyUrl;
            privacy.rel = 'noopener noreferrer';
            privacy.target = '_blank';
            form.append(privacy);
        }
        const honeypot = el('input');
        honeypot.name = 'website';
        honeypot.hidden = true;
        honeypot.tabIndex = -1;
        honeypot.autocomplete = 'off';
        const submit = el('button', 'tickloom-popup-action', labels.subscribe);
        submit.type = 'submit';
        form.append(honeypot, submit, output);
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (session !== active || !active.lead || submit.disabled) return;
            submit.disabled = true;
            const controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(), 8000);
            try {
                const headers = { 'Content-Type': 'application/json' };
                if (active.viewerNonce) headers['X-WP-Nonce'] = active.viewerNonce;
                const response = await fetch(endpoint(active.id, 'subscribe'), {
                    method: 'POST', credentials: active.viewerNonce ? 'same-origin' : 'omit', cache: 'no-store', redirect: 'error', referrerPolicy: 'no-referrer',
                    headers, signal: controller.signal,
                    body: JSON.stringify({ email: email.value, consent: consent.checked, website: honeypot.value,
                        token: active.lead.token, statistics: active.statistics })
                });
                if (!response.ok || (await response.json()).accepted !== true) throw new Error('Subscription unavailable');
                active.subscribed = true;
                output.textContent = labels.subscribed;
                email.disabled = true;
                consent.disabled = true;
                submit.hidden = true;
                output.tabIndex = -1;
                output.focus({ preventScroll: true });
            } catch {
                output.textContent = labels.subscribeError;
                submit.disabled = false;
            } finally {
                clearTimeout(timeout);
            }
        });
        return form;
    }

    function render(offer, revision) {
        const hideClose = offer.hideClose && (offer.escClose !== false || offer.closeAfter > 0 || Number.isFinite(session.countdownAt));
        const lead = session.lead;
        const signature = JSON.stringify([revision, offer, hideClose, lead?.consent, lead?.provider, lead?.privacyUrl]);
        if (session.signature === signature) return;
        session.signature = signature;
        const restoreInside = body.contains(document.activeElement) || document.activeElement === heading
            || (hideClose && document.activeElement === closeButton);
        heading.hidden = true;
        closeButton.textContent = offer.closeLabel || '×';
        closeButton.setAttribute('aria-label', offer.closeLabel || labels.close);
        closeButton.title = labels.close;
        controls.hidden = hideClose;
        closeButton.hidden = hideClose;
        session.escClose = offer.escClose !== false;
        if (session.escClose) dialog.removeAttribute('closedby');
        else dialog.setAttribute('closedby', 'none');
        session.backgroundClose = offer.backgroundClose !== false;
        dialog.dataset.closeX = offer.closeX || 'right';
        dialog.dataset.closeY = offer.closeY || 'top';
        dialog.dataset.backdrop = offer.backdropEffect || 'color';
        if (dialog.dataset.closeY === 'bottom') {
            if (dialog.lastElementChild !== controls) dialog.append(controls);
        } else if (dialog.firstElementChild !== controls) {
            dialog.prepend(controls);
        }
        dialog.dataset.size = offer.sizeMode;
        const properties = {
            width: offer.width + 'px',
            height: offer.height ? offer.height + 'px' : 'auto',
            padding: offer.padding + 'px',
            background: offer.background,
            foreground: offer.foreground,
            backdrop: offer.backdrop,
            'backdrop-opacity': offer.backdropOpacity / 100,
            'backdrop-blur': (offer.backdropBlur ?? 8) + 'px',
            border: offer.border,
            'close-background': colorWithOpacity(offer.closeBackground, offer.closeBackgroundOpacity ?? 100),
            'close-color': offer.closeColor,
            'close-border-width': (offer.closeBorderWidth ?? 0) + 'px',
            'close-border-color': offer.closeBorderColor ?? 'transparent',
        };
        dialog.removeAttribute('style');
        for (const [name, value] of Object.entries(properties)) dialog.style.setProperty('--tickloom-popup-' + name, value);
        if (offer.borderRadius !== undefined) dialog.style.setProperty('--tickloom-popup-radius', offer.borderRadius + 'px');
        applyCustomCss(offer.customCss);
        const message = el('div', 'tickloom-popup-message');
        // The resolver and the authenticated preview use the same narrow server allowlist.
        message.innerHTML = offer.message;
        const image = message.querySelector('img[src][width][height]');
        dialog.toggleAttribute('data-image', Boolean(image));
        dialog.toggleAttribute('data-image-only', Boolean(image) && !lead && !message.textContent.trim());
        if (image) {
            dialog.style.setProperty('--tickloom-popup-image-width', image.width + 'px');
            dialog.style.setProperty('--tickloom-popup-image-ratio', image.width / image.height);
        } else {
            dialog.style.removeProperty('--tickloom-popup-image-width');
            dialog.style.removeProperty('--tickloom-popup-image-ratio');
        }
        const title = message.querySelector('h2, h3, h4')?.textContent.trim();
        dialog.removeAttribute('aria-labelledby');
        dialog.setAttribute('aria-label', title || labels.popup || 'Popup');
        body.replaceChildren(message);
        message.addEventListener('click', event => {
            if (event.target.closest?.('a[href]') && session && !session.clicked) {
                session.clicked = true;
                record(session, 'click');
            }
        });
        if (lead) body.append(subscriptionForm(session, lead));
        if (restoreInside) focusContent();
    }

    function canTryAutomatic() {
        return !automaticDone && !session && !document.hidden;
    }

    function eligible(item, source) {
        return !attempted[source].has(item.id) && item.devices.includes(currentDevice());
    }

    function scheduleAutomatic() {
        clearTimeout(automaticTimer);
        if (!canTryAutomatic()) return;
        const next = delayed.find(item => eligible(item, 'delay'));
        if (next) {
            automaticTimer = setTimeout(() => tryAutomatic('delay'), Math.max(0, Math.ceil(next.after * 1000 - performance.now())));
        }
    }

    function editingField() {
        const focused = document.activeElement;
        return focused?.matches('input, select, textarea') || focused?.isContentEditable;
    }

    function tryAutomatic(source) {
        if (!canTryAutomatic()) return;
        const distance = source === 'scroll' ? Math.min(99999, Math.max(0, Math.floor(window.scrollY))) : 0;
        if (source === 'scroll' && distance < scrolled[0].scroll) return;
        const list = source === 'exit' ? exits : source === 'mobile_exit' ? mobileExits : source === 'scroll' ? scrolled : delayed;
        const next = list.find(item => (
            source === 'scroll' ? item.scroll <= distance : source !== 'delay' || item.after * 1000 <= performance.now()
        ) && eligible(item, source));
        if (next) {
            attempted[source].add(next.id);
            if (!editingField() && open(next.id, document.activeElement, '', source, distance)) return;
        }
        if (source === 'delay') scheduleAutomatic();
        if (source === 'scroll' && attempted.scroll.size === scrolled.length) removeEventListener('scroll', onScroll);
    }

    function onScroll() {
        tryAutomatic('scroll');
    }

    function onMobileExit() {
        if (!canTryAutomatic() || currentDevice() === 'desktop' || !matchMedia('(pointer: coarse)').matches) {
            mobileSample = null;
            return;
        }
        const sample = { top: Math.max(0, window.scrollY), now: performance.now() };
        if (!mobileSample || sample.now - mobileSample.now > 350 || sample.top > mobileSample.top) {
            mobileSample = sample;
        } else if (mobileSample.top >= 300 && mobileSample.top - sample.top >= 150) {
            mobileSample = sample;
            tryAutomatic('mobile_exit');
        }
    }

    function finishAutomatic(active) {
        close(active.opened);
        if (active.source !== 'delay') tryAutomatic(active.source);
        scheduleAutomatic();
    }

    function recentViews(raw, now) {
        let saved;
        try {
            saved = JSON.parse(raw || '{}');
        } catch {
            return {};
        }
        if (!saved || typeof saved !== 'object' || Array.isArray(saved)) return {};
        const cutoff = now - 2592000000;
        const history = {};
        for (const [id, timestamps] of Object.entries(saved)) {
            if (!validId(id) || !Array.isArray(timestamps)) continue;
            const recent = timestamps.filter(date => Number.isSafeInteger(date) && date > cutoff && date <= now);
            if (recent.length) history[id] = recent.slice(-100);
        }
        return history;
    }

    function showWithinLimit(id, { limit, seconds }, signal, display) {
        const key = 'tickloom-popups:views:' + (root.dataset.frequencyScope || '/');
        const attempt = () => {
            if (signal.aborted || document.hidden) return false;
            const now = Date.now();
            let storage, previous;
            try {
                storage = window.localStorage;
                const raw = storage.getItem(key);
                const history = recentViews(raw, now);
                previous = JSON.stringify(history);
                const views = history[id] || [];
                if (views.filter(date => date > now - seconds * 1000).length >= limit) {
                    if (raw !== previous) storage.setItem(key, previous);
                    return false;
                }
                history[id] = [...views.slice(-99), now];
                // Reserve a view so a storage failure cannot allow unlimited automatic displays.
                storage.setItem(key, JSON.stringify(history));
            } catch {
                return false;
            }
            let shown = false;
            try {
                shown = display();
                return shown;
            } finally {
                if (!shown) storage.setItem(key, previous);
            }
        };
        // A cap must hold across tabs even when both attempts arrive at the same time.
        return navigator.locks?.request ? navigator.locks.request(key, { signal }, attempt) : false;
    }

    function endpoint(id, action = 'resolve') {
        const source = new URL(root.dataset.resolver, location.href);
        const url = new URL(location.origin);
        url.pathname = source.pathname;
        url.search = source.search;
        const path = url.searchParams.get('rest_route');
        const suffix = /\/0\/resolve(?=\/?$)/;
        if (path && suffix.test(path)) url.searchParams.set('rest_route', path.replace(suffix, '/' + id + '/' + action));
        else if (!path && suffix.test(url.pathname)) url.pathname = url.pathname.replace(suffix, '/' + id + '/' + action);
        else throw new Error('Invalid resolver URL');
        return url;
    }

    function variantKey(id) {
        return 'tickloom-popup-ab:' + root.dataset.frequencyScope + ':' + id;
    }

    function previousVariant(id) {
        try {
            const arm = sessionStorage.getItem(variantKey(id));
            return arm === 'a' || arm === 'b' ? arm : '';
        } catch {
            return '';
        }
    }

    function record(active, event) {
        if (!active.statistics) return;
        const { variant, token } = active.statistics;
        fetch(endpoint(active.id, 'measure'), {
            method: 'POST', credentials: 'omit', cache: 'no-store', redirect: 'error', referrerPolicy: 'no-referrer',
            keepalive: true, headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ event, variant, token })
        }).catch(() => {});
    }

    async function refresh() {
        if (!session || pending || document.hidden || preview) return;
        clearTimeout(refreshTimer);
        const active = session;
        if (!active.signature && dialog.open) state(labels.loading);
        const controller = new AbortController();
        pending = controller;
        const current = () => session === active && pending === controller && !document.hidden;
        const start = performance.now();
        let timeout = setTimeout(() => controller.abort(), 8000);
        try {
            const token = Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
            const url = endpoint(active.id);
            url.searchParams.set('request_token', token);
            url.searchParams.set('device', currentDevice());
            url.searchParams.set('view', 'lightbox');
            url.searchParams.set('viewer_support', '1');
            url.searchParams.set('measure', '1');
            const variant = active.statistics?.variant || previousVariant(active.id);
            if (variant) url.searchParams.set('variant', variant);
            if (active.source) {
                url.searchParams.set('trigger', active.source);
                if (active.source === 'delay') url.searchParams.set('elapsed', Math.min(86400, Math.floor(start / 1000)));
                if (active.source === 'scroll') url.searchParams.set('distance', active.distance);
            }
            if (root.dataset.page) url.searchParams.set('page_context', root.dataset.page);
            const resolve = async () => {
                if (active.viewerNonce) url.searchParams.set('viewer', '1');
                const response = await fetch(url, { credentials: active.viewerNonce ? 'same-origin' : 'omit', cache: 'no-store',
                    headers: active.viewerNonce ? { 'X-WP-Nonce': active.viewerNonce } : undefined,
                    referrerPolicy: 'no-referrer', redirect: 'error', signal: controller.signal });
                if (!response.ok) throw new Error('Resolver unavailable');
                return response.json();
            };
            let data = await resolve();
            if (data.viewerRequired === true && !active.viewerNonce && current() && root.dataset.viewer) {
                clearTimeout(timeout);
                timeout = setTimeout(() => controller.abort(), 12000);
                const context = new URL(root.dataset.viewer, location.href);
                if (context.origin !== location.origin) throw new Error('Viewer context unavailable');
                const response = await fetch(context, { credentials: 'same-origin', cache: 'no-store',
                    referrerPolicy: 'no-referrer', redirect: 'error', signal: controller.signal });
                if (!response.ok) throw new Error('Viewer context unavailable');
                const viewer = await response.json();
                if (!text(viewer.nonce, 32) || !viewer.nonce) throw new Error('Viewer context unavailable');
                active.viewerNonce = viewer.nonce;
                data = await resolve();
            }
            if (!current()) return;
            if (data.schemaVersion !== 1 || data.popupId !== active.id || data.requestToken !== token
                || ![data.serverNow, data.validUntil].every(Number.isSafeInteger) || data.serverNow < 1
                || data.validUntil <= data.serverNow || data.validUntil > data.serverNow + 60) throw new Error('Invalid resolver response');
            // The server truncates to seconds. Reserve that second and the full round-trip.
            const expiresAt = start + (data.validUntil - data.serverNow - 1) * 1000;
            const remaining = expiresAt - performance.now();
            clearTimeout(expiryTimer);
            if (data.state === 'unavailable' || (data.state === 'active' && remaining <= 0)) {
                if (active.source) {
                    finishAutomatic(active);
                    return;
                }
                if (data.dismiss === true) {
                    dismiss();
                    return;
                }
                state(labels.unavailable);
                show();
                return;
            }
            if (data.state !== 'active' || !Number.isSafeInteger(data.revision) || data.revision < 1
                || !validPresentation(data.presentation)) throw new Error('Invalid offer');
            const lead = data.lead;
            active.lead = lead && text(lead.consent, 600) && lead.consent && text(lead.provider, 320)
                && text(lead.privacyUrl, 2048) && /^\d{1,10}\.[0-9a-f]{64}$/.test(lead.token) ? lead : null;
            const stats = data.statistics;
            active.statistics = stats && (stats.variant === 'a' || stats.variant === 'b')
                && /^\d{1,10}\.[0-9a-f]{64}$/.test(stats.token) ? stats : null;
            if (active.statistics?.experiment) {
                try { sessionStorage.setItem(variantKey(active.id), active.statistics.variant); }
                catch { /* The current opening retains its variant without storage. */ }
            }
            active.devices = data.devices ?? devices;
            if (!Array.isArray(active.devices) || !active.devices.length || !active.devices.every(device => devices.includes(device))) {
                throw new Error('Invalid device settings');
            }
            if (!active.devices.includes(currentDevice())) {
                if (active.source) finishAutomatic(active);
                else dismiss();
                return;
            }
            if (data.countdownEndsAt !== undefined && (!Number.isSafeInteger(data.countdownEndsAt)
                || !Number.isSafeInteger(data.serverNowMs) || data.serverNowMs < 1)) throw new Error('Invalid countdown deadline');
            // Count time spent in transit so a delayed result cannot revive an expired offer.
            active.countdownAt = data.countdownEndsAt === undefined ? Infinity : start + data.countdownEndsAt - data.serverNowMs;
            const present = () => {
                if (!current() || controller.signal.aborted || performance.now() >= expiresAt) return false;
                if (active.source && !active.opened && (editingField() || conflictingModal()
                    || !active.devices.includes(currentDevice()))) return false;
                active.shownAt ??= performance.now();
                active.delayAt = data.presentation.closeAfter ? active.shownAt + data.presentation.closeAfter * 1000 : Infinity;
                if (!checkClosing()) return false;
                render(data.presentation, data.revision);
                const shown = show();
                if (shown && !active.measured && active.statistics) {
                    active.measured = true;
                    record(active, 'view');
                }
                return shown;
            };
            const frequency = data.presentation.frequency;
            const shown = active.source && !active.opened && frequency
                ? await showWithinLimit(active.id, frequency, controller.signal, present) : present();
            if (!shown) {
                if (active.source && (session === active || !session)) finishAutomatic(active);
                return;
            }
            if (!current()) return;
            const available = expiresAt - performance.now();
            expiryTimer = setTimeout(() => active.source ? close() : state(labels.unavailable), available);
            if (available > 10000) refreshTimer = setTimeout(refresh, available - 8000);
        } catch {
            if (current()) {
                clearTimeout(expiryTimer);
                if (active.source) {
                    finishAutomatic(active);
                } else {
                    state(labels.error, true);
                    show();
                }
            }
        } finally {
            clearTimeout(timeout);
            if (pending === controller) pending = null;
        }
    }

    function open(id, trigger, fallback = '', source = '', distance = 0) {
        if (session?.id === id && (!session.source || session.opened || source)) return true;
        if (conflictingModal()) return false;
        if (!dialog) setup();
        stop();
        clearTimeout(closingTimer);
        clearTimeout(automaticTimer);
        if (!source) {
            automaticDone = true;
            removeEventListener('scroll', onScroll);
        }
        session = { id, trigger, fallback, source, distance, signature: '', delayAt: Infinity, countdownAt: Infinity, devices, opened: dialog.open };
        closeButton.hidden = false;
        closeButton.textContent = '×';
        closeButton.setAttribute('aria-label', labels.close);
        closeButton.title = labels.close;
        state(labels.loading);
        if (preview) {
            render(preview, 1);
            if (!show()) return false;
            if (preview.closeAfter) session.delayAt = performance.now() + preview.closeAfter * 1000;
            return checkClosing();
        }
        if (!source && !dialog.open) progress.hidden = false;
        refresh();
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
        const fallback = link.hasAttribute('data-tickloom-popup') && http(link.href) ? link.href : '';
        if (validId(id) && open(Number(id), link, fallback)) event.preventDefault();
    });
    function fragment() {
        const hash = location.hash;
        if (hash === lastHash) return;
        lastHash = hash;
        const id = fragmentId(hash);
        if (id && validId(id)) open(Number(id), document.activeElement);
    }
    document.addEventListener('visibilitychange', () => {
        scheduleAutomatic();
        if (!session) return;
        if (document.hidden) {
            stop();
            state(labels.loading);
        } else if (checkClosing()) {
            refresh();
        }
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && session && !dialog.open) close(false);
    });
    function resize() {
        scheduleAutomatic();
        if (!session) return;
        if (!session.devices.includes(currentDevice())) close();
        else if (pending) {
            stop();
            refresh();
        }
    }
    tablet.addEventListener('change', resize);
    desktop.addEventListener('change', resize);
    addEventListener('hashchange', fragment);
    addEventListener('pagehide', () => {
        clearTimeout(automaticTimer);
        close(false);
    });
    if (delayed.length) addEventListener('pageshow', scheduleAutomatic);
    if (scrolled.length) addEventListener('scroll', onScroll, { passive: true });
    if (mobileExits.length) addEventListener('scroll', onMobileExit, { passive: true });
    if (exits.length) {
        document.addEventListener('pointerout', event => {
            if (event.pointerType === 'mouse' && event.relatedTarget === null && event.clientY <= 10
                && event.clientX > 0 && event.clientX < innerWidth && !event.buttons) {
                tryAutomatic('exit');
            }
        }, { passive: true });
    }
    fragment();
    scheduleAutomatic();
})();
