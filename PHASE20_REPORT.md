# Phase 20 — إزالة الإنجليزية والتنظيف العربي فقط

> التاريخ: 2026-12-11 — الفرع الحالي عند `e78a041`، ولم يُنفّذ Commit أو Push.
> الإصدار ثابت: `0.5.0`.

## 1. الملخص التنفيذي

اكتمل التنظيف الفعلي للإنجليزية على مستوى التطبيق والواجهات والخدمات والاختبارات:

- حُذف ملف اللغة الإنجليزية الوحيد `lang/en.php`.
- أُزيلت مفاتيح الحقول الإنجليزية غير المستخدمة من `lang/ar.php` (27 مفتاحًا).
- أُزيل التعامل مع الحقول الإنجليزية من النماذج والحفظ والتحقق والعرض وواجهات AJAX ورسائل الأخطاء والتصدير.
- أُزيلت واجهة تبديل اللغة وملفات CSS/JS الخاصة بها، وروابط hreflang، وإعدادات اللغة الإنجليزية.
- بقي تحويل روابط `/en` القديمة إلى `/ar` فقط (`301` لـ GET/HEAD و`308` لبقية الطرق).
- حُدّثت الاختبارات لتكتب محتوى عربيًا فقط، ولا تعتمد على أي عمود `_en` باستثناء الأعمدة الإلزامية في قاعدة الاختبار (`NOT NULL`) التي تُكتب بقيمة فارغة للتوافق.
- لم تُحذف أي أعمدة من قاعدة بيانات التشغيل، ولم تُطبّق أي Migration.

## 2. الملفات الإنجليزية المحذوفة

| الملف | الحالة |
|---|---|
| `lang/en.php` | محذوف |
| `storage/temp/p20_http_fixtures.py` | ملف مؤقت أُنشئ ثم حُذف بعد الاستخدام |
| `storage/temp/p20_seed.py` | ملف مؤقت أُنشئ ثم حُذف بعد الاستخدام |
| `storage/temp/p20_audit_en.php` | سكربت قراءة فقط أُنشئ ثم حُذف بعد الاستخدام |

لا توجد ملفات مصدر أو عرض إنجليزية أخرى في المشروع.

## 3. حقول المحتوى الإنجليزية المتوقفة في التطبيق

توقف التطبيق عن:

- عرض حقول `title_en` و`summary_en` و`description_en` و`body_en` و`caption_en` و`headline_en` و`specialties_en` و`experience_en` في الواجهات.
- قراءتها أو تمريرها من النماذج إلى الخدمات.
- التحقق منها أو حفظها.
- استخدامها في البحث أو البطاقات أو صفحات الكورسات والمسارات أو لوحة الطالب أو المدير.
- تصديرها في التقارير أو ملفات CSV.
- الاعتماد عليها كبديل عند غياب الحقل العربي.

عند الحاجة إلى إدخال صف جديد في قاعدة الاختبار، تُكتب الأعمدة الإلزامية فقط بقيمة `''`، مثل:

- `nv_payment_methods.name_en`
- `nv_order_payments.method_name_en`
- `nv_roles.label_en`

وهذه كتابة توافق تقني فقط، ولا تُعرض ولا تُقرأ.

## 4. أجزاء تعدد اللغات التي أُزيلت

- محدّد اللغة في الواجهة العامة ولوحات التحكم.
- مفاتيح `lang-switch` و`lang-option` وما يرتبط بها من CSS/JS.
- حالة اللغة في الجلسة والكوكيز.
- اكتشاف لغة المتصفح والتحويل التلقائي.
- تحميل `Lang` لأي لغة غير العربية، والرجوع إلى الإنجليزية.
- روابط hreflang وSEO متعدد اللغات.
- إعدادات النسخة الإنجليزية في لوحة الإدارة.
- دوال الاتجاه المرتبطة باختيار اللغة. أُزيلت دالة `is_rtl()` غير المستخدمة، وأصبح الاتجاه ثابتًا عبر `Locale::dir() === 'rtl'`.
- اختبارات ومنافذ إنجليزية كانت تكتب أو تتحقق من `_en`.

بقي `Locale` و`Lang` و`url()` بواجهات توافق ثابتة على العربية فقط؛ معامل اللغة إن وُجد يُتجاهل أو يُثبَّت على `ar`، وذلك حفاظًا على توافق نقاط الاستدعاء الحالية دون كسرها.

## 5. الإنجليزية المتبقية والأسباب

