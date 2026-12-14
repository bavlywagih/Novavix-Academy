# Phase 18 Follow-up — تقرير Coupon Preview & Error Statuses

تاريخ التنفيذ: 2026-12-10
النطاق: استكمال Phase 18 دون إعادة تنفيذها، وإضافة معاينة الكوبون وتوحيد أخطاء Commerce/Coupons، على قاعدة الاختبار فقط.

---

## 1) Runtime Safety — Migration 018

تم التعامل مع حالة Runtime الحالية كما هي، دون أي محاولة عكس أو إعادة تطبيق.

| البند | النتيجة |
| --- | --- |
| قاعدة Runtime | `novavix_academy` (تم الفحص عبر `app/bootstrap.php` وليس bootstrap الاختبار) |
| Migration 018 | `018_commerce_subscriptions.sql` — batch `15` — `ran_at = 2026-12-10 17:06:30` |
| `nv_coupons` | 0 صف |
| `nv_coupon_courses` | 0 صف |
| `nv_coupon_categories` | 0 صف |
| `nv_coupon_redemptions` | 0 صف |
| `nv_payment_provider_events` | 0 صف |
| بيانات الموقع | users=2، courses=1، orders=0، payments=0، enrollments=2 (كما كانت) |
| Backup قبل العمل | `storage/backups/novavix_academy_before_phase18_followup_20261210-171102.sql.gz` |
| حجم/سلامة النسخة | 13,341 بايت، `gzip -t` سليم |
| SHA-256 | `dd302d81f94546308e9316583788c573d461a68cfb13336e070eef2f353dfa3d` |

- لم يُنفَّذ أثناء هذا الـ Follow-up أي DDL أو DML على Runtime.
- لم يُستخدم DROP/TRUNCATE ولا Migration عكسية.
- لم تُعَد Migration 018 على Runtime.
- نتيجة فحص تطبيق 018 السابق: التغييرات إضافية فقط (جداول جديدة فارغة وأعمدة جديدة)، ولا تغيير في صفوف البيانات القائمة؛ أُبقي عليها مؤقتًا بقرار المستخدم.

---

## 2) نقطة النهاية

| البند | القيمة |
| --- | --- |
| Method | `POST` |
| Route | `/student/orders/coupon` مع بادئة اللغة: `/ar/student/orders/coupon` و `/en/student/orders/coupon` |
| Middleware | `$auth` ثم `$csrf` (نفس اصطلاح المشروع) |
| Controller | `StudentController@previewCoupon` |
| لا يكتب | لا ينشئ Order، ولا Redemption، ولا Enrollment، ولا يعدّل أي رصيد |

### الطلب

```
coupon_code = "P18CPxxxxV10"
course_id   = "12"
```

- `course_id` هو العقد الأساسي الجديد.
- `slug` مقبول كتوافق خلفي فقط عند غياب `course_id` (الصفحة القديمة)، ولا يُستخدم إذا أُرسل `course_id` غير صالح.
- أي `price`/`amount`/`total` يرسله المتصفح يُتجاهل تمامًا؛ كل الحساب من قاعدة البيانات.

### النجاح (200)

```json
{
  "ok": true,
  "data": {
    "valid": true,
    "coupon_code": "P18CPXXXXV10",
    "original_amount": "500.00",
    "discount_amount": "50.00",
    "final_amount": "450.00",
    "currency": "EGP",
    "original_display": "500.00 EGP",
    "discount_display": "50.00 EGP",
    "final_display": "450.00 EGP",
    "message": "Discount applied."
  }
}
```

أُبقيت مفاتيح `code`/`discount`/`total`/`raw_discount`/`raw_total` للتوافق مع أي صفحة قديمة.

### الفشل

```json
{
  "ok": false,
  "error_code": "coupon_expired",
  "error": { "code": "coupon_expired", "message": "This coupon has expired." }
}
```

