<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Logger;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Code Lab projects and virtual files.
 *
 * Student code is stored as data in nv_lab_files. It is never written to a
 * public directory and never included, required or eval'd.
 */
final class CodeLab
{
    public const MAX_PROJECTS = 10;

    public const MAX_FILES = 20;

    public const MAX_FILE_BYTES = 262144; // 256 KB

    public const MAX_PROJECT_BYTES = 1048576; // 1 MB

    public const MAX_NAME_LENGTH = 80;

    public const MAX_PATH_LENGTH = 191;

    /**
     * Editor languages. "run" describes what the browser may do:
     *   preview = sandboxed iframe, sql = isolated training database,
     *   none = editing only.
     *
     * @return array<string, array{label: string, mode: string, run: string, extension: string, support: string}>
     */
    public static function languages(): array
    {
        return [
            'html' => ['label' => 'HTML', 'mode' => 'htmlmixed', 'run' => 'preview', 'extension' => 'html', 'support' => 'run'],
            'css'  => ['label' => 'CSS', 'mode' => 'css', 'run' => 'preview', 'extension' => 'css', 'support' => 'run'],
            'js'   => ['label' => 'JavaScript', 'mode' => 'javascript', 'run' => 'preview', 'extension' => 'js', 'support' => 'run'],
            'php'  => ['label' => 'PHP', 'mode' => 'php', 'run' => 'none', 'extension' => 'php', 'support' => 'edit'],
            'sql'  => ['label' => 'MySQL / SQL', 'mode' => 'sql', 'run' => 'sql', 'extension' => 'sql', 'support' => 'run'],
            'py'   => ['label' => 'Python', 'mode' => 'python', 'run' => 'none', 'extension' => 'py', 'support' => 'edit'],
            'cs'   => ['label' => 'C#', 'mode' => 'text/x-csharp', 'run' => 'none', 'extension' => 'cs', 'support' => 'edit'],
            'java' => ['label' => 'Java', 'mode' => 'text/x-java', 'run' => 'none', 'extension' => 'java', 'support' => 'edit'],
            'cpp'  => ['label' => 'C++', 'mode' => 'text/x-c++src', 'run' => 'none', 'extension' => 'cpp', 'support' => 'edit'],
            'c'    => ['label' => 'C', 'mode' => 'text/x-csrc', 'run' => 'none', 'extension' => 'c', 'support' => 'edit'],
            'json' => ['label' => 'JSON', 'mode' => 'application/json', 'run' => 'none', 'extension' => 'json', 'support' => 'edit'],
            'xml'  => ['label' => 'XML', 'mode' => 'xml', 'run' => 'none', 'extension' => 'xml', 'support' => 'edit'],
            'md'   => ['label' => 'Markdown', 'mode' => 'markdown', 'run' => 'none', 'extension' => 'md', 'support' => 'edit'],
            'txt'  => ['label' => 'Plain text', 'mode' => 'text/plain', 'run' => 'none', 'extension' => 'txt', 'support' => 'edit'],
        ];
    }

