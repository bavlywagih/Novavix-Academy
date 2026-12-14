#!/usr/bin/env node
'use strict';

/**
 * Phase 9 — static regression checks for paid courses, checkout, manual
 * payment orders, private receipts, the student order pages, admin review,
 * manual payment method administration and the Phase 9 stylesheet.
 *
 * Run: node tests/phase9-ui.js
 */

const fs = require('fs');
const path = require('path');

const base = path.resolve(__dirname, '..');
const read = function (relative) {
    return fs.readFileSync(path.join(base, relative), 'utf8');
};

const routes      = read('app/routes.php');
const checkout    = read('app/Views/student/checkout.php');
const orderView   = read('app/Views/student/order.php');
const ordersView  = read('app/Views/student/orders.php');
const studentNav  = read('app/Views/student/_nav.php');
const dashboard   = read('app/Views/student/dashboard.php');
const courseView  = read('app/Views/courses/show.php');
const adminOrders = read('app/Views/admin/orders/index.php');
const adminMethods = read('app/Views/admin/orders/methods.php');
const adminNav    = read('app/Views/admin/partials/nav.php');
const studentJs   = read('assets/js/student-orders.js');
const adminJs     = read('assets/js/admin-orders.js');
const methodsJs   = read('assets/js/admin-payment-methods.js');
const layout      = read('app/Views/layouts/app.php');
const css         = read('assets/css/app.css');
const langAr      = read('lang/ar.php');
const migration   = read('database/migrations/012_orders_payments.sql');
const orderService = read('app/Services/OrderService.php');
const pricing     = read('app/Services/CoursePricing.php');
const proofStorage = read('app/Services/PaymentProofStorage.php');
const methodsService = read('app/Services/PaymentMethodsService.php');
const providerRegistry = read('app/Services/Payments/PaymentProviderRegistry.php');
const studentController = read('app/Controllers/StudentController.php');
const adminController = read('app/Controllers/AdminOrdersController.php');
const methodsController = read('app/Controllers/AdminPaymentMethodsController.php');
const mediaController = read('app/Controllers/CourseMediaController.php');
const config = read('config/config.php');

const phase9Css = css.slice(css.indexOf('Phase 9 — Paid courses'));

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

section('1. Routes and access guards');

