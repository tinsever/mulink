<?php

declare(strict_types=1);

namespace MuLink\Cases;

use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;

/**
 * Beschreibung einer Vorgangsart: Rollen, Zustände, Aktionen und Felder. Siehe `spec/05-vorgaenge.md`.
 */
final class Definition
{
    public const NAME = '/^(?:[a-z0-9-]+(?:\.[a-z0-9-]+)+:)?[a-z][a-z0-9-]*(?:\.[a-z0-9-]+)*$/D';

    private const FIELD_TYPES = ['text', 'longtext', 'integer', 'decimal', 'boolean', 'date', 'datetime', 'choice', 'money', 'entity', 'files', 'list', 'reference'];

    /** Größte mitgebrachte Beschreibung in Byte. Die des Standards haben weniger als 10.000. */
    private const MAX_BYTES = 100000;

    /** Alle Angaben, die der Standard kennt. Andere ändern die Auswertung nie und werden nicht aufgehoben. */
    private const KNOWN = [
        'type' => ['type', 'version', 'title', 'description', 'category', 'subject', 'opener', 'host', 'roles', 'states', 'actions'],
        'roles' => ['title', 'kinds', 'many', 'min', 'optional'],
        'states' => ['title', 'tone', 'final', 'deadline'],
        'deadline' => ['field', 'action'],
        'actions' => ['title', 'by', 'from', 'to', 'when', 'fields', 'pins', 'resets', 'clears', 'issues', 'credentialStatus', 'style', 'scope', 'concurrent', 'internal'],
        'issues' => ['kind', 'title', 'subject', 'validFrom', 'validUntil', 'claims'],
        'fields' => ['name', 'type', 'title', 'help', 'required', 'min', 'max', 'default', 'kinds', 'options', 'fields'],
        'options' => ['value', 'title'],
    ];

    /** Nur diese Werte sind selbst Zeichenketten und haben damit eine eindeutige Prüfsumme. */
    private const PINNABLE = ['text', 'longtext', 'decimal', 'date', 'datetime', 'choice', 'reference'];

    /** Freiwillige Angaben und ihre Form: Höchstlänge eines Textes, erlaubte Werte oder `null` für Wahrheitswerte. */
    private const OPTIONAL = [
        'type' => ['description' => 3000, 'category' => 60, 'subject' => 41],
        'roles' => ['many' => null, 'optional' => null],
        'states' => ['tone' => ['info', 'success', 'warning', 'danger', 'neutral'], 'final' => null],
        'actions' => ['style' => ['primary', 'danger'], 'scope' => 100, 'concurrent' => null, 'internal' => null],
        'fields' => ['help' => 500, 'required' => null],
    ];

    /**
     * @param array<string, mixed> $data
     * @param bool $own Gehört die Beschreibung zu dieser Software oder einem ihrer Module? Fremde beschreiben nur den Ablauf.
     *                  Sie bestimmen weder die nötige Befugnis noch lösen sie von selbst etwas aus.
     */
    private function __construct(public readonly array $data, public readonly string $digest, public readonly bool $own)
    {
    }

    /** Dieselbe Vorgangsart mit anderen Angaben für die Anzeige, siehe `Ui::present()`. Prüfsumme und Regeln bleiben die alten. @param array<string, mixed> $data */
    public function shownAs(array $data): self
    {
        return new self($data, $this->digest, $this->own);
    }

