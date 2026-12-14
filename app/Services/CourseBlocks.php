<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use LogicException;

/**
 * Ordered content blocks inside one lesson (Phase 10, migration 013).
 *
 * Every method degrades to `unavailable` when the optional tables are absent,
 * so a database still at migration 011 keeps serving legacy lesson content.
 * Writes require courses.manage and re-authorize under row locks; each mutation
 * is audited in the same transaction.
 *
 * A block can only reference a private file that belongs to its own lesson and
 * matches the block kind. Text bodies pass through HtmlSanitizer on write and
 * again on read; no block stores raw HTML or an arbitrary iframe URL.
 *
 * Meeting blocks reuse the existing youtube_id / body_ar slots so no schema
 * change is required: youtube_id holds the provider ("zoom" or "meet") and
 * body_ar holds one validated https meeting URL. Both are re-validated on read.
 */
final class CourseBlocks
{
    public const TYPES = ['text', 'youtube', 'video', 'image', 'gallery', 'meeting'];

    /** @var array<int|string, string> */
    public const MEETING_PROVIDERS = ['zoom' => 'Zoom', 'meet' => 'Google Meet'];

    public const MAX_BODY = 100000;
    public const MAX_GALLERY = 12;
    public const MAX_PER_LESSON = 60;

    public static function supported(): bool
    {
        return Schema::hasTable('nv_course_content_blocks')
            && Schema::hasTable('nv_course_block_images');
    }

