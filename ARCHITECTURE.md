# Novavix Academy — البنية المعمارية

> **ملاحظة:** هذا المستند يصف البنية حتى المرحلة 3.1 (الإصدار 0.3.1). للوضع الحالي (الإصدار 0.8.0، بما يشمل التعلّم والشهادات والطلبات والبلوكات وCode Lab والاختبارات والواجبات وSEO وتقارير Excel وسياسة التقييم) راجع `README.md` و`CHANGELOG.md` و`PHASE25_REPORT.md` و`docs/PROJECT_COMPLETION_ROADMAP.md`.
>
> **الوضع الحالي (2026-12-14):** 29 Migration في المستودع؛ قاعدة الاختبار عند 29/29 (65 جدولاً) وقاعدة التشغيل عند 26/26 (62 جدولاً، بانتظار موافقة صريحة منفصلة لـ027–029). خريطة الجداول الفعلية في 8.3.0، وخريطة الـ39 جدولاً التالية تاريخية/مخططة وليست كلها منفّذة.
>
> آخر تحديث أصلي: 2026-12-04 · الإصدار 0.3.1 · المرحلة 1 + Google OAuth (المرحلة 2) + إصلاح تسجيل الـquery + Phase 3 Step 1 (سجل النشاط)

مرجع القرارات التقنية للمنصة، ومخطط قاعدة البيانات الكامل، وخطة النشر.

---

## 1. المبادئ الحاكمة

1. **PHP أصلي فقط** — لا Laravel/React/Vue/Node/Composer/npm. كل شيء يعمل برفع الملفات على cPanel أو XAMPP.
2. **الأمان أولاً** — Prepared statements، CSRF، XSS escaping، رؤوس CSP، أسرار خارج الويب وخارج Git.
3. **العربية أولاً** — RTL هو الافتراضي، والإنجليزية موازية بالكامل، ومحتوى الكورسات قابل للترجمة.
4. **توسّع تدريجي** — لا إعادة كتابة للمشروع مع كل مرحلة؛ كل مرحلة تضيف طبقات فوق أساس ثابت.
5. **لا أزرار وهمية** — كل زر ظاهر ينفّذ وظيفة حقيقية أو يُخفى.
6. **الحركة بأقل قدر** — بلا smooth scroll أو hover lifts أو حركات زخرفية.
7. **كل نص قابل للتحكم** — نصوص الواجهة في `lang/`، والنصوص التشغيلية/التجارية في `nv_settings`.

---

## 2. بيئة التشغيل

| العنصر | المتطلب |
|---|---|
| PHP | **8.0+** (تم اختبار 8.0.30) — تجنّب صيغ 8.1+ |
| قاعدة البيانات | MySQL 5.7+ / MariaDB 10.3+ (تم اختبار 10.4.32) |
| امتدادات PHP | pdo_mysql, mbstring, gd, fileinfo, json, openssl, curl |
| امتداد اختياري | intl (غير مطلوب)، ffmpeg CLI (اختياري لـWebM) |
| الويب | Apache مع `AllowOverride All` (أو Nginx مع قواعد مكافئة) |
| المتصفح | حديث — Pointer Events، CSS Variables، dialog |

---

## 3. الطبقات والمسؤوليات

```
index.php            Front Controller: install guard → locale → canonical → dispatch → send
app/bootstrap.php    التهيئة: autoloader, config, timezone, errors, session, security headers
app/Core/            إطار مصغّر: Request, Router, Response, View, Locale, Lang,
                     Csrf, Database, Config, Settings, Logger
app/Controllers/     منسّقون رفيعون: يستقبلون الطلب ويعيدون Response
app/Services/        منطق أعمال: Diagnostics, MediaTool, Auth, PasswordPolicy,
                     LoginThrottle, PasswordReset, Mailer, RateLimiter,
                     GoogleOAuth, GoogleIdToken, GoogleAccount
app/Http/Middleware/ حرّاس المسارات: Authenticate, Guest, Role, Permission, VerifyCsrf
app/Views/           قوالب PHP + layout + partials (site/auth/account/admin/errors)
bin/                 أدوات CLI فقط: migrate.php, create-admin.php (محجوبة ويبياً)
lang/{ar,en}.php     نصوص الواجهة (dot notation)
config/              config.php عام + config.local.php سري
database/            migrations + seeds
assets/              CSS/JS/خطوط/صور/vendor محلي
uploads/             وسائط المستخدمين (لا تنفيذ)
storage/             logs/cache/backups/private/temp (خارج الوصول المباشر)
tests/               run.php (المرحلة 0), auth.php, http-auth.php (المرحلة 1),
                     google-oauth.php (المرحلة 2)
```

**قاعدة الاعتماد:** `Views → Controllers → Services → Core → PDO`. لا يتصل View بقاعدة البيانات، ولا يعرف Core شيئاً عن الكورسات.

---

## 4. دورة الطلب

```
HTTP Request
  → .htaccess (ملف موجود؟ قدّمه : rewrite إلى index.php)
  → bootstrap.php
      • تحميل config + config.local (دمج عميق)
      • autoloader App\
      • timezone, mbstring, error handler (warnings → exceptions)
      • session hardened + رؤوس أمان + CSP nonce
  → install guard (إن لم يوجد install.lock → install.php)
  → Request::path() (إزالة Base URL بترميزيه)
  → Locale::split → /ar|/en + المسار الداخلي
      • بلا لغة → 302 إلى اللغة المفضلة
      • شرطة أخيرة → 301 إلى canonical
  → Locale::set + remember + Lang::load
  → Router::dispatch (regex، معاملات)
  → Middleware chain (خارج → داخل): Auth → Guest/Role/Permission → CSRF
  → Controller → Response (view/json/redirect)
  → Response::send (status + headers + body)
```

---

## 5. التوجيه والروابط

