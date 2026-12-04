# Novavix Academy — حالة المشروع

> آخر تحديث: 2026-12-04  
> الإصدار: **0.1.1** — المرحلة 0 (التأسيس)  
> الحالة: **مكتملة، بانتظار مراجعتك قبل بدء المرحلة 1**

---

## 1. نظرة عامة

منصة عربية أولاً لتعليم البرمجة والمهارات الرقمية: موقع تعريفي + لوحة تحكم + منصة تعلّم للطلاب.

- **التقنيات:** PHP 8.0 أصلي، MySQL/MariaDB، PDO، HTML5، CSS3، JavaScript + jQuery، AJAX، Bootstrap 5.3.3 (محلي).
- **ممنوع:** Laravel، React، Vue، Node.js، Composer، npm، أي إطار عمل إضافي.
- **اللغات:** العربية (RTL) والإنجليزية (LTR)، مع دعم ترجمة محتوى الكورسات لاحقاً.
- **الثيمات:** Dark + Light عبر `data-bs-theme` ومتغيرات CSS.
- **الاستضافة:** متوافق مع XAMPP وcPanel (بدون أي أوامر بناء).

---

## 2. المراحل

| المرحلة | النطاق | الحالة |
|---|---|---|
| **0** | التأسيس: البنية، التوجيه، i18n، الأمان، الثيمات، قاعدة البيانات، المثبّت، الاختبارات | ✅ **مكتملة** |
| 1 | المصادقة والصلاحيات (تسجيل، دخول، أدوار، صلاحيات، استعادة كلمة المرور) | ⏸️ بانتظار موافقتك |
| 2 | لوحة التحكم + إدارة المحتوى التعريفي (صفحات، قوائم، وسائط، إعدادات) | لم تبدأ |
| 3 | كتالوج الكورسات (تصنيفات، كورسات، وحدات، دروس، فيديوهات، مرفقات، ترجمة محتوى) | لم تبدأ |
| 4 | التسجيل والتعلّم (طلبات تسجيل بالضيف، تسجيل، تقدّم، شهادات + صفحة تحقق) | لم تبدأ |
| 5 | المدفوعات اليدوية (تفعيل من الإعدادات، طلبات دفع، مراجعة) | لم تبدأ |
| 6 | الاختبارات والواجبات (كوizzes، أسئلة، محاولات، تسليمات، تصحيح) | لم تبدأ |
| 7 | التفاعل والتشغيل (مراجعات، سجل نشاط، نسخ احتياطي/استعادة، تصدير CSV) | لم تبدأ |
| 8 | SEO النهائي، الأداء، تدقيق الأمان، تجهيز النشر | لم تبدأ |

> لن تبدأ أي مرحلة تالية قبل موافقتك الصريحة، حسب طلبك.

---

## 3. ما تم إنجازه في المرحلة 0

### 3.1 البنية الأساسية

- Front Controller واحد: `index.php`.
- MVC مبسّط بدون إطار عمل + Autoloader يدوي لمساحة `App\`.
- توجيه Regex مع معاملات (`{slug}`) وأفعال (Controller@method).
- روابط مسبوقة باللغة: `/ar/...` و`/en/...` مع تحويلات canonical.
- دعم تشغيل المشروع داخل مجلد يحتوي مسافة: `Novavix Academy` (ترميز Base URL).
- طبقة إعدادات: `config/config.php` (آمنة للمشاركة) + `config/config.local.php` (أسرار، مستثناة من Git).
- `Settings` مخزّن في قاعدة البيانات مع كاش لكل طلب.

### 3.2 الواجهة والهوية البصرية

- هوية "Premium Modern": بنفسجي `#7C5CFF` → سماوي `#22D3EE`، خلفيات داكنة `#060912` وفاتحة `#F6F7FC`.
- واجهة رئيسية عربية/إنجليزية، RTL/LTR كامل، متجاوبة (بلا حركات زخرفية أو smooth scroll).
- خط Rubik Variable محلي (عربي + لاتيني + Latin-ext)، Bootstrap 5.3.3 RTL/LTR وjQuery محليّان — **بدون CDN وقت التشغيل**.
- تبديل الثيم Dark/Light مع حفظ في `localStorage` وتحديث `theme-color`، وسكربت pre-paint لمنع الوميض.
- صفحات خطأ م branded: 404 / 419 / 500.
- صفحة تشخيص للمطورين فقط (`/ar/skeleton`) — تُخفى تلقائياً في الإنتاج.

### 3.3 الأمان

