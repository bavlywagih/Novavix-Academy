# Changelog

All notable changes to Novavix Academy. The project version is `0.9.0`.

## [0.9.0] - 2026-12-14

### Added

- **Phase 27 — Advanced learning experience**: assignments cards/modal/tasks/ZIP submission/snapshots and instructor correction workflow with task-linked notes and correction history; Code Lab assignment mode, live preview fixes, mobile symbol toolbar and project ZIP export; external isolated PHP runner adapter/settings (execution stays UNAVAILABLE/NOT PASS without a tested sandbox); manual lesson attendance roster, student log and staff reports; invoice PNG export; staged learning paths with timeline and progress; admin theme manager (base + `newyear2027` festive theme, Cairo scheduling, previews) and homepage section reorder.
- Migration `030_phase27.sql` applied to `novavix_academy_test` only. Runtime `novavix_academy` remains untouched at 26 migrations and awaits separate approval.
- Verification: `tests/phase27.php` service checks and `tests/phase27-e2e.js` real-browser E2E (65 pass / 0 failed / 1 honest NOT PASS for unavailable PHP sandbox execution, 33 screenshots).

### Changed

- Application version bumped `0.8.0` → `0.9.0`; version assertion in `tests/phase9-ui.js` updated.
- Phase 27 new surfaces now use the real `--nv-*` theme tokens and `[data-bs-theme="dark"]` selectors so attendance, learning path, theme manager and PHP runner cards are readable in dark and light themes.

## [0.8.0] - 2026-12-14

### Added

- **Technical SEO and metadata (Phase 25.3)**: `Seo` service and `AdminSeoController`; editable global defaults and per-course SEO overrides (title, description, canonical, robots, Open Graph image), noindex meta + `X-Robots-Tag` headers for private/admin/account pages, dynamic `/robots.txt` (including `/*/verify/` disallow) and `/sitemap.xml`, JSON-LD for Organization, WebSite/SearchAction, BreadcrumbList, Course and real Person/Article data without fake ratings/reviews, plus verify-flow and public catalog SEO improvements.
- **Code Lab upgrades (Phase 25.4)**: local CodeMirror modes/addons for HTML/CSS/JS/PHP/SQL/Python/Markdown, search/addons/active-line/bracket closing, autosave and immediate save (`Ctrl+S`), run shortcut (`Ctrl+Enter`), undo/redo, mobile layout polish, SQL training isolation/reset, and an external PHP runner adapter (`CodeLabPhp`) that is disabled by default (`code_lab.php_runner_url/token = null`); with no sandbox configured PHP stays editing/save-only with an explicit Arabic unavailable message and the execute endpoint returns 503.
- **Real Excel exports (Phase 25.5)**: `XlsxWriter` generates genuine OOXML `.xlsx` workbooks (zip + XML parts, no PhpSpreadsheet/Composer) with a unified RTL design: title, Novavix Academy, report/course, timestamp, filters, styled header, borders, zebra rows, status colors, wrapped widths, number/percent formats, frozen header, AutoFilter and print setup. Course student export includes name, email, phone when allowed, enrollment date/status, progress %, completed/total lessons, quiz scores, assignment status and final result; CSV fallback remains real `.csv`.
- **Assignments workspace and course integration (Phase 25.6, migrations `027`, `029`)**: assignment resources, lesson-linked assignment block inside the course player, due-date presets/timezones, text/file/link submissions, late policy, attempts, resubmission, instructor/admin review with feedback and grades, student status summaries, optional assignments and per-student exemptions.
- **Assessment policy and certificate eligibility (Phase 25.8, migrations `028`, `029`)**: per-course configurable weights (default 40/30/30, validated sum), assignment average policies (including ungraded handling), resubmission scoring (best/latest), optional/exempted handling, six certificate eligibility checks with snapshot stored on issuance, student breakdown view, and admin/instructor permission-aware visibility.
- **Audit and verification**: `tests/phase25-security.php` tokenizer/route/secret audit, `tests/phase25-ui-audit.js` real browser audit across guest/student/instructor/admin pages at 360/390/430/768/1280 in light/dark, `tests/phase25-web-vitals.js` LCP/CLS/TTFB checks, `tests/phase25-code-lab-ui.js`, `tests/phase25-assessment-ui.js`, `tests/phase25-runtime-026-drill.php` guarded runtime migration drill.

