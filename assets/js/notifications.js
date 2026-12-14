(function () {
    'use strict';

    /* Notification center: prevent double submits and show per-action busy state. */

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-notification-action')) {
            return;
        }

        /* A confirm dialog is open (phase14.js already prevented this pass). */
        if (event.defaultPrevented) {
            return;
        }

        if (form.dataset.submitting === '1') {
            event.preventDefault();
            return;
        }

        form.dataset.submitting = '1';
        form.setAttribute('aria-busy', 'true');

        var buttons = form.querySelectorAll('button');
        for (var i = 0; i < buttons.length; i += 1) {
            buttons[i].disabled = true;
            buttons[i].classList.add('is-busy');
        }
    });
})();
