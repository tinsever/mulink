<?php

declare(strict_types=1);

namespace MuLink\Site;

use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;

/**
 * Die Startseite aus Abschnitten, getrennt für Besucher und Angemeldete.
 *
 * Fertige Abschnitte melden Kern, Module und Umgebung mit `section()` an. Eigene Abschnitte mit Text, Bild und Verweisen legt
 * der Betreiber an. Gespeichert ist nur, was er ändert: Reihenfolge, Sichtbarkeit und eigene Abschnitte.
 *
 * @phpstan-type Own array{key: string, on: bool, title: string, text: string, image: string, alt: string, place: string, links: list<array{title: string, route: string}>}
 * @phpstan-type Entry array{key: string, title: string, hint: string, on: bool, own: ?Own}
 */
final class Home
{
    /** Für wen es eine Startseite gibt. */
    public const AUDIENCES = ['guest' => 'Besucher', 'member' => 'Angemeldete'];

    /** Wo das Bild eines eigenen Abschnitts steht. */
    public const PLACES = ['right' => 'Rechts neben dem Text', 'left' => 'Links neben dem Text', 'top' => 'Über dem Text, in voller Breite'];

    private const MAX_OWN = 20;

    private const MAX_LINKS = 8;

    /** @var array<string, array{title: string, show: callable, for: list<string>, sort: int, on: bool, module: string, area: string, hint: string}> */
    private array $sections = [];

    public function __construct(private readonly Node $node, private readonly Files $files)
    {
        $files->usedBy(function (string $stateId): array {
            $used = [];
            foreach (\array_keys(self::AUDIENCES) as $audience) {
                \array_push($used, ...\array_column($this->stored($stateId, $audience), 'image'));
            }

            return $used;
        });
    }

    /**
     * Meldet einen fertigen Abschnitt an: `fn(Context): list<Block>`. Ohne Ergebnis fehlt er auf der Seite. Wer einen Abschnitt
     * noch einmal anmeldet, ersetzt nur seinen Inhalt.
     *
     * @param array{for?: list<string>, sort?: int, on?: bool, module?: string, area?: string, hint?: string} $options
     *        for: `guest`, `member` oder beide, area: Bereich, siehe `Areas`. Ohne ihn fehlt der Abschnitt, on: ohne Zutun des Betreibers sichtbar, hint: erklärt den Abschnitt in den Einstellungen
     */
    public function section(string $key, string $title, callable $show, array $options = []): void
    {
        $this->sections[$key] = ['title' => $title, 'show' => $show] + $options + ($this->sections[$key] ?? []) + ['for' => \array_keys(self::AUDIENCES), 'sort' => 50, 'on' => true, 'module' => '', 'area' => '', 'hint' => ''];
    }

    /**
     * Alle Abschnitte in ihrer Reihenfolge, auch ausgeschaltete. Was zu einem ausgeschalteten Modul oder Bereich gehört, fehlt.
     *
     * @return list<Entry>
     */
    public function entries(State $state, string $audience): array
    {
        $known = \array_filter($this->sections, fn (array $s): bool => \in_array($audience, $s['for'], true) && ($s['module'] === '' || $this->node->modules()->isActive($state, $s['module'])) && ($s['area'] === '' || $this->node->areas()->isBuiltin($state, $s['area'])));
        \uasort($known, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);
        $entries = [];
        foreach ($this->stored($state->id, $audience) as $item) {
            if (\str_starts_with($item['key'], 'own-')) {
                /** @var Own $item */
                $entries[] = ['key' => $item['key'], 'title' => $item['title'], 'hint' => 'Eigener Abschnitt', 'on' => $item['on'], 'own' => $item];
            } elseif (isset($known[$item['key']])) {
                $entries[] = ['key' => $item['key'], 'title' => $known[$item['key']]['title'], 'hint' => $known[$item['key']]['hint'], 'on' => $item['on'], 'own' => null];
                unset($known[$item['key']]);
            }
        }
        // Was neu dazugekommen ist, etwa durch ein Modul, steht hinter dem, wonach es von Haus aus käme.
        foreach ($known as $key => $section) {
            $entry = ['key' => $key, 'title' => $section['title'], 'hint' => $section['hint'], 'on' => $section['on'], 'own' => null];
            $at = 0;
            foreach ($entries as $i => $other) {
                if (isset($this->sections[$other['key']]) && $this->sections[$other['key']]['sort'] <= $section['sort']) {
                    $at = $i + 1;
                }
            }
            \array_splice($entries, $at, 0, [$entry]);
        }

        return $entries;
    }

