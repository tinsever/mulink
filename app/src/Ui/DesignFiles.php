<?php

declare(strict_types=1);

namespace MuLink\Standalone\Ui;

use MuLink\Federation\State;
use MuLink\Http\Response;
use MuLink\Standalone\App;
use MuLink\Support\UserError;

/**
 * Liefert Bilder, Schriften und eigenes CSS eines Staates aus und liest seinen Gestaltungsordner.
 *
 * `index.php?auftritt=<Kürzel>` und dazu eine von drei Angaben: `datei` für Hochgeladenes, `stil` für CSS aus den Einstellungen,
 * `ordner` für eine Datei aus `daten/gestaltung/<Kürzel>`. Der Ordner liegt im Datenverzeichnis, dort überschreibt ihn keine
 * Aktualisierung. Jede Antwort gehört genau zu einem Staat und darf im Browser nichts ausführen.
 */
final class DesignFiles
{
    public const STYLE = 'stil.css';

    private const TYPES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif', 'svg' => 'image/svg+xml', 'woff2' => 'font/woff2'];

    private const MAX = 5000000;

    public function __construct(private readonly App $app)
    {
    }

    public function folder(string $handle): string
    {
        return $this->app->paths->data('gestaltung/' . $handle);
    }

    /** Kennung des Stylesheets im Ordner, leer ohne eines. */
    public function folderVersion(string $handle): string
    {
        $file = $this->folder($handle) . '/' . self::STYLE;

        return $handle !== '' && \is_file($file) ? \substr(\md5(\filemtime($file) . '-' . \filesize($file)), 0, 10) : '';
    }

    /** Warum das Stylesheet im Ordner nicht gilt, leer ohne Einwand. */
    public function folderProblem(string $handle): string
    {
        try {
            $this->folderStyle($handle);

            return '';
        } catch (UserError $e) {
            return $e->getMessage();
        }
    }

    private function folderStyle(string $handle): string
    {
        return Css::build((string)@\file_get_contents($this->folder($handle) . '/' . self::STYLE), fn (string $name): ?string => $this->folderFile($handle, $name) === null ? null : '?auftritt=' . \rawurlencode($handle) . '&ordner=' . $name);
    }

    /** @return array{string, string}|null Pfad und Typ */
    private function folderFile(string $handle, string $name): ?array
    {
        $type = self::TYPES[\strtolower(\pathinfo($name, \PATHINFO_EXTENSION))] ?? null;
        $path = $this->folder($handle) . '/' . $name;

        return $type !== null && Css::isName($name) && \is_file($path) && \filesize($path) <= self::MAX ? [$path, $type] : null;
    }

    /** @param array<mixed> $query */
    public function response(?State $state, array $query): Response
    {
        $value = static fn (string $name): string => \is_string($query[$name] ?? null) ? $query[$name] : '';
        if ($state === null) {
            return self::missing();
        }
        if ($value('stil') !== '') {
            return $this->style($state, $value('stil'));
        }
        if ($value('datei') !== '') {
            return $this->app->node()->site()->files->response($state->id, $value('datei'), ['image', 'font']);
        }
        if ($value('ordner') === self::STYLE) {
            try {
                return self::css($this->folderStyle($state->handle), 'public, max-age=86400');
            } catch (UserError $e) {
                // Die Seite „Eigenes CSS“ nennt den Fehler. Hier reicht ein Hinweis für den, der nachsieht.
                return self::css('/* ' . \strtr($e->getMessage(), ['*/' => '* /']) . ' */', 'no-store');
            }
        }
        $file = $this->folderFile($state->handle, $value('ordner'));

        return $file === null ? self::missing() : new Response(200, (string)\file_get_contents($file[0]), [
            'Content-Type' => $file[1], 'Cache-Control' => 'public, max-age=600', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
        ]);
    }

    private function style(State $state, string $id): Response
    {
        $bundle = $this->bundle($state->id, $id);
        if ($bundle === null) {
            return self::missing();
        }
        try {
            return self::css(self::buildBundle($bundle, $state->handle), 'public, max-age=31536000, immutable');
        } catch (UserError) {
            return self::missing();
        }
    }

    /** @param array{css: string, files: array<string, string>} $bundle */
    public static function buildBundle(array $bundle, string $handle): string
    {
        return Css::build($bundle['css'], static fn (string $name): ?string => isset($bundle['files'][$name]) ? '?auftritt=' . \rawurlencode($handle) . '&datei=' . $bundle['files'][$name] : null);
    }

    /** Eigenes CSS mit den Dateien, die es benutzt (Name → Kennung). @return array{css: string, files: array<string, string>}|null */
    public function bundle(string $stateId, string $id): ?array
    {
        $files = $this->app->node()->site()->files;
        $content = ($files->find($stateId, $id)['kind'] ?? '') === 'css' ? $files->content($stateId, $id) : null;
        $data = $content === null ? null : \json_decode($content, true);

        return \is_array($data) && \is_string($data['css'] ?? null) && \is_array($data['files'] ?? null) ? ['css' => $data['css'], 'files' => \array_filter($data['files'], \is_string(...))] : null;
    }

    private static function css(string $css, string $cache): Response
    {
        return new Response(200, $css, ['Content-Type' => 'text/css; charset=utf-8', 'Cache-Control' => $cache, 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"]);
    }

    private static function missing(): Response
    {
        return new Response(404, 'Nicht gefunden', ['Content-Type' => 'text/plain; charset=utf-8', 'X-Content-Type-Options' => 'nosniff']);
    }
}
