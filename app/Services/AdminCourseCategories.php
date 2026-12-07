<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use LogicException;
use PDOException;
use RuntimeException;

/**
 * Administrative course-category vocabulary.
 *
 * Categories are a managed many-to-many relation between nv_course_categories
 * and nv_courses. Reads require courses.view; writes require courses.manage and
 * run inside the service's own transaction, re-authorizing under a lock.
 */
final class AdminCourseCategories
{
    private const PERM_VIEW   = 'courses.view';
    private const PERM_MANAGE = 'courses.manage';

    public const MAX_TITLE_LENGTH       = 160;
    public const MAX_DESCRIPTION_LENGTH = 300;
    public const MAX_SLUG_LENGTH        = 120;
    public const MAX_SORT_ORDER         = 999999;
    public const MAX_COURSE_CATEGORIES  = 8;

    /** @var array<int, string> */
    public const ICONS = [
        'code',
        'layers',
        'spark',
        'pen',
        'chart',
        'bot',
        'briefcase',
        'target',
        'users',
        'award',
        'terminal',
        'database',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function list(int $actorUserId): array
    {
        $auth = self::authorizeRead($actorUserId);
        if (($auth['ok'] ?? false) !== true) {
            return $auth;
        }

        $rows = Database::fetchAll(
            'SELECT cat.id, cat.slug, cat.title_ar, cat.title_en,
                    cat.description_ar, cat.description_en, cat.icon,
                    cat.sort_order, cat.is_active,
                    (SELECT COUNT(*) FROM nv_course_category cc
                     INNER JOIN nv_courses c ON c.id = cc.course_id
                     WHERE cc.category_id = cat.id AND c.status = ?) AS courses_count
             FROM nv_course_categories cat
             ORDER BY cat.sort_order ASC, cat.id ASC',
            [AdminCourses::STATUS_PUBLISHED]
        );

        return [
            'ok'    => true,
            'items' => array_map(static fn (array $row): array => self::category($row), $rows),
        ];
    }

    /**
     * Active categories for selectors and course assignment.
     *
     * @return array<string, mixed>
     */
    public static function options(int $actorUserId): array
    {
        $auth = self::authorizeRead($actorUserId);
        if (($auth['ok'] ?? false) !== true) {
            return $auth;
        }

        $rows = Database::fetchAll(
            'SELECT id, slug, title_ar, title_en
             FROM nv_course_categories
             WHERE is_active = 1
             ORDER BY sort_order ASC, id ASC'
        );

        return [
            'ok'    => true,
            'items' => array_map(static fn (array $row): array => [
                'id'    => (int) $row['id'],
                'slug'  => (string) $row['slug'],
                'title' => self::localized($row),
            ], $rows),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function find(int $actorUserId, int $categoryId): array
    {
        $auth = self::authorizeRead($actorUserId);
        if (($auth['ok'] ?? false) !== true) {
            return $auth;
        }

        if ($categoryId <= 0) {
            return self::failure('not_found');
        }

        $row = Database::fetch('SELECT * FROM nv_course_categories WHERE id = ?', [$categoryId]);

        if ($row === null) {
            return self::failure('not_found');
        }

        return ['ok' => true, 'category' => self::category($row)];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function create(int $actorUserId, array $input): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        return Database::transaction(static function () use ($actorUserId, $input): array {
            $auth = self::authorizeWrite($actorUserId);
            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            $normalized = self::normalizeInput($input);
            if (($normalized['ok'] ?? false) !== true) {
                return $normalized;
            }

            $values = $normalized['values'];

            if (self::slugExists($values['slug'])) {
                return self::validation(['slug' => 'slug_taken']);
            }

            try {
                $affected = Database::execute(
                    'INSERT INTO nv_course_categories
                        (slug, title_ar, title_en, description_ar, description_en,
                         icon, sort_order, is_active, created_by, updated_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $values['slug'],
                        $values['title_ar'],
                        $values['title_en'],
                        $values['description_ar'],
                        $values['description_en'],
                        $values['icon'],
                        $values['sort_order'],
                        $values['is_active'] ? 1 : 0,
                        $actorUserId,
                        $actorUserId,
                    ]
                );
            } catch (PDOException $exception) {
                if (self::isDuplicateKey($exception)) {
                    return self::validation(['slug' => 'slug_taken']);
                }

                throw $exception;
            }

            if ($affected !== 1) {
                throw new RuntimeException('Category creation affected an unexpected row count.');
            }

            $categoryId = Database::lastInsertId();

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COURSE_CATEGORY_CREATED,
                $categoryId,
                ['fields' => self::auditFields($values)]
            );

            return ['ok' => true, 'changed' => true, 'id' => $categoryId];
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function update(int $actorUserId, int $categoryId, array $input): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0 || $categoryId <= 0) {
            return self::failure('forbidden');
        }

        return Database::transaction(static function () use ($actorUserId, $categoryId, $input): array {
            $auth = self::authorizeWrite($actorUserId);
            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            $current = Database::fetch(
                'SELECT * FROM nv_course_categories WHERE id = ? FOR UPDATE',
                [$categoryId]
            );

            if ($current === null) {
                return self::failure('not_found');
            }

            $normalized = self::normalizeInput($input);
            if (($normalized['ok'] ?? false) !== true) {
                return $normalized;
            }

            $values = $normalized['values'];

            if (self::slugExists($values['slug'], $categoryId)) {
                return self::validation(['slug' => 'slug_taken']);
            }

            $changed = self::changedFields($current, $values);

            if ($changed === []) {
                return ['ok' => true, 'changed' => false, 'id' => $categoryId];
            }

            $affected = Database::execute(
                'UPDATE nv_course_categories
                 SET slug = ?, title_ar = ?, title_en = ?, description_ar = ?,
                     description_en = ?, icon = ?, sort_order = ?, is_active = ?,
                     updated_by = ?
                 WHERE id = ?',
                [
                    $values['slug'],
                    $values['title_ar'],
                    $values['title_en'],
                    $values['description_ar'],
                    $values['description_en'],
                    $values['icon'],
                    $values['sort_order'],
                    $values['is_active'] ? 1 : 0,
                    $actorUserId,
                    $categoryId,
                ]
            );

            if ($affected !== 1) {
                throw new RuntimeException('Category update affected an unexpected row count.');
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COURSE_CATEGORY_UPDATED,
                $categoryId,
                ['fields' => $changed]
            );

            return ['ok' => true, 'changed' => true, 'id' => $categoryId];
        });
    }

    /**
     * Delete a category. Course links are removed by the pivot's cascade.
     *
     * @return array<string, mixed>
     */
    public static function delete(int $actorUserId, int $categoryId): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0 || $categoryId <= 0) {
            return self::failure('forbidden');
        }

        return Database::transaction(static function () use ($actorUserId, $categoryId): array {
            $auth = self::authorizeWrite($actorUserId);
            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            $current = Database::fetch(
                'SELECT id FROM nv_course_categories WHERE id = ? FOR UPDATE',
                [$categoryId]
            );

            if ($current === null) {
                return self::failure('not_found');
            }

            $affected = Database::execute('DELETE FROM nv_course_categories WHERE id = ?', [$categoryId]);

            if ($affected !== 1) {
                throw new RuntimeException('Category deletion affected an unexpected row count.');
            }

            AdminAudit::record($actorUserId, AdminAudit::COURSE_CATEGORY_DELETED, $categoryId);

            return ['ok' => true, 'changed' => true, 'id' => $categoryId];
        });
    }

    /**
     * Validate and canonicalise a list of category ids. Returns null when any
     * value is malformed or refers to a missing category.
     *
     * @param mixed $ids
     * @return array<int, int>|null
     */
    public static function validateIds($ids): ?array
    {
        if ($ids === null) {
            return [];
        }

        if (!is_array($ids)) {
            return null;
        }

        $clean = [];

        foreach ($ids as $value) {
            if (is_int($value)) {
                $id = $value;
            } elseif (is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/', trim($value)) === 1) {
                $id = (int) trim($value);
            } else {
                return null;
            }

            $clean[$id] = $id;
        }

        $clean = array_values($clean);

        if (count($clean) > self::MAX_COURSE_CATEGORIES) {
            return null;
        }

        if ($clean === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($clean), '?'));
        $found = (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_course_categories WHERE id IN (' . $placeholders . ')',
            $clean
        );

        return $found === count($clean) ? $clean : null;
    }

