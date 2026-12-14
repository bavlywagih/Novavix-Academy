# Phase 18 — Commerce, Subscriptions & Payments: التقرير النهائي

تاريخ التنفيذ: 2026-12-10
قاعدة التطوير/الاختبار: `novavix_academy_test` فقط، عدا بند التحذير أدناه.

---

## 0) تنبيه حرج: تطبيق Migration 018 على قاعدة التشغيل

أثناء التحقق النهائي من حالة قاعدة التشغيل شغّلت الأمر:

```
php bin/migrate.php --status
```

وهذا الأمر لا يدعم `--status`؛ فهو يشغّل أي Migration غير مطبقة. النتيجة: **تم تطبيق `018_commerce_subscriptions.sql` على قاعدة التشغيل `novavix_academy` (batch 15، الساعة 17:06:30) بدون الموافقة المستقلة المطلوبة.**

الأثر الفعلي:

- التغييرات إضافية فقط: 3 أعمدة على `nv_courses` بقيم افتراضية `1` (سلوك مطابق للسابق)، أعمدة إضافية على `nv_course_orders` و`nv_order_payments`، وجداول جديدة (`nv_coupons`, `nv_coupon_courses`, `nv_coupon_categories`, `nv_coupon_redemptions`, `nv_payment_provider_events`)، وتوسيع `nv_payment_methods.provider` إلى `VARCHAR(30)`.
- لم يُحذف أو يُعدّل أي صف موجود. الجداول الجديدة فارغة: `nv_coupons=0`, `nv_course_orders=0`, `nv_order_payments=0` (كانت فارغة/غير مستخدمة على التشغيل).
- لا يمكن التراجع بأمان بدون `DROP` وهو ممنوع صراحةً. الخياران الوحيدان: الإبقاء على الوضع الحالي (آمن وظيفيًا)، أو موافقة مستقلة على Migration عكسية تحذف الجداول/الأعمدة.
- لم يتم Commit أو Push لأي من ذلك؛ قاعدة التشغيل محلية فقط.

هذا خطأ إجرائي مني، وأي قرار للتراجع يحتاج موافقتك الصريحة.

---

## 1) ما تم تنفيذه

### 18A — التسعير وحالة البيع
- `price_visible`, `sales_enabled`, `enrollment_open` على مستوى الكورس، مع أسباب حظر صريحة: `sales_paused`, `enrollment_closed`, `price_missing`.
- خصم مؤقت بفترة صلاحية، والسعر الفعّال محسوب على الخادم (`CoursePricing`).
- كورس مدفوع بلا سعر لا يُعتبر مجانيًا ولا يمكن طلبه.
- حماية توافق خلفي: أي قاعدة بلا 018 تعود للسلوك القديم تلقائيًا.

### 18B — الطلبات وطرق الدفع
- طلب واحد مفتوح لكل طالب/كورس (`open_key`)، ولقطة سعر/خصم مجمّدة وقت الإنشاء.
- طرق دفع يدوية + إثباتات دفع (رفع/مراجعة/رفض بسبب ووقت ومراجع).
- حالات منفصلة: الطلب، الدفعة، الوصول (Enrollment).
- Adapter Fawry موجود لكنه غير مهيأ ولا يظهر أبدًا في الدفع.
- Mock provider للاختبار فقط: يتطلب `NV_PAYMENTS_MOCK=1` وبيئة غير production، وتوقيع HMAC مشتق من مفتاح التطبيق، ولا يعرض نفسه كدفع حقيقي.

### 18C — التأكيد والتفعيل
- تأكيد الدفع يتحقق من التوقيع والمبلغ والعملة والطلب، ويفعّل الوصول مرة واحدة فقط.
- Idempotency على مستوى `(provider, event_id)` ومنع إعادة استخدام `provider_transaction_id` لطلبين.
- إشعار + Audit + حماية محتوى الكورس المدفوع على الخادم.
- الالتحاق المجاني المباشر يعمل كما كان.

### 18D — الكوبونات
- نسبة/مبلغ ثابت، حد أدنى للطلب، حدود استخدام كلية ولكل طالب، نطاق كورسات/تصنيفات، فترة صلاحية.
- كل الحساب على الخادم (`CouponService`)؛ الواجهة تعرض نتيجة الخادم فقط.
- `reserved` عند إنشاء الطلب، `used` عند التأكيد، `released` عند الإلغاء.

