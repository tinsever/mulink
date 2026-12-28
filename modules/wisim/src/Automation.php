<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Regeln, nach denen Unternehmen selbst handeln, und der tägliche Lauf.
 *
 * Jede Regel hat eine Grenze: Höchstwert, zugelassene Staaten, vorhandene Ware. Was darüber hinausgeht, bleibt liegen
 * und wartet auf eine Person.
 */
final class Automation
{
    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    public function register(): void
    {
        $this->node->cases()->effect('trade.order', $this->orderChanged(...));
        $this->node->cases()->effect('trade.invoice', $this->invoiceChanged(...));
        $this->wisim->task('auto-order', $this->order(...));
        $this->wisim->task('auto-invoice', $this->invoice(...));
        $this->wisim->task('company-sweep', fn (State $s, array $p) => $this->sweep($s, $p['company']));
    }

    // Auslöser

    /** @param array<string, mixed> $entry */
    private function orderChanged(State $state, CaseFile $case, array $entry): void
    {
        foreach (['seller', 'buyer'] as $role) {
            if ($case->party($role)['state'] === $state->id && $this->wisim->companies()->activePolicy($state, $case->partyId($role)) !== null) {
                $this->wisim->soon($state, 'auto-order', ['case' => $case->id, 'role' => $role, 'seq' => $entry['seq']]);
            }
        }
    }

    /** @param array<string, mixed> $entry */
    private function invoiceChanged(State $state, CaseFile $case, array $entry): void
    {
        foreach (['issuer', 'recipient'] as $role) {
            if ($case->party($role)['state'] === $state->id && $this->wisim->companies()->activePolicy($state, $case->partyId($role)) !== null) {
                $this->wisim->soon($state, 'auto-invoice', ['case' => $case->id, 'role' => $role, 'seq' => $entry['seq']]);
            }
        }
        // Die bezahlte Rechnung gibt den Versand frei.
        $order = $entry['action'] === 'confirmPayment' ? $this->wisim->invoices()->orderOf($state, $case) : null;
        if ($order !== null && $order->party('seller')['state'] === $state->id && $this->wisim->companies()->activePolicy($state, $order->partyId('seller')) !== null) {
            $this->wisim->soon($state, 'auto-order', ['case' => $order->id, 'role' => 'seller', 'seq' => $order->headSeq, 'paid' => $case->id]);
        }
    }

    private static function actor(array $company): Actor
    {
        return Actor::system('Automatik ' . $company['name']);
    }

    // Bestellungen

    /** @param array<string, mixed> $p @return bool false: später noch einmal */
    private function order(State $state, array $p): bool
    {
        $case = $this->node->cases()->find($state, $p['case']);
        if ($case === null || $case->final || $case->frozen !== null) {
            return true;
        }
        if ($case->pending !== null) {
            return false;
        }
        $company = $this->wisim->companies()->find($state, $case->partyId($p['role']));
        $policy = $this->wisim->companies()->activePolicy($state, $case->partyId($p['role']));
        if ($company === null || $policy === null) {
            return true;
        }
        if ($p['role'] === 'buyer') {
            if ($policy['receive'] && $case->status === 'in_delivery') {
                $this->receive($state, $case, $company);
            }

            return true;
        }
        if ($case->status === 'submitted' && $policy['acceptOrders']) {
            $this->review($state, $case, $company, $policy);
            $case = $this->node->cases()->get($state, $case->id);
        }
        if (\in_array($case->status, ['confirmed', 'in_delivery'], true)) {
            if ($policy['invoice'] && $this->wisim->trade()->invoicesOf($state, $case) === [] && $this->wisim->invoices()->draft($state, $case) !== []) {
                $this->wisim->invoices()->issue($state, self::actor($company), $case, ['step' => WiSim::stepId('invoice:' . $case->id)]);
            }
            $this->ship($state, $this->node->cases()->get($state, $case->id), $company, $policy);
        }

        return true;
    }

