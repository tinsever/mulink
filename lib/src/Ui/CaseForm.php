<?php

declare(strict_types=1);

namespace MuLink\Ui;

use MuLink\Identity\Entity;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Übersetzt zwischen den Feldern einer Vorgangsart und einem Formular. Module nutzen dieselbe Übersetzung.
 */
final class CaseForm
{
    /** So viele Zeilen zeigt eine Akte in allen Listen zusammen. */
    private const MAX_ROWS = 1000;

    /** Tage, die zusammen einen Zeitraum angeben. Bei der Reise entscheidet die Reihenfolge im Formular, was zuerst kommt. Uhrzeiten prüfen die Module selbst. */
    private const PERIODS = [['validFrom', 'validUntil'], ['arrival', 'departure'], ['requestedFrom', 'requestedTo'], ['periodFrom', 'periodTo']];

    /**
     * Eingabefelder zu Feldbeschreibungen.
     *
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $values Vorbelegung im Format der Vorgangsart
     * @return list<Field>
     */
    public static function fields(Context $c, array $fields, array $values = [], string $form = ''): array
    {
        return \array_map(static fn (array $f): Field => self::field($c, $f, $values[$f['name']] ?? ($f['default'] ?? null), $form), $fields);
    }

    /** @param array<string, mixed> $f */
    private static function field(Context $c, array $f, mixed $value, string $form): Field
    {
        $name = $f['name'];
        $props = ['required' => (bool)($f['required'] ?? false), 'help' => (string)($f['help'] ?? '')];
        $old = $c->old($name, null, $form);
        $restored = $c->error !== null && ($form === '' || $c->form() === $form);
        $plain = static fn (mixed $v): string => \is_scalar($v) ? (string)$v : '';
        switch ($f['type']) {
            case 'text':
                return Field::text($name, $f['title'], $restored ? $plain($old) : $plain($value), $props + ['max' => (int)($f['max'] ?? 250)]);
            case 'longtext':
                $max = (int)($f['max'] ?? 200000);

                return Field::textarea($name, $f['title'], $restored ? $plain($old) : $plain($value), $props + ['max' => $max, 'rows' => $max > 20000 ? 16 : 5]);
            case 'integer':
                return Field::make('number', $name, $f['title'], $restored ? $plain($old) : $plain($value), $props + \array_intersect_key($f, ['min' => 1, 'max' => 1]));
            case 'decimal':
                return Field::text($name, $f['title'], $restored ? $plain($old) : \str_replace('.', ',', $plain($value)), $props + ['inputmode' => 'decimal', 'max' => 30]);
            case 'boolean':
                return Field::checkbox($name, $f['title'], $restored ? $old === '1' : (bool)$value, ['required' => false] + $props);
            case 'date':
                return Field::make('date', $name, $f['title'], $restored ? $plain($old) : $plain($value), $props);
            case 'datetime':
                $local = $plain($value) === '' ? '' : (new \DateTimeImmutable($plain($value)))->setTimezone(self::zone($c))->format('Y-m-d\TH:i');

                return Field::make('datetime', $name, $f['title'], $restored ? $plain($old) : $local, $props);
            case 'choice':
                $options = \array_column($f['options'], 'title', 'value');
                $selected = $restored ? $plain($old) : $plain($value);

                return \count($options) <= 4
                    ? Field::radio($name, $f['title'], $options, $selected, $props)
                    : Field::select($name, $f['title'], ['' => 'Bitte wähle'] + $options, $selected, $props);
            case 'money':
                return Field::make('money', $name, $f['title'], $restored ? self::oldMoney($old) : (\is_array($value) ? $value : null), $props);
            case 'entity':
                return Field::entity($name, $f['title'], $restored ? $plain($old) : (\is_array($value) ? (string)($value['address'] ?? $value['id'] ?? '') : $plain($value)), $props + ['kinds' => $f['kinds'] ?? null]);
            case 'files':
                return Field::file($name, $f['title'], $props + ['multiple' => true]);
            case 'list':
                $columns = \array_map(static fn (array $sub): Field => self::column($sub), $f['fields']);
                $rows = $restored ? self::oldRows($old, $f['fields']) : \array_map(static fn (array $row): array => self::rowValues($row, $f['fields']), \is_array($value) ? $value : []);

                return Field::make('rows', $name, $f['title'], $rows, $props + ['fields' => $columns]);
            case 'reference':
                $options = ['' => 'Kein Vorgang'];
                foreach ($c->node->cases()->list($c->state, ['entities' => \array_map(static fn (Entity $e): string => $e->id, $c->principals())], 100) as $case) {
                    $options[$case->id] = $case->title . ' (' . $case->statusTitle() . ')';
                }

                return Field::select($name, $f['title'], $options, $restored ? $plain($old) : $plain($value), $props);
        }
        throw new \LogicException("Unbekannter Feldtyp {$f['type']}.");
    }

