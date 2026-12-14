# تقرير المرحلة 25 — ترقية المنصة، SEO، تجربة الاستخدام، Code Lab، الواجبات واكتمال قاعدة البيانات

- **المرحلة:** Phase 25
- **التاريخ:** 2026-12-14
- **الإصدار الجديد:** `0.8.0` (السابق `0.7.0`)
- **الفرع:** `main` — الريموت `https://github.com/bavlywagih/Novavix-Academy.git`
- **المكدس:** PHP 8.0.30 أصلي + MySQL/MariaDB + PDO + Bootstrap 5 + JavaScript (بدون Laravel/Composer/Node.js/npm في التطبيق؛ Node.js فقط لهارنس اختبار المتصفح القائم)

> قاعدة الاختبار `novavix_academy_test` هي التي استُخدمت في كل الاختبارات. قاعدة التشغيل `novavix_academy` لم تُكتب فيها أي بيانات اختبارية، وطُبّقت عليها Migration 026 فقط بموافقة صريحة منفصلة وبعد Backup/Restore مُتحقق منه.

---

## 1. ملخص التنفيذ

تم تنفيذ حزمة المرحلة 25 على المشروع القائم دون إعادة بناء ودون حذف بيانات أو تغييرات مستخدم:

- **25.1 تدقيق فعلي:** فحص الصفحات والمسارات والنماذج والأزرار والـAJAX والمخطط عبر متصفح Chrome CDP حقيقي على 33 صفحة/حالة × 5 عروض (360/390/430/768/1280) وثيمين فاتح/داكن، مع فحص 118 رابطًا داخليًا وفحص بنية HTML (IDs مكررة، روابط ميتة، نماذج POST بلا CSRF، صور بلا alt، RTL/lang). لم تظهر أعطال حاجزة في الواجهات أو الأزرار؛ المشاكل الفعلية المكتشفة والإصلاحات موثقة في §2–§3.
- **25.2 UI/UX:** تحسينات متجاوبة على صفحات الكورس/المشغل/الواجبات/الشهادات/الطالب/المدرب/الإدارة وقائمة Code Lab، حالات تحميل/فراغ/نجاح/خطأ/تحقق، واستخدام `<dialog>` للتأكيدات والتنبيهات.
- **25.3 SEO:** خدمة `Seo` + لوحة إدارة SEO عامة ولكل كورس، canonical/robots/noindex عبر meta و`X-Robots-Tag`، `robots.txt` و`sitemap.xml` ديناميكيان، JSON-LD حقيقي (Organization/WebSite/SearchAction/BreadcrumbList/Course/Person/Article) دون تقييمات أو أسعار وهمية، og/twitter، وفحص Core Web Vitals فعلي.
- **25.4 Code Lab:** محرر CodeMirror محلي بالوضع/الإضافات، كتابة ونسخ/لصق/تراجع/بحث/اختصارات/حفظ فوري/استعادة، معاينة HTML/CSS/JS داخل iframe معزول بـsandbox وCSP، SQL تدريبي معزول وإعادة تعيين، ومهايئ PHP خارجي **معطّل افتراضيًا** مع رسالة عدم توفر واضحة ومنع أي `eval`/`exec`/`shell_exec`/`proc_open` لكود الطالب.
- **25.5 Excel:** مولّد `XlsxWriter` أصلي (OOXML `.xlsx` حقيقي عبر ZipArchive/XML دون مكتبات خارجية) بتصميم RTL موحّد وفحص بـopenpyxl؛ وCSV يبقى `.csv` حقيقيًا.
- **25.6–25.8 الواجبات وسياسة التقييم:** مساحة واجبات كاملة، block للواجبات داخل مشغل الكورس، تسليم نصي/ملفات/روابط، مراجعة ودرجة وملاحظات وإعادة تسليم، مواعيد وpresets، واجب اختياري وإعفاءات، وسياسة تقييم قابلة للضبط لكل كورس مرتبطة باستحقاق الشهادة مع breakdown للطالب.
- **25.9 Migrations:** 027/028/029 جديدة على قاعدة الاختبار فقط (29/29، batch 23، 65 جدولًا)؛ 026 طُبّقت على التشغيل (26/26، batch 20، 62 جدولًا) بعد نسخة احتياطية واستعادة تحقق؛ 027–029 **لم تُطبّق على التشغيل** بانتظار موافقة صريحة منفصلة.
- **25.10–25.11:** تدقيق أمان آلي (توكنيزر + مسارات الكتابة + الأسرار)، فحص أداء فعلي، تدقيق متصفح شامل، تحديث الإصدار والتوثيق، واختبارات انحدار.

---

## 2. المشاكل التي اكتشفتها

