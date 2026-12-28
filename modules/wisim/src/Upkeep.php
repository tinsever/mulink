<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use Brick\Math\BigDecimal;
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
 * Was täglich nebenher geschieht, damit niemand eingreifen muss: Rohstoffe nachkaufen, die Einwohnerzahl fortschreiben,
 * Waren einführen und fehlendes Geld ausgleichen. Außer dem Nachkaufen gilt das nur für ein Land aus `Nation`.
 */
final class Upkeep
{
    /** Die Zentralbank springt ein, wenn das Geld der Haushalte für weniger Tage reicht, und gibt je Tag höchstens diesen Anteil eines Tagesverbrauchs */
    private const LOW_MONEY = 5;
    private const SUPPORT = 0.25;

    /** Über so viele Tage werden die Beschäftigten gemittelt, weil Betriebe mit vollem Lager einen Tag aussetzen */
    private const AVERAGE = 10;

    /** Eine Bestellung ohne Antwort wird nach so vielen Tagen storniert */
    private const PATIENCE = 3;

    /** So viel vom Angebot eines Partners bestellt der Außenhandel höchstens. Der Partner verkauft inzwischen selbst weiter. */
    private const GRAB = '0.8';

    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    /** Unternehmen mit dieser Regel kaufen täglich nach, was ihre Betriebe brauchen, beim günstigsten Anbieter im eigenen Staat. */
    public function restock(State $state, string $day): void
    {
        $main = $this->wisim->currencies()->main($state);
        $companies = \array_filter($this->wisim->companies()->all($state), static fn (array $c): bool => (bool)$c['policy']['restock']);
        if ($main === '' || $companies === []) {
            return;
        }
        $offers = $this->wisim->market()->offers($state, ['active' => true]);
        foreach ($companies as $company) {
            $account = $this->wisim->ledger()->primary($state, $company['entity_id']);
            if ($account === null) {
                continue;
            }
            foreach ($this->needs($state, $company['entity_id']) as $goodId => $need) {
                $good = $this->wisim->goods()->find($state, $goodId);
                // Gehandelt wird in Hundertsteln. Kleine Betriebe kaufen deshalb auf Vorrat, statt auf null zu runden.
                $missing = Num::floor($need, 2)->plus('0.02')->minus(Num::of($this->wisim->stock()->level($state, $company['entity_id'], $goodId)['available']));
                foreach ($this->wisim->market()->share($state, $this->suited($state, $offers, $good, $company['entity_id']), $missing) as [$offer, $part]) {
                    $this->wisim->market()->sell($state, $account, $offer, $part, ['key' => "supply:{$day}:" . \substr(Codec::digest("{$company['entity_id']} {$offer['id']} {$goodId}"), 0, 40), 'kind' => 'domestic', 'day' => $day, 'text' => 'Rohstoffe am ' . Statistics::german($day), 'buyer' => $company['entity_id'], 'good' => $goodId]);
                }
            }
        }
    }

    /** Einsatz der automatischen Betriebe für einige Tage. @return array<string, BigDecimal> */
    private function needs(State $state, string $companyId): array
    {
        $needs = [];
        foreach ($this->wisim->production()->plants($state, [$companyId]) as $plant) {
            if ($plant['auto'] && $plant['active']) {
                $recipe = $this->wisim->production()->recipe($state, $plant['recipe_id']);
                foreach ($recipe['inputs'] as $input) {
                    $daily = Num::div(Num::of($input['quantity'])->multipliedBy((int)$plant['capacity'])->multipliedBy(24), \max(1, (int)$recipe['hours']));
                    $needs[$input['good']] = ($needs[$input['good']] ?? BigDecimal::zero())->plus($daily->multipliedBy(Nation::INPUT_DAYS));
                }
            }
        }

        return $needs;
    }

