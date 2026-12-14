<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use RuntimeException;
use Throwable;

/**
 * Learning path stages ("stations" inside a learning path), Phase 27.
 * Admin writes require courses.manage via AdminPolicy; public reads return
 * only published stages with published courses.
 */
final class PathStages
{
    private static ?bool $supported = null;

    public static function supports(): bool
    {
        if (self::$supported === null) {
            try {
                self::$supported = Schema::hasTable('nv_learning_path_stages')
                    && Schema::hasTable('nv_learning_path_stage_courses');
            } catch (Throwable $exception) {
                self::$supported = false;
            }
        }

        return self::$supported;
    }

    /** @param array<string, mixed> $actor */
    private static function canManage(array $actor): bool
    {
        $permissions = AdminPolicy::permissions($actor);

        return AdminPolicy::canAccessAdmin($actor, $permissions)
            && in_array('courses.manage', $permissions, true);
    }

    /**
     * Public published stages with their published courses in order.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function publicStages(int $pathId): array
    {
        if ($pathId <= 0 || !self::supports()) {
            return [];
        }

        $stages = self::rowsForPath($pathId, true);
        $status = AdminCourses::STATUS_PUBLISHED;

        foreach ($stages as &$stage) {
            $rows = Database::fetchAll(
                'SELECT c.id, c.title_ar, c.slug, c.summary_ar, c.level, c.image_path,
                        c.is_free, c.sort_order, sc.sort_order AS stage_order
                 FROM nv_learning_path_stage_courses sc
                 INNER JOIN nv_courses c ON c.id = sc.course_id
                 WHERE sc.stage_id = ? AND c.status = ?
                 ORDER BY sc.sort_order ASC, c.sort_order ASC, c.id ASC',
                [(int) $stage['id'], $status]
            );
            $stage['courses'] = array_map(static function (array $row): array {
                $id = (int) $row['id'];
                return [
                    'id'         => $id,
                    'title'      => (string) $row['title_ar'],
                    'summary'    => (string) ($row['summary_ar'] ?? ''),
                    'url'        => url('courses/' . (string) $row['slug']),
                    'cover_url'  => CourseMedia::coverUrl($id, self::nullable($row['image_path'] ?? null)),
                    'level'      => (string) ($row['level'] ?? ''),
                    'level_label'=> (string) ($row['level'] ?? '') !== ''
                        ? (string) __('admin.courses.levels.' . (string) $row['level'])
                        : '',
                    'is_free'    => (int) ($row['is_free'] ?? 0) === 1,
                ];
            }, $rows);
        }
        unset($stage);

        return $stages;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function rowsForPath(int $pathId, bool $publishedOnly): array
    {
        $sql = 'SELECT id, path_id, title_ar, description_ar, target_skills, prerequisites_ar,
                       sort_order, is_published, created_at, updated_at
                FROM nv_learning_path_stages
                WHERE path_id = ?';
        if ($publishedOnly) {
            $sql .= ' AND is_published = 1';
        }
        $sql .= ' ORDER BY sort_order ASC, id ASC';

        $rows = Database::fetchAll($sql, [$pathId]);

        return array_map(static function (array $row): array {
            return [
                'id'               => (int) $row['id'],
                'path_id'          => (int) $row['path_id'],
                'title'            => (string) $row['title_ar'],
                'description'      => (string) ($row['description_ar'] ?? ''),
                'target_skills'    => self::splitList((string) ($row['target_skills'] ?? '')),
                'target_skills_raw'=> (string) ($row['target_skills'] ?? ''),
                'prerequisites'    => self::splitList((string) ($row['prerequisites_ar'] ?? '')),
                'prerequisites_raw'=> (string) ($row['prerequisites_ar'] ?? ''),
                'sort_order'       => (int) $row['sort_order'],
                'is_published'     => (int) $row['is_published'] === 1,
            ];
        }, $rows);
    }

    /**
     * @return array<int, string>
     */
    public static function splitList(string $value): array
    {
        $parts = preg_split('/[\r\n,،]+/u', $value) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part !== '') {
                $out[] = $part;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Admin editor data for one path.
     *
     * @return array<string, mixed>
     */
    public static function adminData(int $actorUserId, int $pathId): array
    {
        if ($actorUserId <= 0) {
            return ['ok' => false, 'reason' => 'forbidden'];
        }
        $actor = AdminPolicy::actor($actorUserId);
        if ($actor === null) {
            return ['ok' => false, 'reason' => 'forbidden'];
        }
        $permissions = AdminPolicy::permissions($actor);
        if (!AdminPolicy::canAccessAdmin($actor, $permissions)
            || !in_array('courses.view', $permissions, true)
        ) {
            return ['ok' => false, 'reason' => 'forbidden'];
        }
        if (!self::supports()) {
            return ['ok' => false, 'reason' => 'unavailable'];
        }

        $path = Database::fetch(
            'SELECT id, title_ar, slug, status FROM nv_learning_paths WHERE id = ? LIMIT 1',
            [$pathId]
        );
        if (!is_array($path)) {
            return ['ok' => false, 'reason' => 'not_found'];
        }

        $stages = self::rowsForPath($pathId, false);
        $linksMap = [];
        if ($stages !== []) {
            $ids = array_map(static fn (array $s): int => (int) $s['id'], $stages);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $links = Database::fetchAll(
                "SELECT sc.stage_id, sc.course_id, sc.sort_order, c.title_ar, c.status
                 FROM nv_learning_path_stage_courses sc
                 INNER JOIN nv_courses c ON c.id = sc.course_id
                 WHERE sc.stage_id IN ($placeholders)
                 ORDER BY sc.sort_order ASC, c.id ASC",
                $ids
            );
            foreach ($links as $link) {
                $linksMap[(int) $link['stage_id']][] = [
                    'id'    => (int) $link['course_id'],
                    'title' => (string) $link['title_ar'],
                    'is_published' => (string) $link['status'] === AdminCourses::STATUS_PUBLISHED,
                ];
            }
        }
        foreach ($stages as &$stage) {
            $stage['courses'] = $linksMap[(int) $stage['id']] ?? [];
        }
        unset($stage);

        $courses = Database::fetchAll(
            'SELECT id, title_ar, status FROM nv_courses ORDER BY title_ar ASC, id ASC LIMIT 500'
        );

        return [
            'ok'          => true,
            'path'        => [
                'id'    => (int) $path['id'],
                'title' => (string) $path['title_ar'],
                'slug'  => (string) $path['slug'],
            ],
            'stages'      => $stages,
            'courses'     => array_map(static fn (array $c): array => [
                'id'    => (int) $c['id'],
                'title' => (string) $c['title_ar'],
                'is_published' => (string) $c['status'] === AdminCourses::STATUS_PUBLISHED,
            ], $courses),
            'can_manage'  => self::canManage($actor),
        ];
    }

    /**
     * Create or update a stage with ordered course links.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function saveStage(int $actorUserId, int $pathId, int $stageId, array $input): array
    {
        if (!self::supports()) {
            return ['ok' => false, 'reason' => 'unavailable'];
        }
        $actor = AdminPolicy::actor($actorUserId);
        if ($actor === null || !self::canManage($actor)) {
            return ['ok' => false, 'reason' => 'forbidden'];
        }

        $path = Database::fetch('SELECT id FROM nv_learning_paths WHERE id = ? LIMIT 1', [$pathId]);
        if ($path === null) {
            return ['ok' => false, 'reason' => 'not_found'];
        }

        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 160) {
            return ['ok' => false, 'reason' => 'validation', 'error' => 'invalid_title'];
        }
        $description = trim((string) ($input['description'] ?? ''));
        $skills = trim((string) ($input['target_skills'] ?? ''));
        $prereq = trim((string) ($input['prerequisites'] ?? ''));
        if (mb_strlen($description) > 5000 || mb_strlen($skills) > 2000 || mb_strlen($prereq) > 2000) {
            return ['ok' => false, 'reason' => 'validation', 'error' => 'too_long'];
        }
        $sortOrder = max(0, min(999999, (int) ($input['sort_order'] ?? 0)));
        $published = !empty($input['is_published']) ? 1 : 0;

        $rawCourseIds = $input['course_ids'] ?? [];
        $courseIds = [];
        if (is_array($rawCourseIds)) {
            foreach ($rawCourseIds as $rawId) {
                $cid = (int) $rawId;
                if ($cid > 0 && !in_array($cid, $courseIds, true)) {
                    $courseIds[] = $cid;
                }
            }
        }
        if ($courseIds !== []) {
            $placeholders = implode(',', array_fill(0, count($courseIds), '?'));
            $validRows = Database::fetchAll(
                "SELECT id FROM nv_courses WHERE id IN ($placeholders)",
                $courseIds
            );
            $valid = [];
            foreach ($validRows as $row) {
                $valid[(int) $row['id']] = true;
            }
            $courseIds = array_values(array_filter($courseIds, static fn (int $id): bool => isset($valid[$id])));
        }

        if ($stageId > 0) {
            $existing = Database::fetch(
                'SELECT id FROM nv_learning_path_stages WHERE id = ? AND path_id = ? LIMIT 1',
                [$stageId, $pathId]
            );
            if ($existing === null) {
                return ['ok' => false, 'reason' => 'not_found'];
            }
        }

        $savedId = Database::transaction(static function () use (
            $actorUserId, $pathId, $stageId, $title, $description, $skills, $prereq,
            $sortOrder, $published, $courseIds
        ): int {
            if ($stageId > 0) {
                Database::execute(
                    'UPDATE nv_learning_path_stages
                     SET title_ar = ?, description_ar = ?, target_skills = ?, prerequisites_ar = ?,
                         sort_order = ?, is_published = ?, updated_by = ?
                     WHERE id = ? AND path_id = ?',
                    [$title, $description, $skills, $prereq, $sortOrder, $published, $actorUserId, $stageId, $pathId]
                );
                $id = $stageId;
            } else {
                Database::execute(
                    'INSERT INTO nv_learning_path_stages
                        (path_id, title_ar, description_ar, target_skills, prerequisites_ar,
                         sort_order, is_published, created_by, updated_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$pathId, $title, $description, $skills, $prereq, $sortOrder, $published, $actorUserId, $actorUserId]
                );
                $id = Database::lastInsertId();
            }

            Database::execute('DELETE FROM nv_learning_path_stage_courses WHERE stage_id = ?', [$id]);
            foreach ($courseIds as $index => $cid) {
                Database::execute(
                    'INSERT INTO nv_learning_path_stage_courses (stage_id, course_id, sort_order) VALUES (?, ?, ?)',
                    [$id, $cid, $index]
                );
            }

            return $id;
        });

        return ['ok' => true, 'id' => $savedId];
    }

    /** @return array<string, mixed> */
    public static function deleteStage(int $actorUserId, int $pathId, int $stageId): array
    {
        if (!self::supports()) {
            return ['ok' => false, 'reason' => 'unavailable'];
        }
        $actor = AdminPolicy::actor($actorUserId);
        if ($actor === null || !self::canManage($actor)) {
            return ['ok' => false, 'reason' => 'forbidden'];
        }
        $row = Database::fetch(
            'SELECT id FROM nv_learning_path_stages WHERE id = ? AND path_id = ? LIMIT 1',
            [$stageId, $pathId]
        );
        if ($row === null) {
            return ['ok' => false, 'reason' => 'not_found'];
        }
        Database::transaction(static function () use ($stageId): void {
            Database::execute('DELETE FROM nv_learning_path_stage_courses WHERE stage_id = ?', [$stageId]);
            Database::execute('DELETE FROM nv_learning_path_stages WHERE id = ?', [$stageId]);
        });

        return ['ok' => true];
    }

    /** @return array<string, mixed> */
    public static function moveStage(int $actorUserId, int $pathId, int $stageId, string $direction): array
    {
        if (!self::supports()) {
            return ['ok' => false, 'reason' => 'unavailable'];
        }
        $actor = AdminPolicy::actor($actorUserId);
        if ($actor === null || !self::canManage($actor)) {
            return ['ok' => false, 'reason' => 'forbidden'];
        }
        if (!in_array($direction, ['up', 'down'], true)) {
            return ['ok' => false, 'reason' => 'validation'];
        }

        $rows = Database::fetchAll(
            'SELECT id, sort_order FROM nv_learning_path_stages
             WHERE path_id = ? ORDER BY sort_order ASC, id ASC',
            [$pathId]
        );
        $index = -1;
        foreach ($rows as $i => $row) {
            if ((int) $row['id'] === $stageId) {
                $index = $i;
                break;
            }
        }
        if ($index < 0) {
            return ['ok' => false, 'reason' => 'not_found'];
        }
        $swap = $direction === 'up' ? $index - 1 : $index + 1;
        if ($swap < 0 || $swap >= count($rows)) {
            return ['ok' => true];
        }

        Database::transaction(static function () use ($rows, $index, $swap, $actorUserId): void {
            // Renumber all stages sequentially to avoid duplicate sort values.
            $order = [];
            foreach ($rows as $i => $row) {
                $order[] = (int) $row['id'];
            }
            $tmp = $order[$index];
            $order[$index] = $order[$swap];
            $order[$swap] = $tmp;
            foreach ($order as $position => $id) {
                Database::execute(
                    'UPDATE nv_learning_path_stages SET sort_order = ?, updated_by = ? WHERE id = ?',
                    [$position * 10, $actorUserId, $id]
                );
            }
        });

        return ['ok' => true];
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
