<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use LogicException;
use PDOException;
use RuntimeException;

/**
 * Administrative learning-path service.
 *
 * Reads authorize with AdminPolicy::actor()/permissions(); writes own their
 * transaction, lock the actor first through AdminPolicy::lockWriteContext()
 * and audit inside the same transaction. Course links are edited incrementally
 * (add, remove, reorder) so a concurrent status change on a course cannot
 * silently drop another link.
 */
final class AdminLearningPaths
{
    public const STATUS_DRAFT     = 'draft';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_ARCHIVED  = 'archived';

    public const LEVEL_BEGINNER     = 'beginner';
    public const LEVEL_INTERMEDIATE = 'intermediate';
    public const LEVEL_ADVANCED     = 'advanced';

    public const DEFAULT_PER_PAGE = 20;
    public const MAX_SEARCH_LENGTH = 100;
    public const MAX_SLUG_LENGTH = 120;
    public const MAX_SORT_ORDER = 999999;
    public const MAX_COURSES_PER_SAVE = 100;

    private const PERM_VIEW   = 'courses.view';
    private const PERM_MANAGE = 'courses.manage';

    /** @var array<int, string> */
    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_PUBLISHED, self::STATUS_ARCHIVED];

    /** @var array<int, string> */
    public const LEVELS = [self::LEVEL_BEGINNER, self::LEVEL_INTERMEDIATE, self::LEVEL_ADVANCED];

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

        $state = self::normalizeFilters($filters);
        $where = $state['where'];
        $params = $state['params'];

        $total = (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_learning_paths p ' . $where,
            $params
        );

        $perPage = (int) config('pagination.admin_paths', self::DEFAULT_PER_PAGE);
        $perPage = max(1, min(100, $perPage));
        $pages   = $total > 0 ? (int) ceil($total / $perPage) : 0;
        $page    = $pages > 0 ? min($state['page'], $pages) : 1;
        $offset  = ($page - 1) * $perPage;

        $rows = $total > 0
            ? Database::fetchAll(
                self::ADMIN_SELECT . ' ' . $where
                . ' ORDER BY p.sort_order ASC, p.id DESC'
                . ' LIMIT ' . $perPage . ' OFFSET ' . $offset,
                $params
            )
            : [];

        return [
            'ok'         => true,
            'items'      => array_map(static fn (array $row): array => self::adminItem($row), $rows),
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
    public static function find(int $actorUserId, int $pathId): array
    {
        $auth = self::authorizeRead($actorUserId);
        if (($auth['ok'] ?? false) !== true) {
            return $auth;
        }

        if ($pathId <= 0) {
            return self::failure('not_found');
        }

        $row = Database::fetch(self::ADMIN_SELECT . ' WHERE p.id = ?', [$pathId]);

        if ($row === null) {
            return self::failure('not_found');
        }

        return ['ok' => true, 'path' => self::adminItem($row)];
    }

    /**
     * Path, its linked courses (any status) and the published courses that can
     * still be added. `$search` narrows the available list only.
     *
     * @return array<string, mixed>
     */
    public static function manage(int $actorUserId, int $pathId, string $search = ''): array
    {
        $found = self::find($actorUserId, $pathId);

        if (($found['ok'] ?? false) !== true) {
            return $found;
        }

        $path = (array) $found['path'];

        $linkedRows = Database::fetchAll(
            'SELECT c.id, c.title_ar, c.title_en, c.slug, c.level, c.status,
                    c.image_path, pc.sort_order
             FROM nv_learning_path_courses pc
             INNER JOIN nv_courses c ON c.id = pc.course_id
             WHERE pc.path_id = ?
             ORDER BY pc.sort_order ASC, c.sort_order ASC, c.id ASC',
            [$pathId]
        );

        $search = trim(mb_substr($search, 0, self::MAX_SEARCH_LENGTH));
        $where  = ['c.status = ?'];
        $params = [AdminCourses::STATUS_PUBLISHED];

        if ($search !== '') {
            $like = '%' . self::escapeLike($search) . '%';
            $where[] = '(c.title_ar LIKE ? OR c.title_en LIKE ? OR c.slug LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $availableRows = Database::fetchAll(
            'SELECT c.id, c.title_ar, c.title_en, c.slug, c.level, c.status,
                    c.image_path
             FROM nv_courses c
             WHERE ' . implode(' AND ', $where) . '
               AND NOT EXISTS (SELECT 1 FROM nv_learning_path_courses pc
                               WHERE pc.path_id = ? AND pc.course_id = c.id)
             ORDER BY c.sort_order ASC, c.title_ar ASC, c.id DESC
             LIMIT 60',
            array_merge($params, [$pathId])
        );

        return [
            'ok'        => true,
            'path'      => $path,
            'linked'    => array_map(static fn (array $row): array => self::courseItem($row), $linkedRows),
            'available' => array_map(static fn (array $row): array => self::courseItem($row), $availableRows),
        ];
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
                    'INSERT INTO nv_learning_paths
                        (title_ar, title_en, slug, summary_ar, summary_en,
                         description_ar, description_en, image_path, level,
                         estimated_duration, category_id, status, sort_order,
                         created_by, updated_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $values['title_ar'],
                        $values['title_en'],
                        $values['slug'],
                        $values['summary_ar'],
                        $values['summary_en'],
                        $values['description_ar'],
                        $values['description_en'],
                        $values['image_path'],
                        $values['level'],
                        $values['estimated_duration'],
                        $values['category_id'],
                        $values['status'],
                        $values['sort_order'],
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
                throw new RuntimeException('Learning path creation affected an unexpected row count.');
            }

            $pathId = Database::lastInsertId();

            AdminAudit::record(
                $actorUserId,
                AdminAudit::LEARNING_PATH_CREATED,
                $pathId,
                ['fields' => self::auditFields($values)]
            );

            return ['ok' => true, 'changed' => true, 'id' => $pathId];
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function update(int $actorUserId, int $pathId, array $input): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if ($pathId <= 0) {
            return self::failure('not_found');
        }

        return Database::transaction(static function () use ($actorUserId, $pathId, $input): array {
            $auth = self::authorizeWrite($actorUserId);
            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            $current = Database::fetch(
                'SELECT * FROM nv_learning_paths WHERE id = ? FOR UPDATE',
                [$pathId]
            );

            if ($current === null) {
                return self::failure('not_found');
            }

            $normalized = self::normalizeInput($input);
            if (($normalized['ok'] ?? false) !== true) {
                return $normalized;
            }

            $values = $normalized['values'];

            if (self::slugExists($values['slug'], $pathId)) {
                return self::validation(['slug' => 'slug_taken']);
            }

            $changes = self::changedFields($current, $values);

            if ($changes === []) {
                return ['ok' => true, 'changed' => false, 'id' => $pathId];
            }

            $affected = Database::execute(
                'UPDATE nv_learning_paths
                 SET title_ar = ?, title_en = ?, slug = ?, summary_ar = ?,
                     summary_en = ?, description_ar = ?, description_en = ?,
                     image_path = ?, level = ?, estimated_duration = ?,
                     category_id = ?, status = ?, sort_order = ?, updated_by = ?
                 WHERE id = ?',
                [
                    $values['title_ar'],
                    $values['title_en'],
                    $values['slug'],
                    $values['summary_ar'],
                    $values['summary_en'],
                    $values['description_ar'],
                    $values['description_en'],
                    $values['image_path'],
                    $values['level'],
                    $values['estimated_duration'],
                    $values['category_id'],
                    $values['status'],
                    $values['sort_order'],
                    $actorUserId,
                    $pathId,
                ]
            );

            if ($affected !== 1) {
                throw new RuntimeException('Learning path update affected an unexpected row count.');
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::LEARNING_PATH_UPDATED,
                $pathId,
                ['fields' => $changes]
            );

            return ['ok' => true, 'changed' => true, 'id' => $pathId];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public static function setStatus(int $actorUserId, int $pathId, string $status): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if ($pathId <= 0) {
            return self::failure('not_found');
        }

        $status = strtolower(trim($status));

        return Database::transaction(static function () use ($actorUserId, $pathId, $status): array {
            $auth = self::authorizeWrite($actorUserId);
            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            if (!in_array($status, self::STATUSES, true)) {
                return self::validation(['status' => 'invalid_option']);
            }

            $current = Database::fetch(
                'SELECT id, status FROM nv_learning_paths WHERE id = ? FOR UPDATE',
                [$pathId]
            );

            if ($current === null) {
                return self::failure('not_found');
            }

            $oldStatus = (string) $current['status'];

            if ($oldStatus === $status) {
                return ['ok' => true, 'changed' => false, 'id' => $pathId];
            }

            $affected = Database::execute(
                'UPDATE nv_learning_paths SET status = ?, updated_by = ? WHERE id = ?',
                [$status, $actorUserId, $pathId]
            );

            if ($affected !== 1) {
                throw new RuntimeException('Learning path status update affected an unexpected row count.');
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::LEARNING_PATH_STATUS_UPDATE,
                $pathId,
                ['old_status' => $oldStatus, 'new_status' => $status]
            );

            return ['ok' => true, 'changed' => true, 'id' => $pathId];
        });
    }

    /**
     * Append one or more published courses to the path. Duplicate links are
     * ignored, never rejected, so re-submitting a selection is harmless.
     *
     * @param mixed $ids Raw request value.
     * @return array<string, mixed>
     */
    public static function addCourses(int $actorUserId, int $pathId, $ids): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if ($pathId <= 0) {
            return self::failure('not_found');
        }

        $courseIds = self::normalizeIds($ids);
        if ($courseIds === null) {
            return self::validation(['courses' => 'invalid_option']);
        }

        return Database::transaction(static function () use ($actorUserId, $pathId, $courseIds): array {
            $auth = self::authorizeWrite($actorUserId);
            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            $path = Database::fetch(
                'SELECT id FROM nv_learning_paths WHERE id = ? FOR UPDATE',
                [$pathId]
            );

            if ($path === null) {
                return self::failure('not_found');
            }

            $existing = array_map('intval', array_column(
                Database::fetchAll(
                    'SELECT course_id FROM nv_learning_path_courses WHERE path_id = ? FOR UPDATE',
                    [$pathId]
                ),
                'course_id'
            ));

            $allowed = self::publishedCourseIds($courseIds);

            if (count($allowed) !== count($courseIds)) {
                return self::validation(['courses' => 'invalid_option']);
            }

            $toAdd = array_values(array_diff($courseIds, $existing));

            if ($toAdd === []) {
                return ['ok' => true, 'changed' => false, 'added' => 0, 'id' => $pathId];
            }

            $maxOrder = (int) Database::scalar(
                'SELECT COALESCE(MAX(sort_order), 0) FROM nv_learning_path_courses WHERE path_id = ?',
                [$pathId]
            );

            foreach ($toAdd as $index => $courseId) {
                Database::execute(
                    'INSERT INTO nv_learning_path_courses (path_id, course_id, sort_order)
                     VALUES (?, ?, ?)',
                    [$pathId, $courseId, $maxOrder + $index + 1]
                );
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::LEARNING_PATH_COURSES_UPDATE,
                $pathId,
                ['fields' => ['courses']]
            );

            return ['ok' => true, 'changed' => true, 'added' => count($toAdd), 'id' => $pathId];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public static function removeCourse(int $actorUserId, int $pathId, int $courseId): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if ($pathId <= 0 || $courseId <= 0) {
            return self::failure('not_found');
        }

        return Database::transaction(static function () use ($actorUserId, $pathId, $courseId): array {
            $auth = self::authorizeWrite($actorUserId);
            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            $path = Database::fetch(
                'SELECT id FROM nv_learning_paths WHERE id = ? FOR UPDATE',
                [$pathId]
            );

            if ($path === null) {
                return self::failure('not_found');
            }

            $affected = Database::execute(
                'DELETE FROM nv_learning_path_courses WHERE path_id = ? AND course_id = ?',
                [$pathId, $courseId]
            );

            if ($affected !== 1) {
                return ['ok' => true, 'changed' => false, 'id' => $pathId];
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::LEARNING_PATH_COURSES_UPDATE,
                $pathId,
                ['fields' => ['courses']]
            );

            return ['ok' => true, 'changed' => true, 'id' => $pathId];
        });
    }

    /**
     * Persist a new order. The submitted list must be exactly the current set
     * of linked courses; partial or foreign lists are rejected.
     *
     * @param mixed $ids Raw request value.
     * @return array<string, mixed>
     */
    public static function reorderCourses(int $actorUserId, int $pathId, $ids): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if ($pathId <= 0) {
            return self::failure('not_found');
        }

        $courseIds = self::normalizeIds($ids);
        if ($courseIds === null) {
            return self::validation(['order' => 'invalid_option']);
        }

        return Database::transaction(static function () use ($actorUserId, $pathId, $courseIds): array {
            $auth = self::authorizeWrite($actorUserId);
            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            $path = Database::fetch(
                'SELECT id FROM nv_learning_paths WHERE id = ? FOR UPDATE',
                [$pathId]
            );

            if ($path === null) {
                return self::failure('not_found');
            }

            $rows = Database::fetchAll(
                'SELECT course_id FROM nv_learning_path_courses
                 WHERE path_id = ?
                 ORDER BY sort_order ASC, course_id ASC
                 FOR UPDATE',
                [$pathId]
            );

            $current = array_map('intval', array_column($rows, 'course_id'));
            $next    = $courseIds;

            $original = $current;
            $sortedCurrent = $current;
            sort($sortedCurrent);
            sort($next);

            if ($sortedCurrent !== $next) {
                return self::validation(['order' => 'invalid_option']);
            }

            $ordered = array_values(array_unique($courseIds));

            if ($original === $ordered) {
                return ['ok' => true, 'changed' => false, 'id' => $pathId];
            }

            foreach ($ordered as $index => $courseId) {
                Database::execute(
                    'UPDATE nv_learning_path_courses SET sort_order = ?
                     WHERE path_id = ? AND course_id = ?',
                    [$index + 1, $pathId, $courseId]
                );
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::LEARNING_PATH_COURSES_UPDATE,
                $pathId,
                ['fields' => ['order']]
            );

            return ['ok' => true, 'changed' => true, 'id' => $pathId];
        });
    }

    /**
     * Serve a stored cover. Published paths are public; drafts and archived
     * paths only for an actor with courses.view.
     *
     * @return array{path: string, mime: string, name: string}|null
     */
    public static function coverForServing(int $pathId, int $actorUserId): ?array
    {
        if ($pathId <= 0) {
            return null;
        }

        $row = Database::fetch(
            'SELECT image_path, status FROM nv_learning_paths WHERE id = ?',
            [$pathId]
        );

        if ($row === null || !CourseMedia::isPathCoverPath((string) ($row['image_path'] ?? ''))) {
            return null;
        }

        if ((string) $row['status'] !== self::STATUS_PUBLISHED
            && !self::hasAdminView($actorUserId)
        ) {
            return null;
        }

        $absolute = CourseMedia::absolutePath((string) $row['image_path']);

        if ($absolute === null) {
            return null;
        }

        return ['path' => $absolute, 'mime' => 'image/webp', 'name' => 'path-cover.webp'];
    }

    private const ADMIN_SELECT =
        'SELECT p.*,
                cat.slug AS category_slug,
                cat.title_ar AS category_title_ar,
                cat.title_en AS category_title_en,
                (SELECT COUNT(*) FROM nv_learning_path_courses pc
                 WHERE pc.path_id = p.id) AS courses_count,
                (SELECT COUNT(*) FROM nv_learning_path_courses pc
                 INNER JOIN nv_courses c ON c.id = pc.course_id
                 WHERE pc.path_id = p.id AND c.status = \'published\') AS published_courses_count
         FROM nv_learning_paths p
         LEFT JOIN nv_course_categories cat ON cat.id = p.category_id';

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function adminItem(array $row): array
    {
        $id     = (int) ($row['id'] ?? 0);
        $status = (string) ($row['status'] ?? self::STATUS_DRAFT);
        $level  = (string) ($row['level'] ?? self::LEVEL_BEGINNER);

        $tones = [
            self::STATUS_PUBLISHED => 'ok',
            self::STATUS_DRAFT     => 'warn',
            self::STATUS_ARCHIVED  => 'fail',
        ];

        $toggle = $status === self::STATUS_PUBLISHED ? self::STATUS_DRAFT : self::STATUS_PUBLISHED;

        return [
            'id'                    => $id,
            'title'                 => self::localized($row, 'title_ar', 'title_en'),
            'title_ar'              => (string) ($row['title_ar'] ?? ''),
            'title_en'              => (string) ($row['title_en'] ?? ''),
            'slug'                  => (string) ($row['slug'] ?? ''),
            'summary'               => self::localized($row, 'summary_ar', 'summary_en'),
            'summary_ar'            => (string) ($row['summary_ar'] ?? ''),
            'summary_en'            => (string) ($row['summary_en'] ?? ''),
            'description_ar'        => (string) ($row['description_ar'] ?? ''),
            'description_en'        => (string) ($row['description_en'] ?? ''),
            'image_path'            => (string) ($row['image_path'] ?? ''),
            'image_url'             => CourseMedia::pathCoverUrl($id, self::nullable($row['image_path'] ?? null)),
            'level'                 => $level,
            'level_label'           => (string) __('admin.courses.levels.' . $level),
            'estimated_duration'    => (string) ($row['estimated_duration'] ?? ''),
            'category_id'           => (int) ($row['category_id'] ?? 0),
            'category_title'        => (string) ($row['category_slug'] ?? '') === ''
                ? ''
                : self::localized($row, 'category_title_ar', 'category_title_en'),
            'status'                => $status,
            'status_label'          => (string) __('admin.courses.status.' . $status),
            'status_tone'           => $tones[$status] ?? '',
            'toggle_action'         => $toggle,
            'toggle_label'          => $toggle === self::STATUS_PUBLISHED
                ? (string) __('admin.courses.actions.publish')
                : (string) __('admin.courses.actions.unpublish'),
            'sort_order'            => (int) ($row['sort_order'] ?? 0),
            'courses_count'         => (int) ($row['courses_count'] ?? 0),
            'published_courses_count' => (int) ($row['published_courses_count'] ?? 0),
            'created_at'            => (string) ($row['created_at'] ?? ''),
            'updated_at'            => (string) ($row['updated_at'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function courseItem(array $row): array
    {
        $id    = (int) ($row['id'] ?? 0);
        $level = (string) ($row['level'] ?? '');
        $status = (string) ($row['status'] ?? '');

        return [
            'id'          => $id,
            'title'       => self::localized($row, 'title_ar', 'title_en'),
            'slug'        => (string) ($row['slug'] ?? ''),
            'level_label' => $level === '' ? '' : (string) __('admin.courses.levels.' . $level),
            'status'      => $status,
            'status_label'=> $status === '' ? '' : (string) __('admin.courses.status.' . $status),
            'is_published'=> $status === AdminCourses::STATUS_PUBLISHED,
            'cover_url'   => CourseMedia::coverUrl($id, self::nullable($row['image_path'] ?? null)),
            'sort_order'  => (int) ($row['sort_order'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{where: string, params: array<int, string>, page: int}
     */
    private static function normalizeFilters(array $filters): array
    {
        $where  = [];
        $params = [];

        $search = isset($filters['search']) && is_scalar($filters['search'])
            ? trim(mb_substr((string) $filters['search'], 0, self::MAX_SEARCH_LENGTH))
            : '';

        $status = isset($filters['status']) && is_scalar($filters['status'])
            ? strtolower(trim((string) $filters['status']))
            : '';

        $level = isset($filters['level']) && is_scalar($filters['level'])
            ? strtolower(trim((string) $filters['level']))
            : '';

        if ($search !== '') {
            $like = '%' . self::escapeLike($search) . '%';
            $where[] = '(p.title_ar LIKE ? OR p.title_en LIKE ? OR p.slug LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        if ($status !== '' && in_array($status, self::STATUSES, true)) {
            $where[] = 'p.status = ?';
            $params[] = $status;
        }

        if ($level !== '' && in_array($level, self::LEVELS, true)) {
            $where[] = 'p.level = ?';
            $params[] = $level;
        }

        $page = isset($filters['page']) && is_scalar($filters['page'])
            ? max(1, (int) $filters['page'])
            : 1;

        return [
            'where'  => $where === [] ? '' : 'WHERE ' . implode(' AND ', $where),
            'params' => $params,
            'page'   => $page,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function normalizeInput(array $input): array
    {
        $errors = [];

        $titleAr = self::scalar($input['title_ar'] ?? '');
        $titleEn = self::scalar($input['title_en'] ?? '');
        $slug    = strtolower(self::scalar($input['slug'] ?? ''));
        $sumAr   = self::scalar($input['summary_ar'] ?? '');
        $sumEn   = self::scalar($input['summary_en'] ?? '');
        $descAr  = self::scalar($input['description_ar'] ?? '');
        $descEn  = self::scalar($input['description_en'] ?? '');
        $level   = strtolower(self::scalar($input['level'] ?? ''));
        $estimate = self::scalar($input['estimated_duration'] ?? '');
        $status  = strtolower(self::scalar($input['status'] ?? ''));
        $image   = self::scalar($input['image_path'] ?? '');
        $sort    = self::normalizeSortOrder($input['sort_order'] ?? '');
        $categoryId = self::normalizeCategoryId($input['category_id'] ?? '');

        if ($titleAr === '') {
            $errors['title_ar'] = 'required';
        } elseif (mb_strlen($titleAr) > 160) {
            $errors['title_ar'] = 'too_long';
        }

        if (mb_strlen($titleEn) > 160) {
            $errors['title_en'] = 'too_long';
        }

        if ($slug === '') {
            $errors['slug'] = 'required';
        } elseif (mb_strlen($slug) > self::MAX_SLUG_LENGTH
            || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1
        ) {
            $errors['slug'] = 'slug_format';
        }

        if (mb_strlen($sumAr) > 300) {
            $errors['summary_ar'] = 'too_long';
        }

        if (mb_strlen($sumEn) > 300) {
            $errors['summary_en'] = 'too_long';
        }

        if (mb_strlen($descAr) > 5000) {
            $errors['description_ar'] = 'too_long';
        }

        if (mb_strlen($descEn) > 5000) {
            $errors['description_en'] = 'too_long';
        }

        if ($level === '') {
            $level = self::LEVEL_BEGINNER;
        }

        if (!in_array($level, self::LEVELS, true)) {
            $errors['level'] = 'invalid_option';
        }

        if (mb_strlen($estimate) > 60) {
            $errors['estimated_duration'] = 'too_long';
        }

        if ($sort === false) {
            $errors['sort_order'] = 'invalid_order';
        }

        if ($categoryId === false) {
            $errors['category_id'] = 'invalid_option';
        } elseif ($categoryId !== null && !self::categoryExists((int) $categoryId)) {
            $errors['category_id'] = 'invalid_option';
        }

        if ($image !== '' && !CourseMedia::isPathCoverPath($image)) {
            $errors['image'] = 'invalid_option';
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
                'title_ar'           => $titleAr,
                'title_en'           => $titleEn,
                'slug'               => $slug,
                'summary_ar'         => $sumAr,
                'summary_en'         => $sumEn,
                'description_ar'     => $descAr === '' ? null : $descAr,
                'description_en'     => $descEn === '' ? null : $descEn,
                'image_path'         => $image === '' ? null : $image,
                'level'              => $level,
                'estimated_duration' => $estimate,
                'category_id'        => $categoryId,
                'status'             => $status,
                'sort_order'         => $sort === false ? 0 : $sort,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @return array<int, string>
     */
    private static function auditFields(array $values): array
    {
        $fields = [
            'title_ar',
            'title_en',
            'slug',
            'summary_ar',
            'summary_en',
            'description_ar',
            'description_en',
            'level',
            'estimated_duration',
            'category',
            'status',
            'sort_order',
        ];

        if (($values['image_path'] ?? null) !== null) {
            $fields[] = 'image';
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $values
     * @return array<int, string>
     */
    private static function changedFields(array $current, array $values): array
    {
        $changes = [];
        $map = [
            'title_ar'           => 'title_ar',
            'title_en'           => 'title_en',
            'slug'               => 'slug',
            'summary_ar'         => 'summary_ar',
            'summary_en'         => 'summary_en',
            'description_ar'     => 'description_ar',
            'description_en'     => 'description_en',
            'image_path'         => 'image',
            'level'              => 'level',
            'estimated_duration' => 'estimated_duration',
            'category_id'        => 'category',
            'status'             => 'status',
            'sort_order'         => 'sort_order',
        ];

        foreach ($map as $column => $field) {
            $old = $current[$column] ?? null;
            $new = $values[$column] ?? null;

            if ($old === null || $new === null) {
                if ($old !== $new) {
                    $changes[] = $field;
                }

                continue;
            }

            if ((string) $old !== (string) $new) {
                $changes[] = $field;
            }
        }

        return array_values(array_unique($changes));
    }

    /**
     * @param mixed $ids
     * @return array<int, int>|null
     */
    private static function normalizeIds($ids): ?array
    {
        if (!is_array($ids)) {
            return null;
        }

        $result = [];

        foreach ($ids as $id) {
            if (!is_scalar($id) || preg_match('/^\d{1,10}$/', trim((string) $id)) !== 1) {
                return null;
            }

            $value = (int) $id;

            if ($value <= 0) {
                return null;
            }

            $result[$value] = $value;
        }

        if (count($result) > self::MAX_COURSES_PER_SAVE) {
            return null;
        }

        return array_values($result);
    }

    /**
     * @param array<int, int> $courseIds
     * @return array<int, int>
     */
    private static function publishedCourseIds(array $courseIds): array
    {
        if ($courseIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($courseIds), '?'));
        $rows = Database::fetchAll(
            'SELECT id FROM nv_courses
             WHERE status = ? AND id IN (' . $placeholders . ')',
            array_merge([AdminCourses::STATUS_PUBLISHED], $courseIds)
        );

        return array_map('intval', array_column($rows, 'id'));
    }

    private static function categoryExists(int $categoryId): bool
    {
        return (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_course_categories WHERE id = ? AND is_active = 1',
            [$categoryId]
        ) === 1;
    }

    private static function slugExists(string $slug, int $excludeId = 0): bool
    {
        $count = (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_learning_paths WHERE slug = ? AND id <> ?',
            [$slug, $excludeId]
        );

        return $count > 0;
    }

    private static function normalizeSortOrder($value)
    {
        if ($value === null || $value === '') {
            return 0;
        }

        if (!is_scalar($value)) {
            return false;
        }

        $value = trim((string) $value);

        if ($value === '' || preg_match('/^\d{1,6}$/', $value) !== 1) {
            return false;
        }

        $number = (int) $value;

        return $number <= self::MAX_SORT_ORDER ? $number : false;
    }

    /**
     * @param mixed $value
     * @return int|null|false
     */
    private static function normalizeCategoryId($value)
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

        if (preg_match('/^\d{1,10}$/', $value) !== 1) {
            return false;
        }

        $id = (int) $value;

        return $id > 0 ? $id : false;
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

    private static function hasAdminView(int $actorUserId): bool
    {
        if ($actorUserId <= 0) {
            return false;
        }

        $auth = self::authorizeRead($actorUserId);

        return ($auth['ok'] ?? false) === true;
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
                'AdminLearningPaths write methods must own their transaction.'
            );
        }
    }

    private static function isDuplicateKey(PDOException $exception): bool
    {
        return (string) $exception->getCode() === '23000'
            || ($exception->errorInfo[1] ?? 0) === 1062;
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

    private static function scalar($value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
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

    private static function nullable($value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
