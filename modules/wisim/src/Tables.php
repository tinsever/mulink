<?php

declare(strict_types=1);

namespace MuLink\WiSim;

/**
 * Tabellen des Moduls im Format von `Storage\Schema`. Beträge und Mengen stehen als Zeichenketten.
 */
final class Tables
{
    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return [
            // Überweisungen, die schon für eine Rechnung oder einen Kredit zählen
            'wisim_payment_use' => [
                'columns' => ['state_id' => 'key', 'payment_id' => 'key', 'case_id' => 'key', 'at' => 'int'],
                'primary' => ['state_id', 'payment_id'], 'index' => [['case_id']],
            ],
            // Zahlungseingänge aus anderen Staaten, die auf eine Person der Bank warten
            'wisim_arrival' => [
                'columns' => [
                    'state_id' => 'key', 'posting_key' => 'key', 'bank_id' => 'key', 'account' => 'key', 'partner_id' => 'key', 'asset' => 'key', 'amount' => 'string', 'info' => 'json', 'reason' => 'string',
                    'case_id' => 'key?', 'status' => 'key', 'actor' => 'string', 'created_at' => 'int', 'closed_at' => 'int?',
                ],
                'primary' => ['state_id', 'posting_key'], 'index' => [['state_id', 'bank_id', 'status'], ['case_id']],
            ],
            // Waren und Lager
            'wisim_category' => [
                'columns' => ['state_id' => 'key', 'code' => 'key', 'title' => 'string', 'sort' => 'int'],
                'primary' => ['state_id', 'code'],
            ],
            'wisim_good' => [
                'columns' => [
                    'state_id' => 'key', 'id' => 'key', 'code' => 'key', 'origin' => 'key', 'name' => 'string', 'unit' => 'string', 'category' => 'key', 'service' => 'bool', 'description' => 'text?',
                    'active' => 'bool', 'created_at' => 'int',
                ],
                'primary' => ['state_id', 'id'], 'index' => [['state_id', 'category']],
            ],
            'wisim_stock' => [
                'columns' => ['state_id' => 'key', 'holder_id' => 'key', 'good_id' => 'key', 'quantity' => 'string', 'reserved' => 'string', 'updated_at' => 'int'],
                'primary' => ['state_id', 'holder_id', 'good_id'], 'index' => [['state_id', 'good_id']],
            ],
            'wisim_movement' => [
                'columns' => [
                    'id' => 'serial', 'state_id' => 'key', 'move_key' => 'string', 'holder_id' => 'key', 'good_id' => 'key', 'quantity' => 'string', 'balance_after' => 'string', 'kind' => 'key',
                    'text' => 'string', 'case_id' => 'key?', 'actor' => 'string', 'at' => 'int',
                ],
                'unique' => [['state_id', 'move_key']], 'index' => [['state_id', 'holder_id', 'good_id', 'id'], ['case_id']],
            ],
            'wisim_reservation' => [
                'columns' => ['state_id' => 'key', 'ref' => 'key', 'holder_id' => 'key', 'good_id' => 'key', 'quantity' => 'string', 'created_at' => 'int'],
                'primary' => ['state_id', 'ref', 'holder_id', 'good_id'],
            ],
            // Unternehmen
            'wisim_company' => [
                'columns' => [
                    'state_id' => 'key', 'entity_id' => 'key', 'number' => 'key', 'purpose' => 'text', 'shares' => 'int', 'account' => 'key?', 'policy' => 'json', 'founded_at' => 'int', 'dissolved_at' => 'int?',
                ],
                'primary' => ['state_id', 'entity_id'],
            ],
            'wisim_share' => [
                'columns' => ['state_id' => 'key', 'company_id' => 'key', 'owner_id' => 'key', 'shares' => 'int', 'updated_at' => 'int'],
                'primary' => ['state_id', 'company_id', 'owner_id'], 'index' => [['state_id', 'owner_id']],
            ],
            'wisim_share_move' => [
                'columns' => [
                    'id' => 'serial', 'state_id' => 'key', 'move_key' => 'key', 'company_id' => 'key', 'from_id' => 'key?', 'to_id' => 'key?', 'shares' => 'int', 'text' => 'string', 'actor' => 'string', 'at' => 'int',
                ],
                'unique' => [['state_id', 'move_key']], 'index' => [['state_id', 'company_id', 'id']],
            ],
            // Handel
            'wisim_offer' => [
                'columns' => [
                    'state_id' => 'key', 'id' => 'key', 'seller_id' => 'key', 'good_id' => 'key', 'description' => 'text?', 'price' => 'string', 'asset' => 'key', 'min_quantity' => 'string', 'available' => 'string?',
                    'delivery_days' => 'int?', 'mode' => 'key', 'price_min' => 'string?', 'price_max' => 'string?', 'price_base' => 'string?', 'target_days' => 'int', 'export' => 'bool', 'active' => 'bool', 'created_at' => 'int', 'updated_at' => 'int',
                ],
                'primary' => ['state_id', 'id'], 'unique' => [['state_id', 'seller_id', 'good_id']], 'index' => [['state_id', 'active']],
            ],
            'wisim_price' => [
                'columns' => ['state_id' => 'key', 'offer_id' => 'key', 'day' => 'key', 'good_id' => 'key', 'price' => 'string', 'asset' => 'key'],
                'primary' => ['state_id', 'offer_id', 'day'], 'index' => [['state_id', 'day']],
            ],
            // Jeder abgeschlossene Umsatz, Grundlage für Statistik und Preise
            // Verzeichnis der Kredite ab dem Angebot. Maßgeblich ist die Akte.
            'wisim_loan' => [
                'columns' => [
                    'state_id' => 'key', 'case_id' => 'key', 'bank_id' => 'key', 'customer_id' => 'key', 'asset' => 'key', 'principal' => 'string', 'outstanding' => 'string', 'interest' => 'string', 'fees' => 'string', 'status' => 'key', 'next_due' => 'key?',
                    'disbursed_on' => 'key?', 'updated_at' => 'int',
                ],
                'primary' => ['state_id', 'case_id'], 'index' => [['state_id', 'status', 'next_due'], ['state_id', 'bank_id']],
            ],
            'wisim_sale' => [
                'columns' => [
                    'id' => 'serial', 'state_id' => 'key', 'sale_key' => 'string', 'day' => 'key', 'kind' => 'key', 'seller_id' => 'key', 'buyer_id' => 'key', 'good_id' => 'key', 'category' => 'key', 'quantity' => 'string',
                    'net' => 'string', 'asset' => 'key', 'net_main' => 'string?', 'case_id' => 'key?', 'at' => 'int',
                ],
                'unique' => [['state_id', 'sale_key']], 'index' => [['state_id', 'day'], ['state_id', 'seller_id', 'good_id', 'day'], ['state_id', 'buyer_id', 'day']],
            ],
            // Vorschläge der Geschäftsführung, über die die Eigentümer abstimmen
            'wisim_consent' => [
                'columns' => [
                    'state_id' => 'key', 'id' => 'key', 'company_id' => 'key', 'kind' => 'key', 'data' => 'json', 'votes' => 'json', 'actor_id' => 'key', 'actor' => 'string', 'status' => 'key', 'created_at' => 'int', 'closed_at' => 'int?',
                ],
                'primary' => ['state_id', 'id'], 'index' => [['state_id', 'company_id', 'status']],
            ],
            'wisim_reorder' => [
                'columns' => [
                    'state_id' => 'key', 'id' => 'key', 'company_id' => 'key', 'good_id' => 'key', 'seller_id' => 'key', 'seller_name' => 'string', 'min_stock' => 'string', 'quantity' => 'string', 'price_max' => 'string', 'asset' => 'key',
                    'active' => 'bool', 'last_case' => 'key?', 'last_at' => 'int?', 'last_error' => 'text?',
                ],
                'primary' => ['state_id', 'id'], 'index' => [['state_id', 'active']],
            ],
            // Steuern, Zoll, Sanktionen
            'wisim_tax_rule' => [
                'columns' => [
                    'state_id' => 'key', 'id' => 'key', 'kind' => 'key', 'category' => 'key', 'partner_id' => 'key', 'rate' => 'string', 'treaty_id' => 'key?', 'note' => 'string', 'created_at' => 'int',
                ],
                'primary' => ['state_id', 'id'], 'unique' => [['state_id', 'kind', 'category', 'partner_id']],
            ],
            'wisim_levy' => [
                'columns' => [
                    'state_id' => 'key', 'id' => 'key', 'levy_key' => 'string', 'kind' => 'key', 'payer_id' => 'key', 'category' => 'key', 'partner_id' => 'key', 'base' => 'string', 'rate' => 'string', 'amount' => 'string',
                    'asset' => 'key', 'amount_main' => 'string?', 'status' => 'key', 'case_id' => 'key?', 'transaction_id' => 'key?', 'note' => 'string', 'at' => 'int', 'closed_at' => 'int?',
                ],
                'primary' => ['state_id', 'id'], 'unique' => [['state_id', 'levy_key']], 'index' => [['state_id', 'status', 'at'], ['state_id', 'payer_id'], ['case_id']],
            ],
            'wisim_sanction' => [
                'columns' => [
                    'state_id' => 'key', 'id' => 'key', 'target_kind' => 'key', 'target_id' => 'key', 'target_name' => 'string', 'category' => 'key', 'reason' => 'text', 'actor' => 'string', 'event_id' => 'key?',
                    'since' => 'int', 'until' => 'int?', 'ended_at' => 'int?',
                ],
                'primary' => ['state_id', 'id'], 'index' => [['state_id', 'ended_at']],
            ],
            // Produktion und Haushalte
            'wisim_recipe' => [
                'columns' => [
                    'state_id' => 'key', 'id' => 'key', 'name' => 'string', 'inputs' => 'json', 'outputs' => 'json', 'hours' => 'int', 'wage' => 'string', 'active' => 'bool', 'created_at' => 'int',
                ],
                'primary' => ['state_id', 'id'],
            ],
            'wisim_plant' => [
                'columns' => [
                    'state_id' => 'key', 'id' => 'key', 'company_id' => 'key', 'name' => 'string', 'recipe_id' => 'key', 'capacity' => 'int', 'auto' => 'bool', 'stock_limit' => 'string?', 'active' => 'bool', 'note' => 'text?', 'next_at' => 'int?',
                    'created_at' => 'int',
                ],
                'primary' => ['state_id', 'id'], 'index' => [['state_id', 'company_id']],
            ],
            'wisim_run' => [
                'columns' => [
                    'state_id' => 'key', 'id' => 'key', 'plant_id' => 'key', 'company_id' => 'key', 'recipe' => 'json', 'batches' => 'int', 'wage' => 'string', 'status' => 'key', 'started_at' => 'int', 'due_at' => 'int', 'done_at' => 'int?',
                ],
                'primary' => ['state_id', 'id'], 'index' => [['state_id', 'plant_id', 'status'], ['state_id', 'status', 'due_at']],
            ],
            'wisim_demand' => [
                'columns' => ['state_id' => 'key', 'id' => 'key', 'target_kind' => 'key', 'target' => 'key', 'per_capita' => 'string', 'price_max' => 'string?', 'sort' => 'int', 'last_need' => 'string', 'last_bought' => 'string', 'last_day' => 'key'],
                'primary' => ['state_id', 'id'],
            ],
            // Tageswerte
            'wisim_stat' => [
                'columns' => ['state_id' => 'key', 'day' => 'key', 'asset' => 'key', 'data' => 'json', 'at' => 'int'],
                'primary' => ['state_id', 'day'],
            ],
            'wisim_counter' => [
                'columns' => ['state_id' => 'key', 'name' => 'key', 'value' => 'int'],
                'primary' => ['state_id', 'name'],
            ],
        ];
    }
}
