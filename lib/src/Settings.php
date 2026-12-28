<?php

declare(strict_types=1);

namespace MuLink;

use MuLink\Storage\Connection;

/**
 * Einstellungen je Staat oder, mit leerer Kennung, für die ganze Instanz.
 */
final class Settings
{
    /** @var array<string, array<string, mixed>> */
    private array $cache = [];

    public function __construct(private readonly Connection $db)
    {
    }

    public function get(string $stateId, string $name, mixed $default = null): mixed
    {
        if (!isset($this->cache[$stateId])) {
            $this->cache[$stateId] = [];
            foreach ($this->db->all('SELECT name, value FROM {setting} WHERE state_id = ?', [$stateId]) as $row) {
                $this->cache[$stateId][$row['name']] = \json_decode($row['value'], true);
            }
        }

        return $this->cache[$stateId][$name] ?? $default;
    }

    public function set(string $stateId, string $name, mixed $value): void
    {
        $json = Support\Codec::json($value);
        if (!$this->db->insertIfMissing('setting', ['state_id' => $stateId, 'name' => $name, 'value' => $json])) {
            $this->db->update('setting', ['value' => $json], ['state_id' => $stateId, 'name' => $name]);
        }
        unset($this->cache[$stateId]);
    }

    public function forget(): void
    {
        $this->cache = [];
    }
}
