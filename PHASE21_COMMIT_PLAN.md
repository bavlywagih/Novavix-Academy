# Phase 21 — خطة الـCommits (جاهزة للتنفيذ، لم تُنفَّذ بعد)

> هذا المستند خطة فقط. لم يُنشأ أي Commit ولم يُنفَّذ أي Push أو Reset/Checkout/Stash/Clean.

## حالة Git المقاسة

- الفرع: `main`، وHEAD: `e78a041` (آخر Commit منشور).
- شجرة العمل: 197 ملفًا معدَّلًا + 68 ملفًا جديدًا + ملف واحد محذوف (`lang/en.php`) = **266 ملفًا** (يشمل `.gitignore`).
- الخطة تغطي **267 ملفًا**: الـ266 السابقة + مستند الخطة هذا.
- `storage/` و`uploads/` و`config.local.php` و`install.lock` مستثناة أصلًا بواسطة `.gitignore`.
- أُضيف في هذه الخطة سطر تجاهل واحد لِ‍`tests/storage/phase21-sweep-fixture.json` لأنه ملف حالة يُولَّد في كل تشغيل وسمة الفحص (لا يدخل أي Commit).

## ملاحظة مهمة عن ترتيب الـCommits

ملفات التوصيل المشتركة (`app/routes.php`، `lang/ar.php`، `config/config.php`، `app/Views/layouts/app.php`، `app/helpers.php`، `assets/css/app.css`) تخدم أكثر من ميزة، ولا يمكن تقسيمها دون كسر الشجرة في منتصف السلسلة. لذلك:

1. الـCommits من 1 إلى 8 تُرتَّب حسب الميزة، لكنها **لقطات مرحلية** وليست كل واحدة قابلة للتشغيل منفردة.
2. الـCommit 10 (wiring) هو الذي يجعل الشجرة كاملة الوظائف.
3. الشجرة النهائية بعد الـCommit 11 هي وحدها المُختبرة فعليًا: 62/62 حزمة PHP + 23/23 حزمة متصفح + Sweep بصري.
4. إن أردت سلسلة كل Commit فيها «أخضر» بالكامل، البديل الواقعي هو Commit واحد كبير أو دمج 4+10 معًا؛ أما التقسيم المرفق فهو الأمثل للمراجعة البشرية.

## ترتيب التنفيذ المقترح

| # | الرسالة | ملفات |
|---|---------|-------|
| 1 | `test: add Phase 5–21 regression suites, fixtures and parity harness` | 96 |
| 2 | `chore(db): add migrations 018–024` | 7 |
| 3 | `feat(core): block unintended CLI writes with RuntimeGuard` | 5 |
| 4 | `feat(commerce): subscriptions, coupons, payment methods and orders (Phase 18)` | 25 |
| 5 | `feat(learning): watch progress, certificates, Code Lab and YouTube (Phase 21)` | 30 |
| 6 | `feat(growth): capture purchase requests and admin follow-up` | 5 |
| 7 | `feat(reviews): ratings, instructor ratings and official replies` | 14 |
| 8 | `feat(upload): chunked background uploads and course content builder` | 7 |
| 9 | `feat(ui): Arabic RTL catalog, dashboards, icons and Phase 21 design` | 61 |
| 10 | `feat(wiring): routes, Arabic copy, config and RTL entry point (Phases 18–21)` | 8 |
| 11 | `docs: Phase 18–21 reports, progress and changelog` | 9 |

## Commit 1 — test: add Phase 5–21 regression suites, fixtures and parity harness

كل ملفات `tests/` (بما فيها ملف الفيديو الصغير `p21-progress-clip.webm` الذي يحتاجه فحص التقدّم). لا يحتوي أي سر أو بيانات تشغيل.

عدد الملفات: **96**

