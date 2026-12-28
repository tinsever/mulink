<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use Brick\Math\BigDecimal;
use MuLink\Bank\Account;
use MuLink\Bank\Num;
use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\UserError;

/**
 * Die Haushalte eines Staates als Ganzes: ein gemeinsames Konto, Bedarf je Einwohner und tägliche Einkäufe.
 *
 * Der Kreislauf: Unternehmen zahlen Löhne an die Haushalte, diese kaufen am heimischen Markt. Steuern fließen an den
 * Staat, der einen Teil wieder ausgibt. Gewinne gehen an die Eigentümer.
 */
final class Households
{
    /** Teurer als so viel mal ihr üblicher Preis kaufen die Haushalte eine Ware nicht. Üblich ist, was sie in so vielen Tagen bezahlt haben. */
    private const CEILING = 3;
    private const USUAL_DAYS = 30;

    /** Kostet der Bedarf eines Tages mehr als so viel mal ihr ganzes Geld, ist es ein Fantasiepreis und nicht bloß Armut. */
    private const MEANS = 10;

    /** @var array{}|array{string, array<string, BigDecimal>} übliche Preise eines Tages, für einen Durchlauf gemerkt */
    private array $usual = [];

    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    public function account(State $state): ?Account
    {
        $number = (string)$this->wisim->depth()->setting($state, 'householdAccount');
        $account = $number === '' ? null : $this->wisim->ledger()->find($state, $number);

        return $account !== null && $account->status === 'active' ? $account : null;
    }

    /** Richtet das Konto der Haushalte bei einer Bank ein. */
    public function setUp(State $state, string $bankId): Account
    {
        $known = $this->account($state);
        if ($known !== null) {
            return $known;
        }
        $main = $this->wisim->currencies()->main($state);
        if ($main === '' || $this->wisim->banks()->find($state, $bankId) === null) {
            throw new UserError('Lege zuerst eine Währung und eine Bank an.');
        }
        $account = $this->wisim->ledger()->open($state, $bankId, $state->entityId(), 'household', $main, ['title' => 'Haushalte']);
        $this->wisim->depth()->save($state, ['householdAccount' => $account->number]);

        return $account;
    }

    // Bedarf

    /** @return list<array<string, mixed>> */
    public function demands(State $state): array
    {
        return $this->node->db->all('SELECT * FROM {wisim_demand} WHERE state_id = ? ORDER BY sort, id', [$state->id]);
    }

    /** @param string $kind good oder category @param string $perCapita Menge je Einwohner und Tag @param string $priceMax Höchstpreis je Einheit in der Hauptwährung, leer: ein Vielfaches des üblichen Preises */
    public function saveDemand(State $state, string $kind, string $target, string $perCapita, string $priceMax = ''): void
    {
        if ($priceMax !== '' && !Num::of($priceMax)->isPositive()) {
            throw new UserError('Bitte gib einen Preis größer als null an oder lass das Feld leer.', 'priceMax');
        }
        $priceMax = $priceMax === '' ? null : Num::plain($priceMax);
        if ($kind === 'good' ? $this->wisim->goods()->find($state, $target) === null : !isset($this->wisim->goods()->categories($state)[$target])) {
            throw new UserError('Bitte wähle eine Ware oder eine Warengruppe.', 'target');
        }
        if (!Num::of($perCapita)->isPositive()) {
            throw new UserError('Bitte gib eine Menge größer als null an.', 'perCapita');
        }
        $known = $this->node->db->value('SELECT id FROM {wisim_demand} WHERE state_id = ? AND target_kind = ? AND target = ?', [$state->id, $kind, $target]);
        if ($known !== null) {
            $this->node->db->update('wisim_demand', ['per_capita' => Num::plain($perCapita), 'price_max' => $priceMax], ['state_id' => $state->id, 'id' => $known]);

            return;
        }
        $this->node->db->insert('wisim_demand', [
            'state_id' => $state->id, 'id' => Codec::uuid(), 'target_kind' => $kind, 'target' => $target, 'per_capita' => Num::plain($perCapita), 'price_max' => $priceMax, 'sort' => \count($this->demands($state)) + 1, 'last_need' => '0', 'last_bought' => '0', 'last_day' => '',
        ]);
    }