| # | الصفحة/النظام | المشكلة | السبب | الإصلاح | نتيجة الاختبار |
|---|---|---|---|---|---|
| 1 | Code Lab / PHP | حالة PHP في الواجهة كانت `run=php` بينما التنفيذ المحلي ممنوع أمنيًا، واختبارات `code-lab.php` و`http-code-lab.php` تتوقع `run=none/support=edit` | تغيير غير متسق في بيانات اللغة أثناء المرحلة | إعادة `run=none/support=edit` مع `reason=php_unavailable` ورسالة عربية صريحة «تنفيذ PHP غير متاح» وسببها، وتعطيل زر التشغيل وإرجاع 503 من `/code-lab/php/execute` عند غياب المهايئ | `phase25-code-lab-ui.js` 28/28، `code-lab.php` 26/26، `http-code-lab.php` 16/16 |
| 2 | SEO / robots | `robots.txt` لم يكن يحجب مسار التحقق `/*/verify/` | قائمة disallow لم تُحدَّث بعد إضافة مسار التحقق | إضافة `Disallow: /*/verify/` في `SeoController` | `http-seo.php` 5/5، وفحص مباشر لـ`/robots.txt` |
| 3 | اختبار الانحدار `phase19-arabic-only.php` | فشل زائف: يكتشف كلمة `Language` داخل JSON-LD (`"inLanguage":"ar"`) كمحتوى إنجليزي مرئي | فحص النص الخام يشمل سكربت JSON-LD الذي يستخدم أسماء خصائص schema.org | تجاهل محتوى `<script type="application/ld+json">` فقط عند فحص النص الإنجليزي المرئي مع إبقاء فحص RTL ولغة الواجهة الصارم | 9/9 (كان 7/9) |
| 4 | التوثيق | `README.md` يذكر إصدارًا قديمًا (0.7.0)، 13 Migration/29 جدولًا، وتوفر الإنجليزية في `/en` رغم أن الموقع عربي فقط | توثيق متأخر عن المراحل 19–24 | تحديث README/ARCHITECTURE/PROJECT_STATUS/roadmap/deployment إلى 0.8.0 والحالة الفعلية (29 migration في المستودع، تشغيل 26، عربي فقط، SEO/Excel/Code Lab/التقييم) | مراجعة نصية + `phase9-ui.js` 63/63 |
| 5 | تغطية الاختبارات | لا توجد اختبارات متصفح/أداء/أمان/SEO/XLSX/سياسة تقييم شاملة للمرحلة 25 | فجوات تغطية من المراحل السابقة | إضافة 13 ملف اختبار Phase 25 (تفصيلها في §17) | جميعها ناجحة كما في §17 |
| 6 | Code Lab / i18n | عنوان لوحة نتيجة PHP غير المتاح لم يكن مفصولًا عن عنوان «تحرير فقط» | مفتاح ترجمة ناقص في واجهة النتيجة | إضافة `code_lab.result.php_unavailable_title` وربطه في `code-lab.js` و`lang/ar.php` | `phase25-code-lab-ui.js` 28/28 |

**ملاحظة تدقيق 25.1:** فحص 33 صفحة/حالة على 5 عروض × ثيمين لم يُظهر تجاوزًا أفقيًا أو تباينًا ناقصًا أو أخطاء كونسول/شبكة أو روابط داخلية مكسورة؛ لا توجد نتائج «أزرار ميتة» في الفحص البنيوي والتفاعلي. لا يُدّعى أن هذا يغطي كل تفاعل بشري ممكن خارج السيناريوهات المختبرة (§17 و§19).

---

## 3. المشاكل التي تم إصلاحها

- إصلاح حالة PHP في Code Lab لتكون تحرير/حفظ فقط افتراضيًا، مع عنوان وسبب عربي واضح، ومنع التنفيذ المباشر (503 `unavailable`) والتحقق من أن كود PHP لا يُنفّذ ولا يُعرض خارج المحرر.
- إضافة حجب `/*/verify/` في `robots.txt` الديناميكي.
- إصلاح الاختبار الزائف `phase19-arabic-only.php` دون إضعاف فحص العربية/الـRTL للواجهة المرئية.
- تحديث التوثيق والإصدار إلى `0.8.0` ومزامنة اختبار `phase9-ui.js`.
- إضافة مفاتيح ترجمة عربية لكل النصوص الجديدة والتحقق منها عبر اختبارات الواجهة الفعلية (بما فيها عنوان PHP غير المتاح).
- تقوية حماية الكتابة: كل مسارات POST/PUT/PATCH/DELETE في `routes.php` (146 مسارًا) محمية بـ`$csrf` أو `AdminApiWriteGate` عدا callback الدفع الموقّع فقط، مؤكد آليًا.

---

## 4. الصفحات التي تم تطويرها

