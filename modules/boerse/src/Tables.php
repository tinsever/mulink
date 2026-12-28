<?php

declare(strict_types=1);

namespace MuLink\Boerse;

/**
 * Tabellen des Moduls im Format von `Storage\Schema`. Beträge stehen als Zeichenketten, Stückzahlen als ganze Zahlen.
 */
final class Tables
{
    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return [
            // Ein Staat führt höchstens eine Börse.
            'boerse_venue' => [
                'columns' => [
                    'state_id' => 'key', 'entity_id' => 'key', 'currency' => 'key', 'fee' => 'string', 'fee_account' => 'key', 'admission' => 'key', 'status' => 'key', 'published_day' => 'key', 'created_at' => 'int',
                ],
                'primary' => ['state_id'],
            ],
            'boerse_security' => [
                'columns' => [
                    'id' => 'key', 'state_id' => 'key', 'symbol' => 'key', 'kind' => 'key', 'issuer_id' => 'key', 'name' => 'string', 'description' => 'text', 'status' => 'key', 'reason' => 'string',
                    // nur Anleihen
                    'nominal' => 'string?', 'coupon' => 'string?', 'coupon_months' => 'int', 'maturity' => 'key?', 'coupon_from' => 'key?', 'next_coupon' => 'key?', 'account' => 'key?',
                    'last_price' => 'string?', 'last_at' => 'int?', 'created_at' => 'int',
                ],
                'primary' => ['id'], 'unique' => [['state_id', 'symbol']], 'index' => [['state_id', 'status'], ['issuer_id']],
            ],
            // price_units: Preis in der kleinsten Einheit der Währung, zum Sortieren. sort: Zeitrang
            'boerse_order' => [
                'columns' => [
                    'sort' => 'serial', 'id' => 'key', 'state_id' => 'key', 'security_id' => 'key', 'client_id' => 'key', 'depot' => 'key', 'account' => 'key', 'side' => 'key', 'kind' => 'key',
                    'price' => 'string?', 'price_units' => 'int', 'fee_rate' => 'string', 'quantity' => 'int', 'filled' => 'int', 'status' => 'key', 'reason' => 'string', 'valid_until' => 'int?', 'case_id' => 'key?',
                    'actor' => 'string', 'created_at' => 'int', 'closed_at' => 'int?',
                ],
                'unique' => [['id']], 'index' => [['security_id', 'status', 'side', 'price_units', 'sort'], ['state_id', 'client_id', 'status'], ['state_id', 'status', 'valid_until'], ['case_id']],
            ],
            'boerse_trade' => [
                'columns' => [
                    'sort' => 'serial', 'id' => 'key', 'state_id' => 'key', 'security_id' => 'key', 'price' => 'string', 'quantity' => 'int', 'amount' => 'string', 'buy_fee' => 'string', 'sell_fee' => 'string',
                    'buy_order' => 'key', 'sell_order' => 'key', 'buyer_id' => 'key', 'seller_id' => 'key', 'at' => 'int',
                ],
                'unique' => [['id']], 'index' => [['security_id', 'sort'], ['buy_order'], ['sell_order'], ['state_id', 'at']],
            ],
            // Kursverlauf je Tag
            'boerse_day' => [
                'columns' => [
                    'security_id' => 'key', 'day' => 'key', 'state_id' => 'key', 'opening' => 'string', 'highest' => 'string', 'lowest' => 'string', 'closing' => 'string', 'volume' => 'int', 'turnover' => 'string',
                ],
                'primary' => ['security_id', 'day'], 'index' => [['state_id', 'day']],
            ],
            // Emissionen
            'boerse_issue' => [
                'columns' => [
                    'id' => 'key', 'state_id' => 'key', 'security_id' => 'key', 'price' => 'string', 'quantity' => 'int', 'minimum' => 'int', 'allotted' => 'int', 'account' => 'key', 'closes_at' => 'int',
                    'status' => 'key', 'actor' => 'string', 'created_at' => 'int', 'closed_at' => 'int?',
                ],
                'primary' => ['id'], 'index' => [['state_id', 'status', 'closes_at'], ['security_id']],
            ],
            'boerse_subscription' => [
                'columns' => [
                    'sort' => 'serial', 'id' => 'key', 'state_id' => 'key', 'issue_id' => 'key', 'client_id' => 'key', 'depot' => 'key', 'account' => 'key', 'quantity' => 'int', 'allotted' => 'int',
                    'status' => 'key', 'actor' => 'string', 'created_at' => 'int',
                ],
                'unique' => [['id']], 'index' => [['issue_id', 'status'], ['state_id', 'client_id']],
            ],
            // Dividenden, Zinsen und Rückzahlungen
            'boerse_distribution' => [
                'columns' => [
                    'id' => 'key', 'state_id' => 'key', 'security_id' => 'key', 'kind' => 'key', 'per_unit' => 'string', 'account' => 'key', 'due_at' => 'int', 'status' => 'key', 'total' => 'string',
                    'reason' => 'string', 'tried_at' => 'int?', 'actor' => 'string', 'created_at' => 'int', 'paid_at' => 'int?',
                ],
                'primary' => ['id'], 'index' => [['state_id', 'status', 'due_at'], ['security_id']],
            ],
            'boerse_payout' => [
                'columns' => [
                    'distribution_id' => 'key', 'holder_id' => 'key', 'depot' => 'key', 'state_id' => 'key', 'units' => 'int', 'amount' => 'string', 'account' => 'key?', 'status' => 'key', 'paid_at' => 'int?',
                ],
                'primary' => ['distribution_id', 'holder_id', 'depot'], 'index' => [['state_id', 'status'], ['state_id', 'holder_id']],
            ],
        ];
    }
}
