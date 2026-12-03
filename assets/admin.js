(() => {
    'use strict';
    const editor = document.querySelector('#tickloom-popup-editor');
    if (!editor) return;

    for (const control of editor.querySelectorAll('[data-tickloom-color]')) {
        const text = control.querySelector('input[type="text"]');
        const pickerLabel = control.querySelector('[data-tickloom-picker]');
        const picker = pickerLabel.querySelector('input');
        const syncPicker = () => {
            const hex = text.value.replace(/^#/, '').toLowerCase();
            if (/^[0-9a-f]{3}$/.test(hex)) picker.value = '#' + Array.from(hex, digit => digit + digit).join('');
            if (/^[0-9a-f]{6}$/.test(hex)) picker.value = '#' + hex;
        };
        text.addEventListener('input', syncPicker);
        picker.addEventListener('input', () => { text.value = picker.value; });
        picker.addEventListener('change', () => { text.value = picker.value; });
        text.pattern = '#?([a-fA-F0-9]{3}|[a-fA-F0-9]{6})';
        pickerLabel.hidden = false;
        syncPicker();
    }

    const mode = editor.elements.size_mode;
    const dimensions = editor.querySelector('[data-tickloom-fixed]');
    const syncSize = () => {
        dimensions.hidden = mode.value === 'auto';
        for (const input of dimensions.querySelectorAll('input')) input.disabled = dimensions.hidden;
    };
    mode.addEventListener('change', syncSize);
    syncSize();

    const imageButton = editor.querySelector('[data-tickloom-image]');
    const media = window.wp?.media;
    if (!imageButton || !media?.editor) return;
    let library;
    imageButton.addEventListener('click', () => {
        if (!library) {
            library = media({
                title: imageButton.dataset.title,
                button: { text: imageButton.dataset.insert },
                library: { type: 'image' },
                multiple: false,
            });
            library.on('select', () => {
                const image = library.state().get('selection').first()?.toJSON();
                const id = Number(image?.id);
                if (!Number.isSafeInteger(id) || id < 1 || typeof image.url !== 'string') return;
                const tag = document.createElement('img');
                tag.className = 'wp-image-' + id;
                tag.src = image.url;
                tag.alt = image.alt || '';
                tag.width = image.width;
                tag.height = image.height;
                window.wpActiveEditor = 'tickloom_popup_message';
                media.editor.insert(tag.outerHTML);
            });
        }
        library.open();
    });
})();