- كل صفحة عامة لها رابط واحد فقط: `/ar/...` أو `/en/...`، بلا شرطة أخيرة.
- الجذر `/` يحوّل 302 إلى اللغة المفضلة (كوكي `nv_locale` ثم الافتراضية `ar`).
- `hreflang` + `canonical` تُولّد في الـlayout من `page_url()` و`switch_locale_url()`.
- دعم مجلد بمسافة: `Request::basePath()` يرمّز المقاطع، و`path()` يجرّب النسخة المرمزة والمفكوكة.
- المسارات ستُقسّم لملفات: `routes/site.php`, `routes/auth.php`, `routes/student.php`, `routes/admin.php` عند نموها.

---

## 6. التدويل (i18n)

| النوع | الآلية |
|---|---|
| نصوص الواجهة | `lang/ar.php` و`lang/en.php` عبر `__('group.key')` + `Lang::line()` بتبديل `:placeholders` |
| محتوى الكورسات | جداول ترجمة (`nv_course_translations`, `nv_lesson_translations`) بمفتاح `(entity_id, locale)` |
| اتجاه الصفحة | `dir="rtl|ltr"` + Bootstrap RTL/LTR حسب اللغة |
| الأرقام/التواريخ | تنسيق داخلي (dd/mm/yyyy) دون الاعتماد على intl |
| الترجمة الآلية | **اختيارية بالكامل** — تُترك للمدير لاحقاً؛ لا اعتماد على أي API خارجي في التشغيل |

---

## 7. الأمان

### 7.1 النقل والرؤوس

- HTTPS إلزامي في الإنتاج + HSTS.
- CSP: `default-src 'self'`، سكربتات بـnonce، أنماط `'unsafe-inline'` فقط، إطارات YouTube المسموحة فقط (`youtube.com`, `youtube-nocookie.com`).
- XFO `SAMEORIGIN`، nosniff، Referrer-Policy، Permissions-Policy، COOP.

### 7.2 الجلسات وCSRF

- كوكي `nv_session`: HttpOnly + SameSite=Lax + Secure على HTTPS، وتجديد المعرّف عند الدخول/الخروج.
- رمز CSRF لكل جلسة، يُتحقق منه في كل POST/PUT/DELETE (نموذج `_token` أو رأس `X-CSRF-Token` لطلبات AJAX).
- فشل التحقق = **419** بصفحة مخصصة.

### 7.3 المصادقة (المرحلة 1 — منفّذة)

- **التجزئة:** argon2id عبر `PasswordPolicy`، مع `password_needs_rehash` عند الدخول، وhash وهمي ثابت لموازنة زمن الرد عند بريد غير موجود.
- **الجلسة:** مفاتيح `auth_user_id`, `auth_session_version`, `auth_started_at`, `auth_last_seen`؛ تجديد `session_id` عند الدخول/الخروج؛ خمول 120 دقيقة ومهلة مطلقة 720 دقيقة؛ `session_version` يبطل كل الجلسات عند تغيير/استعادة كلمة المرور.
- **الحد من المحاولات:** `nv_login_attempts` — 5 فشل لكل بريد+IP خلال 15 دقيقة، وسقف أوسع لكل IP (15)، ومسح عند النجاح؛ النتيجة 429.
- **استعادة كلمة المرور:** رمز `random_bytes(32)` (64 hex)، يُخزَّن SHA-256 فقط، صلاحية 60 دقيقة، استخدام واحد داخل معاملة بـ`FOR UPDATE`، وإبطال كل الرموز السابقة للمستخدم. التسليم عبر `Mailer` (driver=log محلياً إلى `storage/logs` المحمي).
- **RBAC:** `nv_roles → nv_role_permissions → nv_permissions`، 4 أدوار و11 صلاحية؛ `Auth::can()` يقرأ القاعدة على كل طلب (كاش لكل طلب فقط)، وsuper_admin يتجاوز الفحص. middleware `Role` و`Permission` يفرضان ذلك قبل المتحكم، والواجهة تعكس نفس النتيجة.
- **حدود الإدخال:** البريد يُطبَّع lowercase، الاسم 2–60 حرفاً بلا رموز غريبة، الهاتف نمط محدود، النبذة ≤500، كلمة المرور 8–128 مع حرف ورقم.

### 7.4 Google OAuth (المرحلة 2)

- **التدفق:** Authorization Code + OpenID Connect. الواجهة تبدأ بـ`GET /{locale}/auth/google`، والـcallback يعيد `code` + `state` فقط (بلا رموز في الرابط).
- **CSRF/Replay:** `state` و`nonce` عشوائيان 256-bit في الجلسة، و`state` استخدام واحد بصلاحية 15 دقيقة ومقارنة `hash_equals`.
- **PKCE:** `code_verifier` عشوائي 64 بايت و`code_challenge` بطريقة `S256`؛ يُرسل الـverifier في تبادل الكود فقط.
- **التحقق من الهوية:** `GoogleIdToken` يتحقق من توقيع **RS256** مقابل Google JWKS (`kid` إلزامي، رفض `none`/HS256)، ثم `iss`/`aud`/`azp`/`exp`/`iat`/`nonce`/`email_verified`/`sub`. لا يُقبل أي JWT بلا تحقق توقيع.
- **عدم الثقة بـGoogle:** لا يُقرأ أي دور/صلاحية من المطالبات؛ الحساب الجديد `student` دائماً، وRBAC المحلي هو المصدر الوحيد.
- **الرموز:** لا تُخزَّن Access/ID/Refresh Tokens في القاعدة أو الجلسة؛ تُهمل بعد استخراج الهوية، ولا تُسجَّل الأكواد/الرموز/الأسرار.
- **الحسابات:** `nv_oauth_identities` تفصل الهوية الخارجية. `(provider, provider_subject)` فريد، و`(user_id, provider)` يمنع هويتين لنفس المزوّد. البريد المطابق **لا يربط تلقائياً**؛ الربط بعد دخول محلي من «حسابي» عبر POST+CSRF، والإلغاء يتطلب كلمة المرور.
- **الشبكة:** طلبات cURL إلى HTTPS فقط، بلا متابعة redirects، مع مهلة، وكاش JWKS في `storage/cache` (6 ساعات) وتحديث مرة عند `kid` مجهول.
- **الإعداد:** `google.client_id`, `google.client_secret`, `google.redirect_uri` من `config.local.php`؛ القيم الافتراضية فارغة والزر يعطي رسالة آمنة عند غيابها.

