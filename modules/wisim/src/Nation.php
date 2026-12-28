<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use MuLink\Bank\Account;
use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\UserError;

/**
 * Baut eine ganze Volkswirtschaft auf und lässt sie mit der Einwohnerzahl wachsen.
 *
 * Ein Unternehmen steht für eine Branche, die Einwohner sind eine Zahl. Der Aufwand hängt deshalb nicht davon ab, ob ein
 * Land tausend oder achtzig Millionen Einwohner hat. Alles, was hier entsteht, sind gewöhnliche Waren, Betriebe, Angebote
 * und Regeln. Sie lassen sich danach einzeln ändern, und Firmen der Spieler treten am selben Markt an.
 */
final class Nation
{
    public const MODES = ['home' => 'Eigener Bedarf', 'export' => 'Auch für die Ausfuhr', 'import' => 'Einfuhr'];

    public const MIN_POPULATION = 100;
    public const MAX_POPULATION = 2000000000;

    /** Anteil der Einwohner, die arbeiten, wenn alle Betriebe laufen, und der Einwohner, die arbeiten könnten */
    private const WORKING = 0.45;
    public const WORKFORCE = 0.48;

    /** Teurer als so viel mal Richtpreis kaufen Haushalte und Branchen nicht. Sonst bestimmte bei Knappheit ein einziger Anbieter alles. */
    private const CEILING = 3;

    /** Lohn an der Wertschöpfung, der Rest ist Gewinn */
    private const WAGE_SHARE = 0.8;

    /** Reserve der Betriebe über dem Bedarf und zusätzliche Menge für die Ausfuhr */
    private const SPARE = 1.25;
    private const SURPLUS = 0.6;

    /** So viele Tage reicht der Vorrat an fertiger Ware, an Rohstoffen und an Geld */
    public const STOCK_DAYS = 10;
    public const INPUT_DAYS = 3;
    private const CASH_DAYS = 4;

    /** Kleinster Vorrat an fertiger Ware, damit auch in winzigen Ländern jeder Käufer ein Hundertstel bekommt */
    public const LEAST = 0.1;
    public const MONEY_DAYS = 10;

    /**
     * Auch bei Einfuhr bleibt eine heimische Reserve. Sie ist teurer und hält weniger Vorrat, deshalb kommt sie nur zum Zug,
     * wenn die Partner zu wenig oder zu teuer liefern. Ohne sie stünde mit dem Rohöl bald das ganze Land still.
     */
    public const RESERVE_PRICE = '1.4';

    /** Höher steigt der Preis für Exportware nicht. Sonst wäre sie im Ausland teurer als dessen Reserve und der Handel stünde wochenlang still. */
    private const EXPORT_MAX = 1.25;
    private const RESERVE_STOCK = 0.5;

    /** So viel darf ein Partnerstaat höchstens schulden, in Tagen der eigenen Wertschöpfung */
    private const TRUST_DAYS = 20;

    /** Einfuhr: Vorrat, Geld für so viele Tage und Aufschlag auf den Einkaufspreis */
    public const IMPORT_DAYS = 14;
    public const MARGIN = '1.1';

    /** Anteile, wenn es je Branche ein, zwei oder drei Unternehmen gibt */
    private const SHARES = [1 => [1.0], [0.6, 0.4], [0.5, 0.3, 0.2]];

    /** Zahl der Ansätze, in denen die Kapazität eines Betriebs noch fein genug und nicht zu groß ist */
    private const BATCHES = [100, 500000];

    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    // Planung

