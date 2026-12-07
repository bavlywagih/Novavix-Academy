(function ($) {
    'use strict';

    var root = document.getElementById('admin-path-courses');

    if (!root) {
        return;
    }

    var dataUrl     = root.getAttribute('data-data-url') || '';
    var addUrl      = root.getAttribute('data-add-url') || '';
    var orderUrl    = root.getAttribute('data-order-url') || '';
    var removeBase  = root.getAttribute('data-remove-base') || '';
    var canManage   = root.getAttribute('data-can-manage') === '1';
    var labelError  = root.getAttribute('data-label-error') || '';
    var labelUncertain = root.getAttribute('data-label-uncertain') || '';
    var labelRemoveConfirm = root.getAttribute('data-label-remove-confirm') || '';
    var labelSelected = root.getAttribute('data-label-selected') || '';

    var csrfInput = document.getElementById('admin-path-courses-csrf');
    var csrf = csrfInput ? csrfInput.value : '';

    var flash = document.getElementById('admin-path-courses-flash');
    var list = document.getElementById('admin-path-linked');
    var emptyState = document.getElementById('admin-path-courses-empty');
    var errorState = document.getElementById('admin-path-courses-error');
    var errorMessage = document.getElementById('admin-path-courses-error-message');
    var retryButton = document.getElementById('admin-path-courses-retry');
    var loadingLabel = document.getElementById('admin-path-courses-loading');
    var linkedCount = document.getElementById('admin-path-linked-count');
    var publishedCount = document.getElementById('admin-path-published-count');
    var linkedTemplate = document.getElementById('admin-path-linked-template');

    var addOpenButton = document.getElementById('admin-path-add-open');
    var picker = document.getElementById('admin-path-picker');
    var pickerSearch = document.getElementById('admin-path-picker-search');
    var pickerInput = document.getElementById('admin-path-picker-q');
    var pickerList = document.getElementById('admin-path-picker-list');
    var pickerEmpty = document.getElementById('admin-path-picker-empty');
    var pickerLoading = document.querySelector('[data-picker-loading]');
    var pickerFeedback = document.querySelector('[data-picker-feedback]');
    var pickerCount = document.getElementById('admin-path-picker-count');
    var pickerSubmit = document.getElementById('admin-path-picker-submit');
    var pickerTemplate = document.getElementById('admin-path-picker-template');

    var selected = new Map();
    var state = {
        listBusy: false,
        mutationBusy: false,
        pickerBusy: false,
        dragId: 0,
        orderSignature: ''
    };
    var searchTimer = null;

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

    function showPickerFeedback(message) {
        if (!pickerFeedback) {
            return;
        }

        pickerFeedback.textContent = message || '';
        pickerFeedback.hidden = !message;
    }

    function setListBusy(busy) {
        state.listBusy = busy;

        if (loadingLabel) {
            loadingLabel.hidden = !busy;
        }

        var results = document.getElementById('admin-path-courses-results');

        if (results) {
            results.setAttribute('aria-busy', busy ? 'true' : 'false');
        }
    }

    function setMutationBusy(busy) {
        state.mutationBusy = busy;

        if (list) {
            list.classList.toggle('is-busy', busy);
            var buttons = list.querySelectorAll('button');
            for (var index = 0; index < buttons.length; index++) {
                buttons[index].disabled = busy;
            }
            updateRoadmapUi();
        }
    }

    function signature() {
        if (!list) {
            return '';
        }

        return Array.prototype.map.call(
            list.querySelectorAll('[data-course-id]'),
            function (node) { return node.getAttribute('data-course-id'); }
        ).join(',');
    }

    function updateRoadmapUi() {
        if (!list) {
            return;
        }

        var items = list.querySelectorAll('.admin-roadmap-item');
        var total = items.length;

        for (var index = 0; index < total; index++) {
            var item = items[index];
            var step = item.querySelector('[data-field="step"]');
            var up = item.querySelector('[data-action="up"]');
            var down = item.querySelector('[data-action="down"]');

            if (step) {
                step.textContent = String(index + 1).padStart(2, '0');
            }

            if (up) {
                up.disabled = state.mutationBusy || index === 0;
            }

            if (down) {
                down.disabled = state.mutationBusy || index === total - 1;
            }

            if (canManage) {
                item.setAttribute('draggable', state.mutationBusy ? 'false' : 'true');
            }
        }

        state.orderSignature = signature();
    }

    function safeUrl(value) {
        if (!value) {
            return '';
        }

        try {
            var parsed = new URL(String(value));

            if ((parsed.protocol === 'http:' || parsed.protocol === 'https:') && parsed.hostname !== '') {
                return parsed.href;
            }
        } catch (exception) {
            return '';
        }

        return '';
    }

    function fillLinked(item, course) {
        item.setAttribute('data-course-id', String(course.id));

        var image = item.querySelector('[data-field="image"]');
        var thumb = item.querySelector('.admin-roadmap-thumb');
        var title = item.querySelector('[data-field="title"]');
        var level = item.querySelector('[data-field="level"]');
        var status = item.querySelector('[data-field="status"]');

        if (title) {
            title.textContent = String(course.title || '');
        }

        if (level) {
            level.textContent = String(course.level_label || '');
        }

        if (status) {
            status.textContent = String(course.status_label || '');
            status.hidden = !!course.is_published;
        }

        item.classList.toggle('is-unpublished', !course.is_published);

        if (image) {
            var url = safeUrl(course.cover_url || '');

            if (url !== '') {
                image.src = url;
                image.hidden = false;

                if (thumb) {
                    thumb.classList.remove('is-empty');
                }
            } else {
                image.removeAttribute('src');
                image.hidden = true;

                if (thumb) {
                    thumb.classList.add('is-empty');
                }
            }
        }
    }

    function renderLinked(linked) {
        if (!list) {
            return;
        }

        while (list.firstChild) {
            list.removeChild(list.firstChild);
        }

        if (linked.length > 0 && linkedTemplate) {
            for (var index = 0; index < linked.length; index++) {
                var fragment = linkedTemplate.content.cloneNode(true);
                var item = fragment.querySelector('.admin-roadmap-item');

                fillLinked(item, linked[index]);
                list.appendChild(fragment);
            }
        }

        if (emptyState) {
            emptyState.hidden = linked.length > 0;
        }

        if (list) {
            list.hidden = linked.length === 0;
        }

        if (linkedCount) {
            linkedCount.textContent = String(linked.length);
        }

        if (publishedCount) {
            publishedCount.textContent = String(linked.filter(function (course) {
                return !!course.is_published;
            }).length);
        }

        updateRoadmapUi();
    }

    function showListError(message) {
        if (errorMessage) {
            errorMessage.textContent = message || labelError;
        }

        if (errorState) {
            errorState.hidden = false;
        }

        if (emptyState) {
            emptyState.hidden = true;
        }

        if (list) {
            list.hidden = true;
        }
    }

    function refresh(done) {
        if (!dataUrl) {
            return;
        }

        setListBusy(true);

        $.ajax({
            url: dataUrl,
            method: 'GET',
            dataType: 'json',
            cache: false,
            timeout: 20000,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).done(function (payload) {
            if (!payload || payload.ok !== true || !payload.data) {
                showListError(payload && payload.error ? payload.error.message : labelError);
                return;
            }

            if (errorState) {
                errorState.hidden = true;
            }

            renderLinked(payload.data.linked || []);
        }).fail(function (xhr) {
            showListError(apiMessage(xhr, labelError));
        }).always(function () {
            setListBusy(false);

            if (typeof done === 'function') {
                done();
            }
        });
    }

    function post(url, data, done, fail) {
        return $.ajax({
            url: url,
            method: 'POST',
            dataType: 'json',
            timeout: 30000,
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            data: data
        }).done(function (payload) {
            if (!payload || payload.ok !== true) {
                if (typeof fail === 'function') {
                    fail(payload && payload.error ? payload.error.message : labelError, payload);
                }
                return;
            }

            if (typeof done === 'function') {
                done(payload);
            }
        }).fail(function (xhr) {
            if (typeof fail === 'function') {
                fail(apiMessage(xhr, labelError), null, xhr);
            }
        });
    }

    /* ---------------------------------------------------------------- reorder */

    function saveOrder() {
        if (!list || state.mutationBusy) {
            return;
        }

        var ids = Array.prototype.map.call(
            list.querySelectorAll('[data-course-id]'),
            function (node) { return parseInt(node.getAttribute('data-course-id'), 10) || 0; }
        ).filter(function (id) { return id > 0; });

        if (ids.length === 0 || !orderUrl) {
            return;
        }

        setMutationBusy(true);
        hideFlash();

        post(orderUrl, { _token: csrf, course_ids: ids }, function (payload) {
            showFlash(payload.message || '', 'ok');
            setMutationBusy(false);
        }, function (message, payload, xhr) {
            setMutationBusy(false);
            showFlash(
                xhr && isUncertainHttp(xhr.status) ? labelUncertain : message,
                'error'
            );
            // Re-read so the order on screen always matches the server.
            refresh();
        });
    }

    function moveItem(item, direction) {
        if (!list || !item || state.mutationBusy) {
            return;
        }

        var sibling = direction < 0 ? item.previousElementSibling : item.nextElementSibling;

        if (!sibling || !sibling.classList.contains('admin-roadmap-item')) {
            return;
        }

        if (direction < 0) {
            list.insertBefore(item, sibling);
        } else {
            list.insertBefore(sibling, item);
        }

        updateRoadmapUi();
        saveOrder();
    }

    if (list) {
        list.addEventListener('click', function (event) {
            var button = event.target.closest ? event.target.closest('[data-action]') : null;

            if (!button || !canManage) {
                return;
            }

            var item = button.closest('.admin-roadmap-item');

            if (!item) {
                return;
            }

            var action = button.getAttribute('data-action');

            if (action === 'up' || action === 'down') {
                event.preventDefault();
                moveItem(item, action === 'up' ? -1 : 1);
            } else if (action === 'remove') {
                event.preventDefault();
                removeCourse(item);
            }
        });

        list.addEventListener('dragstart', function (event) {
            var item = event.target.closest ? event.target.closest('.admin-roadmap-item') : null;

            if (!item || !canManage || state.mutationBusy) {
                event.preventDefault();
                return;
            }

            state.dragId = parseInt(item.getAttribute('data-course-id'), 10) || 0;
            item.classList.add('is-dragging');

            if (event.dataTransfer) {
                event.dataTransfer.effectAllowed = 'move';
                try {
                    event.dataTransfer.setData('text/plain', String(state.dragId));
                } catch (exception) {
                    // Some browsers restrict custom payloads; the id is kept in memory.
                }
            }
        });

        list.addEventListener('dragend', function () {
            var dragging = list.querySelector('.is-dragging');

            if (dragging) {
                dragging.classList.remove('is-dragging');
            }

            state.dragId = 0;
        });

        list.addEventListener('dragover', function (event) {
            if (!canManage || state.mutationBusy || state.dragId <= 0) {
                return;
            }

            var item = event.target.closest ? event.target.closest('.admin-roadmap-item') : null;

            if (!item || parseInt(item.getAttribute('data-course-id'), 10) === state.dragId) {
                return;
            }

            event.preventDefault();
            event.dataTransfer.dropEffect = 'move';

            var dragging = list.querySelector('.is-dragging');

            if (!dragging) {
                return;
            }

            var rect = item.getBoundingClientRect();
            var after = event.clientY > rect.top + rect.height / 2;

            list.insertBefore(dragging, after ? item.nextElementSibling : item);
        });

        list.addEventListener('drop', function (event) {
            if (!canManage || state.mutationBusy || state.dragId <= 0) {
                return;
            }

            event.preventDefault();

            var previous = state.orderSignature;
            var dragging = list.querySelector('.is-dragging');

            if (dragging) {
                dragging.classList.remove('is-dragging');
            }

            state.dragId = 0;
            updateRoadmapUi();

            if (signature() !== previous) {
                saveOrder();
            }
        });
    }

    function removeCourse(item) {
        var courseId = parseInt(item.getAttribute('data-course-id'), 10) || 0;

        if (courseId <= 0 || state.mutationBusy || !removeBase) {
            return;
        }

        if (labelRemoveConfirm && !window.confirm(labelRemoveConfirm)) {
            return;
        }

        setMutationBusy(true);
        hideFlash();

        post(
            removeBase + '/' + courseId + '/remove',
            { _token: csrf },
            function (payload) {
                setMutationBusy(false);
                showFlash(payload.message || '', 'ok');
                refresh();
            },
            function (message, payload, xhr) {
                setMutationBusy(false);
                showFlash(
                    xhr && isUncertainHttp(xhr.status) ? labelUncertain : message,
                    'error'
                );
                refresh();
            }
        );
    }

    /* ---------------------------------------------------------------- picker */

    function updatePickerCount() {
        if (!pickerCount) {
            return;
        }

        pickerCount.textContent = String(labelSelected).split('{count}').join(String(selected.size));
    }

    function renderPicker(courses) {
        if (!pickerList) {
            return;
        }

        while (pickerList.firstChild) {
            pickerList.removeChild(pickerList.firstChild);
        }

        if (courses.length > 0 && pickerTemplate) {
            for (var index = 0; index < courses.length; index++) {
                var course = courses[index];
                var fragment = pickerTemplate.content.cloneNode(true);
                var row = fragment.querySelector('.admin-picker-row');
                var checkbox = row.querySelector('input[type="checkbox"]');
                var image = row.querySelector('img');
                var thumb = row.querySelector('.admin-picker-thumb');
                var title = row.querySelector('strong');
                var level = row.querySelector('small');

                checkbox.value = String(course.id);
                checkbox.checked = selected.has(course.id);
                checkbox.setAttribute('aria-label', String(course.title || ''));

                if (title) {
                    title.textContent = String(course.title || '');
                }

                if (level) {
                    level.textContent = String(course.level_label || '');
                }

                if (image) {
                    var url = safeUrl(course.cover_url || '');

                    if (url !== '') {
                        image.src = url;
                        image.hidden = false;

                        if (thumb) {
                            thumb.classList.remove('is-empty');
                        }
                    } else {
                        image.hidden = true;

                        if (thumb) {
                            thumb.classList.add('is-empty');
                        }
                    }
                }

                pickerList.appendChild(fragment);
            }
        }

        if (pickerEmpty) {
            pickerEmpty.hidden = courses.length > 0;
        }

        updatePickerCount();
    }

    function fetchPicker() {
        if (!picker || state.pickerBusy || !dataUrl) {
            return;
        }

        state.pickerBusy = true;
        showPickerFeedback('');

        if (pickerLoading) {
            pickerLoading.hidden = false;
        }

        $.ajax({
            url: dataUrl,
            method: 'GET',
            dataType: 'json',
            cache: false,
            timeout: 20000,
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            data: { q: pickerInput ? pickerInput.value.trim() : '' }
        }).done(function (payload) {
            if (!payload || payload.ok !== true || !payload.data) {
                showPickerFeedback(payload && payload.error ? payload.error.message : labelError);
                return;
            }

            renderPicker(payload.data.available || []);
        }).fail(function (xhr) {
            showPickerFeedback(apiMessage(xhr, labelError));
        }).always(function () {
            state.pickerBusy = false;

            if (pickerLoading) {
                pickerLoading.hidden = true;
            }
        });
    }

    function openPicker() {
        if (!picker || !canManage) {
            return;
        }

        selected.clear();
        updatePickerCount();
        showPickerFeedback('');

        if (pickerInput) {
            pickerInput.value = '';
        }

        if (typeof picker.showModal === 'function') {
            if (!picker.open) {
                picker.showModal();
            }
        } else {
            picker.setAttribute('open', '');
        }

        if (pickerInput) {
            try {
                pickerInput.focus();
            } catch (exception) {
                // Focus is best-effort.
            }
        }

        fetchPicker();
    }

    function closePicker() {
        if (!picker) {
            return;
        }

        if (typeof picker.close === 'function') {
            picker.close();
        } else {
            picker.removeAttribute('open');
        }
    }

    if (pickerList) {
        pickerList.addEventListener('change', function (event) {
            var checkbox = event.target;

            if (!checkbox || checkbox.type !== 'checkbox') {
                return;
            }

            var id = parseInt(checkbox.value, 10) || 0;

            if (id <= 0) {
                return;
            }

            if (checkbox.checked) {
                var row = checkbox.closest('.admin-picker-row');
                var title = row ? row.querySelector('strong') : null;
                selected.set(id, title ? title.textContent : '');
            } else {
                selected.delete(id);
            }

            updatePickerCount();
        });
    }

    if (pickerSearch) {
        pickerSearch.addEventListener('submit', function (event) {
            event.preventDefault();
            window.clearTimeout(searchTimer);
            fetchPicker();
        });
    }

    if (pickerInput) {
        pickerInput.addEventListener('input', function () {
            window.clearTimeout(searchTimer);
            searchTimer = window.setTimeout(fetchPicker, 400);
        });
    }

    if (pickerSubmit) {
        pickerSubmit.addEventListener('click', function () {
            if (!canManage || state.pickerBusy || selected.size === 0) {
                if (selected.size === 0) {
                    showPickerFeedback(labelError);
                }
                return;
            }

            var ids = Array.from(selected.keys());

            state.pickerBusy = true;
            pickerSubmit.disabled = true;
            showPickerFeedback('');

            post(addUrl, { _token: csrf, course_ids: ids }, function (payload) {
                selected.clear();
                closePicker();
                showFlash(payload.message || '', 'ok');
                refresh();
            }, function (message, payload, xhr) {
                if (xhr && isUncertainHttp(xhr.status)) {
                    closePicker();
                    showFlash(labelUncertain, 'error');
                    refresh();
                    return;
                }

                showPickerFeedback(message);
            }).always(function () {
                state.pickerBusy = false;
                pickerSubmit.disabled = false;
            });
        });
    }

    if (picker) {
        picker.addEventListener('cancel', function (event) {
            if (state.pickerBusy) {
                event.preventDefault();
            }
        });
    }

    document.addEventListener('click', function (event) {
        var target = event.target;

        if (!target || !target.closest) {
            return;
        }

        if (target.closest('#admin-path-add-open') || target.closest('[data-action="add-open"]')) {
            event.preventDefault();
            openPicker();
            return;
        }

        if (target.closest('[data-action="picker-close"]')) {
            event.preventDefault();

            if (!state.pickerBusy) {
                closePicker();
            }
        }
    });

    if (retryButton) {
        retryButton.addEventListener('click', function () {
            hideFlash();
            refresh();
        });
    }

    /* ---------------------------------------------------------------- initial */

    if (canManage) {
        updateRoadmapUi();
    }
})(jQuery);
