(function ($) {
    'use strict';

    var $root = $('#admin-users');
    if (!$root.length) {
        return;
    }

    var endpoint = String($root.attr('data-endpoint') || '');
    if (endpoint === '') {
        return;
    }

    var $form = $('#admin-users-filters');
    var $q = $('#admin-users-q');
    var $role = $('#admin-users-role');
    var $status = $('#admin-users-status');
    var $results = $('#admin-users-results');
    var $summary = $('#admin-users-summary');
    var $loading = $('#admin-users-loading');
    var $error = $('#admin-users-error');
    var $errorMessage = $('#admin-users-error-message');
    var $retry = $('#admin-users-retry');
    var $empty = $('#admin-users-empty');
    var $tableWrap = $('#admin-users-table-wrap');
    var $pagination = $('#admin-users-pagination');
    var $rows = $('#admin-users-rows');
    var template = document.getElementById('admin-users-row-template');

    var $list = $('#admin-users-list');
    var $detail = $('#admin-user-detail');
    var $detailBack = $('#admin-user-detail-back');
    var $detailLoading = $('#admin-user-detail-loading');
    var $detailError = $('#admin-user-detail-error');
    var $detailErrorMessage = $('#admin-user-detail-error-message');
    var $detailRetry = $('#admin-user-detail-retry');
    var $detailContent = $('#admin-user-detail-content');
    var $detailBody = $('#admin-user-detail-body');
    var detailTemplate = document.getElementById('admin-user-detail-template');

    if (!template || !$rows.length) {
        return;
    }

    var labelPrev = String($root.attr('data-label-prev') || '');
    var labelNext = String($root.attr('data-label-next') || '');
    var labelPage = String($root.attr('data-label-page') || '');
    var labelError = String($root.attr('data-error-default') || '');
    var labelDetailError = String($root.attr('data-detail-error') || '');
    var labelNotFound = String($root.attr('data-detail-not-found') || '');
    var labelDetailErrorTitle = String($root.attr('data-detail-error-title') || '');
    var labelNotFoundTitle = String($root.attr('data-detail-not-found-title') || '');
    var labelNotProvided = String($root.attr('data-detail-not-provided') || '');
    var labelSaving = String($root.attr('data-label-saving') || '');
    var labelVerifying = String($root.attr('data-label-verifying') || '');
    var labelUncertain = String($root.attr('data-label-uncertain') || '');
    var labelNotApplied = String($root.attr('data-label-not-applied') || '');
    var labelSetupUncertain = String($root.attr('data-label-setup-uncertain') || '');
    var labelNoChange = String($root.attr('data-label-no-change') || '');
    var labelProfileSaved = String($root.attr('data-label-profile-saved') || '');
    var labelRoleUpdated = String($root.attr('data-label-role-updated') || '');
    var labelSuspended = String($root.attr('data-label-suspended') || '');
    var labelActivated = String($root.attr('data-label-activated') || '');
    var confirmRole = String($root.attr('data-confirm-role') || '');
    var confirmSuspend = String($root.attr('data-confirm-suspend') || '');
    var loginUrl = String($root.attr('data-login-url') || '');
    var csrfInput = document.getElementById('admin-users-csrf');
    var $detailFeedback = $('#admin-user-detail-feedback');

    var createEndpoint = String($root.attr('data-create-endpoint') || '');
    var createDialog = document.getElementById('admin-user-create-dialog');
    var createForm = document.getElementById('admin-user-create-form');
    var createSuccess = document.getElementById('admin-user-create-success');
    var createSuccessTitle = document.getElementById('admin-user-create-success-title');
    var createMessage = createSuccess
        ? createSuccess.querySelector('[data-create-message]')
        : null;
    var createFeedback = createForm
        ? createForm.querySelector('[data-create-feedback]')
        : null;
    var createFilterNote = createSuccess
        ? createSuccess.querySelector('[data-create-filter-note]')
        : null;
    var createCopyStatus = createSuccess
        ? createSuccess.querySelector('[data-copy-status]')
        : null;
    var createActionStatus = createSuccess
        ? createSuccess.querySelector('[data-create-action-status]')
        : null;
    var createSetupBox = createSuccess
        ? createSuccess.querySelector('[data-setup-box]')
        : null;
    var createSetupInput = document.getElementById('admin-user-setup-link');
    var createSetupExpiry = createSuccess
        ? createSuccess.querySelector('[data-setup-expiry]')
        : null;
    var createCopyButton = createSuccess
        ? createSuccess.querySelector('[data-copy-setup]')
        : null;
    var createSetupAgain = createSuccess
        ? createSuccess.querySelector('[data-action="setup-created"]')
        : null;
    var createSubmit = createForm
        ? createForm.querySelector('[data-role="create-submit"]')
        : null;
    var createOpenButton = document.getElementById('admin-user-create-open');
    var createBusy = false;
    var setupBusy = false;
    var createdId = 0;
    var lastCreateFocus = null;
    var createSubmitLabel = createSubmit ? createSubmit.textContent : '';
    var createEnabled = createEndpoint !== ''
        && createDialog !== null
        && createForm !== null
        && createSuccess !== null
        && createSetupInput !== null;

    var labelCreated = String($root.attr('data-label-created') || '');
    var labelCreatedTitle = String($root.attr('data-label-created-title') || '');
    var labelSetupTitle = String($root.attr('data-label-setup-title') || '');
    var labelSetupIssued = String($root.attr('data-label-setup-issued') || '');
    var labelLinkWarning = String($root.attr('data-label-link-warning') || '');
    var labelExpires = String($root.attr('data-label-expires') || '');
    var labelCopied = String($root.attr('data-label-copied') || '');
    var labelCopyFailed = String($root.attr('data-label-copy-failed') || '');
    var labelRecovered = String($root.attr('data-label-recovered') || '');
    var labelExistingTitle = String($root.attr('data-label-existing-title') || '');
    var labelExistingHidden = String($root.attr('data-label-existing-hidden') || '');
    var labelHiddenFilter = String($root.attr('data-label-hidden-filter') || '');
    var confirmSetup = String($root.attr('data-confirm-setup') || '');

    var detailBase = String($root.attr('data-detail-base') || '').replace(/\/$/, '');
    var detailEnabled = detailBase !== '' && $detail.length > 0 && detailTemplate !== null;
    var listPath = window.location.pathname;
    var originalTitle = document.title;
    var langLinks = Array.prototype.slice.call(document.querySelectorAll('.lang-option'));
    var langHrefs = langLinks.map(function (link) {
        return link.getAttribute('href') || '';
    });

    var currentXhr = null;
    var requestSeq = 0;
    var searchTimer = null;
    var lastAttempt = null;
    var mode = 'list';
    var detailId = 0;
    var lastDetailId = 0;
    var detailXhr = null;
    var detailSeq = 0;
    var listScroll = 0;
    var listHref = window.location.pathname + window.location.search + window.location.hash;
    var lastFocus = null;
    var state = {
        q: '',
        role: '',
        status: '',
        page: 1
    };
    var currentUser = null;
    var writeBusy = false;
    var controlsLocked = false;
    var activeButton = null;
    var activeButtonLabel = '';

    function str(value) {
        return value === null || value === undefined ? '' : String(value);
    }

    function csrfToken() {
        return csrfInput ? str(csrfInput.value) : '';
    }

    function cleanName(value) {
        return str(value).replace(/\s+/g, ' ').trim();
    }

    function trimValue(value) {
        return str(value).trim();
    }

    function setCreateFeedback(message, tone) {
        if (!createFeedback) {
            return;
        }

        createFeedback.classList.remove('ok', 'error', 'warn', 'info');
        createFeedback.textContent = str(message);
        createFeedback.hidden = str(message) === '';

        if (str(message) !== '' && tone) {
            createFeedback.classList.add(tone);
        }
    }

    function clearCreateErrors() {
        if (!createForm) {
            return;
        }

        createForm.querySelectorAll('[data-create-error]').forEach(function (node) {
            node.textContent = '';
            node.hidden = true;
        });

        createForm.querySelectorAll('[aria-invalid="true"]').forEach(function (node) {
            node.removeAttribute('aria-invalid');
        });
    }

    function showCreateErrors(fields) {
        if (!createForm || !fields || typeof fields !== 'object') {
            return;
        }

        Object.keys(fields).forEach(function (name) {
            var message = str(fields[name]);

            if (message === '') {
                return;
            }

            var error = createForm.querySelector('[data-create-error="' + name + '"]');
            if (error) {
                error.textContent = message;
                error.hidden = false;
            }

            var input = createForm.querySelector('[data-create-field="' + name + '"]');
            if (input) {
                input.setAttribute('aria-invalid', 'true');
            }
        });
    }

    function setCreateBusy(busy) {
        createBusy = busy;

        if (!createForm) {
            return;
        }

        createForm.querySelectorAll('button, input').forEach(function (node) {
            node.disabled = busy;
        });

        if (createSubmit) {
            createSubmit.textContent = busy ? labelSaving : createSubmitLabel;
        }
    }

    function resetCreateDialog() {
        if (!createForm || !createSuccess) {
            return;
        }

        createForm.reset();
        createForm.hidden = false;
        createSuccess.hidden = true;
        createdId = 0;

        clearCreateErrors();
        setCreateFeedback('', '');

        if (createSetupInput) {
            createSetupInput.value = '';
        }
        if (createSetupExpiry) {
            createSetupExpiry.textContent = '';
        }
        if (createCopyStatus) {
            createCopyStatus.textContent = '';
            createCopyStatus.hidden = true;
        }
        if (createActionStatus) {
            createActionStatus.textContent = '';
            createActionStatus.classList.remove('error');
            createActionStatus.hidden = true;
        }
        if (createSetupBox) {
            createSetupBox.hidden = false;
        }
        if (createCopyButton) {
            createCopyButton.disabled = false;
        }
        if (createSetupAgain) {
            createSetupAgain.hidden = true;
        }
        if (createFilterNote) {
            createFilterNote.textContent = '';
            createFilterNote.hidden = true;
        }
        if (createDialog) {
            createDialog.setAttribute('aria-labelledby', 'admin-user-create-title');
        }
    }

    function openCreateDialog(origin) {
        if (!createEnabled) {
            return;
        }

        lastCreateFocus = origin || null;
        resetCreateDialog();

        if (typeof createDialog.showModal === 'function') {
            if (!createDialog.open) {
                createDialog.showModal();
            }
        } else {
            createDialog.setAttribute('open', '');
        }

        var first = createForm.querySelector('[data-create-field="first_name"]');
        if (first && first.focus) {
            first.focus();
        }
    }

    function closeCreateDialog() {
        if (!createEnabled) {
            return;
        }

        if (createSetupInput) {
            createSetupInput.value = '';
        }

        if (typeof createDialog.close === 'function' && createDialog.open) {
            createDialog.close();
        } else {
            createDialog.removeAttribute('open');
        }
    }

    function userMatchesFilters(user, query) {
        var email = str(user.email).toLowerCase();
        var name = str(user.name).toLowerCase();
        var term = str(query.q).toLowerCase();
        var status = str((user.status || {}).value);

        if (term !== '' && name.indexOf(term) === -1 && email.indexOf(term) === -1) {
            return false;
        }
        if (query.role !== '' && str(user.role_name) !== query.role) {
            return false;
        }
        if (query.status !== '' && status !== query.status) {
            return false;
        }

        return true;
    }

    function showCreateResult(id, setup, title, message, note, allowSetupAgain) {
        if (!createSuccess || !createForm) {
            return;
        }

        var link = setup && setup.link ? str(setup.link) : '';

        createdId = positiveInt(id, 0);

        if (createSuccessTitle) {
            createSuccessTitle.textContent = str(title);
        }
        if (createMessage) {
            createMessage.textContent = str(message);
        }

        createForm.hidden = true;
        createSuccess.hidden = false;

        applySetupLinkState({
            input: createSetupInput,
            box: createSetupBox,
            expiry: createSetupExpiry,
            copy: createCopyButton
        }, link, link !== '' && labelExpires !== ''
            ? labelExpires.replace(':time', str(setup.expires_at))
            : '');
        if (createCopyStatus) {
            createCopyStatus.textContent = '';
            createCopyStatus.hidden = true;
        }
        if (createActionStatus) {
            createActionStatus.textContent = '';
            createActionStatus.classList.remove('error');
            createActionStatus.hidden = true;
        }
        if (createSetupAgain) {
            createSetupAgain.hidden = allowSetupAgain !== true;
        }
        if (createFilterNote) {
            createFilterNote.textContent = str(note);
            createFilterNote.hidden = str(note) === '';
        }

        if (createDialog) {
            createDialog.setAttribute('aria-labelledby', 'admin-user-create-success-title');
        }

        if (!createDialog.open && typeof createDialog.showModal === 'function') {
            createDialog.showModal();
        }

        if (link !== '' && createSetupInput && createSetupInput.focus) {
            createSetupInput.focus();
        } else if (createSetupAgain && !createSetupAgain.hidden && createSetupAgain.focus) {
            createSetupAgain.focus();
        }
    }

    /**
     * The issue/reissue outcome is unknown: never present the previous link as
     * usable and offer a deliberate manual reissue instead.
     */
    function showSetupUncertain() {
        showCreateResult(
            createdId,
            null,
            labelSetupTitle !== '' ? labelSetupTitle : labelUncertain,
            labelSetupUncertain !== '' ? labelSetupUncertain : labelUncertain,
            '',
            true
        );
    }

    function findCreatedUser(email, done, fail) {
        $.ajax({
            url: endpoint,
            method: 'GET',
            dataType: 'json',
            cache: false,
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json'
            },
            data: {
                q: email,
                role: '',
                status: '',
                page: 1
            }
        }).done(function (payload) {
            var items = payload && payload.ok === true && payload.data
                && Array.isArray(payload.data.items)
                ? payload.data.items
                : null;

            if (!items) {
                done(null);

                return;
            }

            var wanted = str(email).toLowerCase();
            var match = null;

            items.forEach(function (item) {
                if (match === null && str(item.email).toLowerCase() === wanted) {
                    match = item;
                }
            });

            done(match);
        }).fail(function (xhr, textStatus) {
            if (textStatus !== 'abort') {
                fail(xhr || {});
            }
        });
    }

    function recoverUncertainCreate(email) {
        setCreateFeedback(labelVerifying, 'info');

        findCreatedUser(email, function (match) {
            setCreateBusy(false);

            if (!match) {
                setCreateFeedback(labelUncertain, 'warn');

                return;
            }

            var query = queryFromForm(1);
            var hidden = !userMatchesFilters({
                name: match.name,
                email: match.email,
                role_name: 'student',
                status: { value: 'active' }
            }, query);
            var copy = recoveryCopy({
                existingTitle: labelExistingTitle,
                recovered: labelRecovered,
                uncertain: labelUncertain,
                hidden: hidden,
                hiddenNote: labelExistingHidden
            });

            showCreateResult(
                positiveInt(match.id, 0),
                null,
                copy.title,
                copy.message,
                copy.note,
                true
            );

            if (mode === 'list') {
                load(query, false);
            }
        }, function (xhr) {
            setCreateBusy(false);

            if (xhr && xhr.status === 401) {
                redirectToLogin();

                return;
            }

            setCreateFeedback(labelUncertain, 'warn');
        });
    }

    function showCopyStatus(message) {
        if (!createCopyStatus) {
            return;
        }

        createCopyStatus.textContent = str(message);
        createCopyStatus.hidden = str(message) === '';
    }

    /**
     * A setup link is single-use and a reissue invalidates the previous one.
     * Once the outcome of an issue/reissue is uncertain the link on screen can
     * no longer be trusted, so it is removed and copying stays disabled until
     * a successful response delivers a new link.
     */
    function clearSetupLinkDisplay(message) {
        applySetupLinkState({
            input: createSetupInput,
            box: createSetupBox,
            expiry: createSetupExpiry,
            copy: createCopyButton
        }, '', '');

        showCopyStatus(message);
    }

    /**
     * Action feedback for the create/reissue panel. It lives outside the
     * setup-link box, so a failure stays visible when no link is displayed.
     */
    function showCreateActionStatus(message) {
        applyActionStatus(createActionStatus, message);
    }

    function copySetupLink() {
        var value = createSetupInput ? str(createSetupInput.value) : '';

        if (value === '') {
            return;
        }

        function finish(ok) {
            showCopyStatus(ok
                ? (labelCopied !== '' ? labelCopied : 'Copied')
                : (labelCopyFailed !== '' ? labelCopyFailed : 'Copy failed'));
        }

        function selectAndCopy() {
            try {
                createSetupInput.focus();
                createSetupInput.select();

                var ok = typeof document.execCommand === 'function'
                    && document.execCommand('copy');

                finish(ok === true);
            } catch (exception) {
                finish(false);
            }
        }

        if (navigator.clipboard
            && typeof navigator.clipboard.writeText === 'function'
            && window.isSecureContext !== false) {
            navigator.clipboard.writeText(value).then(function () {
                finish(true);
            }, function () {
                selectAndCopy();
            });

            return;
        }

        selectAndCopy();
    }


    function bodyRoot() {
        return $detailBody.length ? $detailBody[0] : null;
    }

    function clearElementErrors(scope) {
        if (!scope) {
            return;
        }

        scope.querySelectorAll('[data-error-for]').forEach(function (node) {
            node.textContent = '';
            node.hidden = true;
        });

        scope.querySelectorAll('[aria-invalid="true"]').forEach(function (node) {
            node.removeAttribute('aria-invalid');
        });
    }

    function showElementErrors(scope, fields) {
        if (!scope || !fields || typeof fields !== 'object') {
            return;
        }

        Object.keys(fields).forEach(function (name) {
            var message = str(fields[name]);

            if (message === '') {
                return;
            }

            var error = scope.querySelector('[data-error-for="' + name + '"]');
            if (error) {
                error.textContent = message;
                error.hidden = false;
            }

            var input = scope.querySelector('[data-profile-field="' + name + '"]');
            if (!input && name === 'role') {
                input = scope.querySelector('[data-role-select]');
            }
            if (input) {
                input.setAttribute('aria-invalid', 'true');
            }
        });
    }

    function setSectionFeedback(scope, name, message, tone) {
        if (!scope) {
            return;
        }

        var feedback = scope.querySelector('[data-feedback="' + name + '"]');

        if (!feedback) {
            return;
        }

        feedback.classList.remove('ok', 'error', 'warn', 'info');
        feedback.textContent = str(message);
        feedback.hidden = str(message) === '';

        if (str(message) !== '' && tone) {
            feedback.classList.add(tone);
        }
    }

    function setDetailFeedback(message, tone) {
        $detailFeedback.removeClass('ok error warn info');
        $detailFeedback.text(str(message)).prop('hidden', str(message) === '');

        if (str(message) !== '' && tone) {
            $detailFeedback.addClass(tone);
        }
    }

    function applyBusyState() {
        var body = bodyRoot();

        if (!body) {
            return;
        }

        body.setAttribute('aria-busy', writeBusy ? 'true' : 'false');

        body.querySelectorAll('button, select, input, textarea').forEach(function (node) {
            node.disabled = writeBusy || controlsLocked;
        });
    }

    function beginBusy(button) {
        writeBusy = true;
        activeButton = button || null;
        activeButtonLabel = activeButton ? activeButton.textContent : '';

        if (activeButton && labelSaving !== '') {
            activeButton.textContent = labelSaving;
        }

        applyBusyState();
    }

    function endBusy() {
        writeBusy = false;
        applyBusyState();

        if (activeButton && activeButton.isConnected) {
            activeButton.textContent = activeButtonLabel;
        }

        activeButton = null;
        activeButtonLabel = '';
    }

    function showApiError(message, tone) {
        setDetailFeedback(message !== '' ? message : labelDetailError, tone || 'error');
    }

    function payloadMessage(payload) {
        return payload && payload.error && typeof payload.error.message === 'string'
            ? payload.error.message
            : '';
    }

    function positiveInt(value, fallback) {
        var parsed = parseInt(value, 10);

        return isFinite(parsed) && parsed > 0 ? parsed : fallback;
    }

    function normalizeQuery(query) {
        query = query || {};

        return {
            q: str(query.q),
            role: str(query.role),
            status: str(query.status),
            page: positiveInt(query.page, 1)
        };
    }

    function queryFromForm(page) {
        return normalizeQuery({
            q: $.trim(str($q.val())),
            role: str($role.val()),
            status: str($status.val()),
            page: page
        });
    }

    function queryFromUrl() {
        var params = new URLSearchParams(window.location.search);

        return normalizeQuery({
            q: params.get('q') || '',
            role: params.get('role') || '',
            status: params.get('status') || '',
            page: params.get('page') || '1'
        });
    }

    function sameQuery(left, right) {
        return left.q === right.q
            && left.role === right.role
            && left.status === right.status
            && left.page === right.page;
    }

    function detailUrl(id) {
        return detailBase + '/' + id;
    }

    function detailIdFromPath(path) {
        if (!detailEnabled) {
            return 0;
        }

        var prefix = listPath.replace(/\/$/, '') + '/';

        if (path.indexOf(prefix) !== 0) {
            return 0;
        }

        var match = /^([1-9][0-9]{0,9})$/.exec(path.slice(prefix.length));

        if (!match) {
            return 0;
        }

        var id = parseInt(match[1], 10);

        return isFinite(id) && id > 0 ? id : 0;
    }

    function syncLangLinks(id) {
        langLinks.forEach(function (link, index) {
            var original = langHrefs[index];

            if (original === '') {
                return;
            }

            if (!id) {
                link.setAttribute('href', original);

                return;
            }

            try {
                var url = new URL(original, window.location.href);
                url.pathname = url.pathname.replace(/\/admin\/users\/?$/, '/admin/users/' + id);
                link.setAttribute('href', url.pathname + url.search + url.hash);
            } catch (exception) {
                // Keep the original link when it cannot be parsed.
            }
        });
    }

    function setDetailHeaderField(name, value) {
        if (!$detail.length) {
            return;
        }

        var field = $detail[0].querySelector('[data-detail-field="' + name + '"]');

        if (field) {
            field.textContent = str(value);
        }
    }

    function isEmptyDetailValue(value) {
        if (value === null || value === undefined) {
            return true;
        }

        return typeof value === 'string' && value.trim() === '';
    }

    function setOptionalField(scope, name, value) {
        var field = scope.querySelector('[data-field="' + name + '"]');

        if (!field) {
            return;
        }

        if (isEmptyDetailValue(value)) {
            field.textContent = labelNotProvided;
            field.classList.add('admin-detail-empty');

            return;
        }

        // Keep the original value: "0" and similar strings are real values.
        field.textContent = str(value);
        field.classList.remove('admin-detail-empty');
    }

    function setProfileFormValues(scope, user) {
        var form = scope.querySelector('[data-form="profile"]');

        if (!form) {
            return;
        }

        ['first_name', 'last_name', 'phone', 'bio'].forEach(function (name) {
            var input = form.querySelector('[data-profile-field="' + name + '"]');

            if (input) {
                input.value = str(user[name]);
            }
        });
    }

    function setupDetailActions(user) {
        var body = bodyRoot();

        if (!body) {
            return;
        }

        var profileCard = body.querySelector('[data-detail-card="profile"]');
        if (profileCard) {
            var edit = profileCard.querySelector('[data-action="edit-profile"]');
            var view = profileCard.querySelector('[data-view="profile"]');
            var form = profileCard.querySelector('[data-form="profile"]');

            if (edit) {
                edit.hidden = user.manageable !== true;
            }
            if (view) {
                view.hidden = false;
            }
            if (form) {
                form.hidden = true;
                clearElementErrors(form);
                setSectionFeedback(profileCard, 'profile', '', '');
            }

            setProfileFormValues(profileCard, user);
        }

        var accountCard = body.querySelector('[data-detail-card="account"]');
        if (accountCard) {
            var actions = accountCard.querySelector('[data-role="account-actions"]');
            var readonly = accountCard.querySelector('[data-role="readonly-note"]');
            var roleSelect = accountCard.querySelector('[data-role-select]');
            var suspend = accountCard.querySelector('[data-action="suspend"]');
            var activate = accountCard.querySelector('[data-action="activate"]');
            var issueSetup = accountCard.querySelector('[data-action="issue-setup-link"]');
            var statusValue = str((user.status || {}).value);

            if (actions) {
                actions.hidden = user.manageable !== true;
            }
            if (readonly) {
                readonly.hidden = user.manageable === true;
            }
            if (roleSelect) {
                roleSelect.value = str(user.role_name);
                roleSelect.removeAttribute('aria-invalid');
            }
            if (suspend) {
                suspend.hidden = statusValue === 'suspended';
            }
            if (activate) {
                activate.hidden = statusValue !== 'suspended';
            }
            if (issueSetup) {
                issueSetup.hidden = !(user.manageable === true
                    && str(user.role_name) === 'student'
                    && statusValue === 'active');
            }

            clearElementErrors(accountCard.querySelector('[data-role="account-actions"]'));
            setSectionFeedback(accountCard, 'account', '', '');
        }
    }

    function renderDetail(user) {
        currentUser = user;
        controlsLocked = false;
        setDetailFeedback('', '');
        applyBusyState();

        var fragment = document.importNode(detailTemplate.content, true);
        var email = fragment.querySelector('[data-field="email"]');

        if (email) {
            email.textContent = str(user.email);

            if (user.email) {
                email.setAttribute('href', 'mailto:' + str(user.email));
            }
        }

        setOptionalField(fragment, 'phone', user.phone);
        setOptionalField(fragment, 'bio', user.bio);
        setField(fragment, 'role', user.role);
        setField(fragment, 'status', (user.status || {}).label);
        setField(fragment, 'joined', user.joined);
        setField(fragment, 'last_login', user.last_login);

        $detailBody.empty();
        $detailBody[0].appendChild(fragment);

        setupDetailActions(user);
        applyBusyState();

        setDetailHeaderField('initial', user.initial);
        setDetailHeaderField('name', user.name);
        setDetailHeaderField('role', user.role);

        var badge = $detail[0].querySelector('[data-detail-field="status"]');
        if (badge) {
            var status = user.status || {};
            badge.textContent = str(status.label);
            badge.className = 'badge-nv' + (status.tone ? ' ' + str(status.tone) : '');
        }

        document.title = str(user.title) || originalTitle;
        syncLangLinks(positiveInt(user.id, 0));
    }

    function clearDetailFields() {
        if (!$detail.length) {
            return;
        }

        $detailBody.empty();

        ['initial', 'name', 'role', 'status'].forEach(function (name) {
            var field = $detail[0].querySelector('[data-detail-field="' + name + '"]');

            if (!field) {
                return;
            }

            field.textContent = '';

            if (name === 'status') {
                field.className = 'badge-nv';
            }
        });
    }

    function showDetailError(xhr) {
        var message = labelDetailError;
        var retry = true;
        var status = xhr && xhr.status ? xhr.status : 0;
        var payload = xhr ? xhr.responseJSON : null;
        var apiMessage = payload && payload.error && typeof payload.error.message === 'string'
            ? payload.error.message
            : '';

        if (status === 404) {
            message = labelNotFound;
            retry = false;
        } else if (status === 401 || status === 403) {
            message = apiMessage || labelDetailError;
            retry = false;
        } else if (apiMessage !== '') {
            message = apiMessage;
        }

        $detailErrorMessage.text(message);
        $detailRetry.prop('hidden', !retry);
        $detailLoading.prop('hidden', true);
        $detailContent.prop('hidden', true);
        $detailError.prop('hidden', false);
        $detail.attr('aria-busy', 'false');

        if (status === 404 && labelNotFoundTitle !== '') {
            document.title = labelNotFoundTitle;
        } else if (labelDetailErrorTitle !== '') {
            document.title = labelDetailErrorTitle;
        }

        if ($detailError[0] && $detailError[0].focus) {
            $detailError[0].focus();
        }
    }

    function openDetail(id, origin) {
        if (!detailEnabled || id <= 0) {
            return;
        }

        // Any pending search or list request belongs to the list view. Cancel
        // both so they cannot re-render it or rewrite the URL after the detail
        // layer has taken over.
        clearTimeout(searchTimer);

        if (currentXhr) {
            requestSeq++;
            currentXhr.abort();
            currentXhr = null;
        }

        if (mode !== 'detail') {
            listScroll = window.scrollY || window.pageYOffset || 0;
            lastFocus = origin || document.activeElement;

            if (detailIdFromPath(window.location.pathname) === 0) {
                listHref = window.location.pathname + window.location.search + window.location.hash;
            }
        }

        mode = 'detail';
        detailId = id;
        lastDetailId = id;
        controlsLocked = false;
        currentUser = null;
        setDetailFeedback('', '');

        syncLangLinks(id);

        $list.prop('hidden', true);
        $detail.prop('hidden', false);
        $detailContent.prop('hidden', true);
        $detailError.prop('hidden', true);
        $detailLoading.prop('hidden', false);
        $detail.attr('aria-busy', 'true');
        window.scrollTo(0, 0);

        if ($detailLoading[0] && $detailLoading[0].focus) {
            $detailLoading[0].focus();
        }

        var seq = ++detailSeq;

        if (detailXhr) {
            detailXhr.abort();
        }

        var xhr = $.ajax({
            url: detailUrl(id) + '/data',
            method: 'GET',
            dataType: 'json',
            cache: false,
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json'
            }
        });

        detailXhr = xhr;

        xhr.done(function (payload) {
            if (seq !== detailSeq) {
                return;
            }

            detailXhr = null;

            if (!payload || payload.ok !== true || !payload.data || !payload.data.user) {
                showDetailError({ status: 0, responseJSON: payload });

                return;
            }

            renderDetail(payload.data.user);

            $detailLoading.prop('hidden', true);
            $detailError.prop('hidden', true);
            $detailContent.prop('hidden', false);
            $detail.attr('aria-busy', 'false');

            var heading = document.getElementById('admin-user-detail-title');
            if (heading && heading.focus) {
                heading.focus();
            }
        });

        xhr.fail(function (xhrObject, textStatus) {
            if (seq !== detailSeq || textStatus === 'abort') {
                return;
            }

            detailXhr = null;
            showDetailError(xhrObject || {});
        });
    }

    function closeDetail(options) {
        options = options || {};

        detailSeq++;

        if (detailXhr) {
            detailXhr.abort();
            detailXhr = null;
        }

        mode = 'list';
        detailId = 0;
        currentUser = null;
        controlsLocked = false;
        setDetailFeedback('', '');

        $detail.prop('hidden', true);
        $list.prop('hidden', false);
        $detail.attr('aria-busy', 'false');
        $detailLoading.prop('hidden', true);
        $detailError.prop('hidden', true);
        $detailContent.prop('hidden', true);
        $detailErrorMessage.text('');
        $detailRetry.prop('hidden', false);
        clearDetailFields();

        // Opening the layer aborts any in-flight list request, and that abort
        // returns before touching the list indicators. If no newer list
        // request owns the loading state, clear it so the restored list is
        // neither busy nor stuck on the spinner.
        if (!currentXhr) {
            setLoading(false);
        }

        document.title = originalTitle;
        syncLangLinks(0);

        if (options.restoreScroll) {
            window.scrollTo(0, listScroll);
        }

        listScroll = 0;

        if (options.focus) {
            var focusTarget = lastFocus;

            if ((!focusTarget || !document.contains(focusTarget)) && lastDetailId > 0 && $rows.length) {
                focusTarget = $rows[0].querySelector(
                    'a[data-detail-link][href$="/' + lastDetailId + '"]'
                );
            }

            if (focusTarget && focusTarget.focus) {
                focusTarget.focus();
            }
        }

        lastFocus = null;
    }

    function applyQuery(query) {
        $q.val(query.q);
        $role.val(query.role);
        $status.val(query.status);
    }

    function urlFor(query) {
        var url = new URL(window.location.href);

        function set(key, value) {
            if (value === '') {
                url.searchParams.delete(key);
            } else {
                url.searchParams.set(key, value);
            }
        }

        set('q', query.q);
        set('role', query.role);
        set('status', query.status);

        if (query.page > 1) {
            url.searchParams.set('page', String(query.page));
        } else {
            url.searchParams.delete('page');
        }

        return url.pathname + url.search + url.hash;
    }

    function syncUrl(query, push) {
        if (!window.history || !history.pushState) {
            return;
        }

        var url = urlFor(query);
        var data = { nvAdminUsers: true, view: 'list' };

        if (push) {
            history.pushState(data, '', url);
        } else {
            history.replaceState(data, '', url);
        }
    }

    function setLoading(loading) {
        $loading.prop('hidden', !loading);
        $results.attr('aria-busy', loading ? 'true' : 'false');
    }

    function hasRows() {
        return $rows.children().length > 0;
    }

    function showError(message) {
        $errorMessage.text(message);
        $error.prop('hidden', false);

        if (!hasRows()) {
            $empty.prop('hidden', true);
        }
    }

    function hideError() {
        $error.prop('hidden', true);
        $errorMessage.text('');
    }

    function setField(scope, name, value) {
        var field = scope.querySelector('[data-field="' + name + '"]');

        if (field) {
            field.textContent = str(value);
        }
    }

    function renderRows(items) {
        var fragment = document.createDocumentFragment();

        items.forEach(function (item) {
            var row = document.importNode(template.content, true);

            setField(row, 'initial', item.initial);
            setField(row, 'name', item.name);
            setField(row, 'email', item.email);
            setField(row, 'role', item.role);
            setField(row, 'last_login', item.last_login);
            setField(row, 'joined', item.joined);

            var detailLink = row.querySelector('a[data-detail-link]');
            if (detailLink) {
                var detailKey = positiveInt(item.id, 0);
                detailLink.setAttribute('href', detailEnabled && detailKey > 0 ? detailUrl(detailKey) : '#');
            }

            var badge = row.querySelector('[data-field="status"]');
            if (badge) {
                var status = item.status || {};
                badge.textContent = str(status.label);
                badge.className = 'badge-nv' + (status.tone ? ' ' + str(status.tone) : '');
            }

            fragment.appendChild(row);
        });

        $rows.empty();
        $rows[0].appendChild(fragment);
    }

    function rowForId(id) {
        var found = null;

        $rows.children('tr').each(function () {
            var link = this.querySelector('a[data-detail-link]');

            if (!link || !link.href) {
                return;
            }

            try {
                if (detailIdFromPath(new URL(link.href, window.location.href).pathname) === id) {
                    found = this;
                }
            } catch (exception) {
                // Ignore malformed links.
            }
        });

        return found;
    }

    function updateRow(user) {
        var id = positiveInt(user.id, 0);
        var row = id > 0 ? rowForId(id) : null;

        if (!row) {
            return;
        }

        setField(row, 'initial', user.initial);
        setField(row, 'name', user.name);
        setField(row, 'email', user.email);
        setField(row, 'role', user.role);

        var badge = row.querySelector('[data-field="status"]');
        if (badge) {
            var status = user.status || {};
            badge.textContent = str(status.label);
            badge.className = 'badge-nv' + (status.tone ? ' ' + str(status.tone) : '');
        }
    }

    function applyUpdatedUser(targetId, user, message, changed) {
        updateRow(user);

        if (mode === 'detail' && detailId === targetId) {
            renderDetail(user);
            setDetailFeedback(
                message !== '' ? message : (changed ? '' : labelNoChange),
                changed ? 'ok' : 'info'
            );
        }
    }

    function redirectToLogin() {
        endBusy();

        if (loginUrl !== '') {
            window.location.assign(loginUrl);

            return;
        }

        showApiError(labelDetailError, 'error');
    }

    function requestDetail(targetId) {
        return $.ajax({
            url: detailUrl(targetId) + '/data',
            method: 'GET',
            dataType: 'json',
            cache: false,
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json'
            }
        });
    }

    /* NV_UNCERTAIN_CORE_START */
    /**
     * Transport-level outcomes that can never prove the write failed: the
     * server may have committed before the response was lost or replaced by a
     * gateway error. Business errors (401/403/404/409/419/422) never match.
     */
    var UNCERTAIN_HTTP = [0, 408, 500, 502, 503, 504];

    function isUncertainHttp(status) {
        var code = typeof status === 'number' ? status : parseInt(status, 10);

        if (!isFinite(code)) {
            return true;
        }

        return UNCERTAIN_HTTP.indexOf(code) !== -1;
    }

    /**
     * Decide what a successful reconciliation read proves. A failed GET never
     * reaches this function; it can only ever produce "unclear".
     */
    function reconcileOutcome(user, verify) {
        if (!user || typeof verify !== 'function') {
            return 'unclear';
        }

        return verify(user) === true ? 'applied' : 'not_applied';
    }

    function coreStr(value) {
        return value === null || value === undefined ? '' : String(value);
    }

    /**
     * Copy for the case where an uncertain create is explained by an account
     * that already exists. The account's existence does not prove that this
     * request created it, so the "created" title is never used here.
     */
    function recoveryCopy(labels) {
        var source = labels || {};
        var title = coreStr(source.existingTitle) !== ''
            ? coreStr(source.existingTitle)
            : coreStr(source.recovered);
        var message = coreStr(source.recovered) !== ''
            ? coreStr(source.recovered)
            : coreStr(source.uncertain);

        return {
            title: title !== '' ? title : coreStr(source.uncertain),
            message: message,
            note: source.hidden === true ? coreStr(source.hiddenNote) : ''
        };
    }

    /**
     * Single place that renders the setup-link surfaces. An empty link always
     * means: no value, no box, no expiry and a disabled copy button.
     */
    function applySetupLinkState(elements, link, expiry) {
        var els = elements || {};
        var value = coreStr(link);

        if (els.input) {
            els.input.value = value;
        }
        if (els.box) {
            els.box.hidden = value === '';
        }
        if (els.expiry) {
            els.expiry.textContent = value !== '' ? coreStr(expiry) : '';
        }
        if (els.copy) {
            els.copy.disabled = value === '';
        }

        return value !== '';
    }

    /**
     * Action feedback for the create/reissue panel. It lives outside the
     * setup-link box, so a failure stays visible when no link is displayed.
     */
    function applyActionStatus(element, message) {
        if (!element) {
            return;
        }

        var text = coreStr(message);

        element.textContent = text;
        if (element.classList && typeof element.classList.toggle === 'function') {
            element.classList.toggle('error', text !== '');
        }
        element.hidden = text === '';
    }
    /* NV_UNCERTAIN_CORE_END */

    /**
     * Never assume a uncertain response means the write failed. Re-read the
     * committed row and only report success when the requested state is
     * actually present; report "not applied" only when the read succeeded and
     * the requested state is absent.
     */
    function reconcileAfterUncertain(targetId, verify, successMessage) {
        setDetailFeedback(labelVerifying, 'info');

        requestDetail(targetId)
            .done(function (payload) {
                var user = payload && payload.ok === true && payload.data
                    ? payload.data.user
                    : null;

                if (!user) {
                    showApiError(labelUncertain, 'warn');

                    return;
                }

                updateRow(user);

                if (mode !== 'detail' || detailId !== targetId) {
                    return;
                }

                renderDetail(user);

                if (reconcileOutcome(user, verify) === 'applied') {
                    setDetailFeedback(
                        successMessage !== '' ? successMessage : labelNoChange,
                        'ok'
                    );
                } else {
                    setDetailFeedback(
                        labelNotApplied !== '' ? labelNotApplied : labelUncertain,
                        'warn'
                    );
                }
            })
            .fail(function (xhr, textStatus) {
                if (textStatus === 'abort') {
                    return;
                }

                if (xhr && xhr.status === 401) {
                    redirectToLogin();

                    return;
                }

                // A failed verification read proves nothing about the write.
                showApiError(labelUncertain, 'warn');
            })
            .always(function () {
                endBusy();
            });
    }

    function handleWriteFailure(xhr, scope, section) {
        var http = xhr && xhr.status ? xhr.status : 0;
        var message = payloadMessage(xhr ? xhr.responseJSON : null);

        if (http === 401) {
            redirectToLogin();

            return;
        }

        if (http === 422) {
            var fields = xhr.responseJSON
                && xhr.responseJSON.error
                && xhr.responseJSON.error.fields
                ? xhr.responseJSON.error.fields
                : {};

            clearElementErrors(scope);
            showElementErrors(scope, fields);
            setSectionFeedback(scope, section, message !== '' ? message : labelError, 'error');
            endBusy();

            return;
        }

        if (http === 404) {
            controlsLocked = true;
            showApiError(message !== '' ? message : labelNotFound, 'error');
            endBusy();

            return;
        }

        if (http === 419) {
            controlsLocked = true;
            showApiError(message !== '' ? message : labelError, 'warn');
            endBusy();

            return;
        }

        showApiError(message !== '' ? message : labelError, 'error');
        endBusy();
    }

    function sendWrite(options) {
        var token = csrfToken();
        var data = options.data || {};
        data._token = token;

        beginBusy(options.button);

        $.ajax({
            url: detailUrl(options.targetId) + options.suffix,
            method: 'POST',
            dataType: 'json',
            cache: false,
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json',
                'X-CSRF-Token': token
            },
            data: data
        }).done(function (payload) {
            if (!payload || payload.ok !== true || !payload.data || !payload.data.user) {
                reconcileAfterUncertain(options.targetId, options.verify, options.message);

                return;
            }

            applyUpdatedUser(
                options.targetId,
                payload.data.user,
                str(payload.message),
                payload.data.changed === true
            );
            endBusy();
        }).fail(function (xhr, textStatus) {
            if (textStatus === 'abort') {
                return;
            }

            var http = xhr && xhr.status ? xhr.status : 0;

            if (http === 401) {
                redirectToLogin();

                return;
            }

            if (isUncertainHttp(http)) {
                reconcileAfterUncertain(options.targetId, options.verify, options.message);

                return;
            }

            handleWriteFailure(xhr, options.scope, options.section);
        });
    }

    function pageElement(label, query, className) {
        var element;

        if (query === null) {
            element = document.createElement('span');
            element.className = className + ' is-disabled';
            element.setAttribute('aria-disabled', 'true');
        } else {
            element = document.createElement('a');
            element.className = className;
            element.href = urlFor(query);
        }

        element.textContent = label;

        return element;
    }

    function pageNumber(page, query, current) {
        var element;

        if (current) {
            element = document.createElement('span');
            element.className = 'admin-page-num is-current';
            element.setAttribute('aria-current', 'page');
        } else {
            element = document.createElement('a');
            element.className = 'admin-page-num';
            element.href = urlFor(normalizeQuery({
                q: query.q,
                role: query.role,
                status: query.status,
                page: page
            }));
        }

        element.textContent = String(page);

        if (labelPage !== '') {
            element.setAttribute('aria-label', labelPage.replace(':page', String(page)));
        }

        return element;
    }

    function gapElement() {
        var gap = document.createElement('span');
        gap.className = 'admin-page-gap';
        gap.setAttribute('aria-hidden', 'true');
        gap.textContent = '\u2026';

        return gap;
    }

    function renderPagination(pagination, query) {
        var page = positiveInt(pagination.page, 1);
        var pages = positiveInt(pagination.pages, 0);

        $pagination.empty();

        if (pages <= 1) {
            $pagination.prop('hidden', true);

            return;
        }

        $pagination.prop('hidden', false);
        $pagination.append(pageElement(
            labelPrev,
            page > 1 ? normalizeQuery({ q: query.q, role: query.role, status: query.status, page: page - 1 }) : null,
            'admin-page-btn'
        ));

        var start = Math.max(1, page - 2);
        var end = Math.min(pages, page + 2);

        if (start > 1) {
            $pagination.append(pageNumber(1, query, page === 1));
            if (start > 2) {
                $pagination.append(gapElement());
            }
        }

        for (var p = start; p <= end; p++) {
            $pagination.append(pageNumber(p, query, p === page));
        }

        if (end < pages) {
            if (end < pages - 1) {
                $pagination.append(gapElement());
            }
            $pagination.append(pageNumber(pages, query, page === pages));
        }

        $pagination.append(pageElement(
            labelNext,
            page < pages ? normalizeQuery({ q: query.q, role: query.role, status: query.status, page: page + 1 }) : null,
            'admin-page-btn'
        ));
    }

    function render(data) {
        var items = Array.isArray(data.items) ? data.items : [];
        var pagination = data.pagination || {};
        var query = normalizeQuery(data.query || state);

        renderRows(items);

        $summary.text(str(data.summary));
        $empty.prop('hidden', items.length > 0);
        $tableWrap.prop('hidden', items.length === 0);
        renderPagination(pagination, query);

        state = query;
    }

    function responseMessage(xhr) {
        var payload = xhr.responseJSON;

        if (payload && payload.error && typeof payload.error.message === 'string' && payload.error.message !== '') {
            return payload.error.message;
        }

        return labelError;
    }

    function load(query, push) {
        query = normalizeQuery(query);
        lastAttempt = query;

        var seq = ++requestSeq;

        if (currentXhr) {
            currentXhr.abort();
        }

        hideError();
        setLoading(true);

        var xhr = $.ajax({
            url: endpoint,
            method: 'GET',
            dataType: 'json',
            cache: false,
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json'
            },
            data: {
                q: query.q,
                role: query.role,
                status: query.status,
                page: query.page
            }
        });

        currentXhr = xhr;

        xhr.done(function (payload) {
            if (seq !== requestSeq) {
                return;
            }

            currentXhr = null;

            if (mode === 'detail') {
                return;
            }

            if (!payload || payload.ok !== true || !payload.data) {
                showError(responseMessage({ responseJSON: payload }));
                setLoading(false);

                return;
            }

            render(payload.data);
            syncUrl(state, push === true);
            setLoading(false);
        });

        xhr.fail(function (xhrObject, textStatus) {
            if (seq !== requestSeq || textStatus === 'abort') {
                return;
            }

            currentXhr = null;

            if (mode === 'detail') {
                return;
            }

            showError(responseMessage(xhrObject || {}));
            setLoading(false);
        });
    }

    $rows.on('click', 'a[data-detail-link]', function (event) {
        if (!detailEnabled
            || event.button !== 0
            || event.metaKey
            || event.ctrlKey
            || event.shiftKey
            || event.altKey) {
            return;
        }

        var id = 0;

        try {
            id = detailIdFromPath(new URL(this.href, window.location.href).pathname);
        } catch (exception) {
            id = 0;
        }

        if (id <= 0) {
            return;
        }

        if (writeBusy) {
            event.preventDefault();

            return;
        }

        event.preventDefault();

        if (window.history && history.pushState) {
            history.pushState(
                { nvAdminUsers: true, view: 'detail', id: id },
                '',
                detailUrl(id)
            );
        }

        openDetail(id, this);
    });

    $detailBack.on('click', function (event) {
        if (!detailEnabled
            || event.button !== 0
            || event.metaKey
            || event.ctrlKey
            || event.shiftKey
            || event.altKey) {
            return;
        }

        if (writeBusy) {
            // Leaving now would hide the detail whose write is still pending.
            event.preventDefault();

            return;
        }

        event.preventDefault();

        if (window.history && history.state && history.state.view === 'detail') {
            history.back();

            return;
        }

        closeDetail({ restoreScroll: true, focus: true });

        if (window.history && history.replaceState) {
            history.replaceState(
                { nvAdminUsers: true, view: 'list' },
                '',
                listHref || detailBase
            );
        }
    });

    $detailRetry.on('click', function () {
        if (lastDetailId > 0) {
            openDetail(lastDetailId);
        }
    });

    function detailCard(name) {
        var body = bodyRoot();

        return body ? body.querySelector('[data-detail-card="' + name + '"]') : null;
    }

    $detailBody.on('click', '[data-action="edit-profile"]', function () {
        if (writeBusy || !currentUser) {
            return;
        }

        var card = detailCard('profile');
        if (!card) {
            return;
        }

        var view = card.querySelector('[data-view="profile"]');
        var form = card.querySelector('[data-form="profile"]');

        if (!view || !form) {
            return;
        }

        setProfileFormValues(card, currentUser);
        clearElementErrors(form);
        setSectionFeedback(card, 'profile', '', '');
        view.hidden = true;
        form.hidden = false;
        this.hidden = true;

        var first = form.querySelector('[data-profile-field="first_name"]');
        if (first && first.focus) {
            first.focus();
        }
    });

    $detailBody.on('click', '[data-action="cancel-profile"]', function () {
        if (writeBusy) {
            return;
        }

        var card = detailCard('profile');
        if (!card) {
            return;
        }

        var view = card.querySelector('[data-view="profile"]');
        var form = card.querySelector('[data-form="profile"]');
        var edit = card.querySelector('[data-action="edit-profile"]');

        if (form) {
            clearElementErrors(form);
            form.hidden = true;
        }
        if (view) {
            view.hidden = false;
        }
        if (edit && currentUser) {
            edit.hidden = currentUser.manageable !== true;
            if (edit.focus) {
                edit.focus();
            }
        }

        setSectionFeedback(card, 'profile', '', '');
    });

    $detailBody.on('input', '[data-profile-field]', function () {
        this.removeAttribute('aria-invalid');

        var error = this.parentNode.querySelector('[data-error-for="' + this.getAttribute('data-profile-field') + '"]');
        if (error) {
            error.textContent = '';
            error.hidden = true;
        }
    });

    $detailBody.on('submit', '[data-form="profile"]', function (event) {
        event.preventDefault();

        if (writeBusy || !currentUser) {
            return;
        }

        var form = this;
        var card = detailCard('profile');
        if (!card) {
            return;
        }

        var values = {};
        var fields = ['first_name', 'last_name', 'phone', 'bio'];

        for (var i = 0; i < fields.length; i++) {
            var input = form.querySelector('[data-profile-field="' + fields[i] + '"]');
            values[fields[i]] = input ? input.value : '';
        }

        // The HTTP contract requires all four keys, even when a value is
        // empty. Never send a partial profile payload.
        var data = {
            first_name: values.first_name,
            last_name: values.last_name,
            phone: values.phone,
            bio: values.bio
        };

        var expected = {
            first_name: cleanName(values.first_name),
            last_name: cleanName(values.last_name),
            phone: trimValue(values.phone),
            bio: trimValue(values.bio)
        };

        clearElementErrors(form);
        setSectionFeedback(card, 'profile', '', '');

        sendWrite({
            targetId: currentUser.id,
            suffix: '/profile',
            data: data,
            button: form.querySelector('[data-role="profile-submit"]'),
            scope: card,
            section: 'profile',
            message: labelProfileSaved,
            verify: function (user) {
                return cleanName(user.first_name) === expected.first_name
                    && cleanName(user.last_name) === expected.last_name
                    && trimValue(user.phone) === expected.phone
                    && trimValue(user.bio) === expected.bio;
            }
        });
    });

    $detailBody.on('click', '[data-action="save-role"]', function () {
        if (writeBusy || !currentUser) {
            return;
        }

        var card = detailCard('account');
        if (!card) {
            return;
        }

        var select = card.querySelector('[data-role-select]');
        if (!select) {
            return;
        }

        var role = str(select.value);
        if (role === '') {
            return;
        }

        clearElementErrors(card);
        setSectionFeedback(card, 'account', '', '');

        if (role === str(currentUser.role_name)) {
            setSectionFeedback(card, 'account', labelNoChange, 'info');

            return;
        }

        var option = select.options[select.selectedIndex];
        var roleLabel = option ? str(option.textContent).trim() : role;

        if (confirmRole !== '' && !window.confirm(confirmRole.replace(':role', roleLabel))) {
            return;
        }

        sendWrite({
            targetId: currentUser.id,
            suffix: '/role',
            data: { role: role },
            button: this,
            scope: card,
            section: 'account',
            message: labelRoleUpdated,
            verify: function (user) {
                return str(user.role_name) === role;
            }
        });
    });

    $detailBody.on('change', '[data-role-select]', function () {
        this.removeAttribute('aria-invalid');

        var card = detailCard('account');
        if (card) {
            setSectionFeedback(card, 'account', '', '');
            var error = card.querySelector('[data-error-for="role"]');
            if (error) {
                error.textContent = '';
                error.hidden = true;
            }
        }
    });

    $detailBody.on('click', '[data-action="suspend"]', function () {
        if (writeBusy || !currentUser) {
            return;
        }

        if (confirmSuspend !== '' && !window.confirm(confirmSuspend)) {
            return;
        }

        var card = detailCard('account');
        if (!card) {
            return;
        }

        setSectionFeedback(card, 'account', '', '');

        sendWrite({
            targetId: currentUser.id,
            suffix: '/status',
            data: { status: 'suspended' },
            button: this,
            scope: card,
            section: 'account',
            message: labelSuspended,
            verify: function (user) {
                return str((user.status || {}).value) === 'suspended';
            }
        });
    });

    $detailBody.on('click', '[data-action="activate"]', function () {
        if (writeBusy || !currentUser) {
            return;
        }

        var card = detailCard('account');
        if (!card) {
            return;
        }

        setSectionFeedback(card, 'account', '', '');

        sendWrite({
            targetId: currentUser.id,
            suffix: '/status',
            data: { status: 'active' },
            button: this,
            scope: card,
            section: 'account',
            message: labelActivated,
            verify: function (user) {
                return str((user.status || {}).value) === 'active';
            }
        });
    });

    if (createEnabled) {
        if (createOpenButton) {
            $(createOpenButton).on('click', function () {
                openCreateDialog(this);
            });
        }

        createDialog.addEventListener('cancel', function (event) {
            if (createBusy || setupBusy) {
                event.preventDefault();
            }
        });

        createDialog.addEventListener('close', function () {
            if (createSetupInput) {
                createSetupInput.value = '';
            }
            if (createSetupExpiry) {
                createSetupExpiry.textContent = '';
            }
            if (createCopyStatus) {
                createCopyStatus.textContent = '';
                createCopyStatus.hidden = true;
            }

            createForm.hidden = false;
            createSuccess.hidden = true;

            var target = lastCreateFocus;

            if (!target || !document.contains(target) || target.offsetParent === null) {
                target = createOpenButton;
            }

            if (target && target.focus) {
                target.focus();
            }

            lastCreateFocus = null;
        });

        $(createDialog).on('click', '[data-action="close-create"]', function (event) {
            event.preventDefault();

            if (!createBusy && !setupBusy) {
                closeCreateDialog();
            }
        });

        $(createDialog).on('click', '[data-action="copy-setup"]', function (event) {
            event.preventDefault();
            copySetupLink();
        });

        $(createDialog).on('click', '[data-action="view-created"]', function (event) {
            event.preventDefault();

            if (createBusy || setupBusy) {
                return;
            }

            var id = createdId;

            if (id <= 0) {
                return;
            }

            var origin = lastCreateFocus;

            closeCreateDialog();

            if (!detailEnabled || (mode === 'detail' && detailId === id)) {
                return;
            }

            if (window.history && history.pushState) {
                history.pushState(
                    { nvAdminUsers: true, view: 'detail', id: id },
                    '',
                    detailUrl(id)
                );
            }

            openDetail(id, origin);
        });

        $(createDialog).on('click', '[data-action="setup-created"]', function (event) {
            event.preventDefault();

            if (setupBusy || createdId <= 0) {
                return;
            }

            var button = this;
            var originalLabel = button.textContent;

            setupBusy = true;
            button.disabled = true;
            button.textContent = labelSaving;

            // The POST may invalidate the link on screen, so it stops being
            // displayable (and copyable) before the request is sent.
            clearSetupLinkDisplay('');
            showCreateActionStatus('');

            $.ajax({
                url: detailUrl(createdId) + '/setup-link',
                method: 'POST',
                dataType: 'json',
                cache: false,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken()
                },
                data: { _token: csrfToken() }
            }).done(function (payload) {
                setupBusy = false;
                button.disabled = false;
                button.textContent = originalLabel;

                var data = payload && payload.ok === true ? payload.data : null;

                if (!data || !data.user || !data.setup || !data.setup.link) {
                    showSetupUncertain();

                    return;
                }

                updateRow(data.user);
                showCreateResult(
                    createdId,
                    data.setup,
                    labelSetupTitle !== '' ? labelSetupTitle : labelSetupIssued,
                    str(payload.message) || labelSetupIssued,
                    '',
                    false
                );
            }).fail(function (xhr, textStatus) {
                setupBusy = false;
                button.disabled = false;
                button.textContent = originalLabel;

                if (textStatus === 'abort') {
                    return;
                }

                var http = xhr && xhr.status ? xhr.status : 0;

                if (http === 401) {
                    redirectToLogin();

                    return;
                }

                if (isUncertainHttp(http)) {
                    showSetupUncertain();

                    return;
                }

                showCreateActionStatus(payloadMessage(xhr ? xhr.responseJSON : null) || labelError);
            });
        });

        $(createForm).on('submit', function (event) {
            event.preventDefault();

            if (createBusy) {
                return;
            }

            var values = {};
            var fields = ['first_name', 'last_name', 'email', 'phone'];

            for (var i = 0; i < fields.length; i++) {
                var input = createForm.querySelector('[data-create-field="' + fields[i] + '"]');
                values[fields[i]] = input ? input.value : '';
            }

            clearCreateErrors();
            setCreateFeedback('', '');
            setCreateBusy(true);

            $.ajax({
                url: createEndpoint,
                method: 'POST',
                dataType: 'json',
                cache: false,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken()
                },
                data: {
                    _token: csrfToken(),
                    first_name: values.first_name,
                    last_name: values.last_name,
                    email: values.email,
                    phone: values.phone
                }
            }).done(function (payload) {
                var data = payload && payload.ok === true ? payload.data : null;

                if (!data || !data.user || !data.setup || !data.setup.link) {
                    recoverUncertainCreate(values.email);

                    return;
                }

                setCreateBusy(false);

                var query = queryFromForm(1);
                var note = userMatchesFilters(data.user, query) ? '' : labelHiddenFilter;

                showCreateResult(
                    data.user.id,
                    data.setup,
                    labelCreatedTitle !== '' ? labelCreatedTitle : labelCreated,
                    str(payload.message) || labelCreated,
                    note,
                    false
                );

                if (mode === 'list') {
                    load(query, false);
                }
            }).fail(function (xhr, textStatus) {
                if (textStatus === 'abort') {
                    return;
                }

                setCreateBusy(false);

                var http = xhr && xhr.status ? xhr.status : 0;

                if (http === 401) {
                    redirectToLogin();

                    return;
                }

                if (http === 422) {
                    var fieldsInError = xhr.responseJSON
                        && xhr.responseJSON.error
                        && xhr.responseJSON.error.fields
                        ? xhr.responseJSON.error.fields
                        : {};

                    clearCreateErrors();
                    showCreateErrors(fieldsInError);
                    setCreateFeedback(
                        payloadMessage(xhr.responseJSON) || labelError,
                        'error'
                    );

                    return;
                }

                if (isUncertainHttp(http)) {
                    setCreateBusy(true);
                    recoverUncertainCreate(values.email);

                    return;
                }

                setCreateFeedback(payloadMessage(xhr.responseJSON) || labelError, 'error');
            });
        });
    }

    $detailBody.on('click', '[data-action="issue-setup-link"]', function () {
        if (writeBusy || setupBusy || !currentUser) {
            return;
        }

        if (confirmSetup !== '' && !window.confirm(confirmSetup)) {
            return;
        }

        var card = detailCard('account');
        if (!card) {
            return;
        }

        var targetId = positiveInt(currentUser.id, 0);
        if (targetId <= 0) {
            return;
        }

        var button = this;

        lastCreateFocus = button;
        setSectionFeedback(card, 'account', '', '');
        beginBusy(button);

        // Never keep an older link on screen while a new one is requested.
        clearSetupLinkDisplay('');

        $.ajax({
            url: detailUrl(targetId) + '/setup-link',
            method: 'POST',
            dataType: 'json',
            cache: false,
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json',
                'X-CSRF-Token': csrfToken()
            },
            data: { _token: csrfToken() }
        }).done(function (payload) {
            var data = payload && payload.ok === true ? payload.data : null;

            if (!data || !data.user || !data.setup || !data.setup.link) {
                endBusy();
                clearSetupLinkDisplay('');
                showApiError(
                    labelSetupUncertain !== '' ? labelSetupUncertain : labelUncertain,
                    'warn'
                );

                return;
            }

            endBusy();
            updateRow(data.user);

            if (mode === 'detail' && detailId === targetId) {
                setDetailFeedback(str(payload.message) || labelSetupIssued, 'ok');
            }

            if (createEnabled) {
                showCreateResult(
                    targetId,
                    data.setup,
                    labelSetupTitle !== '' ? labelSetupTitle : labelSetupIssued,
                    str(payload.message) || labelSetupIssued,
                    '',
                    false
                );
            }
        }).fail(function (xhr, textStatus) {
            if (textStatus === 'abort') {
                return;
            }

            var http = xhr && xhr.status ? xhr.status : 0;

            if (http === 401) {
                redirectToLogin();

                return;
            }

            if (isUncertainHttp(http)) {
                endBusy();
                clearSetupLinkDisplay('');
                showApiError(
                    labelSetupUncertain !== '' ? labelSetupUncertain : labelUncertain,
                    'warn'
                );

                return;
            }

            handleWriteFailure(xhr, card, 'account');
        });
    });

    $q.on('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () {
            load(queryFromForm(1), true);
        }, 350);
    });

    $role.add($status).on('change', function () {
        clearTimeout(searchTimer);
        load(queryFromForm(1), true);
    });

    $form.on('submit', function (event) {
        event.preventDefault();
        clearTimeout(searchTimer);
        load(queryFromForm(1), true);
    });

    $('#admin-users-clear').on('click', function (event) {
        event.preventDefault();
        clearTimeout(searchTimer);
        $q.val('');
        $role.val('');
        $status.val('');
        load(queryFromForm(1), true);
    });

    $pagination.on('click', 'a[href]', function (event) {
        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        event.preventDefault();
        clearTimeout(searchTimer);

        var page = 1;
        try {
            page = positiveInt(new URL(this.href, window.location.href).searchParams.get('page'), 1);
        } catch (exception) {
            page = 1;
        }

        load(queryFromForm(page), true);
    });

    $retry.on('click', function () {
        load(lastAttempt || queryFromForm(1), false);
    });

    window.addEventListener('popstate', function () {
        clearTimeout(searchTimer);

        if ((writeBusy || setupBusy) && mode === 'detail' && detailId > 0) {
            // A write is still in flight and its outcome renders in this
            // detail. Keep the address bar on the detail and ignore this step;
            // Back/Forward work normally once the write settles.
            if (window.history && history.pushState) {
                history.pushState(
                    { nvAdminUsers: true, view: 'detail', id: detailId },
                    '',
                    detailUrl(detailId)
                );
            }

            return;
        }

        var nextDetailId = detailIdFromPath(window.location.pathname);

        if (nextDetailId > 0) {
            openDetail(nextDetailId);

            return;
        }

        var query = queryFromUrl();
        applyQuery(query);

        listHref = window.location.pathname + window.location.search + window.location.hash;

        if (mode === 'detail') {
            closeDetail({ restoreScroll: true, focus: true });
        }

        if (!sameQuery(query, state)) {
            load(query, false);
        }
    });

    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) {
            return;
        }

        var nextDetailId = detailIdFromPath(window.location.pathname);

        if (nextDetailId > 0 && mode !== 'detail') {
            openDetail(nextDetailId);
        } else if (nextDetailId === 0 && mode === 'detail') {
            closeDetail({ restoreScroll: true, focus: false });
        }
    });

    var initialPage = positiveInt($root.attr('data-page'), 1);
    var initialQuery = queryFromForm(initialPage);
    state = initialQuery;
    lastAttempt = initialQuery;

    if (window.history && history.replaceState) {
        history.replaceState(
            { nvAdminUsers: true, view: 'list' },
            '',
            urlFor(initialQuery)
        );
    }
}(jQuery));