### Changed

- Application version bumped `0.7.0` → `0.8.0`; docs/version assertions updated (`README.md`, `ARCHITECTURE.md`, `PROJECT_STATUS.md`, `CHANGELOG.md`, `docs/HOSTING_DEPLOYMENT.md`, `docs/PROJECT_COMPLETION_ROADMAP.md`, `tests/phase9-ui.js`).
- `phase19-arabic-only.php` now ignores JSON-LD schema property names (e.g. `inLanguage`) while keeping strict visible-UI Arabic-only checks.
- Assignment/course player, student assignments, admin assignments, certificates and course-students views/controllers/JS/CSS upgraded with responsive states and admin-driven copy; `lang/ar.php` extended for all new strings.

### Database

- New migrations `027_assignment_workspace.sql`, `028_assessment_policy.sql`, `029_assignment_optional_exempt.sql` applied to `novavix_academy_test` only (29/29, batch 23, 65 tables).
- `026_assignment_policy.sql` applied to runtime `novavix_academy` with explicit approval after a verified backup/restore drill (`novavix_academy_20261214_152243_pre026.sql`), leaving runtime at 26/26 (batch 20, 62 tables). **027–029 are NOT applied to runtime** and await separate explicit approval; code checks schema presence before using them.

### Tests

- New Phase 25 suites passing on test DB/local server/browser: `phase25-seo.php` (9), `http-seo.php` (5), `phase25-code-lab-ui.js` (28), `phase25-ui-audit.js` (131), `phase25-web-vitals.js` (63), `phase25-security.php` (8), `phase25-xlsx-export.php` (7), `phase25-assessment-policy.php` (11), `phase25-assignment-exemptions.php` (5), `phase25-assignments.php` (17), `http-phase25-assessment.php` (6), `http-phase25-assignments.php` (9), `phase25-assessment-ui.js` (4).
- Regression suites re-run and passing including `code-lab.php` (26), `code-lab-missing-schema.php` (19), `http-code-lab.php` (16), `code-lab-ui.js` (46), `phase23-code-lab-ui.js` (47), `phase24-ui.js` (43), `http-route-smoke.php` (5), `http-phase22-students.php` (9), `runtime-parity.php` (4), `phase19-arabic-only.php` (9), `phase9-ui.js` (63). See `PHASE25_REPORT.md` for full counts and gaps.

### Notes

- No Laravel, Composer, Node.js/npm or build step was added; Node.js is only the existing optional browser-test harness.
- No `eval()`, `shell_exec`, `exec`, `proc_open` execution of student code; Code Lab PHP runner defaults to disabled.
- No public deploy, DNS change, payment gateway change or real credential added.

## [0.7.0] - 2026-12-14

### Added

- **Learning experience (Phase 24)**: enriched student dashboard (in-progress/completed courses, next lesson, remaining lessons, pending work, upcoming quizzes, recent results, certificates, important notifications and latest activities, all computed from the database); real learning activity timeline at `/student/activity` built from progress, watch heartbeats, submissions, quiz attempts, enrollments, certificates, notes and bookmarks with grouped filter chips and pagination; goals update/history routes with weekly target editing.
- **Assignments policy (migration `026_assignment_policy.sql`, test DB only)**: per-assignment allowed file types, per-file size limit and single/multi-attempt resubmission switch; server-side enforcement in `Assignments` and `SubmissionMedia`, policy UI in admin/instructor forms and summaries, hints in the student assignment view.
- **Instructor workspace**: dedicated `/instructor/assignments` list/create/detail/grade/delete controller scoped to owned courses, instructor navigation entry and expanded analytics (metrics, most-viewed lessons, drop-off, pending grading).
- **Educational interaction and certificates**: notification center filters by type/status, mark-all read, per-notification actions and due-soon sync; certificate and quiz service hardening; search grouping (courses, instructors, paths, categories, lessons, questions) with viewer-aware filters and pagination.
- **Admin operations**: `/admin/activity-log` audit viewer with action/actor/date filters and localized action labels backed by `AdminAudit`; new audit events cover assignment policy changes and related admin operations.
- **Production readiness**: `Mailer` drivers `log` (metadata only), `mock` (testing only) and `smtp` (STARTTLS/SSL, AUTH LOGIN, UTF-8 headers, bounded timeout, secret-safe errors); extended non-secret mail configuration keys in `config/config.php`.
- **Verification tooling**: `tests/phase24-services.php`, `tests/http-phase24.php`, `tests/phase24-ui.js` with `tests/phase24-ui-fixture.php`, a real test-environment backup/restore drill `tests/phase24-backup-restore.php`, and a realistic-scale benchmark `tests/phase24-performance.php` (1000 students, 100 courses, 10000 progress rows).

