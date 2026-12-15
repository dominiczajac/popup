/* Private editor preview. The same script acknowledges a sandboxed preview document. */
(() => {
    'use strict';
    const type = 'tickloom-admin-preview';
    if (document.body.hasAttribute('data-tickloom-preview-document')) {
        const clocks = JSON.parse(document.body.dataset.previewClocks || '{}');
        // Keep the child sandboxed. Construct DOM nodes so clock data is never parsed as HTML.
        document.addEventListener('tickloom:preview-clock', event => {
            const frame = event.detail;
            const data = clocks[frame.getAttribute('src')];
            if (!data?.script || new URL(data.script).origin !== location.origin) return;
            const doc = document.implementation.createHTMLDocument();
            doc.body.style.margin = '0';
            const fallback = doc.createElement('img');
            fallback.id = 'ect-frame-fallback';
            fallback.src = data.fallback;
            fallback.alt = frame.title;
            const canvas = doc.createElement('canvas');
            canvas.id = 'ect-frame-canvas';
            canvas.hidden = true;
            canvas.width = data.w;
            canvas.height = data.h;
            canvas.setAttribute('aria-label', frame.title);
            const style = doc.createElement('style');
            style.textContent = 'img, canvas {width:100%;height:auto;vertical-align:top}';
            const json = doc.createElement('script');
            json.id = 'ect-frame-data';
            json.type = 'application/json';
            json.textContent = JSON.stringify(data).replace(/</g, '\\u003c');
            const script = doc.createElement('script');
            script.setAttribute('nonce', data.nonce);
            script.src = data.script;
            doc.body.append(style, fallback, canvas, json, script);
            frame.removeAttribute('src');
            frame.srcdoc = '<!doctype html>' + doc.documentElement.outerHTML;
        });
        document.addEventListener('click', event => {
            if (event.target.closest('a[href]')) event.preventDefault();
        }, true);
        document.addEventListener('submit', event => event.preventDefault(), true);
        document.addEventListener('DOMContentLoaded', () => {
            if (window.parent === window) return;
            document.querySelector('[data-tickloom-popup-preview]')?.click();
            window.parent.postMessage({type}, location.origin);
        }, {once: true});
        return;
    }

    const pane = document.querySelector('[data-tickloom-live-preview]');
    if (!pane) return;
    const editor = document.getElementById(pane.dataset.editor);
    if (!editor) return;
    const dialog = pane.querySelector('dialog');
    const stage = pane.querySelector('[data-preview-stage]');
    const size = pane.querySelector('[data-preview-size]');
    const expand = pane.querySelector('[data-preview-expand]');
    const close = pane.querySelector('[data-preview-close]');
    const status = pane.querySelector('[data-preview-status]');
    const controls = [...pane.querySelectorAll('[data-preview-option]')];
    const overrides = JSON.parse(pane.dataset.previewPost);
    const names = new Set((pane.dataset.previewFields || '').split(' ').filter(Boolean));
    let active, pending, lastAttempt, waiting, timer;
    const refresh = pane.querySelector('[data-preview-refresh]');
    let sequence = 0;
    let retry;
    refresh.hidden = true;

    function snapshot() {
        const values = new FormData(editor);
        for (const field of editor.querySelectorAll('textarea[name]')) {
            const visual = window.tinymce?.get(field.id);
            const code = field.closest('.CodeMirror')?.CodeMirror
                || field.nextElementSibling?.CodeMirror || field.tickloomPopupCodeEditor;
            if (visual && !visual.isHidden()) values.set(field.name, visual.getContent());
            else if (code) values.set(field.name, code.getValue());
        }
        for (const [key, value] of overrides) values.set(key, value);
        const entries = [...values].filter(([key, value]) => typeof value === 'string'
            && (!names.size || names.has(key.split('[')[0]) || overrides.some(([name]) => name === key)));
        for (const field of controls) entries.push([field.name, field.value]);
        return {data: entries, key: JSON.stringify(entries)};
    }

    function resize() {
        const width = Number(size.value);
        const height = width === 390 ? 640 : 480;
        dialog.style.setProperty('--tickloom-preview-width', width + 'px');
        const scale = Math.min(1, stage.clientWidth / width);
        stage.style.setProperty('--tickloom-preview-height', (height * scale) + 'px');
        for (const frame of [active, pending?.frame]) {
            if (!frame) continue;
            frame.style.width = width + 'px';
            frame.style.height = height + 'px';
            frame.style.left = (stage.clientWidth - width * scale) / 2 + 'px';
            frame.style.transform = 'scale(' + scale + ')';
        }
    }

    function finish(ready) {
        const request = pending;
        if (!request) return;
        if (!document.hidden) waiting = snapshot();
        pending = null;
        clearTimeout(request.timeout);
        if (ready && (!active || !waiting || waiting.key === request.key)) {
            active?.remove();
            active = request.frame;
            active.classList.remove('tickloom-preview-pending');
            active.removeAttribute('tabindex');
            active.removeAttribute('aria-hidden');
        } else {
            request.frame.remove();
        }
        stage.removeAttribute('aria-busy');
        status.textContent = ready ? pane.dataset.ready : pane.dataset.error;
        resize();
        refresh.hidden = ready;
        if (waiting?.key !== request.key) requestPreview();
        else if (!ready && !request.retried) {
            // Recover from a transient failure without looping on invalid input.
            retry = setTimeout(() => {
                if (document.hidden) lastAttempt = null;
                else requestPreview(true, true);
            }, 1200);
        }
    }

    function requestPreview(force = false, retried = false) {
        if (document.hidden) return;
        waiting = snapshot();
        if (pending || (!force && waiting.key === lastAttempt)) return;
        clearTimeout(retry);
        retried = retried && waiting.key === lastAttempt;
        lastAttempt = waiting.key;
        refresh.hidden = true;
        const frame = document.createElement('iframe');
        frame.name = 'tickloom-design-preview-' + ++sequence;
        frame.title = pane.dataset.frameTitle;
        frame.className = 'tickloom-preview-pending';
        frame.setAttribute('sandbox', 'allow-scripts');
        frame.setAttribute('referrerpolicy', 'no-referrer');
        frame.setAttribute('aria-hidden', 'true');
        frame.tabIndex = -1;
        pending = {frame, retried, key: waiting.key, timeout: setTimeout(() => finish(false), 9000)};
        stage.setAttribute('aria-busy', 'true');
        status.textContent = pane.dataset.loading;

        const post = document.createElement('form');
        post.hidden = true;
        post.method = 'post';
        post.action = pane.dataset.previewUrl;
        post.target = frame.name;
        for (const [name, value] of waiting.data) {
            const item = document.createElement('textarea');
            item.name = name;
            item.value = value;
            post.append(item);
        }
        frame.addEventListener('load', () => {
            if (pending?.frame !== frame) return;
            document.body.append(post);
            HTMLFormElement.prototype.submit.call(post);
            post.remove();
        }, {once: true});
        stage.append(frame);
        resize();
    }

    window.addEventListener('message', event => {
        if (pending && event.source === pending.frame.contentWindow
            && (event.origin === 'null' || event.origin === location.origin)
            && event.data?.type === type) finish(true);
    });
    const schedule = () => {
        clearTimeout(timer);
        timer = setTimeout(requestPreview, 300);
    };
    // TinyMCE edits happen inside a separate document.
    const watch = visual => {
        if (editor.contains(visual.getElement())) visual.on('input change undo redo SetContent', schedule);
    };
    window.tinymce?.editors?.forEach(watch);
    window.tinymce?.on('AddEditor', event => watch(event.editor));
    editor.addEventListener('input', schedule);
    editor.addEventListener('change', schedule);
    controls.forEach(control => control.addEventListener('change', schedule));
    size.addEventListener('change', resize);
    refresh.addEventListener('click', () => requestPreview(true));
    expand.addEventListener('click', () => {
        dialog.removeAttribute('open');
        dialog.showModal();
        resize();
    });
    close.addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => {
        dialog.setAttribute('open', '');
        expand.focus();
        resize();
    });
    if (window.ResizeObserver) new ResizeObserver(resize).observe(stage);
    else window.addEventListener('resize', resize);
    // Detect editor and preset changes that do not dispatch a native input event.
    setInterval(() => {
        if (!document.hidden && !pending && snapshot().key !== lastAttempt) schedule();
    }, 850);
    document.addEventListener('visibilitychange', schedule);
    window.addEventListener('pageshow', event => {
        if (event.persisted) requestPreview(true);
    });
    requestPreview();
})();