    public function removeDemand(State $state, string $id): void
    {
        $this->node->db->delete('wisim_demand', ['state_id' => $state->id, 'id' => $id]);
    }

    /**
     * Angebote in der Hauptwährung, die die Haushalte für einen Bedarf annehmen.
     *
     * Zu teuer ist, was über dem eingetragenen Höchstpreis liegt. Ohne diesen gilt ein Vielfaches des üblichen Preises, und
     * der Preis muss zum Geld je Einwohner passen. Sonst nähme ein einziges Kilo Brot allen zusammen das ganze Geld ab. In
     * einem Land aus `Nation` gilt für dessen Waren nur die Grenze dort.
     *
     * @param list<array<string, mixed>> $market aus `Market::offers()`
     * @param array<string, mixed> $demand
     * @param array<string, mixed>|null $good gesuchte Ware, null bei einer Warengruppe
     * @return list<array<string, mixed>>
     */
    public function accepted(State $state, array $market, array $demand, ?array $good): array
    {
        $main = $this->wisim->currencies()->main($state);
        $need = Num::of($demand['per_capita'])->multipliedBy((int)$this->wisim->depth()->setting($state, 'population'));
        $account = $this->account($state);
        $money = $account === null ? BigDecimal::zero() : Num::of($this->wisim->ledger()->balance($state, $account->number, $main)['available'] ?? '0');

        return \array_values(\array_filter($this->candidates($state, $market, $demand, $good), function (array $offer) use ($state, $demand, $need, $money): bool {
            $most = $demand['price_max'] ?? $this->wisim->nation()->ceiling($state, $offer['code']);
            $price = Num::of($offer['price']);
            if ($most !== null) {
                return !$price->isGreaterThan($most);
            }
            $usual = $this->usualPrices($state)[$offer['good_id']] ?? null;

            return ($usual === null || !$price->isGreaterThan($usual->multipliedBy(self::CEILING))) && !$price->multipliedBy($need)->isGreaterThan($money->multipliedBy(self::MEANS));
        }));
    }

    /** Alle Angebote in der Hauptwährung, die zu einem Bedarf passen. @param list<array<string, mixed>> $market @param array<string, mixed> $demand @param array<string, mixed>|null $good @return list<array<string, mixed>> */
    public function candidates(State $state, array $market, array $demand, ?array $good): array
    {
        $main = $this->wisim->currencies()->main($state);

        return $good !== null ? $this->wisim->upkeep()->suited($state, $market, $good) : \array_values(\array_filter($market, static fn (array $o): bool => $demand['target_kind'] === 'category' && $o['asset'] === $main && $o['category'] === $demand['target']));
    }

    /**
     * Durchschnitt dessen, was die Haushalte zuletzt je Ware bezahlt haben. Verkäufe zwischen Firmen zählen nicht, sonst
     * könnten zwei Firmen einen Fantasiepreis zum üblichen machen.
     *
     * @return array<string, BigDecimal> nach Ware
     */
    private function usualPrices(State $state): array
    {
        $since = Depth::addDays($this->wisim->depth()->day($this->node->clock->now()), -self::USUAL_DAYS);
        if (($this->usual[0] ?? '') !== $state->id . $since) {
            $sums = [];
            foreach ($this->node->db->all("SELECT good_id, quantity, net FROM {wisim_sale} WHERE state_id = ? AND day > ? AND kind = 'retail' AND asset = ?", [$state->id, $since, $this->wisim->currencies()->main($state)]) as $row) {
                $sums[$row['good_id']][0] = Num::of($sums[$row['good_id']][0] ?? '0')->plus(Num::of($row['quantity']));
                $sums[$row['good_id']][1] = Num::of($sums[$row['good_id']][1] ?? '0')->plus(Num::of($row['net']));
            }
            $this->usual = [$state->id . $since, \array_map(static fn (array $s): BigDecimal => Num::div($s[1], $s[0], 8), $sums)];
        }

        return $this->usual[1];
    }

