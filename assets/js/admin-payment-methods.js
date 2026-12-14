(function () {
    'use strict';

    var root = document.getElementById('admin-payment-methods');

    if (!root) {
        return;
    }

    var endpoint = String(root.getAttribute('data-endpoint') || '');
    var baseUrl = String(root.getAttribute('data-base') || '').replace(/\/$/, '');
    var canManage = root.getAttribute('data-can-manage') === '1';

    if (endpoint === '' || baseUrl === '') {
        return;
    }

    var csrfInput = document.getElementById('admin-payment-methods-csrf');
    var csrf = csrfInput ? csrfInput.value : '';

    var flash = document.getElementById('admin-payment-methods-flash');
    var tableWrap = document.getElementById('admin-payment-methods-table-wrap');
    var rows = document.getElementById('admin-payment-methods-rows');
    var empty = document.getElementById('admin-payment-methods-empty');

    var dialog = document.getElementById('admin-payment-method-dialog');
    var form = document.getElementById('admin-payment-method-form');
    var dialogTitle = document.getElementById('admin-payment-method-dialog-title');
    var feedback = dialog ? dialog.querySelector('[data-method-feedback]') : null;
    var submit = dialog ? dialog.querySelector('[data-method-submit]') : null;
    var idField = dialog ? dialog.querySelector('[data-method-field="id"]') : null;

    var labelError = String(root.getAttribute('data-label-error') || '');
    var labelUncertain = String(root.getAttribute('data-label-uncertain') || '');
    var labelCreated = String(root.getAttribute('data-label-created') || '');
    var labelUpdated = String(root.getAttribute('data-label-updated') || '');
    var labelEditTitle = String(root.getAttribute('data-label-edit-title') || '');
    var labelCreateTitle = String(root.getAttribute('data-label-create-title') || '');
    var labelSaving = String(root.getAttribute('data-label-saving') || '');

    var listXhr = null;
    var listSeq = 0;
    var detailXhr = null;
    var detailSeq = 0;
    var busy = false;
    var editingId = 0;
    var submitLabel = submit ? submit.textContent : '';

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

    function showFlash(message, tone) {
        if (!flash) {
            return;
        }

        flash.textContent = message;
        flash.className = 'alert-nv ' + (tone === 'error' ? 'error' : 'ok') + ' admin-payment-methods-flash';
        flash.hidden = message === '';
    }

    function setFeedback(node, message) {
        if (!node) {
            return;
        }

        node.textContent = message || '';
        node.className = 'alert-nv error';
        node.hidden = !message;
    }

    function clearErrors() {
        if (!form) {
            return;
        }

        form.querySelectorAll('[data-error-for]').forEach(function (node) {
            node.textContent = '';
            node.hidden = true;
        });
    }

    function showErrors(fields) {
        clearErrors();

        Object.keys(fields || {}).forEach(function (name) {
            var node = form ? form.querySelector('[data-error-for="' + name + '"]') : null;

            if (node) {
                node.textContent = String(fields[name]);
                node.hidden = false;
            }
        });
    }

    function rowFor(item) {
        var id = parseInt(item.id, 10) || 0;
        var active = item.is_active === true;
        var tr = element('tr', 'admin-payment-method-row');
        tr.setAttribute('data-method-id', String(id));
        tr.setAttribute('data-active', active ? '1' : '0');

        var nameCell = element('td');
        nameCell.setAttribute('data-label', String(root.getAttribute('data-label-name') || ''));
        nameCell.appendChild(element('strong', '', String(item.name || '')));

        tr.appendChild(nameCell);

        var slugCell = element('td');
        slugCell.setAttribute('data-label', String(root.getAttribute('data-label-slug') || ''));
        var slug = element('code', 'admin-payment-method-slug', String(item.slug || ''));
        slug.setAttribute('dir', 'ltr');
        slugCell.appendChild(slug);
        tr.appendChild(slugCell);

        var providerCell = element('td');
        providerCell.setAttribute('data-label', String(root.getAttribute('data-label-provider') || ''));
        var providerLabel = element('span', '', String(item.provider_label || item.provider || ''));
        providerLabel.setAttribute('dir', 'ltr');
        providerCell.appendChild(providerLabel);

        if (item.provider_available !== true) {
            var unavailable = element('small', 'field-error',
                String(root.getAttribute('data-label-unavailable') || ''));
            providerCell.appendChild(unavailable);
        }

        tr.appendChild(providerCell);

        var statusCell = element('td');
        statusCell.setAttribute('data-label', String(root.getAttribute('data-label-status') || ''));
        var badge = element('span', 'badge-nv ' + (active ? 'ok' : 'warn'), active
            ? String(root.getAttribute('data-label-active') || '')
            : String(root.getAttribute('data-label-inactive') || ''));
        badge.setAttribute('data-method-status', '');
        statusCell.appendChild(badge);
        tr.appendChild(statusCell);

        var orderCell = element('td', '', String(parseInt(item.sort_order, 10) || 0));
        orderCell.setAttribute('data-label', String(root.getAttribute('data-label-order') || ''));
        orderCell.setAttribute('dir', 'ltr');
        tr.appendChild(orderCell);

        var actionsCell = element('td');
        actionsCell.setAttribute('data-label', String(root.getAttribute('data-label-actions') || ''));

        if (canManage) {
            var actions = element('div', 'admin-row-actions');
            var edit = element('button', 'btn btn-ghost btn-sm', String(root.getAttribute('data-label-edit') || ''));
            edit.type = 'button';
            edit.setAttribute('data-action', 'payment-method-edit');
            edit.setAttribute('data-id', String(id));
            actions.appendChild(edit);

            var toggle = element('button', 'btn btn-ghost btn-sm', active
                ? String(root.getAttribute('data-label-deactivate') || '')
                : String(root.getAttribute('data-label-activate') || ''));
            toggle.type = 'button';
            toggle.setAttribute('data-action', 'payment-method-toggle');
            toggle.setAttribute('data-id', String(id));
            toggle.setAttribute('data-active', active ? '0' : '1');
            actions.appendChild(toggle);

            actionsCell.appendChild(actions);
        }

        tr.appendChild(actionsCell);

        return tr;
    }

    function render(items) {
        var list = Array.isArray(items) ? items : [];

        if (rows) {
            rows.textContent = '';
            list.forEach(function (item) {
                rows.appendChild(rowFor(item));
            });
        }

        if (tableWrap) {
            tableWrap.hidden = list.length === 0;
        }

        if (empty) {
            empty.hidden = list.length > 0;
        }
    }

    function load() {
        if (listXhr) {
            listXhr.abort();
        }

        var seq = ++listSeq;

        var xhr = new XMLHttpRequest();
        listXhr = xhr;
        xhr.open('GET', endpoint, true);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4 || seq !== listSeq) {
                return;
            }

            var payload = null;

            try {
                payload = JSON.parse(xhr.responseText);
            } catch (e) {
                payload = null;
            }

            if (xhr.status === 200 && payload && payload.ok === true && payload.data) {
                render(payload.data.items);
                return;
            }

            showFlash((payload && payload.error && payload.error.message) || labelError, 'error');
        };

        xhr.send();
    }

    function closeDialog() {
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
    }

    function field(name) {
        return form ? form.querySelector('[data-method-field="' + name + '"]') : null;
    }

    function setField(name, value) {
        var node = field(name);

        if (!node) {
            return;
        }

        if (node.type === 'checkbox') {
            node.checked = value === true || value === 1 || value === '1';
            return;
        }

        node.value = value === null || value === undefined ? '' : String(value);
    }

    function resetForm() {
        if (!form) {
            return;
        }

        form.reset();
        clearErrors();
        setField('id', '0');
        setField('is_active', true);
        setField('sort_order', '0');
        setField('provider', 'manual');
        setFeedback(feedback, '');
        editingId = 0;

        if (dialogTitle) {
            dialogTitle.textContent = labelCreateTitle;
        }
    }

    function openCreate() {
        resetForm();
        openDialog();

        var name = field('name_ar');

        if (name) {
            name.focus();
        }
    }

    function openEdit(id) {
        if (!form) {
            return;
        }

        resetForm();
        editingId = id;
        setField('id', String(id));

        if (dialogTitle) {
            dialogTitle.textContent = labelEditTitle;
        }

        openDialog();

        if (detailXhr) {
            detailXhr.abort();
        }

        var seq = ++detailSeq;

        var xhr = new XMLHttpRequest();
        detailXhr = xhr;
        xhr.open('GET', baseUrl + '/' + encodeURIComponent(id) + '/data', true);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4 || seq !== detailSeq) {
                return;
            }

            var payload = null;

            try {
                payload = JSON.parse(xhr.responseText);
            } catch (e) {
                payload = null;
            }

            if (xhr.status !== 200 || !payload || payload.ok !== true || !payload.data) {
                setFeedback(feedback, (payload && payload.error && payload.error.message) || labelError);
                return;
            }

            var method = payload.data.method || {};

            setField('name_ar', method.name_ar);
            setField('slug', method.slug);
            setField('instructions_ar', method.instructions_ar);
            setField('details_ar', method.details_ar);
            setField('sort_order', method.sort_order);
            setField('is_active', method.is_active === true);
            setField('provider', method.provider || 'manual');
        };

        xhr.send();
    }

    function setBusy(value) {
        busy = value;

        if (submit) {
            submit.disabled = value;
            submit.textContent = value ? labelSaving : submitLabel;
        }
    }

    function submitForm() {
        if (!form || busy) {
            return;
        }

        clearErrors();
        setFeedback(feedback, '');
        setBusy(true);

        var body = new FormData(form);
        var active = field('is_active');

        body.delete('is_active');
        body.append('is_active', active && active.checked ? '1' : '0');
        body.append('_token', csrf);

        var url = editingId > 0 ? baseUrl + '/' + encodeURIComponent(editingId) : baseUrl;

        fetch(url, {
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
                setBusy(false);

                var payload = result.payload || {};

                if ((result.status === 200 || result.status === 201) && payload.ok === true) {
                    closeDialog();
                    showFlash(
                        editingId > 0 ? labelUpdated : labelCreated,
                        'ok'
                    );
                    load();
                    return;
                }

                if (result.status === 422) {
                    var error = payload.error || {};
                    showErrors(error.fields || {});
                    setFeedback(feedback, error.message || '');
                    return;
                }

                if (result.status === 409 || result.status === 403 || result.status === 404) {
                    setFeedback(feedback, (payload.error && payload.error.message) || labelError);
                    load();
                    return;
                }

                setFeedback(feedback, labelUncertain);
                load();
            })
            .catch(function () {
                setBusy(false);
                setFeedback(feedback, labelUncertain);
                load();
            });
    }

    function toggle(id, active) {
        if (busy) {
            return;
        }

        setBusy(true);

        var body = new FormData();
        body.append('_token', csrf);
        body.append('active', active ? '1' : '0');

        fetch(baseUrl + '/' + encodeURIComponent(id) + '/toggle', {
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
                setBusy(false);

                var payload = result.payload || {};

                if (result.status === 200 && payload.ok === true) {
                    showFlash(labelUpdated, 'ok');
                    load();
                    return;
                }

                if (result.status === 409 || result.status === 403 || result.status === 404) {
                    showFlash((payload.error && payload.error.message) || labelError, 'error');
                    load();
                    return;
                }

                showFlash(labelUncertain, 'error');
                load();
            })
            .catch(function () {
                setBusy(false);
                showFlash(labelUncertain, 'error');
                load();
            });
    }

    root.addEventListener('click', function (event) {
        var button = event.target.closest('[data-action]');

        if (!button) {
            return;
        }

        var action = button.getAttribute('data-action');
        var id = parseInt(button.getAttribute('data-id') || '0', 10) || 0;

        if (action === 'payment-method-create' && canManage) {
            openCreate();
        } else if (action === 'payment-method-edit' && canManage && id > 0) {
            openEdit(id);
        } else if (action === 'payment-method-toggle' && canManage && id > 0) {
            toggle(id, button.getAttribute('data-active') === '1');
        } else if (action === 'payment-method-close') {
            closeDialog();
        }
    });

    // The "add method" button sits in the page header, outside the list root.
    var createButton = document.querySelector('[data-action="payment-method-create"]');

    if (createButton && canManage) {
        createButton.addEventListener('click', function () {
            openCreate();
        });
    }

    if (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            submitForm();
        });
    }

    load();
})();
