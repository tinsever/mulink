<?php

declare(strict_types=1);

namespace MuLink\Services;

use MuLink\Federation\State;
use MuLink\Http\Response;
use MuLink\Node;
use MuLink\Support\ProtocolError;

/**
 * Fremde Flaggen, Wappen und Profilbilder. Der eigene Server holt sie im Hintergrund und liefert sie selbst aus.
 * So erfährt kein fremder Server, wer hier welche Seite liest, und niemand kann ein Bild nachträglich beliebig groß machen.
 */
final class Pictures
{
    public const MAX_BYTES = 1048576;

    /** Größte Seitenlänge. Ein kleines Bild kann entpackt den Speicher des Browsers füllen. */
    private const SIDE = 4096;

    private const TYPES = [\IMAGETYPE_PNG => 'image/png', \IMAGETYPE_JPEG => 'image/jpeg', \IMAGETYPE_WEBP => 'image/webp', \IMAGETYPE_GIF => 'image/gif'];

    /** Partner bestimmen, wie viele Bilder sie nennen. Alle Grenzen gelten für den ganzen Server. */
    private const ROWS = 3000;

    private const TOTAL_BYTES = 104857600;

    /** So viele verschiedene Bilder schlägt eine Anfrage nach, und so viele neue merkt sie vor. */
    private const LOOKUPS = 300;

    private const NEW = 50;

    private const REFRESH = 604800;

    private const UNUSED = 2592000;

    /** @var array<string, array{id: string, version: string, width: int, height: int}|null> */
    private array $seen = [];

    private int $added = 0;

    public function __construct(private readonly Node $node)
    {
    }

    /** Merkt ein fremdes Bild vor und beschreibt es, sobald es hier liegt. @return array{id: string, version: string, width: int, height: int}|null */
    public function find(string $url): ?array
    {
        if (!\array_key_exists($url, $this->seen)) {
            if (\count($this->seen) >= self::LOOKUPS) {
                return null;
            }
            $this->seen[$url] = $this->look($url);
        }

        return $this->seen[$url];
    }

    /** Adresse auf dem eigenen Server, leer solange das Bild fehlt. */
    public function url(State $state, string $url): string
    {
        $picture = $this->find($url);

        return $picture === null ? '' : $this->node->config->urls->page('seiten/fremdbild/' . $picture['id'], $state, ['v' => $picture['version']]);
    }

