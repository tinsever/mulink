<?php

declare(strict_types=1);

namespace MuLink\Standalone\Ui;

use MuLink\Federation\State;
use MuLink\Http\Upload;
use MuLink\Site\Files;
use MuLink\Standalone\App;
use MuLink\Support\Codec;
use MuLink\Support\UserError;

/**
 * Speichert die Gestaltung eines Staates: was gilt, was jemand gerade ausprobiert, und beides als Datei.
 *
 * Ein Entwurf gehört einem Konto. Nur dieses Konto sieht ihn, bis es ihn übernimmt oder verwirft.
 *
 * @phpstan-import-type Choices from Design
 */
final class DesignStore
{
    private const FORMAT = 'mulink-gestaltung';

    private const MAX_FILES = 40;

    public function __construct(private readonly App $app)
    {
    }

    /** Meldet an, welche Dateien noch gebraucht werden. */
    public function register(): void
    {
        $this->files()->usedBy(function (string $stateId): array {
            $used = [];
            foreach ([$this->read($stateId, 'design'), ...\array_values($this->read($stateId, 'design_drafts'))] as $data) {
                $choices = Design::clean((array)$data);
                \array_push($used, $choices['css'], $choices['textFile']['id'] ?? '', $choices['headingFile']['id'] ?? '', $choices['banner']['id'] ?? '', $choices['logo']['id'] ?? '');
                \array_push($used, ...\array_values((new DesignFiles($this->app))->bundle($stateId, $choices['css'])['files'] ?? []));
            }

            return $used;
        });
    }

    private function files(): Files
    {
        return $this->app->node()->site()->files;
    }

    /** @return array<string, mixed> */
    private function read(string $stateId, string $name): array
    {
        return (array)$this->app->node()->settings->get($stateId, $name, []);
    }

    /** @return array<string, mixed>|null */
    public function draft(State $state, ?string $account): ?array
    {
        $draft = $account === null ? null : $this->read($state->id, 'design_drafts')[$account] ?? null;

        return \is_array($draft) ? $draft : null;
    }

    /** Woran jemand weiterarbeitet: der eigene Entwurf oder das, was gilt. @return Choices */
    public function current(State $state, string $account): array
    {
        return Design::clean(($this->draft($state, $account) ?? $this->read($state->id, 'design')) + ['color' => Color::clean($state->text('color'))]);
    }

    /** @param array<string, mixed> $choices */
    public function saveDraft(State $state, string $account, array $choices): void
    {
        $drafts = $this->read($state->id, 'design_drafts');
        unset($drafts[$account]);
        // Alte Entwürfe anderer Konten verfallen, sonst sammeln sich ihre Dateien an.
        $this->app->node()->settings->set($state->id, 'design_drafts', \array_slice($drafts, -4, null, true) + [$account => self::short(Design::clean($choices))]);
        $this->files()->prune($state);
    }

    public function discard(State $state, string $account): void
    {
        $drafts = $this->read($state->id, 'design_drafts');
        unset($drafts[$account]);
        $this->app->node()->settings->set($state->id, 'design_drafts', $drafts);
        $this->files()->prune($state);
    }

    /** Macht den Entwurf für alle sichtbar. */
    public function apply(State $state, string $account): void
    {
        $draft = $this->draft($state, $account) ?? throw new UserError('Es gibt keinen Entwurf mehr. Vielleicht hast du ihn in einem anderen Fenster übernommen.');
        $choices = Design::clean($draft);
        // Die Farbe des Staates steht in seinem Profil. Auch andere Staaten sehen sie dort.
        if ($choices['color'] !== '' && $choices['color'] !== Color::clean($state->text('color'))) {
            $this->app->node()->states()->update($state, $state->name, ['color' => $choices['color']]);
            $this->app->node()->flush();
        }
        $choices['color'] = '';
        $this->app->node()->settings->set($state->id, 'design', self::short($choices));
        $this->discard($state, $account);
    }

    /** Zurück zur Vorlage ohne eigene Änderungen. Die Farbe im Profil bleibt. Mit `$onlyCss` fällt nur das eigene CSS weg. */
    public function reset(State $state, bool $onlyCss = false): void
    {
        $this->app->node()->settings->set($state->id, 'design', $onlyCss ? self::short(\array_diff_key(Design::clean($this->read($state->id, 'design')), ['css' => 1])) : []);
        $this->app->node()->settings->set($state->id, 'design_drafts', []);
        $this->files()->prune($state);
    }

    /** @param Choices $choices @return array<string, mixed> nur, was von der Vorlage abweicht */
    private static function short(array $choices): array
    {
        return \array_filter($choices, static fn (mixed $value): bool => $value !== '' && $value !== null && $value !== 'auto');
    }

    // Dateien

    /** @param array<string, string>|Upload $file @return array{id: string, width: int, height: int} */
    public function addImage(State $state, array|Upload $file, string $field): array
    {
        $image = $this->files()->find($state->id, $this->files()->addImage($state, $file, $field)) ?? throw new \LogicException('Das Bild fehlt nach dem Speichern.');

        return ['id' => $image['id'], 'width' => $image['width'], 'height' => $image['height']];
    }

