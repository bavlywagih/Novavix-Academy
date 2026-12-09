(function () {
    'use strict';

    var root = document.querySelector('[data-lesson-player]');

    if (!root) {
        return;
    }

    var enrolled = root.getAttribute('data-enrolled') === '1';
    var completeUrl = root.getAttribute('data-complete-url') || '';
    var positionUrl = root.getAttribute('data-position-url') || '';
    var csrf = root.getAttribute('data-csrf') || '';
    var csrfField = root.getAttribute('data-csrf-field') || '_token';

    var initialPosition = parseInt(root.getAttribute('data-position'), 10) || 0;
    var lessonDuration = parseInt(root.getAttribute('data-duration'), 10) || 0;

    var button = root.querySelector('[data-lesson-complete]');
    var label = root.querySelector('[data-lesson-complete-label]');
    var hint = root.querySelector('[data-lesson-complete-hint]');
    var errorBox = root.querySelector('[data-lesson-error]');
    var announcer = root.querySelector('[data-lesson-announce]');

    var progressFill = root.querySelector('[data-lesson-progress-fill]');
    var progressPercent = root.querySelector('[data-lesson-progress-percent]');
    var progressCount = root.querySelector('[data-lesson-progress-count]');
    var progressBar = root.querySelector('.lesson-progress .student-progress');

    var busy = false;
    var lastSaved = -1;
    var lastSavedAt = 0;
    var lastKnown = 0;

    function announce(message) {
        if (announcer && message) {
            announcer.textContent = message;
        }
    }

    function showError() {
        if (errorBox) {
            errorBox.hidden = false;
        }
    }

    function hideError() {
        if (errorBox) {
            errorBox.hidden = true;
        }
    }

    function updateProgress(progress) {
        if (!progress) {
            return;
        }

        var percent = Math.max(0, Math.min(100, parseInt(progress.percent, 10) || 0));
        var completed = parseInt(progress.completed, 10) || 0;
        var total = parseInt(progress.total, 10) || 0;

        if (progressFill) {
            progressFill.style.width = percent + '%';
        }

        if (progressPercent) {
            progressPercent.textContent = String(percent);
        }

        if (progressBar) {
            progressBar.setAttribute('aria-valuenow', String(percent));
        }

        if (progressCount) {
            var template = progressCount.getAttribute('data-label-template') || '';
            progressCount.textContent = template
                .replace(':completed', String(completed))
                .replace(':total', String(total));
            progressCount.setAttribute('data-total', String(total));
        }
    }

    function applyCompleted(completed, progress) {
        root.setAttribute('data-completed', completed ? '1' : '0');

        if (button) {
            button.classList.toggle('is-completed', completed);
            button.setAttribute('aria-pressed', completed ? 'true' : 'false');
        }

        if (label) {
            label.textContent = completed
                ? (root.getAttribute('data-label-completed') || '')
                : (root.getAttribute('data-label-complete') || '');
        }

        if (hint) {
            hint.hidden = !completed;
        }

        updateProgress(progress);

        announce(completed
            ? (root.getAttribute('data-toast-completed') || '')
            : (root.getAttribute('data-toast-uncompleted') || ''));
    }

    /* Completion toggle. Failures leave the current state untouched. */
    if (button && completeUrl !== '') {
        button.addEventListener('click', function () {
            if (busy) {
                return;
            }

            var next = root.getAttribute('data-completed') !== '1';
            var body = new FormData();
            body.append(csrfField, csrf);
            body.append('completed', next ? '1' : '0');

            busy = true;
            button.setAttribute('aria-busy', 'true');
            hideError();

            fetch(completeUrl, {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
                .then(function (response) {
                    return response.json();
                })
                .then(function (payload) {
                    if (!payload || payload.ok !== true) {
                        showError();
                        return;
                    }

                    var data = payload.data || {};
                    applyCompleted(!!data.completed, data.progress);
                })
                .catch(function () {
                    showError();
                })
                .then(function () {
                    busy = false;
                    button.removeAttribute('aria-busy');
                });
        });
    }

    /* Position saving never interferes with playback. */
    function savePosition(seconds, useBeacon) {
        if (!enrolled || positionUrl === '' || typeof seconds !== 'number' || !isFinite(seconds) || seconds < 0) {
            return;
        }

        var value = Math.floor(seconds);

        if (lessonDuration > 0 && value > lessonDuration) {
            value = lessonDuration;
        }

        if (value === lastSaved) {
            return;
        }

        lastSaved = value;
        lastSavedAt = Date.now();

        var body = new FormData();
        body.append(csrfField, csrf);
        body.append('position', String(value));

        if (useBeacon && navigator.sendBeacon) {
            try {
                if (navigator.sendBeacon(positionUrl, body)) {
                    return;
                }
            } catch (e) {}
        }

        try {
            fetch(positionUrl, {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                keepalive: true,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).catch(function () {});
        } catch (e) {}
    }

    function formatTime(value) {
        if (typeof value !== 'number' || !isFinite(value) || value < 0) {
            value = 0;
        }

        var total = Math.floor(value);
        var hours = Math.floor(total / 3600);
        var minutes = Math.floor((total % 3600) / 60);
        var seconds = total % 60;
        var mm = hours > 0 ? ('0' + minutes).slice(-2) : String(minutes);
        var ss = ('0' + seconds).slice(-2);

        return (hours > 0 ? hours + ':' : '') + mm + ':' + ss;
    }

    /* Uploaded video files. Every lesson video resumes once and reports its
       position; multiple clips share the single save slot. */
    var videos = root.querySelectorAll('video[data-lesson-video]');

    Array.prototype.forEach.call(videos, function (video, index) {
        var start = parseInt(video.getAttribute('data-start'), 10) || 0;
        var resumeTarget = index === 0 && start > 1 ? start : (start > 1 ? start : 0);

        video.addEventListener('loadedmetadata', function () {
            if (resumeTarget > 1
                && isFinite(video.duration)
                && video.duration > 2
                && resumeTarget < video.duration - 1) {
                try {
                    video.currentTime = resumeTarget;
                } catch (e) {}
            }

            resumeTarget = 0;
        });

        video.addEventListener('timeupdate', function () {
            if (video.paused || video.ended) {
                return;
            }

            lastKnown = video.currentTime;

            if (Date.now() - lastSavedAt >= 10000) {
                savePosition(video.currentTime, false);
            }
        });

        video.addEventListener('pause', function () {
            if (video.ended) {
                return;
            }

            lastKnown = video.currentTime;
            savePosition(video.currentTime, false);
        });

        video.addEventListener('ended', function () {
            lastKnown = 0;
            savePosition(0, false);
        });
    });

    /* YouTube blocks: the official embed answers the widget postMessage
       protocol because the CSP does not allow the external API script. The
       custom controls are best effort; if the player stays silent, the
       iframe is still usable on its own. */
    var SVG_OPEN = '<svg class="nv-icon" width="24" height="24" viewBox="0 0 24 24" fill="none" '
        + 'stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" '
        + 'aria-hidden="true" focusable="false">';
    var SVG_CLOSE = '</svg>';
    var ICONS = {
        play: '<path d="M8.5 5.5v13L19 12 8.5 5.5Z"/>',
        pause: '<rect x="7" y="5" width="3.4" height="14" rx="1"/><rect x="13.6" y="5" width="3.4" height="14" rx="1"/>',
        volume: '<path d="M4 9.5v5h3.5L12 18.5v-13L7.5 9.5H4Z"/><path d="M16 9.2a4 4 0 0 1 0 5.6M18.5 6.7a7.5 7.5 0 0 1 0 10.6"/>',
        mute: '<path d="M4 9.5v5h3.5L12 18.5v-13L7.5 9.5H4Z"/><path d="m16.5 9.5 4 5M20.5 9.5l-4 5"/>',
        maximize: '<path d="M8 3H3v5M16 3h5v5M21 16v5h-5M3 16v5h5"/>',
        minimize: '<path d="M8 3v5H3M16 3v5h5M21 16h-5v5M3 16h5v5"/>'
    };

    function iconMarkup(name) {
        return SVG_OPEN + (ICONS[name] || ICONS.play) + SVG_CLOSE;
    }

    var ytOrigins = [
        'https://www.youtube.com',
        'https://www.youtube-nocookie.com'
    ];

    /* Every embed URL is built on the privacy-enhanced host, so outbound
       commands can be pinned to that exact origin instead of '*'. */
    var ytEmbedOrigin = 'https://www.youtube-nocookie.com';

    function initYoutubeBlock(el) {
        var embed = el.getAttribute('data-embed') || '';

        if (embed === '') {
            return;
        }

        var start = parseInt(el.getAttribute('data-start'), 10) || 0;
        var cover = el.querySelector('[data-nv-cover]');
        var loading = el.querySelector('[data-nv-loading]');
        var iframe = el.querySelector('[data-nv-iframe]');
        var controls = el.querySelector('[data-nv-controls]');
        var toggle = el.querySelector('[data-nv-toggle]');
        var toggleIcon = el.querySelector('[data-nv-toggle-icon]');
        var seek = el.querySelector('[data-nv-seek]');
        var fill = el.querySelector('[data-nv-fill]');
        var currentLabel = el.querySelector('[data-nv-current]');
        var durationLabel = el.querySelector('[data-nv-duration]');
        var muteBtn = el.querySelector('[data-nv-mute]');
        var muteIcon = el.querySelector('[data-nv-mute-icon]');
        var volume = el.querySelector('[data-nv-volume]');
        var fullscreenBtn = el.querySelector('[data-nv-fullscreen]');
        var fullscreenIcon = el.querySelector('[data-nv-fullscreen-icon]');
        var errorEl = el.querySelector('[data-nv-error]');

        if (!iframe || !controls) {
            return;
        }

        var started = false;
        var ready = false;
        var playing = false;
        var muted = false;
        var duration = 0;
        var currentTime = 0;
        var seekSent = false;
        var pendingPlay = false;
        var lastVolume = 100;
        var readyTimer = 0;

        function label(key) {
            return el.getAttribute('data-label-' + key) || '';
        }

        function post(payload) {
            try {
                if (iframe.contentWindow) {
                    iframe.contentWindow.postMessage(JSON.stringify(payload), ytEmbedOrigin);
                }
            } catch (e) {}
        }

        function listen() {
            post({ event: 'listening', id: 'nv-lesson-player', channel: 'widget' });
        }

        function setToggleIcon(state) {
            if (toggleIcon) {
                toggleIcon.innerHTML = iconMarkup(state ? 'pause' : 'play');
            }

            if (toggle) {
                toggle.setAttribute('aria-label', state ? label('pause') : label('play'));
            }
        }

        function setMuteIcon(state) {
            if (muteIcon) {
                muteIcon.innerHTML = iconMarkup(state ? 'mute' : 'volume');
            }

            if (muteBtn) {
                muteBtn.setAttribute('aria-label', state ? label('unmute') : label('mute'));
            }
        }

        function showError() {
            if (errorEl) {
                errorEl.hidden = false;
            }

            if (loading) {
                loading.hidden = true;
            }

            if (cover) {
                cover.classList.remove('is-loading');
            }
        }

        function hideError() {
            if (errorEl) {
                errorEl.hidden = true;
            }
        }

        function markReady() {
            if (ready) {
                return;
            }

            ready = true;
            window.clearTimeout(readyTimer);

            if (loading) {
                loading.hidden = true;
            }

            if (cover) {
                cover.hidden = true;
            }

            controls.hidden = false;
            hideError();
            listen();

            if (!seekSent && start > 3 && (duration === 0 || start < duration - 2)) {
                seekSent = true;
                post({ event: 'command', func: 'seekTo', args: [Math.floor(start), true] });
            }

            if (pendingPlay) {
                pendingPlay = false;
                post({ event: 'command', func: 'playVideo', args: [] });
            }
        }

        function paint(current, total) {
            currentTime = current;
            duration = total;

            if (currentLabel) {
                currentLabel.textContent = formatTime(current);
            }

            if (durationLabel) {
                durationLabel.textContent = formatTime(total);
            }

            var percent = total > 0 ? Math.max(0, Math.min(100, (current / total) * 100)) : 0;

            if (fill) {
                fill.style.width = percent + '%';
            }

            if (seek) {
                seek.setAttribute('aria-valuenow', String(Math.round(percent)));
                seek.setAttribute('aria-valuemax', String(Math.round(total)));
                seek.setAttribute('aria-valuetext', formatTime(current) + ' / ' + formatTime(total));
            }
        }

        function activate() {
            if (started) {
                if (!errorEl || errorEl.hidden) {
                    return;
                }

                started = false;
                ready = false;

                if (iframe) {
                    iframe.removeAttribute('src');
                    iframe.hidden = true;
                }
            }

            started = true;
            hideError();

            if (loading) {
                loading.hidden = false;
            }

            if (cover) {
                cover.classList.add('is-loading');
            }

            var src = embed.indexOf('autoplay=1') === -1
                ? embed + '&autoplay=1'
                : embed;

            iframe.hidden = false;
            iframe.setAttribute('src', src);

            window.clearTimeout(readyTimer);
            readyTimer = window.setTimeout(function () {
                if (!ready) {
                    showError();
                }
            }, 15000);
        }

        if (iframe) {
            iframe.addEventListener('load', function () {
                listen();
                window.setTimeout(listen, 800);
                window.setTimeout(listen, 2400);
            });
        }

        window.addEventListener('message', function (event) {
            if (ytOrigins.indexOf(event.origin) === -1) {
                return;
            }

            if (event.source !== iframe.contentWindow) {
                return;
            }

            var data = event.data;

            if (typeof data === 'string') {
                try {
                    data = JSON.parse(data);
                } catch (e) {
                    return;
                }
            }

            if (!data || typeof data !== 'object') {
                return;
            }

            if (data.event === 'onReady' || data.event === 'initialDelivery') {
                listen();
                markReady();
            }

            if (data.event === 'onError') {
                showError();
                return;
            }

            if (data.event !== 'infoDelivery' || !data.info) {
                return;
            }

            var info = data.info;

            if (typeof info.duration === 'number' && info.duration > 0) {
                duration = info.duration;
            }

            if (typeof info.currentTime === 'number') {
                currentTime = info.currentTime;
                lastKnown = info.currentTime;
            }

            if (typeof info.currentTime === 'number' || duration > 0) {
                paint(currentTime, duration);
            }

            if (typeof info.playerState === 'number') {
                if (info.playerState === 1) {
                    playing = true;
                    markReady();
                    setToggleIcon(true);
                } else if (info.playerState === 2 || info.playerState === 0) {
                    playing = false;
                    setToggleIcon(false);

                    if (info.playerState === 2) {
                        savePosition(currentTime, false);
                    }
                }
            }

            if (typeof info.muted === 'boolean' || typeof info.muted === 'number') {
                muted = !!info.muted;
                setMuteIcon(muted);
            }

            if (typeof info.volume === 'number') {
                if (info.volume > 0) {
                    lastVolume = info.volume;
                }

                if (volume && document.activeElement !== volume) {
                    volume.value = String(Math.round(info.volume));
                }
            }

            if (playing && !document.hidden && Date.now() - lastSavedAt >= 10000) {
                savePosition(currentTime, false);
            }

            if (info.playerState === 0) {
                lastKnown = 0;
                savePosition(0, false);
            }
        });

        if (cover) {
            cover.addEventListener('click', function () {
                pendingPlay = true;
                activate();
            });
        }

        if (toggle) {
            toggle.addEventListener('click', function () {
                if (!ready && !started) {
                    pendingPlay = true;
                    activate();
                    return;
                }

                if (playing) {
                    post({ event: 'command', func: 'pauseVideo', args: [] });
                } else {
                    post({ event: 'command', func: 'playVideo', args: [] });
                }
            });
        }

        if (seek) {
            var seekToClient = function (clientX) {
                var rect = seek.getBoundingClientRect();

                if (rect.width <= 0 || duration <= 0) {
                    return;
                }

                var ratio = (clientX - rect.left) / rect.width;

                if (isRTL()) {
                    ratio = 1 - ratio;
                }

                ratio = Math.max(0, Math.min(1, ratio));
                post({ event: 'command', func: 'seekTo', args: [ratio * duration, true] });
            };

            seek.addEventListener('click', function (event) {
                if (!ready) {
                    return;
                }

                seekToClient(event.clientX);
            });

            seek.addEventListener('keydown', function (event) {
                if (duration <= 0) {
                    return;
                }

                var step = duration > 60 ? 5 : 2;

                if (event.key === 'ArrowRight') {
                    event.preventDefault();
                    post({ event: 'command', func: 'seekTo', args: [Math.min(duration, currentTime + (isRTL() ? -step : step)), true] });
                } else if (event.key === 'ArrowLeft') {
                    event.preventDefault();
                    post({ event: 'command', func: 'seekTo', args: [Math.max(0, currentTime + (isRTL() ? step : -step)), true] });
                } else if (event.key === 'Home') {
                    event.preventDefault();
                    post({ event: 'command', func: 'seekTo', args: [0, true] });
                }
            });
        }

        if (muteBtn) {
            muteBtn.addEventListener('click', function () {
                if (muted) {
                    post({ event: 'command', func: 'unMute', args: [] });
                    if (volume) {
                        volume.value = String(lastVolume || 100);
                    }
                    post({ event: 'command', func: 'setVolume', args: [lastVolume || 100] });
                } else {
                    post({ event: 'command', func: 'mute', args: [] });
                }
            });
        }

        if (volume) {
            volume.addEventListener('input', function () {
                var value = parseInt(volume.value, 10) || 0;
                lastVolume = value > 0 ? value : lastVolume;
                post({ event: 'command', func: 'setVolume', args: [value] });

                if (value > 0 && muted) {
                    post({ event: 'command', func: 'unMute', args: [] });
                }
            });
        }

        if (fullscreenBtn) {
            fullscreenBtn.addEventListener('click', function () {
                var target = el;

                if (document.fullscreenElement) {
                    if (document.exitFullscreen) {
                        document.exitFullscreen().catch(function () {});
                    }
                } else if (target.requestFullscreen) {
                    target.requestFullscreen().catch(function () {});
                }
            });
        }

        document.addEventListener('fullscreenchange', function () {
            var active = document.fullscreenElement === el;
            el.classList.toggle('is-fullscreen', active);

            if (fullscreenIcon) {
                fullscreenIcon.innerHTML = iconMarkup(active ? 'minimize' : 'maximize');
            }

            if (fullscreenBtn) {
                fullscreenBtn.setAttribute('aria-label', active ? label('exit-fullscreen') : label('fullscreen'));
            }
        });
    }

    function isRTL() {
        var direction = window.getComputedStyle(document.documentElement).direction;
        return direction === 'rtl';
    }

    Array.prototype.forEach.call(root.querySelectorAll('[data-nv-youtube]'), initYoutubeBlock);

    /* Legacy single-video lessons keep the lightweight embed bridge. */
    var legacyIframe = root.querySelector('iframe[data-youtube-player]');

    if (legacyIframe && enrolled) {
        var legacySeekSent = false;

        var legacyPost = function (payload) {
            try {
                if (legacyIframe.contentWindow) {
                    legacyIframe.contentWindow.postMessage(JSON.stringify(payload), ytEmbedOrigin);
                }
            } catch (e) {}
        };

        var legacyListen = function () {
            legacyPost({ event: 'listening', id: 'nv-lesson-player', channel: 'widget' });
        };

        legacyIframe.addEventListener('load', function () {
            legacyListen();
            window.setTimeout(legacyListen, 1200);
        });

        window.addEventListener('message', function (event) {
            if (ytOrigins.indexOf(event.origin) === -1) {
                return;
            }

            if (event.source !== legacyIframe.contentWindow) {
                return;
            }

            var data = event.data;

            if (typeof data === 'string') {
                try {
                    data = JSON.parse(data);
                } catch (e) {
                    return;
                }
            }

            if (!data || typeof data !== 'object') {
                return;
            }

            if (data.event === 'onReady' || data.event === 'initialDelivery') {
                legacyListen();
            }

            if (data.event !== 'infoDelivery' || !data.info) {
                return;
            }

            var info = data.info;

            if (typeof info.currentTime !== 'number') {
                return;
            }

            lastKnown = info.currentTime;

            if (!legacySeekSent && initialPosition > 3) {
                var end = typeof info.duration === 'number' ? info.duration : 0;

                if (end === 0 || initialPosition < end - 2) {
                    legacySeekSent = true;
                    legacyPost({
                        event: 'command',
                        func: 'seekTo',
                        args: [Math.floor(initialPosition), true]
                    });
                }
            }

            if (!document.hidden && Date.now() - lastSavedAt >= 10000) {
                savePosition(info.currentTime, false);
            }

            if (info.playerState === 0) {
                lastKnown = 0;
                savePosition(0, false);
            }
        });
    }

    /* Image lightbox for lesson image and gallery blocks. */
    var lightbox = root.querySelector('[data-lesson-lightbox]');

    if (lightbox) {
        var lightboxImg = lightbox.querySelector('[data-lightbox-img]');
        var lightboxCaption = lightbox.querySelector('[data-lightbox-caption]');
        var lightboxCount = lightbox.querySelector('[data-lightbox-count]');
        var lightboxPrev = lightbox.querySelector('[data-lightbox-prev]');
        var lightboxNext = lightbox.querySelector('[data-lightbox-next]');
        var lightboxClose = lightbox.querySelector('[data-lightbox-close]');
        var gallery = [];
        var galleryIndex = 0;

        var paintLightbox = function () {
            var item = gallery[galleryIndex];

            if (!item || !lightboxImg) {
                return;
            }

            lightboxImg.setAttribute('src', item.getAttribute('data-src') || '');
            lightboxImg.setAttribute('alt', item.getAttribute('data-caption') || '');

            if (lightboxCaption) {
                lightboxCaption.textContent = item.getAttribute('data-caption') || '';
                lightboxCaption.hidden = (item.getAttribute('data-caption') || '') === '';
            }

            if (lightboxCount) {
                lightboxCount.textContent = gallery.length > 1
                    ? (galleryIndex + 1) + ' / ' + gallery.length
                    : '';
            }

            var single = gallery.length < 2;

            if (lightboxPrev) {
                lightboxPrev.hidden = single;
            }

            if (lightboxNext) {
                lightboxNext.hidden = single;
            }
        };

        var stepLightbox = function (delta) {
            if (gallery.length < 2) {
                return;
            }

            galleryIndex = (galleryIndex + delta + gallery.length) % gallery.length;
            paintLightbox();
        };

        root.addEventListener('click', function (event) {
            var trigger = event.target.closest ? event.target.closest('[data-lesson-image]') : null;

            if (!trigger) {
                return;
            }

            var block = trigger.closest('.lesson-block-images');
            gallery = block
                ? Array.prototype.slice.call(block.querySelectorAll('[data-lesson-image]'))
                : [trigger];

            if (gallery.indexOf(trigger) === -1) {
                gallery = [trigger];
            }

            galleryIndex = gallery.indexOf(trigger);
            paintLightbox();

            if (typeof lightbox.showModal === 'function') {
                lightbox.showModal();
            } else {
                lightbox.setAttribute('open', 'open');
            }
        });

        if (lightboxClose) {
            lightboxClose.addEventListener('click', function () {
                if (typeof lightbox.close === 'function') {
                    lightbox.close();
                } else {
                    lightbox.removeAttribute('open');
                }
            });
        }

        if (lightboxPrev) {
            lightboxPrev.addEventListener('click', function () {
                stepLightbox(-1);
            });
        }

        if (lightboxNext) {
            lightboxNext.addEventListener('click', function () {
                stepLightbox(1);
            });
        }

        lightbox.addEventListener('click', function (event) {
            if (event.target === lightbox) {
                if (typeof lightbox.close === 'function') {
                    lightbox.close();
                } else {
                    lightbox.removeAttribute('open');
                }
            }
        });

        lightbox.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowRight') {
                event.preventDefault();
                stepLightbox(isRTL() ? -1 : 1);
            } else if (event.key === 'ArrowLeft') {
                event.preventDefault();
                stepLightbox(isRTL() ? 1 : -1);
            }
        });

        lightbox.addEventListener('close', function () {
            if (lightboxImg) {
                lightboxImg.setAttribute('src', '');
            }
        });
    }

    /* Save the last known position when leaving the page. */
    function flush() {
        if (!enrolled) {
            return;
        }

        var active = null;

        Array.prototype.forEach.call(videos, function (video) {
            if (video && !video.paused && !video.ended) {
                active = video;
            }
        });

        if (active) {
            savePosition(active.currentTime, true);
            return;
        }

        if (lastKnown > 0) {
            savePosition(lastKnown, true);
        }
    }

    window.addEventListener('pagehide', flush);

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') {
            flush();
        }
    });
})();