    /** @param array<string, mixed> $data */
    public static function from(array $data, bool $own = false): self
    {
        unset($data['$schema']);
        if (!$own && \strlen(Codec::json($data)) > self::MAX_BYTES) {
            throw new ProtocolError('too_large', 'Die Beschreibung der Vorgangsart ist zu groß. Erlaubt sind ' . self::MAX_BYTES . ' Byte.');
        }
        $fail = static fn (string $why): ProtocolError => new ProtocolError('invalid_data', 'Die Beschreibung der Vorgangsart ist ungültig: ' . $why);
        $names = static fn (mixed $v): bool => \is_array($v) && $v !== [] && \count($v) <= 60
            && \array_filter(\array_keys($v), static fn ($k): bool => !\is_string($k) || \preg_match('/^[a-z][a-zA-Z0-9_]{0,40}$/D', $k) !== 1) === [];
        if (!\is_string($data['type'] ?? null) || \strlen($data['type']) > 100 || \preg_match(self::NAME, $data['type']) !== 1) {
            throw $fail('type fehlt.');
        }
        if (!\is_int($data['version'] ?? null) || $data['version'] < 1 || !self::isText($data['title'] ?? null)) {
            throw $fail('version oder title fehlt.');
        }
        self::checkOptional('type', $data, $fail, 'type');
        foreach (['roles', 'states', 'actions'] as $part) {
            if (!$names($data[$part] ?? null)) {
                throw $fail("{$part} fehlt oder enthält ungültige Namen.");
            }
            foreach ($data[$part] as $name => $item) {
                if (!\is_array($item) || !self::isText($item['title'] ?? null)) {
                    throw $fail("{$part}.{$name} braucht einen title.");
                }
                self::checkOptional($part, $item, $fail, "{$part}.{$name}");
            }
        }
        if (!isset($data['actions']['open']) || !\is_string($data['opener'] ?? null) || !isset($data['roles'][$data['opener']])) {
            throw $fail('Die Aktion open oder die Rolle opener fehlt.');
        }
        if (!\is_string($data['host'] ?? null) || ($data['host'] !== 'opener' && !isset($data['roles'][$data['host']]))) {
            throw $fail('host nennt keine Rolle.');
        }
        foreach ($data['roles'] as $name => $role) {
            if ((isset($role['kinds']) && !self::isNames($role['kinds'])) || (isset($role['min']) && (!\is_int($role['min']) || $role['min'] < 0 || $role['min'] > 50))) {
                throw $fail("roles.{$name} enthält ungültige Angaben.");
            }
        }
        foreach ($data['actions'] as $name => $action) {
            foreach (['by', 'from', 'pins', 'resets', 'clears'] as $list) {
                if (isset($action[$list]) && !self::isNames($action[$list])) {
                    throw $fail("actions.{$name}.{$list} ist keine Liste von Namen.");
                }
            }
            if ((isset($action['to']) && !\is_string($action['to'])) || (isset($action['fields']) && !\is_array($action['fields'])) || !\in_array($action['when'] ?? 'all', ['all'], true)) {
                throw $fail("actions.{$name} enthält ungültige Angaben.");
            }
            foreach ((array)($action['by'] ?? []) as $role) {
                if (!isset($data['roles'][$role])) {
                    throw $fail("actions.{$name}.by nennt eine unbekannte Rolle.");
                }
            }
            foreach ([...(array)($action['from'] ?? []), ...(isset($action['to']) ? [$action['to']] : [])] as $state) {
                if (!isset($data['states'][$state])) {
                    throw $fail("actions.{$name} nennt einen unbekannten Zustand.");
                }
            }
            if ($name === 'open' ? !isset($action['to']) : (($action['by'] ?? []) === [] || ($action['from'] ?? []) === [])) {
                throw $fail("actions.{$name} ist unvollständig.");
            }
            foreach ((array)($action['resets'] ?? []) as $reset) {
                if (!isset($data['actions'][$reset])) {
                    throw $fail("actions.{$name}.resets nennt eine unbekannte Aktion.");
                }
            }
            self::checkFields((array)($action['fields'] ?? []), $fail, "actions.{$name}", 0);
        }
        $fields = [];
        foreach ($data['actions'] as $name => $action) {
            foreach ((array)($action['fields'] ?? []) as $field) {
                if (($fields[$field['name']] ??= $field['type']) !== $field['type']) {
                    throw $fail("{$field['name']} hat in actions.{$name} einen anderen Typ als in einer früheren Aktion.");
                }
            }
        }
        if (isset($data['subject']) && !isset($fields[$data['subject']])) {
            throw $fail('subject nennt ein unbekanntes Feld.');
        }
        foreach ($data['actions'] as $name => $action) {
            foreach ([...(array)($action['clears'] ?? []), ...(array)($action['pins'] ?? [])] as $field) {
                if (!isset($fields[$field])) {
                    throw $fail("actions.{$name} nennt ein unbekanntes Feld.");
                }
            }
            foreach ((array)($action['pins'] ?? []) as $field) {
                if (!\in_array($fields[$field], self::PINNABLE, true)) {
                    throw $fail("actions.{$name}.pins braucht Felder mit Text, Datum oder Auswahl.");
                }
            }
            if (isset($action['issues'])) {
                self::checkIssues($action['issues'], $data['roles'], $fields, $fail, "actions.{$name}.issues");
            }
            if (isset($action['credentialStatus']) && !\in_array($action['credentialStatus'], ['valid', 'suspended', 'revoked'], true)) {
                throw $fail("actions.{$name}.credentialStatus ist unbekannt.");
            }
        }
        foreach ($data['states'] as $name => $state) {
            $deadline = $state['deadline'] ?? null;
            if (
                $deadline !== null && (!\is_array($deadline) || !\is_string($deadline['field'] ?? null) || !\is_string($deadline['action'] ?? null)
                || !\in_array($fields[$deadline['field']] ?? '', ['date', 'datetime'], true) || !isset($data['actions'][$deadline['action']]))
            ) {
                throw $fail("states.{$name}.deadline braucht ein Datumsfeld und eine Aktion.");
            }
        }

        $data = $own ? $data : self::known($data);

        return new self($data, Codec::digest(Codec::json($data)), $own);
    }