    /**
     * Rechnet ein Land durch, ohne etwas anzulegen.
     *
     * @param array{population: int, income: string|float, vat: string|float, companies: int, modes: array<string, string>} $wish
     *        income: Ausgaben je Einwohner und Monat, modes: Kürzel → home, export oder import
     * @return array{rows: array<string, array<string, mixed>>, money: float, factor: float, wagePerJob: float, consumption: float, vat: float, value: float}
     *         je Branche: price, home und output je Tag, batch, capacity, wage und cost je Einheit, jobs. consumption: Käufe der
     *         Haushalte je Tag mit Steuer, value: Wertschöpfung je Tag
     */
    public function plan(array $wish): array
    {
        $basket = 0.0;
        foreach (Sectors::ALL as $sector) {
            $basket += $sector['price'] * $sector['need'];
        }
        $vat = 1 + (float)$wish['vat'] / 100;
        $factor = (float)$wish['income'] * 12 / 365 / $basket / $vat;
        $prices = \array_map(static fn (array $s): float => \max(0.0001, \round(self::nice($s['price'] * $factor), 4)), Sectors::ALL);
        $final = \array_map(static fn (array $s): float => $s['need'] * $wish['population'], Sectors::ALL);
        $modes = \array_intersect_key($wish['modes'], Sectors::ALL) + \array_fill_keys(\array_keys(Sectors::ALL), 'home');
        $home = self::outputs($final, $modes);
        $sold = $final;
        foreach ($modes as $code => $mode) {
            $sold[$code] += $mode === 'export' ? $home[$code] * self::SURPLUS : 0;
        }
        $output = self::outputs($sold, $modes);

        $rows = [];
        $wages = $value = $consumption = 0.0;
        foreach (Sectors::ALL as $code => $sector) {
            $inputs = 0.0;
            foreach ($sector['inputs'] as $input => $quantity) {
                $inputs += $quantity * $prices[$input];
            }
            $wage = \max(0.0, $prices[$code] - $inputs) * self::WAGE_SHARE;
            $produces = $modes[$code] !== 'import';
            $batch = self::step(\max($output[$code] / 1000, 0.000001));
            $rows[$code] = [
                'code' => $code, 'mode' => $modes[$code], 'price' => $prices[$code], 'home' => $home[$code], 'output' => $output[$code], 'batch' => $batch, 'capacity' => (int)\max(1, \ceil($output[$code] * self::SPARE / $batch)),
                'wage' => $wage, 'cost' => $wage + $inputs, 'jobs' => 0.0,
            ];
            $consumption += $final[$code] * $prices[$code] * $vat;
            if ($produces) {
                $wages += $home[$code] * $wage;
                $value += $home[$code] * ($prices[$code] - $inputs);
            }
        }
        // Dasselbe Geld, das `build()` ausgibt: Haushalte, Staatskasse und die Kassen der Unternehmen.
        $money = $consumption * (2 - 1 / $vat) * self::MONEY_DAYS;
        foreach ($rows as $code => $row) {
            $money += self::cash($code, $row, 1.0, $prices);
        }
        $wagePerJob = $wages / \max(1.0, $wish['population'] * self::WORKING);
        foreach ($rows as $code => $row) {
            $rows[$code]['jobs'] = $row['mode'] === 'import' || $wagePerJob <= 0 ? 0.0 : $row['home'] * $row['wage'] / $wagePerJob;
        }

        return ['rows' => $rows, 'money' => $money, 'factor' => $factor, 'wagePerJob' => $wagePerJob, 'consumption' => $consumption, 'vat' => $consumption - $consumption / $vat, 'value' => $value];
    }

    /**
     * Wie viel jede Branche herstellen muss, damit Verbrauch und Vorprodukte gedeckt sind.
     *
     * @param array<string, float> $final Verbrauch je Ware
     * @param array<string, string> $modes
     * @return array<string, float> bei Einfuhr die Menge, die aus dem Ausland kommen muss
     */
    private static function outputs(array $final, array $modes): array
    {
        $output = $final;
        // Jede Runde deckt die Vorprodukte der vorigen. Die Anteile sind klein, deshalb steht das Ergebnis schnell fest.
        for ($i = 0; $i < 60; $i++) {
            $next = $final;
            foreach (Sectors::ALL as $code => $sector) {
                foreach ($modes[$code] === 'import' ? [] : $sector['inputs'] as $input => $quantity) {
                    $next[$input] += $quantity * $output[$code];
                }
            }
            $output = $next;
        }

        return $output;
    }

    /** Anteil des Unternehmens Nummer `$index`, wenn es in der Branche `$count` gibt. */
    public static function share(int $count, int $index): float
    {
        return self::SHARES[$count][$index] ?? 0.0;
    }

    /** Auf drei Stellen gerundet, damit Preise glatt aussehen. */
    private static function nice(float $value): float
    {
        return $value <= 0 ? 0.0 : \round($value, 2 - (int)\floor(\log10($value)));
    }

    /** Nächste glatte Menge darunter: 1, 2 oder 5 mal eine Zehnerpotenz. */
    private static function step(float $value): float
    {
        $power = 10 ** \floor(\log10($value));

        return $power * match (true) {
            $value / $power >= 5 => 5,
            $value / $power >= 2 => 2,
            default => 1,
        };
    }

    private static function text(float $value, int $decimals): string
    {
        return Num::plain(\number_format($value, $decimals, '.', ''));
    }

    /** Vorschlag je Branche für eine Art von Land. Eingeführt wird nur, was ein verbundener Staat gerade anbietet. @return array<string, string> */
    public function modes(State $state, string $profile): array
    {
        [, , $exports, $imports] = Sectors::PROFILES[$profile] ?? Sectors::PROFILES['balanced'];
        $modes = \array_fill_keys(\array_keys(Sectors::ALL), 'home');
        foreach ($exports as $code) {
            $modes[$code] = 'export';
        }
        foreach ($imports as $code) {
            $modes[$code] = $this->abroad($state, $code) === [] ? 'home' : 'import';
        }

        return $modes;
    }

    // Stand

