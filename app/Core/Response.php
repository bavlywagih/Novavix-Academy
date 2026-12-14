<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Minimal HTTP response object. Controllers return a Response; index.php
 * sends it once, after all headers are known.
 */
final class Response
{
    private ?string $filePath = null;

    /** @param array<string, string> $headers */
    public function __construct(
        private string $body = '',
        private int $status = 200,
        private array $headers = []
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     */
    public static function view(string $view, array $data = [], int $status = 200, ?string $layout = 'layouts.app', array $headers = []): self
    {
        $robots = isset($data['seo']) && is_array($data['seo'])
            ? (string) ($data['seo']['robots'] ?? '')
            : '';

        if ($robots !== '' && stripos($robots, 'noindex') !== false) {
            $headers['X-Robots-Tag'] = $robots;
        }

        return new self(View::render($view, $data, $layout), $status, $headers);
    }

    /**
     * @param array<string, string> $headers
     */
    public static function html(string $body, int $status = 200, array $headers = []): self
    {
        return new self($body, $status, $headers);
    }

    /**
     * @param mixed $data
     */
    public static function json($data, int $status = 200): self
    {
        // Invalid UTF-8 from user input must not turn a JSON reply into an
        // empty body; substitute the bad bytes instead of failing to encode.
        $body = json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );

        return new self(
            $body === false ? '{"ok":false,"error":{"code":"server"}}' : $body,
            $status,
            ['Content-Type' => 'application/json; charset=UTF-8']
        );
    }

    public static function redirect(string $url, int $status = 302): self
    {
        // Defend against header injection.
        $url = str_replace(["\r", "\n"], '', $url);

        return new self('', $status, ['Location' => $url]);
    }

    /**
     * Stream a file from private storage without loading it into memory.
     *
     * @param array<string, string> $headers
     */
    public static function file(string $path, string $mime, int $status = 200, array $headers = []): self
    {
        $size = is_file($path) ? filesize($path) : false;

        $response = new self('', $status, array_merge([
            'Content-Type'   => $mime,
            'Content-Length' => $size === false ? '0' : (string) $size,
            'Accept-Ranges'  => 'bytes',
        ], $headers));

        $response->filePath = $path;

        return $response;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    /**
     * Parse a single `bytes=` Range header against a known file size.
     *
     * @return array{start: int, end: int, length: int}|null null when the
     *         range is malformed, multi-part or cannot be satisfied.
     */
    private static function byteRange(int $size, string $header): ?array
    {
        if ($size <= 0
            || preg_match('/^bytes=(\d*)-(\d*)$/i', trim($header), $match) !== 1
        ) {
            return null;
        }

        $startRaw = $match[1];
        $endRaw   = $match[2];

        if ($startRaw === '' && $endRaw === '') {
            return null;
        }

        if ($startRaw === '') {
            // Suffix range: the last N bytes.
            $suffix = (int) $endRaw;

            if ($suffix <= 0) {
                return null;
            }

            $start = max(0, $size - $suffix);
            $end   = $size - 1;
        } else {
            $start = (int) $startRaw;
            $end   = $endRaw === '' ? $size - 1 : (int) $endRaw;
        }

        if ($start >= $size || $start > $end) {
            return null;
        }

        $end = min($end, $size - 1);

        return [
            'start'  => $start,
            'end'    => $end,
            'length' => $end - $start + 1,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;

        return $this;
    }

    public function send(): void
    {
        $fileSize = null;
        $range    = null;

        if ($this->filePath !== null && is_file($this->filePath)) {
            $size = filesize($this->filePath);

            if ($size !== false) {
                $fileSize = $size;
                $this->headers['Accept-Ranges'] = 'bytes';

                $header = (string) ($_SERVER['HTTP_RANGE'] ?? '');

                if ($header !== '') {
                    $range = self::byteRange($size, $header);

                    if ($range === null) {
                        // Unsatisfiable or unsupported range: answer 416 and
                        // never fall back to streaming the whole file.
                        $this->status = 416;
                        $this->headers['Content-Range']  = 'bytes */' . $size;
                        $this->headers['Content-Length'] = '0';
                    } else {
                        $this->status = 206;
                        $this->headers['Content-Range']  = 'bytes ' . $range['start'] . '-' . $range['end'] . '/' . $size;
                        $this->headers['Content-Length'] = (string) $range['length'];
                    }
                } else {
                    $this->headers['Content-Length'] = (string) $size;
                }
            }
        }

        if (!headers_sent()) {
            // Apache (notably on Windows) turns status codes without a known
            // reason phrase into 500, so send the status line explicitly for
            // the few custom codes we use.
            $customReasons = [419 => 'Page Expired'];

            if (isset($customReasons[$this->status])) {
                header('HTTP/1.1 ' . $this->status . ' ' . $customReasons[$this->status], true, $this->status);
            } else {
                http_response_code($this->status);
            }

            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value, true);
            }
        }

        if ($this->filePath !== null && is_file($this->filePath)) {
            if ($_SERVER['REQUEST_METHOD'] === 'HEAD' || $this->status === 416) {
                return;
            }

            if ($range !== null && $fileSize !== null) {
                $handle = fopen($this->filePath, 'rb');

                if ($handle !== false) {
                    fseek($handle, $range['start']);
                    $remaining = $range['length'];

                    while ($remaining > 0 && !feof($handle)) {
                        $chunk = fread($handle, min(8192, $remaining));

                        if ($chunk === false || $chunk === '') {
                            break;
                        }

                        echo $chunk;
                        $remaining -= strlen($chunk);
                    }

                    fclose($handle);

                    return;
                }
            }

            readfile($this->filePath);

            return;
        }

        if ($this->body !== '' && $_SERVER['REQUEST_METHOD'] !== 'HEAD') {
            echo $this->body;
        }
    }
}
