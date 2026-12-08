(function () {
    'use strict';

    var button = document.querySelector('[data-certificate-print]');

    if (button) {
        button.addEventListener('click', function () {
            window.print();
        });
    }

    if (document.body.getAttribute('data-auto-print') !== '1') {
        return;
    }

    function trigger() {
        window.setTimeout(function () {
            window.print();
        }, 250);
    }

    if (document.fonts && document.fonts.ready && typeof document.fonts.ready.then === 'function') {
        document.fonts.ready.then(trigger, trigger);
    } else {
        window.addEventListener('load', trigger);
    }
})();
