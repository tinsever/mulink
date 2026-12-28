<?php

declare(strict_types=1);

namespace MuLink\Bank\Pages;

use MuLink\Bank\Account;
use MuLink\Bank\Currencies;
use MuLink\Bank\Keeper;
use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Cases\CaseFile;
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

/** Banken mit ihren Kunden und Partnern, dazu Währung und Kurse der Zentralbank. */
final class Banks extends Page
{
    private const METHODS = ['reserve' => 'Übergabe von Geld derselben Währung aus der Reserve', 'exchange' => 'Zahlung in einer anderen Währung', 'waiver' => 'Erlass der Schuld'];

    public function register(Ui $ui): void
    {
        $this->route($ui, 'banken', $this->list(...), 'banks');
        $this->route($ui, 'banken/neu', $this->create(...), 'banks');
        $this->route($ui, 'banken/{id}', $this->show(...), 'banks');
        $this->route($ui, 'banken/{id}/ausgleich', $this->settle(...), 'banks', ['figure' => true]);
        $this->route($ui, 'waehrung', $this->currency(...), 'banks');
        $this->route($ui, 'waehrung/kurs', $this->pair(...), 'banks');
        $this->nav($ui, 'banks', 'Banken und Währung', 'banken', 'building-columns', 80, ['under' => 'bank-accounts', 'visible' => fn (Context $c): bool => $this->bank->keeper()->mode($c->state) !== Keeper::MANUAL || $c->isGameMaster()]);
    }

    private function tabs(string $active): Block
    {
        return Block::tabs([['title' => 'Banken', 'route' => 'bank/banken', 'active' => $active === 'banks'], ['title' => 'Währung und Kurse', 'route' => 'bank/waehrung', 'active' => $active === 'currency']]);
    }

    private function list(Context $c): View
    {
        $app = $this->bank->keeper()->isApp($c->state);
        $customers = $app ? [] : $this->bank->banks()->customers($c->state);

        return new View('Banken', \array_values(\array_filter([
            $this->tabs('banks'), $this->keeperNotice($c),
            Block::table(['name' => 'Bank', 'kind:clear' => 'Aufgabe'] + ($app ? [] : ['accounts:num' => 'Konten']), \array_map(fn (array $b): array => [
                '_route' => 'bank/banken/' . $b['entity_id'], 'name' => $b['entity']->name, 'kind' => $b['central'] ? Inline::badge('Zentralbank', 'info') : ($b['active'] ? 'Geschäftsbank' : Inline::badge('Nimmt keine Kunden an')),
                'accounts' => (string)($customers[$b['entity_id']] ?? 0),
            ], $this->bank->banks()->all($c->state)), 'Noch keine Bank.'),
        ])), '', $c->isGameMaster() ? [new Button('Bank anlegen', 'bank/banken/neu', [], 'plus', true), new Button('Einstellungen', 'bank/einstellungen', [], 'sliders')] : [new Button('Konto eröffnen', 'bank/konten/neu', [], 'plus')]);
    }

    private function create(Context $c): View|Response
    {
        $c->requireGameMaster();
        $known = \array_column($this->bank->banks()->all($c->state), 'entity_id');
        $existing = [];
        foreach ($this->node->entities()->listLocal($c->state, ['bank', 'institution', 'company']) as $entity) {
            if (!\in_array($entity->id, $known, true)) {
                $existing[$entity->id] = "{$entity->name} ({$entity->kindTitle()})";
            }
        }
        if ($c->isPost()) {
            $head = $c->post('head') === '' ? null : CaseForm::resolve($c, $c->post('head'), 'head');
            $bank = $this->node->db->transaction(function () use ($c, $existing, $head): \MuLink\Identity\Entity {
                $entity = isset($existing[$c->post('entity')]) ? $this->node->entities()->local($c->post('entity')) : $this->node->entities()->create($c->state, 'bank', $c->post('name'));
                $this->bank->banks()->create($c->state, $entity);
                if ($this->bank->keepsBooks($c->state) && $this->bank->currencies()->main($c->state) !== '') {
                    $this->bank->banks()->openTill($c->state, $entity);
                }
                if ($head !== null) {
                    $position = $this->node->authority()->createPosition($c->state, $entity, 'Bankleitung', ['*']);
                    $this->node->authority()->appoint($c->state, $position, $head, $this->who($c));
                }

                return $entity;
            });

            return $c->redirect('bank/banken/' . $bank->id, "{$bank->name} kann jetzt Konten führen.");
        }

        return new View('Bank anlegen', [Block::form('bank/banken/neu', [
            ...($existing === [] ? [] : [Field::select('entity', 'Vorhandener Teilnehmer', ['' => 'Neue Bank gründen'] + $existing, $c->old('entity'))]), Field::text('name', 'Name der neuen Bank', $c->old('name'), ['max' => 120, 'required' => $existing === []]),
            Field::entity('head', 'Leitung', $c->old('head'), ['help' => 'Diese Figur bekommt das Amt der Bankleitung. Du kannst das Amt auch später besetzen.']),
        ], 'Bank anlegen', ['cancel' => 'bank/banken'])], '', [], ['bank/banken' => 'Banken']);
    }

