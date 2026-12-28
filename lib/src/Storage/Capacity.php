<?php

declare(strict_types=1);

namespace MuLink\Storage;

use MuLink\Node;
use MuLink\Support\Server;

/** Schätzt, ob Arbeitsspeicher und Speicherplatz reichen, um die eigenen Daten zu sichern und wieder einzuspielen. */
final class Capacity
{
    /** @param string $folder Ordner auf dem Datenträger, der Sicherungen und bei SQLite auch die Daten aufnimmt */
    public function __construct(private readonly Node $node, private readonly string $folder)
    {
    }

    /** Umfang der Daten in der Datenbank, in Byte. MySQL nennt nur ungefähre Werte. */
    public function size(): int
    {
        $db = $this->node->db;
        if ($db->driver() === 'sqlite') {
            return (int)$db->value('PRAGMA page_count') * (int)$db->value('PRAGMA page_size');
        }
        try {
            // MySQL 8 wiederholt sonst bis zu einem Tag lang alte Angaben.
            $db->run('SET SESSION information_schema_stats_expiry = 0');
        } catch (\Throwable) {
            // MariaDB kennt diese Einstellung nicht und braucht sie nicht.
        }
        $prefix = $db->table('');

        return (int)$db->value('SELECT SUM(DATA_LENGTH + INDEX_LENGTH) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LEFT(TABLE_NAME, ' . \strlen($prefix) . ') = ?', [$prefix]);
    }

    /** @return list<array{title: string, text: string}> Was knapp werden könnte */
    public function warnings(): array
    {
        Server::raiseMemory();
        // Gelesen und geschrieben wird abschnittsweise. Den Bedarf bestimmt deshalb der größte einzelne Eintrag, nicht die Datenmenge.
        $memory = \memory_get_usage() + 33554432 + 8 * $this->node->config->maxMessageBytes;
        // Anhänge lassen sich kaum packen, alles andere schrumpft auf weniger als ein Achtel.
        $attachments = (int)$this->node->db->value('SELECT SUM(size) FROM {blob}');
        $size = $this->size();
        $backup = $attachments + \intdiv($size, 8);

        // SQLite schreibt beim Einspielen alle Daten ein zweites Mal, ehe die alten verschwinden.
        return self::judge($memory, Server::memory(), 2 * $backup + ($this->node->db->driver() === 'sqlite' ? $size : 0), Server::freeSpace($this->folder));
    }

    /**
     * @param int $memory nötiger Arbeitsspeicher, `$limit` ist der erlaubte
     * @param int $space nötiger Speicherplatz, `$free` ist der freie
     * @return list<array{title: string, text: string}>
     */
    public static function judge(int $memory, ?int $limit, int $space, ?int $free): array
    {
        $list = [];
        $about = static fn (int $bytes): string => Server::format((int)\ceil($bytes / 1048576) * 1048576);
        if ($limit !== null && $limit < $memory) {
            $list[] = ['title' => 'Der Arbeitsspeicher ist knapp', 'text' => 'PHP darf auf diesem Server ' . Server::format($limit) . ' nutzen. Um eine Sicherung sicher einzuspielen, sind etwa ' . $about($memory) . ' nötig. Erhöhe memory_limit in den Einstellungen von PHP, oder bitte deinen Anbieter darum.'];
        }
        if ($free !== null && $free < $space) {
            $list[] = ['title' => 'Der Speicherplatz ist knapp', 'text' => 'Auf dem Server sind noch ' . $about($free) . ' frei. Um deine Daten zu sichern und wieder einzuspielen, sind etwa ' . $about($space) . ' nötig. Lösche, was du nicht mehr brauchst, oder bitte deinen Anbieter um mehr Platz.'];
        }

        return $list;
    }
}