    /**
     * Angebote in der Hauptwährung, die für eine Ware infrage kommen und nicht weit über dem Richtpreis liegen.
     *
     * @param list<array<string, mixed>> $offers
     * @param array<string, mixed>|null $good
     * @return list<array<string, mixed>>
     */
    public function suited(State $state, array $offers, ?array $good, string $buyerId = ''): array
    {
        $main = $this->wisim->currencies()->main($state);
        $most = $good === null ? null : $this->wisim->nation()->ceiling($state, $good['code']);

        return \array_values(\array_filter($offers, static fn (array $o): bool => $o['asset'] === $main && $o['seller_id'] !== $buyerId && Goods::isSame($o, $good) && ($most === null || !Num::of($o['price'])->isGreaterThan($most))));
    }

    /** Einwohner eines Tages mehr oder weniger, danach wachsen oder schrumpfen die Betriebe mit. */
    public function grow(State $state, string $day): void
    {
        $nation = $this->wisim->nation();
        if (!$nation->isBuilt($state)) {
            return;
        }
        $depth = $this->wisim->depth();
        $rate = (float)$depth->setting($state, 'populationGrowth');
        if ($rate !== 0.0) {
            // Nach einem Jahr stimmt der Prozentsatz genau. Bruchteile eines Einwohners zählen am nächsten Tag weiter.
            $population = (int)$depth->setting($state, 'population');
            $change = $population * (\max(0.01, 1 + $rate / 100) ** (1 / 365) - 1) + (float)$depth->setting($state, 'populationRest');
            $depth->save($state, ['population' => \max(0, $population + (int)$change), 'populationRest' => (string)\round($change - (int)$change, 6)]);
        }
        $nation->adjust($state);
    }

    /**
     * Wer herstellt, hält Vorrat für den ganzen Absatz bereit, auch wenn er höher ist als geplant. Sonst reichte das volle
     * Lager nie für die gewünschten Tage, und der Preis stiege bis zur Obergrenze, obwohl nichts knapp ist.
     */
    public function stockForSales(State $state, string $day): void
    {
        $nation = $this->wisim->nation();
        $sectors = \array_filter($nation->data($state)['sectors'] ?? [], static fn (array $s): bool => $s['mode'] !== 'import');
        if ($sectors === []) {
            return;
        }
        $rows = $nation->current($state)['rows'];
        foreach ($sectors as $code => $sector) {
            foreach ($sector['firms'] as $i => $firm) {
                $sold = Num::float(Num::sum(\array_column($this->node->db->all('SELECT quantity FROM {wisim_sale} WHERE state_id = ? AND seller_id = ? AND good_id = ? AND day > ? AND day <= ?', [$state->id, $firm, $sector['good'], Depth::addDays($day, -Nation::STOCK_DAYS), $day]), 'quantity')));
                $limit = \max(Nation::LEAST, $sold, $rows[$code]['home'] * Nation::share(\count($sector['firms']), $i) * Nation::STOCK_DAYS);
                foreach ($this->wisim->production()->plants($state, [$firm]) as $plant) {
                    $this->node->db->update('wisim_plant', ['stock_limit' => Num::plain(\number_format($limit, 2, '.', ''))], ['state_id' => $state->id, 'id' => $plant['id']]);
                }
            }
        }
    }

    /**
     * Sparen Spieler viel oder kauft das Land mehr ein, als es verkauft, fehlt den Haushalten nach und nach das Geld.
     * Die Zentralbank gleicht das langsam aus, sonst käme die Wirtschaft zum Stillstand.
     */
    public function support(State $state, string $day): void
    {
        $nation = $this->wisim->nation();
        $account = $this->wisim->households()->account($state);
        if (!($nation->data($state)['support'] ?? false) || $account === null || !$nation->isBuilt($state)) {
            return;
        }
        $main = $this->wisim->currencies()->main($state);
        $daily = $nation->current($state)['consumption'];
        $missing = $daily * self::LOW_MONEY - (float)$this->wisim->ledger()->balance($state, $account->number, $main)['amount'];
        $amount = Num::plain(\number_format(\min($missing, $daily * self::SUPPORT), $this->wisim->currencies()->decimals($state, $main), '.', ''));
        if (Num::of($amount)->isPositive()) {
            $this->wisim->currencies()->issue($state, Actor::system('Automatik'), $main, $account->number, $amount, 'Geldausgleich am ' . Statistics::german($day), 'nation:support:' . $day);
        }
    }

