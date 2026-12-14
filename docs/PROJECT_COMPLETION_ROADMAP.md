# Novavix Academy — خارطة إكمال المنتج (Phase 25)

> آخر تحديث: 2026-12-14 — الإصدار `0.8.0` — الفرع `main`.
> هذا المستند هو نقطة الاستئناف الرسمية لأي جلسة عمل لاحقة. يرصد ما تم تنفيذه واختباره وربطه بقاعدة البيانات، وما تبقّى، والخطوة التالية بدقة.
>
> **تحديث Phase 25 (0.8.0):** التفاصيل الكاملة في `PHASE25_REPORT.md`. أبرز ما أُضيف: SEO فني كامل (sitemap/robots ديناميكيان، JSON-LD حقيقي، noindex للصفحات الخاصة، لوحة SEO عامة ولكل كورس)، Code Lab (محرر/اختصارات/بحث/حفظ فوري، معاينة معزولة، SQL تدريبي، مهايئ PHP خارجي معطّل افتراضياً ورسالة عدم توفر واضحة)، تصدير Excel `.xlsx` حقيقي بتصميم RTL موحّد، مساحة واجبات كاملة مع block داخل مشغل الكورس وتسليم/مراجعة/درجات، سياسة تقييم قابلة للضبط لكل كورس وربطها باستحقاق الشهادة، وتدقيق متصفح/أداء/أمان. Migration 026 طُبّقت على التشغيل بموافقة صريحة بعد نسخة احتياطية واستعادة تحقق؛ 027–029 على قاعدة الاختبار فقط (29/29) بانتظار موافقة صريحة منفصلة للتشغيل (26/26).

---

## 1. حالة Git وقاعدة البيانات (مُتحقَّق منها فعليًا)

- **Git (Phase 25):** Commits `55e7976` (التطبيق) و`8e1c47f` (الاختبارات) و`7949264` (التوثيق والتقرير) تم دفعها Push عادي (بدون Force) إلى `origin/main` والتحقق من تطابق HEAD المحلي/البعيد (`7949264…`). التفاصيل في `PHASE25_REPORT.md`.
- **الإصدار:** `0.8.0` في `config/config.php`، ومحدَّث في `README.md` و`CHANGELOG.md` و`ARCHITECTURE.md` و`PROJECT_STATUS.md` و`docs/HOSTING_DEPLOYMENT.md` و`docs/PROJECT_COMPLETION_ROADMAP.md` واختبار `tests/phase9-ui.js`.
- **Migrations:** 29 ملفًا (001–029).
  - `novavix_academy_test`: 29/29 (batch 23، 65 جدولاً، 129 مفتاحًا أجنبيًا).
  - `novavix_academy` (التشغيل): 26/26 (batch 20، 62 جدولاً، 122 مفتاحًا أجنبيًا) — 026 طُبّقت بموافقة صريحة بعد Backup/Restore drill؛ **027–029 لم تُطبّق على التشغيل** بانتظار موافقة صريحة منفصلة.
- **نسخة التشغيل الاحتياطية قبل 026:** خارج جذر الويب:
  - `C:/xampp/novavix_backups/novavix_academy_20261214_152243_pre026.sql` مع تقرير تحقق `verify_20261214_152243.json` (نسخة مستعادة إلى scratch ومقارنة الجداول/الصفوف/CHECKSUM والترميز العربي).
- **تدقيق المخطط (Phase 25):**
  - اختبار: 29 migration / 65 جدولًا / 129 FK؛ تشغيل: 26 migration / 62 جدولًا / 122 FK.
  - أعمدة/جداول 027–029 موجودة في الاختبار فقط: `nv_assignments.*` الجديدة، `nv_assignment_resources`، `nv_assignment_exemptions`، `nv_course_assessment_policies`، `nv_certificates.eligibility_snapshot`، و`resubmission_scoring`.
  - لا كتابة اختبارية على قاعدة التشغيل؛ كل الـFixtures تُنظّف نفسها.

---

## 1. حالة Git وقاعدة البيانات (مُتحقَّق منها فعليًا)