### 7.5 الملفات والرفع

- التحقق من MIME الفعلي + الامتداد + الحجم، وأسماء عشوائية، وتخزين خارج أسماء المستخدم.
- `uploads/.htaccess`: منع تنفيذ PHP/CGI، منع الفهرسة.
- الصور → WebP تلقائياً (GD) مع حذف الأصل.
- فيديوهات → WebM عند توفر ffmpeg، وإلا يُحفظ MP4 كما هو.

### 7.6 الأسرار

- `config/config.local.php` (0640) و`install.lock` مستثنيان من Git ومحميان بـ403.
- لا مفاتيح أو كلمات مرور في أي ملف عام، ولا في المستودع، ولا تُطبع في الردود.
- أخطاء الإنتاج لا تعرض تفاصيل (debug=false).

### 7.7 النسخ الاحتياطي والتصدير (المرحلة 7)

- نسخ DB عبر PDO إلى ملفات SQL مضغوطة داخل `storage/backups` (خارج الويب).
- استعادة تتطلب: مدير + CSRF + تأكيد صريح + نسخة أمان تلقائية قبل الاستعادة.
- CSV export يُولَّد streaming مع BOM ليتوافق مع Excel العربي.
- `nv_activity_log` لتتبع العمليات الحساسة (من فعل ماذا ومتى).

### 7.8 سجل النشاط (المرحلة 3 — Step 1)

- `nv_activity_log` جدول Append-only لسجل العمليات الإدارية الحساسة، ولا توجد له واجهة تعديل أو حذف.
- `AdminAudit::record()` يرفض العمل خارج `Database::transaction()` ويرمي `LogicException`؛ يجب أن تُكتب العملية الإدارية والـAudit في المعاملة نفسها، وأي فشل في إدخال الـAudit يُرجع العملية كاملة.
- بيانات الشبكة مختصرة: يُحفظ IPv4 كأول 24 بت فقط وIPv6 كأول 64 بت فقط، ولا يُحفظ عنوان IP كاملًا ولا يُعرض في لوحة الإدارة.
- لا تُسجَّل كلمات المرور أو البريد الإلكتروني أو الرموز أو Session IDs أو CSRF Tokens داخل الـmetadata.
- سياسة مدة الاحتفاظ والتنظيف لم تُحسم بعد ويجب تحديدها قبل الإنتاج. لا يوجد نظام حذف أو تنظيف للسجلات في هذه الخطوة.

---

## 8. قاعدة البيانات

### 8.1 الاصطلاحات

- بادئة `nv_`، أسماء جمع snake_case، مفاتيح `id BIGINT UNSIGNED AUTO_INCREMENT`.
- `utf8mb4` / `utf8mb4_unicode_ci`، `InnoDB`، علاقات `FOREIGN KEY` مع `ON DELETE` مناسب.
- أعمدة تدقيق موحّدة: `created_at`, `updated_at` (DATETIME)، وحيث يلزم `deleted_at` (soft delete).
- كل استعلام عبر PDO Prepared، و`EMULATE_PREPARES=false`.

### 8.2 المايغريشنز

- ملفات `database/migrations/NNN_name.sql` تُنفَّذ بالترتيب وتُسجّل في `nv_schema_migrations` (batch).
- المثبّت ينفّذ المعلّق فقط، ويمكن إعادة التشغيل بأمان.
- بذور البيانات (`database/seeds/*.php`) idempotent.

### 8.3.0 خريطة الجداول الحالية (0.8.0 — 65 جدول تطبيق في قاعدة الاختبار + `nv_schema_migrations`)

| المجموعة | الجداول |
|---|---|
| الأساس | `nv_settings`, `nv_users`, `nv_roles`, `nv_permissions`, `nv_role_permissions`, `nv_login_attempts`, `nv_password_resets`, `nv_rate_limits`, `nv_oauth_identities`, `nv_activity_log` |
| الكتالوج | `nv_courses`, `nv_course_categories`, `nv_course_category`, `nv_course_sections`, `nv_course_lessons`, `nv_course_lesson_files` |
| مسارات التعلّم | `nv_learning_paths`, `nv_learning_path_courses` |
| التعلّم والشهادات | `nv_course_enrollments`, `nv_lesson_progress`, `nv_certificates` |
| الطلبات والمدفوعات اليدوية | `nv_course_orders`, `nv_order_payments`, `nv_payment_methods`, `nv_payment_proofs`, `nv_order_events` |
| بلوكات المحتوى | `nv_course_content_blocks`, `nv_course_block_images` |
| Code Lab | `nv_lab_projects`, `nv_lab_files` |
| المجتمع والتواصل | `nv_course_reviews`, `nv_review_reports`, `nv_review_replies`, `nv_course_announcements`, `nv_course_questions`, `nv_course_answers`, `nv_notifications`, `nv_instructor_profiles`, `nv_instructor_ratings` |
| التعلّم والتحفيز | `nv_student_goals`, `nv_achievements`, `nv_user_achievements`, `nv_lesson_notes`, `nv_lesson_bookmarks`, `nv_lesson_watch`, `nv_certificate_exceptions` |
| المهام والمكتبة | `nv_assignments`, `nv_assignment_submissions`, `nv_assignment_files`, `nv_media_library` |
| الاختبارات | `nv_quizzes`, `nv_quiz_questions`, `nv_quiz_options`, `nv_quiz_attempts`, `nv_quiz_attempt_answers` |
| التجارة والكوبونات | `nv_coupons`, `nv_coupon_courses`, `nv_coupon_categories`, `nv_coupon_redemptions`, `nv_payment_provider_events`, `nv_purchase_requests` |
| بنية تحتية | `nv_schema_migrations` |

المحتوى القديم في `nv_course_lessons.content` يظل مصدر العرض عندما لا توجد بلوكات. اختبارات `nv_quizzes` والواجبات والتقييمات والكوبونات منفّذة الآن؛ لا توجد جداول `nv_pages` أو `nv_backups`، ووجود أي جدول في الخريطة التاريخية التالية لا يعني تنفيذه.

### 8.3 خريطة الجداول التاريخية المخططة (39 جدولاً)

