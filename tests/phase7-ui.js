#!/usr/bin/env node
'use strict';

/**
 * Phase 7 — static regression checks for the student area: dashboard, My
 * Courses filters, course page enrollment panel, lesson player tracking,
 * position saving and the direction/responsive wiring.
 *
 * Run: node tests/phase7-ui.js
 */

const fs = require('fs');
const path = require('path');

const base = path.resolve(__dirname, '..');
const read = function (relative) {
    return fs.readFileSync(path.join(base, relative), 'utf8');
};

const dashboard = read('app/Views/student/dashboard.php');
const coursesView = read('app/Views/student/courses.php');
const courseResults = read('app/Views/student/_course_results.php');
const cardView = read('app/Views/student/_course_card.php');
const continueCard = read('app/Views/student/_continue_card.php');
const navView = read('app/Views/student/_nav.php');
const profileView = read('app/Views/student/profile.php');
const studentJs = read('assets/js/student.js');
const phase14Js = read('assets/js/phase14.js');
const coursesJs = read('assets/js/student-courses.js');
const playerView = read('app/Views/courses/player.php')
    + '\n' + read('app/Views/courses/_player_media.php');
const courseShow = read('app/Views/courses/show.php');
const playerJs = read('assets/js/lesson-player.js');
const studentController = read('app/Controllers/StudentController.php');
const courseController = read('app/Controllers/CourseController.php');
const layout = read('app/Views/layouts/app.php');
const header = read('app/Views/partials/header.php');
const langAr = read('lang/ar.php');
const css = read('assets/css/app.css');
const phase7Css = css.slice(css.indexOf('.student-hero {'));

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

function mediaBlock(px) {
    const marker = '@media (max-width: ' + px + 'px) {';
    const start = phase7Css.indexOf(marker);

    if (start === -1) {
        return '';
    }

    const next = phase7Css.indexOf('\n@media', start + marker.length);

    return phase7Css.slice(start, next === -1 ? phase7Css.length : next);
}

section('1. Student dashboard');

