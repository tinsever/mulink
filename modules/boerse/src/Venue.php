<?php

declare(strict_types=1);

namespace MuLink\Boerse;

use MuLink\Bank\Account;
use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\UserError;

/**
 * Die Börse eines Staates: Träger, Währung, Gebühr und Öffnung.
 */
final class Venue
{
    public function __construct(private readonly Node $node, private readonly Boerse $boerse)
    {
    }

    /** @return array<string, mixed>|null */
    public function find(State $state): ?array
    {
        return $this->boerse->wisim()->once('venue:' . $state->id, fn (): ?array => $this->node->db->one('SELECT * FROM {boerse_venue} WHERE state_id = ?', [$state->id]));
    }

    /** @return array<string, mixed> */
    public function get(State $state): array
    {
        return $this->find($state) ?? throw new UserError("{$state->name} hat noch keine Börse eingerichtet.");
    }

    public function entityId(State $state): string
    {
        return $this->find($state)['entity_id'] ?? '';
    }

    public function decimals(State $state): int
    {
        return $this->boerse->wisim()->currencies()->decimals($state, $this->get($state)['currency']);
    }

    /** Geldbetrag im Format der Vorgänge. @return array{amount: string, currency: string, issuer: string} */
    public function money(State $state, string $amount): array
    {
        return Money::of($this->get($state)['currency'], $amount, $this->decimals($state));
    }

    /** Handelswährung für Meldungen an Partner. @return array{code: string, issuer: string} */
    public function currency(State $state): array
    {
        [$code, $issuer] = Money::parts($this->get($state)['currency']);

        return ['code' => $code, 'issuer' => $issuer];
    }

    /** Eröffnet die Börse. Der Träger ist eine Behörde oder ein Unternehmen des Staates. */
    public function open(State $state, Entity $entity, string $currency): void
    {
        if ($entity->stateId !== $state->id || !\in_array($entity->kind, ['institution', 'company', 'bank'], true)) {
            throw new UserError('Träger der Börse kann eine Behörde, eine Bank oder ein Unternehmen des eigenen Staates sein.', 'entity');
        }
        if ($this->boerse->wisim()->currencies()->find($state, $currency) === null) {
            throw new UserError('Diese Währung ist hier nicht bekannt.', 'currency');
        }
        if (!$this->boerse->wisim()->depth()->has($state, 'accounts')) {
            throw new UserError('Die Börse rechnet über Konten ab. Schalte in den Einstellungen der Wirtschaft zuerst den Bereich „Konten“ ein.');
        }
        $new = $this->node->db->insertIfMissing('boerse_venue', [
            'state_id' => $state->id, 'entity_id' => $entity->id, 'currency' => $currency, 'fee' => '0', 'fee_account' => '', 'admission' => 'manual', 'status' => 'open',
            'published_day' => $this->boerse->wisim()->depth()->day($this->node->clock->now()), 'created_at' => $this->node->clock->now(),
        ]);
        if (!$new) {
            throw new UserError('Dieser Staat hat schon eine Börse.');
        }
    }

    /** @param string $fee Prozent vom Umsatz, die Käufer und Verkäufer jeweils zahlen */
    public function configure(State $state, string $fee, string $feeAccount, bool $manualAdmission, bool $open): void
    {
        $venue = $this->get($state);
        $value = Num::of($fee);
        if ($value->isNegative() || $value->isGreaterThan(10) || Num::scale($value) > 4) {
            throw new UserError('Die Gebühr liegt zwischen 0 und 10 Prozent und hat höchstens vier Nachkommastellen.', 'fee');
        }
        if ($feeAccount !== '') {
            $account = $this->boerse->wisim()->ledger()->find($state, $feeAccount);
            if ($account === null || $account->status !== 'active' || $account->kind !== 'current' || !\in_array($account->holderId, [$venue['entity_id'], $state->entityId()], true)) {
                throw new UserError('Das Gebührenkonto muss ein aktives Girokonto der Börse oder des Staates sein.', 'feeAccount');
            }
        } elseif ($value->isPositive()) {
            throw new UserError('Für Gebühren braucht die Börse ein Konto.', 'feeAccount');
        }
        $this->node->db->update('boerse_venue', ['fee' => Num::plain($value), 'fee_account' => $feeAccount, 'admission' => $manualAdmission ? 'manual' : 'open', 'status' => $open ? 'open' : 'closed'], ['state_id' => $state->id]);
    }

    /** Handel ist möglich, wenn die Börse geöffnet ist und der Staat Konten führt. */
    public function requireOpen(State $state): array
    {
        $venue = $this->get($state);
        if ($venue['status'] !== 'open') {
            throw new UserError('Die Börse ist zurzeit geschlossen. Neue Aufträge sind erst nach der Öffnung möglich.');
        }
        if (!$this->boerse->wisim()->depth()->has($state, 'accounts')) {
            throw new UserError('Der Staat führt zurzeit keine Konten. Solange ruht der Handel, alle Bestände bleiben erhalten.');
        }

        return $venue;
    }

    /** Verwahrkonto der Börse. Sein Minus ist die Zahl der Stücke in allen Depots. */
    public function custody(State $state): Account
    {
        return $this->boerse->wisim()->ledger()->internal($state, $this->get($state)['entity_id'], 'custody');
    }

    /** Veröffentlicht nach jedem Handelstag die Schlusskurse für die Partner. */
    public function publishPrices(State $state): void
    {
        $venue = $this->get($state);
        $depth = $this->boerse->wisim()->depth();
        $today = $depth->day($this->node->clock->now());
        if ($venue['published_day'] === $today) {
            return;
        }
        $this->node->db->transaction(function () use ($state, $venue, $today, $depth): void {
            if ($this->node->db->update('boerse_venue', ['published_day' => $today], ['state_id' => $state->id, 'published_day' => $venue['published_day']]) !== 1) {
                return;
            }
            $quotes = $this->boerse->securities()->quotes($state);
            $entity = $this->node->entities()->findLocal($venue['entity_id']);
            if ($quotes === [] || $entity === null || $entity->status !== 'active') {
                return;
            }
            $day = $depth->addDays($today, -1);
            $this->node->events()->publish($state, Actor::system('Börse'), $entity, 'exchange.prices', 'Schlusskurse vom ' . \implode('.', \array_reverse(\explode('-', $day))), '', ['day' => $day, 'exchange' => $entity->reference(), 'currency' => $this->currency($state), 'securities' => $quotes], ['visibility' => 'partners']);
        });
    }
}
