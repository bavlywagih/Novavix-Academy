#!/usr/bin/env node
'use strict';

/**
 * Phase 3 — Step 2.5.1-C (M2): uncertain AJAX outcome handling.
 *
 * Dependency-free unit + source-integration checks for assets/js/admin-users.js.
 * Run: node tests/admin-js-uncertain.js
 *
 * The pure decision core is extracted between NV_UNCERTAIN_CORE markers and
 * executed in a VM context, so the same code the browser runs is the code under
 * test. Layout wiring is asserted against the real source and translation
 * files; no network or database is touched.
 */

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const base = path.resolve(__dirname, '..');
const jsPath = path.join(base, 'assets', 'js', 'admin-users.js');
const viewPath = path.join(base, 'app', 'Views', 'admin', 'users', 'index.php');
const arPath = path.join(base, 'lang', 'ar.php');
const enPath = path.join(base, 'lang', 'en.php');

const source = fs.readFileSync(jsPath, 'utf8');
const view = fs.readFileSync(viewPath, 'utf8');
const ar = fs.readFileSync(arPath, 'utf8');
const en = fs.readFileSync(enPath, 'utf8');

let passed = 0;
let failed = 0;

function check(name, condition, detail) {
    if (condition) {
        passed++;
        console.log('[PASS] ' + name + (detail ? ' — ' + detail : ''));
        return;
    }

    failed++;
    console.log('[FAIL] ' + name + (detail ? ' — ' + detail : ''));
}

function section(name) {
    console.log('----------------------------------------------------------------');
    console.log(name);
}

// ---------------------------------------------------------------------------
// Pure core
// ---------------------------------------------------------------------------

const startMarker = '/* NV_UNCERTAIN_CORE_START */';
const endMarker = '/* NV_UNCERTAIN_CORE_END */';
const start = source.indexOf(startMarker);
const end = source.indexOf(endMarker);

check('Uncertain core markers exist', start !== -1 && end > start);

if (start === -1 || end === -1) {
    process.exit(1);
}

const coreSource = source.slice(start + startMarker.length, end);
const core = vm.runInNewContext(
    coreSource
        + '\n;({ isUncertainHttp: isUncertainHttp, reconcileOutcome: reconcileOutcome,'
        + ' recoveryCopy: recoveryCopy, applySetupLinkState: applySetupLinkState,'
        + ' applyActionStatus: applyActionStatus });',
    {}
);

const uncertainStatuses = [0, 408, 500, 502, 503, 504];
const businessStatuses = [200, 201, 400, 401, 403, 404, 409, 419, 422, 429];

section('1. isUncertainHttp classification');

uncertainStatuses.forEach(function (status) {
    check(
        'HTTP ' + status + ' is uncertain',
        core.isUncertainHttp(status) === true
    );
});

businessStatuses.forEach(function (status) {
    check(
        'HTTP ' + status + ' stays a business outcome',
        core.isUncertainHttp(status) === false
    );
});

check('String "502" is uncertain', core.isUncertainHttp('502') === true);
check('Missing status is uncertain', core.isUncertainHttp(undefined) === true);
check('NaN status is uncertain', core.isUncertainHttp(NaN) === true);

// ---------------------------------------------------------------------------
// Reconciliation decision (cases 7-9, 12)
// ---------------------------------------------------------------------------

section('2. Reconciliation only claims what the GET proves');

const expectedUser = { role_name: 'instructor', status: { value: 'suspended' } };
const verifyRole = function (user) { return user.role_name === 'instructor'; };

check(
    'Case 7: GET shows the requested state -> applied',
    core.reconcileOutcome(expectedUser, verifyRole) === 'applied'
);
check(
    'Case 8: GET succeeds but the requested state is absent -> not_applied',
    core.reconcileOutcome({ role_name: 'student' }, verifyRole) === 'not_applied'
);
check(
    'Case 9: missing user payload -> unclear',
    core.reconcileOutcome(null, verifyRole) === 'unclear'
);
check(
    'Case 12: verification failure is never treated as a POST failure',
    core.reconcileOutcome({ role_name: 'student' }, verifyRole) === 'not_applied'
        && core.isUncertainHttp(0) === true
);
check(
    'A non-function verifier can never claim success',
    core.reconcileOutcome(expectedUser, null) === 'unclear'
);

