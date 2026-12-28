<?php

declare(strict_types=1);

namespace MuLink\Http;

use MuLink\Support\Codec;

/**
 * Eingehende Anfrage, unabhängig von der Umgebung.
 */
final class Request
{
    public readonly string $path;

    /** @var array<string, mixed> */
    public readonly array $query;

    /** @var array<string, mixed> */
    public readonly array $post;

    /**
     * Texte mit kaputten Zeichen werden hier bereinigt. Sonst scheitern Datenbank und JSON später mitten in der Arbeit.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, Upload|array{name: string, type: string, content: string}> $files
     * @param array<string, string> $headers Namen in Kleinbuchstaben
     */
    public function __construct(
        public readonly string $method,
        string $path,
        array $query = [],
        array $post = [],
        public readonly string $body = '',
        public readonly array $headers = [],
        public readonly string $clientIp = '',
        public readonly array $files = [],
    ) {
        $this->path = \mb_scrub($path, 'UTF-8');
        $this->query = self::clean($query);
        $this->post = self::clean($post);
    }

    /** @param array<string, mixed> $values @return array<string, mixed> */
    private static function clean(array $values): array
    {
        \array_walk_recursive($values, static function (mixed &$value): void {
            if (\is_string($value) && !\mb_check_encoding($value, 'UTF-8')) {
                $value = \mb_scrub($value, 'UTF-8');
            }
        });

        return $values;
    }

    public static function fromGlobals(string $path): self
    {
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (\str_starts_with($name, 'HTTP_') && \is_string($value)) {
                $headers[\strtolower(\str_replace('_', '-', \substr($name, 5)))] = $value;
            }
        }
        $headers['content-type'] = (string)($_SERVER['CONTENT_TYPE'] ?? '');
        // Manche Webspaces reichen den Kopf nur unter diesem Namen durch.
        $headers['authorization'] ??= (string)($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($headers['authorization'] === '' && \function_exists('getallheaders')) {
            // Als Apache-Modul gibt PHP den Kopf nur hier heraus.
            $headers['authorization'] = (string)(\array_change_key_case(\getallheaders())['authorization'] ?? '');
        }

        $files = [];
        foreach ($_FILES as $field => $file) {
            $names = \is_array($file['name']) ? $file['name'] : [$file['name']];
            foreach ($names as $i => $name) {
                $tmp = \is_array($file['tmp_name']) ? $file['tmp_name'][$i] : $file['tmp_name'];
                $error = \is_array($file['error']) ? $file['error'][$i] : $file['error'];
                if ($error === \UPLOAD_ERR_OK && \is_uploaded_file($tmp)) {
                    $files[$field . ($i ? "#{$i}" : '')] = new Upload((string)$name, (string)(\is_array($file['type']) ? $file['type'][$i] : $file['type']), $tmp);
                } elseif (\in_array($error, [\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true)) {
                    throw new \MuLink\Support\UserError('Die Datei ist zu groß für diesen Server.', $field);
                }
            }
        }

        return new self(
            \strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            '/' . \trim($path, '/'),
            $_GET,
            $_POST,
            (string)\file_get_contents('php://input'),
            $headers,
            (string)($_SERVER['REMOTE_ADDR'] ?? ''),
            $files
        );
    }

    public function header(string $name): string
    {
        return $this->headers[$name] ?? '';
    }

    public function query(string $name, string $default = ''): string
    {
        $value = $this->query[$name] ?? $default;

        return \is_string($value) ? $value : $default;
    }

    public function post(string $name, string $default = ''): string
    {
        $value = $this->post[$name] ?? $default;

        return \is_string($value) ? \str_replace("\r\n", "\n", $value) : $default;
    }

    /**
     * Öffnet eine hochgeladene Datei, ohne sie ganz in den Arbeitsspeicher zu holen.
     *
     * @return resource|null
     */
    public function open(string $field)
    {
        $file = $this->files[$field] ?? null;
        if ($file instanceof Upload) {
            return @\fopen($file->path, 'rb') ?: null;
        }
        if ($file === null) {
            return null;
        }
        $memory = \fopen('php://temp', 'w+b');
        \fwrite($memory, $file['content']);

        return $memory;
    }

    /** @return array<string, mixed> */
    public function json(): array
    {
        return Codec::object($this->body);
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }
}
