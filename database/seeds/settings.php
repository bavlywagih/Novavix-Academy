<?php

declare(strict_types=1);

/**
 * Default settings seeded by the installer. Existing rows are never
 * overwritten, so admin edits survive re-runs.
 *
 * Each row: [key, value, type, group, label]
 */
return [
    ['brand.name', 'Novavix Academy', 'string', 'brand', 'Brand name'],
    ['brand.short', 'Novavix', 'string', 'brand', 'Short brand name'],
    ['brand.tagline', 'Learn. Build. Create.', 'string', 'brand', 'Tagline'],

    ['contact.email', '', 'string', 'contact', 'Public contact email'],
    ['contact.phone', '', 'string', 'contact', 'Public phone number'],
    ['contact.whatsapp', '', 'string', 'contact', 'WhatsApp number'],
    ['contact.address', '', 'string', 'contact', 'Address'],

    ['social.facebook', '', 'string', 'social', 'Facebook URL'],
    ['social.instagram', '', 'string', 'social', 'Instagram URL'],
    ['social.youtube', '', 'string', 'social', 'YouTube URL'],
    ['social.linkedin', '', 'string', 'social', 'LinkedIn URL'],
    ['social.tiktok', '', 'string', 'social', 'TikTok URL'],
    ['social.github', '', 'string', 'social', 'GitHub URL'],

    ['site.default_locale', 'ar', 'string', 'site', 'Default locale'],
    ['site.theme_default', 'dark', 'string', 'site', 'Default theme'],
    ['site.support_email', '', 'string', 'site', 'Support email'],

    ['seo.title_ar', 'Novavix Academy — تعلّم. ابنِ. أبدِع.', 'string', 'seo', 'SEO title (AR)'],
    ['seo.title_en', 'Novavix Academy — Learn. Build. Create.', 'string', 'seo', 'SEO title (EN)'],
    ['seo.description_ar', 'أكاديمية عربية لتعليم البرمجة والمهارات الرقمية: كورسات عملية، مشاريع حقيقية، وشهادات موثّقة.', 'string', 'seo', 'Meta description (AR)'],
    ['seo.description_en', 'An Arabic-first academy for programming and digital skills: practical courses, real projects, and verifiable certificates.', 'string', 'seo', 'Meta description (EN)'],

    ['features.payments', '0', 'bool', 'features', 'Enable paid enrollments'],
    ['features.guest_enrollment', '1', 'bool', 'features', 'Allow enrollment requests without an account'],
    ['features.certificates', '1', 'bool', 'features', 'Enable certificates'],
    ['features.reviews', '1', 'bool', 'features', 'Enable course reviews'],

    ['payments.manual_enabled', '0', 'bool', 'payments', 'Manual payment approval'],
    ['payments.instructions', '', 'text', 'payments', 'Manual payment instructions'],

    ['mail.from_name', 'Novavix Academy', 'string', 'mail', 'Mail sender name'],
    ['mail.from_email', 'no-reply@novavix.academy', 'string', 'mail', 'Mail sender address'],

    ['media.video_max_mb', '40', 'int', 'media', 'Maximum video upload size (MB)'],
    ['reviews.require_enrollment', '1', 'bool', 'reviews', 'Only enrolled students can review'],
];