// ---------------------------------------------------------------------------
// Behaviour: create recovery copy (fix 1)
// ---------------------------------------------------------------------------

section('2b. Recovery copy never claims a new account (fix 1)');

const createdTitle = 'Member created';
const existingTitle = 'Account already exists';
const recoveredMessage = 'The account already exists, but the setup link was not received.';

const recovery = core.recoveryCopy({
    existingTitle: existingTitle,
    recovered: recoveredMessage,
    uncertain: 'Result uncertain',
    hidden: false,
    hiddenNote: 'Hidden by filters'
});
check('Existing account uses the "already exists" title', recovery.title === existingTitle);
check('Existing account title is not the created title', recovery.title !== createdTitle);
check('Existing account message states the account exists', recovery.message === recoveredMessage);
check('Visible account has no hidden-filter note', recovery.note === '');

const recoveryHidden = core.recoveryCopy({
    existingTitle: existingTitle,
    recovered: recoveredMessage,
    uncertain: 'Result uncertain',
    hidden: true,
    hiddenNote: 'Existing account hidden by filters'
});
check('Hidden account gets the existing-account filter note', recoveryHidden.note === 'Existing account hidden by filters');

const recoveryFallback = core.recoveryCopy({
    existingTitle: '',
    recovered: recoveredMessage,
    uncertain: 'Result uncertain',
    hidden: false
});
check('Missing existing title falls back to the exists message, not the created title',
    recoveryFallback.title === recoveredMessage && recoveryFallback.title !== createdTitle);

const recoveryNoLabels = core.recoveryCopy({});
check('No labels still never produces the created title', recoveryNoLabels.title !== createdTitle);

// ---------------------------------------------------------------------------
// Behaviour: setup-link rendering (fix 4)
// ---------------------------------------------------------------------------

section('2c. Empty link always clears every surface (fix 4)');

function fakeElements() {
    return {
        input: { value: 'https://old.example/setup/abc' },
        box: { hidden: false },
        expiry: { textContent: 'Valid until yesterday' },
        copy: { disabled: false }
    };
}

const cleared = fakeElements();
const clearedResult = core.applySetupLinkState(cleared, '', '');

check('Empty link clears the input value', cleared.input.value === '');
check('Empty link hides the setup box', cleared.box.hidden === true);
check('Empty link clears the expiry text', cleared.expiry.textContent === '');
check('Empty link disables the copy button', cleared.copy.disabled === true);
check('Empty link reports "no link usable"', clearedResult === false);

const filled = fakeElements();
const filledResult = core.applySetupLinkState(filled, 'https://new.example/setup/xyz', 'Valid until tomorrow');

check('A real link fills the input', filled.input.value === 'https://new.example/setup/xyz');
check('A real link shows the setup box', filled.box.hidden === false);
check('A real link shows the expiry', filled.expiry.textContent === 'Valid until tomorrow');
check('A real link enables the copy button', filled.copy.disabled === false);
check('A real link reports "link usable"', filledResult === true);

