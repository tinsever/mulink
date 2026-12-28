<?php

declare(strict_types=1);

namespace MuLink\Apps;

/**
 * Ein Pfad der Schnittstelle und seine Beschreibung. Aus ihr entstehen die Seite zum Nachschlagen, die Beschreibung nach
 * OpenAPI und die Werkzeuge für Programme mit KI.
 *
 * `new Route('Konten', 'Alle Konten, für die …', output: Shape::page('accounts', …), scope: 'bank.view')`
 */
final class Route
{
    public string $method = 'GET';

    /** Pfad mit Platzhaltern, etwa `cases/{id}/actions` */
    public string $path = '';

    /** Ohne Beschreibung angemeldet: Der Pfad gilt für alles, was mit seinem ersten Teil beginnt. */
    public bool $isPrefix = false;

    /** Prüft der Kern die Form der Angaben, bevor der Pfad sie bekommt? */
    public bool $isChecked = true;

    /** @var array<string, string> Angaben, die es nur mit einem anderen Modul gibt: Name → Kennung des Moduls */
    public array $fieldModules = [];

    /** @var callable */
    public $handler;

    /**
     * @param string $title kurzer Name
     * @param string $text wozu der Pfad da ist, in ganzen Sätzen
     * @param array<string, array<string, mixed>> $input Angaben: bei GET Parameter der Adresse, bei POST Felder des
     *        Inhalts. Pflichtangaben tragen ein Ausrufezeichen am Ende des Namens, siehe `Shape::object()`.
     * @param array<string, mixed>|null $output Form der Antwort. null: Der Pfad liefert eine Datei.
     * @param string $scope nötige Befugnis. Leer: Jede Anwendung darf es.
     * @param string $scopeNote was zur Befugnis noch zu sagen ist
     * @param array<string, string> $params Erklärung der Platzhalter
     * @param array<string, mixed> $example Beispiel für die Angaben
     * @param string $group Abschnitt auf der Seite zum Nachschlagen
     * @param bool $public ohne Zugangsschlüssel
     * @param bool $final Die Handlung lässt sich nicht zurücknehmen oder löscht etwas.
     */
    public function __construct(
        public readonly string $title,
        public readonly string $text,
        public array $input = [],
        public readonly ?array $output = ['type' => 'object'],
        public readonly string $scope = '',
        public readonly string $scopeNote = '',
        public readonly array $params = [],
        public readonly array $example = [],
        public readonly string $group = '',
        public readonly bool $public = false,
        public readonly bool $final = false,
    ) {
    }

    public function at(string $method, string $path, callable $handler): self
    {
        $route = clone $this;
        $route->method = $method;
        $route->path = $path;
        $route->handler = $handler;

        return $route;
    }

    /** Der Pfad ohne Angaben, deren Modul fehlt. @param callable(string): bool $isActive */
    public function with(callable $isActive): self
    {
        $missing = \array_filter($this->fieldModules, static fn (string $module): bool => !$isActive($module));
        if ($missing === []) {
            return $this;
        }
        $route = clone $this;
        $route->input = \array_diff_key($this->input, $missing);

        return $route;
    }

    /** Alter Weg ohne Beschreibung. */
    public static function prefix(string $first): self
    {
        $route = new self($first, '');
        $route->isPrefix = true;

        return $route;
    }

    public function first(): string
    {
        return \explode('/', $this->path)[0];
    }

    public function isRead(): bool
    {
        return $this->method === 'GET';
    }

    /** Eindeutiger Name, etwa `post_cases_id_actions`. */
    public function name(): string
    {
        return \strtolower($this->method) . '_' . \trim((string)\preg_replace('/[^a-z0-9]+/i', '_', $this->path), '_');
    }

    /** Angaben als JSON Schema. @return array<string, mixed> */
    public function shape(): array
    {
        return Shape::object($this->input, '', $this->input !== [] || !$this->isRead());
    }

    /** Platzhalter im Pfad. @return list<string> */
    public function placeholders(): array
    {
        \preg_match_all('/\{([a-zA-Z]+)\}/', $this->path, $found);

        return $found[1];
    }

    /** @param non-empty-list<string> $path */
    public function fits(array $path): bool
    {
        if ($this->isPrefix) {
            return $path[0] === $this->path;
        }
        $own = \explode('/', $this->path);
        if (\count($own) !== \count($path)) {
            return false;
        }
        foreach ($own as $i => $part) {
            if (!\str_starts_with($part, '{') && $part !== $path[$i]) {
                return false;
            }
        }

        return true;
    }

    /** Reihenfolge bei der Suche: wörtliche Teile vor Platzhaltern, genaue Pfade vor allgemeinen. */
    public function rank(): string
    {
        return $this->isPrefix ? '9' : \implode('', \array_map(static fn (string $part): string => \str_starts_with($part, '{') ? '1' : '0', \explode('/', $this->path)));
    }
}