`error_code` ثابت للاختبار، والرسالة مترجمة حسب اللغة. ردود 401/419 تأتي من الـ middleware المشترك وتحمل `error.code = guest|csrf` (نفس اصطلاح باقي المشروع).

### حالات HTTP / Error Codes

| HTTP | error_code | المعنى |
| --- | --- | --- |
| 200 | — | معاينة ناجحة |
| 401 | `guest` | غير مسجل الدخول |
| 419 | `csrf` | رمز CSRF غير صالح |
| 404 | `course_not_found` | كورس غير موجود/غير منشور |
| 422 | `course_required` | course_id ناقص أو غير صالح |
| 422 | `coupon_required` | كود الكوبون فارغ |
| 422 | `course_free` | كورس مجاني لا يحتاج كوبونًا |
| 422 | `sales_paused` | البيع موقوف للكورس |
| 422 | `enrollment_closed` | التسجيل مغلق |
| 422 | `price_missing` | لا يوجد سعر صالح |
| 422 | `coupon_not_found` | الكود غير موجود |
| 422 | `coupon_invalid` | كود غير صالح/مبلغ غير صالح |
| 422 | `coupon_inactive` | الكوبون متوقف |
| 422 | `coupon_not_started` | لم يبدأ |
| 422 | `coupon_expired` | منتهي |
| 422 | `coupon_exhausted` | تجاوز حد الاستخدام الكلي |
| 422 | `coupon_per_student_limit` | تجاوز حد الطالب |
| 422 | `coupon_min_order` | أقل من الحد الأدنى |
| 422 | `coupon_scope` | لا ينطبق على الكورس |
| 422 | `coupon_discount_exceeds_amount` | الخصم أكبر من المبلغ |
| 422 | `coupon_unavailable` | جداول الكوبونات غير متاحة |
| 500 | `server` | خطأ داخلي (مسجّل في اللوج) |
| 429 | — | غير مدعوم: لا توجد بنية Rate limiting في المشروع، ولم تُضف لتجنّب تغيير معماري |

403 غير مُصدَر من هذا الـ endpoint؛ أي مستخدم مسجّل يمكنه معاينة عرض عام، وبيانات المستخدم الأخرى لا تظهر في الرد.

---

## 3) ثبات الحساب بين المعاينة والشراء

- كل الخصم يُحسب على الخادم عبر `CouponService::preview()` و`CoursePricing`؛ لا يوجد تنفيذ حسابي ثانٍ للواجهة.
- `OrderService::create()` يعيد التحقق داخل Transaction باستخدام `CouponService::preview(..., lock: true)` ويعتمد النتيجة النهائية، ولا يعتمد على أي معاينة سابقة.
- الاختبار العملي: معاينة ناجحة 200 ثم تغيير صلاحية الكوبون (انتهاء) ثم محاولة شراء → 422 `coupon_expired` دون إنشاء طلب، ثم إعادة المعاينة → 422.
- عند النجاح: يُخزَّن `amount` النهائي و`coupon_discount` و`coupon_code` و`coupon_id` في الطلب (تم التحقق: 450.00 / 50.00).
- سجل الاستخدام: صف Redemption يُحجز داخل معاملة إنشاء الطلب، ويصبح `used` فقط عند نجاح الدفع عبر `CouponService::markUsed()`؛ المعاينة لا تكتب أي صف.

---

## 4) الواجهة (Checkout)

- زر Apply + حالة تحميل (`data-label-coupon-checking`) وتعطيل الحقل والزر أثناء الطلب لمنع النقر المتكرر.
- عرض السعر الأصلي (صف جديد مشطوب)، الخصم، والإجمالي الجديد من رد الخادم فقط.
- زر إزالة الكوبون يعيد الإجمالي الأصلي ويخفي الخصم.
- عند تعديل الكود بعد التطبيق يُلغى العرض حتى إعادة التحقق من الخادم.
- أخطاء الخادم تظهر في `[data-coupon-status]` بنص مترجم، دون تغيير الإجمالي.
- عربي/إنجليزي مع RTL/LTR، Light/Dark، وعرض 320–1440 دون Overflow.
- لا يستطيع JS تغيير الإجمالي النهائي للطلب؛ الخادم يعيد الحساب عند الشراء.

