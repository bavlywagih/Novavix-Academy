# تقرير المرحلة 24 — التوسع في المنتج، تطوير المنصة، والجاهزية للإنتاج

- **المرحلة:** Phase 24
- **التاريخ:** 2026-12-14
- **الإصدار الجديد:** `0.7.0`
- **الفرع:** `main` — الريموت `https://github.com/bavlywagih/Novavix-Academy.git`
- **المكدس:** PHP 8.0 أصلي + MySQL/MariaDB + PDO + Bootstrap 5 + JavaScript (بدون Laravel/Composer/Node.js/npm في التطبيق)

---

## 1. ملخص التطوير

تم تنفيذ حزمة المرحلة 24 كاملة داخل بنية المشروع القائمة دون حذف أو استبدال أي ميزة سابقة، ومع ربط كل وظيفة جديدة بقاعدة البيانات الفعلية:

- تجربة تعلّم أعمق للطالب: لوحة بيانات حقيقية، سجل نشاط تعليمي موحّد، وتعديل أهداف التعلم مع سجل.
- تطوير نظام الواجبات بسياسة لكل واجب (أنواع الملفات، الحجم الأقصى، السماح بإعادة التسليم) مع مساحة عمل مستقلة للمدرب وتقارير موسعة.
- تحسين التفاعل التعليمي: فلاتر الإشعارات وقراءة الكل، بحث مجمّع واعٍ بالمستخدم، وتحسينات على الاختبارات والشهادات.
- عمليات إدارة: سجل تدقيق إداري قابل للفلترة والعرض من لوحة الإدارة.
- جاهزية إنتاج: مشغّل بريد `smtp` حقيقي (بجانب `log` و`mock`) بإعدادات غير سرية في `config/config.php`، وفحص فعلي للنسخ الاحتياطي والاستعادة، وقياس أداء على بيانات بحجم واقعي.
- Migration واحدة جديدة `026_assignment_policy.sql` طُبّقت على قاعدة الاختبار فقط؛ **لم تُطبّق على قاعدة التشغيل بانتظار موافقة صريحة منفصلة**، والكود يتحقق من وجود الأعمدة قبل استخدامها.

---

## 2. الأنظمة التي أُضيفت

| النظام | الوصف | الحالة |
|---|---|---|
| Learning Activity Timeline | خدمة `LearningTimeline` وواجهة `/student/activity` تسحب الأحداث من جداول حقيقية فقط: إكمال/مشاهدة الدروس، تسليم وتصحيح الواجبات، محاولات الاختبارات، التسجيل وإكمال الكورسات، إصدار الشهادات، الملاحظات والفواصل المرجعية. فلاتر مجمّعة وترقيم صفحات وروابط داخلية آمنة. | مكتمل ومختبر |
| سياسة الواجبات لكل واجب | أعمدة `allowed_types`, `max_file_mb`, `allow_resubmission` في `nv_assignments` مع تحقق خادمي كامل في `Assignments` و`SubmissionMedia` وواجهات الإدارة/المدرب/الطالب. | مكتمل ومختبر (قاعدة الاختبار) |
| مساحة عمل المدرب للواجبات | متحكم `InstructorAssignmentsController` ومسارات `/instructor/assignments` (قائمة/إنشاء/تفاصيل/تصحيح/حذف) مقيدة بالملكية والصلاحيات ونموذج واجهة في `admin/assignments`. | مكتمل ومختبر |
| سجل تدقيق الإدارة | صفحة `/admin/activity-log` مع فلاتر الإجراء/المنفّذ/التاريخ وترجمة أسماء الإجراءات، وقراءة `nv_activity_log` عبر `AdminAudit`. | مكتمل ومختبر |
| مشغّل SMTP | `Mailer` يدعم `log` (بيانات وصفية فقط بلا جسم الرسالة)، `mock` (اختبار فقط)، و`smtp` (STARTTLS/SSL، AUTH LOGIN، ترويسات UTF-8، مهلة محددة، أخطاء بلا أسرار). | مكتمل ومختبر محليًا؛ يحتاج اعتمادًا حقيقيًا للتفعيل |
| فحص النسخ الاحتياطي والاستعادة | `tests/phase24-backup-restore.php` ينفذ dump واستعادة فعلية إلى قاعدة scratch ومقارنة كل الجداول والصفوف والمجاميع والترميز العربي ثم التنظيف. | منفّذ ومثبت |
| قياس الأداء الواقعي | `tests/phase24-performance.php` يزرع 1000 طالب و100 كورس و1000 درس و10000 تقدم و1600 تسليم و5000 إشعار ويقيس الخدمات ثم ينظف كل شيء. | منفّذ ومثبت |