- `tests/admin-course-content.php`
- `tests/admin-courses.php`
- `tests/admin-js-uncertain.js`
- `tests/admin-services.php`
- `tests/admin-users.php`
- `tests/code-lab-ui.js`
- `tests/code-lab.php`
- `tests/content-blocks.php`
- `tests/course-public-ui.js`
- `tests/course-public.php`
- `tests/google-oauth.php`
- `tests/http-admin-course-content.php`
- `tests/http-admin-courses.php`
- `tests/http-admin-user-actions.php`
- `tests/http-admin-user-create.php`
- `tests/http-admin-user-detail.php`
- `tests/http-admin-users.php`
- `tests/http-auth.php`
- `tests/http-code-lab.php`
- `tests/http-oauth-log.php`
- `tests/http-phase12.php`
- `tests/http-phase14.php`
- `tests/http-phase17.php`
- `tests/http-phase21-certificates.php`
- `tests/http-phase21-leads.php`
- `tests/http-phase21-progress.php`
- `tests/http-phase21-ratings.php`
- `tests/http-phase21-replies.php`
- `tests/http-phase21.php`
- `tests/http-phase5.php`
- `tests/http-phase6.php`
- `tests/http-phase7.php`
- `tests/http-phase8.php`
- `tests/http-phase9.php`
- `tests/http-player-blocks.php`
- `tests/http-route-smoke.php`
- `tests/http-seo.php`
- `tests/phase12-student.php`
- `tests/phase12-ui.js`
- `tests/phase14-services.php`
- `tests/phase14-ui.js`
- `tests/phase15-browser.js`
- `tests/phase15-player.php`
- `tests/phase16-assignment-ui.js`
- `tests/phase16-assignments.php`
- `tests/phase16-media-library-ui.js`
- `tests/phase16-media-library.php`
- `tests/phase16-upload-ui.js`
- `tests/phase17-browser-fixture.php`
- `tests/phase17-browser.js`
- `tests/phase17-insights.php`
- `tests/phase18-browser-fixture.php`
- `tests/phase18-browser.js`
- `tests/phase18-commerce.php`
- `tests/phase18-coupon-preview.php`
- `tests/phase19-arabic-only.php`
- `tests/phase21-browser-fixture.php`
- `tests/phase21-browser.js`
- `tests/phase21-certificates-ui.js`
- `tests/phase21-certificates.php`
- `tests/phase21-leads-fixture.php`
- `tests/phase21-leads-ui.js`
- `tests/phase21-leads.php`
- `tests/phase21-progress-fixture.php`
- `tests/phase21-progress-ui.js`
- `tests/phase21-progress.php`
- `tests/phase21-ratings-fixture.php`
- `tests/phase21-ratings-ui.js`
- `tests/phase21-ratings.php`
- `tests/phase21-replies-fixture.php`
- `tests/phase21-replies-ui.js`
- `tests/phase21-replies.php`
- `tests/phase21-sweep-fixture.php`
- `tests/phase21-sweep-ui.js`
- `tests/phase21.php`
- `tests/phase5-catalog.php`
- `tests/phase5-ui.js`
- `tests/phase6-paths.php`
- `tests/phase6-ui.js`
- `tests/phase7-student.php`
- `tests/phase7-ui.js`
- `tests/phase8-certificates.php`
- `tests/phase8-ui.js`
- `tests/phase9-orders.php`
- `tests/phase9-ui.js`
- `tests/run.php`
- `tests/runtime-guard.php`
- `tests/runtime-parity.php`
- `tests/storage/p21-progress-clip.webm`
- `tests/support/browser-session.js`
- `tests/support/capture-visual.js`
- `tests/support/phase15-hardening-fixtures.php`
- `tests/support/phase16-assignment-fixtures.php`
- `tests/support/phase16-upload-fixtures.php`
- `tests/support/seed-visual-fixtures.php`
- `tests/youtube.php`

## Commit 2 — chore(db): add migrations 018–024

سبع ملفات SQL إضافية فقط (CREATE.)، مطبَّقة على قاعدة التشغيل حتى 024 بعد موافقة ونسخة احتياطية مُتحقَّق منها.

عدد الملفات: **7**

- `database/migrations/018_commerce_subscriptions.sql`
- `database/migrations/019_certificate_eligibility.sql`
- `database/migrations/020_lesson_watch_progress.sql`
- `database/migrations/021_purchase_requests.sql`
- `database/migrations/022_instructor_ratings.sql`
- `database/migrations/023_lesson_media_key.sql`
- `database/migrations/024_review_replies.sql`

## Commit 3 — feat(core): block unintended CLI writes with RuntimeGuard

`Database::execute()/transaction()` يمرّان عبر الحارس قبل الاتصال، و`bin/migrate.php` يطبع الهدف ويتطلب `--yes` لغير قاعدة الاختبار.

عدد الملفات: **5**

- `.gitignore`
- `app/Core/Database.php`
- `app/Core/RuntimeGuard.php`
- `bin/create-admin.php`
- `bin/migrate.php`

## Commit 4 — feat(commerce): subscriptions, coupons, payment methods and orders (Phase 18)

Phase 18 كاملة: الدفع (Fawry/Mock)، الكوبونات، طرق الدفع، الطلبات والاشتراكات.

عدد الملفات: **25**

