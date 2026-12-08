/* Loaded only when a site administrator enables the analytics data layer. */
(() => {
    'use strict';
    window.tickloomPopupLayer = (id, action, variant) => {
        if (!Number.isSafeInteger(Number(id))) return;
        const layer = window.dataLayer ??= [];
        if (Array.isArray(layer)) layer.push({ event: 'tickloom_popup_' + action,
            tickloom_plugin: 'popups', tickloom_id: Number(id), tickloom_variant: variant });
    };
})();