    private function show(Context $c): View|Response
    {
        $bank = $this->bank->banks()->find($c->state, $c->param('id')) ?? throw UserError::notFound('Diese Bank');
        $id = $bank['entity_id'];
        $entity = $this->node->entities()->local($id);
        $route = 'bank/banken/' . $id;
        $staff = $this->can($c, $id, 'bank.manage');
        if ($this->bank->keeper()->isApp($c->state)) {
            return new View($entity->name, [Block::facts(['Aufgabe' => $bank['central'] ? 'Zentralbank' : 'Geschäftsbank', 'Adresse' => $entity->address]), $this->keeperNotice($c)], '', [...($staff ? [new Button('Ämter vergeben', 'behoerden/' . $id, [], 'users')] : []), ...($bank['central'] ? [new Button('Währung und Kurse', 'bank/waehrung')] : [])], ['bank/banken' => 'Banken']);
        }
        if ($c->isPost('oversight')) {
            if (!$this->isCentral($c)) {
                throw UserError::denied('Das darf nur die Zentralbank.');
            }
            $this->bank->banks()->configure($c->state, $id, ['overdraftLimit' => self::decimal($c, 'overdraftLimit', 'Rahmen für Überziehungen', false), 'clearingLimit' => self::decimal($c, 'clearingLimit', 'Verrechnungslimit', false)] + $bank['config'], (bool)$bank['active']);

            return $c->redirect($route, 'Die Grenzen dieser Bank sind geändert.');
        }
        if ($c->isPost()) {
            $this->demand($c, $id, 'bank.manage', 'Das darf nur, wer bei dieser Bank ein passendes Amt hat.');

            return $this->change($c, $bank, $route);
        }
        $blocks = [Block::facts(['Kürzel der Konten' => $bank['code'], 'Aufgabe' => $bank['central'] ? 'Zentralbank' : 'Geschäftsbank', 'Neue Konten' => !$bank['active'] ? 'werden nicht eröffnet' : ($bank['config']['autoApprove'] ? 'sofort' : 'nach Prüfung'), 'Adresse' => $entity->address])];
        if ($this->bank->keepsBooks($c->state) && ($staff || $this->isCentral($c))) {
            \array_push($blocks, ...$this->oversight($c, $bank, $route));
        }
        if (!$staff) {
            return new View($entity->name, $blocks, '', $bank['active'] ? [new Button('Konto eröffnen', 'bank/konten/neu'), ...$this->bank->offers($c, $bank)] : [], ['bank/banken' => 'Banken']);
        }
        $applications = \array_values(\array_filter($this->node->cases()->list($c->state, ['type' => 'bank.account', 'status' => 'applied', 'entities' => [$id]], 100), static fn (CaseFile $case): bool => $case->partyId('bank') === $id));
        if ($applications !== []) {
            $blocks[] = Block::section('Anträge', [Block::table(['customer' => 'Kunde', 'kind:clear' => 'Wunsch', 'action' => ''], \array_map(fn (CaseFile $case): array => [
                'customer' => Inline::stack(Inline::link($case->party('customer')['name'], 'vorgaenge/' . $case->id), $c->stateName($case->party('customer')['state'])), 'kind' => $this->bank->kinds()->get((string)$case->value('accountKind', 'current'), true)->title . ' ' . $case->value('currency', ''),
                'action' => isset($this->actions($c, $case)['approve']) ? Inline::post('Eröffnen', $route, ['_form' => 'approve', 'case' => $case->id], 'primary') : 'Dafür braucht es ein Amt bei der Bank.',
            ], $applications))], 'Ablehnen kannst du in der Akte.');
        }
        if ($this->bank->keepsBooks($c->state) && $this->bank->ledger()->primary($c->state, $id) === null) {
            $blocks[] = Block::notice('Diese Bank hat noch kein eigenes Girokonto. Ohne ein solches kann sie selbst nichts zahlen und nichts annehmen.', 'warning');
            $blocks[] = Block::form($route, [], 'Geschäftskonto eröffnen', ['id' => 'till']);
        }
        \array_push($blocks, ...$this->node->ui()->extensions('bank:incoming', $c, $bank));
        $proposals = \array_values(\array_filter($this->node->cases()->list($c->state, ['type' => 'payment.settlement', 'open' => true, 'entities' => [$id]], 100), static fn (CaseFile $case): bool => \in_array($id, [$case->partyId('debtorBank'), $case->partyId('creditorBank')], true)));
        $positions = $this->bank->payments()->positions($c->state, $id);
        $blocks[] = Block::section('Verrechnung mit anderen Banken', [
            Block::table(['partner' => 'Bank', 'owed:num' => 'Stand', 'limit:num' => 'Limit', 'action' => ''], \array_map(function (array $p) use ($c, $route): array {
                $debt = Num::of($p['owed'])->isPositive();
                $zero = Num::of($p['owed'])->isZero();

                return [
                    'partner' => $this->name($p['partner']), 'owed' => Inline::stack($this->money($c, $p['asset'], Num::plain(Num::of($p['owed'])->abs())), $zero ? 'ausgeglichen' : ($debt ? 'schulden wir' : 'bekommen wir')), 'limit' => $p['limit'] === null ? 'ohne' : CaseForm::number($p['limit']),
                    'action' => $debt ? Inline::link('Ausgleichen', $route . '/ausgleich', ['partner' => $p['partner'], 'wert' => $p['asset']]) : '',
                ];
            }, $positions), 'Keine offenen Beträge.'),
            ...($proposals === [] ? [] : [Block::table(['title' => 'Laufender Ausgleich', 'amount:num' => 'Betrag', 'status:clear' => 'Stand'], \array_map(fn (CaseFile $case): array => [
                '_route' => 'vorgaenge/' . $case->id, 'title' => $case->party($case->partyId('debtorBank') === $id ? 'creditorBank' : 'debtorBank')['name'], 'amount' => $this->sum($c, $case->value('amount')), 'status' => self::status($case),
            ], $proposals))]),
        ], 'Zahlungen zwischen Staaten sammeln sich hier, bis die Banken sie ausgleichen. Ist das Limit erreicht, nimmt die Bank keine weiteren Zahlungen aus diesem Staat an.');
        \array_push($blocks, ...$this->node->ui()->extensions('bank:business', $c, $bank));
        $accounts = $this->bank->ledger()->accounts($c->state, ['bank' => $id]);
        $customers = \array_values(\array_filter($accounts, static fn (Account $a): bool => $a->isCustomer()));
        $page = self::pageNumber($c);
        $shown = \array_slice($customers, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $balances = $this->bank->ledger()->many($c->state, $shown);
        $names = $this->bank->names(\array_map(static fn (Account $a): string => $a->holderId, $shown));
        $blocks[] = Block::section('Kunden', [
            Block::table(['holder' => 'Inhaber', 'account:clear' => 'Konto', 'balance:num' => 'Guthaben'], \array_map(fn (Account $a): array => [
                '_route' => 'bank/konten/' . $a->number, 'holder' => $a->type->holder ?: $names[$a->holderId], 'account' => Inline::stack($a->formatted(), $a->title),
                'balance' => $a->status === 'closed' ? Inline::badge('Geschlossen') : $this->money($c, $a->currency, $balances[$a->number]['amount']),
            ], $shown), 'Noch keine Kunden.'),
            ...self::pages($page, \count($customers), $route),
        ]);
        $internal = \array_values(\array_filter($accounts, static fn (Account $a): bool => !$a->isCustomer()));
        if ($internal !== []) {
            $blocks[] = Block::details('Eigene Konten der Bank', [Block::table(['account' => 'Konto', 'balance:num' => 'Stand'], \array_map(fn (Account $a): array => [
                '_route' => 'bank/konten/' . $a->number, 'account' => Inline::stack($a->kindTitle(), $a->partnerId === '' ? $a->formatted() : $this->name($a->partnerId)),
                'balance' => \implode(', ', \array_map(fn (string $asset, array $b): string => $this->money($c, $asset, $b['amount']), \array_map(\strval(...), \array_keys($balances = $this->bank->ledger()->balances($c->state, $a->number))), $balances)),
            ], $internal))]);
        }
        $rules = $this->bank->banks()->rules($c->state);
        $flag = static fn (string $name, bool $stored): bool => $c->error === null || $c->form() !== 'config' ? $stored : $c->old($name, '', 'config') === '1';
        $default = CaseForm::number((string)$this->bank->setting($c->state, 'clearingLimit'));
        $blocks[] = Block::details('Regeln der Bank', [Block::form($route, [
            Field::checkbox('active', 'Neue Konten eröffnen', $flag('active', (bool)$bank['active'])), Field::checkbox('autoApprove', 'Anträge ohne Prüfung annehmen', $flag('autoApprove', (bool)$bank['config']['autoApprove'])),
            ...\array_map(static fn (string $rule, string $title): Field => Field::checkbox($rule, $title, $flag($rule, (bool)$bank['config'][$rule])), \array_keys($rules), $rules),
            Field::checkbox('autoSettle', 'Ausgleich in derselben Währung sofort bestätigen', $flag('autoSettle', (bool)$bank['config']['autoSettle'])),
            self::numberField($c, 'clearingLimit', 'Verrechnungslimit je Partnerstaat', (string)$bank['config']['clearingLimit'], ['help' => "Leer: Es gilt die Vorgabe des Staates, {$default}. Das Limit gilt je Währung und für alle Banken eines Partnerstaates zusammen. Mehr als die Vorgabe erlaubt nur die Zentralbank."], 'config'),
        ], 'Regeln speichern', ['id' => 'config'])], $c->form() === 'config');
        $partners = [];
        foreach ($internal as $account) {
            if ($account->kind === 'clearing') {
                $partners[$account->number] = $this->name($account->partnerId) . ', bisher ' . ($account->creditLimit === null ? 'ohne Limit' : CaseForm::number($account->creditLimit));
            }
        }
        if ($partners !== []) {
            $blocks[] = Block::details('Limit eines Partners ändern', [Block::text('Haben die Banken eines Staates verschiedene Limits, gilt das höchste für alle zusammen. Keine einzelne Bank kommt über ihr eigenes.'), Block::form($route, [Field::select('account', 'Partnerbank', $partners, $c->old('account', '', 'limit')), self::numberField($c, 'limit', 'Neues Limit', '', ['help' => 'Leer: Es gilt wieder die Regel der Bank.'], 'limit')], 'Limit speichern', ['id' => 'limit'])], $c->form() === 'limit');
        }

        return new View($entity->name, $blocks, '', [new Button('Ämter vergeben', 'behoerden/' . $id, [], 'users'), ...($bank['central'] ? [new Button('Währung und Kurse', 'bank/waehrung')] : [])], ['bank/banken' => 'Banken']);
    }

    /** Wie viel Geld die Bank durch Überziehungen schaffen darf. Ändern kann das nur die Zentralbank. @param array<string, mixed> $bank @return list<Block> */
    private function oversight(Context $c, array $bank, string $route): array
    {
        $now = $this->bank->banks()->overdrafts($c->state, $bank['entity_id']);
        $main = $this->bank->currencies()->main($c->state);
        if ($main === '') {
            return [];
        }
        $over = Num::of($now['granted'])->isGreaterThan(Num::of($now['frame']));
        $blocks = [Block::section('Überziehungen', [
            ...($over ? [Block::notice('Diese Bank hat mehr vergeben, als ihr Rahmen erlaubt. Neue Überziehungen sind erst wieder möglich, wenn sie andere senkt.', 'warning')] : []),
            Block::facts(['Rahmen' => $this->money($c, $main, $now['frame']), 'Vergeben' => $this->money($c, $main, $now['granted']), 'Zurzeit im Minus' => $this->money($c, $main, $now['used'])]),
        ], 'Jedes Konto im Minus schafft neues Geld. Den Rahmen legt die Zentralbank fest.')];
        if ($this->isCentral($c)) {
            $default = static fn (string $limit): string => 'Leer: Es gilt die Vorgabe des Staates, ' . CaseForm::number($limit) . '.';
            $blocks[] = Block::details('Grenzen als Zentralbank ändern', [Block::form($route, [
                self::numberField($c, 'overdraftLimit', 'So viel darf die Bank ihren Kunden zusammen als Minus erlauben', (string)$bank['config']['overdraftLimit'], ['help' => $default((string)$this->bank->setting($c->state, 'overdraftLimit'))], 'oversight'),
                self::numberField($c, 'clearingLimit', 'So viel darf ein Partnerstaat dieser Bank schulden', (string)$bank['config']['clearingLimit'], ['help' => $default((string)$this->bank->setting($c->state, 'clearingLimit'))], 'oversight'),
            ], 'Grenzen speichern', ['id' => 'oversight'])], $c->form() === 'oversight');
        }

        return $blocks;
    }

    /** @param array<string, mixed> $bank */
    private function change(Context $c, array $bank, string $route): Response
    {
        $id = $bank['entity_id'];
        switch ($c->form()) {
            case 'approve':
                $case = $this->readable($c, $c->post('case'), 'bank.account');
                if ($case->partyId('bank') !== $id) {
                    throw UserError::notFound('Dieser Antrag');
                }

                return $this->done($c, $route, $this->act($c, $case, 'approve'), "Das Konto ist eröffnet: {$case->party('customer')['name']}.");
            case 'till':
                $till = $this->bank->banks()->openTill($c->state, $this->node->entities()->local($id));

                return $c->redirect($route, "Das Geschäftskonto {$till->formatted()} ist eröffnet.");
            case 'config':
                $this->bank->banks()->assertTrust($c->state, self::decimal($c, 'clearingLimit', 'Verrechnungslimit', false), (string)$bank['config']['clearingLimit'], $this->isCentral($c, $id), 'clearingLimit');
                $this->bank->banks()->configure($c->state, $id, ['autoApprove' => $c->post('autoApprove') === '1', 'autoSettle' => $c->post('autoSettle') === '1', 'clearingLimit' => self::decimal($c, 'clearingLimit', 'Verrechnungslimit', false)] + \array_map(static fn (string $rule): bool => $c->post($rule) === '1', \array_combine($rules = \array_keys($this->bank->banks()->rules($c->state)), $rules)) + $bank['config'], $c->post('active') === '1');

                return $c->redirect($route, 'Die Regeln sind gespeichert.');
            case 'limit':
                $account = $this->bank->ledger()->find($c->state, $c->post('account'));
                if ($account === null || $account->bankId !== $id || $account->kind !== 'clearing') {
                    throw new UserError('Bitte wähle eine Partnerbank.', 'account');
                }
                $limit = self::decimal($c, 'limit', 'Neues Limit', false);
                $this->bank->banks()->assertTrust($c->state, $limit, (string)$account->creditLimit, $this->isCentral($c, $id), 'limit');
                $this->bank->ledger()->setLimit($c->state, $account->number, $limit === '' ? null : $limit);

                return $c->redirect($route, 'Das Limit ist geändert.');
        }
        throw UserError::notFound('Diese Aktion');
    }

    private function settle(Context $c): View|Response
    {
        $bank = $this->bank->banks()->find($c->state, $c->param('id')) ?? throw UserError::notFound('Diese Bank');
        $id = $bank['entity_id'];
        if (!$c->may($id, 'payment.settlement.open')) {
            throw UserError::denied('Einen Ausgleich schlägt vor, wer bei dieser Bank ein passendes Amt hat.');
        }
        $debts = [];
        foreach ($this->bank->payments()->positions($c->state, $id) as $p) {
            $open = Num::of($p['owed'])->minus(Num::of($p['held']));
            if ($open->isPositive()) {
                $debts["{$p['partner']}|{$p['asset']}"] = "{$this->name($p['partner'])}: " . $this->money($c, $p['asset'], Num::plain($open));
            }
        }
        $route = "bank/banken/{$id}/ausgleich";
        $crumbs = ['bank/banken' => 'Banken', 'bank/banken/' . $id => $this->name($id)];
        if ($c->isPost()) {
            [$partner, $asset] = \explode('|', self::picked($c, 'debt', $debts), 2);
            $method = self::picked($c, 'method', self::METHODS);
            $data = ['amount' => Money::of($asset, self::decimal($c, 'amount', 'Betrag')), 'method' => $method] + ($c->post('note') === '' ? [] : ['note' => $c->post('note')]);
            if ($method === 'exchange') {
                [$value, $other] = self::moneyInput($c, 'counterAmount', 'Gegenwert');
                $data['counterAmount'] = Money::of($other, $value);
            }
            $case = $this->node->cases()->open($c->state, $c->actor(), 'payment.settlement', $id, ['debtorBank' => [$id], 'creditorBank' => [$partner]], $data, ['title' => 'Ausgleich: ' . $this->name($id) . ' und ' . $this->name($partner), 'step' => $c->stepId()]);

            return $this->done($c, 'bank/banken/' . $id, $case, $case->status === 'settled' ? 'Die Schuld ist ausgeglichen.' : 'Der Vorschlag liegt bei der Partnerbank.');
        }
        if ($debts === []) {
            return new View('Schuld ausgleichen', [Block::notice('Diese Bank schuldet gerade niemandem etwas. Hat ein Partner Schulden, schlägt er den Ausgleich vor.')], '', [], $crumbs);
        }
        $chosen = $c->query('partner') . '|' . $c->query('wert');
        $open = '';
        foreach ($this->bank->payments()->positions($c->state, $id) as $p) {
            if ("{$p['partner']}|{$p['asset']}" === $chosen) {
                $open = Num::plain(Num::of($p['owed'])->minus(Num::of($p['held'])));
            }
        }

        return new View('Schuld ausgleichen', [Block::form($route, [
            $this->pick($c, 'debt', 'Schuld gegenüber', $debts, $chosen), self::numberField($c, 'amount', 'Betrag', $open, ['required' => true]), Field::radio('method', 'Wie wird ausgeglichen?', self::METHODS, $c->old('method', 'reserve')),
            self::moneyField($c, 'counterAmount', 'Gegenwert bei Zahlung in einer anderen Währung'), Field::textarea('note', 'Bemerkung', $c->old('note'), ['max' => 2000, 'rows' => 3]),
        ], 'Ausgleich vorschlagen', ['cancel' => 'bank/banken/' . $id])], 'Die Partnerbank muss zustimmen. Erst dann sinkt die Schuld auf beiden Seiten.', [], $crumbs);
    }

    // Währung und Kurse

    private function currency(Context $c): View|Response
    {
        $currencies = $this->bank->currencies();
        $central = $this->bank->banks()->central($c->state);
        $edit = $central !== null && $this->can($c, $central->id, 'bank.central');
        if ($c->isPost()) {
            if ($central === null) {
                throw new UserError('Richte zuerst eine Zentralbank ein.');
            }
            $this->demand($c, $central->id, 'bank.central', 'Das darf nur die Zentralbank.');

            return $this->changeCurrency($c, $central);
        }
        $all = $currencies->all($c->state);
        $main = $currencies->main($c->state);
        $blocks = [$this->tabs('currency')];
        if ($central === null || $main === '') {
            $blocks[] = Block::notice('Dieser Staat hat noch keine eigene Währung.', 'info', $c->isGameMaster() ? new Button('Grundeinrichtung', 'bank/einstellungen') : null);
        }
        // Führt eine Bank-App die Konten, kennt µLink weder Geldmenge noch Buchungen.
        $app = $this->bank->keeper()->isApp($c->state);
        $blocks[] = Block::section('Währungen', [Block::table(['name' => 'Währung', 'issuer' => 'Staat'] + ($app ? [] : ['supply:num' => 'Geldmenge']) + ['status:clear' => 'Stand', 'action' => ''], \array_map(function (array $row) use ($c, $edit, $app): array {
            $own = $row['issuer'] === $c->state->id;

            return [
                'name' => Inline::stack($row['name'], $row['code']), 'issuer' => $c->stateName($row['issuer']), 'supply' => $own && !$app ? $this->money($c, $row['asset'], $this->bank->currencies()->supply($c->state, $row['asset'])) : '',
                'status' => $row['main'] ? Inline::badge('Hauptwährung', 'success') : ($own ? 'eigene Währung' : ($row['accepted'] ? 'wird angenommen' : Inline::badge('Wird nicht angenommen', 'warning'))),
                'action' => !$edit || $row['main'] ? '' : ($own ? Inline::post('Zur Hauptwährung machen', 'bank/waehrung', ['_form' => 'main', 'asset' => $row['asset']], '', 'Neue Konten und alle Vorgaben des Staates gelten dann in dieser Währung. Fortfahren?')
                    : Inline::post($row['accepted'] ? 'Nicht mehr annehmen' : 'Annehmen', 'bank/waehrung', ['_form' => 'accept', 'asset' => $row['asset'], 'accepted' => $row['accepted'] ? '0' : '1'])),
            ];
        }, \array_values($all)), 'Noch keine Währung.')]);
        \array_push($blocks, ...($app ? [] : $this->origins($c, $all)));
        $pairs = $currencies->pairs($c->state);
        foreach ($edit ? $pairs : [] as $p) {
            if ($currencies->offered($c->state, $p['base'], $p['quote']) !== null) {
                $blocks[] = Block::notice('Für ' . Money::parts($p['base'])[0] . ' in ' . Money::parts($p['quote'])[0] . ' hat der Partner einen neuen Kurs gemeldet, der noch nicht gilt.', 'warning', new Button('Kurs ansehen', 'bank/waehrung/kurs', ['von' => $p['base'], 'in' => $p['quote']]));
            }
        }
        $blocks[] = Block::section('Wechselkurse', [Block::table(['pair' => 'Kurs', 'mode' => 'Entstehung', 'spread:num' => 'Aufschlag', 'at' => 'Stand'], \array_map(fn (array $p): array => [
            '_route' => 'bank/waehrung/kurs?von=' . \rawurlencode($p['base']) . '&in=' . \rawurlencode($p['quote']), 'pair' => $p['rate'] === '' ? Money::parts($p['base'])[0] . ' in ' . Money::parts($p['quote'])[0] . ': noch kein Kurs' : '1 ' . Money::parts($p['base'])[0] . ' = ' . $this->rateText($c, $p['quote'], $p['rate']),
            'mode' => \explode(':', Currencies::MODES[$p['mode']])[0], 'spread' => CaseForm::number($p['spread']) . ' %', 'at' => (int)$p['updated_at'] === 0 ? '' : Inline::time((int)$p['updated_at']),
        ], $pairs), 'Noch keine Kurse. Ohne Kurs ist kein Umtausch möglich.')]);
        if ($edit) {
            $own = \array_filter($currencies->options($c->state), static fn (string $asset): bool => Money::parts($asset)[1] === $c->state->id, \ARRAY_FILTER_USE_KEY);
            if ($own !== [] && \count($all) > 1) {
                $blocks[] = Block::details('Kurs festlegen', [Block::form('bank/waehrung', [
                    Field::select('base', '1 Einheit', $own, $c->old('base', $main, 'rate')), Field::select('quote', 'kostet in', $currencies->options($c->state), $c->old('quote', '', 'rate')), self::numberField($c, 'rate', 'Kurs', '', ['help' => 'Leer lassen, wenn der Kurs vom Partner kommt.'], 'rate'),
                    Field::radio('mode', 'Wie geht es weiter?', Currencies::MODES, $c->old('mode', 'fixed', 'rate')), self::numberField($c, 'spread', 'Aufschlag der Bank in Prozent', '0', [], 'rate'), self::numberField($c, 'step', 'Größte Änderung je Tag in Prozent, nur bei Marktkursen', '2', [], 'rate'),
                ], 'Kurs speichern', ['id' => 'rate'])], $c->form() === 'rate');
            }
            if ($own !== [] && !$app) {
                $blocks[] = Block::details('Geld schaffen oder einziehen', [Block::form('bank/waehrung', [
                    Field::radio('direction', 'Vorgang', ['in' => 'Neues Geld auf das Konto', 'out' => 'Geld vom Konto einziehen'], $c->old('direction', 'in', 'issue')), self::moneyField($c, 'amount', 'Betrag', ['amount' => ''] + Money::of((string)\array_key_first($own), '0'), ['required' => true], 'issue'),
                    Field::text('account', 'Konto', $c->old('account', $c->query('konto'), 'issue'), ['required' => true, 'max' => 60]), Field::text('reason', 'Grund', $c->old('reason', '', 'issue'), ['required' => true, 'max' => 250, 'help' => 'Der Grund bleibt im Verlauf der Geldschöpfung stehen.']),
                ], 'Buchen', ['id' => 'issue', 'confirm' => 'Diese Buchung ändert die Geldmenge. Fortfahren?'])], $c->form() === 'issue' || $c->query('konto') !== '');
            }
            $blocks[] = Block::details('Eigene Währung anlegen oder umbenennen', [Block::form('bank/waehrung', [
                Field::text('code', 'Kürzel', $c->old('code', '', 'define'), ['required' => true, 'max' => 8, 'placeholder' => 'TAL']), Field::text('name', 'Name', $c->old('name', '', 'define'), ['required' => true, 'max' => 60, 'placeholder' => 'Taler']),
                Field::make('number', 'decimals', 'Nachkommastellen', $c->old('decimals', '2', 'define'), ['required' => true, 'min' => 0, 'max' => 4]),
            ], 'Speichern', ['id' => 'define'])], $c->form() === 'define');
        }
        $issue = $central === null || $app ? null : ($this->bank->ledger()->accounts($c->state, ['bank' => $central->id, 'kinds' => ['issue']])[0] ?? null);
        if ($issue !== null) {
            $blocks[] = Block::section('Geldschöpfung', [Block::table(['at' => 'Wann', 'text:clear' => 'Grund', 'actor:clear' => 'Wer', 'amount:num' => 'Betrag'], \array_map(fn (array $r): array => [
                'at' => Inline::time((int)$r['at']), 'text' => $r['text'], 'actor' => $r['actor'], 'amount' => $this->money($c, $r['asset'], Num::plain(Num::of($r['amount'])->negated())),
            ], $this->bank->ledger()->statement($c->state, $issue->number, [], 20)))], 'Jeder kann nachlesen, wann die Zentralbank Geld geschaffen hat.');
        }

        return new View('Währung und Kurse', $blocks);
    }

    /** Woher das Geld auf den Konten kommt, für jede eigene Währung. @param array<string, array<string, mixed>> $all @return list<Block> */
    private function origins(Context $c, array $all): array
    {
        $rows = [];
        foreach ($all as $asset => $currency) {
            if ($currency['issuer'] !== $c->state->id) {
                continue;
            }
            $origin = $this->bank->currencies()->origin($c->state, (string)$asset);
            $rows[] = ['code' => $currency['code']] + \array_map(fn (string $amount): string => $this->money($c, (string)$asset, $amount), $origin);
        }

        return $rows === [] ? [] : [Block::section('Woher das Geld kommt', [Block::table(['code' => 'Währung', 'issued:num' => 'Zentralbank', 'overdrawn:num' => 'Konten im Minus', 'exchanged:num' => 'Umtausch', 'abroad:num' => 'Ausland', 'total:num' => 'Guthaben'], $rows)], 'Zur Geldmenge zählt, was die Zentralbank geschaffen hat und was durch Konten im Minus dazukam. Umtausch und Zahlungen mit dem Ausland verschieben Geld zwischen Währungen und Staaten.')];
    }

    private function rateText(Context $c, string $quote, string $rate): string
    {
        return CaseForm::number($rate) . ' ' . $this->code($c, $quote);
    }

    private function changeCurrency(Context $c, \MuLink\Identity\Entity $central): Response
    {
        $currencies = $this->bank->currencies();
        $route = 'bank/waehrung';
        switch ($c->form()) {
            case 'main':
                $currencies->setMain($c->state, $c->post('asset'));

                return $c->redirect($route, 'Die Hauptwährung ist geändert.');
            case 'accept':
                $currencies->setAccepted($c->state, $c->post('asset'), $c->post('accepted') === '1');

                return $c->redirect($route, $c->post('accepted') === '1' ? 'Zahlungen in dieser Währung sind wieder möglich.' : 'Banken lehnen Zahlungen in dieser Währung ab jetzt ab.');
            case 'define':
                $asset = $currencies->define($c->state, $c->post('code'), $c->post('name'), (int)$c->post('decimals'));
                $currencies->publish($c->state, $asset);

                return $c->redirect($route, 'Die Währung ist gespeichert.');
            case 'rate':
                $rate = self::decimal($c, 'rate', 'Kurs', false);
                $base = $c->post('base');
                if (Money::parts($base)[1] !== $c->state->id) {
                    throw new UserError('Kurse legst du für eine eigene Währung fest.', 'base');
                }
                if ($rate === '' && $c->post('mode') !== 'partner') {
                    throw new UserError('Bitte gib einen Kurs an.', 'rate');
                }
                $back = $currencies->pair($c->state, $c->post('quote'), $base)['rate'] ?? '';
                $this->node->db->transaction(function () use ($c, $currencies, $base, $rate): void {
                    $currencies->configurePair($c->state, $base, $c->post('quote'), $c->post('mode'), self::decimal($c, 'spread', 'Aufschlag', false) ?: '0', self::decimal($c, 'step', 'Änderung je Tag', false) ?: '2');
                    if ($rate !== '') {
                        $currencies->setRate($c->state, $base, $c->post('quote'), $rate, 'central_bank', $this->label($c));
                    } elseif ($currencies->offered($c->state, $base, $c->post('quote')) !== null) {
                        $currencies->adopt($c->state, $base, $c->post('quote'), $this->label($c));
                    }
                });

                $now = $currencies->pair($c->state, $c->post('quote'), $base)['rate'] ?? '';
                if ($now !== $back) {
                    return $c->redirect($route, 'Der Kurs ist gespeichert und wird veröffentlicht. Der Kurs der Gegenrichtung passte nicht mehr dazu und ist jetzt 1 ' . Money::parts($c->post('quote'))[0] . ' = ' . $this->rateText($c, $base, $now) . '.');
                }

                return $c->redirect($route, 'Der Kurs ist gespeichert und wird veröffentlicht.');
            case 'adopt':
                $currencies->adopt($c->state, $c->post('base'), $c->post('quote'), $this->label($c));

                return $c->redirect('bank/waehrung/kurs?von=' . \rawurlencode($c->post('base')) . '&in=' . \rawurlencode($c->post('quote')), 'Der Kurs des Partners gilt jetzt auch hier.');
            case 'issue':
                [$amount, $asset] = self::moneyInput($c, 'amount', 'Betrag');
                $account = $this->bank->ledger()->find($c->state, $c->post('account'));
                if ($account === null || !$account->isCustomer() || !$account->type->money) {
                    throw new UserError('Dieses Konto gibt es hier nicht.', 'account');
                }
                $currencies->issue($c->state, $this->who($c), $asset, $account->number, $c->post('direction') === 'out' ? '-' . $amount : $amount, $c->post('reason'), $c->stepId());

                return $c->redirect($route, 'Die Geldmenge ist geändert.');
        }
        throw UserError::notFound('Diese Aktion');
    }

    private function pair(Context $c): View
    {
        $pair = $this->bank->currencies()->pair($c->state, $c->query('von'), $c->query('in')) ?? throw UserError::notFound('Dieser Kurs');
        $codes = [Money::parts($pair['base'])[0], Money::parts($pair['quote'])[0]];
        $history = $this->bank->currencies()->history($c->state, $pair['base'], $pair['quote'], 90);
        $foreign = $this->bank->currencies()->history($c->state, $pair['quote'], $pair['base'], 1, Money::parts($pair['quote'])[1]);
        $blocks = [Block::facts([
            'Kurs' => $pair['rate'] === '' ? 'noch keiner' : "1 {$codes[0]} = " . $this->rateText($c, $pair['quote'], $pair['rate']), 'Entstehung' => Currencies::MODES[$pair['mode']], 'Aufschlag beim Umtausch' => CaseForm::number($pair['spread']) . ' %',
            'Kurs des Partners' => $foreign === [] ? '' : "1 {$codes[1]} = " . $this->rateText($c, $pair['base'], $foreign[0]['rate']),
        ])];
        $offered = $this->bank->currencies()->offered($c->state, $pair['base'], $pair['quote']);
        $central = $this->bank->banks()->central($c->state);
        if ($offered !== null) {
            $blocks[] = Block::notice("Der Partner meldet 1 {$codes[0]} = " . $this->rateText($c, $pair['quote'], $offered['rate']) . '. Das weicht um mehr als ' . Currencies::JUMP . ' Prozent ab. Es gilt weiter der bisherige Kurs, bis die Zentralbank den neuen übernimmt.', 'warning');
            if ($central !== null && $this->can($c, $central->id, 'bank.central')) {
                $blocks[] = Block::form('bank/waehrung', [Field::hidden('base', $pair['base']), Field::hidden('quote', $pair['quote'])], 'Neuen Kurs übernehmen', ['id' => 'adopt']);
            }
        }
        if (\count($history) > 1) {
            $blocks[] = Block::chart(\array_map(static fn (array $r): array => ['x' => $c->date((int)$r['at']), 'y' => Num::float($r['rate'])], $history), ['title' => "Kurs von 1 {$codes[0]}", 'unit' => $codes[1]]);
        }
        $blocks[] = Block::section('Verlauf', [Block::table(['at' => 'Wann', 'rate:num' => 'Kurs', 'source' => 'Quelle'], \array_map(fn (array $r): array => [
            'at' => Inline::time((int)$r['at']), 'rate' => $this->rateText($c, $pair['quote'], $r['rate']), 'source' => (Currencies::SOURCES[$r['source']] ?? $r['source']) . ($r['actor'] === '' ? '' : ', ' . $r['actor']),
        ], \array_reverse($history)))]);

        return new View("{$codes[0]} in {$codes[1]}", $blocks, '', [], ['bank/banken' => 'Banken', 'bank/waehrung' => 'Währung und Kurse']);
    }
}