    /** @return array<string, mixed> leer, solange nichts aufgebaut ist */
    public function data(State $state): array
    {
        return (array)$this->wisim->depth()->setting($state, 'nation');
    }

    public function isBuilt(State $state): bool
    {
        return ($this->data($state)['sectors'] ?? []) !== [];
    }

    // Aufbau

    /** Prüft die Angaben, bevor jemand damit rechnet. @param array<string, mixed> $wish */
    public function check(array $wish): void
    {
        if ($wish['population'] < self::MIN_POPULATION || $wish['population'] > self::MAX_POPULATION) {
            throw new UserError('Möglich sind 100 bis 2 Milliarden Einwohner.', 'population');
        }
        if ((float)$wish['income'] < 1 || (float)$wish['income'] > 1e9) {
            throw new UserError('Bitte gib einen Betrag zwischen 1 und 1.000.000.000 an.', 'income');
        }
        if ((float)$wish['vat'] < 0 || (float)$wish['vat'] > 100) {
            throw new UserError('Möglich sind 0 bis 100 Prozent.', 'vat');
        }
    }

    /**
     * Legt alle Branchen an, die es noch nicht gibt, dazu Bedarf, Geld und Regeln. Was schon da ist, bleibt, wie es ist.
     *
     * @param array{population: int, income: string|float, vat: string|float, companies: int, modes: array<string, string>, growth?: string} $wish
     * @param array{code?: string, name?: string} $currency nur nötig, solange der Staat keine eigene Währung hat
     */
    public function build(State $state, Actor $actor, array $wish, array $currency = []): void
    {
        $wish['modes'] = \array_intersect($wish['modes'], \array_keys(self::MODES));
        $this->check($wish);
        $this->node->db->transaction(function () use ($state, $actor, $wish, $currency): void {
            $this->node->db->lock('wisim:nation:' . $state->id);
            $built = $this->data($state);
            if ($built !== []) {
                // Preise, Löhne und Größe stehen schon fest. Dazu kommen nur Branchen, die noch fehlen.
                $wish = $this->wish($built) + $wish;
            }
            $plan = $this->plan($wish);
            $depth = $this->wisim->depth();
            $depth->change($state, \array_values(\array_unique([...$depth->areas($state), ...Depth::PRESETS['full'][2]])));
            $this->wisim->goods()->ensureCategories($state);
            $this->wisim->setUp($state, $actor, [
                'code' => $currency['code'] ?? '', 'name' => $currency['name'] ?? '', 'decimals' => 2, 'bank' => 'Zentralbank ' . $state->name, 'treasury' => '0', 'households' => '0', 'step' => 'nation',
            ]);
            if ($this->wisim->customs()->rules($state, 'vat') === [] && (float)$wish['vat'] > 0) {
                $this->wisim->customs()->setRule($state, 'vat', '', '', Num::plain((string)$wish['vat']));
            }
            if ($built === []) {
                $this->supplyMoney($state, $actor, $plan);
                $depth->save($state, ['population' => $wish['population'], 'populationGrowth' => (string)($wish['growth'] ?? '0'), 'publicSpending' => self::text(100 / self::MONEY_DAYS, 2)]);
                $built = [
                    'income' => (string)$wish['income'], 'vat' => (string)$wish['vat'], 'population' => $wish['population'], 'companies' => \max(1, \min(3, $wish['companies'])), 'wagePerJob' => $plan['wagePerJob'],
                    'support' => true, 'since' => $depth->day($this->node->clock->now()), 'sectors' => [],
                ];
            }
            $this->allowTrade($state, $plan);
            $goods = $this->goods($state, $built);
            foreach ($plan['rows'] as $code => $row) {
                $built['sectors'][$code] ??= ['mode' => $row['mode'], 'good' => $goods[$code], 'firms' => $this->sector($state, $actor, $code, $row, $goods, \array_column($plan['rows'], 'price', 'code'), $built['companies']), 'price' => self::text($row['price'], 4), 'note' => ''];
            }
            $built = $this->trader($state, $actor, $built, $plan);
            $known = \array_column($this->wisim->households()->demands($state), 'target');
            foreach (Sectors::PRIORITY as $code) {
                if (!\in_array($goods[$code], $known, true)) {
                    $this->wisim->households()->saveDemand($state, 'good', $goods[$code], self::text(Sectors::ALL[$code]['need'], 6));
                }
            }
            $depth->save($state, ['nation' => $built]);
        });
        $this->node->flush();
    }

    /** Waren aller Branchen, vorhandene mit demselben Kürzel und derselben Einheit werden mitbenutzt. @param array<string, mixed> $built @return array<string, string> Kürzel → Kennung */
    private function goods(State $state, array $built): array
    {
        $goods = [];
        foreach (Sectors::ALL as $code => $sector) {
            $known = $this->wisim->goods()->find($state, $built['sectors'][$code]['good'] ?? "{$code}@{$state->id}");
            $goods[$code] = $known !== null && $known['unit'] === $sector['unit'] ? $known['id'] : $this->wisim->goods()->create($state, $sector['good'], $sector['unit'], $sector['category'], $sector['category'] === 'services', $code);
        }

        return $goods;
    }