    /**
     * Nimmt eine Bestellung an, wenn sie zu den eigenen Angeboten und Grenzen passt.
     *
     * @param array<string, mixed> $company
     * @param array<string, mixed> $policy
     */
    private function review(State $state, CaseFile $case, array $company, array $policy): void
    {
        if ($this->obstacle($state, $case, $policy) === null) {
            $days = 0;
            foreach ($case->value('items') as $item) {
                $days = \max($days, (int)($this->offerFor($state, $case, $item)['delivery_days'] ?? 0));
            }
            $this->node->cases()->act($state, $case->id, self::actor($company), $case->partyId('seller'), 'confirm', $days === 0 ? [] : ['deliveryDate' => Depth::addDays($this->wisim->depth()->day($this->node->clock->now()), $days)], WiSim::stepId('confirm:' . $case->id));

            return;
        }
        // Fehlt nur der Preis, macht die Automatik ein Angebot zu den Preisen der eigenen Liste.
        $items = [];
        foreach ($case->value('items') as $item) {
            $offer = $this->offerFor($state, $case, $item);
            if ($offer === null || (isset($item['unitPrice']) && Money::asset($item['unitPrice']) !== $offer['asset'])) {
                return;
            }
            $items[] = ['unitPrice' => Money::of($offer['asset'], $offer['price'])] + $item;
        }
        if (Trade::total($case->value('items'), 2) === null) {
            $this->node->cases()->act($state, $case->id, self::actor($company), $case->partyId('seller'), 'quote', ['items' => $items, 'validUntil' => Depth::addDays($this->wisim->depth()->day($this->node->clock->now()), 14)], WiSim::stepId('quote:' . $case->id));
        }
    }

    /** @param array<string, mixed> $item @return array<string, mixed>|null eigenes aktives Angebot zu einer Position */
    private function offerFor(State $state, CaseFile $case, array $item): ?array
    {
        $good = $this->wisim->trade()->catalogued($state, $item, $case->partyId('seller'));
        foreach ($good === null ? [] : $this->wisim->market()->offers($state, ['sellers' => [$case->partyId('seller')], 'active' => true]) as $offer) {
            // Entscheidend ist die Ware, die das Lager verlassen würde.
            if ($offer['good_id'] === $good['id'] && ($item['offer'] ?? $offer['id']) === $offer['id']) {
                return $offer;
            }
        }

        return null;
    }

    /**
     * Warum die Automatik eine Bestellung nicht selbst annimmt.
     *
     * @param array<string, mixed> $policy
     * @return string|null null: Sie nimmt sie an
     */
    public function obstacle(State $state, CaseFile $case, array $policy): ?string
    {
        $buyer = $case->party('buyer');
        if ($policy['acceptPartners'] !== [] && !\in_array($buyer['state'], $policy['acceptPartners'], true)) {
            return "{$this->node->discovery()->name($buyer['state'])} steht nicht auf der Liste der zugelassenen Staaten.";
        }
        $total = Trade::total($case->value('items'), $case->value('decimals', 2));
        if ($total === null) {
            return 'Es fehlt ein Preis.';
        }
        $value = $this->wisim->currencies()->inMain($state, $total['amount'], Money::asset($total));
        if ($value === null) {
            return "Für {$total['currency']} gibt es keinen Kurs. Deshalb lässt sich der Höchstwert nicht prüfen.";
        }
        if (Num::of($value)->isGreaterThan(Num::of($policy['acceptMax']))) {
            return 'Der Wert liegt über der Grenze für automatische Annahme.';
        }
        $needed = [];
        foreach ($case->value('items') as $i => $item) {
            $offer = $this->offerFor($state, $case, $item);
            $position = 'Position ' . ($i + 1);
            if ($offer === null) {
                return "{$position} passt zu keinem eigenen Angebot.";
            }
            if (Money::asset($item['unitPrice']) !== $offer['asset'] || Num::of($item['unitPrice']['amount'])->isLessThan(Num::of($offer['price'])) || $item['unit'] !== $offer['unit']) {
                return "{$position} weicht in Preis oder Einheit vom Angebot ab.";
            }
            if (Num::of($item['quantity'])->isLessThan(Num::of($offer['min_quantity']))) {
                return "{$position} liegt unter der Mindestmenge.";
            }
            $needed[$offer['id']] = Num::of($needed[$offer['id']] ?? '0')->plus(Num::of($item['quantity']));
            $available = $this->wisim->market()->available($state, $offer);
            if ($policy['requireStock'] && $available !== null && $needed[$offer['id']]->isGreaterThan(Num::of($available))) {
                return "{$position}: Es ist nicht genug Ware da.";
            }
        }

        return null;
    }