---

## 3. الأنظمة التي تم تحسينها

- **لوحة الطالب (`student/dashboard.php`)**: إضافة بيانات حقيقية للكورسات قيد الدراسة/المكتملة، آخر درس، الدروس المتبقية، المهام المطلوبة، الاختبارات القادمة، النتائج السابقة، الشهادات، الإشعارات المهمة، وآخر الأنشطة.
- **أهداف التعلم (`Goals`)**: مسار تعديل الهدف `POST /student/goals/update` مع سجل الأهداف وعرض نسبة التحقيق.
- **الإشعارات (`Notifications` + `student/notifications.php`)**: فلاتر النوع/الحالة، شرائح حالة، تمييز غير المقروء، نموذج قراءة الكل، ومزامنة تذكيرات الاستحقاق القريب.
- **البحث (`Search` + `SearchController` + نتائج البحث)**: تجميع النتائج (كورسات، مدربون، مسارات، تصنيفات، دروس، أسئلة)، ترشيح واعٍ بالمستخدم، وسائط وروابط آمنة، وترقيم صفحات.
- **الواجبات**: نموذج الإدارة والتفاصيل يعرضان السياسة، وواجهة الطالب تعرض الأنواع/الحجم/عدد المحاولات وتضبط `accept` على حقل الملف.
- **تحليلات المدرب والإدارة (`LearningInsights`)**: مؤشرات موسعة، الدروس الأكثر مشاهدة، نقاط التسرب، وقائمة التصحيح المعلّق.
- **الشهادات والاختبارات**: تقوية الخدمات والتحقق من الصلاحيات والحالات دون كسر المسارات القائمة.
- **التدقيق (`AdminAudit`)**: أحداث جديدة تشمل تغييرات الواجبات، مع استعلامات الصفحة والفلاتر.
- **التخطيط والتنقل**: روابط `student/activity`، `instructor/assignments`، `admin/activity-log` وملف `assets/css/phase24.css` متجاوب مع الوضعين الفاتح والداكن.
- **الإعدادات**: مفاتيح بريد موسعة غير سرية في `config/config.php` ورفع الإصدار إلى `0.7.0`.

---

## 4. الملفات الجديدة والمعدلة

### ملفات جديدة
- `app/Controllers/InstructorAssignmentsController.php`
- `app/Services/LearningTimeline.php`
- `app/Views/admin/activity-log.php`
- `app/Views/student/activity.php`
- `assets/css/phase24.css`
- `database/migrations/026_assignment_policy.sql`
- `tests/phase24-services.php`, `tests/http-phase24.php`, `tests/phase24-ui.js`, `tests/phase24-ui-fixture.php`
- `tests/phase24-backup-restore.php`, `tests/phase24-performance.php`
- `PHASE24_REPORT.md`

### ملفات معدلة (التطبيق)
`app/Controllers/{AdminAssignmentsController,AdminGrowthController,GrowthController,SearchController,StudentAssignmentsController,StudentController}.php`، `app/Services/{AdminAudit,Assignments,CertificateService,Goals,LearningInsights,Mailer,Notifications,Quizzes,Search,SubmissionMedia}.php`، `app/Views/admin/assignments/{index,detail}.php`، `app/Views/admin/partials/nav.php`، `app/Views/instructor/_nav.php`، `app/Views/layouts/app.php`، `app/Views/partials/learning_insights.php`، `app/Views/search/{index,_results}.php`، `app/Views/student/{_nav,assignments,dashboard,goals,notifications}.php`، `app/routes.php`، `config/config.php`، `lang/ar.php`.

### ملفات معدلة (اختبارات وتوثيق)
`tests/phase22-hosting.php`، `tests/phase9-ui.js`، `README.md`، `ARCHITECTURE.md`، `CHANGELOG.md`، `PROJECT_STATUS.md`، `docs/HOSTING_DEPLOYMENT.md`، `docs/PROJECT_COMPLETION_ROADMAP.md`.

---

## 5. Migrations الجديدة

