(function () {
    'use strict';

    /* My Courses: filters are applied in place. No request, no reload. */
    var filters = document.querySelector('[data-course-filters]');
    var list = document.querySelector('[data-course-list]');

    if (filters && list) {
        var buttons = Array.prototype.slice.call(filters.querySelectorAll('[data-course-filter]'));
        var cards = Array.prototype.slice.call(list.querySelectorAll('[data-status]'));
        var summary = document.querySelector('[data-course-summary]');
        var emptyFilter = document.querySelector('[data-course-filter-empty]');
        var summaryTemplate = filters.getAttribute('data-summary-template') || '';
        var current = 'all';

        var apply = function (status) {
            var shown = 0;

            current = status;

            cards.forEach(function (card) {
                var match = status === 'all' || card.getAttribute('data-status') === status;
                card.hidden = !match;

                if (match) {
                    shown++;
                }
            });

            buttons.forEach(function (button) {
                var active = button.getAttribute('data-course-filter') === status;
                button.setAttribute('aria-pressed', active ? 'true' : 'false');
                button.classList.toggle('is-active', active);
            });

            if (summary) {
                summary.textContent = summaryTemplate
                    .replace(':shown', String(shown))
                    .replace(':total', String(cards.length));
            }

            if (emptyFilter) {
                emptyFilter.hidden = shown !== 0;
            }

            try {
                var url = new URL(window.location.href);
                if (status === 'all') {
                    url.searchParams.delete('filter');
                } else {
                    url.searchParams.set('filter', status);
                }
                window.history.replaceState(null, '', url.toString());
            } catch (e) {}
        };

        buttons.forEach(function (button) {
            button.addEventListener('click', function () {
                var status = button.getAttribute('data-course-filter') || 'all';

                if (status !== current) {
                    apply(status);
                }
            });
        });

        var initial = 'all';
        try {
            var fromUrl = new URL(window.location.href).searchParams.get('filter') || '';
            if (fromUrl === 'in_progress' || fromUrl === 'not_started' || fromUrl === 'completed') {
                initial = fromUrl;
            }
        } catch (e) {}

        if (initial !== 'all') {
            apply(initial);
        } else {
            if (summary && summaryTemplate !== '') {
                summary.textContent = summaryTemplate
                    .replace(':shown', String(cards.length))
                    .replace(':total', String(cards.length));
            }
            buttons.forEach(function (button) {
                button.classList.toggle('is-active', button.getAttribute('data-course-filter') === 'all');
            });
        }
    }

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
