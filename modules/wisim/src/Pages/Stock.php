<?php

declare(strict_types=1);

namespace MuLink\WiSim\Pages;

use MuLink\Bank\Num;
use MuLink\Federation\Address;
use MuLink\Http\Response;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page as View;
use MuLink\Ui\Ui;
use MuLink\WiSim\Stock as Store;

/** Lagerbestände, Bewegungen und der Warenkatalog. */
final class Stock extends Page
{
    public function register(Ui $ui): void
    {
        $this->route($ui, 'lager', $this->show(...), 'stock');
        $this->route($ui, 'lager/waren', $this->goods(...), 'stock');
        $this->route($ui, 'lager/waren/{id}', $this->good(...), 'stock');
        $this->nav($ui, 'stock', 'Lager', 'lager', 'warehouse', 50, ['under' => 'wisim-companies', 'visible' => $this->whenUsed(['stock'])]);
    }

    private function tabs(string $active): Block
    {
        return Block::tabs([
            ['title' => 'Bestände', 'route' => 'wirtschaft/lager', 'active' => $active === 'stock'],
            ['title' => 'Warenkatalog', 'route' => 'wirtschaft/lager/waren', 'active' => $active === 'goods'],
        ]);
    }

    private function show(Context $c): View|Response
    {
        $holders = $this->holders($c, 'wisim.stock');
        if ($c->isPost()) {
            return $this->change($c, $holders);
        }
        $holder = isset($holders[$c->query('inhaber')]) ? $c->query('inhaber') : '';
        $selected = $holder === '' ? \array_keys($holders) : [$holder];
        $page = self::pageNumber($c);
        $stock = $this->wisim->stock()->list($c->state, $selected);
        $names = $this->wisim->names([...$selected, ...\array_column($stock, 'holder_id')]);
        $blocks = \array_filter([$this->tabs('stock'), $this->areaNotice($c, 'stock')]);
        if (\count($holders) > 1) {
            $blocks[] = Block::form('wirtschaft/lager', [Field::select('inhaber', 'Lager von', ['' => 'Alle meine Lager'] + $holders, $holder)], 'Anzeigen', ['method' => 'get', 'compact' => true, 'style' => '']);
        }
        $blocks[] = Block::section('Bestände', [Block::table(['good' => 'Ware', 'holder' => 'Lager', 'quantity:num' => 'Bestand', 'reserved:num' => 'Reserviert', 'available:num' => 'Verfügbar'], \array_map(fn (array $r): array => [
            'good' => Inline::stack($r['name'], $this->wisim->goods()->categoryTitle($c->state, $r['category']) . ($r['origin'] === $c->state->id ? '' : ', Herkunft: ' . $c->stateName($r['origin']))), 'holder' => $names[$r['holder_id']], 'quantity' => self::quantity($r['quantity'], $r['unit']),
            'reserved' => $r['reserved'] === '0' ? '' : self::quantity($r['reserved']), 'available' => self::quantity(Num::plain(Num::of($r['quantity'])->minus(Num::of($r['reserved'])))),
        ], $stock), 'Das Lager ist leer.')]);
        $goods = $this->wisim->goods()->options($c->state, false);
        // Vorausgewählt ist ein Lager, in dem etwas liegt.
        $holder = $holder === '' ? (string)($stock[0]['holder_id'] ?? '') : $holder;
        $first = (string)($stock[0]['good_id'] ?? '');
        if ($holders !== [] && $goods !== [] && $this->wisim->depth()->has($c->state, 'stock')) {
            if ($stock !== []) {
                $blocks[] = Block::details('Ware umlagern', [Block::form('wirtschaft/lager', [
                    $this->pick($c, 'holder', 'Aus dem Lager von', $holders, $holder, 'transfer'), Field::select('good', 'Ware', $goods, $c->old('good', $first, 'transfer'), ['required' => true]), self::numberField($c, 'quantity', 'Menge', '', ['required' => true], 'transfer'),
                    Field::entity('to', 'An', $c->old('to', '', 'transfer'), ['required' => true, 'help' => 'Ein Teilnehmer dieses Staates. An andere Staaten lieferst du über eine Bestellung.']), Field::text('text', 'Anlass', $c->old('text', '', 'transfer'), ['max' => 250]),
                ], 'Umlagern', ['id' => 'transfer'])], $c->form() === 'transfer');
            }
            $official = $this->wisim->depth()->has($c->state, 'production') && !$this->canState($c, 'wisim.stock');
            $blocks[] = Block::details('Bestand von Hand ändern', [
                ...($official ? [Block::notice('Waren entstehen in diesem Staat in Betrieben. Zugänge ohne Beleg bucht deshalb nur die Lagerführung des Staates. Verluste und Schwund kannst du selbst eintragen.')] : []),
                Block::form('wirtschaft/lager', [
                    $this->pick($c, 'holder', 'Lager von', $holders, $holder, 'adjust'), Field::select('good', 'Ware', $goods, $c->old('good', $first, 'adjust'), ['required' => true]),
                    Field::radio('mode', 'Was ist passiert?', ['count' => 'Gezählt: Der Bestand ist genau so hoch', 'in' => 'Zugang: Es kommt etwas dazu', 'out' => 'Verlust: Es fehlt etwas'], $c->old('mode', $official ? 'out' : 'in', 'adjust')),
                    self::numberField($c, 'quantity', 'Menge', '', ['required' => true], 'adjust'), Field::text('text', 'Begründung', $c->old('text', '', 'adjust'), ['required' => true, 'max' => 250]),
                ], 'Buchen', ['id' => 'adjust']),
            ], $c->form() === 'adjust');
        }
        $moves = $this->wisim->stock()->movements($c->state, ['holders' => $selected], self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE);
        $blocks[] = Block::section('Bewegungen', [
            Block::table(['at' => 'Wann', 'good' => 'Ware', 'quantity:num' => 'Menge', 'after:num' => 'Danach', 'text:clear' => 'Beleg'], \array_map(fn (array $m): array => [
                'at' => Inline::time((int)$m['at']), 'good' => Inline::stack($m['name'], $this->name($m['holder_id'])), 'quantity' => (\str_starts_with($m['quantity'], '-') ? '' : '+') . self::quantity($m['quantity'], $m['unit']), 'after' => self::quantity($m['balance_after']),
                'text' => Inline::stack(Store::KINDS[$m['kind']] ?? $m['kind'], $m['case_id'] === null ? $m['text'] : Inline::link($m['text'] ?: 'Vorgang öffnen', 'vorgaenge/' . $m['case_id'])),
            ], \array_slice($moves, 0, self::PER_PAGE)), 'Noch keine Bewegungen.'),
            ...self::pages($page, ($page - 1) * self::PER_PAGE + \count($moves), 'wirtschaft/lager', ['inhaber' => $holder]),
        ]);

        return new View('Lager', \array_values($blocks));
    }

