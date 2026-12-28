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

/** Betriebe, Rezepte und der Bedarf der Haushalte. */
final class Production extends Page
{
    public function register(Ui $ui): void
    {
        $this->route($ui, 'produktion', $this->list(...), 'production');
        $this->route($ui, 'produktion/betriebe/neu', $this->edit(...), 'production');
        $this->route($ui, 'produktion/betriebe/{id}', $this->plant(...), 'production');
        $this->route($ui, 'produktion/betriebe/{id}/bearbeiten', $this->edit(...), 'production');
        $this->route($ui, 'produktion/rezepte', $this->recipes(...), 'production');
        $this->route($ui, 'produktion/rezepte/neu', $this->recipe(...), 'production');
        $this->route($ui, 'produktion/rezepte/{id}', $this->recipe(...), 'production');
        $this->route($ui, 'produktion/haushalte', $this->households(...), 'production');
        $this->nav($ui, 'production', 'Produktion', 'produktion', 'industry', 60, ['under' => 'wisim-companies', 'visible' => $this->whenUsed(['production', 'automation'])]);
    }

    private function tabs(string $active): Block
    {
        return Block::tabs([
            ['title' => 'Betriebe', 'route' => 'wirtschaft/produktion', 'active' => $active === 'plants'],
            ['title' => 'Rezepte', 'route' => 'wirtschaft/produktion/rezepte', 'active' => $active === 'recipes'],
            ['title' => 'Haushalte', 'route' => 'wirtschaft/produktion/haushalte', 'active' => $active === 'households'],
        ]);
    }

    /** @param list<array{good: string, quantity: string}> $rows */
    private function goodsText(Context $c, array $rows, int $batches = 1): string
    {
        return \implode(', ', \array_map(function (array $r) use ($c, $batches): string {
            $good = $this->wisim->goods()->find($c->state, $r['good']);

            return self::quantity(Num::plain(Num::of($r['quantity'])->multipliedBy($batches)), (string)($good['unit'] ?? '')) . ' ' . ($good['name'] ?? $r['good']);
        }, $rows));
    }

    /** Liest die Waren vieler Rezepte auf einmal. @param list<array<string, mixed>> $recipes */
    private function loadGoods(Context $c, array $recipes): void
    {
        $ids = [];
        foreach ($recipes as $recipe) {
            \array_push($ids, ...\array_column($recipe['inputs'], 'good'), ...\array_column($recipe['outputs'], 'good'));
        }
        $this->wisim->goods()->load($c->state, $ids);
    }

    private static function hours(int $hours): string
    {
        return $hours % 24 === 0 ? ($hours === 24 ? '1 Tag' : $hours / 24 . ' Tage') : ($hours === 1 ? '1 Stunde' : "{$hours} Stunden");
    }

    // Betriebe

