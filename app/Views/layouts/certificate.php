<?php

declare(strict_types=1);

/**
 * Standalone certificate layout. It intentionally does not load the site
 * header, footer, Bootstrap or the theme script: the sheet must keep its
 * official colours in print and in the browser's dark mode.
 *
 * @var string $content
 * @var array<string, mixed> $seo
 * @var string $backUrl
 * @var bool $printMode
 */

$title    = (string) ($seo['title'] ?? __('certificate.sheet.title'));
$backUrl  = (string) ($backUrl ?? '');
$printMode = (bool) ($printMode ?? false);
?>
<!doctype html>
<html lang="<?= e(locale()) ?>" dir="<?= e(text_dir()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?></title>
    <meta name="robots" content="noindex, nofollow">
    <meta name="color-scheme" content="dark">
    <link rel="icon" type="image/svg+xml" href="<?= e(base_url()) ?>/assets/img/favicon.svg">
    <link rel="preload" href="<?= e(base_url()) ?>/assets/fonts/rubik-arabic.woff2" as="font"
          type="font/woff2" crossorigin>
    <link rel="stylesheet" href="<?= e(asset('assets/css/fonts.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('assets/css/certificate.css')) ?>">
</head>
<body class="certificate-page"<?= $printMode ? ' data-auto-print="1"' : '' ?>>
    <div class="certificate-toolbar">
        <div class="certificate-toolbar-inner">
            <?php if ($backUrl !== ''): ?>
                <a class="certificate-tool" href="<?= e($backUrl) ?>">
                    <span aria-hidden="true">&larr;</span>
                    <?= e(__('certificate.view.back')) ?>
                </a>
            <?php endif; ?>

            <div class="certificate-toolbar-actions">
                <div class="certificate-locale" role="group" aria-label="<?= e(__('common.language')) ?>">
                    <?php foreach (App\Core\Locale::supported() as $code => $info): ?>
                        <a class="certificate-lang<?= $code === locale() ? ' is-active' : '' ?>"
                           href="<?= e(switch_locale_url((string) $code)) ?>"
                           hreflang="<?= e((string) $code) ?>"
                           lang="<?= e((string) $code) ?>">
                            <?= e((string) $info['short']) ?>
                        </a>
                    <?php endforeach; ?>
                </div>

                <button class="certificate-print" type="button" data-certificate-print>
                    <?= e(__('certificate.view.print')) ?>
                </button>
            </div>
        </div>
    </div>

    <main id="main">
        <?= $content ?>
    </main>

    <p class="certificate-hint"><?= e(__('certificate.view.print_hint')) ?></p>

    <script src="<?= e(asset('assets/js/certificates.js')) ?>"></script>
</body>
</html>