### Changed

- Application version bumped `0.6.0` → `0.7.0`; docs and version assertions updated (`README.md`, `ARCHITECTURE.md`, `PROJECT_STATUS.md`, `docs/HOSTING_DEPLOYMENT.md`, `docs/PROJECT_COMPLETION_ROADMAP.md`, `tests/phase9-ui.js`).
- `docs/HOSTING_DEPLOYMENT.md` mail, activity-log and submission-limit notes updated to match the implemented behavior.

### Database

- Migration `026_assignment_policy.sql` adds three additive columns with safe defaults to `nv_assignments` (`allowed_types`, `max_file_mb`, `allow_resubmission`).
- Applied to `novavix_academy_test` only (26/26 migrations). **Runtime `novavix_academy` remains at 25/25 (`025_quizzes`)** — migration 026 was intentionally not applied to runtime, pending separate explicit approval. Code checks schema columns before using policy fields.

### Tests

- New: `tests/phase24-services.php` (14), `tests/http-phase24.php` (7), `tests/phase24-ui.js` (43 browser checks across 360/390/430/768/1440, light/dark, three roles), `tests/phase24-backup-restore.php` (17), `tests/phase24-performance.php` (19 with median timings and cleanup verification).
- Full CLI, HTTP and browser regression batches re-run on isolated `*_test` databases; all suites passed (see `PHASE24_REPORT.md` for counts).

### Notes

- No Laravel, Composer, Node.js/npm or build step was added; Node.js is used only by the existing optional browser-test harness.
- No public deploy, DNS change, payment setting change or runtime database migration was performed.

## [0.6.0] - 2026-12-14

### Added

- **Quizzes (Phase 23, migration `025_quizzes.sql`)**: instructor/admin quiz management with single-choice, multiple-choice and true/false questions, timed attempts, server-side grading, pass percentage, max attempts, answer hiding, attempt history and owner-scoped results dashboards; student quiz list/detail/start/attempt/result screens with privacy and enrollment gates.
- **Code Lab completion**: duplicate project (unique `- نسخة` names, file copies, ownership enforced), SQL training reset (drops only caller `u{id}_` tables, never other students or academy tables), preview size switching (desktop/tablet/mobile persisted), `X-CSRF-Token` support for empty JSON writes, 44px touch targets on phone layouts.
- **Phase 18–22 feature set** already staged in this release: coupons and commerce admin, coupon preview, purchase requests, certificates eligibility, measured lesson watch progress, instructor ratings, review replies, student goals/achievements/notifications, course student management, homepage redesign, hosting deployment guide, runtime CLI write guard.

### Changed

- Application version bumped `0.5.0` → `0.6.0`; version-dependent docs updated (`README.md`, `ARCHITECTURE.md`, `PROJECT_STATUS.md`, `docs/HOSTING_DEPLOYMENT.md`).
- Code Lab mobile sidebar buttons/file rows now meet the 44px touch target minimum without breaking the 390px layout.
- Homepage browser test now seeds and removes its own published review fixture so it no longer depends on leftover test rows.

### Fixed

- `Quizzes::finalizeAttempt()` now accepts answers keyed by question id (the shape submitted by `StudentQuizzesController`) as well as `q{id}` keys; the HTTP quiz journey caught the real end-to-end grading failure (0/10) and now passes 10/10.
- Phase 18 commerce tests pass when run with the documented `NV_PAYMENTS_MOCK=1` env flag (no code defect; mock provider is intentionally disabled by default).