    /** @param array<string, mixed> $company @param array<string, mixed> $policy */
    private function ship(State $state, CaseFile $case, array $company, array $policy): void
    {
        if ($policy['shipWhen'] === 'manual' || ($policy['shipWhen'] === 'paid' && !$this->isPaid($state, $case))) {
            return;
        }
        $lines = $this->wisim->trade()->lines($state, $case);
        $stock = $this->wisim->depth()->has($state, 'stock');
        if ($stock) {
            // Seit der Bestätigung kann neue Ware dazugekommen sein.
            $this->node->db->transaction(fn () => $this->wisim->trade()->reserve($state, $case));
        }
        $shipped = [];
        $complete = true;
        $left = [];
        foreach ($lines as $position => $line) {
            $quantity = Num::of($line['open']);
            if ($quantity->isZero()) {
                continue;
            }
            if ($stock && !$this->wisim->trade()->isService($state, $case, $line['item'])) {
                $good = $this->wisim->trade()->good($state, $case, $position);
                $left[$good] ??= Num::of($this->wisim->stock()->reserved($state, $case->id, $case->partyId('seller'), $good));
                $ready = Num::min($quantity, $left[$good]);
                $left[$good] = $left[$good]->minus($ready);
                $complete = $complete && $ready->isEqualTo($quantity);
                $quantity = $ready;
            }
            if ($quantity->isPositive()) {
                $shipped[] = ['position' => $position, 'quantity' => Num::plain($quantity)];
            }
        }
        if ($shipped === [] || (!$complete && $case->value('partialDelivery', true) === false)) {
            return;
        }
        $this->node->cases()->act($state, $case->id, self::actor($company), $case->partyId('seller'), 'ship', ['shipped' => $shipped], WiSim::stepId("ship:{$case->id}:{$case->headSeq}"));
    }

    private function isPaid(State $state, CaseFile $case): bool
    {
        $invoices = \array_filter($this->wisim->trade()->invoicesOf($state, $case), static fn (CaseFile $i): bool => $i->status !== 'cancelled');

        return $invoices !== [] && \array_filter($invoices, static fn (CaseFile $i): bool => $i->status !== 'paid') === [] && $this->wisim->invoices()->draft($state, $case) === [];
    }

    /** @param array<string, mixed> $company */
    private function receive(State $state, CaseFile $case, array $company): void
    {
        foreach ($this->wisim->trade()->deliveries($state, $case) as $note => $delivery) {
            if ($delivery['received'] === null) {
                $this->node->cases()->act($state, $case->id, self::actor($company), $case->partyId('buyer'), 'receive', ['deliveryNote' => (string)$note], WiSim::stepId("receive:{$case->id}:{$note}"));

                // Weitere Lieferungen folgen, sobald dieser Eingang im Protokoll steht.
                return;
            }
        }
    }

    // Rechnungen

