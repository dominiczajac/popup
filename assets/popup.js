(() => {
    'use strict';
    const root = document.getElementById('tickloom-popup-root');
    if (!root || typeof HTMLDialogElement === 'undefined' || !HTMLDialogElement.prototype.showModal) return;
    const labels = JSON.parse(root.dataset.copy);
    const preview = root.dataset.preview ? JSON.parse(root.dataset.preview) : null;
    const idPattern = /^[1-9][0-9]{0,15}$/;
    const signedToken = /^\d{1,10}\.[0-9a-f]{64}$/;
    const validId = id => idPattern.test(id) && Number.isSafeInteger(Number(id));
    const fragmentId = hash => /^#tickloom-popup-([1-9][0-9]{0,15})$/.exec(hash)?.[1];
    const text = (value, size) => typeof value === 'string' && value.length <= size;
    const http = value => text(value, 2048) && /^https?:\/\//i.test(value);
    const request = (url, options) => fetch(url, {
        credentials: 'omit', cache: 'no-store', redirect: 'error', referrerPolicy: 'no-referrer', ...options
    });
    const tablet = matchMedia('(min-width: 768px)');
    const desktop = matchMedia('(min-width: 1024px)');
    const inlinePanel = matchMedia('(max-width: 600px)');
    const devices = ['mobile', 'tablet', 'desktop'];
    const currentDevice = () => desktop.matches ? 'desktop' : tablet.matches ? 'tablet' : 'mobile';
    const candidates = JSON.parse(root.dataset.automatic || '[]');
    const delayed = candidates.filter(item => item.after > 0).sort((a, b) => a.after - b.after || a.id - b.id);
    const exits = candidates.filter(item => item.exit);
    const mobileExits = candidates.filter(item => item.mobileExit);
    const scrolled = candidates.filter(item => item.scroll > 0).sort((a, b) => a.scroll - b.scroll || a.id - b.id);
    const cartAdded = candidates.filter(item => Number.isSafeInteger(item.cartAdd) && item.cartAdd > 0);
    let cartTrigger;
    const attempted = { delay: new Set(), exit: new Set(), mobile_exit: new Set(), scroll: new Set() };
    let automaticDone = false;
    let automaticTimer;
    let dialog, heading, body, controls, closeButton, progress;
    let reopen, reopenId = 0, panelView;
    let session = null;
    let pending = null;
    let refreshTimer, expiryTimer, closingTimer;
    let lastHash;
    let mobileSample;

    function subscribedHere() {
        try {
            const marker = JSON.parse(localStorage.getItem('tickloom.subscriber'));
            return marker?.v === 1 && Array.isArray(marker.forms) && marker.forms.some(id => Number.isSafeInteger(id) && id > 0);
        } catch { return false; }
    }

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

    const isPanel = () => dialog?.dataset.presentation === 'panel';

    function placePanel() {
        // Keep a single mount across breakpoints so iframe forms survive a rotation.
        const main = isPanel() || reopenId
            ? document.querySelector('main, [role="main"]') : null;
        const parent = main || document.body;
        if (dialog.parentNode !== parent) {
            if (main) main.prepend(dialog);
            else parent.append(dialog);
        }
        if (reopen.parentNode !== parent) dialog.after(reopen);
    }

    function close(restoreFocus = true, byVisitor = false) {
        if (!session) return;
        if (session.opened && session.measured) record(session, 'close');
        const focusedWithin = dialog.contains(document.activeElement);
        const compact = isPanel();
        let { trigger } = session;
        if (byVisitor && compact && session.opened && !preview) {
            reopenId = session.id;
            reopen.hidden = false;
            trigger = reopen;
        }
        panelView?.disconnect();
        panelView = null;
        session = null;
        stop();
        clearTimeout(closingTimer);
        progress.hidden = true;
        if (dialog.open) dialog.close();
        body.replaceChildren();
        if (!restoreFocus || (compact && !focusedWithin && !byVisitor)) return;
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
        closeButton = button(labels.close, () => close(true, true), 'tickloom-popup-close');
        reopen = button(labels.reopen || 'Open offer again', () => {
            if (reopenId) open(reopenId, reopen);
        }, 'tickloom-popup-reopen');
        reopen.hidden = true;
        dialog.id = 'tickloom-popup-dialog';
        reopen.setAttribute('aria-controls', dialog.id);
        controls = el('div', 'tickloom-popup-controls');
        controls.append(closeButton);
        body = el('div', 'tickloom-popup-body');
        body.tabIndex = -1;
        dialog.append(controls, heading, body);
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && dialog.open && session?.escClose === false
                && (!isPanel() || dialog.contains(event.target))) {
                event.preventDefault();
                event.stopPropagation();
            }
        }, { capture: true });
        dialog.addEventListener('cancel', event => {
            event.preventDefault();
            if (session?.escClose !== false) close();
        });
        dialog.addEventListener('keydown', event => {
            if (isPanel() && event.key === 'Escape' && session?.escClose !== false) {
                event.preventDefault();
                event.stopPropagation();
                close(true, true);
            }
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
        document.body.append(progress, dialog, reopen);
    }

    function conflictingModal() {
        return [...document.querySelectorAll('dialog[open]:not([data-presentation="panel"]), [role="dialog"][aria-modal="true"]')]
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
                if (isPanel()) {
                    // Set non-modal open state without the dialog opening step stealing focus.
                    dialog.setAttribute('open', '');
                } else dialog.showModal();
                session.opened = true;
                automaticDone = true;
                removeEventListener('scroll', onScroll);
                if (!isPanel() || !session.source) {
                    if (isPanel() && inlinePanel.matches) dialog.scrollIntoView({ block: 'nearest', behavior: 'instant' });
                    focusContent();
                }
                return true;
            } catch {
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
        body.hidden = false;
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

    function subscriptionForm(active, markup) {
        const template = el('template');
        template.innerHTML = markup;
        const form = template.content.firstElementChild;
        const { email, consent, website } = form.elements;
        const submit = form.querySelector('button');
        const output = form.querySelector('[role=status]');
        if (active.subscribed) {
            output.textContent = labels.subscribed;
            return output;
        }
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (session !== active || !active.lead || submit.disabled) return;
            submit.disabled = true;
            const controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(), 8000);
            try {
                const headers = { 'Content-Type': 'application/json' };
                if (active.viewerNonce) headers['X-WP-Nonce'] = active.viewerNonce;
                const response = await request(endpoint(active.id, 'subscribe'), {
                    method: 'POST', credentials: active.viewerNonce ? 'same-origin' : 'omit',
                    headers, signal: controller.signal,
                    body: JSON.stringify({ email: email.value, consent: consent.checked, website: website.value,
                        token: active.lead.token, statistics: active.statistics })
                });
                if (!response.ok || (await response.json()).accepted !== true) throw new Error();
                active.subscribed = true;
                record(active, 'subscribe');
                output.textContent = labels.subscribed;
                form.replaceWith(output);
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
        const compact = offer.displayStyle === 'panel';
        if (dialog.open && compact !== isPanel()) dialog.close();
        dialog.dataset.presentation = compact ? 'panel' : 'modal';
        placePanel();
        const hideClose = !compact && offer.hideClose && (offer.escClose !== false || offer.closeAfter > 0 || Number.isFinite(session.countdownAt));
        const lead = session.lead;
        const signature = JSON.stringify([revision, offer, hideClose, lead?.html, !!session.form]);
        body.hidden = false;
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
        session.backgroundClose = !compact && offer.backgroundClose !== false;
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
        message.innerHTML = offer.message;
        const image = message.querySelector('img[src][width][height]');
        dialog.toggleAttribute('data-image', Boolean(image));
        dialog.toggleAttribute('data-image-only', Boolean(image) && !lead && !session.form && !offer.wooCoupon && !message.textContent.trim());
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
        function countClick(event) {
            if (session && event.isTrusted && event.target.closest?.('a[href]')) record(session, 'click');
        }
        message.addEventListener('click', countClick);
        message.addEventListener('auxclick', event => { if (event.button === 1) countClick(event); });
        if (offer.wooCoupon?.module) {
            const module = new URL(offer.wooCoupon.module, location.href);
            if (module.origin === location.origin) {
                const holder = el('div', 'tickloom-popup-coupon');
                body.append(holder);
                import(module.href).then(api => api.mount(holder, offer.wooCoupon, 'tickloom-popup-action',
                    () => { if (session?.opened) record(session, 'click'); })).catch(() => {});
            }
        }
        if (lead) body.append(subscriptionForm(session, lead.html));
        if (session.form && root.dataset.formModule) {
            const holder = el('div', 'tickloom-form-host');
            body.append(holder);
            import(root.dataset.formModule).then(module => module.mount(holder, session.form, dismiss)).catch(() => {});
        }
        if (restoreInside) focusContent();
    }

    function canTryAutomatic() {
        return !automaticDone && !session && !document.hidden;
    }

    function eligible(item, source) {
        return !attempted[source].has(item.id) && item.devices.includes(currentDevice())
            && !(item.hideForSubscribers === true && subscribedHere());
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
        cartTrigger?.retry();
        if (active.source !== 'cart_add' && active.source !== 'delay') tryAutomatic(active.source);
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
        const attempt = async () => {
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
                storage.setItem(key, JSON.stringify(history));
            } catch {
                return false;
            }
            let shown = false;
            try {
                shown = await display();
                return shown;
            } finally {
                if (!shown) storage.setItem(key, previous);
            }
        };
        return navigator.locks?.request ? navigator.locks.request(key, { signal }, attempt) : false;
    }

    function endpoint(id, action = 'resolve') {
        const source = new URL(root.dataset.resolver, location.href);
        const url = new URL(location.origin);
        url.pathname = source.pathname;
        url.search = source.search;
        const path = url.searchParams.get('rest_route');
        const route = path || url.pathname;
        const target = route.replace(/\/0\/resolve(?=\/?$)/, '/' + id + '/' + action);
        if (target === route) throw new Error();
        if (path) url.searchParams.set('rest_route', target);
        else url.pathname = target;
        return url;
    }

    const variantKey = id => 'tickloom-popup-ab:' + root.dataset.frequencyScope + ':' + id;

    function previousVariant(id) {
        try {
            const arm = sessionStorage.getItem(variantKey(id));
            if (arm === 'a' || arm === 'b') return arm;
        } catch {}
    }

    function record(active, event) {
        window.tickloomPopupLayer?.(active.id, event, active.statistics?.variant || 'a');
        if (!active.statistics || (event !== 'view' && event !== 'click')) return;
        const { variant, token } = active.statistics;
        request(endpoint(active.id, 'measure'), {
            method: 'POST',
            keepalive: true, headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ event, variant, token })
        }).catch(() => {});
    }

    function measureView(active) {
        if (active.measured) return;
        const measure = () => {
            if (session !== active || !dialog.open || document.hidden || active.measured) return;
            active.measured = true;
            record(active, 'view');
        };
        if (!isPanel() || !window.IntersectionObserver) measure();
        else if (!panelView) {
            panelView = new IntersectionObserver(entries => {
                if (entries.some(entry => entry.isIntersecting)) {
                    measure();
                    if (active.measured) { panelView?.disconnect(); panelView = null; }
                }
            });
            panelView.observe(dialog);
        }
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
            url.searchParams.set('panel_support', '1');
            url.searchParams.set('viewer_support', '1');
            url.searchParams.set('measure', '1');
            const query = new URLSearchParams(location.search);
            for (const key of ['utm_source', 'utm_medium', 'utm_campaign']) {
                const values = query.getAll(key);
                if (values.length === 1 && /^[a-z0-9][a-z0-9_.~ -]{0,99}$/i.test(values[0])) url.searchParams.set(key, values[0]);
            }
            const variant = active.statistics?.variant || previousVariant(active.id);
            if (variant) url.searchParams.set('variant', variant);
            if (active.source) {
                url.searchParams.set('trigger', active.source);
                if (active.source === 'delay') url.searchParams.set('elapsed', Math.min(86400, Math.floor(start / 1000)));
                if (active.source === 'scroll') url.searchParams.set('distance', active.distance);
                if (active.source === 'cart_add') {
                    url.searchParams.set('cart_receipt', active.cartReceipt);
                    if (active.cartAuthorization) url.searchParams.set('cart_refresh', active.cartAuthorization);
                }
            }
            if (root.dataset.page) url.searchParams.set('page_context', root.dataset.page);
            const resolve = async () => {
                if (active.viewerNonce) url.searchParams.set('viewer', '1');
                const response = await request(url, { credentials: active.viewerNonce ? 'same-origin' : 'omit',
                    headers: active.viewerNonce ? { 'X-WP-Nonce': active.viewerNonce } : undefined,
                    signal: controller.signal });
                if (!response.ok) throw new Error();
                return response.json();
            };
            let data = await resolve();
            if (data.viewerRequired === true && !active.viewerNonce && current() && root.dataset.viewer) {
                clearTimeout(timeout);
                timeout = setTimeout(() => controller.abort(), 12000);
                const context = new URL(root.dataset.viewer, location.href);
                if (context.origin !== location.origin) throw new Error();
                const response = await request(context, { credentials: 'same-origin', signal: controller.signal });
                if (!response.ok) throw new Error();
                const viewer = await response.json();
                if (!text(viewer.nonce, 32) || !viewer.nonce) throw new Error();
                active.viewerNonce = viewer.nonce;
                data = await resolve();
            }
            if (!current()) return;
            if (data.schemaVersion !== 1 || data.popupId !== active.id || data.requestToken !== token
                || ![data.serverNow, data.validUntil].every(Number.isSafeInteger) || data.serverNow < 1
                || data.validUntil <= data.serverNow || data.validUntil > data.serverNow + 60) throw new Error('Invalid resolver response');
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
                || !validPresentation(data.presentation)) throw new Error();
            if (active.source === 'cart_add' && active.cartAuthorization) {
                if (!/^[0-9]{10,12}\.[0-9a-f]{64}$/.test(data.cartRefresh || '')) throw new Error();
                active.cartAuthorization = data.cartRefresh;
            }
            active.form = data.externalForm;
            const lead = data.lead;
            active.lead = lead && text(lead.html, 4800) && signedToken.test(lead.token) ? lead : null;
            const stats = data.statistics;
            active.statistics = stats && (stats.variant === 'a' || stats.variant === 'b')
                && signedToken.test(stats.token) ? stats : null;
            if (active.statistics?.experiment) {
                try { sessionStorage.setItem(variantKey(active.id), active.statistics.variant); }
                catch {}
            }
            active.devices = data.devices ?? devices;
            if (!Array.isArray(active.devices) || !active.devices.length || !active.devices.every(device => devices.includes(device))) {
                throw new Error();
            }
            if (!active.devices.includes(currentDevice())) {
                if (active.source) finishAutomatic(active);
                else dismiss();
                return;
            }
            if (data.countdownEndsAt !== undefined && (!Number.isSafeInteger(data.countdownEndsAt)
                || !Number.isSafeInteger(data.serverNowMs) || data.serverNowMs < 1)) throw new Error('Invalid countdown deadline');
            active.countdownAt = data.countdownEndsAt === undefined ? Infinity : start + data.countdownEndsAt - data.serverNowMs;
            const present = async () => {
                if (!current() || controller.signal.aborted || performance.now() >= expiresAt) return false;
                if (active.source && !active.opened && (editingField() || conflictingModal()
                    || !active.devices.includes(currentDevice()))) return false;
                if (active.source === 'cart_add' && !active.cartAuthorization) {
                    const claimUrl = new URL(url);
                    claimUrl.searchParams.set('cart_claim', '1');
                    claimUrl.searchParams.set('cart_revision', data.revision);
                    if (active.statistics?.variant) claimUrl.searchParams.set('variant', active.statistics.variant);
                    const claim = await request(claimUrl, { credentials: 'same-origin',
                        headers: { 'X-WP-Nonce': active.viewerNonce }, signal: controller.signal });
                    if (!claim.ok) return false;
                    const confirmed = await claim.json();
                    if (!current() || confirmed.state !== 'active' || confirmed.popupId !== active.id
                        || confirmed.requestToken !== token || confirmed.revision !== data.revision
                        || !/^[0-9]{10,12}\.[0-9a-f]{64}$/.test(confirmed.cartRefresh || '')) return false;
                    active.cartAuthorization = confirmed.cartRefresh;
                }
                if (!current() || controller.signal.aborted || performance.now() >= expiresAt
                    || (active.source && !active.opened && (editingField() || conflictingModal()
                        || !active.devices.includes(currentDevice())))) return false;
                active.shownAt ??= performance.now();
                active.delayAt = data.presentation.closeAfter ? active.shownAt + data.presentation.closeAfter * 1000 : Infinity;
                if (!checkClosing()) return false;
                render(data.presentation, data.revision);
                const shown = show();
                if (shown) measureView(active);
                return shown;
            };
            const frequency = data.presentation.frequency;
            const shown = active.source && !active.opened && frequency
                ? await showWithinLimit(active.id, frequency, controller.signal, present) : await present();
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

    function open(id, trigger, fallback = '', source = '', distance = 0, cartReceipt = null) {
        if (source && candidates.some(item => item.id === id && item.hideForSubscribers === true) && subscribedHere()) return false;
        if (session?.id === id && (!session.source || session.opened || source)) return true;
        if (conflictingModal()) return false;
        if (!dialog) setup();
        if (id > 0) dialog.dataset.tickloomSource = 'popup:' + id;
        if (session && isPanel() && session.id !== id) close(false);
        const fromPanel = trigger === reopen;
        if (reopenId) {
            reopen.hidden = true;
            reopenId = 0;
        }
        if (!dialog.open) {
            dialog.dataset.presentation = fromPanel ? 'panel' : 'modal';
            placePanel();
        }
        stop();
        clearTimeout(closingTimer);
        clearTimeout(automaticTimer);
        if (!source) {
            automaticDone = true;
            removeEventListener('scroll', onScroll);
        }
        session = { id, trigger, fallback, source, distance, signature: '', delayAt: Infinity,
            countdownAt: Infinity, devices, opened: dialog.open,
            cartReceipt: cartReceipt?.token || '', viewerNonce: cartReceipt?.nonce || '' };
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
            if (session.form) body.hidden = true;
            else state(labels.loading);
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
    if (cartAdded.length && root.dataset.cartModule) {
        import(root.dataset.cartModule).then(module => {
            cartTrigger = module.mount({ candidates: cartAdded, viewer: root.dataset.viewer,
                canOpen: canTryAutomatic, device: currentDevice, request,
                open: (id, receipt) => open(id, document.activeElement, '', 'cart_add', 0, receipt) });
        }).catch(() => {});
    }
    fragment();
    scheduleAutomatic();
})();
