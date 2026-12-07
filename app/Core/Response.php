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
        return new self(
            (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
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
            'Accept-Ranges'  => 'none',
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
            if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
                readfile($this->filePath);
            }

            return;
        }

        if ($this->body !== '' && $_SERVER['REQUEST_METHOD'] !== 'HEAD') {
            echo $this->body;
        }
    }
}
