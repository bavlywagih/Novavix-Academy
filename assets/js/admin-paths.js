(function ($) {
    'use strict';

    var root = document.getElementById('admin-paths');

    if (!root) {
        return;
    }

    var endpoint     = root.getAttribute('data-endpoint') || '';
    var detailBase   = root.getAttribute('data-detail-base') || '';
    var contentBase  = root.getAttribute('data-content-base') || detailBase;
    var baseUrl      = root.getAttribute('data-base-url') || '';
    var canManage    = root.getAttribute('data-can-manage') === '1';
    var pageLabelTpl = root.getAttribute('data-label-page') || '';
    var countsTpl    = root.getAttribute('data-label-counts') || '';

    var labelSaving       = root.getAttribute('data-label-saving') || '';
    var labelError        = root.getAttribute('data-label-error') || '';
    var labelUncertain    = root.getAttribute('data-label-uncertain') || '';
    var labelEditTitle    = root.getAttribute('data-label-edit-title') || '';
    var labelCreateTitle  = root.getAttribute('data-label-create-title') || '';
    var labelEditSubmit   = root.getAttribute('data-label-edit-submit') || '';
    var labelCreateSubmit = root.getAttribute('data-label-create-submit') || '';
    var labelImageNone    = root.getAttribute('data-label-image-none') || '';

    var csrfInput = document.getElementById('admin-paths-csrf');
    var csrf      = csrfInput ? csrfInput.value : '';

    var filtersForm  = document.getElementById('admin-paths-filters');
    var searchInput  = document.getElementById('admin-paths-q');
    var statusSelect = document.getElementById('admin-paths-status');
    var levelSelect  = document.getElementById('admin-paths-level');
    var clearLink    = document.getElementById('admin-paths-clear');

    var rowsBody       = document.getElementById('admin-paths-rows');
    var tableWrap      = document.getElementById('admin-paths-table-wrap');
    var emptyState     = document.getElementById('admin-paths-empty');
    var errorState     = document.getElementById('admin-paths-error');
    var errorMessage   = document.getElementById('admin-paths-error-message');
    var retryButton    = document.getElementById('admin-paths-retry');
    var loadingLabel   = document.getElementById('admin-paths-loading');
    var summaryLabel   = document.getElementById('admin-paths-summary');
    var paginationWrap = document.getElementById('admin-paths-pagination');
    var prevButton     = document.getElementById('admin-paths-prev');
    var nextButton     = document.getElementById('admin-paths-next');
    var pageInfo       = document.getElementById('admin-paths-page-info');
    var flash          = document.getElementById('admin-paths-flash');
    var rowTemplate    = document.getElementById('admin-paths-row-template');

    var dialog       = document.getElementById('admin-path-dialog');
    var form         = document.getElementById('admin-path-form');
    var fieldset     = document.getElementById('admin-path-fields');
    var dialogTitle  = dialog ? dialog.querySelector('[data-path-dialog-title]') : null;
    var submitButton = form ? form.querySelector('[data-role="path-submit"]') : null;
    var feedback     = form ? form.querySelector('[data-path-feedback]') : null;
    var loadingBox   = document.getElementById('admin-path-loading');
    var imageInput   = form ? form.querySelector('[data-path-field="image"]') : null;
    var imagePath    = form ? form.querySelector('[data-path-field="image_path"]') : null;
    var removeImage  = form ? form.querySelector('[data-path-field="remove_image"]') : null;
    var previewWrap  = form ? form.querySelector('[data-path-preview-wrap]') : null;
    var previewImg   = form ? form.querySelector('[data-path-preview]') : null;
    var previewObjectUrl = '';
    var currentImageUrl  = '';

    var state = {
        page: parseInt(root.getAttribute('data-page') || '1', 10) || 1,
        pages: parseInt(root.getAttribute('data-pages') || '0', 10) || 0,
        listBusy: false,
        formBusy: false,
        detailBusy: false,
        editingId: 0,
        detailXhr: null
    };

    function apiMessage(xhr, fallback) {
        try {
            var payload = JSON.parse(xhr.responseText);

            if (payload && payload.error && typeof payload.error.message === 'string' && payload.error.message !== '') {
                return payload.error.message;
            }
        } catch (exception) {
            // Not JSON; use the localized fallback.
        }

        return fallback;
    }

    function isUncertainHttp(status) {
        return status === 0
            || status === 408
            || status === 500
            || status === 502
            || status === 503
            || status === 504;
    }

    function showFlash(message, tone) {
        if (!flash) {
            return;
        }

        flash.textContent = message;
        flash.className = 'alert-nv ' + (tone === 'error' ? 'error' : 'ok') + ' admin-paths-flash';
        flash.hidden = message === '';
    }

    function hideFlash() {
        if (flash) {
            flash.hidden = true;
            flash.textContent = '';
        }
    }

    function showListError(message) {
        if (errorMessage) {
            errorMessage.textContent = message || labelError;
        }

        if (errorState) {
            errorState.hidden = false;
        }

        if (tableWrap) {
            tableWrap.hidden = true;
        }

        if (emptyState) {
            emptyState.hidden = true;
        }

        if (paginationWrap) {
            paginationWrap.hidden = true;
        }
    }

    function setListBusy(busy) {
        state.listBusy = busy;

        if (loadingLabel) {
            loadingLabel.hidden = !busy;
        }

        var results = document.getElementById('admin-paths-results');

        if (results) {
            results.setAttribute('aria-busy', busy ? 'true' : 'false');
        }
    }

    function syncUrl() {
        if (!baseUrl) {
            return;
        }

        try {
            var params = new URLSearchParams();
            var q = searchInput ? searchInput.value.trim() : '';
            var status = statusSelect ? statusSelect.value : '';
            var level = levelSelect ? levelSelect.value : '';

            if (q !== '') {
                params.set('q', q);
            }

            if (status !== '') {
                params.set('status', status);
            }

            if (level !== '') {
                params.set('level', level);
            }

            if (state.page > 1) {
                params.set('page', String(state.page));
            }

            var query = params.toString();

            window.history.replaceState(
                window.history.state,
                '',
                baseUrl + (query === '' ? '' : '?' + query)
            );
        } catch (exception) {
            // URL synchronisation is a convenience only.
        }
    }

    function updatePagination(pagination) {
        state.page = Math.max(1, parseInt(pagination.page, 10) || 1);
        state.pages = Math.max(0, parseInt(pagination.pages, 10) || 0);

        if (paginationWrap) {
            paginationWrap.hidden = state.pages <= 1;
        }

        if (prevButton) {
            prevButton.disabled = state.page <= 1;
        }

        if (nextButton) {
            nextButton.disabled = state.pages === 0 || state.page >= state.pages;
        }

        if (pageInfo) {
            var text = String(pageLabelTpl)
                .split(':page').join(String(state.page))
                .split(':pages').join(String(Math.max(1, state.pages)));

            pageInfo.textContent = text;
        }
    }

    function countsLabel(item) {
        return String(countsTpl)
            .split('{published}').join(String(item.published_courses_count || 0))
            .split('{total}').join(String(item.courses_count || 0));
    }

    function fillRow(row, item) {
        row.setAttribute('data-path-id', String(item.id));

        var thumb = row.querySelector('[data-field="thumb"]');
        var image = row.querySelector('[data-field="image"]');
        var title = row.querySelector('[data-field="title"]');
        var slug = row.querySelector('[data-field="slug"]');
        var level = row.querySelector('[data-field="level"]');
        var category = row.querySelector('[data-field="category"]');
        var courses = row.querySelector('[data-field="courses"]');
        var status = row.querySelector('[data-field="status"]');
        var edit = row.querySelector('[data-action="edit"]');
        var coursesLink = row.querySelector('[data-action="courses"]');
        var stagesLink = row.querySelector('[data-action="stages"]');
        var toggle = row.querySelector('[data-action="toggle-status"]');

        if (title) {
            title.textContent = String(item.title || '');
        }

        if (slug) {
            slug.textContent = String(item.slug || '');
        }

        if (level) {
            level.textContent = String(item.level_label || '');
        }

        if (category) {
            category.textContent = item.category_title ? String(item.category_title) : '—';
        }

        if (courses) {
            courses.textContent = countsLabel(item);
        }

        if (status) {
            status.className = 'badge-nv' + (item.status_tone ? ' ' + item.status_tone : '');
            status.textContent = String(item.status_label || '');
        }

        if (image) {
            var thumbUrl = isSafeHttpUrl(item.image_url || '');

            if (thumbUrl !== '') {
                image.src = thumbUrl;
                image.alt = '';
                image.hidden = false;

                if (thumb) {
                    thumb.classList.remove('is-empty');
                    thumb.removeAttribute('title');
                }
            } else {
                image.removeAttribute('src');
                image.alt = '';
                image.hidden = true;

                if (thumb) {
                    thumb.classList.add('is-empty');
                    thumb.setAttribute('title', labelImageNone);
                }
            }
        }

        if (edit) {
            edit.setAttribute('data-path-id', String(item.id));
        }

        if (coursesLink) {
            coursesLink.setAttribute('href', contentBase + '/' + String(item.id) + '/courses');
        }

        if (stagesLink) {
            stagesLink.setAttribute('href', contentBase + '/' + String(item.id) + '/stages');
        }

        if (toggle) {
            toggle.setAttribute('data-path-id', String(item.id));
            toggle.setAttribute('data-status', String(item.toggle_action || ''));
            toggle.textContent = String(item.toggle_label || '');
        }
    }

    function render(payload) {
        var items = payload && payload.items ? payload.items : [];

        if (summaryLabel) {
            summaryLabel.textContent = payload && payload.summary ? String(payload.summary) : '';
        }

        if (rowsBody) {
            while (rowsBody.firstChild) {
                rowsBody.removeChild(rowsBody.firstChild);
            }
        }

        if (items.length > 0 && rowTemplate && rowsBody) {
            var fragment = rowTemplate.content.cloneNode(true);
            var prototype = fragment.querySelector('tr');

            for (var index = 0; index < items.length; index++) {
                var row = prototype.cloneNode(true);
                fillRow(row, items[index]);
                rowsBody.appendChild(row);
            }
        }

        if (errorState) {
            errorState.hidden = true;
        }

        if (emptyState) {
            emptyState.hidden = items.length > 0;
        }

        if (tableWrap) {
            tableWrap.hidden = items.length === 0;
        }

        updatePagination(payload && payload.pagination ? payload.pagination : {});
        syncUrl();
    }

    function load() {
        if (state.listBusy || !endpoint) {
            return;
        }

        setListBusy(true);

        $.ajax({
            url: endpoint,
            method: 'GET',
            dataType: 'json',
            cache: false,
            timeout: 20000,
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            data: {
                q: searchInput ? searchInput.value.trim() : '',
                status: statusSelect ? statusSelect.value : '',
                level: levelSelect ? levelSelect.value : '',
                page: state.page
            }
        }).done(function (payload) {
            if (!payload || payload.ok !== true || !payload.data) {
                showListError(payload && payload.error ? payload.error.message : labelError);
                return;
            }

            render(payload.data);
        }).fail(function (xhr) {
            showListError(apiMessage(xhr, labelError));
        }).always(function () {
            setListBusy(false);
        });
    }

    if (filtersForm) {
        filtersForm.addEventListener('submit', function (event) {
            event.preventDefault();
            hideFlash();
            state.page = 1;
            load();
        });
    }

    if (clearLink) {
        clearLink.addEventListener('click', function (event) {
            event.preventDefault();
            hideFlash();

            if (searchInput) {
                searchInput.value = '';
            }

            if (statusSelect) {
                statusSelect.value = '';
            }

            if (levelSelect) {
                levelSelect.value = '';
            }

            state.page = 1;
            load();
        });
    }

    if (retryButton) {
        retryButton.addEventListener('click', function () {
            hideFlash();
            load();
        });
    }

    if (prevButton) {
        prevButton.addEventListener('click', function () {
            if (state.page > 1) {
                hideFlash();
                state.page -= 1;
                load();
            }
        });
    }

    if (nextButton) {
        nextButton.addEventListener('click', function () {
            if (state.pages > 0 && state.page < state.pages) {
                hideFlash();
                state.page += 1;
                load();
            }
        });
    }

    /* ---------------------------------------------------------------- dialog */

    function clearFieldErrors() {
        if (!form) {
            return;
        }

        var nodes = form.querySelectorAll('[data-error-for]');

        for (var index = 0; index < nodes.length; index++) {
            nodes[index].textContent = '';
            nodes[index].hidden = true;
        }

        if (feedback) {
            feedback.textContent = '';
            feedback.hidden = true;
        }
    }

    function applyFieldErrors(fields) {
        if (!form || !fields) {
            return;
        }

        Object.keys(fields).forEach(function (name) {
            var node = form.querySelector('[data-error-for="' + name + '"]');

            if (node) {
                node.textContent = String(fields[name]);
                node.hidden = false;
            }
        });
    }

    function setFeedback(message) {
        if (!feedback) {
            return;
        }

        feedback.textContent = message;
        feedback.hidden = message === '';
    }

    function setFormEnabled(enabled) {
        if (fieldset) {
            fieldset.disabled = !enabled;
        }

        if (submitButton) {
            submitButton.disabled = !enabled;
        }
    }

    function isSafeHttpUrl(value) {
        if (value === null || value === undefined) {
            return '';
        }

        var candidate = String(value).trim();

        if (candidate === '') {
            return '';
        }

        try {
            var parsed = new URL(candidate);

            if ((parsed.protocol === 'http:' || parsed.protocol === 'https:') && parsed.hostname !== '') {
                return parsed.href;
            }
        } catch (exception) {
            return '';
        }

        return '';
    }

    function clearPreview() {
        if (previewObjectUrl !== '') {
            try {
                URL.revokeObjectURL(previewObjectUrl);
            } catch (exception) {
                // Revoking is best-effort.
            }

            previewObjectUrl = '';
        }

        if (previewImg) {
            previewImg.removeAttribute('src');
            previewImg.alt = '';
        }

        if (previewWrap) {
            previewWrap.hidden = true;
        }
    }

    function renderPreview(src) {
        if (!previewImg || src === '') {
            return;
        }

        previewImg.src = src;
        previewImg.alt = '';

        if (previewWrap) {
            previewWrap.hidden = false;
        }
    }

    function showImagePreview(value) {
        clearPreview();
        renderPreview(isSafeHttpUrl(value));
    }

    function showLocalPreview(file) {
        clearPreview();

        if (!file || !/^image\//.test(String(file.type || ''))) {
            return;
        }

        try {
            previewObjectUrl = URL.createObjectURL(file);
            renderPreview(previewObjectUrl);
        } catch (exception) {
            previewObjectUrl = '';
        }
    }

    function setField(name, value) {
        if (!form) {
            return;
        }

        var node = form.querySelector('[data-path-field="' + name + '"]');

        if (!node) {
            return;
        }

        node.value = value === null || value === undefined ? '' : String(value);
    }

    function resetForm() {
        if (!form) {
            return;
        }

        form.reset();
        clearFieldErrors();
        clearPreview();
        currentImageUrl = '';
        state.editingId = 0;

        var fields = form.querySelectorAll('[data-path-field]');

        for (var index = 0; index < fields.length; index++) {
            var node = fields[index];

            if (node.type === 'checkbox' || node.type === 'radio' || node.type === 'file') {
                continue;
            }

            node.value = '';
        }

        setField('level', 'beginner');
        setField('status', 'draft');
        setField('sort_order', '0');
        setField('image_path', '');
        setField('remove_image', '0');
        setFormEnabled(true);
    }

    function openDialog() {
        if (!dialog) {
            return;
        }

        if (typeof dialog.showModal === 'function') {
            if (!dialog.open) {
                dialog.showModal();
            }
        } else {
            dialog.setAttribute('open', '');
        }

        var first = form ? form.querySelector('[data-path-field="title_ar"]') : null;

        if (first) {
            try {
                first.focus();
            } catch (exception) {
                // Focus is best-effort.
            }
        }
    }

    function closeDialog() {
        if (!dialog) {
            return;
        }

        if (typeof dialog.close === 'function') {
            dialog.close();
        } else {
            dialog.removeAttribute('open');
        }
    }

    function openCreate() {
        if (!canManage || state.formBusy || state.detailBusy) {
            return;
        }

        resetForm();

        if (form && baseUrl) {
            form.setAttribute('action', baseUrl);
        }

        if (dialogTitle) {
            dialogTitle.textContent = labelCreateTitle;
        }

        if (submitButton) {
            submitButton.textContent = labelCreateSubmit;
        }

        if (loadingBox) {
            loadingBox.hidden = true;
        }

        openDialog();
    }

    function openEdit(pathId) {
        if (!canManage || state.formBusy || state.detailBusy || !pathId) {
            return;
        }

        resetForm();
        state.editingId = pathId;

        if (form) {
            form.setAttribute('action', detailBase + '/' + pathId);
        }

        if (dialogTitle) {
            dialogTitle.textContent = labelEditTitle;
        }

        if (submitButton) {
            submitButton.textContent = labelEditSubmit;
        }

        setFormEnabled(false);

        if (loadingBox) {
            loadingBox.hidden = false;
        }

        openDialog();

        state.detailBusy = true;

        state.detailXhr = $.ajax({
            url: detailBase + '/' + pathId + '/data',
            method: 'GET',
            dataType: 'json',
            cache: false,
            timeout: 20000,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).done(function (payload) {
            if (!payload || payload.ok !== true || !payload.data || !payload.data.path) {
                closeDialog();
                showFlash(payload && payload.error ? payload.error.message : labelError, 'error');
                return;
            }

            var path = payload.data.path;

            setField('title_ar', path.title_ar);
            setField('slug', path.slug);
            setField('summary_ar', path.summary_ar);
            setField('description_ar', path.description_ar);
            setField('level', path.level);
            setField('estimated_duration', path.estimated_duration);
            setField('category_id', path.category_id ? String(path.category_id) : '');
            setField('status', path.status);
            setField('sort_order', String(path.sort_order || 0));

            setField('image_path', path.image_path || '');
            setField('remove_image', '0');
            currentImageUrl = path.image_url || '';
            showImagePreview(currentImageUrl);
        }).fail(function (xhr) {
            if (xhr && xhr.statusText === 'abort') {
                return;
            }

            closeDialog();
            showFlash(apiMessage(xhr, labelError), 'error');
        }).always(function () {
            state.detailBusy = false;
            state.detailXhr = null;

            if (loadingBox) {
                loadingBox.hidden = true;
            }

            if (dialog && dialog.open) {
                setFormEnabled(true);
            }
        });
    }

    if (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();

            if (!canManage || state.formBusy || state.detailBusy) {
                return;
            }

            clearFieldErrors();

            var formData = new FormData(form);

            state.formBusy = true;
            setFormEnabled(false);

            if (submitButton) {
                submitButton.textContent = labelSaving;
            }

            $.ajax({
                url: form.getAttribute('action') || baseUrl,
                method: 'POST',
                data: formData,
                processData: false,
                contentType: false,
                dataType: 'json',
                timeout: 30000,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).done(function (payload) {
                if (!payload || payload.ok !== true) {
                    var error = payload && payload.error ? payload.error : {};

                    applyFieldErrors(error.fields || {});
                    setFeedback(error.message || labelError);
                    return;
                }

                closeDialog();
                showFlash(payload.message || '', 'ok');

                state.page = state.editingId > 0 ? state.page : 1;
                load();
            }).fail(function (xhr) {
                if (xhr && xhr.statusText === 'abort') {
                    return;
                }

                var parsed = null;

                try {
                    parsed = JSON.parse(xhr.responseText);
                } catch (exception) {
                    parsed = null;
                }

                if (parsed && parsed.ok === false && parsed.error) {
                    applyFieldErrors(parsed.error.fields || {});
                    setFeedback(parsed.error.message || labelError);
                    return;
                }

                setFeedback(
                    isUncertainHttp(xhr.status)
                        ? labelUncertain
                        : apiMessage(xhr, labelError)
                );
            }).always(function () {
                state.formBusy = false;
                setFormEnabled(true);

                if (submitButton) {
                    submitButton.textContent = state.editingId > 0 ? labelEditSubmit : labelCreateSubmit;
                }
            });
        });
    }

    if (dialog) {
        dialog.addEventListener('cancel', function (event) {
            if (state.formBusy || state.detailBusy) {
                event.preventDefault();
            }
        });

        dialog.addEventListener('close', function () {
            if (state.detailXhr !== null) {
                try {
                    state.detailXhr.abort();
                } catch (exception) {
                    // The request already finished.
                }

                state.detailXhr = null;
            }

            state.detailBusy = false;

            if (loadingBox) {
                loadingBox.hidden = true;
            }

            clearPreview();
        });
    }

    if (imageInput) {
        imageInput.addEventListener('change', function () {
            if (imageInput.files && imageInput.files.length > 0) {
                setField('remove_image', '0');
                showLocalPreview(imageInput.files[0]);
            } else {
                showImagePreview(currentImageUrl);
            }
        });
    }

    if (previewImg) {
        previewImg.addEventListener('error', function () {
            clearPreview();
        });
    }

    document.addEventListener('click', function (event) {
        var target = event.target;

        if (!target || !target.closest) {
            return;
        }

        var openButton = target.closest('[data-action="open-create"]');

        if (openButton) {
            event.preventDefault();
            openCreate();
            return;
        }

        var closeButton = target.closest('[data-action="close-path"]');

        if (closeButton) {
            event.preventDefault();

            if (!state.formBusy) {
                closeDialog();
            }

            return;
        }

        var removeButton = target.closest('[data-action="remove-image"]');

        if (removeButton) {
            event.preventDefault();
            clearPreview();

            if (imageInput) {
                imageInput.value = '';
            }

            setField('image_path', '');
            setField('remove_image', '1');
            currentImageUrl = '';

            return;
        }

        var editButton = target.closest('[data-action="edit"]');

        if (editButton && canManage) {
            event.preventDefault();
            openEdit(parseInt(editButton.getAttribute('data-path-id'), 10) || 0);
            return;
        }

        var toggleButton = target.closest('[data-action="toggle-status"]');

        if (toggleButton && canManage) {
            event.preventDefault();
            toggleStatus(toggleButton);
        }
    });

    function toggleStatus(button) {
        if (state.formBusy || button.disabled) {
            return;
        }

        var pathId = parseInt(button.getAttribute('data-path-id'), 10) || 0;
        var status = button.getAttribute('data-status') || '';
        var row = button.closest('tr');

        if (pathId <= 0 || status === '') {
            return;
        }

        button.disabled = true;

        if (row) {
            row.setAttribute('aria-busy', 'true');
        }

        hideFlash();

        $.ajax({
            url: detailBase + '/' + pathId + '/status',
            method: 'POST',
            dataType: 'json',
            timeout: 30000,
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            data: {
                _token: csrf,
                status: status
            }
        }).done(function (payload) {
            if (!payload || payload.ok !== true) {
                showFlash(payload && payload.error ? payload.error.message : labelError, 'error');
                return;
            }

            showFlash(payload.message || '', 'ok');
        }).fail(function (xhr) {
            var message = apiMessage(xhr, labelError);

            showFlash(isUncertainHttp(xhr.status) ? labelUncertain : message, 'error');
        }).always(function () {
            button.disabled = false;

            if (row) {
                row.removeAttribute('aria-busy');
            }

            // Re-read the list so the visible state always matches the server
            // after a success or an uncertain failure. No write is retried.
            load();
        });
    }

    /* ---------------------------------------------------------------- initial */

    if (!canManage) {
        document.querySelectorAll('[data-action="open-create"]').forEach(function (node) {
            node.hidden = true;
        });
    }

    if (form) {
        form.setAttribute('novalidate', 'novalidate');
    }
})(jQuery);
