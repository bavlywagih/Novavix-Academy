# تقرير Phase 27 — Advanced Assignments, Code Lab PHP Runtime, Attendance, Theme Manager & Learning Experience

> **التاريخ:** 2026-12-14
> **الإصدار:** `0.9.0` (السابق `0.8.0`) — تم تحديث `config/config.php` و`README.md` و`CHANGELOG.md` واختبار الإصدار في `tests/phase9-ui.js`.
> **الحكم النهائي:** **READY WITH CONDITIONS** (جاهز بشروط)
> **الفرع:** `main` — التقرير الأصلي كُتب قبل الموافقة؛ راجع «تحديث التنفيذ» أدناه.
>
> **تحديث التنفيذ (2026-12-14 بعد موافقة منفصلة):** تم Commit `f53da58` وPush إلى `origin/main`، وتطبيق `030_phase27.sql` على قاعدة التشغيل `novavix_academy` (دفعة 21) بعد Backup كامل موثق واختبار استعادة على قاعدة `_test` منفصلة. تم حذف شرطي الموضع فقط (`AFTER is_optional` و`AFTER link_url`) لأن 027/029 غير مطبقتين على التشغيل. الحالة الآن: 71 جدولًا، 27 ترحيلًا، والخدمات الأربع `supports()=true`. الترحيلات 027–029 ما زالت معلّقة. Smoke محلي غير مصادق: الصفحات العامة 200 والمحمية 302 للدخول بلا أخطاء. النشر على استضافة خارجية لم يُنفذ لعدم توفر بيانات/اعتماد استضافة؛ جُهزت حزمة رفع في `Desktop/Novavix-Phase27-Upload`.

## 1. الملخص التنفيذي

تم تنفيذ Phase 27 بالكامل فوق الأنظمة القائمة دون كسر أي وظيفة سابقة، مع الحفاظ على:
- PHP 8.0+ الأصلي + PDO + MySQL/MariaDB + Bootstrap 5 + jQuery/AJAX + Vanilla JS.
- لا Laravel، لا Composer، لا Node.js/npm في التشغيل (Node مستخدم فقط كأداة اختبار).
- الموقع عربي RTL، متوافق مع Desktop/Tablet/Mobile وLight/Dark وInfinityFree.
- عدم استخدام أي Cron أو Shell أو FFmpeg أو PHP Execution معزول غير متاح.
- عدم استخدام `eval` / `exec` / `shell_exec` / `proc_open` لتشغيل أكواد الطلاب.
- تطبيق Migration `030_phase27.sql` على قاعدة الاختبار `novavix_academy_test`؛ وبعد الموافقة المنفصلة طُبّق على قاعدة التشغيل `novavix_academy` (دفعة 21، 71 جدولًا، 27 ترحيلًا، مع بقاء 027–029 معلّقة).

النتيجة الوحيدة غير المكتملة عن قصد هي **تشغيل PHP المعزول الحقيقي**: أُبلغ عنها بصدق كـ **NOT PASS / UNAVAILABLE** لعدم وجود Sandbox خارجي مستقل ومختبر، ولم يتم تفعيل التشغيل ولا اختراع مخرجات.

## 2. حالة البنود (21 محورًا)