| الصفحة/المسار | التطوير | الاختبار |
|---|---|---|
| `/ar/code-lab` | محرر محسّن، اختصارات، بحث، حفظ فوري/تلقائي، معاينة، SQL، رسالة PHP غير متاح | `phase25-code-lab-ui.js` + `phase23-code-lab-ui.js` + `code-lab-ui.js` |
| `/ar` والكتالوج `/ar/courses` وصفحة الكورس | SEO (canonical/OG/JSON-LD/Breadcrumb)، تحسينات عرض وحالات | `phase25-seo.php`، `http-seo.php`، `phase25-ui-audit.js` |
| `/ar/courses/{slug}/lesson/{id}` (المشغل) | block الواجبات داخل الدرس وعرض حالة التسليم/الدرجة | `phase25-assignments.php`، `phase25-ui-audit.js`، اختبارات HTTP |
| `/ar/student/assignments` | مساحة تسليم محسّنة (نص/ملفات/روابط، مواعيد، محاولات، حالة) | `phase25-assignments.php` 17/17، `phase25-ui-audit.js` |
| `/ar/student/certificates` | breakdown استحقاق الشهادة وسياسة التقييم | `phase25-assessment-policy.php` 11/11، `phase25-assessment-ui.js` 4/4 |
| `/ar/admin/assignments` (+ `_form`, detail) والمدرب | إنشاء/تعديل/سياسة/موارد/إعفاءات/تصحيح | `phase25-assignments.php`، `http-phase25-assignments.php` 9/9، `phase25-assignment-exemptions.php` 5/5 |
| `/ar/admin/certificates` | إعفاءات/سياسة/عرض الاستحقاق وإدارة | `http-phase25-assessment.php` 6/6، `phase25-assessment-ui.js` |
| `/ar/admin/seo` | إعدادات SEO عامة وoverrides لكل كورس وnoindex | `phase25-seo.php` 9/9 |
| `/ar/admin/courses/{id}/students` وواجهة كورس الطلاب | تصدير `.xlsx` حقيقي بتصميم موحّد مع فلترة وصلاحيات | `phase25-xlsx-export.php` 7/7 |
| صفحات الضيف/الطالب/المدرب/الإدارة العامة | تدقيق تخطيط وتباين وRTL وحالات عبر العروض | `phase25-ui-audit.js` 131/131 |

---

## 5. تفاصيل SEO

- **خدمة `App\Services\Seo`** ومفاتيح `seo.*` في `nv_settings` مع كاش وتفريغ عند الحفظ، ولوحة `/ar/admin/seo` محمية بالصلاحية وCSRF (`AdminSeoController`).
- **وسوم لكل صفحة:** title/description فريدان، canonical، robots (`index,follow` أو `noindex`)، Open Graph وTwitter، وضبط ديناميكي للكورسات مع إمكانية override لكل كورس وإرجاع الافتراضي عند المسح.
- **JSON-LD:** Organization وWebSite مع SearchAction في الرئيسية، BreadcrumbList وCourse في الكتالوج/الكورس، Person/Article عند وجود بيانات حقيقية فقط — **بدون** Review/Rating أو أسعار وهمية. يُحقن عبر nonce مطابق لـCSP.
- **حماية الفهارس:** الصفحات الخاصة (إدارة/طالب/دخول/شراء/وسائط خاصة) تحمل meta `noindex` + ترويسة `X-Robots-Tag` (تم التحقق في `phase25-seo.php`).
- **Crawler:** `/robots.txt` و`/sitemap.xml` ديناميكيان (7 عناوين عامة عربية)، يدعمان HEAD، وحجب `/*/verify/` والصفحات الخاصة؛ لا يُدّعى فهرسة في Google لأن الموقع محلي ولا يوجد نشر عام.
- **جاهزية Search Console:** البنية جاهزة (sitemap + robots + canonical + structured data)؛ المطلوب عند النشر فقط ضبط `app.url` على نطاق HTTPS حقيقي ثم إضافة الموقع في Search Console — لم يتم أي إجراء نشر/DNS.
- **قياسات فعلية (`phase25-web-vitals.js` — 63/63):** أمثلة مختارة (Desktop/Mobile، خادم اختبار محلي): الرئيسية TTFB 95/67ms، FCP 372/192ms، LCP 372/192ms، CLS 0/0؛ الكتالوج FCP 192/LCP 244ms CLS 0؛ صفحة الكورس موبايل LCP 200ms CLS 0؛ لوحة الطالب LCP 224ms CLS 0.001؛ Code Lab موبايل LCP 296ms CLS 0 (42 موردًا، 1184KB، HTML 47KB)؛ لوحة الإدارة LCP 164ms CLS 0؛ كل الأصول محلية.

---

## 6. نتائج Code Lab

