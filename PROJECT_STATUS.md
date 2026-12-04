# Novavix Academy — حالة المشروع

> آخر تحديث: 2026-12-04  
> الإصدار: **0.2.0** — المرحلة 1 (المصادقة والصلاحيات)  
> الحالة: **مكتملة وظيفياً واختباراتها، بانتظار مراجعتك وموافقتك الصريحة قبل المرحلة 2**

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
| **1** | المصادقة والصلاحيات (تسجيل، دخول، أدوار، صلاحيات، استعادة كلمة المرور، حسابي) | ✅ **مكتملة — بانتظار مراجعتك** |
| 2 | لوحة التحكم + إدارة المحتوى التعريفي (صفحات، قوائم، وسائط، إعدادات) | ⏸️ لم تبدأ |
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
- منع الوصول إلى `.git` وكل الملفات/المجلدات المخفية عبر `.htaccess`، مع استثناء مسار `.well-known/` لتحديات ACME (تم التحقق: 403).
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

## 4. ما تم إنجازه في المرحلة 1

### 4.1 المايغريشن والبيانات

`database/migrations/002_auth.sql` (batch 2) أضاف:

| الجدول | المحتوى |
|---|---|
| `nv_roles` | 4 أدوار نظامية: `super_admin`, `admin`, `instructor`, `student` |
| `nv_permissions` | 11 صلاحية ذرّية (`admin.access`, `users.manage`, `courses.manage`, `roles.manage`, …) |
| `nv_role_permissions` | 26 ربطاً: super_admin=11، admin=10 (بدون `roles.manage`)، instructor=4، student=1 |
| `nv_users` | الحسابات، البريد الفريد، `password_hash`, `status`, `session_version`, `last_login_at` |
| `nv_login_attempts` | محاولات الدخول للحد من التخمين (بريد + IP + وقت + نجاح/فشل) |
| `nv_password_resets` | `token_hash` (SHA-256 فقط)، `expires_at`, `used_at`, `ip` |

**لا توجد حسابات مزروعة ولا كلمة مرور ثابتة في الكود أو قاعدة البيانات.**

### 4.2 الخدمات والمسارات

| المكوّن | الوظيفة |
|---|---|
| `Services/Auth.php` | جلسة المستخدم، RBAC (`can/hasRole`)، تسجيل، دخول، خروج، تغيير كلمة المرور، فحص `session_version` والمهلة |
| `Services/PasswordPolicy.php` | Argon2id، إعادة التجزئة عند الحاجة، سياسة 8–128 حرفاً بحرف ورقم |
| `Services/LoginThrottle.php` | 5 محاولات فاشلة/15 دقيقة لكل بريد+IP، وسقف أوسع لكل IP، ومسح عند نجاح الدخول |
| `Services/PasswordReset.php` | رمز عشوائي 32 بايت (64 hex)، يُخزَّن SHA-256 فقط، صلاحية 60 دقيقة، استخدام مرة واحدة، وإبطال الرموز السابقة |
| `Services/Mailer.php` | Driver `log` يكتب الرسالة كاملة إلى `storage/logs/mail-YYYY-MM-DD.log` (محمي 403) — لا يظهر الرمز للزائر |
| `Http/Middleware/*` | `Authenticate`, `Guest`, `Role`, `Permission`, `VerifyCsrf` — تُنفَّذ على السيرفر قبل المتحكم |
| `Core/Router.php` | دعم middleware لكل مسار بسلسلة صحيحة من الخارج للداخل |

المسارات المضافة:

```
GET/POST  /{locale}/login
GET/POST  /{locale}/register
POST      /{locale}/logout                (Auth + CSRF)
GET/POST  /{locale}/forgot-password
GET/POST  /{locale}/reset-password
GET       /{locale}/account               (Auth)
POST      /{locale}/account/profile       (Auth + CSRF)
POST      /{locale}/account/password      (Auth + CSRF)
GET       /{locale}/admin                 (Auth + Role + Permission)
```

### 4.3 الأمان المطبّق

