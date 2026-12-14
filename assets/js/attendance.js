(function () {
    'use strict';

    function pad(n) { return n < 10 ? '0' + n : String(n); }

    function isoToDisplay(iso) {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(iso || '')) return '';
        var parts = iso.split('-');
        return parts[2] + '/' + parts[1] + '/' + parts[0];
    }

    function displayToIso(value) {
        var v = String(value || '').trim();
        if (v === '') return '';
        var m = v.match(/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{2,4})$/);
        if (!m) return null;
        var d = parseInt(m[1], 10);
        var mo = parseInt(m[2], 10);
        var y = parseInt(m[3], 10);
        if (y < 100) y += 2000;
        if (y < 1900 || y > 2200 || mo < 1 || mo > 12 || d < 1 || d > 31) return null;
        var dt = new Date(Date.UTC(y, mo - 1, d));
        if (dt.getUTCFullYear() !== y || dt.getUTCMonth() !== mo - 1 || dt.getUTCDate() !== d) return null;
        return y + '-' + pad(mo) + '-' + pad(d);
    }

    function initDateField(textInput) {
        var key = textInput.getAttribute('data-nv-date');
        var hidden = document.querySelector('[data-nv-date-iso="' + key + '"]');
        if (!hidden) return;
        if (!textInput.value && hidden.value) {
            textInput.value = isoToDisplay(hidden.value);
        }
        function sync(strict) {
            var iso = displayToIso(textInput.value);
            if (iso === null) {
                if (strict) {
                    textInput.setCustomValidity('dd/mm/yyyy');
                    textInput.reportValidity();
                    return false;
                }
                return true;
            }
            textInput.setCustomValidity('');
            hidden.value = iso;
            return true;
        }
        textInput.addEventListener('blur', function () {
            var iso = displayToIso(textInput.value);
            if (iso) {
                textInput.value = isoToDisplay(iso);
                hidden.value = iso;
                textInput.setCustomValidity('');
            }
        });
        textInput.addEventListener('input', function () {
            textInput.setCustomValidity('');
            sync(false);
        });
        var form = textInput.closest('form');
        if (form) {
            form.addEventListener('submit', function (event) {
                if (!sync(true)) {
                    event.preventDefault();
                    textInput.focus();
                }
            });
        }
    }

    document.querySelectorAll('[data-nv-date]').forEach(initDateField);

    var form = document.querySelector('[data-attendance-form]');
    if (form) {
        var rows = Array.prototype.slice.call(form.querySelectorAll('[data-student-row]'));
        var stateEls = Array.prototype.slice.call(form.querySelectorAll('[data-attendance-state], [data-attendance-state-bottom]'));
        var saveButtons = Array.prototype.slice.call(form.querySelectorAll('button[type="submit"]'));
        var stateLabels = {
            saved: 'كل التغييرات محفوظة',
            dirty: 'توجد تغييرات غير محفوظة',
            saving: 'جارٍ الحفظ...'
        };
        var dirty = false;

        function snapshot() {
            return rows.map(function (row) {
                var sel = row.querySelector('[data-attendance-status]');
                var note = row.querySelector('[data-attendance-note]');
                return (sel ? sel.value : '') + '|' + (note ? note.value : '');
            }).join('\n');
        }
        var baseline = snapshot();

        function updateStats() {
            var counts = { present: 0, absent: 0, late: 0, excused: 0, unrecorded: 0 };
            rows.forEach(function (row) {
                var sel = row.querySelector('[data-attendance-status]');
                var v = sel ? sel.value : '';
                if (counts.hasOwnProperty(v)) counts[v]++; else counts.unrecorded++;
            });
            Object.keys(counts).forEach(function (key) {
                var el = document.querySelector('[data-stat="' + key + '"]');
                if (el) el.textContent = String(counts[key]);
            });
        }

        function setState(state) {
            stateEls.forEach(function (el) {
                el.textContent = stateLabels[state] || '';
                el.classList.toggle('is-dirty', state === 'dirty');
                el.classList.toggle('is-saving', state === 'saving');
            });
        }

        function markDirty() {
            dirty = snapshot() !== baseline;
            setState(dirty ? 'dirty' : 'saved');
            updateStats();
        }

        form.addEventListener('change', markDirty);
        form.addEventListener('input', markDirty);

        form.querySelectorAll('[data-attendance-bulk]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var value = btn.getAttribute('data-attendance-bulk');
                if (value === 'clear') value = '';
                rows.forEach(function (row) {
                    var sel = row.querySelector('[data-attendance-status]');
                    if (sel) sel.value = value;
                });
                markDirty();
            });
        });

        form.addEventListener('submit', function (event) {
            if (!form.checkValidity()) {
                event.preventDefault();
                form.reportValidity();
                return;
            }
            rows.forEach(function (row) {
                var note = row.querySelector('[data-attendance-note]');
                if (note) note.value = note.value.trim();
            });
            saveButtons.forEach(function (btn) { btn.disabled = true; });
            dirty = false;
            setState('saving');
            baseline = snapshot();
            setTimeout(function () { setState('saved'); }, 1200);
        });

        window.addEventListener('beforeunload', function (event) {
            if (dirty) {
                event.preventDefault();
                event.returnValue = '';
            }
        });

        updateStats();
    }
})();
