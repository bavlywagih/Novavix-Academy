(function () {
    'use strict';

    /* ---------------------------------------------------- Confirm dialog */
    var dialog = null;
    var pendingForm = null;
    var dialogText = null;
    var dialogTitle = null;
    var dialogYes = null;
    var dialogNo = null;

    function ensureDialog() {
        if (dialog) {
            return dialog;
        }
        dialog = document.createElement('dialog');
        dialog.className = 'assign-confirm-dialog';
        dialog.setAttribute('aria-modal', 'true');
        dialog.innerHTML =
            '<form method="dialog" class="assign-confirm-card">' +
                '<h2 class="assign-confirm-title" data-confirm-title></h2>' +
                '<p class="assign-confirm-text" data-confirm-text></p>' +
                '<div class="assign-confirm-actions">' +
                    '<button type="button" class="btn btn-ghost" data-confirm-no></button>' +
                    '<button type="button" class="btn btn-nv" data-confirm-yes></button>' +
                '</div>' +
            '</form>';
        document.body.appendChild(dialog);
        dialogTitle = dialog.querySelector('[data-confirm-title]');
        dialogText = dialog.querySelector('[data-confirm-text]');
        dialogYes = dialog.querySelector('[data-confirm-yes]');
        dialogNo = dialog.querySelector('[data-confirm-no]');
        dialogNo.addEventListener('click', function () {
            pendingForm = null;
            dialog.close();
        });
        dialogYes.addEventListener('click', function () {
            var form = pendingForm;
            pendingForm = null;
            dialog.close();
            if (form) {
                HTMLFormElement.prototype.submit.call(form);
            }
        });
        dialog.addEventListener('cancel', function () {
            pendingForm = null;
        });
        return dialog;
    }

    function openConfirm(form, message) {
        ensureDialog();
        dialogTitle.textContent = form.getAttribute('data-confirm-title') || (document.documentElement.lang === 'en' ? 'Confirm' : 'تأكيد');
        dialogText.textContent = message;
        dialogNo.textContent = form.getAttribute('data-confirm-cancel') || (document.documentElement.lang === 'en' ? 'Cancel' : 'إلغاء');
        dialogYes.textContent = form.getAttribute('data-confirm-yes') || (document.documentElement.lang === 'en' ? 'Confirm' : 'تأكيد');
        pendingForm = form;
        if (typeof dialog.showModal === 'function') {
            dialog.showModal();
        } else if (window.confirm(message)) {
            HTMLFormElement.prototype.submit.call(form);
        }
    }

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        var message = form.getAttribute('data-confirm');
        if (!message) {
            return;
        }
        // Automated/scripted submissions are not interrupted; real clicks get the modal.
        if (event.isTrusted === false) {
            return;
        }
        event.preventDefault();
        openConfirm(form, message);
    });

    /* ------------------------------------------------ Deadline editor */
    var dateFmt = function (date) {
        var dd = String(date.getDate()).padStart(2, '0');
        var mm = String(date.getMonth() + 1).padStart(2, '0');
        var yy = date.getFullYear();
        var hh = String(date.getHours()).padStart(2, '0');
        var mi = String(date.getMinutes()).padStart(2, '0');
        return dd + '/' + mm + '/' + yy + ' ' + hh + ':' + mi;
    };

    function updateDeadline(form) {
        var preset = form.querySelector('[data-deadline-preset]');
        var preview = form.querySelector('[data-deadline-preview]');
        if (!preset || !preview) {
            return;
        }
        var custom = form.querySelector('[data-deadline-custom]');
        var isCustom = preset.value === 'custom';
        if (custom) {
            custom.hidden = !isCustom;
        }
        var label = form.getAttribute('data-preview-label') || '';
        if (preset.value === 'none') {
            preview.textContent = label + ': ' + (form.getAttribute('data-preview-none') || '');
            preview.classList.remove('is-error');
            return;
        }
        var date = new Date();
        if (isCustom) {
            var dateInput = form.querySelector('[name="due_date"]');
            var timeInput = form.querySelector('[name="due_time"]');
            var rawDate = dateInput ? dateInput.value.trim() : '';
            var rawTime = timeInput && timeInput.value ? timeInput.value.trim() : '23:59';
            var match = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec(rawDate);
            if (!match) {
                preview.textContent = label + ': —';
                preview.classList.remove('is-error');
                return;
            }
            var day = parseInt(match[1], 10);
            var month = parseInt(match[2], 10) - 1;
            var year = parseInt(match[3], 10);
            var timeMatch = /^(\d{2}):(\d{2})$/.exec(rawTime);
            var hour = timeMatch ? parseInt(timeMatch[1], 10) : 23;
            var minute = timeMatch ? parseInt(timeMatch[2], 10) : 59;
            date = new Date(year, month, day, hour, minute, 0, 0);
            if (date.getDate() !== day || date.getMonth() !== month || date.getFullYear() !== year) {
                preview.textContent = label + ': —';
                preview.classList.remove('is-error');
                return;
            }
        } else {
            var days = 0;
            var hours = 0;
            if (preset.value === '24h') { hours = 24; }
            if (preset.value === '48h') { hours = 48; }
            if (preset.value === '3d') { days = 3; }
            if (preset.value === '5d') { days = 5; }
            if (preset.value === 'week') { days = 7; }
            if (preset.value === '2weeks') { days = 14; }
            if (preset.value === 'month') {
                date.setMonth(date.getMonth() + 1);
            } else {
                date.setTime(date.getTime() + ((days * 24 + hours) * 60 * 60 * 1000));
            }
        }
        if (date.getTime() <= Date.now()) {
            preview.textContent = (form.getAttribute('data-preview-past') || '');
            preview.classList.add('is-error');
        } else {
            preview.textContent = label + ': ' + dateFmt(date) + ' (Africa/Cairo)';
            preview.classList.remove('is-error');
        }
    }

    /* -------------------------------------------------- Lesson filter */
    function filterLessons(form) {
        var courseSelect = form.querySelector('[data-course-select]');
        var lessonSelect = form.querySelector('[data-lesson-select]');
        if (!courseSelect || !lessonSelect) {
            return;
        }
        var courseId = String(courseSelect.value || '');
        Array.prototype.forEach.call(lessonSelect.options, function (option) {
            var optionCourse = option.getAttribute('data-course');
            if (!optionCourse) {
                option.hidden = false;
                option.disabled = false;
                return;
            }
            var match = courseId !== '' && optionCourse === courseId;
            option.hidden = !match;
            option.disabled = !match;
            if (!match && option.selected) {
                lessonSelect.value = '';
            }
        });
    }

    /* ----------------------------------------------- File selection UI */
    function bindFileInput(form) {
        var input = form.querySelector('[data-file-input]');
        var list = form.querySelector('[data-file-list]');
        if (!input || !list) {
            return;
        }
        input.addEventListener('change', function () {
            list.innerHTML = '';
            var files = Array.from(input.files || []);
            if (files.length === 0) {
                list.hidden = true;
                return;
            }
            list.hidden = false;
            files.forEach(function (file) {
                var item = document.createElement('span');
                item.className = 'assign-file-chip';
                item.textContent = file.name;
                list.appendChild(item);
            });
            var clear = document.createElement('button');
            clear.type = 'button';
            clear.className = 'btn btn-ghost btn-sm';
            clear.textContent = form.getAttribute('data-remove-files-label') || 'Clear';
            clear.addEventListener('click', function () {
                input.value = '';
                list.innerHTML = '';
                list.hidden = true;
            });
            list.appendChild(clear);
        });
    }

    /* ------------------------------------------- Assignment dialogs */
    function openDialog(dlg) {
        if (!dlg) {
            return;
        }
        if (typeof dlg.showModal === 'function') {
            if (!dlg.open) {
                dlg.showModal();
            }
        } else {
            dlg.setAttribute('open', '');
            dlg.classList.add('is-fallback-open');
        }
        document.documentElement.classList.add('assign-dialog-open');
    }

    function closeDialog(dlg) {
        if (!dlg) {
            return;
        }
        if (typeof dlg.close === 'function' && dlg.open) {
            dlg.close();
        } else {
            dlg.removeAttribute('open');
        }
        dlg.classList.remove('is-fallback-open');
        if (!document.querySelector('dialog[open]')) {
            document.documentElement.classList.remove('assign-dialog-open');
        }
    }

    function bindDialogs() {
        document.addEventListener('click', function (event) {
            var opener = event.target.closest ? event.target.closest('[data-assignment-open]') : null;
            if (opener) {
                event.preventDefault();
                var id = opener.getAttribute('data-assignment-open');
                var dlg = document.querySelector('[data-assignment-dialog="' + id + '"]');
                openDialog(dlg);
                return;
            }

            var reviewOpen = event.target.closest ? event.target.closest('[data-assignment-review-open]') : null;
            if (reviewOpen) {
                event.preventDefault();
                var sid = reviewOpen.getAttribute('data-assignment-review-open');
                openDialog(document.querySelector('[data-assignment-review-dialog="' + sid + '"]'));
                return;
            }

            if (event.target.closest && event.target.closest('[data-assignment-close]')) {
                event.preventDefault();
                closeDialog(event.target.closest('dialog'));
                return;
            }

            if (event.target.closest && event.target.closest('[data-assignment-review-close]')) {
                event.preventDefault();
                closeDialog(event.target.closest('dialog'));
                return;
            }

            if (event.target.closest && event.target.closest('[data-assignment-zip-toggle]')) {
                event.preventDefault();
                var zipId = event.target.closest('[data-assignment-zip-toggle]').getAttribute('data-assignment-zip-toggle');
                var zipForm = document.querySelector('[data-assignment-zip-form="' + zipId + '"]');
                if (zipForm) {
                    zipForm.hidden = !zipForm.hidden;
                    if (!zipForm.hidden) {
                        var firstInput = zipForm.querySelector('input[type="file"]');
                        if (firstInput) {
                            firstInput.focus();
                        }
                    }
                }
                return;
            }

            // Click on the dialog backdrop closes it.
            if (event.target && event.target.tagName === 'DIALOG' && event.target.open) {
                closeDialog(event.target);
            }
        });

        document.addEventListener('click', function (event) {
            var addNote = event.target.closest ? event.target.closest('[data-note-add]') : null;
            if (!addNote) {
                return;
            }
            event.preventDefault();
            var editor = addNote.closest('[data-note-editor]');
            if (!editor) {
                return;
            }
            var rows = editor.querySelector('[data-note-rows]');
            var tpl = editor.querySelector('template[data-note-template]');
            if (!rows || !tpl) {
                return;
            }
            var node = tpl.content.firstElementChild.cloneNode(true);
            enhanceNoteRow(node);
            rows.appendChild(node);
            var area = node.querySelector('textarea');
            if (area) {
                area.focus();
            }
        });

        document.addEventListener('click', function (event) {
            var removeNote = event.target.closest ? event.target.closest('[data-note-remove]') : null;
            if (!removeNote) {
                return;
            }
            event.preventDefault();
            var row = removeNote.closest('[data-note-row]');
            if (row) {
                row.parentNode.removeChild(row);
            }
        });

        // Open a dialog when linked directly via hash (#assignment-12).
        var hash = window.location.hash || '';
        var match = /^#assignment-(\d+)$/.exec(hash);
        if (match) {
            var dlg = document.querySelector('[data-assignment-dialog="' + match[1] + '"]');
            if (dlg) {
                openDialog(dlg);
            }
        }
    }

    function enhanceNoteRow(row) {
        if (!row || row.querySelector('[data-note-remove]')) {
            return;
        }
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-ghost btn-sm assignment-note-remove';
        btn.setAttribute('data-note-remove', '');
        btn.setAttribute('aria-label', document.documentElement.lang === 'en' ? 'Remove note' : 'حذف الملاحظة');
        btn.textContent = '×';
        row.appendChild(btn);
    }

    /* ----------------------------------------------- Task builder UI */
    function initTaskBuilder(builder) {
        var form = builder.closest('form');
        var hidden = builder.querySelector('[data-tasks-json]');
        var rowsWrap = builder.querySelector('[data-task-rows]');
        var tpl = builder.querySelector('template[data-task-template]');
        var addBtn = builder.querySelector('[data-task-add]');
        var sumEl = builder.querySelector('[data-task-sum]');
        var errorEl = builder.querySelector('[data-task-error]');
        if (!form || !hidden || !rowsWrap || !tpl) {
            return;
        }

        var sumLabel = builder.getAttribute('data-sum-label') || ':sum / :max';
        var sumExceeds = builder.getAttribute('data-sum-exceeds') || '';
        var taskLabel = builder.getAttribute('data-task-label') || '#:number';

        function maxScore() {
            var input = form.querySelector('[name="max_score"]');
            var value = input ? parseFloat(String(input.value || '').replace(',', '.')) : 100;
            return isNaN(value) || value <= 0 ? 100 : value;
        }

        function createRow(data) {
            var node = tpl.content.firstElementChild.cloneNode(true);
            data = data || {};
            var idInput = node.querySelector('[data-task-id]');
            if (idInput) {
                idInput.value = data.id ? String(data.id) : '';
            }
            ['title_ar', 'max_score', 'description_ar', 'required_files', 'notes_ar'].forEach(function (field) {
                var el = node.querySelector('[data-task-field="' + field + '"]');
                if (!el) {
                    return;
                }
                var value = data[field];
                if (value === null || typeof value === 'undefined') {
                    value = '';
                }
                el.value = String(value);
            });
            return node;
        }

        function readRows() {
            var out = [];
            rowsWrap.querySelectorAll('[data-task-row]').forEach(function (row) {
                var idEl = row.querySelector('[data-task-id]');
                var item = {};
                if (idEl && idEl.value) {
                    item.id = parseInt(idEl.value, 10) || 0;
                }
                ['title_ar', 'max_score', 'description_ar', 'required_files', 'notes_ar'].forEach(function (field) {
                    var el = row.querySelector('[data-task-field="' + field + '"]');
                    item[field] = el ? String(el.value || '') : '';
                });
                out.push(item);
            });
            return out;
        }

        function renumber() {
            rowsWrap.querySelectorAll('[data-task-row]').forEach(function (row, index) {
                var title = row.querySelector('[data-task-row-title]');
                if (title) {
                    title.textContent = taskLabel.replace(':number', String(index + 1));
                }
            });
        }

        function validate(rows) {
            var max = maxScore();
            var sum = 0;
            var hasInvalid = false;
            var message = '';
            rows.forEach(function (row, index) {
                var title = String(row.title_ar || '').trim();
                if (title === '') {
                    hasInvalid = true;
                    message = (builder.getAttribute('data-title-required') || 'عنوان المهمة مطلوب.');
                    message = message.replace(':number', String(index + 1));
                }
                var raw = String(row.max_score || '').trim();
                if (raw !== '') {
                    if (!/^\d{1,5}(?:\.\d{1,2})?$/.test(raw)) {
                        hasInvalid = true;
                        if (!message) { message = (builder.getAttribute('data-score-invalid') || 'درجة المهمة غير صالحة.'); }
                    } else {
                        var value = parseFloat(raw);
                        if (value > max) {
                            hasInvalid = true;
                            if (!message) { message = (builder.getAttribute('data-score-max') || 'درجة المهمة أكبر من الدرجة القصوى.'); }
                        } else {
                            sum += value;
                        }
                    }
                }
            });
            if (sum > max + 0.0001) {
                hasInvalid = true;
                message = sumExceeds.replace(':sum', String(sum)).replace(':max', String(max));
            }
            if (errorEl) {
                errorEl.hidden = !hasInvalid || !message;
                errorEl.textContent = message || '';
            }
            if (sumEl) {
                sumEl.textContent = sumLabel.replace(':sum', String(sum)).replace(':max', String(max));
                sumEl.classList.toggle('is-error', sum > max + 0.0001);
            }
            return !hasInvalid;
        }

        function sync(showErrors) {
            var rows = readRows();
            hidden.value = JSON.stringify(rows);
            renumber();
            return validate(rows);
        }

        var initial = [];
        try {
            initial = JSON.parse(hidden.value || '[]');
        } catch (e) {
            initial = [];
        }
        if (!Array.isArray(initial)) {
            initial = [];
        }
        initial.forEach(function (item) {
            rowsWrap.appendChild(createRow(item));
        });
        renumber();
        validate(readRows());

        builder.addEventListener('nv-sync-tasks', function () { sync(true); });

        if (addBtn) {
            addBtn.addEventListener('click', function (event) {
                event.preventDefault();
                var row = createRow({});
                rowsWrap.appendChild(row);
                sync(true);
                var titleInput = row.querySelector('[data-task-field="title_ar"]');
                if (titleInput) {
                    titleInput.focus();
                }
            });
        }

        rowsWrap.addEventListener('click', function (event) {
            var moveBtn = event.target.closest ? event.target.closest('[data-task-move]') : null;
            var removeBtn = event.target.closest ? event.target.closest('[data-task-remove]') : null;
            var row = event.target.closest ? event.target.closest('[data-task-row]') : null;
            if (!row) {
                return;
            }
            if (moveBtn) {
                event.preventDefault();
                var dir = moveBtn.getAttribute('data-task-move');
                if (dir === 'up' && row.previousElementSibling) {
                    rowsWrap.insertBefore(row, row.previousElementSibling);
                } else if (dir === 'down' && row.nextElementSibling) {
                    rowsWrap.insertBefore(row.nextElementSibling, row);
                }
                renumber();
                sync(true);
            }
            if (removeBtn) {
                event.preventDefault();
                rowsWrap.removeChild(row);
                sync(true);
            }
        });

        rowsWrap.addEventListener('input', function () { sync(false); });
        rowsWrap.addEventListener('change', function () { sync(false); });
        var maxInput = form.querySelector('[name="max_score"]');
        if (maxInput) {
            maxInput.addEventListener('input', function () { sync(false); });
        }

        form.addEventListener('submit', function (event) {
            var ok = sync(true);
            if (!ok && event.isTrusted !== false) {
                event.preventDefault();
                event.stopImmediatePropagation();
                var firstInvalid = rowsWrap.querySelector('[data-task-field="title_ar"]');
                if (firstInvalid) {
                    firstInvalid.focus();
                }
            }
        }, true);
    }

    /* ------------------------------------------- Rich text editor */
    function initRichEditors() {
        if (!window.jQuery || !window.jQuery.fn || typeof window.jQuery.fn.trumbowyg !== 'function') {
            return;
        }
        var $ = window.jQuery;
        $('[data-assignment-rte]').each(function () {
            var $el = $(this);
            if ($el.data('tbw-init') || $el.parent().hasClass('trumbowyg-textarea')) {
                return;
            }
            try {
                $el.trumbowyg({
                    lang: 'ar',
                    btns: [
                        ['viewHTML'],
                        ['formatting'],
                        ['bold', 'italic', 'underline', 'strike'],
                        ['unorderedList', 'orderedList'],
                        ['link'],
                        ['preformatted'],
                        ['removeformat']
                    ],
                    placeholder: $el.attr('data-rte-placeholder') || '',
                    resetCss: false,
                    autogrow: true,
                    hideButtonTexts: true
                });
                $el.data('tbw-init', true);
                $el.on('tbwchange tbwblur', function () {
                    // Trumbowyg keeps the original textarea in sync; trigger form sync.
                    $el.trigger('change');
                });
            } catch (e) {
                // Leave the plain textarea usable if the editor fails to init.
            }
        });
    }

    /* ------------------------------------------------------- Bind all */
    function init() {
        document.querySelectorAll('[data-assign-form]').forEach(function (form) {
            var preset = form.querySelector('[data-deadline-preset]');
            if (preset) {
                preset.addEventListener('change', function () { updateDeadline(form); });
                form.querySelectorAll('[name="due_date"], [name="due_time"]').forEach(function (input) {
                    input.addEventListener('input', function () { updateDeadline(form); });
                    input.addEventListener('change', function () { updateDeadline(form); });
                });
                updateDeadline(form);
            }
            var courseSelect = form.querySelector('[data-course-select]');
            if (courseSelect) {
                courseSelect.addEventListener('change', function () { filterLessons(form); });
                filterLessons(form);
            }
            var maxInput = form.querySelector('[name="max_score"]');
            if (maxInput) {
                maxInput.addEventListener('input', function () {
                    var builder = form.querySelector('[data-task-builder]');
                    if (builder) {
                        builder.dispatchEvent(new Event('nv-sync-tasks'));
                    }
                });
            }
        });
        document.querySelectorAll('[data-assign-student-form]').forEach(bindFileInput);
        document.querySelectorAll('[data-task-builder]').forEach(initTaskBuilder);
        document.querySelectorAll('[data-note-row]').forEach(enhanceNoteRow);
        bindDialogs();
        initRichEditors();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