- **Git (Phase 24):** Commits `7f97166` (التطبيق) و`6952fd1` (الاختبارات) و`eb9b55c` (التوثيق والتقرير) تم دفعها Push عادي (بدون Force) إلى `origin/main` والتحقق من تطابق HEAD المحلي/البعيد (`eb9b55c…`) ونظافة الشجرة.
- **الإصدار:** `0.7.0` في `config/config.php`، ومحدَّث في `README.md` و`CHANGELOG.md` و`ARCHITECTURE.md` و`PROJECT_STATUS.md` و`docs/HOSTING_DEPLOYMENT.md` واختبار `tests/phase9-ui.js`.
- **Migrations:** 26 ملفًا (001–026). التطبيق:
  - `novavix_academy_test`: 26/26 (حتى `026_assignment_policy` في batch 21).
  - `novavix_academy` (التشغيل): 25/25 (حتى `025_quizzes` في batch 19) — **026 لم تُطبق على التشغيل** بانتظار موافقة صريحة منفصلة.
- **نسخة التشغيل الاحتياطية قبل 025:** خارج جذر الويب:
  - `C:/xampp/novavix_backups/novavix_academy_20261214_131146_pre025.sql` (132,581 بايت، 57 جدولًا، 258 صفًا).
  - تمت الاستعادة الفعلية إلى قاعدة scratch مؤقتة ومطابقة أسماء الجداول وعدد صفوف كل جدول (`restore_verified: true`)، ثم حذف قاعدة الـscratch.
  - تقرير التحقق: `C:/xampp/novavix_backups/verify_20261214_131146.json`.
- **أثر 025 على التشغيل:** إضافة 5 جداول فارغة فقط: `nv_quizzes`, `nv_quiz_questions`, `nv_quiz_options`, `nv_quiz_attempts`, `nv_quiz_attempt_answers`. الجداول السابقة الـ57 لم يتغير عدد صفوفها؛ التغيير الوحيد في `nv_schema_migrations` (إضافة سجل 025).
- **تدقيق المخطط (Phase 2):**
  - 25 ملف Migration = 25 سجلًا في قاعدتي الاختبار والتشغيل.
  - 61 جدول تطبيق + `nv_schema_migrations` = 62 جدولًا في القاعدتين، تطابق كامل للأسماء.
  - 0 أعمدة مختلفة بين القاعدتين (`column_diffs: []`).
  - 122 مفتاحًا أجنبيًا في التشغيل، 0 مراجع معطوبة.
  - لا توجد جداول ناقصة أو زائدة عن ملفات الـMigrations (سوى `nv_schema_migrations`).

---

## 2. جدول الفجوات الشامل (Phase 1 Inventory)

الترميز: **P0** حاجز/أمن/فقد بيانات، **P1** جوهر ناقص، **P2** تعليمي، **P3** تجربة مستخدم.