    /** @param array<string, mixed> $p */
    private function invoice(State $state, array $p): bool
    {
        $case = $this->node->cases()->find($state, $p['case']);
        if ($case === null || $case->final || $case->frozen !== null) {
            return true;
        }
        if ($case->pending !== null) {
            return false;
        }
        $company = $this->wisim->companies()->find($state, $case->partyId($p['role']));
        $policy = $this->wisim->companies()->activePolicy($state, $case->partyId($p['role']));
        if ($company === null || $policy === null) {
            return true;
        }
        $total = $case->value('total');
        $value = $this->wisim->currencies()->inMain($state, $total['amount'], Money::asset($total));
        if ($p['role'] === 'issuer') {
            // Wer überweisen kann, bekommt für eine bloße Meldung keine Ware. Er soll überweisen.
            if ($case->status === 'reported' && $policy['acceptReports'] && $case->value('payment') === null && $this->wisim->invoices()->expectsTransfer($state, $case) && $this->wisim->invoices()->matching($state, $case, $case->value('paidAmount')) === null) {
                $this->node->cases()->act($state, $case->id, self::actor($company), $case->partyId('issuer'), 'rejectPayment', ['reason' => "Auf dem Konto {$case->value('payeeAccount')} ist nichts eingegangen. Bitte überweise den Betrag dorthin."], WiSim::stepId("reject-report:{$case->id}:{$case->headSeq}"));

                return true;
            }
            // Eine Meldung ohne Überweisung glaubt die Automatik nur bis zum Höchstwert.
            if ($case->status === 'reported' && $policy['acceptReports'] && $case->value('payment') === null && $value !== null && !Num::of($value)->isGreaterThan(Num::of($policy['acceptReportsMax']))) {
                $paid = $case->value('paidAmount');
                $short = Num::of($paid['amount'])->isLessThan(Num::of($this->wisim->invoices()->outstanding($state, $case)['amount']));
                $this->node->cases()->act($state, $case->id, self::actor($company), $case->partyId('issuer'), $short ? 'confirmPartial' : 'confirmPayment', ['receivedAmount' => $paid], WiSim::stepId("accept-report:{$case->id}:{$case->headSeq}"));
            }

            return true;
        }
        $order = $this->wisim->invoices()->orderOf($state, $case);
        if (
            $case->status !== 'issued' || !$policy['pay'] || $value === null || Num::of($value)->isGreaterThan(Num::of($policy['payMax'])) || $order === null || !\in_array($order->status, ['confirmed', 'in_delivery', 'completed'], true)
            || $this->wisim->invoices()->problems($state, $case) !== [] || $this->wisim->invoices()->taxDoubt($state, $case) !== null || !$this->wisim->depth()->has($state, 'accounts') || $this->wisim->invoices()->unconfirmed($state, $case) !== []
        ) {
            return true;
        }
        $account = $this->wisim->ledger()->primary($state, $case->partyId('recipient'));
        if ($account !== null && $this->wisim->invoices()->nextTry($state, $case) <= $this->node->clock->now()) {
            $this->wisim->invoices()->pay($state, self::actor($company), $case->id, $account->number, ['step' => WiSim::stepId("pay:{$case->id}:{$case->headSeq}")]);
        }

        return true;
    }

    // Regelmäßiger Durchgang

    /** Geht offene Vorgänge und Nachbestellungen der Unternehmen durch. */
    public function sweep(State $state, ?string $companyId = null): void
    {
        if (!$this->wisim->depth()->has($state, 'automation')) {
            return;
        }
        foreach ($this->wisim->companies()->all($state) as $company) {
            if ($companyId !== null && $company['entity_id'] !== $companyId) {
                continue;
            }
            foreach (['trade.order' => ['seller', 'buyer'], 'trade.invoice' => ['issuer', 'recipient']] as $type => $roles) {
                foreach ($roles as $role) {
                    foreach ($this->node->cases()->each($state, ['type' => $type, 'open' => true, 'entities' => [$company['entity_id']], 'role' => $role]) as $case) {
                        $this->attempt(fn () => $type === 'trade.order' ? $this->order($state, ['case' => $case->id, 'role' => $role]) : $this->invoice($state, ['case' => $case->id, 'role' => $role]));
                    }
                }
            }
        }
        foreach ($this->reorders($state, $companyId === null ? null : [$companyId], true) as $rule) {
            $this->reorder($state, $rule);
        }
    }

    private function attempt(callable $work): bool
    {
        try {
            $work();

            return true;
        } catch (UserError | ProtocolError) {
            // Eine Regel, die gerade nicht greift, ist kein Fehler des Programms. Der nächste Durchgang versucht es neu.
            return false;
        }
    }

    // Nachbestellen

