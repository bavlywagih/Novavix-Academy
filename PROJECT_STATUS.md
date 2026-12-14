# Novavix Academy — حالة المشروع

> **ملاحظة:** هذا المستند تاريخي حتى المرحلة 3.1. الحالة الحالية هي الإصدار 0.6.0 مع التعلّم والشهادات والطلبات والبلوكات وCode Lab والاختبارات والواجبات والاقتصاد والتقارير؛ راجع `README.md` و`CHANGELOG.md` و`PHASE23_REPORT.md`.
>
> **الحالة الحالية (2026-12-14):** الإصدار `0.6.0`، **25 Migration** مطبقة على قاعدتي الاختبار والتشغيل (حتى `025_quizzes`؛ التطبيق على التشغيل في batch 19 بعد نسخة احتياطية خارج جذر الويب `C:/xampp/novavix_backups/novavix_academy_20261214_131146_pre025.sql` تم التحقق من استعادتها: 57 جدولاً و258 صفاً متطابقة)، **61 جدول تطبيق + `nv_schema_migrations`** (62 إجمالاً). المراحل 18–23 مكتملة ومختبرة: الاقتصاد والكوبونات، الشهادات والتقييمات والردود، التتبّع المقيس، الطلبات والإشعارات، إدارة طلاب الكورسات، الصفحة الرئيسية، Code Lab الكامل (نسخ المشاريع، إعادة تعيين SQL، معاينة محمية، أحجام معاينة، لمس 44px)، ونظام الاختبارات الكامل. التفاصيل في `PHASE23_REPORT.md` و`docs/PROJECT_COMPLETION_ROADMAP.md`. المحتوى القديم في `nv_course_lessons.content` يعمل، وكل أنواع البلوكات الخمسة تعمل، والدفع اليدوي دورة كاملة. القيود المعروفة (البريد الحقيقي، Google OAuth، بوابات الدفع الخارجية، تنفيذ PHP/SQL على الاستضافة، إعدادات الإنتاج) موثّقة في قسم `Known Limitations` داخل `README.md`.
>
> آخر تحديث أصلي: 2026-12-04
> الإصدار الأصلي: **0.3.1** — المرحلة 1 + Google OAuth (المرحلة 2) + إصلاح تسجيل الـquery
> الحالة الأصلية: **Phase 3 — Step 1 (سجل النشاط + عزل الاختبارات) بعد إصلاحات المراجعة، بانتظار موافقتك الصريحة قبل Step 2**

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
| **1** | المصادقة والصلاحيات (تسجيل، دخول، أدوار، صلاحيات، استعادة كلمة المرور، حسابي) + تقوية أمان 0.2.1 و0.2.2 | ✅ **مكتملة** |
| **2** | Google OAuth: دخول/إنشاء حساب/ربط الحساب عبر OpenID Connect + PKCE | ✅ **مكتملة — بانتظار مراجعتك** |
| 2-ب | لوحة التحكم + إدارة المحتوى التعريفي (صفحات، قوائم، وسائط، إعدادات) | ⏸️ لم تبدأ |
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
- `ARCHITECTURE.md` — القرارات المعمارية وخريطة الـ39 جدولاً وخطة النشر

---

## 4. ما تم إنجازه (المرحلة 1 + Google OAuth)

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
| `nv_rate_limits` | حدود المعدل بنافذة منزلقة لكل bucket + بريد/IP (أُضيف في `003_security_hardening.sql`, batch 3) |

**لا توجد حسابات مزروعة ولا كلمة مرور ثابتة في الكود أو قاعدة البيانات.**

### 4.2 الخدمات والمسارات

| المكوّن | الوظيفة |
|---|---|
| `Services/Auth.php` | جلسة المستخدم، RBAC (`can/hasRole`)، تسجيل، دخول، خروج، تغيير كلمة المرور، فحص `session_version` والمهلة |
| `Services/PasswordPolicy.php` | Argon2id، إعادة التجزئة عند الحاجة، سياسة 8–128 حرفاً بحرف ورقم |
| `Services/LoginThrottle.php` | 5 محاولات فاشلة/15 دقيقة لكل بريد+IP، وسقف أوسع لكل IP، ومسح عند نجاح الدخول |
| `Services/PasswordReset.php` | رمز عشوائي 32 بايت (64 hex)، يُخزَّن SHA-256 فقط، صلاحية 60 دقيقة، استخدام مرة واحدة، وإبطال الرموز السابقة |
| `Services/Mailer.php` | Driver `log` يكتب **بيانات وصفية فقط** (مستلم/مرسل/موضوع/طول الجسم) إلى `storage/logs/mail-YYYY-MM-DD.log` (محمي 403) — لا جسم رسالة ولا رابط استعادة |
| `Services/RateLimiter.php` | نافذة منزلقة في قاعدة البيانات لطلبات الاستعادة والتسجيل (bucket + identifier + IP) بحدود قابلة للضبط |
| `Services/PasswordReset.php` | رابط الاستعادة `…/reset-password#token=…` (Fragment لا يصل للسيرفر)، والتحقق يتم عبر POST |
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