    /** Bringt Haushalte und Staatskasse auf den Stand, mit dem der Kreislauf vom ersten Tag an läuft. @param array<string, mixed> $plan */
    private function supplyMoney(State $state, Actor $actor, array $plan): void
    {
        foreach ([[$this->wisim->households()->account($state), $plan['consumption']], [$this->wisim->customs()->treasury($state), $plan['vat']]] as [$account, $daily]) {
            $this->fill($state, $actor, $account, $daily * self::MONEY_DAYS);
        }
    }

    /** Bringt ein Konto auf den gewünschten Stand, aber nie darunter. */
    private function fill(State $state, Actor $actor, ?Account $account, float $target): void
    {
        $main = $this->wisim->currencies()->main($state);
        $decimals = $this->wisim->currencies()->decimals($state, $main);
        $missing = $account === null ? Num::of('0') : Num::of(self::text($target, $decimals))->minus(Num::of($this->wisim->ledger()->balance($state, $account->number, $main)['amount']));
        if ($missing->isPositive()) {
            $this->wisim->currencies()->issue($state, $actor, $main, $account->number, Num::plain($missing), 'Startgeld beim Aufbau des Landes');
        }
    }

    /**
     * Legt die Unternehmen einer Branche an: Konto, Betrieb, Angebot, Vorräte und Regeln.
     *
     * @param array<string, mixed> $row aus `plan()`
     * @param array<string, string> $goods
     * @param array<string, float> $prices Kürzel → Richtpreis
     * @return list<string> Kennungen der Unternehmen
     */
    private function sector(State $state, Actor $actor, string $code, array $row, array $goods, array $prices, int $count): array
    {
        $sector = Sectors::ALL[$code];
        $service = $sector['category'] === 'services';
        $recipe = $service ? null : $this->recipe($state, $code, $row, $goods);
        $firms = [];
        foreach (self::SHARES[$count] as $i => $share) {
            $company = $this->firm($state, $actor, $count === 1 ? $sector['sector'] : $sector['names'][$i], $count === 1 ? "Steht für alle Betriebe der Branche „{$sector['sector']}“." : "Unternehmen der Branche „{$sector['sector']}“.");
            $daily = $row['output'] * $share;
            $value = $daily * $row['price'];
            $cash = self::cash($code, $row, $share, $prices);
            $this->fill($state, $actor, $this->wisim->ledger()->primary($state, $company), $cash);
            $this->wisim->companies()->setPolicy($state, $company, [
                'acceptOrders' => true, 'acceptMax' => self::text(\ceil(self::nice($value * 2 * self::STOCK_DAYS)), 0), 'requireStock' => true, 'invoice' => true, 'shipWhen' => 'paid', 'acceptReports' => true, 'acceptReportsMax' => self::text(\ceil(self::nice($value / 100)), 0),
                'receive' => true, 'pay' => true, 'payMax' => self::text(\ceil(self::nice($value * self::STOCK_DAYS)), 0), 'payoutPercent' => '50', 'payoutReserve' => self::text($cash, 2),
                'restock' => !$service, 'serviceWages' => $service ? (string)(self::WAGE_SHARE * 100) : '0', 'profitTo' => 'households',
            ]);
            if ($recipe !== null) {
                $stock = \max(self::LEAST, $row['home'] * $share * self::STOCK_DAYS * ($row['mode'] === 'import' ? self::RESERVE_STOCK : 1));
                $capacity = (int)\max(1, \ceil($row['capacity'] * $share));
                foreach ($sector['inputs'] as $input => $quantity) {
                    $this->wisim->stock()->move($state, "nation:{$company}:{$input}", $company, $goods[$input], self::text($quantity * $row['batch'] * $capacity * self::INPUT_DAYS + 0.01, 2), ['kind' => 'inventory', 'text' => 'Anfangsbestand beim Aufbau des Landes', 'actor' => $actor->label]);
                }
                $this->wisim->stock()->move($state, "nation:{$company}:{$code}", $company, $goods[$code], self::text($stock, 2), ['kind' => 'inventory', 'text' => 'Anfangsbestand beim Aufbau des Landes', 'actor' => $actor->label]);
                $this->wisim->production()->savePlant($state, null, $company, ['name' => $sector['sector'], 'recipe' => $recipe, 'capacity' => $capacity, 'auto' => true, 'stockLimit' => self::text($stock, 2)]);
            }
            $this->offer($state, $company, $goods[$code], $service, $row['mode'], $row['price']);
            $firms[] = $company;
        }

        return $firms;
    }

