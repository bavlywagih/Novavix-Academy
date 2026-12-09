(function () {
    'use strict';

    /* My Courses search/filter/pagination lives in student-courses.js. */

    /* Enroll forms: prevent double submits while the redirect happens. */
    Array.prototype.slice.call(document.querySelectorAll('[data-enroll-form]')).forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (form.getAttribute('data-busy') === '1') {
                event.preventDefault();
                return;
            }

            form.setAttribute('data-busy', '1');
            form.setAttribute('aria-busy', 'true');

            Array.prototype.slice.call(form.querySelectorAll('button[type="submit"]')).forEach(function (button) {
                button.disabled = true;
            });
        });
    });
})();
