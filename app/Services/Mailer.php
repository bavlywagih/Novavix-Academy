<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Logger;

/**
 * Minimal mail abstraction with three drivers:
 *
 * - log  (default): writes delivery metadata only to storage/logs/mail-*.log.
 *         Message bodies are never logged because reset links contain tokens.
 * - mock: enabled only in the testing environment; keeps messages in memory
 *         for assertions and never opens a network connection.
 * - smtp: native socket transport with STARTTLS/SSL and AUTH LOGIN. Credentials
 *         live only in the git-ignored config/config.local.php.
 *
 * No external dependency or Composer package is required.
 */
final class Mailer
{
    /** @var array<int, array{to: string, subject: string, body: string}> */
    private static array $outbox = [];

    public static function send(string $to, string $subject, string $body): bool
    {
        $to = trim($to);

        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false
            || preg_match('/[\r\n]/', $subject) === 1
        ) {
            return false;
        }

        $driver = strtolower(trim((string) Config::get('mail.driver', 'log')));

        if ($driver === 'log') {
            return self::writeLog($to, $subject, $body, 'log');
        }

        if ($driver === 'mock') {
            if ((string) Config::get('app.env', 'local') !== 'testing') {
                Logger::warning('mail.mock_refused_outside_testing');
                return false;
            }

            self::$outbox[] = ['to' => $to, 'subject' => $subject, 'body' => $body];

            return self::writeLog($to, $subject, $body, 'mock');
        }

        if ($driver === 'smtp') {
            try {
                return self::sendSmtp($to, $subject, $body);
            } catch (\Throwable $exception) {
                Logger::warning('mail.smtp_failed', [
                    'host'   => (string) Config::get('mail.host', ''),
                    'reason' => $exception->getMessage(),
                ]);

                return false;
            }
        }

        Logger::warning('mail.transport_unavailable', ['driver' => $driver]);