- **كلمات المرور:** Argon2id، مع hash وهمي **بنفس خوارزمية وبارامترات** الحسابات الحقيقية (memory 65536, time 4, threads 1) لموازنة زمن الرد عند بريد غير موجود، وإعادة تجزئة تلقائية عند تغيّر الخوارزمية.
- **عدم كشف الحسابات:** رسالة دخول واحدة (`credentials`) للبريد الخطأ أو الحساب غير الموجود، مع 422، ومسار تحقق متكافئ زمنياً.
- **الجلسات:** تجديد معرف الجلسة عند الدخول والخروج، `session_version` لإبطال الجلسات بعد تغيير/استعادة كلمة المرور، مهلة خمول 120 دقيقة ومهلة مطلقة 720 دقيقة، و`session.gc_maxlifetime` يُضبط على 43200 ثانية ليطابق أطول مهلة (لا حذف مبكر من PHP).
- **CSRF:** على كل POST (دخول، تسجيل، خروج، استعادة، حسابي)، ويُعاد توليد الرمز بعد الدخول/الخروج/تغيير كلمة المرور. الفشل = 419.
- **الحد من التخمين:** 429 بعد 5 محاولات فاشلة، والنجاح يمسح الفشل.
- **حدود المعدل:** طلبات الاستعادة (3/بريد و10/IP كل 15 دقيقة) والتسجيل (10/IP كل 60 دقيقة)، قابلة للضبط من `config/config.php`، وتُطبَّق قبل البحث عن الحساب.
- **رابط الاستعادة:** يصل كـFragment (`#token=…`) فلا يظهر في Apache access log؛ صفحة الاستعادة تنقله لحقل مخفي عبر JS ثم تحذفه من شريط العنوان، والإرسال POST.
- **السجلات:** `Logger::redact()` يخفي المفاتيح الحساسة وقيم 64-hex من الرسائل والسياق وURI؛ وسجل البريد لا يحفظ الجسم.
- **الـProxy:** `X-Forwarded-For`/`X-Forwarded-Proto` تُهمَل إلا إذا كان `REMOTE_ADDR` ضمن `security.trusted_proxies` (فارغة افتراضياً، وتدعم CIDR).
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
NV_CONFIG_FILE="$PWD/config/config.test.php" php bin/migrate.php   # المايغريشنز المعلّقة على قاعدة الاختبار
php bin/migrate.php --status                                       # عرض القاعدة والمطبَّق والمعلّق بدون كتابة
php bin/migrate.php                                                # على قاعدة الموقع: يطلب تأكيدًا (أو --yes للنشر)
php bin/create-admin.php     # إنشاء أول حساب إداري تفاعلياً — بدون كلمة مرور افتراضية
```

منذ Phase 21 يمنع `app/Core/RuntimeGuard.php` أي كتابة من الـCLI على قاعدة لا تنتهي بـ`_test` دون تأكيد صريح (`--yes` أو `NV_ALLOW_RUNTIME_WRITE=1`)؛ الطلبات الويب لا تتأثر. التفاصيل في `ARCHITECTURE.md` §17.6 والاختبار في `tests/runtime-guard.php`.

`create-admin.php` يطلب الدور (super_admin/admin) والبيانات وكلمة المرور، ويرفض بريداً موجوداً، ولا يُتاح عبر الويب. لا يوجد حساب super_admin مُنشأ مسبقاً؛ أنشئه عند الحاجة.

### 4.7 جولة تقوية الأمان (0.2.1)

عولجت نتائج التدقيق الأمني دون تغيير المعمارية أو إعادة كتابة المصادقة:

| البند | المعالجة | التحقق |
|---|---|---|
| كشف الحساب بالزمن | `DUMMY_HASH` أصبح Argon2id بنفس بارامترات `PasswordPolicy::hash()`؛ التحقق الوهمي يستهلك نفس التكلفة | 7 عينات: حقيقي 212.9ms مقابل وهمي 205.7ms (**0.97x**) |
| تسريب رمز الاستعادة | الرابط `#token=…` (Fragment) + نقل JS لحقل مخفي + POST؛ `Logger::redact()` للمفاتيح الحساسة و64-hex؛ سجل البريد بيانات وصفية فقط | لا `token=` في access log أو سجل التطبيق؛ لا جسم بريد في سجل البريد |
| إغراق البريد/إبطال الروابط | `nv_rate_limits` + `RateLimiter`؛ الاستعادة 3/بريد و10/IP لكل 15 دقيقة قبل البحث عن الحساب، والتسجيل 10/IP لكل 60 دقيقة | الطلب الرابع للاستعادة لا ينشئ رمزاً؛ طلب التسجيل الزائد 429 |
| IP خلف Proxy | `Request::ip()`/`isHttps()` يثقان بـXFF/XFP فقط من `trusted_proxies` (فارغة افتراضياً، CIDR مدعوم) | رؤوس مزيفة متجاهلة، وسلسلة موثوقة تُحل للعميل |
| Session GC | `session.gc_maxlifetime = max(idle, absolute) × 60` قبل `session_start` | 43200s ≥ 43200s |
| إدخال كلمة المرور في Windows | فحص TTY و`stty` (بما فيه Git Bash)، تحذير صريح قبل الإدخال المرئي، ولا كلمة مرور في argv أو السجلات | تحذير ظاهر عند تعذّر الإخفاء |
| اختبارات دائمة | أُضيفت 8 فحوص CLI و4 فحوص HTTP تغطي البنود أعلاه | 61/61 وقتها (الإجمالي الحالي 97/97 بعد المرحلة 2 وإصلاح 0.3.1) |

