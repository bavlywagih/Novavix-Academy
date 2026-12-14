<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use LogicException;
use PDOException;
use RuntimeException;

/**
 * Administrative course catalogue service.
 *
 * Read methods authorize against the current database role graph through
 * AdminPolicy::actor()/permissions(). Write methods own their transaction, call
 * AdminPolicy::lockWriteContext() first and authorize with the locked actor and
 * permission set only. The audit row is written inside the same transaction.
 *
 * Course images are absolute HTTP/HTTPS URLs. Only the URL string is
 * persisted; the database never stores binary data and the application never
 * uploads or writes files for a course.
 */
final class AdminCourses
{
    public const STATUS_DRAFT     = 'draft';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_ARCHIVED  = 'archived';

    public const LEVEL_BEGINNER     = 'beginner';
    public const LEVEL_INTERMEDIATE = 'intermediate';
    public const LEVEL_ADVANCED     = 'advanced';

    public const DEFAULT_PER_PAGE  = 20;
    public const MAX_PER_PAGE      = 100;
    public const MAX_SEARCH_LENGTH = 100;
    public const MAX_SLUG_LENGTH   = 120;
    public const MAX_SORT_ORDER    = 999999;

    private const PERM_VIEW   = 'courses.view';
    private const PERM_MANAGE = 'courses.manage';

    /** The existing image_path column is VARCHAR(255); keep URLs within it. */
    public const IMAGE_URL_MAX = 255;