    /** Geld, mit dem ein Unternehmen Löhne und Rohstoffe einiger Tage bezahlen kann. @param array<string, mixed> $row @param array<string, float> $prices */
    private static function cash(string $code, array $row, float $share, array $prices): float
    {
        $sector = Sectors::ALL[$code];
        $cash = $row['output'] * $share * ($sector['category'] === 'services' ? 0.5 : self::SPARE) * $row['cost'] * self::CASH_DAYS;
        if ($sector['category'] !== 'services') {
            // Wer nur alle paar Wochen ein Hundertstel verkauft, muss davon den nächsten Vorrat herstellen können, bevor er Gewinn ausschüttet.
            $cash = \max($cash, self::LEAST * $row['cost']);
        }
        // Ein kleines Land braucht kaum eine Maschine. Auch ein Hundertstel davon kostet aber viel.
        foreach (\array_keys($sector['inputs']) as $input) {
            $cash += self::LEAST / 2 * $prices[$input];
        }

        return $cash;
    }

    /** Setzt den Preis, wie er zur Art der Branche passt. */
    private function offer(State $state, string $company, string $good, bool $service, string $mode, float $price): void
    {
        $offer = ['price' => self::text($price * ($mode === 'import' ? (float)self::RESERVE_PRICE : 1), 4), 'asset' => $this->wisim->currencies()->main($state), 'export' => $mode === 'export', 'active' => true];
        if (!$service && $mode !== 'import') {
            $offer += ['mode' => 'stock', 'priceMin' => self::text($price * 0.6, 4), 'priceMax' => self::text($price * ($mode === 'export' ? self::EXPORT_MAX : 2), 4), 'priceBase' => self::text($price, 4), 'targetDays' => self::STOCK_DAYS];
        }
        $this->wisim->market()->save($state, $company, $good, $offer);
    }

    /** @param array<string, mixed> $row @param array<string, string> $goods */
    private function recipe(State $state, string $code, array $row, array $goods): string
    {
        $sector = Sectors::ALL[$code];
        $inputs = [];
        foreach ($sector['inputs'] as $input => $quantity) {
            $inputs[] = ['good' => $goods[$input], 'quantity' => self::text($quantity * $row['batch'], 9)];
        }
        // Winzige Länder brauchen von manchem so wenig, dass die Menge auf null gerundet würde.
        $inputs = \array_values(\array_filter($inputs, static fn (array $r): bool => $r['quantity'] !== '0'));

        return $this->wisim->production()->saveRecipe($state, null, $sector['good'] . ' herstellen', $inputs, [['good' => $goods[$code], 'quantity' => self::text($row['batch'], 6)]], 24, self::text($row['wage'] * $row['batch'], 6));
    }

    /** Ein Unternehmen im Besitz der Allgemeinheit, mit Konto und ohne Geschäftsführung. */
    private function firm(State $state, Actor $actor, string $name, string $purpose): string
    {
        $company = $this->node->entities()->create($state, 'company', $name, null, ['description' => $purpose]);
        $this->wisim->companies()->adopt($state, $company, $this->node->entities()->local($state->entityId()), $actor, 1000, $purpose);
        $this->wisim->banks()->openAccount($state, $this->wisim->banks()->central($state)->id, $company, title: 'Geschäftskonto');

        return $company->id;
    }

    // Außenhandel

    /** Angebote dieser Ware aus verbundenen Staaten, günstigste zuerst. Ohne Kurs steht `main` auf null. @return list<array<string, mixed>> Zeilen aus `listing()` mit main: Preis in der eigenen Währung */
    public function abroad(State $state, string $code): array
    {
        $sector = Sectors::ALL[$code];
        $rows = [];
        foreach ($this->wisim->market()->listing($state) as $row) {
            if (!$row['own'] && $row['product'] === $code && $row['unit'] === $sector['unit'] && $row['service'] === ($sector['category'] === 'services')) {
                $rate = $this->wisim->currencies()->main($state) === '' ? null : $this->wisim->currencies()->rate($state, Money::asset($row['unitPrice']), $this->wisim->currencies()->main($state));
                $rows[] = $row + ['main' => $rate === null ? null : Num::plain(Num::round($rate->multipliedBy($row['unitPrice']['amount']), 8))];
            }
        }
        \usort($rows, static fn (array $a, array $b): int => $a['main'] === null || $b['main'] === null ? ($a['main'] === null) <=> ($b['main'] === null) : Num::of($a['main'])->compareTo(Num::of($b['main'])));

        return $rows;
    }