    /** @param array<string, string> $holders */
    private function change(Context $c, array $holders): Response
    {
        if (!$this->wisim->depth()->has($c->state, 'stock')) {
            throw new UserError('Dieser Staat führt kein Lager.');
        }
        $holder = self::picked($c, 'holder', $holders);
        $good = $this->wisim->goods()->get($c->state, $c->post('good'));
        if ($good['service']) {
            throw new UserError('Dienste haben keinen Bestand.', 'good');
        }
        $quantity = self::decimal($c, 'quantity', 'Menge');
        $key = 'ui:' . $c->stepId();
        $back = ['inhaber' => $holder];
        if ($c->form() === 'transfer') {
            $to = CaseForm::resolve($c, $c->post('to'), 'to');
            if ($to->stateId !== $c->state->id) {
                throw new UserError('Umlagern geht nur innerhalb des Staates. Verkaufe die Ware über eine Bestellung.', 'to');
            }
            $this->wisim->stock()->transfer($c->state, $key, $holder, $to->id, $good['id'], $quantity, $c->post('text'), $this->label($c));

            return $c->redirect('wirtschaft/lager', "Die Ware ist umgelagert. Neues Lager: {$to->name}.", $back);
        }
        if ($c->post('text') === '') {
            throw new UserError('Bitte gib eine Begründung an. Sie steht später im Verlauf.', 'text');
        }
        $mode = $c->post('mode');
        if ($mode === 'out' ? !Num::of($quantity)->isPositive() : Num::of($quantity)->isNegative()) {
            throw new UserError('Die Menge muss größer als null sein.', 'quantity');
        }
        $grows = $mode === 'in' || ($mode === 'count' && Num::of($quantity)->isGreaterThan(Num::of($this->wisim->stock()->level($c->state, $holder, $good['id'])['quantity'])));
        if ($grows) {
            $this->demand($c, $this->wisim->stock()->keeper($c->state, $holder), 'wisim.stock', 'Zugänge ohne Beleg bucht in diesem Staat nur die Lagerführung des Staates.');
        }
        if ($mode === 'count') {
            $this->wisim->stock()->inventory($c->state, $key, $holder, $good['id'], $quantity, $c->post('text'), $this->label($c));
        } else {
            $this->wisim->stock()->move($c->state, $key, $holder, $good['id'], $mode === 'in' ? $quantity : Num::of($quantity)->negated(), ['kind' => $mode === 'in' ? 'adjust' : 'loss', 'text' => $c->post('text'), 'actor' => $this->label($c)]);
        }

        return $c->redirect('wirtschaft/lager', 'Der Bestand ist geändert.', $back);
    }

    // Katalog

