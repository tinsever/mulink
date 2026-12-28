<?php

declare(strict_types=1);

namespace MuLink\WiSim\Pages;

use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Http\Response;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page as View;
use MuLink\Ui\Ui;
use MuLink\WiSim\Statistics as Stats;
use MuLink\WiSim\Unit;

/** Marktplatz mit eigenen und fremden Angeboten, dazu die Pflege der eigenen Preisliste. */
final class Market extends Page
{
    public function register(Ui $ui): void
    {
        $this->route($ui, 'markt', $this->list(...), 'market', ['public' => true]);
        $this->route($ui, 'markt/{key}', $this->offer(...), 'market', ['public' => true]);
        $this->route($ui, 'angebote', $this->own(...), 'market');
        $this->route($ui, 'angebote/neu', $this->edit(...), 'market');
        $this->route($ui, 'angebote/{id}', $this->edit(...), 'market');
        $this->nav($ui, 'market', 'Markt', 'markt', 'store', 20, ['public' => true]);
        $ui->extend('entity', function (Context $c, \MuLink\Identity\Entity $entity): array {
            if (!$this->wisim->isEnabled($c->state)) {
                return [];
            }

            return $this->wisim->reading(function () use ($c, $entity): array {
                $offers = $this->wisim->market()->listing($c->state, ['seller' => $entity->id]);

                return $offers === [] ? [] : [Block::section('Angebote', [$this->table($c, \array_slice($offers, 0, 20), false)])];
            });
        });
    }

    private function tabs(Context $c, string $active): Block
    {
        return Block::tabs([
            ['title' => 'Alle Angebote', 'route' => 'wirtschaft/markt', 'active' => $active === 'market'],
            ['title' => 'Meine Angebote', 'route' => 'wirtschaft/angebote', 'active' => $active === 'own', 'count' => \count($this->wisim->market()->offers($c->state, ['sellers' => \array_keys($this->holders($c, 'wisim.offer')), 'active' => true]))],
        ]);
    }

    /** @param list<array<string, mixed>> $offers */
    private function table(Context $c, array $offers, bool $withSeller = true): Block
    {
        return Block::table(['name' => 'Ware'] + ($withSeller ? ['seller' => 'Verkäufer'] : []) + ['price:num' => 'Preis', 'available:num' => 'Verfügbar'], \array_map(fn (array $o): array => [
            '_route' => 'wirtschaft/markt/' . $o['key'], 'name' => Inline::stack($o['name'], $this->wisim->goods()->categoryTitle($c->state, $o['category'])),
            'seller' => Inline::stack($o['sellerName'], $c->stateName($o['state'])), 'price' => Inline::stack($this->sum($c, $o['unitPrice']), 'je ' . $o['unit']),
            'available' => $o['available'] === null ? ($o['service'] ? 'nach Absprache' : 'auf Anfrage') : ($o['available'] === '0' ? Inline::badge('ausverkauft', 'warning') : self::quantity($o['available'], $o['unit'])),
        ], $offers), 'Keine passenden Angebote.');
    }

    private function list(Context $c): View
    {
        $filter = ['search' => $c->query('suche'), 'category' => $c->query('gruppe'), 'origin' => $c->query('staat')];
        $offers = $this->wisim->market()->listing($c->state, $filter);
        $page = self::pageNumber($c);
        $states = [];
        foreach ($filter['origin'] === '' && $filter['search'] === '' && $filter['category'] === '' ? $offers : $this->wisim->market()->listing($c->state) as $offer) {
            $states[$offer['state']] ??= $c->stateName($offer['state']);
        }

        return new View('Markt', [
            $this->tabs($c, 'market'),
            Block::form('wirtschaft/markt', [
                Field::make('search', 'suche', 'Suche', $filter['search'], ['placeholder' => 'Ware oder Verkäufer']),
                Field::select('gruppe', 'Warengruppe', ['' => 'Alle'] + $this->wisim->goods()->categories($c->state), $filter['category']),
                Field::select('staat', 'Staat', ['' => 'Alle'] + $states, $filter['origin']),
            ], 'Anzeigen', ['method' => 'get', 'compact' => true, 'style' => '']),
            $this->table($c, \array_slice($offers, ($page - 1) * self::PER_PAGE, self::PER_PAGE)),
            ...self::pages($page, \count($offers), 'wirtschaft/markt', ['suche' => $filter['search'], 'gruppe' => $filter['category'], 'staat' => $filter['origin']]),
        ], 'Angebote aus dem eigenen Staat und von verbundenen Staaten.', [new Button('Freie Bestellung', 'wirtschaft/bestellungen/neu')]);
    }