| الملف | المحتوى | الحالة |
|---|---|---|
| `database/migrations/026_assignment_policy.sql` | `ALTER TABLE nv_assignments ADD COLUMN allowed_types VARCHAR(255) NOT NULL DEFAULT ''`, `max_file_mb SMALLINT UNSIGNED NULL`, `allow_resubmission TINYINT(1) NOT NULL DEFAULT 1` بإضافة فقط وقيم افتراضية تحافظ على سلوك الواجبات القائمة. | مطبقة على `novavix_academy_test` فقط (batch 21 — 26/26)؛ **غير مطبقة على `novavix_academy`** (25/25) |

- الكود يتحقق من وجود الأعمدة (`Schema::hasColumn`) قبل قراءتها/كتابتها، لذا يعمل التشغيل الحالي دون 026.
- التوافق: MariaDB 10.x وMySQL 8.x (InnoDB/utf8mb4).

---

## 6. الجداول المتأثرة

- **تغيير مخطط:** `nv_assignments` (3 أعمدة جديدة).
- **قراءة/كتابة من الميزات الجديدة:**
  - Timeline: `nv_lesson_progress`, `nv_lesson_watch`, `nv_assignment_submissions`, `nv_assignments`, `nv_quiz_attempts`, `nv_quizzes`, `nv_course_enrollments`, `nv_certificates`, `nv_lesson_notes`, `nv_lesson_bookmarks`, `nv_courses`, `nv_course_lessons`.
  - البحث والإشعارات والأهداف: `nv_courses`, `nv_users`, `nv_learning_paths`, `nv_course_categories`, `nv_course_lessons`, `nv_course_questions`, `nv_course_answers`, `nv_notifications`, `nv_student_goals` (بحسب الخدمات القائمة).
  - سجل التدقيق: `nv_activity_log` (أصبح يُقرأ من واجهة الإدارة).
- **لم تُحذف أو تُعدّل بيانات قائمة** أثناء الاختبارات؛ كل الـFixtures تُنظّف نفسها.

---

## 7. نتائج الاختبارات بالأرقام

### الجديدة
| الاختبار | النتيجة |
|---|---|
| `tests/phase24-services.php` | 14 passed، 0 failed |
| `tests/http-phase24.php` | 7 passed، 0 failed |
| `tests/phase24-ui.js` + Fixture (متصفح Chrome CDP فعلي) | 43 passed، 0 failed |
| `tests/phase24-backup-restore.php` | 17 passed، 0 failed |
| `tests/phase24-performance.php` | 19 passed، 0 failed |

### الانحدار — CLI
`run` 26، `auth` 24، `admin` 16، `admin-services` 23، `admin-courses` 40، `admin-course-content` 22، `admin-users` 38، `config` 6، `content-blocks` 13، `course-public` 11، `google-oauth` 27، `phase5` 24، `phase6` 18، `phase7` 17، `phase8` 19، `phase9` 29، `phase12` 14، `phase14` 13، `phase15` 13، `phase16-assignments` 9، `phase16-media-library` 8، `phase17` 9، `phase18-commerce` 28 (بـ`NV_PAYMENTS_MOCK=1` حسب التوثيق)، `phase18-coupon-preview` 14، `phase19-arabic-only` 9، `youtube` 4، `runtime-guard` 20 مع 1 SKIP اختياري مقصود (`NV_GUARD_PROBE_LIVE`)، `runtime-parity` 4، `code-lab` 26، `code-lab-missing-schema` 19، `phase21` 9، `phase21-certificates` 16، `phase21-leads` 12، `phase21-progress` (خروج 0 وبقايا تنظيف 0)، `phase21-ratings` 8، `phase21-replies` 10، `phase22-hosting` 15، `phase22-students` 10، `phase23-quizzes` 13. **كلها ناجحة.**

### الانحدار — HTTP (خادم الاختبار المحلي 8099)
`http-auth` 22، `http-admin-users` 12، `http-admin-user-actions` 24، `http-admin-user-create` (خروج 0، تنظيف 0)، `http-admin-user-detail` 18، `http-admin-courses` 23، `http-admin-course-content` 10، `http-code-lab` 16، `http-oauth-log` 4، `http-phase5` 23، `http-phase6` 27، `http-phase7` 19، `http-phase8` 17، `http-phase9` 27، `http-phase12` 15، `http-phase14` 14، `http-phase17` 7، `http-phase21` 7، `http-phase21-certificates` 11، `http-phase21-leads` 8، `http-phase21-progress` (خروج 0، بقايا 0)، `http-phase21-ratings` 8، `http-phase21-replies` 10، `http-phase22-home` 12، `http-phase22-students` 9، `http-phase23-quizzes` 9، `http-phase24` 7، `http-player-blocks` 8، `http-route-smoke` 5، `http-seo` 5. **30 ملفًا، كلها خروج 0.**

