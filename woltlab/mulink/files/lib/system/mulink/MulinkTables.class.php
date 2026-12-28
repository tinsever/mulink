<?php

declare(strict_types=1);

namespace wcf\system\mulink;

use MuLink\Modules\Module;
use MuLink\Storage\Migrator;
use MuLink\Storage\Schema;
use wcf\system\database\table\column\AbstractDatabaseTableColumn;
use wcf\system\database\table\column\BigintDatabaseTableColumn;
use wcf\system\database\table\column\DefaultFalseBooleanDatabaseTableColumn;
use wcf\system\database\table\column\MediumtextDatabaseTableColumn;
use wcf\system\database\table\column\TinyintDatabaseTableColumn;
use wcf\system\database\table\column\VarcharDatabaseTableColumn;
use wcf\system\database\table\DatabaseTable;
use wcf\system\database\table\index\DatabaseTableIndex;
use wcf\system\database\table\index\DatabaseTablePrimaryIndex;

/**
 * Übersetzt die Tabellen der Bibliothek und ihrer Module in die Beschreibung des Forums. Installation und
 * Aktualisierung nutzen dieselbe Beschreibung, das Forum legt fehlende Spalten und Indizes selbst an.
 */
final class MulinkTables
{
    /** @return list<DatabaseTable> */
    public static function core(): array
    {
        MulinkHandler::loadLibrary();

        return [...self::convert(Schema::core()), ...self::modules(MulinkHandler::coreModuleDirectory())];
    }

    /**
     * Tabellen aller Module in einem Ordner. Für die Datenbankskripte eigener Pakete.
     *
     * @return list<DatabaseTable>
     */
    public static function modules(string $directory): array
    {
        // Module dürfen auf andere aufbauen. Deshalb werden alle installierten geladen, aber nur die Tabellen aus
        // diesem Ordner beschrieben.
        $modules = MulinkHandler::getInstance()->describeModules($directory);
        $directory = \rtrim($directory, '/') . '/';
        $own = \array_filter($modules->all(), static fn (Module $m): bool => \str_starts_with($m->path . '/', $directory));
        if (\count($own) < \count(\glob($directory . '*/module.json') ?: [])) {
            throw new MulinkException('Ein Modul lässt sich nicht laden: ' . \implode(' ', $modules->errors));
        }
        $tables = [];
        foreach ($own as $module) {
            $tables += $module->tables();
        }

        return self::convert($tables);
    }

    /**
     * @param array<string, array<string, mixed>> $tables
     * @return list<DatabaseTable>
     */
    private static function convert(array $tables): array
    {
        $result = [];
        foreach ($tables as $name => $table) {
            $columns = [];
            $indices = [];
            foreach ($table['columns'] as $column => $type) {
                $columns[] = self::column($column, $type);
                if ($type === 'serial') {
                    $indices[] = DatabaseTablePrimaryIndex::create()->columns([$column]);
                }
            }
            if (isset($table['primary'])) {
                $indices[] = DatabaseTablePrimaryIndex::create()->columns($table['primary']);
            }
            foreach (['unique', 'index'] as $kind) {
                foreach ($table[$kind] ?? [] as $names) {
                    $index = DatabaseTableIndex::create(Migrator::indexName($name, $names, $kind))->columns($names);
                    $indices[] = $kind === 'unique' ? $index->type(DatabaseTableIndex::UNIQUE_TYPE) : $index;
                }
            }
            $result[] = DatabaseTable::create('wcf1_mulink_' . $name)->columns($columns)->indices($indices);
        }

        return $result;
    }

    private static function column(string $name, string $type): AbstractDatabaseTableColumn
    {
        $nullable = \str_ends_with($type, '?');
        $column = match (\rtrim($type, '?')) {
            'serial' => BigintDatabaseTableColumn::create($name)->notNull()->autoIncrement(),
            'key' => VarcharDatabaseTableColumn::create($name)->length(100),
            'string' => VarcharDatabaseTableColumn::create($name)->length(255),
            'text', 'json' => MediumtextDatabaseTableColumn::create($name),
            'int' => BigintDatabaseTableColumn::create($name),
            'bool' => $nullable ? TinyintDatabaseTableColumn::create($name)->length(1) : DefaultFalseBooleanDatabaseTableColumn::create($name),
            default => throw new \LogicException("Unbekannter Spaltentyp {$type}."),
        };
        if ($nullable || $type === 'serial' || $type === 'bool') {
            return $column;
        }
        $column->notNull();

        return match ($type) {
            'key', 'string' => $column->defaultValue(''),
            'int' => $column->defaultValue(0),
            default => $column,
        };
    }
}