| # | الجدول | المرحلة | الغرض |
|---|---|---|---|
| 1 | `nv_settings` | 0 ✅ | إعدادات key/value بأنواع |
| 2 | `nv_users` | 1 ✅ | الحسابات (مدير/مدرّس/طالب)، حالة، `session_version`، آخر دخول |
| 3 | `nv_roles` | 1 ✅ | الأدوار الأربعة: super_admin, admin, instructor, student |
| 4 | `nv_permissions` | 1 ✅ | 11 صلاحية ذرّية (`admin.access`, `orders.review` …) |
| 5 | `nv_role_permissions` | 1 ✅ | 26 ربطاً (super_admin=11, admin=10, instructor=4, student=1) |
| 6 | `nv_login_attempts` | 1 ✅ | محاولات الدخول للحد من التخمين |
| 7 | `nv_password_resets` | 1 ✅ | رموز استعادة مُجزّأة SHA-256، TTL 60 دقيقة، استخدام واحد |
| 8 | `nv_rate_limits` | 1 ✅ | نوافذ الحد من المعدل (استعادة/تسجيل/إنشاء حساب Google) |
| 9 | `nv_oauth_identities` | 2 ✅ | هويات Google الخارجية: `(provider, subject)` فريد، بلا رموز |
| 10 | `nv_remember_tokens` | لاحقاً | "تذكرني" برموز مُجزّأة — غير منفّذ في المرحلة 1 |
| 11 | `nv_pages` | 2-ب | صفحات الموقع (من نحن، سياسات…) |
| 12 | `nv_page_blocks` | 2-ب | أقسام الصفحة القابلة للترتيب |
| 13 | `nv_menus` | 2-ب | قوائم الموقع |
| 14 | `nv_menu_items` | 2-ب | عناصر القوائم المتداخلة |
| 15 | `nv_media` | 2-ب | مكتبة الوسائط (WebP/WebM/مرفقات) |
| 16 | `nv_categories` | 3 | تصنيفات الكورسات |
| 17 | `nv_courses` | 3 | الكورسات (سعر، حالة، صورة، مستوى) |
| 18 | `nv_course_translations` | 3 | AR/EN لمحتوى الكورس |
| 19 | `nv_modules` | 3 | وحدات الكورس وترتيبها |
| 20 | `nv_lessons` | 3 | الدروس: مجاني/مدفوع، متاح/مغلق، ترتيب |
| 21 | `nv_lesson_translations` | 3 | AR/EN لمحتوى الدرس |
| 22 | `nv_lesson_videos` | 3 | عدة فيديوهات لكل درس (YouTube / MP4 / WebM) |
| 23 | `nv_lesson_attachments` | 3 | مرفقات الدروس |
| 24 | `nv_enrollment_requests` | 4 | طلبات تسجيل بالضيف بدون حساب |
| 25 | `nv_enrollments` | 4 | التسجيلات الفعلية وحالتها |
| 26 | `nv_lesson_progress` | 4 | تقدّم الطالب ونسبة الإكمال |
| 27 | `nv_certificates` | 4 | شهادات برقم تسلسلي + صفحة تحقق |
| 28 | `nv_orders` | 5 | طلبات الشراء (مدفوعات يدوية قابلة للتفعيل) |
| 29 | `nv_payment_submissions` | 5 | إثباتات التحويل ومراجعتها |
| 30 | `nv_quizzes` | 6 | اختبارات مرتبطة بدروس/كورسات |
| 31 | `nv_quiz_questions` | 6 | الأسئلة وأنواعها |
| 32 | `nv_quiz_options` | 6 | خيارات الإجابة |
| 33 | `nv_quiz_attempts` | 6 | محاولات الطالب ونتائجها |
| 34 | `nv_quiz_answers` | 6 | إجابات المحاولة |
| 35 | `nv_assignments` | 6 | الواجبات |
| 36 | `nv_assignment_submissions` | 6 | تسليمات الطلاب وتقييمها |
| 37 | `nv_reviews` | 7 | تقييمات ومراجعات (قابلة للتعطيل من الإعدادات) |
| 38 | `nv_activity_log` | 3 | سجل عمليات حساسة (Step 1) |
| 39 | `nv_backups` | 7 | فهرس النسخ الاحتياطية وبياناتها |

> `nv_schema_migrations` جدول بنية تحتية لا يُحتسب ضمن الـ39.

---

## 9. الوسائط

| النوع | المسار |
|---|---|
| صور | رفع → التحقق → تصغير 400/900/1600 → WebP (جودة 82) → حذف الأصل |
| فيديو مرفوع | MP4 مقبول؛ WebM يُولَّد إن توفر ffmpeg (مع timeout)؛ وإلا يبقى MP4 |
| YouTube | يُحلَّل الرابط إلى ID، ويُشغَّل عبر IFrame API بتحكمات مخصصة (controls=0) |
| الحدود | `media.video_max_mb` من الإعدادات، وحدود الرفع الافتراضية من config |

**قيود قانونية/تقنية:** لا يمكن إزالة شعار YouTube من مشغّله. التحكمات ستكون من تصميم الموقع (تشغيل/إيقاف/صوت/تقدّم/جودة/سرعة)، مع الحفاظ على الشروط.

---

## 10. نظام التصميم

- **الهوية:** Premium Modern — بنفسجي `#7C5CFF` → سماوي `#22D3EE`، تدرجات هادئة، مساحات واسعة.
- **الثيمات:** متغيرات CSS تحت `[data-bs-theme="dark|light"]`؛ الافتراضي من `site.theme_default` والتفضيل من `localStorage`.
- **الخط:** Rubik Variable (300–900) محلي لكل subsets.
- **RTL/LTR:** Bootstrap المقابل + `dir` + خصائص منطقية (`margin-inline`, `inset-inline`).
- **الحركة:** انتقالات لون/ظل قصيرة فقط؛ لا parallax ولا floating.
- **الإتاحة:** تباين AA، حالات focus واضحة، أهداف لمس 44px، `prefers-reduced-motion`.
- **التحكم:** أي نص تجاري/تعريفي من `nv_settings` أو جداول المحتوى، لا نصوص مكتوبة في القوالب.
- **الإدارة:** شاشات مباشرة للتحكم بدون بطاقات شرح تسويقية، وحفظ تلقائي عند التغيير.