    /**
     * Replace the category links of one course. Caller must already hold the
     * course row and the write authorization.
     *
     * @param array<int, int> $categoryIds
     */
    public static function syncCourse(int $courseId, array $categoryIds): void
    {
        Database::execute('DELETE FROM nv_course_category WHERE course_id = ?', [$courseId]);

        foreach ($categoryIds as $categoryId) {
            Database::execute(
                'INSERT INTO nv_course_category (course_id, category_id) VALUES (?, ?)',
                [$courseId, $categoryId]
            );
        }
    }

    /**
     * @return array<int, int>
     */
    public static function idsForCourse(int $courseId): array
    {
        $rows = Database::fetchAll(
            'SELECT category_id FROM nv_course_category WHERE course_id = ? ORDER BY category_id ASC',
            [$courseId]
        );

        return array_map(static fn (array $row): int => (int) $row['category_id'], $rows);
    }

    /**
     * Public display rows for one course.
     *
     * @return array<int, array{id: int, slug: string, title: string, icon: string}>
     */
    public static function forCourse(int $courseId): array
    {
        $rows = Database::fetchAll(
            'SELECT cat.id, cat.slug, cat.title_ar, cat.title_en, cat.icon
             FROM nv_course_category cc
             INNER JOIN nv_course_categories cat ON cat.id = cc.category_id
             WHERE cc.course_id = ?
             ORDER BY cat.sort_order ASC, cat.id ASC',
            [$courseId]
        );

        return array_map(static fn (array $row): array => [
            'id'    => (int) $row['id'],
            'slug'  => (string) $row['slug'],
            'title' => self::localized($row),
            'icon'  => (string) $row['icon'],
        ], $rows);
    }