### الانحدار — المتصفح (Chrome headless CDP) وواجهات ثابتة
`phase24-ui` 43/43، `phase16-assignment-ui` 8/8، `phase21-browser` (خروج 0)، `phase21-certificates-ui` 15/15، `phase21-leads-ui` 12/12، `phase21-progress-ui` 14/14، `phase21-ratings-ui` 10/10، `phase21-replies-ui` 10/10، `phase22-home-ui` ALL PASS، `phase22-students-ui` ALL PASS، `phase23-quizzes-ui` 64/64، `phase23-code-lab-ui` 47/47، `phase9-ui` 63/63، `phase14-ui` 17/17.

### فحوص أخرى
- PHP lint لكل الملفات المتغيرة/الجديدة: بلا أخطاء.
- `node --check` لملفات JS المتغيرة: بلا أخطاء.
- ترجمة: 147 مفتاح `phase24.*` وكل مفاتيح السياسة/التدقيق/أنواع الملفات الفعلية تُحل بالعربية.
- حالة القواعد: `novavix_academy_test` = 26 Migration / 62 جدول / 3 أعمدة 026؛ `novavix_academy` = 25 Migration / 62 جدول (لم يُمَسّ).

---

## 8. نتائج Security Review

- **الصلاحيات والملكية:** مسارات المدرب محمية بـ`auth` + `Role(['instructor','admin','super_admin'])` + التحقق من ملكية الكورس داخل الخدمة؛ مسار سجل التدقيق محمي بـ`Role(['super_admin','admin'])` + `Permission('admin.access')`؛ كل استعلامات الـTimeline مقيدة بـ`user_id` من الجلسة ولا تعرض بيانات طالب آخر؛ البحث يحترم رؤية الزائر/العضو.
- **CSRF وطرق الكتابة:** كل مسارات POST الجديدة (`student/goals/update`, `instructor/assignments*`) محمية بـ`$csrf`، والنماذج تعرض التوكن.
- **رفع الملفات:** فرض أنواع/حجم الواجب يتم على الخادم في `Assignments`/`SubmissionMedia` وليس في الواجهة فقط؛ لا مسارات مباشرة للملفات الخاصة.
- **الإخراج والروابط:** كل النصوص تُهرب عبر `e()`؛ روابط Timeline مبنية من قيم منضبطة داخليًا وليست من نص المستخدم.
- **البريد:** `log` يسجل بيانات وصفية فقط (`body_redacted`)، `mock` مرفوض خارج بيئة الاختبار، `smtp` يتحقق من الشهادة ويستخدم مهلة ولا يسجل كلمة المرور/الرموز/الجسم.
- **الأسرار:** فحص الـdiff لا يحتوي كلمات مرور أو مفاتيح؛ `config/config.local.php` غير متعقب ومستثنى في `.gitignore`؛ لا نسخ احتياطية أو بيانات طلاب في الـcommits.
- **قاعدة التشغيل:** لم يُجرَ أي كتابة/ترحيل على `novavix_academy`، و`RuntimeGuard` يعمل كما هو.
- **Code Lab:** لم يُضف أي `eval` أو تنفيذ لأكواد الطلاب.

---

## 9. نتائج Performance Review

قياس فعلي عبر `tests/phase24-performance.php` على قاعدة الاختبار ببيانات: 1000 طالب، 10 مدربين، 100 كورس، 1000 درس، 3000 تسجيل، 10000 تقدم، 200 واجب، 1600 تسليم، 100 اختبار، 500 محاولة، 5000 إشعار، 300 سؤال. كل قياس 3 مرات والمعلن هو الوسيط:

| العملية | الوسيط | الحد الأقصى | الميزانية |
|---|---|---|---|
| تحليلات الإدارة الكاملة (`LearningInsights::forAdmin`) | 326.9ms | 354.1ms | 5000ms |
| تحليلات المدرب (10 كورسات) | 39.4ms | — | 3000ms |
| صفحة Timeline لطالب في 3 كورسات | 4.5ms | — | 2000ms |
| صفحة الإشعارات (5 عناصر، 2 غير مقروء) | 1.9ms | — | 1500ms |
| قائمة واجبات الطالب | 10.1ms | — | 2000ms |
| بحث الأسئلة | 1.6ms | — | 1500ms |
| بحث الدروس | 10.9ms | — | 2000ms |
| تقدم الهدف | 0.4ms | — | 1000ms |

