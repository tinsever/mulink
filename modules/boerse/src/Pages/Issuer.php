<?php

declare(strict_types=1);

namespace MuLink\Boerse\Pages;

use MuLink\Boerse\Distributions;
use MuLink\Boerse\Issues;
use MuLink\Boerse\Securities;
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

/** Für Unternehmen und Staaten: Zulassung, Emission, Dividende. */
final class Issuer extends Page
{
    public function register(Ui $ui): void
    {
        $this->route($ui, 'boerse/emittent', $this->list(...), ['figure' => true]);
        $this->route($ui, 'boerse/emittent/aktie', $this->share(...), ['figure' => true]);
        $this->route($ui, 'boerse/emittent/anleihe', $this->bond(...), ['figure' => true]);
        $this->route($ui, 'boerse/emittent/{id}', $this->show(...), ['figure' => true]);
    }

    private function list(Context $c): View
    {
        $this->requireVenue($c);
        $rows = [];
        foreach ($this->issuers($c) as $id => $name) {
            foreach ($this->node->db->all('SELECT * FROM {boerse_security} WHERE state_id = ? AND issuer_id = ? ORDER BY created_at DESC', [$c->state->id, $id]) as $s) {
                $rows[] = ['_route' => 'boerse/emittent/' . $s['id'], 'name' => Inline::stack($s['name'], $s['status'] === 'refused' ? $s['reason'] : $s['symbol']), 'issuer' => $name, 'kind' => Securities::KINDS[$s['kind']], 'status' => Inline::badge(...Securities::STATUS[$s['status']])];
            }
        }

        return new View('Eigene Wertpapiere', [
            $this->tabs($c, 'boerse/emittent'),
            Block::table(['name' => 'Wertpapier', 'issuer' => 'Herausgeber', 'kind:clear' => 'Art', 'status:clear' => 'Stand'], $rows, 'Du hast noch nichts an die Börse gebracht.'),
        ], 'Aktien beteiligen Anleger an einem Unternehmen. Mit einer Anleihe leihen Anleger dir Geld gegen Zinsen.', [
            new Button('Aktie an die Börse bringen', 'boerse/emittent/aktie', [], 'plus', true), new Button('Anleihe auflegen', 'boerse/emittent/anleihe', [], 'plus'),
        ], ['boerse' => 'Börse']);
    }

    private function submitted(Context $c, string $id): Response
    {
        $listed = $this->boerse->securities()->get($c->state, $id)['status'] === 'listed';

        return $c->redirect('boerse/emittent/' . $id, $listed ? 'Zugelassen. Jetzt kannst du eine Emission starten und Stücke zum Kauf anbieten.' : 'Der Antrag liegt bei der Börse. Du bekommst eine Nachricht, sobald entschieden ist.');
    }

    private function share(Context $c): View|Response
    {
        $this->requireVenue($c);
        $options = [];
        foreach ($this->issuers($c) as $id => $name) {
            $company = $this->boerse->wisim()->companies()->find($c->state, $id);
            if ($company !== null && $company['dissolved_at'] === null) {
                $options[$id] = $name;
            }
        }
        if ($c->isPost()) {
            if (!isset($options[$c->post('issuer')])) {
                throw new UserError('Bitte wähle ein Unternehmen.', 'issuer');
            }

            return $this->submitted($c, $this->boerse->securities()->apply($c->state, $c->actor(), $this->node->entities()->local($c->post('issuer')), ['kind' => 'share', 'symbol' => $c->post('symbol'), 'name' => $c->post('name'), 'description' => $c->post('description')]));
        }

        return new View('Aktie an die Börse bringen', $options === [] ? [Block::notice('Dafür brauchst du ein Unternehmen im Firmenregister, das du leitest.', 'info', new Button('Unternehmen gründen', 'wirtschaft/unternehmen/neu'))] : [Block::form('boerse/emittent/aktie', [
            Field::select('issuer', 'Unternehmen', $options, $c->old('issuer'), ['required' => true]), Field::text('name', 'Bezeichnung', $c->old('name'), ['required' => true, 'max' => 120, 'placeholder' => 'Brauerei Navhafen Aktie']),
            Field::text('symbol', 'Kürzel', $c->old('symbol'), ['required' => true, 'max' => 8, 'placeholder' => 'BRAU', 'help' => '2 bis 8 Großbuchstaben und Ziffern.']),
            Field::textarea('description', 'Was sollten Anleger wissen?', $c->old('description'), ['max' => 5000]),
        ], 'Zulassung beantragen')], 'Nach der Zulassung gibst du neue Aktien aus. Oder du lieferst vorhandene Anteile in ein Depot ein und verkaufst sie.', [], ['boerse' => 'Börse', 'boerse/emittent' => 'Eigene Wertpapiere']);
    }