    private function offer(Context $c): View|Response
    {
        $offer = $this->wisim->market()->listed($c->state, $c->param('key'));
        $route = 'wirtschaft/markt/' . $offer['key'];
        $buyers = $c->principalOptions('trade.order.open');
        unset($buyers[$offer['seller']]);
        if ($c->isPost()) {
            $buyer = self::picked($c, 'buyer', $buyers);
            $case = $this->wisim->market()->order($c->state, $c->actor(), $buyer, $offer, self::decimal($c, 'quantity', 'Menge'), \array_filter([
                'requestedDelivery' => $c->post('requestedDelivery'), 'deliverTo' => $c->post('deliverTo'), 'remarks' => $c->post('remarks'),
            ], static fn (string $v): bool => $v !== '') + ['partialDelivery' => $c->post('partialDelivery') === '1', 'step' => $c->stepId()]);

            return $this->done($c, 'wirtschaft/bestellungen/' . $case->id, $case, 'Die Bestellung ist beim Verkäufer.');
        }
        $blocks = [];
        if ($offer['description'] !== '') {
            $blocks[] = Block::text($offer['description']);
        }
        $blocks[] = Block::facts([
            'Preis' => $this->sum($c, $offer['unitPrice']) . ' je ' . $offer['unit'] . ', netto', 'Verkäufer' => self::entityLink($offer['seller'], $offer['sellerName']), 'Staat' => $c->stateName($offer['state']), 'Warengruppe' => $this->wisim->goods()->categoryTitle($c->state, $offer['category']),
            'Herkunft' => $c->stateName($offer['origin']), 'Mindestmenge' => $offer['minQuantity'] === '0' ? '' : self::quantity($offer['minQuantity'], $offer['unit']), 'Verfügbar' => $offer['available'] === null ? '' : self::quantity($offer['available'], $offer['unit']),
            'Lieferzeit' => $offer['deliveryDays'] === null ? '' : ($offer['deliveryDays'] === 1 ? '1 Tag' : $offer['deliveryDays'] . ' Tage'), 'Stand' => Inline::time($offer['at']),
        ]);
        $duty = $offer['own'] ? '0' : $this->wisim->customs()->rate($c->state, 'import', $offer['category'], $offer['state']);
        if ($duty !== '0') {
            $blocks[] = Block::notice('Beim Eingang kommt Einfuhrzoll von ' . self::quantity($duty) . ' % dazu.');
        }
        if ($c->figure() === null) {
            $blocks[] = Block::notice('Zum Bestellen brauchst du eine Figur.', 'info', new Button('Figur anlegen', 'figuren/neu'));
        } elseif ($buyers !== []) {
            $blocks[] = Block::section('Bestellen', [Block::form($route, [
                $this->pick($c, 'buyer', 'Bestellen für', $buyers, (string)\array_key_first($buyers)),
                self::numberField($c, 'quantity', "Menge in " . Unit::many($offer['unit']), $offer['minQuantity'] === '0' ? '' : $offer['minQuantity'], ['required' => true]),
                Field::make('date', 'requestedDelivery', 'Gewünschte Lieferung', $c->old('requestedDelivery')),
                Field::text('deliverTo', 'Lieferort', $c->old('deliverTo'), ['max' => 200]),
                Field::checkbox('partialDelivery', 'Teillieferungen sind in Ordnung', $c->error === null || $c->old('partialDelivery') === '1'),
                Field::textarea('remarks', 'Bemerkungen', $c->old('remarks'), ['max' => 5000, 'rows' => 3]),
            ], 'Verbindlich bestellen')], 'Mit der Bestellung bietest du den Kauf zu diesem Preis an. Der Verkäufer bestätigt oder macht ein anderes Angebot.');
        }
        if ($offer['own']) {
            $history = $this->wisim->market()->priceHistory($c->state, $offer['offer']);
            if (\count($history) > 1) {
                $blocks[] = Block::section('Preisverlauf', [Block::chart(\array_map(static fn (array $r): array => ['x' => Stats::german($r['day']), 'y' => Num::float($r['price'])], $history), ['title' => "Preis je {$offer['unit']}", 'unit' => $offer['unitPrice']['currency']])]);
            }
        }

        return new View($offer['name'], $blocks, '', $offer['own'] && $this->can($c, $offer['seller'], 'wisim.offer') ? [new Button('Angebot bearbeiten', 'wirtschaft/angebote/' . $offer['offer'])] : [], ['wirtschaft/markt' => 'Markt']);
    }

