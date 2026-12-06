((wp) => {
    'use strict';
    const { __ } = wp.i18n;
    const { createElement: h } = wp.element;
    wp.blocks.registerBlockType('tickloom/popup-button', {
        edit({ attributes, setAttributes }) {
            const fields = [
                ['popupId', __('Popup ID', 'tickloom-popups')],
                ['label', __('Button label', 'tickloom-popups')],
                ['fallbackUrl', __('Fallback address', 'tickloom-popups')],
            ];
            const complete = /^[1-9]\d*$/.test(attributes.popupId || '') && Boolean(attributes.label?.trim())
                && (/^https?:\/\/\S+$/i.test(attributes.fallbackUrl || '') || /^\/(?!\/)\S*$/.test(attributes.fallbackUrl || ''));
            return h('div', wp.blockEditor.useBlockProps(), fields.map(([key, label]) => h(wp.components.TextControl, {
                key, label, value: attributes[key] || '', required: true,
                onChange: value => setAttributes({ [key]: value }),
            })), complete ? null : h('p', {}, __('Enter a popup ID, a label, and an HTTP, HTTPS, or site-relative fallback address.', 'tickloom-popups')));
        },
        save: () => null,
    });
})(window.wp);
