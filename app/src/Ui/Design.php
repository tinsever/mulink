<?php

declare(strict_types=1);

namespace MuLink\Standalone\Ui;

use MuLink\Federation\State;
use MuLink\Standalone\App;

/**
 * Gestaltung eines Staates: eine Vorlage aus `assets/vorlagen` und was der Staat daran ändert.
 *
 * Eine Vorlage ist ein Ordner mit `vorlage.json` (Titel, Beschreibung, Aufbau) und `vorlage.css` (Werte und wenige eigene Regeln).
 * Das HTML ist bei allen gleich. Den Aufbau wählen zwei Angaben, die als Attribute am Seitenkörper stehen. Alles Weitere sind
 * Werte im Kopf der Seite, siehe `style()`.
 *
 * @phpstan-type Template array{id: string, title: string, description: string, head: string, menu: string, font: string, caps: bool}
 * @phpstan-type Font array{id: string, name: string, variable: bool}
 * @phpstan-type Banner array{id: string, width: int, height: int, alt: string, focus: string, everywhere: bool}
 * @phpstan-type Logo array{id: string, width: int, height: int, ground: string}
 * @phpstan-type Choices array{template: string, head: string, menu: string, color: string, link: string, field: string, text: string, heading: string, textFile: ?Font, headingFile: ?Font, radius: string, density: string, scheme: string, banner: ?Banner, logo: ?Logo, css: string}
 */
final class Design
{
    /** Vorlage für alle, die keine gewählt haben. Nur hier festgelegt. */
    public const DEFAULT = 'banner';

    /** Kopf der Seite. band: Farbfläche mit großem Namen, bar: schmale Zeile, cover: mittig wie auf einem Einband */
    public const HEADS = ['band', 'bar', 'cover'];

    /** Menü. top: Zeile unter dem Kopf, side: Spalte links */
    public const MENUS = ['top', 'side'];

    public const SCHEMES = ['auto', 'light', 'dark'];

    /** Ausschnitt des Kopfbilds, wenn es höher ist als sein Platz */
    public const FOCUS = ['top', 'center', 'bottom'];

    /** Fläche hinter dem Logo */
    public const GROUNDS = ['', 'light', 'dark'];

    /** Abstände: Höhe der Knöpfe und Felder, der Tabellenzeilen und zwischen Abschnitten */
    public const DENSITIES = ['dense' => ['2.25rem', '.375rem', '1.75rem'], 'normal' => ['2.5rem', '.625rem', '2.25rem'], 'roomy' => ['2.875rem', '.9375rem', '3.25rem']];

    public const RADII = ['none' => '0px', 'small' => '4px', 'medium' => '10px', 'large' => '18px'];

    /**
     * Mitgelieferte Schriften und die des Geräts. scale: Grundgröße, denn gleich große Schriften wirken verschieden groß,
     * ratio: Breite eines Zeichens im Verhältnis zur Schriftgröße, danach richtet sich der Name auf der Startseite.
     */
    public const FONTS = [
        'archivo' => ['title' => 'Archivo, in Überschriften schmal und kräftig', 'stack' => "'Archivo', system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif", 'file' => 'archivo-latin.woff2', 'scale' => '103.125%', 'weight' => 760, 'stretch' => '72%', 'ratio' => 0.445],
        'sofia' => ['title' => 'Sofia Sans, sachlich und gut in kleinen Größen', 'stack' => "'Sofia Sans', system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif", 'file' => 'sofia-sans-latin.woff2', 'scale' => '100%', 'weight' => 700, 'stretch' => '100%', 'ratio' => 0.53],
        'ysabeau' => ['title' => 'Ysabeau, fein und förmlich', 'stack' => "'Ysabeau Office', 'Gill Sans Nova', 'Gill Sans', Optima, system-ui, sans-serif", 'file' => 'ysabeau-office-latin.woff2', 'scale' => '115.625%', 'weight' => 600, 'stretch' => '100%', 'ratio' => 0.5],
        'sans' => ['title' => 'Schrift des Geräts ohne Serifen', 'stack' => "system-ui, -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif", 'file' => '', 'scale' => '98%', 'weight' => 700, 'stretch' => '100%', 'ratio' => 0.58],
        'serif' => ['title' => 'Schrift des Geräts mit Serifen', 'stack' => "'Iowan Old Style', 'Palatino Linotype', Palatino, 'Book Antiqua', Georgia, 'Times New Roman', serif", 'file' => '', 'scale' => '101%', 'weight' => 700, 'stretch' => '100%', 'ratio' => 0.56],
    ];

    /** Eigene Schriften kennen wir nicht. Lieber etwas kleiner als ein zerbrochener Name. */
    private const OWN = ['scale' => '100%', 'weight' => 700, 'stretch' => '100%', 'ratio' => 0.6];

    /** Namen in Großbuchstaben brauchen so viel mehr Platz. */
    private const CAPS = 1.6;

    /**
     * @param Template $template
     * @param Choices $choices
     */
    private function __construct(private readonly App $app, private readonly string $handle, public readonly array $template, public readonly array $choices, public readonly string $head, public readonly string $menu, public readonly bool $isDraft)
    {
    }