**الملفات الجديدة:** `app/Services/RateLimiter.php`, `database/migrations/003_security_hardening.sql`.
**الملفات المعدلة:** `app/Services/{Auth,Mailer,PasswordReset}.php`, `app/Core/{Logger,Request}.php`, `app/Controllers/AuthController.php`, `app/Views/auth/reset.php`, `app/bootstrap.php`, `bin/create-admin.php`, `config/config.php`, `tests/{run,auth,http-auth}.php`.

### 4.8 تقوية الأمان 0.2.2 — تنقيح تتبّع الاستثناءات

راجعت Final Acceptance Review ثغرة P1: كان `Logger::exception()` يسجل `getTraceAsString()`، وهذا يتضمن **قيم Arguments** (كلمات مرور، رموز استعادة، CSRF، جلسات) عندما يكون `zend.exception_ignore_args=Off`، بينما `Logger::scrub()` لا يستطيع تنقيح قيم حرة داخل نص التتبّع. عولجت المشكلة دون تغيير المعمارية:

| البند | المعالجة | التحقق |
|---|---|---|
| منع تسجيل Arguments | أُعيدت كتابة `Logger::exception()` لتبني `frames` من الحقول الآمنة فقط: `file`, `line`, `class`, `type`, `function`. لا `getTraceAsString()` ولا `args` | سجل حقيقي بعد استثناء يحمل كلمة مرور ورمزاً: لا يظهر أي جزء من القيمة، ولا مفتاح `args` أو `trace` |
| منع التجاوز من المستدعي | `Logger::exception()` يحذف أي `trace`/`args`/`frames` يمررها المستدعي قبل إضافة الإطارات الآمنة، ويطبّق `scrub()` على بقية السياق | سياق فيه `password`, `token`, `nested.secret`, رابط `token=` و`trace` خام: كله `[redacted]` |
| تشخيص كافٍ | يُسجَّل نوع الاستثناء ورسالته المنقّحة وملفه وسطره وقائمة الإطارات (بلا Arguments) | `type=RuntimeException`, `file`, `line>0`, `frames>0` في كل سجل |
| Defense in depth | `ini_set('zend.exception_ignore_args', '1')` في `app/bootstrap.php` قبل المعالجات. الإعداد `PHP_INI_ALL` ويعمل وقت التشغيل، ويُوصى به أيضاً في `php.ini` للإنتاج | الاختبار يعطّل الإعداد مؤقتاً (`0`) ويظل السجل آمناً، فلا يعتمد الإصلاح على الإعداد وحده |
| صفحة 500 | لوحة التتبّع في `errors/500.php` لا تُعرض إلا عندما `app.env=local`؛ الإنتاج يستقبل `null` من المعالج العام، فلا Trace للمستخدم حتى لو ضُبط `debug` خطأً | مسار الإنتاج لا يمرر الاستثناء للـView |

**الملفات المعدلة في 0.2.2:** `app/Core/Logger.php`, `app/bootstrap.php`, `app/Views/errors/500.php`, `config/config.php`, `tests/auth.php`, `PROJECT_STATUS.md`, `ARCHITECTURE.md`.

**اختبارات جديدة:** فحصان في `tests/auth.php`:
- `Exception logs omit password and reset-token arguments`
- `Exception context is scrubbed without losing diagnostics`

كلاهما يستخدم قيماً اصطناعية فريدة، ويعطّل `zend.exception_ignore_args` مؤقتاً لمحاكاة الإعداد الخطر، ثم يتأكد أن السجل لا يحوي القيمة الكاملة ولا أول 15 حرفاً منها، وأن التشخيص (class/file/line/frames) باقٍ. النتيجة الإجمالية وقتها: **63/63**.

---

### 4.9 المرحلة 2 — Google OAuth (0.3.0)

أُضيف تسجيل الدخول وإنشاء الحساب عبر **Google OpenID Connect Authorization Code Flow** مع PKCE، مع الحفاظ الكامل على الدخول بالبريد وكلمة المرور.

**التدفق:**

```
GET  /{locale}/auth/google                 (زائر فقط)
  → GoogleOAuth::start: state + nonce + PKCE verifier في الجلسة (15 دقيقة)
  → 302 إلى accounts.google.com

GET  /{locale}/auth/google/callback?code&state
  → consumeState: مطابقة hash_equals، استخدام واحد، رفض المنتهي
  → POST token endpoint (code + verifier + client_secret)
  → جلب/كاش Google JWKS ثم التحقق من توقيع RS256
  → فحص iss / aud / azp / exp / iat / nonce / email_verified / sub
  → GoogleAccount::signIn (دخول أو إنشاء طالب) أو link (بعد تسجيل دخول محلي)
  → Auth::loginById ثم إعادة توجيه آمنة
```

