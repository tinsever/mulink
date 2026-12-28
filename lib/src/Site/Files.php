<?php

declare(strict_types=1);

namespace MuLink\Site;

use MuLink\Federation\State;
use MuLink\Http\Response;
use MuLink\Http\Upload;
use MuLink\Node;
use MuLink\Support\Server;
use MuLink\Support\UserError;

/**
 * Bilder und Schriften für den Auftritt eines Staates. Jede Datei gehört genau einem Staat und heißt nach ihrem Inhalt.
 * Was sie enthält, entscheidet der Inhalt, nie der Name oder die Angabe des Browsers.
 */
final class Files
{
    /** So groß darf ein gespeichertes Bild sein. Größere verkleinert der Server, wenn er kann. */
    public const IMAGE_BYTES = 1500000;

    private const UPLOAD_BYTES = 15000000;

    private const SIDE = 2400;

    private const IMAGES = ['image/png', 'image/jpeg', 'image/webp'];

    /** @var list<callable(string): list<string>> */
    private array $users = [];

    public function __construct(private readonly Node $node)
    {
    }

    /** Meldet an, wer Dateien benutzt: `fn(string $stateId): list<string>`. Alle anderen räumt `prune()` weg. */
    public function usedBy(callable $user): void
    {
        $this->users[] = $user;
    }

    /** @param array<string, string>|Upload $file */
    public function addImage(State $state, array|Upload $file, string $field = 'image'): string
    {
        $content = $file['content'];
        if (\strlen($content) > self::UPLOAD_BYTES) {
            throw new UserError('Das Bild ist zu groß. Erlaubt sind 15 MB.', $field);
        }
        $type = (string)(new \finfo(\FILEINFO_MIME_TYPE))->buffer($content);
        $size = \in_array($type, self::IMAGES, true) ? @\getimagesizefromstring($content) : false;
        if ($size === false || $size['mime'] !== $type || $size[0] < 1 || $size[1] < 1) {
            throw new UserError('Bitte wähle ein Bild als PNG, JPEG oder WebP.', $field);
        }
        [$content, $type] = self::prepare($content, $type, $size[0], $size[1]);
        $size = @\getimagesizefromstring($content) ?: $size;
        if (\strlen($content) > self::IMAGE_BYTES || \max($size[0], $size[1]) > self::SIDE * 2) {
            throw new UserError('Das Bild ist zu groß. Dieser Server kann es nicht selbst verkleinern. Erlaubt sind 1,5 MB und ' . self::SIDE * 2 . ' Pixel Kantenlänge.', $field);
        }

        return $this->add($state, 'image', $type, $file['name'], $content, $size[0], $size[1]);
    }

    /** Speichert eine schon geprüfte Datei. */
    public function add(State $state, string $kind, string $type, string $name, string $content, int $width = 0, int $height = 0): string
    {
        $id = \substr(\hash('sha256', $kind . "\n" . $content), 0, 40);
        $this->node->db->insertIfMissing('site_file', [
            'state_id' => $state->id, 'id' => $id, 'kind' => $kind, 'type' => $type, 'name' => \mb_substr((string)\preg_replace('#[/\\\\\x00-\x1f]+#', '_', $name), 0, 120), 'size' => \strlen($content),
            'width' => $width, 'height' => $height, 'data' => \base64_encode($content), 'created_at' => $this->node->clock->now(),
        ]);

        return $id;
    }

    /** Angaben ohne den Inhalt. @return array{id: string, kind: string, type: string, name: string, size: int, width: int, height: int}|null */
    public function find(string $stateId, string $id): ?array
    {
        /** @var array{id: string, kind: string, type: string, name: string, size: int, width: int, height: int}|null $row */
        $row = $id === '' ? null : $this->node->db->one('SELECT id, kind, type, name, size, width, height FROM {site_file} WHERE state_id = ? AND id = ?', [$stateId, $id]);

        return $row;
    }

    public function content(string $stateId, string $id): ?string
    {
        $data = $this->node->db->value('SELECT data FROM {site_file} WHERE state_id = ? AND id = ?', [$stateId, $id]);

        return \is_string($data) ? (string)\base64_decode($data) : null;
    }