| النظام | الصفحات/المسارات | الخدمات/الجداول | الحالة | ما كان ناقصًا وتم/يبقى | الأولوية |
|---|---|---|---|---|---|
| Homepage | `/ar` | `CourseCatalog`, `Reviews`, `CourseCards` | مكتمل ومختبر | مسارات حقيقية، تقييمات حقيقية بدون بيانات وهمية، اختبار المتصفح صار يزرع تقييمًا خاصًا به | P2 ✅ |
| Auth / Password Reset | تسجيل/دخول/نسيان/إعادة تعيين/Google OAuth | `Auth`, `PasswordReset`, `LoginThrottle`, `GoogleOAuth` | مكتمل داخليًا | البريد الفعلي يحتاج SMTP؛ Google يحتاج Client ID/Secret وRedirect URI | P1 جزئيًا (خارجي) |
| Student Dashboard | `/ar/student` | `StudentLearning`, `Study`, `Goals`, `Achievements` | مكتمل ومختبر | — | P1 ✅ |
| Instructor Dashboard | `/ar/instructor` | `InstructorProfile`, `LearningInsights`, `CourseStudents`, `InstructorRatings` | مكتمل ومختبر | — | P1 ✅ |
| Admin Dashboard | `/ar/admin` | `AdminPolicy`, `AdminUsers`, `AdminCourses`, `Analytics`, `Settings` | مكتمل ومختبر | — | P0/P1 ✅ |
| Course Management | إدارة كورسات/تصنيفات/مسارات | `AdminCourses`, `AdminCourseCategories`, `AdminLearningPaths`, `CoursePricing` | مكتمل ومختبر | — | P1 ✅ |
| Course Content & Player | محتوى الدروس/بلوكات/وسائط/مشغل | `AdminCourseContent`, `CourseBlocks`, `CourseMedia`, `YouTube`, `ChunkedUpload` | مكتمل ومختبر | مشغل الدرس وبلوكات الفيديو/الروابط/الاختبارات تعمل؛ تقدم المشاهدة المقيس محفوظ | P1 ✅ |
| Student Progress | تقدم/إكمال/شهادات | `StudentLearning`, `LessonWatch`, `CertificateService`, `LearningRules` | مكتمل ومختبر | قواعد الإكمال القابلة للتخصيص والاستثناءات تعمل | P1 ✅ |
| Course Students | قائمة/بحث/تصدير/تعديل | `CourseStudents`, `CourseStudentsController` | مكتمل ومختبر | تصدير CSV مع حدود موثقة | P1 ✅ |
| Code Lab | `/ar/code-lab` + API + Preview Shell | `CodeLab`, `CodeLabSql`, `CodeLabController` | مكتمل ومختبر | إنشاء/فتح/حفظ/تسمية/حذف/نسخ مشروع، ملفات، محرر، استعادة آخر حفظ، معاينة HTML+CSS+JS في iframe `sandbox="allow-scripts"` مع CSP صارم وكونسول، أحجام معاينة، SQL تدريبي معزول وإعادة تعيين، لمس 44px | P1 ✅ |
| Assignments | إدارة/طالب/تسليم/تصحيح | `Assignments`, `SubmissionMedia`, جداول 017 | مكتمل ومختبر | رفع ملفات وتصحيح وتقييم | P1 ✅ |
| Quizzes | إدارة مدرب/مشرف + محاولات الطالب | `Quizzes`, `QuizManagementController`, `StudentQuizzesController`, جداول 025 | مكتمل ومختبر | إنشاء أسئلة single/multiple/true_false، مؤقت، تصحيح خادم، إخفاء الإجابات، نتائج | P1 ✅ |
| Questions & Discussions | أسئلة/أجوبة كورس | `Questions`, `EngagementController`, جداول `nv_course_questions/answers` | مكتمل ومختبر | — | P2 ✅ |
| Notifications | إشعارات الطالب/إدارة | `Notifications`, `GrowthController` | مكتمل ومختبر | — | P2 ✅ |
| Certificates | إصدار/تحقق/إلغاء/استثناءات | `CertificateService`, `AdminCertificatesController` | مكتمل ومختبر | — | P1 ✅ |
| Ratings & Reviews | تقييمات/ردود/إبلاغات | `Reviews`, `InstructorRatings`, `000/015/022/024` | مكتمل ومختبر | ردود المراجعات وإدارة الإبلاغات | P2 ✅ |
| Search | `/ar/search` + `/search/data` | `Search`, `SearchController` | مكتمل ومختبر | — | P2 ✅ |
| Categories | تصنيفات الكورسات | `AdminCourseCategories` + 008 | مكتمل ومختبر | — | P2 ✅ |
| Learning Paths | `/ar/paths` + إدارة | `PathCatalog`, `AdminLearningPaths` | مكتمل ومختبر | — | P2 ✅ |
| Coupons | كوبونات/معاينة/استبدال | `CouponService`, `AdminCouponsController` | مكتمل ومختبر | — | P1 ✅ |
| Orders & Payment Prep | طلبات/إثباتات/طرق دفع/كوبونات | `OrderService`, `PaymentMethodsService`, `Payments/*` | مكتمل داخليًا | الدفع اليدوي دورة كاملة؛ Mock للاختبار فقط؛ Fawry/بوابات حقيقية تحتاج عقدًا وبيانات اعتماد وموافقة مستقلة | P1 جزئيًا (خارجي) |
| Subscriptions / Purchase Requests | طلبات شراء/اشتراك | `PurchaseRequests`, `AdminCommerce` | مكتمل ومختبر | — | P2 ✅ |
| Reports & Analytics | تقارير مدرب/إدارة | `Analytics`, `LearningInsights`, `Growth`, `Diagnostics` | مكتمل ومختبر | — | P2 ✅ |
| Settings | إعدادات عامة/دفع/محتوى | `Settings`, `AdminController`, `PaymentMethodsService` | مكتمل ومختبر | البريد وبيانات الاعتماد تبقى في `config.local.php` خارج Git | P1 ✅ |
| Profile | حساب طالب/مدرب/مشرف | `AccountController`, `InstructorProfile`, `AdminUsers` | مكتمل ومختبر | — | P2 ✅ |
| File Uploads & Media | رفع صور/فيديو/مستندات/مكتبة | `ChunkedUpload`, `CourseMedia`, `MediaLibrary`, `MediaTool` | مكتمل ومختبر | تحويل WebP/WebM يتطلب GD/ffmpeg على الاستضافة | P1 ✅ |
| Backup Docs | توثيق نسخ واستعادة | `docs/HOSTING_DEPLOYMENT.md` + ممارسة النسخ | مكتمل | لا توجد أداة نسخ تلقائي مجدولة؛ التوثيق يغطي النسخ اليدوي والاستعادة | P3 ✅ |
| Accessibility / SEO / Performance | RTL، تباين، sitemap، robots، ترويسات | `SeoController`, CSS، اختبارات التخطيط | مكتمل ومختبر | فحوص تباين وتخطيط 320/390/831/1440 وLight/Dark ضمن الاختبارات | P3 ✅ |