**قواعد الحساب:**

- مستخدم Google الجديد يُنشأ بدور `student` فقط، وبكلمة مرور عشوائية غير معروفة لا تُسجَّل؛ يستطيع تعيين كلمة مرور عبر «نسيت كلمة المرور».
- الهوية تُربط بـ`(provider, provider_subject)`، أي أن `sub` هو المعرّف الثابت.
- تكرار نفس `sub` يعيد نفس الحساب ولا ينشئ حساباً ثانياً؛ قاعدة البيانات تمنع التكرار حتى مع الطلبات المتزامنة.
- إذا وُجد بريد محلي مسبقاً **لا يتم الربط التلقائي ولا إنشاء حساب ثانٍ**؛ تظهر رسالة آمنة تطلب الدخول بكلمة المرور ثم الربط من «حسابي».
- الربط متاح فقط بعد تسجيل دخول محلي، ويبدأ بـ`POST` + CSRF + جلسة مطابقة، وليس برابط GET.
- إلغاء الربط `POST` + CSRF + كلمة المرور الحالية؛ حساب Google فقط (بلا كلمة مرور معروفة) يستخدم الاستعادة أولاً.
- لا تُخزَّن Access Tokens أو ID Tokens أو Refresh Tokens في قاعدة البيانات أو الجلسة بعد اكتمال الطلب.

**قاعدة البيانات — `004_google_oauth.sql`:**

| العمود | النوع | ملاحظات |
|---|---|---|
| `id` | BIGINT UNSIGNED | PK |
| `user_id` | BIGINT UNSIGNED | FK → `nv_users.id`، `ON DELETE CASCADE` |
| `provider` | VARCHAR(30) | `google` |
| `provider_subject` | VARCHAR(191) | Google `sub` |
| `email`, `email_verified` | — | بيانات وصفية للعرض، لا تُستخدم للربط التلقائي |
| `linked_at`, `last_login_at` | DATETIME | تتبّع |

قيود فريدة: `(provider, provider_subject)` و`(user_id, provider)`. لم تُعدَّل المايغريشنز القديمة.

**الأمان:**

| البند | التنفيذ |
|---|---|
| CSRF للتدفق | `state` عشوائي 256-bit، مرتبط بالجلسة، استخدام واحد، صلاحية 15 دقيقة، ومقارنة `hash_equals` |
| Replay / Nonce | `nonce` عشوائي 256-bit يُفحص داخل ID Token؛ الجلسة تُحذف عند الاستهلاك |
| PKCE | `code_verifier` عشوائي، `code_challenge` = SHA-256 Base64URL، `S256` |
| التوقيع | RS256 فقط مقابل JWKS؛ رفض `none`/HS256، ورفض `kid` مجهول، وتحديث الكاش مرة عند تدوير المفتاح |
| المطالبات | `iss` (Google فقط)، `aud`/`azp`، `exp`، `iat`، `nonce`، `email_verified=true`، `sub` |
| الصلاحيات | لا يُقرأ أي دور من Google؛ الإنشاء `student` دائماً، و`Auth::can()` يبقى مصدر الحقيقة |
| الأسرار | `client_id`/`client_secret`/`redirect_uri` في `config.local.php` فقط، والقيم الافتراضية فارغة |
| السجلات | `Logger` يسجّل **مسار الطلب فقط** بلا Query String أو Fragment، فلا يظهر `code`/`state`/`nonce`/الرموز/الأسرار حتى لو أضافها Google إلى الرابط؛ ويبقى الحدث التشغيلي وسبب آمن ومعرّف المستخدم |
| الحدود | إنشاء حسابات Google الجديدة محدود بنفس حد التسجيل (10/IP لكل 60 دقيقة) |

**الملفات الجديدة:** `database/migrations/004_google_oauth.sql`, `app/Services/{GoogleOAuth,GoogleIdToken,GoogleAccount}.php`, `app/Controllers/GoogleAuthController.php`, `tests/google-oauth.php`.

**الملفات المعدلة:** `app/routes.php`, `app/Controllers/AccountController.php`, `app/Views/auth/{login,register}.php`, `app/Views/account/show.php`, `assets/css/app.css`, `config/config.php`, `lang/{ar,en}.php`, `tests/http-auth.php`, `PROJECT_STATUS.md`, `ARCHITECTURE.md`.

**إعدادات Google المطلوبة منك:**

1. أنشئ OAuth Client ID من نوع **Web application** في Google Cloud Console.
2. أضف **Authorized redirect URI** بالقيمة الحرفية نفسها المضبوطة في `redirect_uri`، بما فيها `%20` إن كان مسار XAMPP يحوي مسافة. مثال إنتاجي:
   `https://example.com/ar/auth/google/callback`
3. ضع القيم في `config/config.local.php` (خارج Git):