    private function own(Context $c): View|Response
    {
        $sellers = $this->holders($c, 'wisim.offer');
        if ($c->isPost('active')) {
            $offer = $this->wisim->market()->find($c->state, $c->post('offer')) ?? throw UserError::notFound('Dieses Angebot');
            $this->demand($c, $offer['seller_id'], 'wisim.offer');
            $this->wisim->market()->setActive($c->state, $offer['id'], $c->post('active') === '1');

            return $c->redirect('wirtschaft/angebote', $c->post('active') === '1' ? 'Das Angebot steht wieder am Markt.' : 'Das Angebot ist vom Markt genommen.');
        }
        $offers = $this->wisim->market()->offers($c->state, ['sellers' => \array_keys($sellers)]);
        $names = $this->wisim->names(\array_column($offers, 'seller_id'));

        return new View('Meine Angebote', [
            $this->tabs($c, 'own'),
            Block::table(['name' => 'Ware', 'seller' => 'Verkäufer', 'price:num' => 'Preis', 'available:num' => 'Verfügbar', 'status:clear' => 'Stand', 'action' => ''], \array_map(fn (array $o): array => [
                '_route' => 'wirtschaft/angebote/' . $o['id'], 'name' => $o['name'], 'seller' => $names[$o['seller_id']], 'price' => Inline::stack($this->money($c, $o['asset'], $o['price']), $o['mode'] === 'stock' ? 'beweglich' : 'je ' . $o['unit']),
                'available' => ($available = $this->wisim->market()->available($c->state, $o, true)) === null ? 'ohne Grenze' : self::quantity($available, $o['unit']),
                'status' => $o['active'] ? Inline::badge($o['export'] ? 'Am Markt' : 'Nur im eigenen Staat', 'success') : Inline::badge('Zurückgezogen'),
                'action' => Inline::post($o['active'] ? 'Zurückziehen' : 'Wieder anbieten', 'wirtschaft/angebote', ['_form' => 'active', 'offer' => $o['id'], 'active' => $o['active'] ? '0' : '1']),
            ], $offers), 'Noch keine eigenen Angebote.'),
        ], 'Die Preisliste geht an alle verbundenen Staaten, sobald du etwas änderst.', $sellers === [] ? [] : [new Button('Neues Angebot', 'wirtschaft/angebote/neu', [], 'plus', true), new Button('Warenkatalog', 'wirtschaft/lager/waren')], ['wirtschaft/markt' => 'Markt']);
    }

