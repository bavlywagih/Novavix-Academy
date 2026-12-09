# Changelog

All notable changes to Novavix Academy. The project version is `0.5.0`.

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
