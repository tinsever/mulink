<?php

declare(strict_types=1);

namespace MuLink\Apps;

/**
 * Kurzschreibweise für die Form von Angaben und Antworten, als JSON Schema (Fassung 2020-12).
 */
final class Shape
{
    /** Verweise auf gemeinsame Formen, in OpenAPI und überall sonst gleich geschrieben */
    public const REF = '#/components/schemas/';

    /** Was gleich heißt, bedeutet überall dasselbe. Diese Erklärung gilt, wenn ein Feld keine eigene hat. */
    private const USUAL = [
        'id' => 'Kennung', 'name' => 'Name', 'title' => 'Titel', 'description' => 'Beschreibung', 'address' => 'Adresse', 'kind' => 'Art', 'status' => 'Stand', 'state' => 'Kennung des Staates', 'text' => 'Text', 'summary' => 'Zusammenfassung', 'body' => 'Ganzer Text',
        'subject' => 'Betreff', 'number' => 'Nummer', 'amount' => 'Betrag als Text', 'currency' => 'Währungskürzel', 'issuer' => 'Kennung des Staates, der die Währung ausgibt', 'quantity' => 'Menge', 'unit' => 'Einheit', 'reason' => 'Grund', 'purpose' => 'Zweck', 'step' => 'Kennung des Schritts',
        'time' => 'Zeitpunkt', 'openedAt' => 'Eröffnet', 'updatedAt' => 'Zuletzt geändert', 'sentAt' => 'Gesendet', 'placedAt' => 'Erteilt', 'effectiveAt' => 'Gilt ab', 'validFrom' => 'Gültig ab', 'validUntil' => 'Gültig bis', 'since' => 'Seit', 'until' => 'Bis', 'day' => 'Tag',
        'action' => 'Name der Aktion', 'actions' => 'Aktionen', 'roles' => 'Rollen', 'states' => 'Zustände', 'version' => 'Fassung', 'data' => 'Angaben dazu', 'pending' => 'Schritt, der noch unterwegs ist', 'seq' => 'Nummer des Eintrags', 'party' => 'Beteiligter', 'actor' => 'Wer gehandelt hat',
        'folder' => 'Ordner', 'read' => 'Schon gelesen?', 'replyTo' => 'Kennung der Post, auf die sie antwortet', 'topic' => 'Thema', 'entities' => 'Teilnehmer', 'profile' => 'Öffentliches Profil', 'holder' => 'Inhaber', 'holders' => 'Inhaber', 'offices' => 'Behörden', 'positions' => 'Bestand oder Ämter',
        'recognitionNote' => 'Vermerk zur eigenen Haltung', 'theirRecognitionNote' => 'Vermerk zur Haltung des Partners', 'error' => 'Der Fehler', 'details' => 'Weitere Angaben zum Fehler', 'app' => 'Die Anwendung', 'requestsPerMinute' => 'Erlaubte Anfragen je Minute', 'modules' => 'Eingeschaltete Module',
        'rss' => 'Adresse als RSS', 'atom' => 'Adresse als Atom', 'counts' => 'Zahlen', 'unreadMail' => 'Ungelesene Post', 'alerts' => 'Punkte des Lageberichts', 'results' => 'Ergebnis je Vorgang', 'account' => 'Konto', 'bank' => 'Bank', 'customer' => 'Kunde', 'origin' => 'Herkunft', 'category' => 'Warengruppe',
    ];

    /** @return array<string, mixed> */
    public static function text(string $text = '', ?int $max = null): array
    {
        return self::of('string', $text) + ($max === null ? [] : ['maxLength' => $max]);
    }

    /** @return array<string, mixed> */
    public static function uuid(string $text = ''): array
    {
        return self::of('string', $text) + ['format' => 'uuid'];
    }

    /** @return array<string, mixed> */
    public static function time(string $text = ''): array
    {
        return self::of('string', $text) + ['format' => 'date-time'];
    }

    /** @return array<string, mixed> */
    public static function date(string $text = ''): array
    {
        return self::of('string', $text) + ['format' => 'date'];
    }

    /** Zahl mit Nachkommastellen. Sie steht als Text da, damit nichts gerundet wird. @return array<string, mixed> */
    public static function decimal(string $text = ''): array
    {
        return self::of('string', $text) + ['pattern' => '^-?[0-9]{1,15}(\.[0-9]{1,8})?$'];
    }

    /** @return array<string, mixed> */
    public static function integer(string $text = '', ?int $min = null, ?int $max = null): array
    {
        return self::of('integer', $text) + \array_filter(['minimum' => $min, 'maximum' => $max], \is_int(...));
    }

    /** @return array<string, mixed> */
    public static function flag(string $text = ''): array
    {
        return self::of('boolean', $text);
    }

    /** @param list<string> $values @return array<string, mixed> */
    public static function choice(array $values, string $text = ''): array
    {
        return self::of('string', $text) + ['enum' => $values];
    }

