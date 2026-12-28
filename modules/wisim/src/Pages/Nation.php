<?php

declare(strict_types=1);

namespace MuLink\WiSim\Pages;

use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Http\Response;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page as View;
use MuLink\Ui\Ui;
use MuLink\WiSim\Depth;
use MuLink\WiSim\Nation as Service;
use MuLink\WiSim\Sectors;
use MuLink\WiSim\Unit;

/** Eine ganze Volkswirtschaft aufbauen, überblicken und umbauen. */
final class Nation extends Page
{
    private const ROUTE = 'wirtschaft/land';

    /** Eingaben der Vorschau mit Vorgabe. Die Namen stehen auch in der Adresse. */
    private const WISH = ['einwohner' => '', 'einkommen' => '2.000', 'ust' => '19', 'wachstum' => '0', 'profil' => 'balanced', 'firmen' => '1'];

    public function register(Ui $ui): void
    {
        $this->route($ui, 'land', $this->show(...), 'nation');
        $this->nav($ui, 'nation', 'Land und Branchen', 'land', 'landmark', 15, ['under' => 'wisim-start', 'visible' => fn (Context $c): bool => $c->isGameMaster() || $this->wisim->nation()->isBuilt($c->state)]);
    }

    private function show(Context $c): View|Response
    {
        $built = $this->wisim->nation()->isBuilt($c->state);
        if (!$built || $c->isPost()) {
            $c->requireGameMaster();
        }
        if ($c->isPost()) {
            return $this->save($c);
        }

        return $built ? $this->dashboard($c) : $this->plan($c);
    }

    // Aufbauen

    private function plan(Context $c): View
    {
        $input = self::input($c);
        $main = $this->wisim->currencies()->main($c->state);
        $population = (int)$this->wisim->depth()->setting($c->state, 'population');
        $profiles = \array_map(static fn (array $p): array => [$p[0], $p[1]], Sectors::PROFILES);
        $modes = ['' => 'Wie die Art des Landes vorgibt'] + Service::MODES;
        $blocks = [
            Block::section('1. Dein Land beschreiben', [Block::form(self::ROUTE, [
                Field::text('einwohner', 'Einwohner', $input['einwohner'] ?: ($population > 0 ? \number_format($population, 0, ',', '.') : ''), ['required' => true, 'max' => 30, 'placeholder' => '80 Mio.', 'help' => 'Möglich sind 100 bis 2 Milliarden. Auch „80 Mio.“ geht.']),
                Field::text('einkommen', 'Ausgaben je Einwohner im Monat' . ($main === '' ? '' : ' in ' . $this->code($c, $main)), $input['einkommen'], ['required' => true, 'inputmode' => 'decimal', 'max' => 30, 'help' => 'Danach richten sich alle Preise und Löhne.']),
                Field::radio('profil', 'Art des Landes', $profiles, $input['profil']),
                Block::fieldset('Weitere Angaben', [
                    Field::select('firmen', 'Unternehmen je Branche', ['1' => 'Eines, es steht für die ganze Branche', '2' => 'Zwei', '3' => 'Drei, mit eigenen Namen'], $input['firmen']),
                    Field::text('ust', 'Umsatzsteuer in Prozent', $input['ust'], ['inputmode' => 'decimal', 'max' => 10, 'help' => 'Gilt nur, wenn noch keine Umsatzsteuer festgelegt ist.']),
                    Field::text('wachstum', 'Bevölkerungswachstum in Prozent je Jahr', $input['wachstum'], ['inputmode' => 'decimal', 'max' => 10]),
                ], '', true),
                Block::fieldset('Einzelne Branchen anders einstellen', \array_map(static fn (string $code, array $s): Field => Field::select('art_' . $code, "{$s['sector']} ({$s['good']})", $modes, $input['modes'][$code] ?? ''), \array_keys(Sectors::ALL), Sectors::ALL), 'Eingeführte Waren kauft das Land in Partnerstaaten. Was fehlt, stellt eine teurere heimische Reserve her.', true),
            ], 'Vorschau berechnen', ['method' => 'get'])]),
        ];
        if ($input['einwohner'] !== '') {
            try {
                \array_push($blocks, ...$this->preview($c, $input, $main));
            } catch (UserError $e) {
                $blocks[] = Block::notice($e->getMessage(), 'danger');
            }
        }

        return new View('Land aufbauen', $blocks, 'Du nennst die Größe deines Landes. Das Programm legt Branchen, Unternehmen, Waren, Preise und Löhne an. Danach läuft die Wirtschaft von selbst. Firmen der Spieler verkaufen am selben Markt.');
    }

