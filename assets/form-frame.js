(() => {
    'use strict';
    const root = document.getElementById('tickloom-form-frame');
    if (!root || window.parent === window) return;
    const send = (status, detail) => parent.postMessage({ type: 'tickloom-form-frame', status, detail, height: Math.ceil(root.getBoundingClientRect().height) }, location.origin);
    function success() { send('success'); }
    if (root.dataset.provider === 'signups') {
        document.addEventListener('tickloom:signup', event => {
            if (String(event.detail?.formId) === root.dataset.form) send('signup', event.detail);
        });
    } else if (root.dataset.provider === 'cf7') {
        root.addEventListener('wpcf7mailsent', event => { if (String(event.detail?.contactFormId) === root.dataset.form) success(); });
    } else if (window.jQuery) {
        window.jQuery(root).on('wpformsAjaxSubmitSuccess', '.wpforms-form', function (event, response) {
            if (this.dataset.formid === root.dataset.form && !response?.data?.redirect_url) success();
        });
    }
    if (window.ResizeObserver) new ResizeObserver(() => send('resize')).observe(root);
    send(root.hasAttribute('data-sent') ? 'success' : 'resize');
})();
