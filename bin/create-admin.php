<?php

declare(strict_types=1);

/**
 * Novavix Academy — create the first privileged account.
 *
 * Usage: php bin/create-admin.php
 *
 * Interactive only. Prompts for details and a password; there is no fixed
 * default password anywhere in the code or the database. Refuses to overwrite
 * an existing email address.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Lang;
use App\Core\RuntimeGuard;
use App\Services\Auth;

if (!is_installed()) {
    fwrite(STDERR, "Installation is not complete. Run install.php first.\n");
    exit(1);
}

// Writing a privileged account into the live database is deliberate work, so the
// exact target is printed and confirmed first (see app/Core/RuntimeGuard.php).
if (!RuntimeGuard::authorizeInteractive('create a privileged account in ' . RuntimeGuard::describeTarget())) {
    exit(1);
}

Lang::load('ar');

function nv_prompt(string $label): string
{
    fwrite(STDOUT, $label);

    $answer = fgets(STDIN);
    if ($answer === false) {
        fwrite(STDERR, "\nInput closed.\n");
        exit(1);
    }

    return trim($answer);
}

function nv_is_tty(): bool
{
    if (function_exists('stream_isatty')) {
        return @stream_isatty(STDIN);
    }

    if (function_exists('posix_isatty')) {
        return @posix_isatty(STDIN);
    }

    return false;
}

function nv_stty(): ?string
{
    if (!nv_is_tty()) {
        return null;
    }

    $command = DIRECTORY_SEPARATOR === '\\'
        ? 'where stty 2>NUL'
        : 'command -v stty 2>/dev/null';

    $output = trim((string) @shell_exec($command));
    if ($output === '') {
        return null;
    }

    $first = preg_split('/\r?\n/', $output);
    $path  = trim((string) ($first[0] ?? ''));

    return $path !== '' ? $path : null;
}

function nv_warn_visible_input(): void
{
    static $warned = false;

    if ($warned) {
        return;
    }
    $warned = true;

    fwrite(STDERR, "WARNING: secure hidden password input is unavailable in this terminal.\n");
    fwrite(STDERR, "The password will be visible while you type. Use an interactive terminal\n");
    fwrite(STDERR, "with stty support (for example Git Bash) or a password manager, and do not\n");
    fwrite(STDERR, "share your screen during entry. No password is ever passed as an argument.\n\n");
}

function nv_prompt_hidden(string $label): string
{
    $stty = nv_stty();

    if ($stty === null) {
        nv_warn_visible_input();
        fwrite(STDOUT, $label . ' ');

        $answer = fgets(STDIN);

        return $answer === false ? '' : trim($answer);
    }

    $sttyCommand = escapeshellarg($stty);
    @shell_exec($sttyCommand . ' -echo');
    $state = (string) @shell_exec($sttyCommand . ' -a');

    if (preg_match('/(^|\s)-echo(\s|$)/', $state) !== 1) {
        @shell_exec($sttyCommand . ' echo');
        nv_warn_visible_input();
        fwrite(STDOUT, $label . ' ');

        $answer = fgets(STDIN);

        return $answer === false ? '' : trim($answer);
    }

    fwrite(STDOUT, $label);
    $answer = fgets(STDIN);
    @shell_exec($sttyCommand . ' echo');
    fwrite(STDOUT, "\n");

    return $answer === false ? '' : trim($answer);
}

echo "Novavix Academy — create a privileged account\n";
echo "---------------------------------------------\n";
echo "Roles available: super_admin, admin\n\n";

$roleName = nv_prompt('Role [super_admin]: ');
$roleName = $roleName === '' ? 'super_admin' : $roleName;

if (!in_array($roleName, ['super_admin', 'admin'], true)) {
    fwrite(STDERR, "Invalid role. Use super_admin or admin.\n");
    exit(1);
}

$role = Database::fetch('SELECT id FROM nv_roles WHERE name = ?', [$roleName]);
if ($role === null) {
    fwrite(STDERR, "Role '{$roleName}' is missing. Run: php bin/migrate.php\n");
    exit(1);
}

$first    = nv_prompt('First name: ');
$last     = nv_prompt('Last name: ');
$email    = nv_prompt('Email: ');
$password = nv_prompt_hidden('Password: ');
$confirm  = nv_prompt_hidden('Confirm password: ');

if ($password !== $confirm) {
    fwrite(STDERR, "Passwords do not match.\n");
    exit(1);
}

$result = Auth::createUser(
    [
        'first_name'            => $first,
        'last_name'             => $last,
        'email'                 => $email,
        'password'              => $password,
        'password_confirmation' => $confirm,
    ],
    (string) $roleName
);

if (($result['ok'] ?? false) !== true) {
    $errors = (array) ($result['errors'] ?? []);
    fwrite(STDERR, "Account was not created:\n");

    foreach ($errors as $field => $reason) {
        fwrite(STDERR, "  - {$field}: {$reason}\n");
    }

    exit(1);
}

echo "\nCreated {$roleName} account #{$result['id']} ({$email}).\n";