- **المحرر:** CodeMirror محلي بأوضاع HTML/CSS/JS/PHP/SQL/Python/CLike/Markdown/XML وإضافات search/searchcursor/dialog/fold/matchbrackets/closebrackets/active-line.
- **اختبار متصفح فعلي (`phase25-code-lab-ui.js` 28/28):** كتابة فعلية عبر `Input.insertText` مع autosave، استبدال تحديد، Ctrl+Z/Y، Ctrl+C/V (تحقق لصق `alpha betaalpha`)، Ctrl+F بحث/تحديد/Escape، Ctrl+S حفظ فوري والتحقق عبر GET للمشروع، Ctrl+Enter معاينة، تثبيت مشروع PHP وإعادة التحميل مع بقاء المصدر، عدم ظهور كود PHP خارج المحرر، وعروض 360/390 بلا تجاوز أو مشاكل تباين ولا أخطاء كونسول.
- **المعاينة:** iframe `sandbox="allow-scripts"` مع CSP صارم وكونسول؛ الاختبارات القائمة `code-lab-ui.js` (46/46) و`phase23-code-lab-ui.js` (47/47) و`http-code-lab.php` (16/16) و`code-lab.php` (26/26) و`code-lab-missing-schema.php` (19/19) كلها ناجحة.
- **SQL Lab:** قاعدة تدريب منفصلة عبر `db.lab_name` (null = تعطيل برسالة واضحة)، عزل لكل طالب بجداول `u{id}_`، إعادة تعيين تدمر جداول الطالب فقط، وحدود/جمل مسموحة مطبقة في `CodeLabSql`.

---

## 7. حالة PHP Editor

- **مفعّل بالكامل للتحرير والحفظ:** إنشاء/فتح/تسمية/حذف/نسخ مشروع PHP، كتابة الكود، البحث، الاختصارات، autosave، الحفظ الفوري، والاستعادة بعد إعادة التحميل — مثبت في `phase25-code-lab-ui.js`.
- **الحالة معلنة للمستخدم:** `support=edit`, `run=none`, `reason=php_unavailable` مع عنوان «تنفيذ PHP غير متاح» وسبب عربي واضح، وزر التشغيل معطّل.
- **التخزين:** المشاريع والملفات في `nv_lab_projects` و`nv_lab_files` داخل قاعدة البيانات، ولا تُكتب أي ملفات طلاب في Web Root (مؤكد بفحص `phase25-security.php`).

---

## 8. حالة PHP Execution والـSandbox

- **لا تنفيذ PHP للطلاب على هذا المضيف:** لا `eval()` ولا `shell_exec`/`exec`/`proc_open`/`passthru`/`system`/`popen`/`pcntl_exec` في كود التطبيق أو Code Lab (توكنيزر على 224 ملفًا، 0 استدعاء محظور؛ `exec` العالمي موجود فقط في مساعدي تحويل الوسائط القائمين `CourseMedia`/`MediaTool` بعدد 5 استدعاءات).
- **المهايئ الخارجي `CodeLabPhp`:** يتصل عبر HTTP فقط بخدمة sandbox خارجية إن وُجدت، ومفاتيحه `code_lab.php_runner_url` و`php_runner_token` افتراضيهما `null` في `config/config.php` (تُضبط في `config.local.php` فقط على الخادم)، و`isAvailable()` ترجع false افتراضيًا، والطلب المباشر إلى `/ar/code-lab/php/execute` يرجع 503 `unavailable` (تم التحقق في المتصفح).
- **القيود المطلوبة لأي تفعيل مستقبلي:** Sandbox حقيقي معزول (بلا شبكة، بلا وصول لملفات الموقع/القاعدة، حدود موارد مهلة/ذاكرة/عمليات، مراجعة أمنية) يُستضاف خارج الاستضافة المشتركة؛ لم يُدّعَ أن أي sandbox إنتاجي جاهز.
- **HTML/CSS/JS:** يعمل داخل iframe معزول مع CSP؛ لا تنفيذ على الخادم.

---

## 9. نتائج Excel Exports

- **`tests/phase25-xlsx-export.php` 7/7:** نقطة التصدير ترجع حزمة OOXML `.xlsx` حقيقية (4762 بايت، 8 أجزاء صالحة)، بتصميم موحّد RTL: عنوان، اسم الأكاديمية، اسم التقرير/الكورس، التاريخ/الوقت، الفلاتر، رأس ملوّن، حدود، صفوف متبادلة، ألوان حالات، أعرض مع التفاف، تنسيقات نسبة/أرقام، تثبيت الرأس، AutoFilter، وإعداد طباعة.
- **الأعمدة المطلوبة للكورس:** الاسم، البريد، الهاتف عند السماح، تاريخ التسجيل والحالة، نسبة التقدم، الدروس المكتملة/الإجمالية، درجات الاختبارات، حالة الواجبات، والنتيجة النهائية إن وُجدت — دون بيانات حساسة زائدة.
- **الفلترة والصلاحيات:** فلتر الفصل يغيّر الصفوف والبيانات الوصفية؛ الطالب والمدرّس الأجنبي ممنوعان (403)، الضيف يُحوّل (302)، والإدارة تعمل بنفس التصميم.
- **CSV:** عند اختيار CSV يُصدَّر ملف `.csv` حقيقي بترويسة `text/csv` وامتداد `.csv` (لا يُسمّى `.xlsx` أبدًا).
- **التحقق الخارجي:** تم فحص الناتج بمكتبة Python `openpyxl` 3.1.5 (UTF-8 عربي، RTL، freeze/filter/print، 10 رؤوس) ضمن الاختبار.