    // Tageslauf

    /** Einkäufe eines Tages, in einer Transaktion. Zuerst kommt der wichtigste Bedarf, je Ware der günstigste Anbieter. */
    public function shop(State $state, string $day): void
    {
        $population = (int)$this->wisim->depth()->setting($state, 'population');
        $account = $this->account($state);
        $main = $this->wisim->currencies()->main($state);
        if ($population < 1 || $account === null || $main === '') {
            return;
        }
        $revenue = [];
        $this->usual = [];
        $market = $this->wisim->market()->offers($state, ['active' => true]);
        foreach ($this->demands($state) as $demand) {
            $need = Num::of($demand['per_capita'])->multipliedBy($population);
            $bought = BigDecimal::zero();
            $good = $demand['target_kind'] === 'good' ? $this->wisim->goods()->find($state, $demand['target']) : null;
            foreach ($this->wisim->market()->share($state, $this->accepted($state, $market, $demand, $good), $need) as [$offer, $part]) {
                $rate = $this->wisim->customs()->rate($state, 'vat', $offer['category']);
                [$quantity, $net, $tax] = $this->wisim->market()->sell($state, $account, $offer, $part, ['key' => "retail:{$day}:{$offer['id']}", 'kind' => 'retail', 'day' => $day, 'text' => 'Käufe der Haushalte am ' . Statistics::german($day), 'rate' => $rate]);
                $bought = $bought->plus($quantity);
                if ($tax->isPositive()) {
                    $group = $offer['seller_id'] . ':' . $offer['category'];
                    $revenue[$group] ??= ['seller' => $offer['seller_id'], 'category' => $offer['category'], 'rate' => $rate, 'net' => BigDecimal::zero(), 'tax' => BigDecimal::zero()];
                    $revenue[$group]['net'] = $revenue[$group]['net']->plus($net);
                    $revenue[$group]['tax'] = $revenue[$group]['tax']->plus($tax);
                }
            }
            $this->node->db->update('wisim_demand', ['last_need' => Num::plain($need), 'last_bought' => Num::plain($bought), 'last_day' => $day], ['state_id' => $state->id, 'id' => $demand['id']]);
        }
        foreach ($revenue as $key => $sale) {
            $this->wisim->customs()->charge($state, "retail:{$day}:{$key}", ['kind' => 'vat', 'payer' => $sale['seller'], 'category' => $sale['category'], 'base' => $sale['net'], 'rate' => $sale['rate'], 'amount' => $sale['tax'], 'asset' => $main, 'note' => 'Verkauf an Haushalte am ' . Statistics::german($day), 'at' => $this->wisim->depth()->dayStart(Depth::addDays($day, 1)) - 1]);
        }
    }

    /** Dienste entstehen nicht in einem Betrieb. Ihr Lohn ist ein Anteil vom Umsatz des Tages. */
    public function payServiceWages(State $state, string $day): void
    {
        $main = $this->wisim->currencies()->main($state);
        $household = $this->account($state);
        if ($main === '' || $household === null) {
            return;
        }
        $sales = [];
        foreach ($this->node->db->all('SELECT s.seller_id, s.net_main FROM {wisim_sale} s JOIN {wisim_good} g ON g.state_id = s.state_id AND g.id = s.good_id WHERE s.state_id = ? AND s.day = ? AND g.service = 1 AND s.net_main IS NOT NULL', [$state->id, $day]) as $row) {
            $sales[$row['seller_id']] = ($sales[$row['seller_id']] ?? BigDecimal::zero())->plus(Num::of($row['net_main']));
        }
        $decimals = $this->wisim->currencies()->decimals($state, $main);
        foreach ($sales as $companyId => $net) {
            $company = $this->wisim->companies()->find($state, $companyId);
            $account = $company === null ? null : $this->wisim->ledger()->primary($state, $companyId);
            if ($account === null) {
                continue;
            }
            $free = Num::max(Num::of($this->wisim->ledger()->balance($state, $account->number, $main)['available'] ?? '0'), BigDecimal::zero());
            $wage = Num::min(Num::percent($net, $company['policy']['serviceWages'], $decimals), Num::floor($free, $decimals));
            if ($wage->isPositive()) {
                $this->wisim->ledger()->transfer($state, "service-wage:{$day}:{$companyId}", $account->number, $household->number, $main, $wage, ['kind' => 'wage', 'text' => 'Löhne ' . $company['name'] . ' am ' . Statistics::german($day)]);
            }
        }
    }