    /** @param array<string, mixed> $f */
    private static function column(array $f): Field
    {
        return match ($f['type']) {
            'integer', 'decimal' => Field::make('number', $f['name'], $f['title']),
            'date' => Field::make('date', $f['name'], $f['title']),
            'money' => Field::make('money', $f['name'], $f['title']),
            'choice' => Field::select($f['name'], $f['title'], ['' => '–'] + \array_column($f['options'], 'title', 'value')),
            'boolean' => Field::select($f['name'], $f['title'], ['' => 'Nein', '1' => 'Ja']),
            default => Field::text($f['name'], $f['title']),
        };
    }

    /** @param array<string, mixed> $row @param list<array<string, mixed>> $fields @return array<string, mixed> */
    private static function rowValues(array $row, array $fields): array
    {
        foreach ($fields as $f) {
            $value = $row[$f['name']] ?? null;
            if ($f['type'] === 'decimal' && \is_string($value)) {
                $row[$f['name']] = \str_replace('.', ',', $value);
            } elseif ($f['type'] === 'entity' && \is_array($value)) {
                $row[$f['name']] = $value['address'] ?? $value['id'];
            }
        }

        return $row;
    }

    /** @param list<array<string, mixed>> $fields @return list<array<string, mixed>> */
    private static function oldRows(mixed $rows, array $fields): array
    {
        $clean = [];
        foreach (\is_array($rows) ? $rows : [] as $row) {
            if (\is_array($row)) {
                foreach ($fields as $f) {
                    if ($f['type'] === 'money') {
                        $row[$f['name']] = self::oldMoney($row[$f['name']] ?? null);
                    }
                }
                $clean[] = $row;
            }
        }

        return $clean;
    }

    /**
     * Liest die Eingaben eines abgeschickten Formulars im Format der Vorgangsart.
     *
     * @param list<array<string, mixed>> $fields
     * @return array<string, mixed>
     */
    public static function data(Context $c, array $fields): array
    {
        $data = [];
        foreach ($fields as $f) {
            $value = $f['type'] === 'files' ? $c->node->blobs()->fromUploads($c->request->files, $f['name']) : self::read($c, $f, $c->request->post[$f['name']] ?? null, $f['name']);
            if ($value !== null && $value !== '' && $value !== []) {
                $data[$f['name']] = $value;
            }
        }
        self::checkPeriods($fields, $data);

        return $data;
    }

    /** Ein Zeitraum endet nicht, bevor er beginnt. @param list<array<string, mixed>> $fields @param array<string, mixed> $data */
    private static function checkPeriods(array $fields, array $data): void
    {
        foreach (self::PERIODS as $names) {
            $pair = \array_values(\array_filter($fields, static fn (array $f): bool => \in_array($f['name'], $names, true) && $f['type'] === 'date' && isset($data[$f['name']])));
            if (\count($pair) === 2 && \strcmp((string)$data[$pair[1]['name']], (string)$data[$pair[0]['name']]) < 0) {
                throw new UserError("„{$pair[1]['title']}“ darf nicht vor „{$pair[0]['title']}“ liegen.", $pair[1]['name']);
            }
        }
    }