    /** Eingaben aus der Adresse. @return array{einwohner: string, einkommen: string, ust: string, wachstum: string, profil: string, firmen: string, modes: array<string, string>} */
    private static function input(Context $c): array
    {
        $read = static fn (string $name, string $default): string => \mb_substr(\trim($c->isPost() ? $c->post($name, $default) : $c->query($name, $default)), 0, 40);
        $input = [];
        foreach (self::WISH as $name => $default) {
            $input[$name] = $read($name, $default);
        }
        $input['profil'] = isset(Sectors::PROFILES[$input['profil']]) ? $input['profil'] : 'balanced';
        $input['firmen'] = \in_array($input['firmen'], ['1', '2', '3'], true) ? $input['firmen'] : '1';
        $input['modes'] = [];
        foreach (\array_keys(Sectors::ALL) as $code) {
            $input['modes'][$code] = isset(Service::MODES[$read('art_' . $code, '')]) ? $read('art_' . $code, '') : '';
        }

        return $input;
    }

    /** @param array<string, mixed> $input @return array{population: int, income: string, vat: string, companies: int, growth: string, modes: array<string, string>} */
    private function wish(Context $c, array $input): array
    {
        $wish = [
            'population' => self::people($input['einwohner'], 'einwohner'), 'income' => CaseForm::decimal($input['einkommen'], 'Ausgaben je Einwohner', 'einkommen'), 'vat' => CaseForm::decimal($input['ust'], 'Umsatzsteuer', 'ust'),
            'companies' => (int)$input['firmen'], 'growth' => self::growth($input['wachstum'], 'wachstum'), 'modes' => \array_filter($input['modes']) + $this->wisim->nation()->modes($c->state, $input['profil']),
        ];
        $this->wisim->nation()->check($wish);

        return $wish;
    }

    /** Liest „80.000.000“ ebenso wie „80 Mio.“. */
    private static function people(string $text, string $field): int
    {
        $factor = 1;
        if (\preg_match('/^(.+?)\s*(tsd|mio|mrd|tausend|millionen|million|milliarden|milliarde)\.?$/iu', \trim($text), $m) === 1) {
            $text = $m[1];
            $factor = ['ts' => 1e3, 'ta' => 1e3, 'mr' => 1e9][\mb_strtolower(\substr($m[2], 0, 2))] ?? (\str_starts_with(\mb_strtolower($m[2]), 'milliarde') ? 1e9 : 1e6);
        }
        $people = (float)CaseForm::decimal($text, 'Einwohner', $field) * $factor;
        if ($people < Service::MIN_POPULATION || $people > Service::MAX_POPULATION) {
            throw new UserError('Möglich sind 100 bis 2 Milliarden Einwohner.', $field);
        }

        return (int)\round($people);
    }

    private static function growth(string $text, string $field): string
    {
        $growth = CaseForm::decimal($text === '' ? '0' : $text, 'Bevölkerungswachstum', $field);
        if ((float)$growth < -90 || (float)$growth > 100) {
            throw new UserError('Möglich sind -90 bis 100 Prozent im Jahr.', $field);
        }

        return $growth;
    }

