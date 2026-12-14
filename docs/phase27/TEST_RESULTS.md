# نتائج الاختبارات — Phase 27

> التاريخ: 2026-12-14 — البيئة: XAMPP محلي، PHP CLI `C:/xampp/php/php.exe` (8.0.30)، خادم اختبار `http://127.0.0.1:8099` بقاعدة `novavix_academy_test`، ومتصفح Chromium عبر CDP `http://127.0.0.1:9333`.
> جميع الاختبارات استخدمت Fixture معزولًا في قاعدة الاختبار فقط، وتم تنظيفه بعد الجولة النهائية.

## 1. ملخص النتائج النهائية

| المجموعة | الأمر | النتيجة |
|----------|-------|---------|
| خدمات Phase 27 | `C:/xampp/php/php.exe tests/phase27.php` | **16 passed / 0 failed / 16 total** |
| E2E متصفح حقيقي | `node tests/phase27-e2e.js` | **65 passed / 0 failed / 1 notPass / 66 total — 33 screenshots** |
| انحدار الواجبات | `C:/xampp/php/php.exe tests/phase25-assignments.php` | **17 passed / 0 failed** |
| اختبار الإصدار والواجهة | `node tests/phase9-ui.js` | **63 passed / 0 failed** |
| أمان المنصة | `C:/xampp/php/php.exe tests/phase25-security.php` | **8 passed / 0 failed** |
| حماية Runtime CLI | `NV_GUARD_PROBE_LIVE=1 C:/xampp/php/php.exe tests/runtime-guard.php` | **21 passed / 0 failed / 0 skipped** (يشمل فحص Live بقراءة فقط) |
| عربي فقط | `C:/xampp/php/php.exe tests/phase19-arabic-only.php` | **9/9 passed** |
| خدمات Phase 24 | `C:/xampp/php/php.exe tests/phase24-services.php` | **14 passed / 0 failed** |
| فحص صياغة PHP | `php -l` على الملفات المعدلة الرئيسية | PASS |
| فحص صياغة JS | `node --check` | PASS |
| تنظيف Fixture | `php tests/phase27-e2e-fixture.php cleanup` | cleaned (0 صفوف Fixture، الجدولة الأصلية مستعادة) |
| تحقق Runtime DB (قراءة فقط) | استعلام PDO مباشر | `novavix_academy`: 26 migration، آخرها 026، 0 وجود لـ030، 62 جدولًا |

نتيجة E2E في سجل التشغيل:
```
Phase 27 E2E: passed=65 failed=0 notPass=1 total=66 screenshots=33
```
(رمز الخروج 0 لأن معيار الفشل هو `failed > 0`؛ حالة notPass مسجلة بوضوح.)

## 2. البند الوحيد NOT PASS (نتيجة صادقة)

```
NOT PASS [27.code-lab] real isolated PHP execution (required test)
[UNAVAILABLE: no tested isolated external PHP runner is configured;
Code Lab settings stay server-side, UI shows php_ready=0, API returns 503 unavailable
and never fabricates output. PHP editor/save/preview/export still work.]
```

- لم يتم تفعيل PHP Execution للطلاب ولم يتم اختراع مخرجات.
- سبب عدم الاختبار: عدم وجود Sandbox خارجي مستقل وآمن مختبر فعليًا (شرط إلزامي في المتطلبات).
- اختبارات الخدمة تثبت أن المشغّل افتراضيًا معطل، يرفض التنفيذ بدون إعداد خارجي، ولا يسرب أي Token.

## 3. تفاصيل اختبارات الخدمة (`tests/phase27.php` — 16/16)

1. migration 030 schema available on test DB only
2. task normalization validates titles, score limits, sum and rich HTML (XSS stripped + deleted rows)
3. assignment create stores tasks, sanitized instructions, publish_at and methods
4. student list hides future-published assignment and respects enrollment
5. Code Lab assignment project created once per user/assignment with task starter files
6. snapshot submit validates required files, preserves unsaved edits, immutable
7. ZIP validation rejects traversal, absolute paths, dangerous files, fake archives (valid + 7 negative + stored archive)
8. assignment-level zip toggle blocks ZIP uploads
9. correction review validates scores, stores task feedback/notes/history & notifies only after send
10. second correction keeps history & requestResubmission reopens attempts
11. attendance roster and explicit save enforce ownership, enrolment, statuses, dates
12. attendance student history, staff report, percentage, CSV-ready rows scoped
13. learning path stages CRUD, ordering, publication, permissions
14. theme manager defaults to base outside 2027 window & evaluates Cairo time
15. base theme cannot be disabled/scheduled by admin rules & Cairo parse helper
16. PHP runner stays disabled/unavailable without external tested runner & never exposes token

## 4. أبرز حالات E2E الناجحة (حسب المجموعات)

