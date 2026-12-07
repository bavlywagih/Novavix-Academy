(function () {
    'use strict';

    var root = document.querySelector('#admin-categories');

    if (!root) {
        return;
    }

    var endpoint = root.getAttribute('data-endpoint') || '';
    var baseUrl = root.getAttribute('data-base-url') || '';
    var canManage = root.getAttribute('data-can-manage') === '1';
    var tokenField = document.querySelector('#admin-categories-csrf');
    var token = tokenField ? tokenField.value : '';
    var flash = document.querySelector('#admin-categories-flash');
    var dialog = document.querySelector('#admin-category-dialog');
    var form = document.querySelector('#admin-category-form');
    var tbody = document.querySelector('#admin-categories-rows');
    var tableWrap = document.querySelector('#admin-categories-table-wrap');
    var emptyBox = document.querySelector('#admin-categories-empty');
    var dialogTitle = dialog ? dialog.querySelector('[data-category-dialog-title]') : null;
    var submitButton = form ? form.querySelector('[data-category-submit]') : null;
    var feedback = form ? form.querySelector('[data-category-feedback]') : null;
    var idField = form ? form.querySelector('[name="id"]') : null;
    var createOpen = document.querySelector('#admin-category-create-open');

    if (!endpoint || !baseUrl || !form || !tbody) {
        return;
    }

    var labelSaved = root.getAttribute('data-label-saved') || '';
    var labelDeleted = root.getAttribute('data-label-deleted') || '';
    var labelError = root.getAttribute('data-label-error') || '';
    var labelUncertain = root.getAttribute('data-label-uncertain') || '';
    var labelDeleteConfirm = root.getAttribute('data-label-delete-confirm') || '';
    var labelActive = root.getAttribute('data-label-active') || '';
    var labelInactive = root.getAttribute('data-label-inactive') || '';
    var labelCreateTitle = root.getAttribute('data-label-create-title') || '';
    var labelEditTitle = root.getAttribute('data-label-edit-title') || '';
    var labelCreateSubmit = root.getAttribute('data-label-create-submit') || '';
    var labelEditSubmit = root.getAttribute('data-label-edit-submit') || '';

    function setFlash(message, tone) {
        if (!flash) {
            return;
        }

        flash.hidden = message === '';
        flash.textContent = message;
        flash.className = 'alert-nv admin-courses-flash ' + (tone || 'ok');
    }

    function clearFieldErrors() {
        form.querySelectorAll('[data-error-for]').forEach(function (node) {
            node.hidden = true;
            node.textContent = '';
        });
    }

    function showFieldErrors(fields) {
        Object.keys(fields || {}).forEach(function (name) {
            var node = form.querySelector('[data-error-for="' + name + '"]');

            if (node) {
                node.textContent = fields[name];
                node.hidden = false;
            }
        });
    }

    function setFeedback(message, tone) {
        if (!feedback) {
            return;
        }

        if (message === '') {
            feedback.hidden = true;
            feedback.textContent = '';
            return;
        }

        feedback.hidden = false;
        feedback.textContent = message;
        feedback.className = 'alert-nv ' + (tone || 'error');
    }

    function field(name) {
        return form.querySelector('[data-category-field="' + name + '"]');
    }

    function fillForm(data) {
        clearFieldErrors();
        setFeedback('');

        ['title_ar', 'title_en', 'slug', 'description_ar', 'description_en'].forEach(function (name) {
            var input = field(name);
            if (input) {
                input.value = data[name] || '';
            }
        });

        var icon = field('icon');
        if (icon && data.icon) {
            icon.value = data.icon;
        }

        var sort = field('sort_order');
        if (sort) {
            sort.value = data.sort_order === undefined ? '0' : String(data.sort_order);
        }

        var active = field('is_active');
        if (active) {
            active.checked = data.is_active === 1 || data.is_active === true || data.is_active === '1';
        }
    }

    function openDialog(data, id) {
        if (!dialog) {
            return;
        }

        fillForm(data || { is_active: 1, sort_order: 0, icon: 'spark' });

        if (idField) {
            idField.value = id ? String(id) : '';
        }

        if (dialogTitle) {
            dialogTitle.textContent = id ? labelEditTitle : labelCreateTitle;
        }

        if (submitButton) {
            submitButton.textContent = id ? labelEditSubmit : labelCreateSubmit;
        }

        if (dialog.showModal) {
            dialog.showModal();
        } else {
            dialog.setAttribute('open', 'open');
        }
    }

    function closeDialog() {
        if (dialog && dialog.close) {
            dialog.close();
        }
    }

    function readRow(row) {
        return {
            title_ar: row.getAttribute('data-title-ar') || '',
            title_en: row.getAttribute('data-title-en') || '',
            slug: row.getAttribute('data-slug') || '',
            description_ar: row.getAttribute('data-description-ar') || '',
            description_en: row.getAttribute('data-description-en') || '',
            icon: row.getAttribute('data-icon') || 'spark',
            sort_order: parseInt(row.getAttribute('data-sort-order') || '0', 10) || 0,
            is_active: row.getAttribute('data-is-active') === '1'
        };
    }

    function cell(text, label) {
        var td = document.createElement('td');
        td.setAttribute('data-label', label);
        td.textContent = text;

        return td;
    }

    function renderRow(item) {
        var row = document.createElement('tr');
        row.className = 'admin-course-row';
        row.setAttribute('data-category-id', String(item.id));
        row.setAttribute('data-title-ar', item.title_ar || '');
        row.setAttribute('data-title-en', item.title_en || '');
        row.setAttribute('data-slug', item.slug || '');
        row.setAttribute('data-description-ar', item.description_ar || '');
        row.setAttribute('data-description-en', item.description_en || '');
        row.setAttribute('data-icon', item.icon || 'spark');
        row.setAttribute('data-sort-order', String(item.sort_order || 0));
        row.setAttribute('data-is-active', item.is_active ? '1' : '0');

        row.appendChild(cell(item.title || item.title_ar || '', root.getAttribute('data-label-title') || ''));
        row.appendChild(cell(item.slug || '', root.getAttribute('data-label-slug') || ''));
        row.appendChild(cell(String(item.courses_count || 0), root.getAttribute('data-label-count') || ''));
        row.appendChild(cell(item.is_active ? labelActive : labelInactive, root.getAttribute('data-label-status') || ''));
        row.appendChild(cell(String(item.sort_order || 0), root.getAttribute('data-label-sort') || ''));

        if (canManage) {
            var actions = document.createElement('td');
            var wrap = document.createElement('div');
            wrap.className = 'admin-course-actions';

            var edit = document.createElement('button');
            edit.type = 'button';
            edit.className = 'btn btn-ghost admin-course-action';
            edit.setAttribute('data-action', 'edit');
            edit.setAttribute('data-category-id', String(item.id));
            edit.textContent = root.getAttribute('data-label-edit') || '';

            var remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'btn btn-ghost admin-course-action';
            remove.setAttribute('data-action', 'delete');
            remove.setAttribute('data-category-id', String(item.id));
            remove.textContent = root.getAttribute('data-label-delete') || '';

            wrap.appendChild(edit);
            wrap.appendChild(remove);
            actions.appendChild(wrap);
            row.appendChild(actions);
        }

        return row;
    }

    function refetch() {
        if (typeof fetch !== 'function') {
            return;
        }

        fetch(endpoint, {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        })
            .then(function (response) { return response.json(); })
            .then(function (payload) {
                if (!payload || payload.ok !== true || !payload.data || !Array.isArray(payload.data.items)) {
                    return;
                }

                while (tbody.firstChild) {
                    tbody.removeChild(tbody.firstChild);
                }

                payload.data.items.forEach(function (item) {
                    tbody.appendChild(renderRow(item));
                });

                var hasRows = payload.data.items.length > 0;
                if (tableWrap) {
                    tableWrap.hidden = !hasRows;
                }
                if (emptyBox) {
                    emptyBox.hidden = hasRows;
                }
            })
            .catch(function () {
                setFlash(labelError, 'error');
            });
    }

    function submit(event) {
        event.preventDefault();

        clearFieldErrors();
        setFeedback('');

        var id = idField ? idField.value : '';
        var url = id ? baseUrl + '/' + encodeURIComponent(id) : baseUrl;
        var data = new FormData(form);
        data.set('_token', token);

        if (!data.has('is_active')) {
            data.set('is_active', '0');
        }

        if (submitButton) {
            submitButton.disabled = true;
        }

        fetch(url, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-Token': token
            },
            credentials: 'same-origin',
            body: data
        })
            .then(function (response) {
                return response.json().catch(function () {
                    throw new Error('invalid_json');
                }).then(function (payload) {
                    return { status: response.status, payload: payload };
                });
            })
            .then(function (result) {
                var payload = result.payload;

                if (!payload || payload.ok !== true) {
                    if (payload && payload.error && payload.error.fields) {
                        showFieldErrors(payload.error.fields);
                    }

                    setFeedback(payload && payload.error && payload.error.message ? payload.error.message : labelError, 'error');
                    return;
                }

                closeDialog();
                setFlash(payload.message || labelSaved, 'ok');
                refetch();
            })
            .catch(function (error) {
                setFeedback(error && error.message === 'invalid_json' ? labelUncertain : labelUncertain, 'error');
                refetch();
            })
            .finally(function () {
                if (submitButton) {
                    submitButton.disabled = false;
                }
            });
    }

    function remove(id) {
        if (!window.confirm(labelDeleteConfirm)) {
            return;
        }

        fetch(baseUrl + '/' + encodeURIComponent(id) + '/delete', {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-Token': token
            },
            credentials: 'same-origin',
            body: (function () {
                var body = new FormData();
                body.set('_token', token);
                return body;
            })()
        })
            .then(function (response) { return response.json(); })
            .then(function (payload) {
                if (!payload || payload.ok !== true) {
                    setFlash(payload && payload.error && payload.error.message ? payload.error.message : labelError, 'error');
                    return;
                }

                setFlash(payload.message || labelDeleted, 'ok');
                refetch();
            })
            .catch(function () {
                setFlash(labelUncertain, 'error');
                refetch();
            });
    }

    form.addEventListener('submit', submit);

    if (createOpen) {
        createOpen.addEventListener('click', function () {
            openDialog(null, 0);
        });
    }

    form.querySelectorAll('[data-action="close-category"]').forEach(function (button) {
        button.addEventListener('click', closeDialog);
    });

    root.addEventListener('click', function (event) {
        var action = event.target.closest ? event.target.closest('[data-action]') : null;

        if (!action) {
            return;
        }

        var name = action.getAttribute('data-action');
        var id = action.getAttribute('data-category-id');

        if (name === 'edit' && id) {
            var row = root.querySelector('tr[data-category-id="' + id + '"]');

            if (row) {
                openDialog(readRow(row), id);
            }
        } else if (name === 'delete' && id) {
            remove(id);
        }
    });

    refetch();
})();
