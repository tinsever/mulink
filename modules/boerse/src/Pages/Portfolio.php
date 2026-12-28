<?php

declare(strict_types=1);

namespace MuLink\Boerse\Pages;

use MuLink\Bank\Num;
use MuLink\Boerse\Depots;
use MuLink\Boerse\Distributions;
use MuLink\Boerse\Issues;
use MuLink\Boerse\Orders;
use MuLink\Http\Response;
use MuLink\Identity\Entity;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page as View;
use MuLink\Ui\Ui;

/** Eigene Bestände, Aufträge und Zeichnungen. */
final class Portfolio extends Page
{
    public function register(Ui $ui): void
    {
        $this->route($ui, 'boerse/depot', $this->holdings(...), ['figure' => true]);
        $this->route($ui, 'boerse/auftraege', $this->orders(...), ['figure' => true]);
    }

    /** @return array<string, Entity> */
    private function clients(Context $c): array
    {
        return \array_column($c->principals('boerse.trade'), null, 'id');
    }

    private function holdings(Context $c): View|Response
    {
        $this->requireVenue($c);
        $clients = $this->clients($c);
        $depots = \array_column($this->boerse->depots()->of($c->state, \array_keys($clients)), null, 'number');
        if ($c->isPost('open')) {
            $holder = $clients[$c->post('holder')] ?? throw new UserError('Bitte wähle einen Inhaber.', 'holder');
            $this->boerse->depots()->open($c->state, $holder);

            return $c->redirect('boerse/depot', 'Das Depot ist eröffnet.');
        }
        $shares = [];
        foreach ($this->boerse->wisim()->companies()->holdings($c->state, ...\array_keys($clients)) as $share) {
            $shares[$share['owner_id']][] = $share;
        }
        $deposits = [];
        foreach ($depots as $number => $depot) {
            foreach ($shares[$depot->holderId] ?? [] as $share) {
                foreach ($this->boerse->securities()->ofIssuer($c->state, $share['company_id']) as $security) {
                    if ($security['kind'] === 'share' && \in_array($security['status'], ['listed', 'suspended'], true)) {
                        $deposits["{$number} {$security['id']}"] = $this->name($depot->holderId) . ': ' . $security['name'] . ' (' . self::count((int)$share['shares']) . ' im Firmenregister)';
                    }
                }
            }
        }
        $withdrawals = [];
        $holdings = $this->boerse->depots()->holdings($c->state, \array_values($depots));
        foreach ($depots as $number => $depot) {
            foreach ($holdings[$number] as $h) {
                if ($h['security']['kind'] === 'share' && $h['available'] > 0) {
                    $withdrawals["{$number} {$h['security']['id']}"] = $this->name($depot->holderId) . ': ' . $h['security']['name'] . ' (' . self::count($h['available']) . ' frei)';
                }
            }
        }
        foreach (['deposit' => $deposits, 'withdraw' => $withdrawals] as $form => $options) {
            if ($c->isPost($form)) {
                if (!isset($options[$c->post('item')])) {
                    throw new UserError('Bitte triff eine Auswahl.', 'item');
                }
                [$number, $security] = \explode(' ', $c->post('item'));
                $this->boerse->depots()->$form($c->state, $c->actor(), $security, $number, self::whole($c, 'count', 'Stückzahl'), $c->stepId());

                return $c->redirect('boerse/depot', $form === 'deposit' ? 'Die Anteile liegen jetzt im Depot und sind handelbar.' : 'Die Anteile stehen wieder im Firmenregister.');
            }
        }

        $blocks = [$this->tabs($c, 'boerse/depot')];
        foreach ($depots as $number => $depot) {
            $blocks[] = Block::section('Depot ' . $this->name($depot->holderId), [
                Block::table(['name' => 'Wertpapier', 'amount:num' => 'Bestand', 'held:num' => 'In Aufträgen', 'price:num' => 'Letzter Kurs', 'value:num' => 'Wert'], \array_map(fn (array $h): array => [
                    '_route' => 'boerse/wertpapier/' . $h['security']['id'], 'name' => Inline::stack($h['security']['name'], $h['security']['symbol']), 'amount' => self::count($h['amount']), 'held' => $h['held'] === 0 ? '' : self::count($h['held']),
                    'price' => $h['security']['last_price'] === null ? '' : $this->money($c, $h['security']['last_price']),
                    'value' => $h['security']['last_price'] === null ? '' : $this->money($c, Num::plain(Num::of($h['security']['last_price'])->multipliedBy($h['amount']))),
                ], $holdings[$number]), 'Das Depot ist leer.'),
            ], $depot->formatted() . ($holdings[$number] === [] ? '' : ', Wert ' . $this->money($c, Depots::value($holdings[$number]))), [new Button('Umsätze', 'bank/konten/' . $number)]);
        }
        $without = \array_filter($clients, static fn (Entity $e): bool => !\in_array($e->id, \array_column($depots, 'holderId'), true));
        $registered = $this->registered($c, $without, $shares);
        if ($registered !== []) {
            $blocks[] = Block::notice('Im Firmenregister stehen Anteile, die noch in keinem Depot liegen: ' . \implode(', ', $registered) . '. Eröffne unten ein Depot und liefere die Anteile ein. Dann kannst du sie an der Börse verkaufen.');
        } elseif ($depots === []) {
            $blocks[] = Block::notice('Du hast noch kein Depot. Dort liegen später deine Wertpapiere. Beim ersten Kauf entsteht es von selbst.');
        }
        $move = fn (string $form, array $options, string $submit): Block => Block::form('boerse/depot', [
            Field::select('item', 'Aktie', $options, $c->old('item', '', $form), ['required' => true]), Field::text('count', 'Stückzahl', $c->old('count', '', $form), ['required' => true, 'inputmode' => 'numeric', 'max' => 13]),
        ], $submit, ['id' => $form]);
        if ($deposits !== []) {
            $blocks[] = Block::section('Anteile einliefern', [$move('deposit', $deposits, 'Einliefern')], 'Anteile aus dem Firmenregister sind erst im Depot handelbar.');
        }
        if ($withdrawals !== []) {
            $blocks[] = Block::section('Anteile ausliefern', [$move('withdraw', $withdrawals, 'Ausliefern')], 'Die Anteile stehen danach wieder auf deinen Namen im Firmenregister.');
        }
        $payments = $this->boerse->distributions()->received($c->state, \array_keys($clients));
        if ($payments !== []) {
            $blocks[] = Block::section('Dividenden und Zinsen', [Block::table(['at' => 'Termin', 'name' => 'Wertpapier', 'units:num' => 'Stück', 'amount:num' => 'Betrag', 'status:clear' => 'Stand'], \array_map(fn (array $p): array => [
                'at' => Inline::time((int)$p['due_at'], true), 'name' => Inline::stack($p['name'], Distributions::KINDS[$p['kind']] . ': ' . $this->name($p['holder_id'])), 'units' => self::count((int)$p['units']), 'amount' => $this->money($c, $p['amount']),
                'status' => $p['status'] === 'paid' ? Inline::badge('Bezahlt', 'success') : Inline::badge('Konto fehlt', 'warning'),
            ], $payments))]);
        }
        if ($without !== []) {
            $blocks[] = Block::section('Depot eröffnen', [Block::form('boerse/depot', [Field::select('holder', 'Inhaber', \array_map(static fn (Entity $e): string => $e->name, $without), $c->old('holder', '', 'open'), ['required' => true])], 'Eröffnen', ['id' => 'open', 'style' => ''])]);
        }

        return new View('Depot', $blocks, '', [], ['boerse' => 'Börse']);
    }