    /**
     * @return array<int, array{path: string, language: string, content: string}>
     */
    public static function templates(): array
    {
        return [
            'blank' => [
                ['path' => 'index.html', 'language' => 'html', 'content' => "<!doctype html>\n<html lang=\"en\">\n<head>\n  <meta charset=\"utf-8\">\n  <title>My project</title>\n</head>\n<body>\n\n</body>\n</html>\n"],
            ],
            'html' => [
                ['path' => 'index.html', 'language' => 'html', 'content' => "<!doctype html>\n<html lang=\"en\">\n<head>\n  <meta charset=\"utf-8\">\n  <title>My first page</title>\n</head>\n<body>\n  <h1>Hello Novavix</h1>\n  <p>My first project</p>\n</body>\n</html>\n"],
            ],
            'css' => [
                ['path' => 'index.html', 'language' => 'html', 'content' => "<!doctype html>\n<html lang=\"en\">\n<head>\n  <meta charset=\"utf-8\">\n  <title>CSS practice</title>\n</head>\n<body>\n  <h1>Style me</h1>\n  <p>Change the CSS file and press Run.</p>\n</body>\n</html>\n"],
                ['path' => 'style.css', 'language' => 'css', 'content' => "body {\n  font-family: system-ui, sans-serif;\n}\n\nh1 {\n  color: #6d5efc;\n  text-align: center;\n}\n"],
            ],
            'js' => [
                ['path' => 'index.html', 'language' => 'html', 'content' => "<!doctype html>\n<html lang=\"en\">\n<head>\n  <meta charset=\"utf-8\">\n  <title>JavaScript practice</title>\n</head>\n<body>\n  <h1>Waiting...</h1>\n  <button id=\"go\">Click me</button>\n</body>\n</html>\n"],
                ['path' => 'script.js', 'language' => 'js', 'content' => "document.querySelector('#go').addEventListener('click', function () {\n  document.querySelector('h1').textContent = 'It Works!';\n});\n"],
            ],
            'php' => [
                ['path' => 'index.php', 'language' => 'php', 'content' => "<?php\n\n\$name = \"Student\";\n\n// PHP is edited and saved here. It is never executed on the academy domain.\necho \"Hello \" . \$name;\n"],
            ],
            'sql' => [
                ['path' => 'practice.sql', 'language' => 'sql', 'content' => "-- One statement at a time.\nCREATE TABLE students (\n  id INT PRIMARY KEY,\n  name VARCHAR(60) NOT NULL\n);\n"],
            ],
            'python' => [
                ['path' => 'main.py', 'language' => 'py', 'content' => "name = \"Student\"\nprint(\"Hello\", name)\n"],
            ],
        ];
    }

    /**
     * Whether migration 014 has been applied to the active database.
     *
     * The Code Lab ships before its tables are deployed, so every read and
     * write must degrade to "unavailable" instead of a 500 when the tables do
     * not exist yet. A missing table is not cached so a migration applied
     * later in the same process is picked up.
     */
    public static function isInstalled(): bool
    {
        try {
            $projects = Database::scalar("SHOW TABLES LIKE 'nv_lab_projects'");
            $files    = Database::scalar("SHOW TABLES LIKE 'nv_lab_files'");

            return $projects !== null && $files !== null;
        } catch (Throwable $exception) {
            return false;
        }
    }

    private static ?bool $assignmentColumn = null;

    /**
     * Phase 27 adds nv_lab_projects.assignment_id. Detect it so this service
     * keeps working on a database where migration 030 has not been applied.
     */
    public static function hasAssignmentColumn(): bool
    {
        if (self::$assignmentColumn === null) {
            try {
                self::$assignmentColumn = Schema::hasColumn('nv_lab_projects', 'assignment_id');
            } catch (Throwable $exception) {
                self::$assignmentColumn = false;
            }
        }

        return self::$assignmentColumn;
    }

