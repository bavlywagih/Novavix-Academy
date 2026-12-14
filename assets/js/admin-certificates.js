(function () {
    'use strict';

    var root = document.getElementById('admin-certificates');

    if (!root) {
        return;
    }

    var endpoint = String(root.getAttribute('data-endpoint') || '');
    var baseUrl = String(root.getAttribute('data-base-url') || '').replace(/\/$/, '');

    if (endpoint === '' || baseUrl === '') {
        return;
    }

    var canRevoke = root.getAttribute('data-can-revoke') === '1';
    var csrfInput = document.getElementById('admin-certificates-csrf');
    var csrf = csrfInput ? csrfInput.value : '';

    var form = document.getElementById('admin-certificates-filters');
    var search = document.getElementById('admin-certificates-q');
    var status = document.getElementById('admin-certificates-status');
    var clear = document.getElementById('admin-certificates-clear');
    var summary = document.getElementById('admin-certificates-summary');
    var loading = document.getElementById('admin-certificates-loading');
    var errorBox = document.getElementById('admin-certificates-error');
    var errorMessage = document.getElementById('admin-certificates-error-message');
    var retry = document.getElementById('admin-certificates-retry');
    var empty = document.getElementById('admin-certificates-empty');
    var tableWrap = document.getElementById('admin-certificates-table-wrap');
    var rows = document.getElementById('admin-certificates-rows');
    var pagination = document.getElementById('admin-certificates-pagination');
    var prev = document.getElementById('admin-certificates-prev');
    var next = document.getElementById('admin-certificates-next');
    var pageLabel = document.getElementById('admin-certificates-page-label');
    var flash = document.getElementById('admin-certificates-flash');

    var detailDialog = document.getElementById('admin-certificate-detail');
    var detailLoading = detailDialog ? detailDialog.querySelector('[data-detail-loading]') : null;
    var detailFeedback = detailDialog ? detailDialog.querySelector('[data-detail-feedback]') : null;
    var detailContent = detailDialog ? detailDialog.querySelector('[data-detail-content]') : null;
    var detailRevocation = detailDialog ? detailDialog.querySelector('[data-detail-revocation]') : null;

    var revokeDialog = document.getElementById('admin-certificate-revoke');
    var revokeForm = document.getElementById('admin-certificate-revoke-form');
    var revokeLead = revokeDialog ? revokeDialog.querySelector('[data-revoke-lead]') : null;
    var revokeFeedback = revokeDialog ? revokeDialog.querySelector('[data-revoke-feedback]') : null;
    var revokeReason = document.getElementById('admin-certificate-reason');
    var revokeError = revokeDialog ? revokeDialog.querySelector('[data-revoke-error]') : null;
    var revokeSubmit = revokeDialog ? revokeDialog.querySelector('[data-revoke-submit]') : null;

    var labelLoading = String(root.getAttribute('data-label-loading') || '');
    var labelSummary = String(root.getAttribute('data-label-summary') || '');
    var labelSummaryEmpty = String(root.getAttribute('data-label-summary-empty') || '');
    var labelError = String(root.getAttribute('data-label-error') || '');
    var labelRevokeLead = String(root.getAttribute('data-label-revoke-lead') || '');
    var labelRevoked = String(root.getAttribute('data-label-revoked') || '');
    var labelUncertain = String(root.getAttribute('data-label-uncertain') || '');
    var labelRequired = String(root.getAttribute('data-label-required') || '');
    var labelNotProvided = String(root.getAttribute('data-label-not-provided') || '');
    var labelSubmitting = String(root.getAttribute('data-label-creating') || '');

    var params = new URLSearchParams(window.location.search);
    var state = {
        q: params.get('q') || '',
        status: params.get('status') || '',
        page: parseInt(params.get('page') || '1', 10) || 1,
        pages: 1
    };

    var currentXhr = null;
    var requestSeq = 0;
    var detailXhr = null;
    var detailSeq = 0;
    var searchTimer = null;
    var lastAttemptUrl = '';
    var revokeBusy = false;
    var revokeId = 0;
    var revokeNumber = '';
    var submitLabel = revokeSubmit ? revokeSubmit.textContent : '';

    function setBusy(busy) {
        if (loading) {
            loading.hidden = !busy;
        }

        root.setAttribute('aria-busy', busy ? 'true' : 'false');
    }

    function showListError(message) {
        if (errorMessage) {
            errorMessage.textContent = message || labelError;
        }

        if (errorBox) {
            errorBox.hidden = false;
        }

        if (tableWrap) {
            tableWrap.hidden = true;
        }

        if (empty) {
            empty.hidden = true;
        }

        if (pagination) {
            pagination.hidden = true;
        }
    }

    function hideListError() {
        if (errorBox) {
            errorBox.hidden = true;
        }
    }

    function showFlash(message, tone) {
        if (!flash) {
            return;
        }

        flash.textContent = message;
        flash.className = 'alert-nv ' + (tone === 'error' ? 'error' : 'ok') + ' admin-certificates-flash';
        flash.hidden = message === '';
    }

    function summaryText(paginationData) {
        var total = parseInt(paginationData.total, 10) || 0;

        if (total <= 0) {
            return labelSummaryEmpty;
        }

        var page = parseInt(paginationData.page, 10) || 1;
        var perPage = parseInt(paginationData.per_page, 10) || 1;
        var from = (page - 1) * perPage + 1;
        var to = Math.min(total, page * perPage);

        return labelSummary
            .replace(':from', String(from))
            .replace(':to', String(to))
            .replace(':total', String(total));
    }

    function element(tag, className, text) {
        var node = document.createElement(tag);

        if (className) {
            node.className = className;
        }

        if (typeof text === 'string') {
            node.textContent = text;
        }

        return node;
    }

    function badge(valid) {
        var node = element('span', 'badge-nv ' + (valid ? 'ok' : 'warn'));
        node.textContent = valid
            ? String(root.getAttribute('data-label-valid') || '')
            : String(root.getAttribute('data-label-invalid') || '');
        return node;
    }

    function colLabel(key) {
        return String(root.getAttribute('data-col-' + key) || '');
    }

    function rowFor(item) {
        var tr = element('tr', 'admin-certificate-row');
        tr.setAttribute('data-certificate-id', String(item.id));

        var numberCell = element('td');
        numberCell.setAttribute('data-label', colLabel('number'));
        var number = element('strong', 'admin-certificate-number', String(item.number || ''));
        number.setAttribute('dir', 'ltr');
        number.setAttribute('lang', 'en');
        numberCell.appendChild(number);
        tr.appendChild(numberCell);

        var studentCell = element('td');
        studentCell.setAttribute('data-label', colLabel('student'));
        studentCell.appendChild(element('span', 'admin-certificate-student', String(item.student_name || '')));
        var email = element('small', 'admin-certificate-email', String(item.student_email || ''));
        email.setAttribute('dir', 'ltr');
        studentCell.appendChild(email);
        tr.appendChild(studentCell);

        var courseCell = element('td');
        courseCell.setAttribute('data-label', colLabel('course'));
        courseCell.appendChild(element('span', '', String(item.course_title || '')));
        tr.appendChild(courseCell);

        var issuedCell = element('td', '', String(item.issued_label || ''));
        issuedCell.setAttribute('data-label', colLabel('issued'));
        issuedCell.setAttribute('dir', 'ltr');
        tr.appendChild(issuedCell);

        var statusCell = element('td');
        statusCell.setAttribute('data-label', colLabel('status'));
        statusCell.appendChild(badge(String(item.status) === 'valid'));
        tr.appendChild(statusCell);

        var actionsCell = element('td');
        actionsCell.setAttribute('data-label', colLabel('actions'));
        var actions = element('div', 'admin-row-actions');

        var details = element('button', 'btn btn-ghost btn-sm', String(root.getAttribute('data-label-details') || ''));
        details.type = 'button';
        details.setAttribute('data-action', 'certificate-details');
        details.setAttribute('data-id', String(item.id));
        actions.appendChild(details);

        if (canRevoke && String(item.status) === 'valid') {
            var revoke = element('button', 'btn btn-ghost btn-sm admin-danger-btn', String(root.getAttribute('data-label-revoke') || ''));
            revoke.type = 'button';
            revoke.setAttribute('data-action', 'certificate-revoke-open');
            revoke.setAttribute('data-id', String(item.id));
            revoke.setAttribute('data-number', String(item.number || ''));
            actions.appendChild(revoke);
        }

        actionsCell.appendChild(actions);
        tr.appendChild(actionsCell);

        return tr;
    }

    function render(data) {
        var items = Array.isArray(data.items) ? data.items : [];
        var paginationData = data.pagination || {};
        var pages = parseInt(paginationData.pages, 10) || 0;

        state.page = parseInt(paginationData.page, 10) || 1;
        state.pages = pages;

        if (rows) {
            rows.textContent = '';

            items.forEach(function (item) {
                rows.appendChild(rowFor(item));
            });
        }

        var hasRows = items.length > 0;

        if (tableWrap) {
            tableWrap.hidden = !hasRows;
        }

        if (empty) {
            empty.hidden = hasRows;
        }

        if (summary) {
            summary.textContent = summaryText(paginationData);
        }

        if (pagination) {
            pagination.hidden = pages <= 1;
        }

        if (pageLabel) {
            pageLabel.textContent = String(root.getAttribute('data-label-page') || '')
                .replace(':page', String(state.page))
                .replace(':pages', String(Math.max(1, pages)));
        }

        if (prev) {
            prev.disabled = state.page <= 1;
        }

        if (next) {
            next.disabled = pages <= 1 || state.page >= pages;
        }
    }

    function currentUrl() {
        var url = new URL(endpoint, window.location.origin);

        if (state.q !== '') {
            url.searchParams.set('q', state.q);
        }

        if (state.status !== '') {
            url.searchParams.set('status', state.status);
        }

        if (state.page > 1) {
            url.searchParams.set('page', String(state.page));
        }

        return url.toString();
    }

    function load(page) {
        if (page) {
            state.page = page;
        }

        if (currentXhr) {
            currentXhr.abort();
        }

        var seq = ++requestSeq;
        var url = currentUrl();
        lastAttemptUrl = url;

        hideListError();
        setBusy(true);

        var xhr = new XMLHttpRequest();
        currentXhr = xhr;
        xhr.open('GET', url, true);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4 || seq !== requestSeq) {
                return;
            }

            setBusy(false);

            var payload = null;

            try {
                payload = JSON.parse(xhr.responseText);
            } catch (e) {
                payload = null;
            }

            if (xhr.status === 200 && payload && payload.ok === true && payload.data) {
                hideListError();
                render(payload.data);
                return;
            }

            showListError(
                (payload && payload.error && payload.error.message) || labelError
            );
        };

        xhr.onerror = function () {
            if (seq !== requestSeq) {
                return;
            }

            setBusy(false);
            showListError(labelError);
        };

        xhr.send();
    }

    function syncUrl(push) {
        var url = new URL(window.location.href);

        if (state.q !== '') {
            url.searchParams.set('q', state.q);
        } else {
            url.searchParams.delete('q');
        }

        if (state.status !== '') {
            url.searchParams.set('status', state.status);
        } else {
            url.searchParams.delete('status');
        }

        if (state.page > 1) {
            url.searchParams.set('page', String(state.page));
        } else {
            url.searchParams.delete('page');
        }

        if (push) {
            window.history.pushState({ page: state.page }, '', url.toString());
        } else {
            window.history.replaceState({ page: state.page }, '', url.toString());
        }
    }

    function setDetailField(name, value) {
        if (!detailDialog) {
            return;
        }

        var node = detailDialog.querySelector('[data-detail="' + name + '"]');

        if (node) {
            node.textContent = value === '' ? labelNotProvided : value;
        }
    }

    function openDetail(id) {
        if (!detailDialog) {
            return;
        }

        if (detailXhr) {
            detailXhr.abort();
        }

        var seq = ++detailSeq;

        if (detailFeedback) {
            detailFeedback.hidden = true;
            detailFeedback.textContent = '';
        }

        if (detailContent) {
            detailContent.hidden = true;
        }

        if (detailRevocation) {
            detailRevocation.hidden = true;
        }

        if (detailLoading) {
            detailLoading.hidden = false;
        }

        if (typeof detailDialog.showModal === 'function') {
            if (!detailDialog.open) {
                detailDialog.showModal();
            }
        } else {
            detailDialog.setAttribute('open', '');
        }

        var xhr = new XMLHttpRequest();
        detailXhr = xhr;
        xhr.open('GET', baseUrl + '/' + encodeURIComponent(id) + '/data', true);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4 || seq !== detailSeq) {
                return;
            }

            if (detailLoading) {
                detailLoading.hidden = true;
            }

            var payload = null;

            try {
                payload = JSON.parse(xhr.responseText);
            } catch (e) {
                payload = null;
            }

            if (xhr.status !== 200 || !payload || payload.ok !== true || !payload.data) {
                if (detailFeedback) {
                    detailFeedback.textContent = (payload && payload.error && payload.error.message) || labelError;
                    detailFeedback.className = 'alert-nv error';
                    detailFeedback.hidden = false;
                }

                return;
            }

            var certificate = payload.data.certificate || {};
            var valid = String(certificate.status) === 'valid';

            setDetailField('number', String(certificate.number || ''));
            setDetailField('student', String(certificate.student_name || ''));
            setDetailField('email', String(certificate.student_email || ''));
            setDetailField('course', String(certificate.course_title || ''));
            setDetailField('instructor', String(certificate.instructor || ''));
            setDetailField('issued', String(certificate.issued_label || ''));

            var statusNode = detailDialog.querySelector('[data-detail="status"]');

            if (statusNode) {
                statusNode.textContent = valid
                    ? String(root.getAttribute('data-label-valid') || '')
                    : String(root.getAttribute('data-label-invalid') || '');
                statusNode.className = 'badge-nv ' + (valid ? 'ok' : 'warn');
            }

            if (detailContent) {
                detailContent.hidden = false;
            }

            if (detailRevocation) {
                if (!valid) {
                    setDetailField('reason', String(certificate.revocation_reason || ''));
                    setDetailField(
                        'revoked-meta',
                        String(root.getAttribute('data-label-revoked-meta') || '')
                            .replace(':date', String(certificate.revoked_label || ''))
                            .replace(':name', String(certificate.revoked_by || ''))
                    );
                    detailRevocation.hidden = false;
                } else {
                    detailRevocation.hidden = true;
                }
            }
        };

        xhr.onerror = function () {
            if (seq !== detailSeq) {
                return;
            }

            if (detailLoading) {
                detailLoading.hidden = true;
            }

            if (detailFeedback) {
                detailFeedback.textContent = labelError;
                detailFeedback.className = 'alert-nv error';
                detailFeedback.hidden = false;
            }
        };

        xhr.send();
    }

    function openRevoke(id, number) {
        if (!revokeDialog || !revokeForm) {
            return;
        }

        revokeId = id;
        revokeNumber = number;

        revokeForm.action = baseUrl + '/' + encodeURIComponent(id) + '/revoke';

        if (revokeLead) {
            revokeLead.textContent = labelRevokeLead.replace(':number', number);
        }

        if (revokeReason) {
            revokeReason.value = '';
        }

        if (revokeError) {
            revokeError.textContent = '';
            revokeError.hidden = true;
        }

        if (revokeFeedback) {
            revokeFeedback.hidden = true;
            revokeFeedback.textContent = '';
        }

        if (typeof revokeDialog.showModal === 'function') {
            if (!revokeDialog.open) {
                revokeDialog.showModal();
            }
        } else {
            revokeDialog.setAttribute('open', '');
        }

        if (revokeReason) {
            revokeReason.focus();
        }
    }

    function closeDialog(dialog) {
        if (!dialog) {
            return;
        }

        if (typeof dialog.close === 'function') {
            if (dialog.open) {
                dialog.close();
            }
        } else {
            dialog.removeAttribute('open');
        }
    }

    function setRevokeBusy(busy) {
        revokeBusy = busy;

        if (revokeSubmit) {
            revokeSubmit.disabled = busy;
            revokeSubmit.textContent = busy ? labelSubmitting : submitLabel;
        }

        if (revokeReason) {
            revokeReason.disabled = busy;
        }
    }

    if (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            state.q = search ? search.value.trim() : '';
            state.status = status ? status.value : '';
            state.page = 1;
            syncUrl(true);
            load(1);
        });
    }

    if (search) {
        search.addEventListener('input', function () {
            window.clearTimeout(searchTimer);
            searchTimer = window.setTimeout(function () {
                state.q = search.value.trim();
                state.status = status ? status.value : '';
                state.page = 1;
                syncUrl(false);
                load(1);
            }, 320);
        });
    }

    if (status) {
        status.addEventListener('change', function () {
            state.q = search ? search.value.trim() : '';
            state.status = status.value;
            state.page = 1;
            syncUrl(false);
            load(1);
        });
    }

    if (clear) {
        clear.addEventListener('click', function (event) {
            event.preventDefault();

            if (search) {
                search.value = '';
            }

            if (status) {
                status.value = '';
            }

            state.q = '';
            state.status = '';
            state.page = 1;
            syncUrl(false);
            load(1);
        });
    }

    if (retry) {
        retry.addEventListener('click', function () {
            load(state.page);
        });
    }

    if (prev) {
        prev.addEventListener('click', function () {
            if (state.page > 1) {
                load(state.page - 1);
                syncUrl(false);
            }
        });
    }

    if (next) {
        next.addEventListener('click', function () {
            if (state.page < state.pages) {
                load(state.page + 1);
                syncUrl(false);
            }
        });
    }

    window.addEventListener('popstate', function () {
        var query = new URLSearchParams(window.location.search);
        state.q = query.get('q') || '';
        state.status = query.get('status') || '';
        state.page = parseInt(query.get('page') || '1', 10) || 1;

        if (search) {
            search.value = state.q;
        }

        if (status) {
            status.value = state.status;
        }

        load(state.page);
    });

    if (rows) {
        rows.addEventListener('click', function (event) {
            var button = event.target.closest('button[data-action]');

            if (!button) {
                return;
            }

            var id = parseInt(button.getAttribute('data-id') || '0', 10) || 0;

            if (button.getAttribute('data-action') === 'certificate-details') {
                openDetail(id);
                return;
            }

            if (button.getAttribute('data-action') === 'certificate-revoke-open') {
                openRevoke(id, String(button.getAttribute('data-number') || ''));
            }
        });
    }

    if (detailDialog) {
        detailDialog.addEventListener('click', function (event) {
            var trigger = event.target.closest('[data-action="certificate-detail-close"]');

            if (trigger) {
                closeDialog(detailDialog);
            }
        });
    }

    if (revokeDialog) {
        revokeDialog.addEventListener('click', function (event) {
            var trigger = event.target.closest('[data-action="certificate-revoke-close"]');

            if (trigger) {
                closeDialog(revokeDialog);
            }
        });
    }

    if (revokeForm) {
        revokeForm.addEventListener('submit', function (event) {
            event.preventDefault();

            if (revokeBusy || revokeId <= 0) {
                return;
            }

            var reason = revokeReason ? revokeReason.value.trim() : '';

            if (reason.length < 3) {
                if (revokeError) {
                    revokeError.textContent = labelRequired;
                    revokeError.hidden = false;
                }

                if (revokeReason) {
                    revokeReason.focus();
                }

                return;
            }

            if (revokeError) {
                revokeError.hidden = true;
            }

            if (revokeFeedback) {
                revokeFeedback.hidden = true;
            }

            setRevokeBusy(true);

            var body = new FormData();
            body.append('_token', csrf);
            body.append('reason', reason);

            fetch(revokeForm.action, {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            })
                .then(function (response) {
                    return response.json().then(function (payload) {
                        return { status: response.status, payload: payload };
                    });
                })
                .then(function (result) {
                    var payload = result.payload || {};
                    setRevokeBusy(false);

                    if (result.status === 200 && payload.ok === true) {
                        closeDialog(revokeDialog);
                        showFlash(labelRevoked.replace(':number', revokeNumber), 'ok');
                        load(state.page);
                        return;
                    }

                    if (result.status === 409 || result.status === 422 || result.status === 403 || result.status === 404) {
                        var message = (payload.error && payload.error.message) || labelError;

                        if (revokeFeedback) {
                            revokeFeedback.textContent = message;
                            revokeFeedback.className = 'alert-nv error';
                            revokeFeedback.hidden = false;
                        }

                        if (result.status === 409 || result.status === 404) {
                            load(state.page);
                        }

                        return;
                    }

                    if (revokeFeedback) {
                        revokeFeedback.textContent = labelUncertain;
                        revokeFeedback.className = 'alert-nv error';
                        revokeFeedback.hidden = false;
                    }

                    load(state.page);
                })
                .catch(function () {
                    setRevokeBusy(false);

                    if (revokeFeedback) {
                        revokeFeedback.textContent = labelUncertain;
                        revokeFeedback.className = 'alert-nv error';
                        revokeFeedback.hidden = false;
                    }

                    load(state.page);
                });
        });
    }

    if (search) {
        search.value = state.q;
    }

    if (status) {
        status.value = state.status;
    }

    load(state.page);
})();