- ذروة الذاكرة: 16MB (الحد 256MB).
- التنظيف تحقق من صفر بقايا بعد الاختبار (مستخدمون/كورسات/إشعارات/واجبات/اختبارات).
- لا يوجد تغيير في خطة الفهارس؛ الاستعلامات الجديدة تستخدم الفهارس القائمة وتقيد النتائج.

---

## 10. نتائج Regression

- **CLI:** جميع الحزم نجحت (القائمة في §7). الحالة الوحيدة التي تحتاج متغير بيئة هي `phase18-commerce` وتعمل 28/28 مع `NV_PAYMENTS_MOCK=1` كما هو موثق مسبقًا.
- **HTTP:** 30/30 ملف اختبار ناجح على الخادم المحلي.
- **المتصفح:** جميع اختبارات المتصفح ذات الصلة (المحدثة + المراحل 16، 21، 22، 23، 24) نجحت دون أخطاء كونسول أو طلبات فاشلة.
- **سلامة البيانات:** لم تُترك أي بيانات Fixtures أو ملفات مؤقتة بعد التشغيل (تم التحقق من خلو `tests/storage` من حالات الاختبار، و`tests/storage/temp` فارغ).
- **الإصدار:** `tests/phase9-ui.js` محدّث إلى 0.7.0 ونجح.

---

## 11. Commits

- `7f97166` — `feat: complete Phase 24 learning experience, assignment policy and admin audit`
- `6952fd1` — `test: cover Phase 24 services, HTTP flows, browser UI, backup drill and scale`
- `eb9b55c` — `docs: publish 0.7.0 changelog, production notes and Phase 24 report`
- Commit تحديث حالة الدفع الحالي — توثيق نتيجة الـPush في التقرير والخارطة.

---

## 12. GitHub Push Status

- تم تنفيذ Push عادي (بدون Force) إلى `origin/main`: `4f5dfe6..eb9b55c  main -> main`.
- تم التحقق من تطابق HEAD المحلي والبعيد: `eb9b55c8eb08f18aa1c157697bb5f55dd72fde7a`.
- شجرة العمل نظيفة، ولم يُجرَ أي Force Push أو حذف نسخ احتياطية أو `git reset --hard`/`git clean`.
- ملاحظة: commit تحديث حالة الدفع (الوثائق فقط) يُدفع عاديًا بعده ويُتحقق من التطابق النهائي.

---

## 13. Version الجديدة

- الإصدار: **`0.7.0`** في `config/config.php` (السابق `0.6.0`).
- محدث في: `README.md`, `ARCHITECTURE.md`, `CHANGELOG.md`, `PROJECT_STATUS.md`, `docs/HOSTING_DEPLOYMENT.md`, `docs/PROJECT_COMPLETION_ROADMAP.md`, `tests/phase9-ui.js`.

---

## 14. ما تم اختباره فعليًا

- تسجيل دخول حقيقي في المتصفح بثلاثة أدوار (مدرب/مشرف/طالب) على خادم الاختبار.
- إنشاء واجب بسياسة (PDF+ZIP، 3 ميجابايت، محاولة واحدة) عبر نموذج المدرب ثم ظهوره في القائمة والتفاصيل وفي واجهة الطالب مع `accept=".pdf,.jpg"` وسياسة الواجب.
- فلترة سجل التدقيق حسب `assignment.update` ووجود رقم الواجب المنشأ والتسمية العربية.
- فلترة الإشعارات بالنوع/الحالة، ثم تنفيذ «قراءة الكل» والتحقق من تحول غير المقروء إلى 0 وظهور رسالة النجاح.
- فلترة الـTimeline على الدروس والتحقق من عنوان الدرس ووسم «أكمل الدرس» ولون الفلتر النشط.
- عرض `student/goals` و`student/dashboard` و`search?type=questions` ونتائج البحث.
- فحص التخطيط والتباين والانعكاس RTL بعروض 360/390/430/768/1440 وفي الثيمين الفاتح والداكن على صفحات الطالب/المدرب/المشرف، مع صفر تجاوز أفقي وصفر أخطاء تباين وصفر أخطاء كونسول/شبكة.
- تشغيل اختبار المتصفح `phase16-assignment-ui` الكامل: إنشاء واجب، تسليم ملفين خاصين، تصحيح، محاولة ثانية، أفضل درجة، ومنع تحميل طالب آخر.
- تنفيذ دورة نسخ احتياطي واستعادة فعلية على قاعدة الاختبار: 62 جدولًا، 9986 صفًا، تطابق `CHECKSUM TABLE`، وترميز عربي سليم، ثم إسقاط قاعدة الاستعادة والتنظيف.
- قياس الأداء والتنظيف الكامل بعد الزرع.
- تشغيل حزم CLI وHTTP والمتصفح للانحدار.