    private function list(Context $c): View
    {
        $companies = $this->holders($c, 'wisim.produce', ['company', 'bank']);
        $plants = $this->wisim->production()->plants($c->state, $c->isGameMaster() ? null : \array_keys($companies));
        $running = \array_column($this->wisim->production()->runs($c->state, null, true, 1000), null, 'plant_id');
        $page = self::pageNumber($c);
        $runs = $this->wisim->production()->runs($c->state, $c->isGameMaster() ? null : \array_keys($companies), false, self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE);
        $this->loadGoods($c, \array_column($runs, 'recipe'));
        $names = $this->wisim->names(\array_column($plants, 'company_id'));
        $blocks = \array_filter([$this->tabs('plants'), $this->areaNotice($c, 'production')]);
        $blocks[] = Block::table(['name' => 'Betrieb', 'recipe' => 'Stellt her', 'mode' => 'Lauf', 'status:clear' => 'Stand'], \array_map(static function (array $p) use ($running, $names): array {
            $run = $running[$p['id']] ?? null;

            return [
                '_route' => 'wirtschaft/produktion/betriebe/' . $p['id'], 'name' => Inline::stack($p['name'], $names[$p['company_id']]), 'recipe' => $p['recipe_name'], 'mode' => $p['auto'] ? 'automatisch' : 'von Hand',
                'status' => !$p['active'] ? Inline::badge('Stillgelegt') : ($run !== null ? Inline::row(Inline::badge('Läuft bis', 'info'), Inline::time((int)$run['due_at'])) : ($p['note'] !== null ? Inline::badge($p['note'], 'warning') : Inline::badge('Bereit', 'success'))),
            ];
        }, $plants), $companies === [] ? 'Betriebe gehören Unternehmen. Gründe eines oder lass dir ein Amt geben.' : 'Noch keine Betriebe.');
        $blocks[] = Block::section('Läufe', [
            Block::table(['at' => 'Beginn', 'plant' => 'Betrieb', 'recipe' => 'Herstellung', 'wage:num' => 'Löhne', 'status:clear' => 'Stand'], \array_map(fn (array $r): array => $this->runRow($c, $r), \array_slice($runs, 0, self::PER_PAGE)), 'Noch keine Läufe.'),
            ...self::pages($page, ($page - 1) * self::PER_PAGE + \count($runs), 'wirtschaft/produktion'),
        ]);

        return new View('Produktion', \array_values($blocks), '', $companies === [] ? [] : [new Button('Neuer Betrieb', 'wirtschaft/produktion/betriebe/neu', [], 'plus', true)]);
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private function runRow(Context $c, array $r): array
    {
        $main = $this->wisim->currencies()->main($c->state);

        return [
            'at' => Inline::time((int)$r['started_at']), 'plant' => $r['plant_name'], 'recipe' => Inline::stack($this->goodsText($c, $r['recipe']['outputs'], (int)$r['batches']), $r['recipe']['inputs'] === [] ? null : 'aus ' . $this->goodsText($c, $r['recipe']['inputs'], (int)$r['batches'])),
            'wage' => $r['wage'] === '0' || $main === '' ? '' : $this->money($c, $main, $r['wage']), 'status' => $r['status'] === 'running' ? Inline::row(Inline::badge('Läuft bis', 'info'), Inline::time((int)$r['due_at'])) : Inline::badge('Fertig', 'success'),
        ];
    }

    private function plant(Context $c): View|Response
    {
        $plant = $this->wisim->production()->plant($c->state, $c->param('id'));
        $this->demand($c, $plant['company_id'], 'wisim.produce', 'Betriebe steuert, wer beim Unternehmen ein passendes Amt hat.');
        $route = 'wirtschaft/produktion/betriebe/' . $plant['id'];
        $recipe = $this->wisim->production()->recipe($c->state, $plant['recipe_id']);
        if ($c->isPost('start')) {
            if (!$this->wisim->depth()->has($c->state, 'production')) {
                throw new UserError('Die Produktion ist in diesem Staat ausgeschaltet.');
            }
            $this->wisim->production()->start($c->state, $plant['id'], (int)$c->post('batches'), $this->label($c));

            return $c->redirect($route, 'Der Lauf hat begonnen. Die Ware ist in ' . self::hours((int)$recipe['hours']) . ' fertig.');
        }
        $runs = \array_values(\array_filter($this->wisim->production()->runs($c->state, [$plant['company_id']], false, 200), static fn (array $r): bool => $r['plant_id'] === $plant['id']));
        $running = \array_values(\array_filter($runs, static fn (array $r): bool => $r['status'] === 'running'))[0] ?? null;
        $blocks = \array_filter([$this->areaNotice($c, 'production')]);
        $main = $this->wisim->currencies()->main($c->state);
        $blocks[] = Block::facts([
            'Unternehmen' => Inline::link($this->name($plant['company_id']), 'wirtschaft/unternehmen/' . $plant['company_id']), 'Rezept' => $recipe['name'], 'Einsatz je Ansatz' => $this->goodsText($c, $recipe['inputs']), 'Ergebnis je Ansatz' => $this->goodsText($c, $recipe['outputs']),
            'Lohn je Ansatz' => $recipe['wage'] === '0' || $main === '' ? '' : $this->money($c, $main, $recipe['wage']), 'Dauer' => self::hours((int)$recipe['hours']), 'Kapazität' => $plant['capacity'] . ' Ansätze je Lauf', 'Lauf' => $plant['auto'] ? 'automatisch' : 'von Hand',
            'Lagergrenze' => $plant['stock_limit'] === null ? '' : self::quantity($plant['stock_limit']),
        ]);
        if ($running !== null) {
            $blocks[] = Block::notice('Gerade entstehen ' . $this->goodsText($c, $running['recipe']['outputs'], (int)$running['batches']) . '. Fertig am ' . $c->date((int)$running['due_at'], true) . ' Uhr.');
        } elseif ($plant['active'] && $this->wisim->depth()->has($c->state, 'production')) {
            [$possible, $note] = $this->wisim->production()->possible($c->state, $plant, $recipe);
            if ($note !== '') {
                $blocks[] = Block::notice($note . ($possible > 0 ? " Möglich sind {$possible} Ansätze." : ''), 'warning');
            }
            if ($possible > 0) {
                $blocks[] = Block::section('Lauf starten', [Block::form($route, [Field::make('number', 'batches', 'Ansätze', $c->old('batches', (string)$possible), ['required' => true, 'min' => 1, 'max' => $possible])], 'Herstellung starten', ['id' => 'start'])], 'Rohstoffe und Löhne gehen sofort ab. Die Ware kommt am Ende ins Lager.');
            }
        }
        $blocks[] = Block::section('Läufe', [Block::table(['at' => 'Beginn', 'recipe' => 'Herstellung', 'wage:num' => 'Löhne', 'status:clear' => 'Stand'], \array_map(fn (array $r): array => $this->runRow($c, $r), \array_slice($runs, 0, self::PER_PAGE)), 'Noch keine Läufe.')]);

        return new View($plant['name'], \array_values($blocks), '', [new Button('Bearbeiten', $route . '/bearbeiten', [], 'pen')], ['wirtschaft/produktion' => 'Produktion']);
    }

    private function edit(Context $c): View|Response
    {
        $plant = $c->param('id') === '' ? null : $this->wisim->production()->plant($c->state, $c->param('id'));
        $companies = $this->holders($c, 'wisim.produce', ['company', 'bank']);
        if ($plant !== null) {
            $this->demand($c, $plant['company_id'], 'wisim.produce');
        } elseif ($companies === []) {
            throw UserError::denied('Betriebe gehören Unternehmen. Gründe eines oder lass dir ein Amt geben.');
        }
        $recipes = \array_column($this->wisim->production()->recipes($c->state), 'name', 'id');
        if ($plant !== null) {
            $recipes += [$plant['recipe_id'] => $plant['recipe_name']];
        }
        if ($c->isPost()) {
            $company = $plant['company_id'] ?? self::picked($c, 'company', $companies);
            $id = $this->wisim->production()->savePlant($c->state, $plant['id'] ?? null, $company, [
                'name' => $c->post('name'), 'recipe' => self::picked($c, 'recipe', $recipes), 'capacity' => (int)$c->post('capacity'), 'auto' => $c->post('auto') === '1', 'stockLimit' => self::decimal($c, 'stockLimit', 'Lagergrenze', false), 'active' => $plant === null || $c->post('active') === '1',
            ]);

            return $c->redirect('wirtschaft/produktion/betriebe/' . $id, 'Der Betrieb ist gespeichert.');
        }
        $crumbs = ['wirtschaft/produktion' => 'Produktion'];
        if ($recipes === []) {
            return new View('Neuer Betrieb', [Block::notice('Es gibt noch kein Rezept. Zuerst legt der Staat fest, was sich wie herstellen lässt.', 'info', $this->canState($c, 'wisim.produce') ? new Button('Rezept anlegen', 'wirtschaft/produktion/rezepte/neu') : null)], '', [], $crumbs);
        }
        $flag = static fn (string $name, bool $stored): bool => $c->error === null ? $stored : $c->old($name) === '1';

        return new View($plant === null ? 'Neuer Betrieb' : $plant['name'], [Block::form('wirtschaft/produktion/betriebe/' . ($plant === null ? 'neu' : $plant['id'] . '/bearbeiten'), [
            ...($plant === null ? [$this->pick($c, 'company', 'Unternehmen', $companies, $c->query('firma'))] : []), Field::text('name', 'Name', $c->old('name', $plant['name'] ?? ''), ['required' => true, 'max' => 120, 'placeholder' => 'Brauhaus am Hafen']),
            Field::select('recipe', 'Rezept', $recipes, $c->old('recipe', $plant['recipe_id'] ?? '')), Field::make('number', 'capacity', 'Ansätze je Lauf', $c->old('capacity', (string)($plant['capacity'] ?? '1')), ['required' => true, 'min' => 1, 'max' => 1000000]),
            Field::checkbox('auto', 'Automatisch weiterproduzieren', $flag('auto', (bool)($plant['auto'] ?? false)), ['help' => 'Startet einen neuen Lauf, sobald der letzte fertig ist und Rohstoffe und Löhne reichen.']), self::numberField($c, 'stockLimit', 'Anhalten, wenn so viel im Lager liegt', (string)($plant['stock_limit'] ?? ''), ['help' => 'Leer bedeutet: ohne Grenze.']),
            ...($plant === null ? [] : [Field::checkbox('active', 'In Betrieb', $flag('active', (bool)$plant['active']))]),
        ], 'Speichern', ['cancel' => $plant === null ? 'wirtschaft/produktion' : 'wirtschaft/produktion/betriebe/' . $plant['id']])], '', [], $crumbs + ($plant === null ? [] : ['wirtschaft/produktion/betriebe/' . $plant['id'] => $plant['name']]));
    }

    // Rezepte

    private function recipes(Context $c): View
    {
        $main = $this->wisim->currencies()->main($c->state);
        $edit = $this->canState($c, 'wisim.produce');
        $recipes = $this->wisim->production()->recipes($c->state, !$edit);
        $this->loadGoods($c, $recipes);

        return new View('Rezepte', [$this->tabs('recipes'), Block::table(['name' => 'Rezept', 'inputs' => 'Einsatz', 'outputs' => 'Ergebnis', 'hours' => 'Dauer', 'wage:num' => 'Lohn'], \array_map(fn (array $r): array => [
            'name' => $r['active'] ? $r['name'] : Inline::row($r['name'], Inline::badge('Abgeschaltet')), 'inputs' => $this->goodsText($c, $r['inputs']) ?: 'nichts', 'outputs' => $this->goodsText($c, $r['outputs']), 'hours' => self::hours((int)$r['hours']),
            'wage' => $main === '' || $r['wage'] === '0' ? '' : $this->money($c, $main, $r['wage']),
        ] + ($edit ? ['_route' => 'wirtschaft/produktion/rezepte/' . $r['id']] : []), $recipes), 'Noch keine Rezepte.')], 'Mengen und Löhne gelten je Ansatz.', $edit ? [new Button('Neues Rezept', 'wirtschaft/produktion/rezepte/neu', [], 'plus', true)] : []);
    }

    private function recipe(Context $c): View|Response
    {
        $this->demand($c, $c->state->entityId(), 'wisim.produce', 'Rezepte legt die Spielleitung oder ein Amt beim Staat fest.');
        $recipe = $c->param('id') === '' ? null : $this->wisim->production()->recipe($c->state, $c->param('id'));
        $goods = [];
        foreach ($this->wisim->goods()->all($c->state, ['services' => false]) as $good) {
            $goods[] = ['value' => $good['id'], 'title' => "{$good['name']} ({$good['unit']})"];
        }
        $columns = [['name' => 'good', 'type' => 'choice', 'title' => 'Ware', 'options' => $goods], ['name' => 'quantity', 'type' => 'decimal', 'title' => 'Menge']];
        $lists = [['name' => 'inputs', 'type' => 'list', 'title' => 'Einsatz je Ansatz', 'fields' => $columns, 'help' => 'Ohne Einsatz entsteht die Ware aus dem Nichts, etwa im Bergbau.'], ['name' => 'outputs', 'type' => 'list', 'title' => 'Ergebnis je Ansatz', 'required' => true, 'fields' => $columns]];
        if ($c->isPost()) {
            $data = CaseForm::data($c, $lists);
            foreach (['inputs', 'outputs'] as $name) {
                foreach ($data[$name] ?? [] as $row) {
                    if (!isset($row['good'], $row['quantity'])) {
                        throw new UserError('Bitte gib in jeder Zeile Ware und Menge an.', $name);
                    }
                }
            }
            $this->wisim->production()->saveRecipe($c->state, $recipe['id'] ?? null, $c->post('name'), $data['inputs'] ?? [], $data['outputs'] ?? [], (int)$c->post('hours'), self::decimal($c, 'wage', 'Lohn je Ansatz', false) ?: '0', $recipe === null || $c->post('active') === '1');

            return $c->redirect('wirtschaft/produktion/rezepte', 'Das Rezept ist gespeichert.');
        }
        $crumbs = ['wirtschaft/produktion' => 'Produktion', 'wirtschaft/produktion/rezepte' => 'Rezepte'];
        if ($goods === []) {
            return new View('Neues Rezept', [Block::notice('Im Katalog steht noch keine Ware.', 'info', new Button('Waren anlegen', 'wirtschaft/lager/waren'))], '', [], $crumbs);
        }
        $main = $this->wisim->currencies()->main($c->state);

        return new View($recipe['name'] ?? 'Neues Rezept', [Block::form('wirtschaft/produktion/rezepte/' . ($recipe['id'] ?? 'neu'), [
            Field::text('name', 'Name', $c->old('name', $recipe['name'] ?? ''), ['required' => true, 'max' => 120, 'placeholder' => 'Bier brauen']), ...CaseForm::fields($c, $lists, $recipe === null ? [] : ['inputs' => $recipe['inputs'], 'outputs' => $recipe['outputs']]),
            Field::make('number', 'hours', 'Dauer in Stunden', $c->old('hours', (string)($recipe['hours'] ?? '24')), ['required' => true, 'min' => 1, 'max' => 8760]),
            self::numberField($c, 'wage', 'Lohn je Ansatz' . ($main === '' ? '' : ' in ' . Money::parts($main)[0]), (string)($recipe['wage'] ?? '0'), ['help' => 'Geht beim Start an die Haushalte.']),
            ...($recipe === null ? [] : [Field::checkbox('active', 'Für neue Betriebe anbieten', $c->error === null ? (bool)$recipe['active'] : $c->old('active') === '1')]),
        ], 'Rezept speichern', ['cancel' => 'wirtschaft/produktion/rezepte'])], $recipe === null ? '' : 'Laufende Herstellungen behalten ihr altes Rezept.', [], $crumbs);
    }

    // Haushalte

    private function households(Context $c): View|Response
    {
        $edit = $this->canState($c, 'wisim.produce');
        $households = $this->wisim->households();
        $depth = $this->wisim->depth();
        $route = 'wirtschaft/produktion/haushalte';
        $targets = [];
        foreach ($this->wisim->goods()->categories($c->state) as $code => $title) {
            $targets['Warengruppen']["category:{$code}"] = "Irgendetwas aus: {$title}";
        }
        foreach ($this->wisim->goods()->options($c->state) as $group => $goods) {
            foreach ($goods as $id => $title) {
                $targets[$group]["good:{$id}"] = $title;
            }
        }
        if ($c->isPost()) {
            $this->demand($c, $c->state->entityId(), 'wisim.produce');
            if ($c->form() === 'demand') {
                [$kind, $target] = \explode(':', self::picked($c, 'target', $targets), 2);
                $households->saveDemand($c->state, $kind, $target, self::decimal($c, 'perCapita', 'Menge'), self::decimal($c, 'priceMax', 'Höchstpreis', false));

                return $c->redirect($route, 'Der Bedarf ist gespeichert. Die Haushalte kaufen täglich ein.');
            }
            if ($c->form() === 'remove') {
                $households->removeDemand($c->state, $c->post('id'));

                return $c->redirect($route, 'Der Bedarf ist entfernt.');
            }
            $spending = self::decimal($c, 'publicSpending', 'Staatsausgaben');
            if (Num::of($spending)->isNegative() || Num::of($spending)->isGreaterThan(100)) {
                throw new UserError('Möglich sind 0 bis 100 Prozent.', 'publicSpending');
            }
            $depth->save($c->state, ['population' => \max(0, \min(2000000000, (int)$c->post('population'))), 'publicSpending' => $spending]);

            return $c->redirect($route, 'Die Angaben sind gespeichert.');
        }
        $account = $households->account($c->state);
        $demands = $households->demands($c->state);
        $this->wisim->goods()->load($c->state, \array_column(\array_filter($demands, static fn (array $d): bool => $d['target_kind'] === 'good'), 'target'));
        $main = $this->wisim->currencies()->main($c->state);
        $population = (int)$depth->setting($c->state, 'population');
        $blocks = \array_filter([$this->tabs('households'), $this->areaNotice($c, 'automation')]);
        if ($account === null) {
            $blocks[] = Block::notice('Die Haushalte haben noch kein Konto. Ohne Konto bekommen sie keinen Lohn und kaufen nichts.', 'warning', $c->isGameMaster() ? new Button('Einrichten', 'wirtschaft/einstellungen') : null);
        } else {
            $blocks[] = Block::tiles([['label' => 'Einwohner', 'value' => \number_format($population, 0, ',', '.')], ['label' => 'Geld der Haushalte', 'value' => $this->money($c, $main, $this->wisim->ledger()->balance($c->state, $account->number, $main)['amount'])]]);
        }
        $blocks[] = Block::section('Täglicher Bedarf', [Block::table(['target' => 'Bedarf', 'per:num' => 'Je Einwohner und Tag', 'most:num' => 'Höchstpreis', 'need:num' => 'Zuletzt gebraucht', 'bought:num' => 'Davon gekauft', 'action' => ''], \array_map(fn (array $d): array => [
            'target' => $d['target_kind'] === 'good' ? $this->wisim->goods()->name($c->state, $d['target']) : $this->wisim->goods()->categoryTitle($c->state, $d['target']), 'per' => self::quantity($d['per_capita']), 'most' => $d['price_max'] === null ? 'üblich' : $this->money($c, $main, $d['price_max']), 'need' => $d['last_day'] === '' ? '' : self::quantity($d['last_need']),
            'bought' => $d['last_day'] === '' ? '' : (Num::of($d['last_bought'])->isLessThan(Num::of($d['last_need'])) ? Inline::badge(self::quantity($d['last_bought']), 'warning') : self::quantity($d['last_bought'])), 'action' => $edit ? Inline::post('Entfernen', $route, ['_form' => 'remove', 'id' => $d['id']], 'danger') : '',
        ], $demands), 'Noch kein Bedarf eingetragen.')], 'Die Haushalte kaufen von oben nach unten, solange ihr Geld reicht, und je Ware beim günstigsten Anbieter im eigenen Staat. Was weit über dem üblichen Preis liegt, lassen sie stehen.');
        if ($edit) {
            $blocks[] = Block::section('Bedarf eintragen', [Block::form($route, [
                Field::select('target', 'Was brauchen die Einwohner?', $targets, $c->old('target', '', 'demand'), ['required' => true]), self::numberField($c, 'perCapita', 'Menge je Einwohner und Tag', '', ['required' => true, 'placeholder' => '0,05'], 'demand'),
                self::numberField($c, 'priceMax', 'Höchstpreis je Einheit', '', ['help' => 'Leer: Die Haushalte zahlen höchstens das Dreifache dessen, was sie in den letzten 30 Tagen im Schnitt bezahlt haben. Fantasiepreise, die nicht zu ihrem Geld passen, lehnen sie auch bei neuen Waren ab.'], 'demand'),
            ], 'Bedarf speichern', ['id' => 'demand'])]);
            $blocks[] = Block::section('Einwohner und Staat', [Block::form($route, [
                Field::make('number', 'population', 'Einwohner', $c->old('population', (string)$population, 'people'), ['required' => true, 'min' => 0, 'max' => 2000000000]),
                self::numberField($c, 'publicSpending', 'Staatsausgaben in Prozent der Staatskasse je Tag', (string)$depth->setting($c->state, 'publicSpending'), ['help' => 'Der Staat gibt täglich diesen Teil seines Guthabens an die Haushalte zurück, etwa als Gehälter.'], 'people'),
            ], 'Speichern', ['id' => 'people'])]);
        }

        return new View('Haushalte', \array_values($blocks), 'Löhne fließen an die Haushalte, die Haushalte kaufen am heimischen Markt. So bleibt das Geld im Umlauf.', [], ['wirtschaft/produktion' => 'Produktion']);
    }
}