    /** @param array<string, mixed> $input @return list<Block> */
    private function preview(Context $c, array $input, string $main): array
    {
        $wish = $this->wish($c, $input);
        $plan = $this->wisim->nation()->plan($wish);
        $code = $main === '' ? '' : ' ' . $this->code($c, $main);
        $jobs = \array_sum(\array_column($plan['rows'], 'jobs'));
        $rows = [];
        $alone = [];
        foreach ($plan['rows'] as $key => $row) {
            $sector = Sectors::ALL[$key];
            $partners = $row['mode'] === 'import' ? $this->wisim->nation()->abroad($c->state, $key) : [];
            if ($row['mode'] === 'import' && $partners === []) {
                $alone[] = $sector['good'];
            }
            $rows[] = [
                'sector' => Inline::stack($sector['sector'], $sector['good']), 'mode' => $row['mode'] === 'home' ? Service::MODES['home'] : Inline::badge(Service::MODES[$row['mode']], 'info'),
                'output' => self::big($row['mode'] === 'import' ? $row['home'] : $row['output'], $sector['unit']), 'price' => self::price($row['price']) . $code,
                'jobs' => $row['jobs'] < 0.5 ? '' : self::big($row['jobs']), 'plants' => $row['jobs'] < 0.5 ? '' : self::big(\max(1, \round($row['jobs'] / $sector['size']))),
            ];
        }
        $hidden = [Field::hidden('profil', $input['profil'])];
        foreach (\array_keys(self::WISH) as $name) {
            $hidden[] = Field::hidden($name, $input[$name]);
        }
        foreach ($wish['modes'] as $key => $mode) {
            $hidden[] = Field::hidden('art_' . $key, $mode);
        }
        $areas = $this->wisim->depth()->areas($c->state);
        $notes = \array_filter([
            'Die Zentralbank schafft rund ' . self::big($plan['money']) . $code . ' Startgeld. Es liegt bei Haushalten, Unternehmen und Staatskasse.',
            \array_diff(Depth::PRESETS['full'][2], $areas) === [] ? '' : 'Die Simulationstiefe wechselt zu „' . Depth::PRESETS['full'][0] . '“.',
            $this->wisim->companies()->all($c->state) === [] ? '' : 'Vorhandene Firmen, Waren und Angebote bleiben, wie sie sind.',
            \array_filter($wish['modes'], static fn (string $m): bool => $m !== 'home') === [] ? '' : 'Für den Handel steigt das Verrechnungslimit je Partnerstaat. So viel dürfen dessen Banken deinen Banken schulden. Du kannst es in den Einstellungen ändern.',
        ]);

        return [
            Block::section('2. Vorschau', \array_filter([
                Block::tiles([
                    ['label' => 'Einwohner', 'value' => self::big($wish['population'])], ['label' => 'Beschäftigte', 'value' => self::big($jobs), 'note' => self::percent($jobs / $wish['population']) . ' der Einwohner'],
                    ['label' => 'Lohn im Monat', 'value' => self::big($plan['wagePerJob'] * 365 / 12) . $code, 'note' => 'im Mittel'], ['label' => 'Wirtschaftsleistung im Jahr', 'value' => self::big($plan['value'] * 365) . $code],
                ]),
                $alone === [] ? null : Block::notice('Kein verbundener Staat bietet das gerade an: ' . \implode(', ', $alone) . '. Bis sich ein Partner findet, stellt die teurere heimische Reserve es her.', 'warning'),
                Block::table(['sector' => 'Branche', 'mode' => 'Arbeitet für', 'output:num' => 'Menge je Tag', 'price:num' => 'Preis', 'jobs:num' => 'Beschäftigte', 'plants:num' => 'Betriebe'], $rows),
            ]), 'Noch ist nichts angelegt. Ändere oben die Angaben, bis es passt.'),
            Block::section('3. Aufbauen', [
                Block::text('- ' . \implode("\n- ", $notes)),
                Block::form(self::ROUTE, [
                    ...$hidden,
                    ...($main !== '' ? [] : [Field::text('name', 'Name der Währung', $c->old('name'), ['required' => true, 'max' => 60, 'placeholder' => 'Taler']), Field::text('code', 'Kürzel der Währung', $c->old('code'), ['required' => true, 'max' => 8, 'placeholder' => 'TAL'])]),
                ], 'Land aufbauen', ['id' => 'build']),
            ]),
        ];
    }

    // Überblick