    /** @return array{id: string, name: string, variable: bool} */
    public function addFont(State $state, string $content, string $name, string $field): array
    {
        $font = FontFile::read($content) ?? throw new UserError('Bitte wähle eine Schrift im Format WOFF2 mit höchstens 1 MB. Andere Formate kannst du vorher umwandeln.', $field);
        $name = Css::isName($name) ? $name : 'schrift.woff2';

        return ['id' => $this->files()->add($state, 'font', 'font/woff2', $name, $content), 'name' => $name, 'variable' => $font['variable']];
    }

    /** Datei für das eigene CSS: Bild oder Schrift. */
    public function addCssFile(State $state, string $content, string $name, string $field): string
    {
        return \str_starts_with($content, 'wOF2') ? $this->addFont($state, $content, $name, $field)['id'] : $this->files()->addImage($state, ['name' => $name, 'content' => $content], $field);
    }

    /**
     * Prüft und speichert eigenes CSS.
     *
     * @param array<string, string> $files Name → Kennung
     * @return string Kennung oder leer ohne Inhalt
     */
    public function addCss(State $state, string $css, array $files): string
    {
        $css = \trim(\str_replace("\r\n", "\n", $css));
        if ($css === '' && $files === []) {
            return '';
        }
        if (\count($files) > self::MAX_FILES) {
            throw new UserError('Mehr als ' . self::MAX_FILES . ' Dateien sind nicht möglich.', 'file');
        }
        foreach ($files as $name => $id) {
            if (!Css::isName($name) || $this->files()->find($state->id, $id) === null) {
                throw new UserError("Die Datei „{$name}“ gibt es hier nicht.", 'file');
            }
        }
        \ksort($files);
        DesignFiles::buildBundle(['css' => $css, 'files' => $files], $state->handle);

        return $this->files()->add($state, 'css', 'application/json', DesignFiles::STYLE, Codec::json(['css' => $css, 'files' => (object)$files]));
    }

    // Als Datei

    /** Die ganze Gestaltung mit ihren Dateien, ohne den Gestaltungsordner. */
    public function export(State $state, string $account): string
    {
        $choices = $this->current($state, $account);
        $bundle = (new DesignFiles($this->app))->bundle($state->id, $choices['css']);
        $files = [];
        foreach ([$choices['textFile']['id'] ?? '', $choices['headingFile']['id'] ?? '', $choices['banner']['id'] ?? '', $choices['logo']['id'] ?? '', ...\array_values($bundle['files'] ?? [])] as $id) {
            $file = $this->files()->find($state->id, $id);
            if ($file !== null) {
                $files[$id] = ['name' => $file['name'], 'data' => \base64_encode((string)$this->files()->content($state->id, $id))];
            }
        }

        return (string)\json_encode([
            'format' => self::FORMAT, 'version' => 1, 'name' => $state->name, 'design' => ['css' => $bundle ?? ''] + self::short($choices), 'files' => (object)$files,
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
    }

    /**
     * Liest eine Gestaltung aus einer Datei. Jeder Inhalt geht durch dieselben Prüfungen wie beim Hochladen.
     *
     * @return Choices fertig für einen Entwurf
     */
    public function import(State $state, string $json): array
    {
        $data = \json_decode($json, true, 32);
        if (!\is_array($data) || ($data['format'] ?? '') !== self::FORMAT || !\is_array($data['design'] ?? null) || !\is_array($data['files'] ?? null)) {
            throw new UserError('Das ist keine Datei mit einer Gestaltung.', 'file');
        }
        if (($data['version'] ?? 0) !== 1) {
            throw new UserError('Diese Datei stammt aus einer neueren Fassung von µLink. Aktualisiere zuerst deine Anwendung.', 'file');
        }
        $design = $data['design'];
        $content = static function (mixed $id) use ($data): array {
            $file = \is_string($id) ? $data['files'][$id] ?? null : null;
            $content = \is_array($file) && \is_string($file['data'] ?? null) ? \base64_decode($file['data'], true) : false;
            if ($content === false || $content === '') {
                throw new UserError('Der Datei fehlt ein Bild oder eine Schrift. Sie ist unvollständig.', 'file');
            }

            return [$content, \is_string($file['name'] ?? null) ? $file['name'] : 'datei'];
        };
        $css = $design['css'] ?? '';
        $design['css'] = '';
        $clean = Design::clean($design);
        foreach (['textFile', 'headingFile'] as $key) {
            if ($clean[$key] !== null) {
                $clean[$key] = $this->addFont($state, ...$content($clean[$key]['id']), field: 'file');
            }
        }
        foreach (['banner', 'logo'] as $key) {
            if ($clean[$key] !== null) {
                [$image, $name] = $content($clean[$key]['id']);
                $clean[$key] = $this->addImage($state, ['name' => $name, 'content' => $image], 'file') + $clean[$key];
            }
        }
        if (\is_array($css) && \is_string($css['css'] ?? null)) {
            $files = [];
            foreach (\array_slice((array)($css['files'] ?? []), 0, self::MAX_FILES, true) as $name => $id) {
                if (!Css::isName((string)$name)) {
                    throw new UserError('Eine Datei für das eigene CSS hat einen ungültigen Namen.', 'file');
                }
                $files[(string)$name] = $this->addCssFile($state, $content($id)[0], (string)$name, 'file');
            }
            try {
                $clean['css'] = $this->addCss($state, $css['css'], $files);
            } catch (UserError $e) {
                throw new UserError('Das eigene CSS in der Datei gilt hier nicht. ' . $e->getMessage(), 'file');
            }
        }

        return Design::clean($clean);
    }
}