    /** Was auf der Startseite steht. @return list<Block> */
    public function blocks(Context $c): array
    {
        $blocks = [];
        foreach ($this->entries($c->state, $c->session->accountId() === null ? 'guest' : 'member') as $entry) {
            if (!$entry['on']) {
                continue;
            }
            try {
                \array_push($blocks, ...($entry['own'] === null ? ($this->sections[$entry['key']]['show'])($c) : $this->ownBlocks($c, $entry['own'])));
            } catch (\Throwable $e) {
                // Ein gestörter Abschnitt darf die Startseite nicht lahmlegen.
                $this->node->log($e);
            }
        }

        return $blocks;
    }

    /** @param Own $own @return list<Block> */
    private function ownBlocks(Context $c, array $own): array
    {
        $text = $own['text'] === '' ? [] : [Block::text($own['text'])];
        $links = $own['links'] === [] ? [] : [Block::buttons(\array_map(static fn (array $l): Button => new Button($l['title'], $l['route']), $own['links']))];
        $file = $own['image'] === '' ? null : $this->files->find($c->state->id, $own['image']);
        $image = $file === null ? [] : [Block::picture('seiten/bild/' . $file['id'], $own['alt'], $file['width'], $file['height'])];
        $blocks = match (true) {
            $image === [] => [...$text, ...$links],
            $own['place'] === 'top' || ($text === [] && $links === []) => [...$image, ...$text, ...$links],
            default => [Block::split([...$text, ...$links], $image, $own['place'] === 'left')],
        };

        return $blocks === [] && $own['title'] === '' ? [] : [Block::section($own['title'], $blocks)];
    }

    public function isChanged(string $stateId, string $audience): bool
    {
        return \is_array($this->all($stateId)[$audience] ?? null);
    }

    /** Übernimmt Reihenfolge und Sichtbarkeit. @param list<string> $order Schlüssel in der neuen Reihenfolge @param list<string> $on sichtbare Abschnitte */
    public function arrange(State $state, string $audience, array $order, array $on): void
    {
        $entries = \array_column($this->entries($state, $audience), null, 'key');
        $sorted = [];
        foreach ([...$order, ...\array_keys($entries)] as $key) {
            if (isset($entries[$key])) {
                $sorted[$key] = ['key' => (string)$key, 'on' => \in_array($key, $on, true)] + ($entries[$key]['own'] ?? []);
            }
        }
        // Abschnitte ausgeschalteter Module und Bereiche behalten ihre Einstellung.
        foreach ($this->stored($state->id, $audience) as $item) {
            $sorted[$item['key']] ??= $item;
        }
        $this->store($state, $audience, \array_values($sorted));
    }

    /** @return Own|null */
    public function findOwn(string $stateId, string $audience, string $key): ?array
    {
        foreach ($this->stored($stateId, $audience) as $item) {
            if ($item['key'] === $key && \str_starts_with($key, 'own-')) {
                /** @var Own $item */
                return $item;
            }
        }

        return null;
    }

