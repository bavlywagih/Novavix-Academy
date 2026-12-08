<?php

declare(strict_types=1);

/**
 * Phase 8 concurrency worker: waits until a shared wall-clock deadline, then
 * asks CertificateService to issue one certificate. Prints the JSON result.
 *
 * Usage: php tests/support/phase8-issue.php <userId> <courseId> <startAtMs>
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require dirname(__DIR__) . '/bootstrap.php';

use App\Services\CertificateService;

$userId   = (int) ($argv[1] ?? 0);
$courseId = (int) ($argv[2] ?? 0);
$startAt  = (int) ($argv[3] ?? 0);

if ($userId <= 0 || $courseId <= 0) {
    fwrite(STDERR, "usage: phase8-issue.php <userId> <courseId> <startAtMs>\n");
    exit(1);
}

while ((int) floor(microtime(true) * 1000) < $startAt) {
    usleep(2000);
}

echo json_encode(CertificateService::issueIfEligible($userId, $courseId));