check('the view consumes the renamed $dashboard payload', /\$dashboard\['stats'\]/.test(dashboard) && !/\$data\[/.test(dashboard));
check('the greeting uses the student first name from translations', /student\.dashboard\.greeting/.test(dashboard) && /\['name' => \$firstName\]/.test(dashboard));
check('the four stat cards render counts from the service', /student\.stats\.courses/.test(dashboard) && /student\.stats\.completed_courses/.test(dashboard) && /student\.stats\.completed_lessons/.test(dashboard) && /student\.stats\.overall/.test(dashboard));
check('the overall score is an accessible progress bar', /class="student-progress" role="progressbar" aria-valuenow="<\?= \(int\) \$stats\['percent'\] \?>"/.test(dashboard) && /style="width: <\?= \(int\) \$stats\['percent'\] \?>%"/.test(dashboard));
check('Continue Learning only appears with resumable courses', /if \(\$dashboard\['continue'\] !== \[\]\)/.test(dashboard) && /student\._continue_card/.test(dashboard));
check('My Courses is capped and links to the full page', /array_slice\(\$dashboard\['courses'\], 0, 6\)/.test(dashboard) && /url\('student\/courses'\)/.test(dashboard) && /student\.dashboard\.all_courses/.test(dashboard));
check('recent activity has an empty fallback and timed entries', /student\.dashboard\.activity_empty/.test(dashboard) && /<time class="student-activity-time" dir="ltr"/.test(dashboard));
check('the empty state offers explore and paths actions', /student\.dashboard\.empty_title/.test(dashboard) && /student\.dashboard\.empty_cta/.test(dashboard) && /url\('paths'\)/.test(dashboard));
check('the shared tab bar marks the current page', (navView.match(/student-tab/g) || []).length >= 2 && /aria-current="page"/.test(navView) && /student\.nav\.label/.test(navView));

section('2. Shared course card and My Courses filters');

check('the card exposes status and id for client filtering', /class="student-course-card" data-status="<\?= e\(\(string\) \$item\['learning_status'\]\) \?>" data-course-id="<\?= \(int\) \$item\['id'\] \?>"/.test(cardView));
check('the card shows a status badge and instructor', /student-status is-<\?= e\(\(string\) \$item\['learning_status'\]\) \?>/.test(cardView) && /student-course-instructor/.test(cardView));
check('the card progress bar carries a labelled accessible value', /role="progressbar" aria-valuenow="<\?= \(int\) \$item\['percent'\] \?>"/.test(cardView) && /student\.course\.progress_label/.test(cardView));
check('the card shows percent, completed-of-total and a continue CTA', /<\?= \(int\) \$item\['percent'\] \?>%/.test(cardView) && /\$item\['progress_text'\]/.test(cardView) && /\$item\['continue_label'\]/.test(cardView));
check('covers are decorative, lazy and sized', /tabindex="-1" aria-hidden="true"/.test(cardView) && /loading="lazy" decoding="async"/.test(cardView) && /width="480" height="270"/.test(cardView));
check('the continue card mirrors the same progress contract', /student-continue-card/.test(continueCard) && /student\.dashboard\.resume_label/.test(continueCard) && /\$item\['continue_url'\]/.test(continueCard));
check('the My Courses page ships a search form and an AJAX results container', /data-course-search/.test(coursesView) && /data-course-search-input/.test(coursesView) && /data-course-results data-endpoint=/.test(coursesView) && /student\._course_results/.test(coursesView));
check('the reset control stays hidden until a query exists', /data-course-reset<\?= \(string\) \$query\['q'\] === '' \? ' hidden' : '' \?>/.test(coursesView));
check('four filters ship with counts and a pressed state', /'key' => 'all'/.test(courseResults) && /'key' => 'in_progress'/.test(courseResults) && /'key' => 'not_started'/.test(courseResults) && /'key' => 'completed'/.test(courseResults) && /aria-pressed="<\?= \$active \? 'true' : 'false' \?>"/.test(courseResults) && /student-filter-count/.test(courseResults));
check('the results partial has a live summary, pagination and filtered-empty state', /student\.courses\.showing/.test(courseResults) && /data-course-summary aria-live="polite"/.test(courseResults) && /data-course-page/.test(courseResults) && /student\.courses\.no_results/.test(courseResults) && /data-course-filter-empty/.test(courseResults));
check('filters, search and pages load in place and persist to the URL', /fetch\(endpoint/.test(coursesJs) && /pushState/.test(coursesJs) && /replaceState/.test(coursesJs) && /addEventListener\('popstate'/.test(coursesJs) && /history/.test(coursesJs));
check('search is debounced, cancellable and validated before rendering', /window\.setTimeout/.test(coursesJs) && /400/.test(coursesJs) && /AbortController/.test(coursesJs) && /payload\.ok !== true/.test(coursesJs) && /typeof payload\.data\.html !== 'string'/.test(coursesJs));
check('failed searches surface a retry instead of a silent blank page', /data-course-retry/.test(coursesView) && /showError\(true\)/.test(coursesJs) && /data-course-error/.test(coursesView));
check('the server-rendered links still work without JavaScript', /method="get" action=/.test(coursesView) && /href="<\?= e\(\$filterUrl/.test(courseResults) && /href="<\?= e\(\$pageUrl/.test(courseResults));
/* The double-submit guard moved out of the per-page student.js into the delegated
   submit handler in phase14.js (it now also covers the purchase enquiry, the rating
   dialog and review replies), so the check follows the real implementation. */
check('the enroll form blocks a double submit', /guardSelector = '\[data-enroll-form\]/.test(phase14Js)
    && /getAttribute\('data-busy'\) === '1'/.test(phase14Js)
    && /setAttribute\('aria-busy', 'true'\)/.test(phase14Js)
    && /button\.disabled = true/.test(phase14Js));

section('3. Lesson player UI');

check('the player root ships state and label attributes', /data-lesson-player/.test(playerView) && /data-enrolled="<\?= \$enrolled \? '1' : '0' \?>"/.test(playerView) && /data-completed="<\?= \$completed \? '1' : '0' \?>"/.test(playerView) && /data-position="<\?= e\(\(string\) \$resumeFrom\) \?>"/.test(playerView));
check('tracking endpoints and CSRF only ship to enrolled students', /if \(\$tracking !== null\):/.test(playerView) && /data-complete-url=/.test(playerView) && /data-position-url=/.test(playerView) && /data-csrf-field=/.test(playerView));
check('the progress strip exposes fill, percent and count', /data-lesson-progress-percent/.test(playerView) && /data-lesson-progress-fill/.test(playerView) && /data-lesson-progress-count/.test(playerView) && /student\.player\.dashboard/.test(playerView));
check('Mark as Complete is a pressed toggle with an undo hint', /data-lesson-complete/.test(playerView) && /aria-pressed="<\?= \$completed \? 'true' : 'false' \?>"/.test(playerView) && /data-lesson-complete-hint<\?= \$completed \? '' : ' hidden' \?>/.test(playerView));
check('save failures surface in an alert and an announcer exists', /data-lesson-error role="alert" hidden/.test(playerView) && /aria-live="polite" data-lesson-announce/.test(playerView));
check('unenrolled signed-in visitors get the enroll callout', /\$student\['authenticated'\]/.test(playerView) && /data-enroll-form/.test(playerView) && /name="slug" value="<\?= e\(\$course\['slug'\]\) \?>"/.test(playerView) && /csrf_field\(\)/.test(playerView));
check('guests get sign-in and create-account without losing the lesson', /student\.player\.sign_in/.test(playerView) && /student\.player\.create_account/.test(playerView) && /\$student\['login_url'\]/.test(playerView));
check('the YouTube iframe is a tracking target only when enrolled', /if \(\$enrolled\): \?>data-youtube-player/.test(playerView) && /if \(\$enrolled\): \?>data-lesson-video/.test(playerView));
check('previous/next arrows follow the reading direction', /\$prevIcon = 'chevron-right'/.test(playerView) && /\$nextIcon = 'chevron-left'/.test(playerView));

section('4. Player JavaScript');

check('guests preview lessons without progress or completion wiring', /data-enrolled'\) === '1'/.test(playerJs) && /if \(!enrolled \|\| positionUrl === ''/.test(playerJs) && /if \(!enrolled\) \{\s*return;/.test(playerJs) && /if \(button && completeUrl !== ''\)/.test(playerJs));
check('completion toggles over AJAX and reports failures', /fetch\(completeUrl/.test(playerJs) && /'X-Requested-With': 'XMLHttpRequest'/.test(playerJs) && /payload\.ok !== true/.test(playerJs) && /showError\(\)/.test(playerJs));
check('the toggle is locked while a request is in flight', /if \(busy\)/.test(playerJs) && /busy = true/.test(playerJs) && /busy = false/.test(playerJs));
check('progress updates in place after a toggle', /progressFill\.style\.width/.test(playerJs) && /aria-valuenow/.test(playerJs) && /applyCompleted/.test(playerJs));
check('positions are floored, clamped and de-duplicated', /Math\.floor\(seconds\)/.test(playerJs) && /value > lessonDuration/.test(playerJs) && /value === lastSaved/.test(playerJs));
check('positions save every 10s and on pause/end', />= 10000/.test(playerJs) && /addEventListener\('pause'/.test(playerJs) && /addEventListener\('ended'/.test(playerJs));
check('leaving the page flushes with beacon or keepalive', /addEventListener\('pagehide', flush\)/.test(playerJs) && /visibilitychange/.test(playerJs) && /sendBeacon/.test(playerJs) && /keepalive: true/.test(playerJs));
check('video resume happens once, inside the duration', /resumeTarget = 0/.test(playerJs) && /resumeTarget < video\.duration - 1/.test(playerJs));
check('the YouTube bridge validates origins and answers infoDelivery', /www\.youtube\.com/.test(playerJs) && /youtube-nocookie\.com/.test(playerJs) && /indexOf\(event\.origin\) === -1/.test(playerJs) && /infoDelivery/.test(playerJs));
check('seeking is best effort and sent once', /seekSent = true/.test(playerJs) && /func: 'seekTo'/.test(playerJs) && /post\(\{ event: 'listening'/.test(playerJs));

section('5. Course page and controller wiring');

check('the course page renders the enroll panel for every state', /data-course-enroll/.test(courseShow) && /student\.course_detail\.enrolled_badge/.test(courseShow) && /data-enroll-form/.test(courseShow));
check('the enrolled panel shows progress and a resume link', /\$student\['resume_url'\]/.test(courseShow) && /course-enroll-progress/.test(courseShow) && /aria-valuenow="<\?= e\(\(string\) \$progressPct\) \?>"/.test(courseShow));
check('completed lessons are checked in the outline', /course-lesson-done/.test(courseShow) && /\$completedIds/.test(courseShow));
check('the controller tracks views only for enrolled students', /if \(\$student\['enrolled'\] && isset\(\$student\['user_id'\]\)\)/.test(courseController) && /StudentLearning::recordView/.test(courseController));
check('the YouTube embed gets enablejsapi and an explicit origin', /enablejsapi=1&origin=/.test(courseController) && /rawurlencode\(\$this->origin\(\)\)/.test(courseController));
check('login links preserve the lesson path as next', /rawurlencode\(Request::path\(\)\)/.test(courseController));
check('no endpoint reads a user id from the request', !/Request::post\('user_id'/.test(studentController) && !/\$_POST\['user_id'\]/.test(studentController));
check('progress responses stay private and unindexed', /no-store, private/.test(studentController) && /X-Robots-Tag/.test(studentController));

section('6. Layout, navigation and translations');

check('student, search and player scripts load only on their pages', /page-student/.test(layout) && /student\.js/.test(layout) && /page-student-courses/.test(layout) && /student-courses\.js/.test(layout) && /page-course-player/.test(layout) && /lesson-player\.js/.test(layout));
check('students get a strong My learning nav entry in both menus', (header.match(/nav\.learning/g) || []).length >= 2 && /nav-link-strong/.test(header) && /mobile-link-strong/.test(header));
check('the account link steps down for students', /nav-link-nv<\?= \$isStudent \? '' : ' nav-link-strong' \?>/.test(header));
check('service strings live in the language files, not the views', !/[\u0600-\u06FF]/.test(dashboard + coursesView + cardView + continueCard + navView + profileView) && !/[\u0600-\u06FF]/.test(playerView));
check('Arabic student block has the expected keys', (function () {
    const count = function (source) {
        const start = source.indexOf("'student' => [");
        let depth = 0;
        let keys = 0;

        for (let i = start + "'student' => [".length; i < source.length; i++) {
            const ch = source[i];
            if (ch === '[') {
                depth++;
            } else if (ch === ']') {
                if (depth === 0) {
                    break;
                }
                depth--;
            } else if (ch === '=' && source[i + 1] === '>') {
                keys++;
            }
        }

        return keys;
    };

    return count(langAr) > 60;
})());
check('nav learning exists in Arabic', /'learning' => /.test(langAr));

section('7. Responsive, RTL and theme');

check('the grids collapse to one column on phones', mediaBlock(640).includes('.student-course-grid') && mediaBlock(640).includes('grid-template-columns: minmax(0, 1fr)'));
check('stats go two-up then one-up', mediaBlock(980).includes('.student-stats') && mediaBlock(390).includes('.student-stats'));
check('tabs scroll horizontally instead of wrapping', mediaBlock(640).includes('.student-tabs') && mediaBlock(640).includes('overflow-x: auto'));
check('the course and lesson panels stack their actions', mediaBlock(640).includes('.course-enroll-panel') && mediaBlock(640).includes('.lesson-callout'));
check('layout uses logical properties for RTL', /margin-inline-start/.test(phase7Css) && /padding-inline-start/.test(phase7Css) && /padding-inline:/.test(phase7Css));
check('no decorative motion was introduced', !/transition:|animation:|@keyframes/.test(phase7Css) && !/\s(?<!text-)transform:/.test(phase7Css));
check('completion colours are theme aware in light and dark', /\[data-bs-theme="light"\] \.student-status\.is-completed/.test(phase7Css) && /\[data-bs-theme="light"\] \.lesson-complete-btn\.is-completed/.test(phase7Css) && /\[data-bs-theme="light"\] \.lesson-save-error/.test(phase7Css));
check('hidden cards stay hidden', /\.student-course-card\[hidden\]/.test(phase7Css));
check('no CDN or remote font references were added', ![dashboard, coursesView, cardView, continueCard, navView, profileView, playerView, courseShow, studentJs, playerJs].some(function (source) {
    return /https?:\/\/(fonts|cdn)\./i.test(source);
}));

console.log('----------------------------------------------------------------');
console.log('Result: ' + passed + ' passed, ' + failed + ' failed, ' + (passed + failed) + ' total');

process.exit(failed === 0 ? 0 : 1);