    /** @param list<string>|null $companies @return list<array<string, mixed>> */
    public function reorders(State $state, ?array $companies = null, bool $onlyActive = false): array
    {
        if ($companies === []) {
            return [];
        }

        return $this->node->db->all(
            'SELECT r.*, g.name, g.unit, g.code, g.origin FROM {wisim_reorder} r JOIN {wisim_good} g ON g.state_id = r.state_id AND g.id = r.good_id WHERE r.state_id = ?' . ($onlyActive ? ' AND r.active = 1' : '')
                . ($companies === null ? '' : ' AND r.company_id IN (' . \implode(',', \array_fill(0, \count($companies), '?')) . ')') . ' ORDER BY g.name, r.id',
            [$state->id, ...($companies ?? [])]
        );
    }

    /**
     * Regel: Fällt der Bestand unter die Grenze, bestellt das Unternehmen die feste Menge beim genannten Verkäufer.
     *
     * @param array<string, mixed> $listed Angebot aus `Market::listing()`
     */
    public function saveReorder(State $state, string $companyId, array $listed, string $minStock, string $quantity, string $priceMax): string
    {
        if ($listed['service']) {
            throw new UserError('Dienste haben keinen Bestand und lassen sich nicht nachbestellen.', 'offer');
        }
        if ($listed['seller'] === $companyId) {
            throw new UserError('Bitte wähle das Angebot eines anderen Verkäufers.', 'offer');
        }
        if (Num::of($minStock)->isNegative() || !Num::of($quantity)->isPositive() || Num::of($quantity)->isLessThan(Num::of($listed['minQuantity']))) {
            throw new UserError('Bitte prüfe die Mengen. Die Mindestmenge des Angebots beträgt ' . \str_replace('.', ',', $listed['minQuantity']) . '.', 'quantity');
        }
        if (Num::of($priceMax)->isLessThan(Num::of($listed['unitPrice']['amount']))) {
            throw new UserError('Der Höchstpreis liegt unter dem heutigen Preis.', 'priceMax');
        }
        $good = $this->wisim->goods()->fromItem($state, $listed, $listed['state']);
        $id = Codec::uuid();
        $this->node->db->insert('wisim_reorder', [
            'state_id' => $state->id, 'id' => $id, 'company_id' => $companyId, 'good_id' => $good, 'seller_id' => $listed['seller'], 'seller_name' => \mb_substr($listed['sellerName'], 0, 200), 'min_stock' => Num::plain($minStock), 'quantity' => Num::plain($quantity),
            'price_max' => Num::plain($priceMax), 'asset' => Money::asset($listed['unitPrice']), 'active' => true,
        ]);

        return $id;
    }

    public function removeReorder(State $state, string $companyId, string $id): void
    {
        $this->node->db->delete('wisim_reorder', ['state_id' => $state->id, 'id' => $id, 'company_id' => $companyId]);
    }

    /** @param array<string, mixed> $rule */
    private function reorder(State $state, array $rule): void
    {
        $last = $rule['last_case'] === null ? null : $this->node->cases()->find($state, $rule['last_case']);
        if (!$this->wisim->depth()->has($state, 'stock') || ($last !== null && !$last->final) || Num::of($this->wisim->stock()->level($state, $rule['company_id'], $rule['good_id'])['available'])->isGreaterThanOrEqualTo(Num::of($rule['min_stock']))) {
            return;
        }
        // Nach einer Ablehnung wartet die Regel eine Stunde.
        if ((int)$rule['last_at'] > $this->node->clock->now() - 3600 && $last?->status !== 'completed') {
            return;
        }
        $set = ['last_at' => $this->node->clock->now(), 'last_error' => null];
        try {
            $offer = null;
            foreach ($this->wisim->market()->listing($state, ['seller' => $rule['seller_id']]) as $listed) {
                if ($listed['product'] === $rule['code'] && $listed['origin'] === $rule['origin']) {
                    $offer = $listed;
                }
            }
            if ($offer === null) {
                throw new UserError('Der Verkäufer bietet diese Ware gerade nicht an.');
            }
            if (Money::asset($offer['unitPrice']) !== $rule['asset'] || Num::of($offer['unitPrice']['amount'])->isGreaterThan(Num::of($rule['price_max']))) {
                throw new UserError('Der Preis liegt über deinem Höchstpreis.');
            }
            $company = $this->wisim->companies()->find($state, $rule['company_id']);
            if ($company === null || $company['dissolved_at'] !== null) {
                return;
            }
            $set['last_case'] = $this->wisim->market()->order($state, self::actor($company), $rule['company_id'], $offer, $rule['quantity'], ['step' => WiSim::stepId("reorder:{$rule['id']}:" . ($rule['last_at'] ?? 0))])->id;
        } catch (UserError | ProtocolError $e) {
            $set['last_error'] = $e->getMessage();
        }
        $this->node->db->update('wisim_reorder', $set, ['state_id' => $state->id, 'id' => $rule['id']]);
    }