    private function goods(Context $c): View|Response
    {
        $mayAdd = $this->holders($c, 'wisim.offer') !== [];
        if ($c->isPost('category')) {
            $this->demand($c, $c->state->entityId(), 'wisim.stock');
            if ($c->post('title') === '') {
                throw new UserError('Bitte gib der Warengruppe einen Namen.', 'title');
            }
            $this->wisim->goods()->category($c->state, Address::slug($c->post('title')), \mb_substr($c->post('title'), 0, 60));

            return $c->redirect('wirtschaft/lager/waren', 'Die Warengruppe steht jetzt zur Auswahl.');
        }
        if ($c->isPost()) {
            if (!$mayAdd) {
                throw UserError::denied('Waren legt an, wer für sich oder ein Unternehmen Angebote führt.');
            }
            $id = $this->wisim->goods()->create($c->state, $c->post('name'), $c->post('unit'), $c->post('category'), $c->post('service') === '1', '', $c->post('description'), $c->isGameMaster() ? null : $c->actor());

            return $c->redirect('wirtschaft/lager/waren', $this->wisim->goods()->name($c->state, $id) . ' steht jetzt im Katalog.');
        }
        $filter = ['search' => $c->query('suche'), 'category' => $c->query('gruppe')];
        $categories = $this->wisim->goods()->categories($c->state);
        $goods = $this->wisim->goods()->all($c->state, $filter);
        $page = self::pageNumber($c);
        $edit = $this->canState($c, 'wisim.stock');
        $blocks = [
            $this->tabs('goods'),
            Block::form('wirtschaft/lager/waren', [Field::make('search', 'suche', 'Suche', $filter['search']), Field::select('gruppe', 'Warengruppe', ['' => 'Alle'] + $categories, $filter['category'])], 'Anzeigen', ['method' => 'get', 'compact' => true, 'style' => '']),
            Block::table(['name' => 'Ware', 'unit' => 'Einheit', 'category:clear' => 'Warengruppe', 'origin' => 'Herkunft'], \array_map(fn (array $g): array => [
                'name' => $g['name'], 'unit' => $g['unit'], 'category' => ($categories[$g['category']] ?? $g['category']) . ($g['service'] ? ', Dienst' : ''), 'origin' => $c->stateName($g['origin']),
            ] + ($edit ? ['_route' => 'wirtschaft/lager/waren/' . $g['id']] : []), \array_slice($goods, ($page - 1) * self::PER_PAGE, self::PER_PAGE)), 'Keine Waren gefunden.'),
            ...self::pages($page, \count($goods), 'wirtschaft/lager/waren', ['suche' => $filter['search'], 'gruppe' => $filter['category']]),
        ];
        if ($mayAdd) {
            $blocks[] = Block::section('Neue Ware', [Block::form('wirtschaft/lager/waren', [...$this->goodFields($c, $categories), Field::checkbox('service', 'Dienstleistung ohne Lager', $c->old('service', '', 'good') === '1')], 'Ware anlegen', ['id' => 'good'])]);
        }
        if ($edit) {
            $blocks[] = Block::details('Neue Warengruppe', [Block::form('wirtschaft/lager/waren', [Field::text('title', 'Name', $c->old('title', '', 'category'), ['required' => true, 'max' => 60])], 'Warengruppe anlegen', ['id' => 'category'])], $c->form() === 'category');
        }

        return new View('Warenkatalog', $blocks, 'Waren aus anderen Staaten kommen mit der ersten Lieferung von selbst dazu.', [], ['wirtschaft/lager' => 'Lager']);
    }

    /** @param array<string, string> $categories @param array<string, mixed> $good @return list<Field> */
    private function goodFields(Context $c, array $categories, array $good = []): array
    {
        return [
            Field::text('name', 'Bezeichnung', $c->old('name', $good['name'] ?? '', 'good'), ['required' => true, 'max' => 120]), Field::text('unit', 'Einheit', $c->old('unit', $good['unit'] ?? '', 'good'), ['required' => true, 'max' => 30, 'placeholder' => 'Kiste, Tonne, Stück']),
            Field::select('category', 'Warengruppe', $categories, $c->old('category', $good['category'] ?? 'other', 'good'), ['help' => 'Steuern, Zölle und Sanktionen gelten je Warengruppe.']), Field::textarea('description', 'Beschreibung', $c->old('description', $good['description'] ?? '', 'good'), ['max' => 3000, 'rows' => 3]),
        ];
    }

    private function good(Context $c): View|Response
    {
        $good = $this->wisim->goods()->get($c->state, $c->param('id'));
        $this->demand($c, $c->state->entityId(), 'wisim.stock', 'Den Katalog pflegt die Lagerführung des Staates.');
        if ($c->isPost()) {
            $this->wisim->goods()->update($c->state, $good['id'], $c->post('name'), $c->post('unit'), $c->post('category'), $c->post('description'), $c->post('active') === '1');

            return $c->redirect('wirtschaft/lager/waren', 'Die Änderungen sind gespeichert.');
        }

        return new View($good['name'], [Block::form('wirtschaft/lager/waren/' . $good['id'], [
            ...$this->goodFields($c, $this->wisim->goods()->categories($c->state), $good), Field::checkbox('active', 'Im Katalog anzeigen', $c->error === null ? (bool)$good['active'] : $c->old('active') === '1'),
        ], 'Speichern', ['id' => 'good', 'cancel' => 'wirtschaft/lager/waren'])], 'Herkunft: ' . $c->stateName($good['origin']) . '. Bestellungen und Bestände bleiben unverändert.', [], ['wirtschaft/lager' => 'Lager', 'wirtschaft/lager/waren' => 'Warenkatalog']);
    }
}