    /** @param array<string, mixed>|null $draft Entwurf statt der gespeicherten Gestaltung */
    public static function of(App $app, ?State $state, ?array $draft = null): self
    {
        $choices = self::clean($draft ?? ($state === null ? [] : (array)$app->node()->settings->get($state->id, 'design', [])));
        $all = self::all($app);
        $template = $all[$choices['template']] ?? $all[self::DEFAULT] ?? throw new \RuntimeException('Die Vorlagen der Gestaltung fehlen.');
        if ($choices['color'] === '') {
            $choices['color'] = Color::clean($state?->text('color') ?? '');
        }

        return new self($app, $state->handle ?? '', $template, $choices, $choices['head'] === '' ? $template['head'] : $choices['head'], $choices['menu'] === '' ? $template['menu'] : $choices['menu'], $draft !== null);
    }

    /** @return array<string, Template> */
    public static function all(App $app): array
    {
        $found = [];
        foreach (\glob($app->paths->root . '/assets/vorlagen/*/vorlage.json') ?: [] as $file) {
            $data = \json_decode((string)\file_get_contents($file), true);
            $id = \basename(\dirname($file));
            if (\is_array($data) && \preg_match('/^[a-z0-9-]+$/', $id) === 1 && \in_array($data['head'] ?? null, self::HEADS, true) && \in_array($data['menu'] ?? null, self::MENUS, true) && isset(self::FONTS[$data['font'] ?? ''])) {
                $found[$id] = ['id' => $id, 'title' => (string)$data['title'], 'description' => (string)$data['description'], 'head' => $data['head'], 'menu' => $data['menu'], 'font' => $data['font'], 'caps' => ($data['caps'] ?? false) === true];
            }
        }

        return $found;
    }

    /**
     * Lässt nur durch, was die Anwendung kennt. Alles, was aus der Datenbank, einem Formular oder einer Datei kommt, geht hier
     * hindurch, bevor es auf einer Seite steht. Leere Werte heißen: wie in der Vorlage.
     *
     * @param array<string, mixed> $data
     * @return Choices
     */
    public static function clean(array $data): array
    {
        $pick = static fn (string $name, array $allowed): string => \in_array($data[$name] ?? null, $allowed, true) ? $data[$name] : '';
        $color = static fn (string $name): string => \is_string($data[$name] ?? null) && \preg_match('/^#[0-9a-f]{6}$/iD', $data[$name]) === 1 ? \strtolower($data[$name]) : '';
        $fonts = \array_keys(self::FONTS);
        $textFile = self::fontFile($data['textFile'] ?? null);
        $headingFile = self::fontFile($data['headingFile'] ?? null);

        return [
            'template' => \is_string($data['template'] ?? null) && \preg_match('/^[a-z0-9-]{1,40}$/D', $data['template']) === 1 ? $data['template'] : '', 'head' => $pick('head', self::HEADS), 'menu' => $pick('menu', self::MENUS),
            'color' => $color('color'), 'link' => $color('link'), 'field' => $color('field'),
            'text' => $pick('text', $textFile === null ? $fonts : [...$fonts, 'own']), 'heading' => $pick('heading', $headingFile === null ? $fonts : [...$fonts, 'own']), 'textFile' => $textFile, 'headingFile' => $headingFile,
            'radius' => $pick('radius', \array_keys(self::RADII)), 'density' => $pick('density', \array_keys(self::DENSITIES)), 'scheme' => $pick('scheme', self::SCHEMES) ?: 'auto',
            'banner' => self::image($data['banner'] ?? null, static fn (array $image): array => [
                'alt' => \is_string($image['alt'] ?? null) ? \mb_substr($image['alt'], 0, 300) : '', 'focus' => \in_array($image['focus'] ?? null, self::FOCUS, true) ? $image['focus'] : 'center', 'everywhere' => ($image['everywhere'] ?? false) === true,
            ]),
            'logo' => self::image($data['logo'] ?? null, static fn (array $image): array => ['ground' => \in_array($image['ground'] ?? null, self::GROUNDS, true) ? $image['ground'] : '']),
            'css' => self::id($data['css'] ?? null),
        ];
    }

    private static function id(mixed $value): string
    {
        return \is_string($value) && \preg_match('/^[0-9a-f]{40}$/D', $value) === 1 ? $value : '';
    }

    /** @return Font|null */
    private static function fontFile(mixed $file): ?array
    {
        return \is_array($file) && self::id($file['id'] ?? null) !== '' ? ['id' => $file['id'], 'name' => \is_string($file['name'] ?? null) ? \mb_substr($file['name'], 0, 120) : 'Schrift', 'variable' => ($file['variable'] ?? false) === true] : null;
    }

    /** @template T of array @param callable(array<string, mixed>): T $more @return (array{id: string, width: int, height: int}&T)|null */
    private static function image(mixed $image, callable $more): ?array
    {
        if (!\is_array($image) || self::id($image['id'] ?? null) === '') {
            return null;
        }

        return ['id' => $image['id'], 'width' => \max(1, (int)($image['width'] ?? 1)), 'height' => \max(1, (int)($image['height'] ?? 1))] + $more($image);
    }

