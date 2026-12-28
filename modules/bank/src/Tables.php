<?php

declare(strict_types=1);

namespace MuLink\Bank;

/**
 * Tabellen des Moduls im Format von `Storage\Schema`. Beträge stehen als Zeichenketten.
 */
final class Tables
{
    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return [
            // Banken und Währungen
            'bank_bank' => [
                'columns' => ['state_id' => 'key', 'entity_id' => 'key', 'code' => 'key', 'central' => 'bool', 'active' => 'bool', 'config' => 'json', 'created_at' => 'int'],
                'primary' => ['state_id', 'entity_id'],
            ],
            'bank_currency' => [
                'columns' => [
                    'state_id' => 'key', 'asset' => 'key', 'code' => 'key', 'issuer' => 'key', 'name' => 'string', 'decimals' => 'int', 'main' => 'bool', 'accepted' => 'bool', 'created_at' => 'int',
                ],
                'primary' => ['state_id', 'asset'],
            ],
            // Gültiger Kurs je Währungspaar: 1 base = rate quote
            'bank_pair' => [
                'columns' => ['state_id' => 'key', 'base' => 'key', 'quote' => 'key', 'rate' => 'string', 'mode' => 'key', 'spread' => 'string', 'step' => 'string', 'updated_at' => 'int'],
                'primary' => ['state_id', 'base', 'quote'],
            ],
            // Kursverlauf, auch der von Partnern veröffentlichten Kurse (origin)
            'bank_rate' => [
                'columns' => ['id' => 'serial', 'state_id' => 'key', 'origin' => 'key', 'base' => 'key', 'quote' => 'key', 'rate' => 'string', 'source' => 'key', 'actor' => 'string', 'at' => 'int'],
                'index' => [['state_id', 'base', 'quote', 'at']],
            ],
            // Kontobuch
            'bank_account' => [
                'columns' => [
                    'state_id' => 'key', 'number' => 'key', 'bank_id' => 'key', 'holder_id' => 'key', 'kind' => 'key', 'title' => 'string', 'currency' => 'key', 'credit_limit' => 'string?',
                    'status' => 'key', 'partner_id' => 'key', 'case_id' => 'key?', 'opened_at' => 'int', 'closed_at' => 'int?',
                ],
                'primary' => ['state_id', 'number'], 'index' => [['state_id', 'holder_id'], ['state_id', 'bank_id', 'kind', 'partner_id'], ['case_id']],
            ],
            'bank_balance' => [
                'columns' => ['state_id' => 'key', 'account' => 'key', 'asset' => 'key', 'amount' => 'string', 'held' => 'string', 'updated_at' => 'int'],
                'primary' => ['state_id', 'account', 'asset'], 'index' => [['state_id', 'asset']],
            ],
            'bank_transaction' => [
                'columns' => [
                    'state_id' => 'key', 'id' => 'key', 'posting_key' => 'key', 'kind' => 'key', 'text' => 'string', 'actor' => 'string', 'case_id' => 'key?', 'meta' => 'json?', 'at' => 'int',
                ],
                'primary' => ['state_id', 'id'], 'unique' => [['state_id', 'posting_key']], 'index' => [['state_id', 'kind', 'at'], ['case_id']],
            ],
            'bank_entry' => [
                'columns' => [
                    'id' => 'serial', 'state_id' => 'key', 'transaction_id' => 'key', 'account' => 'key', 'asset' => 'key', 'amount' => 'string', 'balance_after' => 'string', 'at' => 'int',
                ],
                'index' => [['state_id', 'account', 'id'], ['transaction_id'], ['state_id', 'at']],
            ],
            'bank_hold' => [
                'columns' => [
                    'state_id' => 'key', 'id' => 'key', 'account' => 'key', 'asset' => 'key', 'amount' => 'string', 'status' => 'key', 'text' => 'string', 'meta' => 'json?', 'case_id' => 'key?',
                    'created_at' => 'int', 'closed_at' => 'int?',
                ],
                'primary' => ['state_id', 'id'], 'index' => [['state_id', 'account', 'status'], ['case_id']],
            ],
            'bank_counter' => [
                'columns' => ['state_id' => 'key', 'name' => 'key', 'value' => 'int'],
                'primary' => ['state_id', 'name'],
            ],
        ];
    }
}
