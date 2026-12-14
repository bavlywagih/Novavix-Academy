#!/usr/bin/env node
'use strict';

/**
 * Phase 8 — static regression checks for certificates: routes and guards,
 * student list, printable sheet, public verification, admin management, the
 * admin client behaviour and print/responsive CSS.
 *
 * Run: node tests/phase8-ui.js
 */

const fs = require('fs');
const path = require('path');

const base = path.resolve(__dirname, '..');
const read = function (relative) {
    return fs.readFileSync(path.join(base, relative), 'utf8');
};

const routes = read('app/routes.php');
const studentView = read('app/Views/student/certificates.php');
const studentNav = read('app/Views/student/_nav.php');
const sheet = read('app/Views/certificates/_sheet.php');
const show = read('app/Views/certificates/show.php');
const verify = read('app/Views/certificates/verify.php');
const certLayout = read('app/Views/layouts/certificate.php');
const certJs = read('assets/js/certificates.js');
const adminView = read('app/Views/admin/certificates/index.php');
const adminNav = read('app/Views/admin/partials/nav.php');
const adminJs = read('assets/js/admin-certificates.js');
const adminController = read('app/Controllers/AdminCertificatesController.php');
const service = read('app/Services/CertificateService.php');
const layout = read('app/Views/layouts/app.php');
const css = read('assets/css/app.css');
const certCss = read('assets/css/certificate.css');
const langAr = read('lang/ar.php');
const migration = read('database/migrations/011_certificates.sql');

const phase8Css = css.slice(css.indexOf('Phase 8 — Certificates'));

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

section('1. Routes and guards');

