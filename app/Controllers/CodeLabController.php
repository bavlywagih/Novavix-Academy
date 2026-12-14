<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\CodeLab;
use App\Services\CodeLabSql;
use App\Services\CodeLabPhp;
use App\Services\CodeLabSqlException;
use App\Services\RateLimiter;
use RuntimeException;
use Throwable;

/**
 * Novavix Code Lab: projects, virtual files, sandboxed preview and the
 * isolated SQL playground. Every endpoint resolves the user from the session;
 * no route accepts a user id.
 */
final class CodeLabController extends Controller
{
    private const STATUS_BY_ERROR = [
        'invalid_name'        => 422,
        'duplicate_name'      => 422,
        'invalid_path'        => 422,
        'invalid_extension'   => 422,
        'duplicate_path'      => 422,
        'project_limit'       => 422,
        'file_limit'          => 422,
        'file_too_large'      => 413,
        'project_too_large'   => 413,
        'not_found'           => 404,
        'rate_limited'        => 429,
        'table_limit'         => 422,
        'too_many_rows'       => 422,
        'too_many_columns'    => 422,
        'too_many_values'     => 422,
        'too_long'            => 413,
        'empty'               => 422,
        'unavailable'         => 503,
        'syntax'              => 422,
        'not_allowed'         => 422,
        'multiple_statements' => 422,
        'where_required'      => 422,
        'unsupported_char'    => 422,
        'invalid_table'       => 422,
        'identifier_too_long' => 422,
        'db_error'            => 422,
        'server'              => 500,
    ];

    public function index(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $installed = CodeLab::isInstalled();

        return $this->privateView('code-lab.index', [
            'seo'        => $this->seo(__('code_lab.title'), __('code_lab.lead')),
            'bodyClass'  => 'page-code-lab',
            'installed'  => $installed,
            'projects'   => CodeLab::projectsFor((int) $user['id']),
            'languages'  => self::languageStatuses(),
            'templates'  => array_keys(CodeLab::templates()),
            'sqlReady'   => CodeLabSql::isAvailable(),
            'phpReady'   => CodeLabPhp::isAvailable(),
            'limits'     => [
                'projects'      => CodeLab::MAX_PROJECTS,
                'files'         => CodeLab::MAX_FILES,
                'fileBytes'     => CodeLab::MAX_FILE_BYTES,
                'projectBytes'  => CodeLab::MAX_PROJECT_BYTES,
                'sqlRows'       => CodeLabSql::MAX_ROWS,
                'sqlTables'     => CodeLabSql::MAX_TABLES,
                'sqlQueryBytes' => CodeLabSql::MAX_QUERY_BYTES,
            ],
            'summary'    => CodeLab::summary((int) $user['id']),
        ]);
    }

    public function data(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->jsonError('guest', __('code_lab.errors.guest'), 401);
        }

        $sqlAvailable = CodeLabSql::isAvailable();

        $installed = CodeLab::isInstalled();
        $tables    = [];

