#!/usr/bin/env node
'use strict';

/**
 * Phase 5 — static regression checks for the educational homepage, catalogue
 * filters and the category admin screen.
 * Run: node tests/phase5-ui.js
 */

const fs = require('fs');
const path = require('path');

const base = path.resolve(__dirname, '..');
const read = function (relative) {
    return fs.readFileSync(path.join(base, relative), 'utf8');
};

const home = read('app/Views/site/home.php');
const card = read('app/Views/courses/_card.php');
const catalog = read('app/Views/courses/index.php');
const grid = read('app/Views/courses/_catalog_grid.php');
const catalogJs = read('assets/js/courses-catalog.js');
const categoryView = read('app/Views/admin/course-categories/index.php');
const categoryJs = read('assets/js/admin-categories.js');
const courseView = read('app/Views/admin/courses/index.php');
const courseJs = read('assets/js/admin-courses.js');
const layout = read('app/Views/layouts/app.php');
const nav = read('app/Views/admin/partials/nav.php');
const css = read('assets/css/app.css');
const homeCss = css.slice(css.indexOf('.home-hero {'));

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

section('1. Homepage structure and copy');

check('hero search posts to the public catalogue', /method="get" action="<\?= e\(url\('courses'\)\) \?>"/.test(home));
check('homepage labels come from translations', /home\.education\.title_1/.test(home) && /home\.stats\.label/.test(home) && /home\.rails\.all/.test(home) && /home\.empty\.title/.test(home));
check('all four rails are mapped and guarded', ['featured', 'newest', 'views', 'free'].every((mode) => home.includes("'" + mode + "'")) && /isset\(\$railMeta\[\$mode\]\)/.test(home));
check('the view tolerates missing catalogue data', /\$categories\s+= is_array\(/.test(home) && /\$hasCourses\s+= \(bool\)/.test(home));
check('categories and cards escape dynamic values', /e\(\$category\['title'\]\)/.test(home) && /e\(\$category\['slug'\]\)/.test(home) && /e\(\$item\['title'\]\)/.test(card));
check('rail arrows follow the reading direction', /icon\('arrow-left', 'btn-icon'\)/.test(home) && /icon\('chevron-left', 'home-category-arrow'\)/.test(home));
check('homepage cards reuse price, chips and view labels', /price_display/.test(card) && /categories/.test(card) && /views_label/.test(card));

section('2. Catalogue filter wiring');

check('the filter form exposes all six fields', ['q', 'category', 'level', 'price', 'duration', 'sort'].every((name) => new RegExp('name="' + name + '"').test(catalog)));
check('selected filter values are re-rendered by PHP', /\$query\['category'\] === \$category\['slug'\] \? ' selected'/.test(catalog) && /\$query\['sort'\] === \$sort\['value'\] \? ' selected'/.test(catalog));
check('the JS shares one field list with the server form', /var fields = \['q', 'level', 'category', 'price', 'duration', 'sort'\]/.test(catalogJs));
check('filter selects reload page 1 immediately', /change/.test(catalogJs) && /load\(1, true\)/.test(catalogJs));
check('search is debounced', /400/.test(catalogJs) && /setTimeout/.test(catalogJs));
check('reset clears every filter', /fields\.forEach/.test(catalogJs) && /\.value = ''/.test(catalogJs));
check('URL state is synchronised and restored', /pushState/.test(catalogJs) && /popstate/.test(catalogJs) && /URLSearchParams/.test(catalogJs));
check('the grid keeps category chips, durations and pagination links', /course-chip/.test(grid) && /total_time/.test(grid) && /\$pageUrl/.test(grid));

section('3. Category admin screen');

check('the view root carries endpoint, base URL and manage flag', /data-endpoint="<\?= e\(url\('admin\/course-categories\/data'\)\) \?>"/.test(categoryView) && /data-base-url=/.test(categoryView) && /data-can-manage=/.test(categoryView));
check('every JS label has a matching data attribute', /data-label-delete-confirm=/.test(categoryView) && /data-label-uncertain=/.test(categoryView) && /data-label-create-submit=/.test(categoryView) && /data-label-edit-submit=/.test(categoryView));
check('the form ships per-field error slots', (categoryView.match(/data-error-for="/g) || []).length >= 5 && !/data-error-for="(?:title|description)_en"/.test(categoryView));
check('the JS posts FormData with the CSRF header', /new FormData\(form\)/.test(categoryJs) && /'X-CSRF-Token': token/.test(categoryJs));
check('validation errors land on the matching fields', /showFieldErrors/.test(categoryJs) && /data-error-for="' \+ name \+ '"/.test(categoryJs));
check('an uncertain write refetches instead of retrying', /catch\(function \(error\)[\s\S]{0,220}refetch\(\)/.test(categoryJs) && !/setTimeout\(function \(\) \{\s*fetch\(/.test(categoryJs));
check('delete asks for confirmation first', /window\.confirm\(labelDeleteConfirm\)/.test(categoryJs));
check('rows are rebuilt with textContent only', /td\.textContent = text/.test(categoryJs) && categoryJs.indexOf('innerHTML') === -1 && categoryJs.indexOf('localStorage') === -1);
check('the course form offers featured and multi-category controls', /name="is_featured"/.test(courseView) && /name="category_ids\[\]"/.test(courseView) && /setMulti\('category_ids'/.test(courseJs));
check('the categories script loads only on its page', /page-admin-categories/.test(layout) && /admin-categories\.js/.test(layout));
check('the admin nav links to the category screen', /admin\/course-categories/.test(nav) && /admin\.nav\.categories/.test(nav));

section('4. Responsive, motionless static layout');

check('home search collapses and the category grid narrows', /@media \(max-width: 860px\)[\s\S]{0,400}home-search/.test(homeCss) && /@media \(max-width: 480px\)[\s\S]{0,400}home-category-grid/.test(homeCss));
check('the homepage adds no animation or hover lift', !/\banimation\b|\btransition:|(?<!text-)\btransform:/.test(homeCss));
check('category chips only change colour on hover', /\.course-chip:hover \{\s*color:/.test(css));
check('no remote font or CDN reference was added', !/https?:\/\/(fonts|cdn)\./i.test(home + card + categoryView));

console.log('----------------------------------------------------------------');
console.log('Result: ' + passed + ' passed, ' + failed + ' failed, ' + (passed + failed) + ' total');

process.exit(failed === 0 ? 0 : 1);
