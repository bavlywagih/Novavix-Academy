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
use App\Services\Auth;

if (!is_installed()) {
    fwrite(STDERR, "Installation is not complete. Run install.php first.\n");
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

function nv_prompt_hidden(string $label): string
{
    $canHide = DIRECTORY_SEPARATOR === '/' && trim((string) @shell_exec('command -v stty')) !== '';

    if (!$canHide) {
        fwrite(STDOUT, $label . ' (visible input) ');
        $answer = fgets(STDIN);

        return $answer === false ? '' : trim($answer);
    }

    fwrite(STDOUT, $label);
    @shell_exec('stty -echo');
    $answer = fgets(STDIN);
    @shell_exec('stty echo');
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