    /**
     * Every block of a course grouped by lesson id, for the admin builder.
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    public static function editorForCourse(int $courseId): array
    {
        return self::forCourse($courseId, false);
    }

    /**
     * Visible, playable blocks of a course grouped by lesson id, for students.
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    public static function publicForCourse(int $courseId): array
    {
        return self::forCourse($courseId, true);
    }

    /** @param array<string, mixed> $input */
    public static function create(int $actorUserId, int $courseId, int $lessonId, array $input): array
    {
        if (!self::supported()) {
            return self::failure('unavailable');
        }

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        self::assertNoActiveTransaction();

        return Database::transaction(static function () use ($actorUserId, $courseId, $lessonId, $input): array {
            $auth = AdminCourseContent::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            if (!self::lockCourse($courseId) || self::lessonRow($courseId, $lessonId, true) === null) {
                return self::failure('not_found');
            }

            $normalized = self::normalize($input, $courseId, $lessonId, 0);

            if (($normalized['ok'] ?? false) !== true) {
                return $normalized;
            }

            $count = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_course_content_blocks WHERE lesson_id = ?',
                [$lessonId]
            );

            if ($count >= self::MAX_PER_LESSON) {
                return self::failure('too_many_blocks');
            }

            $values = $normalized['values'];
            $nextSort = (int) Database::scalar(
                'SELECT COALESCE(MAX(sort_order), 0) + 1
                 FROM nv_course_content_blocks WHERE lesson_id = ?',
                [$lessonId]
            );

            Database::execute(
                'INSERT INTO nv_course_content_blocks
                    (course_id, lesson_id, type, sort_order, is_visible, title_ar,
                     body_ar, youtube_id, file_id, created_by, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $courseId,
                    $lessonId,
                    $values['type'],
                    $nextSort,
                    $values['is_visible'] ? 1 : 0,
                    $values['title_ar'],
                    $values['body_ar'],
                    $values['youtube_id'],
                    $values['file_id'],
                    $actorUserId,
                    $actorUserId,
                ]
            );

            $blockId = Database::lastInsertId();
            self::writeImages($blockId, $values['images']);

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COURSE_CONTENT_UPDATE,
                $courseId,
                ['entity' => 'block', 'operation' => 'create', 'entity_id' => $blockId]
            );

            return ['ok' => true, 'changed' => true, 'id' => $blockId, 'lesson_id' => $lessonId];
        });
    }

    /** @param array<string, mixed> $input */
    public static function update(int $actorUserId, int $courseId, int $blockId, array $input): array
    {
        if (!self::supported()) {
            return self::failure('unavailable');
        }

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        self::assertNoActiveTransaction();

        return Database::transaction(static function () use ($actorUserId, $courseId, $blockId, $input): array {
            $auth = AdminCourseContent::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            if (!self::lockCourse($courseId)) {
                return self::failure('not_found');
            }

            $current = self::blockRow($courseId, $blockId, true);

            if ($current === null) {
                return self::failure('not_found');
            }

            $lessonId = (int) $current['lesson_id'];
            $normalized = self::normalize($input, $courseId, $lessonId, $blockId);

            if (($normalized['ok'] ?? false) !== true) {
                return $normalized;
            }

            $values = $normalized['values'];
            $currentImages = self::imageSignature($blockId);

            if (!self::changed($current, $currentImages, $values)) {
                return ['ok' => true, 'changed' => false, 'id' => $blockId, 'lesson_id' => $lessonId];
            }

            Database::execute(
                'UPDATE nv_course_content_blocks
                 SET type = ?, is_visible = ?, title_ar = ?,
                     body_ar = ?, youtube_id = ?, file_id = ?, updated_by = ?
                 WHERE id = ?',
                [
                    $values['type'],
                    $values['is_visible'] ? 1 : 0,
                    $values['title_ar'],
                    $values['body_ar'],
                    $values['youtube_id'],
                    $values['file_id'],
                    $actorUserId,
                    $blockId,
                ]
            );

            Database::execute('DELETE FROM nv_course_block_images WHERE block_id = ?', [$blockId]);
            self::writeImages($blockId, $values['images']);

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COURSE_CONTENT_UPDATE,
                $courseId,
                ['entity' => 'block', 'operation' => 'update', 'entity_id' => $blockId]
            );

            return ['ok' => true, 'changed' => true, 'id' => $blockId, 'lesson_id' => $lessonId];
        });
    }

    public static function delete(int $actorUserId, int $courseId, int $blockId): array
    {
        if (!self::supported()) {
            return self::failure('unavailable');
        }

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        self::assertNoActiveTransaction();

        return Database::transaction(static function () use ($actorUserId, $courseId, $blockId): array {
            $auth = AdminCourseContent::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            if (!self::lockCourse($courseId)) {
                return self::failure('not_found');
            }

            $current = self::blockRow($courseId, $blockId, true);

            if ($current === null) {
                return self::failure('not_found');
            }

            $lessonId = (int) $current['lesson_id'];

            Database::execute('DELETE FROM nv_course_content_blocks WHERE id = ?', [$blockId]);

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COURSE_CONTENT_UPDATE,
                $courseId,
                ['entity' => 'block', 'operation' => 'delete', 'entity_id' => $blockId]
            );

            return ['ok' => true, 'changed' => true, 'id' => $blockId, 'lesson_id' => $lessonId];
        });
    }

    public static function move(int $actorUserId, int $courseId, int $blockId, string $direction): array
    {
        if (!self::supported()) {
            return self::failure('unavailable');
        }

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if (!in_array($direction, ['up', 'down'], true)) {
            return self::failure('invalid_direction');
        }

        self::assertNoActiveTransaction();

        return Database::transaction(static function () use ($actorUserId, $courseId, $blockId, $direction): array {
            $auth = AdminCourseContent::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            if (!self::lockCourse($courseId)) {
                return self::failure('not_found');
            }

            $current = self::blockRow($courseId, $blockId, true);

            if ($current === null) {
                return self::failure('not_found');
            }

            $lessonId = (int) $current['lesson_id'];
            $rows = Database::fetchAll(
                'SELECT id FROM nv_course_content_blocks
                 WHERE lesson_id = ? ORDER BY sort_order ASC, id ASC',
                [$lessonId]
            );

            $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
            $index = array_search($blockId, $ids, true);

            if ($index === false) {
                return self::failure('not_found');
            }

            $target = $direction === 'up' ? $index - 1 : $index + 1;

            if ($target < 0 || $target >= count($ids)) {
                return ['ok' => true, 'changed' => false, 'id' => $blockId, 'lesson_id' => $lessonId];
            }

            $ids[$index] = $ids[$target];
            $ids[$target] = $blockId;

            foreach ($ids as $position => $id) {
                Database::execute(
                    'UPDATE nv_course_content_blocks SET sort_order = ? WHERE id = ?',
                    [$position + 1, $id]
                );
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COURSE_CONTENT_UPDATE,
                $courseId,
                ['entity' => 'block', 'operation' => 'reorder', 'entity_id' => $blockId]
            );

            return ['ok' => true, 'changed' => true, 'id' => $blockId, 'lesson_id' => $lessonId];
        });
    }

    /**
     * @return array<int, array<int, array<string, mixed>>>
     */
    private static function forCourse(int $courseId, bool $onlyVisible): array
    {
        if (!self::supported() || $courseId <= 0) {
            return [];
        }

        $blocks = Database::fetchAll(
            'SELECT * FROM nv_course_content_blocks WHERE course_id = ?
             ORDER BY lesson_id ASC, sort_order ASC, id ASC',
            [$courseId]
        );

        if ($blocks === []) {
            return [];
        }

        $imagesByBlock = self::imagesForCourse($courseId);
        $fileIds = [];

        foreach ($blocks as $block) {
            if ($block['file_id'] !== null) {
                $fileIds[(int) $block['file_id']] = true;
            }
        }

        foreach ($imagesByBlock as $images) {
            foreach ($images as $image) {
                $fileIds[$image['file_id']] = true;
            }
        }

        $files = self::filesByIds(array_keys($fileIds));
        $output = [];

        foreach ($blocks as $block) {
            if ($onlyVisible && (int) $block['is_visible'] !== 1) {
                continue;
            }

            $mapped = self::blockOutput($block, $imagesByBlock[(int) $block['id']] ?? [], $files, $onlyVisible);

            if ($mapped === null) {
                continue;
            }

            $output[(int) $block['lesson_id']][] = $mapped;
        }

        return $output;
    }

    /**
     * @return array<int, array<int, array<string, mixed>>>
     */
    private static function imagesForCourse(int $courseId): array
    {
        $rows = Database::fetchAll(
            'SELECT i.block_id, i.file_id, i.caption_ar, i.sort_order
             FROM nv_course_block_images i
             INNER JOIN nv_course_content_blocks b ON b.id = i.block_id
             WHERE b.course_id = ?
             ORDER BY i.block_id ASC, i.sort_order ASC, i.id ASC',
            [$courseId]
        );

        $grouped = [];

        foreach ($rows as $row) {
            $grouped[(int) $row['block_id']][] = [
                'file_id'    => (int) $row['file_id'],
                'caption_ar' => (string) $row['caption_ar'],
                'sort_order' => (int) $row['sort_order'],
            ];
        }

        return $grouped;
    }

    /**
     * @param array<string, mixed> $block
     * @param array<int, array<string, mixed>> $images
     * @param array<int, array<string, mixed>> $files
     * @return array<string, mixed>|null
     */
    private static function blockOutput(array $block, array $images, array $files, bool $public): ?array
    {
        $type = (string) $block['type'];
        $file = $block['file_id'] !== null ? ($files[(int) $block['file_id']] ?? null) : null;
        $mappedImages = [];

        foreach ($images as $image) {
            $imageFile = $files[$image['file_id']] ?? null;

            if ($imageFile === null || (string) $imageFile['kind'] !== 'image') {
                continue;
            }

            if ($public && (string) $imageFile['state'] !== 'ready') {
                continue;
            }

            $mappedImages[] = [
                'id'         => $image['file_id'],
                'file_id'    => $image['file_id'],
                'url'        => $imageFile['url'],
                'thumb_url'  => $imageFile['thumb_url'],
                'width'      => $imageFile['width'],
                'height'     => $imageFile['height'],
                'name'       => $imageFile['name'],
                'caption_ar' => $image['caption_ar'],
                'caption'    => $image['caption_ar'],
                'sort_order' => $image['sort_order'],
            ];
        }

        if ($type === 'text') {
            $bodyAr = HtmlSanitizer::sanitize((string) ($block['body_ar'] ?? ''));

            if (self::plain($bodyAr) === '') {
                return null;
            }

            return self::baseOutput($block) + [
                'body_ar' => $bodyAr,
                'body'    => $bodyAr,
                'file'    => null,
                'images'  => [],
            ];
        }

        if ($type === 'youtube') {
            $videoId = (string) ($block['youtube_id'] ?? '');

            if (preg_match(YouTube::ID_PATTERN, $videoId) !== 1) {
                return null;
            }

            return self::baseOutput($block) + [
                'body_ar'   => '',
                'body'      => '',
                'youtube_id' => $videoId,
                'file'      => null,
                'images'    => [],
            ];
        }

        if ($type === 'meeting') {
            $provider = (string) ($block['youtube_id'] ?? '');
            $url = self::meetingUrl($provider, (string) ($block['body_ar'] ?? ''));

            if ($url === null) {
                return null;
            }

            return self::baseOutput($block) + [
                'body_ar'          => '',
                'body'             => '',
                'meeting_provider' => $provider,
                'meeting_label'    => self::MEETING_PROVIDERS[$provider] ?? $provider,
                'meeting_url'      => $url,
                'file'             => null,
                'images'           => [],
            ];
        }

        if ($type === 'video') {
            if ($file === null || (string) $file['kind'] !== 'video') {
                return null;
            }

            if ($public && (string) $file['state'] !== 'ready') {
                return null;
            }

            return self::baseOutput($block) + [
                'body_ar' => '',
                'body'    => '',
                'file'    => $file,
                'images'  => [],
            ];
        }

        if ($type === 'image' || $type === 'gallery') {
            if ($mappedImages === []) {
                return null;
            }

            return self::baseOutput($block) + [
                'body_ar' => '',
                'body'    => '',
                'file'    => $file,
                'images'  => $mappedImages,
            ];
        }

        return null;
    }

    /** @param array<string, mixed> $block */
    private static function baseOutput(array $block): array
    {
        $titleAr = (string) $block['title_ar'];

        return [
            'id'         => (int) $block['id'],
            'lesson_id'  => (int) $block['lesson_id'],
            'type'       => (string) $block['type'],
            'sort_order' => (int) $block['sort_order'],
            'is_visible' => (int) $block['is_visible'] === 1,
            'title_ar'   => $titleAr,
            'title'      => $titleAr,
        ];
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, array<string, mixed>>
     */
    private static function filesByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $rows = Database::fetchAll(
            'SELECT id, lesson_id, kind, original_name, mime, size_bytes, width, height,
                    thumb_path, duration_seconds, state, error_message
             FROM nv_course_lesson_files WHERE id IN (' . $placeholders . ')',
            $ids
        );

        $output = [];

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $output[$id] = [
                'id'               => $id,
                'lesson_id'        => (int) $row['lesson_id'],
                'kind'             => (string) $row['kind'],
                'name'             => (string) $row['original_name'],
                'mime'             => (string) $row['mime'],
                'size_bytes'       => (int) $row['size_bytes'],
                'width'            => $row['width'] === null ? null : (int) $row['width'],
                'height'           => $row['height'] === null ? null : (int) $row['height'],
                'duration_seconds' => $row['duration_seconds'] === null ? null : (int) $row['duration_seconds'],
                'state'            => (string) $row['state'],
                'error_message'    => (string) ($row['error_message'] ?? ''),
                'url'              => CourseMedia::lessonFileUrl($id),
                'thumb_url'        => ($row['thumb_path'] ?? null) !== null && (string) $row['thumb_path'] !== ''
                    ? CourseMedia::lessonThumbUrl($id)
                    : null,
            ];
        }

        return $output;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function normalize(array $input, int $courseId, int $lessonId, int $blockId): array
    {
        $errors = [];
        $type = strtolower(self::scalar($input['type'] ?? 'text'));

        if (!in_array($type, self::TYPES, true)) {
            return self::validation(['type' => 'invalid_option']);
        }

        $titleAr = self::scalar($input['title_ar'] ?? '');

        if (mb_strlen($titleAr) > 200) {
            $errors['title_ar'] = 'too_long';
        }

        $visible = self::truthy($input['is_visible'] ?? true);
        $bodyAr = null;
        $youtubeId = null;
        $fileId = null;
        $images = [];

        if ($type === 'text') {
            $rawAr = is_scalar($input['body_ar'] ?? null) ? (string) $input['body_ar'] : '';

            // The sanitizer caps input; reject instead of silently truncating
            // a body the author actually submitted.
            if (strlen($rawAr) > HtmlSanitizer::MAX_INPUT) {
                $errors['body_ar'] = 'too_long';
            }

            $bodyAr = HtmlSanitizer::sanitize($rawAr);

            if (mb_strlen($bodyAr) > self::MAX_BODY) {
                $errors['body_ar'] = 'too_long';
            }

            if (self::plain($bodyAr) === '') {
                $errors['body_ar'] = $errors['body_ar'] ?? 'required';
            }

            // Validate the sanitized output, not the raw input: serialization
            // normalizes unquoted attributes, so the ownership check cannot be
            // bypassed with <img src=/media/lesson/N>.
            foreach (['body_ar' => $bodyAr] as $field => $body) {
                $inlineError = self::validateInlineImages($body, $lessonId);

                if ($inlineError !== null) {
                    $errors[$field] = $inlineError;
                }
            }
        } elseif ($type === 'youtube') {
            $raw = self::scalar($input['youtube_url'] ?? $input['youtube_id'] ?? $input['content'] ?? '');
            $youtubeId = YouTube::videoId($raw);

            if ($youtubeId === null && preg_match(YouTube::ID_PATTERN, $raw) === 1) {
                $youtubeId = $raw;
            }

            if ($youtubeId === null) {
                $errors['youtube_url'] = 'invalid_video';
            }
        } elseif ($type === 'meeting') {
            $provider = strtolower(self::scalar($input['meeting_provider'] ?? ''));

            if (!isset(self::MEETING_PROVIDERS[$provider])) {
                $errors['meeting_provider'] = 'invalid_option';
            }

            $rawUrl = trim(self::scalar($input['meeting_url'] ?? ''));

            if ($rawUrl === '') {
                $errors['meeting_url'] = 'required';
            } elseif (mb_strlen($rawUrl) > 500) {
                $errors['meeting_url'] = 'too_long';
            } else {
                // Keep the validated URL in the shared body slot; the provider
                // lives in youtube_id so no new columns are needed.
                $url = self::meetingUrl($provider, $rawUrl);

                if ($url === null) {
                    $errors['meeting_url'] = 'invalid_meeting_url';
                } else {
                    $youtubeId = $provider;
                    $bodyAr = $url;
                }
            }
        } elseif ($type === 'video') {
            $fileId = self::fileId($input['file_id'] ?? null);
            $error = self::validateFile($lessonId, $fileId, 'video');

            if ($error !== null) {
                $errors['file_id'] = $error;
            }
        } elseif ($type === 'image' || $type === 'gallery') {
            $images = self::normalizeImages($input, $lessonId, $type, $errors);
            $fileId = $type === 'image' && $images !== [] ? (int) $images[0]['file_id'] : null;
        }

        if ($errors !== []) {
            return self::validation($errors);
        }

        return [
            'ok'     => true,
            'values' => [
                'type'      => $type,
                'title_ar'  => $titleAr,
                'body_ar'   => $bodyAr === '' ? null : $bodyAr,
                'youtube_id' => $youtubeId,
                'file_id'   => $fileId,
                'is_visible' => $visible,
                'images'    => $images,
            ],
        ];
    }

    /**
     * @param array<int, array{file_id: int, caption_ar: string, sort_order: int}> $images
     */
    private static function writeImages(int $blockId, array $images): void
    {
        foreach ($images as $position => $image) {
            Database::execute(
                'INSERT INTO nv_course_block_images
                    (block_id, file_id, caption_ar, sort_order)
                 VALUES (?, ?, ?, ?)',
                [$blockId, $image['file_id'], $image['caption_ar'], $position + 1]
            );
        }
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $errors
     * @return array<int, array{file_id: int, caption_ar: string, sort_order: int}>
     */
    private static function normalizeImages(array $input, int $lessonId, string $type, array &$errors): array
    {
        $rows = $input['images'] ?? null;
        $list = [];

        if (!is_array($rows)) {
            if ($type === 'image' && isset($input['file_id'])) {
                $rows = [['file_id' => $input['file_id']]];
            } else {
                $rows = [];
            }
        }

        $seen = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $id = self::fileId($row['file_id'] ?? null);

            if ($id === null) {
                $errors['images'] = 'required';
                continue;
            }

            if (isset($seen[$id])) {
                $errors['images'] = 'duplicate_image';
                continue;
            }

            $seen[$id] = true;
            $error = self::validateFile($lessonId, $id, 'image');

            if ($error !== null) {
                $errors['images'] = $error;
                continue;
            }

            $captionAr = self::scalar($row['caption_ar'] ?? '');

            if (mb_strlen($captionAr) > 300) {
                $errors['caption_ar'] = 'too_long';
            }

            $list[] = [
                'file_id'    => $id,
                'caption_ar' => $captionAr,
                'sort_order' => count($list) + 1,
            ];
        }

        if ($list === []) {
            $errors['images'] = $errors['images'] ?? 'required';
        }

        if (count($list) > self::MAX_GALLERY) {
            $errors['images'] = 'too_many_images';
        }

        if ($type === 'image' && count($list) > 1) {
            $errors['images'] = 'invalid_count';
        }

        return $list;
    }

    private static function validateInlineImages(string $html, int $lessonId): ?string
    {
        if (stripos($html, '<img') === false) {
            return null;
        }

        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);

        try {
            $document->loadHTML(
                '<?xml encoding="UTF-8"?><div id="nv-inline-root">' . $html . '</div>',
                LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
            );
        } catch (\Throwable $exception) {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            return 'invalid_image';
        }

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $allowed = self::imageFileIds($lessonId);

        foreach ($document->getElementsByTagName('img') as $image) {
            $src = trim($image->getAttribute('src'));

            if (preg_match('#/media/(?:lesson|thumb)/(\d+)(?:\?[A-Za-z0-9=&_.-]{0,80})?$#', $src, $id) !== 1) {
                return 'invalid_image';
            }

            if (!isset($allowed[(int) $id[1]])) {
                return 'invalid_image';
            }
        }

        return null;
    }

    /** @return array<int, bool> */
    private static function imageFileIds(int $lessonId): array
    {
        $rows = Database::fetchAll(
            "SELECT id FROM nv_course_lesson_files
             WHERE lesson_id = ? AND kind = 'image' AND state = 'ready'",
            [$lessonId]
        );

        $ids = [];

        foreach ($rows as $row) {
            $ids[(int) $row['id']] = true;
        }

        return $ids;
    }

    /**
     * Validate one meeting URL and return it unchanged, or null.
     *
     * Only https links on the provider's own host are accepted, with no
     * credentials, non-standard port or fragment. Query strings (Zoom pwd,
     * Meet authuser) are preserved.
     */
    public static function meetingUrl(string $provider, string $raw): ?string
    {
        if (!isset(self::MEETING_PROVIDERS[$provider])) {
            return null;
        }

        $raw = trim($raw);

        if ($raw === '' || strlen($raw) > 500 || preg_match('/[\x00-\x20\x7F]/', $raw) === 1) {
            return null;
        }

        $parts = parse_url($raw);

        if (!is_array($parts)) {
            return null;
        }

        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || isset($parts['user'])
            || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)
            || (isset($parts['fragment']) && $parts['fragment'] !== '')
        ) {
            return null;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');

        if ($provider === 'zoom') {
            if ($host !== 'zoom.us' && !str_ends_with($host, '.zoom.us')) {
                return null;
            }

            if (preg_match('#^/(?:j|my|s|w)/[A-Za-z0-9._-]+/?$#', $path) !== 1) {
                return null;
            }

            return $raw;
        }

        if ($host !== 'meet.google.com') {
            return null;
        }

        if (preg_match('#^/[a-z]{3}-[a-z]{4}-[a-z]{3,5}/?$#i', $path) !== 1
            && preg_match('#^/lookup/[A-Za-z0-9_-]+/?$#', $path) !== 1
        ) {
            return null;
        }

        return $raw;
    }

    private static function validateFile(int $lessonId, ?int $fileId, string $kind): ?string
    {
        if ($fileId === null) {
            return 'required';
        }

        $row = Database::fetch(
            'SELECT id, kind, state FROM nv_course_lesson_files WHERE id = ? AND lesson_id = ?',
            [$fileId, $lessonId]
        );

        if ($row === null || (string) $row['kind'] !== $kind) {
            return 'invalid_file';
        }

        if ((string) $row['state'] !== 'ready') {
            return 'file_not_ready';
        }

        return null;
    }

    /** @param mixed $value */
    private static function fileId($value): ?int
    {
        $value = self::scalar($value);

        if ($value === '' || preg_match('/^[1-9][0-9]{0,15}$/', $value) !== 1) {
            return null;
        }

        return (int) $value;
    }

    /**
     * @param array<string, mixed> $current
     * @param array<int, array{file_id: int, caption_ar: string}> $currentImages
     * @param array<string, mixed> $values
     */
    private static function changed(array $current, array $currentImages, array $values): bool
    {
        if ((string) $current['type'] !== $values['type']
            || (int) $current['is_visible'] !== ($values['is_visible'] ? 1 : 0)
            || (string) $current['title_ar'] !== $values['title_ar']
            || self::nullable($current['body_ar'] ?? null) !== self::nullable($values['body_ar'])
            || self::nullable($current['youtube_id'] ?? null) !== self::nullable($values['youtube_id'])
            || (int) ($current['file_id'] ?? 0) !== (int) ($values['file_id'] ?? 0)
        ) {
            return true;
        }

        $incoming = [];

        foreach ($values['images'] as $image) {
            $incoming[] = [
                'file_id'    => $image['file_id'],
                'caption_ar' => $image['caption_ar'],
            ];
        }

        return $incoming !== $currentImages;
    }

    /** @return array<int, array{file_id: int, caption_ar: string}> */
    private static function imageSignature(int $blockId): array
    {
        $rows = Database::fetchAll(
            'SELECT file_id, caption_ar FROM nv_course_block_images
             WHERE block_id = ? ORDER BY sort_order ASC, id ASC',
            [$blockId]
        );

        return array_map(static fn (array $row): array => [
            'file_id'    => (int) $row['file_id'],
            'caption_ar' => (string) $row['caption_ar'],
        ], $rows);
    }

    /** @param mixed $value */
    private static function nullable($value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }

    private static function lessonRow(int $courseId, int $lessonId, bool $lock): ?array
    {
        return Database::fetch(
            'SELECT id FROM nv_course_lessons
             WHERE id = ? AND course_id = ?' . ($lock ? ' FOR UPDATE' : ''),
            [$lessonId, $courseId]
        );
    }

    /** @return array<string, mixed>|null */
    private static function blockRow(int $courseId, int $blockId, bool $lock): ?array
    {
        return Database::fetch(
            'SELECT * FROM nv_course_content_blocks
             WHERE id = ? AND course_id = ?' . ($lock ? ' FOR UPDATE' : ''),
            [$blockId, $courseId]
        );
    }

    private static function lockCourse(int $courseId): bool
    {
        if ($courseId <= 0) {
            return false;
        }

        return Database::fetch('SELECT id FROM nv_courses WHERE id = ? FOR UPDATE', [$courseId]) !== null;
    }

    private static function assertNoActiveTransaction(): void
    {
        if (Database::connection()->inTransaction()) {
            throw new LogicException('Content block writes must own their transaction.');
        }
    }

    private static function plain(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\xC2\xA0", ' ', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** @param mixed $value */
    private static function scalar($value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** @param mixed $value */
    private static function truthy($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return is_scalar($value)
            && in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
    }

    /** @param array<string, string> $errors */
    private static function validation(array $errors): array
    {
        return ['ok' => false, 'reason' => 'validation', 'errors' => $errors];
    }

    /** @return array{ok: false, reason: string} */
    private static function failure(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason];
    }
}