    /**
     * Category rows keyed by course id, for catalogue card lists.
     *
     * @param array<int, int> $courseIds
     * @return array<int, array<int, array{id: int, slug: string, title: string, icon: string}>>
     */
    public static function forCourses(array $courseIds): array
    {
        $courseIds = array_values(array_filter(array_map('intval', $courseIds), static fn (int $id): bool => $id > 0));

        if ($courseIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($courseIds), '?'));
        $rows = Database::fetchAll(
            'SELECT cc.course_id, cat.id, cat.slug, cat.title_ar, cat.title_en, cat.icon
             FROM nv_course_category cc
             INNER JOIN nv_course_categories cat ON cat.id = cc.category_id
             WHERE cc.course_id IN (' . $placeholders . ')
             ORDER BY cat.sort_order ASC, cat.id ASC',
            $courseIds
        );

        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row['course_id']][] = [
                'id'    => (int) $row['id'],
                'slug'  => (string) $row['slug'],
                'title' => self::localized($row),
                'icon'  => (string) $row['icon'],
            ];
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function category(array $row): array
    {
        $active = (int) ($row['is_active'] ?? 0) === 1;

        return [
            'id'             => (int) $row['id'],
            'slug'           => (string) $row['slug'],
            'title'          => self::localized($row),
            'title_ar'       => (string) $row['title_ar'],
            'title_en'       => (string) ($row['title_en'] ?? ''),
            'description'    => locale() === 'ar'
                ? (string) ($row['description_ar'] ?? '')
                : ((string) ($row['description_en'] ?? '') !== ''
                    ? (string) $row['description_en']
                    : (string) ($row['description_ar'] ?? '')),
            'description_ar' => (string) ($row['description_ar'] ?? ''),
            'description_en' => (string) ($row['description_en'] ?? ''),
            'icon'           => (string) ($row['icon'] ?? 'spark'),
            'sort_order'     => (int) ($row['sort_order'] ?? 0),
            'is_active'      => $active,
            'courses_count'  => (int) ($row['courses_count'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function localized(array $row): string
    {
        $ar = (string) ($row['title_ar'] ?? '');
        $en = (string) ($row['title_en'] ?? '');

        return locale() === 'ar' ? $ar : ($en !== '' ? $en : $ar);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function normalizeInput(array $input): array
    {
        $errors = [];

        $titleAr = self::scalarValue($input['title_ar'] ?? '');
        $titleEn = self::scalarValue($input['title_en'] ?? '');
        $slug    = strtolower(self::scalarValue($input['slug'] ?? ''));
        $descAr  = self::scalarValue($input['description_ar'] ?? '');
        $descEn  = self::scalarValue($input['description_en'] ?? '');
        $icon    = strtolower(self::scalarValue($input['icon'] ?? ''));
        $sort    = self::normalizeSortOrder($input['sort_order'] ?? '');
        $active  = self::isTruthy($input['is_active'] ?? false);

        if ($titleAr === '') {
            $errors['title_ar'] = 'required';
        } elseif (mb_strlen($titleAr) > self::MAX_TITLE_LENGTH) {
            $errors['title_ar'] = 'too_long';
        }

        if (mb_strlen($titleEn) > self::MAX_TITLE_LENGTH) {
            $errors['title_en'] = 'too_long';
        }

        if ($slug === '') {
            $errors['slug'] = 'required';
        } elseif (mb_strlen($slug) > self::MAX_SLUG_LENGTH
            || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1
        ) {
            $errors['slug'] = 'slug_format';
        }

        if (mb_strlen($descAr) > self::MAX_DESCRIPTION_LENGTH) {
            $errors['description_ar'] = 'too_long';
        }

        if (mb_strlen($descEn) > self::MAX_DESCRIPTION_LENGTH) {
            $errors['description_en'] = 'too_long';
        }

        if ($icon === '') {
            $icon = 'spark';
        }

        if (!in_array($icon, self::ICONS, true)) {
            $errors['icon'] = 'invalid_option';
        }

        if ($sort === false) {
            $errors['sort_order'] = 'invalid_order';
        }

        if ($errors !== []) {
            return self::validation($errors);
        }

        return [
            'ok'     => true,
            'values' => [
                'title_ar'       => $titleAr,
                'title_en'       => $titleEn,
                'slug'           => $slug,
                'description_ar' => $descAr,
                'description_en' => $descEn,
                'icon'           => $icon,
                'sort_order'     => $sort === false ? 0 : $sort,
                'is_active'      => $active,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $values
     * @return array<int, string>
     */
    private static function changedFields(array $current, array $values): array
    {
        $changed = [];

        $map = [
            'title_ar'       => 'title_ar',
            'title_en'       => 'title_en',
            'slug'           => 'slug',
            'description_ar' => 'description_ar',
            'description_en' => 'description_en',
            'icon'           => 'icon',
        ];

        foreach ($map as $field => $key) {
            if ((string) ($current[$key] ?? '') !== (string) $values[$key]) {
                $changed[] = $field;
            }
        }

        if ((int) ($current['sort_order'] ?? 0) !== (int) $values['sort_order']) {
            $changed[] = 'sort_order';
        }

        if ((int) ($current['is_active'] ?? 0) !== ($values['is_active'] ? 1 : 0)) {
            $changed[] = 'is_active';
        }

        return array_values(array_unique($changed));
    }

    /**
     * @param array<string, mixed> $values
     * @return array<int, string>
     */
    private static function auditFields(array $values): array
    {
        $fields = [];

        foreach (['title_ar', 'title_en', 'slug', 'description_ar', 'description_en', 'icon'] as $field) {
            if ((string) $values[$field] !== '') {
                $fields[] = $field;
            }
        }

        $fields[] = 'sort_order';
        $fields[] = 'is_active';

        return $fields;
    }

    private static function slugExists(string $slug, int $excludeId = 0): bool
    {
        return (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_course_categories WHERE slug = ? AND id <> ?',
            [$slug, $excludeId]
        ) > 0;
    }

    private static function isDuplicateKey(PDOException $exception): bool
    {
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        return $exception->getCode() === '23000' || $driverCode === 1062;
    }

    /**
     * @return array<string, mixed>
     */
    private static function authorizeRead(int $actorUserId): array
    {
        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        $actor = AdminPolicy::actor($actorUserId);
        if ($actor === null) {
            return self::failure('forbidden');
        }

        $permissions = AdminPolicy::permissions($actor);

        if (!AdminPolicy::canAccessAdmin($actor, $permissions)
            || !in_array(self::PERM_VIEW, $permissions, true)
        ) {
            return self::failure('forbidden');
        }

        return ['ok' => true, 'actor' => $actor, 'permissions' => $permissions];
    }

    /**
     * @return array<string, mixed>
     */
    private static function authorizeWrite(int $actorUserId): array
    {
        $context = AdminPolicy::lockWriteContext($actorUserId);
        $actor   = $context['actor'];

        if ($actor === null || $context['actor_role'] === null) {
            return self::failure('forbidden');
        }

        $sessionVersion = self::sessionVersion();

        if ($sessionVersion === null || $sessionVersion !== (int) $actor['session_version']) {
            return self::failure('stale_session');
        }

        if (!AdminPolicy::canAccessAdmin($actor, $context['permissions'])
            || !in_array(self::PERM_MANAGE, $context['permissions'], true)
        ) {
            return self::failure('forbidden');
        }

        return ['ok' => true, 'actor' => $actor, 'permissions' => $context['permissions']];
    }

    private static function sessionVersion(): ?int
    {
        if (!isset($_SESSION)
            || !is_array($_SESSION)
            || !array_key_exists('auth_session_version', $_SESSION)
        ) {
            return null;
        }

        $version = $_SESSION['auth_session_version'];

        return is_int($version) && $version > 0 ? $version : null;
    }

    private static function assertNoActiveTransaction(): void
    {
        if (Database::connection()->inTransaction()) {
            throw new LogicException(
                'AdminCourseCategories write methods must own their transaction.'
            );
        }
    }

    /**
     * @param mixed $value
     * @return int|false
     */
    private static function normalizeSortOrder($value)
    {
        if ($value === null) {
            return 0;
        }

        if (!is_scalar($value)) {
            return false;
        }

        $value = trim((string) $value);

        if ($value === '') {
            return 0;
        }

        if (preg_match('/^\d{1,6}$/', $value) !== 1) {
            return false;
        }

        $parsed = (int) $value;

        return $parsed <= self::MAX_SORT_ORDER ? $parsed : false;
    }

    /**
     * @param mixed $value
     */
    private static function isTruthy($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value === 1;
        }

        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes'], true);
        }

        return false;
    }

    /**
     * @param mixed $value
     */
    private static function scalarValue($value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * @param array<string, string> $errors
     * @return array<string, mixed>
     */
    private static function validation(array $errors): array
    {
        return ['ok' => false, 'reason' => 'validation', 'errors' => $errors];
    }

    /**
     * @return array{ok: false, reason: string}
     */
    private static function failure(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason];
    }
}