        return false;
    }

    /** Reset the in-memory test outbox (testing driver only). */
    public static function resetMock(): void
    {
        self::$outbox = [];
    }

    /** @return array<int, array{to: string, subject: string, body: string}> */
    public static function mockOutbox(): array
    {
        return self::$outbox;
    }

    /**
     * Arabic RTL HTML email layout. Callers pass plain text; every dynamic
     * value is escaped here before it reaches the message body.
     */
    public static function template(string $title, string $bodyText, string $ctaLabel = '', string $ctaUrl = ''): string
    {
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $site = (string) Config::get('app.name', 'Novavix Academy');
        $safeTitle = $e($title);
        $safeBody = nl2br($e($bodyText));
        $cta = '';

        if ($ctaLabel !== '' && $ctaUrl !== '' && preg_match('#^https?://#i', $ctaUrl) === 1) {
            $cta = '<p style="margin:24px 0 0;text-align:center;">'
                . '<a href="' . $e($ctaUrl) . '" style="display:inline-block;padding:12px 24px;'
                . 'background:#1f6feb;color:#ffffff;border-radius:8px;text-decoration:none;font-weight:700;">'
                . $e($ctaLabel) . '</a></p>';
        }

        return '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . $safeTitle . '</title></head>'
            . '<body style="margin:0;padding:24px;background:#f4f6fb;font-family:Tahoma,Arial,sans-serif;color:#1b1f2a;">'
            . '<div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:14px;padding:28px;'
            . 'border:1px solid #e3e8f2;text-align:right;">'
            . '<p style="margin:0 0 18px;font-size:14px;color:#5b6475;">' . $e($site) . '</p>'
            . '<h1 style="margin:0 0 14px;font-size:20px;line-height:1.5;">' . $safeTitle . '</h1>'
            . '<div style="font-size:15px;line-height:1.8;color:#2a3140;">' . $safeBody . '</div>'
            . $cta
            . '</div></body></html>';
    }

    private static function writeLog(string $to, string $subject, string $body, string $transport): bool
    {
        $directory = NV_BASE_PATH . '/storage/logs';

        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return false;
        }

        $record = [
            'time'          => date('c'),
            'transport'     => $transport,
            'to'            => $to,
            'from'          => (string) Config::get('mail.from_email', 'no-reply@novavix.academy'),
            'subject'       => $subject,
            'body_redacted' => true,
            'body_length'   => mb_strlen($body),
        ];

        $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($line === false) {
            return false;
        }

        return @file_put_contents(
            $directory . '/mail-' . date('Y-m-d') . '.log',
            $line . PHP_EOL,
            FILE_APPEND | LOCK_EX
        ) !== false;
    }

    private static function sendSmtp(string $to, string $subject, string $body): bool
    {
        $host = trim((string) Config::get('mail.host', ''));
        $port = (int) Config::get('mail.port', 587);
        $encryption = strtolower(trim((string) Config::get('mail.encryption', 'tls')));
        $username = (string) Config::get('mail.username', '');
        $password = (string) Config::get('mail.password', '');
        $fromEmail = trim((string) Config::get('mail.from_email', 'no-reply@novavix.academy'));
        $fromName = trim((string) Config::get('mail.from_name', (string) Config::get('app.name', 'Novavix')));
        $timeout = max(3, min(30, (int) Config::get('mail.timeout', 10)));

        if ($host === '' || filter_var($fromEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new \RuntimeException('SMTP host or sender address is not configured.');
        }

        if (!in_array($encryption, ['tls', 'ssl', 'none'], true)) {
            throw new \RuntimeException('Unsupported SMTP encryption mode.');
        }

        if ($port <= 0 || $port > 65535) {
            $port = $encryption === 'ssl' ? 465 : ($encryption === 'tls' ? 587 : 25);
        }

        $transport = $encryption === 'ssl' ? 'ssl://' : 'tcp://';
        $context = stream_context_create([
            'ssl' => [
                'verify_peer'       => true,
                'verify_peer_name'  => true,
                'allow_self_signed' => false,
            ],
        ]);

        $socket = @stream_socket_client(
            $transport . $host . ':' . $port,
            $errno,
            $errstr,
            $timeout,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if ($socket === false) {
            throw new \RuntimeException('SMTP connection failed (' . (int) $errno . ').');
        }

        stream_set_timeout($socket, $timeout);

        try {
            self::expect($socket, [220]);
            $hostname = self::ehloName();
            self::command($socket, 'EHLO ' . $hostname, [250]);

            if ($encryption === 'tls') {
                self::command($socket, 'STARTTLS', [220]);

                if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new \RuntimeException('SMTP STARTTLS negotiation failed.');
                }

                self::command($socket, 'EHLO ' . $hostname, [250]);
            }

            if ($username !== '') {
                if ($password === '') {
                    throw new \RuntimeException('SMTP password is missing.');
                }

                $auth = self::command($socket, 'AUTH LOGIN', [334]);
                self::command($socket, base64_encode($username), [334]);
                self::command($socket, base64_encode($password), [235]);
            }

            self::command($socket, 'MAIL FROM:<' . $fromEmail . '>', [250]);
            self::command($socket, 'RCPT TO:<' . $to . '>', [250, 251]);
            self::command($socket, 'DATA', [354]);

            $headers = [
                'Date: ' . date('r'),
                'From: ' . self::encodeHeader($fromName) . ' <' . $fromEmail . '>',
                'To: <' . $to . '>',
                'Subject: ' . self::encodeHeader($subject),
                'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $hostname . '>',
                'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: base64',
            ];

            $data = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($body), 76, "\r\n");
            $data = preg_replace('/^\./m', '..', $data);

            fwrite($socket, $data . "\r\n.\r\n");
            self::expect($socket, [250]);
            self::command($socket, 'QUIT', [221]);

            return true;
        } finally {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
    }

    private static function encodeHeader(string $value): string
    {
        $clean = str_replace(["\r", "\n"], '', trim($value));

        if (preg_match('/[^\x20-\x7E]/', $clean) === 1) {
            return '=?UTF-8?B?' . base64_encode($clean) . '?=';
        }

        return $clean;
    }

    private static function ehloName(): string
    {
        $host = (string) ($_SERVER['SERVER_NAME'] ?? '');
        $clean = preg_replace('/[^A-Za-z0-9.\-]/', '', $host);

        return is_string($clean) && $clean !== '' ? $clean : 'localhost';
    }

    /**
     * @param resource $socket
     */
    private static function command($socket, string $command, array $expected): string
    {
        fwrite($socket, $command . "\r\n");

        return self::expect($socket, $expected);
    }

    /**
     * Read a multi-line SMTP reply and assert its first code.
     *
     * @param resource $socket
     * @param array<int, int> $expected
     */
    private static function expect($socket, array $expected): string
    {
        $reply = '';

        while (($line = fgets($socket, 1024)) !== false) {
            $reply .= $line;

            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }

        if ($reply === '') {
            throw new \RuntimeException('SMTP server closed the connection.');
        }

        $code = (int) substr($reply, 0, 3);

        if (!in_array($code, $expected, true)) {
            throw new \RuntimeException('Unexpected SMTP reply code ' . $code . '.');
        }

        return $reply;
    }
}
