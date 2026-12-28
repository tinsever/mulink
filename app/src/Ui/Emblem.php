<?php

declare(strict_types=1);

namespace MuLink\Standalone\Ui;

use MuLink\Federation\State;
use MuLink\Http\Response;
use MuLink\Node;
use MuLink\Standalone\App;
use MuLink\Ui\Renderer;

/**
 * Wappen, Flagge oder Zeichen eines Staates. Es erscheint in seinen eigenen Proportionen und ohne Rahmen.
 * Wer keines hinterlegt hat, bekommt auch keines: Dann steht der Name für sich.
 */
final class Emblem
{
    /** Verweis auf das Bild oder leer. Hinterlegte Bilder liefert die Anwendung einzeln aus, damit der Browser sie behält. */
    public static function source(App $app, State $state): string
    {
        $flag = $state->text('flag');
        if (!Renderer::isImage($flag)) {
            return '';
        }
        if (\str_starts_with($flag, 'https://')) {
            return $app->node()->pictures()->url($state, $flag);
        }

        return Frame::base($app) . '/index.php?zeichen=' . \rawurlencode($state->handle) . '&v=' . \substr(\hash('sha256', $flag), 0, 12);
    }

    public static function html(App $app, State $state, string $class = ''): string
    {
        return self::image(self::source($app, $state), self::size($app->node(), $state->text('flag')), $class);
    }

    /** @param array{int, int} $size Breite und Höhe, 0 für unbekannt */
    public static function image(string $source, array $size, string $class = ''): string
    {
        if ($source === '') {
            return '';
        }
        [$width, $height] = $size;
        $ratio = $height === 0 ? 0.0 : $width / $height;
        // Gleich hoch wirken Flaggen viel größer als Wappen. Je Form gibt es deshalb eine eigene Höhe.
        $shape = match (true) {
            $ratio === 0.0 => 'free', $ratio < 0.9 => 'tall', $ratio < 1.2 => 'square', $ratio < 1.8 => 'wide', default => 'long',
        };

        return '<img class="app-emblem app-emblem-' . $shape . ($class === '' ? '' : ' ' . $class) . '" src="' . \htmlspecialchars($source, \ENT_QUOTES) . '"' . ($height === 0 ? '' : ' width="' . $width . '" height="' . $height . '"') . ' alt="">';
    }

    /** Maße eines hinterlegten oder schon geholten Bildes. @return array{int, int} */
    public static function size(Node $node, string $content): array
    {
        if (\str_starts_with($content, 'https://')) {
            $picture = $node->pictures()->find($content);

            return $picture === null ? [0, 0] : [$picture['width'], $picture['height']];
        }
        $size = \str_starts_with($content, 'data:') ? @\getimagesizefromstring((string)\base64_decode(\substr($content, (int)\strpos($content, ',') + 1))) : false;

        return $size === false ? [0, 0] : [$size[0], $size[1]];
    }

    /** Zeichen im Browser-Tab: das Bild in voller Gestalt oder eine Fläche in der Farbe des Staates. */
    public static function icon(App $app, State $state): string
    {
        $source = self::source($app, $state);

        return $source === '' ? self::plainIcon($state->text('color')) : (\str_starts_with($state->text('flag'), 'https://') ? $source : $source . '&form=quadrat');
    }

    public static function plainIcon(string $color): string
    {
        return 'data:image/svg+xml,' . \rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><path fill="' . Color::clean($color) . '" d="M1 1h14v14H1z"/></svg>');
    }

    /** Antwort auf `index.php?zeichen=…`. */
    public static function response(?State $state, bool $square): Response
    {
        $flag = $state?->text('flag') ?? '';
        if (!Renderer::isImage($flag) || \preg_match('#^data:(image/(?:png|jpeg|webp|gif));base64,(.+)$#s', $flag, $m) !== 1) {
            return new Response(404, 'Nicht gefunden', ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        $headers = ['Cache-Control' => 'public, max-age=31536000, immutable', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; img-src data:; sandbox"];
        if ($square) {
            // Browser stauchen Bilder im Tab auf ein Quadrat. Dieser Rahmen erhält die Proportionen.
            return new Response(200, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><image width="64" height="64" href="' . $flag . '"/></svg>', ['Content-Type' => 'image/svg+xml'] + $headers);
        }

        return new Response(200, (string)\base64_decode($m[2]), ['Content-Type' => $m[1]] + $headers);
    }
}