---

## 10. تفاصيل تطوير الواجبات

- **25.6 للطالب:** مساحة واجبات تعرض الحالة والموعد والسياسة والموارد، تسليم نص/ملفات/روابط وفق `allow_text/allow_files/allow_links`، تتبع المحاولات و`is_late` و`late_policy`، إعادة التسليم وفق `allow_resubmission` و`max_attempts`، وربط الواجب بالدرس (`lesson_id`) و`description_ar`.
- **للمدرب/الإدارة:** قائمة/إنشاء/تعديل/تفاصيل/تصحيح مع ملاحظات ودرجة، إدارة الموارد (`nv_assignment_resources`) ومنع الوصول لغير المالك/غير المخوّل، وتدقيق العمليات في `AdminAudit`.
- **الاختبار:** `phase25-assignments.php` 17/17، `http-phase25-assignments.php` 9/9، `phase25-assignment-exemptions.php` 5/5.

---

## 11. تفاصيل Assignment Block

- داخل مشغل الدرس `/ar/courses/{slug}/lesson/{id}` يظهر block الواجب المرتبط بالدرس (إن وُجد في المخطط) مع حالة الطالب (لم يسلّم/مُسلّم/مُصحح/متأخر) والدرجة والرابط لمساحة التسليم، دون كسر الدروس القديمة أو المحتوى غير المرتبط.
- التكامل مغطى باختبارات الواجهة/HTTP (`phase25-ui-audit.js` يشمل صفحة المشغل، واختبارات الواجبات تغطي الدورة الكاملة)، والكود يتحقق من المخطط قبل القراءة.

---

## 12. طريقة حساب درجات الواجبات

- **`AssessmentPolicy`** يقرأ سياسة الكورس من `nv_course_assessment_policies` (أو الافتراضي 40/30/30 عند عدم وجود سياسة، وتُحفظ عبر واجهة الإدارة عند الضغط على حفظ).
- **أوزان قابلة للضبط** لكل مكوّن (مثال 40/30/30، 50/30/20) مع رفض المجموع غير الصحيح (تحقق خادمي وواجهة).
- **متوسط الواجبات:** سياسات `assignment_average_policy` بما فيها معالجة غير المصحح (`zero_ungraded` وغيرها المدعومة)، و`resubmission_scoring` (`best` أو `latest`)، والواجبات الاختيارية (`is_optional`) والإعفاءات (`nv_assignment_exemptions`) مستبعدة/محسوبة وفق السياسة.
- **الاختبار:** `phase25-assessment-policy.php` 11/11، `phase25-assignment-exemptions.php` 5/5، وواجهة الإدارة/الطالب `phase25-assessment-ui.js` 4/4 (تحميل الافتراضي 40/30/30، حفظ 50/30/20 مع `zero_ungraded` و`latest` وحد أدنى للتقدم، وعرض breakdown الطالب على 390px).

---

## 13. طريقة حساب استحقاق الشهادة

- `CertificateService` يتحقق من ستة شروط استحقاق قابلة للسياسة (إكمال التقدم/الدروس المطلوبة، النتيجة المرجحة وفق أوزان التقييم، الواجبات المطلوبة، الاختبارات/الحد الأدنى، عدم وجود موانع، وغيرها وفق المنفذ في الخدمة) قبل الإصدار.
- **Snapshot:** يُحفظ تفصيل الاستحقاق عند الإصدار في `nv_certificates.eligibility_snapshot` (Migration 028) ليبقى قابلاً للتدقيق لاحقًا.
- **عرض الطالب/الإدارة:** breakdown واضح للطالب في `/ar/student/certificates` (مقاييس وفحوص وتسميات)، وواجهة إدارة/مدرب حسب الصلاحية؛ التحقق العام عبر رابط الشهادة يبقى محميًا بـnoindex.
- **الاختبار:** `phase25-assessment-policy.php`، `http-phase25-assessment.php` 6/6، `phase25-assessment-ui.js`، إضافة لاختبارات الشهادات القائمة الناجحة.

---

## 14. Migrations الجديدة

| الملف | المحتوى | الحالة |
|---|---|---|
| `027_assignment_workspace.sql` | أعمدة واجبات (`lesson_id`, `description_ar`, `max_attempts`, `late_policy`, `allow_text`, `allow_files`, `allow_links`...) وأعمدة تسليم (`text_answer`, `link_url`, `is_late`, ...) وجدول `nv_assignment_resources` | قاعدة الاختبار فقط (29/29، batch 23) |
| `028_assessment_policy.sql` | جدول `nv_course_assessment_policies` وعمود `nv_certificates.eligibility_snapshot` | قاعدة الاختبار فقط |
| `029_assignment_optional_exempt.sql` | `nv_assignments.is_optional`، `nv_course_assessment_policies.resubmission_scoring`، وجدول `nv_assignment_exemptions` | قاعدة الاختبار فقط |

