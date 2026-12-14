# نظام الواجبات المتقدم — Phase 27

## نظرة عامة

يعيد Phase 27 بناء تجربة الواجبات للطالب والإدارة والمدرب فوق نظام الواجبات القائم (Phase 16C + Phase 25.6)، مع إضافة المهام (Tasks)، وCode Lab Assignment Mode، ولقطات Snapshot غير قابلة للتعديل، وتسليم ZIP آمن، ومساحة تصحيح متقدمة مرتبطة بالمهام.

الملفات الرئيسية:
- `app/Services/AssignmentPhase27.php` (منطق المهام، Snapshot، التصحيح، التذاكر)
- `app/Services/Assignments.php` (دورة الواجبات القائمة والموسعة)
- `app/Services/SubmissionMedia.php` و`CodeLab.php` (حفظ التحقق من الملفات وZIP)
- `app/Controllers/AdminAssignmentsController.php` و`StudentAssignmentsController.php` و`InstructorAssignmentsController.php`
- `app/Views/student/assignments.php`، `app/Views/admin/assignments/detail.php`، `_form.php`، `app/Views/instructor/assignments/*`
- `assets/js/assignments.js` و`assets/js/code-lab.js` و`assets/css/phase27.css`
- Migration: `database/migrations/030_phase27.sql` (Test فقط)

## 1. بطاقات الواجبات للطالب

صفحة `/ar/student/assignments` تعرض شبكة بطاقات تحتوي:
- عنوان الواجب، الكورس، الدرس المرتبط، تاريخ النشر، تاريخ التسليم النهائي.
- الحالة الحالية، الدرجة، وزر **«حل الواجب»**.

الحالات المدعومة:
`لم يبدأ` / `لم يتم التسليم` / `تم التسليم` / `قيد التصحيح` / `تم التصحيح` / `متأخر` / `يحتاج إعادة تسليم`.

عند الضغط على «حل الواجب» يفتح **Modal** يعرض:
- متطلبات الواجب وتعليماته المنقّاة من HTML الخطير (Sanitization).
- المهارات/التعليمات وطريقة التسليم المتاحة:
  - **«حل الواجب في Code Lab»** عند تفعيل Code Lab Assignment Mode.
  - **«رفع ملف ZIP للتسليم»** عند السماح بذلك.
- حالة المحاولات والملاحظات النهائية.

اختبار E2E يتحقق من وجود بطاقة الواجب داخل Fixture، الحالة، بيانات Meta، زر الحل، ولقطة `08-student-assignments-grid.png` و`09-student-assignment-modal.png`.

## 2. الإدارة: إنشاء/تعديل الواجب والمهام

نموذج الإدارة (`/ar/admin/assignments`) يدعم:
- تاريخ النشر (`publish_at`) وتاريخ التسليم النهائي.
- الدرجة النهائية.
- تعليمات Rich-Text مع Sanitization على الخادم.
- طرق التسليم: ملفات / روابط / نص / ZIP / Code Lab (وفق الحقول المضافة `allow_zip`, `allow_code_lab`, `publish_at`).
- **المهام (Tasks):** عنوان، وصف، ملفات مطلوبة، ملاحظات، درجة اختيارية لكل مهمة.
- إضافة/حذف/تعديل/إعادة ترتيب المهام (`sort_order`).
- التحقق من مجموع درجات المهام (`max_score`) مقابل الدرجة النهائية.

تم اختبار التحقق في `tests/phase27.php`:
- تطبيع المهام، حدود الدرجات، المجموع، وتنظيف HTML (إزالة XSS).
- حذف الصفوف المحذوفة من النموذج.
- حفظ `publish_at` وطرق التسليم.

## 3. Code Lab Assignment Mode

عند فتح واجب مرتبط بـ Code Lab:
- يُنشأ مشروع Code Lab واحد لكل (طالب + واجب) وفق قيد فريد `uq_lab_projects_assignment (user_id, assignment_id)`.
- يبدأ المشروع بمجلدات وملفات البداية لكل مهمة (`task-<id>/...`).
- مساحة العمل تعرض المهام، حالة كل مهمة، الملفات المطلوبة، والحفظ التلقائي/اليدوي.
- يُحافظ على الكود غير المحفوظ عند التنقل/تغيير المهام حسب منطق `code-lab.js`.
- زر التسليم يفتح تأكيدًا ثم ينشئ **Snapshot** غير قابل للتعديل.

اختبارات E2E:
- `task1`/`task2` workspace، حالة كل مهمة، الملفات المطلوبة، الصورة `10-code-lab-workspace.png`.
- تعديل القيمة وإعادة حفظها قبل التسليم للتحقق من حفظ فعلي (`is-saved`) ثم التسليم.
- تأكيد التسليم يعرض الملفين ضمن المحاولة الأولى.

## 4. Snapshot التسليم

عند التسليم:
- يُحفظ Snapshot كامل في `nv_assignment_snapshots` (`files_json`, `files_count`, `total_bytes`, `project_id`, `assignment_id`, `user_id`).
- يُربط التسليم بـ `snapshot_id` مع `source` (`code_lab` أو `upload`) و`zip_entries_json`.
- Snapshot **غير قابل للتعديل**؛ أي محاولة جديدة تنشئ Attempt جديدًا وفق حد المحاولات المسموح.