    private function dashboard(Context $c): View
    {
        $nation = $this->wisim->nation();
        $built = $nation->data($c->state);
        $plan = $nation->current($c->state);
        $main = $this->wisim->currencies()->main($c->state);
        $code = ' ' . $this->code($c, $main);
        $population = (int)$this->wisim->depth()->setting($c->state, 'population');
        $day = $this->wisim->automation()->lastDay($c->state);
        $working = $day === null ? [] : $this->wisim->upkeep()->employment($c->state, $day);
        $jobs = \array_sum($working);
        $offers = $this->wisim->market()->offers($c->state);
        $demands = \array_column($this->wisim->households()->demands($c->state), null, 'target');
        $rows = [];
        $short = [];
        foreach ($built['sectors'] as $key => $sector) {
            $info = Sectors::ALL[$key];
            // Bei der Einfuhr zählt der günstigste Preis im Land, ob aus dem Ausland oder aus der heimischen Reserve.
            $own = \array_values(\array_filter($offers, fn (array $o): bool => $o['good_id'] === $sector['good'] && (\in_array($o['seller_id'], $sector['firms'], true) || ($o['seller_id'] === ($built['trader'] ?? '') && $o['active'] && Num::of($this->wisim->market()->available($c->state, $o) ?? '0')->isPositive()))));
            \usort($own, static fn (array $a, array $b): int => Num::of($a['price'])->compareTo(Num::of($b['price'])));
            $stock = $this->stock($c, $key, $offers);
            $staff = \array_sum(\array_intersect_key($working, \array_flip($sector['firms'])));
            $demand = $demands[$sector['good']] ?? null;
            $served = $demand === null || $demand['last_day'] === '' || (float)$demand['last_need'] <= 0 ? null : (float)$demand['last_bought'] / (float)$demand['last_need'];
            if ($served !== null && $served < 0.99) {
                $short[] = "{$info['good']} (" . self::percent($served) . ' gedeckt)';
            }
            $need = $plan['rows'][$key]['home'];
            $rows[] = [
                '_route' => 'wirtschaft/unternehmen/' . $sector['firms'][0], 'sector' => Inline::stack($info['sector'], $info['good']), 'mode' => $sector['mode'] === 'home' ? Service::MODES['home'] : Inline::badge(Service::MODES[$sector['mode']], 'info'),
                'jobs' => $staff < 0.5 ? '' : Inline::stack(self::big($staff), 'rund ' . self::big(\max(1, \round($staff / $info['size']))) . ' Betriebe'),
                'stock' => $info['category'] === 'services' ? '' : ($need > 0 && $stock / $need < 3 ? Inline::badge(self::days($stock, $need), 'warning') : self::days($stock, $need)),
                'price' => $own === [] ? '' : Inline::stack($this->money($c, $main, $own[0]['price']), self::against((float)$own[0]['price'], (float)$sector['price'])),
            ];
        }
        $household = $this->wisim->households()->account($c->state);
        $money = $household === null ? 0.0 : (float)$this->wisim->ledger()->balance($c->state, $household->number, $main)['amount'];
        $notes = \array_filter(\array_map(static fn (string $key, array $s): string => ($s['note'] ?? '') === '' ? '' : Sectors::ALL[$key]['good'] . ': ' . $s['note'], \array_keys($built['sectors']), $built['sectors']));
        $growth = (string)$this->wisim->depth()->setting($c->state, 'populationGrowth');
        $blocks = \array_filter([
            $day === null ? Block::notice('Das Land ist angelegt. Die ersten Zahlen stehen hier nach dem ersten vollen Tag.', 'success') : null,
            Block::tiles([
                ['label' => 'Einwohner', 'value' => self::big($population), 'note' => (float)$growth === 0.0 ? '' : \str_replace('.', ',', $growth) . ' % im Jahr'],
                ['label' => 'Beschäftigte', 'value' => $jobs < 1 ? '' : self::big($jobs), 'note' => $jobs < 1 ? 'ab morgen' : self::percent(\max(0.0, 1 - $jobs / ($population * Service::WORKFORCE))) . ' ohne Arbeit'],
                ['label' => 'Versorgung', 'value' => $day === null ? '' : ($short === [] ? 'Alles da' : \count($short) . ' knapp'), 'note' => $day === null ? 'ab morgen' : 'Einkauf der Haushalte'],
                ['label' => 'Geld der Haushalte', 'value' => self::big($money) . $code, 'note' => 'reicht ' . self::days($money, $plan['consumption'])],
            ]),
            $short === [] ? null : Block::notice('Davon gibt es zu wenig: ' . \implode(', ', $short) . '.', 'warning'),
            $notes === [] ? null : Block::section('Einfuhr', [Block::items(\array_map(static fn (string $note): array => ['title' => $note], \array_values($notes)))], 'Was die Automatik beim Einkauf in Partnerstaaten aufhält.'),
            Block::section('Branchen', [Block::table(['sector' => 'Branche', 'mode' => 'Arbeitet für', 'jobs:num' => 'Beschäftigte', 'stock:num' => 'Vorrat reicht', 'price:num' => 'Preis'], $rows)], 'Ein Unternehmen steht hier für alle Betriebe seiner Branche.'),
        ]);
        if ($c->isGameMaster()) {
            \array_push($blocks, ...$this->controls($c, $built, $growth, $population));
        }

        return new View('Land und Branchen', \array_values($blocks), '', [new Button('Statistik', 'wirtschaft/statistik'), new Button('Haushalte', 'wirtschaft/produktion/haushalte')]);
    }

