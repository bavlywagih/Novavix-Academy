<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Services\Auth;
use App\Services\CodeLabPhp;
use Throwable;

/**
 * Phase 27 — Code Lab PHP runner settings. Server-side only: the runner token
 * is never accepted from or rendered to the browser; it lives exclusively in
 * the git-ignored config.local.php as code_lab.php_runner_token.
 */
final class AdminPhpRunnerController extends Controller
{
    public function index(): Response
    {
        if (!Auth::check()) {
            return $this->redirect(url('login'));
        }

        $config = CodeLabPhp::config();
        $status = CodeLabPhp::status();

        return $this->privateResponse($this->view('admin.php_runner.index', [
            'seo'    => $this->seo(__('admin.php_runner.title'), __('admin.php_runner.lead')),
            'config' => $config,
            'status' => $status,
            'flash'  => flash_get(),
            'bodyClass' => 'page-admin page-admin-php-runner',
        ]));
    }

    public function save(): Response
    {
        if (!Auth::check()) {
            return $this->redirect(url('login'));
        }

        $enabled = (string) Request::post('enabled', '0') === '1';
        $endpoint = trim((string) Request::post('endpoint', ''));
        $timeout = (int) Request::post('timeout_seconds', 8);
        $memory = (int) Request::post('memory_mb', 64);
        $output = (int) Request::post('output_bytes', 20000);
        $version = trim((string) Request::post('php_version', '8.0'));

        $errors = [];

        if ($endpoint !== '') {
            $parts = parse_url($endpoint);
            if ($parts === false
                || !isset($parts['scheme'], $parts['host'])
                || !in_array(strtolower((string) $parts['scheme']), ['https', 'http'], true)
                || strlen($endpoint) > 255
            ) {
                $errors['endpoint'] = 'invalid_endpoint';
            }
        }
        if ($timeout < 1 || $timeout > 30) {
            $errors['timeout_seconds'] = 'invalid_timeout';
        }
        if ($memory < 16 || $memory > 512) {
            $errors['memory_mb'] = 'invalid_memory';
        }
        if ($output < 512 || $output > 100000) {
            $errors['output_bytes'] = 'invalid_output';
        }
        if (preg_match('/^\d+\.\d+$/', $version) !== 1) {
            $errors['php_version'] = 'invalid_version';
        }

        $hasToken = CodeLabPhp::config()['has_token'];

        if ($enabled && $endpoint === '') {
            $errors['endpoint'] = 'endpoint_required';
        }
        if ($enabled && !$hasToken) {
            $errors['token'] = 'token_missing';
        }

        if ($errors !== []) {
            flash_set('error', 'admin.php_runner.errors.' . (string) (reset($errors) ?: 'invalid'));
            return $this->redirect(url('admin/php-runner'));
        }

        try {
            Settings::set('php_runner.enabled', $enabled ? '1' : '0', 'bool', 'code_lab', 'تفعيل مشغّل PHP الخارجي');
            Settings::set('php_runner.endpoint', $endpoint, 'string', 'code_lab', 'عنوان مشغّل PHP الخارجي');
            Settings::set('php_runner.timeout_seconds', (string) $timeout, 'int', 'code_lab', 'مهلة تشغيل PHP بالثواني');
            Settings::set('php_runner.memory_mb', (string) $memory, 'int', 'code_lab', 'حد ذاكرة PHP بالميجابايت');
            Settings::set('php_runner.output_bytes', (string) $output, 'int', 'code_lab', 'حد مخرجات PHP بالبايت');
            Settings::set('php_runner.php_version', $version, 'string', 'code_lab', 'إصدار PHP المسموح');
        } catch (Throwable $exception) {
            flash_set('error', 'admin.php_runner.errors.save_failed');
            return $this->redirect(url('admin/php-runner'));
        }

        flash_set('success', 'admin.php_runner.flash.saved');
        return $this->redirect(url('admin/php-runner'));
    }

    private function privateResponse(Response $response): Response
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
