<?php

declare(strict_types=1);

namespace MuLink\Bank;

use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Ui\Context;

/** Der erste Schritt einer neuen Figur: ein Konto. */
final class FirstSteps
{
    public function __construct(private readonly Node $node, private readonly Bank $bank)
    {
    }

    public function register(): void
    {
        $this->node->ui()->step('bank-account', $this->account(...), ['sort' => 40, 'module' => 'bank']);
    }

    /** @return array{title: string, text: string, route: string, button: string, done: bool}|null */
    private function account(Context $c, Entity $figure): ?array
    {
        if ($figure->kind !== 'person' || !$this->bank->keepsBooks($c->state) || $this->bank->currencies()->options($c->state) === []) {
            return null;
        }
        $banks = $this->bank->banks();
        $staffed = $banks->staffed($c->state, 'bank.account.approve');
        $open = \array_filter($banks->all($c->state, true), static fn (array $b): bool => $b['config']['autoApprove'] || \in_array($b['entity_id'], $staffed, true));
        $done = $this->bank->ledger()->accounts($c->state, ['holders' => [$figure->id], 'status' => 'active']) !== [] || $this->node->cases()->list($c->state, ['type' => 'bank.account', 'entities' => [$figure->id], 'open' => true], 1) !== [];

        return $open === [] && !$done ? null : ['title' => 'Konto eröffnen', 'text' => 'Damit bezahlst du und bekommst Geld.', 'route' => 'bank/konten/neu', 'button' => 'Konto eröffnen', 'done' => $done];
    }
}