    /** Der Staat gibt täglich einen Teil seiner Einnahmen wieder aus, etwa für Gehälter und Leistungen. */
    public function spend(State $state, string $day): void
    {
        $treasury = $this->wisim->customs()->treasury($state);
        $account = $this->account($state);
        $main = $this->wisim->currencies()->main($state);
        $percent = (string)$this->wisim->depth()->setting($state, 'publicSpending');
        if ($treasury === null || $account === null || $main === '' || $treasury->number === $account->number || !Num::of($percent)->isPositive()) {
            return;
        }
        $balance = Num::of($this->wisim->ledger()->balance($state, $treasury->number, $main)['amount'])->minus(Num::of($this->wisim->ledger()->balance($state, $treasury->number, $main)['held']));
        $amount = Num::percent($balance, $percent, $this->wisim->currencies()->decimals($state, $main));
        if ($amount->isPositive()) {
            $this->wisim->ledger()->transfer($state, 'spending:' . $day, $treasury->number, $account->number, $main, $amount, ['kind' => 'spending', 'text' => 'Staatsausgaben am ' . Statistics::german($day)]);
        }
    }

    /** Gewinne an die Eigentümer nach den Regeln des Unternehmens. Eigentümer ohne Konto im Staat zählen zu den Haushalten. */
    public function payOut(State $state, string $day): void
    {
        $main = $this->wisim->currencies()->main($state);
        $household = $this->account($state);
        if ($main === '') {
            return;
        }
        $ledger = $this->wisim->ledger();
        $decimals = $this->wisim->currencies()->decimals($state, $main);
        foreach ($this->wisim->companies()->all($state) as $company) {
            $account = $ledger->primary($state, $company['entity_id']);
            if ($account === null || !Num::of($company['policy']['payoutPercent'])->isPositive()) {
                continue;
            }
            $free = Num::of($ledger->balance($state, $account->number, $main)['available'] ?? '0')->minus(Num::of($account->creditLimit ?? '0'))->minus(Num::of($company['policy']['payoutReserve']));
            $profit = Num::percent(Num::max($free, BigDecimal::zero()), $company['policy']['payoutPercent'], $decimals);
            $owners = $this->wisim->companies()->beneficiaries($state, $company['entity_id']);
            $total = \array_sum(\array_column($owners, 'shares'));
            if (!$profit->isPositive() || $total === 0) {
                continue;
            }
            $lines = [];
            $paid = BigDecimal::zero();
            foreach ($owners as $owner) {
                // Anteile des Staates können auch für die Allgemeinheit stehen. Ihr Gewinn geht dann nicht in die Staatskasse.
                $public = $company['policy']['profitTo'] === 'households' && $owner['owner_id'] === $state->entityId();
                $target = $public ? $household : $ledger->primary($state, $owner['owner_id']) ?? $household;
                $part = Num::floor(Num::div($profit->multipliedBy($owner['shares']), (string)$total), $decimals);
                if ($target !== null && $target->number !== $account->number && $part->isPositive()) {
                    $lines[] = ['account' => $target->number, 'asset' => $main, 'amount' => $part];
                    $paid = $paid->plus($part);
                }
            }
            if ($lines !== []) {
                $lines[] = ['account' => $account->number, 'asset' => $main, 'amount' => $paid->negated()];
                $ledger->post($state, "payout:{$day}:{$company['entity_id']}", $lines, ['kind' => 'payout', 'text' => 'Gewinnausschüttung ' . $company['name']]);
            }
        }
    }
}