check(
    'clearSetupLinkDisplay delegates to the shared renderer with an empty link',
    /function clearSetupLinkDisplay\(message\) \{\s*applySetupLinkState\(\{[\s\S]*?\}, '', ''\);/.test(source)
);

// ---------------------------------------------------------------------------
// Behaviour: visible action status (fix 2)
// ---------------------------------------------------------------------------

section('2d. Reissue failures render in a visible status region (fix 2)');

function fakeStatus() {
    const classes = new Set();

    return {
        textContent: '',
        hidden: true,
        classList: {
            toggle: function (name, force) {
                if (force) {
                    classes.add(name);
                } else {
                    classes.delete(name);
                }
            },
            contains: function (name) {
                return classes.has(name);
            }
        }
    };
}

const statusError = fakeStatus();
core.applyActionStatus(statusError, 'Forbidden');
check('Error message is written to the status region', statusError.textContent === 'Forbidden');
check('Error status becomes visible', statusError.hidden === false);
check('Error status carries the error tone', statusError.classList.contains('error') === true);

const statusReset = fakeStatus();
core.applyActionStatus(statusReset, 'Forbidden');
core.applyActionStatus(statusReset, '');
check('Empty message clears the status text', statusReset.textContent === '');
check('Empty message hides the status region', statusReset.hidden === true);
check('Empty message removes the error tone', statusReset.classList.contains('error') === false);

check('A missing status element is a safe no-op', (function () {
    core.applyActionStatus(null, 'ignored');

    return true;
})());

// ---------------------------------------------------------------------------
// Source wiring
// ---------------------------------------------------------------------------

section('3. Every write path uses the shared helper (cases 1-6)');

const helperUses = (source.match(/isUncertainHttp\(http\)/g) || []).length;
check(
    'All four transport branches use isUncertainHttp (profile/role/status, create, modal setup, detail setup)',
    helperUses === 4,
    helperUses + ' uses'
);
check(
    'No legacy "0 or 500 only" condition remains',
    source.indexOf('http === 0') === -1 && source.indexOf('http === 500') === -1
);
check(
    'sendWrite reconciles on uncertain instead of showing a failure',
    /if \(isUncertainHttp\(http\)\) \{\s*reconcileAfterUncertain\(/.test(source)
);
check(
    'Create recovers after an uncertain response',
    /if \(isUncertainHttp\(http\)\) \{\s*setCreateBusy\(true\);\s*recoverUncertainCreate\(/.test(source)
);

section('4. Setup-link safety (cases 5, 6, 11)');

check(
    'clearSetupLinkDisplay clears the link through the shared renderer',
    /function clearSetupLinkDisplay\(message\) \{[\s\S]*?applySetupLinkState\([\s\S]*?}, '', ''\);/.test(source)
);
check(
    'Shared renderer disables copy for an empty link',
    /function applySetupLinkState\(elements, link, expiry\) \{[\s\S]*?els\.copy\.disabled = value === '';/.test(source)
);
check(
    'Shared renderer hides the box for an empty link',
    /function applySetupLinkState\(elements, link, expiry\) \{[\s\S]*?els\.box\.hidden = value === '';/.test(source)
);
check(
    'Detail issue-setup uncertain path clears the displayed link',
    /if \(isUncertainHttp\(http\)\) \{\s*endBusy\(\);\s*clearSetupLinkDisplay\(''\);/.test(source)
);
check(
    'Modal reissue uncertain path re-renders without a link and offers manual reissue',
    /function showSetupUncertain\(\) \{[\s\S]*?showCreateResult\([\s\S]*?null,/.test(source)
        && /allowSetupAgain/.test(source)
);
check(
    'Copy reads the input and refuses an empty value',
    /var value = createSetupInput \? str\(createSetupInput\.value\) : '';\s*[\s\S]*?if \(value === ''\) \{\s*return;/.test(source)
);
check(
    'Reissue handlers guard against concurrent submits',
    (source.match(/if \(writeBusy \|\| setupBusy \|\| !currentUser\) \{/g) || []).length >= 1
        && /if \(setupBusy \|\| createdId <= 0\) \{/.test(source)
);

section('4b. Create recovery wiring (fix 1)');

const recoverStart = source.indexOf('function recoverUncertainCreate');
const recoverEnd = source.indexOf('function showCopyStatus');
const recoverBody = recoverStart !== -1 && recoverEnd > recoverStart
    ? source.slice(recoverStart, recoverEnd)
    : '';

check('Recovery block is present', recoverBody !== '');
check('Recovery builds its copy through recoveryCopy', recoverBody.indexOf('recoveryCopy(') !== -1);
check('Recovery never uses the created title', recoverBody.indexOf('labelCreatedTitle') === -1);
check('Recovery reads the existing-account title', recoverBody.indexOf('labelExistingTitle') !== -1);
check('Recovery passes no setup payload', /showCreateResult\([\s\S]*?null,[\s\S]*?copy\.title/.test(recoverBody));

section('4c. Reissue errors stay visible (fix 2)');

const modalStart = source.indexOf("$(createDialog).on('click', '[data-action=\"setup-created\"]'");
const modalEnd = source.indexOf("$(createForm).on('submit'");
const modalBody = modalStart !== -1 && modalEnd > modalStart
    ? source.slice(modalStart, modalEnd)
    : '';

check('Modal reissue handler is present', modalBody !== '');
check(
    'Modal reissue business failure uses the visible action status',
    /showCreateActionStatus\(payloadMessage\(xhr \? xhr\.responseJSON : null\) \|\| labelError\);/.test(modalBody)
);
check('Modal reissue no longer writes failures into the setup box', modalBody.indexOf('showCopyStatus(') === -1);
check('Modal reissue success never falls back to a "created" title', modalBody.indexOf('labelCreatedTitle') === -1);
const uncertainBlockStart = source.indexOf('function showSetupUncertain');
const uncertainBlock = uncertainBlockStart !== -1
    ? source.slice(uncertainBlockStart, source.indexOf('function findCreatedUser'))
    : '';
check('Uncertain setup title never falls back to a "created" title', uncertainBlock !== '' && uncertainBlock.indexOf('labelCreatedTitle') === -1);
check('Action status is queried on the success panel', /querySelector\('\[data-create-action-status\]'\)/.test(source));
check('showCreateActionStatus uses the shared DOM writer',
    /function showCreateActionStatus\(message\) \{\s*applyActionStatus\(createActionStatus, message\);\s*\}/.test(source));
check('Action status is reset when a result renders', /if \(createActionStatus\) \{[\s\S]*?createActionStatus\.hidden = true;/.test(source));
check(
    'Action status is reset when the dialog opens',
    /function resetCreateDialog\(\)[\s\S]*?createActionStatus\.hidden = true;/.test(source)
);
check('View renders the status outside the setup box (markup order)',
    view.indexOf('data-setup-box') !== -1
        && view.indexOf('data-setup-box') < view.indexOf('data-create-action-status')
        && view.indexOf('data-create-action-status') < view.indexOf('data-create-filter-note')
);

section('4d. Navigation is held while a write is pending (fix 3)');

const backStart = source.indexOf('$detailBack.on(\'click\'');
const backEnd = source.indexOf('$detailRetry.on(\'click\'');
const backBody = backStart !== -1 && backEnd > backStart ? source.slice(backStart, backEnd) : '';

check('Back handler is present', backBody !== '');
check('Back link refuses to leave during a pending write',
    /if \(writeBusy\) \{[\s\S]*?event\.preventDefault\(\);[\s\S]*?return;/.test(backBody));
check('Back link checks writeBusy before touching history',
    backBody.indexOf('if (writeBusy)') !== -1
        && backBody.indexOf('if (writeBusy)') < backBody.indexOf('history.back()'));

const linkStart = source.indexOf("a[data-detail-link]");
const linkBody = linkStart !== -1 && backStart > linkStart
    ? source.slice(linkStart, backStart)
    : '';
check('List->detail links are inert during a pending write',
    linkBody.indexOf('if (writeBusy)') !== -1 && linkBody.indexOf('event.preventDefault();') !== -1);

check(
    'Browser Back/Forward is neutralised while the write is pending',
    /if \(\(writeBusy \|\| setupBusy\) && mode === 'detail' && detailId > 0\) \{[\s\S]*?history\.pushState\([\s\S]*?return;/.test(source)
);
check(
    'View-created cannot close the panel during a pending create/reissue',
    /\[data-action="view-created"\][\s\S]{0,160}?if \(createBusy \|\| setupBusy\) \{[\s\S]{0,60}?return;/.test(source)
);

section('4e. The old link is cleared before the reissue POST (fix 4)');

check(
    'Modal reissue clears the link before sending the POST',
    modalBody.indexOf("clearSetupLinkDisplay('')") !== -1
        && modalBody.indexOf("clearSetupLinkDisplay('')") < modalBody.indexOf('$.ajax(')
);
check('Modal reissue also clears any stale action status',
    modalBody.indexOf("showCreateActionStatus('')") !== -1
        && modalBody.indexOf("showCreateActionStatus('')") < modalBody.indexOf('$.ajax(')
);

const detailIssueStart = source.indexOf("$detailBody.on('click', '[data-action=\"issue-setup-link\"]'");
const detailIssueBody = detailIssueStart !== -1
    ? source.slice(detailIssueStart, detailIssueStart + 2600)
    : '';
check(
    'Detail reissue clears the link before sending the POST',
    detailIssueBody.indexOf("clearSetupLinkDisplay('')") !== -1
        && detailIssueBody.indexOf("clearSetupLinkDisplay('')") < detailIssueBody.indexOf('$.ajax(')
);

section('5. No automatic retry, safe DOM (cases 10, 12)');

const reconcileStart = source.indexOf('function reconcileAfterUncertain');
const reconcileEnd = source.indexOf('function handleWriteFailure');
const reconcileBody = reconcileStart !== -1 && reconcileEnd > reconcileStart
    ? source.slice(reconcileStart, reconcileEnd)
    : '';

check('Reconciliation block is present', reconcileBody !== '');
check(
    'Reconciliation never re-sends the write',
    reconcileBody.indexOf('sendWrite(') === -1
        && reconcileBody.indexOf('method: \'POST\'') === -1
        && reconcileBody.indexOf('$.ajax') === -1
);
check(
    'A failed verification read shows the uncertain message, not a business error',
    /\.fail\(function \(xhr, textStatus\) \{[\s\S]*?showApiError\(labelUncertain, 'warn'\);[\s\S]*?\}\)/.test(reconcileBody)
);
check(
    'Exactly four POST calls exist (profile/role/status, create, modal setup, detail setup)',
    (source.match(/method: 'POST'/g) || []).length === 4
);
check('No innerHTML usage', source.indexOf('innerHTML') === -1);
check('No localStorage usage', source.indexOf('localStorage') === -1);
check('No sessionStorage usage', source.indexOf('sessionStorage') === -1);

section('6. Business status codes are untouched');

check('401 still redirects', /if \(http === 401\) \{\s*redirectToLogin\(\);/.test(source));
check('422 still maps fields', /if \(http === 422\) \{/.test(source));
check('404 still locks controls', /if \(http === 404\) \{\s*controlsLocked = true;/.test(source));
check('419 still warns and locks', /if \(http === 419\) \{[\s\S]*?controlsLocked = true;/.test(source));

// ---------------------------------------------------------------------------
// Labels
// ---------------------------------------------------------------------------

section('7. Labels are wired in view and both locales');

check('View exposes data-label-not-applied', view.indexOf('data-label-not-applied') !== -1);
check('View exposes data-label-setup-uncertain', view.indexOf('data-label-setup-uncertain') !== -1);
check('Arabic result_not_applied exists', ar.indexOf("'result_not_applied'") !== -1);
check('English result_not_applied exists', en.indexOf("'result_not_applied'") !== -1);
check('Arabic setup_uncertain exists', ar.indexOf("'setup_uncertain'") !== -1);
check('English setup_uncertain exists', en.indexOf("'setup_uncertain'") !== -1);
check(
    'Recovered-create copy states the account exists and the link is missing',
    ar.indexOf('الحساب موجود بالفعل') !== -1 && en.indexOf('already exists') !== -1
);
check('View exposes data-label-existing-title', view.indexOf('data-label-existing-title') !== -1);
check('View exposes data-label-existing-hidden', view.indexOf('data-label-existing-hidden') !== -1);
check(
    'Arabic existing-account title exists',
    ar.indexOf("'existing_title'") !== -1 && ar.indexOf("'hidden_filter_existing'") !== -1
);
check(
    'English existing-account title exists',
    en.indexOf("'existing_title'") !== -1 && en.indexOf("'hidden_filter_existing'") !== -1
);

// ---------------------------------------------------------------------------

console.log('----------------------------------------------------------------');
console.log(
    'Result: ' + passed + ' passed, ' + failed + ' failed, ' + (passed + failed) + ' total'
);

process.exit(failed === 0 ? 0 : 1);