```php
'google' => [
    'client_id'     => 'YOUR_CLIENT_ID.apps.googleusercontent.com',
    'client_secret' => 'YOUR_CLIENT_SECRET',
    'redirect_uri'  => 'https://example.com/ar/auth/google/callback',
],
```

بدون هذه القيم يظل الزر ظاهراً ويعيد رسالة آمنة «غير مفعّل بعد» ولا يحاول أي اتصال. لا توجد أي بيانات تجريبية في الكود.

### 4.10 إصلاح تسجيل Authorization Code في سجل التطبيق (0.3.1)

اكتُشف في المراجعة أن `Logger` كان يحفظ `REQUEST_URI` كاملاً، وأن قائمة المفاتيح الحساسة في `Logger::redact()` لا تشمل `code`. لذلك كان callback حقيقي مثل
`/en/auth/google/callback?code=…&state=…` يكتب الـAuthorization Code في `storage/logs/app-*.log`. لم تكتشفه الاختبارات السابقة لأنها تعمل في CLI حيث `uri = null`، ولأنها لا تمرّ على Apache.

**الإصلاح:**

- `Logger` صار يسجّل **مسار الطلب فقط** عبر `requestPath()` و`parse_url(..., PHP_URL_PATH)`، مع fallback يحذف أي `?query` أو `#fragment` من هدف طلب مشوّه.
- لم يُعتمد على إضافة `code` إلى قائمة المفاتيح الحساسة؛ حتى لو أضاف Google معاملات جديدة فلن يصل أي Query String إلى السجل.
- بقي سلوك `redact()` و`scrub()` وسجلات الأخطاء والاستثناءات كما هو، ولم تُغيَّر معمارية OAuth أو المصادقة.

**اختبار HTTP حقيقي دائم — `tests/http-oauth-log.php`:**

1. يفتح `/en/login` عبر cURL ويحصل على جلسة `nv_session` حقيقية.
2. يزرع `state` اصطناعياً في نفس ملف الجلسة (بدون verifier) ويستدعي `/en/auth/google/callback` عبر HTTP بقيم فريدة: code وstate وnonce وaccess_token وclient_secret.
3. لأن verifier غائب، يعيد `GoogleOAuth::complete()` السبب `malformed` قبل أي اتصال Google؛ الاختبار لا يحتاج شبكة أو أسراراً حقيقية.
4. يقرأ كامل ملف سجل اليوم `app-YYYY-MM-DD.log` بعد الطلب ويتحقق من أربعة أمور: وصول callback إلى مسار آمن، وجود حدث `auth.google_failed` التشغيلي، غياب القيم الخمس كاملة، وأن `uri` مسار فقط بلا `?` أو `#`.

**النتيجة الفعلية:** `4/4`، والحدث المسجّل كان:

```json
{"level":"WARNING","message":"auth.google_failed","context":{"reason":"malformed","mode":"login"},"uri":"/Novavix%20Academy/en/auth/google/callback"}
```

**ملاحظة Apache (لم تُعدَّل إعداداته):** إعداد XAMPP الحالي يستخدم `combined` مع `"%r"`، و`%r` هو سطر الطلب كاملاً **ويتضمن Query String**. لذلك قد تظهر قيم الاختبار الاصطناعية `oauth-code-…` في `apache/logs/access.log`، وهذا لا علاقة له بسجل التطبيق. لم يُحذف أو يُعدَّل أي سجل تاريخي. للإنتاج استخدم المسار فقط:

```apache
LogFormat "%h %l %u %t \"%m %U %H\" %>s %b" combined_path
CustomLog "logs/access.log" combined_path
```

`%m` هو method و`%U` هو المسار بلا Query، و`%H` هو البروتوكول. إن احتجت الـquery لأغراض تشخيصية أضف `%q` صراحةً وليس ضمن `%r`. قبل النشر: أوقف Apache، دوّر/أرشِف السجلات القديمة، ثم بدّل `LogFormat`/`CustomLog`.

**الملفات في 0.3.1:** `app/Core/Logger.php` (مسار فقط)، `tests/http-oauth-log.php` (جديد)، `config/config.php` (الإصدار)، `PROJECT_STATUS.md`, `ARCHITECTURE.md`. لا مايغريشن ولا تغيير في قاعدة البيانات.

### 4.11 المرحلة 3 — Step 1: سجل النشاط وعزل الاختبارات

**النطاق المنفّذ:** Migration 005 (`nv_activity_log`) وخدمة `AdminAudit` فقط، دون Dashboard أو Controllers أو إدارة مستخدمين. لا تغيير في تصميم قاعدة البيانات بعد المراجعة.

**إصلاحات ما بعد المراجعة الأمنية:**