- جلسات PHP: `HttpOnly`، `SameSite=Lax`، `Secure` عند HTTPS، `use_strict_mode`، `use_only_cookies`.
- CSRF: رمز لكل جلسة (64 hex) عبر `csrf_field()` والتحقق `hash_equals`.
- رؤوس أمان: CSP مع nonce لكل طلب، X-Frame-Options، nosniff، Referrer-Policy، Permissions-Policy، COOP، HSTS عند HTTPS.
- منع الوصول المباشر إلى `app/ config/ database/ lang/ storage/ tests/` عبر `.htaccess`.
- منع تنفيذ PHP داخل `uploads/` ومنع فهرسة المجلدات.
- استعلامات PDO Prepared فقط، وتهريب المخرجات عبر `e()`.
- الأسرار خارج Git: `config.local.php` + `install.lock` (تم التحقق: الوصول المباشر 403).
- مثبّت محمي بـ CSRF ولا يعمل بعد التثبيت (يعرض حالة "مثبّت").

### 3.4 قاعدة البيانات

قاعدة `novavix_academy` (utf8mb4 / utf8mb4_unicode_ci) على MariaDB 10.4.32:

| الجدول | الوصف |
|---|---|
| `nv_schema_migrations` | تتبّع المايغريشنز المنفّذة (batch) |
| `nv_settings` | إعدادات المنصة (30 صفاً) — براند، تواصل، SEO، خصائص، مدفوعات، بريد، وسائط |

المايغريشن المنفّذ: `database/migrations/001_foundation.sql` (batch 1).

**الإعدادات المزروعة (30):** brand.name/short/tagline، contact.address/email/phone/whatsapp، features.certificates/guest_enrollment/payments/reviews، mail.from_email/from_name، media.video_max_mb، payments.instructions/manual_enabled، reviews.require_enrollment، seo.description_ar/en، seo.title_ar/en، site.default_locale/support_email/theme_default، social.facebook/github/instagram/linkedin/tiktok/youtube.

### 3.5 المثبّت

- `install.php` عربي RTL ومستقل: فحص المتطلبات، إنشاء قاعدة البيانات إن لم توجد، تنفيذ المايغريشنز، زرع الإعدادات (idempotent)، توليد `config.local.php` بمفتاح عشوائي 64 hex، كتابة `install.lock`، اكتشاف ffmpeg، وصفحة نجاح.
- بعد التثبيت: أي فتح لـ`install.php` يعرض صفحة "مثبّت" مع رابط الموقع وتعليمات إعادة التثبيت.
- **عند النشر:** احذف `install.php` نهائياً.

### 3.6 ملفات المشروع

```
index.php                      نقطة الدخول
install.php                    المثبّت
.htaccess                      حماية + rewrite
.gitignore                     استثناء الأسرار والوسائط والسجلات

app/
  bootstrap.php                إقلاع، autoloader، جلسة، رؤوس أمان
  helpers.php                  e, __, config, url, asset, csrf, icon ...
  routes.php                   جدول المسارات
  Core/                        Config, Database, Router, Request, Response,
                               View, Locale, Lang, Csrf, Settings, Logger
  Controllers/                 Controller, SiteController, DevController
  Services/                    Diagnostics, MediaTool
  Views/
    layouts/app.php            القالب الرئيسي
    partials/                  header, footer, brand
    site/home.php              الصفحة الرئيسية
    dev/skeleton.php           صفحة التشخيص
    errors/                    404, 419, 500

config/
  config.php                   إعدادات افتراضية آمنة
  config.local.php             تم توليده (غير موجود في Git)
  .htaccess                    منع الوصول

database/
  migrations/001_foundation.sql
  seeds/settings.php
  .htaccess

lang/ar.php, lang/en.php       نصوص الواجهة الكاملة
assets/
  css/fonts.css, app.css
  js/app.js
  fonts/rubik-*.woff2          (3 ملفات)
  img/favicon.svg
  vendor/bootstrap/*, jquery.min.js
uploads/{avatars,images,videos}/.gitkeep + .htaccess
storage/{backups,cache,logs,private,temp}/
tests/run.php + .htaccess
```

### 3.7 ملفات الوثائق

- `PROJECT_STATUS.md` (هذا الملف)
- `ARCHITECTURE.md` — القرارات المعمارية وخريطة الـ37 جدولاً وخطة النشر

---

## 4. نتائج الاختبارات

### 4.1 اختبارات CLI

الأمر: `C:\xampp\php\php.exe tests\run.php`

```
Result: 20 passed, 0 failed, 20 total
```