- **المظهر 2027:** الشارة الحرفية، شارة 2027 بجانب الشعار، الجزيئات (12+5 سطح مكتب، 8+5 lowPower، 5+2 هاتف) والرموز `{ }`/`</>`/`★`، عدم وجود Canvas، toggle وlocalStorage وعدم إعادة التفعيل التلقائي، reduced-motion، إدارة المظهر والمعاينة والجدولة.
- **الصفحة الرئيسية:** ترتيب الأقسام المطلوب، بقاء Spotlight/Kurs المختار دون تصدر، الروابط، استجابة 360/768/1366/1920 بلا تجاوز.
- **الواجبات:** شبكة البطاقات، Modal بالتفاصيل وروابط Code Lab/ZIP، إنشاء/تعديل الواجب والمهام، مجموع الدرجات.
- **Code Lab:** workspace، حفظ/تسليم، preview V1→V2 دون reload، عرض خطأ `P27_BOOM` ثم مسحه، Reset، تبديل المهام، أداة رموز الهاتف 22 رمزًا وإجراءات و360/390/430، حفظ فعلي قبل التسليم.
- **الواجب/التصحيح:** تأكيد التسليم وSnapshot، مساحة المدرب، 45+40=85، 8 عناصر تاريخ، إرسال التصحيح، رؤية الطالب للتفاصيل والمراجعة بعد reload.
- **ZIP Export:** أرشيف حقيقي بحجم 1070 بايت ويحتوي `task-21/index.html`, `task-22/index.html`, `README.md` فقط.
- **الحضور:** roster للطالب المسجل فقط، Dirty دون autosave، حفظ late + note، تاريخ ثانٍ absent مستقل بلا تكرار، فلاتر وتقرير وتصدير CSV UTF-8 BOM، سجل الطالب ونسبة 50%.
- **مسارات التعلم:** محطات ظاهرة/مخفية، Timeline، تقدم الطالب ونسبة، إضافة/تعديل/إخفاء/إعادة ترتيب/حذف عبر تأكيد موحد.
- **الفاتورة PNG:** PNG حقيقي 1800×1496 (~429 KB)، اسم آمن `novavix-invoice-P27-06F9E57E.png`، Fallback مطابق.
- **الأمان السلبي:** زائر/طالب خارجي/مدرب خارجي/طالب لا يحفظ حضوره/لا يصحح واجبًا — كلها كما هو موضح في `SECURITY_AUDIT.md`.
- **صحة JS:** 0 أخطاء JS غير متوقعة عبر 6 جلسات (باستثناء خطأ المعاينة المتعمد `P27_BOOM`).

## 5. اللقطات

- تم توليد **33 لقطة شاشة حقيقية** عبر Chromium CDP في الجولة النهائية بعد إصلاح تباين الألوان وترقية الإصدار إلى 0.9.0.
- الفهرس الكامل: `docs/phase27/SCREENSHOT_INDEX.md`.
- الملفات في `docs/phase27/screenshots/`.
- تم حفظ نتائج JSON في `tests/storage/phase27-e2e-results.json`، وManifest في `tests/storage/phase27-screenshot-manifest.json`، والسجل في `tests/storage/phase27-e2e-run.log`.

## 6. إصلاحات نتجت عن الاختبار (أُعيد اختبارها)

1. `home.php`: حل `$nvTheme` داخل محتوى الصفحة الرئيسية لظهور مظهر 2027.
2. `code-lab.js` + `CodeLabController@preview`: إعادة تحميل Shell بنفس iframe + حقن bridge داخل المستند المكتوب لإصلاح تحديث المعاينة وأخطاء JS.
3. `stages.php`: إزالة `onsubmit` الأصلي المزدوج مع `data-confirm` والاعتماد على `<dialog class="nv-confirm">` الموحد.
4. `phase27.css`: استبدال المتغيرات غير المعرفة بمتغيرات `--nv-*` وتصحيح `[data-bs-theme="dark"]` لضمان التباين في الوضع الليلي.
5. تحديثات توافق اختبارات E2E (أسماء Fixture الديناميكية، انتظار حالة الحفظ، مؤشرات المعاينة، إلخ) دون إضعاف الفحوص.

## 7. الفجوات غير المغطاة

- **PHP execution معزول حقيقي:** NOT PASS / UNAVAILABLE (السبب موثق).
- **التفعيل على قاعدة التشغيل:** نُفّذ بعد الموافقة المنفصلة (Backup + استعادة _test + تطبيق 030 وحده دفعة 21 + تحقق 41/0)؛ التفاصيل في `DATABASE_MIGRATIONS.md`.
- **أجهزة هاتف حقيقية:** الاختبار عبر محاكاة CDP بمقاسات 360/390/430 وليس جهازًا فيزيائيًا.
- **البريد/الدفع الحقيقي:** لم يُرسل بريد حقيقي ولم يُفعّل دفع حقيقي التزامًا بالقيود.
- **Commit/Push/Deploy:** تم Commit `f53da58` وPush إلى `origin/main`؛ النشر الخارجي لم يُنفذ لعدم توفر بيانات الاستضافة (حزمة الرفع جاهزة على Desktop).