- **F1 — فرض Transaction:** `AdminAudit::record()` يرفض الآن العمل خارج `Database::transaction()` ويرمي `LogicException`. الفحص بعد التحقق من المدخلات والـmetadata وقبل INSERT مباشرة؛ لا تفتح الخدمة Transaction ولا تبتلع الاستثناءات. كل الاختبارات الصحيحة تُغلّف الآن داخل Transaction، وأُضيف اختبار لرفض الاستدعاء الخارجي.
- **F2 — حماية اسم قاعدة الاختبار:** `config/config.test.php` يتحقق من `NV_TEST_DB_NAME` بنمط `^[a-z][a-z0-9_]*_test$` ويرفض أي اسم آخر، ويغطي CLI وHTTP Test Server معًا.
- **F3 — حماية `NV_TEST_URL`:** لا يُقبل إلا `http://127.0.0.1:8099` أو `http://localhost:8099`، ويُرفض HTTPS وأي Host أو Port أو Path أو Query آخر.
- **F4 — تضييق `NV_CONFIG_FILE`:** لا يمكن اختيار إلا `config/config.test.php` في سياق CLI/cli-server؛ `config.php` و`config.local.php` مرفوضان عبر هذا المسار. إعدادات الإنتاج الطبيعية لم تتغير.
- **الخصوصية:** يُخزَّن IPv4 كأول 24 بت فقط وIPv6 كأول 64 بت فقط، ولا يُخزَّن IP كاملًا ولا يُعرض في لوحة الإدارة. سياسة مدة الاحتفاظ والتنظيف يجب حسمها قبل الإنتاج، ولا يوجد نظام حذف أو تنظيف في Step 1.

**الاختبارات:** `tests/admin.php` أصبح 16 فحصًا و`tests/config.php` 6 فحوص جديدة. الإجمالي الحالي **119/119**: `21 + 23 + 22 + 27 + 4 + 16 + 6`. لا تغيير على قاعدة بيانات الموقع (`users=1`, `migrations=4`, لا يوجد `nv_activity_log`)، وقاعدة الاختبار تعود فارغة من بيانات المستخدمين والنشاط بعد التشغيل.

**الملفات في Step 1/remediation:** `database/migrations/005_admin_management.sql`، `app/Services/AdminAudit.php`، `app/bootstrap.php`، `config/config.test.php`، `tests/bootstrap.php`، `tests/setup.php`، `tests/server.php`، `tests/run.php`، `tests/auth.php`، `tests/http-auth.php`، `tests/google-oauth.php`، `tests/http-oauth-log.php`، `tests/admin.php`، `tests/config.php`، `PROJECT_STATUS.md`، `ARCHITECTURE.md`.

## 5. نتائج الاختبارات

### 5.1 المرحلة 0 — اختبارات CLI

الأمر: `C:\xampp\php\php.exe tests\run.php`

```
Result: 21 passed, 0 failed, 21 total
```

تشمل: التحميل، التثبيت، استثناء الأسرار من Git، اتصال DB، المايغريشنز، الإعدادات (bool casting)، ترجمة AR/EN، تقسيم اللغة (3 حالات)، الاتجاهات، التهريب، CSRF، تجزئة كلمة المرور (argon2id متاح)، Router، 404، render مع layout، Base URL، صلاحية الكتابة (storage/uploads)، اكتشاف ffmpeg، و**تغطية `session.gc_maxlifetime` للمهلة المعلنة**.

### 5.2 المرحلة 1 — اختبارات CLI

الأمر: `C:\xampp\php\php.exe tests\auth.php`

```
23/23 checks passed
```

تشمل الأساس السابق (زرع الأدوار 4/11/26، رفض البيانات غير الصالحة، Argon2id، منع تكرار البريد، الرسالة الموحّدة، الجلسة وإبطالها بـ`session_version` والخمول، مصفوفة الصلاحيات، رمز الاستعادة، تغيير كلمة المرور، الحد من المحاولات، ترتيب middleware) بالإضافة إلى:

- تحقق زمني متكافئ للبريد غير الموجود (0.97x عبر 7 عينات).
- رابط الاستعادة Fragment فقط ولا `?token=`.
- حد طلبات الاستعادة وإبطال الرمز السابق عند إعادة الطلب.
- خلو سجل التطبيق وسجل البريد من الرموز وكلمات المرور.
- **خلو تتبّع الاستثناءات من Arguments** (كلمة المرور والرمز) مع إبقاء class/file/line/frames.
- **تنقيح سياق الاستثناء** بما فيه القيم المتداخلة وروابط `token=`.
- Rate limiter يحجب ثم يسمح بعد انتهاء النافذة.
- تجاهل XFF/XFP من غير الموثوق، واحترامها من proxy موثوق.
- إبطال الجلسة بعد المهلة المطلقة (721 دقيقة).

### 5.3 المرحلة 1 — اختبارات HTTP

الأمر: `C:\xampp\php\php.exe tests\http-auth.php`

