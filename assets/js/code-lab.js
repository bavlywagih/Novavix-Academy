/* Novavix Code Lab — workspace interactions.
   Projects and files are stored as data; previews run in a sandboxed iframe
   with a separate CSP; SQL runs on the isolated training database. */

(function () {
    'use strict';

    var root = document.querySelector('[data-code-lab]');
    if (!root) {
        return;
    }

    var base = (root.getAttribute('data-endpoint') || '/code-lab').replace(/\/+$/, '');
    var languages = parseJson(root.getAttribute('data-languages'), {});
    var templates = parseJson(root.getAttribute('data-templates'), {});
    var text = parseJson(root.getAttribute('data-i18n'), {});
    var sqlReady = root.getAttribute('data-sql-ready') === '1';
    var installed = root.getAttribute('data-installed') !== '0';
    var assignmentMode = root.getAttribute('data-assignment-mode') === '1';
    var assignmentDataEl = root.querySelector('[data-lab-assignment-data]');
    var initialAssignment = assignmentDataEl ? parseJson(assignmentDataEl.textContent, null) : null;

    var csrfInput = document.getElementById('code-lab-csrf');
    var csrf = csrfInput ? csrfInput.value : '';

    var workspace = root.querySelector('[data-lab-workspace]');
    var projectsList = root.querySelector('[data-lab-projects]');
    var projectsEmpty = root.querySelector('[data-lab-projects-empty]');
    var filesGroup = root.querySelector('[data-lab-files-group]');
    var filesTitle = root.querySelector('[data-lab-files-title]');
    var filesList = root.querySelector('[data-lab-files]');
    var filesEmpty = root.querySelector('[data-lab-files-empty]');
    var tablesGroup = root.querySelector('[data-lab-tables-group]');
    var tablesList = root.querySelector('[data-lab-tables]');
    var tablesEmpty = root.querySelector('[data-lab-tables-empty]');

    var fileNameEl = root.querySelector('[data-lab-file-name]');
    var saveStateEl = root.querySelector('[data-lab-save-state]');
    var supportBadge = root.querySelector('[data-lab-support-badge]');
    var runButton = root.querySelector('[data-action="run"]');
    var runLabel = root.querySelector('[data-run-label]');
    var copyButton = root.querySelector('[data-action="copy"]');
    var resetButton = root.querySelector('[data-action="reset-file"]');
    var resetLabel = root.querySelector('[data-reset-label]');
    var editorPane = root.querySelector('[data-lab-editor-pane]');
    var resultPane = root.querySelector('[data-lab-result-pane]');
    var editorHost = root.querySelector('[data-lab-editor]');
    var fallback = root.querySelector('[data-lab-fallback]');
    var editorEmpty = root.querySelector('[data-lab-editor-empty]');
    var resultTitle = root.querySelector('[data-lab-result-title]');
    var previewWrap = root.querySelector('[data-lab-preview-wrap]');
    var previewEmpty = root.querySelector('[data-lab-preview-empty]');
    var markupFrame = previewWrap ? previewWrap.querySelector('[data-lab-frame]') : null;
    var previewSizes = root.querySelector('[data-lab-preview-sizes]');
    var sqlPane = root.querySelector('[data-lab-sql]');
    var sqlEmpty = root.querySelector('[data-lab-sql-empty]');
    var sqlOutput = root.querySelector('[data-lab-sql-output]');
    var phpPane = root.querySelector('[data-lab-php]');
    var phpOutput = root.querySelector('[data-lab-php-output]');
    var phpEmpty = root.querySelector('[data-lab-php-empty]');
    var staticPane = root.querySelector('[data-lab-static]');
    var staticTitle = root.querySelector('[data-lab-static-title]');
    var staticReason = root.querySelector('[data-lab-static-reason]');
    var consolePanel = root.querySelector('[data-lab-console]');
    var consoleOutput = root.querySelector('[data-lab-console-output]');
    var consoleEmpty = root.querySelector('[data-lab-console-empty]');
    var consoleClear = root.querySelector('[data-action="clear-console"]');
    var banner = root.querySelector('[data-lab-banner]');
    var bannerText = root.querySelector('[data-lab-banner-text]');
    var exportButton = root.querySelector('[data-action="export-project"]');
    var symbolsBar = root.querySelector('[data-lab-symbols]');
    var taskDetailTitle = root.querySelector('[data-task-detail-title]');
    var taskDetailState = root.querySelector('[data-task-detail-state]');
    var taskDetailDescription = root.querySelector('[data-task-detail-description]');
    var taskDetailNotes = root.querySelector('[data-task-detail-notes]');
    var taskDetailRequired = root.querySelector('[data-task-detail-required]');
    var submitAssignmentButton = root.querySelector('[data-action="submit-assignment"]');
    var submitLabelEl = root.querySelector('[data-submit-label]');
    var submitHintEl = root.querySelector('[data-submit-hint]');
    var tabs = {
        editor: root.querySelector('[data-action="tab-editor"]'),
        result: root.querySelector('[data-action="tab-result"]')
    };

    var state = {
        projects: [],
        project: null,
        activeFileId: null,
        contents: {},
        savedContents: {},
        dirty: false,
        loading: false,
        editor: null,
        frame: null,
        frameReady: false,
        pendingHtml: null,
        saveTimer: null,
        lastSqlResult: null,
        tablesLoaded: false,
        running: false,
        resetArmed: false,
        resetTimer: null,
        previewSize: 'desktop',
        previewTimer: null,
        previewActive: false,
        assignment: assignmentMode ? initialAssignment : null,
        currentTaskId: null,
        submitting: false
    };

    /* ---------------------------------------------------------------- utils */

    function parseJson(value, fallbackValue) {
        if (!value) {
            return fallbackValue;
        }

        try {
            var parsed = JSON.parse(value);
            return parsed === null ? fallbackValue : parsed;
        } catch (error) {
            return fallbackValue;
        }
    }

    function el(tag, className, content) {
        var node = document.createElement(tag);

        if (className) {
            node.className = className;
        }

        if (content !== undefined && content !== null) {
            node.textContent = String(content);
        }

        return node;
    }

    function clear(node) {
        while (node.firstChild) {
            node.removeChild(node.firstChild);
        }
    }

    function on(target, event, handler) {
        if (target) {
            target.addEventListener(event, handler);
        }
    }

    function storageGet(key) {
        try {
            return window.localStorage.getItem(key);
        } catch (error) {
            return null;
        }
    }

    function storageSet(key, value) {
        try {
            window.localStorage.setItem(key, value);
        } catch (error) {
            /* private mode */
        }
    }

    /* --------------------------------------------------------------- API */

    function api(method, path, data) {
        var options = {
            method: method,
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        };

        if (method !== 'GET') {
            options.headers['X-CSRF-Token'] = csrf;
        }

        if (data) {
            options.headers['Content-Type'] = 'application/x-www-form-urlencoded;charset=UTF-8';
            options.body = new URLSearchParams(data).toString();
        }

        return fetch(base + path, options).then(function (response) {
            return response.text().then(function (raw) {
                var payload = null;

                try {
                    payload = raw ? JSON.parse(raw) : null;
                } catch (error) {
                    payload = null;
                }

                if (!response.ok || !payload || payload.ok === false) {
                    var detail = (payload && payload.error) || {};
                    var failure = {
                        status: response.status,
                        code: detail.code || (response.status === 401 ? 'guest' : 'server'),
                        message: detail.message || text.network || 'خطأ'
                    };

                    if (detail.position) {
                        failure.position = detail.position;
                    }

                    throw failure;
                }

                return payload;
            });
        }, function () {
            throw { status: 0, code: 'network', message: text.network || 'تعذّر الاتصال بالخادم.' };
        });
    }

    function showBanner(message, kind) {
        if (!banner) {
            return;
        }

        bannerText.textContent = message;
        banner.classList.toggle('is-success', kind === 'success');
        banner.hidden = false;
    }

    function hideBanner() {
        if (banner) {
            banner.hidden = true;
            banner.classList.remove('is-success');
        }
    }

    function handleFailure(error) {
        if (!error || !error.code) {
            showBanner(text.network || 'خطأ');
            return;
        }

        if (error.code === 'guest') {
            showBanner(error.message || text.session || 'انتهت الجلسة.');
            return;
        }

        showBanner(error.message || text.network || 'خطأ');
    }

    /* ------------------------------------------------------------- editor */

    var cm = null;

    function initEditor() {
        var fallbackMode = !window.CodeMirror || !fallback;

        // Both the CodeMirror wrapper and the plain textarea are mounted inside
        // [data-lab-editor]. Previously the empty editor host sat above the
        // CodeMirror wrapper and swallowed every click and keystroke, so the
        // lab looked editable but typing never reached the editor.
        if (fallback && editorHost && fallback.parentNode !== editorHost) {
            editorHost.appendChild(fallback);
        }

        if (fallbackMode) {
            if (fallback) {
                fallback.hidden = false;
                on(fallback, 'input', handleFallbackInput);
                on(fallback, 'keydown', handleFallbackKey);
            }

            return;
        }

        fallback.hidden = true;

        cm = window.CodeMirror.fromTextArea(fallback, {
            mode: 'htmlmixed',
            theme: 'nv-lab',
            direction: 'ltr',
            lineNumbers: true,
            lineWrapping: false,
            indentUnit: 2,
            tabSize: 2,
            indentWithTabs: false,
            autoCloseBrackets: true,
            matchBrackets: true,
            styleActiveLine: true,
            foldGutter: true,
            gutters: ['CodeMirror-linenumbers', 'CodeMirror-foldgutter'],
            extraKeys: {
                'Ctrl-S': function () { saveNow(true); },
                'Cmd-S': function () { saveNow(true); },
                'Ctrl-Enter': function () { run(); },
                'Cmd-Enter': function () { run(); },
                'Ctrl-F': 'findPersistent',
                'Cmd-F': 'findPersistent',
                'Shift-Ctrl-F': 'replace',
                'Shift-Cmd-F': 'replace',
                'Ctrl-/': 'toggleComment',
                'Cmd-/': 'toggleComment',
                'Tab': function (editor) {
                    if (editor.somethingSelected()) {
                        editor.indentSelection('add');
                    } else {
                        editor.replaceSelection(editor.getOption('indentUnit') === 'tab' ? '	' : Array(editor.getOption('indentUnit') + 1).join(' '), 'end');
                    }
                },
                'Shift-Tab': function (editor) { editor.indentSelection('subtract'); }
            }
        });

        state.editor = cm;

        cm.on('focus', function () {
            cm.refresh();
        });

        cm.on('change', function () {
            if (state.loading) {
                return;
            }

            handleContentChange(cm.getValue());
        });
    }

    function handleFallbackInput() {
        if (state.loading || !fallback) {
            return;
        }

        handleContentChange(fallback.value);
    }

    function handleFallbackKey(event) {
        if (!fallback) {
            return;
        }

        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
            event.preventDefault();
            saveNow(true);
            return;
        }

        if ((event.ctrlKey || event.metaKey) && event.key === 'Enter') {
            event.preventDefault();
            run();
            return;
        }

        if (event.key === 'Tab') {
            event.preventDefault();
            var start = fallback.selectionStart;
            var end = fallback.selectionEnd;
            fallback.value = fallback.value.slice(0, start) + '  ' + fallback.value.slice(end);
            fallback.selectionStart = fallback.selectionEnd = start + 2;
            handleFallbackInput();
        }
    }

    function handleContentChange(value) {
        if (!state.activeFileId) {
            return;
        }

        if (state.contents[state.activeFileId] === value) {
            return;
        }

        state.contents[state.activeFileId] = value;
        state.dirty = true;
        setSaveState('unsaved');
        scheduleSave();
        scheduleAutoPreview();
    }

    function getEditorValue() {
        if (cm) {
            return cm.getValue();
        }

        return fallback ? fallback.value : '';
    }

    function setEditorValue(value) {
        state.loading = true;

        if (cm) {
            cm.setValue(value);
            cm.clearHistory();
            cm.refresh();
        } else if (fallback) {
            fallback.value = value;
        }

        state.loading = false;
    }

    function setEditorMode(mode) {
        if (cm && mode) {
            cm.setOption('mode', mode);
        }
    }

    function refreshEditor() {
        if (cm) {
            window.setTimeout(function () { cm.refresh(); }, 20);
        }
    }

    function jumpToPosition(position) {
        if (!cm || !position || position < 1) {
            return;
        }

        var doc = cm.getDoc();
        var index = Math.min(position - 1, doc.getValue().length);
        var location = doc.posFromIndex(index);
        cm.focus();
        cm.setCursor(location);
        cm.scrollIntoView(location, 80);
    }

    /* ------------------------------------------------------------ save */

    function setSaveState(kind, message) {
        if (!saveStateEl) {
            return;
        }

        saveStateEl.className = 'code-lab-save-state' + (kind ? ' is-' + kind : '');
        saveStateEl.textContent = message || (kind === 'saved' ? text.saved : '')
            || (kind === 'saving' ? text.saving : '')
            || (kind === 'unsaved' ? text.unsaved : '');
    }

    function scheduleSave() {
        if (state.saveTimer) {
            window.clearTimeout(state.saveTimer);
        }

        state.saveTimer = window.setTimeout(function () {
            state.saveTimer = null;
            saveNow(false);
        }, 900);
    }

    function saveNow(force) {
        var fileId = state.activeFileId;
        var file = findFile(fileId);

        if (state.saveTimer) {
            window.clearTimeout(state.saveTimer);
            state.saveTimer = null;
        }

        if (!file || (!state.dirty && !force)) {
            return Promise.resolve();
        }

        if (!force && state.contents[fileId] === undefined) {
            return Promise.resolve();
        }

        var content = getEditorValue();
        state.contents[fileId] = content;
        state.dirty = false;
        setSaveState('saving');

        return api('POST', '/files/' + fileId, { content: content, path: file.path })
            .then(function (payload) {
                var saved = payload.data.file;
                file.size = saved.size;
                file.path = saved.path;
                file.language = saved.language;
                state.savedContents[fileId] = content;

                if (state.activeFileId === fileId) {
                    if (!state.dirty) {
                        setSaveState('saved');
                    }

                    fileNameEl.textContent = file.path;
                    shellBadge(languages[file.language] || { run: 'none', support_label: '', reason_text: '' });
                }

                storageSet('nv-lab-file', String(fileId));
            })
            .catch(function (error) {
                state.dirty = true;
                setSaveState('error', error.message || text.network);
                throw error;
            });
    }

    /* ------------------------------------------------------------- render */

    function updateResetState() {
        if (resetButton) {
            resetButton.disabled = !state.activeFileId;
        }
    }

    function currentLanguage() {
        var file = findFile(state.activeFileId);

        return file ? (languages[file.language] || null) : null;
    }

    function findFile(fileId) {
        if (!state.project || !fileId) {
            return null;
        }

        for (var i = 0; i < state.project.files.length; i++) {
            if (Number(state.project.files[i].id) === Number(fileId)) {
                return state.project.files[i];
            }
        }

        return null;
    }

    function findProject(projectId) {
        for (var i = 0; i < state.projects.length; i++) {
            if (Number(state.projects[i].id) === Number(projectId)) {
                return state.projects[i];
            }
        }

        return null;
    }

    function renderProjects() {
        if (!projectsList || !projectsEmpty) {
            return;
        }

        clear(projectsList);

        state.projects.forEach(function (project) {
            var item = el('li', 'code-lab-project');
            item.setAttribute('data-project-id', project.id);

            if (state.project && Number(state.project.id) === Number(project.id)) {
                item.classList.add('is-active');
            }

            var open = el('button', 'code-lab-project-open');
            open.type = 'button';
            open.setAttribute('data-action', 'open-project');
            open.setAttribute('data-id', project.id);
            open.appendChild(el('span', 'code-lab-project-name', project.name));
            open.appendChild(el('span', 'code-lab-project-meta', project.file_count));
            item.appendChild(open);

            var tools = el('div', 'code-lab-project-tools');

            var rename = el('button', 'code-lab-icon-btn');
            rename.type = 'button';
            rename.setAttribute('data-action', 'rename-project');
            rename.setAttribute('data-id', project.id);
            rename.setAttribute('aria-label', text.rename || 'إعادة تسمية');
            rename.textContent = '✎';
            tools.appendChild(rename);

            var duplicate = el('button', 'code-lab-icon-btn');
            duplicate.type = 'button';
            duplicate.setAttribute('data-action', 'duplicate-project');
            duplicate.setAttribute('data-id', project.id);
            duplicate.setAttribute('aria-label', text.duplicate || 'نسخ المشروع');
            duplicate.setAttribute('title', text.duplicate || 'نسخ المشروع');
            duplicate.textContent = '⧉';
            tools.appendChild(duplicate);

            var remove = el('button', 'code-lab-icon-btn is-danger');
            remove.type = 'button';
            remove.setAttribute('data-action', 'delete-project');
            remove.setAttribute('data-id', project.id);
            remove.setAttribute('aria-label', 'حذف');
            remove.textContent = '×';
            tools.appendChild(remove);

            item.appendChild(tools);
            projectsList.appendChild(item);
        });

        projectsEmpty.hidden = state.projects.length > 0;
    }

    function renderFiles() {
        if (!state.project) {
            filesGroup.hidden = true;
            return;
        }

        filesGroup.hidden = false;
        filesTitle.textContent = (text.files_for || 'الملفات').replace(':name', state.project.name);
        clear(filesList);

        var visibleFiles = assignmentVisibleFiles();

        visibleFiles.forEach(function (file) {
            var item = el('li', 'code-lab-file');

            if (Number(state.activeFileId) === Number(file.id)) {
                item.classList.add('is-active');
            }

            var open = el('button', 'code-lab-file-open');
            open.type = 'button';
            open.setAttribute('data-action', 'open-file');
            open.setAttribute('data-id', file.id);
            open.appendChild(el('span', '', file.path));
            item.appendChild(open);

            var remove = el('button', 'code-lab-icon-btn is-danger code-lab-file-del');
            remove.type = 'button';
            remove.setAttribute('data-action', 'delete-file');
            remove.setAttribute('data-id', file.id);
            remove.setAttribute('aria-label', 'حذف');
            remove.textContent = '×';
            item.appendChild(remove);

            filesList.appendChild(item);
        });

        filesEmpty.hidden = visibleFiles.length > 0;
    }

    function renderTables(tables) {
        if (!tablesList) {
            return;
        }

        clear(tablesList);

        (tables || []).forEach(function (table) {
            var item = el('li');
            var link = el('button', 'code-lab-table-link');
            link.type = 'button';
            link.setAttribute('data-action', 'open-table');
            link.setAttribute('data-name', table.name);
            link.appendChild(el('span', '', table.name));
            link.appendChild(el('small', '', table.rows + ' / ' + table.columns));
            item.appendChild(link);
            tablesList.appendChild(item);
        });

        tablesEmpty.hidden = (tables || []).length > 0;
    }

    function updateTablesVisibility() {
        var language = currentLanguage();
        var show = !!language && language.run === 'sql' && sqlReady;

        tablesGroup.hidden = !show;

        if (show && !state.tablesLoaded) {
            loadTables();
        }
    }

    function loadTables() {
        if (!sqlReady) {
            return Promise.resolve();
        }

        return api('GET', '/sql/tables')
            .then(function (payload) {
                state.tablesLoaded = true;
                renderTables(payload.data.tables);
            })
            .catch(function () {
                /* Availability is also reported by the result pane. */
            });
    }

    /* --------------------------------------------------------------- open */

    function applyInstalled() {
        var buttons = root.querySelectorAll('[data-action="new-project"], [data-action="new-file"]');

        for (var i = 0; i < buttons.length; i++) {
            buttons[i].disabled = !installed;
        }
    }

    function loadData() {
        return api('GET', '/data').then(function (payload) {
            state.projects = payload.data.projects || [];
            languages = payload.data.languages || languages;
            sqlReady = !!(payload.data.sql && payload.data.sql.available);
            root.setAttribute('data-sql-ready', sqlReady ? '1' : '0');

            if (typeof payload.data.installed === 'boolean' && payload.data.installed !== installed) {
                installed = payload.data.installed;
                root.setAttribute('data-installed', installed ? '1' : '0');
                applyInstalled();
            }

            renderProjects();
        });
    }

    function openProject(projectId, preferredFileId) {
        return flushSave().then(function () {
            setSaveState('', '');
            return api('GET', '/projects/' + projectId);
        }).then(function (payload) {
            state.project = payload.data.project;
            state.contents = {};
            state.savedContents = {};
            state.activeFileId = null;
            state.lastSqlResult = null;
            state.tablesLoaded = false;

            state.project.files.forEach(function (file) {
                state.contents[file.id] = file.content;
                state.savedContents[file.id] = file.content;
            });

            renderProjects();
            renderFiles();
            renderSqlEmpty();
            hideEditorEmpty(false);

            if (exportButton) {
                exportButton.disabled = false;
            }

            if (assignmentMode && state.assignment) {
                if (state.currentTaskId === null && assignmentTasks().length) {
                    state.currentTaskId = Number(assignmentTasks()[0].id);
                }
                updateAssignmentTaskStates();
            }

            var picked = null;

            if (preferredFileId) {
                picked = findFile(preferredFileId);
            }

            if (!picked) {
                picked = pickDefaultFile(state.project.files);
            }

            if (picked) {
                doOpenFile(picked.id);
            } else {
                clearActiveFile();
            }

            storageSet('nv-lab-project', String(projectId));
            updateTablesVisibility();

            return state.project;
        }).catch(function (error) {
            handleFailure(error);
        });
    }

    function pickDefaultFile(files) {
        var i;
        var wanted = ['index.html'];

        if (assignmentMode && state.currentTaskId) {
            var prefix = 'task-' + state.currentTaskId + '/';
            for (i = 0; i < files.length; i++) {
                if (String(files[i].path).toLowerCase() === prefix + 'index.html') {
                    return files[i];
                }
            }
            for (i = 0; i < files.length; i++) {
                if (String(files[i].path).indexOf(prefix) === 0) {
                    return files[i];
                }
            }
        }

        if (assignmentMode && assignmentTasks().length) {
            var firstPrefix = 'task-' + Number(assignmentTasks()[0].id) + '/';
            for (i = 0; i < files.length; i++) {
                if (String(files[i].path).toLowerCase() === firstPrefix + 'index.html') {
                    return files[i];
                }
            }
        }

        for (i = 0; i < files.length; i++) {
            if (wanted.indexOf(String(files[i].path).toLowerCase()) !== -1) {
                return files[i];
            }
        }

        for (i = 0; i < files.length; i++) {
            if (files[i].language === 'html') {
                return files[i];
            }
        }

        for (i = 0; i < files.length; i++) {
            if (files[i].language === 'sql') {
                return files[i];
            }
        }

        return files[0] || null;
    }

    function openFile(fileId) {
        return flushSave().then(function () {
            doOpenFile(fileId);
        }).catch(function (error) {
            handleFailure(error);
            doOpenFile(fileId);
        });
    }

    function doOpenFile(fileId) {
        var file = findFile(fileId);

        if (!file) {
            return;
        }

        state.activeFileId = Number(fileId);
        state.dirty = false;
        state.lastSqlResult = null;
        clearAutoPreview();
        setSaveState('', '');

        var language = languages[file.language] || {};
        setEditorValue(state.contents[file.id] !== undefined ? state.contents[file.id] : (file.content || ''));
        setEditorMode(language.mode || 'text/plain');

        fileNameEl.textContent = file.path;
        hideEditorEmpty(true);
        renderFiles();
        updateResultMode(file);
        updateTablesVisibility();
        updateResetState();
        refreshEditor();
        storageSet('nv-lab-file', String(file.id));
    }

    function clearActiveFile() {
        state.activeFileId = null;
        hideEditorEmpty(false);
        setEditorValue('');
        fileNameEl.textContent = '';
        setSaveState('', '');
        copyButton.disabled = true;
        runButton.disabled = true;
        runLabel.textContent = text.run || 'تشغيل';
        supportBadge.hidden = true;
        updateResetState();

        teardownFrame();
        previewWrap.hidden = false;
        sqlPane.hidden = true;
        if (phpPane) { phpPane.hidden = true; }
        staticPane.hidden = true;
        resultTitle.textContent = text.preview_title || 'معاينة';
        renderFiles();
    }

    function flushSave() {
        if (!state.dirty || !state.activeFileId) {
            return Promise.resolve();
        }

        return saveNow(true);
    }

    /* ------------------------------------------------------------ result */

    function updateResultMode(file) {
        var language = languages[file.language] || { run: 'none', mode: 'text/plain', support_label: '', reason_text: '' };
        var run = language.run || 'none';

        shellBadge(language);

        if (run === 'preview') {
            runButton.disabled = false;
            runLabel.textContent = text.run || 'تشغيل';
            previewWrap.hidden = false;
            sqlPane.hidden = true;
            if (phpPane) { phpPane.hidden = true; }
            staticPane.hidden = true;
            if (consolePanel) {
                consolePanel.hidden = false;
            }
            setPreviewSizesVisible(true);
            resultTitle.textContent = text.preview_title || 'معاينة';
        } else if (run === 'sql') {
            teardownFrame();
            runButton.disabled = !sqlReady;
            runLabel.textContent = text.run || 'تشغيل';
            previewWrap.hidden = true;
            sqlPane.hidden = false;
            if (phpPane) { phpPane.hidden = true; }
            staticPane.hidden = true;
            if (consolePanel) {
                consolePanel.hidden = true;
            }
            setPreviewSizesVisible(false);
            resultTitle.textContent = text.sql_title || 'نتيجة SQL';
            renderSqlEmpty();
        } else if (run === 'php') {
            teardownFrame();
            runButton.disabled = language.support !== 'run';
            runLabel.textContent = text.run || 'تشغيل';
            previewWrap.hidden = true;
            sqlPane.hidden = true;
            if (phpPane) { phpPane.hidden = false; }
            staticPane.hidden = true;
            if (consolePanel) {
                consolePanel.hidden = true;
            }
            setPreviewSizesVisible(false);
            resultTitle.textContent = text.php_title || 'نتيجة PHP';

            if (phpEmpty && !(phpOutput && phpOutput.textContent)) {
                phpEmpty.hidden = false;
            }
        } else {
            teardownFrame();
            runButton.disabled = true;
            runLabel.textContent = text.run || 'تشغيل';
            previewWrap.hidden = true;
            sqlPane.hidden = true;
            if (phpPane) { phpPane.hidden = true; }
            staticPane.hidden = false;
            setPreviewSizesVisible(false);
            resultTitle.textContent = text.editing_title || 'تحرير فقط';
            staticTitle.textContent = language.reason === 'php_unavailable'
                ? (text.php_unavailable_title || text.editing_title || 'تنفيذ PHP غير متاح')
                : (text.editing_title || 'تحرير فقط');
            staticReason.textContent = language.reason_text || '';
        }

        copyButton.disabled = false;
    }

    function setPreviewSizesVisible(visible) {
        if (previewSizes) {
            previewSizes.hidden = !visible;
        }
    }

    function applyPreviewSize(size) {
        if (size !== 'tablet' && size !== 'mobile') {
            size = 'desktop';
        }

        state.previewSize = size;

        if (previewWrap) {
            previewWrap.setAttribute('data-preview-size', size);
        }

        if (previewSizes) {
            previewSizes.querySelectorAll('[data-action="preview-size"]').forEach(function (button) {
                var active = button.getAttribute('data-size') === size;
                button.classList.toggle('is-active', active);
                button.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
        }

        storageSet('nv-lab-preview-size', size);
    }

    function teardownFrame() {
        if (state.frame) {
            if (markupFrame && state.frame === markupFrame) {
                markupFrame.setAttribute('src', 'about:blank');
                markupFrame.hidden = true;
            } else if (state.frame.parentNode) {
                state.frame.parentNode.removeChild(state.frame);
            }

            state.frame = null;
        }

        state.frameReady = false;
        state.pendingHtml = null;
        state.previewActive = false;
        clearPreviewError();
        previewEmpty.hidden = false;
        if (consolePanel) {
            consolePanel.hidden = true;
        }
    }

    function shellBadge(language) {
        if (!supportBadge) {
            return;
        }

        var support = language.support || 'edit';
        supportBadge.hidden = false;
        supportBadge.className = 'code-lab-badge ' + (support === 'run' ? 'is-run' : (support === 'unavailable' ? 'is-off' : 'is-edit'));
        supportBadge.textContent = language.support_label || '';

        if (language.reason_text) {
            supportBadge.title = language.reason_text;
        } else {
            supportBadge.removeAttribute('title');
        }
    }

    function hideEditorEmpty(showEditor) {
        if (editorEmpty) {
            editorEmpty.hidden = showEditor;
        }

        if (editorHost) {
            editorHost.style.visibility = showEditor ? 'visible' : 'hidden';
        }
    }

    function setRunning(isRunning) {
        state.running = isRunning;
        var language = currentLanguage();
        var run = language ? language.run : 'none';

        runButton.disabled = isRunning || !(run === 'preview' || (run === 'sql' && sqlReady) || run === 'php');
        runLabel.textContent = isRunning ? (text.running || 'جارٍ التشغيل…') : (text.run || 'تشغيل');
    }

    /* ----------------------------------------------------------- preview */

    function clearAutoPreview() {
        if (state.previewTimer) {
            window.clearTimeout(state.previewTimer);
            state.previewTimer = null;
        }
    }

    function scheduleAutoPreview() {
        clearAutoPreview();
        var language = currentLanguage();

        if (!language || language.run !== 'preview') {
            return;
        }

        state.previewTimer = window.setTimeout(function () {
            state.previewTimer = null;
            var latest = currentLanguage();

            if (latest && latest.run === 'preview' && !state.running) {
                runPreview(true);
            }
        }, 600);
    }

    function forceAutoPreviewNow() {
        clearAutoPreview();
        var language = currentLanguage();

        if (language && language.run === 'preview' && !state.running) {
            runPreview(true);
        }
    }

    function escapeClosing(code, tag) {
        return String(code).replace(new RegExp('</' + tag, 'gi'), '<\\/' + tag);
    }

    function buildPreviewDocument() {
        if (!state.project) {
            return '';
        }

        var html = null;
        var styles = [];
        var scripts = [];
        var activeFile = findFile(state.activeFileId);
        var activeHtmlId = (assignmentMode && activeFile && activeFile.language === 'html')
            ? Number(activeFile.id)
            : null;
        var taskPrefix = (assignmentMode && state.currentTaskId)
            ? assignmentTaskPrefix(state.currentTaskId)
            : '';

        state.project.files.forEach(function (file) {
            var content = state.contents[file.id] !== undefined ? state.contents[file.id] : (file.content || '');
            var inTask = taskPrefix === '' || String(file.path).indexOf(taskPrefix) === 0;

            if (file.language === 'html') {
                if (activeHtmlId !== null) {
                    if (Number(file.id) === activeHtmlId) {
                        html = content;
                    }
                } else if (html === null || String(file.path).toLowerCase() === 'index.html') {
                    html = content;
                }
            } else if (file.language === 'css') {
                if (inTask) {
                    styles.push(content);
                }
            } else if (file.language === 'js') {
                if (inTask) {
                    scripts.push(content);
                }
            }
        });

        var styleBlock = styles.length
            ? '<style>\n' + styles.map(function (css) { return escapeClosing(css, 'style'); }).join('\n') + '\n</style>'
            : '';
        var scriptBlock = scripts.length
            ? '<script>\n' + scripts.map(function (js) { return escapeClosing(js, 'script'); }).join('\n') + '\n</script>'
            : '';

        if (html === null) {
            return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
                + styleBlock + '</head><body>' + scriptBlock + '</body></html>';
        }

        var document_ = String(html);

        if (styleBlock) {
            var headClose = document_.toLowerCase().lastIndexOf('</head>');

            if (headClose !== -1) {
                document_ = document_.slice(0, headClose) + styleBlock + document_.slice(headClose);
            } else {
                document_ = styleBlock + document_;
            }
        }

        if (scriptBlock) {
            var bodyClose = document_.toLowerCase().lastIndexOf('</body>');

            if (bodyClose !== -1) {
                document_ = document_.slice(0, bodyClose) + scriptBlock + document_.slice(bodyClose);
            } else {
                document_ += scriptBlock;
            }
        }

        return document_;
    }

    function appendConsole(level, message) {
        if (!consoleOutput) {
            return;
        }

        var item = el('li', 'code-lab-console-line is-' + (level || 'log'));
        item.appendChild(el('span', 'code-lab-console-level', level === 'error' ? '✕' : (level === 'warn' ? '!' : '›')));
        item.appendChild(el('span', 'code-lab-console-text', message));
        consoleOutput.appendChild(item);
        consoleOutput.scrollTop = consoleOutput.scrollHeight;

        if (consoleEmpty) {
            consoleEmpty.hidden = true;
        }
    }

    function clearConsole() {
        if (consoleOutput) {
            clear(consoleOutput);
        }

        if (consoleEmpty) {
            consoleEmpty.hidden = false;
        }
    }

    function postPendingPreview() {
        if (!state.frame || !state.frameReady || state.pendingHtml === null) {
            return;
        }

        var payload = state.pendingHtml;
        state.pendingHtml = null;
        state.frame.contentWindow.postMessage({ type: 'nv-lab-run', html: payload }, '*');
    }

    function ensurePreviewFrame() {
        if (state.frame) {
            return state.frame;
        }

        var frame = markupFrame;

        if (!frame) {
            frame = document.createElement('iframe');
            frame.className = 'code-lab-frame';
            frame.setAttribute('data-lab-frame', '');
            previewWrap.insertBefore(frame, previewEmpty);
            markupFrame = frame;
        }

        frame.setAttribute('sandbox', 'allow-scripts');
        frame.setAttribute('referrerpolicy', 'no-referrer');
        frame.setAttribute('title', text.preview_title || 'معاينة');

        if (frame.dataset.nvLabBound !== '1') {
            frame.dataset.nvLabBound = '1';
            frame.addEventListener('load', function () {
                if (state.frame !== frame || (frame.getAttribute('src') || '').indexOf('/preview') === -1) {
                    return;
                }

                state.frameReady = true;
                postPendingPreview();
            });
        }

        frame.hidden = false;
        frame.setAttribute('src', base + '/preview');
        state.frame = frame;
        state.frameReady = false;
        previewEmpty.hidden = true;

        return frame;
    }

    function runPreview(isAuto) {
        clearAutoPreview();
        var document_ = buildPreviewDocument();

        if (!document_) {
            return;
        }

        if (document_.length > 1500000) {
            showPreviewError(text.too_large || 'المعاينة أكبر من الحد المسموح.');
            return;
        }

        clearPreviewError();
        clearConsole();

        if (consolePanel) {
            consolePanel.hidden = false;
        }

        state.previewActive = true;
        previewEmpty.hidden = true;

        var frame = state.frame;

        if (frame
            && frame.contentWindow
            && (frame.getAttribute('src') || '').indexOf('/preview') !== -1
        ) {
            // document.open/write/close inside the shell replaces its document and
            // drops the shell's message listener, so every run reloads the shell
            // (same iframe element) and delivers the pending HTML on its load event.
            state.frameReady = false;
            state.pendingHtml = document_;
            frame.hidden = false;
            previewEmpty.hidden = true;
            frame.setAttribute('src', base + '/preview?run=' + Date.now());
            if (!isAuto) {
                state.lastPreviewManual = true;
            }
            return;
        }

        state.pendingHtml = document_;
        ensurePreviewFrame();
    }

    function resetPreview() {
        clearAutoPreview();
        teardownFrame();
        clearConsole();
        clearPreviewError();
        previewEmpty.hidden = false;
        if (consolePanel) {
            consolePanel.hidden = true;
        }
        state.previewActive = false;
    }

    function clearPreviewError() {
        var bars = previewWrap.querySelectorAll('.code-lab-run-error');

        for (var i = 0; i < bars.length; i++) {
            bars[i].parentNode.removeChild(bars[i]);
        }
    }

    function showPreviewError(message) {
        clearPreviewError();

        var bar = el('div', 'code-lab-run-error');
        bar.appendChild(el('strong', '', text.preview_title || 'معاينة'));
        bar.appendChild(el('span', '', message));

        var close = el('button', 'code-lab-run-error-close');
        close.type = 'button';
        close.setAttribute('aria-label', 'إغلاق');
        close.textContent = '×';
        on(close, 'click', function () {
            bar.parentNode.removeChild(bar);
        });
        bar.appendChild(close);

        previewWrap.insertBefore(bar, previewWrap.firstChild);
    }

    window.addEventListener('message', function (event) {
        if (!state.frame || event.source !== state.frame.contentWindow) {
            return;
        }

        var data = event.data || {};

        if (data.type === 'nv-lab-ready') {
            state.frameReady = true;
            postPendingPreview();
            return;
        }

        if (data.type === 'nv-lab-console' && data.message) {
            appendConsole(String(data.level || 'log'), String(data.message));

            if (data.level === 'error') {
                showPreviewError(String(data.message));
            }

            return;
        }

        if (data.type === 'nv-lab-error' && data.message) {
            showPreviewError(String(data.message));
        }
    });

    /* --------------------------------------------------------------- SQL */

    function renderSqlEmpty() {
        if (!sqlOutput || !sqlEmpty) {
            return;
        }

        clear(sqlOutput);
        sqlOutput.hidden = true;
        sqlEmpty.hidden = false;
        state.lastSqlResult = null;
    }

    function renderSqlResult(result) {
        state.lastSqlResult = { type: 'result', data: result };
        sqlEmpty.hidden = true;
        sqlOutput.hidden = false;
        clear(sqlOutput);

        var status = el('div', 'code-lab-sql-status');
        status.appendChild(el('span', '', text.sql_statement || 'العبارة'));
        status.appendChild(el('strong', '', result.statement));
        status.appendChild(el('span', '', text.sql_table || 'الجدول'));
        status.appendChild(el('strong', '', result.table));

        if (result.statement === 'SELECT') {
            status.appendChild(el('span', '', text.sql_rows || 'الصفوف'));
            status.appendChild(el('strong', '', result.row_count));
        } else if (result.statement !== 'CREATE') {
            status.appendChild(el('span', '', text.sql_affected || 'الصفوف المتأثرة'));
            status.appendChild(el('strong', '', result.affected));
        }

        if (result.insert_id) {
            status.appendChild(el('span', '', text.sql_insert_id || 'معرّف الإدراج'));
            status.appendChild(el('strong', '', result.insert_id));
        }

        if (typeof result.elapsed_ms === 'number') {
            status.appendChild(el('span', '', text.sql_elapsed || 'الزمن'));
            status.appendChild(el('strong', '', result.elapsed_ms + ' ms'));
        }

        sqlOutput.appendChild(status);

        if (result.statement === 'SELECT') {
            if (!result.rows.length) {
                sqlOutput.appendChild(el('p', 'code-lab-note', text.sql_no_rows || 'لا توجد صفوف'));
            } else {
                sqlOutput.appendChild(buildTable(result.columns, result.rows));
            }
        } else if (result.message) {
            sqlOutput.appendChild(el('p', 'code-lab-note', result.message));
        }

        if (result.truncated) {
            sqlOutput.appendChild(el('p', 'code-lab-note', text.sql_truncated || ''));
        }
    }

    function renderSqlError(error) {
        state.lastSqlResult = { type: 'error', data: error };
        sqlEmpty.hidden = true;
        sqlOutput.hidden = false;
        clear(sqlOutput);

        var box = el('div', 'code-lab-sql-error');
        box.appendChild(el('strong', '', text.sql_error_title || 'خطأ في قاعدة البيانات'));
        box.appendChild(el('span', '', error.message || text.network || 'خطأ'));
        sqlOutput.appendChild(box);
    }

    function buildTable(columns, rows) {
        var wrap = el('div', 'code-lab-table-wrap');
        var table = el('table');
        var head = el('thead');
        var headRow = el('tr');

        columns.forEach(function (column) {
            headRow.appendChild(el('th', '', column));
        });

        head.appendChild(headRow);
        table.appendChild(head);

        var body = el('tbody');

        rows.forEach(function (row) {
            var tr = el('tr');

            columns.forEach(function (column) {
                var cell = el('td');
                var value = row[column];

                if (value === null || value === undefined) {
                    cell.className = 'is-null';
                    cell.textContent = 'NULL';
                } else {
                    cell.textContent = String(value);
                }

                tr.appendChild(cell);
            });

            body.appendChild(tr);
        });

        table.appendChild(body);
        wrap.appendChild(table);

        return wrap;
    }

    function executeSql() {
        var sql = getEditorValue();

        if (!sql.trim()) {
            return;
        }

        setRunning(true);

        api('POST', '/sql/execute', { sql: sql })
            .then(function (payload) {
                renderSqlResult(payload.data.result);
                renderTables(payload.data.tables);
                state.tablesLoaded = true;
            })
            .catch(function (error) {
                renderSqlError(error);

                if (error.position) {
                    jumpToPosition(error.position);
                }
            })
            .then(function () {
                setRunning(false);
            });
    }

    function executePhp() {
        var code = getEditorValue();

        if (!code.trim()) {
            return;
        }

        setRunning(true);

        api('POST', '/php/execute', { code: code })
            .then(function (payload) {
                var result = payload.data.result || { output: '', stderr: '', exit: 0 };
                var combined = [];

                if (result.output) {
                    combined.push(result.output);
                }

                if (result.stderr) {
                    combined.push(result.stderr);
                }

                if (result.exit && Number(result.exit) !== 0) {
                    combined.push('Exit code: ' + result.exit);
                }

                if (phpOutput) {
                    phpOutput.textContent = combined.length ? combined.join('\n') : '';
                    phpOutput.hidden = !phpOutput.textContent;
                }

                if (phpEmpty) {
                    phpEmpty.hidden = !!(phpOutput && phpOutput.textContent);
                    if (phpEmpty.hidden === false) {
                        phpEmpty.textContent = result.exit === 0 ? (text.php_empty || '') : (text.php_error_title || '');
                    }
                }
            })
            .catch(function (error) {
                if (phpOutput) {
                    phpOutput.textContent = error.message || text.network || '';
                    phpOutput.hidden = false;
                }

                if (phpEmpty) {
                    phpEmpty.hidden = true;
                }
            })
            .then(function () {
                setRunning(false);
            });
    }

    function openTable(name) {
        var previous = state.lastSqlResult;

        api('GET', '/sql/table/' + encodeURIComponent(name))
            .then(function (payload) {
                var details = payload.data.table;
                sqlEmpty.hidden = true;
                sqlOutput.hidden = false;
                clear(sqlOutput);

                var status = el('div', 'code-lab-sql-status');
                status.appendChild(el('span', '', text.sql_table || 'الجدول'));
                status.appendChild(el('strong', '', details.name));
                status.appendChild(el('span', '', text.sql_rows || 'الصفوف'));
                status.appendChild(el('strong', '', details.rows.length));
                sqlOutput.appendChild(status);

                var back = el('button', 'btn btn-ghost btn-sm', text.sql_back || 'رجوع');
                back.type = 'button';
                on(back, 'click', function () {
                    if (previous && previous.type === 'result') {
                        renderSqlResult(previous.data);
                    } else {
                        renderSqlEmpty();
                    }
                });
                sqlOutput.appendChild(back);

                if (!details.rows.length) {
                    sqlOutput.appendChild(el('p', 'code-lab-note', text.sql_no_rows || 'لا توجد صفوف'));
                    return;
                }

                var columns = Object.keys(details.rows[0]);
                sqlOutput.appendChild(buildTable(columns, details.rows));
            })
            .catch(handleFailure);
    }

    /* --------------------------------------------------------------- run */

    function run() {
        if (state.running) {
            return;
        }

        var language = currentLanguage();

        if (!language) {
            return;
        }

        hideBanner();

        if (language.run === 'preview') {
            saveNow(false);
            runPreview();
        } else if (language.run === 'sql' && sqlReady) {
            executeSql();
        } else if (language.run === 'php' && language.support === 'run') {
            saveNow(false);
            executePhp();
        }
    }

    /* -------------------------------------------------------- assignment mode */

    function assignmentTasks() {
        return state.assignment && Array.isArray(state.assignment.tasks) ? state.assignment.tasks : [];
    }

    function assignmentItem() {
        return state.assignment && state.assignment.assignment ? state.assignment.assignment : null;
    }

    function assignmentTaskPrefix(taskId) {
        return 'task-' + Number(taskId) + '/';
    }

    function assignmentTaskFiles(taskId) {
        if (!state.project) {
            return [];
        }

        var prefix = assignmentTaskPrefix(taskId);

        return state.project.files.filter(function (file) {
            return String(file.path).indexOf(prefix) === 0;
        });
    }

    function assignmentVisibleFiles() {
        if (!state.project) {
            return [];
        }

        if (!assignmentMode) {
            return state.project.files;
        }

        if (!assignmentTasks().length || !state.currentTaskId) {
            return state.project.files;
        }

        return assignmentTaskFiles(state.currentTaskId);
    }

    function isTaskComplete(task) {
        if (!state.project || !task) {
            return false;
        }

        var prefix = assignmentTaskPrefix(task.id);
        var files = assignmentTaskFiles(task.id);

        if (!files.length) {
            return false;
        }

        var tokens = Array.isArray(task.required_list) ? task.required_list : [];

        if (!tokens.length) {
            return true;
        }

        var exact = {};
        var base = {};

        files.forEach(function (file) {
            var rel = String(file.path).slice(prefix.length).replace(/\\/g, '/').replace(/^\/+/, '');
            exact[rel] = true;
            var parts = rel.split('/');
            base[(parts[parts.length - 1] || '').toLowerCase()] = true;
        });

        for (var i = 0; i < tokens.length; i++) {
            var norm = String(tokens[i]).replace(/\\/g, '/').replace(/^\/+/, '');
            var parts2 = norm.split('/');
            var baseName = (parts2[parts2.length - 1] || '').toLowerCase();

            if (!exact[norm] && !base[baseName]) {
                return false;
            }
        }

        return true;
    }

    function updateAssignmentTaskStates() {
        if (!assignmentMode) {
            return;
        }

        assignmentTasks().forEach(function (task) {
            var complete = isTaskComplete(task);
            var stateEl = root.querySelector('[data-task-state="' + Number(task.id) + '"]');

            if (stateEl) {
                stateEl.textContent = complete
                    ? (text.task_complete || 'مكتملة')
                    : (text.task_incomplete || 'غير مكتملة');
                stateEl.classList.toggle('is-complete', complete);
                stateEl.classList.toggle('is-incomplete', !complete);
            }
        });

        updateTaskDetail();
    }

    function updateTaskActiveButtons() {
        root.querySelectorAll('[data-action="select-task"]').forEach(function (button) {
            var active = Number(button.getAttribute('data-task-id')) === Number(state.currentTaskId);
            button.classList.toggle('is-active', active);
            button.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
    }

    function updateTaskDetail() {
        if (!taskDetailTitle || !assignmentMode) {
            return;
        }

        var task = null;
        var tasks = assignmentTasks();

        for (var i = 0; i < tasks.length; i++) {
            if (Number(tasks[i].id) === Number(state.currentTaskId)) {
                task = tasks[i];
                break;
            }
        }

        if (!task) {
            return;
        }

        taskDetailTitle.textContent = task.title_ar || '';

        if (taskDetailDescription) {
            taskDetailDescription.innerHTML = task.description_html || '';
            taskDetailDescription.hidden = !(task.description_html || '');
        }

        if (taskDetailNotes) {
            taskDetailNotes.innerHTML = task.notes_html || '';
            taskDetailNotes.hidden = !(task.notes_html || '');
        }

        if (taskDetailRequired) {
            clear(taskDetailRequired);
            var tokens = Array.isArray(task.required_list) ? task.required_list : [];

            if (tokens.length) {
                taskDetailRequired.appendChild(document.createTextNode((text.task_required_label || 'الملفات المطلوبة') + ': '));
                taskDetailRequired.appendChild(el('code', '', tokens.join(', ')));
            }
        }

        if (taskDetailState) {
            var complete = isTaskComplete(task);
            taskDetailState.textContent = complete
                ? (text.task_complete || 'مكتملة')
                : (text.task_incomplete || 'غير مكتملة');
            taskDetailState.classList.toggle('is-complete', complete);
            taskDetailState.classList.toggle('is-incomplete', !complete);
        }
    }

    function selectTask(taskId) {
        if (!assignmentMode) {
            return;
        }

        state.currentTaskId = Number(taskId);
        updateTaskActiveButtons();
        updateTaskDetail();
        renderFiles();
        updateAssignmentTaskStates();

        var files = assignmentTaskFiles(state.currentTaskId);

        if (!files.length) {
            clearActiveFile();
            return;
        }

        var preferred = null;
        var wanted = 'task-' + state.currentTaskId + '/index.html';

        for (var i = 0; i < files.length; i++) {
            if (String(files[i].path).toLowerCase() === wanted) {
                preferred = files[i];
                break;
            }
        }

        if (!preferred) {
            preferred = files[0];
        }

        if (Number(state.activeFileId) === Number(preferred.id)) {
            return;
        }

        openFile(preferred.id);
    }

    function assignmentValidationErrors() {
        var errors = [];
        var tasks = assignmentTasks();

        if (!state.project || !state.project.files.length) {
            errors.push(text.submit_no_files || '');
            return errors;
        }

        if (tasks.length) {
            tasks.forEach(function (task) {
                if (!isTaskComplete(task)) {
                    errors.push(String(task.title_ar || ''));
                }
            });
        }

        return errors;
    }

    function applyAssignmentContext(context) {
        if (!context || !context.assignment) {
            return;
        }

        state.assignment = context;
        var item = context.assignment;
        var badge = root.querySelector('.code-lab-assignment-badge');

        if (badge) {
            badge.className = 'code-lab-assignment-badge is-' + (item.workflow_status || 'not_started');
            badge.textContent = item.workflow_label || '';
        }

        if (submitAssignmentButton) {
            submitAssignmentButton.disabled = !item.can_submit || state.submitting;
        }

        if (submitHintEl) {
            submitHintEl.textContent = item.can_submit
                ? (context.submit_hint || '')
                : (context.submit_closed || '');
        }

        updateAssignmentTaskStates();
    }

    function submitAssignment() {
        if (!assignmentMode || !state.assignment || !state.project || state.submitting) {
            return;
        }

        hideBanner();
        var item = assignmentItem();

        if (item && !item.can_submit) {
            showBanner(text.submit_closed || '');
            return;
        }

        var missing = assignmentValidationErrors();

        if (missing.length) {
            showBanner((text.submit_incomplete || 'أكمل جميع المهام المطلوبة قبل التسليم:') + ' ' + missing.join('، '));
            return;
        }

        var paths = state.project.files.map(function (file) { return String(file.path); });
        var message = (text.submit_confirm_text || '') + '\n' + paths.join('\n');

        confirmAction(
            text.submit_confirm_title || '',
            message,
            doSubmitAssignment,
            text.submit_confirm_button || text.submit || ''
        );
    }

    function doSubmitAssignment() {
        if (!state.assignment || !state.project || state.submitting) {
            return;
        }

        var item = assignmentItem();

        if (!item) {
            return;
        }

        state.submitting = true;

        if (submitLabelEl) {
            submitLabelEl.textContent = text.submitting || '';
        }

        if (submitAssignmentButton) {
            submitAssignmentButton.disabled = true;
        }

        flushSave()
            .catch(function () { return null; })
            .then(function () {
                return api('POST', '/assignment/' + Number(item.id) + '/submit', {
                    project_id: state.project.id
                });
            })
            .then(function (payload) {
                state.submitting = false;

                if (submitLabelEl) {
                    submitLabelEl.textContent = text.submit || '';
                }

                var data = payload.data || {};
                showBanner(data.message || '', 'success');

                if (data.context) {
                    applyAssignmentContext(data.context);
                } else if (submitAssignmentButton) {
                    submitAssignmentButton.disabled = false;
                }
            })
            .catch(function (error) {
                state.submitting = false;

                if (submitLabelEl) {
                    submitLabelEl.textContent = text.submit || '';
                }

                if (submitAssignmentButton) {
                    submitAssignmentButton.disabled = false;
                }

                showBanner((error && error.message) || text.network || '');
            });
    }

    /* ----------------------------------------------------- mobile toolbar */

    function focusActiveEditor() {
        if (!state.activeFileId) {
            return;
        }

        if (cm) {
            cm.focus();
        } else if (fallback) {
            fallback.focus();
        }
    }

    function insertSymbol(symbol) {
        if (!state.activeFileId || typeof symbol !== 'string') {
            return;
        }

        if (cm) {
            var doc = cm.getDoc();
            doc.replaceSelection(symbol);
            cm.focus();
            return;
        }

        if (fallback) {
            var start = typeof fallback.selectionStart === 'number' ? fallback.selectionStart : fallback.value.length;
            var end = typeof fallback.selectionEnd === 'number' ? fallback.selectionEnd : start;
            fallback.setRangeText(symbol, start, end, 'end');
            handleFallbackInput();
            fallback.focus();
        }
    }

    function indentFallbackLines() {
        if (!fallback) {
            return;
        }

        var value = fallback.value;
        var start = fallback.selectionStart;
        var end = fallback.selectionEnd;
        var lineStart = value.lastIndexOf('\n', Math.max(0, start - 1)) + 1;
        var lineEnd = value.indexOf('\n', end);

        if (lineEnd === -1) {
            lineEnd = value.length;
        }

        var block = value.slice(lineStart, lineEnd);
        var next = '  ' + block.replace(/\n/g, '\n  ');
        fallback.setRangeText(next, lineStart, lineEnd, 'end');
        fallback.selectionStart = start + 2;
        fallback.selectionEnd = end + 2;
        handleFallbackInput();
        fallback.focus();
    }

    function handleSymbolAction(action) {
        if (action === 'run') {
            run();
            return;
        }

        if (action === 'save') {
            saveNow(true).catch(handleFailure);
            focusActiveEditor();
            return;
        }

        if (!state.activeFileId) {
            return;
        }

        if (action === 'tab') {
            insertSymbol('  ');
            return;
        }

        if (action === 'indent') {
            if (cm) {
                cm.indentSelection('add');
                cm.focus();
            } else {
                indentFallbackLines();
            }
            return;
        }

        if (action === 'undo') {
            if (cm) {
                cm.undo();
                cm.focus();
            } else if (fallback) {
                fallback.focus();
                try { document.execCommand('undo'); } catch (e) {}
                handleFallbackInput();
            }
            return;
        }

        if (action === 'redo') {
            if (cm) {
                cm.redo();
                cm.focus();
            } else if (fallback) {
                fallback.focus();
                try { document.execCommand('redo'); } catch (e) {}
                handleFallbackInput();
            }
        }
    }

    function setupSymbols() {
        if (!symbolsBar) {
            return;
        }

        on(symbolsBar, 'pointerdown', function (event) {
            if (event.target.closest('button')) {
                event.preventDefault();
            }
        });

        on(symbolsBar, 'mousedown', function (event) {
            if (event.target.closest('button')) {
                event.preventDefault();
            }
        });

        on(symbolsBar, 'click', function (event) {
            var button = event.target.closest('button');

            if (!button) {
                return;
            }

            var symbol = button.getAttribute('data-symbol');

            if (symbol !== null) {
                insertSymbol(symbol);
                return;
            }

            var action = button.getAttribute('data-symbol-action');

            if (action) {
                handleSymbolAction(action);
            }
        });
    }

    /* -------------------------------------------------------------- dialogs */

    var dialogs = {};
    var dialogContext = {};

    function dialog(name) {
        return dialogs[name] || null;
    }

    function openDialog(name, context, focusSelector) {
        var node = dialog(name);

        if (!node) {
            return;
        }

        dialogContext[name] = context || {};
        var errorEl = node.querySelector('[data-dialog-error]');

        if (errorEl) {
            errorEl.hidden = true;
        }

        if (typeof node.showModal === 'function') {
            node.showModal();
        } else {
            node.setAttribute('open', 'open');
        }

        if (focusSelector) {
            var field = node.querySelector(focusSelector);

            if (field) {
                field.focus();
                if (field.select) {
                    field.select();
                }
            }
        }
    }

    function closeDialog(name) {
        var node = dialog(name);

        if (!node) {
            return;
        }

        if (typeof node.close === 'function') {
            node.close();
        } else {
            node.removeAttribute('open');
        }
    }

    function showDialogError(name, message) {
        var node = dialog(name);

        if (!node) {
            return;
        }

        var errorEl = node.querySelector('[data-dialog-error]');

        if (errorEl) {
            errorEl.textContent = message;
            errorEl.hidden = false;
        }
    }

    function confirmAction(title, message, callback, buttonLabel) {
        var node = dialog('confirm');

        if (!node) {
            callback();
            return;
        }

        node.querySelector('[data-confirm-title]').textContent = title;
        node.querySelector('[data-confirm-message]').textContent = message;
        var button = node.querySelector('[data-confirm-button]');

        if (button && buttonLabel) {
            button.textContent = buttonLabel;
        }

        openDialog('confirm', { onConfirm: callback });
    }

    function setupDialogs() {
        root.querySelectorAll('dialog[data-dialog]').forEach(function (node) {
            dialogs[node.getAttribute('data-dialog')] = node;
            node.querySelectorAll('[data-dialog-cancel]').forEach(function (button) {
                on(button, 'click', function () {
                    closeDialog(node.getAttribute('data-dialog'));
                });
            });
        });

        var projectForm = root.querySelector('[data-dialog-form="project"]');

        on(projectForm, 'submit', function (event) {
            event.preventDefault();
            var form = projectForm;
            var name = form.elements.name.value.trim();
            var template = form.elements.template.value;

            api('POST', '/projects', { name: name, template: template })
                .then(function (payload) {
                    closeDialog('project');
                    form.reset();
                    return loadData().then(function () {
                        return openProject(payload.data.project.id);
                    });
                })
                .catch(function (error) {
                    showDialogError('project', error.message || text.network);
                });
        });

        var renameForm = root.querySelector('[data-dialog-form="rename"]');

        on(renameForm, 'submit', function (event) {
            event.preventDefault();
            var id = dialogContext.rename ? dialogContext.rename.id : null;
            var name = renameForm.elements.name.value.trim();

            if (!id) {
                return;
            }

            api('POST', '/projects/' + id + '/rename', { name: name })
                .then(function () {
                    closeDialog('rename');
                    var project = findProject(id);

                    if (project) {
                        project.name = name;
                    }

                    if (state.project && Number(state.project.id) === Number(id)) {
                        state.project.name = name;
                    }

                    renderProjects();
                })
                .catch(function (error) {
                    showDialogError('rename', error.message || text.network);
                });
        });

        var fileForm = root.querySelector('[data-dialog-form="file"]');

        on(fileForm, 'submit', function (event) {
            event.preventDefault();
            var context = dialogContext.file || {};
            var path = fileForm.elements.path.value.trim();

            if (!context.projectId) {
                return;
            }

            if (assignmentMode && state.currentTaskId) {
                var taskPrefix = 'task-' + state.currentTaskId + '/';
                if (path.indexOf(taskPrefix) !== 0) {
                    path = taskPrefix + path.replace(/^\/+/, '');
                }
            }

            api('POST', '/projects/' + context.projectId + '/files', { path: path })
                .then(function (payload) {
                    closeDialog('file');
                    fileForm.reset();

                    if (state.project && Number(state.project.id) === Number(context.projectId)) {
                        return openProject(context.projectId, payload.data.file.id);
                    }

                    return null;
                })
                .catch(function (error) {
                    showDialogError('file', error.message || text.network);
                });
        });

        var confirmForm = root.querySelector('[data-dialog-form="confirm"]');

        on(confirmForm, 'submit', function (event) {
            event.preventDefault();
            var callback = dialogContext.confirm ? dialogContext.confirm.onConfirm : null;
            closeDialog('confirm');

            if (typeof callback === 'function') {
                callback();
            }
        });
    }

    /* --------------------------------------------------------------- actions */

    function duplicateProject(id) {
        api('POST', '/projects/' + id + '/duplicate', {})
            .then(function (payload) {
                return loadData().then(function () {
                    var newId = payload.data && payload.data.project ? payload.data.project.id : null;

                    if (newId) {
                        return openProject(newId);
                    }

                    return null;
                });
            })
            .catch(handleFailure);
    }

    function resetSqlTables() {
        confirmAction(
            text.confirm_sql_title || 'إعادة تعيين بيانات التدريب',
            text.confirm_sql_text || 'سيتم حذف كل جداولك في قاعدة التدريب. هل تريد المتابعة؟',
            function () {
                api('POST', '/sql/reset', {})
                    .then(function (payload) {
                        state.tablesLoaded = true;
                        renderTables(payload.data.tables || []);
                        renderSqlEmpty();
                    })
                    .catch(handleFailure);
            }
        );
    }

    function deleteProject(id) {
        var project = findProject(id);
        confirmAction(
            text.confirm_project_title || 'حذف المشروع',
            text.confirm_project_text || 'هل تريد المتابعة؟',
            function () {
                api('POST', '/projects/' + id + '/delete')
                    .then(function () {
                        if (state.project && Number(state.project.id) === Number(id)) {
                            state.project = null;
                            clearActiveFile();
                        }

                        return loadData().then(function () {
                            if (state.projects.length) {
                                return openProject(state.projects[0].id);
                            }

                            clearActiveFile();
                            return null;
                        });
                    })
                    .catch(handleFailure);
            }
        );
    }

    function deleteFile(id) {
        if (!state.project) {
            return;
        }

        var projectId = state.project.id;
        confirmAction(
            text.confirm_file_title || 'حذف الملف',
            text.confirm_file_text || 'هل تريد المتابعة؟',
            function () {
                api('POST', '/files/' + id + '/delete')
                    .then(function () {
                        return openProject(projectId);
                    })
                    .catch(handleFailure);
            }
        );
    }

    function disarmReset() {
        state.resetArmed = false;

        if (state.resetTimer) {
            window.clearTimeout(state.resetTimer);
            state.resetTimer = null;
        }

        if (resetLabel) {
            resetLabel.textContent = text.reset || 'إعادة تعيين';
        }

        if (resetButton) {
            resetButton.classList.remove('is-armed');
        }
    }

    function resetFile() {
        var file = findFile(state.activeFileId);

        if (!file) {
            return;
        }

        if (state.dirty && !state.resetArmed) {
            state.resetArmed = true;

            if (resetLabel) {
                resetLabel.textContent = text.reset_armed || 'تأكيد الاستعادة؟';
            }

            if (resetButton) {
                resetButton.classList.add('is-armed');
            }

            state.resetTimer = window.setTimeout(disarmReset, 3500);
            return;
        }

        var saved = state.savedContents[file.id];
        saved = saved === undefined ? (file.content || '') : saved;

        disarmReset();

        if (state.saveTimer) {
            window.clearTimeout(state.saveTimer);
            state.saveTimer = null;
        }

        state.contents[file.id] = saved;
        state.dirty = false;
        setEditorValue(saved);
        setSaveState('', '');
        setRunning(false);
        refreshEditor();
    }

    function setupActions() {
        root.addEventListener('click', function (event) {
            var target = event.target.closest('[data-action]');

            if (!target) {
                return;
            }

            var action = target.getAttribute('data-action');
            var id = target.getAttribute('data-id');
            var name = target.getAttribute('data-name');

            if (action === 'open-project') {
                openProject(id);
            } else if (action === 'rename-project') {
                var project = findProject(id);
                var form = root.querySelector('[data-dialog-form="rename"]');

                if (project && form) {
                    form.elements.name.value = project.name;
                    openDialog('rename', { id: id }, 'input[name="name"]');
                }
            } else if (action === 'duplicate-project') {
                duplicateProject(id);
            } else if (action === 'delete-project') {
                deleteProject(id);
            } else if (action === 'preview-size') {
                applyPreviewSize(target.getAttribute('data-size'));
            } else if (action === 'reset-sql') {
                resetSqlTables();
            } else if (action === 'new-project') {
                if (!installed) {
                    return;
                }

                openDialog('project', {}, 'input[name="name"]');
            } else if (action === 'new-file') {
                if (!installed || !state.project) {
                    return;
                }

                var fileForm = root.querySelector('[data-dialog-form="file"]');

                if (fileForm) {
                    fileForm.reset();
                }

                openDialog('file', { projectId: state.project.id }, 'input[name="path"]');
            } else if (action === 'open-file') {
                openFile(id);
            } else if (action === 'delete-file') {
                deleteFile(id);
            } else if (action === 'run') {
                run();
            } else if (action === 'reset-file') {
                resetFile();
            } else if (action === 'reset-preview') {
                resetPreview();
            } else if (action === 'export-project') {
                exportProjectZip();
            } else if (action === 'select-task') {
                selectTask(target.getAttribute('data-task-id'));
            } else if (action === 'submit-assignment') {
                submitAssignment();
            } else if (action === 'clear-console') {
                clearConsole();
            } else if (action === 'copy') {
                copyEditor();
            } else if (action === 'toggle-editor') {
                togglePane('editor');
            } else if (action === 'toggle-result') {
                togglePane('result');
            } else if (action === 'tab-editor') {
                showMobilePane('editor');
            } else if (action === 'tab-result') {
                showMobilePane('result');
            } else if (action === 'open-table') {
                openTable(name);
            } else if (action === 'banner-close') {
                hideBanner();
            }
        });

        root.querySelectorAll('.code-lab-examples code').forEach(function (example) {
            on(example, 'click', function () {
                var language = currentLanguage();

                if (!language || language.run !== 'sql') {
                    return;
                }

                setEditorValue(example.textContent);
                state.contents[state.activeFileId] = example.textContent;
                state.dirty = true;
                setSaveState('unsaved');
                scheduleSave();
            });
        });
    }

    function exportProjectZip() {
        if (!state.project) {
            return;
        }

        flushSave()
            .then(function () {
                window.location.href = base + '/projects/' + encodeURIComponent(state.project.id) + '/export';
            })
            .catch(handleFailure);
    }

    function copyEditor() {
        var value = getEditorValue();
        var done = function () {
            var original = copyButton.textContent;
            copyButton.textContent = text.copied || 'تم النسخ';
            window.setTimeout(function () {
                copyButton.textContent = original;
            }, 1200);
        };

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(value).then(done, function () { legacyCopy(value, done); });
        } else {
            legacyCopy(value, done);
        }
    }

    function legacyCopy(value, done) {
        var area = document.createElement('textarea');
        area.value = value;
        area.setAttribute('readonly', 'readonly');
        area.style.position = 'absolute';
        area.style.insetInlineStart = '-9999px';
        document.body.appendChild(area);
        area.select();

        try {
            document.execCommand('copy');
            done();
        } catch (error) {
            /* clipboard unavailable */
        }

        document.body.removeChild(area);
    }

    function isMobile() {
        return window.matchMedia('(max-width: 991px)').matches;
    }

    function togglePane(pane) {
        if (isMobile()) {
            showMobilePane(pane === 'editor' ? 'result' : 'editor');
            return;
        }

        if (pane === 'editor') {
            var hidden = workspace.classList.toggle('is-editor-hidden');
            updateCollapseLabels(editorPane, hidden);
        } else {
            var resultHidden = workspace.classList.toggle('is-result-hidden');
            updateCollapseLabels(resultPane, resultHidden);
        }

        refreshEditor();
    }

    function updateCollapseLabels(pane, collapsed) {
        var button = pane.querySelector('[data-action^="toggle-"]');

        if (!button) {
            return;
        }

        button.setAttribute('aria-pressed', collapsed ? 'true' : 'false');
        var hideLabel = button.querySelector('[data-label-hide]');
        var showLabel = button.querySelector('[data-label-show]');

        if (hideLabel && showLabel) {
            hideLabel.hidden = collapsed;
            showLabel.hidden = !collapsed;
        }
    }

    function showMobilePane(pane) {
        workspace.classList.toggle('is-showing-editor', pane === 'editor');
        workspace.classList.toggle('is-showing-result', pane === 'result');

        if (tabs.editor && tabs.result) {
            tabs.editor.classList.toggle('is-active', pane === 'editor');
            tabs.result.classList.toggle('is-active', pane === 'result');
            tabs.editor.setAttribute('aria-selected', pane === 'editor' ? 'true' : 'false');
            tabs.result.setAttribute('aria-selected', pane === 'result' ? 'true' : 'false');
        }

        if (pane === 'editor') {
            refreshEditor();
        }
    }

    /* ---------------------------------------------------------------- init */

    function boot() {
        setupDialogs();
        setupActions();
        setupSymbols();
        initEditor();
        applyPreviewSize(storageGet('nv-lab-preview-size') || 'desktop');
        setPreviewSizesVisible(false);

        if (assignmentMode && state.assignment && state.assignment.project && state.assignment.project.id) {
            var tasks = assignmentTasks();
            state.currentTaskId = tasks.length ? Number(tasks[0].id) : null;
            updateTaskActiveButtons();
            updateTaskDetail();

            if (submitAssignmentButton) {
                var item = assignmentItem();
                submitAssignmentButton.disabled = !(item && item.can_submit);
            }

            var preferredId = null;
            var prefix = state.currentTaskId ? assignmentTaskPrefix(state.currentTaskId) : '';
            var initialFiles = Array.isArray(state.assignment.project.files) ? state.assignment.project.files : [];

            for (var i = 0; i < initialFiles.length; i++) {
                if (prefix && String(initialFiles[i].path).toLowerCase() === prefix + 'index.html') {
                    preferredId = initialFiles[i].id;
                    break;
                }
            }

            if (!preferredId && initialFiles.length) {
                if (prefix) {
                    for (var j = 0; j < initialFiles.length; j++) {
                        if (String(initialFiles[j].path).indexOf(prefix) === 0) {
                            preferredId = initialFiles[j].id;
                            break;
                        }
                    }
                } else {
                    preferredId = initialFiles[0].id;
                }
            }

            loadData().then(function () {
                return openProject(Number(state.assignment.project.id), preferredId);
            }).catch(handleFailure);

            return;
        }

        loadData().then(function () {
            var restoreProject = parseInt(storageGet('nv-lab-project') || '0', 10);
            var restoreFile = parseInt(storageGet('nv-lab-file') || '0', 10);
            var target = restoreProject && findProject(restoreProject)
                ? restoreProject
                : (state.projects.length ? state.projects[0].id : null);

            if (target) {
                return openProject(target, restoreFile || null);
            }

            clearActiveFile();
            return null;
        }).catch(handleFailure);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