**نتيجة الجرد:** لا توجد الآن أنظمة P0 مفتوحة. الفجوات المتبقية كلها **خارجية التفعيل** (SMTP، Google OAuth، بوابة دفع حقيقية، سيرفر PHP معزول، قاعدة SQL تدريب على الاستضافة) أو تتعلق بالنشر الإنتاجي، وليست واجهات وهمية.

---

## 3. ما تم إنجازه في هذه الدورة (Phase 23 + استكمال Code Lab)

### 3.1 نظام الاختبارات (Quizzes) — جديد
- Migration `025_quizzes.sql` تضيف 5 جداول مترابطة بمفاتيح أجنبية وفهارس وقيود فريدة.
- خدمة `app/Services/Quizzes.php`: إدارة الاختبارات والأسئلة والخيارات (single/multiple/true_false)، تحقق كامل من المدخلات، صلاحيات الملكية للمدرب والإدارة، نشر/إخفاء، بدء المحاولة، مؤقت وانتهاء تلقائي، تصحيح على الخادم، حفظ الإجابات بالنقاط، منع إعادة التسليم وإنشاء محاولة ثانية، إخفاء الإجابات عند `show_answers=0`.
- تحكم: `QuizManagementController`, `InstructorQuizzesController`, `AdminQuizzesController`, `StudentQuizzesController` مع CSRF وRate Limiting وردود JSON موحدة.
- واجهات: إدارة المدرب/المشرف، صفحات الطالب (قائمة/تفاصيل/محاولة بمؤقت/نتيجة)، لوحات نتائج للمدرب/المشرف.
- **إصلاح حقيقي اكتشفه اختبار HTTP:** `finalizeAttempt` كان يقرأ `$answers['q'.$qid]` بينما المتحكم يرسل `$answers[$qid]`؛ أصبح يقبل الشكلين، وتحولت نتيجة الاختبار الفعلي من 0/10 إلى 10/10.

