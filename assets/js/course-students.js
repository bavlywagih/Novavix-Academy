/* Phase 22 course student management: print buttons and progressive filter
   submission. No data is trusted or rendered from localStorage. */

(function () {
    'use strict';

    var printButtons = document.querySelectorAll('[data-cs-print]');

    for (var i = 0; i < printButtons.length; i += 1) {
        printButtons[i].addEventListener('click', function () {
            window.print();
        });
    }

    var form = document.querySelector('[data-cs-filters]');

    if (!form) {
        return;
    }

    var search = form.querySelector('#cs-q');
    var timer = null;

    function submitForm() {
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
            return;
        }

        form.submit();
    }

    var selects = form.querySelectorAll('select');

    for (var j = 0; j < selects.length; j += 1) {
        selects[j].addEventListener('change', submitForm);
    }

    var numbers = form.querySelectorAll('input[type="number"]');

    for (var k = 0; k < numbers.length; k += 1) {
        numbers[k].addEventListener('change', submitForm);
    }

    if (search) {
        search.addEventListener('input', function () {
            window.clearTimeout(timer);
            timer = window.setTimeout(submitForm, 450);
        });
    }
}());