---

## 15. ما لم يتم اختباره ولماذا

- **إرسال بريد SMTP حقيقي:** لا توجد بيانات اعتماد مزود بريد في هذه البيئة؛ الخدمة مغطاة باختبارات محلية (mock/log/تحقق الإعدادات) دون اتصال خارجي.
- **Google OAuth حقيقي:** يحتاج Client ID/Secret وRedirect URI مسجلًا لنطاق حقيقي؛ غير متوفر.
- **بوابات دفع حقيقية:** الدفع اليدوي هو المسار التشغيلي؛ Mock للاختبار فقط، وأي مزود حقيقي يحتاج عقدًا واعتمادًا وموافقة مستقلة.
- **تطبيق Migration 026 على قاعدة التشغيل:** ممنوع في هذه المرحلة دون موافقة صريحة منفصلة وفق التعليمات؛ التطبيق على الاختبار فقط.
- **نشر عام/DNS/استضافة Staging حقيقية:** لم يُطلب/يُصرح به؛ التوثيق جاهز والتنفيذ ينتظر الموافقة والبيانات.
- **اختبارات المتصفح القديمة للمراحل 5–9:** لم تُعد تشغيلها كلها في هذه الجولة؛ المكافئات CLI/HTTP لها ناجحة، واختبارات المتصفح للمراحل المتأثرة (16، 21، 22، 23، 24) ناجحة.

---

## 16. القيود الخارجية

| القدرة | الحالة الحالية | المطلوب للتفعيل |
|---|---|---|
| البريد الفعلي | `mail.driver=log` افتراضيًا؛ `smtp` جاهز | بيانات SMTP في `config.local.php` + فتح منافذ SMTP على الاستضافة + إرسال تجريبي |
| Google Sign-In | الكود والمسارات جاهزة | Client ID/Secret + Redirect URI في `config.local.php` |
| الدفع الخارجي | الدفع اليدوي كامل؛ Mock للاختبار فقط | مزود + عقد + اعتماد + موافقة |
| Code Lab / SQL | المعاينة معزولة؛ SQL على قاعدة تدريب منفصلة في الاختبار | إنشاء قاعدة تدريب على الاستضافة وضبط `db.lab_name` |
| تنفيذ PHP للطلاب | محرر وحفظ فقط (قرار أمني) | خدمة sandbox منفصلة إن رغب المنتج |
| الاستضافة المشتركة | الكود متوافق مع XAMPP/InfinityFree ولا يحتاج بناء | التحقق من MariaDB وإصدارها، GD/WebP، ffmpeg، حدود الرفع، SMTP، `.htaccess` |

---

## 17. الخطوات المتبقية للوصول إلى Production

1. **موافقة منفصلة لتطبيق 026 على التشغيل:** أخذ نسخة احتياطية خارج جذر الويب، التحقق من الاستعادة كما في `docs/HOSTING_DEPLOYMENT.md` §16.2، ثم `php bin/migrate.php --status` و`--yes`.
2. **تهيئة `config/config.local.php` على السيرفر:** `app.env=production`, `app.debug=false`, `app.url` بـHTTPS, مفتاح `app.key`, بيانات قاعدة البيانات، وبيانات البريد/Google عند توفرها — بدون رفعها إلى Git.
3. **تهيئة الاستضافة:** رفع الملفات المتغيرة فقط، التأكد من MariaDB ≥ 10.2 وutf8mb4 وصلاحيات `storage/` و`uploads/`، وتطبيق `.htaccess`.
4. **التحقق على Staging:** تشغيل قائمة §12 في `docs/HOSTING_DEPLOYMENT.md` (المسارات العامة، تسجيل الدخول، الأدوار، الرفع، الفيديو، الشهادات) واختبار إرسال بريد فعلي إذا توفر SMTP.
5. **النسخ الاحتياطي الدوري:** جدولة نسخة قاعدة يومية خارج جذر الويب + أرشفة الوسائط الخاصة + سياسة تدوير للسجلات وسجل التدقيق.
6. **مراقبة الأداء:** إعادة قياس الاستعلامات على بيانات الإنتاج، وإضافة فهرس/أرشفة عند الحاجة، دون كسر الواجهات.