- `app/Controllers/AdminCommerceController.php`
- `app/Controllers/AdminCouponsController.php`
- `app/Controllers/AdminPaymentMethodsController.php`
- `app/Controllers/PaymentCallbackController.php`
- `app/Services/AdminCommerce.php`
- `app/Services/CouponService.php`
- `app/Services/CoursePricing.php`
- `app/Services/Diagnostics.php`
- `app/Services/OrderService.php`
- `app/Services/PaymentMethodsService.php`
- `app/Services/Payments/FawryPaymentProvider.php`
- `app/Services/Payments/MockPaymentProvider.php`
- `app/Services/Payments/PaymentProvider.php`
- `app/Services/Payments/PaymentProviderRegistry.php`
- `app/Views/admin/commerce/index.php`
- `app/Views/admin/coupons/index.php`
- `app/Views/admin/orders/index.php`
- `app/Views/admin/orders/methods.php`
- `app/Views/student/checkout.php`
- `app/Views/student/order.php`
- `app/Views/student/orders.php`
- `assets/js/admin-coupons.js`
- `assets/js/admin-orders.js`
- `assets/js/admin-payment-methods.js`
- `assets/js/student-orders.js`

## Commit 5 — feat(learning): watch progress, certificates, Code Lab and YouTube (Phase 21)

محرك التعلّم: تقدّم المشاهدة لكل مقطع (`media_key`)، الأهلية والشهادات، Code Lab، مشغّل YouTube.

عدد الملفات: **30**

- `app/Controllers/AdminCertificatesController.php`
- `app/Controllers/CertificateController.php`
- `app/Controllers/CodeLabController.php`
- `app/Controllers/StudentController.php`
- `app/Services/Analytics.php`
- `app/Services/CertificateService.php`
- `app/Services/CourseMedia.php`
- `app/Services/LearningInsights.php`
- `app/Services/LearningRules.php`
- `app/Services/StudentLearning.php`
- `app/Services/Study.php`
- `app/Services/YouTube.php`
- `app/Views/certificates/_sheet.php`
- `app/Views/certificates/verify.php`
- `app/Views/code-lab/index.php`
- `app/Views/courses/player.php`
- `app/Views/layouts/certificate.php`
- `app/Views/partials/learning_insights.php`
- `app/Views/student/_course_results.php`
- `app/Views/student/certificates.php`
- `app/Views/student/dashboard.php`
- `app/Views/student/workspace.php`
- `assets/css/certificate.css`
- `assets/css/code-lab.css`
- `assets/css/phase21.css`
- `assets/css/player-experience.css`
- `assets/js/certificates.js`
- `assets/js/code-lab.js`
- `assets/js/lesson-player.js`
- `assets/js/student.js`

## Commit 6 — feat(growth): capture purchase requests and admin follow-up

طلبات الشراء/العملاء المحتملين ولوحة متابعتها.

عدد الملفات: **5**

- `app/Controllers/AdminGrowthController.php`
- `app/Controllers/AdminPurchaseRequestsController.php`
- `app/Services/Growth.php`
- `app/Services/PurchaseRequests.php`
- `app/Views/admin/purchase-requests/index.php`

## Commit 7 — feat(reviews): ratings, instructor ratings and official replies

تقييمات الكورسات، تقييم المدرّس، الردود الرسمية (024)، الأسئلة، ولوحات المدرّس.

عدد الملفات: **14**

- `app/Controllers/EngagementController.php`
- `app/Services/InstructorRatings.php`
- `app/Services/Questions.php`
- `app/Services/Reviews.php`
- `app/Views/admin/instructor-ratings.php`
- `app/Views/admin/questions.php`
- `app/Views/admin/reviews.php`
- `app/Views/courses/_questions.php`
- `app/Views/courses/_reviews.php`
- `app/Views/instructor/announcements.php`
- `app/Views/instructor/dashboard.php`
- `app/Views/instructor/profile.php`
- `app/Views/instructor/show.php`
- `app/Views/instructor/student.php`

## Commit 8 — feat(upload): chunked background uploads and course content builder

الرفع المجزّأ ذو الرمز، مكتبة الوسائط، بانى المحتوى والبلوكات.

عدد الملفات: **7**

- `app/Controllers/AdminCourseContentController.php`
- `app/Services/AdminCourseContent.php`
- `app/Services/ChunkedUpload.php`
- `app/Services/CourseBlocks.php`
- `app/Views/admin/courses/content.php`
- `assets/css/course-builder.css`
- `assets/js/admin-course-content.js`

## Commit 9 — feat(ui): Arabic RTL catalog, dashboards, icons and Phase 21 design

الواجهة العامة ولوحات الإدارة/الطالب المتبقية، الأيقونات، CSS/JS المشترك، و`admin/certificates/index.php`.

عدد الملفات: **61**

