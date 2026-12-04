<?php

declare(strict_types=1);

if (!function_exists('nv_logo_mark')) {
    /**
     * Inline gradient logo mark (unique gradient id per instance).
     */
    function nv_logo_mark(int $size = 38, string $class = ''): string
    {
        static $counter = 0;
        $id = 'nvLogograd' . (++$counter);
        $classes = trim('nv-mark ' . $class);

        return '<svg class="' . e($classes) . '" width="' . $size . '" height="' . $size . '" '
            . 'viewBox="0 0 40 40" fill="none" aria-hidden="true" focusable="false">'
            . '<defs><linearGradient id="' . $id . '" x1="5" y1="5" x2="35" y2="35" gradientUnits="userSpaceOnUse">'
            . '<stop offset="0" stop-color="#8B5CF6"/><stop offset="1" stop-color="#22D3EE"/>'
            . '</linearGradient></defs>'
            . '<rect x="1.25" y="1.25" width="37.5" height="37.5" rx="11" fill="#7C5CFF" fill-opacity="0.12" '
            . 'stroke="url(#' . $id . ')" stroke-opacity="0.55" stroke-width="1.5"/>'
            . '<path d="M12.5 28.5V11.5l15 17v-17" stroke="url(#' . $id . ')" stroke-width="3.1" '
            . 'stroke-linecap="round" stroke-linejoin="round"/>'
            . '<circle cx="27.5" cy="11.5" r="2.5" fill="#22D3EE"/>'
            . '</svg>';
    }
}

if (!function_exists('nv_brand_lockup')) {
    /**
     * Mark + wordmark. The wordmark stays Latin in both locales (brand name).
     */
    function nv_brand_lockup(bool $linked = true, bool $compact = false): string
    {
        $mark = nv_logo_mark($compact ? 32 : 38);

        $text = '<span class="brand-text" lang="en" dir="ltr">'
            . '<span class="brand-word">NOVAVIX</span>'
            . '<span class="brand-sub">ACADEMY</span>'
            . '</span>';

        $inner = '<span class="brand-inner' . ($compact ? ' brand-compact' : '') . '">' . $mark . $text . '</span>';

        if ($linked) {
            return '<a class="brand-link" href="' . e(url()) . '" aria-label="Novavix Academy">' . $inner . '</a>';
        }

        return '<span class="brand-link">' . $inner . '</span>';
    }
}