    private static function assignmentColumnSafe(): string
    {
        if (self::$assignmentColumn === null) {
            try {
                self::$assignmentColumn = Schema::hasColumn('nv_lab_projects', 'assignment_id');
            } catch (Throwable $exception) {
                self::$assignmentColumn = false;
            }
        }

        return self::$assignmentColumn ? 'assignment_id' : 'NULL AS assignment_id';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function projectsFor(int $userId): array
    {
        if (!self::isInstalled()) {
            return [];
        }

        $assignmentFilter = self::hasAssignmentColumn() ? ' AND assignment_id IS NULL' : '';

        try {
            $projects = Database::fetchAll(
                'SELECT id, name, language, ' . self::assignmentColumnSafe() . ', created_at, updated_at
                 FROM nv_lab_projects
                 WHERE user_id = ?' . $assignmentFilter . '
                 ORDER BY updated_at DESC, id DESC',
                [$userId]
            );

            if ($projects === []) {
                return [];
            }

            $files = Database::fetchAll(
                'SELECT f.id, f.project_id, f.path, f.language, f.size_bytes, f.updated_at
                 FROM nv_lab_files f
                 JOIN nv_lab_projects p ON p.id = f.project_id
                 WHERE p.user_id = ?' . ($assignmentFilter !== '' ? ' AND p.assignment_id IS NULL' : '') . '
                 ORDER BY f.project_id, f.path',
                [$userId]
            );
        } catch (Throwable $exception) {
            // A half-applied migration must read as "no projects", never 500.
            Logger::warning('code_lab.projects_read_failed');

            return [];
        }

        $indexed = [];
        foreach ($files as $file) {
            $indexed[(int) $file['project_id']][] = [
                'id'         => (int) $file['id'],
                'path'       => (string) $file['path'],
                'language'   => (string) $file['language'],
                'size'       => (int) $file['size_bytes'],
                'updated_at' => (string) $file['updated_at'],
            ];
        }

        foreach ($projects as &$project) {
            $project['id']       = (int) $project['id'];
            $project['file_count'] = count($indexed[$project['id']] ?? []);
            $project['files']    = $indexed[$project['id']] ?? [];
        }
        unset($project);

        return $projects;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function projectFor(int $userId, int $projectId, bool $withContent = false): ?array
    {
        if (!self::isInstalled()) {
            return null;
        }

        try {
            $project = Database::fetch(
                'SELECT id, name, language, ' . self::assignmentColumnSafe() . ', created_at, updated_at
                 FROM nv_lab_projects
                 WHERE id = ? AND user_id = ?',
                [$projectId, $userId]
            );

            if ($project === null) {
                return null;
            }

            $columns = $withContent
                ? 'id, path, language, content, size_bytes, updated_at'
                : 'id, path, language, size_bytes, updated_at';

            $files = Database::fetchAll(
                'SELECT ' . $columns . ' FROM nv_lab_files WHERE project_id = ? ORDER BY path, id',
                [$projectId]
            );
        } catch (Throwable $exception) {
            Logger::warning('code_lab.project_read_failed');

            return null;
        }

        foreach ($files as &$file) {
            $file['id']   = (int) $file['id'];
            $file['size'] = (int) $file['size_bytes'];
            unset($file['size_bytes']);
        }
        unset($file);

        $project['id']    = (int) $project['id'];
        $project['files'] = $files;

        return $project;
    }

    /**
     * @return array{id: int, name: string}
     */
    public static function createProject(int $userId, string $name, string $template): array
    {
        if (!self::isInstalled()) {
            throw new RuntimeException('unavailable');
        }

        $name = self::cleanName($name);

        if ($name === null) {
            throw new RuntimeException('invalid_name');
        }

        if (!isset(self::templates()[$template])) {
            $template = 'blank';
        }

        $assignmentFilter = self::hasAssignmentColumn() ? ' AND assignment_id IS NULL' : '';
        $count = (int) Database::scalar('SELECT COUNT(*) FROM nv_lab_projects WHERE user_id = ?' . $assignmentFilter, [$userId]);
        if ($count >= self::MAX_PROJECTS) {
            throw new RuntimeException('project_limit');
        }

        if (Database::fetch('SELECT id FROM nv_lab_projects WHERE user_id = ? AND name = ?', [$userId, $name]) !== null) {
            throw new RuntimeException('duplicate_name');
        }

        $files = self::templates()[$template];

        try {
            $result = Database::transaction(static function () use ($userId, $name, $files): array {
                Database::execute(
                    'INSERT INTO nv_lab_projects (user_id, name, language) VALUES (?, ?, ?)',
                    [$userId, $name, (string) $files[0]['language']]
                );
                $projectId = Database::lastInsertId();

                foreach ($files as $file) {
                    Database::execute(
                        'INSERT INTO nv_lab_files (project_id, path, language, content, size_bytes) VALUES (?, ?, ?, ?, ?)',
                        [$projectId, $file['path'], $file['language'], $file['content'], strlen($file['content'])]
                    );
                }

                return ['id' => $projectId, 'name' => $name];
            });
        } catch (PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw new RuntimeException('duplicate_name');
            }
            throw $exception;
        }

        try {
            Achievements::evaluate($userId);
        } catch (\Throwable $exception) {
            // Badge evaluation must never fail project creation.
        }

        return $result;
    }

    public static function renameProject(int $userId, int $projectId, string $name): void
    {
        if (!self::isInstalled()) {
            throw new RuntimeException('unavailable');
        }

        $name = self::cleanName($name);

        if ($name === null) {
            throw new RuntimeException('invalid_name');
        }

        if (self::projectFor($userId, $projectId) === null) {
            throw new RuntimeException('not_found');
        }

        $duplicate = Database::fetch(
            'SELECT id FROM nv_lab_projects WHERE user_id = ? AND name = ? AND id <> ?',
            [$userId, $name, $projectId]
        );

        if ($duplicate !== null) {
            throw new RuntimeException('duplicate_name');
        }

        Database::execute(
            'UPDATE nv_lab_projects SET name = ?, updated_at = NOW() WHERE id = ? AND user_id = ?',
            [$name, $projectId, $userId]
        );
    }

    /**
     * Copy a project and all of its files. The copy gets a unique name derived
     * from the original ("name - نسخة", then "name - نسخة 2", ...), stays owned
     * by the same user and counts against the per-user project limit.
     *
     * @return array{id: int, name: string}
     */
    public static function duplicateProject(int $userId, int $projectId): array
    {
        if (!self::isInstalled()) {
            throw new RuntimeException('unavailable');
        }

        $source = self::projectFor($userId, $projectId, true);

        if ($source === null) {
            throw new RuntimeException('not_found');
        }

        $count = (int) Database::scalar('SELECT COUNT(*) FROM nv_lab_projects WHERE user_id = ?', [$userId]);
        if ($count >= self::MAX_PROJECTS) {
            throw new RuntimeException('project_limit');
        }

        if (count($source['files']) > self::MAX_FILES) {
            throw new RuntimeException('file_limit');
        }

        $totalBytes = 0;
        foreach ($source['files'] as $file) {
            $content = (string) ($file['content'] ?? '');
            $totalBytes += strlen($content);
        }

        if ($totalBytes > self::MAX_PROJECT_BYTES) {
            throw new RuntimeException('project_too_large');
        }

        $base = (string) $source['name'];
        $suffix = ' - نسخة';
        $maxBase = self::MAX_NAME_LENGTH - mb_strlen($suffix . ' 99');
        if (mb_strlen($base) > $maxBase) {
            $base = rtrim(mb_substr($base, 0, $maxBase));
        }

        $name = null;
        for ($i = 1; $i <= 99; $i++) {
            $candidate = self::cleanName($base . $suffix . ($i === 1 ? '' : ' ' . $i));

            if ($candidate === null) {
                throw new RuntimeException('invalid_name');
            }

            $exists = Database::fetch(
                'SELECT id FROM nv_lab_projects WHERE user_id = ? AND name = ?',
                [$userId, $candidate]
            );

            if ($exists === null) {
                $name = $candidate;
                break;
            }
        }

        if ($name === null) {
            throw new RuntimeException('duplicate_name');
        }

        $files = [];
        foreach ($source['files'] as $file) {
            $files[] = [
                'path'     => (string) $file['path'],
                'language' => (string) $file['language'],
                'content'  => (string) ($file['content'] ?? ''),
            ];
        }

        try {
            $result = Database::transaction(static function () use ($userId, $name, $source, $files): array {
                Database::execute(
                    'INSERT INTO nv_lab_projects (user_id, name, language) VALUES (?, ?, ?)',
                    [$userId, $name, (string) $source['language']]
                );
                $newId = Database::lastInsertId();

                foreach ($files as $file) {
                    Database::execute(
                        'INSERT INTO nv_lab_files (project_id, path, language, content, size_bytes) VALUES (?, ?, ?, ?, ?)',
                        [$newId, $file['path'], $file['language'], $file['content'], strlen($file['content'])]
                    );
                }

                return ['id' => $newId, 'name' => $name];
            });
        } catch (PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw new RuntimeException('duplicate_name');
            }
            throw $exception;
        }

        try {
            Achievements::evaluate($userId);
        } catch (\Throwable $exception) {
            // Badge evaluation must never fail project duplication.
        }

        return $result;
    }

