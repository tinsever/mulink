<?php

declare(strict_types=1);

namespace MuLink\Services;

use MuLink\Http\Response;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\UserError;

/**
 * Anhänge, nach Prüfsumme abgelegt.
 */
final class Blobs
{
    /** Diese Typen darf der Browser direkt anzeigen, alles andere wird heruntergeladen. */
    private const INLINE = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/pdf', 'text/plain'];

    public function __construct(private readonly Node $node)
    {
    }

    public function store(string $content, string $mediaType): string
    {
        $digest = Codec::digest($content);
        $this->node->db->insertIfMissing('blob', [
            'digest' => $digest, 'media_type' => $mediaType, 'size' => \strlen($content), 'content' => \base64_encode($content), 'created_at' => $this->node->clock->now(),
        ]);

        return $digest;
    }

    /** Legt Dateiinhalte aus Feldern ab und lässt nur ihre Beschreibung stehen. */
    public function extract(array $data, array $fields): array
    {
        foreach ($fields as $field) {
            if ($field['type'] === 'files' && isset($data[$field['name']])) {
                $data[$field['name']] = $this->strip($data[$field['name']]);
            } elseif ($field['type'] === 'list' && isset($data[$field['name']])) {
                foreach ($data[$field['name']] as $i => $row) {
                    $data[$field['name']][$i] = $this->extract($row, $field['fields'] ?? []);
                }
            }
        }

        return $data;
    }

    /**
     * @param list<array<string, mixed>> $files
     * @return list<array<string, mixed>>
     */
    public function strip(array $files): array
    {
        foreach ($files as &$file) {
            if (isset($file['content'])) {
                $this->store((string)\base64_decode($file['content'], true), $file['mediaType']);
                unset($file['content']);
            }
        }

        return $files;
    }

    /**
     * Macht aus hochgeladenen Dateien Anhänge für eine Nachricht.
     *
     * @param array<string, \MuLink\Http\Upload|array{name: string, type: string, content: string}> $uploads
     * @return list<array<string, mixed>>
     */
    public function fromUploads(array $uploads, string $field): array
    {
        $files = [];
        $total = 0;
        foreach ($uploads as $key => $upload) {
            if ($key !== $field && !\str_starts_with($key, $field . '#')) {
                continue;
            }
            $total += \strlen($upload['content']);
            $name = \trim((string)\preg_replace('#[/\\\\\x00-\x1f]+#', '_', $upload['name'])) ?: 'datei';
            $files[] = [
                'name' => \mb_substr($name, -200), 'mediaType' => $this->detect($upload['content'], $upload['type']), 'size' => \strlen($upload['content']),
                'digest' => Codec::digest($upload['content']), 'content' => \base64_encode($upload['content']),
            ];
        }
        $limit = (int)($this->node->config->maxMessageBytes * 0.7);
        if ($total > $limit) {
            throw new UserError('Die Anhänge sind zusammen zu groß. Erlaubt sind ' . \floor($limit / 104857.6) / 10 . ' MB.', $field);
        }

        return $files;
    }

    private function detect(string $content, string $claimed): string
    {
        if (\class_exists(\finfo::class)) {
            $type = (new \finfo(\FILEINFO_MIME_TYPE))->buffer($content);
            if (\is_string($type) && $type !== '') {
                return $type;
            }
        }

        return \preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $claimed) === 1 ? \strtolower($claimed) : 'application/octet-stream';
    }

    public function response(string $digest, string $name): Response
    {
        $row = $this->node->db->one('SELECT * FROM {blob} WHERE digest = ?', [$digest]) ?? throw UserError::notFound('Die Datei');
        $content = (string)\base64_decode($row['content']);
        $response = Response::download($content, $name, $row['media_type']);
        if (!\in_array($row['media_type'], self::INLINE, true)) {
            return $response;
        }

        return new Response(200, $content, [
            'Content-Type' => $row['media_type'], 'Content-Disposition' => \str_replace('attachment', 'inline', $response->headers['Content-Disposition']),
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox", 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