```
22/22 HTTP checks passed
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
| استعادة كلمة المرور | رابط Fragment → صفحة 200 بحقل مخفي بلا رمز → POST بتغيير → 302 → إعادة استخدام الرمز **410** |
| `POST /en/account/profile` بدون رمز | **419** |
| محاولة تعديل البريد/الدور/الحالة من البروفايل | تُتجاهل — بيانات الملف فقط تتغير |
| خمس محاولات دخول فاشلة ثم سادسة | **429** برسالة «محاولات كثيرة» |
| واجهة الطالب | لا رابط `/admin` في الهيدر |
| الرؤوس والكوكي | CSP+nonce، XFO، nosniff، HttpOnly، SameSite=Lax |
| تجديد الجلسة عند الدخول | معرف جديد فعلاً؛ الكوكي القديم → **302**، الجديد → 200 |
| حماية `/en/admin` لكل دور | طالب 403، admin 200، super_admin 200 (عبر HTTP) |
| تسجيل بحقول مزيفة `role_id=1` و`status=suspended` | يُخزَّن طالباً نشطاً (id=4) — لا تصعيد صلاحيات |
| تسجيل مكرر بعد الحد | 10 محاولات 422 ثم **429** «محاولات كثيرة» |
| أدوات داخلية عبر الويب | `/bin/create-admin.php` و`/config/config.local.php` و`/app/Services/Auth.php` → **403** |
| سجل البريد بعد طلب استعادة | بيانات وصفية بلا جسم وبلا 64-hex |
| زر Google في `/en/login` و`/ar/login` و`/en/register` | ظاهر بنص إنجليزي/عربي متوافق مع الاتجاه |
| رابط/إلغاء ربط Google كزائر | **403/302** إلى الدخول؛ لا تغيير من طلب غير موثّق |
| Callback بـ`state` مزوّر | 302 إلى الدخول برسالة آمنة AR/EN بلا كشف تفاصيل |
| بطاقة Google في `/ar/account` بعد الدخول | 200؛ بدء الربط POST+CSRF؛ إلغاء بلا CSRF → **419** |

### 5.4 المرحلة 2 — اختبارات Google OAuth

الأمر: `C:\xampp\php\php.exe tests\google-oauth.php`

```
27/27 checks passed
```

كل الفحوص محلية بلا أي اتصال Google حقيقي (HTTP وJWKS مُحقنان):

- توقيع صالح + ربط الهوية؛ رفض التوقيع المعدّل، `alg` غير RS256، `kid` مجهول.
- رفض `nonce` خاطئ، رمز منتهٍ، `audience` خاطئ، `issuer` خاطئ، بريد غير موثّق، و`sub` مفقود.
- الرابط يحوي `state` و`nonce` و`code_challenge` بطريقة S256 ونطاق `openid email profile`.
- `state` خاطئ مرفوض، والاستخدام الثاني (replay) مرفوض، والتوزيع بلا جلسة مرفوض.
- تبادل كود وهمي + JWKS وهمي → هوية صحيحة؛ فشل التبادل يعطي خطأً آمناً.
- مستخدم Google جديد = `student`، وتكرار `sub` يعيد نفس الحساب، والبريد المحلي الموجود لا يُنشئ حساباً ولا يُربط تلقائياً.
- الربط بعد دخول محلي ينجح؛ الهوية لا تُربط بمستخدمين اثنين؛ ولا هويتان لنفس المستخدم.
- إلغاء الربط يتطلب كلمة المرور الصحيحة.
- على مستوى المتحكم: callback وهمي ينشئ/يدخل ويعيد التوجيه؛ وربط من الحساب ينجح.
- فحص السجل الفعلي: لا `code`/`access_token`/`client_secret`/`id_token`/`state`/`nonce`، ويوجد `auth.google_login`.

### 5.4.1 اختبار HTTP حقيقي لتسريب الـquery (0.3.1)

الأمر: `C:\xampp\php\php.exe tests\http-oauth-log.php`

```
4/4 HTTP OAuth log checks passed
```

- Callback حقيقي عبر Apache/HTTP، وليس CLI: 302 إلى `/en/login` بلا كشف تفاصيل.
- الحدث التشغيلي `auth.google_failed` ما زال يُكتب، بكلمة `malformed` فقط.
- البحث في **كامل** ملف سجل اليوم `app-YYYY-MM-DD.log` لم يجد code/state/nonce/access token/client secret الاصطناعية.
- `uri` المسجّل هو `/Novavix%20Academy/en/auth/google/callback` بلا `?` أو `#`.

**الإجمالي: 21 + 23 + 22 + 27 + 4 = 97/97.**

### 5.5 عرض المتصفح والاستجابة (Chrome/CDP)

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
| `/ar/reset-password#token=…` (Chrome headless) | JS ينقل الرمز لحقل مخفي ويزيله من العنوان؛ السجل يعرض المسار فقط بلا رمز |

### 5.6 المرحلة 0 — فحوص HTTP (مرجعية)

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

### 5.7 تنبيهات التشخيص الخمسة (مقصودة)

| التنبيه | السبب | الإجراء |
|---|---|---|
| Extension: intl | غير محمّلة في PHP المحلي | غير مطلوبة — التنسيق العربي داخلي |
| HTTPS | معطّل محلياً | يفعّل تلقائياً على الاستضافة بـHTTPS |
| Installer file | موجود | يُحذف عند النشر |
| Environment: local | بيئة التطوير | يتحوّل إلى production عند النشر |
| Debug mode: on | للتطوير | يُطفأ عند النشر |

