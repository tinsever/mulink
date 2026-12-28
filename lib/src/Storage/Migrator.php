<?php

declare(strict_types=1);

namespace MuLink\Storage;

/**
 * Gleicht die Datenbank mit der Beschreibung der Tabellen ab. Es kommen nur Tabellen, Spalten und Indizes hinzu,
 * vorhandene Daten bleiben unberührt.
 */
final class Migrator
{
    private const MYSQL = [
        'serial' => 'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY',
        'key' => 'VARCHAR(100)',
        'string' => 'VARCHAR(255)',
        'text' => 'MEDIUMTEXT',
        'json' => 'MEDIUMTEXT',
        'int' => 'BIGINT',
        'bool' => 'TINYINT(1)',
    ];

    private const SQLITE = [
        'serial' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        'key' => 'TEXT',
        'string' => 'TEXT',
        'text' => 'TEXT',
        'json' => 'TEXT',
        'int' => 'INTEGER',
        'bool' => 'INTEGER',
    ];

    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * SQLite wählt ohne Zahlen über den Inhalt oft den falschen Index. Dann dauert ein Kontoauszug Sekunden statt Millisekunden.
     * MySQL und MariaDB führen diese Zahlen selbst, brauchen nach sehr vielen neuen Zeilen aber Minuten dafür.
     *
     * @param list<string> $filled Tabellen, die gerade sehr viele Zeilen bekommen haben
     */
    public function refreshStatistics(array $filled = []): void
    {
        if ($this->db->driver() === 'sqlite') {
            $this->db->all('PRAGMA analysis_limit = 1000');
            $this->db->run('ANALYZE');
        } elseif ($filled !== []) {
            $this->db->all('ANALYZE TABLE ' . \implode(', ', \array_map(static fn (string $name): string => "{{$name}}", $filled)));
        }
    }

    /**
     * @param array<string, array{columns: array<string, string>, primary?: list<string>, unique?: list<list<string>>, index?: list<list<string>>}> $tables
     */
    public function migrate(array $tables): void
    {
        $this->catalog = [];
        foreach ($tables as $name => $table) {
            $existing = $this->columns($name);
            if ($existing === []) {
                $this->create($name, $table);
                $existing = \array_keys($table['columns']);
            }
            foreach ($table['columns'] as $column => $type) {
                if (!\in_array($column, $existing, true)) {
                    $this->db->run("ALTER TABLE {{$name}} ADD COLUMN `{$column}` " . $this->type($type, true));
                }
            }
            $indexes = $this->indexes($name);
            foreach (['unique', 'index'] as $kind) {
                foreach ($table[$kind] ?? [] as $columns) {
                    $index = self::indexName($name, $columns, $kind);
                    if (!\in_array($this->indexOnDisk($index), $indexes, true)) {
                        $this->db->run(
                            'CREATE ' . ($kind === 'unique' ? 'UNIQUE ' : '') . "INDEX `{$this->indexOnDisk($index)}` ON {{$name}} ("
                            . \implode(', ', \array_map(static fn (string $c): string => "`{$c}`", $columns)) . ')'
                        );
                    }
                }
            }
        }
    }

    /** @param list<string> $columns */
    public static function indexName(string $table, array $columns, string $kind): string
    {
        return \substr($kind[0] . '_' . \implode('_', $columns), 0, 50);
    }

    /** SQLite kennt Indexnamen nur einmal je Datenbank. */
    private function indexOnDisk(string $index): string
    {
        return $this->db->driver() === 'sqlite' ? $this->currentTable . '_' . $index : $index;
    }

    private string $currentTable = '';

    /** @var array<string, array<string, list<string>>> */
    private array $catalog = [];

    /** @param array<string, mixed> $table */
    private function create(string $name, array $table): void
    {
        $parts = [];
        foreach ($table['columns'] as $column => $type) {
            $parts[] = "`{$column}` " . $this->type($type, false);
        }
        if (isset($table['primary'])) {
            $parts[] = 'PRIMARY KEY (' . \implode(', ', \array_map(static fn (string $c): string => "`{$c}`", $table['primary'])) . ')';
        }
        $this->db->run(
            "CREATE TABLE {{$name}} (" . \implode(', ', $parts) . ')'
            . ($this->db->driver() === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '')
        );
    }

    private function type(string $type, bool $adding): string
    {
        $nullable = \str_ends_with($type, '?');
        $base = \rtrim($type, '?');
        $sql = ($this->db->driver() === 'sqlite' ? self::SQLITE : self::MYSQL)[$base]
            ?? throw new \LogicException("Unbekannter Spaltentyp {$type}.");
        if ($base === 'serial') {
            return $sql;
        }
        if ($nullable) {
            return $sql . ' NULL';
        }
        if ($base === 'int' || $base === 'bool') {
            return $sql . ' NOT NULL DEFAULT 0';
        }
        if (\in_array($base, ['text', 'json'], true)) {
            // MySQL erlaubt für lange Texte keinen Vorgabewert.
            return $sql . ($adding && $this->db->driver() === 'sqlite' ? " NOT NULL DEFAULT ''" : ' NOT NULL');
        }

        return $sql . " NOT NULL DEFAULT ''";
    }

    /** @return list<string> */
    private function columns(string $name): array
    {
        $this->currentTable = $this->db->table($name);
        if ($this->db->driver() === 'sqlite') {
            return \array_column($this->db->all("PRAGMA table_info({{$name}})"), 'name');
        }

        return $this->catalog('COLUMNS', 'COLUMN_NAME');
    }

    /** @return list<string> */
    private function indexes(string $name): array
    {
        if ($this->db->driver() === 'sqlite') {
            return \array_column($this->db->all("PRAGMA index_list({{$name}})"), 'name');
        }

        return $this->catalog('STATISTICS', 'INDEX_NAME');
    }

    /**
     * Eine Abfrage für alle Tabellen statt zwei je Tabelle. Neue Tabellen haben hier noch keine Einträge, ihre Indizes
     * entstehen dann vollständig.
     *
     * @return list<string>
     */
    private function catalog(string $view, string $column): array
    {
        if (!isset($this->catalog[$view])) {
            $this->catalog[$view] = [];
            foreach ($this->db->all("SELECT DISTINCT TABLE_NAME AS t, {$column} AS c FROM information_schema.{$view} WHERE TABLE_SCHEMA = DATABASE()") as $row) {
                $this->catalog[$view][$row['t']][] = $row['c'];
            }
        }

        return $this->catalog[$view][$this->currentTable] ?? [];
    }
}