    /**
     * Vorschlag für einen Wechselkurs: Mit ihm kosten dieselben Waren in beiden Ländern im Mittel gleich viel. Er ist nur
     * ein Vorschlag, denn der Partner bestimmt seine Preisliste selbst.
     *
     * @return string|null so viel eigenes Geld für eine Einheit der fremden Währung, null ohne gemeinsame Waren
     */
    public function parity(State $state, string $asset): ?string
    {
        $own = $this->data($state)['sectors'] ?? [];
        $ratios = [];
        foreach ($this->wisim->market()->listing($state) as $row) {
            if (!$row['own'] && Money::asset($row['unitPrice']) === $asset && isset($own[$row['product']]) && $row['unit'] === Sectors::ALL[$row['product']]['unit'] && (float)$row['unitPrice']['amount'] > 0) {
                $ratios[] = (float)$own[$row['product']]['price'] / (float)$row['unitPrice']['amount'];
            }
        }
        if ($ratios === []) {
            return null;
        }
        // Der mittlere Wert, damit ein einzelner Fantasiepreis nichts ausrichtet.
        \sort($ratios);

        return self::text(self::nice($ratios[\intdiv(\count($ratios), 2)]), 8);
    }

    /** Wer im großen Stil handelt, braucht mehr Spielraum bei der Verrechnung, als ein Neuling bekommt. @param array<string, mixed> $plan */
    private function allowTrade(State $state, array $plan): void
    {
        if (\array_filter($plan['rows'], static fn (array $r): bool => $r['mode'] !== 'home') === []) {
            return;
        }
        $limit = Num::of(self::text(\floor(self::nice($plan['value'] * self::TRUST_DAYS)), 0));
        $before = Num::of((string)$this->wisim->bank()->setting($state, 'clearingLimit'));
        if ($limit->isGreaterThan($before)) {
            $this->wisim->bank()->save($state, ['clearingLimit' => Num::plain($limit)]);
        }
    }

    /**
     * Gründet den Außenhandel, sobald eine Branche einführt, und gibt ihm Geld für den Einkauf.
     *
     * @param array<string, mixed> $built
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    private function trader(State $state, Actor $actor, array $built, array $plan): array
    {
        $daily = 0.0;
        foreach ($plan['rows'] as $row) {
            $daily += $row['mode'] === 'import' ? $row['home'] * $row['price'] : 0;
        }
        if ($daily <= 0) {
            return $built;
        }
        $built['trader'] ??= $this->firm($state, $actor, 'Außenhandel ' . $state->name, 'Kauft in Partnerstaaten ein, was im Land fehlt, und verkauft es am heimischen Markt.');
        $cash = $daily * self::IMPORT_DAYS * 2;
        $this->fill($state, $actor, $this->wisim->ledger()->primary($state, $built['trader']), $cash);
        $this->wisim->companies()->setPolicy($state, $built['trader'], [
            'acceptOrders' => true, 'acceptMax' => self::text(\ceil(self::nice($daily)), 0), 'requireStock' => true, 'invoice' => true, 'shipWhen' => 'paid', 'receive' => true, 'pay' => true, 'payMax' => self::text(\ceil(self::nice($cash)), 0),
            'payoutPercent' => '50', 'payoutReserve' => self::text($cash, 2), 'profitTo' => 'households',
        ]);

        return $built;
    }

    /** Höchster Preis, den Haushalte und Branchen für eine Ware des Landes zahlen. null: keine Grenze */
    public function ceiling(State $state, string $code): ?string
    {
        $price = $this->data($state)['sectors'][$code]['price'] ?? null;

        return $price === null ? null : Num::plain(Num::of($price)->multipliedBy(self::CEILING));
    }

    // Umbau

    /** Eingaben für `plan()` aus dem gespeicherten Stand. @param array<string, mixed> $built @return array<string, mixed> */
    private function wish(array $built): array
    {
        return ['population' => (int)$built['population'], 'income' => $built['income'], 'vat' => $built['vat'], 'companies' => (int)$built['companies'], 'modes' => \array_column(\array_map(static fn (string $code, array $s): array => [$code, $s['mode']], \array_keys($built['sectors']), $built['sectors']), 1, 0)];
    }

    /** Der Plan zum heutigen Stand: Größe der Betriebe und Art der Branchen. @return array<string, mixed> */
    public function current(State $state): array
    {
        return $this->plan($this->wish($this->data($state)));
    }