اختبارات `tests/phase27.php`:
- التحقق من إلزامية الملفات المطلوبة.
- حفظ التعديلات غير المحفوظة ضمن Snapshot.
- ثبات Snapshot وحد المحاولات (`max attempts`).

## 5. تسليم ZIP حقيقي وتحقق أمني

رفع ZIP يتم عبر:
- التحقق من MIME/الحجم/صحة الأرشيف عبر `ZipArchive`.
- رفض المسارات الخبيثة: `.`/`..`، المسارات المطلقة، رموز Windows، الملفات الخطرة (PHP/Shell/HTML executable حسب السياسة)، الملفات المضغوطة المتداخلة غير المسموح بها، والأرشيفات المزيفة.
- عدم استخراج الملفات إلى `public/` أو أي مسار عام؛ تُخزن الملفات المختارة آمنًا تحت التخزين الخاص مع أسماء آمنة.
- احترام مفتاح `allow_zip` على الواجب.

اختبارات `tests/phase27.php`:
`ZIP validation rejects traversal, absolute paths, dangerous files and fake archives` — حالة صحيحة + 7 حالات سلبية + حفظ آمن.
واختبار E2E لتصدير ZIP المشروع يتحقق من صحة الأرشيف ودخوله (راجع `CODE_LAB_IMPROVEMENTS.md`).

## 6. مساحة تصحيح المدرب

من صفحة تفاصيل التسليم للمدرب/الإدارة:
- عرض Snapshot والكود المحفوظ وملفات كل مهمة.
- نموذج تصحيح لكل مهمة: الدرجة، ملاحظات المهمة، الحالة (`pending`/`graded`).
- درجة نهائية، خصومات، أخطاء، حلول بديلة، نصائح، وملاحظات متعددة يمكن ربطها بمهمة معينة (`task_id`).
- حفظ تاريخ التصحيح في `nv_assignment_grade_history` (`actor_id`, `action`, `score`, `task_scores_json`, `feedback`).
- زر **«إرسال تفاصيل التصحيح للطالب»**:
  - قبل الإرسال: الملاحظات/التصحيح تُحفظ بـ `is_visible=0` ولا تظهر للطالب.
  - عند الإرسال: تضبط `is_visible=1` و`sent_at`، وتُرسل إشعارًا داخليًا (بدون بريد حقيقي).
  - يمكن للمدرب إرسال تصحيحات متعددة مع بقاء التاريخ كاملًا.

اختبارات E2E:
- `17-instructor-assignment-workspace.png` يعرض Snapshot وصفوف المهام.
- تعبئة درجتين (45/40) ودرجة نهائية 85 وملاحظتين مرتبطتين بمهمتين.
- تأكيد الإرسال ثم Flash وتاريخ 8 عناصر وحفظ الدرجات.
- `18-correction-confirm-dialog.png` و`19-instructor-assignment-history.png`.

## 7. رؤية الطالب للتصحيح

- لا يرى الطالب أي تصحيح قبل إرساله (`is_visible=0`).
- بعد الإرسال تظهر له:
  - درجته النهائية وحالة `تم التصحيح`.
  - درجات المهام وتغذية راجعة لكل مهمة.
  - أسباب الخصم، الأخطاء، الحلول البديلة، النصائح، وملاحظات المدرب المرتبطة بالمهام.
  - عدد المحاولات وإمكانية إعادة فتح التفاصيل لاحقًا حتى بعد إعادة التحميل.
- لا يستطيع الطالب تعديل درجاته/ملاحظاته؛ POST إلى مسار التصحيح من حساب الطالب يرجع 403 ويبقى التصحيح محفوظًا.

الاختبارات: `20-student-assignment-correction.png` و`27.student-correction` في E2E.

## 8. الأمان والصلاحيات

- الملكية: الطالب لا يفتح واجب طالب آخر أو مشروع Code Lab آخر (302/404/403 حسب المسار).
- المدرب مقيّد بالكورسات/الواجبات التابعة له؛ مدرب خارجي يُمنع (403/404).
- CSRF على كل POST (تسليم، حفظ ملفات، تصحيح، إرسال تصحيح، حذف/إعادة ترتيب المهام).
- XSS: تنظيف تعليمات Rich-Text ومخرجات الملاحظات بـ `e()` في العرض؛ اختبار `task normalization ... XSS stripped`.
- SQLi: كل الاستعلامات Prepared عبر `Database`.
- لا يمكن للطالب تجاوز حد المحاولات أو تعديل Snapshot أو إرسال تصحيح لنفسه.

## 9. الجداول المرتبطة (030)

- `nv_assignment_tasks`
- `nv_assignment_snapshots`
- `nv_assignment_submission_tasks`
- `nv_assignment_feedback` (مع `kind`, `task_id`, `is_visible`, `sent_at`)
- `nv_assignment_grade_history`
- أعمدة مضافة: `nv_assignments.publish_at/allow_zip/allow_code_lab`، `nv_assignment_submissions.snapshot_id/source/zip_entries_json`، `nv_lab_projects.assignment_id` بقيد فريد.

## 10. الحدود الحالية

- التصحيح لا يرسل بريدًا حقيقيًا؛ الإشعار داخلي فقط (التزامًا بعدم إرسال رسائل حقيقية).
- تشغيل PHP داخل الواجبات يخضع لقيود PHP Runner الموثقة في `PHP_RUNNER_ARCHITECTURE.md` (غير متاح بدون Sandbox خارجي).
- Migration 030 غير مطبقة على قاعدة التشغيل.