### Database

- Migration `025_quizzes.sql` applied to `novavix_academy_test` (batch 20) and to runtime `novavix_academy` (batch 19).
- Runtime backup taken outside the web root at `C:/xampp/novavix_backups/novavix_academy_20261214_131146_pre025.sql` (57 tables, 258 rows) and restore-verified into a scratch database before applying. Only 5 new empty quiz tables were added; all 57 pre-existing table row counts unchanged (except `nv_schema_migrations`).

### Tests

- New: `tests/phase23-quizzes.php` (13), `tests/http-phase23-quizzes.php` (9), `tests/phase23-quizzes-ui.js` (64), `tests/phase23-code-lab-ui.js` (47), `tests/phase23-code-lab-fixture.php`, `tests/phase23-quizzes-fixture.php`, `tests/phase22-home-fixture.php`.
- Extended: `tests/code-lab.php` (26), `tests/http-code-lab.php` (16). Full regression batch run on isolated `*_test` databases and local server; all recorded suites passed after fixes.

## [Unreleased] — Phase 21 SP8 runtime-database guard (2026-12-12)

### Added

- `app/Core/RuntimeGuard.php`: command-line writes to a database whose name does not end in `_test` now require an explicit authorisation (`--yes`, `--force`, `--allow-runtime-write`, `NV_ALLOW_RUNTIME_WRITE=1`, a typed `yes` on a TTY, or `NV_RUNTIME_GUARD=0` to switch the guard off). Web requests are deliberately out of scope, and CLI reads are unaffected.
- The guard is wired into the only write funnel in the application (`Database::execute()` and `Database::transaction()`) before the connection is opened, so an accidental CLI write fails instead of landing in production data.
- `bin/migrate.php` prints the exact target (database, host, `app.env`, which config file is active) plus the applied and pending migration list, and gains the documented-but-missing `--status` report mode.
- `tests/runtime-guard.php` (21 checks), including an opt-in prevention probe: `NV_GUARD_PROBE_LIVE=1 php tests/runtime-guard.php` runs an unattended `bin/migrate.php` against the live database and proves it exits non-zero with the live schema byte-identical before and after.

### Changed

- **Deployment commands.** `php bin/migrate.php` on the server now needs `--yes` (or an interactive `yes`); add `--status` first to see what is pending. `php bin/create-admin.php` confirms its target database before asking for anything.
- `ARCHITECTURE.md` §17.6/§17.9 and `PROJECT_STATUS.md` §4.6 document the guard and show `NV_CONFIG_FILE=… php bin/migrate.php` for test-database runs.

### Fixed

- The primary button (`.btn-nv`) gradient's lighter stop moved from `#7c5cff` (4.35:1 white label, below WCAG AA) to `#6f4ff0` (5.18:1; hover 4.88:1). No other component changes.

### Notes

- Migration `024_review_replies.sql` is **applied to the live database** on 2026-12-12 (batch 18) after explicit approval and a verified pre-change dump (`novavix_academy_20261212_204353_pre024.sql`, 56 tables, restore-tested into a scratch database). Row counts of all 56 pre-existing tables were unchanged; the new table starts empty.
- Migrations `019`–`023` were applied to the live database by an unguarded `bin/migrate.php` run during Phase 21 before this fix. The change is additive only (`nv_certificate_exceptions`, `nv_lesson_watch`, `nv_purchase_requests`, `nv_instructor_ratings`, `nv_lesson_progress.media_key`); see `PHASE21_REPORT.md` §3 for the measured impact and the rollback option.

## [Unreleased] — Phase 13 Code Lab (2026-12-09)

### Added