    /** Handelbare Anteile von Inhabern ohne Depot. @param array<string, Entity> $holders @param array<string, list<array<string, mixed>>> $shares nach Inhaber @return list<string> */
    private function registered(Context $c, array $holders, array $shares): array
    {
        $found = [];
        foreach ($holders as $holder) {
            foreach ($shares[$holder->id] ?? [] as $share) {
                foreach ($this->boerse->securities()->ofIssuer($c->state, $share['company_id']) as $security) {
                    if ($security['kind'] === 'share' && \in_array($security['status'], ['listed', 'suspended'], true)) {
                        $found[] = self::count((int)$share['shares']) . " {$security['symbol']} ({$holder->name})";
                    }
                }
            }
        }

        return $found;
    }

    private function orders(Context $c): View|Response
    {
        $this->requireVenue($c);
        $clients = \array_keys($this->clients($c));
        if ($c->isPost('cancel')) {
            $this->boerse->orders()->cancel($c->state, $c->actor(), $c->post('id'));

            return $c->redirect('boerse/auftraege', 'Der Auftrag ist gestrichen. Vorgemerktes Geld oder Stücke sind wieder frei.');
        }
        if ($c->isPost('withdraw')) {
            $this->boerse->issues()->withdraw($c->state, $c->actor(), $c->post('id'));

            return $c->redirect('boerse/auftraege', 'Die Zeichnung ist zurückgezogen.');
        }
        $row = fn (array $o): array => [
            'at' => Inline::time((int)$o['created_at']), 'name' => Inline::stack(Inline::link($o['security_name'], 'boerse/wertpapier/' . $o['security_id']), $this->name($o['client_id'])),
            'what' => ($o['side'] === 'buy' ? 'Kauf ' : 'Verkauf ') . self::count((int)$o['quantity']) . ' Stück', 'price' => $o['price'] === null ? 'Bester Preis' : $this->money($c, $o['price']), 'filled' => self::count((int)$o['filled']),
        ];
        $open = $this->boerse->orders()->list($c->state, $clients, true, 100);
        $done = $this->boerse->orders()->list($c->state, $clients, false, 50);
        $subscriptions = $this->boerse->issues()->ofClients($c->state, $clients);
        $columns = ['at' => 'Erteilt', 'name' => 'Wertpapier', 'what' => 'Auftrag', 'price:num' => 'Preisgrenze', 'filled:num' => 'Ausgeführt'];
        $blocks = [
            $this->tabs($c, 'boerse/auftraege'),
            Block::section('Offene Aufträge', [Block::table($columns + ['until' => 'Gültig bis', 'act' => ''], \array_map(static fn (array $o): array => $row($o) + [
                'until' => $o['valid_until'] === null ? 'Bis auf Widerruf' : Inline::time((int)$o['valid_until'], true), 'act' => Inline::post('Streichen', 'boerse/auftraege', ['_form' => 'cancel', 'id' => $o['id']]),
            ], $open), 'Keine offenen Aufträge.')]),
        ];
        if ($subscriptions !== []) {
            $blocks[] = Block::section('Zeichnungen', [Block::table(['name' => 'Emission', 'quantity:num' => 'Gezeichnet', 'allotted:num' => 'Zugeteilt', 'price:num' => 'Preis', 'status:clear' => 'Stand', 'act' => ''], \array_map(fn (array $s): array => [
                'name' => Inline::stack(Inline::link($s['security_name'], 'boerse/wertpapier/' . $s['security_id']), $this->name($s['client_id'])), 'quantity' => self::count((int)$s['quantity']), 'allotted' => $s['status'] === 'open' ? '' : self::count((int)$s['allotted']),
                'price' => $this->money($c, $s['price']), 'status' => Inline::badge(...Issues::SUBSCRIPTION[$s['status']]), 'act' => $s['status'] === 'open' ? Inline::post('Zurückziehen', 'boerse/auftraege', ['_form' => 'withdraw', 'id' => $s['id']]) : '',
            ], $subscriptions))]);
        }
        $turnover = $this->boerse->orders()->turnover(\array_column($done, 'id'));
        $blocks[] = Block::section('Erledigt', [Block::table($columns + ['average:num' => 'Durchschnittspreis', 'status' => 'Stand'], \array_map(function (array $o) use ($c, $row, $turnover): array {
            $average = !isset($turnover[$o['id']]) ? '' : $this->money($c, Num::plain(Num::round(Num::div($turnover[$o['id']], (string)\max(1, (int)$o['filled'])), $this->boerse->venue()->decimals($c->state))));

            return $row($o) + ['average' => $average, 'status' => Inline::stack(Inline::badge(...Orders::STATUS[$o['status']]), $o['reason'])];
        }, $done), 'Noch keine erledigten Aufträge.')]);

        return new View('Aufträge', $blocks, '', [], ['boerse' => 'Börse']);
    }
}
