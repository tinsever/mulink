<?php

declare(strict_types=1);

// Ergänzt concurrent.php des Bankmoduls um Rechnungen, siehe InvoiceConcurrencyTest.

use MuLink\Bank\Money;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Node;

return [
    'modules' => [\dirname(__DIR__)],
    // Je eine Rechnung über 40 TAL an Clara, aus dem eigenen Staat und aus Marodien
    'setup' => static function (Node $node, array $states, array $result): array {
        foreach ($result as $i => $side) {
            $node->modules()->enable($states[$i], 'wisim');
            $result[$i]['invoice'] = $node->cases()->open($states[$i], Actor::system('Test'), 'trade.invoice', $side['payee'], ['recipient' => [$result[0]['payer']]], [
                'items' => [['name' => 'Bild', 'quantity' => '1', 'unit' => 'Stück', 'unitPrice' => Money::of($node->modules()->find('bank')->currencies()->main($states[0]), '40')]],
            ])->id;
        }

        return $result;
    },
    'tasks' => ['invoice' => static function (Node $node, State $state, Actor $actor, array $input): void {
        $node->modules()->find('wisim')->invoices()->pay($state, $actor, $input['invoice'], $input['from']);
    }],
];