    public function stylesheet(): string
    {
        return 'vorlagen/' . $this->template['id'] . '/vorlage.css';
    }

    /** Attribute am Seitenkörper, an denen das Stylesheet den Aufbau erkennt. */
    public function attributes(): string
    {
        return ' data-app-template="' . $this->template['id'] . '" data-app-head="' . $this->head . '" data-app-menu="' . $this->menu . '"';
    }

    /** Helle oder dunkle Ansicht, wenn der Staat sie festlegt, sonst was die Person gewählt hat. */
    public function scheme(): string
    {
        $own = $_COOKIE['mulink_ansicht'] ?? '';

        return $this->choices['scheme'] !== 'auto' ? $this->choices['scheme'] : (\in_array($own, ['light', 'dark'], true) ? $own : 'auto');
    }

    /** Farbe der großen Flächen */
    public function field(): string
    {
        return $this->choices['field'] === '' ? $this->choices['color'] : $this->choices['field'];
    }

    /** Farbe der Knöpfe und Verweise */
    public function link(): string
    {
        return $this->choices['link'] === '' ? $this->choices['color'] : $this->choices['link'];
    }

    /** Schriftdatei, die der Browser gleich zu Beginn laden soll. */
    public function preload(): string
    {
        $text = $this->choices['text'] === '' ? $this->template['font'] : $this->choices['text'];
        if ($text === 'own') {
            return $this->file((string)($this->choices['textFile']['id'] ?? ''));
        }

        return self::FONTS[$text]['file'] === '' ? '' : Frame::base($this->app) . '/assets/fonts/' . self::FONTS[$text]['file'];
    }

    /** Adresse einer Datei dieses Staates, siehe `DesignFiles`. */
    public function file(string $id): string
    {
        return $id === '' ? '' : Frame::base($this->app) . '/index.php?auftritt=' . \rawurlencode($this->handle) . '&datei=' . $id;
    }

    /** Werte für den Kopf der Seite. Sie stehen nach den mitgelieferten Dateien und vor dem eigenen CSS. */
    public function style(string $name): string
    {
        $c = $this->choices;
        $css = Color::css($this->field(), $this->link());
        $values = ['--app-name-fit' => (string)Wordmark::fit($name)];
        $template = self::FONTS[$this->template['font']];
        foreach (['text' => 'textFile', 'heading' => 'headingFile'] as $use => $file) {
            if ($c[$use] === 'own') {
                $css .= '@font-face{font-family:mulink-' . $use . ';src:url("' . $this->file((string)$c[$file]['id']) . '") format("woff2");font-weight:' . ($c[$file]['variable'] ? '1 1000' : '400') . ';font-display:swap}'
                    // Ohne eigene fette Fassung zeichnet der Browser eine.
                    . ($c[$file]['variable'] ? '' : 'body{font-synthesis:weight style}');
            }
        }
        if ($c['text'] !== '') {
            $font = self::FONTS[$c['text']] ?? ['stack' => 'mulink-text,' . self::FONTS['sans']['stack']] + self::OWN;
            $values += ['--app-font' => $font['stack'], '--app-scale' => $font['scale'], '--mu-font-heading' => $template['stack']];
        }
        if ($c['heading'] !== '' && $c['heading'] !== $this->template['font']) {
            $font = self::FONTS[$c['heading']] ?? ['stack' => 'mulink-heading,' . self::FONTS['sans']['stack']] + self::OWN;
            $values = [
                '--mu-font-heading' => $font['stack'], '--app-heading-weight' => (string)$font['weight'], '--app-heading-stretch' => $font['stretch'], '--app-heading-tracking' => '-.005em',
                '--app-name-ratio' => (string)\round($font['ratio'] * ($this->template['caps'] ? self::CAPS : 1), 3),
            ] + $values;
        }
        if ($c['radius'] !== '') {
            $values['--mu-radius'] = self::RADII[$c['radius']];
        }
        if ($c['density'] !== '') {
            [$values['--app-control'], $values['--app-cell'], $values['--app-gap']] = self::DENSITIES[$c['density']];
        }

        return $css . ':root{' . \implode(';', \array_map(static fn (string $key, string $value): string => "{$key}:{$value}", \array_keys($values), $values)) . '}';
    }

    /**
     * Eigenes CSS des Staates: erst der Gestaltungsordner, dann das aus den Einstellungen.
     *
     * @return list<string> Adressen
     */
    public function ownStylesheets(): array
    {
        $folder = (new DesignFiles($this->app))->folderVersion($this->handle);
        $own = Frame::base($this->app) . '/index.php?auftritt=' . \rawurlencode($this->handle);

        return \array_values(\array_filter([$folder === '' ? '' : $own . '&ordner=' . DesignFiles::STYLE . '&v=' . $folder, $this->choices['css'] === '' ? '' : $own . '&stil=' . $this->choices['css']]));
    }
}
