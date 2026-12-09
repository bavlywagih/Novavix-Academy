#!/usr/bin/env node
'use strict';

/**
 * Phase 6 — static regression checks for learning paths: the public catalogue,
 * the path detail roadmap, the admin list, the course manager and the
 * direction-aware/responsive wiring.
 * Run: node tests/phase6-ui.js
 */

const fs = require('fs');
const path = require('path');

const base = path.resolve(__dirname, '..');
const read = function (relative) {
    return fs.readFileSync(path.join(base, relative), 'utf8');
};

const home = read('app/Views/site/home.php');
const index = read('app/Views/paths/index.php');
const card = read('app/Views/paths/_card.php');
const grid = read('app/Views/paths/_grid.php');
const detail = read('app/Views/paths/show.php');
const catalogJs = read('assets/js/paths-catalog.js');
const adminIndex = read('app/Views/admin/learning-paths/index.php');
const adminCourses = read('app/Views/admin/learning-paths/courses.php');
const adminJs = read('assets/js/admin-paths.js');
const coursesJs = read('assets/js/admin-path-courses.js');
const pathsController = read('app/Controllers/PathsController.php');
const layout = read('app/Views/layouts/app.php');
const header = read('app/Views/partials/header.php');
const adminNav = read('app/Views/admin/partials/nav.php');
const langAr = read('lang/ar.php');
const langEn = read('lang/en.php');
const css = read('assets/css/app.css');
const pathsCss = css.slice(css.indexOf('.paths-filter-form {'));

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
    const start = pathsCss.indexOf(marker);

    if (start === -1) {
        return '';
    }

    const next = pathsCss.indexOf('\n@media', start + marker.length);

    return pathsCss.slice(start, next === -1 ? pathsCss.length : next);
}

section('1. Public catalogue structure');

check('the hero copy comes from translations', /paths\.eyebrow/.test(index) && /paths\.title/.test(index) && /paths\.lead/.test(index));
check('the search form posts to the public catalogue', /method="get" action="<\?= e\(url\('paths'\)\) \?>"/.test(index) && /role="search"/.test(index));
check('the search length follows the service constant', /PathCatalog::MAX_SEARCH_LENGTH/.test(index) && /maxlength="<\?= \(int\) \\App\\Services\\PathCatalog::MAX_SEARCH_LENGTH \?>"/.test(index));
check('search has a visually hidden label and an off autocomplete', /for="paths-q"/.test(index) && /autocomplete="off"/.test(index) && /class="visually-hidden"/.test(index));
check('category, level and sort filters are all rendered', /name="category"/.test(index) && /name="level"/.test(index) && /name="sort"/.test(index) && /paths-filter-row/.test(index));
check('selected filters are re-rendered by PHP', /\$query\['category'\] === \$category\['slug'\] \? ' selected'/.test(index) && /\$query\['level'\] === \$level\['value'\] \? ' selected'/.test(index) && /\$query\['sort'\] === \$sort\['value'\] \? ' selected'/.test(index));
check('the category option count uses the paths_count key', /\$category\['paths_count'\]/.test(index) && !/courses_count/.test(index));
check('the results container carries the data endpoint and busy state', /data-paths-results/.test(index) && /data-endpoint="<\?= e\(url\('paths\/data'\)\) \?>"/.test(index) && /aria-busy="false"/.test(index));
check('loading, error and retry affordances exist', /data-paths-loading hidden/.test(index) && /data-paths-error hidden role="alert"/.test(index) && /data-paths-retry/.test(index));

section('2. Catalogue AJAX behaviour');

