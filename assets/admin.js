(() => {
    'use strict';

    const formPicker = document.getElementById('tickloom-form-choice');
    if (formPicker) {
        const scope = formPicker.closest('.tickloom-form-settings');
        const syncForm = () => {
            const signups = formPicker.value.startsWith('signups:');
            scope.querySelector('[data-tickloom-external-success]').hidden = signups;
            const help = scope.querySelector('[data-tickloom-signups-success]');
            if (help) help.hidden = !signups;
        };
        formPicker.addEventListener('change', syncForm);
        syncForm();
    }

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

    const backdrop = editor.elements.backdrop_effect;
    const backdropFields = editor.querySelectorAll('[data-tickloom-backdrop]');
    const syncBackdrop = () => {
        for (const fields of backdropFields) {
            fields.hidden = fields.dataset.tickloomBackdrop !== backdrop.value;
            for (const input of fields.querySelectorAll('input')) input.disabled = fields.hidden;
        }
    };
    if (backdrop) {
        backdrop.addEventListener('change', syncBackdrop);
        syncBackdrop();
    }

    const labels = window.tickloomPopupImageL10n;
    const media = window.wp?.media;
    if (!labels || !media) return;

    const contentId = 'tickloom_popup_message';
    const buttonId = 'tickloom_popup_image';
    let library, insertImage;
    function openImageLibrary(insert) {
        insertImage = insert;
        if (!library) {
            library = media({
                title: labels.title,
                button: { text: labels.insert },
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
                insertImage(tag.outerHTML);
            });
        }
        library.open();
    }

    window.jQuery(document).on('tinymce-editor-setup.tickloomPopups', (event, content) => {
        if (content.id !== contentId) return;
        content.addButton(buttonId, {
            icon: 'image',
            tooltip: labels.add,
            onclick() {
                const caret = content.selection.getBookmark(2, true);
                openImageLibrary(html => {
                    content.focus();
                    content.selection.moveToBookmark(caret);
                    content.insertContent(html);
                });
            },
        });
    });

    window.QTags.addButton(buttonId, labels.add, (button, textarea) => {
        const { selectionStart, selectionEnd } = textarea;
        openImageLibrary(html => {
            textarea.focus();
            textarea.setRangeText(html, selectionStart, selectionEnd, 'end');
            textarea.dispatchEvent(new Event('input', { bubbles: true }));
        });
    }, '', '', labels.add, 55, contentId);
})();
