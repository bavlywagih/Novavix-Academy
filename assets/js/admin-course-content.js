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

    var labelError = root.getAttribute('data-label-error') || '';
    var labelConfirmSection = root.getAttribute('data-label-confirm-section') || '';
    var labelConfirmLesson = root.getAttribute('data-label-confirm-lesson') || '';
    var labelConfirmFile = root.getAttribute('data-label-confirm-file') || '';
    var labelUploading = root.getAttribute('data-label-uploading') || '';
    var labelUpload = root.getAttribute('data-label-upload') || '';
    var labelNoLessons = root.getAttribute('data-label-no-lessons') || '';
    var labelNoFiles = root.getAttribute('data-label-no-files') || '';
    var labelFree = root.getAttribute('data-label-free') || '';
    var labelPaid = root.getAttribute('data-label-paid') || '';
    var labelImage = root.getAttribute('data-label-image') || '';
    var labelVideo = root.getAttribute('data-label-video') || '';
    var labelReady = root.getAttribute('data-label-ready') || '';
    var labelFailed = root.getAttribute('data-label-failed') || '';
    var labelFilesCount = root.getAttribute('data-label-files-count') || ':count';

    var sectionsBox = document.getElementById('admin-content-sections');
    var emptyState = document.getElementById('admin-content-empty');
    var errorState = document.getElementById('admin-content-error');
    var errorMessage = document.getElementById('admin-content-error-message');
    var loading = document.getElementById('admin-content-loading');
    var flash = document.getElementById('admin-course-content-flash');
    var sectionTemplate = document.getElementById('admin-section-template');
    var lessonTemplate = document.getElementById('admin-lesson-template');
    var fileTemplate = document.getElementById('admin-file-template');

    var sectionDialog = document.getElementById('admin-section-dialog');
    var sectionForm = document.getElementById('admin-section-form');
    var lessonDialog = document.getElementById('admin-lesson-dialog');
    var lessonForm = document.getElementById('admin-lesson-form');
    var filesDialog = document.getElementById('admin-files-dialog');
    var filesInput = document.getElementById('admin-lesson-files');
    var filesList = document.getElementById('admin-files-list');
    var filesEmpty = root.querySelector('[data-files-empty]');
    var fileProgress = root.querySelector('[data-file-progress]');

    var state = {
        sections: [],
        busy: false,
        editingSection: null,
        editingLesson: null,
        addingSection: false,
        lessonSection: null,
        filesLesson: null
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
            errorMessage.textContent = message || labelError;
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
                return { ok: false, error: { message: labelError } };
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

    function load(silent) {
        if (state.busy) {
            return Promise.resolve();
        }

        state.busy = true;
        setLoading(!silent);
        hideError();

        return request(dataUrl).then(function (payload) {
            if (!payload.ok) {
                showListError(apiMessage(payload, labelError));
                return;
            }

            state.sections = payload.data && payload.data.sections ? payload.data.sections : [];
            render();
        }).catch(function () {
            showListError(labelError);
        }).finally(function () {
            state.busy = false;
            setLoading(false);
        });
    }

    function render() {
        sectionsBox.replaceChildren();
        emptyState.hidden = state.sections.length !== 0;

        state.sections.forEach(function (section) {
            sectionsBox.appendChild(renderSection(section));
        });

        if (state.filesLesson !== null) {
            renderFiles();
        }
    }

    function renderSection(section) {
        var node = sectionTemplate.content.firstElementChild.cloneNode(true);
        node.setAttribute('data-section-id', String(section.id));
        node.querySelector('[data-field="title"]').textContent = section.title_ar
            + (section.title_en ? ' / ' + section.title_en : '');
        node.querySelector('[data-field="summary"]').textContent = section.summary_ar || '';

        var lessonsBox = node.querySelector('[data-field="lessons"]');
        var noLessons = node.querySelector('[data-field="no-lessons"]');

        (section.lessons || []).forEach(function (lesson) {
            lessonsBox.appendChild(renderLesson(section.id, lesson));
        });

        noLessons.hidden = (section.lessons || []).length !== 0;

        return node;
    }

    function renderLesson(sectionId, lesson) {
        var node = lessonTemplate.content.firstElementChild.cloneNode(true);
        node.setAttribute('data-section-id', String(sectionId));
        node.setAttribute('data-lesson-id', String(lesson.id));
        node.querySelector('[data-field="title"]').textContent = lesson.title_ar
            + (lesson.title_en ? ' / ' + lesson.title_en : '');
        node.querySelector('[data-field="description"]').textContent = lesson.description_ar || '';

        var free = node.querySelector('[data-field="free"]');
        free.textContent = lesson.is_free ? labelFree : labelPaid;
        free.className = 'badge-nv ' + (lesson.is_free ? 'ok' : '');
        node.querySelector('[data-field="hidden"]').hidden = lesson.is_visible;
        node.querySelector('[data-field="duration"]').textContent = lesson.duration_seconds
            ? formatDuration(lesson.duration_seconds)
            : '';
        node.querySelector('[data-field="files-count"]').textContent = lesson.files
            ? labelFilesCount.split(':count').join(String(lesson.files.length))
            : '';

        return node;
    }

    function formatDuration(seconds) {
        var total = parseInt(seconds, 10) || 0;
        var minutes = Math.floor(total / 60);
        var rest = total % 60;

        return (minutes < 10 ? '0' : '') + minutes + ':' + (rest < 10 ? '0' : '') + rest;
    }

    function findSection(id) {
        for (var index = 0; index < state.sections.length; index++) {
            if (state.sections[index].id === id) {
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

        for (var index = 0; index < section.lessons.length; index++) {
            if (section.lessons[index].id === lessonId) {
                return section.lessons[index];
            }
        }

        return null;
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

        var feedback = formEl.querySelector('[role="alert"][hidden], [role="alert"]');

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

    function openSection(section) {
        clearErrors(sectionForm);
        state.editingSection = section ? section.id : null;
        state.addingSection = !section;

        setField(sectionForm, '[data-section-field="title_ar"]', section ? section.title_ar : '');
        setField(sectionForm, '[data-section-field="title_en"]', section ? section.title_en : '');
        setField(sectionForm, '[data-section-field="summary_ar"]', section ? section.summary_ar : '');
        setField(sectionForm, '[data-section-field="summary_en"]', section ? section.summary_en : '');

        var title = sectionDialog.querySelector('[data-section-title]');
        var submit = sectionForm.querySelector('[data-role="section-submit"]');

        if (title) {
            title.textContent = section
                ? root.getAttribute('data-label-section-edit') || title.textContent
                : root.getAttribute('data-label-section-create') || title.textContent;
        }

        if (submit) {
            submit.textContent = section
                ? root.getAttribute('data-label-section-edit') || submit.textContent
                : root.getAttribute('data-label-section-create') || submit.textContent;
        }

        sectionDialog.showModal();
    }

    function openLesson(sectionId, lesson) {
        clearErrors(lessonForm);
        state.lessonSection = sectionId;
        state.editingLesson = lesson ? lesson.id : null;

        setField(lessonForm, '[data-lesson-field="title_ar"]', lesson ? lesson.title_ar : '');
        setField(lessonForm, '[data-lesson-field="title_en"]', lesson ? lesson.title_en : '');
        setField(lessonForm, '[data-lesson-field="description_ar"]', lesson ? lesson.description_ar : '');
        setField(lessonForm, '[data-lesson-field="description_en"]', lesson ? lesson.description_en : '');
        setField(lessonForm, '[data-lesson-field="content"]', lesson ? lesson.content : '');
        setField(lessonForm, '[data-lesson-field="content_type"]', lesson ? lesson.content_type : 'text');
        setField(lessonForm, '[data-lesson-field="duration_seconds"]', lesson && lesson.duration_seconds !== null ? lesson.duration_seconds : '');
        setField(lessonForm, '[data-lesson-field="is_free"]', lesson ? lesson.is_free : false);
        setField(lessonForm, '[data-lesson-field="is_visible"]', lesson ? lesson.is_visible : true);

        var title = lessonDialog.querySelector('[data-lesson-title]');
        var submit = lessonForm.querySelector('[data-role="lesson-submit"]');

        if (title) {
            title.textContent = lesson
                ? root.getAttribute('data-label-lesson-edit') || title.textContent
                : root.getAttribute('data-label-lesson-create') || title.textContent;
        }

        if (submit) {
            submit.textContent = lesson
                ? root.getAttribute('data-label-lesson-edit') || submit.textContent
                : root.getAttribute('data-label-lesson-create') || submit.textContent;
        }

        lessonDialog.showModal();
    }

    function openFiles(sectionId, lesson) {
        state.lessonSection = sectionId;
        state.filesLesson = lesson.id;
        filesInput.value = '';
        fileProgress.hidden = true;
        renderFiles();
        filesDialog.showModal();
    }

    function renderFiles() {
        var lesson = findLesson(state.lessonSection, state.filesLesson);
        var files = lesson && lesson.files ? lesson.files : [];

        filesList.replaceChildren();
        filesEmpty.hidden = files.length !== 0;

        files.forEach(function (file) {
            var node = fileTemplate.content.firstElementChild.cloneNode(true);
            node.setAttribute('data-file-id', String(file.id));
            node.querySelector('[data-field="name"]').textContent = file.name;
            node.querySelector('[data-field="meta"]').textContent = formatSize(file.size_bytes)
                + ' · ' + (file.kind === 'image' ? labelImage : labelVideo);
            var stateBadge = node.querySelector('[data-field="state"]');
            stateBadge.textContent = file.state === 'failed' ? labelFailed : labelReady;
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
    }

    function formatSize(bytes) {
        var size = parseInt(bytes, 10) || 0;

        if (size >= 1048576) {
            return (size / 1048576).toFixed(1) + ' MB';
        }

        return Math.max(1, Math.round(size / 1024)) + ' KB';
    }

    function close(dialog) {
        if (dialog && dialog.open) {
            dialog.close();
        }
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
                feedback(sectionForm, apiMessage(payload, labelError));
                return;
            }

            close(sectionDialog);
            showFlash(payload.message || '', 'ok');
            return load(true);
        }).catch(function () {
            feedback(sectionForm, labelError);
        }).finally(function () {
            submit.disabled = false;
        });
    }

    function submitLesson(event) {
        event.preventDefault();
        clearErrors(lessonForm);

        var data = new FormData(lessonForm);

        data.append('_token', csrf);
        data.set('is_free', lessonForm.querySelector('[data-lesson-field="is_free"]').checked ? '1' : '0');
        data.set('is_visible', lessonForm.querySelector('[data-lesson-field="is_visible"]').checked ? '1' : '0');

        var url = writeBase + '/lessons/' + encodeURIComponent(state.editingLesson);

        if (state.editingLesson === null) {
            url = writeBase + '/sections/' + encodeURIComponent(state.lessonSection) + '/lessons';
        }

        var submit = lessonForm.querySelector('[data-role="lesson-submit"]');
        submit.disabled = true;

        post(url, data).then(function (payload) {
            if (!payload.ok) {
                applyErrors(lessonForm, payload.error && payload.error.fields);
                feedback(lessonForm, apiMessage(payload, labelError));
                return;
            }

            close(lessonDialog);
            showFlash(payload.message || '', 'ok');
            return load(true);
        }).catch(function () {
            feedback(lessonForm, labelError);
        }).finally(function () {
            submit.disabled = false;
        });
    }

    function move(kind, id, direction, sectionId) {
        var url = kind === 'section'
            ? writeBase + '/sections/' + encodeURIComponent(id) + '/move'
            : writeBase + '/lessons/' + encodeURIComponent(id) + '/move';

        post(url, formData({ direction: direction })).then(function (payload) {
            if (!payload.ok) {
                showFlash(apiMessage(payload, labelError), 'error');
                return;
            }

            return load(true);
        }).catch(function () {
            showFlash(labelError, 'error');
        });
    }

    function remove(kind, id, confirmLabel) {
        if (!window.confirm(confirmLabel)) {
            return;
        }

        var url = kind === 'section'
            ? writeBase + '/sections/' + encodeURIComponent(id) + '/delete'
            : writeBase + '/lessons/' + encodeURIComponent(id) + '/delete';

        post(url, formData()).then(function (payload) {
            if (!payload.ok) {
                showFlash(apiMessage(payload, labelError), 'error');
                return;
            }

            showFlash(payload.message || '', 'ok');
            return load(true);
        }).catch(function () {
            showFlash(labelError, 'error');
        });
    }

    function uploadFiles() {
        var files = filesInput.files;

        if (!files || files.length === 0 || state.filesLesson === null) {
            return;
        }

        var data = formData();
        var button = root.querySelector('[data-action="upload-files"]');

        for (var index = 0; index < files.length; index++) {
            data.append('files[]', files[index]);
        }

        fileProgress.hidden = false;
        fileProgress.textContent = labelUploading;
        button.disabled = true;

        var xhr = new XMLHttpRequest();
        xhr.open('POST', writeBase + '/lessons/' + encodeURIComponent(state.filesLesson) + '/files');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

        xhr.upload.onprogress = function (event) {
            if (event.lengthComputable) {
                fileProgress.textContent = labelUploading + ' ' + Math.round((event.loaded / event.total) * 100) + '%';
            }
        };

        xhr.onload = function () {
            var payload = null;

            try {
                payload = JSON.parse(xhr.responseText);
            } catch (exception) {
                payload = null;
            }

            if (!payload || !payload.ok) {
                showFlash(apiMessage(payload, labelError), 'error');
                if (payload && payload.error && payload.error.fields) {
                    Object.keys(payload.error.fields).forEach(function (key) {
                        showFlash(payload.error.fields[key], 'error');
                    });
                }
                return;
            }

            filesInput.value = '';
            showFlash(payload.message || labelUpload, 'ok');
            return load(true).then(renderFiles);
        };

        xhr.onerror = function () {
            showFlash(labelError, 'error');
        };

        xhr.onloadend = function () {
            button.disabled = false;
            fileProgress.hidden = true;
            fileProgress.textContent = '';
        };

        xhr.send(data);
    }

    function deleteFile(fileId) {
        if (!window.confirm(labelConfirmFile)) {
            return;
        }

        post(writeBase + '/files/' + encodeURIComponent(fileId) + '/delete', formData()).then(function (payload) {
            if (!payload.ok) {
                showFlash(apiMessage(payload, labelError), 'error');
                return;
            }

            showFlash(payload.message || '', 'ok');
            return load(true).then(renderFiles);
        }).catch(function () {
            showFlash(labelError, 'error');
        });
    }

    if (canManage) {
        root.addEventListener('click', function (event) {
            var target = event.target;

            if (!target || !target.closest) {
                return;
            }

            var section = target.closest('[data-section-id]');
            var sectionId = section ? parseInt(section.getAttribute('data-section-id'), 10) || 0 : 0;
            var lesson = target.closest('[data-lesson-id]');
            var lessonId = lesson ? parseInt(lesson.getAttribute('data-lesson-id'), 10) || 0 : 0;
            var button = target.closest('[data-action]');
            var action = button ? button.getAttribute('data-action') : '';

            if (!action) {
                return;
            }

            if (action === 'add-section') {
                event.preventDefault();
                openSection(null);
            } else if (action === 'section-edit') {
                event.preventDefault();
                openSection(findSection(sectionId));
            } else if (action === 'section-delete') {
                event.preventDefault();
                remove('section', sectionId, labelConfirmSection);
            } else if (action === 'section-up' || action === 'section-down') {
                event.preventDefault();
                move('section', sectionId, action === 'section-up' ? 'up' : 'down');
            } else if (action === 'lesson-add') {
                event.preventDefault();
                openLesson(sectionId, null);
            } else if (action === 'lesson-edit') {
                event.preventDefault();
                openLesson(sectionId, findLesson(sectionId, lessonId));
            } else if (action === 'lesson-delete') {
                event.preventDefault();
                remove('lesson', lessonId, labelConfirmLesson);
            } else if (action === 'lesson-up' || action === 'lesson-down') {
                event.preventDefault();
                move('lesson', lessonId, action === 'lesson-up' ? 'up' : 'down');
            } else if (action === 'lesson-files') {
                event.preventDefault();
                openFiles(sectionId, findLesson(sectionId, lessonId));
            } else if (action === 'close-section') {
                event.preventDefault();
                close(sectionDialog);
            } else if (action === 'close-lesson') {
                event.preventDefault();
                close(lessonDialog);
            } else if (action === 'close-files') {
                event.preventDefault();
                close(filesDialog);
            } else if (action === 'upload-files') {
                event.preventDefault();
                uploadFiles();
            } else if (action === 'file-delete') {
                event.preventDefault();
                deleteFile(parseInt(target.closest('[data-file-id]').getAttribute('data-file-id'), 10) || 0);
            }
        });

        sectionForm.addEventListener('submit', submitSection);
        lessonForm.addEventListener('submit', submitLesson);
    }

    var retry = document.getElementById('admin-content-retry');

    if (retry) {
        retry.addEventListener('click', function () {
            load(false);
        });
    }

    load(false);
})();
