<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use Brick\Math\BigDecimal;
use MuLink\Bank\Account;
use MuLink\Bank\Num;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Steuern, Zölle und Sanktionen.
 *
 * Steuern und Zölle entstehen als Abgabe (`wisim_levy`). Mit Konten zieht der Staat sie sofort ein, sonst steht die
 * Abgabe offen in der Liste, bis jemand sie bucht oder erlässt.
 */
final class Customs
{
    public const KINDS = ['vat' => 'Umsatzsteuer', 'import' => 'Einfuhrzoll', 'import_vat' => 'Einfuhrumsatzsteuer', 'export' => 'Ausfuhrzoll'];

    /** Arten, für die es Sätze gibt. Die Einfuhrumsatzsteuer folgt der Umsatzsteuer. */
    public const RATES = ['vat' => 'Umsatzsteuer', 'import' => 'Einfuhrzoll', 'export' => 'Ausfuhrzoll'];

    public const STATUS = ['open' => ['Offen', 'warning'], 'paid' => ['Bezahlt', 'success'], 'waived' => ['Erlassen', 'neutral']];

    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    // Sätze

    /** @return list<array<string, mixed>> */
    public function rules(State $state, ?string $kind = null): array
    {
        return $this->node->db->all('SELECT * FROM {wisim_tax_rule} WHERE state_id = ?' . ($kind === null ? '' : ' AND kind = ?') . ' ORDER BY kind, category, partner_id', $kind === null ? [$state->id] : [$state->id, $kind]);
    }

    /**
     * Setzt einen Satz. Für dieselbe Art, Warengruppe und denselben Partner gibt es immer nur einen.
     *
     * @param string $category leer oder `*`: alle Warengruppen
     * @param string $partnerId leer: alle Staaten
     * @param string $treatyId Vorgang `treaty`: Der Satz gilt nur, solange dieser Vertrag in Kraft ist
     */
    public function setRule(State $state, string $kind, string $category, string $partnerId, string $rate, string $treatyId = '', string $note = ''): void
    {
        if (!isset(self::RATES[$kind])) {
            throw new UserError('Diese Abgabe gibt es nicht.', 'kind');
        }
        if (Num::of($rate)->isNegative() || Num::of($rate)->isGreaterThan($kind === 'vat' ? 100 : 1000) || Num::scale($rate) > 4) {
            throw new UserError('Dieser Satz ist nicht möglich. Gib ihn in Prozent an, mit höchstens vier Nachkommastellen.', 'rate');
        }
        if ($kind === 'vat' && $partnerId !== '') {
            throw new UserError('Die Umsatzsteuer gilt für Verkäufe im eigenen Staat. Wähle hier keinen Partner aus.', 'partner');
        }
        if ($treatyId !== '') {
            $treaty = $this->node->cases()->find($state, $treatyId);
            if ($treaty === null || $treaty->type() !== 'treaty') {
                throw new UserError('Dieser Vertrag ist nicht bekannt.', 'treaty');
            }
            if ($partnerId === '' || !\in_array($partnerId, $treaty->states(), true)) {
                throw new UserError('Der Vertrag muss mit dem gewählten Partnerstaat geschlossen sein.', 'treaty');
            }
        }
        $key = ['state_id' => $state->id, 'kind' => $kind, 'category' => $category === '' ? '*' : $category, 'partner_id' => $partnerId];
        $row = ['rate' => Num::plain($rate), 'treaty_id' => $treatyId ?: null, 'note' => \mb_substr($note, 0, 250), 'created_at' => $this->node->clock->now()];
        if (!$this->node->db->insertIfMissing('wisim_tax_rule', $key + $row + ['id' => Codec::uuid()])) {
            $this->node->db->update('wisim_tax_rule', $row, $key);
        }
    }

    public function removeRule(State $state, string $id): void
    {
        $this->node->db->delete('wisim_tax_rule', ['state_id' => $state->id, 'id' => $id]);
    }

    /** Verträge mit einem Partner, die gerade gelten. @return array<string, string> Vorgang → Titel */
    public function treaties(State $state): array
    {
        $options = [];
        foreach ($this->node->cases()->list($state, ['type' => 'treaty', 'status' => 'in_force'], 200) as $case) {
            $options[$case->id] = $case->title;
        }

        return $options;
    }