| العنصر | السبب |
|---|---|
| `/en/... → /ar/...` | مطلوب للحفاظ على الروابط القديمة (301/308) |
| `method_name_en` و`name_en` و`label_en` في عبارات INSERT | أعمدة `NOT NULL` في قاعدة التشغيل؛ تُكتب `''` للتوافق فقط |
| معامل `locale` في `Lang` و`url()` وبعض مسارات Google OAuth | توافق تقني مع نقاط استدعاء قائمة؛ القيمة الفعلية دائمًا `ar` |
| `dir="ltr"` في البريد والتواريخ والأرقام والمعرّفات والأكواد | جزر LTR مسموحة تقنيًا |
| أسماء العلامات والتقنيات (PHP, HTML, CSS, JavaScript, Bootstrap, CodeMirror...) | أسماء تقنية مسموحة |
| اختبار `phase19-arabic-only.php` يحقن نصًا إنجليزيًا في عمود `_en` | اختبار حراسة يثبت أن الإنجليزية لا تُعرض |
| `admin-courses.php` و`phase5-ui.js` يتحققان من غياب الحقول الإنجليزية | حراسة عكسية ضد إعادة إدخالها |

## 6. Migration مستقبلية — غير مطبقة

عدد أعمدة `_en` في قاعدة التشغيل: **36 عمودًا**. أُجري فحص قراءة فقط (`SHOW COLUMNS` و`COUNT`) ولم تُنفّذ أي كتابة.

| الجدول.العمود | إجمالي الصفوف | صفوف بقيمة غير فارغة |
|---|---:|---:|
| `nv_achievements.title_en` | 8 | 8 |
| `nv_achievements.description_en` | 8 | 8 |
| `nv_assignments.title_en` | 0 | 0 |
| `nv_assignments.instructions_en` | 0 | 0 |
| `nv_coupons.name_en` | 0 | 0 |
| `nv_coupons.description_en` | 0 | 0 |
| `nv_course_announcements.title_en` | 0 | 0 |
| `nv_course_announcements.body_en` | 0 | 0 |
| `nv_course_block_images.caption_en` | 0 | 0 |
| `nv_course_categories.title_en` | 6 | 6 |
| `nv_course_categories.description_en` | 6 | 6 |
| `nv_course_content_blocks.title_en` | 0 | 0 |
| `nv_course_content_blocks.body_en` | 0 | 0 |
| `nv_course_lessons.title_en` | 2 | 2 |
| `nv_course_lessons.description_en` | 2 | 0 |
| `nv_course_sections.title_en` | 2 | 2 |
| `nv_course_sections.summary_en` | 2 | 2 |
| `nv_courses.title_en` | 1 | 1 |
| `nv_courses.summary_en` | 1 | 1 |
| `nv_courses.description_en` | 1 | 0 |
| `nv_instructor_profiles.headline_en` | 0 | 0 |
| `nv_instructor_profiles.specialties_en` | 0 | 0 |
| `nv_instructor_profiles.experience_en` | 0 | 0 |
| `nv_learning_paths.title_en` | 0 | 0 |
| `nv_learning_paths.summary_en` | 0 | 0 |
| `nv_learning_paths.description_en` | 0 | 0 |
| `nv_notifications.title_en` | 0 | 0 |
| `nv_notifications.body_en` | 0 | 0 |
| `nv_order_payments.method_name_en` | 0 | 0 |
| `nv_order_payments.instructions_en` | 0 | 0 |
| `nv_order_payments.details_en` | 0 | 0 |
| `nv_payment_methods.name_en` | 0 | 0 |
| `nv_payment_methods.instructions_en` | 0 | 0 |
| `nv_payment_methods.details_en` | 0 | 0 |
| `nv_permissions.label_en` | 11 | 11 |
| `nv_roles.label_en` | 4 | 4 |

### البيانات التي تحتاج قرارًا قبل أي Migration مستقبلية

- `nv_achievements`: 8 صفوف فيها عنوان ووصف إنجليزيان.
- `nv_course_categories`: 6 صفوف فيها عنوان ووصف إنجليزيان.
- `nv_permissions`: 11 تسمية إنجليزية.
- `nv_roles`: 4 تسميات إنجليزية.
- `nv_courses`: صف واحد فيه عنوان وملخص إنجليزيان.
- `nv_course_sections`: صفان فيهما عنوان وملخص إنجليزيان.
- `nv_course_lessons`: صفان فيهما عنوان إنجليزي.

الخطة المقترحة قبل أي تنفيذ مستقبلي:

