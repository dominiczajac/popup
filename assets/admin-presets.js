/* global tinymce, tickloomPopupPresetL10n */
(() => {
    'use strict';
    const editor = document.querySelector('#tickloom-popup-editor');
    const panel = editor?.querySelector('[data-tickloom-popup-presets]');
    const labels = window.tickloomPopupPresetL10n;
    if (!panel || !labels || typeof window.fetch !== 'function') return;
    const endpoint = new URL(panel.dataset.endpoint, window.location.href);

    const fields = JSON.parse(panel.dataset.fields);
    const chooser = panel.querySelector('#tickloom-popup-preset');
    const apply = panel.querySelector('#tickloom-popup-apply-preset');
    const remove = panel.querySelector('#tickloom-popup-remove-preset');
    const status = panel.querySelector('#tickloom-popup-preset-status');
    const savePanel = editor.querySelector('[data-tickloom-popup-preset-save]');
    const save = savePanel.querySelector('#tickloom-popup-save-preset');
    const name = savePanel.querySelector('#tickloom-popup-preset-name');
    let busy = false;

    const visualEditor = () => window.tinymce?.get('tickloom_popup_message');

    function fieldValue(key) {
        const input = editor.elements.namedItem(key);
        if (!input) return '';
        if (key === 'message_html') {
            const visual = visualEditor();
            if (visual && !visual.isHidden()) return visual.getContent();
        }
        if (key === 'custom_css' && input.tickloomPopupCodeEditor) return input.tickloomPopupCodeEditor.getValue();
        return input.type === 'checkbox' ? (input.checked ? '1' : '') : input.value;
    }

    function applyFields(values) {
        for (const key of fields) {
            const input = editor.elements.namedItem(key);
            const value = values[key];
            if (!input || typeof value !== 'string') continue;
            if (input.type === 'checkbox') input.checked = value === '1';
            else input.value = value;
            if (key === 'message_html') {
                const visual = visualEditor();
                visual?.setContent(value);
                input.value = value;
            }
            if (key === 'custom_css') input.tickloomPopupCodeEditor?.setValue(value);
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    function syncButtons() {
        chooser.disabled = busy;
        save.disabled = busy;
        apply.disabled = remove.disabled = busy || !chooser.value;
    }

    function replaceChoices(names, selected = '') {
        chooser.length = 1;
        for (const [id, label] of Object.entries(names)) chooser.add(new Option(label, id));
        chooser.value = selected;
    }

    async function request(operation) {
        if (busy) return;
        const statusArea = operation === 'save' ? savePanel : panel;
        if (status.parentNode !== statusArea) statusArea.appendChild(status);
        if (endpoint.origin !== window.location.origin) {
            status.textContent = labels.requestError;
            return;
        }
        const body = new URLSearchParams({
            action: 'tickloom_popups_presets',
            nonce: panel.dataset.nonce,
            preset_operation: operation,
        });
        if (operation === 'save') {
            if (!name.value.trim()) {
                status.textContent = labels.nameRequired;
                name.focus();
                return;
            }
            body.set('preset_name', name.value);
            for (const key of fields) body.set(key, fieldValue(key));
        } else {
            if (!chooser.value) return;
            if (operation === 'remove' && !window.confirm(labels.removeConfirm)) return;
            body.set('preset_id', chooser.value);
        }
        busy = true;
        syncButtons();
        status.textContent = '';
        try {
            const response = await window.fetch(endpoint, { method: 'POST', credentials: 'same-origin', redirect: 'error', body });
            const result = await response.json();
            if (!response.ok || !result.success || !result.data) {
                status.textContent = result?.data?.message || labels.requestError;
                return;
            }
            if (operation === 'apply') {
                applyFields(result.data.fields);
                status.textContent = labels.applied;
            } else if (operation === 'save') {
                replaceChoices(result.data.names, result.data.id);
                name.value = '';
                status.textContent = labels.saved;
            } else {
                replaceChoices(result.data.names);
                status.textContent = labels.removed;
            }
        } catch {
            status.textContent = labels.requestError;
        } finally {
            busy = false;
            syncButtons();
        }
    }

    chooser.addEventListener('change', syncButtons);
    name.addEventListener('keydown', event => {
        if (event.key === 'Enter' && !event.isComposing) {
            event.preventDefault();
            request('save');
        }
    });
    save.addEventListener('click', () => request('save'));
    apply.addEventListener('click', () => request('apply'));
    remove.addEventListener('click', () => request('remove'));
    syncButtons();
    panel.hidden = savePanel.hidden = false;
})();
