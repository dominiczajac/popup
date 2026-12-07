/* Tickloom editor tabs. Hidden panels stay enabled and belong to one form. */
(() => {
    'use strict';
    const group = document.querySelector('[data-tickloom-edit-tabs]');
    if (!group || !group.closest('form')) return;
    const form = group.closest('form');
    const list = group.querySelector('[data-tickloom-tablist]');
    const toggle = group.querySelector('[data-tickloom-show-all]');
    if (!list || !toggle) return;
    const buttons = Array.from(list.querySelectorAll('button[data-panel]'));
    const panels = buttons.map(button => document.getElementById(button.dataset.panel));
    if (!buttons.length || panels.some(panel => !panel || !form.contains(panel))) return;
    let selected = 0;
    let showingAll = false;
    let reportingInvalid = false;

    function update(index, all = false) {
        selected = index;
        showingAll = all;
        toggle.setAttribute('aria-pressed', String(all));
        if (all) list.removeAttribute('role');
        else list.setAttribute('role', 'tablist');
        panels.forEach((panel, i) => {
            const button = buttons[i];
            panel.hidden = !all && i !== index;
            if (all) {
                button.removeAttribute('role');
                button.removeAttribute('aria-selected');
                panel.removeAttribute('role');
                panel.removeAttribute('aria-labelledby');
                button.removeAttribute('tabindex');
            } else {
                button.setAttribute('role', 'tab');
                button.setAttribute('aria-selected', String(i === index));
                panel.setAttribute('role', 'tabpanel');
                panel.setAttribute('aria-labelledby', button.id);
                button.tabIndex = i === index ? 0 : -1;
            }
            if (!panel.hidden) requestAnimationFrame(() => {
                panel.querySelectorAll('.CodeMirror').forEach(editor => editor.CodeMirror?.refresh());
            });
        });
    }

    function panelIndex(target) {
        return target ? panels.findIndex(panel => panel.contains(target)) : -1;
    }

    function reveal(target) {
        const index = panelIndex(target);
        if (index < 0) return;
        if (!showingAll && index !== selected) update(index);
        for (let ancestor = target.parentElement; ancestor && ancestor !== form; ancestor = ancestor.parentElement) {
            if (ancestor.tagName === 'DETAILS') ancestor.open = true;
        }
    }

    function fromHash(hash) {
        return hash.startsWith('#') ? document.getElementById(hash.slice(1)) : null;
    }

    function choose(index) {
        update(index);
        history.replaceState(null, '', '#' + panels[index].id);
    }

    buttons.forEach((button, index) => {
        button.addEventListener('click', () => choose(index));
        button.addEventListener('keydown', event => {
            if (showingAll) return;
            const last = buttons.length - 1;
            const rtl = getComputedStyle(list).direction === 'rtl';
            const step = event.key === 'ArrowRight' ? (rtl ? -1 : 1) : event.key === 'ArrowLeft' ? (rtl ? 1 : -1) : 0;
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? last : step ? (index + step + buttons.length) % buttons.length : -1;
            if (next !== -1) {
                event.preventDefault();
                choose(next);
                buttons[next].focus();
            }
        });
    });
    toggle.addEventListener('click', () => {
        if (showingAll) choose(selected);
        else {
            update(selected, true);
            history.replaceState(null, '', '#tickloom-all');
        }
    });
    document.addEventListener('click', event => {
        const anchor = event.target.closest?.('a[href^="#"]');
        if (anchor) reveal(fromHash(anchor.hash));
    }, true);
    addEventListener('hashchange', () => {
        if (location.hash === '#tickloom-all') update(selected, true);
        else {
            const index = panelIndex(fromHash(location.hash));
            if (index >= 0) update(index);
        }
    });
    form.addEventListener('invalid', event => {
        if (reportingInvalid) return;
        reportingInvalid = true;
        reveal(event.target);
        setTimeout(() => { reportingInvalid = false; }, 0);
    }, true);

    const error = form.querySelector('[aria-invalid="true"], .tickloom-pb-field-error, .ect-error:not(:empty)');
    const initialError = panelIndex(error);
    const initialHash = panelIndex(fromHash(location.hash));
    update(Math.max(0, initialError >= 0 ? initialError : initialHash), location.hash === '#tickloom-all');
    group.hidden = false;
})();