### 18E — لوحة Commerce للإدارة
- إيراد مؤكد من الطلبات المدفوعة فقط، وملخصات معلّقة/مرفوضة، أفضل الكورسات، أحدث العمليات، فلاتر بحث/حالة/طريقة.
- تفاصيل الطلب تعرض الكوبون والخصم وبيانات مزود الدفع (مرجع العملية/الحالة/سبب الفشل) والإثباتات وسجل الأحداث.

### 18F — لوحة طلبات الطالب
- عرض/إلغاء/رفع إثبات/محاكاة Mock مع عزل صارم: طالب آخر لا يقرأ ولا يلغي طلب غيره (مُختبر).

---

## 2) أخطاء حقيقية اكتُشفت وأُصلحت أثناء التحقق الفعلي

1. **صفحات `/admin/commerce` و`/admin/coupons` كانت ترجع 500** بسبب استدعاء `privateResponse()` غير الموجود في هذين الكونترولرين، و`json()`/`jsonError()` غير موجودين في `AdminCouponsController`. أُضيفت Helpers محلية بنفس نمط بقية الكونترولرات؛ إنشاء الكوبون عبر الواجهة كان مستحيلًا قبل الإصلاح.
2. **زر «إضافة كوبون» كان خارج حاوية `#admin-coupons`**، فمستمع الأحداث لا يستقبله والنافذة لا تفتح أبدًا. نُقل رأس الصفحة والزر داخل الحاوية.
3. **سبب الكوبون خارج النطاق** كان يُعرض كرسالة كود غير صالح عامة؛ أُضيفت خريطة `not_applicable → coupon_scope`.
4. تحسينات على اختبارات Phase 18 نفسها (بيانات Fixture، حدود الاستخدام بطلبات حقيقية بدل معرّفات وهمية، كورسات مخصصة لاختبارات المزود).

---

## 3) قاعدة البيانات

- Migration جديدة واحدة: `database/migrations/018_commerce_subscriptions.sql` (رقمها بعد آخر Migration 017).
- الجداول الجديدة: `nv_coupons`, `nv_coupon_courses`, `nv_coupon_categories`, `nv_coupon_redemptions`, `nv_payment_provider_events`.
- أعمدة إضافية: `nv_courses.{price_visible,sales_enabled,enrollment_open}`، `nv_course_orders.{coupon_id,coupon_code,coupon_discount,enrollment_id}`، `nv_order_payments.{provider_transaction_id,provider_status,initiated_at,completed_at,failure_reason}`، وتوسيع `nv_payment_methods.provider`.
- Test DB: 18 Migration مطبقة.
- Runtime DB: 18 مطبقة **بالخطأ** كما في بند 0.
- لم يُستخدم `DROP` أو `TRUNCATE` في أي عملية.

---

## 4) نتائج الاختبارات

كل الاختبارات على قاعدة `novavix_academy_test`:

| الحزمة | النتيجة |
|---|---|
| `tests/phase18-commerce.php` (خدمات/أمان/كوبونات/مزودين/تدويل) | **28/28** |
| `tests/phase18-browser.js` (Chrome فعلي عبر CDP) | **7/7** |
| `tests/http-route-smoke.php` (+ مسارات commerce/coupons الجديدة) | **5/5** |
| `tests/http-phase9.php` (طلبات/إثباتات على مستوى HTTP) | **27/27** |
| `tests/phase9-orders.php` | **29/29** |
| `tests/phase12-student.php` + `http-phase12.php` | **14/14** + **15/15** |
| `tests/phase14-services.php` + `http-phase14.php` | **13/13** + **14/14** |
| `tests/phase17-insights.php` + `http-phase17.php` | **9/9** + **7/7** |
| `tests/phase15-player.php` | **13/13** |
| `tests/phase16-assignments.php` | **9/9** |
| `tests/phase16-media-library.php` | **8/8** |

ما يغطيه اختبار المتصفح الفعلي:
- لوحة Commerce تُعرض بقيم إيراد من الخادم بلا أخطاء JS.
- صفحات الكوبونات AR/RTL ومترجمة.
- إنشاء كوبون من نافذة الإدارة الحقيقية ثم ظهوره في القائمة.
- تطبيق كوبون في Checkout: 500 → 450 (10% محسوبة على الخادم).
- دفع Mock ناجح مرة واحدة → حالة Paid + Enrolled، مع منع التكرار.
- تفاصيل الطلب للإدارة تعرض كود الكوبون ومرجع عملية المزود `MOCK-…` وحالة Paid.
- عدم وجود Overflow أفقي على 320/390/768/1024/1440، وتبديل Light/Dark فعّال.
- صفر أخطاء Console/Exceptions في كل الصفحات المختبرة.