    private function bond(Context $c): View|Response
    {
        $this->requireVenue($c);
        $accounts = $this->cashOptions($c, 'boerse.issue');
        if ($c->isPost()) {
            $account = $this->pickedAccount($c, $accounts);

            return $this->submitted($c, $this->boerse->securities()->apply($c->state, $c->actor(), $this->node->entities()->local($account->holderId), [
                'kind' => 'bond', 'symbol' => $c->post('symbol'), 'name' => $c->post('name'), 'description' => $c->post('description'), 'nominal' => CaseForm::decimal($c->post('nominal'), 'Nennwert', 'nominal'), 'coupon' => CaseForm::decimal($c->post('coupon') ?: '0', 'Zins', 'coupon'),
                'months' => (int)$c->post('months'), 'maturity' => $c->post('maturity'), 'account' => $account->number,
            ]));
        }

        return new View('Anleihe auflegen', $accounts === [] ? [$this->noAccount()] : [Block::form('boerse/emittent/anleihe', [
            Field::select('account', 'Herausgeber und Konto', $accounts, $c->old('account'), ['required' => true, 'help' => 'Hierhin fließt der Erlös. Von hier gehen Zinsen und Rückzahlung ab.']),
            Field::text('name', 'Bezeichnung', $c->old('name'), ['required' => true, 'max' => 120, 'placeholder' => 'Staatsanleihe Navaria 2030']), Field::text('symbol', 'Kürzel', $c->old('symbol'), ['required' => true, 'max' => 8, 'placeholder' => 'NAV30']),
            Field::text('nominal', 'Nennwert je Stück in ' . $this->currency($c), $c->old('nominal', '100'), ['required' => true, 'inputmode' => 'decimal', 'max' => 20, 'help' => 'So viel zahlst du am Ende je Stück zurück.']),
            Field::text('coupon', 'Zins in Prozent im Jahr', $c->old('coupon', '3'), ['required' => true, 'inputmode' => 'decimal', 'max' => 8]), Field::select('months', 'Zinszahlung', Securities::INTERVALS, $c->old('months', '12'), ['required' => true]),
            Field::make('date', 'maturity', 'Fällig am', $c->old('maturity'), ['required' => true]), Field::textarea('description', 'Was sollten Anleger wissen?', $c->old('description'), ['max' => 5000]),
        ], 'Zulassung beantragen')], '', [], ['boerse' => 'Börse', 'boerse/emittent' => 'Eigene Wertpapiere']);
    }

