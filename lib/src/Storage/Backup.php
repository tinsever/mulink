<?php

declare(strict_types=1);

namespace MuLink\Storage;

use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\Server;
use MuLink\Support\UserError;
use MuLink\Version;

/**
 * Sicherung aller Daten in einer Datei. Sie lässt sich in jeder Umgebung einspielen, auch beim Wechsel zwischen
 * eigenständiger Anwendung und Forum. Geheime Schlüssel sind nur mit Kennwort enthalten und damit verschlüsselt.
 */
final class Backup
{
    /** Kurzlebige Tabellen bleiben draußen. */
    private const SKIP = ['lock', 'rate', 'fetch', 'login_code', 'picture'];

    /** So viele Zeilen und so viele Byte holt oder schreibt eine Abfrage höchstens. Eine einzelne Zeile darf länger sein. */
    private const PAGE_ROWS = 512;

    private const PAGE_BYTES = 1048576;

    /** Ältere Fassungen von SQLite erlauben 999 Werte je Abfrage. */
    private const MAX_VALUES = 900;

    /** @var callable(): array<string, mixed> */
    private $hostExport;

    /** @var callable(array<string, mixed>): void */
    private $hostRestore;

    private string $folder;

    /** @var array{command: string, help: string}|null */
    private ?array $console = null;

    public function __construct(private readonly Node $node)
    {
        $this->hostExport = static fn (): array => [];
        $this->hostRestore = static function (array $extra): void {
        };
        $this->folder = \sys_get_temp_dir();
    }

    /**
     * Die Umgebung kann eigene Daten mitsichern, etwa Konten der eigenständigen Anwendung.
     *
     * @param callable(): array<string, mixed> $export
     * @param callable(array<string, mixed>): void $restore Muss mit fremden oder leeren Angaben umgehen können.
     */
    public function setHost(callable $export, callable $restore): void
    {
        $this->hostExport = $export;
        $this->hostRestore = $restore;
    }

    /**
     * @param string $folder Ordner, in dem Sicherungen zum Herunterladen kurz entstehen
     * @param string $command Befehl, der eine Sicherung ohne Webserver einspielt
     * @param string $help Wo und wie man ihn eingibt
     */
    public function setServer(string $folder, string $command, string $help): void
    {
        $this->folder = $folder;
        $this->console = ['command' => $command, 'help' => $help];
    }

    /** @return array{command: string, help: string}|null */
    public function console(): ?array
    {
        return $this->console;
    }

    public function capacity(): Capacity
    {
        return new Capacity($this->node, $this->folder);
    }