| المحور | الحالة | الدليل الرئيسي |
|--------|--------|----------------|
| إعادة تصميم الواجبات (بطاقات الطالب، الحالات، Modal، أساليب الحل) | منفذ ومختبر | E2E: grid/modal + `ASSIGNMENTS_SYSTEM.md` |
| إنشاء/تعديل الواجب في الإدارة + المهام (Tasks) + التحقق من مجموع الدرجات | منفذ ومختبر | `tests/phase27.php` (task normalization + create) |
| Code Lab Assignment Mode (مساحة عمل لكل مهمة، حفظ، تسليم، الحفاظ على الكود) | منفذ ومختبر | E2E Code Lab assignment mode + services |
| Snapshot غير قابل للتعديل عند التسليم | منفذ ومختبر | `tests/phase27.php` + E2E submit snapshot |
| تسليم ZIP حقيقي مع منع Zip Slip والملفات الخطرة وعدم الفك في Public | منفذ ومختبر | `tests/phase27.php`: valid + 7 negative cases |
| مساحة تصحيح المدرب (درجات المهام، الدرجة النهائية، ملاحظات مرتبطة بمهمة، تاريخ التصحيح) | منفذ ومختبر | E2E instructor review + services |
| «إرسال تفاصيل التصحيح للطالب» وظهورها للطالب بعد الإرسال فقط | منفذ ومختبر | `tests/phase27.php` + E2E student correction |
| Code Lab PHP Runner (Adapter خارجي فقط، إعدادات، لا أسرار في الواجهة) | Adapter وإعدادات منفذة، **التشغيل الحقيقي NOT PASS / UNAVAILABLE** | `PHP_RUNNER_ARCHITECTURE.md` + E2E notPass |
| Live Preview (تحديث فوري، Debounce، تشغيل يدوي، إعادة تعيين، أخطاء JS، Sandbox iframe) | منفذ ومختبر | E2E preview/error/reset + إصلاح `document.write` bridge |
| شريط أدوات الهاتف (22 رمزًا + إجراءات + تمرير أفقي + 360/390/430) | منفذ ومختبر | E2E mobile toolbar 360/390/430 |
| تصدير المشروع ZIP حقيقي مع بنية المهام وREADME وعدم تسريب الأسرار | منفذ ومختبر | E2E ZIP export (1070 bytes, entries task-21/task-22/README) |
| الحضور اليدوي للدروس (روستر، حالات، حفظ صريح، تقارير، سجل الطالب) | منفذ ومختبر | `ATTENDANCE_SYSTEM.md` + E2E attendance |
| حفظ الفاتورة PNG حقيقية مطابقة للعرض | منفذ ومختبر | E2E PNG 1800×1496 + fallback + `INVOICE_PNG_EXPORT.md` |
| مسارات التعلم (محطات، ترتيب، روابط كورسات، مهارات، متطلبات، تقدم) | منفذ ومختبر | E2E learning paths + services |
| إدارة مظهر الموقع (اختيار/معاينة/تفعيل/تعطيل/جدولة، Cairo) | منفذ ومختبر | E2E themes + services |
| مظهر انطلاقة 2027 (هوية، RTL، جزيئات، Toggle، تفضيلات الحركة، نافذة زمنية) | منفذ ومختبر | E2E theme + 33 screenshot |
| إعادة ترتيب أقسام الصفحة الرئيسية | منفذ ومختبر | E2E homepage order + إصلاح `$nvTheme` fallback |
| التجاوب 360/390/430/768/1366/1920 | منفذ ومختبر | E2E responsive + screenshots 30–33 |
| Migration 030 وقاعدة البيانات | مطبقة على Test فقط؛ Runtime غير ممسوحة | `DATABASE_MIGRATIONS.md` |
| الأمان (CSRF/XSS/SQLi/IDOR/صلاحيات/رفع/ZIP/جلسات/عزل) | منفذ ومختبر | `SECURITY_AUDIT.md` + negative E2E |
| الاختبارات واللقطات والتوثيق | مكتملة (65 pass / 0 fail / 1 notPass، 33 shot، 14 مستندًا) | `TEST_RESULTS.md` + `SCREENSHOT_INDEX.md` |

## 3. إصلاحات حقيقية اكتُشفت أثناء المراجعة والاختبار

1. **مظهر 2027 لم يظهر في محتوى الصفحة الرئيسية:** `View::render` يجهّز محتوى الصفحة قبل تعيين `$nvTheme` في الـ Layout؛ أضيف Fallback في `app/Views/site/home.php` باستخدام `ThemeManager::current()`.
2. **Live Preview لا يتحدث بعد أول تشغيل / فقدان مراقبة الأخطاء:** `document.open/write/close` كان يمحو Listener وConsole/Error Hooks في Shell؛ أصبح كل تشغيل يعيد تحميل Shell داخل نفس الـ iframe مع حقن Bridge مستقل في المستند المكتوب قبل سكربتات الطالب.
3. **تأكيد حذف مزدوج لمرحلة مسار التعلم:** نموذج الحذف كان يحمل `data-confirm` (يعترضه `phase14.js` بنافذة `<dialog>`) مع `onsubmit="confirm(...)"` أصلي؛ أزيل التأكيد الأصلي وبقي تأكيد الموقع الموحد.
4. **تباين ألوان ضعيف في الوضع الليلي لصفحات Phase 27 الجديدة:** ملف `assets/css/phase27.css` كان يستخدم متغيرات غير معرّفة (`--card`, `--line`, `--muted`, `--accent`, `--bg-2`) مع Fallback أبيض وSelector خاطئ `body.theme-dark`؛ تم استبدالها بمتغيرات الموقع الحقيقية `--nv-*` و`[data-bs-theme="dark"]`، وتأكد التباين بلقطات جديدة لصفحات الحضور والمسارات وإدارة المظهر ومشغل PHP.

## 4. ملفات رئيسية مضافة/معدلة

