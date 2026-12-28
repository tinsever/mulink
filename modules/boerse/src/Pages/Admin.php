<?php

declare(strict_types=1);

namespace MuLink\Boerse\Pages;

use MuLink\Boerse\Securities;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page as View;
use MuLink\Ui\Ui;

/** Führung der Börse: Einrichtung, Zulassung, Aussetzen, Prüfung der Bestände. */
final class Admin extends Page
{
    public function register(Ui $ui): void
    {
        $this->route($ui, 'boerse/verwaltung', $this->show(...));
    }

    private function show(Context $c): View|Response
    {
        $this->requireManager($c);
        $venue = $this->boerse->venue()->find($c->state);
        if ($venue === null) {
            return $this->create($c);
        }
        $actor = $c->figure() === null ? Actor::system('Spielleitung') : $c->actor();
        $securities = $this->boerse->securities();
        $route = 'boerse/verwaltung';
        switch ($c->isPost() ? $c->form() : '') {
            case 'settings':
                $this->boerse->venue()->configure($c->state, CaseForm::decimal($c->post('fee') ?: '0', 'Gebühr', 'fee'), $c->post('feeAccount'), $c->post('admission') !== 'open', $c->post('closed') !== '1');

                return $c->redirect($route, 'Gespeichert.');
            case 'admit':
                $securities->admit($c->state, $c->post('id'), $actor);

                return $c->redirect($route, 'Zugelassen.');
            case 'refuse':
                $securities->refuse($c->state, $c->post('id'), $c->post('reason'));

                return $c->redirect($route, 'Abgelehnt.');
            case 'suspend':
            case 'resume':
                $securities->suspend($c->state, $c->post('id'), $c->form() === 'suspend', $c->post('reason'));

                return $c->redirect($route, $c->form() === 'suspend' ? 'Der Handel ist ausgesetzt.' : 'Der Handel läuft wieder.');
            case 'delist':
                $securities->delist($c->state, $c->post('id'), $actor, $c->post('reason'));

                return $c->redirect($route, 'Der Handel ist beendet. Alle Anteile stehen wieder im Firmenregister.');
        }

        $blocks = [$this->tabs($c, $route)];
        foreach ($securities->all($c->state, ['requested']) as $s) {
            $blocks[] = Block::section("Antrag: {$s['name']} ({$s['symbol']})", [
                Block::facts(['Herausgeber' => Inline::link($this->name($s['issuer_id']), 'adressbuch/' . $s['issuer_id']), 'Art' => Securities::KINDS[$s['kind']], 'Nennwert' => $s['nominal'] === null ? null : $this->money($c, $s['nominal']), 'Zins' => $s['coupon'] === null ? null : CaseForm::number($s['coupon']) . ' %', 'Fällig am' => self::day($s['maturity'])]),
                ...($s['description'] === '' ? [] : [Block::text($s['description'])]),
                Block::form($route, [Field::hidden('id', $s['id'])], 'Zulassen', ['id' => 'admit']),
                Block::details('Ablehnen', [Block::form($route, [Field::hidden('id', $s['id']), Field::text('reason', 'Begründung', '', ['required' => true, 'max' => 250])], 'Ablehnen', ['id' => 'refuse', 'style' => 'danger'])]),
            ]);
        }
        $rows = $securities->all($c->state);
        $totals = $this->boerse->depots()->totals($c->state);
        $blocks[] = Block::section('Gehandelte Wertpapiere', [Block::table(['name' => 'Wertpapier', 'units:num' => 'In Depots', 'status:clear' => 'Stand', 'act' => ''], \array_map(fn (array $s): array => [
            'name' => Inline::stack(Inline::link($s['name'], 'boerse/wertpapier/' . $s['id']), $s['symbol']), 'units' => self::count($totals[$s['id']] ?? 0), 'status' => Inline::badge(...Securities::STATUS[$s['status']]),
            'act' => $s['status'] === 'suspended' ? Inline::post('Handel fortsetzen', $route, ['_form' => 'resume', 'id' => $s['id']]) : '',
        ], $rows), 'Noch keine.')]);
        $listed = \array_column(\array_filter($rows, static fn (array $s): bool => $s['status'] === 'listed'), 'name', 'id');
        $shares = \array_column(\array_filter($rows, static fn (array $s): bool => $s['kind'] === 'share'), 'name', 'id');
        $pick = static fn (string $form, array $options, string $submit): Block => Block::form($route, [Field::select('id', 'Wertpapier', $options, $c->old('id', '', $form), ['required' => true]), Field::text('reason', 'Grund, für alle sichtbar', $c->old('reason', '', $form), ['required' => true, 'max' => 250])], $submit, ['id' => $form, 'style' => 'danger']);
        if ($listed !== []) {
            $blocks[] = Block::details('Handel aussetzen', [Block::text('Offene Aufträge bleiben stehen, neue nimmt die Börse solange nicht an.'), $pick('suspend', $listed, 'Handel aussetzen')], $c->form() === 'suspend');
        }
        if ($shares !== []) {
            $blocks[] = Block::details('Handel mit einer Aktie beenden', [Block::text('Offene Aufträge werden gestrichen. Alle Stücke gehen zurück in das Firmenregister und stehen dort auf ihre Eigentümer.'), $pick('delist', $shares, 'Handel beenden')], $c->form() === 'delist');
        }
        $accounts = ['' => 'Kein Konto'];
        foreach ([$venue['entity_id'], $c->state->entityId()] as $holder) {
            foreach ($this->boerse->wisim()->ledger()->accounts($c->state, ['holders' => [$holder], 'kinds' => ['current'], 'status' => 'active']) as $account) {
                $accounts[$account->number] = $this->name($holder) . ', ' . $account->formatted();
            }
        }
        $blocks[] = Block::section('Regeln', [Block::form($route, [
            Field::text('fee', 'Gebühr in Prozent vom Umsatz', $c->old('fee', CaseForm::number($venue['fee']), 'settings'), ['inputmode' => 'decimal', 'max' => 8, 'help' => 'Käufer und Verkäufer zahlen sie jeweils. Für Aufträge, die schon im Buch stehen, bleibt es bei der alten Gebühr.']),
            Field::select('feeAccount', 'Konto für Gebühren', $accounts, $c->old('feeAccount', $venue['fee_account'], 'settings')),
            Field::radio('admission', 'Zulassung', ['manual' => ['Nach Prüfung', 'Jeder Antrag wartet auf deine Entscheidung.'], 'open' => ['Sofort', 'Unternehmen und Behörden bringen ihre Wertpapiere ohne Prüfung an die Börse.']], $c->old('admission', $venue['admission'], 'settings')),
            Field::checkbox('closed', 'Börse vorübergehend schließen', $c->old('closed', $venue['status'] === 'closed' ? '1' : '', 'settings') === '1'),
        ], 'Speichern', ['id' => 'settings'])]);
        $errors = $this->boerse->depots()->audit($c->state);
        $blocks[] = Block::section('Prüfung der Bestände', $errors === []
            ? [Block::notice('Alles stimmt überein: Konten, Vormerkungen, Depots, Verwahrung und Firmenregister.', 'success')]
            : \array_map(static fn (string $e): Block => Block::notice($e, 'danger'), \array_slice($errors, 0, 20)));

        return new View('Börse verwalten', $blocks, 'Träger: ' . $this->name($venue['entity_id']) . '. Wer dort ein Amt mit der Befugnis „Börse führen“ hat, sieht diese Seite.', [new Button('Ämter verwalten', 'adressbuch/' . $venue['entity_id'])], ['boerse' => 'Börse']);
    }