تشمل: التحميل، التثبيت، استثناء الأسرار من Git، اتصال DB، المايغريشنز، الإعدادات (bool casting)، ترجمة AR/EN، تقسيم اللغة (3 حالات)، الاتجاهات، التهريب، CSRF، تجزئة كلمة المرور (argon2id متاح)، Router، 404، render مع layout، Base URL، صلاحية الكتابة (storage/uploads)، اكتشاف ffmpeg.

### 4.2 اختبارات HTTP (XAMPP)

| الطلب | النتيجة |
|---|---|
| `GET /` | 302 → `/ar` |
| `GET /ar` | 200 — RTL، عنوان عربي |
| `GET /en` | 200 — LTR، عنوان إنجليزي |
| `GET /ar/` | 301 → `/ar` (رابط canonical واحد) |
| `GET /ar/skeleton` | 200 — **56 سليم / 5 تنبيه / 0 خطأ** |
| `GET /ar/nope` | 404 |
| `POST /ar/skeleton/csrf` برمز صحيح | 302 → `/ar/skeleton?csrf=ok` + رسالة نجاح |
| `POST /ar/skeleton/csrf` برمز خاطئ | 419 (صفحة "انتهت صلاحية الجلسة") |
| `GET /install.php` بعد التثبيت | 200 — صفحة "مثبّت" |
| `GET /config/config.local.php` | 403 Forbidden |
| الأصول (CSS/JS/خط/أيقونة) | 200، أحجام سليمة |
| رؤوس الأمان | CSP+nonce، XFO، nosniff، Referrer-Policy، Permissions-Policy، COOP |

### 4.3 تنبيهات التشخيص الخمسة (مقصودة)

| التنبيه | السبب | الإجراء |
|---|---|---|
| Extension: intl | غير محمّلة في PHP المحلي | غير مطلوبة — التنسيق العربي داخلي |
| HTTPS | معطّل محلياً | يفعّل تلقائياً على الاستضافة بـHTTPS |
| Installer file | موجود | يُحذف عند النشر |
| Environment: local | بيئة التطوير | يتحوّل إلى production عند النشر |
| Debug mode: on | للتطوير | يُطفأ عند النشر |

---

## 5. مشكلات تم حلها

| المشكلة | الحل |
|---|---|
| مسار المشروع يحتوي مسافة → `REQUEST_URI` مُرمّز و`SCRIPT_NAME` مفكوك | `Request::path()` يجرّب النسختين، و`basePath()` يرمّز المقاطع غير الآمنة |
| `/ar/` يولّد canonical مكرر | `url('')` بدون slash + تحويل 301 لأي مسار بشرطة أخيرة |
| Apache (Windows) يحوّل 419 إلى 500 | `Response::send()` يرسل سطر حالة صريحاً `419 Page Expired` |
| أوزان الخط متطابقة | ملف variable واحد لكل subset بوزن `300 900` |
| قراءة charset من `SHOW VARIABLES` بشكل خاطئ | استخدام `fetch()` وقراءة عمود `Value` |
| ffmpeg لا يُكتشف عبر Apache لكن يعمل في CLI | إضافة بحث في WinGet لكل ملفات `C:/Users/*` |
| `use` بعد كود في bootstrap | نقل الاستيرادات للأعلى |

**لا توجد أخطاء مفتوحة معروفة حتى الآن.**

---

## 6. القيود والملاحظات

- ffmpeg اختياري: عند توفره يتم توليد WebM؛ وإلا يبقى MP4 كما هو (سياسة المرحلة 3).
- تحويل الصور إلى WebP يتم عبر GD (متاح ومُتحقق منه).
- شعار YouTube لا يمكن إزالته قانونياً من مشغّل YouTube؛ التحكمات ستكون مخصّصة للموقع (المرحلة 3).
- `intl` غير مطلوب؛ التنسيق العربي داخلي.
- التصميم الحالي هو واجهة تعريضية للهوية، وسيُبنى الموقع الكامل تدريجياً حسب المراحل.

---

## 7. الخطوة التالية

**بانتظار مراجعتك لنتيجة المرحلة 0.**  
بعد الموافقة تبدأ **المرحلة 1: المصادقة والصلاحيات** — بدون تنفيذها قبل موافقتك.

---

## 8. تشغيل سريع (محلي)

1. شغّل Apache + MySQL من XAMPP.
2. افتح: `http://localhost/Novavix%20Academy/install.php` (مرة واحدة).
3. بعد التثبيت: `http://localhost/Novavix%20Academy/` يحوّلك إلى `/ar`.
4. اختبارات: `C:\xampp\php\php.exe tests\run.php`.
5. التشخيص (تطوير فقط): `/ar/skeleton`.
