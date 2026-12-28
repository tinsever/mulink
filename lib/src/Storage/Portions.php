<?php

declare(strict_types=1);

namespace MuLink\Storage;

/**
 * Liest Zeilen mit langen Inhalten nach und nach. Wie lang sie sind, bestimmt oft ein anderer Staat. Hunderte auf einmal
 * passen nicht in den Arbeitsspeicher.
 */
final class Portions
{
    private const BYTES = 2097152;

    private const ROWS = 200;

    /**
     * @param iterable<array<string, mixed>> $index Zeilen mit `id` und `size`, in der gewünschten Reihenfolge
     * @return \Generator<int, array<string, mixed>>
     */
    public static function read(Connection $db, string $table, iterable $index): \Generator
    {
        $ids = [];
        $bytes = 0;
        foreach ($index as $row) {
            if ($ids !== [] && ($bytes + (int)$row['size'] > self::BYTES || \count($ids) >= self::ROWS)) {
                foreach (self::load($db, $table, $ids) as $found) {
                    yield $found;
                }
                $ids = [];
                $bytes = 0;
            }
            $ids[] = $row['id'];
            $bytes += (int)$row['size'];
        }
        foreach ($ids === [] ? [] : self::load($db, $table, $ids) as $found) {
            yield $found;
        }
    }

    /** @param non-empty-list<int|string> $ids @return list<array<string, mixed>> */
    private static function load(Connection $db, string $table, array $ids): array
    {
        $rows = \array_column($db->all("SELECT * FROM {{$table}} WHERE id IN (" . \implode(',', \array_fill(0, \count($ids), '?')) . ')', $ids), null, 'id');
        $sorted = [];
        foreach ($ids as $id) {
            // Seit der ersten Abfrage kann eine Zeile gelöscht worden sein.
            if (isset($rows[$id])) {
                $sorted[] = $rows[$id];
            }
        }

        return $sorted;
    }
}
