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
        });
        document.querySelectorAll('[data-assign-student-form]').forEach(bindFileInput);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