    public function applies(State $state, array $rule): bool
    {
        return $rule['treaty_id'] === null || $this->node->cases()->find($state, $rule['treaty_id'])?->status === 'in_force';
    }

    /** Satz in Prozent. Es gilt die genaueste Regel: Partner und Gruppe, Partner, Gruppe, alle. */
    public function rate(State $state, string $kind, string $category, string $partnerId = ''): string
    {
        if (!$this->wisim->depth()->has($state, 'taxes')) {
            return '0';
        }
        $rules = [];
        foreach ($this->rules($state, $kind) as $rule) {
            $rules[$rule['partner_id'] . '|' . $rule['category']] = $rule;
        }
        $candidates = $partnerId === '' ? [] : ["{$partnerId}|{$category}", "{$partnerId}|*"];
        foreach ([...$candidates, "|{$category}", '|*'] as $key) {
            if (isset($rules[$key]) && $this->applies($state, $rules[$key])) {
                return $rules[$key]['rate'];
            }
        }

        return '0';
    }

    /** Umsatzsteuer auf eine Rechnung. Ausfuhren sind frei, solange der Staat nichts anderes festlegt. */
    public function vatRate(State $state, string $category, string $buyerId): string
    {
        if (Entity::stateOf($buyerId) !== $state->id && !$this->wisim->depth()->setting($state, 'exportTax')) {
            return '0';
        }

        return $this->rate($state, 'vat', $category);
    }

    // Abgaben

    /**
     * Hält eine Abgabe fest und zieht sie nach Möglichkeit ein. Derselbe Schlüssel wirkt nur einmal.
     *
     * @param array{kind: string, payer: string, category?: string, partner?: string, base: string|BigDecimal, rate: string, asset: string, amount?: string|BigDecimal, case?: string|null, note?: string, at?: int} $levy
     *        amount: fester Betrag, sonst base mal rate
     */
    public function charge(State $state, string $key, array $levy): void
    {
        $currencies = $this->wisim->currencies();
        $amount = isset($levy['amount']) ? Num::of($levy['amount']) : Num::percent($levy['base'], $levy['rate'], $currencies->decimals($state, $levy['asset']));
        if (!$amount->isPositive()) {
            return;
        }
        $base = Num::plain($levy['base']);
        $asset = $levy['asset'];
        // Der Staat rechnet in seiner Hauptwährung ab, sofern es einen Kurs gibt.
        $main = $currencies->main($state);
        if ($main !== '' && $asset !== $main && ($converted = $currencies->convert($state, $amount, $asset, $main)) !== null) {
            $base = (string)$currencies->convert($state, $levy['base'], $asset, $main);
            $amount = Num::of($converted);
            $asset = $main;
        }
        $id = Codec::uuid();
        $new = $this->node->db->insertIfMissing('wisim_levy', [
            'state_id' => $state->id, 'id' => $id, 'levy_key' => $key, 'kind' => $levy['kind'], 'payer_id' => $levy['payer'], 'category' => $levy['category'] ?? '', 'partner_id' => $levy['partner'] ?? '',
            'base' => $base, 'rate' => $levy['rate'], 'amount' => Num::plain($amount), 'asset' => $asset, 'amount_main' => $currencies->inMain($state, $amount, $asset), 'status' => 'open', 'case_id' => $levy['case'] ?? null,
            'note' => \mb_substr($levy['note'] ?? '', 0, 250), 'at' => $levy['at'] ?? $this->node->clock->now(),
        ]);
        if ($new && $this->wisim->depth()->has($state, 'accounts')) {
            try {
                $this->collect($state, $id, '', $levy['at'] ?? null);
            } catch (UserError | ProtocolError) {
                // Ohne Konto oder Deckung bleibt die Abgabe offen und steht in der Liste.
            }
        }
    }

    /** @return array<string, mixed> */
    public function levy(State $state, string $id): array
    {
        return $this->node->db->one('SELECT * FROM {wisim_levy} WHERE state_id = ? AND id = ?', [$state->id, $id]) ?? throw UserError::notFound('Diese Abgabe');
    }

