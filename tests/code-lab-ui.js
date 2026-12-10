#!/usr/bin/env node
'use strict';

/**
 * Phase 13 — static UI and safety checks for the Novavix Code Lab.
 *
 * Verifies the workspace markup, run-support wiring, preview isolation,
 * vendored editor assets, responsive CSS, bilingual strings and the absence
 * of any server-side code execution.
 *
 * Run: node tests/code-lab-ui.js
 */

const fs = require('fs');
const path = require('path');

const base = path.resolve(__dirname, '..');
const read = (relative) => fs.readFileSync(path.join(base, relative), 'utf8');

const view = read('app/Views/code-lab/index.php');
const js = read('assets/js/code-lab.js');
const css = read('assets/css/code-lab.css');
const layout = read('app/Views/layouts/app.php');
const controller = read('app/Controllers/CodeLabController.php');
const service = read('app/Services/CodeLab.php');
const sql = read('app/Services/CodeLabSql.php');
const langAr = read('lang/ar.php');
const langEn = read('lang/en.php');
const nav = read('app/Views/student/_nav.php');
const dashboard = read('app/Views/student/dashboard.php');
const studentController = read('app/Controllers/StudentController.php');
const routes = read('app/routes.php');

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

section('1. Routes and access');

check('every Code Lab route is authenticated', /'\/code-lab[^']*', 'CodeLabController@/.test(routes) && !/'\/code-lab[^']*', 'CodeLabController@[a-zA-Z]+',\s*\[\s*\]/.test(routes));
check('writes are POST-only and CSRF protected', /\$router->post\('\/code-lab\/projects', 'CodeLabController@createProject', \[\$auth, \$csrf\]\)/.test(routes) && /\$router->post\('\/code-lab\/files\/\{id\}', 'CodeLabController@saveFile', \[\$auth, \$csrf\]\)/.test(routes) && /\$router->post\('\/code-lab\/sql\/execute', 'CodeLabController@sqlExecute', \[\$auth, \$csrf\]\)/.test(routes));
check('no route accepts a user id', !/code-lab[^']*\{userId\}/.test(routes));

section('2. Workspace markup');

check('root carries the endpoint and both data islands', /data-code-lab/.test(view) && /data-endpoint="<\?= e\(url\('code-lab'\)\) \?>"/.test(view) && /data-languages=/.test(view) && /data-templates=/.test(view));
check('editor and result panes are side by side with a sidebar', /code-lab-workspace/.test(view) && /code-lab-sidebar/.test(view) && /code-lab-editor-pane/.test(view) && /code-lab-result-pane/.test(view));
check('mobile editor/result tabs are real buttons', /data-action="tab-editor"/.test(view) && /data-action="tab-result"/.test(view) && /code-lab-tabs/.test(view));
check('the preview iframe is sandboxed without same-origin', /sandbox="allow-scripts"/.test(view) && !/allow-same-origin/.test(view));
check('the editor ships a textarea fallback', /data-lab-fallback/.test(view) && /<textarea/.test(view));
check('save state, copy and run controls exist', /data-lab-save-state/.test(view) && /data-action="copy"/.test(view) && /data-action="run"/.test(view) && /data-run-label/.test(view));
check('all four dialogs are in-page dialog elements', (view.match(/data-dialog="(project|rename|file|confirm)"/g) || []).length === 4 && /<dialog/.test(view));
check('the CSRF token is delivered once to the script', /id="code-lab-csrf"/.test(view));
check('no hardcoded Arabic in the English-facing view', !/[\u0600-\u06FF]/.test(view));

section('3. Run support is honest');

check('languages declare preview, sql or no run', /'run' => 'preview'/.test(service) && /'run' => 'sql'/.test(service) && /'run' => 'none'/.test(service));
check('PHP is editing-only with an explicit reason', /php_reason/.test(langEn) && /php_reason/.test(langAr) && /editing_only/.test(langEn));
check('SQL unavailable state has its own copy', /sql_unavailable_title/.test(langEn) && /sql_unavailable_title/.test(langAr));
check('the view renders support labels from the language map', /support_label/.test(controller) && /data-languages/.test(view));
check('the script never invents a run result', !/mock|fake|simulate|dummy result/i.test(js));

section('4. Preview isolation');

check('the preview response sets its own CSP', /previewCsp/.test(controller) && /default-src 'none'/.test(controller) && /connect-src 'none'/.test(controller) && /frame-ancestors 'self'/.test(controller));
check('inline script is allowed because the student code must run', /script-src 'unsafe-inline'/.test(controller) && !/nonce-/.test(controller));
check('the iframe is recreated with a fragment URL, never srcdoc', /createElement\('iframe'\)/.test(js) && /setAttribute\('sandbox', 'allow-scripts'\)/.test(js) && /\/preview#/.test(js) && !/srcdoc/.test(js));
check('messages from the preview are checked against the frame window', /event\.source !== state\.frame\.contentWindow/.test(js));
check('the preview shell disables referrers and indexing', /no-referrer/.test(controller) && /X-Robots-Tag/.test(controller));

section('5. Client script safety');

check('requests are same-origin JSON with CSRF and XHR headers', /'X-CSRF-Token'/.test(js) && /'X-Requested-With': 'XMLHttpRequest'/.test(js) && /credentials: 'same-origin'/.test(js) && /'Accept': 'application\/json'/.test(js));
check('dynamic DOM is built with createElement and textContent', /createElement\(/.test(js) && /textContent =/.test(js));
check('student and server data never go through innerHTML', !/innerHTML/.test(js) && !/insertAdjacentHTML/.test(js));
check('no eval or dynamic function construction', !/\beval\s*\(/.test(js) && !/new Function/.test(js));
check('autosave is debounced and can be forced', /setTimeout\(/.test(js) && /saveNow/.test(js) && /900/.test(js));
check('keyboard shortcuts are guarded', /event\.ctrlKey \|\| event\.metaKey/.test(js) && /toLowerCase\(\) === 's'/.test(js) && /event\.key === 'Enter'/.test(js));
check('a session error is surfaced, not swallowed', /text\.session/.test(js) && /response\.status === 401/.test(js));

section('6. Server safety');

check('no PHP execution primitives exist in the Code Lab', !/\beval\s*\(/.test(service) && !/\bassert\s*\(/.test(service) && !/\b(shell_exec|system|passthru|popen|proc_open)\s*\(/.test(service) && !/(?<!->)\bexec\s*\(/.test(service) && !/\beval\s*\(/.test(sql) && !/\b(shell_exec|system|passthru|popen|proc_open)\s*\(/.test(sql) && !/(?<!->)\bexec\s*\(/.test(sql) && !/\beval\s*\(/.test(controller) && !/\b(shell_exec|system|passthru|popen|proc_open)\s*\(/.test(controller) && !/(?<!->)\bexec\s*\(/.test(controller));
check('student code is never included from disk', !/\b(include|require)(_once)?\s*\(?\s*\$/.test(service) && !/\b(include|require)(_once)?\s*\(?\s*\$/.test(controller));
check('the service never writes uploaded/student code to files', !/file_put_contents|fwrite|move_uploaded_file/.test(service));
check('the SQL playground refuses the academy database', /db\.lab_name/.test(sql) && /=== \$main/.test(sql) || /\$name === \$main/.test(sql));
check('only five statement types are parsed', /case 'SELECT'/.test(sql) && /case 'INSERT'/.test(sql) && /case 'UPDATE'/.test(sql) && /case 'DELETE'/.test(sql) && /case 'CREATE'/.test(sql) && !/case 'DROP'/.test(sql) && !/case 'GRANT'/.test(sql));
check('table names are rewritten to the user prefix', /u' \. \$userId \. '_'/.test(sql) || /'u' \. \$this->userId \. '_'/.test(sql));

section('7. Assets and layout');

check('CodeMirror is vendored, not loaded from a CDN', !/cdn\.|unpkg|jsdelivr|cdnjs/.test(layout) && /assets\/vendor\/codemirror\/codemirror\.min\.js/.test(layout));
check('code-lab assets load only on the Code Lab page', /page-code-lab/.test(layout) && /assets\/css\/code-lab\.css/.test(layout) && /assets\/js\/code-lab\.js/.test(layout));
check('the workspace grid collapses at 991px and 575px', /@media \(max-width: 991px\)/.test(css) && /@media \(max-width: 575px\)/.test(css) && /grid-template-columns: 232px/.test(css));
check('sidebar and panes stop floating on phones', /is-showing-editor/.test(css) && /is-showing-result/.test(css) && /code-lab-tabs/.test(css));

const requiredVendor = [
    'assets/vendor/codemirror/codemirror.min.js',
    'assets/vendor/codemirror/codemirror.min.css',
    'assets/vendor/codemirror/mode/htmlmixed/htmlmixed.min.js',
    'assets/vendor/codemirror/mode/sql/sql.min.js',
    'assets/vendor/codemirror/addon/search/search.min.js',
    'assets/vendor/codemirror/addon/fold/foldgutter.min.js',
];

check(
    'required editor files exist on disk',
    requiredVendor.every((file) => fs.existsSync(path.join(base, file))),
    requiredVendor.length + ' files'
);

section('8. Student integration');

check('the student navigation links the Code Lab', /code_lab'  => \['url' => url\('code-lab'\)/.test(nav) && /student\.nav\.code_lab/.test(nav));
check('the dashboard receives a Code Lab summary', /CodeLab::summary\(\(int\) \$user\['id'\]\)/.test(studentController) && /'codeLab'/.test(studentController));
check('the dashboard renders the summary card', /code_lab\.dashboard\.title/.test(dashboard) && /code_lab\.dashboard\.open/.test(dashboard) && /\(int\) \$codeLab\['projects'\]/.test(dashboard));

section('9. Bilingual copy');

const keys = ['php_reason', 'sql_reason', 'sql_unavailable_title', 'run_supported', 'editing_only', 'unavailable'];
check('both locales define the support strings', keys.every((key) => langAr.includes("'" + key + "'") && langEn.includes("'" + key + "'")));
check('Arabic copy exists for the dashboard card', /'dashboard' => \[/.test(langAr) && /مساحة خاصة/.test(langAr));
check('student nav has the Code Lab label in both locales', /'code_lab'\s+=>\s+'Code Lab'/.test(langAr) && /'code_lab'\s+=>\s+'Code Lab'/.test(langEn));

console.log('----------------------------------------------------------------');
console.log('Result: ' + passed + ' passed, ' + failed + ' failed, ' + (passed + failed) + ' total');

process.exitCode = failed === 0 ? 0 : 1;