    // Einfuhr

    /** Verkauft angekommene Ware weiter und bestellt in Partnerstaaten nach, was knapp wird. */
    public function import(State $state, string $day): void
    {
        $nation = $this->wisim->nation();
        $built = $nation->data($state);
        $trader = $built['trader'] ?? null;
        $sectors = \array_filter($built['sectors'] ?? [], static fn (array $s): bool => $s['mode'] === 'import');
        $company = $trader === null ? null : $this->wisim->companies()->find($state, $trader);
        if ($company === null || $company['dissolved_at'] !== null) {
            return;
        }
        $this->offerArrived($state, $company);
        if ($sectors === []) {
            return;
        }
        $rows = $nation->current($state)['rows'];
        [$coming, $late] = $this->coming($state, $company);
        foreach ($sectors as $code => $sector) {
            $note = $late[$code] ?? '';
            try {
                $stock = $coming[$code] ?? BigDecimal::zero();
                foreach ($this->wisim->stock()->list($state, [$trader]) as $level) {
                    $stock = $level['code'] === $code ? $stock->plus(Num::of($level['quantity']))->minus(Num::of($level['reserved'])) : $stock;
                }
                $daily = $rows[$code]['home'];
                // Erst nachbestellen, wenn sich eine Sendung lohnt.
                if (Num::float($stock) < $daily * Nation::STOCK_DAYS) {
                    $this->buy($state, $company, $code, $sector, Num::of(\number_format($daily * Nation::IMPORT_DAYS, 2, '.', ''))->minus($stock), $day);
                }
            } catch (UserError | ProtocolError $e) {
                $note = $e->getMessage();
            }
            $built['sectors'][$code]['note'] = $note;
        }
        $this->wisim->depth()->save($state, ['nation' => $built]);
    }

    /** Bestellt beim günstigsten Partner und, wenn dessen Vorrat nicht reicht, beim nächsten. @param array<string, mixed> $company @param array<string, mixed> $sector */
    private function buy(State $state, array $company, string $code, array $sector, BigDecimal $wanted, string $day): void
    {
        $abroad = $this->wisim->nation()->abroad($state, $code);
        $account = $this->wisim->ledger()->primary($state, $company['entity_id']);
        if ($abroad === []) {
            throw new UserError('Kein verbundener Staat bietet diese Ware gerade an.');
        }
        if ($abroad[0]['main'] === null) {
            [$currency] = Money::parts(Money::asset($abroad[0]['unitPrice']));
            throw new UserError("Für {$currency} gibt es keinen Kurs. Lege ihn unter „Währung und Kurse“ fest.");
        }
        // Mit Aufschlag und Zoll muss die Ware günstiger bleiben als die heimische Reserve, sonst kauft sie im Land niemand.
        $most = Num::of($sector['price'])->multipliedBy(Nation::RESERVE_PRICE);
        $abroad = \array_filter($abroad, fn (array $row): bool => $row['main'] !== null && $this->resale($state, $row['main'], $row['category'], $row['state'])->isLessThan($most));
        if ($abroad === []) {
            throw new UserError('Im Ausland ist die Ware gerade teurer als zu Hause. Entweder ist sie dort knapp, oder der Wechselkurs passt nicht. Solange liefert die heimische Reserve.');
        }
        $main = $this->wisim->currencies()->main($state);
        $cash = $account === null ? BigDecimal::zero() : Num::of($this->wisim->ledger()->balance($state, $account->number, $main)['available'] ?? '0');
        $ordered = false;
        foreach ($abroad as $row) {
            $quantity = $row['available'] === null ? $wanted : Num::min($wanted, Num::of($row['available'])->multipliedBy(self::GRAB));
            // Zoll und Umrechnung kosten etwas mehr als der reine Preis.
            $quantity = Num::floor(Num::min($quantity, Num::div($cash, $this->resale($state, $row['main'], $row['category'], $row['state']))), 2);
            if (!$quantity->isPositive() || $quantity->isLessThan(Num::of($row['minQuantity']))) {
                continue;
            }
            $this->wisim->market()->order($state, Actor::system('Automatik ' . $company['name']), $company['entity_id'], $row, Num::plain($quantity), ['step' => WiSim::stepId("import:{$state->id}:{$day}:{$row['key']}")]);
            $ordered = true;
            $wanted = $wanted->minus($quantity);
            $cash = $cash->minus($quantity->multipliedBy($row['main']));
            if (!$wanted->isPositive()) {
                break;
            }
        }
        if (!$ordered) {
            throw new UserError($cash->isPositive() ? 'Die Partner haben gerade keinen Vorrat.' : 'Dem Außenhandel fehlt das Geld für den Einkauf.');
        }
    }