    private function show(Context $c): View|Response
    {
        $this->requireVenue($c);
        $security = $this->boerse->securities()->get($c->state, $c->param('id'));
        if (!isset($this->issuers($c)[$security['issuer_id']])) {
            throw UserError::denied('Das dürfen nur Vertreter des Herausgebers.');
        }
        $route = 'boerse/emittent/' . $security['id'];
        $accounts = $this->cashOptions($c, 'boerse.issue', $security['issuer_id']);
        $actor = $c->actor();
        $decides = $security['kind'] !== 'share' || $c->isGameMaster() || $this->boerse->wisim()->consents()->controls($c->state, $actor, $security['issuer_id']);
        switch ($c->isPost() ? $c->form() : '') {
            case 'issue':
                $data = [
                    'price' => CaseForm::decimal($c->post('price'), 'Ausgabepreis', 'price'), 'quantity' => self::whole($c, 'quantity', 'Stückzahl'), 'minimum' => $c->post('minimum') === '' ? 0 : self::whole($c, 'minimum', 'Mindestmenge'),
                    'closes' => $this->endOfDay($c, 'closes') ?? throw new UserError('Bitte gib an, bis wann gezeichnet werden kann.', 'closes'), 'account' => $this->pickedAccount($c, $accounts)->number,
                ];
                if (!$decides) {
                    // Neue Aktien verkleinern den Anteil der Eigentümer. Eine angestellte Leitung fragt sie vorher.
                    $this->boerse->wisim()->consents()->propose($c->state, $actor, $c->stepId(), $security['issuer_id'], 'boerse.issue', ['security' => $security['id']] + $data);

                    return $c->redirect($route, 'Dein Vorschlag liegt bei den Eigentümern. Stimmt die Mehrheit zu, beginnt die Zeichnung.', [], 'info');
                }
                $this->boerse->issues()->start($c->state, $actor, $security['id'], ['id' => $c->stepId()] + $data);

                return $c->redirect($route, 'Die Zeichnung läuft.');
            case 'finish':
                $issue = $this->boerse->issues()->running($c->state, $security['id']) ?? throw new UserError('Es läuft keine Emission.');
                $result = $this->boerse->issues()->finish($c->state, $actor, $issue['id'], $c->post('how') === 'cancel');

                return $c->redirect($route, $result === 'allotted' ? 'Die Stücke sind zugeteilt, der Erlös ist auf deinem Konto.' : 'Die Emission ist abgesagt. Vorgemerktes Geld ist wieder frei.', [], $result === 'allotted' ? 'success' : 'info');
            case 'dividend':
                $due = $this->endOfDay($c, 'due');
                $this->boerse->distributions()->declare($c->state, $actor, $security['id'], ['id' => $c->stepId(), 'per' => CaseForm::decimal($c->post('per'), 'Dividende je Aktie', 'per'), 'account' => $this->pickedAccount($c, $accounts, 'payer')->number, 'due' => $due === null ? null : $due - 86399]);

                return $c->redirect($route, $due === null || $due - 86399 <= $this->node->clock->now() ? 'Die Dividende ist gezahlt.' : 'Die Dividende ist angekündigt. Gezahlt wird zum Termin an alle, die dann Aktien halten.');
            case 'cancelDividend':
                $this->boerse->distributions()->cancel($c->state, $actor, $c->post('id'));

                return $c->redirect($route, 'Die Dividende ist abgesagt.');
        }

        $blocks = [];
        $listed = $security['status'] === 'listed';
        if ($security['status'] === 'requested') {
            $blocks[] = Block::notice('Die Börse hat über die Zulassung noch nicht entschieden.');
        } elseif ($security['reason'] !== '') {
            $blocks[] = Block::notice($security['reason'], 'warning');
        }
        $issue = $this->boerse->issues()->running($c->state, $security['id']);
        if ($issue !== null) {
            $rows = \array_filter($this->boerse->issues()->subscriptions($issue['id']), static fn (array $s): bool => $s['status'] === 'open');
            $demand = \array_sum(\array_map(static fn (array $s): int => (int)$s['quantity'], $rows));
            $blocks[] = Block::section('Laufende Emission', [
                Block::facts([
                    'Preis' => $this->money($c, $issue['price']), 'Angebot' => self::count((int)$issue['quantity']) . ' Stück', 'Gezeichnet' => self::count($demand) . ' Stück von ' . self::count(\count($rows)) . (\count($rows) === 1 ? ' Anleger' : ' Anlegern'),
                    'Mindestmenge' => (int)$issue['minimum'] === 0 ? null : self::count((int)$issue['minimum']) . ' Stück', 'Ende' => Inline::time((int)$issue['closes_at']),
                ]),
                Block::form($route, [], 'Jetzt zuteilen', ['id' => 'finish', 'value' => ['how', 'allot'], 'confirm' => 'Zeichnung beenden und zuteilen?', 'secondary' => [['Absagen', 'how', 'cancel']]]),
            ]);
        } elseif ($listed && $accounts !== []) {
            $guide = $security['last_price'] ?? $security['nominal'];
            $blocks[] = Block::section($security['kind'] === 'share' ? 'Neue Aktien ausgeben' : 'Anleihe ausgeben', [Block::form($route, [
                Field::text('quantity', 'Stückzahl', $c->old('quantity', '', 'issue'), ['required' => true, 'inputmode' => 'numeric', 'max' => 13]),
                Field::text('price', 'Ausgabepreis je Stück in ' . $this->currency($c), $c->old('price', $guide === null ? '' : $this->price($c, $guide), 'issue'), ['required' => true, 'inputmode' => 'decimal', 'max' => 20]),
                Field::make('date', 'closes', 'Zeichnen bis', $c->old('closes', $this->boerse->wisim()->depth()->addDays($this->boerse->wisim()->depth()->day($this->node->clock->now()), 7), 'issue'), ['required' => true]),
                Field::text('minimum', 'Mindestens zu zeichnen', $c->old('minimum', '', 'issue'), ['inputmode' => 'numeric', 'max' => 13, 'help' => 'Kommt die Menge nicht zusammen, fällt die Emission aus und alle bekommen ihr Geld zurück. Ohne Angabe gibt es keine Mindestmenge.']),
                Field::select('account', 'Erlös auf Konto', $accounts, $c->old('account', (string)$security['account'], 'issue'), ['required' => true]),
            ], 'Emission starten', ['id' => 'issue'])], $security['kind'] === 'share' ? 'Neue Aktien verkleinern den Anteil der bisherigen Eigentümer.' . ($decides ? '' : ' Deshalb entscheidet ihre Mehrheit. Du machst einen Vorschlag.') : '');
        }
        if ($security['kind'] === 'share' && $accounts !== [] && \in_array($security['status'], ['listed', 'suspended'], true)) {
            $blocks[] = Block::section('Dividende', [Block::form($route, [
                Field::text('per', 'Dividende je Aktie in ' . $this->currency($c), $c->old('per', '', 'dividend'), ['required' => true, 'inputmode' => 'decimal', 'max' => 20]), Field::make('date', 'due', 'Zahlung am', $c->old('due', '', 'dividend'), ['help' => 'Ohne Angabe wird sofort gezahlt.']),
                Field::select('payer', 'Von Konto', $accounts, $c->old('payer', '', 'dividend'), ['required' => true]),
            ], 'Dividende beschließen', ['id' => 'dividend'])], 'Eine Dividende verteilt Gewinn an die Eigentümer. Ausgegeben sind ' . self::count($this->boerse->securities()->outstanding($c->state, $security)) . ' Aktien. Auch Eigentümer ohne Depot bekommen ihren Anteil.');
        }
        if ($accounts === [] && $listed) {
            $blocks[] = Block::notice('Für Emissionen und Dividenden braucht der Herausgeber ein Girokonto.', 'info', new Button('Konto eröffnen', 'bank/konten/neu'));
        }
        $blocks[] = Block::section('Zahlungen an Anleger', [Block::table(['due' => 'Termin', 'kind:clear' => 'Art', 'per:num' => 'Je Stück', 'total:num' => 'Gesamt', 'status:clear' => 'Stand', 'act' => ''], \array_map(fn (array $d): array => [
            'due' => Inline::time((int)$d['due_at'], true), 'kind' => Distributions::KINDS[$d['kind']], 'per' => $this->money($c, $d['per_unit']), 'total' => $this->money($c, $d['total']), 'status' => Inline::stack(Inline::badge(...Distributions::STATUS[$d['status']]), $d['reason']),
            'act' => $d['kind'] === 'dividend' && \in_array($d['status'], ['planned', 'waiting'], true) ? Inline::post('Absagen', $route, ['_form' => 'cancelDividend', 'id' => $d['id']], '', 'Diese Dividende absagen?') : '',
        ], $this->boerse->distributions()->ofSecurity($c->state, $security['id'])), 'Noch keine Zahlungen.')]);
        $issues = $this->boerse->issues()->ofSecurity($c->state, $security['id']);
        if ($issues !== []) {
            $blocks[] = Block::section('Emissionen', [Block::table(['at' => 'Beginn', 'price:num' => 'Preis', 'quantity:num' => 'Angebot', 'allotted:num' => 'Zugeteilt', 'status:clear' => 'Stand'], \array_map(fn (array $i): array => [
                'at' => Inline::time((int)$i['created_at'], true), 'price' => $this->money($c, $i['price']), 'quantity' => self::count((int)$i['quantity']), 'allotted' => self::count((int)$i['allotted']), 'status' => Inline::badge(...Issues::STATUS[$i['status']]),
            ], $issues))]);
        }

        return new View($security['name'], $blocks, $this->name($security['issuer_id']) . ', ' . Securities::KINDS[$security['kind']] . ($security['status'] === 'refused' ? '' : " {$security['symbol']}"), $security['status'] === 'refused' ? [] : [new Button('Zur Kursseite', 'boerse/wertpapier/' . $security['id'])], ['boerse' => 'Börse', 'boerse/emittent' => 'Eigene Wertpapiere'], Inline::badge(...Securities::STATUS[$security['status']]));
    }
}