check('the JS shares the same four filter fields', /var fields = \['q', 'level', 'category', 'sort'\]/.test(catalogJs));
check('selects reload page one immediately', /addEventListener\('change'/.test(catalogJs) && /load\(1, true\)/.test(catalogJs));
check('search is debounced at 400ms', /window\.setTimeout/.test(catalogJs) && /400\)/.test(catalogJs));
check('stale responses are discarded by an abort controller', /new AbortController\(\)/.test(catalogJs) && /activeController !== controller/.test(catalogJs));
check('URL state is pushed and restored', /pushState/.test(catalogJs) && /addEventListener\('popstate'/.test(catalogJs) && /URLSearchParams/.test(catalogJs));
check('reset clears every field before reloading', /fields\.forEach/.test(catalogJs) && /\.value = ''/.test(catalogJs));
check('pagination clicks are intercepted in place', /data-paths-page/.test(catalogJs) && /\[data-paths-page\]/.test(catalogJs));
check('busy state toggles aria-busy and the loading line', /setAttribute\('aria-busy'/.test(catalogJs) && /loading\.hidden = !busy/.test(catalogJs));
check('the error state never replaces the results markup', /showError\(true\)/.test(catalogJs) && /results\.innerHTML = payload\.data\.html/.test(catalogJs));
check('the grid keeps empty, filtered-empty and pagination states', /paths-empty/.test(grid) && /paths\.empty_all_title/.test(grid) && /data-paths-page/.test(grid));
check('pagination arrows follow the reading direction', /is_rtl\(\) \? 'chevron-right' : 'chevron-left'/.test(grid) && /is_rtl\(\) \? 'chevron-left' : 'chevron-right'/.test(grid));
check('page links carry accessible labels and a current marker', /aria-label="<\?= e\(__\('paths\.page'/.test(grid) && /aria-current="page"/.test(grid));
check('the summary line is announced politely', /role="status"/.test(grid));

section('3. Path card');

check('the card exposes cover, level, category, title and summary', /path-card-cover/.test(card) && /path-card-level/.test(card) && /path-card-category/.test(card) && /path-card-title/.test(card) && /path-card-summary/.test(card));
check('the card meta shows course count and duration', /paths\.course_count/.test(card) && /duration_label/.test(card) && /path-meta-icon/.test(card));
check('the explore link arrow follows the reading direction', /is_rtl\(\) \? 'arrow-left' : 'arrow-up-right'/.test(card) && /path-card-arrow/.test(card));
check('every dynamic string is escaped', /e\(\$item\['title'\]\)/.test(card) && /e\(\$item\['summary'\]\)/.test(card) && /e\(\$item\['url'\]\)/.test(card) && /e\(\$item\['level_label'\]\)/.test(card));
check('cover images are lazy and sized', /loading="lazy"/.test(card) && /width="640" height="360"/.test(card));

section('4. Path detail roadmap');

check('the breadcrumb is labelled and points home and paths', /course-breadcrumb/.test(detail) && /aria-label="<\?= e\(__\('paths\.breadcrumb_label'\)\) \?>"/.test(detail) && /url\('paths'\)/.test(detail));
check('breadcrumb chevrons follow the reading direction', /is_rtl\(\) \? 'chevron-left' : 'chevron-right'/.test(detail));
check('the hero shows level, course count and duration facts', /paths\.level_label/.test(detail) && /paths\.courses_label/.test(detail) && /paths\.duration_label/.test(detail) && /path-facts/.test(detail));
check('the primary CTA starts the path and links back to all paths', /e\(\$startUrl\)/.test(detail) && /e\(\$startLabel\)/.test(detail) && /paths\.all_paths/.test(detail));
check('the description is escaped before nl2br', /nl2br\(e\(\$description\)\)/.test(detail));
check('the roadmap is an ordered list of numbered steps', /<ol class="path-roadmap">/.test(detail) && /path-step-marker/.test(detail) && /counter\(path-step, decimal-leading-zero\)/.test(pathsCss));
check('each step shows price, free state, lessons and duration', /continue_label/.test(detail) && /is_free/.test(detail) && /price_display/.test(detail) && /lessons_label/.test(detail) && /total_time/.test(detail));
check('step cover links are hidden from assistive tech but title links stay', /class="path-step-media" href="<\?= e\(\$course\['url'\]\) \?>" tabindex="-1" aria-hidden="true"/.test(detail) && /path-step-title[\s\S]{0,120}e\(\$course\['url'\]\)/.test(detail));
check('detail pages do not load the catalogue script', /'bodyClass'\s*=>\s*'page-path-detail'/.test(pathsController) && !/page-path-detail[\s\S]{0,200}page-paths/.test(layout));

section('5. Admin learning-path list');

check('the root carries endpoints, manage flag and labels', /id="admin-paths"/.test(adminIndex) && /data-endpoint="<\?= e\(url\('admin\/learning-paths\/data'\)\) \?>"/.test(adminIndex) && /data-detail-base=/.test(adminIndex) && /data-can-manage=/.test(adminIndex) && /data-label-uncertain=/.test(adminIndex));
check('a hidden CSRF token ships with the page', /id="admin-paths-csrf" name="_token" value="<\?= e\(csrf_token\(\)\) \?>"/.test(adminIndex));
check('the dialog is labelled and posts multipart', /<dialog class="admin-modal admin-path-dialog"/.test(adminIndex) && /aria-labelledby="admin-path-dialog-title"/.test(adminIndex) && /enctype="multipart\/form-data"/.test(adminIndex));
check('every field has an error slot', (adminIndex.match(/data-error-for="/g) || []).length >= 8);
check('status and level selects are present with server options', /name="status"/.test(adminIndex) && /name="level"/.test(adminIndex) && /foreach \(\$statuses as \$status\)/.test(adminIndex) && /foreach \(\$levels as \$level\)/.test(adminIndex));
check('the filters expose search, status and level', /name="q"/.test(adminIndex) && /id="admin-paths-status"/.test(adminIndex) && /id="admin-paths-level"/.test(adminIndex));
check('the results region is polite, busy-aware and retryable', /id="admin-paths-results" aria-busy="false" aria-live="polite"/.test(adminIndex) && /id="admin-paths-retry"/.test(adminIndex) && /admin-state-empty/.test(adminIndex));
check('the table has a caption and column scopes', /<caption class="visually-hidden">/.test(adminIndex) && /scope="col"/.test(adminIndex));
check('manage-only actions are hidden without permission', /if \(\$canManagePaths\):/.test(adminIndex) && /data-action="toggle-status"/.test(adminIndex));
check('the row template mirrors the table cells', /id="admin-paths-row-template"/.test(adminIndex) && /data-field="courses"/.test(adminIndex) && /data-field="status"/.test(adminIndex));
check('the admin JS posts FormData without jQuery processing it', /new FormData\(form\)/.test(adminJs) && /processData: false/.test(adminJs) && /contentType: false/.test(adminJs));
check('server field errors land on the matching inputs', /applyFieldErrors/.test(adminJs) && /data-error-for="/.test(adminJs));
check('an uncertain write re-reads the list instead of retrying', /isUncertainHttp\(status\)/.test(adminJs) && /after a success or an uncertain failure[\s\S]{0,120}load\(\)/.test(adminJs) && !/setTimeout\(function \(\) \{\s*fetch\(/.test(adminJs));
check('list rows are rebuilt with textContent only', /textContent = String\(item\.title/.test(adminJs) && adminJs.indexOf('innerHTML') === -1 && adminJs.indexOf('localStorage') === -1);

section('6. Course linking, picking and reordering');

check('the manager exposes data, add, order and remove endpoints', /data-data-url=/.test(adminCourses) && /data-add-url=/.test(adminCourses) && /data-order-url=/.test(adminCourses) && /data-remove-base=/.test(adminCourses));
check('the roadmap list is an ordered list with grips and steps', /<ol class="admin-path-roadmap" id="admin-path-linked"/.test(adminCourses) && /admin-roadmap-grip/.test(adminCourses) && /data-field="step"/.test(adminCourses));
check('rows are draggable and expose up/down buttons with labels', /draggable="true"/.test(adminCourses) && /data-action="up"/.test(adminCourses) && /data-action="down"/.test(adminCourses) && /aria-label="<\?= e\(__\('admin\.paths\.courses\.move_up'\)\) \?>"/.test(adminCourses));
check('removal is destructive and confirmed', /data-action="remove"/.test(adminCourses) && /window\.confirm\(labelRemoveConfirm\)/.test(coursesJs));
check('the picker dialog is labelled, searchable and live-counted', /id="admin-path-picker"/.test(adminCourses) && /picker_search/.test(adminCourses) && /id="admin-path-picker-count" aria-live="polite"/.test(adminCourses) && /type="checkbox"/.test(adminCourses));
check('picker and linked templates exist for AJAX updates', /id="admin-path-linked-template"/.test(adminCourses) && /id="admin-path-picker-template"/.test(adminCourses));
check('drag events persist the new order', /addEventListener\('dragstart'/.test(coursesJs) && /addEventListener\('dragover'/.test(coursesJs) && /addEventListener\('drop'/.test(coursesJs) && /function saveOrder\(\)/.test(coursesJs));
check('keyboard buttons move items without a mouse', /moveItem\(item, action === 'up' \? -1 : 1\)/.test(coursesJs));
check('mutations block while a save is in flight', /setMutationBusy\(true\)/.test(coursesJs) && /state\.mutationBusy/.test(coursesJs));
check('an uncertain mutation refreshes instead of retrying', /labelUncertain/.test(coursesJs) && /function refresh\(/.test(coursesJs) && coursesJs.indexOf('innerHTML') === -1);
check('the picker and roadmap text is set through textContent', /title\.textContent = String\(course\.title/.test(coursesJs) && /step\.textContent = String\(index \+ 1\)\.padStart\(2, '0'\)/.test(coursesJs));

section('7. Homepage section, navigation and script wiring');

check('the homepage guards its paths section behind data', /if \(\$paths !== \[\]\):/.test(home) && /\$paths\s+= \[\]/.test(read('app/Controllers/SiteController.php')) && /PathCatalog::home\(3\)/.test(read('app/Controllers/SiteController.php')));
check('the homepage section is labelled and links to all paths', /id="home-paths" aria-labelledby="home-paths-title"/.test(home) && /home\.paths\.all/.test(home) && /url\('paths'\)/.test(home));
check('the homepage reuses the shared path card', /View::render\('paths\._card'/.test(home));
check('the homepage arrow follows the reading direction', /is_rtl\(\) \? 'arrow-left' : 'arrow-up-right'/.test(home));
check('header and admin navigation link to paths', /url\('paths'\)/.test(header) && /nav\.paths/.test(header) && /admin\/learning-paths/.test(adminNav) && /admin\.nav\.paths/.test(adminNav));
check('each admin script loads only on its page', /page-admin-paths/.test(layout) && /admin-paths\.js/.test(layout) && /page-admin-path-courses/.test(layout) && /admin-path-courses\.js/.test(layout) && /page-paths/.test(layout) && /paths-catalog\.js/.test(layout));
check('public data and detail responses stay out of search indexes', /X-Robots-Tag', 'noindex, nofollow'/.test(pathsController) && /noindex, follow/.test(pathsController));

section('8. Responsive, RTL and theme adaptation');

check('the catalogue grid is fluid down to one column', /\.paths-grid \{\s*display: grid;\s*grid-template-columns: repeat\(auto-fill, minmax\(300px, 1fr\)\)/.test(pathsCss) && mediaBlock(640).includes('.paths-grid') && mediaBlock(640).includes('grid-template-columns: minmax(0, 1fr)'));
check('filters collapse from three columns to two then one', mediaBlock(768).includes('.paths-filter-row') && mediaBlock(640).includes('.paths-filter-row'));
check('the path hero and roadmap stack on narrow screens', mediaBlock(980).includes('.path-hero') && mediaBlock(768).includes('.path-step-card') && mediaBlock(640).includes('.path-step {'));
check('admin roadmap actions stay visible on phones', mediaBlock(640).includes('.admin-roadmap-actions') && mediaBlock(640).includes('grid-column: 1 / -1'));
check('the picker actions stack on phones', mediaBlock(640).includes('.admin-picker-actions .btn'));
check('small phones keep the search usable', mediaBlock(380).includes('.paths-search-bar input') && mediaBlock(380).includes('.path-facts'));
check('layout uses logical inset properties for RTL', /inset-inline-start/.test(pathsCss) && /padding-inline-start/.test(pathsCss));
check('cards only shift border and shadow on hover', /\.path-card:hover,[\s\S]{0,160}border-color: var\(--nv-border-strong\);[\s\S]{0,120}box-shadow: var\(--nv-card-shadow\)/.test(pathsCss) && !/\banimation\b|\btransition:|(?<!text-)\btransform:/.test(pathsCss));
check('translations exist in Arabic and English at parity', (langAr.match(/'paths' => \[/g) || []).length === 3 && (langEn.match(/'paths' => \[/g) || []).length === 3);
check('dark theme overrides exist for danger controls', /\[data-bs-theme="dark"\] \.admin-icon-btn\.is-danger/.test(pathsCss));
check('no fixed colours leak into the path views', ![index, card, grid, detail, adminIndex, adminCourses, home].some(function (view) {
    return /#[0-9a-f]{3,6}\b/i.test(view);
}));
check('no remote font or CDN reference was added', ![index, card, grid, detail, adminIndex, adminCourses, home, catalogJs, adminJs, coursesJs].some(function (source) {
    return /https?:\/\/(fonts|cdn)\./i.test(source);
}));

console.log('----------------------------------------------------------------');
console.log('Result: ' + passed + ' passed, ' + failed + ' failed, ' + (passed + failed) + ' total');

process.exit(failed === 0 ? 0 : 1);
