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

    var watchLine = root.querySelector('[data-lesson-watch-current]');
    var watchText = root.querySelector('[data-lesson-watch-text]');
    var watchBar = root.querySelector('.lesson-watch-bar');

    var busy = false;
    var lastSaved = -1;
    var lastSavedAt = 0;
    var lastPlaybackAt = 0;
    var lastKnown = 0;
    var seekGuardUntil = 0;
    var seekTarget = null;
    var seekAt = 0;

    var courseId = parseInt(root.getAttribute('data-course-id'), 10) || 0;
    var lessonId = parseInt(root.getAttribute('data-lesson-id'), 10) || 0;
    var SETTINGS_KEY = 'novavix.player.settings.v1';
    var POSITION_PREFIX = 'novavix.player.position.v1.';
    var RATES = [0.5, 0.75, 1, 1.25, 1.5, 1.75, 2];
    var defaults = {
        speed: 1,
        autoNext: false,
        theater: false,
        focus: false,
        sidebar: true,
        volume: 100,
        muted: false,
        sections: {}
    };
    var settings = loadSettings();
    var mediaAdapters = [];
    var activeAdapter = null;
    var retryAction = null;
    var endTimer = 0;
    var endCountdown = 0;
    var endNavigating = false;

    function storageRead(key) {
        try {
            return window.localStorage.getItem(key);
        } catch (e) {
            return null;
        }
    }

    function storageWrite(key, value) {
        try {
            window.localStorage.setItem(key, value);
        } catch (e) {}
    }

    function storageRemove(key) {
        try {
            window.localStorage.removeItem(key);
        } catch (e) {}
    }

    function loadSettings() {
        var loaded = {};
        var raw = storageRead(SETTINGS_KEY);

        if (raw) {
            try {
                loaded = JSON.parse(raw) || {};
            } catch (e) {
                loaded = {};
            }
        }

        var result = {
            speed: RATES.indexOf(parseFloat(loaded.speed)) !== -1 ? parseFloat(loaded.speed) : defaults.speed,
            autoNext: loaded.autoNext === true,
            theater: loaded.theater === true,
            focus: loaded.focus === true,
            sidebar: loaded.sidebar !== false,
            volume: Math.max(0, Math.min(100, parseInt(loaded.volume, 10))),
            muted: loaded.muted === true,
            sections: loaded.sections && typeof loaded.sections === 'object' ? loaded.sections : {}
        };

        if (!isFinite(result.volume)) {
            result.volume = 100;
        }

        if (result.theater && result.focus) {
            result.theater = false;
        }

        return result;
    }

    function saveSettings() {
        try {
            storageWrite(SETTINGS_KEY, JSON.stringify(settings));
        } catch (e) {}
    }

    function positionKey(mediaKey) {
        return POSITION_PREFIX + courseId + '.' + lessonId + '.' + (mediaKey || 'lesson');
    }

    function readMediaPosition(mediaKey) {
        var raw = storageRead(positionKey(mediaKey));

        if (!raw) {
            return 0;
        }

        try {
            var data = JSON.parse(raw);
            var seconds = parseFloat(data && data.t);
            return isFinite(seconds) && seconds > 1 ? seconds : 0;
        } catch (e) {
            return 0;
        }
    }

    function saveMediaPosition(mediaKey, seconds) {
        if (typeof seconds !== 'number' || !isFinite(seconds) || seconds <= 1) {
            return;
        }

        storageWrite(positionKey(mediaKey), JSON.stringify({ t: Math.floor(seconds), u: Date.now() }));
    }

    function clearMediaPosition(mediaKey) {
        storageRemove(positionKey(mediaKey));
    }

    function isMobileNav() {
        return window.matchMedia('(max-width: 991.98px)').matches;
    }

    function clampVolume(value) {
        return Math.max(0, Math.min(100, Math.round(value)));
    }

    function setActiveAdapter(adapter) {
        if (adapter) {
            activeAdapter = adapter;
        }
    }

    function getActiveAdapter() {
        if (activeAdapter) {
            return activeAdapter;
        }

        for (var i = 0; i < mediaAdapters.length; i++) {
            if (mediaAdapters[i].isPlaying && mediaAdapters[i].isPlaying()) {
                return mediaAdapters[i];
            }
        }

        return mediaAdapters.length > 0 ? mediaAdapters[0] : null;
    }

    function applyPlaybackSettings(adapter) {
        if (!adapter) {
            return;
        }

        adapter.setRate(settings.speed);
        adapter.setVolume(settings.volume);
        adapter.setMuted(settings.muted);
    }

    function applyAllPlaybackSettings() {
        mediaAdapters.forEach(function (adapter) {
            applyPlaybackSettings(adapter);
        });
    }

    function setGlobalVolume(value) {
        settings.volume = clampVolume(value);
        if (settings.volume > 0) {
            settings.muted = false;
        }
        saveSettings();

        mediaAdapters.forEach(function (adapter) {
            adapter.setVolume(settings.volume);
            adapter.setMuted(settings.muted);
        });
    }

    function setGlobalMuted(muted) {
        settings.muted = !!muted;
        saveSettings();
        mediaAdapters.forEach(function (adapter) {
            adapter.setMuted(settings.muted);
        });
    }

    function showLoading(show) {
        var loading = root.querySelector('[data-media-loading]');
        if (loading) {
            loading.hidden = !show;
        }
    }

    function showMediaError(message, retry) {
        var status = root.querySelector('[data-media-status]');
        var text = root.querySelector('[data-media-status-text]');

        if (text && message) {
            text.textContent = message;
        }

        if (status) {
            status.hidden = false;
        }

        retryAction = retry || null;
    }

    function hideMediaError() {
        var status = root.querySelector('[data-media-status]');
        if (status) {
            status.hidden = true;
        }
        retryAction = null;
    }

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

    function applyCompleted(completed, progress, message) {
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

        announce(message || (completed
            ? (root.getAttribute('data-toast-completed') || '')
            : (root.getAttribute('data-toast-uncompleted') || '')));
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

                    if (!next && watchLine) {
                        // Un-completing a lesson re-states the watching rule.
                        var rule = watchLine.querySelector('[data-lesson-watch-rule]');

                        if (rule) {
                            rule.hidden = false;
                        }
                    }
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

    /* Seeking is always allowed. The jump itself is not watching, but anything
       played after the seek lands is counted from the seek target, so a student
       who scrubs ahead and keeps watching earns normal progress. */
    function markSeek(target) {
        seekTarget = typeof target === 'number' && isFinite(target) && target >= 0
            ? target
            : null;
        seekAt = Date.now();
        seekGuardUntil = seekAt + 1500;
    }

    /* Position saving never interferes with playback. */
    function savePosition(seconds, useBeacon) {
        if (!enrolled || positionUrl === '' || typeof seconds !== 'number' || !isFinite(seconds) || seconds < 0) {
            return;
        }

        var now = Date.now();
        var value = Math.floor(seconds);

        if (lessonDuration > 0 && value > lessonDuration) {
            value = lessonDuration;
        }

        if (value === lastSaved) {
            return;
        }

        var adapter = getActiveAdapter();
        var recentlyPlaying = lastPlaybackAt > 0 && now - lastPlaybackAt <= 3000;
        var watching = !!((adapter && typeof adapter.isPlaying === 'function' && adapter.isPlaying())
            || recentlyPlaying);
        var mediaDuration = adapter && typeof adapter.getDuration === 'function'
            ? adapter.getDuration()
            : 0;
        var watched = 0;

        if (watching && seekTarget !== null) {
            var afterSeek = value - seekTarget;
            var sinceSeek = (now - seekAt) / 1000;

            /* Bank only playback after the seek target, never the skipped gap. */
            if (afterSeek > 0 && sinceSeek > 0 && afterSeek <= sinceSeek * 2.5 + 2) {
                watched = Math.max(0, Math.min(afterSeek, sinceSeek + 2, 30));
            }
        } else if (watching && lastSavedAt > 0 && now >= seekGuardUntil) {
            var forward = value - Math.max(0, lastSaved);
            var elapsed = (now - lastSavedAt) / 1000;

            /* Real playback can move at most 2x the wall clock (plus jitter).
               Anything faster is an unmarked jump and must not bank play time. */
            if (forward > 0 && elapsed > 0 && forward <= elapsed * 2.5 + 2) {
                watched = Math.max(0, Math.min(forward, elapsed + 2, 30));
            }
        }

        /* The new position is the resume point either way. */
        seekTarget = null;
        seekAt = 0;
        seekGuardUntil = 0;
        lastSaved = value;
        lastSavedAt = now;

        var body = new FormData();
        body.append(csrfField, csrf);
        body.append('position', String(value));

        if (adapter && adapter.mediaKey) {
            body.append('media_key', adapter.mediaKey);
        }

        if (watched > 0) {
            body.append('watched', String(Math.floor(watched)));
        }

        if (isFinite(mediaDuration) && mediaDuration > 0) {
            body.append('duration', String(Math.floor(mediaDuration)));
        }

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
            })
                .then(function (response) {
                    return response.status < 400 ? response.json() : null;
                })
                .then(applyWatch)
                .catch(function () {});
        } catch (e) {}
    }

    /*
     * Heartbeats carry the server-measured watching back to the UI. The playhead
     * is never trusted for completion, so the only number displayed is the one
     * computed from nv_lesson_watch.
     */
    function applyWatch(payload) {
        if (!payload || payload.ok !== true) {
            return;
        }

        var data = payload.data || {};

        if (typeof data.watch_percent === 'number') {
            setWatchPercent(lessonId, data.watch_percent);
        }

        if (data.auto_completed) {
            applyCompleted(true, data.progress, root.getAttribute('data-toast-auto-completed') || '');
            markLessonCompleted(lessonId);
        }
    }

    function watchLabel(percent) {
        var template = root.getAttribute('data-label-watch') || '';

        return template.replace(':percent', String(percent));
    }

    /** Updates the current-lesson line and the matching sidebar meter. */
    function setWatchPercent(id, percent) {
        percent = Math.max(0, Math.min(100, parseInt(percent, 10) || 0));

        if (id !== lessonId) {
            var other = root.querySelector('[data-lesson-watch="' + id + '"]');

            if (other) {
                other.hidden = percent <= 0;
                other.style.setProperty('--watch', percent + '%');
                setMeter(other, percent, watchLabel(percent));
            }

            return;
        }

        if (watchLine) {
            watchLine.hidden = percent <= 0;
        }

        if (watchText) {
            watchText.textContent = watchLabel(percent);
        }

        if (watchBar) {
            watchBar.style.setProperty('--watch', percent + '%');
        }

        var current = root.querySelector('[data-lesson-watch="' + lessonId + '"]');

        if (current) {
            current.hidden = percent <= 0;
            current.style.setProperty('--watch', percent + '%');
            setMeter(current, percent, watchLabel(percent));
        }
    }

    function setMeter(scope, percent, label) {
        var bar = scope.querySelector('.player-curriculum-watch-bar');
        var value = scope.querySelector('.player-curriculum-watch-value');

        if (bar) {
            bar.setAttribute('aria-valuenow', String(percent));
            bar.setAttribute('aria-label', label);
        }

        if (value) {
            value.textContent = percent + '%';
        }
    }

    /** The sidebar row of the current lesson adopts the completed state at once. */
    function markLessonCompleted(id) {
        var row = root.querySelector('[data-lesson-watch="' + id + '"]');

        if (row) {
            row.hidden = true;
        }

        var link = root.querySelector('.player-curriculum-lesson[data-lesson-id="' + id + '"]');

        if (link) {
            link.classList.add('is-completed');
            var state = link.querySelector('.player-curriculum-state');

            if (state) {
                state.textContent = '✓';
            }
        }

        var rule = watchLine ? watchLine.querySelector('[data-lesson-watch-rule]') : null;

        if (rule) {
            rule.hidden = true;
        }
    }

    function formatTime(value) {
        if (typeof value !== 'number' || !isFinite(value) || value < 0) {
            value = 0;
        }

        var total = Math.floor(value);
        var hours = Math.floor(total / 3600);
        var minutes = Math.floor((total % 3600) / 60);
        var seconds = total % 60;
        var mm = ('0' + minutes).slice(-2);
        var ss = ('0' + seconds).slice(-2);

        return (hours > 0 ? hours + ':' : '') + mm + ':' + ss;
    }

    /* Player experience: curriculum, modes, speed, auto-next and shortcuts. */
    var speedSelect = root.querySelector('[data-player-speed]');
    var autoNextToggle = root.querySelector('[data-player-auto-next]');
    var theaterButton = root.querySelector('[data-player-theater]');
    var focusButton = root.querySelector('[data-player-focus]');
    var shortcutsButton = root.querySelector('button[data-player-shortcuts]');
    var shortcutsDialog = root.querySelector('dialog[data-player-shortcuts]');
    var curriculum = root.querySelector('[data-player-curriculum]');
    var curriculumBackdrop = root.querySelector('[data-curriculum-backdrop]');
    var curriculumClose = root.querySelector('[data-curriculum-close]');
    var curriculumToggles = root.querySelectorAll('[data-curriculum-toggle]');
    var endPanel = root.querySelector('[data-player-end]');
    var endNext = root.querySelector('[data-end-next]');
    var endCancel = root.querySelector('[data-end-cancel]');
    var endLead = root.querySelector('[data-end-lead]');
    var sidebarTrigger = null;
    var endDefaultLead = endLead ? endLead.textContent : '';

    function updateSidebarControls(open) {
        Array.prototype.forEach.call(curriculumToggles, function (toggle) {
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            toggle.setAttribute('aria-label', open
                ? (root.getAttribute('data-label-curriculum-close') || toggle.getAttribute('aria-label'))
                : (root.getAttribute('data-label-curriculum-open') || toggle.getAttribute('aria-label')));
        });
    }

    function setSidebar(open, manageFocus) {
        var mobile = isMobileNav();

        root.classList.toggle('is-curriculum-open', mobile && open);
        root.classList.toggle('is-sidebar-closed', !mobile && !open);

        if (curriculumBackdrop) {
            curriculumBackdrop.hidden = !(mobile && open);
        }

        if (curriculum) {
            if (mobile) {
                curriculum.setAttribute('aria-hidden', open ? 'false' : 'true');
                try {
                    curriculum.inert = !open;
                } catch (e) {}
            } else {
                curriculum.removeAttribute('aria-hidden');
                try {
                    curriculum.inert = false;
                } catch (e) {}
            }
        }

        updateSidebarControls(open);

        if (!mobile) {
            settings.sidebar = open;
            saveSettings();
        }

        if (manageFocus && mobile) {
            if (open) {
                sidebarTrigger = document.activeElement;
                var focusTarget = curriculumClose || curriculum;
                if (focusTarget) {
                    focusTarget.focus();
                    window.setTimeout(function () {
                        if (isSidebarOpen() && document.activeElement !== focusTarget) {
                            focusTarget.focus();
                        }
                    }, 0);
                }
            } else if (sidebarTrigger && typeof sidebarTrigger.focus === 'function') {
                sidebarTrigger.focus();
            }
        }
    }

    function isSidebarOpen() {
        return isMobileNav()
            ? root.classList.contains('is-curriculum-open')
            : !root.classList.contains('is-sidebar-closed');
    }

    function applySectionState() {
        var collapsed = settings.sections[String(courseId)] || [];

        Array.prototype.forEach.call(root.querySelectorAll('[data-curriculum-section]'), function (button) {
            var list = document.getElementById(button.getAttribute('aria-controls') || '');
            var section = button.closest('.player-curriculum-section');
            var id = section ? section.getAttribute('data-section-id') : '';
            var closed = id !== '' && collapsed.indexOf(parseInt(id, 10)) !== -1;

            if (list) {
                list.hidden = closed;
            }
            button.setAttribute('aria-expanded', closed ? 'false' : 'true');
        });
    }

    function toggleSection(button) {
        var list = document.getElementById(button.getAttribute('aria-controls') || '');
        var section = button.closest('.player-curriculum-section');
        var id = section ? parseInt(section.getAttribute('data-section-id'), 10) : 0;
        var nowOpen = button.getAttribute('aria-expanded') !== 'true';

        button.setAttribute('aria-expanded', nowOpen ? 'true' : 'false');
        if (list) {
            list.hidden = !nowOpen;
        }

        if (id > 0) {
            var key = String(courseId);
            var collapsed = (settings.sections[key] || []).filter(function (value) {
                return parseInt(value, 10) !== id;
            });

            if (!nowOpen) {
                collapsed.push(id);
            }

            settings.sections[key] = collapsed;
            saveSettings();
        }
    }

    function updateModeButtons() {
        var theater = root.classList.contains('is-theater');
        var focus = root.classList.contains('is-focus');

        if (theaterButton) {
            theaterButton.setAttribute('aria-pressed', theater ? 'true' : 'false');
            theaterButton.setAttribute('aria-label', theater
                ? (theaterButton.getAttribute('data-label-on') || '')
                : (theaterButton.getAttribute('data-label-off') || ''));
            var theaterLabel = theaterButton.querySelector('.player-tool-label');
            if (theaterLabel) {
                theaterLabel.textContent = theater
                    ? (theaterButton.getAttribute('data-label-on') || '')
                    : (theaterButton.getAttribute('data-label-off') || '');
            }
        }

        if (focusButton) {
            focusButton.setAttribute('aria-pressed', focus ? 'true' : 'false');
            focusButton.setAttribute('aria-label', focus
                ? (focusButton.getAttribute('data-label-on') || '')
                : (focusButton.getAttribute('data-label-off') || ''));
            var focusLabel = focusButton.querySelector('.player-tool-label');
            if (focusLabel) {
                focusLabel.textContent = focus
                    ? (focusButton.getAttribute('data-label-on') || '')
                    : (focusButton.getAttribute('data-label-off') || '');
            }
        }
    }

    function setTheater(on) {
        settings.theater = !!on;
        if (settings.theater) {
            settings.focus = false;
            root.classList.remove('is-focus');
        }
        root.classList.toggle('is-theater', settings.theater);
        updateModeButtons();
        saveSettings();
    }

    function setFocus(on) {
        settings.focus = !!on;
        if (settings.focus) {
            settings.theater = false;
            root.classList.remove('is-theater');
        }
        root.classList.toggle('is-focus', settings.focus);
        updateModeButtons();
        saveSettings();
    }

    function stopEndCountdown() {
        if (endTimer) {
            window.clearInterval(endTimer);
            endTimer = 0;
        }
    }

    function hideEndPanel() {
        stopEndCountdown();
        if (endPanel) {
            endPanel.hidden = true;
        }
        if (endLead) {
            endLead.textContent = endDefaultLead;
        }
    }

    function paintCountdown() {
        var template = root.getAttribute('data-label-next-in') || ':seconds';
        if (endLead) {
            endLead.textContent = template.replace(':seconds', String(endCountdown));
        }
    }

    function startEndCountdown() {
        var nextUrl = root.getAttribute('data-next-url') || '';

        if (!endPanel || nextUrl === '' || !settings.autoNext) {
            return;
        }

        stopEndCountdown();
        endCountdown = 5;
        paintCountdown();

        endTimer = window.setInterval(function () {
            endCountdown--;

            if (endCountdown <= 0) {
                stopEndCountdown();

                if (endNavigating || nextUrl === '') {
                    return;
                }

                endNavigating = true;
                window.location.assign(nextUrl);
                return;
            }

            paintCountdown();
        }, 1000);
    }

    function showEndPanel() {
        if (!endPanel) {
            return;
        }

        var nextUrl = root.getAttribute('data-next-url') || '';

        endNavigating = false;
        endPanel.hidden = false;
        if (endCancel) {
            endCancel.hidden = nextUrl === '';
        }
        if (endNext) {
            endNext.hidden = nextUrl === '';
        }

        if (nextUrl === '') {
            if (endLead) {
                endLead.textContent = root.getAttribute('data-label-no-next') || '';
            }
            stopEndCountdown();
            return;
        }

        if (settings.autoNext) {
            startEndCountdown();
        } else {
            stopEndCountdown();
            if (endLead) {
                endLead.textContent = endDefaultLead;
            }
        }
    }

    function isLastPrimary(media) {
        var primary = root.querySelectorAll('[data-primary-media]');
        return primary.length > 0 && primary[primary.length - 1] === media;
    }

    function handleMediaEnded(media) {
        if (isLastPrimary(media)) {
            showEndPanel();
        }
    }

    function isTypingTarget(target) {
        if (!target || !target.closest) {
            return false;
        }

        if (target.isContentEditable || target.closest('[contenteditable="true"]')) {
            return true;
        }

        if (target.closest('.CodeMirror')) {
            return true;
        }

        var tag = target.tagName ? target.tagName.toLowerCase() : '';
        return tag === 'input' || tag === 'textarea' || tag === 'select';
    }

    function isDialogOpen() {
        return document.querySelector('dialog[open]') !== null;
    }

    function handleShortcut(event) {
        if (event.defaultPrevented
            || event.ctrlKey
            || event.metaKey
            || event.altKey
            || isTypingTarget(event.target)
            || isDialogOpen()) {
            return;
        }

        var key = event.key;
        var adapter = getActiveAdapter();

        if (key === 'Escape') {
            if (isMobileNav() && isSidebarOpen()) {
                event.preventDefault();
                setSidebar(false, true);
                return;
            }

            if (root.classList.contains('is-focus')) {
                event.preventDefault();
                setFocus(false);
                return;
            }

            if (root.classList.contains('is-theater')) {
                event.preventDefault();
                setTheater(false);
                return;
            }

            if (endPanel && !endPanel.hidden) {
                event.preventDefault();
                hideEndPanel();
            }
            return;
        }

        if (key === 'f' || key === 'F') {
            event.preventDefault();
            setFocus(!root.classList.contains('is-focus'));
            return;
        }

        if (key === ' ' || key === 'k' || key === 'K') {
            if (key === ' ' && event.target.closest && event.target.closest('button, a')) {
                return;
            }

            if (adapter) {
                event.preventDefault();
                adapter.toggle();
            }
            return;
        }

        if (key === 't' || key === 'T') {
            event.preventDefault();
            setTheater(!root.classList.contains('is-theater'));
            return;
        }

        if (!adapter) {
            return;
        }

        if (key === 'ArrowLeft' || key === 'ArrowRight') {
            event.preventDefault();
            var step = event.shiftKey ? 10 : 5;
            adapter.seek(adapter.getTime() + (key === 'ArrowLeft' ? -step : step));
            return;
        }

        if (key === 'ArrowUp' || key === 'ArrowDown') {
            event.preventDefault();
            setGlobalVolume(settings.volume + (key === 'ArrowUp' ? 10 : -10));
            return;
        }

        if (key === 'm' || key === 'M') {
            event.preventDefault();
            setGlobalMuted(!settings.muted);
            return;
        }

        if (key === 'f' || key === 'F') {
            event.preventDefault();
            adapter.fullscreen();
            return;
        }

        if (key === '0') {
            event.preventDefault();
            adapter.seek(0);
            return;
        }

        if (key === '9') {
            event.preventDefault();
            adapter.seek(adapter.getDuration() * 0.9);
        }
    }

    if (speedSelect) {
        speedSelect.value = String(settings.speed);
        speedSelect.addEventListener('change', function () {
            var value = parseFloat(speedSelect.value);

            if (RATES.indexOf(value) === -1) {
                return;
            }

            setPlaybackSpeed(value);
        });
    }

    /* The in-player rate button and the toolbar select share one setting. */
    function paintRateLabels() {
        Array.prototype.forEach.call(root.querySelectorAll('[data-nv-rate-label]'), function (node) {
            node.textContent = String(settings.speed).replace('.', '\u066B') + '\u00D7';
        });
    }

    function setPlaybackSpeed(value) {
        if (RATES.indexOf(value) === -1) {
            return;
        }

        settings.speed = value;
        saveSettings();

        if (speedSelect) {
            speedSelect.value = String(value);
        }

        paintRateLabels();
        applyAllPlaybackSettings();
    }

    function cyclePlaybackSpeed() {
        var index = RATES.indexOf(settings.speed);

        if (index === -1) {
            index = RATES.indexOf(1);
        }

        setPlaybackSpeed(RATES[(index + 1) % RATES.length]);
    }

    if (endNext) {
        endNext.addEventListener('click', function () {
            /* A manual jump wins over the countdown: cancel it before the
               anchor navigates so the timer cannot issue a second request. */
            endNavigating = true;
            stopEndCountdown();
        });
    }

    if (autoNextToggle) {
        autoNextToggle.checked = settings.autoNext;
        autoNextToggle.addEventListener('change', function () {
            settings.autoNext = autoNextToggle.checked;
            saveSettings();

            if (endPanel && !endPanel.hidden) {
                if (settings.autoNext) {
                    startEndCountdown();
                } else {
                    stopEndCountdown();
                    if (endLead) {
                        endLead.textContent = endDefaultLead;
                    }
                }
            }
        });
    }

    if (theaterButton) {
        theaterButton.addEventListener('click', function () {
            setTheater(!root.classList.contains('is-theater'));
        });
    }

    if (focusButton) {
        focusButton.addEventListener('click', function () {
            setFocus(!root.classList.contains('is-focus'));
        });
    }

    if (shortcutsButton && shortcutsDialog) {
        shortcutsButton.addEventListener('click', function () {
            if (typeof shortcutsDialog.showModal === 'function') {
                shortcutsDialog.showModal();
            } else {
                shortcutsDialog.setAttribute('open', 'open');
            }
        });
    }

    if (shortcutsDialog) {
        var shortcutsClose = shortcutsDialog.querySelector('[data-shortcuts-close]');
        if (shortcutsClose) {
            shortcutsClose.addEventListener('click', function () {
                if (typeof shortcutsDialog.close === 'function') {
                    shortcutsDialog.close();
                } else {
                    shortcutsDialog.removeAttribute('open');
                }
            });
        }
    }

    Array.prototype.forEach.call(curriculumToggles, function (toggle) {
        toggle.addEventListener('click', function () {
            setSidebar(!isSidebarOpen(), true);
        });
    });

    if (curriculumClose) {
        curriculumClose.addEventListener('click', function () {
            setSidebar(false, true);
        });
    }

    if (curriculumBackdrop) {
        curriculumBackdrop.addEventListener('click', function () {
            setSidebar(false, true);
        });
    }

    Array.prototype.forEach.call(root.querySelectorAll('[data-curriculum-section]'), function (button) {
        button.addEventListener('click', function () {
            toggleSection(button);
        });
    });

    Array.prototype.forEach.call(root.querySelectorAll('[data-curriculum-lesson]'), function (link) {
        link.addEventListener('click', function () {
            if (isMobileNav()) {
                setSidebar(false, false);
            }
        });
    });

    if (curriculum) {
        var touchStartX = 0;
        var touchStartY = 0;

        curriculum.addEventListener('touchstart', function (event) {
            if (!isMobileNav() || !event.touches || !event.touches[0]) {
                return;
            }
            touchStartX = event.touches[0].clientX;
            touchStartY = event.touches[0].clientY;
        }, { passive: true });

        curriculum.addEventListener('touchend', function (event) {
            if (!isMobileNav() || !event.changedTouches || !event.changedTouches[0]) {
                return;
            }

            var dx = event.changedTouches[0].clientX - touchStartX;
            var dy = event.changedTouches[0].clientY - touchStartY;

            if (Math.abs(dx) > 70 && Math.abs(dx) > Math.abs(dy) * 1.5) {
                setSidebar(false, true);
            }
        }, { passive: true });

        curriculum.addEventListener('keydown', function (event) {
            if (!isMobileNav() || !isSidebarOpen() || event.key !== 'Tab') {
                return;
            }

            var focusable = curriculum.querySelectorAll(
                'a[href], button:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])'
            );

            if (focusable.length === 0) {
                return;
            }

            var first = focusable[0];
            var last = focusable[focusable.length - 1];

            if (event.shiftKey && (document.activeElement === first || !curriculum.contains(document.activeElement))) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        });
    }

    if (endCancel) {
        endCancel.addEventListener('click', function () {
            hideEndPanel();
        });
    }

    var retryButton = root.querySelector('[data-media-retry]');

    if (retryButton) {
        retryButton.addEventListener('click', function () {
            hideMediaError();
            if (typeof retryAction === 'function') {
                retryAction();
            }
        });
    }

    var resizeTimer = 0;
    window.addEventListener('resize', function () {
        window.clearTimeout(resizeTimer);
        resizeTimer = window.setTimeout(function () {
            setSidebar(isMobileNav() ? false : settings.sidebar, false);
        }, 120);
    });

    Array.prototype.forEach.call(root.querySelectorAll('[data-curriculum-section]'), function (button) {
        var section = button.closest('.player-curriculum-section');
        if (section && !section.getAttribute('data-section-id')) {
            var target = document.getElementById(button.getAttribute('aria-controls') || '');
            if (target) {
                section.setAttribute('data-section-id', (target.id.split('-').pop() || '0'));
            }
        }
    });

    if (curriculum) {
        setSidebar(!isMobileNav() && settings.sidebar, false);
    }

    applySectionState();
    root.classList.toggle('is-theater', settings.theater);
    root.classList.toggle('is-focus', settings.focus);
    updateModeButtons();
    document.addEventListener('keydown', handleShortcut);

    /* Uploaded video files. Every lesson video keeps its own resume point; the
       server position is only applied to the block that reported it. */
    var videos = root.querySelectorAll('video[data-player-video]');

    Array.prototype.forEach.call(videos, function (video, index) {
        var start = parseInt(video.getAttribute('data-start'), 10) || 0;
        var primary = video.hasAttribute('data-primary-media');
        var mediaKey = video.getAttribute('data-media-key') || ('lesson-' + index);
        var stored = readMediaPosition(mediaKey);
        /* The server already capped this block's resume point at the percentage
           the student actually watched, so it wins over a local jump cache. */
        var resumeTarget = start > 1 ? start : (stored > 1 ? stored : 0);
        var wrapper = video.closest('.nv-player') || video.closest('.lesson-block-video') || video;
        var lastLocalAt = 0;

        var adapter = {
            el: video,
            mediaKey: mediaKey,
            setRate: function (rate) {
                try {
                    video.playbackRate = rate;
                } catch (e) {}
            },
            setVolume: function (value) {
                try {
                    video.volume = clampVolume(value) / 100;
                } catch (e) {}
            },
            setMuted: function (muted) {
                video.muted = !!muted;
            },
            getTime: function () {
                return video.currentTime || 0;
            },
            getDuration: function () {
                return isFinite(video.duration) ? video.duration : 0;
            },
            seek: function (seconds) {
                if (!isFinite(video.duration) || video.duration <= 0) {
                    return;
                }
                var target = Math.max(0, Math.min(video.duration - 0.25, seconds));
                markSeek(target);
                try {
                    video.currentTime = target;
                } catch (e) {}
            },
            toggle: function () {
                if (video.paused || video.ended) {
                    var promise = video.play();
                    if (promise && promise.catch) {
                        promise.catch(function () {});
                    }
                } else {
                    video.pause();
                }
            },
            fullscreen: function () {
                if (document.fullscreenElement) {
                    if (document.exitFullscreen) {
                        document.exitFullscreen().catch(function () {});
                    }
                } else if (wrapper.requestFullscreen) {
                    wrapper.requestFullscreen().catch(function () {});
                } else if (video.webkitEnterFullscreen) {
                    video.webkitEnterFullscreen();
                }
            },
            isPlaying: function () {
                return !video.paused && !video.ended;
            }
        };

        mediaAdapters.push(adapter);

        video.addEventListener('pointerdown', function () {
            setActiveAdapter(adapter);
        });

        video.addEventListener('play', function () {
            setActiveAdapter(adapter);
            lastPlaybackAt = Date.now();
            hideMediaError();
            showLoading(false);
            hideEndPanel();
        });

        function applyResume() {
            if (resumeTarget > 1
                && isFinite(video.duration)
                && video.duration > 2
                && resumeTarget < video.duration - 1) {
                markSeek(resumeTarget);
                try {
                    video.currentTime = resumeTarget;
                } catch (e) {}
            }

            resumeTarget = 0;
        }

        video.addEventListener('loadedmetadata', function () {
            applyResume();
            applyPlaybackSettings(adapter);
        });

        video.addEventListener('waiting', function () {
            showLoading(true);
        });

        video.addEventListener('canplay', function () {
            showLoading(false);
        });

        video.addEventListener('playing', function () {
            lastPlaybackAt = Date.now();
            if (lastSavedAt === 0) {
                lastSaved = Math.floor(video.currentTime || 0);
                lastSavedAt = Date.now();
            }
            showLoading(false);
        });

        video.addEventListener('timeupdate', function () {
            if (video.paused || video.ended) {
                return;
            }

            lastPlaybackAt = Date.now();
            lastKnown = video.currentTime;

            if (Date.now() - lastLocalAt >= 4000) {
                lastLocalAt = Date.now();
                saveMediaPosition(mediaKey, video.currentTime);
            }

            if (primary && Date.now() - lastSavedAt >= 10000) {
                savePosition(video.currentTime, false);
            }
        });

        video.addEventListener('pause', function () {
            if (video.ended) {
                return;
            }

            lastKnown = video.currentTime;
            saveMediaPosition(mediaKey, video.currentTime);

            if (primary) {
                savePosition(video.currentTime, false);
            }
        });

        video.addEventListener('ended', function () {
            clearMediaPosition(mediaKey);

            if (primary && (root.querySelectorAll('[data-primary-media]').length < 2
                || isLastPrimary(video))) {
                lastKnown = 0;
                savePosition(0, false);
            }

            handleMediaEnded(video);
        });

        video.addEventListener('volumechange', function () {
            settings.volume = Math.round(video.volume * 100);
            settings.muted = video.muted;
            saveSettings();
        });

        video.addEventListener('error', function () {
            showMediaError(null, function () {
                try {
                    video.load();
                    var promise = video.play();
                    if (promise && promise.catch) {
                        promise.catch(function () {});
                    }
                } catch (e) {}
            });
        });

        if (video.readyState >= 1) {
            applyResume();
            applyPlaybackSettings(adapter);
        }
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
        var endedEl = el.querySelector('[data-nv-ended]');
        var skipButtons = el.querySelectorAll('[data-nv-skip]');
        var rateBtn = el.querySelector('[data-nv-rate]');
        var pauseEl = el.querySelector('[data-nv-pause]');
        var thumb = el.querySelector('.nv-player-thumb');

        if (!iframe || !controls) {
            return;
        }

        if (thumb) {
            var thumbFallback = thumb.getAttribute('data-nv-thumb-fallback') || '';
            var fallbackThumb = function () {
                if (thumbFallback !== '' && thumb.getAttribute('src') !== thumbFallback) {
                    thumb.setAttribute('src', thumbFallback);
                    thumbFallback = '';
                    return;
                }

                thumb.hidden = true;
            };

            thumb.addEventListener('error', fallbackThumb);

            /* A 404 can finish before this deferred script binds the listener. */
            if (thumb.complete && thumb.naturalWidth === 0) {
                fallbackThumb();
            }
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
        var introTimer = 0;
        var mediaKey = el.getAttribute('data-media-key') || '';
        var storedPosition = readMediaPosition(mediaKey);
        var endedHandled = false;
        var lastLocalAt = 0;
        var adapter = null;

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

        function seekToTime(seconds) {
            if (duration <= 0) {
                return;
            }

            var target = Math.max(0, Math.min(duration - 0.25, seconds));
            markSeek(target);
            /* Keep local time in sync immediately so rapid keyboard steps
               compound on the new position instead of the last player report. */
            currentTime = target;
            lastKnown = target;
            paint(currentTime, duration);
            post({ event: 'command', func: 'seekTo', args: [target, true] });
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

            showPaused(false);
            stopIntro();

            if (cover) {
                cover.classList.remove('is-loading');
            }
        }

        function hideError() {
            if (errorEl) {
                errorEl.hidden = true;
            }
        }

        function showEnded(show) {
            if (endedEl) {
                endedEl.hidden = !show;
            }
        }

        function showPaused(show) {
            if (pauseEl) {
                pauseEl.hidden = !show;
            }
        }

        /* YouTube only paints its title strip during the first seconds of a
           play/resume. Keep the branded mask up for that window, then uncover
           the video so nothing is permanently hidden. */
        function startIntro() {
            window.clearTimeout(introTimer);
            el.classList.add('is-intro');
            introTimer = window.setTimeout(function () {
                el.classList.remove('is-intro');
            }, 3200);
        }

        function stopIntro() {
            window.clearTimeout(introTimer);
            el.classList.remove('is-intro');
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
            showEnded(false);
            showPaused(false);
            paintRateLabels();
            listen();

            var resumeTarget = start > 1 ? start : (storedPosition > 1 ? storedPosition : 0);

            if (!seekSent && resumeTarget > 3 && (duration === 0 || resumeTarget < duration - 2)) {
                seekSent = true;
                markSeek(Math.floor(resumeTarget));
                post({ event: 'command', func: 'seekTo', args: [Math.floor(resumeTarget), true] });
            }

            storedPosition = 0;

            if (adapter) {
                applyPlaybackSettings(adapter);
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
                seek.setAttribute('aria-valuenow', String(Math.round(Math.max(0, current))));
                seek.setAttribute('aria-valuemax', String(Math.round(Math.max(0, total))));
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
            showEnded(false);
            showPaused(false);
            el.classList.remove('is-paused');
            el.classList.add('is-started');
            stopIntro();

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
                    if (!playing) {
                        startIntro();
                        if (lastSavedAt === 0) {
                            lastSaved = Math.floor(currentTime);
                            lastSavedAt = Date.now();
                        }
                    }

                    lastPlaybackAt = Date.now();
                    playing = true;
                    endedHandled = false;
                    markReady();
                    showEnded(false);
                    showPaused(false);
                    el.classList.remove('is-paused');
                    setToggleIcon(true);
                    hideEndPanel();
                    if (adapter) {
                        setActiveAdapter(adapter);
                    }
                } else if (info.playerState === 2 || info.playerState === 0) {
                    playing = false;
                    setToggleIcon(false);
                    showPaused(info.playerState === 2);
                    el.classList.toggle('is-paused', info.playerState === 2);
                    stopIntro();

                    if (info.playerState === 2) {
                        saveMediaPosition(mediaKey, currentTime);
                        savePosition(currentTime, false);
                    }
                }
            }

            if (typeof info.muted === 'boolean' || typeof info.muted === 'number') {
                muted = !!info.muted;
                setMuteIcon(muted);

                if (settings.muted !== muted) {
                    settings.muted = muted;
                    saveSettings();
                }
            }

            if (typeof info.volume === 'number') {
                if (info.volume > 0) {
                    lastVolume = info.volume;
                }

                if (volume && document.activeElement !== volume) {
                    volume.value = String(Math.round(info.volume));
                }

                if (settings.volume !== Math.round(info.volume)) {
                    settings.volume = Math.round(info.volume);
                    saveSettings();
                }
            }

            if (playing && currentTime > 1 && Date.now() - lastLocalAt >= 4000) {
                lastLocalAt = Date.now();
                saveMediaPosition(mediaKey, currentTime);
            }

            if (playing && !document.hidden && Date.now() - lastSavedAt >= 10000) {
                savePosition(currentTime, false);
            }

            if (info.playerState === 0) {
                clearMediaPosition(mediaKey);
                showPaused(false);
                showEnded(true);

                if (!endedHandled) {
                    endedHandled = true;
                    lastKnown = 0;
                    savePosition(0, false);
                    handleMediaEnded(el);
                }
            }
        });

        if (cover) {
            cover.addEventListener('click', function () {
                if (adapter) {
                    setActiveAdapter(adapter);
                }
                showPaused(false);
                pendingPlay = true;
                activate();
            });
        }

        if (pauseEl) {
            pauseEl.addEventListener('click', function () {
                if (adapter) {
                    setActiveAdapter(adapter);
                }

                showPaused(false);
                el.classList.remove('is-paused');
                stopIntro();

                if (!ready) {
                    pendingPlay = true;
                    activate();
                    return;
                }

                post({ event: 'command', func: 'playVideo', args: [] });
            });
        }

        if (toggle) {
            toggle.addEventListener('click', function () {
                if (adapter) {
                    setActiveAdapter(adapter);
                }

                if (!ready && !started) {
                    pendingPlay = true;
                    activate();
                    return;
                }

                if (playing) {
                    post({ event: 'command', func: 'pauseVideo', args: [] });
                    showPaused(true);
                    el.classList.add('is-paused');
                    stopIntro();
                } else {
                    post({ event: 'command', func: 'playVideo', args: [] });
                    showPaused(false);
                    el.classList.remove('is-paused');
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
                seekToTime(ratio * duration);
            };

            seek.addEventListener('click', function (event) {
                if (!ready) {
                    return;
                }

                if (adapter) {
                    setActiveAdapter(adapter);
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
                    seekToTime(currentTime + (isRTL() ? -step : step));
                } else if (event.key === 'ArrowLeft') {
                    event.preventDefault();
                    seekToTime(currentTime + (isRTL() ? step : -step));
                } else if (event.key === 'Home') {
                    event.preventDefault();
                    seekToTime(0);
                }
            });
        }

        if (muteBtn) {
            muteBtn.addEventListener('click', function () {
                if (adapter) {
                    setActiveAdapter(adapter);
                }

                if (muted) {
                    post({ event: 'command', func: 'unMute', args: [] });
                    if (volume) {
                        volume.value = String(lastVolume || 100);
                    }
                    post({ event: 'command', func: 'setVolume', args: [lastVolume || 100] });
                    settings.muted = false;
                } else {
                    post({ event: 'command', func: 'mute', args: [] });
                    settings.muted = true;
                }

                saveSettings();
            });
        }

        if (volume) {
            volume.addEventListener('input', function () {
                var value = parseInt(volume.value, 10) || 0;
                lastVolume = value > 0 ? value : lastVolume;
                post({ event: 'command', func: 'setVolume', args: [value] });
                settings.volume = value;

                if (value > 0 && muted) {
                    post({ event: 'command', func: 'unMute', args: [] });
                    settings.muted = false;
                }

                saveSettings();
            });
        }

        Array.prototype.forEach.call(skipButtons, function (skipBtn) {
            skipBtn.addEventListener('click', function () {
                if (!ready || duration <= 0) {
                    return;
                }

                if (adapter) {
                    setActiveAdapter(adapter);
                }

                var delta = parseFloat(skipBtn.getAttribute('data-nv-skip')) || 0;
                showEnded(false);
                seekToTime(currentTime + delta);
            });
        });

        if (rateBtn) {
            rateBtn.addEventListener('click', function () {
                if (adapter) {
                    setActiveAdapter(adapter);
                }

                cyclePlaybackSpeed();
            });
        }

        var replayBtn = el.querySelector('[data-nv-replay]');

        if (replayBtn) {
            replayBtn.addEventListener('click', function () {
                if (adapter) {
                    setActiveAdapter(adapter);
                }

                showEnded(false);
                seekToTime(0);

                if (ready) {
                    post({ event: 'command', func: 'playVideo', args: [] });
                } else {
                    pendingPlay = true;
                    activate();
                }
            });
        }

        if (fullscreenBtn) {
            fullscreenBtn.addEventListener('click', function () {
                if (adapter) {
                    setActiveAdapter(adapter);
                }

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

        adapter = {
            el: el,
            mediaKey: mediaKey,
            setRate: function (rate) {
                post({ event: 'command', func: 'setPlaybackRate', args: [rate] });
            },
            setVolume: function (value) {
                post({ event: 'command', func: 'setVolume', args: [clampVolume(value)] });
            },
            setMuted: function (state) {
                post({ event: 'command', func: state ? 'mute' : 'unMute', args: [] });
            },
            getTime: function () {
                return currentTime;
            },
            getDuration: function () {
                return duration;
            },
            seek: function (seconds) {
                seekToTime(seconds);
            },
            toggle: function () {
                if (!ready && !started) {
                    pendingPlay = true;
                    activate();
                    return;
                }
                post({
                    event: 'command',
                    func: playing ? 'pauseVideo' : 'playVideo',
                    args: []
                });
            },
            fullscreen: function () {
                if (document.fullscreenElement) {
                    if (document.exitFullscreen) {
                        document.exitFullscreen().catch(function () {});
                    }
                } else if (el.requestFullscreen) {
                    el.requestFullscreen().catch(function () {});
                }
            },
            isPlaying: function () {
                return playing;
            }
        };

        mediaAdapters.push(adapter);

        el.addEventListener('pointerdown', function () {
            setActiveAdapter(adapter);
        });

        var retry = el.querySelector('[data-nv-retry]');

        if (retry) {
            retry.addEventListener('click', function () {
                if (iframe) {
                    iframe.removeAttribute('src');
                    iframe.hidden = true;
                }

                started = false;
                ready = false;
                seekSent = false;
                pendingPlay = true;
                activate();
            });
        }
    }

    /* Uploaded video files reuse the same shell and controls as YouTube.
       Playback, resume and server heartbeats stay with the native adapter
       registered above; this only drives the custom control surface. */
    function initVideoBlock(el) {
        var video = el.querySelector('video[data-player-video]');

        if (!video) {
            return;
        }

        var cover = el.querySelector('[data-nv-cover]');
        var loading = el.querySelector('[data-nv-loading]');
        var endedEl = el.querySelector('[data-nv-ended]');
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
        var rateBtn = el.querySelector('[data-nv-rate]');
        var fullscreenBtn = el.querySelector('[data-nv-fullscreen]');
        var fullscreenIcon = el.querySelector('[data-nv-fullscreen-icon]');
        var errorEl = el.querySelector('[data-nv-error]');
        var skipButtons = el.querySelectorAll('[data-nv-skip]');
        var replayBtn = el.querySelector('[data-nv-replay]');
        var retry = el.querySelector('[data-nv-retry]');
        var localAdapter = null;

        Array.prototype.forEach.call(mediaAdapters, function (item) {
            if (item.el === video) {
                localAdapter = item;
            }
        });

        function activateAdapter() {
            if (localAdapter) {
                setActiveAdapter(localAdapter);
            }
        }

        function setToggleIcon(state) {
            if (toggleIcon) {
                toggleIcon.innerHTML = iconMarkup(state ? 'pause' : 'play');
            }

            if (toggle) {
                toggle.setAttribute('aria-label', state ? label('pause') : label('play'));
            }
        }

        function label(key) {
            return el.getAttribute('data-label-' + key) || '';
        }

        function setMuteIcon(state) {
            if (muteIcon) {
                muteIcon.innerHTML = iconMarkup(state ? 'mute' : 'volume');
            }

            if (muteBtn) {
                muteBtn.setAttribute('aria-label', state ? label('unmute') : label('mute'));
            }
        }

        function showEnded(show) {
            if (endedEl) {
                endedEl.hidden = !show;
            }
        }

        function toggleLoading(show) {
            if (loading) {
                loading.hidden = !show;
            }
        }

        function showError() {
            if (errorEl) {
                errorEl.hidden = false;
            }

            toggleLoading(false);
        }

        function hideError() {
            if (errorEl) {
                errorEl.hidden = true;
            }
        }

        function paint() {
            var total = isFinite(video.duration) && video.duration > 0 ? video.duration : 0;
            var current = isFinite(video.currentTime) ? video.currentTime : 0;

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
                seek.setAttribute('aria-valuenow', String(Math.round(Math.max(0, current))));
                seek.setAttribute('aria-valuemax', String(Math.round(Math.max(0, total))));
                seek.setAttribute('aria-valuetext', formatTime(current) + ' / ' + formatTime(total));
            }
        }

        function syncVolume() {
            var muted = video.muted || video.volume === 0;
            setMuteIcon(muted);

            if (volume && document.activeElement !== volume) {
                volume.value = String(Math.round((muted ? 0 : video.volume) * 100));
            }
        }

        function playFromUi() {
            hideError();
            showEnded(false);
            el.classList.remove('is-paused');

            if (cover) {
                cover.hidden = true;
            }

            try {
                var promise = video.play();

                if (promise && promise.catch) {
                    promise.catch(function () {
                        showError();
                    });
                }
            } catch (e) {
                showError();
            }
        }

        function togglePlayback() {
            activateAdapter();

            if (video.paused || video.ended) {
                playFromUi();
            } else {
                video.pause();
            }
        }

        if (cover) {
            cover.addEventListener('click', function () {
                activateAdapter();
                playFromUi();
            });
        }

        if (toggle) {
            toggle.addEventListener('click', togglePlayback);
        }

        video.addEventListener('click', togglePlayback);
        el.addEventListener('pointerdown', activateAdapter);

        video.addEventListener('loadedmetadata', function () {
            toggleLoading(false);
            paint();
            paintRateLabels();
        });

        video.addEventListener('play', function () {
            activateAdapter();
            hideError();
            showEnded(false);
            toggleLoading(false);
            setToggleIcon(true);
            el.classList.remove('is-paused');

            if (cover) {
                cover.hidden = true;
            }
        });

        video.addEventListener('pause', function () {
            setToggleIcon(false);
            paint();

            if (!video.ended) {
                el.classList.add('is-paused');
            }
        });

        video.addEventListener('ended', function () {
            setToggleIcon(false);
            showEnded(true);
            toggleLoading(false);
            el.classList.remove('is-paused');
            paint();
        });

        video.addEventListener('playing', function () {
            toggleLoading(false);
        });

        video.addEventListener('canplay', function () {
            toggleLoading(false);
        });

        video.addEventListener('waiting', function () {
            if (!video.paused && !video.ended) {
                toggleLoading(true);
            }
        });

        video.addEventListener('timeupdate', paint);
        video.addEventListener('seeking', paint);

        video.addEventListener('volumechange', function () {
            syncVolume();
        });

        video.addEventListener('error', function () {
            showError();
        });

        /* A <source> failure fires on the source element first; without this
           the shell would keep showing a silent black frame. */
        Array.prototype.forEach.call(video.querySelectorAll('source'), function (source) {
            source.addEventListener('error', showError);
        });

        if (skipButtons.length > 0) {
            Array.prototype.forEach.call(skipButtons, function (skipBtn) {
                skipBtn.addEventListener('click', function () {
                    activateAdapter();
                    var delta = parseFloat(skipBtn.getAttribute('data-nv-skip')) || 0;
                    var total = isFinite(video.duration) ? video.duration : 0;

                    if (total <= 0) {
                        return;
                    }

                    var target = Math.max(0, Math.min(total - 0.25, video.currentTime + delta));
                    markSeek(target);
                    video.currentTime = target;
                    showEnded(false);
                    paint();
                });
            });
        }

        if (rateBtn) {
            rateBtn.addEventListener('click', function () {
                activateAdapter();
                cyclePlaybackSpeed();
            });
        }

        if (seek) {
            var seekTo = function (clientX) {
                var rect = seek.getBoundingClientRect();
                var total = isFinite(video.duration) ? video.duration : 0;

                if (rect.width <= 0 || total <= 0) {
                    return;
                }

                var ratio = (clientX - rect.left) / rect.width;

                if (isRTL()) {
                    ratio = 1 - ratio;
                }

                ratio = Math.max(0, Math.min(1, ratio));
                var target = Math.max(0, Math.min(total - 0.25, ratio * total));
                markSeek(target);
                video.currentTime = target;
                paint();
            };

            seek.addEventListener('click', function (event) {
                activateAdapter();
                seekTo(event.clientX);
            });

            seek.addEventListener('keydown', function (event) {
                var total = isFinite(video.duration) ? video.duration : 0;

                if (total <= 0) {
                    return;
                }

                var step = total > 60 ? 5 : 2;
                var target;

                if (event.key === 'ArrowRight') {
                    event.preventDefault();
                    target = Math.max(0, Math.min(total - 0.25,
                        video.currentTime + (isRTL() ? -step : step)));
                } else if (event.key === 'ArrowLeft') {
                    event.preventDefault();
                    target = Math.max(0, Math.min(total - 0.25,
                        video.currentTime + (isRTL() ? step : -step)));
                } else if (event.key === 'Home') {
                    event.preventDefault();
                    target = 0;
                } else {
                    return;
                }

                markSeek(target);
                video.currentTime = target;
                paint();
            });
        }

        if (muteBtn) {
            muteBtn.addEventListener('click', function () {
                activateAdapter();

                if (video.muted || video.volume === 0) {
                    if (video.volume === 0) {
                        setGlobalVolume(100);
                    }
                    setGlobalMuted(false);
                } else {
                    setGlobalMuted(true);
                }

                syncVolume();
            });
        }

        if (volume) {
            volume.addEventListener('input', function () {
                activateAdapter();
                setGlobalVolume(parseInt(volume.value, 10) || 0);
            });
        }

        if (replayBtn) {
            replayBtn.addEventListener('click', function () {
                activateAdapter();
                markSeek(0);
                video.currentTime = 0;
                playFromUi();
            });
        }

        if (retry) {
            retry.addEventListener('click', function () {
                hideError();
                toggleLoading(true);

                try {
                    video.load();
                    var promise = video.play();

                    if (promise && promise.catch) {
                        promise.catch(function () {});
                    }
                } catch (e) {}
            });
        }

        if (fullscreenBtn) {
            fullscreenBtn.addEventListener('click', function () {
                activateAdapter();

                if (document.fullscreenElement) {
                    if (document.exitFullscreen) {
                        document.exitFullscreen().catch(function () {});
                    }
                } else if (el.requestFullscreen) {
                    el.requestFullscreen().catch(function () {});
                } else if (video.webkitEnterFullscreen) {
                    video.webkitEnterFullscreen();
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
                fullscreenBtn.setAttribute('aria-label',
                    active ? label('exit-fullscreen') : label('fullscreen'));
            }
        });

        setToggleIcon(!video.paused && !video.ended);
        syncVolume();
        paint();
        paintRateLabels();

        if (video.readyState >= 1) {
            toggleLoading(false);
        }
    }

    function isRTL() {
        var direction = window.getComputedStyle(document.documentElement).direction;
        return direction === 'rtl';
    }

    Array.prototype.forEach.call(root.querySelectorAll('[data-nv-youtube]'), initYoutubeBlock);
    Array.prototype.forEach.call(root.querySelectorAll('[data-nv-video-block]'), initVideoBlock);

    /* Legacy single-video lessons keep the lightweight embed bridge. */
    var legacyIframe = root.querySelector('iframe[data-youtube-player]');

    if (legacyIframe) {
        var legacySeekSent = false;
        var legacyKey = legacyIframe.getAttribute('data-media-key') || ('lesson-' + lessonId);
        var legacyStored = readMediaPosition(legacyKey);
        var legacyDuration = 0;
        var legacyCurrent = 0;
        var legacyPlaying = false;
        var legacyEndedHandled = false;
        var legacyLastLocalAt = 0;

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

            if (typeof info.duration === 'number' && info.duration > 0) {
                legacyDuration = info.duration;
            }

            if (typeof info.currentTime !== 'number') {
                return;
            }

            legacyCurrent = info.currentTime;
            lastKnown = info.currentTime;

            /* initialPosition is the server resume capped at the watched %;
               only fall back to a local cache when there is no server point. */
            var legacyTarget = initialPosition > 1
                ? initialPosition
                : (legacyStored > 1 ? legacyStored : 0);

            if (!legacySeekSent && legacyTarget > 3) {
                var end = typeof info.duration === 'number' ? info.duration : 0;

                if (end === 0 || legacyTarget < end - 2) {
                    legacySeekSent = true;
                    markSeek(Math.floor(legacyTarget));
                    legacyPost({
                        event: 'command',
                        func: 'seekTo',
                        args: [Math.floor(legacyTarget), true]
                    });
                }
            }

            legacyStored = 0;

            if (info.playerState === 1) {
                if (!legacyPlaying && lastSavedAt === 0) {
                    lastSaved = Math.floor(legacyCurrent);
                    lastSavedAt = Date.now();
                }
                lastPlaybackAt = Date.now();
                legacyPlaying = true;
                legacyEndedHandled = false;
                hideEndPanel();
            } else if (info.playerState === 2 || info.playerState === 0) {
                legacyPlaying = false;
                saveMediaPosition(legacyKey, legacyCurrent);
                savePosition(legacyCurrent, false);
            }

            if (legacyPlaying && !document.hidden && Date.now() - legacyLastLocalAt >= 4000) {
                legacyLastLocalAt = Date.now();
                saveMediaPosition(legacyKey, legacyCurrent);
            }

            if (!document.hidden && Date.now() - lastSavedAt >= 10000) {
                savePosition(info.currentTime, false);
            }

            if (info.playerState === 0) {
                clearMediaPosition(legacyKey);

                if (!legacyEndedHandled) {
                    legacyEndedHandled = true;
                    lastKnown = 0;
                    savePosition(0, false);
                    handleMediaEnded(legacyIframe);
                }
            }
        });

        mediaAdapters.push({
            el: legacyIframe,
            setRate: function (rate) {
                legacyPost({ event: 'command', func: 'setPlaybackRate', args: [rate] });
            },
            setVolume: function (value) {
                legacyPost({ event: 'command', func: 'setVolume', args: [clampVolume(value)] });
            },
            setMuted: function (state) {
                legacyPost({ event: 'command', func: state ? 'mute' : 'unMute', args: [] });
            },
            getTime: function () {
                return legacyCurrent;
            },
            getDuration: function () {
                return legacyDuration;
            },
            seek: function (seconds) {
                if (legacyDuration <= 0) {
                    return;
                }
                var target = Math.max(0, Math.min(legacyDuration - 0.25, seconds));
                markSeek(target);
                legacyPost({
                    event: 'command',
                    func: 'seekTo',
                    args: [target, true]
                });
            },
            toggle: function () {
                legacyPost({
                    event: 'command',
                    func: legacyPlaying ? 'pauseVideo' : 'playVideo',
                    args: []
                });
            },
            fullscreen: function () {
                if (document.fullscreenElement) {
                    if (document.exitFullscreen) {
                        document.exitFullscreen().catch(function () {});
                    }
                } else if (legacyIframe.requestFullscreen) {
                    legacyIframe.requestFullscreen().catch(function () {});
                }
            },
            isPlaying: function () {
                return legacyPlaying;
            }
        });

        legacyIframe.addEventListener('pointerdown', function () {
            setActiveAdapter(mediaAdapters[mediaAdapters.length - 1]);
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