- **جديد:** `app/Services/AssignmentPhase27.php`، `AssignmentPhase27` ضمن دورة الواجبات، `app/Services/Attendance.php`، `app/Services/PathStages.php`، `app/Services/ThemeManager.php`، `app/Controllers/AdminPathStagesController.php`، `AdminPhpRunnerController.php`، `AdminThemeController.php`، `AttendanceController.php`، `app/Views/admin/learning-paths/stages.php`، `app/Views/admin/php_runner/index.php`، `app/Views/admin/themes/index.php`، `app/Views/attendance/*`، `app/Views/student/attendance.php`، `assets/css/phase27.css`، `assets/css/theme-2027.css`، `assets/js/attendance.js`، `assets/js/invoice-png.js`، `assets/js/theme-2027.js`، `database/migrations/030_phase27.sql`، `tests/phase27.php`، `tests/phase27-e2e.js`، `tests/phase27-e2e-fixture.php`، `docs/phase27/*`.
- **معدل:** `app/routes.php`، `app/Controllers/CodeLabController.php`، `AdminAssignmentsController.php`، `StudentAssignmentsController.php`، `PathsController.php`، `app/Services/CodeLab.php`، `CodeLabPhp.php`، `Assignments.php`، `SubmissionMedia.php`، `AdminCourseContent.php`، `CourseCatalog.php`، `Quizzes.php`، `AdminAudit.php`، الواجهات واللغة `lang/ar.php`، `assets/js/code-lab.js`، `assignments.js`، `assets/js/lesson-player.js`، `assets/js/admin-course-content.js`، `admin-paths.js`، `admin-users.js`، `tests/support/browser-session.js`، `tests/phase9-ui.js`، `config/config.php`، `README.md`، `CHANGELOG.md`.

## 5. الاختبارات المنفذة (ملخص)

| الاختبار | النتيجة |
|----------|---------|
| `C:/xampp/php/php.exe tests/phase27.php` | **16/16 PASS** |
| `node tests/phase27-e2e.js` (متصفح حقيقي CDP) | **65 PASS / 0 FAIL / 1 NOT PASS** من 66، و**33 لقطة حقيقية** |
| `C:/xampp/php/php.exe tests/phase25-assignments.php` | **17/17 PASS** |
| `node tests/phase9-ui.js` | **63/63 PASS** (يشمل تثبيت الإصدار 0.9.0) |
| `tests/phase25-security.php` | **8/8 PASS** |
| `tests/runtime-guard.php` (مع `NV_GUARD_PROBE_LIVE=1`) | **21 PASS / 0 FAIL / 0 SKIP** |
| `tests/phase19-arabic-only.php` | **9/9 PASS** |
| `tests/phase24-services.php` | **14/14 PASS** |
| `php -l` على الملفات المعدلة + `node --check` | **PASS** |
| تحقق قاعدة التشغيل (قراءة فقط) | `novavix_academy`: 26 Migration، آخرها 026، لا يوجد 030، 62 جدولًا |
| تنظيف Fixture | تم؛ 0 صفوف متبقية واستعادة جدولة `newyear2027` الأصلية |

بند **NOT PASS** الوحيد:
> `27.code-lab: real isolated PHP execution (required test) — UNAVAILABLE: no tested isolated external PHP runner is configured; Code Lab settings stay server-side, UI shows php_ready=0, API returns 503 unavailable and never fabricates output. PHP editor/save/preview/export still work.`

## 6. الشروط المتبقية قبل الإنتاج (READY WITH CONDITIONS)

1. **قاعدة التشغيل:** نُفّذ بعد الموافقة المنفصلة: Backup موثق + اختبار استعادة + تطبيق 030 وحده (دفعة 21) + تحقق كامل. راجع `DATABASE_MIGRATIONS.md`. الترحيلات 027–029 ما زالت تحتاج موافقة منفصلة.
2. **PHP Runner:** لا يوجد Sandbox خارجي مستقل ومختبر؛ يجب إبقاء `php_runner.enabled=0`. عند الرغبة في التفعيل لاحقًا: تجهيز خدمة Sandbox خارجية معزولة ومختبرة أمنيًا، ضبط Endpoint وToken في `config/config.local.php` على الخادم فقط (لا في الواجهة أو Git)، ثم اختبار حقيقي ناجح قبل إعلان نجاح البند. بدون ذلك يبقى NOT PASS.
3. **النشر:** Commit `f53da58` مدفوع إلى `origin/main`. النشر على استضافة خارجية لم يُنفذ لعدم وجود بيانات اعتماد/هدف استضافة في المستودع أو البيئة؛ حزمة الرفع جاهزة في `Desktop/Novavix-Phase27-Upload` مع `UPLOAD.txt` و`CHECKSUMS.txt`.
4. **الفاتورة PNG:** تعتمد على Canvas محلي في المتصفح؛ في بيئات المتصفح القديمة جدًا يبقى Fallback مطبوعًا/تنزيل HTML كما اختبر. لا توجد خدمة توليد صور على الخادم.
5. **الاختبارات على الهاتف الحقيقي:** تم اختبار 360/390/430 عبر محاكاة CDP؛ يُنصح بجولة يدوية سريعة على جهاز حقيقي بعد النشر.

## 7. الخلاصة

المرحلة **جاهزة بشروط**: الوظائف منفذة ومغطاة باختبارات خدمات واختبار متصفح حقيقي شامل، مع بند PHP Runtime الحقيقي معلن صراحة كغير متاح حتى توفير Sandbox خارجي معزول ومختبر، وRuntime Migration غير منفذة عمدًا.