    /** Liefert eine Datei aus. Sie darf im Browser nichts ausführen und nichts nachladen. @param list<string> $kinds */
    public function response(string $stateId, string $id, array $kinds = ['image']): Response
    {
        $file = $this->find($stateId, $id);
        $content = $file !== null && \in_array($file['kind'], $kinds, true) ? $this->content($stateId, $id) : null;

        return $file === null || $content === null
            ? new Response(404, 'Nicht gefunden', ['Content-Type' => 'text/plain; charset=utf-8'])
            : new Response(200, $content, [
                'Content-Type' => $file['type'], 'Cache-Control' => 'public, max-age=31536000, immutable', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox",
            ]);
    }

    /** Löscht Dateien, die niemand mehr benutzt. Neue bleiben einen Tag lang, damit Vorschauen vollständig sind. */
    public function prune(State $state): void
    {
        $used = \array_merge([], ...\array_map(static fn (callable $user): array => $user($state->id), $this->users));
        foreach ($this->node->db->all('SELECT id FROM {site_file} WHERE state_id = ? AND created_at < ?', [$state->id, $this->node->clock->now() - 86400]) as $row) {
            if (!\in_array($row['id'], $used, true)) {
                $this->node->db->delete('site_file', ['state_id' => $state->id, 'id' => $row['id']]);
            }
        }
    }

    /**
     * Verkleinert große Bilder und schreibt Fotos neu. Dabei verschwinden Angaben wie der Aufnahmeort.
     *
     * @return array{string, string} Inhalt und Typ
     */
    private static function prepare(string $content, string $type, int $width, int $height): array
    {
        $big = \strlen($content) > self::IMAGE_BYTES || \max($width, $height) > self::SIDE;
        $image = $big || $type === 'image/jpeg' ? self::image($content) : null;
        if ($image === null) {
            return [$content, $type];
        }
        $turn = $type === 'image/jpeg' ? [3 => 180, 6 => -90, 8 => 90][self::orientation($content)] ?? 0 : 0;
        if ($turn !== 0) {
            $image = \imagerotate($image, $turn, 0) ?: $image;
        }
        $scale = \min(1, self::SIDE / \max($width, $height));
        if ($scale < 1) {
            $image = \imagescale($image, \max(1, (int)\round(\imagesx($image) * $scale)), -1, \IMG_BICUBIC) ?: $image;
        }
        foreach ($type === 'image/jpeg' ? [86, 74, 60] : [88, 76] as $quality) {
            \ob_start();
            if ($type === 'image/jpeg' || !\function_exists('imagewebp')) {
                $type === 'image/jpeg' ? \imagejpeg($image, null, $quality) : \imagepng($image, null, 9);
            } else {
                // WebP behält durchsichtige Stellen und ist viel kleiner als PNG.
                \imagepalettetotruecolor($image);
                \imagesavealpha($image, true);
                \imagewebp($image, null, $quality);
                $type = 'image/webp';
            }
            $content = (string)\ob_get_clean();
            if (\strlen($content) <= self::IMAGE_BYTES) {
                break;
            }
        }

        return [$content, (string)(new \finfo(\FILEINFO_MIME_TYPE))->buffer($content)];
    }

    /** Öffnet ein Bild zum Bearbeiten. Null, wenn der Server das nicht kann oder der Speicher dafür nicht reicht: Wenige KB können viele Millionen Bildpunkte enthalten. */
    public static function image(string $content): ?\GdImage
    {
        $size = \function_exists('imagecreatefromstring') && $content !== '' ? @\getimagesizefromstring($content) : false;
        $limit = Server::memory();
        if ($size === false || ($limit !== null && $size[0] * $size[1] * 9 > $limit - \memory_get_usage())) {
            return null;
        }

        return @\imagecreatefromstring($content) ?: null;
    }

    /** Wie die Kamera gehalten wurde, soweit der Server das lesen kann. */
    private static function orientation(string $content): int
    {
        if (!\function_exists('exif_read_data')) {
            return 1;
        }
        $stream = \fopen('php://temp', 'w+b');
        \fwrite($stream, $content);
        \rewind($stream);
        $data = @\exif_read_data($stream);
        \fclose($stream);

        return \is_array($data) ? (int)($data['Orientation'] ?? 1) : 1;
    }
}