---

## 11. خطة المراحل (باختصار)

| المرحلة | المخرجات الرئيسية | بوابة القبول |
|---|---|---|
| 1 ✅ | تسجيل/دخول/خروج، أدوار وصلاحيات، حماية محاولات، استعادة كلمة المرور، بروفايل | **منفّذة:** 44 اختبار CLI + 22 HTTP + عروض 320/390 AR/EN |
| 2 ✅ | Google OAuth: OpenID Connect + PKCE، ربط/فك ربط آمن، إنشاء طالب تلقائياً | **منفّذة:** 27 فحصاً محلياً بلا شبكة + واجهة AR/EN |
| 2-ب | لوحة تحكم، صفحات/قوائم/وسائط، إعدادات كاملة، رفع WebP | تعديل صفحة يظهر فوراً + رفع صورة يتحول WebP |
| 3 | تصنيفات/كورسات/وحدات/دروس/فيديوهات/مرفقات، ترجمة محتوى، ترتيب وسحب | إنشاء كورس كامل ومشاهدته كطالب |
| 4 | طلب تسجيل ضيف، تسجيلات، تقدّم، شهادات + `/verify/{serial}` | إكمال درس + إصدار شهادة والتحقق منها |
| 5 | طلبات دفع يدوية، مراجعة، تفعيل، CSV | تفعيل الدفع من الإعدادات يظهر الخيار للطالب |
| 6 | اختبارات، أسئلة، محاولات، واجبات، تصحيح | اجتياز اختبار وحساب النتيجة |
| 7 | مراجعات، نشاط، نسخ احتياطي/استعادة، تصدير CSV | نسخة/استعادة ناجحة + CSV صحيح |
| 8 | SEO، أداء، تدقيق أمان، تسليم | Lighthouse/فحوص أمان وتوثيق نشر |

---

## 12. النشر (cPanel / XAMPP)

1. ارفع الملفات (بدون `config.local.php` أو `install.lock` أو وسائط محلية).
2. تأكد من `AllowOverride All` وامتدادات PHP.
3. صلاحيات: `storage/` و`uploads/` قابلة للكتابة (755/775)، و`config.local.php` 0640.
4. شغّل `install.php` عبر HTTPS، ثم **احذفه**.
5. اضبط في `config.local.php`: `app.env=production`، `app.debug=false`، `app.url=https://domain`. ولتفعيل Google أضف `google.client_id` و`google.client_secret` و`google.redirect_uri` (القيمة الحرفية نفسها المسجّلة في Google Console، مع `%20` إن لزم). بدونها يبقى الدخول بالبريد فعّالاً وزر Google يعطي رسالة آمنة.
6. فعّل HTTPS واختبر الرؤوس وCSP.
7. cron (لاحقاً): نسخ احتياطي مجدول + مهام صيانة.

**XAMPP محلياً:** المشروع يعمل من `htdocs/Novavix Academy` مع ترميز المسافة تلقائياً.

---

## 13. الاختبار والجودة

- `tests/run.php` أساس المرحلة 0 (21/21).
- `tests/auth.php` خدمات المصادقة/RBAC/الاستعادة (23/23).
- `tests/http-auth.php` تدفقات HTTP كاملة عبر الواجهة (22/22).
- `tests/google-oauth.php` OAuth وID Token والحسابات بلا اتصال Google (27/27).
- `tests/http-oauth-log.php` callback حقيقي عبر HTTP وفحص كامل سجل التطبيق من الـquery (4/4).
- فحص متصفح فعلي بـChrome/CDP عند 320/390px، AR/EN، Dark/Light، وقائمة الموبايل.
- صفحة `/skeleton` تشخيص حي (تطوير فقط): بيئة، DB، i18n، أمان، صلاحيات مجلدات، ffmpeg.
- مع كل مرحلة: اختبارات HTTP يدوية/آلية للمسارات الحرجة + اختبارات CLI جديدة.
- لا تُعتبر المرحلة مكتملة قبل اجتياز بوابتها في الجدول أعلاه.

---

## 14. الاصطلاحات البرمجية