    /** @param array{status?: string, payers?: list<string>, case?: string, kind?: string} $filter @return list<array<string, mixed>> */
    public function levies(State $state, array $filter = [], int $limit = 50, int $offset = 0): array
    {
        [$where, $params] = $this->levyFilter($state, $filter);

        return $this->node->db->all("SELECT * FROM {wisim_levy} WHERE {$where} ORDER BY at DESC, id LIMIT {$limit} OFFSET {$offset}", $params);
    }

    /** @param array<string, mixed> $filter */
    public function countLevies(State $state, array $filter = []): int
    {
        [$where, $params] = $this->levyFilter($state, $filter);

        return (int)$this->node->db->value("SELECT COUNT(*) FROM {wisim_levy} WHERE {$where}", $params);
    }

    /** @param array<string, mixed> $filter @return array{string, list<mixed>} */
    private function levyFilter(State $state, array $filter): array
    {
        $where = ['state_id = ?'];
        $params = [$state->id];
        foreach (['status' => 'status', 'case' => 'case_id', 'kind' => 'kind'] as $key => $column) {
            if (($filter[$key] ?? '') !== '') {
                $where[] = "{$column} = ?";
                $params[] = $filter[$key];
            }
        }
        if (isset($filter['payers'])) {
            $where[] = $filter['payers'] === [] ? '1 = 0' : 'payer_id IN (' . \implode(',', \array_fill(0, \count($filter['payers']), '?')) . ')';
            \array_push($params, ...$filter['payers']);
        }

        return [\implode(' AND ', $where), $params];
    }

    /** Konto, auf dem Steuern eingehen. */
    public function treasury(State $state): ?Account
    {
        $chosen = (string)$this->wisim->depth()->setting($state, 'treasuryAccount');
        $account = $chosen === '' ? null : $this->wisim->ledger()->find($state, $chosen);

        return $account !== null && $account->status === 'active' ? $account : $this->wisim->ledger()->primary($state, $state->entityId());
    }

    /** Zieht eine offene Abgabe vom Konto des Pflichtigen ein. @param int|null $at Tag, zu dem die Einnahme zählt */
    public function collect(State $state, string $id, string $actor = '', ?int $at = null): void
    {
        $this->node->db->transaction(function () use ($state, $id, $actor, $at): void {
            $levy = $this->levy($state, $id);
            if ($levy['status'] !== 'open') {
                return;
            }
            $treasury = $this->treasury($state) ?? throw new UserError('Der Staat hat kein Konto für Steuern. Lege es in den Einstellungen der Wirtschaft fest.');
            $payer = $this->wisim->ledger()->primary($state, $levy['payer_id']) ?? throw new UserError($this->node->entities()->name($levy['payer_id']) . ' hat kein Girokonto. Buche die Abgabe von Hand als bezahlt.');
            $transaction = null;
            if ($payer->number !== $treasury->number) {
                $source = $levy['asset'];
                $lines = [];
                if (!$this->wisim->ledger()->covers($state, $payer->number, $source, $levy['amount']) && $payer->currency !== $source && $this->wisim->currencies()->rate($state, $payer->currency, $source) !== null) {
                    $lines = $this->wisim->currencies()->exchangeLines($state, $payer, $payer->currency, $this->wisim->currencies()->cost($state, $levy['amount'], $payer->currency, $source), $source, $levy['amount']);
                }
                $lines[] = ['account' => $payer->number, 'asset' => $source, 'amount' => Num::of($levy['amount'])->negated()];
                $lines[] = ['account' => $treasury->number, 'asset' => $source, 'amount' => $levy['amount']];
                $transaction = $this->wisim->ledger()->post($state, 'levy:' . $id, $lines, ['kind' => 'tax', 'text' => self::KINDS[$levy['kind']] . ($levy['note'] === '' ? '' : ': ' . $levy['note']), 'actor' => $actor, 'case' => $levy['case_id']])['id'];
            }
            $this->close($state, $id, 'paid', $transaction, $at);
        });
    }

    /** Ohne Buchung als bezahlt vermerken oder erlassen. */
    public function close(State $state, string $id, string $status, ?string $transactionId = null, ?int $at = null): void
    {
        if (!isset(self::STATUS[$status])) {
            throw new UserError('Dieser Stand ist nicht möglich.');
        }
        $this->node->db->update('wisim_levy', ['status' => $status, 'transaction_id' => $transactionId, 'closed_at' => $at ?? $this->node->clock->now()], ['state_id' => $state->id, 'id' => $id, 'status' => 'open']);
    }