    /** @param array<string, mixed> $of @return array<string, mixed> */
    public static function list(array $of, string $text = '', ?int $max = null): array
    {
        return self::of('array', $text) + ['items' => $of ?: new \stdClass()] + ($max === null ? [] : ['maxItems' => $max]);
    }

    /**
     * Ein Objekt. Pflichtangaben tragen am Ende des Namens ein Ausrufezeichen: `['title!' => …, 'note' => …]`.
     *
     * @param array<string, array<string, mixed>> $fields
     * @param bool $open Weitere Angaben sind erlaubt
     * @return array<string, mixed>
     */
    public static function object(array $fields, string $text = '', bool $open = true): array
    {
        $shapes = $required = [];
        foreach ($fields as $name => $shape) {
            $plain = \rtrim((string)$name, '!');
            $shapes[$plain] = $shape + (isset($shape['$ref']) || !isset(self::USUAL[$plain]) ? [] : ['description' => self::USUAL[$plain]]);
            if ($plain !== (string)$name) {
                $required[] = $plain;
            }
        }

        return self::of('object', $text) + ($shapes === [] ? [] : ['properties' => $shapes]) + ($required === [] ? [] : ['required' => $required]) + ($open ? [] : ['additionalProperties' => false]);
    }

    /** @return array<string, mixed> */
    public static function ref(string $name, string $text = ''): array
    {
        return ['$ref' => self::REF . $name] + ($text === '' ? [] : ['description' => $text]);
    }

    /** @param array<string, mixed> $shape @return array<string, mixed> */
    public static function nullable(array $shape): array
    {
        return isset($shape['type']) ? ['type' => [...(array)$shape['type'], 'null']] + $shape : ['anyOf' => [$shape, ['type' => 'null']]];
    }

    /** Antwort einer Liste, in der sich blättern lässt. @param array<string, mixed> $of @return array<string, mixed> */
    public static function page(string $name, array $of): array
    {
        return self::object([$name . '!' => self::list($of, 'Die Einträge'), 'nextOffset' => self::integer('Steht nur da, wenn es mehr gibt. Mit diesem Wert als offset geht es weiter.')]);
    }

    /** @return array<string, mixed> */
    private static function of(string $type, string $text): array
    {
        return ['type' => $type] + ($text === '' ? [] : ['description' => $text]);
    }

    /**
     * Felder einer Aktion aus einer Vorgangsbeschreibung als JSON Schema.
     *
     * @param list<array<string, mixed>> $fields
     * @return array<string, mixed>
     */
    public static function fields(array $fields): array
    {
        $shapes = [];
        foreach ($fields as $field) {
            $shapes[$field['name'] . (($field['required'] ?? false) === true ? '!' : '')] = self::field($field);
        }

        return self::object($shapes, '', false);
    }

    /** @param array<string, mixed> $field @return array<string, mixed> */
    private static function field(array $field): array
    {
        $text = (string)$field['title'] . (($field['help'] ?? '') === '' ? '' : '. ' . $field['help']);
        $int = static fn (string $key): ?int => \is_int($field[$key] ?? null) ? $field[$key] : null;

        return match ($field['type']) {
            'text', 'longtext' => self::text($text, $int('max') ?? ($field['type'] === 'text' ? 250 : 200000)),
            'integer' => self::integer($text, $int('min'), $int('max')),
            'decimal' => self::decimal($text . '. Zahl als Text, etwa "12.50"'),
            'boolean' => self::flag($text),
            'date' => self::date($text),
            'datetime' => self::time($text),
            'choice' => self::choice(\array_column($field['options'], 'value'), $text . ': ' . \implode(', ', \array_map(static fn (array $o): string => "{$o['value']} = {$o['title']}", $field['options']))),
            'money' => self::money($text),
            'entity' => ['type' => ['string', 'object'], 'description' => $text . '. Kennung oder Adresse des Teilnehmers, oder ein Objekt mit id und name'],
            'reference' => self::uuid($text . '. Kennung eines Vorgangs'),
            'files' => self::list(self::file(), $text, 20),
            'list' => self::list(self::fields($field['fields']), $text, $int('max')),
            default => ['description' => $text],
        };
    }

    /** @return array<string, mixed> */
    public static function money(string $text = ''): array
    {
        return self::object(['amount!' => self::decimal('Betrag als Text, etwa "12.50"'), 'currency!' => self::text('Währungskürzel'), 'issuer' => self::text('Kennung des Staates, der die Währung ausgibt. In Vorgängen gilt ohne Angabe der eigene.')], $text);
    }

    /** @return array<string, mixed> */
    public static function file(string $text = ''): array
    {
        return self::object([
            'name!' => self::text('Dateiname', 200), 'mediaType' => self::text('Medientyp, etwa image/png'), 'size' => self::integer('Größe in Byte', 0), 'digest!' => self::text('SHA-256 des Inhalts, hexadezimal'),
            'content' => self::text('Inhalt in Base64. In Antworten fehlt er. Dort gibt es ihn unter files/{digest}.'),
        ], $text);
    }
}