- كلها إضافية (CREATE/ADD COLUMN) بقيم افتراضية تحافظ على السلوك القائم، ومختبرة على قاعدة الاختبار قبل أي تطبيق تشغيلي.
- **تدقيق المخطط:** الاختبار 29 migration / 65 جدولًا / 129 FK؛ التشغيل 26 migration / 62 جدولًا / 122 FK؛ لا جداول/أعمدة من 027–029 في التشغيل.

---

## 15. نتيجة تطبيق Migration 026 على Runtime

- **تمت بموافقة صريحة منفصلة** عبر `tests/phase25-runtime-026-drill.php --apply` (الهدف `novavix_academy` فقط، وليس بيئة testing).
- **الخطوات المنفذة:** نسخة احتياطية كاملة خارج جذر الويب → استعادة إلى قاعدة scratch `*_test` → مقارنة قائمة الجداول وعدد الصفوف و`CHECKSUM TABLE` والبيانات العربية → نجاح كل الشروط → تشغيل `bin/migrate.php --yes` (026 فقط كانت معلقة) → التحقق من تسجيل 026 ووجود الأعمدة الثلاثة وحفظ البيانات وعدم وجود ترحيلات معلقة جديدة.
- **النتيجة:** `novavix_academy` = **26/26، batch 20، 62 جدولًا**؛ أعمدة `allowed_types`, `max_file_mb`, `allow_resubmission` موجودة على `nv_assignments`؛ 027–029 لا تزال غير مطبقة.
- **ملفات النسخة:** `C:/xampp/novavix_backups/novavix_academy_20261214_152243_pre026.sql` وتقرير التحقق `verify_20261214_152243.json` (خارج الويب وغير متعقبة في Git).

---

## 16. نتيجة Backup/Restore

- النسخة الاحتياطية قبل 026 أُخذت كاملة، واستُعيدت فعليًا إلى قاعدة scratch منفصلة، وطوبقت جميع الجداول والصفوف والـCHECKSUM ومحتوى عربي عيّنة، ثم حُذفت قاعدة الـscratch.
- لم تُحذف النسخ الاحتياطية القديمة، ولم تُرفع أي نسخة أو ملف `config.local.php` إلى Git (فحص المتعقب: 488 ملفًا نظيفًا، SQL فقط تحت `database/migrations` و`database/rollback`، ولا مسارات خاصة).
- اختبار النسخ/الاستعادة الأوسع من المرحلة 24 (`phase24-backup-restore.php`) يبقى ناجحًا كمرجع، وفحص `runtime-parity.php` 4/4.

---

## 17. نتائج الاختبارات

### اختبارات Phase 25 الجديدة
| الاختبار | النتيجة |
|---|---|
| `tests/phase25-seo.php` | 9/9 |
| `tests/http-seo.php` | 5/5 |
| `tests/phase25-code-lab-ui.js` (متصفح فعلي) | 28/28 |
| `tests/phase25-ui-audit.js` (33 صفحة × 5 عروض × ثيمين) | 131/131 |
| `tests/phase25-web-vitals.js` (PerformanceObserver فعلي) | 63/63 |
| `tests/phase25-security.php` | 8/8 |
| `tests/phase25-xlsx-export.php` (+openpyxl) | 7/7 |
| `tests/phase25-assessment-policy.php` | 11/11 |
| `tests/phase25-assignment-exemptions.php` | 5/5 |
| `tests/phase25-assignments.php` | 17/17 |
| `tests/http-phase25-assessment.php` | 6/6 |
| `tests/http-phase25-assignments.php` | 9/9 |
| `tests/phase25-assessment-ui.js` (متصفح فعلي) | 4/4 |

### اختبارات انحدار أُعيد تشغيلها ونجحت
- `tests/code-lab.php` 26/26، `tests/code-lab-missing-schema.php` 19/19، `tests/http-code-lab.php` 16/16، `tests/code-lab-ui.js` 46/46، `tests/phase23-code-lab-ui.js` 47/47.
- `tests/phase24-ui.js` 43/43، `tests/http-route-smoke.php` 5/5، `tests/http-phase22-students.php` 9/9، `tests/runtime-parity.php` 4/4.
- `tests/phase19-arabic-only.php` 9/9 (بعد إصلاح الفحص الزائف لـJSON-LD)، `tests/phase9-ui.js` 63/63 (يشمل تثبيت الإصدار 0.8.0).
- فحوص إضافية من سجل الجولة: `tests/phase25-xlsx-export.php`، `phase25-assessment-policy.php`، `phase25-assignment-exemptions.php`، `phase25-assignments.php`، `http-phase25-assessment.php`، `http-phase25-assignments.php`، `http-phase22-students.php` أُعيد تشغيلها في نهاية المرحلة ونجحت.
- `php -l` لكل ملفات PHP المتغيرة/الجديدة و`node --check` لكل ملفات JS المتغيرة: بلا أخطاء.

