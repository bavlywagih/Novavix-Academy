(function () {
    'use strict';

    function ready(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn);
        } else {
            fn();
        }
    }

    function questionFormUpdate(form) {
        var typeSelect = form.querySelector('[data-quiz-type]');
        if (!typeSelect) { return; }
        var type = typeSelect.value;
        var tf = form.querySelector('[data-quiz-tf]');
        var choices = form.querySelector('[data-quiz-choices]');
        var singleHint = form.querySelector('[data-quiz-single-hint]');
        var multiHint = form.querySelector('[data-quiz-multiple-hint]');
        if (tf) { tf.hidden = type !== 'true_false'; }
        if (choices) { choices.hidden = type === 'true_false'; }
        if (singleHint) { singleHint.hidden = type !== 'single'; }
        if (multiHint) { multiHint.hidden = type !== 'multiple'; }
        if (type === 'single') {
            var checked = form.querySelectorAll('[data-quiz-correct]:checked');
            for (var i = 1; i < checked.length; i++) {
                checked[i].checked = false;
            }
        }
    }

    function initQuestionForms() {
        var forms = document.querySelectorAll('[data-quiz-question-form]');
        Array.prototype.forEach.call(forms, function (form) {
            questionFormUpdate(form);
            var typeSelect = form.querySelector('[data-quiz-type]');
            if (typeSelect) {
                typeSelect.addEventListener('change', function () { questionFormUpdate(form); });
            }
            form.addEventListener('change', function (event) {
                var target = event.target;
                if (target && target.matches && target.matches('[data-quiz-correct]')) {
                    var type = typeSelect ? typeSelect.value : 'single';
                    if (type === 'single' && target.checked) {
                        var boxes = form.querySelectorAll('[data-quiz-correct]');
                        Array.prototype.forEach.call(boxes, function (box) {
                            if (box !== target) { box.checked = false; }
                        });
                    }
                }
            });
            var addBtn = form.querySelector('[data-add-option]');
            var wrap = form.querySelector('[data-quiz-options]');
            if (addBtn && wrap) {
                addBtn.addEventListener('click', function () {
                    var rows = wrap.querySelectorAll('[data-quiz-option]');
                    if (rows.length >= 6) {
                        addBtn.hidden = true;
                        return;
                    }
                    var next = parseInt(wrap.getAttribute('data-next-slot') || String(rows.length), 10);
                    if (!isFinite(next) || next < 0) { next = rows.length; }
                    var sampleInput = wrap.querySelector('input[type="text"]');
                    var placeholder = sampleInput ? sampleInput.getAttribute('placeholder') || '' : '';
                    var sampleLabel = wrap.querySelector('.quiz-option-correct span');
                    var correctLabel = sampleLabel ? sampleLabel.textContent || '' : '';

                    var row = document.createElement('div');
                    row.className = 'quiz-option-row';
                    row.setAttribute('data-quiz-option', '');

                    var input = document.createElement('input');
                    input.type = 'text';
                    input.name = 'options[' + next + ']';
                    input.maxLength = 500;
                    input.placeholder = placeholder;
                    input.setAttribute('aria-label', placeholder + ' ' + (next + 1));

                    var label = document.createElement('label');
                    label.className = 'check-nv quiz-option-correct';
                    var check = document.createElement('input');
                    check.type = 'checkbox';
                    check.name = 'correct[]';
                    check.value = String(next);
                    check.setAttribute('data-quiz-correct', '');
                    var span = document.createElement('span');
                    span.textContent = correctLabel;
                    label.appendChild(check);
                    label.appendChild(span);
                    row.appendChild(input);
                    row.appendChild(label);
                    wrap.appendChild(row);
                    wrap.setAttribute('data-next-slot', String(next + 1));
                    if (wrap.querySelectorAll('[data-quiz-option]').length >= 6) {
                        addBtn.hidden = true;
                    }
                    input.focus();
                });
            }
        });
    }

    function initAttemptTimer() {
        var timer = document.querySelector('[data-quiz-timer]');
        var form = document.querySelector('[data-quiz-attempt-form]');
        if (!timer || !form) { return; }
        var deadline = parseInt(timer.getAttribute('data-deadline-ts') || '', 10);
        if (!isFinite(deadline)) {
            timer.hidden = true;
            return;
        }
        var valueEl = timer.querySelector('[data-quiz-timer-value]');
        var submitted = false;
        function tick() {
            var remaining = deadline - Math.floor(Date.now() / 1000);
            if (remaining <= 0) {
                if (valueEl) { valueEl.textContent = '00:00'; }
                timer.classList.add('is-low');
                if (!submitted) {
                    submitted = true;
                    form.removeAttribute('data-confirm');
                    if (typeof form.requestSubmit === 'function') {
                        form.requestSubmit();
                    } else {
                        form.submit();
                    }
                }
                return;
            }
            var minutes = Math.floor(remaining / 60);
            var seconds = remaining % 60;
            if (valueEl) {
                valueEl.textContent = (minutes < 10 ? '0' : '') + minutes + ':' + (seconds < 10 ? '0' : '') + seconds;
            }
            timer.classList.toggle('is-low', remaining <= 60);
            window.setTimeout(tick, 500);
        }
        timer.hidden = false;
        tick();
    }

    ready(function () {
        initQuestionForms();
        initAttemptTimer();
    });
})();
