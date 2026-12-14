(function () {
    'use strict';

    var button = document.querySelector('[data-certificate-print]');

    if (button) {
        button.addEventListener('click', function () {
            window.print();
        });
    }

    // The sheet never prints the verification URL as text; the QR is the only
    // visible pointer to the public verification page.
    if (typeof QRCode === 'function') {
        var holders = document.querySelectorAll('[data-certificate-qr]');

        for (var i = 0; i < holders.length; i++) {
            var holder = holders[i];
            var target = holder.getAttribute('data-certificate-qr');

            if (!target) {
                continue;
            }

            try {
                new QRCode(holder, {
                    text: target,
                    width: 320,
                    height: 320,
                    correctLevel: QRCode.CorrectLevel.M,
                    colorDark: '#1b2141',
                    colorLight: '#fffdf7'
                });
            } catch (error) {
                holder.hidden = true;
                continue;
            }

            // qrcodejs stores the payload in the title (a hover tooltip);
            // clearing it keeps the verification URL hidden.
            holder.removeAttribute('title');

            var image = holder.querySelector('img');

            if (image) {
                image.setAttribute('alt', '');
            }
        }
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