### 5.8 إصلاحات ما بعد تدقيق المرحلة 0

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
| P1: تتبّع الاستثناءات يسجّل Arguments بها كلمات مرور/رموز | `Logger::exception()` يبني إطارات آمنة بلا `args`، ويحذف أي `trace`/`args` من السياق؛ `zend.exception_ignore_args=1` كطبقة إضافية؛ لوحة 500 للتطوير المحلي فقط |

**لا توجد أخطاء مفتوحة معروفة حتى الآن. تبقى تحذيرات غير مانعة موثّقة (تكرار nosniff، `X-Powered-By`، CSP `unsafe-inline`، رسائل المثبّت وإصداره 0.1.0، الرموز التاريخية في سجل Apache، واعتماد إرسال البريد على SMTP).**

---

## 7. القيود والملاحظات

- ffmpeg اختياري: عند توفره يتم توليد WebM؛ وإلا يبقى MP4 كما هو (سياسة المرحلة 3).
- تحويل الصور إلى WebP يتم عبر GD (متاح ومُتحقق منه).
- شعار YouTube لا يمكن إزالته قانونياً من مشغّل YouTube؛ التحكمات ستكون مخصّصة للموقع (المرحلة 3).
- `intl` غير مطلوب؛ التنسيق العربي داخلي.
- **البريد محلياً:** driver=`log` أصبح يحفظ **بيانات وصفية فقط** بلا جسم أو رابط، لذا لا يمكن استخراج رابط الاستعادة محلياً من السجل؛ افتح الرابط من بريد حقيقي بعد توصيل SMTP، أو استخدم `PasswordReset::createToken()` في اختباراتك. قبل الإنتاج يجب توصيل SMTP.
- **سجل Apache (منفصل عن سجل التطبيق):** يحتوي 31 تكراراً تاريخياً لرموز استعادة **اختبارية** (حساباتها حُذفت فصارت غير صالحة)، كما سجّل تشغيل اختبار 0.3.1 قيم `oauth-code-…` **اصطناعية** بسبب `%r` في إعداد `combined` الحالي. الملف 383MB ومفتوح لدى Apache، فلم يُعدَّل أو يُحذف أثناء التشغيل. سجل التطبيق `storage/logs/app-*.log` أصبح مساراً فقط بلا Query String. قبل النشر: أوقف Apache، دوّر/أرشِف السجل، واستخدم `%U` (المسار فقط) بدل `%r` كما في القسم 4.10.
- **Trusted proxies:** القائمة فارغة افتراضياً، فإن كان الموقع خلف CDN/Proxy حقيقي أضف عنوانه وإلا سيُسجَّل IP الـProxy وتتأثر حدود المعدل.
- **إعداد PHP للإنتاج:** يُفضّل ضبط `zend.exception_ignore_args=On` في `php.ini` (أو FPM pool) كطبقة إضافية. التطبيق يفعّله وقت التشغيل في `app/bootstrap.php`، لكن `Logger::exception()` آمن حتى لو كان الإعداد `Off`.
- **«تذكرني»** غير منفّذ في المرحلة 1 (الجدول `nv_remember_tokens` مخطط لمرحلة لاحقة)؛ الجلسة تنتهي بالخمول أو بتغيير كلمة المرور.
- **سجل النشاط:** يحفظ بيانات شبكة مختصرة فقط (IPv4 /24 وIPv6 /64). سياسة مدة الاحتفاظ والتنظيف لم تُحسم بعد ويجب تحديدها قبل الإنتاج؛ لا يوجد نظام حذف أو تنظيف في Step 1.
- **لا يوجد حساب إداري مزروع.** أنشئ أول super_admin بالأمر `php bin/create-admin.php` ثم غيّر كلمة المرور من «حسابي».
- التصميم الحالي هو واجهة تعريضية للهوية، وسيُبنى الموقع الكامل تدريجياً حسب المراحل.

---

## 8. الخطوة التالية

**Phase 3 — Step 1 جاهزة للمراجعة بعد إصلاحات F1–F4 وسياسة IP.**
لم يبدأ Step 2، ولم تُنشأ AdminPolicy أو Controllers أو Dashboard أو إدارة مستخدمين. سأنتظر موافقتك الصريحة قبل Step 2.

---

## 9. تشغيل سريع (محلي)

1. شغّل Apache + MySQL من XAMPP.
2. افتح: `http://localhost/Novavix%20Academy/install.php` (مرة واحدة).
3. بعد التثبيت: `http://localhost/Novavix%20Academy/` يحوّلك إلى `/ar`.
4. طبّق المايغريشنز: `C:\xampp\php\php.exe bin\migrate.php`.
5. أنشئ حساباً إدارياً: `C:\xampp\php\php.exe bin\create-admin.php`.
6. اختبارات: `tests\run.php` ثم `tests\auth.php` ثم `tests\http-auth.php` ثم `tests\google-oauth.php` ثم `tests\http-oauth-log.php` ثم `tests\admin.php` ثم `tests\config.php` (الإجمالي 119/119).
7. التشخيص (تطوير فقط): `/ar/skeleton`.
