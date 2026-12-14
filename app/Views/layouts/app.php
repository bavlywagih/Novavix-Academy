<?php

declare(strict_types=1);

/**
 * Base layout.
 *
 * @var string $content
 * @var array<string, mixed> $seo
 * @var string $bodyClass
 */

$seo        = $seo ?? [];
$title      = (string) ($seo['title'] ?? \App\Services\Seo::defaultTitle());
$description = (string) ($seo['description'] ?? \App\Services\Seo::defaultDescription());
$canonical  = (string) ($seo['canonical'] ?? page_url());
$robots     = (string) ($seo['robots'] ?? 'index,follow');
$bodyClass  = (string) ($bodyClass ?? '');
$brandName  = \App\Services\Seo::brand();
$ogType     = (string) ($seo['type'] ?? 'website');
$ogImage    = \App\Services\Seo::normalizeImage((string) ($seo['image'] ?? \App\Services\Seo::defaultOgImage()));
$jsonLd     = [];
if (isset($seo['jsonld']) && is_array($seo['jsonld'])) {
    $jsonLd = $seo['jsonld'];
} elseif (isset($seo['jsonld']) && is_string($seo['jsonld']) && $seo['jsonld'] !== '') {
    $jsonLd = [$seo['jsonld']];
}
$bootstrap  = 'assets/vendor/bootstrap/bootstrap.rtl.min.css';
$nvTheme    = \App\Services\ThemeManager::current();
$nvThemeKey = (string) ($nvTheme['key'] ?? 'base');
?>
<!doctype html>
<html lang="<?= e(locale()) ?>" dir="<?= e(text_dir()) ?>" data-bs-theme="dark"
      data-nv-theme="<?= e($nvThemeKey) ?>"
      data-nv-theme-source="<?= e((string) ($nvTheme['source'] ?? 'default')) ?>"<?= !empty($nvTheme['preview']) ? ' data-nv-theme-preview="1"' : '' ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?></title>
    <meta name="description" content="<?= e($description) ?>">
    <meta name="robots" content="<?= e($robots) ?>">
    <link rel="canonical" href="<?= e($canonical) ?>">

    <meta property="og:type" content="<?= e($ogType) ?>">
    <meta property="og:site_name" content="<?= e($brandName) ?>">
    <meta property="og:title" content="<?= e($title) ?>">
    <meta property="og:description" content="<?= e($description) ?>">
    <meta property="og:url" content="<?= e($canonical) ?>">
    <meta property="og:locale" content="ar_AR">
    <?php if ($ogImage !== ''): ?>
        <meta property="og:image" content="<?= e($ogImage) ?>">
    <?php endif; ?>
    <meta name="twitter:card" content="<?= $ogImage !== '' ? 'summary_large_image' : 'summary' ?>">
    <meta name="twitter:title" content="<?= e($title) ?>">
    <meta name="twitter:description" content="<?= e($description) ?>">
    <?php if ($ogImage !== ''): ?>
        <meta name="twitter:image" content="<?= e($ogImage) ?>">
    <?php endif; ?>
    <?php foreach ($jsonLd as $schema): ?>
        <?php if (is_array($schema) && $schema !== []): ?>
    <script type="application/ld+json" nonce="<?= e(csp_nonce()) ?>"><?= json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
        <?php endif; ?>
    <?php endforeach; ?>

    <meta name="theme-color" content="#060912">
    <meta name="color-scheme" content="dark light">

    <script nonce="<?= e(csp_nonce()) ?>">
        (function () {
            var root = document.documentElement;
            try {
                var query = new URLSearchParams(window.location.search).get('theme');
                var stored = null;
                try { stored = localStorage.getItem('nv-theme'); } catch (e) {}
                var theme = (query === 'light' || query === 'dark') ? query : stored;
                if (theme !== 'light' && theme !== 'dark') { theme = 'dark'; }
                root.setAttribute('data-bs-theme', theme);
                root.style.colorScheme = theme;
                try {
                    if (localStorage.getItem('nv-newyear2027') === 'off') {
                        root.setAttribute('data-nv-ny', 'off');
                    }
                } catch (e2) {}
            } catch (e) {
                root.setAttribute('data-bs-theme', 'dark');
            }
        })();
    </script>

    <link rel="icon" type="image/svg+xml" href="<?= e(base_url()) ?>/assets/img/favicon.svg">
    <link rel="preload" href="<?= e(base_url()) ?>/assets/fonts/rubik-arabic.woff2" as="font"
          type="font/woff2" crossorigin>

    <link rel="stylesheet" href="<?= e(asset('assets/css/fonts.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset($bootstrap)) ?>">
    <link rel="stylesheet" href="<?= e(asset('assets/css/app.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('assets/css/phase14.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('assets/css/quizzes.css')) ?>">
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-home ') !== false): ?>
        <link rel="stylesheet" href="<?= e(asset('assets/css/home.css')) ?>">
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-course-player ') !== false): ?>
        <link rel="stylesheet" href="<?= e(asset('assets/css/course-player.css')) ?>">
        <link rel="stylesheet" href="<?= e(asset('assets/css/player-experience.css')) ?>">
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-admin-course-content ') !== false || strpos(' ' . $bodyClass . ' ', ' page-admin-assignments ') !== false): ?>
        <link rel="stylesheet" href="<?= e(asset('assets/vendor/trumbowyg/ui/trumbowyg.min.css')) ?>">
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-admin-course-content ') !== false): ?>
        <link rel="stylesheet" href="<?= e(asset('assets/css/course-builder.css')) ?>">
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-code-lab ') !== false): ?>
        <link rel="stylesheet" href="<?= e(asset('assets/vendor/codemirror/codemirror.min.css')) ?>">
        <link rel="stylesheet" href="<?= e(asset('assets/vendor/codemirror/addon/dialog/dialog.min.css')) ?>">
        <link rel="stylesheet" href="<?= e(asset('assets/vendor/codemirror/addon/fold/foldgutter.min.css')) ?>">
        <link rel="stylesheet" href="<?= e(asset('assets/css/code-lab.css')) ?>">
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-course-student') !== false): ?>
        <link rel="stylesheet" href="<?= e(asset('assets/css/course-students.css')) ?>">
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-admin-assignments ') !== false
        || strpos(' ' . $bodyClass . ' ', ' page-student-assignments ') !== false
        || strpos(' ' . $bodyClass . ' ', ' page-course-player ') !== false): ?>
        <link rel="stylesheet" href="<?= e(asset('assets/css/assignments.css')) ?>">
    <?php endif; ?>
    <!-- Loaded last on purpose: every rule in this file is a phone-ergonomics
         override (touch targets, minimum control heights) that has to beat the
         page-specific stylesheets above, which are linked conditionally. -->
    <link rel="stylesheet" href="<?= e(asset('assets/css/phase21.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('assets/css/phase24.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('assets/css/phase27.css')) ?>">
    <?php if ((string) ($nvTheme['css_url'] ?? '') !== ''): ?>
        <link rel="stylesheet" id="nv-theme-css" href="<?= e((string) $nvTheme['css_url']) ?>">
    <?php endif; ?>