### 3.2 استكمال Code Lab
- **نسخ المشروع:** `CodeLab::duplicateProject` ومسار `POST /code-lab/projects/{id}/duplicate`؛ ينشئ اسمًا فريدًا ` - نسخة` ثم ` - نسخة 2`... ويستنسخ كل الملفات داخل معاملة ويمنع نسخ مشاريع الآخرين (`not_found`).
- **إعادة تعيين SQL:** `CodeLabSql::reset` ومسار `POST /code-lab/sql/reset`؛ يحذف فقط جداول المتصل بالبادئة `u{id}_` بعد تحقق صارم من الاسم، ويترك جداول الآخرين وجداول الأكاديمية. رفض `userId <= 0` بـ`not_allowed`.
- **CSRF عبر الترويسة:** دعم `X-CSRF-Token` في عمليات JSON الفارغة.
- **أحجام المعاينة:** desktop/tablet/mobile مع حفظ الاختيار واستعادته.
- **إصلاح لمس الجوال:** أزرار المشاريع/الملفات في Code Lab أصبحت 44px على الشاشات الصغيرة وأجهزة اللمس؛ اختبار المتصفح أثبت اختفاء مخالفات 390px.
- **تحقق أمني حقيقي في المتصفح:** إطار المعاينة `sandbox="allow-scripts"` بلا `allow-same-origin`، لا يستطيع قراءة `parent.document` ولا `document.cookie`، والكونسول يستقبل سجلات السكربت، وCSS وJS يعملان معًا، وSQL ينشئ جدولًا معزولًا ثم يُعاد تعيينه.

### 3.3 اختبارات جديدة/موسعة
- `tests/phase23-quizzes.php` (13/13)
- `tests/http-phase23-quizzes.php` (9/9)
- `tests/phase23-quizzes-ui.js` (64/64) مع fixture
- `tests/phase23-code-lab-ui.js` (47/47) مع fixture
- `tests/phase23-code-lab-fixture.php` و`tests/phase23-quizzes-fixture.php` و`tests/phase22-home-fixture.php`
- `tests/code-lab.php` (26/26) و`tests/http-code-lab.php` (16/16) بعد إضافة اختبارات النسخ وإعادة تعيين SQL وCSRF.
- `tests/phase22-home-ui.js` أصبح مستقلًا بزرع/تنظيف تقييم اختباري.

### 3.4 اختبارات الانحدار المنفذة (كلها على `*_test`)
- PHP lint لكل الملفات المتغيرة/الجديدة (لا أخطاء؛ `lang/en.php` محذوف مقصود)، وJS lint لكل الملفات المتغيرة (لا أخطاء).
- CLI: `run.php` 26، `auth` 24، `admin` 16، `admin-services` 23، `admin-courses` 40، `admin-course-content` 22، `admin-users` 38، `content-blocks` 13، `course-public` 11، `google-oauth` 27، `code-lab` 26، `code-lab-missing-schema` 19، `phase5` 24، `phase6` 18، `phase7` 17، `phase8` 19، `phase9` 29، `phase12` 14، `phase14` 13، `phase15` 13، `phase16-assignments` 9، `phase16-media-library` 8، `phase17` 9، `phase18-commerce` 28 (بـ`NV_PAYMENTS_MOCK=1`)، `phase18-coupon-preview` 14، `phase19-arabic-only` 9، `youtube` 4، `runtime-guard` 20 مع 1 SKIP اختياري (فحص الكتابة الحية يتطلب `NV_GUARD_PROBE_LIVE=1`)، `runtime-parity` 4، `phase21` 9، `phase21-certificates` 16، `phase21-leads` 12، `phase21-progress` 16، `phase21-ratings` 8، `phase21-replies` 10، `phase22-hosting` 15، `phase22-students` 10، `phase23-quizzes` 13.
- HTTP (الخادم المحلي 8099): `http-auth` 22، `http-admin-users` 12، `http-admin-user-actions` 24، `http-admin-user-create` 19، `http-admin-user-detail` 18، `http-admin-courses` 23، `http-admin-course-content` 10، `http-phase5` 23، `http-phase6` 27، `http-phase7` 19، `http-phase8` 17، `http-phase9` 27، `http-phase12` 15، `http-phase14` 14، `http-phase17` 7، `http-player-blocks` 8، `http-oauth-log` 4، `http-seo` 5، `http-phase21` 7، `http-phase21-certificates` 11، `http-phase21-leads` 8، `http-phase21-progress` 13، `http-phase21-ratings` 8، `http-phase21-replies` 10، `http-phase22-home` 12، `http-phase22-students` 9، `http-phase23-quizzes` 9، `http-code-lab` 16، `http-route-smoke` 5.
- Browser (Chrome headless CDP): `phase23-quizzes-ui` 64/64، `phase23-code-lab-ui` 47/47، `phase22-home-ui` ALL PASS، `phase22-students-ui` ALL PASS. (باقي اختبارات المتصفح القديمة كانت قد نجحت في الجولات السابقة ولم تتأثر تغييرات هذه الدورة عدا CSS خاص بـCode Lab مُغطى باختباره.)