- `app/Controllers/AccountController.php`
- `app/Controllers/AdminAssignmentsController.php`
- `app/Controllers/AdminController.php`
- `app/Controllers/AdminCourseCategoriesController.php`
- `app/Controllers/AdminCoursesController.php`
- `app/Controllers/AdminLearningPathsController.php`
- `app/Controllers/AdminUsersController.php`
- `app/Controllers/CourseController.php`
- `app/Controllers/InstructorController.php`
- `app/Controllers/PathsController.php`
- `app/Controllers/SiteController.php`
- `app/Services/AdminAudit.php`
- `app/Services/AdminCourseCategories.php`
- `app/Services/AdminCourses.php`
- `app/Services/AdminLearningPaths.php`
- `app/Services/AdminPolicy.php`
- `app/Services/AdminUsers.php`
- `app/Services/Announcements.php`
- `app/Services/Assignments.php`
- `app/Services/Auth.php`
- `app/Services/CourseCards.php`
- `app/Services/CourseCatalog.php`
- `app/Services/InstructorProfile.php`
- `app/Services/Notifications.php`
- `app/Services/PathCatalog.php`
- `app/Services/Search.php`
- `app/Views/account/show.php`
- `app/Views/admin/assignments/detail.php`
- `app/Views/admin/assignments/index.php`
- `app/Views/admin/certificates/index.php`
- `app/Views/admin/course-categories/index.php`
- `app/Views/admin/courses/index.php`
- `app/Views/admin/learning-paths/courses.php`
- `app/Views/admin/learning-paths/index.php`
- `app/Views/admin/partials/nav.php`
- `app/Views/admin/users/index.php`
- `app/Views/admin/users/show.php`
- `app/Views/auth/reset.php`
- `app/Views/courses/_announcements.php`
- `app/Views/courses/_catalog_grid.php`
- `app/Views/courses/show.php`
- `app/Views/layouts/app.php`
- `app/Views/partials/brand.php`
- `app/Views/partials/footer.php`
- `app/Views/partials/header.php`
- `app/Views/paths/_card.php`
- `app/Views/paths/_grid.php`
- `app/Views/paths/show.php`
- `app/Views/site/home.php`
- `app/Views/student/assignments.php`
- `app/Views/student/notifications.php`
- `app/helpers.php`
- `assets/css/app.css`
- `assets/css/phase14.css`
- `assets/js/admin-categories.js`
- `assets/js/admin-courses.js`
- `assets/js/admin-paths.js`
- `assets/js/admin-users.js`
- `assets/js/notifications.js`
- `assets/js/phase14.js`
- `assets/js/vendor/qrcode.min.js`

## Commit 10 — feat(wiring): routes, Arabic copy, config and RTL entry point (Phases 18–21)

`routes.php` و`lang/ar.php` و`config.php` و`index.php` و`Lang/Locale/Settings`، وحذف `lang/en.php`.

عدد الملفات: **8**

- `app/Core/Lang.php`
- `app/Core/Locale.php`
- `app/Core/Settings.php`
- `app/routes.php`
- `config/config.php`
- `index.php`
- `lang/ar.php`
- `lang/en.php`

## Commit 11 — docs: Phase 18–21 reports, progress and changelog

تقارير المراحل وسجل التغييرات وحالة المشروع.

عدد الملفات: **9**

- `ARCHITECTURE.md`
- `CHANGELOG.md`
- `PHASE18_FOLLOWUP_REPORT.md`
- `PHASE18_REPORT.md`
- `PHASE20_REPORT.md`
- `PHASE21_COMMIT_PLAN.md`
- `PHASE21_PROGRESS.md`
- `PHASE21_REPORT.md`
- `PROJECT_STATUS.md`

## لا يدخل أي Commit

- `config/config.local.php` (أسرار قاعدة التشغيل/البريد/Google) و`install.lock`.
- `storage/**` (سجلات، نسخ احتياطية، temp) و`uploads/**`.
- `tests/storage/phase21-sweep-fixture.json` (حالة مولَّدة).
- أي ملف `.log` أو `.vscode/`.

## التحقق المقترح قبل كل Commit

1. `git diff --check` للتأكد من عدم وجود مسافات خاطئة.
2. `C:/xampp/php/php.exe tests/run.php` + `NV_PAYMENTS_MOCK=1 C:/xampp/php/php.exe tests/phase18-commerce.php`.
3. بعد الـCommit 10 تحديدًا: تشغيل حزم `phase21*` و`http-phase21*` للتأكد أن التوصيل سليم.
4. الـCommit 11 أخيرًا، ثم اختبار الشجرة النهائية كاملة (كما في التقرير §5).