---

## 5) الملفات

### جديدة

| الملف | الغرض |
| --- | --- |
| `tests/phase18-coupon-preview.php` | 14 فحصًا HTTP على قاعدة الاختبار مع Cleanup |

### معدّلة (خاصة بالـ Follow-up فوق تغييرات Phase 18 القائمة)

| الملف | التغيير |
| --- | --- |
| `app/Controllers/StudentController.php` | عقد المعاينة الجديد، `couponError`، توحيد `coupon_not_found` إلى 422 |
| `app/Services/AdminCourses.php` | `publicById()` + استخراج `publicLookup()` |
| `app/Services/OrderService.php` | تمييز `coupon_not_found` عن `not_found` العام |
| `app/Views/student/checkout.php` | `course_id`، صف السعر الأصلي، زر الإزالة، مفتاح حالة التحقق |
| `assets/js/student-orders.js` | تدفق Apply/Remove/التحقق والتحميل والحماية من التكرار |
| `lang/ar.php`, `lang/en.php` | `coupon_required`, `course_required`, `course_not_found`, `coupon_checking`, `coupon_remove` |
| `tests/phase18-browser.js` | فحوص المعاينة/الإزالة/الخطأ/العربية + 320px |
| `tests/http-route-smoke.php` | مسارات Commerce/Coupons (من Phase 18، أُعيد تشغيلها) |

ملاحظة: المستودع كله ما زال Uncommitted من Phase 18؛ لم يُنشأ Commit لهذا الـ Follow-up، ولم تُخلط تغييرات مغلقة.

---

## 6) نتائج الاختبار

| الحزمة | النتيجة |
| --- | --- |
| `tests/phase18-coupon-preview.php` | **14/14** |
| `tests/phase18-commerce.php` | **28/28** |
| `tests/http-route-smoke.php` | **5/5** (31 guest + 15 student + 23 admin route) |
| `tests/phase18-browser.js` | **7/7** (تشمل coupon UI + AR + 320–1440 + Light/Dark) |
| `tests/course-public.php` | **11/11** |

بيئة الاختبار: `php -S 127.0.0.1:8099 tests/server.php` مع `NV_PAYMENTS_MOCK=1`، وChrome Headless على `127.0.0.1:9333`، وقاعدة `novavix_academy_test` فقط.

التنظيف: 0 مستخدمين/كورسات/كوبونات/طرق دفع متبقية من بادئات `phase18cp.` و`phase18b.` و`P18CP`/`P18B`/`UIP18B`.

---

## 7) Git

- لا Commit، لا Push، لا Reset/Checkout/Stash/Clean، لا `git add .`.
- لم يُحذف أي ملف أو تغيير سابق.
- `git diff --check` نظيف.
- حالة العمل تحتوي تغييرات Phase 18 السابقة + تعديلات الـ Follow-up أعلاه، كلها Uncommitted.
- APP_VERSION لم يتغير (v0.5.0)؛ لا سبب واضح لتغييره داخل نفس المرحلة.

---

## 8) ملاحظات / قرارات مطلوبة

1. **Runtime**: Migration 018 ما زالت مطبقة على Runtime (batch 15)؛ لم تُعكس. أي نشر لاحق يجب أن يكون بموافقة مستقلة، والنسخة الاحتياطية جاهزة أعلاه.
2. **429**: غير مدعوم لعدم وجود Rate limiter في المشروع؛ يمكن إضافته لاحقًا كطبقة عامة.
3. **403**: غير مُصدَر من المعاينة؛ إن كان مطلوبًا منع غير الطلاب (مثل المدير) من المعاينة، يحتاج قرارًا منفصلًا بشأن صلاحية `student` في الـ middleware.
