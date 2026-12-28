<?php

declare(strict_types=1);

namespace MuLink\Http;

use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;

final class Response
{
    /**
     * @param array<string, string> $headers
     * @param bool $redirected Antwort einer anderen Adresse als der angefragten
     * @param resource|null $file Offene Datei, die statt `$body` hinausgeht
     */
    public function __construct(
        public readonly int $status,
        public readonly string $body = '',
        public readonly array $headers = [],
        public readonly bool $redirected = false,
        public readonly mixed $file = null,
    ) {
    }

    /** @param array<string, string> $headers */
    public static function json(mixed $data, int $status = 200, array $headers = []): self
    {
        return new self($status, Codec::json($data), $headers + [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ] + ($status === 401 ? ['WWW-Authenticate' => 'MuLink'] : [])); // Bei 401 verlangt HTTP diesen Kopf.
    }

    /** JSON aus einer offenen Datei. @param resource $file */
    public static function file(mixed $file): self
    {
        return new self(200, '', ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'], file: $file);
    }

    /** @param array<string, string> $extra */
    public static function error(ProtocolError $e, array $extra = []): self
    {
        $headers = $extra + ($e->isTemporary() ? ['Retry-After' => (string)($e->details['retryAfter'] ?? 60)] : []);

        return self::json(['error' => $e->toArray()], $e->status(), $headers);
    }

    public static function redirect(string $url, int $status = 302): self
    {
        return new self($status, '', ['Location' => $url, 'Cache-Control' => 'no-store']);
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($status, $html, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    /** @param string|resource $content Text oder eine offene Datei, die in Abschnitten hinausgeht */
    public static function download(mixed $content, string $name, string $type = 'application/octet-stream'): self
    {
        $file = \is_string($content) ? null : $content;
        $ascii = \preg_replace('/[^A-Za-z0-9._-]+/', '-', $name);

        return new self(200, \is_string($content) ? $content : '', [
            'Content-Type' => $type,
            'Content-Disposition' => "attachment; filename=\"{$ascii}\"; filename*=UTF-8''" . \rawurlencode($name),
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], file: $file);
    }

    /** Länge des Inhalts in Byte */
    public function length(): int
    {
        return $this->file === null ? \strlen($this->body) : (int)(\fstat($this->file)['size'] ?? 0);
    }

    /** @return array<string, mixed> */
    public function decode(): array
    {
        return Codec::object($this->body);
    }

    /** Wie `decode()`. Was sich nicht lesen lässt, gilt als leer. @return array<string, mixed> */
    public function data(): array
    {
        try {
            return $this->decode();
        } catch (ProtocolError) {
            return [];
        }
    }

    public function send(): void
    {
        \http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            \header($name . ': ' . \str_replace(["\r", "\n"], '', $value));
        }
        if ($this->file === null) {
            echo $this->body;

            return;
        }
        \rewind($this->file);
        while (!\feof($this->file)) {
            echo (string)\fread($this->file, 262144);
            // Ein Ausgabepuffer hielte sonst die ganze Datei im Arbeitsspeicher.
            if (\ob_get_level() > 0) {
                \ob_flush();
            }
            \flush();
        }
    }
}