    /** @param array<string, mixed> $f */
    private static function read(Context $c, array $f, mixed $raw, string $path): mixed
    {
        if ($f['type'] === 'list') {
            $rows = [];
            foreach (\is_array($raw) ? $raw : [] as $row) {
                if (!\is_array($row)) {
                    continue;
                }
                $clean = [];
                $filled = false;
                foreach ($f['fields'] as $sub) {
                    $value = self::read($c, $sub, $row[$sub['name']] ?? null, $path);
                    if ($value !== null && $value !== '' && $value !== []) {
                        $clean[$sub['name']] = $value;
                        $filled = $filled || !\in_array($sub['type'], ['choice', 'boolean'], true);
                    }
                }
                if ($filled) {
                    $rows[] = $clean;
                }
            }

            return $rows;
        }
        if ($f['type'] === 'money') {
            $money = self::readMoney($raw);

            return $money === null || $money['amount'] === '' ? null : self::money($c, $money, $f['title'], $path);
        }
        $text = \is_string($raw) ? \trim(\str_replace("\r\n", "\n", $raw)) : '';
        if ($f['type'] === 'boolean') {
            return $text === '1';
        }
        if ($text === '') {
            return null;
        }

        return match ($f['type']) {
            'integer' => \preg_match('/^-?\d{1,15}$/', $text) === 1 ? (int)$text : throw new UserError("„{$f['title']}“ muss eine ganze Zahl sein.", $path),
            'decimal' => self::decimal($text, $f['title'], $path),
            'datetime' => self::datetime($c, $text, $f['title'], $path),
            'entity' => self::entity($c, $text, $path),
            default => $text,
        };
    }

    /** Liest `1.234,50` und `1234.50`. */
    public static function decimal(string $text, string $title = 'Die Zahl', ?string $field = null): string
    {
        $text = \str_replace([' ', "\u{a0}", "'"], '', \trim($text));
        if (\str_contains($text, ',')) {
            $text = \str_replace(',', '.', \str_replace('.', '', $text));
        } elseif (\preg_match('/^-?\d{1,3}(\.\d{3})+$/', $text) === 1) {
            $text = \str_replace('.', '', $text);
        }
        if (\preg_match('/^(-?)0*(\d{1,15})(?:\.(\d{1,8}))?$/', $text, $m) !== 1) {
            throw new UserError("„{$title}“ muss eine Zahl sein, etwa 12,50.", $field);
        }

        return $m[1] . $m[2] . (isset($m[3]) ? '.' . $m[3] : '');
    }

    public static function datetime(Context $c, string $text, string $title = 'Der Zeitpunkt', ?string $field = null): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', \substr($text, 0, 16), self::zone($c));
        if ($date === false) {
            throw new UserError("„{$title}“ ist kein gültiger Zeitpunkt.", $field);
        }

