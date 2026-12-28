<?php

declare(strict_types=1);

namespace MuLink\Services;

use MuLink\Node;
use MuLink\Support\Codec;

/** Was ein Konto in einem Staat für sich festgelegt hat. Andere sehen das nicht. */
final class Preferences
{
    public function __construct(private readonly Node $node)
    {
    }

    public function get(string $accountId, string $stateId, string $name, mixed $default = null): mixed
    {
        $value = $this->node->db->value('SELECT value FROM {preference} WHERE account_id = ? AND state_id = ? AND name = ?', [$accountId, $stateId, $name]);

        return $value === null ? $default : \json_decode((string)$value, true);
    }

    public function set(string $accountId, string $stateId, string $name, mixed $value): void
    {
        $key = ['account_id' => $accountId, 'state_id' => $stateId, 'name' => $name];
        $json = Codec::json($value);
        if (!$this->node->db->insertIfMissing('preference', $key + ['value' => $json])) {
            $this->node->db->update('preference', ['value' => $json], $key);
        }
    }
}
