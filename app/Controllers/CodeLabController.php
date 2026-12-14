<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\AssignmentPhase27;
use App\Services\Assignments;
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
        'assignment_project'  => 422,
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

    /**
     * Assignment Mode: the workspace is scoped to one assignment's linked
     * project so the student can solve tasks, keep unsaved work when switching
     * tasks and submit an immutable snapshot.
     */
    public function assignment(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $assignmentId = $this->positiveId($params['id'] ?? null);

        if ($assignmentId === null) {
            return $this->redirect(url('student/assignments'));
        }

        $context = $this->buildAssignmentContext((int) $user['id'], $assignmentId);

        if (($context['ok'] ?? false) !== true) {
            flash_set('error', 'code_lab.assignment.unavailable');

            return $this->redirect(url('student/assignments'));
        }

        return $this->privateView('code-lab.index', [
            'seo'               => $this->seo(__('code_lab.assignment.page_title'), __('code_lab.assignment.lead')),
            'bodyClass'         => 'page-code-lab page-code-lab-assignment',
            'installed'         => CodeLab::isInstalled(),
            'projects'          => [],
            'languages'         => self::languageStatuses(),
            'templates'         => array_keys(CodeLab::templates()),
            'sqlReady'          => CodeLabSql::isAvailable(),
            'phpReady'          => CodeLabPhp::isAvailable(),
            'limits'            => [
                'projects'      => CodeLab::MAX_PROJECTS,
                'files'         => CodeLab::MAX_FILES,
                'fileBytes'     => CodeLab::MAX_FILE_BYTES,
                'projectBytes'  => CodeLab::MAX_PROJECT_BYTES,
                'sqlRows'       => CodeLabSql::MAX_ROWS,
                'sqlTables'     => CodeLabSql::MAX_TABLES,
                'sqlQueryBytes' => CodeLabSql::MAX_QUERY_BYTES,
            ],
            'summary'           => CodeLab::summary((int) $user['id']),
            'assignmentContext' => $context['context'],
        ]);
    }

    public function submitAssignment(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->jsonError('guest', __('code_lab.errors.guest'), 401);
        }

        $assignmentId = $this->positiveId($params['id'] ?? null);

        if ($assignmentId === null) {
            return $this->jsonError('not_found', __('code_lab.errors.not_found'), 404);
        }

        if (!$this->limit('code-lab-assignment-submit', (int) $user['id'], 20, 60, 10)) {
            return $this->jsonError('rate_limited', __('code_lab.errors.rate_limited'), 429);
        }

        $projectId = $this->positiveId(Request::post('project_id', null));

        if ($projectId === null) {
            $context = $this->buildAssignmentContext((int) $user['id'], $assignmentId);

            if (($context['ok'] ?? false) === true) {
                $projectId = (int) $context['context']['project']['id'];
            }
        }

        if ($projectId === null) {
            return $this->jsonError('not_found', __('code_lab.errors.not_found'), 404);
        }

        $result = AssignmentPhase27::submitFromCodeLab((int) $user['id'], $assignmentId, $projectId);

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? 'server');

            if ($reason === 'validation') {
                $errors = is_array($result['errors'] ?? null) ? $result['errors'] : [];
                $first = (string) ($errors['files'] ?? (array_values($errors)[0] ?? 'files_required'));

                return $this->json([
                    'ok'    => false,
                    'error' => [
                        'code'    => 'validation',
                        'message' => $this->submissionErrorMessage($first),
                        'detail'  => $first,
                    ],
                ], 422);
            }

            if ($reason === 'forbidden') {
                return $this->jsonError('forbidden', __('code_lab.assignment.errors.forbidden'), 403);
            }

            if ($reason === 'not_found') {
                return $this->jsonError('not_found', __('code_lab.errors.not_found'), 404);
            }

            if ($reason === 'unavailable') {
                return $this->jsonError('unavailable', __('code_lab.errors.unavailable'), 503);
            }

            Logger::error('code_lab.assignment_submit_failed', ['user_id' => (int) $user['id'], 'reason' => $reason]);

            return $this->jsonError('server', __('code_lab.errors.server'), 500);
        }

        $fresh = $this->buildAssignmentContext((int) $user['id'], $assignmentId);

        return $this->json([
            'ok'   => true,
            'data' => [
                'result'  => $result,
                'context' => ($fresh['ok'] ?? false) === true ? $fresh['context'] : null,
                'message' => __('code_lab.assignment.submit_success', ['attempt' => (string) $result['attempt_no']]),
            ],
        ]);
    }

    /**
     * Download the full project as a real ZIP archive. Students can only
     * export their own project; nothing internal or from other users is added.
     */
    public function exportProject(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $projectId = $this->positiveId($params['id'] ?? null);

        if ($projectId === null) {
            return $this->jsonError('not_found', __('code_lab.errors.not_found'), 404);
        }

        if (!$this->limit('code-lab-export', (int) $user['id'], 30, 90, 10)) {
            return $this->jsonError('rate_limited', __('code_lab.errors.rate_limited'), 429);
        }

        $project = CodeLab::projectFor((int) $user['id'], $projectId, true);

        if ($project === null) {
            return $this->jsonError('not_found', __('code_lab.errors.not_found'), 404);
        }

        if (!class_exists('ZipArchive')) {
            return $this->jsonError('export_unavailable', __('code_lab.export.unavailable'), 503);
        }

        $temp = tempnam(sys_get_temp_dir(), 'nvlab');

        if ($temp === false) {
            return $this->jsonError('export_failed', __('code_lab.export.failed'), 500);
        }

        @unlink($temp);
        $zipPath = $temp . '.zip';
        $zip = new \ZipArchive();

        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return $this->jsonError('export_failed', __('code_lab.export.failed'), 500);
        }

        $paths = [];
        $taskFolders = [];

        foreach ($project['files'] as $file) {
            $path = ltrim(str_replace('\\', '/', (string) $file['path']), '/');

            if ($path === '' || str_contains($path, '..')) {
                continue;
            }

            $zip->addFromString($path, (string) ($file['content'] ?? ''));
            $paths[$path] = true;

            if (preg_match('#^task-([1-9][0-9]*)/#', $path, $match) === 1) {
                $taskFolders[(int) $match[1]] = true;
            }
        }

        if ($paths === []) {
            $zip->close();
            @unlink($zipPath);

            return $this->jsonError('empty', __('code_lab.export.empty'), 422);
        }

        $assignmentsFilter = CodeLab::hasAssignmentColumn() && !empty($project['assignment_id']);

        if ($assignmentsFilter) {
            $readmeName = isset($paths['README.md']) ? 'README-NOVAVIX.md' : 'README.md';
            $lines = [];
            $lines[] = '# ' . (string) $project['name'];
            $lines[] = '';
            $lines[] = 'هذا المشروع صادر من Code Lab في Novavix Academy.';
            $lines[] = '';

            if ($taskFolders !== []) {
                $lines[] = '## تنظيم المهام';
                $lines[] = 'كل مهمة داخل مجلد مستقل بالشكل task-<رقم المهمة>/، ويحتوي كل مجلد على ملفات حل المهمة.';
                $lines[] = '';

                foreach (array_keys($taskFolders) as $taskId) {
                    $lines[] = '- `task-' . $taskId . '/`';
                }

                $lines[] = '';
            }

            $lines[] = '## الملفات';
            $lines[] = '';

            foreach (array_keys($paths) as $path) {
                $lines[] = '- `' . $path . '`';
            }

            $zip->addFromString($readmeName, implode("\n", $lines) . "\n");
        }

        if (!$zip->close()) {
            @unlink($zipPath);

            return $this->jsonError('export_failed', __('code_lab.export.failed'), 500);
        }

        if (!is_file($zipPath) || (int) filesize($zipPath) <= 0) {
            @unlink($zipPath);

            return $this->jsonError('export_failed', __('code_lab.export.failed'), 500);
        }

        $baseName = trim((string) preg_replace('/[\x00-\x1F\x7F"\\\\\/]+/u', ' ', (string) $project['name']));
        $baseName = trim((string) preg_replace('/\s+/u', '-', $baseName));

        if ($baseName === '') {
            $baseName = 'novavix-project-' . $projectId;
        }

        $baseName = function_exists('mb_substr') ? mb_substr($baseName, 0, 60) : substr($baseName, 0, 60);
        $fileName = $baseName . '.zip';
        $fallback = 'novavix-project-' . $projectId . '.zip';

        register_shutdown_function(static function () use ($zipPath): void {
            if (is_file($zipPath)) {
                @unlink($zipPath);
            }
        });

        Logger::info('code_lab.project_exported', [
            'user_id'    => (int) $user['id'],
            'project_id' => $projectId,
            'files'      => count($paths),
        ]);

        return Response::file($zipPath, 'application/zip', 200, [
            'Content-Disposition' => 'attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($fileName),
            'Cache-Control'       => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag'        => 'noindex, nofollow',
        ]);
    }

    /**
     * @return array{ok: bool, reason?: string, context?: array<string, mixed>}
     */
    private function buildAssignmentContext(int $userId, int $assignmentId): array
    {
        if (!AssignmentPhase27::supports() || !Assignments::available()) {
            return ['ok' => false, 'reason' => 'unavailable'];
        }

        $ensure = AssignmentPhase27::ensureAssignmentProject($userId, $assignmentId);

        if (($ensure['ok'] ?? false) !== true) {
            return ['ok' => false, 'reason' => (string) ($ensure['reason'] ?? 'forbidden')];
        }

        $rawAssignment = is_array($ensure['assignment'] ?? null) ? $ensure['assignment'] : [];
        $courseId = (int) ($rawAssignment['course_id'] ?? 0);

        if ($courseId <= 0) {
            return ['ok' => false, 'reason' => 'not_found'];
        }

        $courseData = Assignments::forCourseStudent($userId, $courseId);
        $item = null;

        foreach (($courseData['items'] ?? []) as $candidate) {
            if ((int) ($candidate['id'] ?? 0) === $assignmentId) {
                $item = $candidate;
                break;
            }
        }

        if ($item === null) {
            return ['ok' => false, 'reason' => 'forbidden'];
        }

        if ((int) ($item['allow_code_lab'] ?? 0) !== 1) {
            return ['ok' => false, 'reason' => 'code_lab_disabled'];
        }

        $project = CodeLab::projectFor($userId, (int) $ensure['project_id'], true);

        if ($project === null) {
            return ['ok' => false, 'reason' => 'unavailable'];
        }

        $tasks = is_array($ensure['tasks'] ?? null) ? $ensure['tasks'] : [];
        $taskFolderMap = [];

        foreach ($tasks as $task) {
            $taskFolderMap['task-' . (int) $task['id'] . '/'] = (int) $task['id'];
        }

        $taskFiles = [];

        foreach ($tasks as $task) {
            $taskFiles[(int) $task['id']] = [];
        }

        foreach ($project['files'] as $file) {
            $path = (string) $file['path'];

            foreach ($taskFolderMap as $prefix => $taskId) {
                if (strpos($path, $prefix) === 0) {
                    $taskFiles[$taskId][] = substr($path, strlen($prefix));
                    break;
                }
            }
        }

        $taskStates = [];

        $item['workflow_label'] = (string) __('student.assignments.statuses.' . (string) ($item['workflow_status'] ?? 'not_started'));

        foreach ($tasks as $task) {
            $taskId = (int) $task['id'];
            $relatives = $taskFiles[$taskId] ?? [];
            $taskStates[] = [
                'id'            => $taskId,
                'complete'      => $relatives !== [] && AssignmentPhase27::requiredFilesSatisfied($task, $relatives),
                'files_count'   => count($relatives),
                'missing_files' => AssignmentPhase27::requiredFilesSatisfied($task, $relatives)
                    ? []
                    : $this->missingRequiredFiles($task, $relatives),
            ];
        }

        return [
            'ok'      => true,
            'context' => [
                'assignment' => $item,
                'project'    => $project,
                'tasks'      => $tasks,
                'task_states' => $taskStates,
                'task_prefix' => 'task-',
                'submit_hint' => (string) __('code_lab.assignment.submit_hint'),
                'submit_closed' => (string) __('code_lab.assignment.submit_closed'),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $task
     * @param array<int, string> $relativePaths
     * @return array<int, string>
     */
    private function missingRequiredFiles(array $task, array $relativePaths): array
    {
        $tokens = AssignmentPhase27::requiredFileTokens((string) ($task['required_files'] ?? ''));
        $exact = [];
        $base = [];

        foreach ($relativePaths as $path) {
            $norm = ltrim(str_replace('\\', '/', (string) $path), '/');
            $exact[$norm] = true;
            $base[strtolower(basename($norm))] = true;
        }

        $missing = [];

        foreach ($tokens as $token) {
            $norm = ltrim(str_replace('\\', '/', $token), '/');

            if (!isset($exact[$norm]) && !isset($base[strtolower(basename($norm))])) {
                $missing[] = $token;
            }
        }

        return $missing;
    }

    private function submissionErrorMessage(string $code): string
    {
        $map = [
            'required'             => 'files_required',
            'too_many'             => 'too_many_files',
            'too_large'            => 'too_large',
            'method_not_allowed'   => 'method_not_allowed',
            'closed'               => 'closed',
            'too_many_attempts'    => 'too_many_attempts',
            'resubmission_closed'  => 'resubmission_closed',
        ];

        if (isset($map[$code])) {
            return (string) __('code_lab.assignment.errors.' . $map[$code]);
        }

        if (strpos($code, 'task_empty:') === 0) {
            return (string) __('code_lab.assignment.errors.task_empty');
        }

        if (strpos($code, 'missing_required:') === 0) {
            return (string) __('code_lab.assignment.errors.missing_required', [
                'files' => '',
            ]);
        }

        return (string) __('code_lab.assignment.errors.generic');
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
            . '  function installBridge() {' . "\n"
            . '    function post(type, payload) {' . "\n"
            . '      try { parent.postMessage(Object.assign({ type: type }, payload || {}), "*"); } catch (e) {}' . "\n"
            . '    }' . "\n"
            . '    function describeLocal(value) {' . "\n"
            . '      try {' . "\n"
            . '        if (typeof value === "string") { return value; }' . "\n"
            . '        if (value instanceof Error) { return value.message; }' . "\n"
            . '        if (value === undefined) { return "undefined"; }' . "\n"
            . '        return JSON.stringify(value);' . "\n"
            . '      } catch (e) { return String(value); }' . "\n"
            . '    }' . "\n"
            . '    ["log", "info", "warn", "error", "debug"].forEach(function (level) {' . "\n"
            . '      var original = console[level] ? console[level].bind(console) : null;' . "\n"
            . '      console[level] = function () {' . "\n"
            . '        var parts = [];' . "\n"
            . '        for (var i = 0; i < arguments.length; i++) { parts.push(describeLocal(arguments[i])); }' . "\n"
            . '        post("nv-lab-console", { level: level, message: parts.join(" ") });' . "\n"
            . '        if (original) { original.apply(null, arguments); }' . "\n"
            . '      };' . "\n"
            . '    });' . "\n"
            . '    window.onerror = function (message, source, line) {' . "\n"
            . '      post("nv-lab-console", { level: "error", message: String(message) + (line ? " (line " + line + ")" : "") });' . "\n"
            . '      return false;' . "\n"
            . '    };' . "\n"
            . '    window.addEventListener("unhandledrejection", function (event) {' . "\n"
            . '      var reason = event.reason;' . "\n"
            . '      post("nv-lab-console", { level: "error", message: reason && reason.message ? reason.message : "Unhandled promise rejection" });' . "\n"
            . '    });' . "\n"
            . '  }' . "\n"
            . '  installBridge();' . "\n"
            . '  function render(html) {' . "\n"
            . '    if (typeof html !== "string" || !html) { return; }' . "\n"
            . '    // document.open/write/close replaces the document and drops listeners, so' . "\n"
            . '    // re-install the console/error bridge inside the newly written document' . "\n"
            . '    // before any student script can run or throw.' . "\n"
            . '    var tag = "<scr" + "ipt>(" + installBridge.toString() + ")();</scr" + "ipt>";' . "\n"
            . '    var out = String(html);' . "\n"
            . '    var head = out.match(/<head\\b[^>]*>/i);' . "\n"
            . '    var root = out.match(/<html\\b[^>]*>/i);' . "\n"
            . '    if (head) {' . "\n"
            . '      out = out.replace(head[0], head[0] + tag);' . "\n"
            . '    } else if (root) {' . "\n"
            . '      out = out.replace(root[0], root[0] + tag);' . "\n"
            . '    } else {' . "\n"
            . '      out = tag + out;' . "\n"
            . '    }' . "\n"
            . '    document.open();' . "\n"
            . '    document.write(out);' . "\n"
            . '    document.close();' . "\n"
            . '  }' . "\n"
            . '  window.addEventListener("message", function (event) {' . "\n"
            . '    if (event.source !== parent) { return; }' . "\n"
            . '    var data = event.data || {};' . "\n"
            . '    if (data.type === "nv-lab-run") { render(data.html); }' . "\n"
            . '  });' . "\n"
            . '  try { parent.postMessage({ type: "nv-lab-ready" }, "*"); } catch (e) {}' . "\n"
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