    /** Verkaufspreis im Inland: Einkauf, Zoll und Aufschlag. */
    private function resale(State $state, string $price, string $category, string $partner): BigDecimal
    {
        return Num::of($price)->multipliedBy(Num::div(Num::of($this->wisim->customs()->rate($state, 'import', $category, $partner))->plus(100), 100, 8))->multipliedBy(Nation::MARGIN);
    }

    /**
     * Bestellte Mengen, die noch nicht da sind, je Kürzel. Alte Bestellungen ohne Antwort werden dabei storniert.
     *
     * @param array<string, mixed> $company
     * @return array{array<string, BigDecimal>, array<string, string>} Mengen und Hinweise auf Bestellungen, die feststecken
     */
    private function coming(State $state, array $company): array
    {
        $coming = $late = [];
        foreach ($this->node->cases()->each($state, ['type' => 'trade.order', 'open' => true, 'entities' => [$company['entity_id']], 'role' => 'buyer']) as $case) {
            $old = $case->openedAt < $this->node->clock->now() - self::PATIENCE * 86400;
            if (\in_array($case->status, ['submitted', 'quoted'], true) && $case->pending === null && $old) {
                try {
                    $this->node->cases()->act($state, $case->id, Actor::system('Automatik ' . $company['name']), $company['entity_id'], 'cancel', ['reason' => 'Keine Antwort innerhalb von ' . self::PATIENCE . ' Tagen'], WiSim::stepId('import-cancel:' . $case->id));
                } catch (UserError | ProtocolError) {
                    // Dann hat der Partner doch noch geantwortet.
                }
                continue;
            }
            foreach ($this->wisim->trade()->lines($state, $case) as $line) {
                $code = (string)($line['item']['product'] ?? '');
                $coming[$code] = ($coming[$code] ?? BigDecimal::zero())->plus(Num::of($line['open']))->plus(Num::of($line['transit']));
                if ($old) {
                    $late[$code] ??= 'Seit ' . \intdiv($this->node->clock->now() - $case->openedAt, 86400) . ' Tagen wartet eine Bestellung. Verkäufer: ' . $case->party('seller')['name'] . '. ' . $this->reason($state, $case);
                }
            }
        }

        return [$coming, $late];
    }

    /** Woran eine Bestellung hängt, soweit es hier zu sehen ist. */
    private function reason(State $state, CaseFile $order): string
    {
        foreach ($this->wisim->trade()->invoicesOf($state, $order) as $invoice) {
            $refused = $invoice->status === 'issued' ? $this->node->cases()->list($state, ['type' => 'payment.transfer', 'related' => $invoice->id, 'status' => '_rejected'], 1) : [];
            if ($refused !== []) {
                return 'Die Partnerbank nimmt die Zahlung nicht an: ' . $refused[0]->value('_error', '');
            }
            if ($invoice->status === 'issued') {
                return 'Die Rechnung ist noch nicht bezahlt.';
            }
        }

        return 'Der Verkäufer hat noch nicht geliefert.';
    }