        if ($sqlAvailable && $installed) {
            try {
                $tables = CodeLabSql::tables((int) $user['id']);
            } catch (CodeLabSqlException $exception) {
                $tables = [];
            }
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'installed' => $installed,
                'projects'  => $installed ? CodeLab::projectsFor((int) $user['id']) : [],
                'languages' => self::languageStatuses(),
                'templates' => array_keys(CodeLab::templates()),
                'sql'       => [
                    'available' => $sqlAvailable,
                    'tables'    => $tables,
                ],
            ],
        ]);
    }

    public function project(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->jsonError('guest', __('code_lab.errors.guest'), 401);
        }

        $projectId = $this->positiveId($params['id'] ?? null);

        if ($projectId === null) {
            return $this->jsonError('not_found', __('code_lab.errors.not_found'), 404);
        }

        $project = CodeLab::projectFor((int) $user['id'], $projectId, true);

        if ($project === null) {
            return $this->jsonError('not_found', __('code_lab.errors.not_found'), 404);
        }

        return $this->json(['ok' => true, 'data' => ['project' => $project]]);
    }

    public function createProject(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->jsonError('guest', __('code_lab.errors.guest'), 401);
        }

        if (!$this->limit('code-lab-create', (int) $user['id'], 20, 60, 10)) {
            return $this->jsonError('rate_limited', __('code_lab.errors.rate_limited'), 429);
        }

        try {
            $project = CodeLab::createProject(
                (int) $user['id'],
                Request::string('name'),
                Request::string('template', 'blank')
            );
        } catch (RuntimeException $exception) {
            return $this->serviceError($exception);
        }

        Logger::info('code_lab.project_created', ['user_id' => (int) $user['id'], 'project_id' => $project['id']]);

        return $this->json(['ok' => true, 'data' => ['project' => $project]], 201);
    }

    public function renameProject(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->jsonError('guest', __('code_lab.errors.guest'), 401);
        }

        $projectId = $this->positiveId($params['id'] ?? null);

        if ($projectId === null) {
            return $this->jsonError('not_found', __('code_lab.errors.not_found'), 404);
        }

        if (!$this->limit('code-lab-rename', (int) $user['id'], 40, 120, 10)) {
            return $this->jsonError('rate_limited', __('code_lab.errors.rate_limited'), 429);
        }

        try {
            CodeLab::renameProject((int) $user['id'], $projectId, Request::string('name'));
        } catch (RuntimeException $exception) {
            return $this->serviceError($exception);
        }

        return $this->json(['ok' => true, 'data' => ['id' => $projectId]]);
    }

    public function deleteProject(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->jsonError('guest', __('code_lab.errors.guest'), 401);
        }

        $projectId = $this->positiveId($params['id'] ?? null);

        if ($projectId === null) {
            return $this->jsonError('not_found', __('code_lab.errors.not_found'), 404);
        }

        if (!$this->limit('code-lab-delete', (int) $user['id'], 40, 120, 10)) {
            return $this->jsonError('rate_limited', __('code_lab.errors.rate_limited'), 429);
        }

        try {
            CodeLab::deleteProject((int) $user['id'], $projectId);
        } catch (RuntimeException $exception) {
            return $this->serviceError($exception);
        }

        Logger::info('code_lab.project_deleted', ['user_id' => (int) $user['id'], 'project_id' => $projectId]);

        return $this->json(['ok' => true, 'data' => ['id' => $projectId]]);
    }

    public function duplicateProject(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->jsonError('guest', __('code_lab.errors.guest'), 401);
        }

        $projectId = $this->positiveId($params['id'] ?? null);

        if ($projectId === null) {
            return $this->jsonError('not_found', __('code_lab.errors.not_found'), 404);
        }

        if (!$this->limit('code-lab-duplicate', (int) $user['id'], 20, 60, 10)) {
            return $this->jsonError('rate_limited', __('code_lab.errors.rate_limited'), 429);
        }

        try {
            $project = CodeLab::duplicateProject((int) $user['id'], $projectId);
        } catch (RuntimeException $exception) {
            return $this->serviceError($exception);
        }

        Logger::info('code_lab.project_duplicated', [
            'user_id'    => (int) $user['id'],
            'source_id'  => $projectId,
            'project_id' => $project['id'],
        ]);

        return $this->json(['ok' => true, 'data' => ['project' => $project]], 201);
    }

    public function createFile(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->jsonError('guest', __('code_lab.errors.guest'), 401);
        }

        $projectId = $this->positiveId($params['id'] ?? null);

        if ($projectId === null) {
            return $this->jsonError('not_found', __('code_lab.errors.not_found'), 404);
        }

        if (!$this->limit('code-lab-file-create', (int) $user['id'], 40, 160, 10)) {
            return $this->jsonError('rate_limited', __('code_lab.errors.rate_limited'), 429);
        }

        try {
            $file = CodeLab::createFile(
                (int) $user['id'],
                $projectId,
                Request::string('path'),
                Request::string('content')
            );
        } catch (RuntimeException $exception) {
            return $this->serviceError($exception);
        }

        return $this->json(['ok' => true, 'data' => ['file' => $file]], 201);
    }

    public function saveFile(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->jsonError('guest', __('code_lab.errors.guest'), 401);
        }

        $fileId = $this->positiveId($params['id'] ?? null);

        if ($fileId === null) {
            return $this->jsonError('not_found', __('code_lab.errors.not_found'), 404);
        }

        if (!$this->limit('code-lab-save', (int) $user['id'], 120, 400, 1)) {
            return $this->jsonError('rate_limited', __('code_lab.errors.rate_limited'), 429);
        }

        $path = Request::post('path', null);
        $path = is_string($path) && trim($path) !== '' ? $path : null;

        try {
            $file = CodeLab::saveFile((int) $user['id'], $fileId, Request::string('content'), $path);
        } catch (RuntimeException $exception) {
            return $this->serviceError($exception);
        }

        return $this->json(['ok' => true, 'data' => ['file' => $file]]);
    }

    public function deleteFile(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->jsonError('guest', __('code_lab.errors.guest'), 401);
        }

        $fileId = $this->positiveId($params['id'] ?? null);

        if ($fileId === null) {
            return $this->jsonError('not_found', __('code_lab.errors.not_found'), 404);
        }

        if (!$this->limit('code-lab-file-delete', (int) $user['id'], 40, 120, 10)) {
            return $this->jsonError('rate_limited', __('code_lab.errors.rate_limited'), 429);
        }

        try {
            $projectId = CodeLab::deleteFile((int) $user['id'], $fileId);
        } catch (RuntimeException $exception) {
            return $this->serviceError($exception);
        }

        return $this->json(['ok' => true, 'data' => ['id' => $fileId, 'project_id' => $projectId]]);
    }

    public function sqlTables(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->jsonError('guest', __('code_lab.errors.guest'), 401);
        }

        if (!CodeLabSql::isAvailable()) {
            return $this->jsonError('unavailable', __('code_lab.errors.unavailable'), 503);
        }

        try {
            $tables = CodeLabSql::tables((int) $user['id']);
        } catch (CodeLabSqlException $exception) {
            return $this->sqlError($exception);
        }

        return $this->json(['ok' => true, 'data' => ['tables' => $tables]]);
    }

    public function sqlTable(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->jsonError('guest', __('code_lab.errors.guest'), 401);
        }

        if (!CodeLabSql::isAvailable()) {
            return $this->jsonError('unavailable', __('code_lab.errors.unavailable'), 503);
        }

        try {
            $details = CodeLabSql::tableDetails((int) $user['id'], (string) ($params['name'] ?? ''));
        } catch (CodeLabSqlException $exception) {
            return $this->sqlError($exception);
        }

        return $this->json(['ok' => true, 'data' => ['table' => $details]]);
    }

    public function sqlExecute(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->jsonError('guest', __('code_lab.errors.guest'), 401);
        }

        if (!CodeLabSql::isAvailable()) {
            return $this->jsonError('unavailable', __('code_lab.errors.unavailable'), 503);
        }

        if (!$this->limit('code-lab-sql', (int) $user['id'], 30, 90, 1)) {
            return $this->jsonError('rate_limited', __('code_lab.errors.rate_limited'), 429);
        }

        try {
            $result = CodeLabSql::execute((int) $user['id'], (string) Request::post('sql', ''));
            $tables = CodeLabSql::tables((int) $user['id']);
        } catch (CodeLabSqlException $exception) {
            return $this->sqlError($exception);
        } catch (Throwable $exception) {
            Logger::error('code_lab.sql_failed', ['user_id' => (int) $user['id']]);

            return $this->jsonError('server', __('code_lab.errors.server'), 500);
        }

        return $this->json(['ok' => true, 'data' => ['result' => $result, 'tables' => $tables]]);
    }

    public function sqlReset(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->jsonError('guest', __('code_lab.errors.guest'), 401);
        }

        if (!CodeLabSql::isAvailable()) {
            return $this->jsonError('unavailable', __('code_lab.errors.unavailable'), 503);
        }

        if (!$this->limit('code-lab-sql-reset', (int) $user['id'], 10, 30, 10)) {
            return $this->jsonError('rate_limited', __('code_lab.errors.rate_limited'), 429);
        }

        try {
            $dropped = CodeLabSql::reset((int) $user['id']);
            $tables = CodeLabSql::tables((int) $user['id']);
        } catch (CodeLabSqlException $exception) {
            return $this->sqlError($exception);
        } catch (Throwable $exception) {
            Logger::error('code_lab.sql_reset_failed', ['user_id' => (int) $user['id']]);

            return $this->jsonError('server', __('code_lab.errors.server'), 500);
        }

        Logger::info('code_lab.sql_reset', ['user_id' => (int) $user['id'], 'dropped' => $dropped]);

        return $this->json(['ok' => true, 'data' => ['dropped' => $dropped, 'tables' => $tables]]);
    }

    public function executePhp(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->jsonError('guest', __('code_lab.errors.guest'), 401);
        }

        if (!CodeLabPhp::isAvailable()) {
            return $this->jsonError('unavailable', __('code_lab.support.php_reason'), 503);
        }

        if (!$this->limit('code-lab-php', (int) $user['id'], 10, 30, 1)) {
            return $this->jsonError('rate_limited', __('code_lab.errors.rate_limited'), 429);
        }

        $code = Request::post('code', '');

        if (!is_string($code)) {
            $code = '';
        }

        try {
            $result = CodeLabPhp::execute($code);
        } catch (RuntimeException $exception) {
            $codeName = $exception->getMessage();

            if (in_array($codeName, ['too_long', 'unavailable', 'server'], true)) {
                return $this->jsonError($codeName, __('code_lab.errors.' . $codeName), self::STATUS_BY_ERROR[$codeName]);
            }

            Logger::error('code_lab.php_failed', ['user_id' => (int) $user['id']]);

            return $this->jsonError('server', __('code_lab.errors.server'), 500);
        }

        return $this->json(['ok' => true, 'data' => ['result' => $result]]);
    }

    /**
     * Bare preview shell. The student document is assembled in the browser and
     * passed through the URL fragment, so it never touches the server. The
     * response carries its own CSP that allows only inline styles and scripts.
     */
    public function preview(array $params): Response
    {
        if ($this->user() === null) {
            return $this->redirect(url('login'));
        }

        $label = e((string) __('code_lab.preview_label'));

        $body = '<!doctype html>' . "\n"
            . '<html lang="' . e(locale()) . '">' . "\n"
            . '<head>' . "\n"
            . '<meta charset="utf-8">' . "\n"
            . '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
            . '<meta name="robots" content="noindex, nofollow">' . "\n"
            . '<title>' . $label . '</title>' . "\n"
            . '<style>html,body{margin:0;min-height:100%;}body{font-family:system-ui,-apple-system,"Segoe UI",sans-serif;color:#111;background:#fff;padding:12px;}</style>' . "\n"
            . '</head>' . "\n"
            . '<body>' . "\n"
            . '<script>' . "\n"
            . '(function () {' . "\n"
            . '  function send(type, payload) {' . "\n"
            . '    try { parent.postMessage(Object.assign({ type: type }, payload || {}), "*"); } catch (e) {}' . "\n"
            . '  }' . "\n"
            . '  function describe(value) {' . "\n"
            . '    try {' . "\n"
            . '      if (typeof value === "string") { return value; }' . "\n"
            . '      if (value instanceof Error) { return value.message; }' . "\n"
            . '      if (value === undefined) { return "undefined"; }' . "\n"
            . '      return JSON.stringify(value);' . "\n"
            . '    } catch (e) { return String(value); }' . "\n"
            . '  }' . "\n"
            . '  ["log", "info", "warn", "error", "debug"].forEach(function (level) {' . "\n"
            . '    var original = console[level] ? console[level].bind(console) : null;' . "\n"
            . '    console[level] = function () {' . "\n"
            . '      var parts = [];' . "\n"
            . '      for (var i = 0; i < arguments.length; i++) { parts.push(describe(arguments[i])); }' . "\n"
            . '      send("nv-lab-console", { level: level, message: parts.join(" ") });' . "\n"
            . '      if (original) { original.apply(null, arguments); }' . "\n"
            . '    };' . "\n"
            . '  });' . "\n"
            . '  window.onerror = function (message, source, line) {' . "\n"
            . '    send("nv-lab-console", { level: "error", message: String(message) + (line ? " (line " + line + ")" : "") });' . "\n"
            . '    return false;' . "\n"
            . '  };' . "\n"
            . '  window.addEventListener("unhandledrejection", function (event) {' . "\n"
            . '    var reason = event.reason;' . "\n"
            . '    send("nv-lab-console", { level: "error", message: reason && reason.message ? reason.message : "Unhandled promise rejection" });' . "\n"
            . '  });' . "\n"
            . '  function render(html) {' . "\n"
            . '    if (typeof html !== "string" || !html) { return; }' . "\n"
            . '    document.open();' . "\n"
            . '    document.write(html);' . "\n"
            . '    document.close();' . "\n"
            . '  }' . "\n"
            . '  window.addEventListener("message", function (event) {' . "\n"
            . '    if (event.source !== parent) { return; }' . "\n"
            . '    var data = event.data || {};' . "\n"
            . '    if (data.type === "nv-lab-run") { render(data.html); }' . "\n"
            . '  });' . "\n"
            . '  send("nv-lab-ready");' . "\n"
            . '  var hash = window.location.hash.slice(1);' . "\n"
            . '  if (!hash) { return; }' . "\n"
            . '  var html = "";' . "\n"
            . '  try { html = new URLSearchParams(hash).get("html") || ""; } catch (e) { html = ""; }' . "\n"
            . '  if (html) { render(html); }' . "\n"
            . '})();' . "\n"
            . '</script>' . "\n"
            . '</body>' . "\n"
            . '</html>';

        return Response::html($body)
            ->withHeader('Content-Security-Policy', self::previewCsp())
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * The preview must execute the student's inline HTML/CSS/JS, so inline
     * script is allowed on purpose. A nonce would make the browser ignore
     * 'unsafe-inline' and block the student's own scripts. Isolation comes from
     * the sandboxed iframe (opaque origin, no top navigation) and from this
     * policy: no network, no forms, no frames and no access to academy data.
     */
    private static function previewCsp(): string
    {
        return "default-src 'none'; "
            . "style-src 'unsafe-inline'; "
            . "script-src 'unsafe-inline'; "
            . "img-src data: blob:; "
            . "media-src data: blob:; "
            . "font-src data:; "
            . "connect-src 'none'; "
            . "form-action 'none'; "
            . "base-uri 'none'; "
            . "frame-src 'none'; "
            . "object-src 'none'; "
            . "frame-ancestors 'self'";
    }

    /**
     * @return array<string, array{label: string, mode: string, run: string, extension: string, support: string, reason: string, support_label: string, reason_text: string}>
     */
    private static function languageStatuses(): array
    {
        $languages = CodeLab::languages();
        $sqlReady  = CodeLabSql::isAvailable();

        $phpReady = CodeLabPhp::isAvailable();

        foreach ($languages as $code => &$language) {
            $language['reason']      = '';
            $language['support_label'] = __('code_lab.support.run_supported');
            $language['reason_text']   = __('code_lab.support.preview_reason');

            if ($code === 'php') {
                if (!$phpReady) {
                    $language['run']           = 'none';
                    $language['support']       = 'edit';
                    $language['reason']        = 'php_unavailable';
                    $language['support_label'] = __('code_lab.support.editing_only');
                    $language['reason_text']   = __('code_lab.support.php_reason');
                } else {
                    $language['run']           = 'php';
                    $language['support']       = 'run';
                    $language['reason']        = '';
                    $language['support_label'] = __('code_lab.support.run_supported');
                    $language['reason_text']   = __('code_lab.result.php_placeholder');
                }

                continue;
            }

            if ($code === 'sql') {
                if (!$sqlReady) {
                    $language['support']       = 'unavailable';
                    $language['reason']        = 'sql_unavailable';
                    $language['support_label'] = __('code_lab.support.unavailable');
                    $language['reason_text']   = __('code_lab.support.sql_reason');
                }

                continue;
            }

            if ($language['run'] === 'none') {
                $language['reason']        = $code === 'php' ? 'php_editing_only' : 'language_editing_only';
                $language['support_label'] = __('code_lab.support.editing_only');
                $language['reason_text']   = $code === 'php'
                    ? __('code_lab.support.php_reason')
                    : __('code_lab.support.language_reason');
            }
        }
        unset($language);

        return $languages;
    }

    private function limit(string $bucket, int $userId, int $perUser, int $perIp, int $minutes): bool
    {
        return RateLimiter::hit($bucket, (string) $userId, Request::ip(), $perUser, $perIp, $minutes);
    }

    private function serviceError(RuntimeException $exception): Response
    {
        $code = $exception->getMessage();

        if (!isset(self::STATUS_BY_ERROR[$code])) {
            Logger::error('code_lab.unexpected', ['code' => $code]);

            return $this->jsonError('server', __('code_lab.errors.server'), 500);
        }

        return $this->jsonError($code, __('code_lab.errors.' . $code), self::STATUS_BY_ERROR[$code]);
    }

    private function sqlError(CodeLabSqlException $exception): Response
    {
        $code = $exception->errorCode;

        if (!isset(self::STATUS_BY_ERROR[$code])) {
            $code = 'db_error';
        }

        $message = __('code_lab.errors.' . $code);

        if ($code === 'db_error' && $exception->getMessage() !== '' && $exception->getMessage() !== 'db_error') {
            $message = (string) __('code_lab.errors.db_error_detail', ['message' => $exception->getMessage()]);
        }

        return $this->json([
            'ok'    => false,
            'error' => [
                'code'     => $code,
                'message'  => $message,
                'position' => $exception->position,
            ],
        ], self::STATUS_BY_ERROR[$code] ?? 422);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function user(): ?array
    {
        return Auth::check() ? Auth::user() : null;
    }

    /**
     * @param mixed $raw
     */
    private function positiveId($raw): ?int
    {
        if (!is_string($raw) && !is_int($raw)) {
            return null;
        }

        $raw = (string) $raw;

        if ($raw === '' || preg_match('/^[1-9][0-9]{0,15}$/', $raw) !== 1) {
            return null;
        }

        return (int) $raw;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function privateView(string $view, array $data = [], int $status = 200): Response
    {
        return $this->view($view, $data, $status)
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = 200): Response
    {
        return Response::json($data, $status)
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    private function jsonError(string $code, string $message, int $status): Response
    {
        return $this->json([
            'ok'    => false,
            'error' => ['code' => $code, 'message' => $message],
        ], $status);
    }
}
