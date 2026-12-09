(function () {
    'use strict';

    var form = document.querySelector('[data-course-search]');
    var results = document.querySelector('[data-course-results]');
    var loading = document.querySelector('[data-course-loading]');
    var errorBox = document.querySelector('[data-course-error]');
    var retry = document.querySelector('[data-course-retry]');

    if (!form || !results) {
        return;
    }

    var endpoint = results.getAttribute('data-endpoint') || '';

    if (endpoint === '') {
        return;
    }

    var input = form.querySelector('[data-course-search-input]');
    var filterInput = form.querySelector('[data-course-filter-input]');
    var reset = form.querySelector('[data-course-reset]');
    var controller = null;
    var debounce = null;
    var currentPage = 1;

    function readState() {
        return {
            q: input ? input.value.trim() : '',
            filter: filterInput ? (filterInput.value || 'all') : 'all',
            page: currentPage
        };
    }

    function queryString(state) {
        var params = [];

        if (state.q !== '') {
            params.push('q=' + encodeURIComponent(state.q));
        }

        if (state.filter !== '' && state.filter !== 'all') {
            params.push('filter=' + encodeURIComponent(state.filter));
        }

        if (state.page > 1) {
            params.push('page=' + encodeURIComponent(String(state.page)));
        }

        return params.join('&');
    }

    function setBusy(busy) {
        results.setAttribute('aria-busy', busy ? 'true' : 'false');

        if (loading) {
            loading.hidden = !busy;
        }
    }

    function showError(show) {
        if (errorBox) {
            errorBox.hidden = !show;
        }
    }

    function toggleReset() {
        if (reset) {
            reset.hidden = !input || input.value.trim() === '';
        }
    }

    function syncUrl(state, push) {
        var qs = queryString(state);
        var target = window.location.pathname + (qs === '' ? '' : '?' + qs);

        try {
            if (push && window.history && typeof window.history.pushState === 'function') {
                window.history.pushState({ studentCourses: true }, '', target);
            } else if (window.history && typeof window.history.replaceState === 'function') {
                window.history.replaceState({ studentCourses: true }, '', target);
            }
        } catch (e) {}
    }

    function focusActiveFilter() {
        var active = results.querySelector('[data-course-filters] .is-active');

        if (active && typeof active.focus === 'function') {
            active.focus({ preventScroll: true });
        }
    }

    function load(page, push, revealFilter) {
        if (input) {
            input.value = input.value.slice(0, 100);
        }

        currentPage = Math.max(1, parseInt(page, 10) || 1);

        var state = readState();
        var qs = queryString(state);

        window.clearTimeout(debounce);

        if (controller) {
            controller.abort();
        }

        controller = typeof AbortController === 'function' ? new AbortController() : null;

        setBusy(true);
        showError(false);

        var options = {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        };

        if (controller) {
            options.signal = controller.signal;
        }

        fetch(endpoint + (qs === '' ? '' : '?' + qs), options)
            .then(function (response) {
                return response.json().catch(function () {
                    throw new Error('invalid_json');
                });
            })
            .then(function (payload) {
                if (!payload || payload.ok !== true || !payload.data || typeof payload.data.html !== 'string') {
                    throw new Error('invalid_payload');
                }

                results.innerHTML = payload.data.html;

                if (payload.data.query && typeof payload.data.query.filter === 'string' && filterInput) {
                    filterInput.value = payload.data.query.filter;
                }

                currentPage = payload.data.pagination ? parseInt(payload.data.pagination.page, 10) || 1 : currentPage;

                toggleReset();
                syncUrl(readState(), push);
                setBusy(false);
                showError(false);

                if (revealFilter) {
                    focusActiveFilter();
                }
            })
            .catch(function (error) {
                if (error && error.name === 'AbortError') {
                    return;
                }

                setBusy(false);
                showError(true);
            });
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        load(1, true, false);
    });

    if (input) {
        input.addEventListener('input', function () {
            toggleReset();

            window.clearTimeout(debounce);
            debounce = window.setTimeout(function () {
                load(1, false, false);
            }, 400);
        });
    }

    if (reset) {
        reset.addEventListener('click', function (event) {
            event.preventDefault();

            if (input) {
                input.value = '';
                input.focus();
            }

            if (filterInput) {
                filterInput.value = 'all';
            }

            toggleReset();
            load(1, true, false);
        });
    }

    results.addEventListener('click', function (event) {
        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        var target = event.target;

        if (!target || !target.closest) {
            return;
        }

        var filterLink = target.closest('[data-course-filter]');

        if (filterLink) {
            event.preventDefault();

            if (filterInput) {
                filterInput.value = filterLink.getAttribute('data-course-filter') || 'all';
            }

            load(1, true, true);
            return;
        }

        var resetLink = target.closest('[data-course-reset]');

        if (resetLink) {
            event.preventDefault();

            if (input) {
                input.value = '';
            }

            if (filterInput) {
                filterInput.value = 'all';
            }

            toggleReset();
            load(1, true, false);
            return;
        }

        var pageLink = target.closest('[data-course-page]');

        if (pageLink) {
            event.preventDefault();

            var match = /[?&]page=(\d+)/.exec(pageLink.getAttribute('href') || '');
            load(match ? parseInt(match[1], 10) : 1, true, false);
        }
    });

    if (retry) {
        retry.addEventListener('click', function () {
            load(currentPage, false, false);
        });
    }

    window.addEventListener('popstate', function () {
        var params = new URLSearchParams(window.location.search);

        if (input) {
            input.value = params.get('q') || '';
        }

        if (filterInput) {
            filterInput.value = params.get('filter') || 'all';
        }

        toggleReset();
        load(parseInt(params.get('page') || '1', 10) || 1, false, false);
    });

    toggleReset();
})();