    /**
     * Eine Beschreibung aus der eigenen Datenbank. Sie wurde geprüft, als sie ankam.
     *
     * @param array<string, mixed> $data
     */
    public static function stored(array $data, string $digest, bool $own): self
    {
        return new self($data, $digest, $own);
    }

    /** Ersatz für eine Beschreibung aus der Zeit vor der Größengrenze. Vorgänge bleiben lesbar, Aktionen gibt es keine. */
    public static function placeholder(string $type, int $version, string $digest): self
    {
        return new self(['type' => $type, 'version' => $version, 'title' => $type, 'opener' => 'opener', 'host' => 'opener', 'roles' => [], 'states' => [], 'actions' => []], $digest, false);
    }

    /** Beschreiben beide denselben Ablauf? Angaben, die der Standard nicht kennt, zählen nicht. */
    public function matches(self $other): bool
    {
        return Codec::same(self::known($this->data), self::known($other->data));
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private static function known(array $data): array
    {
        $keep = static fn (array $item, string $part): array => \array_intersect_key($item, \array_flip(self::KNOWN[$part]));
        $fields = static function (array $list) use (&$fields, $keep): array {
            return \array_map(static function (array $field) use (&$fields, $keep): array {
                $field = $keep($field, 'fields');
                if (\is_array($field['options'] ?? null)) {
                    $field['options'] = \array_map(static fn (mixed $o): mixed => \is_array($o) ? $keep($o, 'options') : null, $field['options']);
                }

                return \is_array($field['fields'] ?? null) ? ['fields' => $field['type'] === 'list' ? $fields($field['fields']) : []] + $field : $field;
            }, $list);
        };
        $data = $keep($data, 'type');
        foreach (['roles', 'states', 'actions'] as $part) {
            foreach ($data[$part] as $name => $item) {
                $item = $keep($item, $part);
                foreach (['deadline', 'issues'] as $inner) {
                    if (\is_array($item[$inner] ?? null)) {
                        $item[$inner] = $keep($item[$inner], $inner);
                    }
                }
                $data[$part][$name] = isset($item['fields']) ? ['fields' => $fields($item['fields'])] + $item : $item;
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $roles
     * @param array<string, string> $fields
     */
    private static function checkIssues(mixed $issues, array $roles, array $fields, callable $fail, string $where): void
    {
        if (!\is_array($issues) || !self::isText($issues['kind'] ?? null) || !\is_string($issues['subject'] ?? null) || !isset($roles[$issues['subject']]) || (isset($issues['title']) && !self::isText($issues['title']))) {
            throw $fail("{$where} braucht kind und eine vorhandene Rolle als subject.");
        }
        foreach (['validFrom', 'validUntil'] as $limit) {
            if (isset($issues[$limit]) && (!\is_string($issues[$limit]) || ($fields[$issues[$limit]] ?? null) !== 'date')) {
                throw $fail("{$where}.{$limit} braucht ein Datumsfeld.");
            }
        }
        if (isset($issues['claims']) && (!self::isNames($issues['claims'], true) || \array_diff($issues['claims'], \array_keys($fields)) !== [])) {
            throw $fail("{$where}.claims nennt ein unbekanntes Feld.");
        }
    }

    /** @param array<mixed> $item */
    private static function checkOptional(string $part, array $item, callable $fail, string $where): void
    {
        foreach (self::OPTIONAL[$part] as $name => $form) {
            $value = $item[$name] ?? null;
            $valid = $value === null || match (true) {
                $form === null => \is_bool($value),
                \is_int($form) => \is_string($value) && \mb_strlen($value) <= $form,
                default => \in_array($value, $form, true),
            };
            if (!$valid) {
                throw $fail("{$where}.{$name} hat eine ungültige Form.");
            }
        }
    }

    private static function isNames(mixed $value, bool $empty = false): bool
    {
        return \is_array($value) && \array_is_list($value) && ($empty || $value !== []) && \array_filter($value, static fn ($v): bool => !\is_string($v)) === [];
    }

    private static function isText(mixed $value): bool
    {
        return \is_string($value) && \trim($value) !== '' && \mb_strlen($value) <= 200;
    }

    /** @param array<mixed> $fields */
    private static function checkFields(array $fields, callable $fail, string $where, int $depth): void
    {
        if (\count($fields) > 60 || $depth > 1) {
            throw $fail("{$where} hat zu viele Felder.");
        }
        foreach ($fields as $field) {
            if (
                !\is_array($field) || !\is_string($field['name'] ?? null) || \preg_match('/^[a-z][a-zA-Z0-9]{0,40}$/D', $field['name']) !== 1
                || !\in_array($field['type'] ?? null, self::FIELD_TYPES, true) || !self::isText($field['title'] ?? null)
            ) {
                throw $fail("{$where} enthält ein ungültiges Feld.");
            }
            self::checkOptional('fields', $field, $fail, "{$where}.{$field['name']}");
            if ((isset($field['kinds']) && !self::isNames($field['kinds'])) || (isset($field['default']) && !\is_scalar($field['default']))) {
                throw $fail("{$where}.{$field['name']} enthält ungültige Angaben.");
            }
            if ($field['type'] === 'choice') {
                $options = \is_array($field['options'] ?? null) ? $field['options'] : [];
                if ($options === [] || \array_filter($options, static fn ($o): bool => !\is_array($o) || !\is_string($o['value'] ?? null) || $o['value'] === '' || !self::isText($o['title'] ?? null)) !== []) {
                    throw $fail("{$where}.{$field['name']} braucht options mit value und title.");
                }
            }
            foreach (['min', 'max'] as $limit) {
                if (isset($field[$limit]) && !self::isLimit($field['type'], $limit, $field[$limit])) {
                    throw $fail("{$where}.{$field['name']}.{$limit} passt nicht zum Typ.");
                }
            }
            if ($field['type'] === 'list') {
                if (!\is_array($field['fields'] ?? null) || $field['fields'] === []) {
                    throw $fail("{$where}.{$field['name']} braucht fields.");
                }
                self::checkFields($field['fields'], $fail, "{$where}.{$field['name']}", $depth + 1);
            }
        }
    }

    private static function isLimit(string $type, string $limit, mixed $value): bool
    {
        return match ($type) {
            'text', 'longtext', 'list' => $limit === 'max' && \is_int($value) && $value > 0,
            'integer' => \is_int($value),
            'decimal' => \is_int($value) || (\is_string($value) && \preg_match('/^-?(?:0|[1-9]\d{0,14})(?:\.\d{1,8})?$/D', $value) === 1),
            default => true,
        };
    }

    public function type(): string
    {
        return $this->data['type'];
    }

    public function version(): int
    {
        return $this->data['version'];
    }

    public function title(): string
    {
        return $this->data['title'];
    }

    public function description(): string
    {
        return (string)($this->data['description'] ?? '');
    }

    public function category(): string
    {
        return (string)($this->data['category'] ?? 'other');
    }

    /** Vorgangsarten mit Namensraum gehören nicht zum Standard und reisen im ersten Schritt mit. */
    public function isExtension(): bool
    {
        return \str_contains($this->data['type'], ':');
    }

    /** @return array<string, mixed>|null */
    public function action(string $name): ?array
    {
        return $this->data['actions'][$name] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function actions(): array
    {
        return $this->data['actions'];
    }

    /** @return array<string, array<string, mixed>> */
    public function roles(): array
    {
        return $this->data['roles'];
    }

    public function opener(): string
    {
        return $this->data['opener'];
    }

    public function host(): string
    {
        return $this->data['host'];
    }

    /** @return array<string, mixed> */
    public function state(string $name): array
    {
        return $this->data['states'][$name] ?? ['title' => match ($name) {
            '_sending' => 'Wird übermittelt',
            '_rejected' => 'Nicht angenommen',
            default => $name,
        }, 'final' => $name === '_rejected', 'tone' => $name === '_rejected' ? 'danger' : 'neutral'];
    }

    /** Aktionen, die einer Rolle in einem Zustand offenstehen. @return array<string, array<string, mixed>> */
    public function actionsIn(string $state, string $role): array
    {
        return \str_starts_with($state, '_') ? [] : \array_filter(
            $this->actions(),
            static fn (array $action, string $name): bool => $name !== 'open' && \in_array($role, (array)($action['by'] ?? []), true)
                && \in_array($state, (array)($action['from'] ?? []), true) && ($action['internal'] ?? false) !== true,
            \ARRAY_FILTER_USE_BOTH
        );
    }

    /** Farbe eines Zustands. */
    public function tone(string $state): string
    {
        $spec = $this->state($state);

        return (string)($spec['tone'] ?? (($spec['final'] ?? false) ? 'neutral' : 'info'));
    }

    public function isFinal(string $state): bool
    {
        return (bool)($this->state($state)['final'] ?? false);
    }

    /** Befugnis, die ein Amt für die Aktion braucht. */
    public function scope(string $action): string
    {
        $spec = $this->data['actions'][$action] ?? [];
        if (!$this->own) {
            return isset($spec['issues']) ? 'credential.issue' : $this->type() . '.' . $action;
        }

        return (string)($spec['scope'] ?? $this->type() . '.' . $action);
    }

    /** Alle Felder nach Namen, für die Anzeige der Akte. @return array<string, array<string, mixed>> */
    public function fields(): array
    {
        $fields = [];
        foreach ($this->data['actions'] as $action) {
            foreach ($action['fields'] ?? [] as $field) {
                $fields[$field['name']] ??= $field;
            }
        }

        return $fields;
    }
}
