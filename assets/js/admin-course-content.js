(function () {
    'use strict';

    var root = document.getElementById('admin-course-content');

    if (!root) {
        return;
    }

    var dataUrl = root.getAttribute('data-data-url') || '';
    var writeBase = root.getAttribute('data-write-base') || '';
    var csrf = root.getAttribute('data-csrf') || '';
    var canManage = root.getAttribute('data-can-manage') === '1';
    var blocksSupported = root.getAttribute('data-blocks-supported') === '1';

    var labels = {};

    try {
        labels = JSON.parse(root.getAttribute('data-labels') || '{}') || {};
    } catch (exception) {
        labels = {};
    }

    var sectionsBox = document.getElementById('admin-content-sections');
    var emptyState = document.getElementById('admin-content-empty');
    var errorState = document.getElementById('admin-content-error');
    var errorMessage = document.getElementById('admin-content-error-message');
    var loading = document.getElementById('admin-content-loading');
    var flash = document.getElementById('admin-course-content-flash');
    var placeholder = document.getElementById('builder-placeholder');
    var lessonPanel = document.getElementById('builder-lesson');
    var lessonForm = document.getElementById('builder-lesson-form');
    var blockList = document.getElementById('builder-block-list');
    var blocksEmpty = document.getElementById('builder-blocks-empty');
    var blockTypeSelect = document.getElementById('builder-block-type');
    var statBlocks = root.querySelector('[data-stat-blocks]');

    var sectionTemplate = document.getElementById('admin-section-template');
    var lessonNavTemplate = document.getElementById('admin-lesson-nav-template');
    var blockTemplate = document.getElementById('admin-block-template');
    var fileTemplate = document.getElementById('admin-file-template');

    var sectionDialog = document.getElementById('admin-section-dialog');
    var sectionForm = document.getElementById('admin-section-form');
    var lessonCreateDialog = document.getElementById('admin-lesson-create-dialog');
    var lessonCreateForm = document.getElementById('admin-lesson-create-form');
    var blockDialog = document.getElementById('admin-block-dialog');
    var blockForm = document.getElementById('admin-block-form');
    var blockInlineStatus = blockForm ? blockForm.querySelector('[data-block-inline-status]') : null;
    var filesDialog = document.getElementById('admin-files-dialog');
    var filesInput = document.getElementById('admin-lesson-files');
    var filesList = document.getElementById('admin-files-list');
    var filesEmpty = root.querySelector('[data-files-empty]');
    var fileProgress = root.querySelector('[data-file-progress]');
    var uploadQueueBox = root.querySelector('[data-upload-queue]');
    var uploadQueueList = root.querySelector('[data-upload-queue-list]');
    var uploadBadge = root.querySelector('[data-upload-badge]');
    var libraryDataUrl = root.getAttribute('data-library-url') || '';
    var libraryUploadUrl = root.getAttribute('data-library-upload-url') || '';
    var libraryDialog = document.getElementById('admin-library-dialog');
    var libraryInput = document.getElementById('admin-library-files');
    var libraryList = document.getElementById('admin-library-list');
    var libraryEmpty = root.querySelector('[data-library-empty]');
    var libraryStatus = root.querySelector('[data-library-status]');
    var libraryTemplate = document.getElementById('admin-library-template');

    var state = {
        sections: [],
        busy: false,
        dirty: false,
        populating: false,
        selectedSection: 0,
        selectedLesson: 0,
        autoOpened: false,
        editingSection: null,
        creatingLessonSection: 0,
        filesLesson: 0,
        filesStale: {},
        uploads: [],
        uploadSeq: 0,
        uploadActive: null,
        uploadRefreshTimer: 0,
        libraryItems: [],
        librarySupported: true,
        libraryLoaded: false,
        libraryBusy: false,
        editingBlock: null,
        blockType: 'text',
        editorsReady: false
    };

    function showFlash(message, tone) {
        if (!flash) {
            return;
        }

        flash.textContent = message || '';
        flash.className = 'alert-nv ' + (tone === 'error' ? 'error' : 'ok') + ' admin-courses-flash';
        flash.hidden = !message;
    }

    function setLoading(active) {
        if (loading) {
            loading.hidden = !active;
        }
    }

    function showListError(message) {
        if (errorMessage) {
            errorMessage.textContent = message || labels.error;
        }

        if (errorState) {
            errorState.hidden = false;
        }
    }

    function hideError() {
        if (errorState) {
            errorState.hidden = true;
        }
    }

    function apiMessage(payload, fallback) {
        return payload && payload.error && payload.error.message
            ? payload.error.message
            : fallback;
    }

    function request(url, options) {
        return fetch(url, Object.assign({
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }, options || {})).then(function (response) {
            return response.json().catch(function () {
                return { ok: false, error: { message: labels.error } };
            }).then(function (payload) {
                payload.httpStatus = response.status;

                return payload;
            });
        });
    }

    function post(url, formData) {
        return request(url, { method: 'POST', body: formData });
    }

    function formData(extra) {
        var data = new FormData();

        data.append('_token', csrf);

        if (extra) {
            Object.keys(extra).forEach(function (key) {
                data.append(key, extra[key]);
            });
        }

        return data;
    }

    function findSection(id) {
        for (var index = 0; index < state.sections.length; index++) {
            if (Number(state.sections[index].id) === Number(id)) {
                return state.sections[index];
            }
        }

        return null;
    }

    function findLesson(sectionId, lessonId) {
        var section = findSection(sectionId);

        if (!section) {
            return null;
        }

        var lessons = section.lessons || [];

        for (var index = 0; index < lessons.length; index++) {
            if (Number(lessons[index].id) === Number(lessonId)) {
                return lessons[index];
            }
        }

        return null;
    }

    function currentLesson() {
        return findLesson(state.selectedSection, state.selectedLesson);
    }

    function displayTitle(item) {
        return item.title_ar || '';
    }

    function load(silent) {
        if (state.busy) {
            return Promise.resolve();
        }

        state.busy = true;
        setLoading(!silent);
        hideError();

        return request(dataUrl).then(function (payload) {
            if (!payload.ok) {
                showListError(apiMessage(payload, labels.error));
                return;
            }

            state.sections = payload.data && payload.data.sections ? payload.data.sections : [];
            blocksSupported = payload.data && payload.data.blocks_supported === true;

            if (!state.autoOpened) {
                state.autoOpened = true;

                if (!state.selectedLesson) {
                    for (var s = 0; s < state.sections.length && !state.selectedLesson; s++) {
                        if ((state.sections[s].lessons || []).length > 0) {
                            state.selectedSection = Number(state.sections[s].id);
                            state.selectedLesson = Number(state.sections[s].lessons[0].id);
                        }
                    }
                }
            }

            if (state.selectedLesson && !currentLesson()) {
                state.selectedLesson = 0;
                state.selectedSection = 0;
                state.dirty = false;
            }

            renderSidebar();
            renderLessonPanel();
            updateStats();
            syncBlockControls();

            if (state.filesLesson) {
                renderFiles();
            }
        }).catch(function () {
            showListError(labels.error);
        }).finally(function () {
            state.busy = false;
            setLoading(false);
        });
    }

    function updateStats() {
        var lessons = 0;
        var blocks = 0;

        state.sections.forEach(function (section) {
            lessons += (section.lessons || []).length;
            (section.lessons || []).forEach(function (lesson) {
                blocks += (lesson.blocks || []).length;
            });
        });

        if (statBlocks) {
            statBlocks.textContent = String(blocks);
        }

        var lessonStat = root.querySelector('[data-stat-lessons]');
        var sectionStat = root.querySelector('[data-stat-sections]');

        if (lessonStat) {
            lessonStat.textContent = String(lessons);
        }

        if (sectionStat) {
            sectionStat.textContent = String(state.sections.length);
        }
    }

    function syncBlockControls() {
        root.querySelectorAll('[data-action="add-block"], [data-block-add-wrap]').forEach(function (node) {
            node.hidden = !blocksSupported;
        });
    }

    function renderSidebar() {
        sectionsBox.replaceChildren();
        emptyState.hidden = state.sections.length !== 0;

        state.sections.forEach(function (section) {
            sectionsBox.appendChild(renderSectionNav(section));
        });
    }

    function renderSectionNav(section) {
        var node = sectionTemplate.content.firstElementChild.cloneNode(true);
        node.setAttribute('data-section-id', String(section.id));
        node.querySelector('[data-field="title"]').textContent = displayTitle(section);

        var lessonsBox = node.querySelector('[data-field="lessons"]');
        var noLessons = node.querySelector('[data-field="no-lessons"]');
        var lessons = section.lessons || [];

        lessons.forEach(function (lesson) {
            var button = lessonNavTemplate.content.firstElementChild.cloneNode(true);
            button.setAttribute('data-lesson-id', String(lesson.id));
            button.setAttribute('data-section-id', String(section.id));
            button.querySelector('[data-field="title"]').textContent = displayTitle(lesson);
            var count = (lesson.blocks || []).length;
            button.querySelector('[data-field="blocks"]').textContent = String(count);
            button.querySelector('[data-field="hidden"]').hidden = lesson.is_visible;

            if (Number(lesson.id) === Number(state.selectedLesson)) {
                button.classList.add('is-active');
                button.setAttribute('aria-current', 'true');
            }

            lessonsBox.appendChild(button);
        });

        noLessons.hidden = lessons.length !== 0;

        return node;
    }

    function renderLessonPanel() {
        var lesson = currentLesson();

        if (!lesson) {
            placeholder.hidden = false;
            lessonPanel.hidden = true;
            state.dirty = false;
            setLessonStatus('', false, false);
            return;
        }

        placeholder.hidden = true;
        lessonPanel.hidden = false;

        var section = findSection(state.selectedSection);
        var sectionLabel = lessonPanel.querySelector('[data-lesson-section]');
        var title = lessonPanel.querySelector('[data-lesson-title]');
        var free = lessonPanel.querySelector('[data-lesson-free]');
        var hidden = lessonPanel.querySelector('[data-lesson-hidden]');
        var count = lessonPanel.querySelector('[data-lesson-blocks-count]');

        if (sectionLabel) {
            sectionLabel.textContent = section ? displayTitle(section) : '';
        }

        if (title) {
            title.textContent = displayTitle(lesson);
        }

        if (free) {
            free.textContent = lesson.is_free ? labels.free : labels.paid;
            free.className = 'badge-nv ' + (lesson.is_free ? 'ok' : '');
        }

        if (hidden) {
            hidden.hidden = lesson.is_visible;
        }

        if (count) {
            count.textContent = String((lesson.blocks || []).length);
        }

        if (lessonForm) {
            state.populating = true;
            setField(lessonForm, '[data-lesson-field="title_ar"]', lesson.title_ar);
            setField(lessonForm, '[data-lesson-field="description_ar"]', lesson.description_ar);
            setField(lessonForm, '[data-lesson-field="duration_seconds"]', lesson.duration_seconds !== null ? lesson.duration_seconds : '');
            setField(lessonForm, '[data-lesson-field="is_free"]', lesson.is_free);
            setField(lessonForm, '[data-lesson-field="is_visible"]', lesson.is_visible);
            setField(lessonForm, '[data-lesson-field="attendance_mode"]', lesson.attendance_mode || 'none');
            setField(lessonForm, '[data-lesson-field="content"]', lesson.content || '');
            setField(lessonForm, '[data-lesson-field="content_type"]', lesson.content_type || 'text');
            clearErrors(lessonForm);
            state.populating = false;
            state.dirty = false;
            setLessonStatus('', false, false);
        }

        renderBlocks(lesson);
    }

    function renderBlocks(lesson) {
        blockList.replaceChildren();
        var blocks = lesson.blocks || [];

        blocksEmpty.hidden = blocks.length !== 0;

        blocks.forEach(function (block) {
            var node = blockTemplate.content.firstElementChild.cloneNode(true);
            node.setAttribute('data-block-id', String(block.id));
            node.setAttribute('data-block-type', block.type);
            node.querySelector('[data-field="type"]').textContent = blockTypeLabel(block.type);
            node.querySelector('[data-field="title"]').textContent = block.title || block.title_ar || blockTypeLabel(block.type);
            node.querySelector('[data-field="hidden"]').hidden = block.is_visible;
            node.querySelector('[data-field="meta"]').textContent = blockMeta(block);
            blockList.appendChild(node);
        });
    }

    function blockTypeLabel(type) {
        var map = {
            text: labels.badgeText,
            youtube: labels.badgeYoutube,
            video: labels.badgeVideo,
            image: labels.badgeImage,
            gallery: labels.badgeGallery,
            meeting: labels.badgeMeeting
        };

        return map[type] || type;
    }

    function blockMeta(block) {
        if (block.type === 'text') {
            return plainText(block.body_ar || '').slice(0, 140);
        }

        if (block.type === 'youtube') {
            return block.youtube_id || '';
        }

        if (block.type === 'meeting') {
            return block.meeting_label || '';
        }

        if (block.type === 'video') {
            return block.file ? block.file.name : '';
        }

        return (block.images || []).length + ' ' + labels.image;
    }

    function plainText(html) {
        var wrapper = document.createElement('div');
        wrapper.innerHTML = html;

        return (wrapper.textContent || '').replace(/\s+/g, ' ').trim();
    }

    function syncMeetingFields() {
        if (!blockForm) {
            return;
        }

        var provider = blockForm.querySelector('[data-block-field="meeting_provider"]');
        var hint = blockForm.querySelector('[data-meeting-hint]');
        var urlField = blockForm.querySelector('[data-block-field="meeting_url"]');

        if (!provider || !urlField) {
            return;
        }

        var chosen = provider.value === 'zoom' || provider.value === 'meet';
        urlField.disabled = !chosen;
        urlField.placeholder = !chosen
            ? labels.meetingChoose
            : (provider.value === 'zoom' ? labels.meetingUrlZoom : labels.meetingUrlMeet);

        /* Switching platform clears a link that belongs to the other host. */
        if (chosen && urlField.value) {
            var ok = provider.value === 'zoom'
                ? /^https:\/\/([a-z0-9-]+\.)*zoom\.us\//i.test(urlField.value)
                : /^https:\/\/meet\.google\.com\//i.test(urlField.value);

            if (!ok) {
                urlField.value = '';
            }
        }

        if (hint) {
            hint.textContent = labels.meetingHint;
        }
    }

    function setField(formEl, selector, value) {
        var field = formEl.querySelector(selector);

        if (!field) {
            return;
        }

        if (field.type === 'checkbox') {
            field.checked = !!value;
        } else {
            field.value = value === null || value === undefined ? '' : String(value);
        }
    }

    function clearErrors(formEl) {
        formEl.querySelectorAll('[data-error-for]').forEach(function (node) {
            node.textContent = '';
            node.hidden = true;
        });

        var feedback = formEl.querySelector('[role="alert"]');

        if (feedback) {
            feedback.textContent = '';
            feedback.hidden = true;
        }
    }

    function applyErrors(formEl, fields) {
        Object.keys(fields || {}).forEach(function (field) {
            var node = formEl.querySelector('[data-error-for="' + field + '"]');

            if (node) {
                node.textContent = fields[field];
                node.hidden = false;
            }
        });
    }

    function feedback(formEl, message) {
        var node = formEl.querySelector('[role="alert"]');

        if (node) {
            node.textContent = message || '';
            node.hidden = !message;
            node.className = 'alert-nv error';
        }
    }

    function setLessonStatus(message, busy, isDirty) {
        var node = root.querySelector('[data-lesson-status]');
        var button = lessonForm ? lessonForm.querySelector('[data-role="lesson-save"]') : null;

        if (node) {
            node.textContent = message || (isDirty ? labels.lessonDirty : '');
            node.classList.toggle('is-busy', !!busy);
            node.classList.toggle('is-dirty', !!isDirty);
            node.hidden = !message && !isDirty;
        }

        if (button) {
            button.disabled = !!busy;
            button.textContent = busy ? labels.lessonSaving : labels.lessonSave;
        }
    }

    function markDirty() {
        if (state.populating) {
            return;
        }

        state.dirty = true;
        setLessonStatus(labels.lessonDirty, false, true);
    }

    function selectLesson(sectionId, lessonId) {
        if (state.dirty && !window.confirm(labels.confirmDiscard || '')) {
            return;
        }

        state.selectedSection = Number(sectionId);
        state.selectedLesson = Number(lessonId);
        state.dirty = false;
        renderSidebar();
        renderLessonPanel();

        if (window.matchMedia && window.matchMedia('(max-width: 900px)').matches && lessonPanel) {
            lessonPanel.scrollIntoView({ block: 'start' });
        }
    }

    function ensureEditors() {
        if (state.editorsReady || !window.jQuery || !window.jQuery.fn.trumbowyg) {
            return;
        }

        var $ = window.jQuery;

        (function () {
            var field = 'body_ar';
            var element = blockForm.querySelector('[data-block-field="' + field + '"]');

            if (!element) {
                return;
            }

            $(element).trumbowyg({
                lang: 'ar',
                btns: [
                    ['viewHTML'],
                    ['undo', 'redo'],
                    ['formatting'],
                    ['strong', 'em', 'underline', 'strikethrough'],
                    ['link'],
                    ['justifyLeft', 'justifyCenter', 'justifyRight'],
                    ['unorderedList', 'orderedList'],
                    ['blockquote'],
                    ['table'],
                    ['preformatted'],
                    ['removeformat']
                ],
                btnsDef: {
                    formatting: { dropdown: ['p', 'blockquote', 'h2', 'h3', 'h4'], ico: 'p' }
                },
                plugins: {
                    // Column drag-resizing throws inside the vendored plugin on
                    // some nested table structures; table insert/edit stays on.
                    table: { allowHorizontalResize: false },
                    preformatted: {}
                },
                semantic: true,
                removeformatPasted: true,
                autogrow: true,
                minHeight: 180,
                maxHeight: 460
            });

            var $box = $(element).closest('.trumbowyg-box');

            if ($box.length) {
                $box.attr('dir', 'rtl');
                $box.find('.trumbowyg-editor').attr('dir', 'rtl');
            }
        })();

        state.editorsReady = true;
    }

    function editorHtml(field) {
        var element = blockForm.querySelector('[data-block-field="' + field + '"]');

        if (!element) {
            return '';
        }

        if (window.jQuery && window.jQuery(element).data('trumbowyg')) {
            return window.jQuery(element).trumbowyg('html') || '';
        }

        return element.value || '';
    }

    function setEditorHtml(field, html) {
        var element = blockForm.querySelector('[data-block-field="' + field + '"]');

        if (!element) {
            return;
        }

        if (window.jQuery && window.jQuery(element).data('trumbowyg')) {
            window.jQuery(element).trumbowyg('html', html || '');
        } else {
            element.value = html || '';
        }
    }

    function imageFiles(lesson) {
        return (lesson.files || []).filter(function (file) {
            return file.kind === 'image' && file.state === 'ready';
        });
    }

    function videoFiles(lesson) {
        return (lesson.files || []).filter(function (file) {
            return file.kind === 'video' && file.state === 'ready';
        });
    }

    function fillSelect(select, files, emptyLabel) {
        select.replaceChildren();
        var empty = document.createElement('option');
        empty.value = '';
        empty.textContent = files.length === 0 ? (labels.noFiles || '') : (emptyLabel || '');
        select.appendChild(empty);

        files.forEach(function (file) {
            var option = document.createElement('option');
            option.value = String(file.id);
            option.textContent = file.name;
            select.appendChild(option);
        });
    }

    function fillInsertImageSelects(lesson) {
        var files = imageFiles(lesson);

        blockForm.querySelectorAll('[data-insert-image-for]').forEach(function (select) {
            select.replaceChildren();
            var empty = document.createElement('option');
            empty.value = '';
            empty.textContent = files.length ? (labels.chooseImages || '') : (labels.noFiles || '');
            select.appendChild(empty);

            files.forEach(function (file) {
                var option = document.createElement('option');
                option.value = String(file.id);
                option.textContent = file.name;
                option.setAttribute('data-url', file.url);
                select.appendChild(option);
            });
        });
    }

    function fillImagePicker(lesson, block) {
        var files = imageFiles(lesson);
        var chosen = {};

        (block && block.images ? block.images : []).forEach(function (image) {
            chosen[Number(image.file_id)] = image;
        });

        blockForm.querySelectorAll('[data-image-picker]').forEach(function (picker) {
            picker.replaceChildren();

            files.forEach(function (file) {
                var label = document.createElement('label');
                label.className = 'builder-image-option';

                var checkbox = document.createElement('input');
                checkbox.type = 'checkbox';
                checkbox.setAttribute('data-image-id', String(file.id));
                checkbox.checked = !!chosen[Number(file.id)];

                var img = document.createElement('img');
                img.src = file.thumb_url || file.url;
                img.alt = file.name;
                img.loading = 'lazy';

                var name = document.createElement('span');
                name.className = 'builder-image-name';
                name.textContent = file.name;

                var captions = document.createElement('span');
                captions.className = 'builder-image-captions';

                var captionAr = document.createElement('input');
                captionAr.type = 'text';
                captionAr.maxLength = 300;
                captionAr.placeholder = labels.captionAr || '';
                captionAr.setAttribute('data-caption-field', 'ar');
                captionAr.value = chosen[Number(file.id)] ? (chosen[Number(file.id)].caption_ar || '') : '';

                captions.appendChild(captionAr);
                label.appendChild(checkbox);
                label.appendChild(img);
                label.appendChild(name);
                label.appendChild(captions);
                picker.appendChild(label);
            });

            var noFiles = picker.parentElement.querySelector('[data-block-no-files]');

            if (noFiles) {
                noFiles.hidden = files.length !== 0;
            }
        });
    }

    function openBlock(block, type) {
        var lesson = currentLesson();

        if (!lesson) {
            return;
        }

        state.filesLesson = Number(lesson.id);
        ensureEditors();
        state.editingBlock = block ? Number(block.id) : null;
        state.blockType = type || (block ? block.type : 'text');

        clearErrors(blockForm);
        blockForm.querySelectorAll('[data-block-panel]').forEach(function (panel) {
            panel.hidden = panel.getAttribute('data-block-panel') !== state.blockType;
        });

        setField(blockForm, '[data-block-field="type"]', state.blockType);
        setField(blockForm, '[data-block-field="title_ar"]', block ? block.title_ar : '');
        setField(blockForm, '[data-block-field="youtube_url"]', '');
        setField(blockForm, '[data-block-field="meeting_provider"]',
            block && block.type === 'meeting' ? block.meeting_provider : '');
        setField(blockForm, '[data-block-field="meeting_url"]',
            block && block.type === 'meeting' ? block.meeting_url : '');
        setField(blockForm, '[data-block-field="is_visible"]', block ? block.is_visible : true);
        syncMeetingFields();

        var dialogTitle = blockDialog.querySelector('.auth-card-title');
        var typeLabel = blockDialog.querySelector('[data-block-type-label]');

        if (dialogTitle) {
            dialogTitle.textContent = block ? labels.blockEdit : labels.blockCreate;
        }

        if (typeLabel) {
            typeLabel.textContent = blockTypeLabel(state.blockType);
        }

        setEditorHtml('body_ar', block ? block.body_ar : '');

        var videoSelect = blockForm.querySelector('[data-block-field="file_id"]');
        fillSelect(videoSelect, videoFiles(lesson), labels.chooseVideo);

        if (block && block.type === 'video' && block.file) {
            videoSelect.value = String(block.file.id);
        }

        fillInsertImageSelects(lesson);
        fillImagePicker(lesson, block);

        blockForm.querySelectorAll('[data-image-picker] input[type="checkbox"]').forEach(function (checkbox) {
            checkbox.addEventListener('change', function () {
                if (state.blockType !== 'image') {
                    return;
                }

                if (checkbox.checked) {
                    blockForm.querySelectorAll('[data-image-picker] input[type="checkbox"]').forEach(function (other) {
                        if (other !== checkbox) {
                            other.checked = false;
                        }
                    });
                }
            });
        });

        if (state.blockType === 'youtube' && block) {
            var urlField = blockForm.querySelector('[data-block-field="youtube_url"]');
            urlField.value = 'https://www.youtube.com/watch?v=' + block.youtube_id;
        }

        blockDialog.showModal();
    }

    function submitBlock(event) {
        event.preventDefault();
        clearErrors(blockForm);

        var lesson = currentLesson();

        if (!lesson) {
            return;
        }

        var data = new FormData();
        data.append('_token', csrf);
        data.append('type', state.blockType);
        data.append('title_ar', blockForm.querySelector('[data-block-field="title_ar"]').value || '');
        data.append('is_visible', blockForm.querySelector('[data-block-field="is_visible"]').checked ? '1' : '0');

        if (state.blockType === 'text') {
            data.append('body_ar', editorHtml('body_ar'));
        } else if (state.blockType === 'youtube') {
            data.append('youtube_url', blockForm.querySelector('[data-block-field="youtube_url"]').value || '');
        } else if (state.blockType === 'meeting') {
            data.append('meeting_provider',
                blockForm.querySelector('[data-block-field="meeting_provider"]').value || '');
            data.append('meeting_url',
                blockForm.querySelector('[data-block-field="meeting_url"]').value || '');
        } else if (state.blockType === 'video') {
            data.append('file_id', blockForm.querySelector('[data-block-field="file_id"]').value || '');
        } else {
            var index = 0;

            blockForm.querySelectorAll('[data-image-picker] input[type="checkbox"]').forEach(function (checkbox) {
                if (!checkbox.checked) {
                    return;
                }

                var label = checkbox.closest('.builder-image-option');
                var captionAr = label.querySelector('[data-caption-field="ar"]');

                data.append('images[' + index + '][file_id]', checkbox.getAttribute('data-image-id'));
                data.append('images[' + index + '][caption_ar]', captionAr ? captionAr.value : '');
                index++;
            });
        }

        var url = state.editingBlock === null
            ? writeBase + '/lessons/' + encodeURIComponent(lesson.id) + '/blocks'
            : writeBase + '/blocks/' + encodeURIComponent(state.editingBlock);

        var submit = blockForm.querySelector('[data-role="block-submit"]');
        submit.disabled = true;

        post(url, data).then(function (payload) {
            if (!payload.ok) {
                applyErrors(blockForm, payload.error && payload.error.fields);
                feedback(blockForm, apiMessage(payload, labels.error));
                return;
            }

            if (blockDialog.open) {
                blockDialog.close();
            }

            showFlash(payload.message || labels.blockSaved, 'ok');
            return load(true);
        }).catch(function () {
            feedback(blockForm, labels.error);
        }).finally(function () {
            submit.disabled = false;
        });
    }

    function deleteBlock(blockId) {
        if (!window.confirm(labels.confirmBlock || '')) {
            return;
        }

        post(writeBase + '/blocks/' + encodeURIComponent(blockId) + '/delete', formData()).then(function (payload) {
            if (!payload.ok) {
                showFlash(apiMessage(payload, labels.error), 'error');
                return;
            }

            showFlash(payload.message || labels.deleted, 'ok');
            return load(true);
        }).catch(function () {
            showFlash(labels.error, 'error');
        });
    }

    function moveBlock(blockId, direction) {
        post(writeBase + '/blocks/' + encodeURIComponent(blockId) + '/move', formData({ direction: direction })).then(function (payload) {
            if (!payload.ok) {
                showFlash(apiMessage(payload, labels.error), 'error');
                return;
            }

            return load(true);
        }).catch(function () {
            showFlash(labels.error, 'error');
        });
    }

    function openSection(section) {
        clearErrors(sectionForm);
        state.editingSection = section ? Number(section.id) : null;

        setField(sectionForm, '[data-section-field="title_ar"]', section ? section.title_ar : '');
        setField(sectionForm, '[data-section-field="summary_ar"]', section ? section.summary_ar : '');

        var title = sectionDialog.querySelector('[data-section-title]');
        var submit = sectionForm.querySelector('[data-role="section-submit"]');

        if (title) {
            title.textContent = section ? labels.editSection : labels.createSection;
        }

        if (submit) {
            submit.textContent = section ? labels.editSection : labels.createSection;
        }

        sectionDialog.showModal();
    }

    function submitSection(event) {
        event.preventDefault();
        clearErrors(sectionForm);

        var data = new FormData(sectionForm);
        data.append('_token', csrf);

        var url = writeBase + '/sections';

        if (state.editingSection !== null) {
            url += '/' + encodeURIComponent(state.editingSection);
        }

        var submit = sectionForm.querySelector('[data-role="section-submit"]');
        submit.disabled = true;

        post(url, data).then(function (payload) {
            if (!payload.ok) {
                applyErrors(sectionForm, payload.error && payload.error.fields);
                feedback(sectionForm, apiMessage(payload, labels.error));
                return;
            }

            if (sectionDialog.open) {
                sectionDialog.close();
            }

            showFlash(payload.message || labels.saved, 'ok');
            return load(true);
        }).catch(function () {
            feedback(sectionForm, labels.error);
        }).finally(function () {
            submit.disabled = false;
        });
    }

    function openLessonCreate(sectionId) {
        clearErrors(lessonCreateForm);
        state.creatingLessonSection = Number(sectionId);
        lessonCreateForm.reset();
        var visible = lessonCreateForm.querySelector('[name="is_visible"]');

        if (visible) {
            visible.checked = true;
        }

        lessonCreateDialog.showModal();
    }

    function submitLessonCreate(event) {
        event.preventDefault();
        clearErrors(lessonCreateForm);

        var data = new FormData(lessonCreateForm);
        data.append('_token', csrf);
        data.set('is_free', lessonCreateForm.querySelector('[name="is_free"]').checked ? '1' : '0');
        data.set('is_visible', lessonCreateForm.querySelector('[name="is_visible"]').checked ? '1' : '0');

        var submit = lessonCreateForm.querySelector('[data-role="lesson-create-submit"]');
        submit.disabled = true;

        post(writeBase + '/sections/' + encodeURIComponent(state.creatingLessonSection) + '/lessons', data).then(function (payload) {
            if (!payload.ok) {
                applyErrors(lessonCreateForm, payload.error && payload.error.fields);
                feedback(lessonCreateForm, apiMessage(payload, labels.error));
                return;
            }

            var newId = payload.data && payload.data.id ? Number(payload.data.id) : 0;

            if (lessonCreateDialog.open) {
                lessonCreateDialog.close();
            }

            showFlash(payload.message || labels.saved, 'ok');

            return load(true).then(function () {
                if (newId) {
                    selectLesson(state.creatingLessonSection, newId);
                }
            });
        }).catch(function () {
            feedback(lessonCreateForm, labels.error);
        }).finally(function () {
            submit.disabled = false;
        });
    }

    function submitLesson(event) {
        event.preventDefault();

        var lesson = currentLesson();

        if (!lesson || !lessonForm) {
            return;
        }

        clearErrors(lessonForm);

        var data = new FormData(lessonForm);
        data.append('_token', csrf);
        data.set('is_free', lessonForm.querySelector('[data-lesson-field="is_free"]').checked ? '1' : '0');
        data.set('is_visible', lessonForm.querySelector('[data-lesson-field="is_visible"]').checked ? '1' : '0');
        data.set('content', lessonForm.querySelector('[data-lesson-field="content"]').value || '');
        data.set('content_type', lessonForm.querySelector('[data-lesson-field="content_type"]').value || 'text');

        setLessonStatus(labels.lessonSaving, true, true);

        post(writeBase + '/lessons/' + encodeURIComponent(lesson.id), data).then(function (payload) {
            if (!payload.ok) {
                applyErrors(lessonForm, payload.error && payload.error.fields);
                feedback(lessonForm, apiMessage(payload, labels.error));
                setLessonStatus('', false, true);
                return;
            }

            state.dirty = false;
            setLessonStatus(labels.lessonSaved, false, false);
            showFlash(payload.message || labels.saved, 'ok');
            return load(true).then(function () {
                setLessonStatus(labels.lessonSaved, false, false);
            });
        }).catch(function () {
            feedback(lessonForm, labels.error);
            setLessonStatus('', false, true);
        });
    }

    function saveLesson() {
        if (!lessonForm) {
            return;
        }

        if (typeof lessonForm.requestSubmit === 'function') {
            lessonForm.requestSubmit();
        } else {
            submitLesson(new Event('submit'));
        }
    }

    function findLessonById(lessonId) {
        for (var s = 0; s < state.sections.length; s++) {
            var lessons = state.sections[s].lessons || [];

            for (var l = 0; l < lessons.length; l++) {
                if (Number(lessons[l].id) === Number(lessonId)) {
                    return lessons[l];
                }
            }
        }

        return null;
    }

    function lessonFilesFromSections(sections, lessonId) {
        var rows = Array.isArray(sections) ? sections : [];

        for (var s = 0; s < rows.length; s++) {
            var lessons = rows[s].lessons || [];

            for (var l = 0; l < lessons.length; l++) {
                if (Number(lessons[l].id) === Number(lessonId)) {
                    return lessons[l].files || [];
                }
            }
        }

        return [];
    }

    function openFiles() {
        var lesson = currentLesson();

        if (!lesson) {
            return;
        }

        state.filesLesson = Number(lesson.id);
        filesInput.value = '';
        renderFiles();
        renderUploadQueue();
        updateUploadBadge();
        filesDialog.showModal();

        if (state.filesStale[state.filesLesson]) {
            refreshFilesFromServer();
        }
    }

    function renderFiles() {
        var lesson = currentLesson();
        var files = lesson && lesson.files ? lesson.files : [];

        filesList.replaceChildren();
        filesEmpty.hidden = files.length !== 0;

        files.forEach(function (file) {
            var node = fileTemplate.content.firstElementChild.cloneNode(true);
            node.setAttribute('data-file-id', String(file.id));
            node.querySelector('[data-field="name"]').textContent = file.name;
            node.querySelector('[data-field="meta"]').textContent = formatSize(file.size_bytes)
                + ' · ' + (file.kind === 'image' ? labels.image : labels.video);
            var stateBadge = node.querySelector('[data-field="state"]');
            stateBadge.textContent = file.state === 'failed' ? labels.failed : labels.ready;
            stateBadge.className = 'badge-nv ' + (file.state === 'failed' ? 'warn' : 'ok');

            var visual = node.querySelector('[data-field="visual"]');

            if (file.kind === 'image') {
                var img = document.createElement('img');
                img.src = file.thumb_url || file.url;
                img.alt = file.name;
                img.loading = 'lazy';
                visual.appendChild(img);
            } else {
                var video = document.createElement('video');
                video.controls = true;
                video.preload = 'metadata';
                var source = document.createElement('source');
                source.src = file.url;
                source.type = file.mime;
                video.appendChild(source);
                visual.appendChild(video);
            }

            filesList.appendChild(node);
        });

        renderUploadQueue();
    }

    function openLibrary() {
        if (!libraryDialog) {
            return;
        }

        if (!libraryDialog.open) {
            libraryDialog.showModal();
        }

        loadLibrary();
    }

    function loadLibrary() {
        if (!libraryDataUrl) {
            return;
        }

        if (libraryStatus) {
            libraryStatus.hidden = false;
            libraryStatus.textContent = labels.libraryLoading || labels.uploading || '';
        }

        request(libraryDataUrl).then(function (payload) {
            if (!payload || payload.ok !== true) {
                state.librarySupported = false;
                renderLibrary();
                showLibraryStatus(apiMessage(payload, labels.error), true);
                return;
            }

            var data = payload.data || {};
            state.librarySupported = data.supported !== false;
            state.libraryItems = Array.isArray(data.items) ? data.items : [];
            state.libraryLoaded = true;
            renderLibrary();
            showLibraryStatus('', false);
        }).catch(function () {
            state.librarySupported = false;
            renderLibrary();
            showLibraryStatus(labels.error, true);
        });
    }

    function showLibraryStatus(message, isError) {
        if (!libraryStatus) {
            return;
        }

        libraryStatus.textContent = message || '';
        libraryStatus.hidden = !message;
        libraryStatus.className = 'admin-file-empty' + (isError ? ' admin-library-error' : '');
    }

    function renderLibrary() {
        if (!libraryList) {
            return;
        }

        libraryList.replaceChildren();
        var items = state.libraryItems || [];
        var unavailable = !state.librarySupported;

        if (libraryEmpty) {
            libraryEmpty.hidden = unavailable || items.length !== 0;
            libraryEmpty.textContent = unavailable ? labels.libraryUnavailable : labels.libraryEmpty;
        }

        if (libraryInput) {
            libraryInput.disabled = unavailable;
        }

        items.forEach(function (item) {
            if (!libraryTemplate) {
                return;
            }

            var node = libraryTemplate.content.firstElementChild.cloneNode(true);
            node.setAttribute('data-library-id', String(item.id));
            node.querySelector('[data-field="name"]').textContent = item.name;
            node.querySelector('[data-field="meta"]').textContent = formatSize(item.size_bytes)
                + ' · ' + (item.kind === 'image' ? labels.image : labels.video);

            var stateBadge = node.querySelector('[data-field="state"]');
            stateBadge.textContent = item.state === 'failed' ? labels.failed : labels.ready;
            stateBadge.className = 'badge-nv ' + (item.state === 'failed' ? 'warn' : 'ok');

            var visual = node.querySelector('[data-field="visual"]');

            if (item.kind === 'image') {
                var img = document.createElement('img');
                img.src = item.thumb_url || item.url;
                img.alt = item.name;
                img.loading = 'lazy';
                visual.appendChild(img);
            } else {
                var video = document.createElement('video');
                video.controls = true;
                video.preload = 'metadata';
                var source = document.createElement('source');
                source.src = item.url;
                source.type = item.mime;
                video.appendChild(source);
                visual.appendChild(video);
            }

            var attach = node.querySelector('[data-action="library-attach"]');
            var remove = node.querySelector('[data-action="library-delete"]');

            if (attach) {
                attach.disabled = !canManage || !state.filesLesson;
            }

            if (remove) {
                remove.disabled = !canManage;
            }

            libraryList.appendChild(node);
        });
    }

    function uploadLibraryFiles() {
        if (!libraryInput || !libraryUploadUrl) {
            return;
        }

        var files = Array.prototype.slice.call(libraryInput.files || []);

        if (files.length === 0) {
            return;
        }

        if (state.libraryBusy) {
            return;
        }

        state.libraryBusy = true;
        var data = formData();

        files.forEach(function (file) {
            data.append('files[]', file, file.name);
        });

        showLibraryStatus(labels.uploading, false);

        post(libraryUploadUrl, data).then(function (payload) {
            state.libraryBusy = false;
            libraryInput.value = '';

            if (!payload || payload.ok !== true) {
                showLibraryStatus(apiMessage(payload, labels.error), true);
                showFlash(apiMessage(payload, labels.error), 'error');
                return;
            }

            showFlash(payload.message || labels.deleted, 'ok');
            loadLibrary();
        }).catch(function () {
            state.libraryBusy = false;
            libraryInput.value = '';
            showLibraryStatus(labels.error, true);
            showFlash(labels.error, 'error');
        });
    }

    function attachLibraryItem(mediaId) {
        if (!state.filesLesson || !writeBase) {
            return;
        }

        var url = writeBase + '/lessons/' + encodeURIComponent(state.filesLesson)
            + '/library/' + encodeURIComponent(mediaId);

        post(url, formData()).then(function (payload) {
            if (!payload || payload.ok !== true) {
                showFlash(apiMessage(payload, labels.error), 'error');
                return;
            }

            showFlash(payload.message || labels.libraryAttached, 'ok');

            if (libraryDialog && libraryDialog.open) {
                libraryDialog.close();
            }

            refreshFilesFromServer();
        }).catch(function () {
            showFlash(labels.error, 'error');
        });
    }

    function deleteLibraryItem(mediaId) {
        if (!libraryUploadUrl || !window.confirm(labels.libraryDeleteConfirm || '')) {
            return;
        }

        post(libraryUploadUrl + '/' + encodeURIComponent(mediaId) + '/delete', formData()).then(function (payload) {
            if (!payload || payload.ok !== true) {
                showFlash(apiMessage(payload, labels.error), 'error');
                return;
            }

            showFlash(payload.message || labels.deleted, 'ok');
            loadLibrary();
        }).catch(function () {
            showFlash(labels.error, 'error');
        });
    }

    function formatSize(bytes) {
        var size = parseInt(bytes, 10) || 0;

        if (size >= 1048576) {
            return (size / 1048576).toFixed(1) + ' MB';
        }

        return Math.max(1, Math.round(size / 1024)) + ' KB';
    }

    function formatCount(template, count) {
        return String(template || '').split(':count').join(String(count));
    }

    function uploadItemsForLesson() {
        return state.uploads.filter(function (item) {
            return Number(item.lessonId) === Number(state.filesLesson);
        });
    }

    function uploadStatusInfo(item) {
        if (item.status === 'ready') {
            return { text: labels.ready, tone: 'ok' };
        }

        if (item.status === 'failed') {
            return { text: labels.uploadFailed, tone: 'fail' };
        }

        if (item.status === 'uploading') {
            return { text: labels.uploading, tone: '' };
        }

        if (item.status === 'processing') {
            return { text: labels.processing, tone: '' };
        }

        if (item.status === 'checking') {
            return { text: labels.checking, tone: '' };
        }

        return { text: labels.queued, tone: '' };
    }

    function renderUploadQueue() {
        if (!uploadQueueBox || !uploadQueueList) {
            return;
        }

        var items = uploadItemsForLesson();
        uploadQueueBox.hidden = items.length === 0;
        uploadQueueList.replaceChildren();

        items.forEach(function (item) {
            uploadQueueList.appendChild(renderUploadRow(item));
        });

        if (fileProgress) {
            var active = countUploads('active');
            var failed = countUploads('failed');

            fileProgress.hidden = active === 0 && failed === 0;
            fileProgress.textContent = active > 0
                ? formatCount(labels.activeUploads, active)
                : (failed > 0 ? formatCount(labels.failedUploads, failed) : '');
        }
    }

    function renderUploadRow(item) {
        var info = uploadStatusInfo(item);
        var row = document.createElement('div');
        row.className = 'admin-upload-row is-' + item.status;
        row.setAttribute('role', 'listitem');
        row.setAttribute('data-upload-id', String(item.id));

        var head = document.createElement('div');
        head.className = 'admin-upload-row-head';

        var text = document.createElement('div');
        text.className = 'admin-upload-row-text';

        var name = document.createElement('strong');
        name.textContent = item.name;
        text.appendChild(name);

        var meta = document.createElement('span');
        meta.className = 'admin-upload-meta';
        meta.textContent = (item.kind === 'image' ? labels.image : labels.video)
            + ' · ' + formatSize(item.size);
        text.appendChild(meta);

        if (item.status === 'failed' && item.error) {
            var error = document.createElement('span');
            error.className = 'admin-upload-error';
            error.textContent = item.error;
            text.appendChild(error);
        }

        head.appendChild(text);

        var badge = document.createElement('span');
        badge.className = 'badge-nv' + (info.tone ? ' ' + info.tone : '');
        badge.textContent = info.text;
        badge.setAttribute('data-field', 'status');
        head.appendChild(badge);
        row.appendChild(head);

        var bar = document.createElement('progress');
        bar.className = 'admin-upload-progress';
        bar.max = 100;
        bar.value = Math.max(0, Math.min(100, parseInt(item.progress, 10) || 0));
        bar.setAttribute('aria-label', info.text);
        row.appendChild(bar);

        if (item.status === 'failed' || item.status === 'ready') {
            var actions = document.createElement('div');
            actions.className = 'admin-upload-actions';

            if (item.status === 'failed') {
                var retry = document.createElement('button');
                retry.className = 'btn btn-ghost btn-sm admin-upload-action';
                retry.type = 'button';
                retry.setAttribute('data-action', 'upload-retry');
                retry.setAttribute('data-upload-id', String(item.id));
                retry.textContent = labels.retry;
                actions.appendChild(retry);
            }

            var dismiss = document.createElement('button');
            dismiss.className = 'btn btn-ghost btn-sm admin-upload-action';
            dismiss.type = 'button';
            dismiss.setAttribute('data-action', 'upload-dismiss');
            dismiss.setAttribute('data-upload-id', String(item.id));
            dismiss.textContent = labels.dismiss;
            actions.appendChild(dismiss);

            row.appendChild(actions);
        }

        return row;
    }

    function patchUploadProgress(item) {
        if (!uploadQueueList) {
            return;
        }

        var row = uploadQueueList.querySelector('[data-upload-id="' + item.id + '"]');

        if (!row) {
            return;
        }

        var bar = row.querySelector('progress');

        if (bar) {
            bar.value = Math.max(0, Math.min(100, parseInt(item.progress, 10) || 0));
        }
    }

    function countUploads(kind) {
        var count = 0;

        state.uploads.forEach(function (item) {
            if (kind === 'active') {
                if (item.status === 'queued' || item.status === 'uploading'
                    || item.status === 'processing' || item.status === 'checking') {
                    count++;
                }
            } else if (item.status === 'failed') {
                count++;
            }
        });

        return count;
    }

    function updateUploadBadge() {
        if (!uploadBadge) {
            return;
        }

        var active = countUploads('active');
        var failed = countUploads('failed');
        var parts = [];

        if (active > 0) {
            parts.push(formatCount(labels.activeUploads, active));
        }

        if (failed > 0) {
            parts.push(formatCount(labels.failedUploads, failed));
        }

        uploadBadge.hidden = parts.length === 0;
        uploadBadge.textContent = parts.join(' · ');
        uploadBadge.className = 'admin-upload-badge' + (failed > 0 ? ' is-warning' : '');
        updateInlineStatus();
    }

    function enqueueFiles() {
        enqueueFileList(filesInput.files, Number(state.filesLesson), false);
        filesInput.value = '';
    }

    function enqueueInlineFiles(event) {
        var input = event.currentTarget;
        var lesson = currentLesson();

        if (!input || !lesson) {
            return;
        }

        enqueueFileList(input.files, Number(lesson.id), true);
        input.value = '';
    }

    function enqueueFileList(files, lessonId, inline) {
        if (!files || files.length === 0 || !lessonId) {
            return;
        }

        var lesson = findLessonById(lessonId);
        var pendingNames = {};

        state.filesLesson = lessonId;
        state.filesStale[lessonId] = true;

        Array.prototype.forEach.call(files, function (file) {
            var name = String(file.name || 'file');
            var baseline = 0;

            ((lesson && lesson.files) || []).forEach(function (existing) {
                if (String(existing.name) === name) {
                    baseline++;
                }
            });

            state.uploads.forEach(function (existing) {
                if (state.filesStale[lessonId]
                    && Number(existing.lessonId) === lessonId
                    && existing.name === name
                    && existing.status === 'ready') {
                    baseline++;
                }
            });

            baseline += pendingNames[name] || 0;
            pendingNames[name] = (pendingNames[name] || 0) + 1;

            state.uploadSeq++;
            state.uploads.push({
                id: state.uploadSeq,
                lessonId: lessonId,
                file: file,
                name: name,
                size: Number(file.size) || 0,
                kind: String(file.type || '').indexOf('image/') === 0 ? 'image' : 'video',
                status: 'queued',
                progress: 0,
                error: '',
                uncertain: false,
                baselineMatches: baseline,
                inline: inline === true,
                xhr: null
            });
        });

        renderUploadQueue();
        updateUploadBadge();
        updateInlineStatus();
        pumpUploads();
    }

    function updateInlineStatus() {
        if (!blockInlineStatus) {
            return;
        }

        var lessonId = Number(state.filesLesson);
        var items = state.uploads.filter(function (item) {
            return item.inline === true && Number(item.lessonId) === lessonId;
        });

        if (items.length === 0 || !blockDialog || !blockDialog.open) {
            blockInlineStatus.hidden = true;
            blockInlineStatus.textContent = '';
            return;
        }

        var active = 0;
        var failed = 0;
        var ready = 0;

        items.forEach(function (item) {
            if (item.status === 'failed') {
                failed++;
            } else if (item.status === 'ready') {
                ready++;
            } else {
                active++;
            }
        });

        blockInlineStatus.hidden = active === 0 && failed === 0 && ready === 0;

        if (active > 0) {
            blockInlineStatus.textContent = formatCount(labels.blockInlineUploading, active);
        } else if (failed > 0) {
            blockInlineStatus.textContent = formatCount(labels.blockInlineFailed, failed);
        } else if (ready > 0) {
            blockInlineStatus.textContent = formatCount(labels.blockInlineReady, ready);
        }
    }

    function pumpUploads() {
        if (state.uploadActive) {
            return;
        }

        var next = null;

        for (var index = 0; index < state.uploads.length; index++) {
            if (state.uploads[index].status === 'queued') {
                next = state.uploads[index];
                break;
            }
        }

        if (!next) {
            updateUploadBadge();
            return;
        }

        state.uploadActive = next;
        uploadFile(next);
    }

    function uploadFile(item) {
        item.status = 'uploading';
        item.progress = 0;
        item.error = '';
        item.uncertain = false;
        renderUploadQueue();
        updateUploadBadge();

        var data = formData();
        var xhr = new XMLHttpRequest();

        if (item.kind === 'video' && item.size > 8 * 1024 * 1024) {
            uploadChunked(item);
            return;
        }

        data.append('files[]', item.file, item.name);
        item.xhr = xhr;
        xhr.open('POST', writeBase + '/lessons/' + encodeURIComponent(item.lessonId) + '/files');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

        xhr.upload.onprogress = function (event) {
            if (!event.lengthComputable) {
                return;
            }

            item.progress = Math.round((event.loaded / event.total) * 100);
            patchUploadProgress(item);
        };

        xhr.upload.onload = function () {
            if (item.status !== 'uploading') {
                return;
            }

            item.status = 'processing';
            item.progress = 100;
            renderUploadQueue();
        };

        xhr.onload = function () {
            item.xhr = null;

            var payload = null;

            try {
                payload = JSON.parse(xhr.responseText);
            } catch (exception) {
                payload = null;
            }

            if (xhr.status >= 200 && xhr.status < 300 && payload && payload.ok) {
                markUploadReady(item);
                settleUpload(item);
                return;
            }

            if (xhr.status >= 400 && xhr.status < 500) {
                item.error = apiMessage(payload, labels.uploadFailed);
                failUpload(item, item.error, false);
                settleUpload(item);
                return;
            }

            verifyUpload(item);
        };

        xhr.onerror = function () {
            item.xhr = null;
            verifyUpload(item);
        };

        xhr.onabort = function () {
            item.xhr = null;
            item.error = labels.uploadFailed;
            failUpload(item, item.error, true);
            settleUpload(item);
        };

        xhr.send(data);
    }

    function chunkedPost(url, data, onProgress) {
        return new Promise(function (resolve) {
            var xhr = new XMLHttpRequest();

            xhr.open('POST', url);
            xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

            if (onProgress) {
                xhr.upload.onprogress = onProgress;
            }

            xhr.onload = function () {
                var payload = null;

                try {
                    payload = JSON.parse(xhr.responseText);
                } catch (e) {
                    payload = null;
                }

                if (!payload) {
                    payload = { ok: false, status: xhr.status, error: { message: labels.uploadFailed } };
                }

                payload.httpStatus = xhr.status;
                resolve(payload);
            };

            xhr.onerror = function () {
                resolve({ ok: false, network: true, error: { message: labels.uploadFailed } });
            };

            xhr.send(data);
        });
    }

    function uploadChunked(item) {
        var base = writeBase + '/lessons/' + encodeURIComponent(item.lessonId) + '/uploads/';
        var chunkSize = 4 * 1024 * 1024;
        var total = Math.max(1, item.size);
        var token = '';

        chunkedPost(base + 'init', formData({
            name: item.name,
            size: item.size,
            type: item.file.type || ''
        })).then(function (payload) {
            var initData = payload && payload.data ? payload.data : {};
            var tokenValue = initData.token || payload.token || '';

            if (!payload.ok || !tokenValue) {
                throw new Error(apiMessage(payload, labels.uploadFailed));
            }

            token = tokenValue;
            chunkSize = Math.max(65536, parseInt(initData.chunk_size, 10) || chunkSize);

            var chunks = Math.ceil(item.size / chunkSize);
            var index = 0;

            function sendNext() {
                if (index >= chunks) {
                    return chunkedPost(base + 'complete', formData({ token: token }));
                }

                var start = index * chunkSize;
                var blob = item.file.slice(start, Math.min(item.size, start + chunkSize));
                var data = formData({ token: token, index: index });

                data.append('chunk', blob, 'chunk-' + index);

                return chunkedPost(base + 'chunk', data, function (event) {
                    if (!event.lengthComputable) {
                        return;
                    }

                    item.progress = Math.round(((start + event.loaded) / total) * 100);
                    patchUploadProgress(item);
                }).then(function (result) {
                    if (!result.ok) {
                        throw new Error(apiMessage(result, labels.uploadFailed));
                    }

                    index++;
                    item.progress = Math.round((index / chunks) * 100);
                    patchUploadProgress(item);

                    return sendNext();
                });
            }

            return sendNext();
        }).then(function (payload) {
            if (payload && payload.ok) {
                markUploadReady(item);
                settleUpload(item);
                return;
            }

            if (payload && payload.network) {
                verifyUpload(item);
                return;
            }

            failUpload(item, apiMessage(payload, labels.uploadFailed), false);
            settleUpload(item);
        }).catch(function (error) {
            failUpload(item, error && error.message ? error.message : labels.uploadFailed, false);
            settleUpload(item);
        });
    }

    function markUploadReady(item) {
        item.status = 'ready';
        item.progress = 100;
        item.error = '';
        item.uncertain = false;
        state.filesStale[Number(item.lessonId)] = true;
        renderUploadQueue();
        updateUploadBadge();
    }

    function failUpload(item, message, uncertain) {
        item.status = 'failed';
        item.error = message || labels.uploadFailed;
        item.uncertain = uncertain === true;
        renderUploadQueue();
        updateUploadBadge();
    }

    function settleUpload(item) {
        if (state.uploadActive === item) {
            state.uploadActive = null;
        }

        renderUploadQueue();
        updateUploadBadge();
        scheduleUploadRefresh();
        pumpUploads();
    }

    function verifyUpload(item) {
        item.status = 'checking';
        item.progress = 100;
        item.error = '';
        renderUploadQueue();
        updateUploadBadge();

        window.setTimeout(function () {
            reconcileUpload(item).then(function (found) {
                if (found) {
                    markUploadReady(item);
                } else {
                    failUpload(item, labels.uploadFailed, true);
                }

                settleUpload(item);
            }).catch(function () {
                failUpload(item, labels.uploadFailed, true);
                settleUpload(item);
            });
        }, 1200);
    }

    function reconcileUpload(item) {
        return request(dataUrl).then(function (payload) {
            if (!payload || !payload.ok) {
                throw new Error('reconcile_failed');
            }

            var files = lessonFilesFromSections(
                payload.data && payload.data.sections ? payload.data.sections : [],
                item.lessonId
            );
            var matches = 0;

            files.forEach(function (file) {
                if (String(file.name) === item.name) {
                    matches++;
                }
            });

            return matches > item.baselineMatches;
        });
    }

    function retryUpload(item) {
        if (!item) {
            return;
        }

        if (item.uncertain) {
            item.status = 'checking';
            item.progress = 100;
            item.error = '';
            renderUploadQueue();
            updateUploadBadge();

            reconcileUpload(item).then(function (found) {
                if (found) {
                    markUploadReady(item);
                } else {
                    item.status = 'queued';
                    item.progress = 0;
                    item.error = '';
                    item.uncertain = false;
                }

                renderUploadQueue();
                updateUploadBadge();
                scheduleUploadRefresh();
                pumpUploads();
            }).catch(function () {
                failUpload(item, labels.uploadFailed, true);
                pumpUploads();
            });

            return;
        }

        item.status = 'queued';
        item.progress = 0;
        item.error = '';
        renderUploadQueue();
        updateUploadBadge();
        pumpUploads();
    }

    function dismissUpload(item) {
        if (!item) {
            return;
        }

        state.uploads = state.uploads.filter(function (entry) {
            return entry !== item;
        });
        renderUploadQueue();
        updateUploadBadge();
    }

    function findUploadById(uploadId) {
        for (var index = 0; index < state.uploads.length; index++) {
            if (Number(state.uploads[index].id) === Number(uploadId)) {
                return state.uploads[index];
            }
        }

        return null;
    }

    function refreshBlockPickers(lesson) {
        if (!blockForm || !blockDialog || !blockDialog.open || !lesson) {
            return;
        }

        var videoSelect = blockForm.querySelector('[data-block-field="file_id"]');
        var currentVideo = videoSelect ? videoSelect.value : '';
        fillSelect(videoSelect, videoFiles(lesson), labels.chooseVideo);

        if (currentVideo !== '') {
            videoSelect.value = currentVideo;
        }

        var chosen = {};
        blockForm.querySelectorAll('[data-image-picker] input[type="checkbox"]:checked').forEach(function (checkbox) {
            var caption = checkbox.closest('label')
                ? checkbox.closest('label').querySelector('[data-caption-field]')
                : null;
            chosen[checkbox.getAttribute('data-image-id')] = caption ? caption.value : '';
        });

        var insert = blockForm.querySelector('[data-insert-image-for]');
        var currentInsert = insert ? insert.value : '';

        fillInsertImageSelects(lesson);
        fillImagePicker(lesson, null);

        if (insert && currentInsert !== '') {
            insert.value = currentInsert;
        }

        Object.keys(chosen).forEach(function (id) {
            var checkbox = blockForm.querySelector('[data-image-id="' + id + '"]');

            if (!checkbox) {
                return;
            }

            checkbox.checked = true;
            var caption = checkbox.closest('label')
                ? checkbox.closest('label').querySelector('[data-caption-field]')
                : null;

            if (caption) {
                caption.value = chosen[id];
            }
        });
    }

    function refreshFilesFromServer() {
        var lessonId = Number(state.filesLesson);

        return request(dataUrl).then(function (payload) {
            if (!payload || !payload.ok) {
                return false;
            }

            var files = lessonFilesFromSections(
                payload.data && payload.data.sections ? payload.data.sections : [],
                lessonId
            );
            var lesson = findLessonById(lessonId);

            if (lesson) {
                lesson.files = files;
            }

            if (lessonId === Number(state.filesLesson)) {
                delete state.filesStale[lessonId];

                if (filesDialog && filesDialog.open) {
                    renderFiles();
                }

                refreshBlockPickers(lesson);
            }

            return true;
        }).catch(function () {
            return false;
        });
    }

    function scheduleUploadRefresh() {
        var dialogOpen = (filesDialog && filesDialog.open)
            || (blockDialog && blockDialog.open);

        if (!state.filesStale[state.filesLesson] || !dialogOpen) {
            return;
        }

        window.clearTimeout(state.uploadRefreshTimer);
        state.uploadRefreshTimer = window.setTimeout(function () {
            if ((filesDialog && filesDialog.open) || (blockDialog && blockDialog.open)) {
                refreshFilesFromServer();
            }
        }, 250);
    }

    function deleteFile(fileId) {
        if (!window.confirm(labels.confirmFile || '')) {
            return;
        }

        post(writeBase + '/files/' + encodeURIComponent(fileId) + '/delete', formData()).then(function (payload) {
            if (!payload.ok) {
                showFlash(apiMessage(payload, labels.error), 'error');
                return;
            }

            showFlash(payload.message || labels.deleted, 'ok');
            return load(true).then(renderFiles);
        }).catch(function () {
            showFlash(labels.error, 'error');
        });
    }

    function move(kind, id, direction) {
        var url = kind === 'section'
            ? writeBase + '/sections/' + encodeURIComponent(id) + '/move'
            : writeBase + '/lessons/' + encodeURIComponent(id) + '/move';

        post(url, formData({ direction: direction })).then(function (payload) {
            if (!payload.ok) {
                showFlash(apiMessage(payload, labels.error), 'error');
                return;
            }

            return load(true);
        }).catch(function () {
            showFlash(labels.error, 'error');
        });
    }

    function removeLesson(sectionId, lessonId) {
        if (!window.confirm(labels.confirmLesson || '')) {
            return;
        }

        post(writeBase + '/lessons/' + encodeURIComponent(lessonId) + '/delete', formData()).then(function (payload) {
            if (!payload.ok) {
                showFlash(apiMessage(payload, labels.error), 'error');
                return;
            }

            state.selectedLesson = 0;
            state.selectedSection = 0;
            state.dirty = false;
            showFlash(payload.message || labels.deleted, 'ok');
            return load(true);
        }).catch(function () {
            showFlash(labels.error, 'error');
        });
    }

    function removeSection(sectionId) {
        if (!window.confirm(labels.confirmSection || '')) {
            return;
        }

        post(writeBase + '/sections/' + encodeURIComponent(sectionId) + '/delete', formData()).then(function (payload) {
            if (!payload.ok) {
                showFlash(apiMessage(payload, labels.error), 'error');
                return;
            }

            state.selectedLesson = 0;
            state.selectedSection = 0;
            state.dirty = false;
            showFlash(payload.message || labels.deleted, 'ok');
            return load(true);
        }).catch(function () {
            showFlash(labels.error, 'error');
        });
    }

    function insertImage(button) {
        var wrapper = button.closest('.builder-insert-image');
        var select = wrapper ? wrapper.querySelector('select') : null;
        var field = select ? select.getAttribute('data-insert-image-for') : '';

        if (!select || !select.value || !field) {
            return;
        }

        var option = select.options[select.selectedIndex];
        var url = option.getAttribute('data-url') || '';
        var element = blockForm.querySelector('[data-block-field="' + field + '"]');

        if (!url || !element) {
            return;
        }

        if (window.jQuery && window.jQuery(element).data('trumbowyg')) {
            window.jQuery(element).trumbowyg('execCmd', {
                cmd: 'insertHTML',
                param: '<img src="' + url + '" alt="">'
            });
        }
    }

    if (canManage) {
        root.addEventListener('click', function (event) {
            var target = event.target;

            if (!target || !target.closest) {
                return;
            }

            var button = target.closest('[data-action]');
            var action = button ? button.getAttribute('data-action') : '';

            if (!action) {
                return;
            }

            var sectionNode = target.closest('[data-section-id]');
            var sectionId = sectionNode ? parseInt(sectionNode.getAttribute('data-section-id'), 10) || 0 : 0;
            var lessonNode = target.closest('[data-lesson-id]');
            var lessonId = lessonNode ? parseInt(lessonNode.getAttribute('data-lesson-id'), 10) || 0 : 0;
            var blockNode = target.closest('[data-block-id]');
            var blockId = blockNode ? parseInt(blockNode.getAttribute('data-block-id'), 10) || 0 : 0;
            var libraryNode = target.closest('[data-library-id]');
            var libraryId = libraryNode ? parseInt(libraryNode.getAttribute('data-library-id'), 10) || 0 : 0;

            if (action === 'add-section') {
                event.preventDefault();
                openSection(null);
            } else if (action === 'section-edit') {
                event.preventDefault();
                openSection(findSection(sectionId));
            } else if (action === 'section-delete') {
                event.preventDefault();
                removeSection(sectionId);
            } else if (action === 'section-up' || action === 'section-down') {
                event.preventDefault();
                move('section', sectionId, action === 'section-up' ? 'up' : 'down');
            } else if (action === 'section-toggle') {
                event.preventDefault();
                var card = button.closest('.builder-section');

                if (card) {
                    card.classList.toggle('is-collapsed');
                    button.setAttribute('aria-expanded', card.classList.contains('is-collapsed') ? 'false' : 'true');
                }
            } else if (action === 'lesson-add') {
                event.preventDefault();
                openLessonCreate(sectionId);
            } else if (action === 'lesson-select') {
                event.preventDefault();
                selectLesson(sectionId, lessonId);
            } else if (action === 'lesson-delete') {
                event.preventDefault();
                removeLesson(state.selectedSection, state.selectedLesson);
            } else if (action === 'lesson-files') {
                event.preventDefault();
                openFiles();
            } else if (action === 'add-block') {
                event.preventDefault();
                openBlock(null, blockTypeSelect ? blockTypeSelect.value : 'text');
            } else if (action === 'block-edit') {
                event.preventDefault();
                var lesson = currentLesson();
                var block = null;

                (lesson && lesson.blocks ? lesson.blocks : []).forEach(function (item) {
                    if (Number(item.id) === blockId) {
                        block = item;
                    }
                });

                if (block) {
                    openBlock(block, block.type);
                }
            } else if (action === 'block-delete') {
                event.preventDefault();
                deleteBlock(blockId);
            } else if (action === 'block-up' || action === 'block-down') {
                event.preventDefault();
                moveBlock(blockId, action === 'block-up' ? 'up' : 'down');
            } else if (action === 'insert-image') {
                event.preventDefault();
                insertImage(button);
            } else if (action === 'close-section') {
                event.preventDefault();
                sectionDialog.close();
            } else if (action === 'close-lesson-create') {
                event.preventDefault();
                lessonCreateDialog.close();
            } else if (action === 'close-block') {
                event.preventDefault();
                blockDialog.close();
            } else if (action === 'close-files') {
                event.preventDefault();
                filesDialog.close();
            } else if (action === 'open-library') {
                event.preventDefault();
                openLibrary();
            } else if (action === 'close-library') {
                event.preventDefault();
                if (libraryDialog) {
                    libraryDialog.close();
                }
            } else if (action === 'library-attach') {
                event.preventDefault();
                attachLibraryItem(libraryId);
            } else if (action === 'library-delete') {
                event.preventDefault();
                deleteLibraryItem(libraryId);
            } else if (action === 'upload-retry') {
                event.preventDefault();
                retryUpload(findUploadById(parseInt(button.getAttribute('data-upload-id'), 10) || 0));
            } else if (action === 'upload-dismiss') {
                event.preventDefault();
                dismissUpload(findUploadById(parseInt(button.getAttribute('data-upload-id'), 10) || 0));
            } else if (action === 'file-delete') {
                event.preventDefault();
                deleteFile(parseInt(target.closest('[data-file-id]').getAttribute('data-file-id'), 10) || 0);
            }
        });

        if (sectionForm) {
            sectionForm.addEventListener('submit', submitSection);
        }

        if (lessonCreateForm) {
            lessonCreateForm.addEventListener('submit', submitLessonCreate);
        }

        if (blockForm) {
            blockForm.addEventListener('submit', submitBlock);

            var meetingProvider = blockForm.querySelector('[data-block-field="meeting_provider"]');

            if (meetingProvider) {
                meetingProvider.addEventListener('change', syncMeetingFields);
            }
        }

        if (filesInput) {
            filesInput.addEventListener('change', enqueueFiles);
        }

        root.querySelectorAll('[data-block-upload]').forEach(function (input) {
            input.addEventListener('change', enqueueInlineFiles);
        });

        if (blockDialog) {
            blockDialog.addEventListener('close', updateInlineStatus);
        }

        if (libraryInput) {
            libraryInput.addEventListener('change', uploadLibraryFiles);
        }

        if (filesDialog) {
            filesDialog.addEventListener('close', function () {
                state.uploads = state.uploads.filter(function (item) {
                    return item.status !== 'ready';
                });
                renderUploadQueue();
                updateUploadBadge();
            });
        }

        if (lessonForm) {
            lessonForm.addEventListener('submit', submitLesson);
            lessonForm.addEventListener('input', markDirty);
            lessonForm.addEventListener('change', markDirty);
        }

        window.addEventListener('beforeunload', function (event) {
            if (!state.dirty) {
                return;
            }

            event.preventDefault();
            event.returnValue = '';
        });
    }

    var retry = document.getElementById('admin-content-retry');

    if (retry) {
        retry.addEventListener('click', function () {
            load(false);
        });
    }

    load(false);
})();