---

## 18. نتائج Security

- **فحص كود التطبيق (توكنيزر PHP، 224 ملفًا):** 0 `eval`، 0 `shell_exec/proc_open/passthru/system/popen/pcntl_exec` عالمية؛ `exec` العالمي فقط في `CourseMedia`/`MediaTool` (5 استدعاءات تحويل وسائط قائمة).
- **Code Lab:** فحص `CodeLabPhp`, `CodeLab`, `CodeLabSql`, `CodeLabController` لا يحتوي أي تنفيذ محلي/تقييم كود؛ التخزين في قاعدة البيانات (`nv_lab_projects/nv_lab_files`) ولا `file_put_contents`/`move_uploaded_file` لملفات الطلاب في Web Root؛ PHP runner افتراضيًا `null` وغير متاح.
- **مسارات الكتابة:** 146 مسار POST/PUT/PATCH/DELETE جميعها تحمل `$csrf` أو `AdminApiWriteGate`، والاستثناء الوحيد `/payments/{provider}/callback` الموقّع.
- **الصلاحيات والعزل:** اختبارات HTTP/الواجهة تغطي عزل الطلاب والمدرسين (تصدير أجنبي 403)، وصول الطالب لمساحة واجباته فقط، شاشات الإدارة محمية بالصلاحية (instructor/student 403 على SEO)، CSRF مفقود 419.
- **الأسرار والنظافة:** `config/config.local.php` غير متعقب ومستثنى؛ لا SQL/نسخ/وسائط خاصة متعقبة؛ لا أسرار في `config/config.php` (مفاتيح Code Lab `null`)؛ لا بيانات طلاب أو نسخ في الـcommits.
- **الملفات الخاصة والـXSS/CSRF/IDOR:** مغطاة باختبارات الواجهات/HTTP القائمة والجديدة (`phase25-security.php` + `phase25-seo.php` + `phase25-assignments.php` + `http-*`)، مع تهريب المخرجات عبر `e()` وCSP nonce.

---

## 19. نتائج Performance

- **Core Web Vitals فعلي (`phase25-web-vitals.js` 63/63):** كل الصفحات الممثلة ضمن الحدود وبفروق كبيرة: TTFB 67–123ms، FCP/LCP 164–372ms، CLS 0–0.001، نصوص HTML خفيفة (مثل 47KB لـCode Lab)، وكل الأصول محلية (لا CDN).
- **قاعدة البيانات/الخدمات:** الاستعلامات الجديدة في `Assignments`/`AssessmentPolicy`/`Seo`/`CertificateService` مقيدة بالفهارس/المفاتيح القائمة أو مفاتيح إعدادات مفهرسة، مع Schema checks قبل استخدام الأعمدة الجديدة.
- **ملاحظة قياس:** القياسات أُخذت على خادم اختبار محلي (127.0.0.1:8099) على قاعدة الاختبار؛ لا تمثل زمن شبكة/استضافة إنتاجية، لكنها تثبت عدم وجود انحدار هيكلي أو أصول خارجية.

---

## 20. Commits

- `55e7976` — `feat: complete Phase 25 SEO, Code Lab, Excel exports, assignments and assessment policy`
- `8e1c47f` — `test: cover Phase 25 SEO, Code Lab UI, exports, assignments, assessment policy, audit and security`
- `7949264` — `docs: publish 0.8.0 changelog, Phase 25 report and project docs`
- Commit تحديث حالة الدفع الحالي — توثيق نتيجة الـPush الفعلية في هذا التقرير والخارطة.

---

## 21. Push Status

- تم تنفيذ Push عادي (بدون Force) إلى `origin/main`: `142d129..7949264  main -> main` ضمن الموافقة الكتابية المسبقة للمراحل المكتملة بعد اجتياز الاختبارات، ولم يُستخدم أي أمر Git مدمّر.
- تم التحقق من تطابق HEAD المحلي والبعيد: `794926498b79ffb27454f4f113c29ad43ed395a2`، والشجرة نظيفة.
- commit تحديث حالة الدفع الحالي (هذا التقرير والخارطة فقط) يُدفع عاديًا بعده ويُتحقق من التطابق النهائي.

---

## 22. Version

- الإصدار الجديد: **`0.8.0`** في `config/config.php` (السابق `0.7.0`) — ترقية Minor متوافقة مع سياسة الإصدار الحالية (إضافات كبيرة دون كسر الواجهات القائمة؛ semver صالح يطابق فحص `tests/phase9-ui.js`).
- محدث في: `README.md`, `CHANGELOG.md`, `ARCHITECTURE.md`, `PROJECT_STATUS.md`, `docs/HOSTING_DEPLOYMENT.md`, `docs/PROJECT_COMPLETION_ROADMAP.md`, `tests/phase9-ui.js`.

