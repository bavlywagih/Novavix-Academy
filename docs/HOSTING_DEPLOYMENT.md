# Novavix Academy — Hosting & Deployment Guide

> **Phase 22 / B.12 — "paid shared hosting readiness".**
> Audience: the operator moving the platform from the current host to a paid shared
> host. Every statement below is derived from a file, line or configuration that was
> inspected in this repository. Anything that could not be confirmed from code is
> listed in [§15 Not verified](#15-not-verified--needs-verification-on-the-target-host).
>
> **Write access notice:** this document is the only artefact produced by this audit.
> No runtime database, migration, payment setting, DNS record or hosting account was
> touched. No credentials are printed here; only *key names* are mentioned.
>
> **دليل النشر** — هذا المستند تقني بالإنجليزية، مع ملاحظات عربية عند الخطوات التشغيلية
> الحرجة. لا يحتوي على أي كلمة مرور أو قيمة سرية.

---

## 1. Current environments (what is actually verified)

| Environment | Status | Evidence |
|---|---|---|
| Local development on XAMPP / Windows | **Verified working** | `C:/xampp/php/php.exe -v` → PHP **8.0.30** (ZTS, VC++ 2019 x64); `php -m` lists `pdo_mysql, mbstring, json, fileinfo, gd (WebP yes), curl, openssl, session, zip, exif`; `php -r` confirms `imagewebp` exists and `gd_info()` reports WebP support; `uploads/`, `storage/`, `config/` present as expected by `install.php:74-89`; `install.lock` exists (content is installer metadata only, `install.php:357-364`) |
| "Production" runtime database | **A local MySQL/MariaDB instance**, per repository documents | `config/config.php:25-35` ships loopback defaults (host/port/name/user placeholders; password empty); `PHASE21_PROGRESS.md:499` records the guard probe printing `<db> @ <host>:<port> (app.env=local)`; `CHANGELOG.md:25` records migration `024` applied to "the live database" with a dump path under the local `storage/backups/` |
| InfinityFree shared hosting | **Cannot be verified from the repository** | A case-insensitive search for `InfinityFree`, `epizy`, `rf.gd`, `42web.io` across tracked files returned **no match**. The only hosting statements in the repo are generic: `ARCHITECTURE.md:15` ("works by uploading files to cPanel or XAMPP"), `ARCHITECTURE.md:29-33`, `PROJECT_STATUS.md:21`, `install.php:10` ("delete this file after installation on production hosting"). No InfinityFree-specific config, `.htaccess` variant, DNS note or limitation document exists. |

**Arabic:** لا يوجد في المستودع أي أثر يوثّق أن الموقع يعمل حاليًا على InfinityFree. إن كان
كذلك، فهذه معلومة تشغيلية خارج الكود ويجب تأكيدها يدويًا قبل البدء بالترحيل.

Consequence for planning: treat the current deployment as **XAMPP + Apache + PHP 8.0.30 +
a local MySQL/MariaDB server**, and treat the "currently on InfinityFree" statement as an
operator fact that needs confirmation (§15, item 1).

---

## 2. Verified runtime requirements

### 2.1 PHP

| Requirement | Verified value | Evidence |
|---|---|---|
| Minimum version | **PHP 8.0.0** (hard gate in the installer and in diagnostics) | `install.php:52-56` (`version_compare(PHP_VERSION, '8.0.0', '>=')`), `app/Services/Diagnostics.php:41-45` |
| Language features that force 8.0 | `str_contains`, `str_starts_with`, `str_ends_with`, `match`, arrow functions, constructor promotion, typed properties — 24 call sites of 8.0-only string helpers; 196 files declare `strict_types` | e.g. `app/Services/GoogleAccount.php:317`, `app/bootstrap.php:108-115` |
| 8.1+ / 8.2+ syntax | **None found** — no `enum`, no `readonly`, no `never` return types, no `array_is_list`, no first-class callable syntax | search over `app/`, `config/`, `bin/` |
| Behaviour on 8.1/8.2/8.3 | Intended to work: deprecations are logged instead of thrown, precisely so a host that upgrades PHP does not break pages | `app/bootstrap.php:103-117` (comment at 108-109 + `E_DEPRECATED` branch) |
| 64-bit build | Recommended (BIGINT ids, `memory` needed for image work). Not enforced in code. | `database/migrations/*` use `BIGINT UNSIGNED` |

**Recommendation:** ask the host for **PHP 8.0 – 8.3**, 64-bit, `pdo_mysql` included.
PHP 8.0 is the verified floor; the code is written to tolerate newer minors.

### 2.2 PHP extensions

| Extension | Status | Evidence |
|---|---|---|
| `pdo_mysql` | **Required** (the only DB driver used) | `install.php:58`, `app/Core/Database.php:26-43`, `Diagnostics.php:47` |
| `mbstring` | **Required** (121+ `mb_*` calls; `mb_internal_encoding('UTF-8')` at boot) | `app/bootstrap.php:87`, `install.php:58` |
| `json` | **Required** (JSON columns + log lines) | `install.php:58`, `app/Core/Logger.php:60` |
| `openssl` | **Required** (Google ID-token signature verification; password hashing constants) | `install.php:58`, `app/Services/GoogleIdToken.php:92`, `Diagnostics.php:183-189` |
| `session` | **Required** | `install.php:58`, `app/bootstrap.php:127-143` |
| `fileinfo` | **Required** (real MIME sniffing of every upload) | `install.php:58`, `app/Services/SubmissionMedia.php:157-166`, `CourseMedia::detectMime` |
| `gd` **with WebP support** | **Required in practice** — declared "optional" by the installer, but every image upload fails without it | Declared optional `install.php:67-72`; hard gate `app/Services/CourseMedia.php:354-355` (`imagewebp` + `IMG_WEBP`), `Diagnostics.php:64-68` |
| `curl` | **Needed for Google sign-in** (no fallback transport) | `app/Services/GoogleOAuth.php:379-413` ("Some shared hosts disable cURL. Missing cURL must read as a failed…"), transport guarded by `function_exists('curl_init')` |
| `zip`, `intl` | **Not used** — listed as optional diagnostics only | `Diagnostics.php:53-61`; zero `ZipArchive` references in `app/` |
| `exif` | Not used by application code (present locally only) | no `exif_*` call in `app/` |
| `exec` (not an extension, a runtime capability) | **Optional** — only WebM conversion, ffprobe duration and the installer's ffmpeg detection use it | `app/Services/MediaTool.php:112-121`, `CourseMedia.php:487-507`, `install.php:101-119` |

### 2.3 Database engine

| Requirement | Verified value | Evidence |
|---|---|---|
| Storage engine | **InnoDB only** (56 tables, no MyISAM) | `grep ENGINE=` over `database/migrations/*.sql` → 56 × `ENGINE=InnoDB`, 0 others |
| Character set | **utf8mb4 / utf8mb4_unicode_ci** everywhere | every `CREATE TABLE` tail; DSN `charset=utf8mb4` in `Database.php:26-32` and `install.php:253` |
| `JSON` column type | **Used** (`nv_activity_log.metadata JSON NULL`) | `database/migrations/005_admin_management.sql:13` |
| Generated **STORED** column | **Used** — `nv_course_orders.open_key` with `GENERATED ALWAYS AS (CASE …) STORED` | `database/migrations/012_orders_payments.sql:66-73`, unique key at `:82` |
| `ON DUPLICATE KEY UPDATE` | Used (seed + settings upserts) | `002_auth.sql:95,110`, `015_academy_growth.sql:231`, `install.php:316-318`, `database/seeds/settings.php` |
| `SELECT … FOR UPDATE` | Used heavily for order/coupon/certificate concurrency | `app/Services/OrderService.php`, `CouponService.php:95`, `CertificateService.php:553,719`, `AdminCourses.php:539,685` |
| MariaDB-only DDL | **Yes** — `ADD COLUMN IF NOT EXISTS`, `ADD KEY IF NOT EXISTS`, `ADD UNIQUE KEY IF NOT EXISTS` | `012_orders_payments.sql:25-26`; `018_commerce_subscriptions.sql:23-25,113-118,129-134` |
| Not used | No `FULLTEXT`, no `CHECK` constraints, no triggers, no views, no stored procedures, no `EVENT` scheduler, no partitioning, no JSON path queries (`JSON_EXTRACT`/`->>`) | searches over `database/migrations/*.sql` and `app/` |
| Other runtime DDL/DML dependencies | `SHOW TABLES`, `SHOW GRANTS`, `SHOW DATABASES`, `SHOW VARIABLES`, `information_schema.tables`, `CURDATE()`, `DATE_SUB(... INTERVAL n DAY)` | `bin/host-audit.php:63-78`, `Diagnostics.php:105-126`, `Analytics.php:76-177`, `LoginThrottle.php:21` |

**Version conclusion (important, and stricter than `ARCHITECTURE.md:30`):**

- `ARCHITECTURE.md:30` claims "MySQL 5.7+ / MariaDB 10.3+ (tested 10.4.32)".
- The migration set contradicts the MySQL half of that claim: `ADD COLUMN IF NOT EXISTS`
  and `ADD KEY/UNIQUE KEY IF NOT EXISTS` (`012`, `018`) are **MariaDB syntax**; MySQL
  (including 8.0/8.4) rejects them, and the migration runner aborts on the first failing
  statement (`bin/migrate.php:164-177`, `install.php:300`).
- Therefore the **verified** engine requirement is: **MariaDB 10.2 or newer**
  (10.2 = first release with `JSON` alias + generated columns; tested on 10.4.32 per
  `ARCHITECTURE.md:30`; local install is what the repo documents).
- A host that offers **MySQL 8.x is a blocking risk**, not a "maybe" (§14.1).

---

## 3. Required PHP settings (with the code that justifies each value)

| Setting | Minimum for this app | Why (evidence) |
|---|---|---|
| `upload_max_filesize` | **40M** | `config/config.php:68` `uploads.max_video_mb = 40`; PHP rejects the file before the app's own check runs (`UPLOAD_ERR_INI_SIZE` path in `CourseMedia.php:549-553`) |
| `post_max_size` | **44M** (40M + form/CSRF overhead). If large videos always go through the chunked endpoint, **8M** is enough for images/documents | image cap 8 MB `config.php:67`; chunk size 4 MB `ChunkedUpload.php:21` |
| `max_file_uploads` | **20 or more** | `config.php:96-100` comment: lesson uploads are kept at PHP's default of 20 so no file is silently dropped |
| `memory_limit` | **256M recommended** (128M is the practical floor) | `CourseMedia::MAX_PIXELS = 30,000,000` (`CourseMedia.php:32,366-367`), the pipeline reads the whole file into memory (`:371-372`) and creates a second GD copy when resizing (`:669-699`). A 30 MP image costs ≈120 MB per GD resource, ≈240 MB peak. No `ini_set('memory_limit')` exists anywhere in `app/`. |
| `max_execution_time` | **≥ 120s**, ideally **300s** if WebM conversion is expected | WebM conversion runs a blocking `exec()` of ffmpeg with VP9 (`CourseMedia.php:501-507`) and **no `set_time_limit()` call exists anywhere**; a 200 MB upload can also take time to assemble (`ChunkedUpload.php:22`) |
| `post_max_size`/`upload_max_filesize` vs `media` | see above | `config.php:96-97` explicitly asks the operator to keep php.ini above these values |
| `session.gc_maxlifetime` | **43200 (12h)** | App sets it at runtime to `max(idle=120, absolute=720) × 60` = 43200 s (`config.php:49-50`, `bootstrap.php:122-125`). A host php.ini lower than this is overridden at runtime, but the *session storage directory* must tolerate it. |
| `session.save_path` | Any host default | App never sets it (`grep session.save_path` → only `bin/host-audit.php:106` reports it). File-based sessions ⇒ per-session request serialisation; see §9. |
| `session.cookie_*` | Overridden at runtime: `HttpOnly`, `SameSite=Lax`, `Secure` only when HTTPS is detected | `bootstrap.php:127-137` |
| `session.use_strict_mode`, `use_only_cookies` | forced to `1` at runtime | `bootstrap.php:139-140` |
| `zend.exception_ignore_args` | **On** (app sets it at runtime; also put it in php.ini) | `bootstrap.php:96-100` |
| `display_errors` | Off in production | forced by `bootstrap.php:91-94` when `app.debug=false`; `Diagnostics.php:208` warns if debug is on |
| `error_reporting` | `E_ALL` is forced by the app; the handler converts warnings to exceptions and only logs deprecations | `bootstrap.php:91,103-117` |
| `allow_url_fopen` | **Not required** | No remote `file_get_contents`/`fopen('http…')` in `app/`, `bin/` or `install.php`; network calls use cURL only (`GoogleOAuth.php:381-413`) |
| `open_basedir` | Allowed, must include the project root **and** the ffmpeg binary path if it is outside the root | `helpers.php:178-186` stats asset files; `MediaTool.php:26-40` probes configured paths with `@is_file` (comment at `:27-29` explicitly mentions `open_basedir`) |
| `date.timezone` | Irrelevant — app calls `date_default_timezone_set('Africa/Cairo')` | `config.php:22`, `bootstrap.php:86`, `install.php:15` |

---

## 4. Database setup, connection and environment configuration

1. Create the database **and a dedicated user** in the hosting panel (cPanel → MySQL
   Databases). The installer can create the schema but on shared hosting the database
   itself is usually pre-created with a host prefix.
   - Installer validation accepts `^[A-Za-z0-9_]{1,64}$` for the DB name and
     `^[A-Za-z0-9._-]{1,255}$` for the host (`install.php:228-240`), so `user_novavix`
     style names are fine.
2. The database **must be created with `utf8mb4`**. The installer's `CREATE DATABASE`
   fallback uses `utf8mb4 COLLATE utf8mb4_unicode_ci` (`install.php:267-272`); every table
   carries its own charset, so a default-latin1 database still works, but the diagnostics
   page flags a non-utf8mb4 database as a warning (`Diagnostics.php:105-111`).
3. Connection parameters live **only** in `config/config.local.php`
   (keys `db.host`, `db.port`, `db.name`, `db.user`, `db.pass`, `db.charset`) — values are
   never shown in this document. The base defaults are in `config/config.php:25-36` and are
   non-secret placeholders (`user=root`, empty password).
4. `db.lab_name` is **optional and `null` by default** (`config.php:32-35`). While it is
   `null`, the Code Lab SQL playground is disabled with a clear "temporarily unavailable"
   state (`CodeLabSql.php:18-27,1336`). Enabling it requires a **separate** database and
   migration `014`; it must never point at the academy database (`config.php:33-34`).
5. The application user needs DDL rights only for the **initial** install. After that,
   ordinary DML rights are enough. `bin/host-audit.php` deliberately reports the granted
   privileges so the Code Lab policy can be based on facts (`bin/host-audit.php:51-83`).
6. Schema changes are applied by `bin/migrate.php` (tracked in `nv_schema_migrations`) or
   by the one-time `install.php`. Both split SQL on `;` with a simple regex/explode
   (`bin/migrate.php:48-54`, `install.php:152-159`) — the current migrations contain **no
   semicolon inside a string literal** (verified: 0 matches), so this is safe today, but
   future migrations must respect that limitation.

### 4.1 CLI write guard — you will meet it on the new host

`app/Core/RuntimeGuard.php` refuses CLI writes to any database whose name does not end in
`_test` unless the operator authorises it (`RuntimeGuard.php:26-31,58-95,188-203`).
On the production host this means:

```bash
php bin/migrate.php --status              # read-only report: target, applied, pending
php bin/migrate.php --yes                 # apply pending migrations (explicit)
# or: NV_ALLOW_RUNTIME_WRITE=1 php bin/migrate.php
```

Without `--yes` (or the env var, or a typed `yes` on an interactive TTY) the tool exits 1
and writes nothing (`bin/migrate.php:132-136`, `RuntimeGuard::authorizeInteractive`).

### 4.2 Environment configuration separation (verified, not changed)

| File | Tracked in Git? | Contents | Evidence |
|---|---|---|---|
| `config/config.php` | **yes** | Non-secret defaults only: `app.version = 0.8.0`, `app.env = local`, `app.debug = true`, `app.url = null`, `app.key = ''`, `db.user/pass` placeholders, empty `google.client_*`, empty `payments.fawry.*`, mail driver default `log` (no credentials) | `config/config.php:12-36,105-160` |
| `config/config.local.php` | **no** — `.gitignore:6` | Server secrets written by the installer: `app.env`, `app.debug`, `app.url`, `app.key` (32 random bytes) and `db.*`; optionally `media.ffmpeg` | `install.php:327-356`, `.gitignore:5-6` |
| `config/config.test.php` | yes | Requires `config.local.php`, then forces `app.env = testing`, a `*_test` database name and a loopback URL | `config/config.test.php:16-76` |
| `config/config.dev.php` | not tracked, **not read by any code** | listed in `.gitignore:41` only | grep for `config.dev` returns nothing in `app/` |

**How the files are combined:** `app/bootstrap.php` loads `config/config.php`, then merges
`config/config.local.php` over it with `array_replace_recursive` when the file exists
(`bootstrap.php:52-84`). A missing local file simply falls back to the tracked defaults.

**How environment switching works:**

- `app.env` and `app.debug` are ordinary config values (`config.php:18-19`). They gate error
  display (`bootstrap.php:89-94`), the diagnostics page (`DevController::allowed()` — debug
  or `env=local`, `DevController.php:66-69`) and are reported on `/ar/skeleton`
  (`Diagnostics.php:207-208`).
- The **only** other configurable environment mechanism is `NV_CONFIG_FILE`, and it can
  select **only** `config/config.test.php`, and **only** from the `cli`/`cli-server` SAPIs
  (`bootstrap.php:54-75`). Any other path throws. Web requests can never change config.
- `config/config.test.php` additionally refuses any database name that does not match
  `^[a-z][a-z0-9_]*_test$` and any URL other than `http://127.0.0.1:8099`
  (`config.test.php:31-56`), and `RuntimeGuard` blocks CLI writes to non-`_test` databases
  (§4.1). Production therefore cannot be reached accidentally from the test tooling.

**Secrets policy — what was checked:**

- `git ls-files` lists only `app/Core/Config.php`, `config/.htaccess`, `config/config.php`,
  `config/config.test.php` and `tests/config.php` as config-related tracked files. No
  `.env`, key file or credential file is tracked.
- No password, API key or token literal was found in tracked PHP files; the credential
  fields in `config.php` are empty strings and the installer generates the app key at
  runtime (`install.php:332`, `bin2hex(random_bytes(32))`).
- `database/seeds/settings.php:12-49` seeds **business** settings (brand, contact, social,
  SEO, feature toggles, mail from-name/address) — no credentials.
- `config/.htaccess` denies direct web access to the whole directory, and the root
  `.htaccess:28-30` denies `config.local.php` by name (defence in depth).
- Note: some toggles exist in **two** places — `config.php:149-154` (`features.*`) and
  `nv_settings` (seeded at `database/seeds/settings.php:37-43`). In the code paths
  inspected, only the **config** keys are read (`Diagnostics.php:212-213`); no reader for
  the `settings` copies was found. Treat `config.php` / `config.local.php` as authoritative
  and confirm any toggle in the admin UI before relying on it.
- `app.key` is only consumed by the mock payment provider and the diagnostics page
  (`Payments/MockPaymentProvider.php:134`, `Diagnostics.php:191`). Keep the old value for
  continuity; regenerating it does not invalidate passwords or sessions.

---

## 5. Filesystem layout, permissions, and what must be uploaded

There is **no `public/` directory**. The project root **is** the document root:
`index.php` sits next to `app/`, `config/`, `storage/`, and `.htaccess` protects the
internal folders by rule, not by placement (`index.php:12`, `.htaccess:11-13`).

| Path | Purpose | Must be writable? | Evidence |
|---|---|---|---|
| `config/` | holds `config.local.php` | Only during install | `install.php:74-89` |
| `config/config.local.php` | secrets file (git-ignored) | no (read 0640) | `.gitignore:6`, `install.php:356` |
| `storage/logs/` | JSON-line app log + mail log | **yes** | `Logger.php:44-48`, `Mailer.php:35-39`, `Diagnostics.php:217` |
| `storage/cache/` | runtime cache (e.g. Google JWKS) | **yes** | `Diagnostics.php:218`, `GoogleOAuth.php:290` |
| `storage/temp/` | transient work, `chunk-uploads/` | **yes** | `Diagnostics.php:219`, `ChunkedUpload.php:31-34` |
| `storage/private/` | **all uploaded media** (`storage/private/uploads/...`) | **yes** | `CourseMedia.php:26-33`, `MediaLibrary.php:16`, `PaymentProofStorage.php:11`, `Diagnostics.php:220` |
| `storage/backups/` | dumps written by the operator, no code writes | recommended | `Diagnostics.php:221` |
| `uploads/images`, `uploads/videos`, `uploads/avatars` | **legacy/empty** — only the diagnostics page checks them | yes, or the health page reports "missing" | `Diagnostics.php:222-224`; no other code path writes there |
| project root | `install.lock` is created here | yes during install | `install.php:74-79,357-364` |
| `storage/private/uploads` subfolders | created at runtime by GD/upload code with mode **0750** | created by PHP itself | `CourseMedia.php:701-712` |
| `storage/temp/chunk-uploads/<token>/` | created with mode **0770** | created by PHP itself | `ChunkedUpload.php:62-67` |

**Arabic — أهم نقطة عند النقل:** كل الوسائط المرفوعة (أغلفة الكورسات، صور وفيديوهات الدروس،
مكتبة الوسائط، إثباتات الدفع) موجودة في `storage/private/uploads/` — وليست في `uploads/`.
نسخ مجلد `uploads/` وحده لا ينقل أي وسيط حقيقي.

Recommended permissions on a typical shared host:

- directories `storage/*` and `uploads/*`: **0755** (or 0775 if the PHP user differs from
  the FTP user),
- files uploaded by PHP: left at the defaults the code sets,
- `config/config.local.php`: **0640** (the installer already `chmod`s it, `install.php:356`),
- everything else: `0644` files / `0755` directories.

Do **not** upload: `.git/`, `storage/logs/*`, `storage/backups/*`, `storage/temp/*`,
`tests/storage/*`, `storage/private/uploads/*` (unless you are migrating media), and any
local `config.local.php` that points at a local database.
`.gitignore:12-29` defines the same exclusions for Git; use it as the upload checklist.
Locally `storage/` is **913 MB** (backups + Chrome test artefacts), so a blind FTP upload
of the whole tree would waste quota and time.

---

## 6. Web server assumptions (Apache)

| Requirement | Detail | Evidence |
|---|---|---|
| Apache **2.4** | `.htaccess` uses `Require all denied` (2.4 syntax, invalid on 2.2) | `.htaccess:24-30`, `storage/.htaccess`, `config/.htaccess` |
| `mod_rewrite` **enabled** | All routing depends on it: without it only `index.php` works and every pretty URL 404s | `.htaccess:5-21` |
| `AllowOverride All` (at least `FileInfo Options Indexes`) | the file sets `Options -Indexes`, `RewriteRule`, `Header`, `FilesMatch` | `.htaccess:2,5,24-35`; `ARCHITECTURE.md:33,299` |
| Front controller | `RewriteRule ^ index.php [QSA,L]`, existing files served as-is | `.htaccess:14-20`, `index.php:81-86` |
| Internal folders denied | `app|bin|config|database|lang|storage|tests|node_modules` | `.htaccess:11-12` |
| Dotfiles denied, **except** `.well-known/` | keeps ACME/Let's Encrypt challenges reachable | `.htaccess:8-9` |
| Documentation/SQL/log/lock blocked | `\.(sql|md|log|lock|ini|dist|bak|env|sh|yml|yaml)$` and `config.local.php`, `composer.*` | `.htaccess:23-30` — this also makes `docs/*.md` safe to upload |
| No script execution in `uploads/` | `Options -Indexes -ExecCGI` + `php_flag engine off` (guarded by `IfModule` for mod_php/mod_php7/mod_php8) + deny list for `.php/.phtml/.phar/...` | `uploads/.htaccess` |
| Nginx | **No sample config exists in the repository** | `ARCHITECTURE.md:33` says "or Nginx with equivalent rules" — that is a statement, not an artefact |

**Risk:** if the host silently ignores `.htaccess` (AllowOverride None, or a
LiteSpeed/FPM setup that rejects `Options`), two things break at once: routing, and the
protection of `app/`, `config/`, `storage/`. `config/config.local.php` would then be
readable (it is a `.php` file, so a correctly configured PHP handler still executes it and
outputs nothing — but a static file server would expose it). Verify §15 item 3 before
announcing the site.

---

## 7. HTTPS, domain and subdomain

1. **Canonical URL.** `app.url = null` means auto-detect from `HTTP_HOST` +
   `SCRIPT_NAME` (`Request::baseUrl()` `app/Core/Request.php:88-100`, `basePath()`
   `:56-66`). For production, set an explicit value in `config.local.php`:
   `'url' => 'https://your-domain.tld'`. Everything user-visible derives from it —
   canonical tags, `sitemap.xml`, `robots.txt` (`SeoController.php:26-36,53-95`), media
   URLs, and the OAuth redirect base.
2. **Subfolder installs** are supported: `Request::basePath()` percent-encodes the
   directory of `index.php` (`:56-66`) and `Request::path()` strips it from `REQUEST_URI`
   (`:24-49`). Installing at `/academy` on the main domain therefore works without code
   changes — only `app.url` must match. A **subdomain** (`academy.example.com`) is the
   cleaner option because it avoids path-prefix edge cases in `robots.txt`/`sitemap.xml`.
3. **HTTPS detection.** `Request::isHttps()` returns true for `$_SERVER['HTTPS']`, port
   443, or `X-Forwarded-Proto: https` **only from a configured trusted proxy**
   (`Request.php:102-127`, list at `config.php:61-63`, empty by default). Consequences:
   - If TLS terminates at the host's proxy/CDN and the origin sees plain HTTP, then
     `isHttps()` is false and the session cookie is issued **without** the `Secure` flag
     (`bootstrap.php:133-137`) and **no HSTS header** is sent (`bootstrap.php:171-173`).
   - Fix by adding the proxy's egress IPs/CIDRs to `security.trusted_proxies`
     (CIDR matching implemented at `Request.php:183-200`), or by making the origin serve
     HTTPS directly.
4. **HSTS** is `max-age=31536000; includeSubDomains` and is only emitted over HTTPS
   (`bootstrap.php:171-173`). Because of `includeSubDomains`, do not enable HTTPS
   acceptance on the apex domain until subdomains are also covered.
5. **Cookies**: `nv_session`, path `/`, `HttpOnly`, `SameSite=Lax`, `Secure` when HTTPS
   (`config.php:46`, `bootstrap.php:128-137`). Nothing needs `SameSite=None`.
6. **Security headers** are sent from PHP, not from Apache: CSP with a per-request nonce
   (allows `i.ytimg.com` images and YouTube frames only), `X-Frame-Options`,
   `Referrer-Policy`, `Permissions-Policy`, `COOP`, `X-Request-Id`
   (`bootstrap.php:149-174`). If the host injects its own CSP/header, verify they do not
   conflict.
7. **Redirect chain at the edge:** `/` → `/ar`, `/index.php` → `/`, `/en/*` → `/ar/*`
   (301/308), trailing slash removal (301) — all in `index.php:20-76`. Configure the host's
   "force HTTPS" redirect **before** the app, and keep it to a single hop.

---

## 8. Mail

- **Default driver: `log`. No delivery until an SMTP driver is configured.** `Mailer`
  supports three drivers selected by `mail.driver` (`config/config.php`, overridable only
  in the git-ignored `config.local.php`):
  - `log` (default) appends *metadata only* to `storage/logs/mail-YYYY-MM-DD.log` and
    deliberately never writes the body (`body_redacted: true`, `body_length` only).
  - `mock` is refused outside `app.env = testing`; it stores messages in memory for the
    automated tests and is not usable in production.
  - `smtp` connects with `stream_socket_client` (STARTTLS on port 587 or implicit SSL on
    465, `AUTH LOGIN`, certificate verification on, bounded timeout, base64 UTF-8
    headers/body, dot-stuffing). Failures are logged with host/reason only — never the
    password, token or body. Mailer never uses PHP's `mail()`.
- **Required for real delivery:** set `mail.host`, `mail.port`, `mail.encryption`
  (`tls`/`ssl`/`none`), `mail.username`, `mail.password`, `mail.from_email` and
  `mail.from_name` in `config.local.php` (server-only, never committed). Leave
  `mail.driver = log` until those values are verified on the target host.
- The only caller is the password-reset flow (`PasswordReset.php:67-77`), which puts the
  one-time link **inside the body**. With `driver = log` the user never receives the link,
  and the token is not logged either.
- **InfinityFree / free-shared-hosting limits:** free plans normally disable outbound
  SMTP ports and/or PHP `mail()`; verify with the host before expecting delivery. Without
  SMTP, password-reset mail is a silent no-op for the user. Notification emails are not
  sent by the app (the Notifications Center is in-app only) and due-soon reminders are
  derived on page load, not by a cron job.
- `mail.from_name` / `mail.from_email` exist both in `config.php` and as DB settings
  (`database/seeds/settings.php`); the SMTP driver uses the config values.

**Implication for the move:** the migration itself does not depend on mail. Until SMTP
credentials are configured and tested on the host, "forgot password" will not deliver.
See §12 for local testability (the service suite uses the `mock` driver and asserts the
`log` driver never leaks the body).

---

## 9. Cron jobs and background work

**No cron job is required by the current code.** Verified:

- Login throttling and rate limiting prune themselves probabilistically inside the request
  (`LoginThrottle.php:52-56`, `RateLimiter.php:81-85`: delete rows older than 30 days with
  probability 1/50). The comment is explicit: "Keep the table small without adding a
  scheduled job."
- Chunked-upload scratch directories older than 24 h are purged on the next `init()`
  (`ChunkedUpload.php:24,283-301`).
- No queue, no worker, no scheduler table, no `EVENT` scheduler use in migrations.
- No automatic backup exists in the code (see §12); `storage/backups` is only a
  diagnostics writability check (`Diagnostics.php:221`).

Recommended (operator hygiene, not a code requirement): a daily `mysqldump` of the
database plus a weekly archive of `storage/private/uploads`, run from cron or the panel's
scheduler, retained off-server.

---

## 10. Upload method (FTP/SFTP) and release procedure

1. **Build step: none.** There is no `composer.json`, no `package.json`, no asset
   pipeline; all vendor JS/CSS is committed under `assets/vendor/` (`ARCHITECTURE.md:15`,
   and `assets/` is 2.2 MB). The repository is directly uploadable.
2. Prefer **SFTP/SSH** if the plan offers it; plain FTP is acceptable for a first upload
   but slow for the media tree (see §5: `storage/private/uploads` may be large).
3. Upload as a **zip + extract in the panel** if the host supports it — thousands of small
   files over FTP is the usual cause of half-broken deployments.
4. Never upload `config/config.local.php` from the development machine; create it on the
   server (§11 step 5). Never upload `.git/`, logs, backups, or `tests/storage`.
5. Keep `install.php` on the server only for the duration of the install, then delete it
   (`install.php:10`, `Diagnostics.php:195` flags it as a warning).

---

## 11. Migration runbook: InfinityFree → paid shared hosting

> The InfinityFree part of this section is **conditional**: the repository contains no
> evidence that the site currently runs there (§1). Follow it only after confirming that
> the old host is InfinityFree (or any other shared host) and that its files/DB are the
> ones you are moving.
>
> **الخطوات بالعربية في نهاية هذا القسم.**

### 11.1 Before you start

1. Freeze changes: put the site in maintenance (ask users not to buy/upload), note the
   time, and take both backups **from the old host** in the same window.
2. Record the old `app.version` (`0.8.0`, `config/config.php:17`), the applied migration
   count and the last migration name from `nv_schema_migrations` (compare with
   `bin/migrate.php --status`).
3. Note the old `config.local.php` **keys** and transfer the file securely (it holds
   `app.url`, `app.key`, `db.*`). Do not paste its contents anywhere public.

### 11.2 Backup the old host

1. **Database**: export with phpMyAdmin (or `mysqldump --single-transaction --routines
   --default-character-set=utf8mb4`). Store the dump outside `storage/backups`.
   - Include `nv_schema_migrations`; without it `bin/migrate.php` cannot tell what has
     already run.
   - Character set must be utf8mb4 or Arabic content will corrupt silently.
2. **Files**: download the whole project **except** `storage/logs`, `storage/temp`,
   `storage/backups`, `.git`.
3. **Media**: download `storage/private/uploads/` as its own archive. This is the file
   set that cannot be regenerated. Do not confuse it with the legacy empty `uploads/`.
4. **Secrets**: download `config/config.local.php` separately and keep it out of any
   archive you share.

### 11.3 Prepare the new host

1. Choose **PHP 8.0–8.3** with `pdo_mysql, mbstring, json, openssl, session, fileinfo,
   gd(WebP), curl` (§2.2); confirm **MariaDB 10.2+** (§2.3, and §14.1 for the MySQL trap).
2. Create the database + user (utf8mb4), note host/port/name/user/password.
3. Decide the URL: subdomain (recommended) or subfolder; issue/enable TLS; force HTTPS.

### 11.4 Upload

1. Extract the project so that `index.php` is the entry point of the chosen document root
   (or the subfolder you configured).
2. Restore `storage/private/uploads/` (mode 0755 directories).
3. Keep `storage/{logs,cache,temp,private,backups}` present and writable (§5).
4. Do **not** copy old logs/backups/temp.

### 11.5 Configure

1. Create `config/config.local.php` (copy of the old one, then edit `db.*`), or run
   `install.php` **once** over HTTPS and delete it.
   - ⚠ The installer always writes `app.env = 'local'` and `app.debug = true`
     (`install.php:327-331`). You **must** change both to `'production'` / `false`
     afterwards, and set `app.url` to the final `https://…` URL
     (`ARCHITECTURE.md:302`). `Diagnostics.php:207-208` warns if you forget.
2. Keep the original `app.key` if you can (only the mock payment provider and the
   diagnostics page read it — `MockPaymentProvider.php:134`, `Diagnostics.php:191`), so no
   behaviour changes.
3. If Google sign-in is required, set `google.client_id`, `google.client_secret`,
   `google.redirect_uri` in `config.local.php` and register the **exact** URI in Google
   Cloud Console (`config.php:111-129`). Without them, e-mail/password login keeps
   working and the Google button fails safely.
4. Leave `payments.fawry.enabled = false` (`config.php:136-147`) — no credentials, no
   approved merchant contract, and it must not be switched on as part of a hosting move.
5. `media.ffmpeg = null` auto-detects; on a host without ffmpeg nothing breaks — MP4 stays
   the source and WebM conversion is reported as unavailable (`config.php:89-95`,
   `CourseMedia.php:487-497`, `MediaTool.php:16-41`). Leave `media.webm_enabled = true`
   even without ffmpeg; the failure is recorded per file, not thrown.

### 11.6 Import the database

Preferred: **import the dump** (keeps all data, including `nv_schema_migrations`).
Then **do not** run `install.php`; instead create `install.lock` and `config.local.php`
manually, because `is_installed()` requires both files
(`app/helpers.php:235-241`, `index.php:20-23`).
`install.lock` content used locally is:
`{"installed_at":"<ISO8601>","version":"0.1.0","database":"<db-name>"}` (`install.php:357-364`).

Alternative (clean install, no data migration): upload everything, run `install.php` over
HTTPS, delete it, then apply remaining migrations with
`php bin/migrate.php --status` → `php bin/migrate.php --yes`.

Verify after import:
- table count (56 `CREATE TABLE` statements exist in `database/migrations/`),
- `SELECT COUNT(*) FROM nv_schema_migrations` matches the old host,
- `nv_settings` is not empty (`Diagnostics.php:122-123` warns if it is),
- Arabic text renders (not `????`) — that is the utf8mb4 check.

### 11.7 Permissions and hardening

1. `storage/*` writable, `config/` not writable after install, `config.local.php` 0640.
2. Delete `install.php`.
3. Confirm `.htaccess` is honoured (request `/app/core/Database.php` → must be 403, not
   source code) — see §6 risk.
4. Confirm HTTPS redirect + HSTS + `Secure` cookie.

### 11.8 Arabic summary (ملخص الترحيل)

1. خذ نسخة من قاعدة البيانات (utf8mb4) ومن `storage/private/uploads/` ومن
   `config/config.local.php` بشكل منفصل.
2. على الاستضافة الجديدة: PHP 8.0+ مع الإضافات المذكورة، وقاعدة **MariaDB** (لا MySQL 8)،
   وإنشاء قاعدة/مستخدم بترميز utf8mb4.
3. ارفع الملفات بحيث يكون `index.php` في جذر النطاق أو المجلد الفرعي، ثم استعد الوسائط.
4. اضبط `config.local.php`: `app.env=production`، `app.debug=false`، `app.url=https://…`،
   وبيانات القاعدة. لا ترفع `config.local.php` القديم بلا تعديل.
5. استورد النسخة (أو شغّل `install.php` مرة واحدة ثم احذفه)، وتأكد من وجود `install.lock`.
6. صلاحيات: `storage/` قابلة للكتابة، `config.local.php` 0640.
7. نفّذ قائمة الفحص في §12.

---

## 12. Post-move test checklist (real routes)

Locale prefix is `/ar` (the site is Arabic-only: `config.php:38-43`, `index.php:60-67`;
`/en/*` permanently redirects to `/ar/*`, `index.php:36-45`).

**Boot & routing**

- [ ] `GET /` → 302 to `/ar` (no trailing slash, one hop)
- [ ] `GET /ar` → homepage; CSS/JS return 200 and are versioned (`assets/css/app.css?v=0.8.0-<mtime>`, `helpers.php:174-187`)
- [ ] `GET /index.php` → 302 to `/`
- [ ] `GET /ar/` → 301 to `/ar`
- [ ] `GET /en/courses` → 301 to `/ar/courses`
- [ ] `GET /ar/does-not-exist` → 404 page (`SiteController@notFound`, `routes.php` fallback)
- [ ] `GET /app/core/Database.php` → 403/404 (not source)
- [ ] `GET /.well-known/acme-challenge/<file>` → reachable

**Public content**

- [ ] `GET /ar/courses` → 12 per page (`config.php:161-164`), pagination works, filters and `sort` work
- [ ] `GET /ar/courses/data?page=2` → JSON feed
- [ ] `GET /ar/courses/<slug>` → course page; instructor, duration, price, categories render
- [ ] `GET /ar/paths` and `GET /ar/paths/<slug>`
- [ ] `GET /ar/search?q=<term>` and `/ar/search/data`
- [ ] `GET /ar/instructors/<id>`
- [ ] `GET /robots.txt` → contains the sitemap URL and `Disallow: /install.php`
- [ ] `GET /sitemap.xml` → valid XML with absolute URLs on the **new** domain
- [ ] `GET /ar/verify/<code>` and `/ar/verify/<code>/print` with a real certificate code

**Media (private storage streaming)**

- [ ] `GET /ar/media/course/<id>/cover` → WebP, `Cache-Control: private, max-age=300`
- [ ] `GET /ar/media/lesson/<id>` with `Range: bytes=0-1023` → 206 partial content
- [ ] `GET /ar/media/order-proof/<id>` as its owner → file; as another user → 403/404
- [ ] Video plays and seeks in the browser (MP4/WebM)

**Auth & student area**

- [ ] `GET /ar/login`, `POST` login with a real account → session cookie `nv_session` HttpOnly/Secure/Lax
- [ ] `GET /ar/register`, registration form posts and validates
- [ ] `GET /ar/forgot-password` (with default `mail.driver=log` no mail is sent; with SMTP configured and verified on the host, the e-mail arrives)
- [ ] `GET /ar/student` dashboard, `/ar/student/courses`, `/ar/student/orders`,
      `/ar/student/certificates`, `/ar/student/workspace`, `/ar/student/goals`,
      `/ar/student/notifications`, `/ar/student/assignments`
- [ ] Student can open a lesson player, progress is saved, reload keeps the position
- [ ] `GET /ar/account` (profile), logout works and rotates the CSRF token

**Admin / instructor**

- [ ] `GET /ar/admin` with a super-admin account (create with `php bin/create-admin.php --yes` if needed)
- [ ] `/ar/admin/users`, `/ar/admin/courses`, `/ar/admin/course-categories`,
      `/ar/admin/learning-paths`, `/ar/admin/orders`, `/ar/admin/certificates`,
      `/ar/admin/media-library`, `/ar/admin/assignments`, `/ar/admin/coupons`
- [ ] Upload a course cover (JPG/PNG ≤ 8 MB) → file appears as WebP under
      `storage/private/uploads/courses/covers/` with a 400 px thumb
- [ ] Upload a lesson image and a small video; a video > 40 MB through the chunked endpoint
      (4 MB chunks) assembles correctly
- [ ] `GET /ar/instructor` for an instructor account; instructor metrics load
- [ ] Permission denials: a student hitting `/ar/admin` gets 403, not 500

**Health & security**

- [ ] `GET /ar/skeleton` → **404 in production** (`DevController.php:16-24` guard + `allowed()` at `:66-69`: debug or env=local); test it by temporarily enabling debug, then disable
- [ ] Response headers contain `Content-Security-Policy` with a nonce, `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, `X-Request-Id` (`bootstrap.php:149-174`)
- [ ] Over HTTPS: `Strict-Transport-Security` present and the session cookie is `Secure`
- [ ] `storage/logs/app-<date>.log` is being written and contains no tokens/passwords (`Logger.php:21-37,97-125`)
- [ ] `php bin/host-audit.php` (CLI, read-only) reports PHP version, writable storage,
      `max_execution_time`, `memory_limit`, `post_max_size`, `upload_max_filesize`
- [ ] `php bin/migrate.php --status` → target database, all migrations applied, 0 pending
- [ ] Diagnostics via `/ar/skeleton` (debug on): DB charset `utf8mb4`, all writable paths `ok`,
      `install.php` reported as **deleted**, `app.env=production`, `debug` off

---

## 13. Performance review (what matters on shared hosting)

Scope: read-only inspection of the hot paths (public catalogue, dashboards, admin lists,
media). Only items with a concrete code location are listed; no speculative rewrites.

### 13.1 Positives already in place (no action)

- **Public catalogue is paginated server-side** (12 per page, `config/config.php:161-164`)
  with a separate `COUNT(*)` and clamped page numbers:
  `AdminCourses::publicPaginate()` `app/Services/AdminCourses.php:154-215`.
- **No N+1 on course cards**: categories for a whole page are fetched in one `IN (...)`
  query — `app/Services/CourseCards.php:22-38` →
  `AdminCourseCategories::forCourses()` `app/Services/AdminCourseCategories.php:425-455`.
- **Pagination coverage** (`perPage` present) in 12 services: users `AdminUsers.php:92`,
  courses `AdminCourses.php:112`, learning paths `AdminLearningPaths.php:76`, plus orders,
  coupons, certificates, reviews, questions, notifications, search, student courses and
  the path catalogue.
- **Settings are cached per request** (`app/Core/Settings.php:16-45`), so `setting()` does
  not re-query `nv_settings` on every call.
- **Media is streamed from disk with HTTP Range support**, never loaded into memory:
  `app/Core/Response.php:72-82` and `:212-241`; cache headers at
  `app/Controllers/CourseMediaController.php:91-99` (`private, max-age=300`).
- **Concurrency correctness lives in the DB**, not in PHP: the generated `open_key` +
  `UNIQUE` key prevents two open orders for the same user/course
  (`database/migrations/012_orders_payments.sql:66-73,82`), and order/coupon/certificate
  paths lock rows with `SELECT … FOR UPDATE` (`CouponService.php:95`,
  `CertificateService.php:553,719`, `OrderService.php`).
- **Student dashboard is bounded**: max 200 enrolled courses
  (`app/Services/StudentLearning.php:42`), 3 "continue" cards (`:41`), capped lesson
  history (`:1029-1039`).

### 13.2 Finding 1 — instructor analytics: unbounded list + 6–7 correlated subqueries per course

`app/Services/Analytics.php:216-242` (`Analytics::instructor()`): one query selects the
instructor's **entire** course list with **no `LIMIT`**, and every row runs correlated
subqueries over `nv_course_lessons`, `nv_course_enrollments` (×2), `nv_lesson_progress`,
`nv_course_questions` and — when the reviews table exists — `nv_course_reviews` (×2)
(`:217-237`). Progress percentages are then computed in a PHP loop (`:245-262`).
Cost grows as *courses × 7 subqueries* per instructor dashboard load.
Indexes do exist for the inner lookups (`010_student_learning.sql:26-28,51-52`), so each
subquery is an index range scan; the risk is the row multiplier, not a missing index.
**Recommendation (only if an instructor exceeds ~50 courses):** add a `LIMIT` with a
"view all" affordance, or pre-aggregate per course with `GROUP BY` + one join.

### 13.3 Finding 2 — public search uses leading wildcards

`app/Services/AdminCourses.php:1629-1641`: `LIKE '%term%'` over `c.title_ar`, `c.slug`
plus two `EXISTS` subqueries (`nv_users`, `nv_course_category`). A leading `%` cannot use
any index; the only relevant index is `idx_courses_status (status, id)`
(`database/migrations/006_courses.sql:30`), so the status filter narrows the scan but the
match and sort are evaluated row by row.
At the current catalogue size this is milliseconds; at a few thousand courses it becomes
the slowest public endpoint.
**Recommendation (measure first):** if `nv_courses` passes roughly 1–2k published rows, add
a `FULLTEXT` index on `title_ar`/`summary_ar` (InnoDB supports it) or switch to a prefix
match `term%`. Either one is a schema/code change needing its own approval.

### 13.4 Finding 3 — `nv_activity_log` is append-only with no retention

`AdminAudit::record()` inserts one row per privileged action
(`app/Services/AdminAudit.php:257`), and **no `DELETE`/`TRUNCATE` on that table exists
anywhere in `app/`**. The table carries four secondary indexes besides the PK
(`database/migrations/005_admin_management.sql:18-21`), so each insert maintains five index
entries, and the admin audit viewer (`/admin/activity-log`, `AdminAudit::page()`) now reads it with action/actor/date filters. It is still append-only with no prune path.
**Recommendation:** decide whether the audit trail is a requirement. If it is, add a
scheduled archive step; if it is not, add an occasional `DELETE … WHERE created_at < …`
(or drop the unused indexes). Growth is otherwise unbounded.

### 13.5 Finding 4 — log files are never rotated

`app/Core/Logger.php:66-70` writes `storage/logs/app-YYYY-MM-DD.log` (one JSON line per
event, context scrubbed) and `app/Services/Mailer.php:57-61` writes
`mail-YYYY-MM-DD.log`. Nothing deletes old files. On a quota-limited shared plan this is
the first thing to exhaust disk or inodes.
**Recommendation:** operator task — keep 30–90 days and delete the rest, or use host-level
log rotation.

### 13.6 Finding 5 — image encoding is the memory hotspot

`app/Services/CourseMedia.php`: `MAX_PIXELS = 30000000` (`:32`, checked at `:366-367`), the
source is read fully into memory (`:371-372`) and a second GD image is allocated for the
resize (`:669-699`). Peak memory is roughly `pixels × 4 bytes × 2` — about 240 MB for a
30 MP photo — and nothing in the code adjusts `memory_limit`.
**Recommendation:** keep `memory_limit ≥ 256M` (§3), or lower `MAX_PIXELS` if the plan caps
memory. One upload at a time is safe; two parallel 30 MP uploads on a 128M plan are not.

### 13.7 Finding 6 — media library listing is capped, not paginated

`app/Services/MediaLibrary.php:24,48` fetches at most `MAX_ITEMS = 500` rows with no
`OFFSET`, so the admin listing degrades to a 500-row page and further uploads are refused
at the cap (`:95`).
**Recommendation:** only relevant when the library approaches 500 items; add pagination
then.

### 13.8 Finding 7 — file-based sessions serialise requests per user

See §14.6. Not a per-query issue, but it is the main concurrency ceiling: two AJAX calls
from the same browser (dashboard + progress save) run one after the other while the
session file is locked.

### 13.9 Index notes (verified; no change recommended at current size)

- `nv_courses`: `uq_courses_slug`, `idx_courses_status (status, id)`,
  `idx_courses_sort (sort_order, id)`, `idx_courses_views (status, views_count, id)`,
  `idx_courses_featured (status, is_featured, sort_order, id)`
  (`006_courses.sql:29-30`, `007_course_content.sql:12-13`,
  `008_course_categories.sql:12-13`). The `newest` sort (`c.created_at DESC`) has **no**
  index and therefore filesorts the filtered set — acceptable now, worth
  `(status, created_at)` if the catalogue grows.
- `nv_course_enrollments`: `uq_enrollments_user_course`, `idx_enrollments_user_activity`,
  `idx_enrollments_course (course_id, status)`; `nv_lesson_progress`:
  `uq_lesson_progress_user_lesson`, `idx_lesson_progress_user_course`,
  `idx_lesson_progress_user_updated` (`010_student_learning.sql:26-28,50-52`).
- `nv_course_reviews`: `idx_reviews_course_status (course_id, status, created_at)`
  (`015_academy_growth.sql:20-21`) — matches the review listing query.
- No missing foreign-key index was observed.

---

## 14. Known limitations and risks

### 14.1 Blocking: MySQL 8 vs MariaDB

`012_orders_payments.sql:25-26` and `018_commerce_subscriptions.sql:23-25,113-118,129-134`
use `ADD COLUMN/KEY/UNIQUE KEY IF NOT EXISTS`, which
**MariaDB supports and MySQL does not**. (Migration `023_lesson_media_key.sql:12-13` is a
plain `ADD COLUMN` and is not affected.) On a MySQL 8 host the migration runner stops at
the first such statement (`bin/migrate.php:164-177`) and the install/upgrade is incomplete
— there is no fallback. Either choose a MariaDB plan, or plan a code change to those
migrations before moving (out of scope for this audit).

### 14.2 Blocking user-facing flow until configured: mail delivery

Password reset cannot deliver its link with the default `log` driver (§8). The `smtp`
driver now exists in `Mailer`, but it needs real credentials in `config.local.php` and
outbound port access on the host; until both are verified, every "forgot password" on the
host is a silent no-op for the user. Never commit SMTP credentials or print them in logs.

### 14.3 Google sign-in depends on cURL + outbound HTTPS + exact redirect URI

`GoogleOAuth.php:379-413`, `config.php:114-124`. Missing cURL ⇒ the button fails safely;
missing/mismatched redirect URI ⇒ Google rejects the callback. TLS certificate validation
of `accounts.google.com` / `oauth2.googleapis.com` must work from the host.

### 14.4 No ffmpeg ⇒ no WebM

WebM conversion and video-duration probing silently degrade; MP4/YouTube playback keeps
working (`CourseMedia.php:487-497`, `MediaTool.php:112-121`). Per-file `state`/`error_message`
records `ffmpeg_unavailable`.

### 14.5 GD without WebP ⇒ image uploads fail

`CourseMedia.php:354-355` returns `webp_unavailable`. Because covers and lesson images are
*always* re-encoded to WebP, a host whose GD lacks WebP makes the admin media pipeline
unusable even though the installer calls `gd` "optional" (`install.php:67-72`).

### 14.6 Sessions are file-based and serialise per session

The app never changes `session.save_path` and never calls `session_write_close()`
(searches: only `bin/host-audit.php:106` reports the path). Concurrent AJAX calls from one
browser (dashboards, player progress, admin panels) therefore serialise behind the session
file lock. This is a scaling limit rather than a defect at current size; on a busy host,
the GC/absolute lifetime of 12 h (`bootstrap.php:121-125`, `config.php:49-50`) keeps many
session files alive on the host's `session.save_path` quota.

### 14.7 `uploads.*` config vs code

- `uploads.max_file_mb` (`config.php:72`) has **no reader** in `app/`.
  Assignment uploads are limited per assignment by `nv_assignments.max_file_mb` when set
  (Phase 24 policy, migration 026); otherwise `SubmissionMedia` falls back to
  `uploads.max_submission_mb` with a default of 20 MB (`SubmissionMedia.php`). That key is
  **absent** from `config.php`, so it can only be overridden in `config.local.php`; editing
  `max_file_mb` does not change assignment limits.
- Media library capacity is capped at 500 items server-side
  (`MediaLibrary.php:24,48,95`), after which uploads are refused.

### 14.8 Single locale

Arabic only (`config.php:38-43`; `Lang::load()` hardcodes `lang/ar.php`,
`app/Core/Lang.php:20-27`). English URLs redirect to Arabic (`index.php:36-45`). Any
"bilingual" expectation is not implemented.

### 14.9 Operational notes

- `install.php` must be deleted after install, otherwise it stays reachable (it refuses to
  run when installed, `install.php:21`, but it is still attack surface).
- `app/bin/config/database/lang/storage/tests` protection depends entirely on `.htaccess`
  (§6). A host that ignores `.htaccess` exposes source code.
- `nv_activity_log` is append-only with **no prune path anywhere** (insert at
  `AdminAudit::record()`; no `DELETE`/`TRUNCATE` in the codebase). It is read by the
  admin audit screen (`/admin/activity-log`). Expect monotonic growth; plan an
  archive/retention job at the DB level.
- Logs are one file per day, never rotated or deleted (`Logger.php:66-70`,
  `Mailer.php:57-61`). A shared-host inode/quota limit will eventually bite; delete old
  `storage/logs/app-*.log` periodically.
- Backups: there is **no** in-app backup/restore feature despite mentions in planning
  documents (`ARCHITECTURE.md:291,304,346` — planned in Phase 7, not implemented); `storage/backups` is only checked for writability
  (`Diagnostics.php:221`). Backups are the operator's job (§9).
- CSV export exists only for the Phase 22 course student list/dashboard
  (`CourseStudentsController::csv`, `text/csv; charset=UTF-8` with BOM, built in memory with
  manual quoting rather than `fputcsv`, capped at 20,000 rows). There is no generic/other
  CSV or Excel export, so do not promise those in a hosting hand-over.
- Code Lab: PHP execution is deliberately disabled (`bin/host-audit.php:122-126`); the SQL
  playground requires a second database via `db.lab_name` (`config.php:32-35`), which most
  cheap shared plans will not allow. Treat both as off by default.

---

## 15. Not verified — needs verification on the target host

1. **That the site currently runs on InfinityFree.** No repository evidence (§1). Also
   unverified: the provider's PHP version, extension set, MariaDB version, cron support,
   and whether its file manager/cron limits affect the media tree.
2. **That the target PHP version is within 8.0–8.3**, 64-bit, and that `pdo_mysql`,
   `mbstring`, `json`, `openssl`, `session`, `fileinfo`, **`gd` with WebP**, `curl` are all
   enabled. Verify with `php -m`, `php -r "var_dump(function_exists('imagewebp'));"`, or
   `php bin/host-audit.php`.
3. **That `.htaccess` is honoured** (`AllowOverride`, `mod_rewrite`, `Options`,
   `Require all denied`). Test by requesting `/app/core/Database.php` and a pretty URL.
   If the host runs LiteSpeed/CGI/PHP-FPM, confirm `Options -Indexes -ExecCGI` and
   `php_flag engine off` do not raise a 500.
4. **That the database engine is MariaDB ≥ 10.2 (not MySQL 8).** This is the single
   highest-risk item (§14.1). Check in the panel or with
   `SELECT VERSION();` before uploading anything.
5. **That the database default charset/collation is utf8mb4** and that the import preserved
   Arabic content (grep a known Arabic title after import).
6. **Actual `upload_max_filesize` / `post_max_size` / `memory_limit` /
   `max_execution_time` on the plan.** The minimums in §3 are derived from code; the host
   may be lower, and shared hosts often cap these in `.user.ini`/panel only.
7. **Whether `exec()` is available** (WebM conversion, video duration). If disabled,
   `MediaTool::canExec()` returns false and conversion is skipped — confirm the behaviour
   is acceptable.
8. **Whether `storage/private/uploads` fits in the plan's disk quota** (local `storage/` is
   913 MB before media migration; video files dominate).
9. **Whether TLS is terminated at a proxy/CDN in front of the app.** If so, `isHttps()`
   needs `security.trusted_proxies` filled, otherwise cookies are not `Secure` and HSTS is
   not sent (§7, item 3). The correct proxy ranges are host-specific and unverified.
10. **Session storage behaviour on the plan** (`session.save_path` writability, quotas,
    whether sessions are shared across PHP workers).
11. **Mail delivery on the host** — the `smtp` driver exists (§8) but needs real
    credentials and outbound SMTP access; with the default `log` driver nothing is sent.
12. **Google OAuth end-to-end** on the new domain (redirect URI registration, outbound
    TLS, cURL). Not tested; credentials are absent from the repository by design.
13. **Subdomain vs subfolder choice and its effect on `robots.txt`/`sitemap.xml`/canonical
    URLs** — code supports both (`Request::basePath()`), but the host's document-root
    mapping is host-specific.
14. **Whether the host provides phpMyAdmin import large enough for the dump**, or whether
    a console `mysql < dump.sql` / SSH is needed.
15. **Cron availability** — not needed by the code, but recommended for backups (§9);
    verify the panel offers it.
16. **ffmpeg binary path** on the host (`media.ffmpeg`), including `open_basedir`
    visibility if enabled.

---

## 16. Phase 24 production readiness and staging drill

### 16.1 Configuration and secrets
- Non-secret defaults live in `config/config.php` (version `0.8.0`, `app.env=local`,
  `mail.driver=log`, empty mail credentials, placeholders only).
- Real values belong only in the git-ignored `config/config.local.php` on the server:
  `app.env=production`, `app.debug=false`, `app.url`, `app.key`, `db.*`, optional `mail.*`
  SMTP credentials, `google.client_*`, payment provider credentials, `db.lab_name`.
- `tests/phase24-services.php` asserts the mail `log` driver never writes message bodies,
  `mock` is refused outside testing and SMTP rejects invalid configuration without
  leaking secrets.

### 16.2 Backup and restore drill (executed on the test environment)
- `tests/phase24-backup-restore.php` runs the documented procedure against the isolated
  `novavix_academy_test` database only:
  1. `mysqldump --single-transaction --routines --add-drop-table --default-character-set=utf8mb4`
     into a temporary file outside the web root (temporary credentials file chmod 0600,
     deleted afterwards).
  2. Restore into a fresh scratch database (`novavix_academy_restore_test`).
  3. Compare table list, per-table row counts and `CHECKSUM TABLE` for all 62 tables.
  4. Verify `nv_schema_migrations` contains all 26 migrations, `brand.name` setting and an
     Arabic marker string round-trip byte-for-byte.
  5. Drop the scratch database, remove the marker rows and delete temporary files.
- Result: **17 passed, 0 failed** (MariaDB 10.4.32, 62 tables, 9986 rows, ~3.35s).
- The same commands are used for production backups (§9/§11); the runtime database was
  not dumped, modified or migrated during this drill.

### 16.3 Migrations status
- `novavix_academy_test`: 26/26 migrations applied (batch 21, including
  `026_assignment_policy`).
- Runtime `novavix_academy`: remains **25/25** (`025_quizzes`). Migration 026 is additive
  (`allowed_types`, `max_file_mb`, `allow_resubmission` on `nv_assignments`) and the code
  checks the columns before using them, so the runtime continues to work unchanged.
- Applying 026 to runtime requires a separate explicit approval, a fresh backup and a
  restore verification exactly as in §11.6/§16.2.

### 16.4 InfinityFree / free shared hosting caveats
- No Laravel, Composer, Node.js/npm or build step is required at runtime; upload changed
  runtime files only over FTP/SFTP.
- Free plans often block outbound SMTP ports, `exec()`/ffmpeg and SSH/cron; the app works
  without mail delivery (SMTP is opt-in) and without WebM conversion, but verify these
  limits before promising them to users.
- MariaDB 10.x is required (see §14.1); check `SELECT VERSION();` first.
- Real staging verification on the target host (HTTPS, database import, permissions and
  SMTP/Google/payment configuration) is still pending and is not claimed here.

---

## Appendix A — file map used in this audit

| Area | Files |
|---|---|
| Entry point / routing | `index.php`, `app/routes.php`, `app/Core/Router.php`, `app/Core/Request.php`, `app/bootstrap.php`, `app/helpers.php` |
| Configuration | `config/config.php`, `config/config.local.php` (git-ignored), `config/config.test.php`, `config/.htaccess`, `.gitignore` |
| Install / migrate / audit | `install.php`, `install.lock`, `bin/migrate.php`, `bin/create-admin.php`, `bin/host-audit.php`, `app/Core/RuntimeGuard.php` |
| Database | `app/Core/Database.php`, `database/migrations/*.sql` (26 files), `database/seeds/settings.php` |
| Media pipeline | `app/Services/CourseMedia.php`, `MediaLibrary.php`, `SubmissionMedia.php`, `PaymentProofStorage.php`, `ChunkedUpload.php`, `MediaTool.php`, `app/Controllers/CourseMediaController.php`, `app/Core/Response.php` |
| Mail / logging | `app/Services/Mailer.php`, `app/Services/PasswordReset.php`, `app/Core/Logger.php` |
| Health | `app/Services/Diagnostics.php`, `app/Controllers/DevController.php` |
| Web-server rules | `.htaccess`, `uploads/.htaccess`, `storage/.htaccess`, `config/.htaccess` |
| Project docs consulted | `ARCHITECTURE.md` (§2, §12, §16), `CHANGELOG.md`, `PROJECT_STATUS.md`, `PHASE21_PROGRESS.md` |