    private function create(Context $c): View|Response
    {
        $c->requireGameMaster();
        $currencies = [];
        foreach ($this->boerse->wisim()->currencies()->all($c->state) as $currency) {
            if ($currency['issuer'] === $c->state->id) {
                $currencies[$currency['asset']] = "{$currency['name']} ({$currency['code']})";
            }
        }
        $entities = ['' => 'Neue Behörde anlegen'];
        foreach ($this->node->entities()->listLocal($c->state, ['institution', 'company']) as $entity) {
            $entities[$entity->id] = $entity->name;
        }
        if ($c->isPost()) {
            $id = $c->post('entity');
            if (!isset($entities[$id]) || !isset($currencies[$c->post('currency')])) {
                throw new UserError('Bitte triff eine Auswahl.', isset($entities[$id]) ? 'currency' : 'entity');
            }
            $this->node->db->transaction(function () use ($c, $id): void {
                $entity = $id === '' ? $this->node->entities()->create($c->state, 'institution', $c->post('name') ?: "Börse {$c->state->name}") : $this->node->entities()->local($id);
                $this->boerse->venue()->open($c->state, $entity, $c->post('currency'));
            });

            return $c->redirect('boerse/verwaltung', 'Die Börse ist eröffnet.');
        }

        return new View('Börse einrichten', $currencies === [] ? [Block::notice('Zuerst braucht der Staat eine eigene Währung und Konten.', 'info', new Button('Einstellungen der Wirtschaft', 'wirtschaft/einstellungen'))] : [Block::form('boerse/verwaltung', [
            Field::select('entity', 'Träger', $entities, $c->old('entity')), Field::text('name', 'Name, wenn neu', $c->old('name', "Börse {$c->state->name}"), ['max' => 120]), Field::select('currency', 'Währung', $currencies, $c->old('currency'), ['required' => true]),
        ], 'Börse eröffnen')], 'Die Börse führt das Orderbuch und verwahrt eingelieferte Anteile. Gebühr und Zulassung stellst du danach ein.', [], ['boerse' => 'Börse']);
    }
}
