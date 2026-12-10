<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Response;
use App\Services\Auth;
use App\Services\MediaLibrary;
use Throwable;

/**
 * JSON endpoints for the reusable private media library and for attaching one
 * item to a lesson. Every rule is re-checked inside MediaLibrary.
 */
final class AdminMediaLibraryController extends Controller
{
    public function data(): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.media_library.errors.unauthenticated'), 401);
        }

        try {
            $result = MediaLibrary::list($actorId, (string) ($_GET['kind'] ?? ''));
        } catch (Throwable $exception) {
            Logger::error('admin.media_library.data_failed', ['message' => $exception->getMessage()]);

            return $this->jsonError('server_error', __('admin.media_library.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->failure($result);
        }

        return $this->json([
            'ok'        => true,
            'data'      => [
                'items'     => (array) ($result['items'] ?? []),
                'supported' => (bool) ($result['supported'] ?? true),
            ],
        ]);
    }

    public function upload(): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.media_library.errors.unauthenticated'), 401);
        }

        try {
            $result = MediaLibrary::upload($actorId, self::uploadedFiles());
        } catch (Throwable $exception) {
            Logger::error('admin.media_library.upload_failed', ['message' => $exception->getMessage()]);

            return $this->jsonError('server_error', __('admin.media_library.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->failure($result);
        }

        return $this->json([
            'ok'      => true,
            'data'    => ['ids' => (array) ($result['ids'] ?? []), 'changed' => true],
            'message' => __('admin.media_library.actions.uploaded'),
        ]);
    }

    /** @param array<string, string> $params */
    public function delete(array $params): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.media_library.errors.unauthenticated'), 401);
        }

        try {
            $result = MediaLibrary::delete($actorId, self::id($params, 'mediaId'));
        } catch (Throwable $exception) {
            Logger::error('admin.media_library.delete_failed', ['message' => $exception->getMessage()]);

            return $this->jsonError('server_error', __('admin.media_library.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->failure($result);
        }

        return $this->json([
            'ok'      => true,
            'data'    => ['changed' => true, 'id' => self::id($params, 'mediaId')],
            'message' => __('admin.media_library.actions.deleted'),
        ]);
    }

    /** @param array<string, string> $params */
    public function attach(array $params): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.media_library.errors.unauthenticated'), 401);
        }

        try {
            $result = MediaLibrary::attach(
                $actorId,
                self::id($params, 'id'),
                self::id($params, 'lessonId'),
                self::id($params, 'mediaId')
            );
        } catch (Throwable $exception) {
            Logger::error('admin.media_library.attach_failed', ['message' => $exception->getMessage()]);

            return $this->jsonError('server_error', __('admin.media_library.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->failure($result);
        }

        return $this->json([
            'ok'      => true,
            'data'    => ['changed' => true, 'id' => (int) ($result['id'] ?? 0)],
            'message' => __('admin.media_library.actions.attached'),
        ]);
    }

    /** @param array<string, string> $params */
    public function file(array $params): Response
    {
        return $this->stream($params, false);
    }

    /** @param array<string, string> $params */
    public function thumb(array $params): Response
    {
        return $this->stream($params, true);
    }

    /** @param array<string, string> $params */
    private function stream(array $params, bool $thumb): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->notFound();
        }

        $asset = MediaLibrary::forServing($actorId, self::id($params, 'mediaId'), $thumb);

        if ($asset === null) {
            return $this->notFound();
        }

        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $asset['name']) ?: 'file';

        return Response::file($asset['path'], $asset['mime'])
            ->withHeader('Cache-Control', 'private, max-age=300')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Disposition', 'inline; filename="' . $name . '"');
    }

    private function notFound(): Response
    {
        return Response::html('', 404)
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /** @param array<string, mixed> $result */
    private function failure(array $result): Response
    {
        $reason = (string) ($result['reason'] ?? '');

        if ($reason === 'not_found' || $reason === 'unavailable') {
            return $this->jsonError('not_found', __('admin.media_library.errors.not_found'), 404);
        }

        if ($reason === 'stale_session') {
            return $this->jsonError('stale_session', __('admin.media_library.errors.stale_session'), 409);
        }

        if ($reason === 'validation') {
            $fields = [];

            foreach ((array) ($result['errors'] ?? []) as $field => $code) {
                $fields[(string) $field] = $this->errorMessage((string) $code);
            }

            return $this->jsonError(
                'validation',
                __('admin.media_library.errors.validation'),
                422,
                $fields
            );
        }

        return $this->jsonError('forbidden', __('admin.media_library.errors.forbidden'), 403);
    }

    private function errorMessage(string $code): string
    {
        $keys = [
            'required'         => 'admin.media_library.errors.required',
            'too_many'         => 'admin.media_library.errors.too_many',
            'too_many_images'  => 'admin.media_library.errors.too_many_images',
            'too_many_videos'  => 'admin.media_library.errors.too_many_videos',
            'too_large'        => 'admin.media_library.errors.too_large',
            'invalid_type'     => 'admin.media_library.errors.invalid_type',
            'invalid_image'    => 'admin.media_library.errors.invalid_image',
            'image_too_large'  => 'admin.media_library.errors.invalid_image',
            'webp_unavailable' => 'admin.media_library.errors.file_failed',
            'encode_failed'    => 'admin.media_library.errors.file_failed',
            'upload_failed'    => 'admin.media_library.errors.file_failed',
            'store_failed'     => 'admin.media_library.errors.file_failed',
            'file_missing'     => 'admin.media_library.errors.file_missing',
            'invalid_file'     => 'admin.media_library.errors.invalid_type',
        ];

        return (string) __($keys[$code] ?? 'admin.media_library.errors.validation');
    }

    /** @return array<int, array<string, mixed>> */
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

        return $items;
    }

    /** @param array<string, string> $params */
    private static function id(array $params, string $key): int
    {
        $value = (string) ($params[$key] ?? '');

        return preg_match('/^\d{1,10}$/', $value) === 1 ? (int) $value : 0;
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