    // Tageslauf

    /** Wird im Hintergrund etwa einmal je Minute aufgerufen. Versäumte Tage holt der Lauf der Reihe nach nach. */
    public function tick(State $state): void
    {
        $depth = $this->wisim->depth();
        $today = $depth->day($this->node->clock->now());
        $yesterday = Depth::addDays($today, -1);
        $limit = Depth::addDays($today, -\max(1, (int)$depth->setting($state, 'catchUpDays')));
        for ($i = 0; $i < 400; $i++) {
            $done = $this->lastDay($state);
            if ($done === null) {
                // Der erste Lauf beginnt mit dem heutigen Tag, davor gab es nichts nachzuholen.
                $this->node->db->insertIfMissing('wisim_counter', ['state_id' => $state->id, 'name' => 'day', 'value' => (int)\str_replace('-', '', $yesterday)]);
                break;
            }
            $next = \max(Depth::addDays($done, 1), $limit);
            if ($next > $yesterday) {
                break;
            }
            $this->node->db->transaction(function () use ($state, $done, $next): void {
                $this->node->db->lock("wisim:day:{$state->id}");
                if ($this->lastDay($state) === $done) {
                    $this->closeDay($state, $next);
                    $this->node->db->update('wisim_counter', ['value' => (int)\str_replace('-', '', $next)], ['state_id' => $state->id, 'name' => 'day']);
                }
            });
            $this->node->flush();
        }
        $this->wisim->production()->runUntil($state, $this->node->clock->now());
        $this->sweep($state);
    }

    /** Letzter abgeschlossener Tag. */
    public function lastDay(State $state): ?string
    {
        $value = $this->node->db->value("SELECT value FROM {wisim_counter} WHERE state_id = ? AND name = 'day'", [$state->id]);

        return $value === null ? null : \substr((string)$value, 0, 4) . '-' . \substr((string)$value, 4, 2) . '-' . \substr((string)$value, 6, 2);
    }

    private function closeDay(State $state, string $day): void
    {
        $depth = $this->wisim->depth();
        $this->wisim->production()->runUntil($state, $depth->dayStart(Depth::addDays($day, 1)) - 1);
        if ($depth->has($state, 'automation') && $depth->has($state, 'accounts')) {
            $this->attempt(fn () => $this->wisim->upkeep()->restock($state, $day));
            $this->attempt(fn () => $this->wisim->households()->shop($state, $day));
            $this->attempt(fn () => $this->wisim->households()->payServiceWages($state, $day));
            $this->attempt(fn () => $this->wisim->households()->payOut($state, $day));
            $this->attempt(fn () => $this->wisim->households()->spend($state, $day));
            $this->attempt(fn () => $this->wisim->upkeep()->grow($state, $day));
            $this->attempt(fn () => $this->wisim->upkeep()->stockForSales($state, $day));
            $this->attempt(fn () => $this->wisim->upkeep()->support($state, $day));
            $this->attempt(fn () => $this->wisim->upkeep()->import($state, $day));
        }
        if ($depth->has($state, 'accounts')) {
            $this->attempt(fn () => $this->wisim->currencies()->closeDay($state, $day));
        }
        $this->wisim->statistics()->compute($state, $day);
        $this->attempt(fn () => $this->wisim->statistics()->publish($state, $day));
        $this->wisim->market()->movePrices($state, $day);
    }
}
