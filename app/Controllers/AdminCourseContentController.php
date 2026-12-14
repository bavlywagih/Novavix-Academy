<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\AdminCourseContent;
use App\Services\Auth;
use App\Services\CourseBlocks;
use App\Services\ChunkedUpload;
use Throwable;

/**
 * Admin course content builder. HTML page + JSON endpoints only; every rule is
 * enforced again inside AdminCourseContent under row locks.
 */
final class AdminCourseContentController extends Controller
{
    /** @param array<string, string> $params */
    public function index(array $params): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $courseId = $this->targetId($params);
        $tree = AdminCourseContent::tree($actorId, $courseId);

        if (($tree['ok'] ?? false) !== true) {
            $reason = (string) ($tree['reason'] ?? '');

            return $this->privateResponse($this->abort(
                $reason === 'not_found' ? 404 : 403,
                $reason === 'not_found' ? 'errors.404' : 'errors.403'
            ));
        }

        return $this->privateResponse($this->view('admin.courses.content', [
            'seo'        => $this->seo(
                __('admin.course_content.title'),
                __('admin.course_content.lead')
            ),
            'course'     => (array) ($tree['course'] ?? []),
            'sections'   => (array) ($tree['sections'] ?? []),
            'canManage'  => Auth::can('courses.manage'),
            'blocksSupported' => (bool) ($tree['blocks_supported'] ?? false),
            'bodyClass'  => 'page-admin page-admin-course-content',
        ]));
    }

    /** @param array<string, string> $params */
    public function data(array $params): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.course_content.errors.unauthenticated'), 401);
        }

        try {
            $result = AdminCourseContent::tree($actorId, $this->targetId($params));
        } catch (Throwable $exception) {
            Logger::error('admin.course_content.data_failed', ['message' => $exception->getMessage()]);

            return $this->jsonError('server_error', __('admin.course_content.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->failure($result);
        }

        return $this->json(['ok' => true, 'data' => [
            'course'   => $result['course'],
            'sections' => $result['sections'],
            'blocks_supported' => (bool) ($result['blocks_supported'] ?? false),
        ]]);
    }

    /** @param array<string, string> $params */
    public function createSection(array $params): Response
    {
        return $this->write($params, static function (int $actorId, int $courseId) use ($params): array {
            return AdminCourseContent::createSection($actorId, $courseId, self::sectionInput());
        });
    }

    /** @param array<string, string> $params */
    public function updateSection(array $params): Response
    {
        return $this->write($params, static function (int $actorId, int $courseId) use ($params): array {
            return AdminCourseContent::updateSection(
                $actorId,
                $courseId,
                (int) ($params['sectionId'] ?? 0),
                self::sectionInput()
            );
        });
    }

    /** @param array<string, string> $params */
    public function deleteSection(array $params): Response
    {
        return $this->write($params, static function (int $actorId, int $courseId) use ($params): array {
            return AdminCourseContent::deleteSection(
                $actorId,
                $courseId,
                (int) ($params['sectionId'] ?? 0)
            );
        });
    }

    /** @param array<string, string> $params */
    public function moveSection(array $params): Response
    {
        return $this->write($params, static function (int $actorId, int $courseId) use ($params): array {
            return AdminCourseContent::moveSection(
                $actorId,
                $courseId,
                (int) ($params['sectionId'] ?? 0),
                (string) Request::post('direction', '')
            );
        });
    }

    /** @param array<string, string> $params */
    public function createLesson(array $params): Response
    {
        return $this->write($params, static function (int $actorId, int $courseId) use ($params): array {
            return AdminCourseContent::createLesson(
                $actorId,
                $courseId,
                (int) ($params['sectionId'] ?? 0),
                self::lessonInput()
            );
        });
    }

    /** @param array<string, string> $params */
    public function updateLesson(array $params): Response
    {
        return $this->write($params, static function (int $actorId, int $courseId) use ($params): array {
            return AdminCourseContent::updateLesson(
                $actorId,
                $courseId,
                (int) ($params['lessonId'] ?? 0),
                self::lessonInput()
            );
        });
    }

    /** @param array<string, string> $params */
    public function deleteLesson(array $params): Response
    {
        return $this->write($params, static function (int $actorId, int $courseId) use ($params): array {
            return AdminCourseContent::deleteLesson(
                $actorId,
                $courseId,
                (int) ($params['lessonId'] ?? 0)
            );
        });
    }

    /** @param array<string, string> $params */
    public function moveLesson(array $params): Response
    {
        return $this->write($params, static function (int $actorId, int $courseId) use ($params): array {
            return AdminCourseContent::moveLesson(
                $actorId,
                $courseId,
                (int) ($params['lessonId'] ?? 0),
                (string) Request::post('direction', '')
            );
        });
    }

    /** @param array<string, string> $params */
    public function uploadFiles(array $params): Response
    {
        return $this->write($params, static function (int $actorId, int $courseId) use ($params): array {
            return AdminCourseContent::uploadFiles(
                $actorId,
                $courseId,
                (int) ($params['lessonId'] ?? 0),
                self::uploadedFiles()
            );
        });
    }

    /** @param array<string, string> $params */
    public function uploadChunkInit(array $params): Response
    {
        return $this->write($params, static function (int $actorId, int $courseId) use ($params): array {
            $result = ChunkedUpload::init(
                $actorId,
                $courseId,
                (int) ($params['lessonId'] ?? 0),
                [
                    'name' => Request::post('name', ''),
                    'size' => Request::post('size', 0),
                    'type' => Request::post('type', ''),
                ]
            );

            if (($result['ok'] ?? false) === true) {
                return [
                    'ok'      => true,
                    'changed' => false,
                    'data'    => [
                        'token'      => (string) ($result['token'] ?? ''),
                        'chunk_size' => (int) ($result['chunk_size'] ?? 0),
                    ],
                ];
            }

            return $result;
        });
    }

    /** @param array<string, string> $params */
    public function uploadChunk(array $params): Response
    {
        return $this->write($params, static function (int $actorId, int $courseId) use ($params): array {
            $file = isset($_FILES['chunk']) && is_array($_FILES['chunk']) ? $_FILES['chunk'] : [];

            return ChunkedUpload::chunk(
                $actorId,
                $courseId,
                (int) ($params['lessonId'] ?? 0),
                [
                    'token' => Request::post('token', ''),
                    'index' => Request::post('index', -1),
                ],
                $file
            );
        });
    }

    /** @param array<string, string> $params */
    public function uploadChunkComplete(array $params): Response
    {
        return $this->write($params, static function (int $actorId, int $courseId) use ($params): array {
            return ChunkedUpload::complete(
                $actorId,
                $courseId,
                (int) ($params['lessonId'] ?? 0),
                ['token' => Request::post('token', '')]
            );
        });
    }

    /** @param array<string, string> $params */
    public function deleteFile(array $params): Response
    {
        return $this->write($params, static function (int $actorId, int $courseId) use ($params): array {
            return AdminCourseContent::deleteFile(
                $actorId,
                $courseId,
                (int) ($params['fileId'] ?? 0)
            );
        });
    }

    /** @param array<string, string> $params */
    public function createBlock(array $params): Response
    {
        return $this->write($params, static function (int $actorId, int $courseId) use ($params): array {
            return CourseBlocks::create(
                $actorId,
                $courseId,
                (int) ($params['lessonId'] ?? 0),
                self::blockInput()
            );
        });
    }

    /** @param array<string, string> $params */
    public function updateBlock(array $params): Response
    {
        return $this->write($params, static function (int $actorId, int $courseId) use ($params): array {
            return CourseBlocks::update(
                $actorId,
                $courseId,
                (int) ($params['blockId'] ?? 0),
                self::blockInput()
            );
        });
    }

    /** @param array<string, string> $params */
    public function deleteBlock(array $params): Response
    {
        return $this->write($params, static function (int $actorId, int $courseId) use ($params): array {
            return CourseBlocks::delete(
                $actorId,
                $courseId,
                (int) ($params['blockId'] ?? 0)
            );
        });
    }

    /** @param array<string, string> $params */
    public function moveBlock(array $params): Response
    {
        return $this->write($params, static function (int $actorId, int $courseId) use ($params): array {
            return CourseBlocks::move(
                $actorId,
                $courseId,
                (int) ($params['blockId'] ?? 0),
                (string) Request::post('direction', '')
            );
        });
    }

    /**
     * @param array<string, string> $params
     * @param callable(int, int): array<string, mixed> $operation
     */
    private function write(array $params, callable $operation): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.course_content.errors.unauthenticated'), 401);
        }

        try {
            $result = $operation($actorId, $this->targetId($params));
        } catch (Throwable $exception) {
            Logger::error('admin.course_content.write_failed', ['message' => $exception->getMessage()]);

            return $this->jsonError('server_error', __('admin.course_content.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->failure($result);
        }

        $data = ['changed' => (bool) ($result['changed'] ?? true), 'id' => (int) ($result['id'] ?? 0)];

        if (isset($result['data']) && is_array($result['data'])) {
            $data = array_merge($data, $result['data']);
        }

        return $this->json([
            'ok'   => true,
            'data' => $data,
            'message' => (bool) ($result['changed'] ?? true)
                ? (string) __('admin.course_content.actions.saved')
                : (string) __('admin.course_content.actions.no_change'),
        ]);
    }

    /** @param array<string, mixed> $result */
    private function failure(array $result): Response
    {
        $reason = (string) ($result['reason'] ?? $result['error'] ?? '');

        if ($reason === 'not_found' || $reason === 'unavailable') {
            return $this->jsonError('not_found', __('admin.course_content.errors.not_found'), 404);
        }

        if ($reason === 'server' || $reason === 'storage') {
            return $this->jsonError('server_error', __('admin.course_content.errors.server'), 500);
        }

        if ($reason === 'chunk' || $reason === 'index' || $reason === 'incomplete'
            || $reason === 'invalid'
        ) {
            return $this->jsonError('validation', __('admin.course_content.errors.validation'), 422);
        }

        if ($reason === 'stale_session') {
            return $this->jsonError('stale_session', __('admin.course_content.errors.stale_session'), 409);
        }

        if ($reason === 'validation') {
            return $this->jsonError(
                'validation',
                __('admin.course_content.errors.validation'),
                422,
                $this->validationFields((array) ($result['errors'] ?? []))
            );
        }

        if ($reason === 'too_many_blocks') {
            return $this->jsonError(
                'too_many_blocks',
                __('admin.course_content.errors.too_many_blocks'),
                422
            );
        }

        if ($reason === 'invalid_direction') {
            return $this->jsonError('invalid_direction', __('admin.course_content.errors.validation'), 422);
        }

        return $this->jsonError('forbidden', __('admin.course_content.errors.forbidden'), 403);
    }

    /** @return array<string, string> */
    private function validationFields(array $errors): array
    {
        $fields = [];

        foreach ($errors as $field => $code) {
            $fields[(string) $field] = $this->errorMessage((string) $code);
        }

        return $fields;
    }

    private function errorMessage(string $code): string
    {
        $keys = [
            'required'          => 'admin.course_content.errors.required',
            'too_long'          => 'admin.course_content.errors.too_long',
            'too_many'          => 'admin.course_content.errors.too_many',
            'too_many_images'   => 'admin.course_content.errors.too_many_images',
            'too_many_videos'   => 'admin.course_content.errors.too_many_videos',
            'too_large'         => 'admin.course_content.errors.too_large',
            'invalid_option'    => 'admin.course_content.errors.invalid_option',
            'invalid_duration'  => 'admin.course_content.errors.invalid_duration',
            'invalid_video'     => 'admin.course_content.errors.invalid_video',
            'invalid_meeting_url' => 'admin.course_content.errors.invalid_meeting_url',
            'invalid_type'      => 'admin.course_content.errors.invalid_type',
            'invalid_image'     => 'admin.course_content.errors.invalid_image',
            'image_too_large'   => 'admin.course_content.errors.image_too_large',
            'webp_unavailable'  => 'admin.course_content.errors.webp_unavailable',
            'encode_failed'     => 'admin.course_content.errors.file_failed',
            'upload_failed'     => 'admin.course_content.errors.file_failed',
            'invalid_file'      => 'admin.course_content.errors.invalid_type',
            'file_not_ready'    => 'admin.course_content.errors.file_not_ready',
            'duplicate_image'   => 'admin.course_content.errors.duplicate_image',
            'invalid_count'     => 'admin.course_content.errors.invalid_count',
            'store_failed'      => 'admin.course_content.errors.file_failed',
        ];

        return (string) __($keys[$code] ?? 'admin.course_content.errors.validation');
    }

    /** @return array<string, mixed> */
    private static function sectionInput(): array
    {
        return [
            'title_ar'   => Request::post('title_ar', ''),
            'summary_ar' => Request::post('summary_ar', ''),
        ];
    }

    /** @return array<string, mixed> */
    private static function lessonInput(): array
    {
        return [
            'title_ar'         => Request::post('title_ar', ''),
            'description_ar'   => Request::post('description_ar', ''),
            'content'          => Request::post('content', ''),
            'content_type'     => Request::post('content_type', 'text'),
            'duration_seconds' => Request::post('duration_seconds', ''),
            'attendance_mode'  => Request::post('attendance_mode', 'none'),
            'is_free'          => Request::post('is_free', '0'),
            'is_visible'       => Request::post('is_visible', '1'),
        ];
    }

    /** @return array<string, mixed> */
    private static function blockInput(): array
    {
        $images = Request::post('images', []);

        return [
            'type'        => Request::post('type', 'text'),
            'title_ar'    => Request::post('title_ar', ''),
            'body_ar'     => Request::post('body_ar', ''),
            'youtube_url' => Request::post('youtube_url', ''),
            'meeting_provider' => Request::post('meeting_provider', ''),
            'meeting_url' => Request::post('meeting_url', ''),
            'file_id'     => Request::post('file_id', ''),
            'is_visible'  => Request::post('is_visible', '1'),
            'images'      => is_array($images) ? array_slice(array_values($images), 0, CourseBlocks::MAX_GALLERY) : [],
        ];
    }

    /**
     * Normalise $_FILES['files'] (single or multiple) into one entry per file.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function uploadedFiles(): array
    {
        if (!isset($_FILES['files']) || !is_array($_FILES['files'])) {
            return [];
        }

        $files = $_FILES['files'];
        $names = $files['name'] ?? null;

        if (!is_array($names)) {
            return (int) ($files['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE
                ? []
                : [$files];
        }

        $items = [];

        foreach (array_keys($names) as $index) {
            $item = [
                'name'     => $files['name'][$index] ?? '',
                'type'     => $files['type'][$index] ?? '',
                'tmp_name' => $files['tmp_name'][$index] ?? '',
                'error'    => $files['error'][$index] ?? UPLOAD_ERR_NO_FILE,
                'size'     => $files['size'][$index] ?? 0,
            ];

            if ((int) $item['error'] !== UPLOAD_ERR_NO_FILE) {
                $items[] = $item;
            }
        }

        return array_slice($items, 0, max(1, (int) config('media.max_lesson_files', 24)));
    }

    /** @param array<string, string> $params */
    private function targetId(array $params): int
    {
        return isset($params['id']) && preg_match('/^\d{1,10}$/', (string) $params['id']) === 1
            ? (int) $params['id']
            : 0;
    }

    private function privateResponse(Response $response): Response
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /** @param array<string, mixed> $payload */
    private function json(array $payload, int $status = 200): Response
    {
        return Response::json($payload, $status)
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /** @param array<string, string> $fields */
    private function jsonError(string $code, string $message, int $status, array $fields = []): Response
    {
        $error = ['code' => $code, 'message' => $message];

        if ($fields !== []) {
            $error['fields'] = $fields;
        }

        return $this->json(['ok' => false, 'error' => $error], $status);
    }
}