    private function edit(Context $c): View|Response
    {
        $id = $c->param('id');
        $offer = $id === '' ? null : ($this->wisim->market()->find($c->state, $id) ?? throw UserError::notFound('Dieses Angebot'));
        $sellers = $this->holders($c, 'wisim.offer');
        if ($offer !== null) {
            $this->demand($c, $offer['seller_id'], 'wisim.offer');
        } elseif ($sellers === []) {
            throw UserError::denied('Angebote machst du für dich oder für ein Unternehmen, bei dem du ein passendes Amt hast.');
        }
        $goods = $this->wisim->goods();
        if ($c->isPost()) {
            $seller = $offer['seller_id'] ?? self::picked($c, 'seller', $sellers);
            [$price, $asset] = self::moneyInput($c, 'price', 'Preis je Einheit');
            $saved = $this->node->db->transaction(function () use ($c, $goods, $offer, $seller, $price, $asset): string {
                $good = $offer['good_id'] ?? $c->post('good');
                if ($good === '') {
                    $good = $goods->create($c->state, $c->post('name'), $c->post('unit'), $c->post('category') ?: 'other', $c->post('service') === '1');
                }

                return $this->wisim->market()->save($c->state, $seller, $good, [
                    'price' => $price, 'asset' => $asset, 'description' => $c->post('description'), 'minQuantity' => self::decimal($c, 'minQuantity', 'Mindestmenge', false) ?: '0', 'available' => self::decimal($c, 'available', 'Verfügbare Menge', false),
                    'deliveryDays' => $c->post('deliveryDays') === '' ? null : \max(0, (int)$c->post('deliveryDays')), 'mode' => $c->post('mode', 'fixed'), 'priceMin' => self::decimal($c, 'priceMin', 'Niedrigster Preis', false), 'priceMax' => self::decimal($c, 'priceMax', 'Höchster Preis', false),
                    'priceBase' => self::decimal($c, 'priceBase', 'Richtpreis', false), 'targetDays' => (int)$c->post('targetDays', '14'), 'export' => $c->post('export') === '1', 'active' => true,
                ]);
            });

            $saved = $this->wisim->market()->find($c->state, $saved);
            $cost = $asset === $this->wisim->currencies()->main($c->state) ? $this->wisim->production()->unitCost($c->state, $seller, $saved['good_id']) : null;
            if ($cost !== null && Num::of($price)->isLessThan($cost)) {
                return $c->redirect('wirtschaft/angebote', "Das Angebot „{$saved['name']}“ steht am Markt. Achtung: Löhne und Rohstoffe kosten zusammen " . $this->money($c, $asset, Num::plain(Num::round($cost, $this->wisim->currencies()->decimals($c->state, $asset)))) . " je {$saved['unit']}. Mit diesem Preis machst du Verlust.", [], 'warning');
            }

            return $c->redirect('wirtschaft/angebote', "Das Angebot „{$saved['name']}“ steht am Markt.");
        }
        $stock = $this->wisim->depth()->has($c->state, 'stock');
        $number = static fn (mixed $v): string => (string)($v ?? '');
        $fields = [];
        if ($offer === null) {
            $fields[] = $this->pick($c, 'seller', 'Verkäufer', $sellers, $c->query('firma'));
            $known = $goods->options($c->state);
            $first = $known === [];
            $needed = 'Bei einer neuen Ware nötig.';
            if (!$first) {
                $fields[] = Field::select('good', 'Ware oder Dienst', ['' => 'Neue Ware anlegen'] + $known, $c->old('good', $c->query('ware')));
            }
            $fields[] = Block::fieldset('Neue Ware', [
                Field::text('name', $first ? 'Bezeichnung' : 'Bezeichnung der neuen Ware', $c->old('name'), ['max' => 120, 'required' => $first, 'help' => $first ? '' : $needed]),
                Field::text('unit', $first ? 'Einheit' : 'Einheit der neuen Ware', $c->old('unit'), ['max' => 30, 'placeholder' => 'Kiste, Tonne, Stunde', 'required' => $first, 'help' => $first ? '' : $needed]),
                Field::select('category', 'Warengruppe', $goods->categories($c->state), $c->old('category', 'consumer')), Field::checkbox('service', 'Das ist eine Dienstleistung ohne Lager', $c->old('service') === '1'),
            ], $first ? '' : 'Nur ausfüllen, wenn oben „Neue Ware anlegen“ steht. Dann sind Bezeichnung und Einheit Pflicht.');
        }
        $main = $this->wisim->currencies()->main($c->state);
        \array_push(
            $fields,
            self::moneyField($c, 'price', $offer === null ? 'Preis je Einheit, netto' : "Preis je {$offer['unit']}, netto", $offer === null ? ($main === '' ? null : ['amount' => ''] + Money::of($main, '0')) : Money::of($offer['asset'], $offer['price']), ['required' => true]),
            Field::textarea('description', 'Beschreibung', $c->old('description', $number($offer['description'] ?? '')), ['max' => 3000, 'rows' => 4]),
            self::numberField($c, 'minQuantity', 'Mindestmenge', ($offer['min_quantity'] ?? '0') === '0' ? '' : $offer['min_quantity']),
            self::numberField($c, 'available', 'Verfügbare Menge', $number($offer['available'] ?? ''), ['help' => $stock ? 'Lass das Feld leer, dann gilt der Bestand im Lager.' : 'Leer bedeutet: ohne Grenze.']),
            Field::make('number', 'deliveryDays', 'Lieferzeit in Tagen', $c->old('deliveryDays', $number($offer['delivery_days'] ?? '')), ['min' => 0, 'max' => 3650]),
            Field::checkbox('export', 'Auch anderen Staaten anbieten', $c->error === null ? (bool)($offer['export'] ?? true) : $c->old('export') === '1'),
        );
        if ($stock) {
            $fields[] = Block::fieldset('Beweglicher Preis', [
                Field::radio('mode', 'Wie entsteht der Preis?', ['fixed' => ['Fester Preis', 'Er ändert sich nur, wenn du ihn änderst.'], 'stock' => ['Nach Lagerreichweite', 'Er steigt täglich um bis zu 5 %, wenn der Vorrat knapp wird, und fällt, wenn zu viel da ist.']], $c->old('mode', $offer['mode'] ?? 'fixed')),
                self::numberField($c, 'priceMin', 'Niedrigster Preis', $number($offer['price_min'] ?? '')), self::numberField($c, 'priceMax', 'Höchster Preis', $number($offer['price_max'] ?? '')),
                self::numberField($c, 'priceBase', 'Richtpreis', $number($offer['price_base'] ?? ''), ['help' => 'Dorthin kehrt der Preis zurück, solange Vorrat und Absatz zusammenpassen. Leer: Er bleibt, wo er gerade ist.']),
                Field::make('number', 'targetDays', 'Der Vorrat soll so viele Tage reichen', $c->old('targetDays', $number($offer['target_days'] ?? '14')), ['min' => 1, 'max' => 365]),
            ], $this->wisim->depth()->has($c->state, 'automation') ? '' : 'Bewegliche Preise ändern sich erst, wenn die Automatik eingeschaltet ist.');
        }

        return new View($offer === null ? 'Neues Angebot' : "Angebot: {$offer['name']}", [Block::form('wirtschaft/angebote/' . ($id === '' ? 'neu' : $id), $fields, 'Speichern und anbieten', ['cancel' => 'wirtschaft/angebote'])], $offer === null ? '' : 'Verkäufer: ' . $this->name($offer['seller_id']) . '.', [], ['wirtschaft/markt' => 'Markt', 'wirtschaft/angebote' => 'Meine Angebote']);
    }
}
