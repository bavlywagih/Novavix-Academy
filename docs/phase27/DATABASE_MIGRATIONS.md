# ترحيلات قاعدة البيانات — Phase 27

## قاعدة الاختبار مقابل قاعدة التشغيل

- **قاعدة الاختبار:** `novavix_academy_test` — تم تطبيق `030_phase27.sql` عليها فقط.
- **قاعدة التشغيل:** `novavix_academy` — بعد الموافقة المنفصلة (2026-12-14):
  - Backup كامل موثق: `C:/xampp/novavix_backups/novavix_academy_20261214_211504_pre030_apply.sql` (+ تقرير `verify_20261214_211504_apply030.json`).
  - تم اختبار استعادة النسخة على قاعدة `_test` منفصلة ومطابقة 62 جدولًا / 288 صفًا وCHECKSUM بالكامل.
  - طُبّق `030_phase27.sql` مرة واحدة (دفعة 21) مع حذف شرطي الموضع فقط (`AFTER is_optional` من 029 و`AFTER link_url` من 027) لأنهما يشيران لأعمدة غير موجودة؛ كل الجداول والأعمدة والقيود والبذور مطابقة.
  - النتيجة: 27 ترحيلًا، 71 جدولًا (62 + 9)، الخدمات الأربع `supports()=true`، بيانات الجداول القائمة محفوظة، والترحيلات 027–029 ما زالت معلّقة.
  - خطة الرجوع: `C:/xampp/novavix_backups/ROLLBACK_030_20261214_211504.md`.

## ملف الترحيل: `database/migrations/030_phase27.sql`

الترحيل إضافي (Additive) ولا يحذف/يعدّل بيانات قائمة بشكل مدمّر.

### 1. تعديلات جداول قائمة

| الجدول | الإضافة |
|--------|---------|
| `nv_assignments` | `publish_at DATETIME NULL`، `allow_zip TINYINT(1) DEFAULT 1`، `allow_code_lab TINYINT(1) DEFAULT 1` + فهرس `idx_assignments_publish (is_published, publish_at)` |
| `nv_assignment_submissions` | `snapshot_id BIGINT UNSIGNED NULL`، `source VARCHAR(16) DEFAULT 'upload'`، `zip_entries_json MEDIUMTEXT NULL` + فهرس `idx_submissions_snapshot` |
| `nv_lab_projects` | `assignment_id BIGINT UNSIGNED NULL` + قيد فريد `uq_lab_projects_assignment (user_id, assignment_id)` + FK `ON DELETE SET NULL` |
| `nv_course_lessons` | `attendance_mode VARCHAR(16) DEFAULT 'none'` |

### 2. جداول جديدة

| الجدول | الغرض | قيود/فهارس رئيسية |
|--------|-------|--------------------|
| `nv_assignment_tasks` | مهام كل واجب (عنوان، وصف، ملفات مطلوبة، ملاحظات، درجة، ترتيب) | FK `assignment_id` → `nv_assignments` ON DELETE CASCADE، فهرس `(assignment_id, sort_order, id)` |
| `nv_assignment_snapshots` | لقطات ملفات التسليم غير القابلة للتعديل | FK إلى الواجب/المستخدم/المشروع، فهارس للمالك والمشروع |
| `nv_assignment_submission_tasks` | درجة/تغذية راجعة/ملفات لكل مهمة داخل تسليم | FK إلى التسليم والمهمة، فهارس |
| `nv_assignment_feedback` | ملاحظات المدرب/التصحيح (نوع، مهمة مرتبطة، ظهور، إرسال) | `kind`, `task_id`, `is_visible`, `sent_at`، فهارس تسليم/واجب-مستخدم/مؤلف/مهمة |
| `nv_assignment_grade_history` | تاريخ التصحيح الدرجات والتغييرات | FK إلى التسليم والمستخدم، فهرس `(submission_id, created_at)` |
| `nv_attendance_records` | سجلات الحضور اليدوي | **UNIQUE** `(student_id, lesson_id, attendance_date)` يمنع التكرار + فهارس كورس/طالب/درس |
| `nv_learning_path_stages` | محطات مسار التعلم | FK إلى `nv_learning_paths` ON DELETE CASCADE، فهرس `(path_id, sort_order, id)` |
| `nv_learning_path_stage_courses` | ربط المحطات بالكورسات | PK مركب `(stage_id, course_id)`، فهارس ترتيب/كورس، FKs متتالية |
| `nv_themes` | مدير المظاهر والجدولة | UNIQUE `theme_key`، فهرس `(is_enabled, starts_at, ends_at)` |

### 3. بيانات البذور (Idempotent `INSERT IGNORE`)

- جدول `nv_themes`:
  - `base` — المظهر الأساسي (`is_base=1`, `is_enabled=1`, بلا جدولة, sort 0).
  - `newyear2027` — «انطلاقة 2027» (`is_base=0`, `is_enabled=1`, `starts_at='2026-12-20 00:00:00'`, `ends_at='2027-01-07 23:59:59'`, sort 10).
- جدول `nv_settings`:
  - `php_runner.enabled=0`, `php_runner.endpoint=''`, `php_runner.timeout_seconds=8`, `php_runner.memory_mb=64`, `php_runner.output_bytes=20000`, `php_runner.php_version=8.0`.
  - `theme.active_key=''`, `theme.default_key='base'`.
  - لا توجد أي أسرار أو Tokens في البذور.

## حالة قاعدة الاختبار بعد التنظيف

- الترحيل 030 مطبق ضمن دفعة ترحيل (آخر دفعات ظهرت 24 و23 و22).
- Fixture الخاص بـ E2E نُظّف بالكامل بعد الاختبار:
  - مستخدمو Fixture (`phase27.e2e.06f9e57e.*`) = 0
  - الكورس 8230 = 0
  - الواجب 1449 = 0
  - المسار `p27-e2e-path-06f9e57e` = 0
  - الطلب 1087 = 0
- تمت استعادة جدولة مظهر `newyear2027` الأصلية:
  `is_enabled=1`, `starts_at='2026-12-20 00:00:00'`, `ends_at='2027-01-07 23:59:59'`.

## خطوات التطبيق على قاعدة التشغيل (تمت بعد الموافقة المنفصلة)

1. أخذ نسخة احتياطية كاملة موثقة لقاعدة `novavix_academy` والتحقق من سلامتها/إمكانية الاستعادة.
2. إيقاف الكتابة/النشر مؤقتًا إن أمكن.
3. تشغيل الترحيل عبر أداة الترحيل المعتمدة في المشروع (مع حماية RuntimeGuard) وبموافقة صريحة منفصلة.
4. التحقق من:
   - وجود 9 جداول جديدة + 4 جداول قائمة معدلة بالأعمدة والقيود المذكورة أعلاه.
   - عدد الترحيلات يصبح 27 وآخرها `030_phase27.sql`.
   - بذور `nv_themes` و`nv_settings` موجودة.
   - سلامة الصفحات الرئيسية/الواجبات/الحضور/المظهر.
5. خطة الرجوع: استعادة النسخة الاحتياطية؛ أو إزالة الجداول/الأعمدة الجديدة يدويًا (غير موصى به بعد وجود بيانات).

## ملاحظات توافق

- الترحيل متوافق مع MariaDB/MySQL 8 وInfinityFree (InnoDB + utf8mb4_unicode_ci).
- الكود الحالي يتحقق من وجود الجداول/الأعمدة قبل استخدامها حيث يلزم، لكن الميزات الجديدة تحتاج 030 لتوفر كامل الوظائف.
- لا تعديل على `026_assignment_policy.sql` أو أي ترحيل سابق.