    /**
     * Legt einen eigenen Abschnitt an oder ändert ihn.
     *
     * @param array{title: string, text: string, image: string, alt: string, place: string, links: list<array{title: string, route: string}>} $data
     * @return string sein Schlüssel
     */
    public function saveOwn(State $state, string $audience, ?string $key, array $data): string
    {
        if (\mb_strlen($data['title']) > 120) {
            throw new UserError('Die Überschrift darf höchstens 120 Zeichen haben.', 'title');
        }
        if (\mb_strlen($data['text']) > 20000) {
            throw new UserError('Der Text ist zu lang. Erlaubt sind 20.000 Zeichen.', 'text');
        }
        if ($data['title'] === '' && $data['text'] === '' && $data['image'] === '' && $data['links'] === []) {
            throw new UserError('Bitte fülle mindestens ein Feld aus.', 'title');
        }
        if ($data['image'] !== '' && $this->files->find($state->id, $data['image']) === null) {
            throw new UserError('Das Bild gibt es nicht mehr. Bitte lade es noch einmal hoch.', 'image');
        }
        $links = [];
        foreach (\array_slice($data['links'], 0, self::MAX_LINKS) as $link) {
            $title = \trim($link['title']);
            if ($title === '' && \trim($link['route']) === '') {
                continue;
            }
            if ($title === '' || \mb_strlen($title) > 80) {
                throw new UserError('Jeder Verweis braucht eine Beschriftung mit höchstens 80 Zeichen.', 'links');
            }
            $links[] = ['title' => $title, 'route' => Target::clean($link['route'], 'links')];
        }
        $own = ['title' => $data['title'], 'text' => $data['text'], 'image' => $data['image'], 'alt' => \mb_substr($data['alt'], 0, 300), 'place' => isset(self::PLACES[$data['place']]) ? $data['place'] : 'right', 'links' => $links];
        $items = \array_column($this->entries($state, $audience), null, 'key');
        if ($key === null) {
            if (\count(\array_filter($items, static fn (array $e): bool => $e['own'] !== null)) >= self::MAX_OWN) {
                throw new UserError('Mehr als ' . self::MAX_OWN . ' eigene Abschnitte sind nicht möglich.');
            }
            $key = 'own-' . \bin2hex(\random_bytes(5));
        }
        $stored = [];
        foreach ($items as $known => $entry) {
            $stored[$known] = ['key' => $known, 'on' => $entry['on']] + ($entry['own'] ?? []);
        }
        $stored[$key] = ['key' => $key, 'on' => $stored[$key]['on'] ?? true] + $own;
        foreach ($this->stored($state->id, $audience) as $item) {
            $stored[$item['key']] ??= $item;
        }
        $this->store($state, $audience, \array_values($stored));

        return $key;
    }

    public function deleteOwn(State $state, string $audience, string $key): void
    {
        $this->store($state, $audience, \array_values(\array_filter($this->stored($state->id, $audience), static fn (array $i): bool => $i['key'] !== $key)));
    }

    /** Zurück zur Vorgabe. Eigene Abschnitte bleiben am Ende stehen. */
    public function reset(State $state, string $audience): void
    {
        $own = \array_values(\array_filter($this->stored($state->id, $audience), static fn (array $i): bool => \str_starts_with($i['key'], 'own-')));
        $all = $this->all($state->id);
        unset($all[$audience]);
        $this->node->settings->set($state->id, 'home', $all);
        if ($own !== []) {
            $entries = \array_map(static fn (array $e): array => ['key' => $e['key'], 'on' => $e['on']], $this->entries($state, $audience));
            $this->store($state, $audience, [...$entries, ...$own]);
        }
    }

    /** @return array<string, mixed> */
    private function all(string $stateId): array
    {
        return (array)$this->node->settings->get($stateId, 'home', []);
    }

    /** @return list<array{key: string, on: bool, image?: string}> */
    private function stored(string $stateId, string $audience): array
    {
        $items = $this->all($stateId)[$audience] ?? null;

        return \is_array($items) ? \array_values(\array_filter($items, static fn (mixed $i): bool => \is_array($i) && \is_string($i['key'] ?? null))) : [];
    }

    /** @param list<array<string, mixed>> $items */
    private function store(State $state, string $audience, array $items): void
    {
        $this->node->settings->set($state->id, 'home', [$audience => $items] + $this->all($state->id));
        $this->files->prune($state);
    }
}