(function () {
    'use strict';

    var panel = document.querySelector('[data-assessment-policy]');

    if (!panel) {
        return;
    }

    var form = panel.querySelector('[data-assessment-policy-form]');
    var select = panel.querySelector('[data-assessment-course]');
    var source = panel.querySelector('[data-assessment-source]');
    var endpoint = String(panel.getAttribute('data-endpoint') || '');
    var supported = panel.getAttribute('data-supported') === '1';
    var labelStored = String(panel.getAttribute('data-label-stored') || '');
    var labelDefault = String(panel.getAttribute('data-label-default') || '');
    var labelLoading = String(panel.getAttribute('data-label-loading') || '');
    var labelError = String(panel.getAttribute('data-label-error') || '');

    if (!form || !select || endpoint === '' || !supported) {
        return;
    }

    var fields = ['lessons_weight', 'assignments_weight', 'quizzes_weight', 'assignment_average_policy',
        'resubmission_scoring', 'min_progress', 'min_assignment_avg', 'min_quiz_avg', 'min_final_grade'];

    function applyPolicy(policy) {
        fields.forEach(function (name) {
            var input = form.querySelector('[name="' + name + '"]');
            if (!input || !policy || typeof policy[name] === 'undefined') {
                return;
            }
            input.value = String(policy[name]);
        });

        ['require_assignments', 'require_quizzes'].forEach(function (name) {
            var checkbox = form.querySelector('input[type="checkbox"][name="' + name + '"]');
            if (checkbox) {
                checkbox.checked = policy && Number(policy[name]) === 1;
            }
        });
    }

    var requestSeq = 0;

    function loadPolicy() {
        var courseId = select.value;
        if (courseId === '') {
            if (source) {
                source.textContent = '';
            }
            return;
        }

        requestSeq++;
        var seq = requestSeq;

        if (source) {
            source.textContent = labelLoading;
        }

        fetch(endpoint + '?course_id=' + encodeURIComponent(courseId), {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        })
            .then(function (response) {
                return response.json().then(function (payload) {
                    return { ok: response.ok, payload: payload };
                }).catch(function () {
                    return { ok: false, payload: null };
                });
            })
            .then(function (result) {
                if (seq !== requestSeq) {
                    return;
                }

                if (!result.ok || !result.payload || result.payload.ok !== true) {
                    if (source) {
                        source.textContent = labelError;
                    }
                    return;
                }

                var data = result.payload.data || {};
                applyPolicy(data.policy || {});
                if (source) {
                    source.textContent = data.stored === true ? labelStored : labelDefault;
                }
            })
            .catch(function () {
                if (seq === requestSeq && source) {
                    source.textContent = labelError;
                }
            });
    }

    select.addEventListener('change', loadPolicy);

    if (select.value !== '') {
        loadPolicy();
    }
})();