    /** Bietet eingeführte Ware an. Der Preis folgt der letzten Einfuhr. @param array<string, mixed> $company */
    private function offerArrived(State $state, array $company): void
    {
        $main = $this->wisim->currencies()->main($state);
        $offers = \array_column($this->wisim->market()->offers($state, ['sellers' => [$company['entity_id']]]), null, 'good_id');
        foreach ($this->wisim->stock()->list($state, [$company['entity_id']]) as $level) {
            $sale = $this->node->db->one("SELECT quantity, net_main, category FROM {wisim_sale} WHERE state_id = ? AND kind = 'import' AND buyer_id = ? AND good_id = ? AND net_main IS NOT NULL ORDER BY id DESC LIMIT 1", [$state->id, $company['entity_id'], $level['good_id']]);
            if ($sale === null || !Num::of($sale['quantity'])->isPositive()) {
                continue;
            }
            $price = $this->resale($state, Num::plain(Num::div($sale['net_main'], $sale['quantity'])), $sale['category'], $level['origin']);
            $base = $this->wisim->nation()->data($state)['sectors'][$level['code']]['price'] ?? null;
            // Teurer als die heimische Reserve fände die Ware keinen Käufer. Dann lieber mit Verlust verkaufen.
            $price = Num::plain(Num::round($base === null ? $price : Num::min($price, Num::of($base)->multipliedBy(Nation::RESERVE_PRICE)->multipliedBy('0.98')), 4));
            $offer = $offers[$level['good_id']] ?? null;
            if (Num::of($price)->isPositive() && ($offer === null || $offer['price'] !== $price)) {
                $this->wisim->market()->save($state, $company['entity_id'], $level['good_id'], ['price' => $price, 'asset' => $main, 'export' => false, 'active' => true, 'description' => 'Eingeführt, Herkunft: ' . $this->node->discovery()->name($level['origin'])]);
            }
        }
    }

    // Kennzahlen

    /** Beschäftigte aller Unternehmen. null: kein Land aus `Nation` */
    public function jobs(State $state, string $day): ?int
    {
        return $this->wisim->nation()->isBuilt($state) ? (int)\round(\array_sum($this->employment($state, $day))) : null;
    }

    /** Beschäftigte je Unternehmen im Mittel der letzten Tage, berechnet aus den gezahlten Löhnen. @return array<string, float> */
    public function employment(State $state, string $day): array
    {
        $built = $this->wisim->nation()->data($state);
        if ((float)($built['wagePerJob'] ?? 0) <= 0) {
            return [];
        }
        $depth = $this->wisim->depth();
        $first = \max(Depth::addDays($day, 1 - self::AVERAGE), $built['since']);
        $days = \max(1, (int)\round(($depth->dayStart($day) - $depth->dayStart($first)) / 86400) + 1);
        $wages = [];
        foreach ($this->node->db->all('SELECT company_id, wage FROM {wisim_run} WHERE state_id = ? AND started_at >= ? AND started_at < ?', [$state->id, $depth->dayStart($first), $depth->dayStart(Depth::addDays($day, 1))]) as $run) {
            $wages[$run['company_id']] = ($wages[$run['company_id']] ?? 0.0) + (float)$run['wage'];
        }
        // Löhne der Dienste tragen Tag und Unternehmen im Schlüssel.
        $service = $this->node->db->all(
            "SELECT t.posting_key, e.amount FROM {bank_transaction} t JOIN {bank_entry} e ON e.transaction_id = t.id WHERE t.state_id = ? AND t.posting_key >= ? AND t.posting_key < ? AND e.amount NOT LIKE '-%'",
            [$state->id, "service-wage:{$first}:", 'service-wage:' . Depth::addDays($day, 1) . ':']
        );
        foreach ($service as $row) {
            $company = \explode(':', $row['posting_key'], 3)[2];
            $wages[$company] = ($wages[$company] ?? 0.0) + (float)$row['amount'];
        }

        return \array_map(static fn (float $sum): float => $sum / $days / (float)$built['wagePerJob'], $wages);
    }
}