- Student Code Lab at `/code-lab`: projects, files, CodeMirror editor, templates, search/replace, autosave and a split editor/result workspace with mobile tabs.
- Real HTML/CSS/JS preview inside a sandboxed iframe served from `/code-lab/preview` with its own CSP (no network, no forms, no frames, no academy session access).
- SQL playground against a separate training database (`db.lab_name`), with a strict statement parser, per-student table namespacing, row/size limits and sanitized errors.
- Migration `014_code_lab.sql` (`nv_lab_projects`, `nv_lab_files`).
- Student dashboard card and navigation entry for the Code Lab.
- `tests/code-lab.php`, `tests/http-code-lab.php` and `tests/code-lab-ui.js`.

### Fixed

- Student dashboard and `/code-lab` no longer fail with HTTP 500 when migration 014 is not applied: every Code Lab read degrades to an empty/unavailable state, writes answer `503 unavailable`, and the page shows a clear notice instead of a fatal error.
- SQL playground errors strip driver jargon (`SQLSTATE`, `PDOException`) before they reach the browser; only the human-readable cause and the student's own table name remain.
- Every request now carries a tracing id (`X-Request-Id`, log record and 500 page reference) without exposing technical details.

### Notes

- PHP and other server languages are editing/saving only on shared hosting; no execution and no simulated output.
- Migration 014 is not applied automatically at runtime. Create the lab database through the hosting panel, set `db.lab_name` in the server-only `config.local.php`, then apply 014 after a backup.

## [Unreleased] - 2026-12-09

### Added

- Dynamic `/robots.txt` and `/sitemap.xml` for published localized pages.
- Release documentation: current schema map (13 migrations / 29 tables) and a `Known Limitations` section.
- `tests/http-seo.php` covering crawler endpoints, HEAD handling and the PHP build header.

### Fixed

- `HEAD` requests now follow the normal GET route matrix instead of returning 404.
- Lesson document titles no longer repeat the course title when both strings are identical.
- The admin course-builder heading now uses the active locale's course title instead of always showing Arabic.
- The `X-Powered-By` header is removed from application responses.

## [Unreleased] - 2026-12-08

### Added

- Orders, manual payment methods and payment proofs (migration 012).
- Student checkout, proof upload, order history and order detail pages.
- Admin order review, approval, rejection and cancellation with audit timeline.
- Enrollment activation on payment approval, with duplicate and cross-student protection.
- Private proof storage and owner/reviewer-only delivery.
- Student learning module: enrollment, resume position, lesson completion and progress.
- Certificates: issuance on completion, student pages, public verification and admin management.
- Course content blocks (migration 013): rich text, YouTube, uploaded video, image and gallery.
- Content builder UI for sections, lessons, files, blocks, ordering, visibility and preview.
- Trumbowyg rich text editing with per-language panes and server-side sanitization.
- Custom YouTube player bridge with postMessage origin/source validation.
- Video poster support for uploaded videos (content blocks and lesson files), using a lesson image or a generic branded poster.
- Cache-busting per asset file (`?v=<app version>-<file mtime>`).

### Changed

- Lesson player renders ordered content blocks alongside legacy lesson content.
- Course, lesson and media services now expose block-aware data and authorization.
- Asset URLs remain tied to the `0.5.0` application version while busting changed files.
- Outbound YouTube `postMessage` commands target `https://www.youtube-nocookie.com` instead of `*`.

### Fixed

- Horizontal header overflow on medium-width RTL screens.
- Light-theme dialogs rendering with a dark browser canvas.
- Empty lightbox image source being counted as a broken image.
- Low-contrast Trumbowyg toolbar icons in the dark theme.
- Reversed date/time display in the course content header.
- Invalid poster URLs for uploaded videos without thumbnails.

### Security

- CSRF enforcement on all writes, including AJAX endpoints.
- XSS sanitization for rich text on save and update.
- Permission checks for every admin and student write path.
- Private media gating with byte-range support.
- Session version checks for stale administrative sessions.
- No secrets, real student data, proofs or backups are committed.

### Tests

- Added PHP, HTTP and JavaScript suites for student learning, certificates, orders/payments, content blocks, media delivery, permissions, CSRF and XSS.
- Added a route smoke matrix across guest, student and administrator actors.
- Added runtime/schema parity checks and a visual capture harness for local review.

## [0.5.0] - 2026-12-04

- Academy platform foundation through courses, admin management, categories and learning paths.
