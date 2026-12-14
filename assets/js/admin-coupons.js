(function () {
    'use strict';

    var root = document.getElementById('admin-coupons');

    if (!root) {
        return;
    }

    var editor = document.getElementById('coupon-editor');
    var history = document.getElementById('coupon-history');
    var form = document.getElementById('coupon-form');

    if (!editor || !form) {
        return;
    }

    var base = String(root.getAttribute('data-endpoint') || '');
    var dataEndpoint = String(root.getAttribute('data-data-endpoint') || '');
    var csrfInput = document.getElementById('admin-coupons-csrf');
    var flash = document.getElementById('admin-coupons-flash');
    var submit = form.querySelector('[data-coupon-submit]');
    var formError = form.querySelector('[data-coupon-error]');
    var titleEl = form.querySelector('[data-coupon-title]');
    var historyBody = history ? history.querySelector('[data-coupon-history-body]') : null;
    var busy = false;

    var labels = {
        saved: attr('data-label-saved') || 'تم الحفظ',
        created: attr('data-label-created') || 'تم الإنشاء',
        toggled: attr('data-label-toggled') || 'تم التحديث',
        noChange: attr('data-label-no-change') || 'لا توجد تغييرات',
        error: attr('data-label-error') || 'حدث خطأ. حاول مرة أخرى.',
        uncertain: attr('data-label-uncertain') || 'لم تتأكد النتيجة. أعد تحميل الصفحة للتأكد.',
        historyEmpty: attr('data-label-history-empty') || 'لا توجد عمليات استخدام بعد.',
        loading: attr('data-label-details-loading') || 'جارٍ التحميل…',
        confirm: attr('data-label-confirm') || 'هل تريد تغيير حالة هذا الكوبون؟',
        colOrder: attr('data-col-order') || 'الطلب',
        colStudent: attr('data-col-student') || 'الطالب',
        colDiscount: attr('data-col-discount') || 'الخصم',
        colStatus: attr('data-col-status') || 'الحالة',
        colDate: attr('data-col-date') || 'التاريخ',
        active: attr('data-label-active') || 'مفعّل',
        inactive: attr('data-label-inactive') || 'غير مفعّل'
    };

    function attr(name) {
        return String(root.getAttribute(name) || '');
    }

    function token() {
        return csrfInput ? csrfInput.value : '';
    }

    function field(name) {
        return form.querySelector('[data-coupon-field="' + name + '"]');
    }

    function showFlash(message, isError) {
        if (!flash) {
            return;
        }

        flash.textContent = message;
        flash.classList.toggle('error', !!isError);
        flash.classList.toggle('success', !isError);
        flash.hidden = message === '';
    }

    function clearFieldErrors() {
        form.querySelectorAll('[data-error-for]').forEach(function (node) {
            node.textContent = '';
            node.hidden = true;
        });

        if (formError) {
            formError.textContent = '';
            formError.hidden = true;
        }
    }

    function showFieldErrors(fields) {
        clearFieldErrors();

        Object.keys(fields || {}).forEach(function (key) {
            var node = form.querySelector('[data-error-for="' + key + '"]');

            if (node) {
                node.textContent = String(fields[key] || '');
                node.hidden = false;
            }
        });
    }

    function showFormError(message) {
        if (formError) {
            formError.textContent = message;
            formError.hidden = false;
        }
    }

    function setBusy(value) {
        busy = value;

        if (submit) {
            submit.disabled = value;
            submit.classList.toggle('is-loading', value);
        }
    }

    function resetScopePanels(scope) {
        form.querySelectorAll('[data-scope-panel]').forEach(function (panel) {
            panel.hidden = panel.getAttribute('data-scope-panel') !== scope;
        });
    }

    function resetForm() {
        form.reset();
        form.querySelector('input[name="id"]').value = '';
        clearFieldErrors();
        resetScopePanels('all');
        form.querySelectorAll('input[type="checkbox"][name="course_ids[]"], input[type="checkbox"][name="category_ids[]"]')
            .forEach(function (box) { box.checked = false; });
        var active = field('is_active');
        if (active) { active.checked = true; }
        if (titleEl) { titleEl.textContent = labels.created; }
    }

    function fill(coupon) {
        resetForm();
        form.querySelector('input[name="id"]').value = String(coupon.id || '');

        ['code', 'name_ar', 'description_ar',
         'discount_type', 'discount_value', 'starts_at', 'ends_at',
         'max_uses', 'max_uses_per_student', 'min_order_amount', 'scope']
            .forEach(function (key) {
                var input = field(key);

                if (!input) {
                    return;
                }

                var value = coupon[key];

                if (value === null || value === undefined) {
                    value = '';
                }

                input.value = String(value);
            });

        var active = field('is_active');

        if (active) {
            active.checked = coupon.is_active === true;
        }

        resetScopePanels(String(coupon.scope || 'all'));

        (coupon.course_ids || []).forEach(function (id) {
            var box = form.querySelector('input[name="course_ids[]"][value="' + id + '"]');
            if (box) { box.checked = true; }
        });

        (coupon.category_ids || []).forEach(function (id) {
            var box = form.querySelector('input[name="category_ids[]"][value="' + id + '"]');
            if (box) { box.checked = true; }
        });
    }

    function openEditor() {
        if (typeof editor.showModal === 'function') {
            editor.showModal();
        } else {
            editor.setAttribute('open', 'open');
        }
    }

    function close(modal) {
        if (modal && typeof modal.close === 'function') {
            modal.close();
        } else if (modal) {
            modal.removeAttribute('open');
        }
    }

    function request(url, options) {
        return fetch(url, options).then(function (response) {
            return response.json().catch(function () { return null; }).then(function (payload) {
                return { status: response.status, payload: payload };
            });
        });
    }

    function fetchCoupon(id) {
        return request(dataEndpoint.replace(/\/?$/, '/') + id + '/data', {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        });
    }

    root.addEventListener('click', function (event) {
        var trigger = event.target.closest('[data-coupon-open], [data-coupon-action]');

        if (!trigger) {
            return;
        }

        if (trigger.hasAttribute('data-coupon-open')) {
            resetForm();
            openEditor();
            return;
        }

        var action = String(trigger.getAttribute('data-coupon-action') || '');
        var id = String(trigger.getAttribute('data-id') || '');
        var row = trigger.closest('tr');

        if (action === 'edit' && id) {
            fetchCoupon(id).then(function (result) {
                var payload = result.payload || {};

                if (result.status === 200 && payload.ok === true && payload.data && payload.data.coupon) {
                    fill(payload.data.coupon);
                    if (titleEl) { titleEl.textContent = String(payload.data.coupon.name || ''); }
                    openEditor();
                } else {
                    showFlash(labels.error, true);
                }
            }).catch(function () { showFlash(labels.error, true); });

            return;
        }

        if (action === 'history' && id && history && historyBody) {
            historyBody.innerHTML = '<p>' + labels.loading + '</p>';

            if (typeof history.showModal === 'function') {
                history.showModal();
            } else {
                history.setAttribute('open', 'open');
            }

            fetchCoupon(id).then(function (result) {
                var payload = result.payload || {};

                if (result.status !== 200 || payload.ok !== true || !payload.data || !payload.data.coupon) {
                    historyBody.textContent = labels.error;
                    return;
                }

                renderHistory(payload.data.coupon);
            }).catch(function () { historyBody.textContent = labels.error; });

            return;
        }

        if (action === 'toggle' && id) {
            if (!window.confirm(labels.confirm)) {
                return;
            }

            trigger.disabled = true;

            request(base.replace(/\/?$/, '/') + id + '/toggle', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
                },
                body: '_token=' + encodeURIComponent(token())
            }).then(function (result) {
                var payload = result.payload || {};

                if (result.status === 200 && payload.ok === true && payload.data) {
                    var active = payload.data.is_active === true;

                    if (row) {
                        row.setAttribute('data-coupon-active', active ? '1' : '0');
                    }

                    showFlash(labels.toggled, false);

                    // Labels and the action name come from the server; reload
                    // only after the change is confirmed.
                    window.setTimeout(function () { window.location.reload(); }, 400);
                } else {
                    trigger.disabled = false;
                    showFlash(labels.error, true);
                }
            }).catch(function () {
                trigger.disabled = false;
                showFlash(labels.uncertain, true);
            });

            return;
        }
    });

    form.addEventListener('change', function (event) {
        if (event.target && event.target.getAttribute('data-coupon-field') === 'scope') {
            resetScopePanels(String(event.target.value || 'all'));
        }
    });

    form.addEventListener('submit', function (event) {
        event.preventDefault();

        if (busy) {
            return;
        }

        clearFieldErrors();
        setBusy(true);

        var id = String(form.querySelector('input[name="id"]').value || '');
        var url = id === '' ? base : base.replace(/\/?$/, '/') + id;

        request(url, {
            method: 'POST',
            body: new FormData(form),
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (result) {
            var payload = result.payload || {};

            if (result.status === 200 && payload.ok === true) {
                showFlash(id === '' ? labels.created : (payload.data && payload.data.changed === false ? labels.noChange : labels.saved), false);
                close(editor);
                window.setTimeout(function () { window.location.reload(); }, 500);
                return;
            }

            if (payload.error && payload.error.code === 'validation') {
                showFieldErrors(payload.error.fields || {});
                showFormError(String(payload.error.message || labels.error));
            } else {
                showFormError((payload.error && payload.error.message) || labels.error);
            }

            setBusy(false);
        }).catch(function () {
            showFormError(labels.uncertain);
            setBusy(false);
        });
    });

    root.addEventListener('click', function (event) {
        if (event.target.closest('[data-coupon-close]')) {
            close(editor);
            close(history);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            close(editor);
            close(history);
        }
    });

    function escapeHtml(value) {
        var div = document.createElement('div');
        div.textContent = String(value === null || value === undefined ? '' : value);
        return div.innerHTML;
    }

    function renderHistory(coupon) {
        if (!historyBody) {
            return;
        }

        var rows = coupon.redemptions || [];
        var html = '';

        html += '<p class="coupon-history-meta"><strong dir="ltr">' + escapeHtml(coupon.code) + '</strong> — ' +
            escapeHtml(coupon.name) + ' · <span dir="ltr">' + escapeHtml(coupon.discount_label) +
            '</span> · ' + escapeHtml(coupon.is_active ? labels.active : labels.inactive) + '</p>';

        if (rows.length === 0) {
            historyBody.innerHTML = html + '<p>' + escapeHtml(labels.historyEmpty) + '</p>';
            return;
        }

        html += '<div class="admin-table-wrap"><table class="admin-table"><thead><tr>' +
            '<th>' + escapeHtml(labels.colOrder) + '</th>' +
            '<th>' + escapeHtml(labels.colStudent) + '</th>' +
            '<th>' + escapeHtml(labels.colDiscount) + '</th>' +
            '<th>' + escapeHtml(labels.colStatus) + '</th>' +
            '<th>' + escapeHtml(labels.colDate) + '</th>' +
            '</tr></thead><tbody>';

        rows.forEach(function (row) {
            html += '<tr>' +
                '<td dir="ltr">' + escapeHtml(row.order_number) + '</td>' +
                '<td>' + escapeHtml(row.student) + '<br><small dir="ltr">' + escapeHtml(row.email) + '</small></td>' +
                '<td dir="ltr">' + escapeHtml(row.discount) + ' ' + escapeHtml(row.currency) + '</td>' +
                '<td>' + escapeHtml(row.status) + '</td>' +
                '<td dir="ltr">' + escapeHtml(row.created_at) + '</td>' +
                '</tr>';
        });

        historyBody.innerHTML = html + '</tbody></table></div>';
    }
})();