    // Sanktionen

    /**
     * Verhängt eine Sanktion und gibt sie bekannt.
     *
     * @param array{kind: string, id?: string, name?: string, category?: string, reason: string, until?: int|null} $target
     *        kind: state, entity oder category
     */
    public function sanction(State $state, Actor $actor, array $target): string
    {
        $category = $target['category'] ?? '';
        $targetId = $target['id'] ?? '';
        if (\trim($target['reason']) === '') {
            throw new UserError('Bitte begründe die Sanktion. Die Begründung wird veröffentlicht.', 'reason');
        }
        if ($target['kind'] === 'category') {
            if ($category === '') {
                throw new UserError('Bitte wähle eine Warengruppe.', 'category');
            }
            $targetId = '';
        } elseif ($target['kind'] === 'state' ? !\preg_match('/^mn_[a-z2-7]{32}$/D', $targetId) : !Entity::isId($targetId)) {
            throw new UserError('Bitte wähle, gegen wen sich die Sanktion richtet.', 'target');
        }
        if ($targetId === $state->id || $targetId === $state->entityId()) {
            throw new UserError('Den eigenen Staat kannst du nicht sperren.', 'target');
        }
        $until = $target['until'] ?? null;
        if ($until !== null && $until <= $this->node->clock->now()) {
            throw new UserError('Das Ende muss in der Zukunft liegen.', 'until');
        }

        return $this->node->db->transaction(function () use ($state, $actor, $target, $category, $targetId, $until): string {
            $id = Codec::uuid();
            $name = $target['name'] ?? ($target['kind'] === 'state' ? $this->node->discovery()->name($targetId) : ($targetId === '' ? '' : $this->node->entities()->name($targetId)));
            $this->node->db->insert('wisim_sanction', [
                'state_id' => $state->id, 'id' => $id, 'target_kind' => $target['kind'], 'target_id' => $targetId, 'target_name' => \mb_substr($name, 0, 200), 'category' => $category, 'reason' => \mb_substr(\trim($target['reason']), 0, 3000), 'actor' => $actor->label,
                'since' => $this->node->clock->now(), 'until' => $until,
            ]);
            $this->announce($state, $actor, $id);

            return $id;
        });
    }

    public function endSanction(State $state, Actor $actor, string $id): void
    {
        $this->node->db->transaction(function () use ($state, $actor, $id): void {
            if ($this->node->db->update('wisim_sanction', ['ended_at' => $this->node->clock->now()], ['state_id' => $state->id, 'id' => $id, 'ended_at' => null]) > 0) {
                $this->announce($state, $actor, $id);
            }
        });
    }

    /** Ereignis `trade.sanction`. */
    private function announce(State $state, Actor $actor, string $id): void
    {
        $s = $this->node->db->one('SELECT * FROM {wisim_sanction} WHERE state_id = ? AND id = ?', [$state->id, $id]);
        $what = $this->describe($state, $s);
        $ended = $s['ended_at'] !== null;
        $target = ['kind' => $s['target_kind']] + ($s['target_id'] === '' ? [] : ['id' => $s['target_id'], 'name' => $s['target_name']]);
        $event = $this->node->events()->publish($state, Actor::system($actor->label), $this->node->entities()->local($state->entityId()), 'trade.sanction', ($ended ? 'Sanktion aufgehoben: ' : 'Sanktion: ') . $what, \mb_substr($s['reason'], 0, 2000), \array_filter([
            'sanction' => $id, 'status' => $ended ? 'ended' : 'active', 'target' => $target, 'category' => $s['category'], 'reason' => $s['reason'], 'since' => $this->node->clock->iso((int)$s['since']),
            'until' => $s['until'] === null ? '' : $this->node->clock->iso((int)$s['until']),
        ], static fn (mixed $v): bool => $v !== ''), $s['event_id'] === null ? [] : ['replaces' => $s['event_id']]);
        $this->node->db->update('wisim_sanction', ['event_id' => $event], ['state_id' => $state->id, 'id' => $id]);
        if ($s['target_id'] !== '') {
            $this->wisim->soon($state, 'sanction-letter', ['id' => $id, 'ended' => $ended]);
        }
    }