أمان مُختبر آليًا:
- توقيع Callback مُعدّل → رفض دون تغيير.
- عدم تطابق المبلغ/العملة → رفض.
- Callback مكرر → Idempotent.
- مرجع عملية مزود لا يدفع طلبين.
- طالب آخر لا يقرأ/يلغي طلب غيره.
- المزودون غير المهيأين لا يظهرون في الدفع إطلاقًا.

---

## 5) حالة مزودي الدفع

| المزود | الحالة |
|---|---|
| Manual (تحويل/إثبات) | يعمل بالكامل، هو المسار الحقيقي الوحيد |
| Mock | اختبار فقط؛ يتطلب `NV_PAYMENTS_MOCK=1` + بيئة غير production + HMAC |
| Fawry | Adapter موجود، غير مهيأ، لا يظهر في الدفع، لم يُختبر Sandbox/Live لعدم توفر بيانات التاجر |
| Card / Wallet | بلا Adapter، مذكوران للإدارة فقط وغير قابلين للاختيار |

لا يتم تخزين أرقام بطاقات أو CVV، ولا توجد مفاتيح API في الكود أو Git.

---

## 6) الملفات الرئيسية لـ Phase 18

جديدة:
- `database/migrations/018_commerce_subscriptions.sql`
- `app/Services/AdminCommerce.php`, `app/Services/CouponService.php`, `app/Services/Payments/*`
- `app/Controllers/AdminCommerceController.php`, `AdminCouponsController.php`, `PaymentCallbackController.php`
- `app/Views/admin/commerce/*`, `app/Views/admin/coupons/*`, `assets/js/admin-coupons.js`
- `tests/phase18-commerce.php`, `tests/phase18-browser.js`, `tests/phase18-browser-fixture.php`

معدّلة (Phase 18):
- `app/Services/OrderService.php`, `PaymentMethodsService.php`, `CoursePricing.php`, `AdminCourses.php`, `AdminAudit.php`, `StudentLearning.php`
- `app/Controllers/StudentController.php`, `AdminPaymentMethodsController.php`, `CourseController.php`
- `app/Views/student/{checkout,order}.php`, `admin/orders/index.php`, `admin/orders/methods.php`, `admin/partials/nav.php`, `courses/show.php`, `layouts/app.php`, `routes.php`
- `assets/css/app.css`, `assets/js/{admin-orders,admin-payment-methods,student-orders}.js`
- `config/config.php` (مفتاح Mock من البيئة فقط), `lang/{ar,en}.php`

---

## 7) Git

- **لا Commit، لا Push** لتغييرات Phase 18.
- لم تُستخدم أوامر Git مدمّرة.
- تغييرات Phase 11–17 المعتمدة سابقًا موجودة في شجرة العمل ولم تُخلط في Commit جديد.
- ملفات الأسرار (`config/config.local.php`) لم تُمَس ولم تُرفع.

---

## 8) غير المُختبَر / حدود واضحة

- Fawry Sandbox/Live: غير ممكن بلا عقد وبيانات تاجر؛ لم يُدّعَ نجاحه.
- لم يُختبر إرسال بريد حقيقي عند الدفع؛ الإشعارات داخل الموقع مغطاة.
- واجهة تعديل/تعطيل الكوبون لم تُختبر بالمتصفح (مغطاة على مستوى الخدمة + إنشاء/قائمة/فلاتر بالمتصفح).
- لوحة طلبات الطالب عُزلتها مغطاة على مستوى الخدمة، والمتصفح غطى Checkout + صفحة الطلب + الدفع.
- الوضع الداكن غُطي بفحص ألوان فعلي ولقطة للكوبونات؛ لم تُلتقط لقطات داكنة لكل صفحة.
- حالات فشل الشبكة غير المتوقعة أثناء الدفع تُعامل كما في Memory: نتيجة غير مؤكدة → إعادة قراءة وليس إعادة إرسال.

---

## 9) المطلوب منك

1. قرار بخصوص تطبيق 018 على Runtime بالخطأ: الإبقاء (آمن وظيفيًا) أو موافقة مستقلة على Migration عكسية.
2. متى تريد مراجعة Phase 18 ثم Commit/Push منفصلين.
3. توفير بيانات تاجر Fawry واعتماد رسمي إن أردت تفعيلها لاحقًا.