---

## 4. القيود الخارجية وتفعيلها (لا واجهات وهمية)

| القدرة | الحالة الحالية | المطلوب للتفعيل |
|---|---|---|
| البريد (تحقق/نسيان كلمة المرور/إشعارات بريدية) | Mailer driver = log؛ لا يُدّعى الإرسال | إعداد SMTP حقيقي في `config/config.local.php` + اختبار إرسال فعلي |
| Google Sign-In | المسارات والخدمة موجودة ومختبرة | Client ID/Secret + Redirect URI في `config.local.php` |
| بوابة دفع حقيقية | الدفع اليدوي كامل؛ Mock للاختبار فقط؛ Fawry غير منفذ عمدًا | عقد مزود + بيانات اعتماد + موافقة مستقلة + اختبار sandbox |
| تنفيذ PHP للطلاب | محرر وحفظ فقط، بدون تنفيذ (مقصود أمنيًا) | خدمة sandbox معزولة منفصلة؛ لا eval على السيرفر الرئيسي |
| SQL Lab على الاستضافة | يعمل في الاختبار على `novavix_academy_lab_test`؛ `db.lab_name=null` في التشغيل | إنشاء قاعدة تدريب منفصلة على الاستضافة وضبط `db.lab_name` في `config.local.php` ثم تطبيق 014 |
| النشر الإنتاجي | محلي XAMPP؛ لم يُنفذ Deploy/DNS | اتباع `docs/HOSTING_DEPLOYMENT.md`، ضبط `app.env=production` و`debug=false` و`app.url` وHTTPS |

---

## 5. الخطوة التالية الدقيقة (Resume Point)

1. **لا توجد Migration معلقة مطلوبة على التشغيل حاليًا:** `026_assignment_policy` إضافية ومطبقة على قاعدة الاختبار فقط، والكود يتحقق من الأعمدة قبل استخدامها. تطبيقها على التشغيل يحتاج موافقة صريحة منفصلة + نسخة احتياطية خارج جذر الويب + تحقق استعادة + `bin/migrate.php --yes`.
2. **العمل التالي المقترح:** تفعيل الإنتاج على الاستضافة: ضبط `config.local.php`، إنشاء قاعدة SQL تدريب منفصلة إن رغبت الاستضافة، التحقق من GD/WebP وffmpeg، اختبار SMTP حقيقي عند توفره، ثم إعادة تشغيل حزمة الاختبارات الأساسية على نسخة staging. التفاصيل في `PHASE24_REPORT.md` و`docs/HOSTING_DEPLOYMENT.md` §16.
3. **ملفات مفتاحية (Phase 24):**
   - `app/Services/LearningTimeline.php`, `app/Views/student/activity.php`, `app/Views/student/dashboard.php`.
   - `database/migrations/026_assignment_policy.sql`, `app/Services/Assignments.php`, `app/Services/SubmissionMedia.php`, `app/Controllers/InstructorAssignmentsController.php`.
   - `app/Services/AdminAudit.php`, `app/Views/admin/activity-log.php`, `app/Services/Mailer.php`, `app/Services/Search.php`, `app/Services/Notifications.php`.
   - `tests/phase24-*`, `tests/http-phase24.php`.