    /**
     * Schreibt dem Betroffenen. Das Ereignis erreicht nur, wer das Thema abonniert hat.
     *
     * @param array<string, mixed> $payload
     */
    public function letterSoon(State $state, array $payload): void
    {
        $s = $this->node->db->one('SELECT * FROM {wisim_sanction} WHERE state_id = ? AND id = ?', [$state->id, $payload['id']]);
        if ($s === null) {
            return;
        }
        $target = $s['target_kind'] === 'state' ? $s['target_id'] . '.state' : $s['target_id'];
        $home = Entity::stateOf($target);
        if ($home === $state->id ? !$this->node->areas()->readsMail($state, $target) : $this->node->areas()->isOff($state, 'mail')) {
            return;
        }
        if ($home !== $state->id && (!$this->node->peers()->isConnected($state, $home) || !$this->node->peers()->offers($home, 'mail'))) {
            return;
        }
        $what = $this->describe($state, $s);
        if ($payload['ended']) {
            $subject = 'Sanktion aufgehoben: ' . $what;
            $text = "{$state->name} hat die Sanktion ({$what}) aufgehoben. Neue Geschäfte sind wieder möglich.";
        } else {
            $subject = 'Sanktion: ' . $what;
            $until = $s['until'] === null ? 'bis auf Weiteres' : 'bis einschließlich ' . (new \DateTimeImmutable($this->wisim->depth()->day((int)$s['until'] - 1)))->format('d.m.Y');
            $text = "{$state->name} hat eine Sanktion verhängt ({$what}). Sie gilt {$until}.\n\nBegründung: {$s['reason']}\n\nNeue Bestellungen und Zahlungen sind gesperrt. Laufende Bestellungen werden zu Ende geführt.";
        }
        $this->node->mailbox()->send($state, Actor::system($s['actor']), $this->node->entities()->local($state->entityId()), [$this->node->entities()->resolve($target)], \mb_substr($subject, 0, 200), $text, [], null, WiSim::stepId("sanction:{$s['id']}:" . ($payload['ended'] ? 'ended' : 'active')));
    }

    /** @param array<string, mixed> $sanction */
    public function describe(State $state, array $sanction): string
    {
        $category = $sanction['category'] === '' ? '' : $this->wisim->goods()->categoryTitle($state, $sanction['category']);
        if ($sanction['target_id'] === '') {
            return $category;
        }

        return $sanction['target_name'] . ($category === '' ? '' : ", nur {$category}");
    }

    /** @return list<array<string, mixed>> */
    public function sanctions(State $state, bool $onlyActive = true): array
    {
        $rows = $this->node->db->all('SELECT * FROM {wisim_sanction} WHERE state_id = ? ORDER BY since DESC, id', [$state->id]);

        return $onlyActive ? \array_values(\array_filter($rows, $this->isActive(...))) : $rows;
    }

    /** @param array<string, mixed> $sanction */
    public function isActive(array $sanction): bool
    {
        return $sanction['ended_at'] === null && ($sanction['until'] === null || (int)$sanction['until'] > $this->node->clock->now());
    }

    /**
     * Prüft Sanktionen vor einer neuen Bestellung oder Zahlung.
     *
     * @param list<array{id: string, state: string, name?: string}> $parties
     * @param list<array<string, mixed>> $items Positionen mit `category`
     * @param bool $protocol als ProtocolError, etwa in einer Prüfung für die Gegenseite
     */
    public function assertAllowed(State $state, array $parties, array $items = [], bool $protocol = false): void
    {
        $categories = \array_map(static fn (array $i): string => (string)($i['category'] ?? '') ?: 'other', $items);
        foreach ($this->sanctions($state) as $s) {
            if ($s['category'] !== '' && !\in_array($s['category'], $categories, true)) {
                continue;
            }
            foreach ($s['target_id'] === '' ? [['id' => '', 'state' => '']] : $parties as $party) {
                if ($s['target_id'] === '' || $s['target_id'] === ($s['target_kind'] === 'state' ? $party['state'] : $party['id'])) {
                    $text = "{$state->name} hat eine Sanktion verhängt ({$this->describe($state, $s)}). Neue Geschäfte sind deshalb gesperrt.";
                    throw $protocol ? new ProtocolError('rejected_by_policy', $text) : new UserError($text);
                }
            }
        }
    }
}