check('student certificate routes require authentication', /get\('\/student\/certificates', 'CertificateController@index', \[\$auth\]\)/.test(routes) && /get\('\/student\/certificates\/\{id\}', 'CertificateController@show', \[\$auth\]\)/.test(routes));
check('public verification has no login middleware', /get\('\/verify\/\{code\}', 'CertificateController@verify'\)/.test(routes));
check('the admin HTML page needs admin role, admin.access and courses.view', /admin\/certificates'[\s\S]{0,300}new Permission\('admin\.access'\)[\s\S]{0,200}new Permission\('courses\.view'\)/.test(routes));
check('the admin API reads use AdminApiGate with courses.view', /admin\/certificates\/data'[\s\S]{0,160}AdminApiGate\(\['admin\.access', 'courses\.view'\]\)/.test(routes));
check('revocation uses AdminApiWriteGate with courses.manage', /admin\/certificates\/\{id\}\/revoke'[\s\S]{0,160}AdminApiWriteGate\(\['admin\.access', 'courses\.manage'\]\)/.test(routes));
check('the admin data route is registered before the {id} route', routes.indexOf("'/admin/certificates/data'") < routes.indexOf("'/admin/certificates/{id}/data'"));

section('2. Student certificates page');

check('the page lists owned certificates with a course title and status badge', /student-certificate-grid/.test(studentView) && /student-certificate-course/.test(studentView) && /badge-nv <\?= \$valid \? 'ok' : 'warn' \?>/.test(studentView));
check('each valid card links to the sheet and to print in a new tab', /student\.certificates\.view/.test(studentView) && /student\.certificates\.print/.test(studentView) && /target="_blank"/.test(studentView) && /rel="noopener noreferrer"/.test(studentView));
check('the number and issue date are shown with LTR isolation', /dir="ltr"/.test(studentView) && /issued_label/.test(studentView));
check('the empty state is friendly and offers an explore CTA', /student-certificates-empty/.test(studentView) && /student\.certificates\.empty_title/.test(studentView) && /student\.certificates\.empty_lead/.test(studentView) && /student\.certificates\.explore/.test(studentView));
check('revoked certificates show a note instead of actions', /student\.certificates\.revoked_note/.test(studentView) && /is-revoked/.test(studentView));
check('the fourth tab is wired in the shared student navigation', /'certificates' => \['url' => url\('student\/certificates'\), 'icon' => 'award'/.test(studentNav));

section('3. Printable sheet');

check('the sheet renders the academy logo, title and student name', /nv_logo_mark/.test(sheet) && /certificate\.sheet\.title/.test(sheet) && /certificate-name/.test(sheet) && /\$certificate\['student_name'\]/.test(sheet));
check('the sheet shows course, instructor, issue date, number and signature', /certificate\.sheet\.completed/.test(sheet) && /certificate\.sheet\.instructor/.test(sheet) && /issued_label/.test(sheet) && /certificate\.sheet\.number/.test(sheet) && /certificate\.sheet\.signature_role/.test(sheet));
check('the sheet points to public verification through a hidden-data QR only', /verification_url/.test(sheet) && /data-certificate-qr="<\?= e\(\$verify\) \?>"/.test(sheet) && /certificate\.sheet\.qr_alt/.test(sheet) && !/href="<\?= e\(\$verify\) \?>"/.test(sheet) && !/certificate-verify/.test(sheet));
check('the printable sheet is reachable by the random verification code, not a sequential id', /get\('\/verify\/\{code\}\/print', 'CertificateController@printable'\)/.test(routes) && /function printable/.test(read('app/Controllers/CertificateController.php')));
check('the sheet is rendered through a standalone layout', /Response::view\('certificates\.show'/.test(read('app/Controllers/CertificateController.php')) && /, 200, 'layouts\.certificate'\)/.test(read('app/Controllers/CertificateController.php')));
check('the certificate layout omits the site header, footer and Bootstrap', !/partials\/header/.test(certLayout) && !/partials\/footer/.test(certLayout) && !/bootstrap/.test(certLayout));
check('the certificate layout loads only fonts, certificate CSS and the print script', /assets\/css\/certificate\.css/.test(certLayout) && /assets\/js\/certificates\.js/.test(certLayout));
check('the QR generator is vendored locally, never a CDN', /assets\/js\/vendor\/qrcode\.min\.js/.test(certLayout) && !/cdn|unpkg|jsdelivr|googleapis/i.test(certLayout));
check('the QR is generated client-side and its tooltip URL is removed', /data-certificate-qr/.test(certJs) && /removeAttribute\('title'\)/.test(certJs) && /QRCode\.CorrectLevel/.test(certJs));
check('the certificate CSS sizes the QR for screen and print', /\.certificate-qr-box/.test(certCss) && /\.certificate-qr-caption/.test(certCss) && /\.certificate-qr \{[\s\S]{0,120}24mm/.test(certCss));
check('the layout is noindex and has a print toolbar and hint', /noindex, nofollow/.test(certLayout) && /data-certificate-print/.test(certLayout) && /certificate\.view\.print_hint/.test(certLayout));
check('print mode is driven by ?print=1 on the body', /data-auto-print="1"/.test(certLayout) && /printMode/.test(certLayout));
check('the print script waits for fonts then prints once', /document\.fonts\.ready/.test(certJs) && /window\.print\(\)/.test(certJs) && /data-certificate-print/.test(certJs));

section('4. Public verification');

check('the valid branch exposes student, course, date, number and academy only', /certificate\.verify\.student/.test(verify) && /certificate\.verify\.course/.test(verify) && /certificate\.verify\.issued/.test(verify) && /certificate\.verify\.number/.test(verify) && /certificate\.verify\.academy/.test(verify));
check('invalid and revoked codes share one generic message with no data', /certificate\.verify\.invalid_title/.test(verify) && /certificate\.verify\.invalid_lead/.test(verify) && !/email|phone|revocation_reason/.test(verify));
check('the verify view never prints a verification code or certificate id', !/verification_code/.test(verify) && !/certificate\['id'\]/.test(verify));

section('5. Admin management');

check('the admin page exposes the data endpoint, base URL and CSRF token', /data-endpoint="<\?= e\(url\('admin\/certificates\/data'\)\) \?>"/.test(adminView) && /data-base-url=/.test(adminView) && /id="admin-certificates-csrf"/.test(adminView));
check('filters cover search and status with a clear action', /id="admin-certificates-q"/.test(adminView) && /id="admin-certificates-status"/.test(adminView) && /id="admin-certificates-clear"/.test(adminView));
check('rows carry certificate number, student, course, issued, status and actions', /admin-certificate-number/.test(adminView) && /admin-certificate-student/.test(adminView) && /admin\.certificates\.columns\.course/.test(adminView) && /admin\.certificates\.columns\.issued/.test(adminView) && /admin\.certificates\.columns\.status/.test(adminView) && /admin\.certificates\.columns\.actions/.test(adminView));
check('row markup carries data-label values for the mobile card layout', /data-label="<\?= e\(__\('admin\.certificates\.columns\.number'\)\) \?>"/.test(adminView));
check('revoke is offered only for valid certificates when the admin can manage', /if \(\$canRevoke && \$valid\):/.test(adminView) && /data-action="certificate-revoke-open"/.test(adminView));
check('the details dialog has loading, feedback and every field', /data-detail-loading/.test(adminView) && /data-detail-feedback/.test(adminView) && /data-detail="number"/.test(adminView) && /data-detail="student"/.test(adminView) && /data-detail="email"/.test(adminView) && /data-detail="course"/.test(adminView) && /data-detail="status"/.test(adminView));
check('the revoke dialog requires a reason with min/max bounds and a submit guard', /id="admin-certificate-reason"/.test(adminView) && /MIN_REASON_LENGTH/.test(adminView) && /MAX_REASON_LENGTH/.test(adminView) && /data-revoke-submit/.test(adminView));
check('the nav places certificates between courses and paths behind the course view gate', adminNav.indexOf('admin/certificates') !== -1 && adminNav.indexOf('admin/certificates') < adminNav.indexOf('admin/learning-paths') && /\$canViewCourses/.test(adminNav));
check('the layout loads admin-certificates.js only on the certificates page', /page-admin-certificates[\s\S]{0,160}admin-certificates\.js/.test(layout));
check('the controller maps forbidden, stale, already revoked, missing and validation reasons', /forbidden_manage/.test(adminController) && /stale_session/.test(adminController) && /already_revoked/.test(adminController) && /not_found/.test(adminController) && /validation/.test(adminController));
check('the read APIs send private no-store and noindex headers', /no-store, private/.test(adminController) && /noindex, nofollow/.test(adminController));

section('6. Admin JavaScript behaviour');

check('search is debounced and syncs to the URL state', /setTimeout\(function \(\) \{/.test(adminJs) && /history\.pushState/.test(adminJs) && /history\.replaceState/.test(adminJs) && /popstate/.test(adminJs));
check('requests are aborted when superseded and parsed safely', /currentXhr\.abort\(\)/.test(adminJs) && /JSON\.parse\(xhr\.responseText\)/.test(adminJs) && /xhr\.onerror/.test(adminJs));
check('rows are built with textContent, never innerHTML', /createElement/.test(adminJs) && /textContent/.test(adminJs) && adminJs.indexOf('innerHTML') === -1);
check('the detail dialog fetches its own JSON and fills the fields', /\/data'/.test(adminJs) && /data-detail="/.test(adminJs) && /detailDialog\.showModal/.test(adminJs));
check('revocation blocks a double submit and shows a sub-state label', /revokeBusy/.test(adminJs) && /revokeSubmit\.disabled = busy/.test(adminJs) && /labelSubmitting/.test(adminJs));
check('the reason is validated before sending', /reason\.length < 3/.test(adminJs) && /labelRequired/.test(adminJs));
check('uncertain results reload the list and never auto-resend', /labelUncertain/.test(adminJs) && /load\(state\.page\)/.test(adminJs) && !/\.then\(function[\s\S]{0,400}revokeForm\.action[\s\S]{0,200}method: 'POST'/.test(adminJs.slice(adminJs.indexOf('.catch('))));
check('a successful revoke closes the dialog, flashes and refreshes', /closeDialog\(revokeDialog\)/.test(adminJs) && /showFlash\(labelRevoked/.test(adminJs));
check('dialog close buttons are wired for both modals', /certificate-detail-close/.test(adminJs) && /certificate-revoke-close/.test(adminJs));

section('7. Print and responsive CSS');

check('the certificate prints as A4 landscape on one page', /@page\s*\{[\s\S]{0,80}size:\s*A4 landscape/.test(certCss) && /height:\s*210mm/.test(certCss) && /width:\s*297mm/.test(certCss));
check('the toolbar and hint are hidden in print', /\.certificate-toolbar,[\s\S]{0,60}\.certificate-hint[\s\S]{0,40}display:\s*none/.test(certCss));
check('official colours are forced in print', /print-color-adjust:\s*exact/.test(certCss) && /-webkit-print-color-adjust:\s*exact/.test(certCss));
check('the sheet palette is self-contained and does not use the dark theme', /--cert-paper:/.test(certCss) && /#fbf7ee/.test(certCss) && !/data-bs-theme|var\(--nv-/.test(certCss));
check('the sheet stacks on narrow screens', /@media \(max-width: 760px\)/.test(certCss) && /\.certificate-foot,[\s\S]{0,80}grid-template-columns:\s*1fr/.test(certCss) && /\.certificate-qr \{[\s\S]{0,60}width:\s*104px/.test(certCss));
check('the student grid, verify card and admin table have responsive styles', /\.student-certificate-grid/.test(phase8Css) && /\.certificate-verify-card/.test(phase8Css) && /\.admin-certificate-detail-grid/.test(phase8Css));
check('the four student tabs switch to a 2x2 grid at 390px', /@media \(max-width: 390px\)[\s\S]{0,400}grid-template-columns: repeat\(2, minmax\(0, 1fr\)\)/.test(phase8Css));
check('motion is minimal: no infinite animations in Phase 8 CSS', !/@keyframes/.test(phase8Css) && !/animation:\s*[^;]*infinite/.test(phase8Css));
check('RTL LTR values stay aligned with their labels', /\[dir="rtl"\] \.student-certificate-meta dd\[dir="ltr"\]/.test(phase8Css) && /\[dir="rtl"\] \.certificate-verify-details dd\[dir="ltr"\]/.test(phase8Css) && /\[dir="rtl"\] \.certificate-meta strong\[dir="ltr"\]/.test(certCss));

section('8. Migration and service contract');

check('migration 011 creates nv_certificates with unique student+course, number and code', /CREATE TABLE IF NOT EXISTS nv_certificates/.test(migration) && /UNIQUE KEY uq_certificates_user_course \(user_id, course_id\)/.test(migration) && /UNIQUE KEY uq_certificates_number/.test(migration) && /UNIQUE KEY uq_certificates_code/.test(migration));
check('the verification code column is 48 characters (24 random bytes)', /verification_code\s+CHAR\(48\)/.test(migration));
check('foreign keys cascade from users and courses', /FOREIGN KEY \(user_id\) REFERENCES nv_users \(id\)[\s\S]{0,60}ON DELETE CASCADE/.test(migration) && /FOREIGN KEY \(course_id\) REFERENCES nv_courses \(id\)[\s\S]{0,60}ON DELETE CASCADE/.test(migration));
check('the service refuses to run inside an existing transaction', /inTransaction\(\)/.test(service) && /issueLocked/.test(service));
check('issuance locks the enrollment row before checking eligibility', /LIMIT 1 FOR UPDATE/.test(service) && /not_enrolled/.test(service) && /not_published/.test(service) && /incomplete/.test(service));
check('codes are 24 random bytes and numbers are year-based', /random_bytes\(24\)/.test(service) && /'NV-' \. date\('Y'\)/.test(service));
check('duplicate keys are handled by re-reading the existing certificate', /getCode\(\) !== '23000'/.test(service) && /'already' => true/.test(service));
check('revocation writes an audit row inside the transaction', /AdminAudit::CERTIFICATE_REVOKED/.test(service) && /AdminAudit::record\(/.test(service));
check('the public verify result has no e-mail or phone fields', !/student_email|phone/.test(service.slice(service.indexOf('public static function verify'), service.indexOf('public static function adminPaginate'))));

section('9. Translations');

check('Arabic defines the certificate keys', langAr.indexOf("'certificates' => [") !== -1 && langAr.indexOf("'certificate' => [") !== -1);
check('the admin and student navigation labels exist', /'certificates' => 'الشهادات'/.test(langAr) && /'certificates' => 'شهاداتي'/.test(langAr));
check('the printable sheet strings exist in Arabic', /'شهادة إتمام'/.test(langAr) && /'presented'/.test(langAr));
check('the revoke dialog strings exist in Arabic', /'reason'\s*=>\s*'سبب الإلغاء'/.test(langAr));

console.log('----------------------------------------------------------------');
console.log((passed + failed) + ' checks: ' + passed + ' passed, ' + failed + ' failed');
process.exit(failed === 0 ? 0 : 1);