    public static function deleteProject(int $userId, int $projectId): void
    {
        if (!self::isInstalled()) {
            throw new RuntimeException('unavailable');
        }

        if (self::hasAssignmentColumn()) {
            $linked = Database::scalar(
                'SELECT assignment_id FROM nv_lab_projects WHERE id = ? AND user_id = ?',
                [$projectId, $userId]
            );
            if ($linked !== null) {
                throw new RuntimeException('assignment_project');
            }
        }

        $deleted = Database::execute(
            'DELETE FROM nv_lab_projects WHERE id = ? AND user_id = ?',
            [$projectId, $userId]
        );

        if ($deleted === 0) {
            throw new RuntimeException('not_found');
        }
    }

    /**
     * @return array{id: int, path: string, language: string}
     */
    public static function createFile(int $userId, int $projectId, string $path, string $content = ''): array
    {
        if (!self::isInstalled()) {
            throw new RuntimeException('unavailable');
        }

        $project = self::projectFor($userId, $projectId);

        if ($project === null) {
            throw new RuntimeException('not_found');
        }

        $path = self::cleanPath($path);

        if ($path === null) {
            throw new RuntimeException('invalid_path');
        }

        $language = self::languageForPath($path);

        if ($language === null) {
            throw new RuntimeException('invalid_extension');
        }

        if (count($project['files']) >= self::MAX_FILES) {
            throw new RuntimeException('file_limit');
        }

        if (Database::fetch(
            'SELECT id FROM nv_lab_files WHERE project_id = ? AND path = ?',
            [$projectId, $path]
        ) !== null) {
            throw new RuntimeException('duplicate_path');
        }

        $content = self::cleanContent($content);

        if ($content === null) {
            throw new RuntimeException('file_too_large');
        }

        $total = (int) Database::scalar('SELECT COALESCE(SUM(size_bytes), 0) FROM nv_lab_files WHERE project_id = ?', [$projectId]);

        if ($total + strlen($content) > self::MAX_PROJECT_BYTES) {
            throw new RuntimeException('project_too_large');
        }

        Database::execute(
            'INSERT INTO nv_lab_files (project_id, path, language, content, size_bytes) VALUES (?, ?, ?, ?, ?)',
            [$projectId, $path, $language, $content, strlen($content)]
        );

        $fileId = Database::lastInsertId();
        Database::execute('UPDATE nv_lab_projects SET updated_at = NOW() WHERE id = ?', [$projectId]);

        return ['id' => $fileId, 'path' => $path, 'language' => $language];
    }