    /** @param array<string, mixed> $built @return list<Block> */
    private function controls(Context $c, array $built, string $growth, int $population): array
    {
        $rates = $this->rates($c);

        return \array_values(\array_filter([
            $rates === [] ? null : Block::section('Wechselkurse', [Block::table(['currency' => 'Währung', 'now:num' => 'Dein Kurs', 'fair:num' => 'Nach Kaufkraft', 'action' => ''], $rates)], 'Nach Kaufkraft heißt: Dieselben Waren kosten in beiden Ländern im Mittel gleich viel. Ohne Kurs kann dein Land dort nicht einkaufen.'),
            Block::section('Bevölkerung', [Block::form(self::ROUTE, [
                Field::text('population', 'Einwohner', $c->old('population', \number_format($population, 0, ',', '.'), 'people'), ['required' => true, 'max' => 30]),
                self::numberField($c, 'growth', 'Wachstum in Prozent je Jahr', $growth, ['help' => 'Ein Minus davor lässt die Bevölkerung schrumpfen.'], 'people'),
                Field::checkbox('support', 'Die Zentralbank gleicht aus, wenn den Haushalten das Geld ausgeht', $c->error !== null && $c->form() === 'people' ? $c->old('support') === '1' : (bool)($built['support'] ?? false), ['help' => 'Sonst kann die Wirtschaft stehen bleiben, etwa weil Spieler viel sparen.']),
            ], 'Speichern', ['id' => 'people'])], 'Betriebe, Vorräte und Geld wachsen im selben Verhältnis mit.'),
            Block::details('Branchen umstellen', [Block::form(self::ROUTE, \array_map(static fn (string $key, array $s): Field => Field::select('art_' . $key, Sectors::ALL[$key]['sector'] . ' (' . Sectors::ALL[$key]['good'] . ')', Service::MODES, $s['mode']), \array_keys($built['sectors']), $built['sectors']), 'Branchen umstellen', ['id' => 'modes'])]),
            Block::details('Aufbau rückgängig machen', [
                Block::text(\count($this->wisim->nation()->ownFirms($c->state, $built)) . ' Unternehmen aus dem Aufbau gehören noch ganz dem Staat. Sie werden aufgelöst, ihre Angebote verschwinden vom Markt. Ihr Geld geht an die Haushalte. Firmen, an denen Spieler beteiligt sind, bleiben. Ebenso Währung, Bank und Kontobuch. Danach kannst du das Land neu aufbauen.'),
                Block::form(self::ROUTE, [], 'Aufbau auflösen', ['id' => 'dismantle', 'style' => 'danger', 'confirm' => 'Wirklich alle Unternehmen aus dem Aufbau auflösen?']),
            ]),
        ]));
    }

    /** Vorrat einer Ware bei allen heimischen Anbietern. @param list<array<string, mixed>> $offers */
    private function stock(Context $c, string $code, array $offers): float
    {
        $sum = 0.0;
        foreach ($offers as $offer) {
            if ($offer['active'] && $offer['code'] === $code && $offer['unit'] === Sectors::ALL[$code]['unit'] && !$offer['service']) {
                $sum += (float)($this->wisim->market()->available($c->state, $offer) ?? '0');
            }
        }

        return $sum;
    }

    /** Eigene Kurse zu den Währungen der Partner neben dem Vorschlag nach Kaufkraft. @return list<array<string, string|Inline>> */
    private function rates(Context $c): array
    {
        $main = $this->wisim->currencies()->main($c->state);
        $assets = [];
        foreach ($this->wisim->market()->listing($c->state) as $row) {
            $asset = Money::asset($row['unitPrice']);
            if (!$row['own'] && $asset !== $main) {
                $assets[$asset] = true;
            }
        }
        $rows = [];
        foreach (\array_keys($assets) as $asset) {
            $rate = $this->wisim->currencies()->rate($c->state, $asset, $main);
            $fair = $this->wisim->nation()->parity($c->state, $asset);
            if ($rate === null || $fair !== null) {
                $show = fn (string $value): string => '1 ' . $this->code($c, $asset) . ' = ' . CaseForm::number($value) . ' ' . $this->code($c, $main);
                $rows[] = [
                    'currency' => Inline::stack($this->code($c, $asset), $c->stateName(Money::parts($asset)[1])), 'now' => $rate === null ? Inline::badge('Fehlt', 'warning') : $show(Num::plain(Num::round($rate, 6))), 'fair' => $fair === null ? '' : $show($fair),
                    'action' => $fair === null ? Inline::link('Kurs festlegen', 'bank/waehrung') : Inline::post('Übernehmen', self::ROUTE, ['_form' => 'rate', 'asset' => $asset]),
                ];
            }
        }

        return $rows;
    }