- **كلمات المرور:** Argon2id، مع hash وهمي لموازنة زمن الرد عند بريد غير موجود، وإعادة تجزئة تلقائية عند تغيّر الخوارزمية.
- **عدم كشف الحسابات:** رسالة دخول واحدة (`credentials`) للبريد الخطأ أو الحساب غير الموجود، مع 422.
- **الجلسات:** تجديد معرف الجلسة عند الدخول والخروج، `session_version` لإبطال الجلسات بعد تغيير/استعادة كلمة المرور، مهلة خمول 120 دقيقة ومهلة مطلقة 720 دقيقة.
- **CSRF:** على كل POST (دخول، تسجيل، خروج، استعادة، حسابي)، ويُعاد توليد الرمز بعد الدخول/الخروج/تغيير كلمة المرور. الفشل = 419.
- **الحد من التخمين:** 429 بعد 5 محاولات فاشلة، والنجاح يمسح الفشل.
- **التفويض:** `Auth::can()` يقرأ `nv_role_permissions` من قاعدة البيانات، وsuper_admin يتجاوز الفحص؛ واجهة المستخدم تعكس النتيجة فقط.
- **رفض تعديل الدور/الحالة/البريد:** نموذج البروفايل يحدّث الاسم والهاتف والنبذة فقط.
- **bin/** محجوب عبر `.htaccess` (403)، والملفات لا تعمل من الويب لأنها CLI-only.
- **الصفحات:** 403 جديدة بنفس هوية الموقع، ورسائل AR/EN.

### 4.4 الواجهة

- صفحات `login`, `register`, `forgot`, `reset` بتصميم Premium Modern، AR/EN، RTL/LTR، Dark/Light، وحالات خطأ حقيقية.
- صفحة `account`: بيانات الحساب (بريد/دور/حالة/تاريخ انضمام)، تعديل الاسم/الهاتف/النبذة، تغيير كلمة المرور، خروج POST.
- بوابة `/admin` مؤقتة تعرض الدور والصلاحيات الفعلية وتوضّح أن اللوحة الكاملة في المرحلة 2.
- الهيدر يعرض «دخول/إنشاء حساب» للزائر، و«حسابي» (+ «الإدارة» عند الصلاحية) للمسجّل، مع روابط قائمة الموبايل.
- رسائل Flash تظهر في تخطيط الصفحة، وفوتر المرحلة أصبح 1.

### 4.5 الملفات المضافة/المعدلة

| النوع | الملفات |
|---|---|
| جديد | `app/Services/{Auth,PasswordPolicy,LoginThrottle,PasswordReset,Mailer}.php`, `app/Http/Middleware/{Authenticate,Guest,Role,Permission,VerifyCsrf}.php`, `app/Controllers/{Auth,Account,Admin}Controller.php`, `app/Views/auth/{login,register,forgot,reset}.php`, `app/Views/account/show.php`, `app/Views/admin/index.php`, `app/Views/errors/403.php`, `app/Views/partials/form-errors.php`, `database/migrations/002_auth.sql`, `bin/{migrate,create-admin}.php`, `tests/{auth,http-auth}.php` |
| معدّل | `app/Core/Router.php`, `app/routes.php`, `app/helpers.php`, `app/Controllers/Controller.php`, `app/Views/layouts/app.php`, `app/Views/partials/{header,footer}.php`, `assets/css/app.css`, `lang/{ar,en}.php`, `config/config.php`, `.htaccess` |

### 4.6 أدوات CLI

```bash
php bin/migrate.php          # ينفّذ المايغريشنز المعلّقة فقط (آمن للتكرار)
php bin/create-admin.php     # إنشاء أول حساب إداري تفاعلياً — بدون كلمة مرور افتراضية
```

`create-admin.php` يطلب الدور (super_admin/admin) والبيانات وكلمة المرور، ويرفض بريداً موجوداً، ولا يُتاح عبر الويب. لا يوجد حساب super_admin مُنشأ مسبقاً؛ أنشئه عند الحاجة.

---

## 5. نتائج الاختبارات

### 5.1 المرحلة 0 — اختبارات CLI

الأمر: `C:\xampp\php\php.exe tests\run.php`

```
Result: 20 passed, 0 failed, 20 total
```

تشمل: التحميل، التثبيت، استثناء الأسرار من Git، اتصال DB، المايغريشنز، الإعدادات (bool casting)، ترجمة AR/EN، تقسيم اللغة (3 حالات)، الاتجاهات، التهريب، CSRF، تجزئة كلمة المرور (argon2id متاح)، Router، 404، render مع layout، Base URL، صلاحية الكتابة (storage/uploads)، اكتشاف ffmpeg.

### 5.2 المرحلة 1 — اختبارات CLI

الأمر: `C:\xampp\php\php.exe tests\auth.php`

```
14/14 checks passed
```

تشمل: زرع الأدوار والصلاحيات (4/11/26)، رفض البيانات غير الصالحة، إنشاء طالب بتجزئة argon2id، منع البريد المكرر (حتى بأحرف كبيرة)، رسالة دخول موحّدة للبريد الخطأ وغير الموجود، إنشاء جلسة صحيحة، إبطال الجلسة عند تغيّر `session_version`، إبطالها بانتهاء الخمول، مصفوفة صلاحيات instructor/admin/super_admin، رمز استعادة مُجزّأ واحد الاستخدام ومنتهي الصلاحية، إبطال الجلسات بعد الاستعادة، اشتراط كلمة المرور الحالية ومنع تكرارها، الحد من المحاولات، وترتيب middleware في Router.

### 5.3 المرحلة 1 — اختبارات HTTP

الأمر: `C:\xampp\php\php.exe tests\http-auth.php`

```
15/15 HTTP checks passed
```

| التدفق | النتيجة |
|---|---|
| `GET /ar/login` | 200 — RTL، رمز CSRF موجود |
| `POST /en/login` بدون رمز | **419** |
| تسجيل جديد → `/en/account` | 302 ثم 200، البريد والدور ظاهران، رمز CSRF تجدّد |
| طالب يفتح `/en/admin` | **403** |
| `GET /ar/logout` | 404 (الخروج POST فقط) |
| خروج صحيح ثم `/ar/account` | 302 إلى `/ar/login?next=...` |
| بيانات دخول خاطئة | **422** برسالة عربية موحّدة لا تكشف وجود الحساب |
| دخول صحيح ثم `/en/account` | 200 — الجلسة تعمل عبر اللغات |
| مسجّل يفتح `/ar/login` أو `/en/register` | 302 إلى حسابي |
| تسجيل بريد مكرر | **422** «مسجل بالفعل» |
| استعادة كلمة المرور | رمز من سجل البريد → 200 → تغيير → 302 دخول → إعادة استخدام الرابط **410** |
| `POST /en/account/profile` بدون رمز | **419** |
| محاولة تعديل البريد/الدور/الحالة من البروفايل | تُتجاهل — بيانات الملف فقط تتغير |
| خمس محاولات دخول فاشلة ثم سادسة | **429** برسالة «محاولات كثيرة» |
| واجهة الطالب | لا رابط `/admin` في الهيدر |
| الرؤوس والكوكي | CSP+nonce، XFO، nosniff، HttpOnly، SameSite=Lax |

### 5.4 عرض المتصفح والاستجابة (Chrome/CDP)

بقياسات viewport فعلية 320px و390px (وليس تصغير نافذة):

| الصفحة / الحالة | النتيجة |
|---|---|
| `/ar/login` 320px Dark | 320 = 320، `dir=rtl`، `lang=ar`، لا overflow |
| `/ar/login` 390px Light | 390 = 390، الثيم light فعّال، لا overflow |
| `/en/register` 390px Light | 390 = 390، `dir=ltr`، النموذج كامل |
| `/en/account` 320px بعد تسجيل حقيقي | 320 = 320، البطاقات والحقول داخل الشاشة |
| `/ar/account` 390px Dark | 390 = 390، RTL سليم |
| زر الثيم | dark → light، يُحفظ في `localStorage` ويبقى بعد الانتقال للرئيسية |
| قائمة الموبايل 320px | تُفتح وتُظهر «حسابي» فقط (بدون «الإدارة») |

### 5.5 المرحلة 0 — فحوص HTTP (مرجعية)

| الطلب | النتيجة |
|---|---|
| `GET /` | 302 → `/ar` |
| `GET /ar` | 200 — RTL، عنوان عربي |
| `GET /en` | 200 — LTR، عنوان إنجليزي |
| `GET /ar/` | 301 → `/ar` (رابط canonical واحد) |
| `GET /ar/skeleton` | 200 — **56 سليم / 5 تنبيه / 0 خطأ** |
| `GET /ar/nope` | 404 |
| `POST /ar/skeleton/csrf` برمز صحيح | 302 → `/ar/skeleton?csrf=ok` + رسالة نجاح |
| `POST /ar/skeleton/csrf` برمز خاطئ | 419 — وروابط اللغة فيها تشير إلى `/ar` و`/en` (وليست مسار POST) |
| `GET /install.php` بعد التثبيت | 200 — صفحة "مثبّت" |
| `GET /config/config.local.php` | 403 Forbidden |
| `GET /.git/config` و`/.git/HEAD` و`/.git/index` و`/.git/logs/HEAD` | 403 Forbidden (بعد الإصلاح) |
| `GET /.htaccess` و`/.gitignore` | 403 Forbidden |
| الأصول (CSS/JS/خط/أيقونة) | 200، أحجام سليمة |
| رؤوس الأمان | CSP+nonce، XFO، nosniff، Referrer-Policy، Permissions-Policy، COOP |
| عرض 320 / 360 / 390px (AR وEN) | `scrollWidth == innerWidth`، صفر عناصر خارجة، حتى مع فتح قائمة الموبايل |

### 5.6 تنبيهات التشخيص الخمسة (مقصودة)

| التنبيه | السبب | الإجراء |
|---|---|---|
| Extension: intl | غير محمّلة في PHP المحلي | غير مطلوبة — التنسيق العربي داخلي |
| HTTPS | معطّل محلياً | يفعّل تلقائياً على الاستضافة بـHTTPS |
| Installer file | موجود | يُحذف عند النشر |
| Environment: local | بيئة التطوير | يتحوّل إلى production عند النشر |
| Debug mode: on | للتطوير | يُطفأ عند النشر |

### 5.7 إصلاحات ما بعد تدقيق المرحلة 0

| الإصلاح | الملف | نتيجة التحقق |
|---|---|---|
| حجب `.git` والملفات المخفية مع استثناء `.well-known/` | `.htaccess` | `.git/config` و`.git/HEAD` و`.git/index` و`.git/logs/HEAD` و`.htaccess` و`.gitignore` كلها **403**؛ `/ar` و`/en` والأصول **200**؛ `.well-known/...` غير محجوب (يمر للتطبيق) |
| منع overflow عند 320px والحفاظ على أهداف لمس 40px | `assets/css/app.css` | 320/360/390 (AR وEN): `scrollWidth == innerWidth`، لا عناصر خارجة، والقائمة المفتوحة سليمة. زرّا الهيدر 40px عند 320px |
| روابط اللغة في صفحات POST تذهب إلى الصفحة الرئيسية للغة | `app/helpers.php` | `POST /ar/skeleton/csrf` برمز خاطئ → 419، ورابط EN = `/en` (200)؛ `POST /en/...` → رابط AR = `/ar` (200). روابط GET ما زالت تحافظ على المسار والـquery |
| رفع رقم الإصدار لكسر كاش الأصول | `config/config.php` | `?v=0.1.2` ثم `?v=0.2.0` على CSS/JS |

---

## 6. مشكلات تم حلها

| المشكلة | الحل |
|---|---|
| مسار المشروع يحتوي مسافة → `REQUEST_URI` مُرمّز و`SCRIPT_NAME` مفكوك | `Request::path()` يجرّب النسختين، و`basePath()` يرمّز المقاطع غير الآمنة |
| `/ar/` يولّد canonical مكرر | `url('')` بدون slash + تحويل 301 لأي مسار بشرطة أخيرة |
| Apache (Windows) يحوّل 419 إلى 500 | `Response::send()` يرسل سطر حالة صريحاً `419 Page Expired` |
| أوزان الخط متطابقة | ملف variable واحد لكل subset بوزن `300 900` |
| قراءة charset من `SHOW VARIABLES` بشكل خاطئ | استخدام `fetch()` وقراءة عمود `Value` |
| ffmpeg لا يُكتشف عبر Apache لكن يعمل في CLI | إضافة بحث في WinGet لكل ملفات `C:/Users/*` |
| `use` بعد كود في bootstrap | نقل الاستيرادات للأعلى |
| `.git` وملفات VCS المخفية مكشوفة عبر HTTP | قاعدة `[F,L]` في `.htaccess` مع استثناء `.well-known/` |
| هيدر الموبايل يتجاوز الشاشة عند 320px | breakpoint `max-width: 359.98px` في `app.css` مع أهداف لمس 40px |
| رابط تبديل اللغة في 419 يعيد مسار POST فيرجع 404 | `switch_locale_url()` يعيد الصفحة الرئيسية للغة عند الطلبات غير GET/HEAD |

**لا توجد أخطاء مفتوحة معروفة حتى الآن. تبقى تحذيرات غير مانعة موثّقة في تقرير التدقيق (تكرار nosniff، `X-Powered-By`، CSP `unsafe-inline`، رسائل المثبّت، وإصدار المثبّت 0.1.0).**

---

## 7. القيود والملاحظات

- ffmpeg اختياري: عند توفره يتم توليد WebM؛ وإلا يبقى MP4 كما هو (سياسة المرحلة 3).
- تحويل الصور إلى WebP يتم عبر GD (متاح ومُتحقق منه).
- شعار YouTube لا يمكن إزالته قانونياً من مشغّل YouTube؛ التحكمات ستكون مخصّصة للموقع (المرحلة 3).
- `intl` غير مطلوب؛ التنسيق العربي داخلي.
- **البريد محلياً:** driver=`log` يكتب رسالة الاستعادة كاملة إلى `storage/logs/` (محمي 403). قبل الإنتاج يجب توصيل SMTP؛ بدونه لن يستلم المستخدم الحقيقي رابط الاستعادة.
- **«تذكرني»** غير منفّذ في المرحلة 1 (الجدول `nv_remember_tokens` مخطط لمرحلة لاحقة)؛ الجلسة تنتهي بالخمول أو بتغيير كلمة المرور.
- **لا يوجد حساب إداري مزروع.** أنشئ أول super_admin بالأمر `php bin/create-admin.php` ثم غيّر كلمة المرور من «حسابي».
- التصميم الحالي هو واجهة تعريضية للهوية، وسيُبنى الموقع الكامل تدريجياً حسب المراحل.

---

## 8. الخطوة التالية

**بانتظار مراجعتك لنتيجة المرحلة 1.**  
لم تبدأ أي أعمال من **المرحلة 2** (لوحة التحكم، إدارة المحتوى، أو أي وظائف كورسات/مدفوعات/بوابة طالب) — وسألتزم بعدم البدء قبل موافقتك الصريحة.

---

## 9. تشغيل سريع (محلي)

1. شغّل Apache + MySQL من XAMPP.
2. افتح: `http://localhost/Novavix%20Academy/install.php` (مرة واحدة).
3. بعد التثبيت: `http://localhost/Novavix%20Academy/` يحوّلك إلى `/ar`.
4. طبّق المايغريشنز: `C:\xampp\php\php.exe bin\migrate.php`.
5. أنشئ حساباً إدارياً: `C:\xampp\php\php.exe bin\create-admin.php`.
6. اختبارات: `tests\run.php` ثم `tests\auth.php` ثم `tests\http-auth.php`.
7. التشخيص (تطوير فقط): `/ar/skeleton`.