    /** Liefert ein schon geholtes Bild aus. Unbekannte Adressen lassen sich darüber nicht abrufen. */
    public function response(string $id): Response
    {
        $row = $this->node->db->one('SELECT type, content FROM {picture} WHERE id = ?', [$id]);
        if ($row === null || $row['content'] === null || !\in_array($row['type'], self::TYPES, true)) {
            return new Response(404, 'Nicht gefunden', ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
        }

        return new Response(200, (string)\base64_decode((string)$row['content']), [
            'Content-Type' => $row['type'], 'Cache-Control' => 'public, max-age=604800', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    /** Holt fällige Bilder. Ein langsamer Server hält dabei höchstens einmal auf. */
    public function fetchDue(int $limit = 30, int $seconds = 8): int
    {
        $start = \microtime(true);
        for ($done = 0; $done < $limit && \microtime(true) - $start < $seconds; $done++) {
            $now = $this->node->clock->now();
            $row = $this->node->db->one('SELECT id, url, host, failures, next_at FROM {picture} WHERE next_at <= ? AND used_at > ? ORDER BY next_at, id LIMIT 1', [$now, $now - self::UNUSED]);
            if ($row === null) {
                break;
            }
            // Erst verschieben, dann holen: Ein zweiter Lauf fasst das Bild nicht an.
            $wait = \min(self::REFRESH, 3600 * 2 ** \min((int)$row['failures'], 8));
            if ($this->node->db->run('UPDATE {picture} SET next_at = ?, failures = failures + 1 WHERE id = ? AND next_at = ?', [$now + $wait, $row['id'], $row['next_at']]) === 0) {
                continue;
            }
            try {
                $picture = $this->fetch((string)$row['url']);
                if ($picture !== null) {
                    $this->node->db->update('picture', $picture + ['failures' => 0, 'next_at' => $now + self::REFRESH], ['id' => $row['id']]);
                }
            } catch (ProtocolError $e) {
                if ($e->isTemporary()) {
                    $this->node->db->run('UPDATE {picture} SET next_at = ? WHERE host = ? AND next_at < ?', [$now + 900, $row['host'], $now + 900]);
                }
            }
        }
        $this->seen = [];

        return $done;
    }

    /** Räumt auf, was niemand mehr ansieht, und hält den Platz in Grenzen. */
    public function cleanup(): void
    {
        $db = $this->node->db;
        $db->run('DELETE FROM {picture} WHERE used_at < ?', [$this->node->clock->now() - self::UNUSED]);
        $rows = $bytes = 0;
        foreach ($db->all('SELECT id, size FROM {picture} ORDER BY used_at DESC, id') as $row) {
            $bytes += (int)$row['size'];
            // Etwas Luft lassen, damit neue Bilder nicht bis zum nächsten Aufräumen warten.
            if (++$rows > self::ROWS * 0.8 || $bytes > self::TOTAL_BYTES * 0.8) {
                $db->delete('picture', ['id' => $row['id']]);
            }
        }
        $this->seen = [];
    }

    /** @return array{id: string, version: string, width: int, height: int}|null */
    private function look(string $url): ?array
    {
        $host = \strtolower((string)\parse_url($url, \PHP_URL_HOST));
        if (!\str_starts_with($url, 'https://') || \strlen($url) > 2000 || $host === '' || \strlen($host) > 253) {
            return null;
        }
        $db = $this->node->db;
        $now = $this->node->clock->now();
        $id = \hash('sha256', $url);
        $row = $db->one('SELECT version, width, height, used_at FROM {picture} WHERE id = ?', [$id]);
        if ($row === null) {
            if ($this->added < self::NEW && (int)$db->value('SELECT COUNT(*) FROM {picture}') < self::ROWS) {
                $this->added++;
                $db->insertIfMissing('picture', ['id' => $id, 'url' => $url, 'host' => $host, 'type' => '', 'version' => '', 'width' => 0, 'height' => 0, 'size' => 0, 'next_at' => $now, 'used_at' => $now, 'failures' => 0]);
            }

            return null;
        }
        if ((int)$row['used_at'] < $now - 86400) {
            $db->update('picture', ['used_at' => $now], ['id' => $id]);
        }

        return $row['version'] === '' ? null : ['id' => $id, 'version' => (string)$row['version'], 'width' => (int)$row['width'], 'height' => (int)$row['height']];
    }

    /** @return array{type: string, version: string, width: int, height: int, size: int, content: string}|null */
    private function fetch(string $url): ?array
    {
        $r = $this->node->http->send('GET', $url, '', ['Accept' => \implode(', ', self::TYPES)], self::MAX_BYTES);
        if ($r->status !== 200 || $r->body === '' || \strlen($r->body) > self::MAX_BYTES) {
            return null;
        }
        // Der Inhalt entscheidet, nicht die Angabe des fremden Servers. SVG kann Programme enthalten und fällt hier heraus.
        $size = @\getimagesizefromstring($r->body);
        $type = $size === false ? null : self::TYPES[$size[2]] ?? null;
        if ($size === false || $type === null || \min($size[0], $size[1]) < 1 || \max($size[0], $size[1]) > self::SIDE) {
            return null;
        }
        $total = (int)$this->node->db->value('SELECT COALESCE(SUM(size), 0) FROM {picture} WHERE id <> ?', [\hash('sha256', $url)]);
        if ($total + \strlen($r->body) > self::TOTAL_BYTES) {
            return null;
        }

        return ['type' => $type, 'version' => \substr(\hash('sha256', $r->body), 0, 12), 'width' => $size[0], 'height' => $size[1], 'size' => \strlen($r->body), 'content' => \base64_encode($r->body)];
    }
}
