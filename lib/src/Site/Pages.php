<?php

declare(strict_types=1);

namespace MuLink\Site;

use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Support\UserError;

/** Eigene Seiten eines Staates mit einfachem Text, etwa Geschichte, Regeln oder Impressum. */
final class Pages
{
    public const ROUTE = 'seiten/';

    /** Mehr Seiten gehören in ein richtiges Wiki. */
    private const MAX = 100;

    public function __construct(private readonly Node $node)
    {
    }

    /** Alle Seiten ohne ihren Text. @return list<array{slug: string, title: string, public: bool, menu: string, footer: bool, updated_at: int}> */
    public function list(string $stateId): array
    {
        return \array_map(self::row(...), $this->node->db->all('SELECT slug, title, public, menu, footer, updated_at FROM {site_page} WHERE state_id = ? ORDER BY title, slug', [$stateId]));
    }

    /** @return array{slug: string, title: string, public: bool, menu: string, footer: bool, updated_at: int, body: string}|null */
    public function find(string $stateId, string $slug): ?array
    {
        $row = $this->node->db->one('SELECT * FROM {site_page} WHERE state_id = ? AND slug = ?', [$stateId, $slug]);

        return $row === null ? null : self::row($row) + ['body' => (string)$row['body']];
    }

    /**
     * Verweise für das Ende jeder Seite.
     *
     * @return list<array{slug: string, title: string, route: string}>
     */
    public function footer(string $stateId, bool $signedIn): array
    {
        $links = [];
        foreach ($this->list($stateId) as $page) {
            if ($page['footer'] && ($page['public'] || $signedIn)) {
                $links[] = ['slug' => $page['slug'], 'title' => $page['title'], 'route' => self::ROUTE . $page['slug']];
            }
        }

        return $links;
    }

    /**
     * @param string $slug bisherige Adresse oder leer für eine neue Seite
     * @param array{title: string, slug: string, body: string, public: bool, menu: string, footer: bool} $data
     * @return string die gültige Adresse
     */
    public function save(State $state, string $slug, array $data): string
    {
        $title = \trim($data['title']);
        if ($title === '' || \mb_strlen($title) > 120) {
            throw new UserError('Bitte gib der Seite einen Titel mit höchstens 120 Zeichen.', 'title');
        }
        if (\mb_strlen($data['body']) > 100000) {
            throw new UserError('Der Text ist zu lang. Erlaubt sind 100.000 Zeichen.', 'body');
        }
        $wanted = \trim($data['slug']) === '' ? self::slug($title) : \strtolower(\trim($data['slug']));
        // „neu“ ist in der Verwaltung die Adresse für eine neue Seite.
        $wanted = $wanted === 'neu' ? 'neu-hier' : $wanted;
        if (\preg_match('/^[a-z0-9](?:[a-z0-9-]{0,58}[a-z0-9])?$/D', $wanted) !== 1) {
            throw new UserError('Die Adresse darf nur aus Kleinbuchstaben, Ziffern und Bindestrichen bestehen.', 'slug');
        }
        if ($wanted !== $slug && $this->find($state->id, $wanted) !== null) {
            throw new UserError('Eine Seite mit dieser Adresse gibt es schon.', 'slug');
        }
        if ($slug === '' && \count($this->list($state->id)) >= self::MAX) {
            throw new UserError('Mehr als ' . self::MAX . ' eigene Seiten sind nicht möglich.');
        }
        $row = [
            'title' => $title, 'body' => $data['body'], 'public' => (int)$data['public'], 'menu' => \preg_match('/^[a-z0-9-]{0,40}$/D', $data['menu']) === 1 ? $data['menu'] : '',
            'footer' => (int)$data['footer'], 'updated_at' => $this->node->clock->now(),
        ];
        if ($slug === '') {
            $this->node->db->insert('site_page', ['state_id' => $state->id, 'slug' => $wanted] + $row);
        } else {
            $this->node->db->update('site_page', ['slug' => $wanted] + $row, ['state_id' => $state->id, 'slug' => $slug]);
        }

        return $wanted;
    }

    public function delete(State $state, string $slug): void
    {
        $this->node->db->delete('site_page', ['state_id' => $state->id, 'slug' => $slug]);
    }

    /** Adresse aus einem Titel: „Über uns“ wird zu `ueber-uns`. */
    public static function slug(string $title): string
    {
        $text = \strtr(\mb_strtolower($title), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'á' => 'a', 'à' => 'a', 'ç' => 'c', 'ñ' => 'n']);

        return \trim(\substr(\trim((string)\preg_replace('/[^a-z0-9]+/', '-', $text), '-'), 0, 60), '-') ?: 'seite';
    }

    /** @param array<string, mixed> $row @return array{slug: string, title: string, public: bool, menu: string, footer: bool, updated_at: int} */
    private static function row(array $row): array
    {
        return ['slug' => (string)$row['slug'], 'title' => (string)$row['title'], 'public' => (bool)$row['public'], 'menu' => (string)$row['menu'], 'footer' => (bool)$row['footer'], 'updated_at' => (int)$row['updated_at']];
    }
}