    /**
     * Ändert, ob eine Branche für den eigenen Bedarf oder auch für die Ausfuhr arbeitet oder ob das Land einführt.
     *
     * @param array<string, string> $modes Kürzel → home, export oder import
     */
    public function change(State $state, Actor $actor, array $modes): void
    {
        $this->node->db->transaction(function () use ($state, $actor, $modes): void {
            $this->node->db->lock('wisim:nation:' . $state->id);
            $built = $this->data($state);
            $modes = \array_filter(\array_intersect($modes, \array_keys(self::MODES)), static fn (string $mode, string $code): bool => isset($built['sectors'][$code]) && $built['sectors'][$code]['mode'] !== $mode, \ARRAY_FILTER_USE_BOTH);
            if ($modes === []) {
                return;
            }
            $before = $this->plan($this->wish($built));
            foreach ($modes as $code => $mode) {
                $sector = $built['sectors'][$code];
                $stock = ($mode === 'import' ? self::RESERVE_STOCK : 1) / ($sector['mode'] === 'import' ? self::RESERVE_STOCK : 1);
                $built['sectors'][$code] = ['mode' => $mode, 'note' => ''] + $sector;
                foreach ($sector['firms'] as $firm) {
                    foreach ($this->wisim->production()->plants($state, [$firm]) as $plant) {
                        $this->node->db->update('wisim_plant', ['stock_limit' => $plant['stock_limit'] === null ? null : self::text((float)$plant['stock_limit'] * $stock, 2)], ['state_id' => $state->id, 'id' => $plant['id']]);
                    }
                    $this->offer($state, $firm, $sector['good'], Sectors::ALL[$code]['category'] === 'services', $mode, (float)$sector['price']);
                    $this->wisim->market()->publish($state, $firm);
                }
            }
            $plan = $this->plan($this->wish($built));
            $this->allowTrade($state, $plan);
            $built = $this->trader($state, $actor, $built, $plan);
            $this->resize($state, $actor, $built, $before, $plan);
            $this->wisim->depth()->save($state, ['nation' => $built]);
        });
        $this->node->flush();
    }

    /** Passt Betriebe, Vorräte und Geld an die heutige Einwohnerzahl an, sobald sie um ein Prozent abweicht. */
    public function adjust(State $state): void
    {
        $built = $this->data($state);
        $population = (int)$this->wisim->depth()->setting($state, 'population');
        if (($built['sectors'] ?? []) === [] || $population < self::MIN_POPULATION || \abs($population / $built['population'] - 1) < 0.01) {
            return;
        }
        $this->node->db->transaction(function () use ($state, $population): void {
            $this->node->db->lock('wisim:nation:' . $state->id);
            $built = $this->data($state);
            $actor = Actor::system('Automatik');
            $before = $this->plan($this->wish($built));
            $built['population'] = \min(self::MAX_POPULATION, $population);
            $plan = $this->plan($this->wish($built));
            $this->allowTrade($state, $plan);
            foreach ([[$this->wisim->households()->account($state), 'consumption'], [$this->wisim->customs()->treasury($state), 'vat']] as [$account, $name]) {
                $this->add($state, $actor, $account, ($plan[$name] - $before[$name]) * self::MONEY_DAYS);
            }
            $built = $this->trader($state, $actor, $built, $plan);
            $this->resize($state, $actor, $built, $before, $plan);
            $this->wisim->depth()->save($state, ['nation' => $built]);
        });
    }

    /** Neues Geld für zusätzliche Einwohner und Betriebe. Schrumpft das Land, bleibt das Geld, wo es ist. */
    private function add(State $state, Actor $actor, ?Account $account, float $amount): void
    {
        $main = $this->wisim->currencies()->main($state);
        $amount = self::text($amount, $this->wisim->currencies()->decimals($state, $main));
        if ($account !== null && Num::of($amount)->isPositive()) {
            $this->wisim->currencies()->issue($state, $actor, $main, $account->number, $amount, 'Geld für das Wachstum des Landes');
        }
    }