- `declare(strict_types=1)` في كل ملف PHP، وPSR-12 قدر الإمكان.
- Autoload يدوي لـ`App\` (PSR-4 شكلياً، بدون Composer).
- أسماء واضحة، دوال قصيرة، لا منطق أعمال في القوالب.
- تعليقات إنجليزية موجزة للمنطق غير البديهي.
- كل إخراج عبر `e()`، وكل URL عبر `url()`/`asset()`.
- لا تعديل على دوال/ملفات قائمة إلا لضرورة، مع توثيق السبب.

---

## 15. مطابقة تعديلات المرحلة 0 المعتمدة

| # | التعديل | أين/كيف |
|---|---|---|
| 1 | الإبقاء على القرارات المعمارية | هذه الوثيقة |
| 2 | هوية Premium Modern + Dark/Light | `assets/css/app.css`, `layouts/app.php`, `app.js` |
| 3 | AR/EN للواجهة والمحتوى | `lang/*`, جداول `*_translations` (م3) |
| 4 | وحدات/دروس/فيديوهات متعددة/مرفقات/ترتيب/مجاني ومدفوع/تحكم إتاحة | جداول 17–21 (م3) |
| 5 | YouTube + MP4 + WebM اختياري | `MediaTool`, خطة م3 |
| 6 | طلب تسجيل ضيف بدون حساب | `features.guest_enrollment` + جدول 22 (م4) |
| 7 | مدفوعات يدوية قابلة للتفعيل | `features.payments` / `payments.manual_enabled` + م5 |
| 8 | نسخ احتياطي واستعادة محكومان | خطة م7 + `nv_backups` |
| 9 | تصدير CSV للطلاب/التسجيلات/التقارير | م1/م4/م5/م7 |
| 10 | لا كلمات مرور/مفاتيح في ملفات عامة أو Git | `.gitignore` + `config.local.php` 403 |

---

## 16. مخاطر وقرارات مفتوحة

- **ffmpeg على cPanel:** قد يكون معطّلاً؛ التصميم يعمل بدونه (MP4 يبقى كما هو).
- **YouTube Terms:** لا إزالة لشعار YouTube؛ التحكمات مخصّصة لكن الشعار يبقى.
- **الدفع الإلكتروني:** مؤجل؛ البنية جاهزة لإضافة بوابة لاحقاً دون تغيير النموذج.
- **الترجمة الآلية:** غير مفعّلة افتراضياً؛ لا اعتماد خارجي.
- **البريد:** حالياً driver=log ويكتب بيانات وصفية فقط إلى `storage/logs` (بلا جسم أو رابط)؛ يجب توصيل SMTP قبل الإنتاج كي تصل روابط الاستعادة للمستخدمين.
- **حساب Super Admin:** لا يُزرع تلقائياً؛ يُنشأ تفاعلياً عبر `bin/create-admin.php` لتجنّب أي كلمة مرور ثابتة.

---

## 17. قرارات التنفيذ (المرحلة 1 + Google OAuth)

### 17.1 تدفق الدخول

```
POST /{locale}/login
  → Guest middleware (المسجّل يُحوَّل لحسابي)
  → VerifyCsrf (419 عند الفشل)
  → AuthController::login
      → LoginThrottle::tooMany (429)
      → Auth::attempt: استعلام مستخدم + password_verify + dummy hash
          → فشل: record + رسالة موحّدة 422
          → حساب موقوف: 422 برسالة مستقلة
          → نجاح: LoginThrottle::clearFailures + establishSession
      → flash + redirect إلى next الآمن أو /account
```

`next` يُقبل فقط إن كان مساراً محلياً يبدأ بـ`/`، لا `//` ولا `\`، وبعد تقسيم اللغة يكون locale صالحاً (`safe_next_path`).

### 17.2 ترتيب middleware

المصفوفة تُبنى من الداخل للخارج، لذا `[$auth, $csrf]` تُنفَّذ Auth ثم CSRF. لا يمكن الوصول إلى متحكم محمي قبل اجتياز الدور/الصلاحية، ولا تنفيذ POST قبل التحقق من الرمز.

### 17.3 الجلسة

| المفتاح | الغرض |
|---|---|
| `auth_user_id` | هوية المستخدم |
| `auth_session_version` | مطابقة `nv_users.session_version` |
| `auth_started_at` | المهلة المطلقة (720 د) |
| `auth_last_seen` | مهلة الخمول (120 د) |

أي عدم تطابق أو انتهاء ⇒ `logout()` (مسح الجلسة + تجديد المعرف + تدوير CSRF) ثم معاملة الزائر كغير مسجّل.

### 17.4 إعدادات جديدة (`config/config.php`)

`app.version=0.3.1`، وضمن `security`: `login_max_attempts=5`, `login_lockout_minutes=15`, `session_idle_minutes=120`, `session_absolute_minutes=720`, `reset_ttl_minutes=60`, `password_min_length=8`, `reset_request_max_attempts=3`, `reset_request_ip_max_attempts=10`, `reset_request_window_minutes=15`, `registration_max_attempts=10`, `registration_window_minutes=60`, `trusted_proxies=[]`.

### 17.5 الخصوصية في استعادة كلمة المرور

- الرمز الخام لا يُخزَّن؛ يُرسل فقط داخل جسم رسالة البريد.
- **الرابط يستخدم Fragment:** `…/{locale}/reset-password#token=…`، والـFragment لا يُرسل إلى السيرفر ولا يظهر في Apache access log. صفحة الاستعادة تنقل الرمز إلى حقل مخفي عبر JS ثم تحذفه من شريط العنوان، والإرسال النهائي POST.
- `Logger::redact()` يخفي المفاتيح الحساسة (`pass|secret|token|api_key|authorization|cookie|csrf|session`) وقيم 64-hex من الرسالة والسياق والمسار.
- `Logger` لا يحفظ `REQUEST_URI` الخام: حقل `uri` هو **المسار فقط** بعد إزالة Query String وFragment. لذلك لا يصل `code` أو `state` أو `nonce` أو أي رمز في رابط OAuth إلى `app-*.log`.
- سجل البريد (`driver=log`) يحفظ بيانات وصفية فقط: المستلم/المرسل/الموضوع/طول الجسم — **لا جسم ولا رابط**؛ والمجلد محمي بـ403.
- الاستعلام عن بريد غير موجود يعيد نفس الاستجابة الظاهرية، ويُسجّل حدثاً داخلياً فقط.

### 17.5.1 حدود المعدل (0.2.1)

- جدول `nv_rate_limits` (migration 003) مع `RateLimiter` بنافذة منزلقة.
- `reset_request`: 3 طلبات لكل بريد و10 لكل IP خلال 15 دقيقة، تُطبَّق **قبل** البحث عن المستخدم، فلا تكشف البريد ولا تسمح بإغراقه. كل طلب جديد يبطل الرموز غير المستخدمة السابقة.
- `register`: 10 محاولات لكل IP خلال 60 دقيقة، والزيادة 429.
- `Request::ip()` يثق بـ`X-Forwarded-For` فقط إذا كان `REMOTE_ADDR` ضمن `security.trusted_proxies` (فارغة افتراضياً، وتدعم CIDR)، ويقرأ السلسلة من اليمين لليسار.
- `session.gc_maxlifetime` يُضبط في `bootstrap.php` على `max(idle, absolute) × 60` قبل بدء الجلسة، فلا يحذف PHP ملفات جلسات ما زالت صالحة وفق سياسة التطبيق.

### 17.5.2 تسجيل الاستثناءات الآمن (0.2.2)

`Logger::exception(Throwable $e, array $context = [])` لا يستخدم `getTraceAsString()` مطلقاً. السبب أن التتبّع النصي (وكذلك `getTrace()`) يتضمن قيم Arguments عندما يكون `zend.exception_ignore_args=Off`، وقد تكون كلمة مرور أو رمز استعادة أو رمز CSRF أو معرف جلسة، ولا يستطيع `Logger::redact()` تنقيح قيم حرة داخل النص.

البديل المنفّذ:

- بناء `frames` من الحقول الآمنة فقط: `file`, `line`, `class`, `type`, `function`. لا يوجد مفتاح `args`.
- تسجيل `type` (اسم الصنف)، ورسالة الاستثناء بعد `redact()`، و`file`، و`line`، و`frames`، وبقية السياق بعد `scrub()`.
- حذف أي `trace` أو `args` أو `frames` يمررها المستدعي قبل إضافة الإطارات الآمنة، فلا يمكن إعادة إدخال Arguments عبر السياق.
- `app/bootstrap.php` يضبط `ini_set('zend.exception_ignore_args', '1')` قبل معالجات الأخطاء كطبقة دفاع إضافية. الإعداد `PHP_INI_ALL`، ويُوصى بضبطه `On` في `php.ini`/FPM أيضاً، لكن **الإصلاح لا يعتمد عليه**: الاختبار يعطّله مؤقتاً ويظل السجل آمناً.
- المعالج العام يمرر الاستثناء لصفحة 500 فقط عند `debug`، ولوحة التتبّع في `errors/500.php` لا تُعرض إلا عندما `app.env=local`؛ الإنتاج لا يعرض Trace حتى مع إعداد `debug` خاطئ.

### 17.6 أدوات CLI

- `bin/migrate.php`: يطبّق ملفات `database/migrations/*.sql` غير المسجّلة في `nv_schema_migrations` بالترتيب، وهو آمن للتكرار. منذ Phase 21 **يطبع القاعدة المستهدفة أولاً** ويطلب تأكيدًا قبل أي كتابة إذا لم تكن اسمها ينتهي بـ`_test` (`--status` للعرض فقط، و`--yes` للنشر غير التفاعلي).
- `bin/create-admin.php`: تفاعلي فقط، يختار super_admin/admin، ويرفض البريد الموجود. يفحص TTY و`stty` (بما فيه `where stty` في Git Bash على Windows) ويحاول الإخفاء؛ إن تعذّر يطبع تحذيراً صريحاً قبل الإدخال المرئي ويقترح بديلاً آمناً. لا تُمرَّر كلمة المرور في argv ولا تُسجَّل. يؤكد القاعدة المستهدفة قبل الإنشاء.
- `app/Core/RuntimeGuard.php`: حارس الكتابة من الـCLI. `tests/bootstrap.php` كان يُجبر الاختبارات على قاعدة `*_test`، لكن أدوات الـCLI والنصوص المؤقتة تقرأ `config/config.php` الافتراضي أي **قاعدة الموقع الحي** — فنسيان `NV_CONFIG_FILE` كانت تكتب في الإنتاج بصمت (حدث فعلاً: Phase 18 batch 15 وPhase 21 batches 16–17). الحارس داخل `Database::execute/transaction` يرفض أي كتابة من `PHP_SAPI === 'cli'` على قاعدة لا تنتهي بـ`_test` إلا بـ`--yes`/`--force`/`--allow-runtime-write` أو `NV_ALLOW_RUNTIME_WRITE=1`، و`NV_RUNTIME_GUARD=0` لإيقاف الحارس صراحةً. **الطلبات الويب لا تتأثر إطلاقًا** (الموقع يكتب في قاعدته مع كل نقرة)، والقراءات من الـCLI لا تتأثر أيضًا. الاختبار: `tests/runtime-guard.php` (21 فحصًا)، وبه فحص «منع فعلي» اختياري بـ`NV_GUARD_PROBE_LIVE=1` يشغّل `bin/migrate.php` مقابل قاعدة التشغيل بدون TTY ثم يثبت أن مخطط التشغيل لم يتغيّر.
- `bin/` مضاف لقائمة الحظر في `.htaccess` (403)، والملفان يرفضان العمل خارج CLI.

### 17.7 اختبارات المرحلة 1

- `tests/auth.php` يغطي الخدمات مباشرة ويعمل cleanup لبيانات `phase1.qa.*` في `finally`.
- `tests/http-auth.php` يغطي التدفقات عبر HTTP ويعمل cleanup لبيانات `phase1.http.*` ويحذف ملف الكوكيز.
- فحوص المتصفح تستخدم viewport حقيقياً عبر CDP (لا تصغير نافذة)، وتنشئ حساب `phase1.ui.*` ثم يُحذف.

### 17.8 اختبارات تقوية الأمان (0.2.1 و0.2.2)

المجموع وقتها **63/63**، ثم أصبح بعد المرحلة 2 **93/93**، وبعد اختبار 0.3.1 **97/97**: `tests/run.php` 21، `tests/auth.php` 23، `tests/http-auth.php` 22، `tests/google-oauth.php` 27، `tests/http-oauth-log.php` 4.

أُضيف تحديداً: التحقق الزمني المتكافئ للبريد غير الموجود (7 عينات، 0.97x)، غياب الرمز من سجلي التطبيق والبريد، حد طلبات الاستعادة وإبطال الرمز السابق، انتهاء نافذة الحد، تجديد الجلسة ورفض الكوكي القديم، وصول كل دور لـ`/admin`، تجاهل/احترام رؤوس الـProxy، إبطال الجلسة بعد المهلة المطلقة، تقييد التسجيل، وحجب أدوات CLI الداخلية عبر الويب.

في 0.2.2 أُضيف فحصان: استثناء داخل دالة تستقبل كلمة مرور، واستثناء آخر يستقبل رمز استعادة، مع تعطيل `zend.exception_ignore_args` مؤقتاً لمحاكاة الإعداد الخطر. يُقرأ السجل الفعلي ويُتحقق من خلوّه من القيمة الكاملة ومن أول 15 حرفاً، ومن خلوّ السياق من `trace`/`args`، مع بقاء `type`/`file`/`line`/`frames`. فحص ثانٍ يمرر كلمة مرور ورمزاً وسياقاً متداخلاً ورابط `token=` و`trace` خاماً، ويتحقق من تنقيحها جميعاً.

### 17.9 تشغيل الاختبارات (حتى المرحلة 3 — Step 1)

```bash
# حزم tests/ تُجبر قاعدة الاختبار بنفسها عبر tests/bootstrap.php؛ أداة المايغريشن لا تفعل،
# لذا يجب تحديد إعداد الاختبار صراحةً وإلا استهدفت قاعدة الموقع الحي (سيُطلب تأكيد).
NV_CONFIG_FILE="$PWD/config/config.test.php" php bin/migrate.php   # يطبّق 003 و004 و005 على قاعدة الاختبار
php tests/run.php
php tests/auth.php
php tests/http-auth.php
php tests/google-oauth.php
php tests/http-oauth-log.php
php tests/admin.php
php tests/config.php
```

### 17.10 قرارات تكامل Google (المرحلة 2)

- الخدمات منفصلة: `GoogleOAuth` (التدفق والشبكة والكاش)، `GoogleIdToken` (تحقق JWT)، `GoogleAccount` (الربط/الإنشاء). المتحكم رفيع ويحقن الخدمة للاختبار.
- `state` مربوط بالغرض (`login|link`) وبمعرّف المستخدم عند الربط؛ لا يُقبل `state` رابط في جلسة دخول ولا العكس.
- الربط يبدأ بـ`POST /{locale}/account/google/link` مع CSRF، ويشترط تطابق `Auth::id()` مع صاحب `state` عند الـcallback.
- المستخدم الجديد يُنشأ بكلمة مرور عشوائية غير معروفة (Argon2id) ولا تُسجَّل؛ يمكنه استخدام «نسيت كلمة المرور».
- إعدادات Google الثلاثة من `config.local.php` فقط. Redirect URI المطلوب في Google Console يجب أن يطابق القيمة حرفياً، بما فيها ترميز `%20` في مسار XAMPP.
- اختبارات المرحلة تستخدم HTTP/JWKS وهميين ومفاتيح RSA مؤقتة، وتنظّف كل بيانات `phase2.*` و`google_register` في `finally`.

### 17.11 خصوصية الـQuery في سجل التطبيق (0.3.1)

**المشكلة:** كان `Logger` يبني حقل `uri` من `$_SERVER['REQUEST_URI']` كاملاً. `Logger::redact()` كان يخفي مفاتيح مثل `token` و`state` لا `code`، فسجّل callback حقيقي الـAuthorization Code داخل `storage/logs/app-*.log`. اختبارات CLI لم تكتشف ذلك لأن `uri = null` في CLI.

**الإصلاح:** `Logger::requestPath()` يستخرج `parse_url($uri, PHP_URL_PATH)` ويمرره على `redact()`؛ عند فشل التحليل يحذف كل ما بعد `?` أو `#`. لا يعتمد الأمان على قائمة أسماء مفاتيح، لذلك أي معامل جديد من Google لا يصل إلى السجل. لم يتغيّر تنسيق السجل ولا `scrub()` ولا `exception()` ولا مسار OAuth.

**الاختبار الدائم `tests/http-oauth-log.php`:** يفتح `/en/login` عبر cURL للحصول على جلسة `nv_session` حقيقية، يكتب `state` اصطناعياً في ملف الجلسة نفسه (بلا verifier)، ثم يستدعي callback عبر HTTP بقيم فريدة. `complete()` يعيد `malformed` محلياً بلا أي اتصال Google. بعد الطلب يقرأ **كامل** ملف سجل اليوم `app-YYYY-MM-DD.log` ويتحقق من: 302 آمن، وجود `auth.google_failed`، غياب code/state/nonce/access token/client secret، وأن `uri` مسار فقط. النتيجة `4/4`، والحدث الفعلي:

```json
{"level":"WARNING","message":"auth.google_failed","context":{"reason":"malformed","mode":"login"},"uri":"/Novavix%20Academy/en/auth/google/callback"}
```

**Apache:** إعداد XAMPP الحالي `combined` يستخدم `"%r"`، وهو سطر الطلب كاملاً **بما فيه Query String**. إصلاح `Logger` لا يغيّر access log. لذلك قد تظهر قيم الاختبار الاصطناعية `oauth-code-…` في `apache/logs/access.log`؛ لم تُحذف أو تُعدَّل أي سجلات تاريخية. للإنتاج، بعد إيقاف Apache وتدوير السجل:

```apache
LogFormat "%h %l %u %t \"%m %U %H\" %>s %b" combined_path
CustomLog "logs/access.log" combined_path
```

`%U` يسجّل المسار فقط، و`%m`/`%H` يحفظان method والبروتوكول. لا تضف `%q` إلا إذا كان الـquery مطلوباً صراحةً للتشخيص. لم تُعدَّل إعدادات Apache الحالية في هذا الإصلاح.

> **قبل الإنتاج:** ضع `zend.exception_ignore_args=On` في `php.ini`/FPM (طبقة إضافية فوق حماية `Logger`)، وصّل SMTP (لأن سجل البريد لم يعد يحوي الرابط)، دوّر سجل Apache القديم، واستخدم `%U` في `LogFormat` بدل `%r` (سجل التطبيق نفسه يسجّل المسار فقط منذ 0.3.1)، وأضف عناوين الـProxy الحقيقية إلى `trusted_proxies` عند الحاجة.

### 17.12 اختبارات المرحلة 3 — Step 1

- `tests/admin.php`: 16 فحصًا تغطي Migration 005، بنية `nv_activity_log` والفهارس والـFK، رفض `AdminAudit::record()` خارج Transaction، اختصار IPv4/IPv6، التحقق من الـmetadata، Commit المشترك، وRollback عند فشل Audit.
- `tests/config.php`: 6 فحوص تغطي رفض أسماء قواعد البيانات غير الآمنة، رفض `NV_TEST_URL` غير المحلي أو HTTPS أو غير المنفذ 8099، وقصر `NV_CONFIG_FILE` على `config/config.test.php`.
- الإجمالي بعد Step 1: **119/119** (`21 + 23 + 22 + 27 + 4 + 16 + 6`).
- لا يغيّر Step 1 قاعدة بيانات الموقع: الاختبارات تعمل على `novavix_academy_test` فقط، و`tests/bootstrap.php` يرفض أي قاعدة لا تنتهي بـ`_test`.
