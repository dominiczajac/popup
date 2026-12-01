((wp) => {
    'use strict';
    const button = document.querySelector('[data-tickloom-popup-image]');
    const field = document.getElementById('tickloom-popup-media');
    if (!button || !field || !wp.media) return;
    const { __ } = wp.i18n;
    let picker;
    button.addEventListener('click', () => {
        if (!picker) {
            picker = wp.media({
                title: __('Select a public image', 'tickloom-popups'),
                button: { text: __('Use image', 'tickloom-popups') },
                library: { type: 'image' },
                multiple: false,
            });
            picker.on('select', () => {
                const image = picker.state().get('selection').first();
                if (image) field.value = String(image.id);
                button.focus();
            });
        }
        picker.open();
    });
})(window.wp);
