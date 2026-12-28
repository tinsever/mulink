<?php

declare(strict_types=1);

namespace MuLink\Cases;

use Brick\Math\BigDecimal;
use MuLink\Support\Clock;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;

/**
 * Prüft Daten gegen die Felder einer Aktion.
 */
final class Fields
{
    /**
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $data
     * @return array<string, mixed> nur bekannte Felder
     */
    public static function check(array $fields, array $data, string $path = ''): array
    {
        $clean = [];
        foreach ($fields as $field) {
            $name = $field['name'];
            $value = $data[$name] ?? null;
            if ($value === null || $value === '' || ($value === [] && $field['type'] !== 'boolean')) {
                if ($field['required'] ?? false) {
                    throw self::error($field, $path, 'fehlt.');
                }
                continue;
            }
            $clean[$name] = self::value($field, $value, $path);
        }

        return $clean;
    }

    /** @param array<string, mixed> $field */
    private static function error(array $field, string $path, string $why): ProtocolError
    {
        return new ProtocolError('invalid_data', "„{$field['title']}“ {$why}", ['field' => $path . $field['name']]);
    }

    /** @param array<string, mixed> $field */
    private static function value(array $field, mixed $value, string $path): mixed
    {
        $fail = static fn (string $why): ProtocolError => self::error($field, $path, $why);
        switch ($field['type']) {
            case 'text':
            case 'longtext':
                $max = (int)($field['max'] ?? ($field['type'] === 'text' ? 250 : 200000));
                if (!\is_string($value) || !\mb_check_encoding($value, 'UTF-8')) {
                    throw $fail('muss ein Text sein.');
                }
                if (\mb_strlen($value) > $max) {
                    throw $fail("darf höchstens {$max} Zeichen lang sein.");
                }

                return $value;
            case 'integer':
                // Größere Zahlen kann nicht jede Programmiersprache genau darstellen.
                if (!\is_int($value) || \abs($value) > 9007199254740991) {
                    throw $fail('muss eine ganze Zahl sein.');
                }
                if ((isset($field['min']) && $value < $field['min']) || (isset($field['max']) && $value > $field['max'])) {
                    throw $fail('liegt außerhalb des erlaubten Bereichs.');
                }

                return $value;
            case 'decimal':
                if (!\is_string($value) || \preg_match('/^-?(?:0|[1-9]\d{0,14})(?:\.\d{1,8})?$/D', $value) !== 1) {
                    throw $fail('muss eine Zahl sein, etwa "12.50".');
                }
                if (isset($field['min']) && BigDecimal::of($value)->isLessThan(BigDecimal::of($field['min']))) {
                    throw $fail('ist zu klein.');
                }
                if (isset($field['max']) && BigDecimal::of($value)->isGreaterThan(BigDecimal::of($field['max']))) {
                    throw $fail('ist zu groß.');
                }

                return $value;
            case 'boolean':
                if (!\is_bool($value)) {
                    throw $fail('muss wahr oder falsch sein.');
                }

                return $value;
            case 'date':
                if (!\is_string($value) || \preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) !== 1 || !\checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                    throw $fail('muss ein Datum sein.');
                }

                return $value;
            case 'datetime':
                try {
                    Clock::parse($value);
                } catch (ProtocolError) {
                    throw $fail('muss ein Zeitpunkt sein, etwa "2027-01-15T12:30:00Z".');
                }

                return $value;
            case 'choice':
                $options = \array_column($field['options'], 'value');
                if (!\is_string($value) || !\in_array($value, $options, true)) {
                    throw $fail('enthält keine der erlaubten Möglichkeiten.');
                }

                return $value;
            case 'money':
                if (
                    !\is_array($value) || !\is_string($value['amount'] ?? null) || \preg_match('/^(?:0|[1-9]\d{0,14})(?:\.\d{1,4})?$/D', $value['amount']) !== 1
                    || !\is_string($value['currency'] ?? null) || \preg_match('/^[A-Z][A-Z0-9]{1,7}$/D', $value['currency']) !== 1
                    || !\MuLink\Crypto\KeyLog::isStateId($value['issuer'] ?? null)
                ) {
                    throw $fail('muss ein Geldbetrag mit Währung sein.');
                }

                return ['amount' => $value['amount'], 'currency' => $value['currency'], 'issuer' => $value['issuer']];
            case 'entity':
                if (!\is_array($value) || !\MuLink\Identity\Entity::isId($value['id'] ?? null) || !\is_string($value['name'] ?? null)) {
                    throw $fail('muss einen Teilnehmer nennen.');
                }

                return ['id' => $value['id'], 'name' => \mb_substr($value['name'], 0, 120)] + (\is_string($value['address'] ?? null) ? ['address' => \mb_substr($value['address'], 0, 255)] : []);
            case 'reference':
                if (!Codec::isUuid($value)) {
                    throw $fail('muss einen Vorgang nennen.');
                }

                return $value;
            case 'files':
                return self::files($value, $fail);
            case 'list':
                if (!\is_array($value) || !\array_is_list($value) || \count($value) > (int)($field['max'] ?? 200)) {
                    throw $fail('muss eine Liste sein.');
                }
                $rows = [];
                foreach ($value as $i => $row) {
                    if (!\is_array($row)) {
                        throw $fail('enthält eine ungültige Zeile.');
                    }
                    $rows[] = self::check($field['fields'], $row, "{$path}{$field['name']}.{$i}.");
                }

                return $rows;
        }
        throw $fail('hat einen unbekannten Typ.');
    }

    /**
     * Alle Dateien geprüfter Felder, auch die in Listen, mit dem Namen ihres Feldes.
     *
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $data
     * @return list<array{string, array<string, mixed>}>
     */
    public static function attached(array $fields, array $data): array
    {
        $found = [];
        foreach ($fields as $field) {
            $value = $data[$field['name']] ?? [];
            if ($field['type'] === 'files') {
                foreach ($value as $file) {
                    $found[] = [$field['name'], $file];
                }
            } elseif ($field['type'] === 'list') {
                foreach ($value as $row) {
                    \array_push($found, ...self::attached($field['fields'], $row));
                }
            }
        }

        return $found;
    }

    /** @return list<array<string, mixed>> */
    public static function files(mixed $value, ?callable $fail = null): array
    {
        $fail ??= static fn (string $why): ProtocolError => new ProtocolError('invalid_data', 'Ein Anhang ' . $why);
        if (!\is_array($value) || !\array_is_list($value) || \count($value) > 20) {
            throw $fail('muss eine Liste von höchstens 20 Dateien sein.');
        }
        $files = [];
        foreach ($value as $file) {
            $name = \is_array($file) ? ($file['name'] ?? null) : null;
            $content = \is_array($file) && \is_string($file['content'] ?? null) ? \base64_decode($file['content'], true) : null;
            if (!\is_string($name) || \trim($name) === '' || \mb_strlen($name) > 200 || \preg_match('#[/\\\\\x00-\x1f]#', $name) === 1 || $content === false) {
                throw $fail('enthält eine ungültige Datei.');
            }
            $digest = $file['digest'] ?? null;
            if (!\is_string($digest) || \preg_match('/^[0-9a-f]{64}$/D', $digest) !== 1 || ($content !== null && Codec::digest($content) !== $digest)) {
                throw $fail('enthält eine Datei mit falscher Prüfsumme.');
            }
            $type = \is_string($file['mediaType'] ?? null) && \preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $file['mediaType']) === 1 ? \strtolower($file['mediaType']) : 'application/octet-stream';
            $files[] = ['name' => $name, 'mediaType' => $type, 'size' => $content === null ? (int)($file['size'] ?? 0) : \strlen($content), 'digest' => $digest]
                + ($content === null ? [] : ['content' => $file['content']]);
        }

        return $files;
    }
}
