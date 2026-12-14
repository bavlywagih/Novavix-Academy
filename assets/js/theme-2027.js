/* Phase 27 — New Year 2027 theme interactions (Vanilla JS only).
   - Navbar toggle persists per user in localStorage; once disabled it is
     never re-enabled automatically during the festive period.
   - Builds a small, bounded set of DOM light particles and code symbols in
     the hero. No canvas, no sound, no timers beyond CSS animations. */
(function () {
    'use strict';

    var root = document.documentElement;
    if (!root) {
        return;
    }

    var STORAGE_KEY = 'nv-newyear2027';

    function isOff() {
        return root.getAttribute('data-nv-ny') === 'off';
    }

    function setOff(off) {
        if (off) {
            root.setAttribute('data-nv-ny', 'off');
        } else {
            root.removeAttribute('data-nv-ny');
        }
        try {
            localStorage.setItem(STORAGE_KEY, off ? 'off' : 'on');
        } catch (e) {}
        var toggles = document.querySelectorAll('[data-ny-toggle]');
        for (var i = 0; i < toggles.length; i++) {
            toggles[i].setAttribute('aria-pressed', off ? 'false' : 'true');
        }
    }

    var toggles = document.querySelectorAll('[data-ny-toggle]');
    for (var i = 0; i < toggles.length; i++) {
        toggles[i].setAttribute('aria-pressed', isOff() ? 'false' : 'true');
        toggles[i].addEventListener('click', function () {
            setOff(!isOff());
        });
    }

    // Keep multiple open tabs in sync for the personal preference only.
    window.addEventListener('storage', function (event) {
        if (event.key === STORAGE_KEY) {
            if (event.newValue === 'off') {
                root.setAttribute('data-nv-ny', 'off');
            } else if (event.newValue === 'on') {
                root.removeAttribute('data-nv-ny');
            }
        }
    });

    if (root.getAttribute('data-nv-theme') !== 'newyear2027') {
        return;
    }

    var reduced = false;
    try {
        reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    } catch (e) {}
    if (reduced) {
        return;
    }

    var hero = document.querySelector('.home-hero');
    if (!hero || hero.querySelector('.ny-particles')) {
        return;
    }

    var width = window.innerWidth || 1280;
    var cores = (typeof navigator !== 'undefined' && navigator.hardwareConcurrency)
        ? Number(navigator.hardwareConcurrency)
        : 8;
    var lowPower = cores <= 4 || width <= 575;
    var particleCount = width <= 575 ? 5 : (lowPower ? 8 : 12);

    var wrap = document.createElement('div');
    wrap.className = 'ny-particles';
    wrap.setAttribute('aria-hidden', 'true');

    function rand(min, max) {
        return min + Math.random() * (max - min);
    }

    for (var p = 0; p < particleCount; p++) {
        var dot = document.createElement('span');
        dot.className = 'ny-particle' + (p % 3 === 0 ? ' is-sky' : '');
        var size = Math.round(rand(4, 9));
        dot.style.width = size + 'px';
        dot.style.height = size + 'px';
        dot.style.left = rand(3, 95).toFixed(2) + '%';
        dot.style.top = rand(8, 90).toFixed(2) + '%';
        dot.style.animationDuration = rand(11, 24).toFixed(1) + 's';
        dot.style.animationDelay = '-' + rand(0, 16).toFixed(1) + 's';
        wrap.appendChild(dot);
    }

    var symbols = width <= 575 ? ['{ }', '</>'] : (lowPower ? ['{ }', '</>', '★'] : ['{ }', '</>', '★', '{ }', '</>']);
    for (var s = 0; s < symbols.length; s++) {
        var sym = document.createElement('span');
        sym.className = 'ny-symbol' + (s % 2 === 1 ? ' is-sky' : '');
        sym.textContent = symbols[s];
        sym.style.fontSize = rand(18, 46).toFixed(0) + 'px';
        sym.style.left = rand(4, 90).toFixed(2) + '%';
        sym.style.top = rand(10, 84).toFixed(2) + '%';
        sym.style.animationDuration = rand(16, 30).toFixed(1) + 's';
        sym.style.animationDelay = '-' + rand(0, 20).toFixed(1) + 's';
        wrap.appendChild(sym);
    }

    hero.insertBefore(wrap, hero.firstChild);
})();