    /** @var array<int, string> */
    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PUBLISHED,
        self::STATUS_ARCHIVED,
    ];

    /** @var array<int, string> */
    public const LEVELS = [
        self::LEVEL_BEGINNER,
        self::LEVEL_INTERMEDIATE,
        self::LEVEL_ADVANCED,
    ];

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public static function paginate(int $actorUserId, array $filters = []): array
    {
        $auth = self::authorizeRead($actorUserId);
        if (($auth['ok'] ?? false) !== true) {
            return $auth;
        }

        $filters = self::normalizeFilters($filters);

        if (!$filters['valid']) {
            return [
                'ok'         => true,
                'items'      => [],
                'pagination' => [
                    'page'     => $filters['page'],
                    'per_page' => $filters['per_page'],
                    'total'    => 0,
                    'pages'    => 0,
                ],
            ];
        }

        $total = (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_courses c ' . $filters['where'],
            $filters['params']
        );

        $perPage = $filters['per_page'];
        $pages   = $total > 0 ? (int) ceil($total / $perPage) : 0;
        $page    = $pages > 0 ? min($filters['page'], $pages) : 1;
        $offset  = ($page - 1) * $perPage;

        $rows = [];

        if ($total > 0) {
            $rows = Database::fetchAll(
                'SELECT c.id, c.title_ar, c.slug, c.summary_ar,
                        c.level, c.duration, c.price, c.discount_price,
                        ' . CoursePricing::dateSelect('c') . ', c.image_path,
                        ' . CoursePricing::availabilitySelect('c') . ',
                        c.status, c.is_free, c.is_featured, c.views_count, c.sort_order, c.instructor_id,
                        c.created_at, c.updated_at,
                        i.first_name AS instructor_first_name,
                        i.last_name AS instructor_last_name
                 FROM nv_courses c
                 LEFT JOIN nv_users i ON i.id = c.instructor_id
                 ' . $filters['where'] . '
                 ORDER BY c.sort_order ASC, c.id DESC
                 LIMIT ' . $perPage . ' OFFSET ' . $offset,
                $filters['params']
            );
        }

        $items = array_map(
            static fn (array $row): array => self::publicCourse($row, false),
            $rows
        );

        $categories = AdminCourseCategories::forCourses(array_map(
            static fn (array $row): int => (int) $row['id'],
            $rows
        ));

        foreach ($items as $index => $item) {
            $items[$index]['categories'] = $categories[$item['id']] ?? [];
        }

        return [
            'ok'         => true,
            'items'      => $items,
            'pagination' => [
                'page'     => $page,
                'per_page' => $perPage,
                'total'    => $total,
                'pages'    => $pages,
            ],
        ];
    }

    /**
     * Public catalogue listing. No actor is involved: only published courses
     * are ever selected, and the caller cannot widen that with a filter.
     *
     * Supported filters: search (title, slug, instructor name, category name),
     * level, category (slug), price (free|paid), duration (short|medium|long)
     * and sort (default|newest|views).
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public static function publicPaginate(array $filters = []): array
    {
        $filters = self::normalizePublicFilters($filters);

        $perPage = (int) config('pagination.courses', 12);
        $filters['per_page'] = max(1, min(self::MAX_PER_PAGE, $perPage));

        if (!$filters['valid']) {
            return [
                'ok'         => true,
                'items'      => [],
                'pagination' => [
                    'page'     => 1,
                    'per_page' => $filters['per_page'],
                    'total'    => 0,
                    'pages'    => 0,
                ],
            ];
        }

        $where  = $filters['where'] === ''
            ? 'WHERE c.status = ?'
            : $filters['where'] . ' AND c.status = ?';
        $params = array_merge($filters['params'], [self::STATUS_PUBLISHED]);

        $total = (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_courses c ' . $where,
            $params
        );

        $perPage = $filters['per_page'];
        $pages   = $total > 0 ? (int) ceil($total / $perPage) : 0;
        $page    = $pages > 0 ? min($filters['page'], $pages) : 1;
        $offset  = ($page - 1) * $perPage;

        $rows = [];

        if ($total > 0) {
            $rows = Database::fetchAll(
                'SELECT c.id, c.title_ar, c.slug, c.summary_ar,
                        c.level, c.duration, c.price, c.discount_price,
                        ' . CoursePricing::dateSelect('c') . ', c.image_path,
                        ' . CoursePricing::availabilitySelect('c') . ',
                        c.status, c.is_free, c.is_featured, c.views_count,
                        c.sort_order, c.instructor_id, c.created_at, c.updated_at,
                        i.first_name AS instructor_first_name,
                        i.last_name AS instructor_last_name,
                        (SELECT COUNT(*) FROM nv_course_lessons l
                         WHERE l.course_id = c.id AND l.is_visible = 1) AS lesson_count,
                        (SELECT COALESCE(SUM(l.duration_seconds), 0) FROM nv_course_lessons l
                         WHERE l.course_id = c.id AND l.is_visible = 1) AS total_seconds
                 FROM nv_courses c
                 LEFT JOIN nv_users i ON i.id = c.instructor_id
                 ' . $where . '
                 ORDER BY ' . $filters['order'] . '
                 LIMIT ' . $perPage . ' OFFSET ' . $offset,
                $params
            );
        }

        $items = array_map(
            static fn (array $row): array => self::publicCourse($row, false),
            $rows
        );

        $categories = AdminCourseCategories::forCourses(array_map(
            static fn (array $row): int => (int) $row['id'],
            $rows
        ));

        foreach ($items as $index => $item) {
            $items[$index]['categories'] = $categories[$item['id']] ?? [];
        }

        return [
            'ok'         => true,
            'items'      => $items,
            'pagination' => [
                'page'     => $page,
                'per_page' => $perPage,
                'total'    => $total,
                'pages'    => $pages,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function find(int $actorUserId, int $courseId): array
    {
        $auth = self::authorizeRead($actorUserId);
        if (($auth['ok'] ?? false) !== true) {
            return $auth;
        }

        if ($courseId <= 0) {
            return self::failure('not_found');
        }

        $row = Database::fetch(
            'SELECT c.*, i.first_name AS instructor_first_name,
                    i.last_name AS instructor_last_name
             FROM nv_courses c
             LEFT JOIN nv_users i ON i.id = c.instructor_id
             WHERE c.id = ?',
            [$courseId]
        );

        if ($row === null) {
            return self::failure('not_found');
        }

        return ['ok' => true, 'course' => self::publicCourse($row, true)];
    }

    /**
     * Active users with the instructor role. No new role is created; the
     * selector is a filtered read over the existing role graph.
     *
     * @return array<string, mixed>
     */
    public static function instructors(int $actorUserId): array
    {
        $auth = self::authorizeRead($actorUserId);
        if (($auth['ok'] ?? false) !== true) {
            return $auth;
        }

        $rows = Database::fetchAll(
            "SELECT u.id, u.first_name, u.last_name, u.email
             FROM nv_users u
             INNER JOIN nv_roles r ON r.id = u.role_id
             WHERE r.name = 'instructor' AND u.status = 'active'
             ORDER BY u.first_name ASC, u.last_name ASC, u.id ASC"
        );

        $items = array_map(static function (array $row): array {
            $first = trim((string) ($row['first_name'] ?? ''));
            $last  = trim((string) ($row['last_name'] ?? ''));
            $name  = trim($first . ' ' . $last);

            return [
                'id'    => (int) $row['id'],
                'name'  => $name === '' ? (string) ($row['email'] ?? '') : $name,
                'email' => (string) ($row['email'] ?? ''),
            ];
        }, $rows);

        return ['ok' => true, 'items' => $items];
    }

    /**
     * Published course lookup used by the public course page and media access
     * checks. It deliberately exposes only public catalogue fields.
     *
     * @return array<string, mixed>
     */
    public static function publicBySlug(string $slug): array
    {
        $slug = strtolower(trim($slug));

        if ($slug === '' || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1) {
            return self::failure('not_found');
        }

        return self::publicLookup(
            'WHERE c.slug = ? AND c.status = ? LIMIT 1',
            [$slug, self::STATUS_PUBLISHED]
        );
    }

    /**
     * Published course lookup by id, used by the coupon preview endpoint so a
     * numeric course_id can be validated exactly like the public slug.
     *
     * @return array<string, mixed>
     */
    public static function publicById(int $courseId): array
    {
        if ($courseId <= 0) {
            return self::failure('not_found');
        }

        return self::publicLookup(
            'WHERE c.id = ? AND c.status = ? LIMIT 1',
            [$courseId, self::STATUS_PUBLISHED]
        );
    }

    /**
     * @param array<int, mixed> $params
     *
     * @return array<string, mixed>
     */
    private static function publicLookup(string $where, array $params): array
    {
        $row = Database::fetch(
            'SELECT c.*, i.first_name AS instructor_first_name,
                    i.last_name AS instructor_last_name,
                    (SELECT COUNT(*) FROM nv_course_lessons l
                     WHERE l.course_id = c.id AND l.is_visible = 1) AS lesson_count,
                    (SELECT COALESCE(SUM(l.duration_seconds), 0) FROM nv_course_lessons l
                     WHERE l.course_id = c.id AND l.is_visible = 1) AS total_seconds
             FROM nv_courses c
             LEFT JOIN nv_users i ON i.id = c.instructor_id
             ' . $where,
            $params
        );

        if ($row === null) {
            return self::failure('not_found');
        }

        $course = self::publicCourse($row, true);
        $course['instructor_name'] = self::instructorName($row);

        return ['ok' => true, 'course' => $course];
    }

    /**
     * Whether a local cover belongs to a course that may be served to a guest.
     */
    public static function publishedCoverPath(int $courseId): ?string
    {
        if ($courseId <= 0) {
            return null;
        }

        $path = Database::scalar(
            'SELECT image_path FROM nv_courses WHERE id = ? AND status = ?',
            [$courseId, self::STATUS_PUBLISHED]
        );

        return is_string($path) && CourseMedia::isCoverPath($path) ? $path : null;
    }

    /**
     * Create a course. The image is an optional absolute HTTP/HTTPS URL.
     *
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

            $categoryIds = AdminCourseCategories::validateIds($input['category_ids'] ?? null);

            if ($categoryIds === null) {
                return self::validation(['category_ids' => 'invalid_option']);
            }

            if (self::slugExists($values['slug'])) {
                return self::validation(['slug' => 'slug_taken']);
            }

            try {
                $columns  = [
                    'title_ar', 'slug', 'summary_ar',
                    'description_ar', 'instructor_id', 'level', 'duration',
                    'price', 'discount_price',
                ];
                $params = [
                    $values['title_ar'],
                    $values['slug'],
                    $values['summary_ar'],
                    $values['description_ar'],
                    $values['instructor_id'],
                    $values['level'],
                    $values['duration'],
                    $values['price'],
                    $values['discount_price'],
                ];

                if (CoursePricing::supportsDiscountDates()) {
                    $columns[] = 'discount_starts_at';
                    $columns[] = 'discount_ends_at';
                    $params[]  = $values['discount_starts_at'];
                    $params[]  = $values['discount_ends_at'];
                }

                foreach (['is_free', 'is_featured', 'image_path', 'status', 'sort_order'] as $field) {
                    $columns[] = $field;
                    $params[]  = $values[$field === 'image_path' ? 'image_url' : $field]
                        ?? null;
                }

                if (CoursePricing::supportsAvailabilityFlags()) {
                    foreach (['price_visible', 'sales_enabled', 'enrollment_open'] as $field) {
                        $columns[] = $field;
                        $params[]  = $values[$field] ? 1 : 0;
                    }
                }

                $columns[] = 'created_by';
                $columns[] = 'updated_by';
                $params[]  = $actorUserId;
                $params[]  = $actorUserId;

                $affected = Database::execute(
                    'INSERT INTO nv_courses (' . implode(', ', $columns) . ')
                     VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')',
                    $params
                );
            } catch (PDOException $exception) {
                if (self::isDuplicateKey($exception)) {
                    return self::validation(['slug' => 'slug_taken']);
                }

                throw $exception;
            }

            if ($affected !== 1) {
                throw new RuntimeException('Course creation affected an unexpected row count.');
            }

            $courseId = Database::lastInsertId();

            AdminCourseCategories::syncCourse($courseId, $categoryIds);

            $fields = self::auditFields($values);

            if ($categoryIds !== []) {
                $fields[] = 'categories';
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COURSE_CREATED,
                $courseId,
                ['fields' => array_values(array_unique($fields))]
            );

            return ['ok' => true, 'changed' => true, 'id' => $courseId];
        });
    }

    /**
     * Update every editable field. The status form field is accepted here too;
     * the quick publish/unpublish action uses setStatus() and a dedicated audit
     * action.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function update(int $actorUserId, int $courseId, array $input): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if ($courseId <= 0) {
            return self::failure('not_found');
        }

        return Database::transaction(static function () use ($actorUserId, $courseId, $input): array {
            $auth = self::authorizeWrite($actorUserId);
            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            $current = Database::fetch(
                'SELECT *
                 FROM nv_courses
                 WHERE id = ?
                 FOR UPDATE',
                [$courseId]
            );

            if ($current === null) {
                return self::failure('not_found');
            }

            $normalized = self::normalizeInput($input);
            if (($normalized['ok'] ?? false) !== true) {
                return $normalized;
            }

            $values = $normalized['values'];

            $categoryIds = AdminCourseCategories::validateIds($input['category_ids'] ?? null);

            if ($categoryIds === null) {
                return self::validation(['category_ids' => 'invalid_option']);
            }

            if (self::slugExists($values['slug'], $courseId)) {
                return self::validation(['slug' => 'slug_taken']);
            }

            $fieldChanges = self::changedFields($current, $values);
            $changed      = $fieldChanges;

            $currentCategories = AdminCourseCategories::idsForCourse($courseId);
            sort($currentCategories);
            $nextCategories = $categoryIds;
            sort($nextCategories);
            $categoriesChanged = $currentCategories !== $nextCategories;

            if ($categoriesChanged) {
                $changed[] = 'categories';
            }

            if ($changed === []) {
                return ['ok' => true, 'changed' => false, 'id' => $courseId];
            }

            if ($fieldChanges !== []) {
                $set = [
                    'title_ar = ?', 'slug = ?', 'summary_ar = ?',
                    'description_ar = ?',
                    'instructor_id = ?', 'level = ?', 'duration = ?', 'price = ?',
                    'discount_price = ?',
                ];
                $params = [
                    $values['title_ar'],
                    $values['slug'],
                    $values['summary_ar'],
                    $values['description_ar'],
                    $values['instructor_id'],
                    $values['level'],
                    $values['duration'],
                    $values['price'],
                    $values['discount_price'],
                ];

                if (CoursePricing::supportsDiscountDates()) {
                    $set[]    = 'discount_starts_at = ?';
                    $set[]    = 'discount_ends_at = ?';
                    $params[] = $values['discount_starts_at'];
                    $params[] = $values['discount_ends_at'];
                }

                foreach (['is_free', 'is_featured', 'image_path', 'status', 'sort_order'] as $field) {
                    $set[]    = $field . ' = ?';
                    $params[] = $values[$field === 'image_path' ? 'image_url' : $field] ?? null;
                }

                if (CoursePricing::supportsAvailabilityFlags()) {
                    foreach (['price_visible', 'sales_enabled', 'enrollment_open'] as $field) {
                        $set[]    = $field . ' = ?';
                        $params[] = $values[$field] ? 1 : 0;
                    }
                }

                $set[]    = 'updated_by = ?';
                $params[] = $actorUserId;
                $params[] = $courseId;

                $affected = Database::execute(
                    'UPDATE nv_courses SET ' . implode(', ', $set) . ' WHERE id = ?',
                    $params
                );

                if ($affected !== 1) {
                    throw new RuntimeException('Course update affected an unexpected row count.');
                }
            }

            if ($categoriesChanged) {
                AdminCourseCategories::syncCourse($courseId, $categoryIds);
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COURSE_UPDATED,
                $courseId,
                ['fields' => array_values(array_unique($changed))]
            );

            return ['ok' => true, 'changed' => true, 'id' => $courseId];
        });
    }

    /**
     * Publish, unpublish (draft) or archive one course.
     *
     * @return array<string, mixed>
     */
    public static function setStatus(int $actorUserId, int $courseId, string $status): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if ($courseId <= 0) {
            return self::failure('not_found');
        }

        $status = strtolower(trim($status));

        return Database::transaction(static function () use (
            $actorUserId,
            $courseId,
            $status
        ): array {
            $auth = self::authorizeWrite($actorUserId);
            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            if (!in_array($status, self::STATUSES, true)) {
                return self::validation(['status' => 'invalid_option']);
            }

            $current = Database::fetch(
                'SELECT id, status
                 FROM nv_courses
                 WHERE id = ?
                 FOR UPDATE',
                [$courseId]
            );

            if ($current === null) {
                return self::failure('not_found');
            }

            $oldStatus = (string) $current['status'];

            if ($oldStatus === $status) {
                return ['ok' => true, 'changed' => false, 'id' => $courseId];
            }

            $affected = Database::execute(
                'UPDATE nv_courses
                 SET status = ?, updated_by = ?
                 WHERE id = ?',
                [$status, $actorUserId, $courseId]
            );

            if ($affected !== 1) {
                throw new RuntimeException('Course status update affected an unexpected row count.');
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COURSE_STATUS_UPDATE,
                $courseId,
                ['old_status' => $oldStatus, 'new_status' => $status]
            );

            return ['ok' => true, 'changed' => true, 'id' => $courseId];
        });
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
     * Locked write authorization. Never consults Auth::can() or the request
     * permission cache.
     *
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

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function normalizeInput(array $input): array
    {
        $errors = [];

        $titleAr = self::scalarValue($input['title_ar'] ?? '');
        $slug    = strtolower(self::scalarValue($input['slug'] ?? ''));
        $sumAr   = self::scalarValue($input['summary_ar'] ?? '');
        $descAr  = self::scalarValue($input['description_ar'] ?? '');
        $level   = strtolower(self::scalarValue($input['level'] ?? ''));
        $dur     = self::scalarValue($input['duration'] ?? '');
        $status  = strtolower(self::scalarValue($input['status'] ?? ''));
        $image   = self::normalizeImageUrl($input['image_url'] ?? '');
        $cover   = self::normalizeCoverPath($input['cover_path'] ?? '');
        $isFree  = self::isTruthy($input['is_free'] ?? false);
        $isFeatured = self::isTruthy($input['is_featured'] ?? false);
        $priceVisible   = array_key_exists('price_visible', $input)
            ? self::isTruthy($input['price_visible'])
            : true;
        $salesEnabled   = array_key_exists('sales_enabled', $input)
            ? self::isTruthy($input['sales_enabled'])
            : true;
        $enrollmentOpen = array_key_exists('enrollment_open', $input)
            ? self::isTruthy($input['enrollment_open'])
            : true;
        $sort    = self::normalizeSortOrder($input['sort_order'] ?? '');
        $instructorId = self::normalizeInstructorId($input['instructor_id'] ?? '');

        if ($titleAr === '') {
            $errors['title_ar'] = 'required';
        } elseif (mb_strlen($titleAr) > 160) {
            $errors['title_ar'] = 'too_long';
        }

        if ($slug === '') {
            $errors['slug'] = 'required';
        } elseif (mb_strlen($slug) > 120
            || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1
        ) {
            $errors['slug'] = 'slug_format';
        }

        if (mb_strlen($sumAr) > 300) {
            $errors['summary_ar'] = 'too_long';
        }

        if (mb_strlen($descAr) > 5000) {
            $errors['description_ar'] = 'too_long';
        }

        if ($level === '') {
            $level = self::LEVEL_BEGINNER;
        }

        if (!in_array($level, self::LEVELS, true)) {
            $errors['level'] = 'invalid_option';
        }

        if (mb_strlen($dur) > 60) {
            $errors['duration'] = 'too_long';
        }

        if (($image['ok'] ?? false) !== true) {
            $errors['image_url'] = (string) ($image['error'] ?? 'url_format');
        }

        if (($cover['ok'] ?? false) !== true) {
            $errors['cover'] = (string) ($cover['error'] ?? 'image_format');
        }

        if ($sort === false) {
            $errors['sort_order'] = 'invalid_order';
        }

        if ($instructorId === false) {
            $errors['instructor_id'] = 'invalid_instructor';
        } elseif ($instructorId !== null
            && !self::instructorExists((int) $instructorId)
        ) {
            $errors['instructor_id'] = 'invalid_instructor';
        }

        $price         = self::normalizePrice($input['price'] ?? '');
        $discountPrice = self::normalizePrice($input['discount_price'] ?? '');
        $discountStart = CoursePricing::normalizeDate($input['discount_starts_at'] ?? '');
        $discountEnd   = CoursePricing::normalizeDate($input['discount_ends_at'] ?? '');

        if ($isFree) {
            $price         = null;
            $discountPrice = null;
            $discountStart = null;
            $discountEnd   = null;
        }

        // Older runtime schemas have no discount window columns. Ignore any
        // submitted window rather than failing validation or writing columns
        // that do not exist.
        if (!CoursePricing::supportsDiscountDates()) {
            $discountStart = null;
            $discountEnd   = null;
        }

        if ($price === false) {
            $errors['price'] = 'price_format';
        }

        if ($discountPrice === false) {
            $errors['discount_price'] = 'price_format';
        }

        if ($discountStart === false) {
            $errors['discount_starts_at'] = 'date_format';
        }

        if ($discountEnd === false) {
            $errors['discount_ends_at'] = 'date_format';
        }

        if (!$isFree && $price !== false && $discountPrice !== false) {
            if ($price === null && $discountPrice !== null) {
                $errors['discount_price'] = 'discount_without_price';
            } elseif ($price !== null && $discountPrice !== null
                && (float) $discountPrice >= (float) $price
            ) {
                $errors['discount_price'] = 'discount_price';
            }

            // A discount window without a discount would silently do nothing.
            if ($discountPrice === null
                && (is_string($discountStart) || is_string($discountEnd))
            ) {
                $errors['discount_price'] = $errors['discount_price'] ?? 'discount_date_without_discount';
            } elseif (is_string($discountStart) && is_string($discountEnd)
                && strcmp($discountStart, $discountEnd) > 0
            ) {
                $errors['discount_ends_at'] = 'date_order';
            }
        }

        if ($status === '') {
            $status = self::STATUS_DRAFT;
        }

        if (!in_array($status, self::STATUSES, true)) {
            $errors['status'] = 'invalid_option';
        }

        if ($errors !== []) {
            return self::validation($errors);
        }

        return [
            'ok'     => true,
            'values' => [
                'title_ar'       => $titleAr,
                'slug'           => $slug,
                'summary_ar'     => $sumAr,
                'description_ar' => $descAr === '' ? null : $descAr,
                'instructor_id'  => $instructorId,
                'level'          => $level,
                'duration'       => $dur,
                'price'          => $isFree ? null : $price,
                'discount_price' => $isFree ? null : $discountPrice,
                'discount_starts_at' => $isFree ? null : (is_string($discountStart) ? $discountStart : null),
                'discount_ends_at'   => $isFree ? null : (is_string($discountEnd) ? $discountEnd : null),
                'is_free'        => $isFree,
                'is_featured'    => $isFeatured,
                'price_visible'  => $priceVisible,
                'sales_enabled'  => $salesEnabled,
                'enrollment_open' => $enrollmentOpen,
                'image_url'      => ($cover['ok'] ?? false) === true && ($cover['value'] ?? null) !== null
                    ? $cover['value']
                    : (($image['ok'] ?? false) === true ? $image['value'] : null),
                'status'         => $status,
                'sort_order'     => $sort === false ? 0 : $sort,
            ],
        ];
    }

    /**
     * Normalize a decimal price. Returns null for an empty value, false for an
     * invalid value, or the canonical two-decimal string.
     *
     * @param mixed $value
     * @return string|null|false
     */
    private static function normalizePrice($value)
    {
        if ($value === null) {
            return null;
        }

        if (!is_scalar($value)) {
            return false;
        }

        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $value) !== 1) {
            return false;
        }

        return number_format((float) $value, 2, '.', '');
    }

    /**
     * Validate an externally hosted course image URL.
     *
     * Only absolute HTTP/HTTPS URLs are accepted. Empty values are allowed and
     * stored as NULL. The return value is
     * ['ok' => true, 'value' => ?string] or ['ok' => false, 'error' => string].
     *
     * @param mixed $value
     * @return array<string, mixed>
     */
    private static function normalizeImageUrl($value): array
    {
        if ($value === null) {
            return ['ok' => true, 'value' => null];
        }

        if (!is_scalar($value)) {
            return ['ok' => false, 'error' => 'url_format'];
        }

        $value = trim((string) $value);

        if ($value === '') {
            return ['ok' => true, 'value' => null];
        }

        if (strlen($value) > self::IMAGE_URL_MAX) {
            return ['ok' => false, 'error' => 'too_long'];
        }

        // Reject control characters and embedded whitespace outright.
        $length = strlen($value);

        for ($i = 0; $i < $length; $i++) {
            $ordinal = ord($value[$i]);

            if ($ordinal <= 0x20 || $ordinal === 0x7F) {
                return ['ok' => false, 'error' => 'url_format'];
            }
        }

        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return ['ok' => false, 'error' => 'url_format'];
        }

        $parts = parse_url($value);

        if (!is_array($parts)) {
            return ['ok' => false, 'error' => 'url_format'];
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if (!in_array($scheme, ['http', 'https'], true)) {
            return ['ok' => false, 'error' => 'url_format'];
        }

        if (!isset($parts['host']) || $parts['host'] === '') {
            return ['ok' => false, 'error' => 'url_format'];
        }

        // Credentials in the URL are never needed for an image and can be abused.
        if (isset($parts['user']) || isset($parts['pass'])) {
            return ['ok' => false, 'error' => 'url_format'];
        }

        return ['ok' => true, 'value' => $value];
    }

    /**
     * Local course covers are created only by CourseMedia. Accepting the
     * relative path back in a hidden form field is safe because it must match
     * the generated WebP shape and still resolves inside private storage.
     *
     * @param mixed $value
     * @return array<string, mixed>
     */
    private static function normalizeCoverPath($value): array
    {
        if ($value === null) {
            return ['ok' => true, 'value' => null];
        }

        if (!is_scalar($value)) {
            return ['ok' => false, 'error' => 'image_format'];
        }

        $value = trim((string) $value);

        if ($value === '') {
            return ['ok' => true, 'value' => null];
        }

        if (!CourseMedia::isCoverPath($value) || CourseMedia::absolutePath($value) === null) {
            return ['ok' => false, 'error' => 'image_format'];
        }

        return ['ok' => true, 'value' => $value];
    }

    /**
     * @param mixed $value
     */
    private static function isTruthy($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (!is_scalar($value)) {
            return false;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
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
     * @return int|null|false
     */
    private static function normalizeInstructorId($value)
    {
        if ($value === null) {
            return null;
        }

        if (!is_scalar($value)) {
            return false;
        }

        $value = trim((string) $value);

        if ($value === '' || $value === '0') {
            return null;
        }

        if (preg_match('/^\d{1,10}$/', $value) !== 1) {
            return false;
        }

        return (int) $value;
    }

    private static function instructorExists(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        return (int) Database::scalar(
            "SELECT COUNT(*)
             FROM nv_users u
             INNER JOIN nv_roles r ON r.id = u.role_id
             WHERE u.id = ? AND r.name = 'instructor' AND u.status = 'active'",
            [$userId]
        ) === 1;
    }

    /**
     * Audit field list for a create action.
     *
     * @param array<string, mixed> $values
     * @return array<int, string>
     */
    private static function auditFields(array $values): array
    {
        $fields = [
            'title_ar',
            'slug',
            'summary_ar',
            'description_ar',
            'level',
            'duration',
        ];

        if ($values['price'] !== null) {
            $fields[] = 'price';
        }

        if ($values['discount_price'] !== null) {
            $fields[] = 'discount_price';
        }

        if (($values['discount_starts_at'] ?? null) !== null) {
            $fields[] = 'discount_starts_at';
        }

        if (($values['discount_ends_at'] ?? null) !== null) {
            $fields[] = 'discount_ends_at';
        }

        if (($values['image_url'] ?? null) !== null) {
            $fields[] = 'image';
        }

        if (($values['instructor_id'] ?? null) !== null) {
            $fields[] = 'instructor';
        }

        if (!empty($values['is_free'])) {
            $fields[] = 'is_free';
        }

        if (!empty($values['is_featured'])) {
            $fields[] = 'is_featured';
        }

        foreach (['price_visible', 'sales_enabled', 'enrollment_open'] as $field) {
            if (array_key_exists($field, $values) && $values[$field] === false) {
                $fields[] = $field;
            }
        }

        if (($values['sort_order'] ?? 0) > 0) {
            $fields[] = 'sort_order';
        }

        $fields[] = 'status';

        return $fields;
    }

    /**
     * Compare normalized values with the locked row and return changed field
     * names in the audit vocabulary.
     *
     * @param array<string, mixed> $current
     * @param array<string, mixed> $values
     * @return array<int, string>
     */
    private static function changedFields(array $current, array $values): array
    {
        $changed = [];

        foreach (['title_ar', 'slug', 'summary_ar', 'level', 'duration', 'status'] as $field) {
            if ((string) ($current[$field] ?? '') !== (string) $values[$field]) {
                $changed[] = $field;
            }
        }

        $oldInstructor = self::nullableString($current['instructor_id'] ?? null);
        $newInstructor = $values['instructor_id'] === null ? null : (string) $values['instructor_id'];

        if ($oldInstructor !== $newInstructor) {
            $changed[] = 'instructor';
        }

        if ((int) ($current['is_free'] ?? 0) !== ($values['is_free'] ? 1 : 0)) {
            $changed[] = 'is_free';
        }

        if ((int) ($current['is_featured'] ?? 0) !== ($values['is_featured'] ? 1 : 0)) {
            $changed[] = 'is_featured';
        }

        if (CoursePricing::supportsAvailabilityFlags()) {
            foreach (['price_visible', 'sales_enabled', 'enrollment_open'] as $field) {
                if ((int) ($current[$field] ?? 1) !== ($values[$field] ? 1 : 0)) {
                    $changed[] = $field;
                }
            }
        }

        if ((int) ($current['sort_order'] ?? 0) !== (int) $values['sort_order']) {
            $changed[] = 'sort_order';
        }

        foreach (['description_ar'] as $field) {
            $old = self::nullableString($current[$field] ?? null);
            $new = $values[$field];

            if ($old !== $new) {
                $changed[] = $field;
            }
        }

        foreach (['price', 'discount_price'] as $field) {
            $old = self::nullableDecimal($current[$field] ?? null);
            $new = $values[$field];

            if ($old !== $new) {
                $changed[] = $field;
            }
        }

        foreach (['discount_starts_at', 'discount_ends_at'] as $field) {
            if (!CoursePricing::supportsDiscountDates()) {
                break;
            }

            $old = substr((string) ($current[$field] ?? ''), 0, 10);
            $new = (string) ($values[$field] ?? '');

            if ($old !== $new) {
                $changed[] = $field;
            }
        }

        $oldImage = self::nullableString($current['image_path'] ?? null);

        if ($oldImage !== $values['image_url']) {
            $changed[] = 'image';
        }

        return $changed;
    }

    /**
     * @param array<string, string> $errors
     * @return array<string, mixed>
     */
    private static function validation(array $errors): array
    {
        return [
            'ok'     => false,
            'reason' => 'validation',
            'errors' => $errors,
        ];
    }

    private static function slugExists(string $slug, int $excludeId = 0): bool
    {
        $row = Database::fetch(
            'SELECT id FROM nv_courses WHERE slug = ? AND id <> ? LIMIT 1',
            [$slug, $excludeId]
        );

        return $row !== null;
    }

    private static function isDuplicateKey(PDOException $exception): bool
    {
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        return $exception->getCode() === '23000' || $driverCode === 1062;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function publicCourse(array $row, bool $detail): array
    {
        $course = [
            'id'             => (int) $row['id'],
            'title_ar'       => (string) $row['title_ar'],
            'slug'           => (string) $row['slug'],
            'summary_ar'     => (string) $row['summary_ar'],
            'level'          => (string) $row['level'],
            'duration'       => (string) $row['duration'],
            'price'          => self::nullableDecimal($row['price'] ?? null),
            'discount_price' => self::nullableDecimal($row['discount_price'] ?? null),
            'discount_starts_at' => substr((string) ($row['discount_starts_at'] ?? ''), 0, 10) ?: null,
            'discount_ends_at'   => substr((string) ($row['discount_ends_at'] ?? ''), 0, 10) ?: null,
            'is_free'        => (int) ($row['is_free'] ?? 0) === 1,
            'is_featured'    => (int) ($row['is_featured'] ?? 0) === 1,
            'price_visible'  => (int) ($row['price_visible'] ?? 1) === 1,
            'sales_enabled'  => (int) ($row['sales_enabled'] ?? 1) === 1,
            'enrollment_open' => (int) ($row['enrollment_open'] ?? 1) === 1,
            'views_count'    => (int) ($row['views_count'] ?? 0),
            'lesson_count'   => (int) ($row['lesson_count'] ?? 0),
            'total_seconds'  => (int) ($row['total_seconds'] ?? 0),
            'instructor_id'  => isset($row['instructor_id']) && $row['instructor_id'] !== null
                ? (int) $row['instructor_id']
                : null,
            'instructor_name' => self::instructorName($row),
            'sort_order'     => (int) ($row['sort_order'] ?? 0),
            'image_url'      => self::nullableString($row['image_path'] ?? null),
            'cover_url'      => CourseMedia::coverUrl((int) $row['id'], self::nullableString($row['image_path'] ?? null)),
            'status'         => (string) $row['status'],
            'created_at'     => (string) $row['created_at'],
            'updated_at'     => (string) $row['updated_at'],
        ];

        if ($detail) {
            $course['description_ar'] = self::nullableString($row['description_ar'] ?? null);
            $course['cover_path'] = CourseMedia::isCoverPath((string) ($row['image_path'] ?? ''))
                ? (string) $row['image_path']
                : null;
            $course['categories'] = AdminCourseCategories::forCourse((int) $row['id']);
            $course['category_ids'] = AdminCourseCategories::idsForCourse((int) $row['id']);
        }

        return $course;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function instructorName(array $row): string
    {
        $first = trim((string) ($row['instructor_first_name'] ?? ''));
        $last  = trim((string) ($row['instructor_last_name'] ?? ''));

        return trim($first . ' ' . $last);
    }

    /**
     * @param mixed $value
     */
    private static function nullableString($value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = (string) $value;

        return $value === '' ? null : $value;
    }

    /**
     * @param mixed $value
     */
    private static function nullableDecimal($value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }

    /**
     * @param mixed $value
     */
    private static function scalarValue($value): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        return trim((string) $value);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{valid: bool, where: string, params: array<int, mixed>, page: int, per_page: int}
     */
    private static function normalizeFilters(array $filters): array
    {
        $page    = self::positiveInt($filters['page'] ?? null, 1);
        $perPage = min(
            self::MAX_PER_PAGE,
            self::positiveInt($filters['per_page'] ?? null, self::DEFAULT_PER_PAGE)
        );

        $valid  = true;
        $search = '';
        $status = '';
        $level  = '';

        if (array_key_exists('search', $filters)) {
            $value = $filters['search'];

            if ($value === null) {
                $value = '';
            }

            if (!is_scalar($value)) {
                $valid = false;
            } else {
                $search = mb_substr(trim((string) $value), 0, self::MAX_SEARCH_LENGTH);
            }
        }

        if (array_key_exists('status', $filters) && $filters['status'] !== null) {
            $value = $filters['status'];

            if (!is_scalar($value)) {
                $valid = false;
            } else {
                $status = strtolower(trim((string) $value));
            }
        }

        if (array_key_exists('level', $filters) && $filters['level'] !== null) {
            $value = $filters['level'];

            if (!is_scalar($value)) {
                $valid = false;
            } else {
                $level = strtolower(trim((string) $value));
            }
        }

        if ($status !== '' && !in_array($status, self::STATUSES, true)) {
            $status = '';
        }

        if ($level !== '' && !in_array($level, self::LEVELS, true)) {
            $level = '';
        }

        $where  = [];
        $params = [];

        if ($search !== '') {
            $like = '%' . self::escapeLike($search) . '%';
            $where[] = "(c.title_ar LIKE ? OR c.slug LIKE ?)";
            $params[] = $like;
            $params[] = $like;
        }

        if ($status !== '') {
            $where[]  = 'c.status = ?';
            $params[] = $status;
        }

        if ($level !== '') {
            $where[]  = 'c.level = ?';
            $params[] = $level;
        }

        return [
            'valid'    => $valid,
            'where'    => $where === [] ? '' : 'WHERE ' . implode(' AND ', $where),
            'params'   => $params,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{valid: bool, where: string, params: array<int, mixed>, page: int, per_page: int, order: string}
     */
    private static function normalizePublicFilters(array $filters): array
    {
        $valid  = true;
        $search = '';
        $level  = '';
        $category = '';
        $price    = '';
        $duration = '';
        $sort     = '';

        $page = self::positiveInt($filters['page'] ?? null, 1);

        foreach (['search', 'level', 'category', 'price', 'duration', 'sort'] as $key) {
            if (!array_key_exists($key, $filters) || $filters[$key] === null) {
                continue;
            }

            $value = $filters[$key];

            if (!is_scalar($value)) {
                $valid = false;
                continue;
            }

            $value = trim((string) $value);

            switch ($key) {
                case 'search':
                    $search = mb_substr($value, 0, self::MAX_SEARCH_LENGTH);
                    break;
                case 'level':
                    $level = strtolower($value);
                    break;
                case 'category':
                    $category = strtolower($value);
                    break;
                case 'price':
                    $price = strtolower($value);
                    break;
                case 'duration':
                    $duration = strtolower($value);
                    break;
                case 'sort':
                    $sort = strtolower($value);
                    break;
            }
        }

        if ($level !== '' && !in_array($level, self::LEVELS, true)) {
            $level = '';
        }

        if ($category !== ''
            && (mb_strlen($category) > self::MAX_SLUG_LENGTH
                || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $category) !== 1)
        ) {
            $valid = false;
        }

        if (!in_array($price, ['', 'free', 'paid'], true)) {
            $price = '';
        }

        if (!in_array($duration, ['', 'short', 'medium', 'long'], true)) {
            $duration = '';
        }

        $orders = [
            'default' => 'c.sort_order ASC, c.id DESC',
            'newest'  => 'c.created_at DESC, c.id DESC',
            'views'   => 'c.views_count DESC, c.id DESC',
        ];

        $order = $orders[$sort] ?? $orders['default'];

        $where  = [];
        $params = [];

        if ($search !== '') {
            $like = '%' . self::escapeLike($search) . '%';
            $where[] = "(c.title_ar LIKE ? OR c.slug LIKE ?
                OR EXISTS (SELECT 1 FROM nv_users u
                    WHERE u.id = c.instructor_id
                      AND (u.first_name LIKE ? OR u.last_name LIKE ?))
                OR EXISTS (SELECT 1 FROM nv_course_category cc
                    INNER JOIN nv_course_categories cat ON cat.id = cc.category_id
                    WHERE cc.course_id = c.id
                      AND cat.title_ar LIKE ?))";

            for ($index = 0; $index < 5; $index++) {
                $params[] = $like;
            }
        }

        if ($level !== '') {
            $where[]  = 'c.level = ?';
            $params[] = $level;
        }

        if ($category !== '') {
            $where[]  = 'EXISTS (SELECT 1 FROM nv_course_category cc
                INNER JOIN nv_course_categories cat ON cat.id = cc.category_id
                WHERE cc.course_id = c.id AND cat.slug = ?)';
            $params[] = $category;
        }

        if ($price === 'free') {
            $where[] = 'c.is_free = 1';
        } elseif ($price === 'paid') {
            $where[] = 'c.is_free = 0';
        }

        if ($duration !== '') {
            $sum = '(SELECT COALESCE(SUM(l.duration_seconds), 0)
                FROM nv_course_lessons l
                WHERE l.course_id = c.id AND l.is_visible = 1)';

            if ($duration === 'short') {
                $where[] = $sum . ' < 7200';
            } elseif ($duration === 'medium') {
                $where[] = $sum . ' >= 7200 AND ' . $sum . ' < 18000';
            } else {
                $where[] = $sum . ' >= 18000';
            }
        }

        return [
            'valid'    => $valid,
            'where'    => $where === [] ? '' : 'WHERE ' . implode(' AND ', $where),
            'params'   => $params,
            'page'     => $page,
            'per_page' => self::DEFAULT_PER_PAGE,
            'order'    => $order,
        ];
    }

    /**
     * @param mixed $value
     */
    private static function positiveInt($value, int $default): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $parsed = (int) $value;

            return $parsed > 0 ? $parsed : $default;
        }

        return $default;
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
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

        if (!is_int($version) || $version <= 0) {
            return null;
        }

        return $version;
    }

    private static function assertNoActiveTransaction(): void
    {
        if (Database::connection()->inTransaction()) {
            throw new LogicException(
                'AdminCourses write methods must own their transaction.'
            );
        }
    }

    /**
     * @return array{ok: false, reason: string}
     */
    private static function failure(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason];
    }
}
