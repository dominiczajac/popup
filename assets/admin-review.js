/* Do not redisplay an already consumed card when the browser restores an old page. */
window.addEventListener('pageshow', event => {
    const card = event.persisted && document.querySelector('[data-tickloom-review-card]');
    if (card) card.hidden = true;
});
