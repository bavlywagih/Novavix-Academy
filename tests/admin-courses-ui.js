#!/usr/bin/env node
'use strict';

/**
 * Phase 4 — Step 3: static regression checks for three UI/CSP fixes.
 * Run: node tests/admin-courses-ui.js
 *
 * 1. The "add course" button lives in the page header, outside #admin-courses,
 *    so the click handler must be delegated at document level.
 * 2. Course covers are served from the local /media/course/{id}/cover route and
 *    the CSP only allows same-origin images (no remote hosts).
 * 3. The list counter must not reprocess :to inside :total (proven behaviourally
 *    in tests/admin-course-content.php; asserted statically here).
 */

const fs = require('fs');
const path = require('path');

const base = path.resolve(__dirname, '..');
const read = function (relative) {
    return fs.readFileSync(path.join(base, relative), 'utf8');
};

const view = read('app/Views/admin/courses/index.php');
const js = read('assets/js/admin-courses.js');
const bootstrap = read('app/bootstrap.php');
const lang = read('app/Core/Lang.php');
const service = read('app/Services/AdminCourses.php');
const media = read('app/Services/CourseMedia.php');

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

// ---------------------------------------------------- 1. create-button wiring

section('1. Add-course button delegation');

const buttonAt = view.indexOf('id="admin-course-create-open"');
const rootAt = view.indexOf('id="admin-courses"');

check('view renders the create button', buttonAt !== -1);
check('create button sits before (outside) the #admin-courses root', buttonAt !== -1 && rootAt !== -1 && buttonAt < rootAt);
check('view marks the button with data-action="open-create"', /data-action="open-create"/.test(view));

check(
    'JS delegates clicks at document level',
    js.indexOf("document.addEventListener('click'") !== -1,
    'document listener present'
);
check(
    'delegation resolves [data-action="open-create"]',
    /closest\('\[data-action="open-create"\]'\)/.test(js)
);
check(
    'root element no longer binds open-create directly',
    !/root\.addEventListener\([^)]*open-create/.test(js) && !/root\.querySelector\('\[data-action="open-create"\]'\)/.test(js),
    'no #admin-courses-scoped handler'
);

// ------------------------------------------------- 2. CSP + local cover images

section('2. CSP-safe local covers');

const imgSrc = (bootstrap.match(/img-src ([^;]+);/) || [null, ''])[1];
check('CSP declares img-src', imgSrc !== '');
check('img-src allows same-origin assets', imgSrc.indexOf("'self'") !== -1, imgSrc.trim());
check('img-src allows data:/blob: previews', /data:/.test(imgSrc) && /blob:/.test(imgSrc));
check('img-src lists no remote http(s) host', !/https?:\/\//.test(imgSrc), imgSrc.trim());

const mediaSrc = (bootstrap.match(/media-src ([^;]+);/) || [null, ''])[1];
check('media-src allows same-origin media', mediaSrc.indexOf("'self'") !== -1, mediaSrc.trim());

check(
    'coverUrl points at the private media route with a cache-buster',
    /url\('media\/course\/' \. \$courseId \. '\/cover'\)/.test(media) && /\?v=/.test(media)
);
check(
    'coverUrl returns nothing without a valid stored path',
    /isCoverPath\(\$path\)/.test(media)
);
check(
    'course rows expose cover_url instead of raw image_url',
    /'cover_url'\s*=>\s*CourseMedia::coverUrl/.test(service)
);
check(
    'admin list renders the local cover_url',
    /cover_url/.test(js) && !/https?:\/\//.test((js.match(/cover_url[^\n]*/) || [''])[0]),
    'JS uses cover_url only'
);
check(
    'admin view uploads the cover as a local file input',
    /type="file"[\s\S]{0,200}name="cover"/.test(view) || /name="cover"[\s\S]{0,200}type="file"/.test(view)
);

// ------------------------------------------------------------ 3. counter fix

section('3. List counter placeholder fix');

check(
    'Lang renders placeholders with strtr (one pass, no nested replacement)',
    /strtr\(\$line, \$replace\)/.test(lang) || /strtr\(/.test(lang),
    'strtr present'
);
check(
    'the controller passes from/to/total in the placeholder map',
    /'from'\s*=>/.test(read('app/Controllers/AdminCoursesController.php'))
        && /'to'\s*=>/.test(read('app/Controllers/AdminCoursesController.php'))
        && /'total'\s*=>/.test(read('app/Controllers/AdminCoursesController.php'))
);
check(
    'the summary string is rendered with from/to/total keys',
    /admin\.courses\.summary/.test(read('app/Controllers/AdminCoursesController.php')),
    'summary translation used'
);

console.log('----------------------------------------------------------------');
console.log('Result: ' + passed + ' passed, ' + failed + ' failed, ' + (passed + failed) + ' total');

process.exit(failed === 0 ? 0 : 1);