    /** Schreibt eine Sicherung in eine Datei. Eine vorhandene bleibt unberührt, bis die neue vollständig ist. */
    public function save(string $path, #[\SensitiveParameter] string $password): void
    {
        $temporary = $path . '.teil';
        $file = @\fopen($temporary, 'wb') ?: throw self::notWritable();
        try {
            $this->write($file, \dirname($path), $password);
            if (!\fclose($file) || !@\rename($temporary, $path)) {
                throw self::notWritable();
            }
        } catch (\Throwable $e) {
            @\unlink($temporary);
            throw $e;
        }
    }

    /**
     * Legt eine Sicherung zum Herunterladen an. Sie verschwindet, sobald niemand mehr die Datei offen hält.
     *
     * @return resource
     */
    public function temporary(#[\SensitiveParameter] string $password)
    {
        $path = @\tempnam($this->folder, 'mulink');
        $file = $path === false ? false : @\fopen($path, 'w+b');
        if ($path === false || $file === false) {
            throw self::notWritable();
        }
        if (!@\unlink($path)) {
            // Windows löscht keine offene Datei.
            \register_shutdown_function(static fn (): bool => @\unlink($path));
        }
        $this->write($file, \dirname($path), $password);

        return $file;
    }

    /** Ganze Sicherung als Text, nur für kleine Datenmengen. */
    public function export(#[\SensitiveParameter] string $password): string
    {
        return (string)\stream_get_contents($this->temporary($password), null, 0);
    }

    private static function notWritable(): UserError
    {
        return new UserError('Die Sicherung lässt sich nicht schreiben. Prüfe Schreibrechte und Speicherplatz auf dem Server.');
    }

    /** @param resource $file */
    private function write($file, string $folder, #[\SensitiveParameter] string $password): void
    {
        if (\mb_strlen($password) < 10) {
            throw new UserError('Das Kennwort der Sicherung braucht mindestens 10 Zeichen.', 'password');
        }
        // Alle Tabellen zeigen denselben Augenblick. Sonst fehlte zu einer Buchung vielleicht der Kontostand.
        $this->node->db->snapshot(function () use ($file, $folder, $password): void {
            $written = 0;
            foreach (BackupFile::seal($this->lines(), $password) as $part) {
                if (@\fwrite($file, $part) !== \strlen($part)) {
                    throw self::notWritable();
                }
                $written += \strlen($part);
                // Ist die Platte voll, steht die ganze Anwendung still. So viel wie die Sicherung bleibt deshalb immer frei.
                $free = Server::freeSpace($folder);
                if ($free !== null && $free < $written) {
                    throw new UserError('Für die Sicherung fehlt Speicherplatz auf dem Server.');
                }
            }
        });
    }

    /** @return \Generator<int, string> */
    private function lines(): \Generator
    {
        $secrets = [];
        foreach ($this->node->db->all('SELECT id, root_secret FROM {state} WHERE root_secret IS NOT NULL') as $row) {
            $secrets['state'][$row['id']] = \base64_encode($this->node->vault->open($row['root_secret']));
        }
        foreach ($this->node->db->all("SELECT state_id, kid, secret FROM {state_key} WHERE secret <> ''") as $row) {
            $secrets['state_key'][$row['state_id'] . '#' . $row['kid']] = \base64_encode($this->node->vault->open($row['secret']));
        }
        foreach ($this->node->db->all('SELECT id, webhook_secret FROM {app} WHERE webhook_secret IS NOT NULL') as $row) {
            $secrets['app'][$row['id']] = \base64_encode($this->node->vault->open($row['webhook_secret']));
        }
        $extra = ($this->hostExport)();
        $count = 0;
        yield $count => Codec::json(['version' => Version::NUMBER, 'time' => $this->node->clock->iso(), 'address' => $this->node->config->address, 'secrets' => $secrets, 'extra' => $extra === [] ? new \stdClass() : $extra]);
        foreach ($this->tables() as $name => $table) {
            foreach (\in_array($name, self::SKIP, true) ? [] : $this->rows($name, $table) as $row) {
                $row = match ($name) {
                    'state' => ['root_secret' => null] + $row,
                    'state_key' => ['secret' => ''] + $row,
                    'app' => ['webhook_secret' => null] + $row,
                    default => $row,
                };
                yield ++$count => Codec::json([$name, $row]);
            }
        }
        yield $count + 1 => Codec::json(['end' => $count]);
    }

    /**
     * Alle Zeilen einer Tabelle, sortiert nach ihrem Schlüssel. Jede Abfrage beginnt hinter der letzten Zeile der vorigen
     * und holt nur, was in den Arbeitsspeicher passt.
     *
     * @param array<string, mixed> $table
     * @return \Generator<int, array<string, mixed>>
     */
    private function rows(string $name, array $table): \Generator
    {
        $db = $this->node->db;
        $key = $table['primary'] ?? ['id'];
        $order = \implode(', ', \array_map(self::quote(...), $key));
        $row = $db->one("SELECT * FROM {{$name}} ORDER BY {$order} LIMIT 1");
        if ($row === null) {
            return;
        }
        // Vor einer Aktualisierung fehlen der Datenbank vielleicht noch Spalten. Es zählt, was wirklich da ist.
        $long = \array_filter(\array_keys($row), static fn (string $c): bool => \in_array(\rtrim($table['columns'][$c] ?? 'text', '?'), ['text', 'json'], true));
        $length = \implode(' + ', ['0', ...\array_map(static fn (string $c): string => 'COALESCE(LENGTH(' . self::quote($c) . '), 0)', $long)]);
        yield $row;
        $read = function (string $what, int $limit) use ($db, $name, $key, $order, &$row): array {
            [$after, $params] = $this->after($key, $row);

            return $db->all("SELECT {$what} FROM {{$name}} WHERE {$after} ORDER BY {$order} LIMIT {$limit}", $params);
        };
        while (($lengths = \array_column($read("{$length} AS n", self::PAGE_ROWS), 'n')) !== []) {
            while ($lengths !== []) {
                // Nur Zweierpotenzen, damit je Tabelle wenige verschiedene Abfragen entstehen.
                for ($size = self::PAGE_ROWS; $size > 1 && ($size > \count($lengths) || \array_sum(\array_slice($lengths, 0, $size)) > self::PAGE_BYTES);) {
                    $size = \intdiv($size, 2);
                }
                \array_splice($lengths, 0, $size);
                foreach ($read('*', $size) as $row) {
                    yield $row;
                }
            }
        }
    }

    /**
     * Bedingung für alle Zeilen hinter dieser.
     *
     * @param list<string> $key
     * @param array<string, mixed> $row
     * @return array{string, list<mixed>}
     */
    private function after(array $key, array $row): array
    {
        $values = \array_map(static fn (string $c): mixed => $row[$c], $key);
        if ($this->node->db->driver() === 'sqlite') {
            return ['(' . \implode(', ', \array_map(self::quote(...), $key)) . ') > (' . \implode(', ', \array_fill(0, \count($key), '?')) . ')', $values];
        }
        // MySQL nutzt den Index nur in dieser ausgeschriebenen Form.
        $parts = $params = [];
        foreach ($key as $i => $column) {
            $parts[] = '(' . \implode(' AND ', [...\array_map(static fn (string $c): string => self::quote($c) . ' = ?', \array_slice($key, 0, $i)), self::quote($column) . ' > ?']) . ')';
            \array_push($params, ...\array_slice($values, 0, $i + 1));
        }

        return ['(' . \implode(' OR ', $parts) . ')', $params];
    }

    private static function quote(string $column): string
    {
        return '`' . $column . '`';
    }

    /** @return array<string, array<string, mixed>> */
    private function tables(): array
    {
        return Schema::core() + $this->node->modules()->tables();
    }

    /** Liest und prüft eine kleine Sicherung, die schon im Arbeitsspeicher liegt. Dateien öffnet `BackupFile::open()`. */
    public static function read(string $content, #[\SensitiveParameter] string $password): BackupFile
    {
        $file = \fopen('php://temp', 'w+b');
        \fwrite($file, $content);

        return new BackupFile($file, $password);
    }

    /** Ersetzt alle Daten durch die Sicherung und gleicht danach alle Vorgänge mit den Partnern ab. */
    public function restore(BackupFile $backup): void
    {
        $tables = $this->tables();
        $secrets = $backup->head['secrets'];
        $this->node->db->transaction(function () use ($tables, $backup, $secrets): void {
            foreach (\array_keys($tables) as $name) {
                $this->node->db->run("DELETE FROM {{$name}} WHERE 1 = 1");
            }
            $rows = [];
            $bytes = 0;
            $into = '';
            foreach ($backup->rows() as [$name, $row, $length]) {
                if (!isset($tables[$name])) {
                    continue; // Tabelle eines Moduls, das hier fehlt.
                }
                $row = \array_intersect_key($row, $tables[$name]['columns']);
                $secret = match ($name) {
                    'state' => $secrets['state'][$row['id']] ?? null,
                    'state_key' => $secrets['state_key'][$row['state_id'] . '#' . $row['kid']] ?? null,
                    'app' => $secrets['app'][$row['id']] ?? null,
                    default => null,
                };
                if ($secret !== null) {
                    $row[['state' => 'root_secret', 'state_key' => 'secret', 'app' => 'webhook_secret'][$name]] = $this->node->vault->seal((string)\base64_decode($secret));
                }
                if ($rows !== [] && ($name !== $into || $bytes + $length > self::PAGE_BYTES || \count($rows) === self::PAGE_ROWS || \array_keys($row) !== \array_keys($rows[0]))) {
                    $this->insert($into, $rows);
                    $rows = [];
                    $bytes = 0;
                }
                $rows[] = $row;
                $bytes += $length;
                $into = $name;
            }
            $this->insert($into, $rows);
            ($this->hostRestore)((array)($backup->head['extra'] ?? []));
            $this->node->forget();
            // Ab hier nehmen gemeinsame Vorgänge erst nach dem Abgleich wieder neue Schritte an.
            $this->node->settings->set('', 'restored_at', $this->node->clock->now());
            foreach ($this->node->states()->all() as $state) {
                // Neue Profilnummer oberhalb aller seit der Sicherung vergebenen.
                $this->node->db->update('state', ['revision' => \max($state->revision, $this->node->clock->now())], ['id' => $state->id]);
                $this->node->states()->forget();
                $this->node->states()->publish($state->id);
                $fresh = $this->node->states()->get($state->id);
                $this->node->peers()->announceProfile($fresh);
                foreach ($this->node->peers()->connected($fresh) as $peer) {
                    $this->node->cases()->reconcile($fresh, $peer['peer_id']);
                }
            }
            $this->remind((int)\strtotime($backup->head['time']));
        });
        $this->node->forget();
        (new Migrator($this->node->db))->refreshStatistics(\array_keys($tables));
    }

    /** Eine ältere Sicherung macht auch rückgängig, was jemand aus gutem Grund entzogen hat. */
    private function remind(int $time): void
    {
        $state = $this->node->states()->default();
        if ($state === null || $time > $this->node->clock->now() - 3600) {
            return;
        }
        $this->node->notifications()->operators(
            $state->id,
            'Bitte sieh nach: Eine ältere Sicherung ist eingespielt',
            'Sie hat auch zurückgebracht, was seitdem entzogen wurde: Zugangsschlüssel von Anwendungen, Ämter, Verbindungen zu Partnern und in der eigenständigen Anwendung alte Kennwörter. Sieh Anwendungen, Partner und Ämter durch.',
            'anwendungen'
        );
    }

    /**
     * Fügt viele Zeilen mit wenigen Abfragen ein. Steht die Datenbank auf einem anderen Rechner, kostet jede einzelne Zeit.
     *
     * @param list<array<string, mixed>> $rows alle mit denselben Spalten
     */
    private function insert(string $table, array $rows): void
    {
        $columns = \array_keys($rows[0] ?? []);
        $names = \implode(', ', \array_map(self::quote(...), $columns));
        $marks = '(' . \implode(', ', \array_fill(0, \count($columns), '?')) . ')';
        for ($size = self::PAGE_ROWS; $rows !== []; $size = \intdiv($size, 2)) {
            while (\count($rows) >= $size && ($size === 1 || $size * \count($columns) <= self::MAX_VALUES)) {
                $values = \array_merge(...\array_map(\array_values(...), \array_splice($rows, 0, $size)));
                $this->node->db->run("INSERT INTO {{$table}} ({$names}) VALUES " . \implode(', ', \array_fill(0, $size, $marks)), $values);
            }
        }
    }
}