    /**
     * Save content and optionally rename the virtual path.
     *
     * @return array{id: int, path: string, language: string, size: int}
     */
    public static function saveFile(int $userId, int $fileId, string $content, ?string $newPath = null): array
    {
        if (!self::isInstalled()) {
            throw new RuntimeException('unavailable');
        }

        $file = Database::fetch(
            'SELECT f.id, f.project_id, f.path, f.language, p.user_id
             FROM nv_lab_files f
             JOIN nv_lab_projects p ON p.id = f.project_id
             WHERE f.id = ? AND p.user_id = ?',
            [$fileId, $userId]
        );

        if ($file === null) {
            throw new RuntimeException('not_found');
        }

        $content = self::cleanContent($content);

        if ($content === null) {
            throw new RuntimeException('file_too_large');
        }

        $path = (string) $file['path'];
        $language = (string) $file['language'];

        if ($newPath !== null && trim($newPath) !== '' && $newPath !== $path) {
            $path = self::cleanPath($newPath) ?? '';

            if ($path === '') {
                throw new RuntimeException('invalid_path');
            }

            $language = self::languageForPath($path) ?? '';

            if ($language === '') {
                throw new RuntimeException('invalid_extension');
            }

            if (Database::fetch(
                'SELECT id FROM nv_lab_files WHERE project_id = ? AND path = ? AND id <> ?',
                [(int) $file['project_id'], $path, $fileId]
            ) !== null) {
                throw new RuntimeException('duplicate_path');
            }
        }

        $others = (int) Database::scalar(
            'SELECT COALESCE(SUM(size_bytes), 0) FROM nv_lab_files WHERE project_id = ? AND id <> ?',
            [(int) $file['project_id'], $fileId]
        );

        if ($others + strlen($content) > self::MAX_PROJECT_BYTES) {
            throw new RuntimeException('project_too_large');
        }

        Database::execute(
            'UPDATE nv_lab_files SET path = ?, language = ?, content = ?, size_bytes = ?, updated_at = NOW() WHERE id = ?',
            [$path, $language, $content, strlen($content), $fileId]
        );
        Database::execute('UPDATE nv_lab_projects SET updated_at = NOW() WHERE id = ?', [(int) $file['project_id']]);

        return ['id' => $fileId, 'path' => $path, 'language' => $language, 'size' => strlen($content)];
    }

