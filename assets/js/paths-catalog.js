(function () {
    'use strict';

    var form = document.querySelector('[data-paths-form]');
    var results = document.querySelector('[data-paths-results]');
    var loading = document.querySelector('[data-paths-loading]');
    var errorBox = document.querySelector('[data-paths-error]');
    var retry = document.querySelector('[data-paths-retry]');
    var reset = document.querySelector('[data-paths-reset]');

    if (!form || !results) {
        return;
    }

    var endpoint = results.getAttribute('data-endpoint') || '';

    if (endpoint === '') {
        return;
    }

    var fields = ['q', 'level', 'category', 'sort'];
    var search = form.querySelector('input[name="q"]');
    var selects = fields
        .filter(function (name) { return name !== 'q'; })
        .map(function (name) { return form.querySelector('select[name="' + name + '"]'); })
        .filter(function (field) { return field !== null; });
    var controller = null;
    var debounce = null;

    function readField(name) {
        var field = form.querySelector('[name="' + name + '"]');

        return field ? field.value.trim() : '';
    }

    function currentState() {
        var state = {};

        fields.forEach(function (name) {
            state[name] = readField(name);
        });

        return state;
    }

    function queryString(state, page) {
        var params = [];

        fields.forEach(function (name) {
            if (state[name] !== '') {
                params.push(name + '=' + encodeURIComponent(state[name]));
            }
        });

        if (page && page > 1) {
            params.push('page=' + encodeURIComponent(String(page)));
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

    function syncUrl(state, page, push) {
        var qs = queryString(state, page);
        var url = window.location.pathname + (qs === '' ? '' : '?' + qs);

        if (push && window.history && typeof window.history.pushState === 'function') {
            window.history.pushState({ paths: true }, '', url);
        }
    }

    function load(page, push) {
        var state = currentState();
        var qs = queryString(state, page);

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

        var activeController = controller;

        fetch(endpoint + (qs === '' ? '' : '?' + qs), options)
            .then(function (response) {
                return response.json().catch(function () {
                    throw new Error('invalid_json');
                });
            })
            .then(function (payload) {
                if (activeController !== controller) {
                    return;
                }

                if (!payload || payload.ok !== true || !payload.data || typeof payload.data.html !== 'string') {
                    throw new Error('invalid_payload');
                }

                results.innerHTML = payload.data.html;
                setBusy(false);
                showError(false);
                syncUrl(state, payload.data.pagination ? payload.data.pagination.page : page, push);
            })
            .catch(function (error) {
                if (error && error.name === 'AbortError') {
                    return;
                }

                if (activeController !== controller) {
                    return;
                }

                setBusy(false);
                showError(true);
            });
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        load(1, true);
    });

    selects.forEach(function (field) {
        field.addEventListener('change', function () {
            load(1, true);
        });
    });

    if (search) {
        search.addEventListener('input', function () {
            window.clearTimeout(debounce);
            debounce = window.setTimeout(function () {
                load(1, false);
            }, 400);
        });
    }

    if (reset) {
        reset.addEventListener('click', function (event) {
            event.preventDefault();

            fields.forEach(function (name) {
                var field = form.querySelector('[name="' + name + '"]');

                if (field) {
                    field.value = '';
                }
            });

            load(1, true);
        });
    }

    results.addEventListener('click', function (event) {
        var retryButton = event.target.closest ? event.target.closest('[data-paths-retry]') : null;

        if (retryButton) {
            event.preventDefault();
            load(1, false);

            return;
        }

        var link = event.target.closest ? event.target.closest('[data-paths-page]') : null;

        if (!link) {
            return;
        }

        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        event.preventDefault();

        var target = link.getAttribute('href') || '';
        var page = 1;
        var match = /[?&]page=(\d+)/.exec(target);

        if (match) {
            page = parseInt(match[1], 10) || 1;
        }

        load(page, true);
    });

    if (retry) {
        retry.addEventListener('click', function () {
            load(1, false);
        });
    }

    window.addEventListener('popstate', function () {
        var params = new URLSearchParams(window.location.search);

        fields.forEach(function (name) {
            var field = form.querySelector('[name="' + name + '"]');

            if (field) {
                field.value = params.get(name) || '';
            }
        });

        load(parseInt(params.get('page') || '1', 10) || 1, false);
    });
})();