1. نسخة احتياطية كاملة لقاعدة التشغيل.
2. تصدير هذه القيم إلى ملف مراجعة/ترجمة.
3. قرار صريح: حذف الأعمدة أم إبقاؤها كأرشيف.
4. Migration منفصلة، بعد موافقة مستقلة، مع خطة رجوع.
5. عدم استخدام `DROP COLUMN` قبل تأكيد عدم وجود أي كود قديم يعتمد عليها.

## 7. نتائج الاختبارات

أُعيد تشغيل جميع المجموعات بعد التنظيف:

| المجموعة | النتيجة |
|---|---:|
| اختبارات PHP CLI (الأساسية + النطاقات) | 509/509 |
| اختبارات HTTP | 312/312 |
| اختبارات واجهة JS الثابتة | 578/578 |
| اختبارات المتصفح الحقيقية | 40/40 |
| **الإجمالي** | **1439/1439** |

التفاصيل البارزة:

- `run.php`: 26/26، و`auth`: 24/24، و`google-oauth`: 27/27.
- لوحة الإدارة: `admin-services` 23/23، `admin-users` 38/38، `admin-courses` 40/40.
- الكورسات والمسارات: `course-public` 11/11، `phase5` 24/24، `phase6` 18/18، `phase7` 17/17، `phase8` 18/18.
- الطالب والتقدم: `phase12-student` 14/14، `phase14-services` 13/13، `phase15-player` 13/13، `phase17-insights` 9/9.
- المدفوعات: `phase9-orders` 29/29، `phase18-commerce` 28/28، `phase18-coupon-preview` 14/14.
- HTTP: `http-phase12` 15/15، `http-phase14` 14/14، `http-phase17` 7/7، `http-phase9` 27/27، `http-seo` 5/5، `http-admin-course-content` 10/10.
- المتصفح: `phase15-browser` 24/24، `phase17-browser` 9/9، `phase18-browser` 7/7.
- اختبار العرض 49/49 على العروض: 320، 375، 390، 768، 1024، 1200، 1440 لصفحات `/ar/`، `/ar/courses`، صفحة الكورس، `/ar/paths`، `/ar/login`، `/ar/register`، `/ar/search`.
- تحويل `/en/courses`: GET يعيد 301 إلى `/ar/courses`، وPOST يعيد 308 إلى نفس الوجهة.
- لا أخطاء PHP أو JavaScript أو HTTP 500 أثناء التشغيل.
- `php -l` نظيف لكل ملفات PHP المعدلة، و`node --check` نظيف لكل ملفات JS المعدلة.

## 8. عدادات التعديل

بالنسبة لشجرة العمل الحالية مقابل `e78a041` (تشمل تعديلات Phase 18 وFollow-up وPhase 19 غير المرفوعة سابقًا، إضافة إلى Phase 20):

- ملفات متعقبة معدلة: **171**
- ملفات متعقبة محذوفة: **1** (`lang/en.php`)
- ملفات جديدة غير متعقبة: **18** (منها هذا التقرير، ومعظم الباقي من Phase 18/19: Commerce، Coupons، تقارير، اختبارات Phase 18/19)
- لم يُنشئ Phase 20 أي ملف مصدر جديد دائم.

لا يمكن فصل عدد تعديلات Phase 20 وحدها عن Phase 18/19 بدقة لأنها كلها غير مُودعة في Commit، لكن Phase 20 ركّز على الاختبارات و`lang/ar.php` و`app/helpers.php` و`app/Core/Locale.php`.

## 9. حالة Git

- HEAD قبل: `e78a041`
- HEAD بعد: `e78a041` (لم يتغير)
- لم يُنفّذ `git add`، ولا `git add .`، ولا Commit، ولا Push.
- لا أوامر Git مدمرة.

## 10. قاعدة بيانات التشغيل والإصدار

- قاعدة التشغيل `novavix_academy` لم تُعدّل: كل الاستعلامات كانت قراءة فقط (`SHOW COLUMNS` و`COUNT`).
- لم يُنفّذ `DROP COLUMN` ولا أي Migration.
- جميع الاختبارات عملت على `novavix_academy_test` فقط.
- الإصدار `0.5.0` لم يتغير.
- لا حذف أو تعديل لأي بيانات حقيقية.

## 11. شرط التوقف

الجزء الخطير الوحيد المتبقي هو أعمدة `_en` في قاعدة التشغيل. لم يُحذف منها شيء، ولم تُطبّق أي Migration. تقرير القسم 6 جاهز لمراجعتك، وأي تنفيذ مستقبلي يحتاج موافقة مستقلة.