    public static function deleteFile(int $userId, int $fileId): int
    {
        if (!self::isInstalled()) {
            throw new RuntimeException('unavailable');
        }

        $file = Database::fetch(
            'SELECT f.id, f.project_id
             FROM nv_lab_files f
             JOIN nv_lab_projects p ON p.id = f.project_id
             WHERE f.id = ? AND p.user_id = ?',
            [$fileId, $userId]
        );

        if ($file === null) {
            throw new RuntimeException('not_found');
        }

        Database::execute('DELETE FROM nv_lab_files WHERE id = ?', [$fileId]);
        Database::execute('UPDATE nv_lab_projects SET updated_at = NOW() WHERE id = ?', [(int) $file['project_id']]);

        return (int) $file['project_id'];
    }

    /**
     * @return array{available: bool, projects: int, files: int, last_project: array<string, mixed>|null, last_file: array<string, mixed>|null}
     */
    public static function summary(int $userId): array
    {
        if (!self::isInstalled()) {
            return [
                'available'    => false,
                'projects'     => 0,
                'files'        => 0,
                'last_project' => null,
                'last_file'    => null,
            ];
        }

        $unavailable = [
            'available'    => false,
            'projects'     => 0,
            'files'        => 0,
            'last_project' => null,
            'last_file'    => null,
        ];

        try {
            $assignmentFilter = self::hasAssignmentColumn() ? ' AND assignment_id IS NULL' : '';
            $projects = (int) Database::scalar('SELECT COUNT(*) FROM nv_lab_projects WHERE user_id = ?' . $assignmentFilter, [$userId]);
            $files = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_lab_files f JOIN nv_lab_projects p ON p.id = f.project_id WHERE p.user_id = ?' . ($assignmentFilter !== '' ? ' AND p.assignment_id IS NULL' : ''),
                [$userId]
            );

            $lastProject = Database::fetch(
                'SELECT id, name, updated_at FROM nv_lab_projects WHERE user_id = ?' . $assignmentFilter . ' ORDER BY updated_at DESC, id DESC LIMIT 1',
                [$userId]
            );

            $lastFile = Database::fetch(
                'SELECT f.id, f.path, f.project_id, f.updated_at
                 FROM nv_lab_files f
                 JOIN nv_lab_projects p ON p.id = f.project_id
                 WHERE p.user_id = ?' . ($assignmentFilter !== '' ? ' AND p.assignment_id IS NULL' : '') . '
                 ORDER BY f.updated_at DESC, f.id DESC LIMIT 1',
                [$userId]
            );
        } catch (Throwable $exception) {
            Logger::warning('code_lab.summary_read_failed');

            return $unavailable;
        }

        return [
            'available'    => true,
            'projects'     => $projects,
            'files'        => $files,
            'last_project' => $lastProject,
            'last_file'    => $lastFile,
        ];
    }

    public static function languageForPath(string $path): ?string
    {
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));

        $map = [
            'html' => 'html',
            'htm'  => 'html',
            'css'  => 'css',
            'js'   => 'js',
            'mjs'  => 'js',
            'php'  => 'php',
            'sql'  => 'sql',
            'py'   => 'py',
            'cs'   => 'cs',
            'java' => 'java',
            'cpp'  => 'cpp',
            'cc'   => 'cpp',
            'cxx'  => 'cpp',
            'h'    => 'cpp',
            'hpp'  => 'cpp',
            'c'    => 'c',
            'json' => 'json',
            'xml'  => 'xml',
            'md'   => 'md',
            'markdown' => 'md',
            'txt'  => 'txt',
        ];

        return $map[$extension] ?? null;
    }

    private static function cleanName(string $name): ?string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);

        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            return null;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            return null;
        }

        return $name;
    }

    public static function cleanPath(string $path): ?string
    {
        $path = str_replace('\\', '/', trim($path));
        $path = trim($path, '/');

        if ($path === '' || strlen($path) > self::MAX_PATH_LENGTH) {
            return null;
        }

        $segments = explode('/', $path);

        if (count($segments) > 3) {
            return null;
        }

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }

            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,59}$/', $segment) !== 1) {
                return null;
            }
        }

        return implode('/', $segments);
    }

    public static function cleanContent(string $content): ?string
    {
        if (strlen($content) > self::MAX_FILE_BYTES) {
            return null;
        }

        if (strpos($content, "\0") !== false) {
            return null;
        }

        if (!mb_check_encoding($content, 'UTF-8')) {
            return null;
        }

        return $content;
    }
}
