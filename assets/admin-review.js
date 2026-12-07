/* Save a private WordPress preference without interrupting an open editor. */
(() => {
    'use strict';
    const card = document.querySelector('[data-tickloom-review]');
    const form = card?.querySelector('form');
    // The hidden input named action shadows the form.action DOM property.
    const endpoint = form?.getAttribute('action');
    if (!endpoint || typeof window.fetch !== 'function') return;
    const link = form.querySelector('[data-tickloom-review-link]');
    const error = card.querySelector('[data-tickloom-review-error]');
    let pending = false;

    async function save(choice) {
        if (pending) return;
        pending = true;
        error.hidden = true;
        const data = new FormData(form);
        data.set('review_choice', choice);
        data.set('review_response', 'json');
        try {
            const response = await fetch(endpoint, {method: 'POST', credentials: 'same-origin', body: data});
            if (!response.ok || !(await response.json()).success) throw new Error();
            if (card.contains(document.activeElement)) {
                const heading = card.closest('.wrap')?.querySelector('h1');
                if (heading) {
                    if (!heading.hasAttribute('tabindex')) heading.setAttribute('tabindex', '-1');
                    heading.focus({preventScroll: true});
                }
            }
            card.hidden = true;
        } catch {
            error.hidden = false;
        } finally {
            pending = false;
        }
    }

    form.addEventListener('submit', event => {
        event.preventDefault();
        save('later');
    });
    // Preserve native link behavior (including keyboard and opening a new tab).
    link.addEventListener('click', () => save('rate'));
    link.addEventListener('auxclick', event => { if (event.button === 1) save('rate'); });
})();