</head>
<body class="<?= e($bodyClass) ?>">
    <a class="skip-link" href="#main"><?= e(__('common.skip')) ?></a>

    <?php require __DIR__ . '/../partials/header.php'; ?>

    <?php if (!empty($nvTheme['preview'])): ?>
        <div class="nv-theme-preview-bar" role="status">
            <span><?= e(__('theme2027.preview_bar', ['title' => (string) ($nvTheme['title'] ?? $nvThemeKey)])) ?></span>
            <a href="<?= e(url('') . '?theme_preview=off') ?>"><?= e(__('theme2027.preview_exit')) ?></a>
        </div>
    <?php endif; ?>

    <?php $flash = flash_get(); ?>
    <?php if ($flash !== null): ?>
        <div class="nv-container flash-wrap">
            <div class="alert-nv <?= e($flash['type'] === 'error' ? 'error' : 'ok') ?>" role="status">
                <?= icon($flash['type'] === 'error' ? 'shield' : 'check') ?>
                <span><?= e(__($flash['key'], $flash['replace'])) ?></span>
            </div>
        </div>
    <?php endif; ?>

    <main id="main">
        <?= $content ?>
    </main>

    <?php require __DIR__ . '/../partials/footer.php'; ?>

    <script src="<?= e(asset('assets/vendor/jquery.min.js')) ?>"></script>
    <script src="<?= e(asset('assets/vendor/bootstrap/bootstrap.bundle.min.js')) ?>"></script>
    <script src="<?= e(asset('assets/js/app.js')) ?>"></script>
    <script src="<?= e(asset('assets/js/phase14.js')) ?>"></script>
    <?php if ((string) ($nvTheme['js_url'] ?? '') !== ''): ?>
        <script src="<?= e((string) $nvTheme['js_url']) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-quizzes ') !== false): ?>
        <script src="<?= e(asset('assets/js/quizzes.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-course-student') !== false): ?>
        <script src="<?= e(asset('assets/js/course-students.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-student-notifications ') !== false): ?>
        <script src="<?= e(asset('assets/js/notifications.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-admin-users ') !== false): ?>
        <script src="<?= e(asset('assets/js/admin-users.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-admin-courses ') !== false): ?>
        <script src="<?= e(asset('assets/js/admin-courses.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-admin-paths ') !== false): ?>
        <script src="<?= e(asset('assets/js/admin-paths.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-admin-path-courses ') !== false): ?>
        <script src="<?= e(asset('assets/js/admin-path-courses.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-admin-categories ') !== false): ?>
        <script src="<?= e(asset('assets/js/admin-categories.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-admin-course-content ') !== false || strpos(' ' . $bodyClass . ' ', ' page-admin-assignments ') !== false): ?>
        <script src="<?= e(asset('assets/vendor/trumbowyg/trumbowyg.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/trumbowyg/plugins/table/trumbowyg.table.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/trumbowyg/plugins/preformatted/trumbowyg.preformatted.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/trumbowyg/langs/ar.min.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-admin-course-content ') !== false): ?>
        <script src="<?= e(asset('assets/js/admin-course-content.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-admin-certificates ') !== false): ?>
        <script src="<?= e(asset('assets/js/admin-certificates.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-admin-orders ') !== false): ?>
        <script src="<?= e(asset('assets/js/admin-orders.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-admin-payment-methods ') !== false): ?>
        <script src="<?= e(asset('assets/js/admin-payment-methods.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-admin-coupons ') !== false): ?>
        <script src="<?= e(asset('assets/js/admin-coupons.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-student-checkout ') !== false
        || strpos(' ' . $bodyClass . ' ', ' page-student-orders ') !== false
        || strpos(' ' . $bodyClass . ' ', ' page-student-order ') !== false): ?>
        <script src="<?= e(asset('assets/js/student-orders.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-student-order ') !== false): ?>
        <script src="<?= e(asset('assets/js/invoice-png.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-courses ') !== false): ?>
        <script src="<?= e(asset('assets/js/courses-catalog.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-paths ') !== false): ?>
        <script src="<?= e(asset('assets/js/paths-catalog.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-attendance ') !== false): ?>
        <script src="<?= e(asset('assets/js/attendance.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-student ') !== false): ?>
        <script src="<?= e(asset('assets/js/student.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-student-courses ') !== false): ?>
        <script src="<?= e(asset('assets/js/student-courses.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-course-player ') !== false): ?>
        <script src="<?= e(asset('assets/js/lesson-player.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-admin-assignments ') !== false
        || strpos(' ' . $bodyClass . ' ', ' page-student-assignments ') !== false
        || strpos(' ' . $bodyClass . ' ', ' page-course-player ') !== false): ?>
        <script src="<?= e(asset('assets/js/assignments.js')) ?>"></script>
    <?php endif; ?>
    <?php if (strpos(' ' . $bodyClass . ' ', ' page-code-lab ') !== false): ?>
        <script src="<?= e(asset('assets/vendor/codemirror/codemirror.min.js')) ?>"></script>        <script src="<?= e(asset('assets/vendor/codemirror/mode/xml/xml.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/mode/javascript/javascript.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/mode/css/css.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/mode/htmlmixed/htmlmixed.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/mode/php/php.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/mode/sql/sql.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/mode/python/python.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/mode/clike/clike.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/mode/markdown/markdown.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/addon/search/searchcursor.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/addon/search/search.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/addon/dialog/dialog.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/addon/fold/foldcode.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/addon/fold/foldgutter.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/addon/fold/brace-fold.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/addon/fold/xml-fold.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/addon/fold/comment-fold.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/addon/fold/indent-fold.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/addon/edit/matchbrackets.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/addon/edit/closebrackets.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/vendor/codemirror/addon/selection/active-line.min.js')) ?>"></script>
        <script src="<?= e(asset('assets/js/code-lab.js')) ?>"></script>
    <?php endif; // page-code-lab ?>
</body>
</html>