check('student checkout and orders require a session', /\$router->get\('\/student\/checkout\/\{slug\}', 'StudentController@checkout', \[\$auth\]\)/.test(routes) && /\$router->get\('\/student\/orders', 'StudentController@orders', \[\$auth\]\)/.test(routes) && /\$router->get\('\/student\/orders\/\{id\}', 'StudentController@orderShow', \[\$auth\]\)/.test(routes));
check('student order writes require CSRF', /\$router->post\('\/student\/orders', 'StudentController@createOrder', \[\$auth, \$csrf\]\)/.test(routes) && /\$router->post\('\/student\/orders\/\{id\}\/proof', 'StudentController@submitProof', \[\$auth, \$csrf\]\)/.test(routes) && /\$router->post\('\/student\/orders\/\{id\}\/cancel', 'StudentController@cancelOrder', \[\$auth, \$csrf\]\)/.test(routes));
check('admin order reads need orders.review and writes use the CSRF API gate', /admin\/orders'[\s\S]{0,200}new Permission\('orders\.review'\)/.test(routes) && /admin\/orders\/data'[\s\S]{0,120}AdminApiGate\(\['admin\.access', 'orders\.review'\]\)/.test(routes) && /admin\/orders\/\{id\}\/approve'[\s\S]{0,120}AdminApiWriteGate\(\['admin\.access', 'orders\.review'\]\)/.test(routes));
check('admin payment methods need settings.manage and CSRF writes', /admin\/payment-methods'[\s\S]{0,200}new Permission\('settings\.manage'\)/.test(routes) && /admin\/payment-methods\/\{id\}\/toggle'[\s\S]{0,120}AdminApiWriteGate\(\['admin\.access', 'settings\.manage'\]\)/.test(routes));
check('the private receipt route is public with per-file authorization', /\$router->get\('\/media\/order-proof\/\{id\}', 'CourseMediaController@orderProof'\)/.test(routes));

section('2. Checkout page');

check('the checkout form posts to the order route with a CSRF token', /id="student-checkout-form"/.test(checkout) && /method="post"/.test(checkout) && /name="_token"/.test(checkout) && /data-endpoint="<\?= e\(url\('student\/orders'\)\) \?>"/.test(checkout));
check('the summary shows price, discount and the final amount', /checkout-totals/.test(checkout) && /checkout-total-row/.test(checkout) && /student\.checkout\.discount/.test(checkout) && /student\.checkout\.total/.test(checkout) && /discount_active/.test(checkout));
check('manual methods render radios with instructions and receiving details', /checkout-method/.test(checkout) && /name="payment_method_id"/.test(checkout) && /instructions/.test(checkout) && /details/.test(checkout));
check('an unsellable course is explained instead of showing a fake pay button', /available/.test(checkout) && /student\.checkout\.unavailable/.test(checkout));

section('3. Student order page');

check('the order root carries endpoints, status labels and the CSRF token', /id="student-order"/.test(orderView) && /data-proof-endpoint=/.test(orderView) && /data-cancel-endpoint=/.test(orderView) && /data-label-uncertain=/.test(orderView) && /name="_token"/.test(orderView));
check('the status badge and order number are rendered', /order-status-badge tone-/.test(orderView) && /order-summary-number/.test(orderView) && /data-order-status-badge/.test(orderView));
check('the payment card shows instructions and receiving details', /order-payment-card/.test(orderView) && /student\.orders\.payment_details/.test(orderView) && /nl2br/.test(orderView));
check('the proof form is multipart and only offered when allowed', /enctype="multipart\/form-data"/.test(orderView) && /can_submit_proof/.test(orderView) && /accept="application\/pdf,image\/jpeg,image\/png,image\/webp"/.test(orderView));
check('cancellation uses a modal dialog, not window.confirm', /id="student-order-cancel-dialog"/.test(orderView) && /<dialog/.test(orderView) && !/window\.confirm/.test(studentJs));
check('the rejection reason is shown to the student', /order-rejection/.test(orderView) && /student\.orders\.rejection_title/.test(orderView));

section('4. Student orders list and dashboard');

check('the list shows numbers, course, method, amount, status and actions', /student-order-card/.test(ordersView) && /student-order-card-id/.test(ordersView) && /student-order-amount/.test(ordersView) && /student\.orders\.amount/.test(ordersView));
check('status filter chips are generated from the lifecycle', /student-orders-filters/.test(ordersView) && /filter_all/.test(ordersView));
check('the student navigation contains the orders tab', /url\('student\/orders'\)/.test(studentNav) && /student\.nav\.orders/.test(studentNav));
check('the dashboard exposes the order summary', /student-orders-summary/.test(dashboard) && /\$ordersSummary/.test(dashboard) && /student\.orders\.summary\.paid/.test(dashboard));
check('the course page offers checkout for a paid course', /buy_now/.test(courseView) && /student\/checkout\//.test(courseView));

section('5. Student browser behaviour');

check('checkout submits over AJAX and redirects without reloading the form page', /X-Requested-With/.test(studentJs) && /payload\.data\.redirect/.test(studentJs) && /window\.location\.href/.test(studentJs));
check('the proof upload updates the list in place', /student-proof-list/.test(studentJs) && /proofList\.appendChild/.test(studentJs) && /labelProofPending/.test(studentJs) && /appendProof/.test(studentJs));
check('cancel confirmation opens a dialog and posts the token', /showModal/.test(studentJs) && /data-order-cancel-confirm/.test(studentJs) && /append\('_token'/.test(studentJs));
check('an uncertain response is labelled and never auto-retried', /labelUncertain/.test(studentJs) && !/setTimeout\([^)]*retry/i.test(studentJs));

section('6. Admin order review');

check('the admin list root has the data endpoint and a CSRF token', /id="admin-orders"/.test(adminOrders) && /data-endpoint/.test(adminOrders) && /id="admin-orders-csrf"/.test(adminOrders));
check('filters cover search, status, method and date sort', /id="admin-orders-q"/.test(adminOrders) && /id="admin-orders-status"/.test(adminOrders) && /id="admin-orders-method"/.test(adminOrders) && /id="admin-orders-sort"/.test(adminOrders));
check('the summary shows totals, review and approved money', /admin-order-stat/.test(adminOrders) && /amount_paid/.test(adminOrders) && /amount_review/.test(adminOrders));
check('rows expose details, approve, reject and cancel actions', /order-details/.test(adminOrders) && /order-approve-open/.test(adminOrders) && /order-reject-open/.test(adminOrders) && /order-cancel-open/.test(adminOrders));
check('dialogs exist for detail, approve, reject and cancel', /admin-order-detail/.test(adminOrders) && /admin-order-approve/.test(adminOrders) && /admin-order-reject/.test(adminOrders) && /admin-order-cancel/.test(adminOrders));
check('the admin JS sends the CSRF token and an AJAX header', /append\('_token'/.test(adminJs) && /X-Requested-With/.test(adminJs));
check('reject requires a reason before posting', /data-label-reason-required/.test(adminJs) && /reason\.length < 3/.test(adminJs) && /admin-order-reason/.test(adminOrders));
check('the admin navigation contains orders and payment methods', /admin\/orders/.test(adminNav) && /admin\/payment-methods/.test(adminNav));

section('7. Manual payment method administration');

check('the methods screen lists name, slug, status, order and actions', /admin-payment-methods-rows/.test(adminMethods) && /admin-payment-method-slug/.test(methodsJs) && /data-method-status/.test(methodsJs) && /data-label-activate/.test(methodsJs) && /data-label-deactivate/.test(methodsJs));
check('the provider note states manual only, no gateway credentials', /provider_note/.test(adminMethods) && /admin\.payment_methods\.provider_note/.test(adminMethods));
check('the client sends explicit active values and CSRF', /append\('is_active'/.test(methodsJs) && /append\('_token'/.test(methodsJs) && /X-Requested-With/.test(methodsJs));
check('422 field errors are rendered inline', /error\.fields/.test(methodsJs) && /showErrors/.test(methodsJs) && /data-error-for/.test(methodsJs) && /class="field-error"/.test(adminMethods));

section('8. Pricing and money rules');

check('a discount is only effective inside its window', /strtotime\(\$starts\) <= \$now/.test(pricing) && /strtotime\(\$ends \. ' 23:59:59'\) >= \$now/.test(pricing));
check('a paid course without a price is never sellable', /price_missing/.test(pricing) && /\(float\) \$amount <= 0/.test(pricing));
check('checkout snapshots price, discount and amount on the order row', /\$amount\s*=\s*\$baseAmount/.test(orderService) && /\$price\s*=\s*\(string\)\s*\$pricing\['price'\]/.test(orderService) && /\$discount\s*=\s*\$pricing\['discount_active'\]/.test(orderService));
check('order numbers are retried on a unique collision', /for \(\$attempt = 0; \$attempt < 3/.test(orderService) && /isDuplicateKey/.test(orderService));
check('there is exactly one open order per student and course', /open_key/.test(migration) && /GENERATED ALWAYS AS/.test(migration) && /uq_course_orders_open/.test(migration));

section('9. Lifecycle and transactional review');

check('all seven lifecycle states exist', ['pending_payment', 'payment_submitted', 'under_review', 'paid', 'rejected', 'cancelled', 'refunded'].every(function (state) {
    return orderService.indexOf("'" + state + "'") !== -1;
}));
check('approval runs inside a transaction with row locks', /function approve/.test(orderService) && /Database::transaction/.test(orderService) && /FOR UPDATE/.test(orderService));
check('approval records an audited paid event and an enrollment', /ORDER_APPROVED/.test(orderService) && /insertEnrollment|enroll/.test(orderService) && /AdminAudit::record/.test(orderService));
check('a cancelled or paid order cannot be approved again', /already_paid/.test(orderService) && /invalid_state/.test(orderService));
check('the student actor is refused for every admin action', /student_actor|forbidden/.test(orderService) && /authorizeAdmin/.test(orderService));
check('the proof upload is refused outside pending or rejected', /invalid_state/.test(orderService) && /STATUS_REJECTED/.test(orderService));

section('10. Private receipts');

check('receipts live outside the web root with random names', /storage\/private\/uploads/.test(proofStorage) && /random_bytes\(16\)/.test(proofStorage));
check('only PDF, JPEG, PNG and WebP are accepted after a MIME check', /application\/pdf/.test(proofStorage) && /image\/jpeg/.test(proofStorage) && /image\/webp/.test(proofStorage) && /new \\finfo/.test(proofStorage));
check('serving re-checks the owner or an orders.review administrator', /proofForServing/.test(orderService) && /\$isAdmin|admin/.test(orderService));
check('receipt responses are private and not indexable', /no-store, private/.test(mediaController) && /X-Robots-Tag/.test(mediaController));

section('11. No fake provider or secret');

check('manual payments stay available while other providers must be configured', /PROVIDER_MANUAL = 'manual'/.test(methodsService) && /const MANUAL = 'manual'/.test(providerRegistry) && /PaymentProviderRegistry::isAvailable/.test(methodsService));
check('no external provider name is offered as working', !/['"](fawry|paymob|stripe)['"]/i.test(methodsService + methodsController) && !/fawry|paymob|stripe/i.test(adminMethods + methodsJs));
check('no key, token or bank number is hardcoded in the flow', !/api[_-]?key|secret[_-]?key|sk_live|wallet_number\s*=\s*'[^']+'/i.test(methodsService + orderService + studentController));
check('methods are administrator-configurable', /name_ar/.test(migration) && /instructions_ar/.test(migration) && /details_ar/.test(migration));

section('12. Schema, styles and languages');

check('012 creates orders, payments, proofs, events and methods once', ['nv_course_orders', 'nv_order_payments', 'nv_payment_proofs', 'nv_order_events', 'nv_payment_methods'].every(function (table) {
    return (migration.match(new RegExp('CREATE TABLE IF NOT EXISTS ' + table, 'g')) || []).length === 1;
}));
check('orders carry indexes for status, user, course and review', /idx_course_orders_status/.test(migration) && /idx_course_orders_user/.test(migration) && /idx_course_orders_course/.test(migration));
check('the Phase 9 stylesheet block exists with narrow breakpoints', phase9Css.length > 1000 && /@media \(max-width: 390px\)/.test(phase9Css) && /@media \(max-width: 720px\)/.test(phase9Css) && /@media \(max-width: 1024px\)/.test(phase9Css));
check('the checkout and order layouts collapse to one column', /\.checkout-layout/.test(phase9Css) && /\.order-detail-layout/.test(phase9Css) && /grid-template-columns: minmax\(0, 1fr\)/.test(phase9Css));
check('status tones exist for every lifecycle state', ['pending_payment', 'payment_submitted', 'under_review', 'paid', 'rejected', 'cancelled', 'refunded'].every(function (state) {
    return phase9Css.indexOf('tone-' + state) !== -1;
}));
check('the phase 9 scripts are registered per page in the layout', /student-orders\.js/.test(layout) && /admin-orders\.js/.test(layout) && /admin-payment-methods\.js/.test(layout));
check('Arabic defines the Phase 9 keys', ['payment_title', 'proof_upload', 'provider_note', 'pending_payment', 'amount_mismatch'].every(function (key) {
    return langAr.indexOf("'" + key + "' =>") !== -1;
}));
check('the project version stays 0.7.0', /'version'\s*=>\s*'0\.7\.0'/.test(config));

console.log('----------------------------------------------------------------');
console.log((passed + failed) + ' checks: ' + passed + ' passed, ' + failed + ' failed');
process.exit(failed === 0 ? 0 : 1);