        return $c->node->clock->iso($date->getTimestamp());
    }

    private static function zone(Context $c): \DateTimeZone
    {
        return new \DateTimeZone((string)$c->node->settings->get('', 'timezone', 'Europe/Berlin'));
    }

    /** @return array{id: string, name: string, address: string} */
    private static function entity(Context $c, string $text, string $path): array
    {
        $entity = self::resolve($c, $text, $path);

        return ['id' => $entity->id, 'name' => $entity->name, 'address' => $entity->address];
    }

    /** Findet einen Teilnehmer über Kennung, Adresse oder den Namen im eigenen Staat. */
    public static function resolve(Context $c, string $text, ?string $field = null): Entity
    {
        $text = \trim($text);
        if ($text === '') {
            throw new UserError('Bitte gib einen Teilnehmer an, etwa name@staat.example.', $field);
        }
        try {
            if (Entity::isId($text)) {
                return $c->node->entities()->find($text) ?? $c->node->entities()->resolve($text);
            }
            if (!\str_contains($text, '@')) {
                $local = $c->node->entities()->byName($c->state, \mb_strtolower($text));
                if ($local !== null) {
                    return $local;
                }
                $named = \array_values(\array_filter($c->node->entities()->search($c->state, $text), static fn (Entity $e): bool => \mb_strtolower($e->name) === \mb_strtolower($text)));
                if (\count($named) === 1) {
                    return $named[0];
                }
                if ($named === [] && \preg_match('#^[^\s]+\.[^\s]+$#', $text) === 1) {
                    return $c->node->entities()->resolve($text); // Adresse eines Staates
                }
                throw new UserError(\count($named) > 1 ? "Mehrere Teilnehmer heißen „{$text}“. Bitte gib die Adresse an." : "„{$text}“ ist nicht bekannt. Bitte gib die Adresse an, etwa name@staat.example.", $field);
            }

            return $c->node->entities()->resolve($text);
        } catch (ProtocolError | UserError $e) {
            throw new UserError($e->getMessage(), $field);
        }
    }

    /** Verweise nennen den Empfänger mit Kennung. Ist er hier noch unbekannt, etwa die Börse eines Partners, stellt ihn sein Staat vor. */
    public static function addressOf(Context $c, string $to): string
    {
        if (!Entity::isId($to)) {
            return $to;
        }
        try {
            return $c->node->entities()->resolve($to)->address;
        } catch (ProtocolError | UserError) {
            return ''; // Der Staat ist gerade nicht erreichbar. Das Feld bleibt leer, eintragen geht trotzdem.
        }
    }

    /** @return array{amount: string, currency: string, issuer: string}|null */
    private static function readMoney(mixed $raw): ?array
    {
        if (!\is_array($raw)) {
            return null;
        }
        $get = static fn (string $key): string => \is_string($raw[$key] ?? null) ? \trim($raw[$key]) : '';
        [$currency, $issuer] = \str_contains($get('unit'), '@') ? \explode('@', $get('unit'), 2) : [\strtoupper($get('currency')), $get('issuer')];

        return ['amount' => $get('amount'), 'currency' => $currency, 'issuer' => $issuer];
    }

    /** Eingabe eines Geldfelds, um sie nach einem Fehler wieder anzuzeigen. Aus `1.200` darf dabei nicht `1,200` werden. @return array{amount: string, currency: string, issuer: string}|null */
    public static function oldMoney(mixed $raw): ?array
    {
        $money = self::readMoney($raw);
        if ($money !== null) {
            try {
                $money['amount'] = self::decimal($money['amount']);
            } catch (UserError) {
                // Was keine Zahl ist, bleibt so stehen, wie es eingegeben wurde.
            }
        }

        return $money;
    }

    /** @param array{amount: string, currency: string, issuer: string} $money @return array{amount: string, currency: string, issuer: string} */
    private static function money(Context $c, array $money, string $title, string $path): array
    {
        $amount = self::decimal($money['amount'], $title, $path);
        if (\str_starts_with($amount, '-')) {
            throw new UserError("„{$title}“ darf nicht negativ sein.", $path);
        }
        if ($money['currency'] === '') {
            throw new UserError("Bitte nenne bei „{$title}“ die Währung.", $path);
        }

        return ['amount' => $amount, 'currency' => $money['currency'], 'issuer' => $money['issuer'] ?: $c->state->id];
    }

    /**
     * Zeigt gespeicherte Daten an.
     *
     * @param array<string, array<string, mixed>>|list<array<string, mixed>> $fields
     * @param array<string, mixed> $data
     * @return list<Block>
     */
    public static function view(Context $c, array $fields, array $data, string $fileRoute = ''): array
    {
        $facts = [];
        $blocks = [];
        $left = self::MAX_ROWS;
        foreach ($fields as $f) {
            $value = $data[$f['name']] ?? null;
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            if ($f['type'] === 'longtext') {
                $blocks[] = \mb_strlen((string)$value) > 160 || \str_contains((string)$value, "\n") ? Block::section($f['title'], [Block::text((string)$value, ($f['max'] ?? 200000) > 20000)]) : null;
                if (\end($blocks) === null) {
                    \array_pop($blocks);
                    $facts[$f['title']] = (string)$value;
                }
            } elseif ($f['type'] === 'list') {
                $columns = [];
                foreach ($f['fields'] as $sub) {
                    $columns[$sub['name'] . (\in_array($sub['type'], ['integer', 'decimal', 'money'], true) ? ':num' : '')] = $sub['title'];
                }
                $blocks[] = Block::section($f['title'], [Block::table($columns, \array_map(static function (array $row) use ($c, $f): array {
                    $cells = [];
                    foreach ($f['fields'] as $sub) {
                        $cells[$sub['name']] = self::show($c, $sub, $row[$sub['name']] ?? null);
                    }

                    return $cells;
                }, \array_slice($value, 0, $left)))], \count($value) > $left ? 'Zu sehen sind ' . \number_format($left, 0, ',', '.') . ' von ' . \number_format(\count($value), 0, ',', '.') . ' Zeilen. Alle stehen im Beleg.' : '');
                $left = \max(0, $left - \count($value));
            } elseif ($f['type'] === 'files') {
                $facts[$f['title']] = Inline::row(...\array_map(static fn (array $file): string|Inline => $fileRoute === '' ? $file['name'] : Inline::link($file['name'] . ' (' . self::size((int)$file['size']) . ')', $fileRoute . '/' . $file['digest']), $value));
            } else {
                $facts[$f['title']] = self::show($c, $f, $value);
            }
        }

        return [...($facts === [] ? [] : [Block::facts($facts)]), ...$blocks];
    }

    /** @param array<string, mixed> $f */
    public static function show(Context $c, array $f, mixed $value): string|Inline
    {
        if ($value === null || $value === '') {
            return '';
        }

        return match ($f['type']) {
            'date' => Inline::time((string)$value, true),
            'datetime' => Inline::time((string)$value),
            'boolean' => $value ? 'Ja' : 'Nein',
            'integer' => \number_format((int)$value, 0, ',', '.'),
            'decimal' => self::number((string)$value),
            'choice' => (string)(\array_column($f['options'], 'title', 'value')[$value] ?? $value),
            'money' => self::amount($c, (array)$value),
            'entity' => Inline::link((string)$value['name'], 'adressbuch/' . $value['id']),
            'reference' => Inline::link('Zum Vorgang', 'vorgaenge/' . $value),
            default => \is_scalar($value) ? (string)$value : '',
        };
    }

    public static function number(string $value, int $minDecimals = 0): string
    {
        [$whole, $fraction] = \explode('.', $value) + [1 => ''];
        $negative = \str_starts_with($whole, '-');
        $whole = \ltrim($whole, '-');
        $fraction = \str_pad(\rtrim($fraction, '0'), $minDecimals, '0');

        return ($negative ? '−' : '') . \strrev(\implode('.', \str_split(\strrev($whole), 3))) . ($fraction === '' ? '' : ',' . $fraction);
    }

    /** Teiler und Name, mit denen sich große Zahlen kurz schreiben lassen. @return array{float, string} */
    public static function magnitude(float $value): array
    {
        return match (true) {
            \abs($value) >= 1e12 => [1e12, 'Bio.'], \abs($value) >= 1e9 => [1e9, 'Mrd.'], \abs($value) >= 1e6 => [1e6, 'Mio.'], default => [1.0, ''],
        };
    }

    /** Ab einer Million kurz: 5,32 Mrd. statt 5.320.114.882. Darunter gilt die gewünschte Zahl der Nachkommastellen. */
    public static function compact(float $value, int $decimals = 0): string
    {
        [$divisor, $name] = self::magnitude($value);
        if ($name !== '') {
            $decimals = \abs($value) / $divisor >= 100 ? 0 : (\abs($value) / $divisor >= 10 ? 1 : 2);
        }
        $text = self::number(\number_format($value / $divisor, $decimals, '.', ''), $name === '' ? $decimals : 0);

        return $name === '' ? $text : "{$text} {$name}";
    }

    /** @param array{amount?: string, currency?: string, issuer?: string} $money */
    public static function amount(Context $c, array $money): string
    {
        $foreign = ($money['issuer'] ?? $c->state->id) !== $c->state->id ? ' (' . $c->stateName($money['issuer']) . ')' : '';

        return self::number((string)($money['amount'] ?? '0'), 2) . ' ' . ($money['currency'] ?? '') . $foreign;
    }

    public static function size(int $bytes): string
    {
        return $bytes >= 1048576 ? \number_format($bytes / 1048576, 1, ',', '.') . ' MB' : \max(1, (int)\round($bytes / 1024)) . ' KB';
    }

    /** Wer gehandelt hat, mit Amt. Programme sind als solche erkennbar. @param array<string, mixed> $actor */
    public static function actor(array $actor): string
    {
        return ($actor['automated'] ?? false) === true ? "{$actor['name']} (automatisch)" : $actor['name'] . (($actor['office'] ?? '') === '' ? '' : ", {$actor['office']}");
    }

    /** Kurze Kennung zum Vorlesen. */
    public static function short(string $id): string
    {
        return Codec::isUuid($id) ? \strtoupper(\substr($id, 0, 8)) : $id;
    }
}
