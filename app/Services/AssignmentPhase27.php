<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Phase 27 assignment additions: tasks, rich instructions sanitising,
 * real ZIP validation, immutable Code Lab snapshots, correction feedback and
 * per-attempt review history. All methods are stateless or transactional and
 * never execute student content.
 */
final class AssignmentPhase27
{
    public const MAX_TASKS = 20;
    public const MAX_TASK_FILES = 200;
    public const MAX_ZIP_ENTRIES = 200;
    public const MAX_ZIP_UNCOMPRESSED = 104857600; // 100 MB
    public const MAX_FEEDBACK_NOTES = 40;
    public const MAX_NOTE_LENGTH = 2000;

    public const TASK_KINDS = [
        'deduction'   => 'deductions',
        'mistake'     => 'mistakes',
        'alternative' => 'solutions',
        'tip'         => 'tips',
        'note'        => 'notes',
    ];

    /** Dangerous executable/script types that must never be inside a submitted ZIP. */
    private const ZIP_BLOCKED_EXTENSIONS = [
        'exe', 'bat', 'cmd', 'com', 'msi', 'msp', 'mst', 'dll', 'sys', 'scr',
        'cpl', 'ps1', 'psm1', 'psd1', 'vbs', 'vbe', 'wsf', 'wsh', 'hta', 'jar',
        'sh', 'bash', 'zsh', 'phar', 'phtml', 'htaccess', 'so', 'bin', 'lnk',
        'reg', 'scf', 'inf', 'gadget', 'application', 'appref-ms',
    ];

    public static function supports(): bool
    {
        try {
            return Assignments::available()
                && Schema::hasColumn('nv_assignments', 'publish_at')
                && Schema::hasColumn('nv_assignments', 'allow_zip')
                && Schema::hasColumn('nv_assignments', 'allow_code_lab')
                && Schema::hasTable('nv_assignment_tasks')
                && Schema::hasTable('nv_assignment_snapshots')
                && Schema::hasTable('nv_assignment_submission_tasks')
                && Schema::hasTable('nv_assignment_feedback')
                && Schema::hasTable('nv_assignment_grade_history');
        } catch (Throwable $exception) {
            return false;
        }
    }

    /** Sanitize editor HTML. Returns safe HTML (empty string when blank). */
    public static function sanitizeRich(?string $html): string
    {
        $html = (string) ($html ?? '');

        if (trim($html) === '') {
            return '';
        }

        $clean = HtmlSanitizer::sanitize($html);

        return trim($clean);
    }

    /** Safe render helper: sanitized HTML, or escaped text with line breaks. */
    public static function renderRich(?string $html): string
    {
        $clean = self::sanitizeRich($html);

        if ($clean === '') {
            return '';
        }

        if (preg_match('/<[a-z][a-z0-9]*\b/i', $clean) === 1) {
            return $clean;
        }

        return nl2br(e($clean));
    }

    /**
     * Parse tasks from input (tasks_json JSON string or tasks array).
     *
     * @param array<string, mixed> $input
     * @param array<string, string> $errors
     * @return array<int, array<string, mixed>>
     */
    public static function normalizeTasks(array $input, float $assignmentMax, array &$errors): array
    {
        $raw = $input['tasks_json'] ?? ($input['tasks'] ?? null);

        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }

        if (is_string($raw)) {
            $decoded = json_decode($raw, true);

            if (!is_array($decoded)) {
                $errors['tasks'] = 'invalid_tasks';
                return [];
            }

            $raw = $decoded;
        }

        if (!is_array($raw)) {
            $errors['tasks'] = 'invalid_tasks';
            return [];
        }

        if (count($raw) > self::MAX_TASKS) {
            $errors['tasks'] = 'too_many_tasks';
            return [];
        }

        $tasks = [];
        $scoreSum = 0.0;
        $scored = 0;

        foreach (array_values($raw) as $index => $task) {
            if (!is_array($task)) {
                $errors['tasks'] = 'invalid_tasks';
                continue;
            }

            // Deleted placeholder rows from the builder are ignored.
            if (isset($task['deleted']) && Assignments::truthyValue($task['deleted'])) {
                continue;
            }

            $title = trim((string) ($task['title_ar'] ?? ($task['title'] ?? '')));

            if ($title === '') {
                $errors['tasks'] = 'task_title_required';
                continue;
            }

            if (mb_strlen($title) > 160) {
                $errors['tasks'] = 'task_title_too_long';
                $title = mb_substr($title, 0, 160);
            }

            $description = self::sanitizeRich((string) ($task['description_ar'] ?? ($task['description'] ?? '')));

            if (mb_strlen($description) > Assignments::MAX_DESCRIPTION) {
                $errors['tasks'] = 'task_description_too_long';
                $description = mb_substr($description, 0, Assignments::MAX_DESCRIPTION);
            }

            $requiredFiles = self::cleanRequiredFiles((string) ($task['required_files'] ?? ''));
            $notes = self::sanitizeRich((string) ($task['notes_ar'] ?? ($task['notes'] ?? '')));

            if (mb_strlen($notes) > 5000) {
                $errors['tasks'] = 'task_notes_too_long';
                $notes = mb_substr($notes, 0, 5000);
            }

            $taskScore = null;
            $rawScore = $task['max_score'] ?? '';

            if ($rawScore !== null && $rawScore !== '') {
                $candidate = str_replace(',', '.', trim((string) $rawScore));

                if ($candidate !== '') {
                    if (preg_match('/^\d{1,5}(?:\.\d{1,2})?$/', $candidate) !== 1) {
                        $errors['tasks'] = 'invalid_task_score';
                    } else {
                        $taskScore = (float) $candidate;

                        if ($assignmentMax > 0 && $taskScore > $assignmentMax) {
                            $errors['tasks'] = 'task_score_exceeds_max';
                        }

                        $scoreSum += $taskScore;
                        $scored++;
                    }
                }
            }

            $taskId = 0;

            if (isset($task['id']) && is_scalar($task['id']) && ctype_digit(trim((string) $task['id']))) {
                $taskId = (int) $task['id'];
            }

            $tasks[] = [
                'id'             => $taskId,
                'title_ar'       => $title,
                'description_ar' => $description === '' ? null : $description,
                'required_files' => $requiredFiles,
                'notes_ar'       => $notes === '' ? null : $notes,
                'max_score'      => $taskScore,
                'sort_order'     => ($index + 1) * 10,
            ];
        }

