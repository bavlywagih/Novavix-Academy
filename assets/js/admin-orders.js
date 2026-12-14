(function () {
    'use strict';

    var root = document.getElementById('admin-orders');

    if (!root) {
        return;
    }

    var endpoint = String(root.getAttribute('data-endpoint') || '');
    var detailBase = String(root.getAttribute('data-detail-base') || '').replace(/\/$/, '');
    var actionBase = String(root.getAttribute('data-action-base') || '').replace(/\/$/, '');

    if (endpoint === '' || detailBase === '' || actionBase === '') {
        return;
    }

    var canReview = root.getAttribute('data-can-review') === '1';
    var csrfInput = document.getElementById('admin-orders-csrf');
    var csrf = csrfInput ? csrfInput.value : '';

    var form = document.getElementById('admin-orders-filters');
    var search = document.getElementById('admin-orders-q');
    var statusSelect = document.getElementById('admin-orders-status');
    var methodSelect = document.getElementById('admin-orders-method');
    var sortSelect = document.getElementById('admin-orders-sort');
    var clear = document.getElementById('admin-orders-clear');
    var summaryText = document.getElementById('admin-orders-summary');
    var loading = document.getElementById('admin-orders-loading');
    var errorBox = document.getElementById('admin-orders-error');
    var errorMessage = document.getElementById('admin-orders-error-message');
    var retry = document.getElementById('admin-orders-retry');
    var empty = document.getElementById('admin-orders-empty');
    var tableWrap = document.getElementById('admin-orders-table-wrap');
    var rows = document.getElementById('admin-orders-rows');
    var pagination = document.getElementById('admin-orders-pagination');
    var prev = document.getElementById('admin-orders-prev');
    var next = document.getElementById('admin-orders-next');
    var pageLabel = document.getElementById('admin-orders-page-label');
    var flash = document.getElementById('admin-orders-flash');

    var detailDialog = document.getElementById('admin-order-detail');
    var detailLoading = detailDialog ? detailDialog.querySelector('[data-detail-loading]') : null;
    var detailFeedback = detailDialog ? detailDialog.querySelector('[data-detail-feedback]') : null;
    var detailContent = detailDialog ? detailDialog.querySelector('[data-detail-content]') : null;
    var detailProofsWrap = detailDialog ? detailDialog.querySelector('[data-detail-proofs-wrap]') : null;
    var detailProofs = detailDialog ? detailDialog.querySelector('[data-detail="proofs"]') : null;
    var detailEventsWrap = detailDialog ? detailDialog.querySelector('[data-detail-events-wrap]') : null;
    var detailEvents = detailDialog ? detailDialog.querySelector('[data-detail="events"]') : null;
    var detailActions = detailDialog ? detailDialog.querySelector('[data-detail-actions]') : null;

    var approveDialog = document.getElementById('admin-order-approve');
    var approveLead = approveDialog ? approveDialog.querySelector('[data-approve-lead]') : null;
    var approveFeedback = approveDialog ? approveDialog.querySelector('[data-approve-feedback]') : null;
    var approveSubmit = approveDialog ? approveDialog.querySelector('[data-approve-submit]') : null;

    var rejectDialog = document.getElementById('admin-order-reject');
    var rejectForm = document.getElementById('admin-order-reject-form');
    var rejectFeedback = rejectDialog ? rejectDialog.querySelector('[data-reject-feedback]') : null;
    var rejectReason = document.getElementById('admin-order-reason');
    var rejectError = rejectDialog ? rejectDialog.querySelector('[data-reject-error]') : null;
    var rejectSubmit = rejectDialog ? rejectDialog.querySelector('[data-reject-submit]') : null;

    var cancelDialog = document.getElementById('admin-order-cancel');
    var cancelLead = cancelDialog ? cancelDialog.querySelector('[data-cancel-lead]') : null;
    var cancelFeedback = cancelDialog ? cancelDialog.querySelector('[data-cancel-feedback]') : null;
    var cancelSubmit = cancelDialog ? cancelDialog.querySelector('[data-cancel-submit]') : null;

    var labelSummary = String(root.getAttribute('data-label-summary') || '');
    var labelSummaryEmpty = String(root.getAttribute('data-label-summary-empty') || '');
    var labelError = String(root.getAttribute('data-label-error') || '');
    var labelPage = String(root.getAttribute('data-label-page') || '');
    var labelNotProvided = String(root.getAttribute('data-label-not-provided') || '');
    var labelLoading = String(root.getAttribute('data-label-loading') || '');
    var labelNoProofs = String(root.getAttribute('data-label-no-proofs') || '');
    var labelNoEvents = String(root.getAttribute('data-label-no-events') || '');
    var labelViewProof = String(root.getAttribute('data-label-view-proof') || '');
    var labelApproveDone = String(root.getAttribute('data-label-approve-done') || '');
    var labelRejectDone = String(root.getAttribute('data-label-reject-done') || '');
    var labelCancelDone = String(root.getAttribute('data-label-cancel-done') || '');
    var labelUncertain = String(root.getAttribute('data-label-uncertain') || '');
    var labelApproveConfirm = String(root.getAttribute('data-label-approve-confirm') || '');
    var labelCancelConfirm = String(root.getAttribute('data-label-cancel-confirm') || '');

    var params = new URLSearchParams(window.location.search);
    var state = {
        q: params.get('q') || '',
        status: params.get('status') || '',
        method: params.get('method') || '',
        sort: params.get('sort') === 'asc' ? 'asc' : 'desc',
        page: parseInt(params.get('page') || '1', 10) || 1,
        pages: 1
    };

    var currentXhr = null;
    var requestSeq = 0;
    var detailXhr = null;
    var detailSeq = 0;
    var searchTimer = null;
    var busy = false;
    var pending = { type: '', id: 0, number: '' };
    var detailId = 0;
    var detailOrder = null;

    var reviewable = ['payment_submitted', 'under_review'];
    var cancellable = ['pending_payment', 'payment_submitted', 'under_review', 'rejected'];

    function attr(name) {
        return String(root.getAttribute(name) || '');
    }

    function statusLabel(value) {
        var map = {
            pending_payment: attr('data-status-pending'),
            payment_submitted: attr('data-status-submitted'),
            under_review: attr('data-status-review'),
            paid: attr('data-status-paid'),
            rejected: attr('data-status-rejected'),
            cancelled: attr('data-status-cancelled'),
            refunded: attr('data-status-refunded')
        };

        return map[value] || value;
    }

    function proofLabel(value) {
        var map = {
            pending: attr('data-proof-pending'),
            approved: attr('data-proof-approved'),
            rejected: attr('data-proof-rejected')
        };

        return map[value] || value;
    }

    function providerStatusLabel(value) {
        var map = {
            initiated: attr('data-provider-status-initiated'),
            pending: attr('data-provider-status-pending'),
            paid: attr('data-provider-status-paid'),
            failed: attr('data-provider-status-failed')
        };

        return map[value] || value;
    }

    function eventLabel(value) {
        var map = {
            'created': attr('data-event-created'),
            proof_submitted: attr('data-event-proof-submitted'),
            proof_resubmitted: attr('data-event-proof-resubmitted'),
            approved: attr('data-event-approved'),
            rejected: attr('data-event-rejected'),
            cancelled: attr('data-event-cancelled'),
            refunded: attr('data-event-refunded')
        };

        return map[value] || value;
    }

    function formatDate(value) {
        if (!value) {
            return '';
        }

        var match = String(value).match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/);

        if (match) {
            return match[3] + '/' + match[2] + '/' + match[1] + ' ' + match[4] + ':' + match[5];
        }

        match = String(value).match(/^(\d{4})-(\d{2})-(\d{2})/);

        return match ? match[3] + '/' + match[2] + '/' + match[1] : String(value);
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

    function badgeFor(status) {
        return element('span', 'badge-nv order-status-badge tone-' + status, statusLabel(status));
    }

    function setBusy(value) {
        if (loading) {
            loading.hidden = !value;
        }

        root.setAttribute('aria-busy', value ? 'true' : 'false');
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
        flash.className = 'alert-nv ' + (tone === 'error' ? 'error' : 'ok') + ' admin-orders-flash';
        flash.hidden = message === '';
    }

    function summaryTextFor(paginationData) {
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

    function updateSummary(data) {
        var summary = data || {};

        ['total', 'pending', 'review', 'paid', 'rejected'].forEach(function (key) {
            var node = root.querySelector('[data-summary="' + key + '"]');

            if (node) {
                node.textContent = String(parseInt(summary[key], 10) || 0);
            }
        });

        var paid = root.querySelector('[data-summary="amount_paid"]');
        var review = root.querySelector('[data-summary="amount_review"]');

        if (paid) {
            paid.textContent = String(summary.amount_paid_display || '');
        }

        if (review) {
            review.textContent = String(summary.amount_review_display || '');
        }
    }

    function rowFor(item) {
        var status = String(item.status || '');
        var tr = element('tr', 'admin-order-row');
        tr.setAttribute('data-order-id', String(item.id));
        tr.setAttribute('data-status', status);

        var numberCell = element('td');
        numberCell.setAttribute('data-label', attr('data-col-number'));
        var number = element('strong', 'admin-order-number', String(item.number || ''));
        number.setAttribute('dir', 'ltr');
        number.setAttribute('lang', 'en');
        numberCell.appendChild(number);
        tr.appendChild(numberCell);

        var studentCell = element('td');
        studentCell.setAttribute('data-label', attr('data-col-student'));
        var student = item.student || {};
        studentCell.appendChild(element('span', 'admin-order-student', String(student.name || '')));
        var email = element('small', 'admin-order-email', String(student.email || ''));
        email.setAttribute('dir', 'ltr');
        studentCell.appendChild(email);
        tr.appendChild(studentCell);

        var courseCell = element('td');
        courseCell.setAttribute('data-label', attr('data-col-course'));
        courseCell.appendChild(element('span', '', String((item.course && item.course.title) || '')));
        tr.appendChild(courseCell);

        var methodCell = element('td');
        methodCell.setAttribute('data-label', attr('data-col-method'));
        methodCell.appendChild(element('span', '', String(item.method_name || '')));
        tr.appendChild(methodCell);

        var amountCell = element('td', '', String(item.amount_display || ''));
        amountCell.setAttribute('data-label', attr('data-col-amount'));
        amountCell.setAttribute('dir', 'ltr');
        tr.appendChild(amountCell);

        var statusCell = element('td');
        statusCell.setAttribute('data-label', attr('data-col-status'));
        statusCell.appendChild(badgeFor(status));
        tr.appendChild(statusCell);

        var createdCell = element('td', '', formatDate(item.created_at));
        createdCell.setAttribute('data-label', attr('data-col-created'));
        createdCell.setAttribute('dir', 'ltr');
        tr.appendChild(createdCell);

        var actionsCell = element('td');
        actionsCell.setAttribute('data-label', attr('data-col-actions'));
        var actions = element('div', 'admin-row-actions');

        var details = element('button', 'btn btn-ghost btn-sm', attr('data-label-details'));
        details.type = 'button';
        details.setAttribute('data-action', 'order-details');
        details.setAttribute('data-id', String(item.id));
        actions.appendChild(details);

        if (canReview && reviewable.indexOf(status) !== -1) {
            var approve = element('button', 'btn btn-ghost btn-sm', attr('data-label-approve'));
            approve.type = 'button';
            approve.setAttribute('data-action', 'order-approve-open');
            approve.setAttribute('data-id', String(item.id));
            approve.setAttribute('data-number', String(item.number || ''));
            actions.appendChild(approve);

            var reject = element('button', 'btn btn-ghost btn-sm admin-danger-btn', attr('data-label-reject'));
            reject.type = 'button';
            reject.setAttribute('data-action', 'order-reject-open');
            reject.setAttribute('data-id', String(item.id));
            reject.setAttribute('data-number', String(item.number || ''));
            actions.appendChild(reject);
        }

        if (canReview && cancellable.indexOf(status) !== -1) {
            var cancel = element('button', 'btn btn-ghost btn-sm admin-danger-btn', attr('data-label-cancel'));
            cancel.type = 'button';
            cancel.setAttribute('data-action', 'order-cancel-open');
            cancel.setAttribute('data-id', String(item.id));
            cancel.setAttribute('data-number', String(item.number || ''));
            actions.appendChild(cancel);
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

        if (summaryText) {
            summaryText.textContent = summaryTextFor(paginationData);
        }

        updateSummary(data.summary);

        if (pagination) {
            pagination.hidden = pages <= 1;
        }

        if (pageLabel) {
            pageLabel.textContent = labelPage
                .replace(':page', String(state.page))
                .replace(':pages', String(Math.max(1, pages)));
        }

        if (prev) {
            prev.disabled = state.page <= 1;
        }

        if (next) {
            next.disabled = pages <= 1 || state.page >= pages;
        }

        if (data.query) {
            if (search) {
                search.value = String(data.query.q || '');
            }

            if (statusSelect) {
                statusSelect.value = String(data.query.status || '');
            }

            if (methodSelect) {
                methodSelect.value = String(data.query.method || '');
            }

            if (sortSelect) {
                sortSelect.value = data.query.sort === 'asc' ? 'asc' : 'desc';
            }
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

        if (state.method !== '') {
            url.searchParams.set('method', state.method);
        }

        if (state.sort === 'asc') {
            url.searchParams.set('sort', 'asc');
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
        hideListError();
        setBusy(true);

        var xhr = new XMLHttpRequest();
        currentXhr = xhr;
        xhr.open('GET', currentUrl(), true);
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

            showListError((payload && payload.error && payload.error.message) || labelError);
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

        ['q', 'status', 'method'].forEach(function (key) {
            if (state[key] !== '') {
                url.searchParams.set(key, state[key]);
            } else {
                url.searchParams.delete(key);
            }
        });

        if (state.sort === 'asc') {
            url.searchParams.set('sort', 'asc');
        } else {
            url.searchParams.delete('sort');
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

    function openDialog(dialog) {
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
    }

    function setField(name, value) {
        if (!detailDialog) {
            return;
        }

        var node = detailDialog.querySelector('[data-detail="' + name + '"]');

        if (node) {
            node.textContent = value === '' ? labelNotProvided : value;
        }
    }

    function renderProofs(order) {
        if (!detailProofs || !detailProofsWrap) {
            return;
        }

        detailProofs.textContent = '';

        var total = 0;
        var payments = Array.isArray(order.payments) ? order.payments : [];

        payments.forEach(function (payment) {
            var providerMeta = [];

            if (payment.provider_transaction_id) {
                providerMeta.push(attr('data-label-provider-transaction') + ': ' + String(payment.provider_transaction_id));
            }

            if (payment.provider_status) {
                providerMeta.push(attr('data-label-provider-status') + ': ' + providerStatusLabel(String(payment.provider_status)));
            }

            if (payment.failure_reason) {
                providerMeta.push(attr('data-label-provider-failure') + ': ' + String(payment.failure_reason));
            }

            if (providerMeta.length > 0) {
                detailProofs.appendChild(element('li', 'admin-order-proof admin-order-payment-meta', providerMeta.join(' · ')));
            }

            var proofs = Array.isArray(payment.proofs) ? payment.proofs : [];

            proofs.forEach(function (proof) {
                total += 1;
                var li = element('li', 'admin-order-proof');
                var link = element('a', 'admin-order-proof-link', String(proof.name || labelViewProof));
                link.href = String(proof.url || '#');
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                li.appendChild(link);
                li.appendChild(element('span', 'badge-nv ' + (proof.review_status === 'approved' ? 'ok' : (proof.review_status === 'rejected' ? 'warn' : 'muted')), proofLabel(String(proof.review_status || 'pending'))));

                if (proof.rejection_reason) {
                    li.appendChild(element('small', 'admin-order-proof-reason', String(proof.rejection_reason)));
                }

                detailProofs.appendChild(li);
            });
        });

        if (total === 0) {
            detailProofs.appendChild(element('li', 'student-muted', labelNoProofs));
        }

        detailProofsWrap.hidden = false;
    }

    function renderEvents(order) {
        if (!detailEvents || !detailEventsWrap) {
            return;
        }

        detailEvents.textContent = '';

        var events = Array.isArray(order.events) ? order.events : [];

        events.forEach(function (event) {
            var li = element('li', 'admin-order-event');
            li.appendChild(element('strong', '', eventLabel(String(event.event || ''))));
            li.appendChild(element('span', 'admin-order-event-time', formatDate(event.created_at)));
            detailEvents.appendChild(li);
        });

        if (events.length === 0) {
            detailEvents.appendChild(element('li', 'student-muted', labelNoEvents));
        }

        detailEventsWrap.hidden = false;
    }

    function setDetailAction(name, visible) {
        if (!detailActions) {
            return;
        }

        var button = detailActions.querySelector('[data-detail-action="' + name + '"]');

        if (button) {
            button.hidden = !visible;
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
        detailId = id;
        detailOrder = null;

        if (detailFeedback) {
            detailFeedback.hidden = true;
            detailFeedback.textContent = '';
        }

        if (detailContent) {
            detailContent.hidden = true;
        }

        if (detailProofsWrap) {
            detailProofsWrap.hidden = true;
        }

        if (detailEventsWrap) {
            detailEventsWrap.hidden = true;
        }

        if (detailActions) {
            detailActions.hidden = true;
        }

        if (detailLoading) {
            detailLoading.hidden = false;
        }

        openDialog(detailDialog);

        var xhr = new XMLHttpRequest();
        detailXhr = xhr;
        xhr.open('GET', detailBase + '/' + encodeURIComponent(id) + '/data', true);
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

            var order = payload.data.order || {};
            detailOrder = order;

            setField('number', String(order.number || ''));
            setField('student', String((order.student && order.student.name) || ''));
            setField('email', String((order.student && order.student.email) || ''));
            setField('course', String((order.course && order.course.title) || ''));
            setField('amount', String(order.amount_display || ''));
            setField('discount', order.discount_price === null || order.discount_price === undefined ? '' : String(order.discount_price));

            var coupon = order.coupon || null;
            var couponText = '';

            if (coupon && coupon.code) {
                couponText = String(coupon.code);

                if (coupon.discount_display) {
                    couponText += ' − ' + String(coupon.discount_display);
                }
            }

            setField('coupon', couponText);
            setField('method', String(order.method_name || ''));
            setField('created', formatDate(order.created_at));
            setField('paid_at', order.paid_at ? formatDate(order.paid_at) : '');

            var status = String(order.status || '');
            var statusNode = detailDialog.querySelector('[data-detail="status"]');

            if (statusNode) {
                statusNode.textContent = String(order.status_label || statusLabel(status));
                statusNode.className = 'badge-nv order-status-badge tone-' + status;
            }

            var enrollment = String(order.enrollment_status || 'none');
            var enrollmentKey = enrollment === 'active'
                ? 'data-label-enrollment-active'
                : (enrollment === 'completed' ? 'data-label-enrollment-completed' : 'data-label-enrollment-none');

            setField('enrollment', attr(enrollmentKey));

            if (detailContent) {
                detailContent.hidden = false;
            }

            renderProofs(order);
            renderEvents(order);

            if (detailActions) {
                detailActions.hidden = !canReview;
                setDetailAction('approve', canReview && order.can_approve === true);
                setDetailAction('reject', canReview && order.can_reject === true);
                setDetailAction('cancel', canReview && order.can_cancel === true);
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

    function setFeedback(node, message) {
        if (!node) {
            return;
        }

        node.textContent = message || '';
        node.className = 'alert-nv error';
        node.hidden = !message;
    }

    function openApprove(id, number) {
        pending = { type: 'approve', id: id, number: number };

        setFeedback(approveFeedback, '');
        setFieldLead(approveLead, labelApproveConfirm);
        openDialog(approveDialog);
    }

    function setFieldLead(node, text) {
        if (node) {
            node.textContent = text;
        }
    }

    function openReject(id, number) {
        pending = { type: 'reject', id: id, number: number };

        if (rejectForm) {
            rejectForm.action = actionBase + '/' + encodeURIComponent(id) + '/reject';
        }

        if (rejectReason) {
            rejectReason.value = '';
            rejectReason.disabled = false;
            rejectReason.focus();
        }

        if (rejectError) {
            rejectError.textContent = '';
            rejectError.hidden = true;
        }

        setFeedback(rejectFeedback, '');
        openDialog(rejectDialog);
    }

    function openCancel(id, number) {
        pending = { type: 'cancel', id: id, number: number };

        setFeedback(cancelFeedback, '');
        setFieldLead(cancelLead, labelCancelConfirm);
        openDialog(cancelDialog);
    }

    function setActionBusy(type, value) {
        busy = value;

        var submit = type === 'approve' ? approveSubmit : (type === 'cancel' ? cancelSubmit : rejectSubmit);

        if (submit) {
            submit.disabled = value;
        }

        if (type === 'reject' && rejectReason) {
            rejectReason.disabled = value;
        }
    }

    function performAction(type, reason) {
        if (busy || pending.id <= 0) {
            return;
        }

        setActionBusy(type, true);

        var body = new FormData();
        body.append('_token', csrf);

        if (reason !== null) {
            body.append('reason', reason);
        }

        fetch(actionBase + '/' + encodeURIComponent(pending.id) + '/' + type, {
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
                }).catch(function () {
                    return { status: response.status, payload: null };
                });
            })
            .then(function (result) {
                setActionBusy(type, false);

                var payload = result.payload || {};
                var feedback = type === 'approve' ? approveFeedback : (type === 'cancel' ? cancelFeedback : rejectFeedback);

                if (result.status === 200 && payload.ok === true) {
                    closeDialog(approveDialog);
                    closeDialog(cancelDialog);
                    closeDialog(rejectDialog);
                    closeDialog(detailDialog);

                    showFlash(
                        type === 'approve' ? labelApproveDone : (type === 'cancel' ? labelCancelDone : labelRejectDone),
                        'ok'
                    );

                    load(state.page);
                    return;
                }

                if (result.status === 409 || result.status === 422 || result.status === 403 || result.status === 404) {
                    setFeedback(feedback, (payload.error && payload.error.message) || labelError);

                    if (result.status === 409 || result.status === 404) {
                        load(state.page);
                    }

                    return;
                }

                setFeedback(feedback, labelUncertain);
                load(state.page);
            })
            .catch(function () {
                setActionBusy(type, false);

                var feedback = type === 'approve' ? approveFeedback : (type === 'cancel' ? cancelFeedback : rejectFeedback);
                setFeedback(feedback, labelUncertain);
                load(state.page);
            });
    }

    if (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            state.q = search ? search.value.trim() : '';
            state.status = statusSelect ? statusSelect.value : '';
            state.method = methodSelect ? methodSelect.value : '';
            state.sort = sortSelect && sortSelect.value === 'asc' ? 'asc' : 'desc';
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
                state.page = 1;
                syncUrl(false);
                load(1);
            }, 320);
        });
    }

    [statusSelect, methodSelect, sortSelect].forEach(function (node) {
        if (node) {
            node.addEventListener('change', function () {
                state.status = statusSelect ? statusSelect.value : '';
                state.method = methodSelect ? methodSelect.value : '';
                state.sort = sortSelect && sortSelect.value === 'asc' ? 'asc' : 'desc';
                state.page = 1;
                syncUrl(false);
                load(1);
            });
        }
    });

    if (clear) {
        clear.addEventListener('click', function (event) {
            event.preventDefault();

            if (search) {
                search.value = '';
            }

            if (statusSelect) {
                statusSelect.value = '';
            }

            if (methodSelect) {
                methodSelect.value = '';
            }

            if (sortSelect) {
                sortSelect.value = 'desc';
            }

            state.q = '';
            state.status = '';
            state.method = '';
            state.sort = 'desc';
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
                state.page -= 1;
                syncUrl(false);
                load(state.page);
            }
        });
    }

    if (next) {
        next.addEventListener('click', function () {
            if (state.page < state.pages) {
                state.page += 1;
                syncUrl(false);
                load(state.page);
            }
        });
    }

    window.addEventListener('popstate', function () {
        var query = new URLSearchParams(window.location.search);
        state.q = query.get('q') || '';
        state.status = query.get('status') || '';
        state.method = query.get('method') || '';
        state.sort = query.get('sort') === 'asc' ? 'asc' : 'desc';
        state.page = parseInt(query.get('page') || '1', 10) || 1;

        if (search) {
            search.value = state.q;
        }

        if (statusSelect) {
            statusSelect.value = state.status;
        }

        if (methodSelect) {
            methodSelect.value = state.method;
        }

        if (sortSelect) {
            sortSelect.value = state.sort;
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
            var number = String(button.getAttribute('data-number') || '');
            var action = button.getAttribute('data-action');

            if (action === 'order-details') {
                openDetail(id);
            } else if (action === 'order-approve-open' && canReview) {
                openApprove(id, number);
            } else if (action === 'order-reject-open' && canReview) {
                openReject(id, number);
            } else if (action === 'order-cancel-open' && canReview) {
                openCancel(id, number);
            }
        });
    }

    [detailDialog, approveDialog, rejectDialog, cancelDialog].forEach(function (dialog) {
        if (!dialog) {
            return;
        }

        dialog.addEventListener('click', function (event) {
            if (event.target.closest('[data-action="order-detail-close"]') && dialog === detailDialog) {
                closeDialog(detailDialog);
            } else if (event.target.closest('[data-action="order-approve-close"]') && dialog === approveDialog) {
                closeDialog(approveDialog);
            } else if (event.target.closest('[data-action="order-reject-close"]') && dialog === rejectDialog) {
                closeDialog(rejectDialog);
            } else if (event.target.closest('[data-action="order-cancel-close"]') && dialog === cancelDialog) {
                closeDialog(cancelDialog);
            }
        });
    });

    if (detailActions) {
        detailActions.addEventListener('click', function (event) {
            var button = event.target.closest('[data-detail-action]');

            if (!button || !canReview || detailId <= 0) {
                return;
            }

            var action = button.getAttribute('data-detail-action');
            var number = detailOrder ? String(detailOrder.number || '') : '';

            if (action === 'approve') {
                openApprove(detailId, number);
            } else if (action === 'reject') {
                openReject(detailId, number);
            } else if (action === 'cancel') {
                openCancel(detailId, number);
            }
        });
    }

    if (approveSubmit) {
        approveSubmit.addEventListener('click', function () {
            performAction('approve', null);
        });
    }

    if (cancelSubmit) {
        cancelSubmit.addEventListener('click', function () {
            performAction('cancel', null);
        });
    }

    if (rejectForm) {
        rejectForm.addEventListener('submit', function (event) {
            event.preventDefault();

            if (busy || pending.id <= 0) {
                return;
            }

            var reason = rejectReason ? rejectReason.value.trim() : '';

            if (reason.length < 3 || reason.length > 500) {
                if (rejectError) {
                    rejectError.textContent = String(root.getAttribute('data-label-reason-required') || labelError);
                    rejectError.hidden = false;
                }

                if (rejectReason) {
                    rejectReason.focus();
                }

                return;
            }

            if (rejectError) {
                rejectError.hidden = true;
            }

            performAction('reject', reason);
        });
    }

    if (search) {
        search.value = state.q;
    }

    if (statusSelect) {
        statusSelect.value = state.status;
    }

    if (methodSelect) {
        methodSelect.value = state.method;
    }

    if (sortSelect) {
        sortSelect.value = state.sort;
    }

    load(state.page);
})();