    // Speichern

    private function save(Context $c): Response
    {
        $nation = $this->wisim->nation();
        $actor = $this->who($c);
        if ($c->form() === 'build') {
            $wish = $this->wish($c, self::input($c));
            $nation->build($c->state, $actor, $wish, ['code' => $c->post('code'), 'name' => $c->post('name')]);

            return $c->redirect(self::ROUTE, 'Dein Land ist aufgebaut. Ab jetzt läuft die Wirtschaft von selbst.');
        }
        if (!$nation->isBuilt($c->state)) {
            throw new UserError('Dieses Land ist nicht mehr aufgebaut. Bitte lade die Seite neu.');
        }
        switch ($c->form()) {
            case 'people':
                $this->wisim->depth()->save($c->state, ['population' => self::people($c->post('population'), 'population'), 'populationGrowth' => self::growth($c->post('growth'), 'growth'), 'populationRest' => '0', 'nation' => ['support' => $c->post('support') === '1'] + $nation->data($c->state)]);
                $nation->adjust($c->state);

                return $c->redirect(self::ROUTE, 'Die Angaben sind gespeichert. Die Betriebe passen dazu.');
            case 'modes':
                $modes = [];
                foreach (\array_keys(Sectors::ALL) as $code) {
                    $modes[$code] = $c->post('art_' . $code);
                }
                $nation->change($c->state, $actor, $modes);

                return $c->redirect(self::ROUTE, 'Die Branchen sind umgestellt.');
            case 'rate':
                $asset = $c->post('asset');
                $fair = $nation->parity($c->state, $asset) ?? throw new UserError('Für diese Währung gibt es keinen Vorschlag mehr.');
                $this->wisim->currencies()->setRate($c->state, $asset, $this->wisim->currencies()->main($c->state), $fair, 'central_bank', $actor->label);

                return $c->redirect(self::ROUTE, 'Der Kurs gilt ab sofort.');
            case 'dismantle':
                $nation->dismantle($c->state, $actor);

                return $c->redirect(self::ROUTE, 'Der Aufbau ist aufgelöst. Du kannst neu beginnen.');
        }
        throw UserError::notFound('Diese Aktion');
    }

    // Zahlen

    /** Große Zahlen kurz, mit Einheit in der Mehrzahl. */
    private static function big(float $value, string $unit = ''): string
    {
        $decimals = \abs($value) >= 100 ? 0 : (\abs($value) >= 10 ? 1 : 2);
        $text = $value >= 1e6 ? CaseForm::compact($value) : CaseForm::number(\number_format($value, $decimals, '.', ''));

        return $text . ($unit === '' ? '' : ' ' . Unit::of($value === 1.0 ? '1' : '2', $unit));
    }

    /** Preis ohne Kürzel, ab einer Einheit wie Geld mit zwei Stellen. */
    private static function price(float $value): string
    {
        return $value < 1 ? CaseForm::number(\number_format($value, 4, '.', ''), 2) : \number_format($value, $value < 1000 ? 2 : 0, ',', '.');
    }

    private static function percent(float $share): string
    {
        return CaseForm::number(Num::plain(\number_format($share * 100, $share < 0.1 ? 1 : 0, '.', ''))) . ' %';
    }

    private static function days(float $stock, float $daily): string
    {
        $days = $daily <= 0 ? 0 : (int)\round($stock / $daily);

        return $daily <= 0 ? '' : ($days > 99 ? 'über 99 Tage' : ($days === 1 ? '1 Tag' : "{$days} Tage"));
    }

    /** Abstand eines Preises zum Richtpreis. */
    private static function against(float $price, float $base): string
    {
        $gap = $base <= 0 ? 0 : (int)\round(($price / $base - 1) * 100);

        return $gap === 0 ? 'wie geplant' : ($gap > 0 ? "{$gap} % teurer als geplant" : -$gap . ' % günstiger als geplant');
    }
}