        if (!isset($errors['tasks']) && $scored > 0 && $assignmentMax > 0 && $scoreSum > $assignmentMax + 0.001) {
            $errors['tasks'] = 'task_score_sum_exceeds_max';
        }

        return $tasks;
    }

    public static function cleanRequiredFiles(string $value): string
    {
        $parts = preg_split('/[\r\n,،;؛]+/u', $value) ?: [];
        $clean = [];

        foreach ($parts as $part) {
            $part = trim(preg_replace('/\s+/u', ' ', $part) ?? '');

            if ($part === '') {
                continue;
            }

            $part = str_replace(['\\', "\0"], ['/', ''], $part);
            $part = ltrim($part, '/');

            while (str_contains($part, '../') || str_contains($part, '/./')) {
                $part = str_replace(['../', '/./'], '', $part);
            }

            if ($part === '' || $part === '..' || mb_strlen($part) > 120) {
                continue;
            }

            $clean[$part] = true;

            if (count($clean) >= 12) {
                break;
            }
        }

        $result = implode(', ', array_keys($clean));

        return mb_substr($result, 0, 500);
    }

    /**
     * Replace/upsert an assignment's tasks. Historical submission task rows
     * keep their own title and are linked with ON DELETE SET NULL.
     *
     * @param array<int, array<string, mixed>> $tasks
     */
    public static function saveTasks(int $assignmentId, array $tasks): void
    {
        if (!self::supports() || $assignmentId <= 0) {
            return;
        }

        $existing = Database::fetchAll(
            'SELECT id FROM nv_assignment_tasks WHERE assignment_id = ?',
            [$assignmentId]
        );
        $existingIds = array_map(static fn (array $row): int => (int) $row['id'], $existing);
        $kept = [];

        foreach ($tasks as $task) {
            $id = (int) ($task['id'] ?? 0);

            if ($id > 0 && in_array($id, $existingIds, true) && !in_array($id, $kept, true)) {
                Database::execute(
                    'UPDATE nv_assignment_tasks
                     SET title_ar = ?, description_ar = ?, required_files = ?, notes_ar = ?,
                         max_score = ?, sort_order = ?
                     WHERE id = ? AND assignment_id = ?',
                    [
                        $task['title_ar'],
                        $task['description_ar'],
                        $task['required_files'],
                        $task['notes_ar'],
                        $task['max_score'],
                        $task['sort_order'],
                        $id,
                        $assignmentId,
                    ]
                );
                $kept[] = $id;
                continue;
            }

            Database::execute(
                'INSERT INTO nv_assignment_tasks
                    (assignment_id, title_ar, description_ar, required_files, notes_ar, max_score, sort_order)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                [
                    $assignmentId,
                    $task['title_ar'],
                    $task['description_ar'],
                    $task['required_files'],
                    $task['notes_ar'],
                    $task['max_score'],
                    $task['sort_order'],
                ]
            );
        }

        foreach ($existingIds as $id) {
            if (!in_array($id, $kept, true)) {
                Database::execute(
                    'DELETE FROM nv_assignment_tasks WHERE id = ? AND assignment_id = ?',
                    [$id, $assignmentId]
                );
            }
        }
    }

    /** @return array<int, array<string, mixed>> */
    public static function tasksForAssignment(int $assignmentId): array
    {
        if (!self::supports()) {
            return [];
        }

        $rows = Database::fetchAll(
            'SELECT id, assignment_id, title_ar, description_ar, required_files, notes_ar,
                    max_score, sort_order
             FROM nv_assignment_tasks
             WHERE assignment_id = ?
             ORDER BY sort_order ASC, id ASC',
            [$assignmentId]
        );

        return array_map(static function (array $row): array {
            $description = (string) ($row['description_ar'] ?? '');
            $notes = (string) ($row['notes_ar'] ?? '');

            return [
                'id'                  => (int) $row['id'],
                'assignment_id'       => (int) $row['assignment_id'],
                'title_ar'            => (string) $row['title_ar'],
                'description_ar'      => $description,
                'description_html'    => self::renderRich($description),
                'required_files'      => (string) ($row['required_files'] ?? ''),
                'required_list'       => self::requiredFileTokens((string) ($row['required_files'] ?? '')),
                'notes_ar'            => $notes,
                'notes_html'          => self::renderRich($notes),
                'max_score'           => $row['max_score'] === null ? null : (float) $row['max_score'],
                'sort_order'          => (int) ($row['sort_order'] ?? 0),
            ];
        }, $rows);
    }

    /** @return array<int, string> */
    public static function requiredFileTokens(string $value): array
    {
        $parts = preg_split('/[\r\n,،;؛]+/u', $value) ?: [];
        $out = [];

        foreach ($parts as $part) {
            $part = trim(str_replace('\\', '/', $part));
            $part = ltrim($part, '/');

            if ($part !== '' && $part !== '..' && !str_contains($part, '../')) {
                $out[] = $part;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @param array<int, string> $relativePaths
     * @param array<string, mixed> $task
     */
    public static function requiredFilesSatisfied(array $task, array $relativePaths): bool
    {
        $tokens = self::requiredFileTokens((string) ($task['required_files'] ?? ''));

        if ($tokens === []) {
            return true;
        }

        $exact = [];
        $base = [];

        foreach ($relativePaths as $path) {
            $norm = ltrim(str_replace('\\', '/', (string) $path), '/');
            $exact[$norm] = true;
            $base[strtolower(basename($norm))] = true;
        }

        foreach ($tokens as $token) {
            $norm = ltrim(str_replace('\\', '/', $token), '/');

            if (isset($exact[$norm]) || isset($base[strtolower(basename($norm))])) {
                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * Validate a real ZIP upload without ever extracting it.
     *
     * @param array<string, mixed> $file $_FILES item
     * @return array{ok: bool, error?: string, entries?: array<int, array{name: string, size: int}>}
     */
    public static function validateZipFile(array $file): array
    {
        $tmp = (string) ($file['tmp_name'] ?? '');

        if ($tmp === '' || !is_file($tmp)) {
            return ['ok' => false, 'error' => 'upload_failed'];
        }

        if (!class_exists(ZipArchive::class)) {
            return ['ok' => false, 'error' => 'zip_unavailable'];
        }

        $zip = new ZipArchive();

        if ($zip->open($tmp, ZipArchive::RDONLY) !== true) {
            return ['ok' => false, 'error' => 'invalid_zip'];
        }

        $count = (int) $zip->numFiles;

        if ($count <= 0) {
            $zip->close();
            return ['ok' => false, 'error' => 'invalid_zip'];
        }

        if ($count > self::MAX_ZIP_ENTRIES) {
            $zip->close();
            return ['ok' => false, 'error' => 'zip_too_many_files'];
        }

        $zipSize = (int) @filesize($tmp);
        $total = 0;
        $entries = [];
        $seen = [];

        for ($i = 0; $i < $count; $i++) {
            $stat = $zip->statIndex($i);

            if (!is_array($stat)) {
                $zip->close();
                return ['ok' => false, 'error' => 'invalid_zip'];
            }

            $name = (string) ($stat['name'] ?? '');
            $name = str_replace("\0", '', $name);

            if ($name === '') {
                $zip->close();
                return ['ok' => false, 'error' => 'invalid_zip'];
            }

            // Directories are validated but not listed as files.
            if (str_ends_with($name, '/')) {
                $dirCheck = self::safeZipPath(rtrim($name, '/'), true);

                if ($dirCheck === null) {
                    $zip->close();
                    return ['ok' => false, 'error' => 'zip_unsafe_path'];
                }

                continue;
            }

            $safe = self::safeZipPath($name, false);

            if ($safe === null) {
                $zip->close();
                return ['ok' => false, 'error' => 'zip_unsafe_path'];
            }

            $parts = explode('/', $safe);
            $base = strtolower((string) end($parts));

            if ($base === '' || $base[0] === '.') {
                $zip->close();
                return ['ok' => false, 'error' => 'zip_unsafe_path'];
            }

            // __MACOSX metadata is harmless but never useful; reject to keep it clean.
            if (str_starts_with($safe, '__MACOSX/')) {
                $zip->close();
                return ['ok' => false, 'error' => 'zip_unsafe_path'];
            }

            $extension = strtolower(pathinfo($base, PATHINFO_EXTENSION));

            if ($extension !== '' && in_array($extension, self::ZIP_BLOCKED_EXTENSIONS, true)) {
                $zip->close();
                return ['ok' => false, 'error' => 'zip_dangerous_file'];
            }

            if (isset($seen[strtolower($safe)])) {
                $zip->close();
                return ['ok' => false, 'error' => 'invalid_zip'];
            }
            $seen[strtolower($safe)] = true;

            $size = (int) ($stat['size'] ?? 0);

            if ($size < 0) {
                $zip->close();
                return ['ok' => false, 'error' => 'invalid_zip'];
            }

            $total += $size;

            if ($total > self::MAX_ZIP_UNCOMPRESSED) {
                $zip->close();
                return ['ok' => false, 'error' => 'zip_too_large'];
            }

            $entries[] = ['name' => mb_substr($safe, 0, 240), 'size' => $size];
        }

        $zip->close();

        if ($entries === []) {
            return ['ok' => false, 'error' => 'invalid_zip'];
        }

        if ($zipSize > 0 && $total > 0 && ($total / max(1, $zipSize)) > 120) {
            return ['ok' => false, 'error' => 'zip_too_large'];
        }

        return ['ok' => true, 'entries' => $entries];
    }

    private static function safeZipPath(string $name, bool $directory): ?string
    {
        if (str_contains($name, '\\') || str_contains($name, "\0")) {
            return null;
        }

        if (str_starts_with($name, '/') || preg_match('/^[A-Za-z]:/', $name) === 1) {
            return null;
        }

        if (mb_strlen($name) > 240) {
            return null;
        }

        $segments = explode('/', $name);

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }

            if (preg_match('/[\x00-\x1F\x7F]/', $segment) === 1) {
                return null;
            }
        }

        return $name;
    }

    /**
     * Ensure the student's assignment-scoped Code Lab project exists with a
     * starter file inside each task folder. Ownership is always user+assignment.
     *
     * @return array<string, mixed>
     */
    public static function ensureAssignmentProject(int $userId, int $assignmentId): array
    {
        if ($userId <= 0 || $assignmentId <= 0) {
            return ['ok' => false, 'reason' => 'forbidden'];
        }

        if (!self::supports()) {
            return ['ok' => false, 'reason' => 'unavailable'];
        }

        try {
            return Database::transaction(static function () use ($userId, $assignmentId): array {
                $ctx = self::assignmentForStudent($userId, $assignmentId, true);

                if (($ctx['ok'] ?? false) !== true) {
                    return $ctx;
                }

                $assignment = $ctx['assignment'];
                $tasks = $ctx['tasks'];

                $project = Database::fetch(
                    'SELECT id, name, language FROM nv_lab_projects
                     WHERE user_id = ? AND assignment_id = ? FOR UPDATE',
                    [$userId, $assignmentId]
                );

                if ($project === null) {
                    $baseName = 'واجب ' . $assignmentId . ' — ' . mb_substr((string) $assignment['title_ar'], 0, 50);
                    $name = $baseName;
                    $suffix = 2;

                    while ((int) Database::scalar(
                        'SELECT COUNT(*) FROM nv_lab_projects WHERE user_id = ? AND name = ?',
                        [$userId, $name]
                    ) > 0) {
                        $name = $baseName . ' (' . $suffix . ')';
                        $suffix++;
                    }

                    Database::execute(
                        "INSERT INTO nv_lab_projects (user_id, assignment_id, name, language)
                         VALUES (?, ?, ?, 'html')",
                        [$userId, $assignmentId, $name]
                    );
                    $projectId = Database::lastInsertId();

                    if ($tasks === []) {
                        $title = htmlspecialchars((string) $assignment['title_ar'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                        $content = "<!doctype html>\n<html lang=\"ar\" dir=\"rtl\">\n<head>\n"
                            . "  <meta charset=\"utf-8\">\n"
                            . "  <meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
                            . "  <title>" . $title . "</title>\n"
                            . "</head>\n<body>\n  <h1>" . $title . "</h1>\n"
                            . "  <!-- ابدأ حل الواجب هنا -->\n</body>\n</html>\n";

                        Database::execute(
                            'INSERT INTO nv_lab_files (project_id, path, language, content, size_bytes)
                             VALUES (?, ?, ?, ?, ?)',
                            [$projectId, 'index.html', 'html', $content, strlen($content)]
                        );
                    }

                    foreach ($tasks as $task) {
                        $path = 'task-' . (int) $task['id'] . '/index.html';
                        $title = htmlspecialchars((string) $task['title_ar'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                        $content = "<!doctype html>\n<html lang=\"ar\" dir=\"rtl\">\n<head>\n"
                            . "  <meta charset=\"utf-8\">\n"
                            . "  <meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
                            . "  <title>" . $title . "</title>\n"
                            . "</head>\n<body>\n  <h1>" . $title . "</h1>\n"
                            . "  <!-- ابدأ حل المهمة هنا -->\n</body>\n</html>\n";

                        Database::execute(
                            'INSERT INTO nv_lab_files (project_id, path, language, content, size_bytes)
                             VALUES (?, ?, ?, ?, ?)',
                            [$projectId, $path, 'html', $content, strlen($content)]
                        );
                    }
                } else {
                    $projectId = (int) $project['id'];
                }

                return [
                    'ok'         => true,
                    'project_id' => $projectId,
                    'assignment' => $assignment,
                    'tasks'      => $tasks,
                ];
            });
        } catch (Throwable $exception) {
            return ['ok' => false, 'reason' => 'server_error'];
        }
    }

    /**
     * Load assignment + tasks for a student, enforcing published course,
     * enrollment, publish date and Code Lab policy.
     *
     * @return array<string, mixed>
     */
    public static function assignmentForStudent(int $userId, int $assignmentId, bool $requireCodeLab = true): array
    {
        $row = Database::fetch(
            'SELECT a.*, c.title_ar AS course_title_ar, c.slug AS course_slug,
                    c.status AS course_status, l.title_ar AS lesson_title_ar
             FROM nv_assignments a
             INNER JOIN nv_courses c ON c.id = a.course_id
             LEFT JOIN nv_course_lessons l ON l.id = a.lesson_id
             WHERE a.id = ?',
            [$assignmentId]
        );

        if ($row === null) {
            return ['ok' => false, 'reason' => 'not_found'];
        }

        if ((int) $row['is_published'] !== 1 || (string) $row['course_status'] !== 'published') {
            return ['ok' => false, 'reason' => 'not_found'];
        }

        if (!empty($row['publish_at']) && strtotime((string) $row['publish_at']) > time()) {
            return ['ok' => false, 'reason' => 'not_found'];
        }

        $enrolled = (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_course_enrollments
             WHERE user_id = ? AND course_id = ? AND status IN (?, ?)',
            [$userId, (int) $row['course_id'], 'active', 'completed']
        ) === 1;

        if (!$enrolled) {
            return ['ok' => false, 'reason' => 'forbidden'];
        }

        if ($requireCodeLab && (int) ($row['allow_code_lab'] ?? 0) !== 1) {
            return ['ok' => false, 'reason' => 'code_lab_disabled'];
        }

        $assignment = Assignments::formatAssignmentRow($row);

        return [
            'ok'         => true,
            'assignment' => $assignment,
            'tasks'      => self::tasksForAssignment($assignmentId),
        ];
    }

    /**
     * Submit an immutable snapshot of the student's assignment project.
     * Later edits to the project never alter the reviewed snapshot.
     *
     * @return array<string, mixed>
     */
    public static function submitFromCodeLab(int $userId, int $assignmentId, int $projectId): array
    {
        if ($userId <= 0 || $assignmentId <= 0 || $projectId <= 0) {
            return ['ok' => false, 'reason' => 'validation', 'errors' => ['files' => 'required']];
        }

        if (!self::supports()) {
            return ['ok' => false, 'reason' => 'unavailable'];
        }

        $result = Database::transaction(static function () use ($userId, $assignmentId, $projectId): array {
            $assignment = Database::fetch(
                'SELECT a.*, c.status AS course_status
                 FROM nv_assignments a
                 INNER JOIN nv_courses c ON c.id = a.course_id
                 WHERE a.id = ? FOR UPDATE',
                [$assignmentId]
            );

            if ($assignment === null) {
                return ['ok' => false, 'reason' => 'not_found'];
            }

            if ((int) $assignment['is_published'] !== 1
                || (string) $assignment['course_status'] !== 'published'
                || (!empty($assignment['publish_at']) && strtotime((string) $assignment['publish_at']) > time())
            ) {
                return ['ok' => false, 'reason' => 'not_found'];
            }

            $enrolled = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_course_enrollments
                 WHERE user_id = ? AND course_id = ? AND status IN (?, ?)',
                [$userId, (int) $assignment['course_id'], 'active', 'completed']
            ) === 1;

            if (!$enrolled) {
                return ['ok' => false, 'reason' => 'forbidden'];
            }

            if ((int) ($assignment['allow_code_lab'] ?? 0) !== 1) {
                return ['ok' => false, 'reason' => 'validation', 'errors' => ['files' => 'method_not_allowed']];
            }

            $project = Database::fetch(
                'SELECT id, user_id, assignment_id FROM nv_lab_projects
                 WHERE id = ? AND user_id = ? AND assignment_id = ? FOR UPDATE',
                [$projectId, $userId, $assignmentId]
            );

            if ($project === null) {
                return ['ok' => false, 'reason' => 'forbidden'];
            }

            $tasks = self::tasksForAssignment($assignmentId);
            $fileRows = Database::fetchAll(
                'SELECT path, language, content, size_bytes FROM nv_lab_files
                 WHERE project_id = ? ORDER BY path ASC',
                [$projectId]
            );

            if ($fileRows === []) {
                return ['ok' => false, 'reason' => 'validation', 'errors' => ['files' => 'required']];
            }

            $allFiles = [];
            $totalBytes = 0;
            $byTask = [];

            foreach ($tasks as $task) {
                $byTask[(int) $task['id']] = [];
            }

            foreach ($fileRows as $file) {
                $path = (string) $file['path'];
                $content = (string) $file['content'];
                $bytes = strlen($content);

                if (count($allFiles) >= self::MAX_TASK_FILES) {
                    return ['ok' => false, 'reason' => 'validation', 'errors' => ['files' => 'too_many']];
                }

                $totalBytes += $bytes;

                if ($totalBytes > 2 * 1024 * 1024) {
                    return ['ok' => false, 'reason' => 'validation', 'errors' => ['files' => 'too_large']];
                }

                $taskId = 0;
                $relative = $path;

                if (preg_match('#^task-([1-9][0-9]*)/(.+)$#', $path, $m) === 1) {
                    $taskId = (int) $m[1];
                    $relative = $m[2];
                }

                if ($taskId > 0 && !isset($byTask[$taskId])) {
                    // Files in a removed task folder are not part of any active task.
                    continue;
                }

                $entry = [
                    'task_id'       => $taskId,
                    'path'          => $path,
                    'relative_path' => $relative,
                    'language'      => (string) ($file['language'] ?? 'html'),
                    'content'       => $content,
                    'size_bytes'    => $bytes,
                ];
                $allFiles[] = $entry;

                if ($taskId > 0) {
                    $byTask[$taskId][] = $entry;
                }
            }

            if ($allFiles === []) {
                return ['ok' => false, 'reason' => 'validation', 'errors' => ['files' => 'required']];
            }

            $taskFilesMap = [];

            foreach ($tasks as $task) {
                $taskId = (int) $task['id'];
                $files = $byTask[$taskId] ?? [];
                $relatives = array_map(static fn (array $f): string => (string) $f['relative_path'], $files);

                if ($files === []) {
                    return ['ok' => false, 'reason' => 'validation', 'errors' => ['files' => 'task_empty:' . $taskId]];
                }

                if (!self::requiredFilesSatisfied($task, $relatives)) {
                    return ['ok' => false, 'reason' => 'validation', 'errors' => ['files' => 'missing_required:' . $taskId]];
                }

                $taskFilesMap[$taskId] = $files;
            }

            $policy = Assignments::policyForRow($assignment);
            $isLate = false;

            if ($assignment['due_at'] !== null
                && strtotime((string) $assignment['due_at']) !== false
                && time() > strtotime((string) $assignment['due_at'])
            ) {
                if ($policy['late_policy'] === 'allow') {
                    $isLate = true;
                } else {
                    return ['ok' => false, 'reason' => 'validation', 'errors' => ['files' => 'closed']];
                }
            }

            $attempts = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_assignment_submissions WHERE assignment_id = ? AND user_id = ?',
                [$assignmentId, $userId]
            );

            $last = null;
            if ($attempts >= 1) {
                $last = Database::fetch(
                    'SELECT status FROM nv_assignment_submissions
                     WHERE assignment_id = ? AND user_id = ?
                     ORDER BY attempt_no DESC, id DESC LIMIT 1',
                    [$assignmentId, $userId]
                );
            }
            $resubmissionRequested = $last !== null && (string) $last['status'] === 'resubmission_requested';

            if ($attempts >= $policy['max_attempts'] && !$resubmissionRequested) {
                return ['ok' => false, 'reason' => 'validation', 'errors' => ['files' => 'too_many_attempts']];
            }

            if ($attempts >= 1 && !$policy['allow_resubmission'] && !$resubmissionRequested) {
                return ['ok' => false, 'reason' => 'validation', 'errors' => ['files' => 'resubmission_closed']];
            }

            $filesJson = json_encode($allFiles, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if ($filesJson === false) {
                throw new RuntimeException('Snapshot encoding failed.');
            }

            Database::execute(
                'INSERT INTO nv_assignment_snapshots
                    (assignment_id, user_id, project_id, files_json, files_count, total_bytes)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [$assignmentId, $userId, $projectId, $filesJson, count($allFiles), $totalBytes]
            );
            $snapshotId = Database::lastInsertId();

            $attemptNo = $attempts + 1;

            Database::execute(
                "INSERT INTO nv_assignment_submissions
                    (assignment_id, user_id, attempt_no, text_answer, link_url, snapshot_id,
                     source, status, is_late, submitted_at)
                 VALUES (?, ?, ?, NULL, NULL, ?, 'code_lab', 'submitted', ?, NOW())",
                [$assignmentId, $userId, $attemptNo, $snapshotId, $isLate ? 1 : 0]
            );
            $submissionId = Database::lastInsertId();

            foreach ($tasks as $task) {
                $taskId = (int) $task['id'];
                $taskFiles = $taskFilesMap[$taskId] ?? [];
                $encoded = json_encode(array_map(static function (array $file): array {
                    unset($file['content']);

                    return $file;
                }, $taskFiles), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                Database::execute(
                    'INSERT INTO nv_assignment_submission_tasks
                        (submission_id, task_id, task_title, max_score, files_json, status)
                     VALUES (?, ?, ?, ?, ?, ?)',
                    [
                        $submissionId,
                        $taskId,
                        (string) $task['title_ar'],
                        $task['max_score'],
                        $encoded === false ? null : $encoded,
                        'pending',
                    ]
                );
            }

            if ($tasks === []) {
                // No explicit tasks: one implicit row carrying the whole snapshot files.
                $encoded = json_encode(array_map(static function (array $file): array {
                    unset($file['content']);

                    return $file;
                }, $allFiles), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                Database::execute(
                    'INSERT INTO nv_assignment_submission_tasks
                        (submission_id, task_id, task_title, max_score, files_json, status)
                     VALUES (?, NULL, ?, ?, ?, ?)',
                    [
                        $submissionId,
                        (string) $assignment['title_ar'],
                        (float) $assignment['max_score'],
                        $encoded === false ? null : $encoded,
                        'pending',
                    ]
                );
            }

            AdminAudit::record(
                $userId,
                AdminAudit::ASSIGNMENT_UPDATE,
                $assignmentId,
                ['entity' => 'assignment', 'operation' => 'submit_code_lab', 'entity_id' => $submissionId]
            );

            return [
                'ok'           => true,
                'changed'      => true,
                'id'           => $submissionId,
                'attempt_no'   => $attemptNo,
                'is_late'      => $isLate,
                'snapshot_id'  => $snapshotId,
                'files_count'  => count($allFiles),
                'tasks_count'  => count($tasks),
                'status'       => 'submitted',
            ];
        });

        return $result;
    }

    /**
     * Persist a complete review and send correction details to the student.
     * Everything becomes visible atomically only when this succeeds.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function saveReview(
        int $actorUserId,
        int $submissionId,
        array $input,
        $authorize
    ): array {
        return Database::transaction(static function () use ($actorUserId, $submissionId, $input, $authorize): array {
            if (!is_callable($authorize)) {
                return ['ok' => false, 'reason' => 'forbidden'];
            }

            $auth = $authorize();
            $ctx = $auth['ctx'] ?? null;

            if ($ctx === null) {
                return ['ok' => false, 'reason' => 'forbidden'];
            }

            $submission = Database::fetch(
                'SELECT s.id, s.user_id, s.assignment_id, s.attempt_no, s.status, a.max_score,
                        a.course_id, a.title_ar, c.title_ar AS course_title_ar
                 FROM nv_assignment_submissions s
                 INNER JOIN nv_assignments a ON a.id = s.assignment_id
                 INNER JOIN nv_courses c ON c.id = a.course_id
                 WHERE s.id = ? FOR UPDATE',
                [$submissionId]
            );

            if ($submission === null) {
                return ['ok' => false, 'reason' => 'not_found'];
            }

            if (!Assignments::contextCanWriteCourse($ctx, (int) $submission['course_id'])) {
                return ['ok' => false, 'reason' => 'forbidden'];
            }

            $errors = [];
            $assignmentId = (int) $submission['assignment_id'];
            $assignmentMax = (float) $submission['max_score'];

            $scoreInput = $input['score'] ?? '';
            $score = Assignments::normalizeScoreInput($scoreInput, $assignmentMax);

            if ($score === false || $score === null) {
                $errors['score'] = 'invalid_score';
            }

            $general = trim((string) ($input['feedback'] ?? ''));

            if (mb_strlen($general) > 2000) {
                $general = mb_substr($general, 0, 2000);
            }

            // Task rows
            $taskRows = Database::fetchAll(
                'SELECT id, task_id, task_title, max_score, score, feedback
                 FROM nv_assignment_submission_tasks
                 WHERE submission_id = ? ORDER BY id ASC FOR UPDATE',
                [$submissionId]
            );

            if ($taskRows === []) {
                $taskRowsImplicit = Database::fetchAll(
                    'SELECT t.id, t.task_id, t.title_ar AS task_title, t.max_score
                     FROM nv_assignment_tasks t WHERE t.assignment_id = ? ORDER BY t.sort_order, t.id',
                    [$assignmentId]
                );

                foreach ($taskRowsImplicit as $task) {
                    Database::execute(
                        'INSERT INTO nv_assignment_submission_tasks
                            (submission_id, task_id, task_title, max_score, status)
                         VALUES (?, ?, ?, ?, ?)',
                        [$submissionId, (int) $task['id'], $task['task_title'], $task['max_score'], 'pending']
                    );
                }

                $taskRows = Database::fetchAll(
                    'SELECT id, task_id, task_title, max_score, score, feedback
                     FROM nv_assignment_submission_tasks
                     WHERE submission_id = ? ORDER BY id ASC FOR UPDATE',
                    [$submissionId]
                );
            }

            $taskScoresInput = is_array($input['task_scores'] ?? null) ? $input['task_scores'] : [];
            $taskFeedbacksInput = is_array($input['task_feedback'] ?? null) ? $input['task_feedback'] : [];
            $taskSnapshot = [];

            foreach ($taskRows as $row) {
                $rowId = (int) $row['id'];
                $taskMax = $row['max_score'] !== null ? (float) $row['max_score'] : $assignmentMax;
                $raw = $taskScoresInput[$rowId] ?? '';
                $taskScore = null;

                if (is_scalar($raw) && trim((string) $raw) !== '') {
                    $taskScore = Assignments::normalizeScoreInput($raw, $taskMax);

                    if ($taskScore === false || $taskScore === null) {
                        $errors['task_score_' . $rowId] = 'invalid_score';
                    }
                }

                $tFeedback = trim((string) ($taskFeedbacksInput[$rowId] ?? ''));

                if (mb_strlen($tFeedback) > 2000) {
                    $tFeedback = mb_substr($tFeedback, 0, 2000);
                }

                $taskSnapshot[] = [
                    'id'       => $rowId,
                    'task_id'  => $row['task_id'] === null ? null : (int) $row['task_id'],
                    'title'    => (string) $row['task_title'],
                    'max'      => $taskMax,
                    'score'    => $taskScore,
                    'feedback' => $tFeedback,
                ];
            }

            if ($taskSnapshot !== [] && $score !== false && $score !== null) {
                // Task scores are independent components; each is bounded by its own max.
            }

            // Correction entries
            $entries = [];
            $kindMap = [
                'deductions' => 'deduction',
                'mistakes'   => 'mistake',
                'solutions'  => 'alternative',
                'tips'       => 'tip',
            ];

            foreach ($kindMap as $field => $kind) {
                $text = (string) ($input[$field] ?? '');
                $lines = preg_split('/\r\n|\r|\n/u', $text) ?: [];

                foreach ($lines as $line) {
                    $line = trim($line);

                    if ($line === '') {
                        continue;
                    }

                    if (mb_strlen($line) > self::MAX_NOTE_LENGTH) {
                        $line = mb_substr($line, 0, self::MAX_NOTE_LENGTH);
                    }

                    $entries[] = ['kind' => $kind, 'task_id' => null, 'body' => $line];
                }
            }

            $notes = $input['notes'] ?? [];

            if (is_array($notes)) {
                foreach ($notes as $note) {
                    if (!is_array($note)) {
                        continue;
                    }

                    $body = trim((string) ($note['body'] ?? ''));

                    if ($body === '') {
                        continue;
                    }

                    if (mb_strlen($body) > self::MAX_NOTE_LENGTH) {
                        $body = mb_substr($body, 0, self::MAX_NOTE_LENGTH);
                    }

                    $taskId = isset($note['task_id']) && ctype_digit((string) $note['task_id'])
                        ? (int) $note['task_id']
                        : 0;

                    $entries[] = ['kind' => 'note', 'task_id' => $taskId > 0 ? $taskId : null, 'body' => $body];
                }
            }

            if (count($entries) > self::MAX_FEEDBACK_NOTES) {
                $entries = array_slice($entries, 0, self::MAX_FEEDBACK_NOTES);
            }

            // Validate linked task ids belong to this assignment (or null).
            $validTaskIds = array_map(
                static fn (array $t): int => (int) $t['id'],
                Assignments::taskRowsForAssignmentId($assignmentId)
            );

            foreach ($entries as $index => $entry) {
                if ($entry['task_id'] !== null && !in_array((int) $entry['task_id'], $validTaskIds, true)) {
                    $entries[$index]['task_id'] = null;
                }
            }

            if ($errors !== []) {
                return ['ok' => false, 'reason' => 'validation', 'errors' => $errors];
            }

            $feedbackText = $general === '' ? null : $general;

            Database::execute(
                'UPDATE nv_assignment_submissions
                 SET status = ?, score = ?, feedback = ?, graded_by = ?, graded_at = NOW()
                 WHERE id = ?',
                ['graded', $score, $feedbackText, $actorUserId, $submissionId]
            );

            $taskScoresEncoded = [];

            foreach ($taskRows as $row) {
                $rowId = (int) $row['id'];
                $raw = $taskScoresInput[$rowId] ?? '';
                $taskMax = $row['max_score'] !== null ? (float) $row['max_score'] : $assignmentMax;
                $taskScore = null;

                if (is_scalar($raw) && trim((string) $raw) !== '') {
                    $taskScore = Assignments::normalizeScoreInput($raw, $taskMax);
                }

                $tFeedback = trim((string) ($taskFeedbacksInput[$rowId] ?? ''));
                $hasScore = $taskScore !== false && $taskScore !== null;

                Database::execute(
                    'UPDATE nv_assignment_submission_tasks
                     SET score = ?, feedback = ?, status = ?
                     WHERE id = ? AND submission_id = ?',
                    [
                        $hasScore ? $taskScore : null,
                        $tFeedback === '' ? null : $tFeedback,
                        $hasScore || $tFeedback !== '' ? 'reviewed' : 'pending',
                        $rowId,
                        $submissionId,
                    ]
                );

                $taskScoresEncoded[] = [
                    'row_id'   => $rowId,
                    'task_id'  => $row['task_id'] === null ? null : (int) $row['task_id'],
                    'title'    => (string) $row['task_title'],
                    'score'    => $hasScore ? (float) $taskScore : null,
                    'max'      => $taskMax,
                    'feedback' => $tFeedback,
                ];
            }

            Database::execute(
                'DELETE FROM nv_assignment_feedback WHERE submission_id = ?',
                [$submissionId]
            );

            foreach ($entries as $entry) {
                Database::execute(
                    'INSERT INTO nv_assignment_feedback
                        (submission_id, assignment_id, user_id, author_id, kind, task_id, body,
                         is_visible, sent_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 1, NOW())',
                    [
                        $submissionId,
                        $assignmentId,
                        (int) $submission['user_id'],
                        $actorUserId,
                        $entry['kind'],
                        $entry['task_id'],
                        $entry['body'],
                    ]
                );
            }

            Database::execute(
                'INSERT INTO nv_assignment_grade_history
                    (submission_id, actor_id, action, score, task_scores_json, feedback)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [
                    $submissionId,
                    $actorUserId,
                    'feedback_sent',
                    $score,
                    json_encode($taskScoresEncoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null,
                    $feedbackText,
                ]
            );

            AdminAudit::record(
                $actorUserId,
                AdminAudit::ASSIGNMENT_UPDATE,
                $assignmentId,
                ['entity' => 'assignment', 'operation' => 'send_correction', 'entity_id' => $submissionId]
            );

            return [
                'ok'            => true,
                'changed'       => true,
                'user_id'       => (int) $submission['user_id'],
                'assignment_id' => $assignmentId,
                'attempt_no'    => (int) $submission['attempt_no'],
                'title_ar'      => (string) $submission['title_ar'],
                'course_ar'     => (string) $submission['course_title_ar'],
                'score'         => (float) $score,
                'max_score'     => $assignmentMax,
                'feedback'      => $general,
            ];
        });
    }
}
