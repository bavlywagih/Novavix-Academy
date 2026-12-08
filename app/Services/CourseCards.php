<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Maps course rows to the display payload shared by the public catalogue,
 * homepage rails and related-course strips. Presentation only: it never
 * widens visibility and expects rows that already passed a published filter.
 */
final class CourseCards
{
    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    public static function map(array $items): array
    {
        if ($items === []) {
            return [];
        }

        $categories = AdminCourseCategories::forCourses(array_map(
            static fn (array $item): int => (int) ($item['id'] ?? 0),
            $items
        ));

        return array_map(static function (array $item) use ($categories): array {
            $id         = (int) ($item['id'] ?? 0);
            $slug       = (string) ($item['slug'] ?? '');
            $isFree     = (bool) ($item['is_free'] ?? false);
            $pricing    = CoursePricing::effective($item);
            $price      = $pricing['price'];
            $discount   = $pricing['discount_active'] ? $pricing['discount'] : null;
            $finalPrice = $pricing['amount'];
            $level      = (string) ($item['level'] ?? '');
            $seconds    = max(0, (int) ($item['total_seconds'] ?? 0));
            $lessons    = max(0, (int) ($item['lesson_count'] ?? 0));

            $chips = [];

            $coverUrl = (string) ($item['cover_url'] ?? '');

            if ($coverUrl === '') {
                $coverUrl = CourseMedia::coverUrl($id, self::nullable($item['image_path'] ?? null));
            }

            $instructorName = (string) ($item['instructor_name'] ?? '');

            if ($instructorName === '') {
                $instructorName = trim(
                    trim((string) ($item['instructor_first_name'] ?? '')) . ' '
                    . trim((string) ($item['instructor_last_name'] ?? ''))
                );
            }

            foreach ($categories[$id] ?? [] as $category) {
                $chips[] = [
                    'slug'  => (string) ($category['slug'] ?? ''),
                    'title' => (string) ($category['title'] ?? ''),
                    'icon'  => (string) ($category['icon'] ?? 'spark'),
                    'url'   => url('courses') . '?category=' . rawurlencode((string) ($category['slug'] ?? '')),
                ];
            }

            return [
                'id'              => $id,
                'slug'            => $slug,
                'url'             => url('courses/' . $slug),
                'title'           => self::localized($item, 'title_ar', 'title_en'),
                'summary'         => self::localized($item, 'summary_ar', 'summary_en'),
                'cover_url'       => $coverUrl,
                'instructor_name' => $instructorName,
                'level'           => $level,
                'level_label'     => $level === '' ? '' : (string) __('admin.courses.levels.' . $level),
                'duration'        => (string) ($item['duration'] ?? ''),
                'is_free'         => $isFree,
                'is_featured'     => (bool) ($item['is_featured'] ?? false),
                'views_count'     => (int) ($item['views_count'] ?? 0),
                'views_label'     => (int) ($item['views_count'] ?? 0) > 0
                    ? (string) __('course_catalog.views', [
                        'count' => number_format((int) $item['views_count']),
                    ])
                    : '',
                'lessons_count'   => $lessons,
                'lessons_label'   => $lessons > 0
                    ? (string) __('course_catalog.lessons', ['count' => $lessons])
                    : '',
                'total_seconds'   => $seconds,
                'total_time'      => self::durationLabel($seconds),
                'price_display'   => $isFree
                    ? (string) __('course_catalog.free')
                    : ($finalPrice === null ? '' : self::money($finalPrice)),
                'price_original'  => !$isFree && $discount !== null && $price !== null ? self::money($price) : '',
                'has_discount'    => !$isFree && $discount !== null && $price !== null,
                'details_label'   => (string) __('course_catalog.details'),
                'instructor_label'=> (string) __('course_catalog.instructor'),
                'free_label'      => (string) __('course_catalog.free'),
                'featured_label'  => (string) __('course_catalog.featured'),
                'categories'      => $chips,
            ];
        }, $items);
    }

    public static function durationLabel(int $seconds): string
    {
        if ($seconds <= 0) {
            return '';
        }

        $hours   = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $rest    = $seconds % 60;

        if ($hours > 0) {
            return sprintf('%d:%02d:%02d', $hours, $minutes, $rest);
        }

        return sprintf('%02d:%02d', $minutes, $rest);
    }

    private static function money(string $value): string
    {
        $formatted = number_format((float) $value, 2);
        $symbol    = trim((string) config('currency.symbol', ''));

        return $symbol === '' ? $formatted : $formatted . ' ' . $symbol;
    }

    /**
     * @param mixed $value
     */
    private static function nullable($value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function localized(array $row, string $arKey, string $enKey): string
    {
        $ar = (string) ($row[$arKey] ?? '');
        $en = (string) ($row[$enKey] ?? '');

        return locale() === 'ar' ? $ar : ($en !== '' ? $en : $ar);
    }
}