---

## 23. القيود الخارجية

| القدرة | الحالة الحالية | المطلوب للتفعيل |
|---|---|---|
| تنفيذ PHP للطلاب | محرر/حفظ فقط مع رسالة واضحة ومنع تنفيذ محلي | Sandbox خارجي حقيقي معزول + ضبط `code_lab.php_runner_url/token` في `config.local.php` |
| SQL Lab على الاستضافة | يعمل في الاختبار عند ضبط `db.lab_name` | إنشاء قاعدة تدريب منفصلة على الاستضافة وضبط `db.lab_name` |
| Search Console / الفهرسة | SEO جاهز محليًا لكن الموقع غير منشور | نشر HTTPS + ضبط `app.url` + إضافة الموقع في Search Console |
| البريد الفعلي | `mail.driver=log` افتراضيًا و`smtp` جاهز | بيانات SMTP في `config.local.php` |
| Google OAuth | الكود جاهز | Client ID/Secret وRedirect URI |
| الدفع الإلكتروني | الدفع اليدوي كامل؛ Mock للاختبار فقط | مزود وعقد واعتماد وموافقة مستقلة (لم يُغيَّر شيء) |
| Migration 027–029 على التشغيل | مطبقة على الاختبار فقط (29/29) | موافقة صريحة منفصلة + نسخة احتياطية واستعادة تحقق على التشغيل (التشغيل حاليًا 26/26) |
| ffmpeg / حدود الرفع | تعتمد على الخادم | توفير ffmpeg وضبط `upload_max_filesize`/`post_max_size` |

---

## 24. الوظائف التي ما زالت تحتاج بيانات أو استضافة خاصة

- **PHP Execution Isolation:** يحتاج خدمة Sandbox منفصلة خارج الاستضافة المشتركة؛ الكود الحالي يمنع التنفيذ ويوضح السبب، ولا يدّعي وجود تنفيذ إنتاجي.
- **SQL Training Database:** يحتاج قاعدة بيانات تدريب منفصلة على الخادم الفعلي وربط `db.lab_name` بها.
- **إعدادات الإنتاج:** `app.env=production`, `app.debug=false`, `app.url` HTTPS حقيقي، تعطيل `expose_php`، إعداد Apache/.htaccess، وفحص الترويسات على النطاق النهائي.
- **بيانات اعتماد خارجية:** SMTP، Google OAuth، أي بوابة دفع حقيقية — لا مفاتيح أو بيانات في المستودع.
- **الفهرسة والتحليلات:** إضافة Search Console/أدوات القياس بعد النشر فقط؛ لم يتم نشر عام أو تغيير DNS أو إرسال أي طلب خارجي.
- **تطبيق 027–029 على قاعدة التشغيل:** يحتاج موافقة صريحة منفصلة ونسخة احتياطية واستعادة تحقق؛ لم يُطبَّق أي منها على التشغيل في هذه المرحلة.

---

## ما تم اختباره فعليًا (ملخص الأدلة)

- متصفح Chrome حقيقي: 33 صفحة/حالة × 5 عروض × ثيمين، تفاعل محرر Code Lab حقيقي (كتابة/لصق/بحث/اختصارات/حفظ/إعادة تحميل)، واجهة سياسة التقييم وحفظها، اختبارات المشاريع والعزل، وتصدير XLSX وفحصه بـopenpyxl.
- خادم اختبار محلي 8099 وقاعدة `*_test`: SEO/robots/sitemap/JSON-LD/noindex/لوحة SEO، تصدير Excel وصلاحيات، واجبات/إعفاءات/تقييم/شهادات، والأمان الآلي.
- نسخ/استعادة فعلية وتحقق Migration 026 على التشغيل بموافقة صريحة؛ توقف آمن دون تطبيق أي Migration غير مصرح بها.

## ما لم يتم اختباره ولماذا

- تنفيذ PHP للطلاب: غير مسموح أمنيًا على المضيف وغير مفعّل (تم اختبار منعه ورسالة عدم توفره).
- Sandbox خارجي/SQL على استضافة حقيقية: لا توجد خدمة/خادم إنتاجي.
- Search Console/فهرسة حقيقية/بريد SMTP/Google OAuth/دفع إلكتروني: تتطلب نشرًا وبيانات اعتماد خارجية ولم تُطلب/تُصرّح.
- تطبيق 027–029 على التشغيل: يتطلب موافقة صريحة منفصلة وفق التعليمات؛ الاختبارات كلها على Test DB.
- أجهزة/متصفحات حقيقية متنوعة: الاختبارات عبر Chrome headless CDP بعروض محددة وليس على أجهزة فيزيائية.
