(function ($) {
    'use strict';

    var $root = $('#admin-users');
    if (!$root.length) {
        return;
    }

    var endpoint = String($root.attr('data-endpoint') || '');
    if (endpoint === '') {
        return;
    }

    var $form = $('#admin-users-filters');
    var $q = $('#admin-users-q');
    var $role = $('#admin-users-role');
    var $status = $('#admin-users-status');
    var $results = $('#admin-users-results');
    var $summary = $('#admin-users-summary');
    var $loading = $('#admin-users-loading');
    var $error = $('#admin-users-error');
    var $errorMessage = $('#admin-users-error-message');
    var $retry = $('#admin-users-retry');
    var $empty = $('#admin-users-empty');
    var $tableWrap = $('#admin-users-table-wrap');
    var $pagination = $('#admin-users-pagination');
    var $rows = $('#admin-users-rows');
    var template = document.getElementById('admin-users-row-template');

    if (!template || !$rows.length) {
        return;
    }

    var labelPrev = String($root.attr('data-label-prev') || '');
    var labelNext = String($root.attr('data-label-next') || '');
    var labelPage = String($root.attr('data-label-page') || '');
    var labelError = String($root.attr('data-error-default') || '');

    var currentXhr = null;
    var requestSeq = 0;
    var searchTimer = null;
    var lastAttempt = null;
    var state = {
        q: '',
        role: '',
        status: '',
        page: 1
    };

    function str(value) {
        return value === null || value === undefined ? '' : String(value);
    }

    function positiveInt(value, fallback) {
        var parsed = parseInt(value, 10);

        return isFinite(parsed) && parsed > 0 ? parsed : fallback;
    }

    function normalizeQuery(query) {
        query = query || {};

        return {
            q: str(query.q),
            role: str(query.role),
            status: str(query.status),
            page: positiveInt(query.page, 1)
        };
    }

    function queryFromForm(page) {
        return normalizeQuery({
            q: $.trim(str($q.val())),
            role: str($role.val()),
            status: str($status.val()),
            page: page
        });
    }

    function queryFromUrl() {
        var params = new URLSearchParams(window.location.search);

        return normalizeQuery({
            q: params.get('q') || '',
            role: params.get('role') || '',
            status: params.get('status') || '',
            page: params.get('page') || '1'
        });
    }

    function applyQuery(query) {
        $q.val(query.q);
        $role.val(query.role);
        $status.val(query.status);
    }

    function urlFor(query) {
        var url = new URL(window.location.href);

        function set(key, value) {
            if (value === '') {
                url.searchParams.delete(key);
            } else {
                url.searchParams.set(key, value);
            }
        }

        set('q', query.q);
        set('role', query.role);
        set('status', query.status);

        if (query.page > 1) {
            url.searchParams.set('page', String(query.page));
        } else {
            url.searchParams.delete('page');
        }

        return url.pathname + url.search + url.hash;
    }

    function syncUrl(query, push) {
        if (!window.history || !history.pushState) {
            return;
        }

        var url = urlFor(query);
        var data = { nvAdminUsers: true };

        if (push) {
            history.pushState(data, '', url);
        } else {
            history.replaceState(data, '', url);
        }
    }

    function setLoading(loading) {
        $loading.prop('hidden', !loading);
        $results.attr('aria-busy', loading ? 'true' : 'false');
    }

    function hasRows() {
        return $rows.children().length > 0;
    }

    function showError(message) {
        $errorMessage.text(message);
        $error.prop('hidden', false);

        if (!hasRows()) {
            $empty.prop('hidden', true);
        }
    }

    function hideError() {
        $error.prop('hidden', true);
        $errorMessage.text('');
    }

    function setField(scope, name, value) {
        var field = scope.querySelector('[data-field="' + name + '"]');

        if (field) {
            field.textContent = str(value);
        }
    }

    function renderRows(items) {
        var fragment = document.createDocumentFragment();

        items.forEach(function (item) {
            var row = document.importNode(template.content, true);

            setField(row, 'initial', item.initial);
            setField(row, 'name', item.name);
            setField(row, 'email', item.email);
            setField(row, 'role', item.role);
            setField(row, 'last_login', item.last_login);
            setField(row, 'joined', item.joined);

            var badge = row.querySelector('[data-field="status"]');
            if (badge) {
                var status = item.status || {};
                badge.textContent = str(status.label);
                badge.className = 'badge-nv' + (status.tone ? ' ' + str(status.tone) : '');
            }

            fragment.appendChild(row);
        });

        $rows.empty();
        $rows[0].appendChild(fragment);
    }

    function pageElement(label, query, className) {
        var element;

        if (query === null) {
            element = document.createElement('span');
            element.className = className + ' is-disabled';
            element.setAttribute('aria-disabled', 'true');
        } else {
            element = document.createElement('a');
            element.className = className;
            element.href = urlFor(query);
        }

        element.textContent = label;

        return element;
    }

    function pageNumber(page, query, current) {
        var element;

        if (current) {
            element = document.createElement('span');
            element.className = 'admin-page-num is-current';
            element.setAttribute('aria-current', 'page');
        } else {
            element = document.createElement('a');
            element.className = 'admin-page-num';
            element.href = urlFor(normalizeQuery({
                q: query.q,
                role: query.role,
                status: query.status,
                page: page
            }));
        }

        element.textContent = String(page);

        if (labelPage !== '') {
            element.setAttribute('aria-label', labelPage.replace(':page', String(page)));
        }

        return element;
    }

    function gapElement() {
        var gap = document.createElement('span');
        gap.className = 'admin-page-gap';
        gap.setAttribute('aria-hidden', 'true');
        gap.textContent = '\u2026';

        return gap;
    }

    function renderPagination(pagination, query) {
        var page = positiveInt(pagination.page, 1);
        var pages = positiveInt(pagination.pages, 0);

        $pagination.empty();

        if (pages <= 1) {
            $pagination.prop('hidden', true);

            return;
        }

        $pagination.prop('hidden', false);
        $pagination.append(pageElement(
            labelPrev,
            page > 1 ? normalizeQuery({ q: query.q, role: query.role, status: query.status, page: page - 1 }) : null,
            'admin-page-btn'
        ));

        var start = Math.max(1, page - 2);
        var end = Math.min(pages, page + 2);

        if (start > 1) {
            $pagination.append(pageNumber(1, query, page === 1));
            if (start > 2) {
                $pagination.append(gapElement());
            }
        }

        for (var p = start; p <= end; p++) {
            $pagination.append(pageNumber(p, query, p === page));
        }

        if (end < pages) {
            if (end < pages - 1) {
                $pagination.append(gapElement());
            }
            $pagination.append(pageNumber(pages, query, page === pages));
        }

        $pagination.append(pageElement(
            labelNext,
            page < pages ? normalizeQuery({ q: query.q, role: query.role, status: query.status, page: page + 1 }) : null,
            'admin-page-btn'
        ));
    }

    function render(data) {
        var items = Array.isArray(data.items) ? data.items : [];
        var pagination = data.pagination || {};
        var query = normalizeQuery(data.query || state);

        renderRows(items);

        $summary.text(str(data.summary));
        $empty.prop('hidden', items.length > 0);
        $tableWrap.prop('hidden', items.length === 0);
        renderPagination(pagination, query);

        state = query;
    }

    function responseMessage(xhr) {
        var payload = xhr.responseJSON;

        if (payload && payload.error && typeof payload.error.message === 'string' && payload.error.message !== '') {
            return payload.error.message;
        }

        return labelError;
    }

    function load(query, push) {
        query = normalizeQuery(query);
        lastAttempt = query;

        var seq = ++requestSeq;

        if (currentXhr) {
            currentXhr.abort();
        }

        hideError();
        setLoading(true);

        var xhr = $.ajax({
            url: endpoint,
            method: 'GET',
            dataType: 'json',
            cache: false,
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json'
            },
            data: {
                q: query.q,
                role: query.role,
                status: query.status,
                page: query.page
            }
        });

        currentXhr = xhr;

        xhr.done(function (payload) {
            if (seq !== requestSeq) {
                return;
            }

            currentXhr = null;

            if (!payload || payload.ok !== true || !payload.data) {
                showError(responseMessage({ responseJSON: payload }));
                setLoading(false);

                return;
            }

            render(payload.data);
            syncUrl(state, push === true);
            setLoading(false);
        });

        xhr.fail(function (xhrObject, textStatus) {
            if (seq !== requestSeq || textStatus === 'abort') {
                return;
            }

            currentXhr = null;
            showError(responseMessage(xhrObject || {}));
            setLoading(false);
        });
    }

    $q.on('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () {
            load(queryFromForm(1), true);
        }, 350);
    });

    $role.add($status).on('change', function () {
        clearTimeout(searchTimer);
        load(queryFromForm(1), true);
    });

    $form.on('submit', function (event) {
        event.preventDefault();
        clearTimeout(searchTimer);
        load(queryFromForm(1), true);
    });

    $('#admin-users-clear').on('click', function (event) {
        event.preventDefault();
        clearTimeout(searchTimer);
        $q.val('');
        $role.val('');
        $status.val('');
        load(queryFromForm(1), true);
    });

    $pagination.on('click', 'a[href]', function (event) {
        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        event.preventDefault();

        var page = 1;
        try {
            page = positiveInt(new URL(this.href, window.location.href).searchParams.get('page'), 1);
        } catch (exception) {
            page = 1;
        }

        load(queryFromForm(page), true);
    });

    $retry.on('click', function () {
        load(lastAttempt || queryFromForm(1), false);
    });

    window.addEventListener('popstate', function () {
        clearTimeout(searchTimer);

        var query = queryFromUrl();
        applyQuery(query);
        load(query, false);
    });

    var initialPage = positiveInt($root.attr('data-page'), 1);
    var initialQuery = queryFromForm(initialPage);
    state = initialQuery;
    lastAttempt = initialQuery;

    if (window.history && history.replaceState) {
        var canonical = urlFor(initialQuery);

        if (canonical !== window.location.pathname + window.location.search + window.location.hash) {
            history.replaceState({ nvAdminUsers: true }, '', canonical);
        }
    }
}(jQuery));