    /**
     * Vergrößert oder verkleinert alle Betriebe der Branchen im Verhältnis zweier Pläne. Was jemand von Hand geändert hat,
     * bleibt so im Verhältnis erhalten.
     *
     * @param array<string, mixed> $built
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function resize(State $state, Actor $actor, array $built, array $before, array $after): void
    {
        $goods = $this->goods($state, $built);
        foreach ($built['sectors'] as $code => $sector) {
            [$old, $new] = [$before['rows'][$code] ?? null, $after['rows'][$code]];
            if ($old === null || $sector['firms'] === [] || $old['output'] <= 0 || $old['home'] <= 0) {
                continue;
            }
            $factor = $new['output'] / $old['output'];
            $home = $new['home'] / $old['home'];
            if (\abs($factor - 1) < 1e-6 && \abs($home - 1) < 1e-6) {
                continue;
            }
            $fresh = null;
            foreach ($sector['firms'] as $firm) {
                $company = $this->wisim->companies()->find($state, $firm);
                if ($company === null || $company['dissolved_at'] !== null) {
                    continue;
                }
                foreach ($this->wisim->production()->plants($state, [$firm]) as $plant) {
                    $recipe = $this->wisim->production()->recipe($state, $plant['recipe_id']);
                    $capacity = (int)$plant['capacity'] * $factor;
                    if ($recipe['outputs'][0]['good'] === $goods[$code] && ($capacity < self::BATCHES[0] || $capacity > self::BATCHES[1])) {
                        // Aus sehr vielen oder sehr wenigen Ansätzen werden größere oder kleinere.
                        $capacity *= (float)$recipe['outputs'][0]['quantity'] / $new['batch'];
                        $recipe = $this->wisim->production()->recipe($state, $fresh ??= $this->recipe($state, $code, $new, $goods));
                    }
                    $limit = $plant['stock_limit'] === null ? null : (float)$plant['stock_limit'];
                    $capacity = \max(1, (int)\round($capacity));
                    $this->node->db->update('wisim_plant', ['recipe_id' => $recipe['id'], 'capacity' => $capacity, 'stock_limit' => $limit === null ? null : self::text(\max(self::LEAST, $limit * $home), 2)], ['state_id' => $state->id, 'id' => $plant['id']]);
                    // Neue Betriebe bringen ihren Anfangsbestand mit, sonst fehlte überall ein Zwischenprodukt.
                    $this->bring($state, $actor, $firm, $goods[$code], ($limit ?? 0) * ($home - 1));
                    foreach ($recipe['inputs'] as $input) {
                        $this->bring($state, $actor, $firm, $input['good'], (float)$input['quantity'] * $capacity * self::INPUT_DAYS * (1 - 1 / $factor));
                    }
                }
                $policy = $company['policy'];
                $this->add($state, $actor, $this->wisim->ledger()->primary($state, $firm), (float)$policy['payoutReserve'] * ($factor - 1));
                foreach (['acceptMax', 'acceptReportsMax', 'payMax', 'payoutReserve'] as $name) {
                    $policy[$name] = self::text((float)$policy[$name] * $factor, 2);
                }
                $this->wisim->companies()->setPolicy($state, $firm, $policy);
            }
        }
    }

    private function bring(State $state, Actor $actor, string $company, string $good, float $quantity): void
    {
        $quantity = self::text($quantity, 2);
        if (Num::of($quantity)->isPositive()) {
            $this->wisim->stock()->move($state, 'nation:grow:' . Codec::uuid(), $company, $good, $quantity, ['kind' => 'inventory', 'text' => 'Anfangsbestand neuer Betriebe', 'actor' => $actor->label]);
        }
    }

    /** Unternehmen aus dem Aufbau, die noch ganz dem Staat gehören. @param array<string, mixed> $built @return list<string> */
    public function ownFirms(State $state, array $built): array
    {
        $firms = \array_filter([...\array_merge([], ...\array_column($built['sectors'] ?? [], 'firms')), $built['trader'] ?? '']);

        return \array_values(\array_filter($firms, fn (string $firm): bool => \array_diff(\array_column($this->wisim->companies()->owners($state, $firm), 'owner_id'), [$state->entityId()]) === []));
    }

    /**
     * Löst alles auf, was der Aufbau angelegt hat: Unternehmen, Betriebe, Angebote und Bedarf. Waren, Bank, Währung und
     * Buchungen bleiben. Das Geld der Unternehmen geht an die Haushalte. Unternehmen, an denen inzwischen jemand anderes
     * als der Staat beteiligt ist, bleiben mit allem, was ihnen gehört.
     */
    public function dismantle(State $state, Actor $actor): void
    {
        $this->node->db->transaction(function () use ($state, $actor): void {
            $this->node->db->lock('wisim:nation:' . $state->id);
            $built = $this->data($state);
            $main = $this->wisim->currencies()->main($state);
            $household = $this->wisim->households()->account($state);
            foreach ($this->ownFirms($state, $built) as $firm) {
                $this->node->db->update('wisim_plant', ['active' => false], ['state_id' => $state->id, 'company_id' => $firm]);
                $this->node->db->update('wisim_offer', ['active' => false], ['state_id' => $state->id, 'seller_id' => $firm]);
                $this->wisim->market()->publish($state, $firm);
                $account = $this->wisim->ledger()->primary($state, $firm);
                $money = $account === null ? '0' : (string)$this->wisim->ledger()->balance($state, $account->number, $main)['available'];
                if ($account !== null && $household !== null && Num::of($money)->isPositive()) {
                    $this->wisim->ledger()->transfer($state, 'nation:close:' . $firm, $account->number, $household->number, $main, $money, ['kind' => 'payout', 'text' => 'Auflösung', 'actor' => $actor->label]);
                }
                $this->wisim->companies()->dissolve($state, $firm);
            }
            // Verkauft ein Spieler die Ware noch, sollen die Haushalte sie weiter kaufen.
            $goods = \array_diff(\array_column($built['sectors'] ?? [], 'good'), \array_column($this->wisim->market()->offers($state, ['active' => true]), 'good_id'));
            foreach ($this->wisim->households()->demands($state) as $demand) {
                if ($demand['target_kind'] === 'good' && \in_array($demand['target'], $goods, true)) {
                    $this->wisim->households()->removeDemand($state, $demand['id']);
                }
            }
            $this->wisim->depth()->save($state, ['nation' => []]);
        });
        $this->node->flush();
    }
}
