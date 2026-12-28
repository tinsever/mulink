<?php

declare(strict_types=1);

namespace MuLink\Services;

use MuLink\Node;
use MuLink\Storage\Portions;
use MuLink\Support\Codec;

/**
 * Protokoll der Verwaltung: wer wann was geändert hat.
 */
final class Audit
{
    public function __construct(private readonly Node $node)
    {
    }

    /** @param array<string, mixed> $detail */
    public function add(string $stateId, string $accountId, string $action, array $detail = []): void
    {
        $this->node->db->insert('audit', ['state_id' => $stateId, 'account_id' => $accountId, 'action' => $action, 'detail' => $detail === [] ? '{}' : $detail, 'at' => $this->node->clock->now()]);
    }

    /**
     * Schreibt die Konten um, wenn eine Sicherung in eine Umgebung mit anderen Kennungen kommt. Sonst stünde fremdes
     * Handeln unter dem Namen von jemandem, der dort zufällig dieselbe Nummer hat.
     *
     * @param array<string, string> $accounts alte Kennung → neue, alle anderen werden unbekannt
     */
    public function reassign(array $accounts): void
    {
        $db = $this->node->db;
        foreach (\array_column($db->all("SELECT DISTINCT account_id FROM {audit} WHERE account_id NOT IN ('', 'system')"), 'account_id') as $id) {
            // Zwei Durchgänge, weil eine neue Kennung zugleich eine alte sein kann.
            $db->run('UPDATE {audit} SET account_id = ? WHERE account_id = ?', [isset($accounts[$id]) ? '>' . $accounts[$id] : '', $id]);
        }
        foreach (\array_unique($accounts) as $id) {
            $db->run('UPDATE {audit} SET account_id = ? WHERE account_id = ?', [$id, '>' . $id]);
        }
    }

    /** Neueste zuerst. Aufgehobene Beweise sind lang, in der Liste stehen Texte deshalb gekürzt. @return list<array<string, mixed>> */
    public function list(string $stateId, int $limit = 100, int $offset = 0): array
    {
        $rows = [];
        foreach (Portions::read($this->node->db, 'audit', $this->node->db->all("SELECT id, LENGTH(detail) AS size FROM {audit} WHERE state_id = ? OR state_id = '' ORDER BY id DESC LIMIT {$limit} OFFSET {$offset}", [$stateId])) as $row) {
            $rows[] = ['detail' => \array_map(static fn (mixed $v): mixed => \is_string($v) ? \mb_substr($v, 0, 500) : (\is_scalar($v) ? $v : null), Codec::stored($row['detail']))] + $row;
        }

        return $rows;
    }
}
