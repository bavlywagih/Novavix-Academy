#!/usr/bin/env node
'use strict';

/**
 * Phase 12 — static UI checks for the expanded student experience: home
 * discovery sections, My Courses search wiring, path ownership and the
 * related-courses block, plus the end-of-video resume rule.
 *
 * Run: node tests/phase12-ui.js
 */

const fs = require('fs');
const path = require('path');

const base = path.resolve(__dirname, '..');
const read = (relative) => fs.readFileSync(path.join(base, relative), 'utf8');

const home = read('app/Views/site/home.php');
const coursesView = read('app/Views/student/courses.php');
const courseResults = read('app/Views/student/_course_results.php');
const coursesJs = read('assets/js/student-courses.js');
const pathsShow = read('app/Views/paths/show.php');
const pathsController = read('app/Controllers/PathsController.php');
const courseShow = read('app/Views/courses/show.php');
const playerJs = read('assets/js/lesson-player.js');
const langAr = read('lang/ar.php');
const langEn = read('lang/en.php');
const css = read('assets/css/app.css');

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

section('1. Home discovery sections');

check('features and CTA are rendered from translations', /home\.features\.items/.test(home) && /home\.features\.title/.test(home) && /home\.cta\.title/.test(home) && /home\.cta\.primary/.test(home) && /home\.cta\.secondary/.test(home));
check('the CTA links the catalogue and the paths index', /url\('courses'\)/.test(home) && /url\('paths'\)/.test(home) && /home-cta-actions/.test(home));
check('features use the shared icon helper with a safe default', /icon\(\(string\) \(\$feature\['icon'\] \?\? 'spark'\)\)/.test(home));
check('the home view contains no hardcoded Arabic', !/[\u0600-\u06FF]/.test(home));
check('feature and CTA styles are theme-aware and static', /\.home-feature-card \{/.test(css) && /\.home-feature-icon \{/.test(css) && /\.home-cta-panel \{/.test(css) && !/\.home-feature-[a-z]+[^}]*transition:/.test(css));
check('features collapse on tablets and phones', /\.home-feature-grid \{\s*grid-template-columns: repeat\(2, minmax\(0, 1fr\)\);\s*\}/.test(css) && /\.home-feature-grid \{\s*grid-template-columns: 1fr;\s*\}/.test(css));

section('2. My Courses search and results');

check('the form degrades to a GET without JavaScript', /<form class="student-course-search" method="get"/.test(coursesView) && /student\/courses/.test(coursesView));
check('the input is labelled, capped and autocomplete-free', /for="student-course-q"/.test(coursesView) && /maxlength="100"/.test(coursesView) && /autocomplete="off"/.test(coursesView));
check('the filter state travels in a hidden field', /data-course-filter-input/.test(coursesView) && /name="filter"/.test(coursesView));
check('loading, error and retry live regions ship hidden', /data-course-loading aria-live="polite" hidden/.test(coursesView) && /data-course-error hidden/.test(coursesView) && /data-course-retry/.test(coursesView));
check('the results container points at the JSON endpoint', /data-course-results data-endpoint="<\?= e\(url\('student\/courses\/data'\)\) \?>"/.test(coursesView));
check('filters are real links with counts and pressed state', /data-course-filter=/.test(courseResults) && /student-filter-count/.test(courseResults) && /aria-pressed=/.test(courseResults));
check('pagination is a labelled nav with page links', /class="student-pagination" aria-label=/.test(courseResults) && /data-course-page/.test(courseResults) && /aria-current="page"/.test(courseResults));
check('the filtered-empty state keeps the clear action', /student-empty-compact/.test(courseResults) && /data-course-reset/.test(courseResults));

section('3. Search JavaScript');

check('the script only activates with a form and endpoint', /if \(!form \|\| !results\)/.test(coursesJs) && /endpoint === ''/.test(coursesJs));
check('requests are JSON, same-origin and cancellable', /'Accept': 'application\/json'/.test(coursesJs) && /'X-Requested-With': 'XMLHttpRequest'/.test(coursesJs) && /credentials: 'same-origin'/.test(coursesJs) && /AbortController/.test(coursesJs));
check('typing is debounced and submit is intercepted', /addEventListener\('input'/.test(coursesJs) && /window\.setTimeout\(/.test(coursesJs) && /400/.test(coursesJs) && /addEventListener\('submit'/.test(coursesJs) && /event\.preventDefault\(\)/.test(coursesJs));
check('the payload is validated before replacing the DOM', /payload\.ok !== true/.test(coursesJs) && /typeof payload\.data\.html !== 'string'/.test(coursesJs) && /results\.innerHTML = payload\.data\.html/.test(coursesJs));
check('URL state pushes on actions and replaces on typing', /history\.pushState/.test(coursesJs) && /history\.replaceState/.test(coursesJs) && /addEventListener\('popstate'/.test(coursesJs));
check('aborted requests never show an error', /error\.name === 'AbortError'/.test(coursesJs));
check('filter clicks keep keyboard focus on the active chip', /focusActiveFilter/.test(coursesJs) && /\.focus\(\{ preventScroll: true \}\)/.test(coursesJs));
check('failed loads leave a visible retry path', /showError\(true\)/.test(coursesJs) && /addEventListener\('click'/.test(coursesJs) && /load\(currentPage, false, false\)/.test(coursesJs));

section('4. Path ownership');

check('the path hero shows an owned summary only when something is owned', /if \(\$ownedCount > 0\)/.test(pathsShow) && /paths\.owned_summary/.test(pathsShow));
check('owned courses carry a badge and a progress bar', /paths\.owned_badge/.test(pathsShow) && /paths\.owned_progress/.test(pathsShow) && /role="progressbar"/.test(pathsShow));
check('the progress label shows the real course status as sent by the server', /path-step-progress-label/.test(pathsShow) && /\$course\['status_label'\]/.test(pathsShow) && /paths\.owned_progress/.test(pathsShow));
check('the CTA label is chosen from real ownership', /paths\.continue_path/.test(pathsController) && /paths\.start_path/.test(pathsController));
check('ownership is decoration over enrolments, never a write', !/enroll\(/.test(pathsController) && !/INSERT INTO nv_course_enrollments/.test(pathsController));
check('guests resolve no ownership', /Auth::id\(\)/.test(pathsController) && /userId > 0/.test(pathsController));
check('unknown ownership failures fall back to no decoration', /catch \(Throwable/.test(pathsController) && /paths\.ownership_failed|StudentLearning::courses/.test(pathsController));

section('5. Related courses');

check('the controller fetches related courses defensively', /CourseCatalog::related/.test(read('app/Controllers/CourseController.php')) && /courses\.related_failed/.test(read('app/Controllers/CourseController.php')));
check('the course page renders a related section with lazy covers', /course-related-grid/.test(courseShow) && /course_public\.related_title/.test(courseShow) && /course-related-cover/.test(courseShow) && /loading="lazy" decoding="async"/.test(courseShow));
check('related covers are decorative and links stay keyboard reachable', /class="course-related-cover" href="<\?= e\(\$item\['url'\]\) \?>" tabindex="-1" aria-hidden="true"/.test(courseShow) && /class="course-related-title"><a href=/.test(courseShow));
check('related styles use theme variables and no motion', /\.course-related \{/.test(css) && /\.course-related-card \{/.test(css) && !/\.course-related-[a-z]+[^}]*transition:/.test(css));

section('6. End-of-video resume');

check('a finished video saves position 0 and forgets the last position', /addEventListener\('ended'/.test(playerJs) && /lastKnown = 0/.test(playerJs) && /savePosition\(0, false\)/.test(playerJs));
check('pause never rewrites the end position after ended', /addEventListener\('pause'[\s\S]{0,200}video\.ended/.test(playerJs));
check('the YouTube and legacy bridges reset the same way', (playerJs.match(/lastKnown = 0;\s*\n\s*savePosition\(0, false\);/g) || []).length >= 3);
check('resume never seeks into the final second', /resumeTarget < video\.duration - 1/.test(playerJs));

section('7. Translations and direction');

check('feature and CTA blocks exist in both languages', /'features' => \[/.test(langAr) && /'features' => \[/.test(langEn) && /'cta' => \[/.test(langAr) && /'cta' => \[/.test(langEn));
check('home feature items are arrays on both sides', /'items'\s+=> \[/.test(langAr) && /'items'\s+=> \[/.test(langEn));
check('no CDN references were introduced', ![home, coursesView, courseResults, pathsShow, courseShow, coursesJs, playerJs].some((source) => /https?:\/\/(fonts|cdn)\./i.test(source)));

console.log('----------------------------------------------------------------');
console.log('Result: ' + passed + ' passed, ' + failed + ' failed, ' + (passed + failed) + ' total');

process.exit(failed === 0 ? 0 : 1);
