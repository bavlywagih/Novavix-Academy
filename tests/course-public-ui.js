#!/usr/bin/env node
'use strict';

/**
 * Phase 4 — Step 4: static regression checks for the public catalogue UI.
 * Run: node tests/course-public-ui.js
 */

const fs = require('fs');
const path = require('path');

const base = path.resolve(__dirname, '..');
const read = function (relative) {
    return fs.readFileSync(path.join(base, relative), 'utf8');
};

const index = read('app/Views/courses/index.php');
const grid = read('app/Views/courses/_catalog_grid.php');
const show = read('app/Views/courses/show.php');
const player = read('app/Views/courses/player.php')
    + '\n' + read('app/Views/courses/_player_media.php');
const youtube = read('app/Services/YouTube.php');
const js = read('assets/js/courses-catalog.js');
const css = read('assets/css/app.css');
const publicCss = css.slice(css.indexOf('/* Public course catalogue */'));
const layout = read('app/Views/layouts/app.php');
const header = read('app/Views/partials/header.php');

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

section('1. Catalogue AJAX wiring');

check('results root exposes the data endpoint', /data-endpoint="<\?= e\(url\('courses\/data'\)\) \?>"/.test(index));
check('loading element is server-labelled and hidden initially', /data-catalog-loading hidden/.test(index) && /course_catalog\.loading/.test(index));
check('error element has a retry control', /data-catalog-error hidden/.test(index) && /data-catalog-retry/.test(index));
check('JS prevents the plain form submit', /form\.addEventListener\('submit'/.test(js) && /event\.preventDefault\(\)/.test(js));
check('JS aborts the previous request', /new AbortController\(\)/.test(js) && /controller\.abort\(\)/.test(js));
check('JS handles loading, error and empty HTML from PHP', /setBusy\(true\)/.test(js) && /showError\(true\)/.test(js) && /payload\.data\.html/.test(js));
check('JS keeps URL state in sync and handles back/forward', /pushState/.test(js) && /popstate/.test(js));
check('JS contains no hard-coded Arabic or English interface copy', !/[\u0600-\u06FF]/.test(js) && !/\bLoading\b|\bcould not\b|\bSearch\b|\bCourses\b/.test(js));

section('2. Server-rendered strings and safety');

check('catalogue labels come from translations', /course_catalog\.title/.test(index) && /course_catalog\.search_label/.test(grid) === false && /course_catalog\.search_label/.test(index));
check('cards escape every dynamic value', /e\(\$item\['title'\]\)/.test(grid) && /e\(\$item\['summary'\]\)/.test(grid) && /e\(\$item\['url'\]\)/.test(grid));
check('empty states distinguish filtered and unfiltered results', /empty_all_title/.test(grid) && /empty_title/.test(grid));
check('pagination arrows follow the reading direction', /\$prevIcon = 'chevron-right'/.test(grid) && /\$nextIcon = 'chevron-left'/.test(grid));
check('navbar links to the public catalogue for guests', /url\('courses'\)/.test(header) && /nav\.courses/.test(header));
check('layout emits og:image only when provided', /og:image/.test(layout) && /ogImage !== ''/.test(layout));

section('3. Course page and player');

check('course page localizes lesson and section titles', /\$section\['title'\]/.test(show) && /\$lesson\['title'\]/.test(show));
check('paid lessons render a lock icon and no content', /course-lesson-lock/.test(show) && /selected\['locked'\]/.test(show));
check('free lesson exposes a start control', /course_public\.start/.test(show) && /watch_url/.test(show));
check('player embeds only the validated URL', /media\['embed_url'\]/.test(player) && /youtube-nocookie/.test(youtube) && /data-embed="<\?= e\(\(string\) \(\$nv\['embed'\]/.test(player) && /data-nv-iframe/.test(player));
check('player renders local media through the media route', /course_public\.files/.test(player) && /file\['url'\]/.test(player) && !/storage\//.test(player));
check('player navigation is direction-aware', /\$prevIcon = 'chevron-right'/.test(player) && /\$nextIcon = 'chevron-left'/.test(player) && /previous_lesson/.test(player));
check('structured data is JSON encoded with HTML-safe flags', /JSON_HEX_TAG/.test(show) && /application\/ld\+json/.test(show));

section('4. Responsive static layout');

check('catalogue collapses filters and cards below 768px', /@media \(max-width: 767\.98px\)[\s\S]*catalog-filters[\s\S]*grid-template-columns: 1fr/.test(css));
check('390px tweaks exist for card and filter padding', /@media \(max-width: 390px\)/.test(css));
check('no hover lift or decorative animation was added', !/translateY\(-?\d/.test(publicCss) && !/@keyframes/.test(publicCss));

console.log('----------------------------------------------------------------');
console.log('Result: ' + passed + ' passed, ' + failed + ' failed, ' + (passed + failed) + ' total');

process.exit(failed === 0 ? 0 : 1);
