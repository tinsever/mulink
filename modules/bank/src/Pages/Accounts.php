<?php

declare(strict_types=1);

namespace MuLink\Bank\Pages;

use MuLink\Bank\Account;
use MuLink\Bank\Keeper;
use MuLink\Bank\Ledger;
use MuLink\Bank\Money;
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

/** Konten, Auszüge und Überweisungen. */
final class Accounts extends Page
{
    private const STATUS = ['active' => ['Aktiv', 'success'], 'frozen' => ['Gesperrt', 'warning'], 'closed' => ['Geschlossen', 'neutral']];

    public function register(Ui $ui): void
    {
        $this->route($ui, 'konten', $this->list(...), 'accounts');
        $this->route($ui, 'konten/neu', $this->open(...), 'accounts', ['figure' => true]);
        $this->route($ui, 'konten/{nr}', $this->show(...), 'accounts');
        $this->route($ui, 'konten/{nr}/auszug', $this->export(...), 'accounts');
        $this->route($ui, 'ueberweisung', $this->transfer(...), 'accounts', ['figure' => true]);
        $this->nav($ui, 'accounts', 'Konten', 'konten', 'wallet', 70, [
            // Ein Konto bei einer Bank im Ausland gibt es auch ohne eigene Konten.
            'visible' => fn (Context $c): bool => $this->bank->keeper()->mode($c->state) !== Keeper::MANUAL || ($c->figure() !== null && $this->bank->banks()->abroad($c->state, \array_keys($c->principalOptions('bank.view'))) !== []),
        ]);
        $ui->dashboard(fn (Context $c): ?Block => $this->bank->reading(fn (): ?Block => $this->widget($c)), 'konten', 'Meine Konten', ['for' => ['member'], 'module' => 'bank', 'hint' => 'Kontostände aus dem Modul Bank']);
        $ui->extend('case:bank.account', function (Context $c, CaseFile $case): array {
            $account = $this->bank->isEnabled($c->state) && !$this->bank->keeper()->isApp($c->state) ? $this->bank->ledger()->find($c->state, (string)$case->value('accountNumber', '')) : null;

            return $account === null || $account->caseId !== $case->id || !$this->sees($c, $account) ? [] : [Block::notice('Zu diesem Vorgang gehört das Konto ' . $account->formatted() . '.', 'info', new Button('Konto öffnen', 'bank/konten/' . $account->number))];
        });
    }

    private function widget(Context $c): ?Block
    {
        if (!$this->bank->isEnabled($c->state) || $c->figure() === null) {
            return null;
        }
        $accounts = $this->ownAccounts($c);

        return $accounts === [] ? null : Block::section('Meine Konten', [$this->accountTable($c, \array_slice($accounts, 0, 5))], '', [new Button('Alle Konten', 'bank/konten')]);
    }

    /** Einsehen dürfen ein Konto sein Inhaber, die kontoführende Bank und die Spielleitung. */
    private function sees(Context $c, Account $account): bool
    {
        return ($account->isCustomer() && $c->may($account->holderId, 'bank.view')) || $this->staff($c, $account);
    }

    private function staff(Context $c, Account $account): bool
    {
        return $this->can($c, $account->bankId, 'bank.manage');
    }

    private function list(Context $c): View
    {
        $holders = \array_keys($c->principalOptions('bank.view'));
        $app = $this->bank->keeper()->isApp($c->state);
        $accounts = $app ? [] : $this->ownFirst($c, $this->bank->ledger()->accounts($c->state, ['holders' => $holders, 'kinds' => $this->bank->kinds()->customers()]));
        $open = \array_values(\array_filter($accounts, static fn (Account $a): bool => $a->status !== 'closed'));
        $closed = \array_values(\array_filter($accounts, static fn (Account $a): bool => $a->status === 'closed'));
        $blocks = [$this->keeperNotice($c), $app ? null : $this->table($c, $open, 'Du hast noch kein Konto.')];
        $abroad = $this->bank->banks()->abroad($c->state, $holders);
        if ($abroad !== []) {
            $blocks[] = Block::section('Konten im Ausland', [Block::table(['bank' => 'Bank', 'holder:clear' => 'Inhaber', 'balance:num' => 'Letzter Auszug'], \array_map(fn (CaseFile $case): array => [
                '_route' => 'vorgaenge/' . $case->id, 'bank' => Inline::stack($case->party('bank')['name'], (string)$case->value('accountNumber', '')), 'holder' => $case->party('customer')['name'], 'balance' => $this->lastStatement($c, $case),
            ], $abroad))], 'Einen Kontoauszug forderst du in der Akte des Kontos an.');
        }
        $pending = \array_values(\array_filter($this->node->cases()->list($c->state, ['type' => 'bank.account', 'status' => 'applied', 'entities' => $holders], 50), static fn (CaseFile $case): bool => \in_array($case->partyId('customer'), $holders, true)));
        if ($pending !== []) {
            $blocks[] = Block::section('Beantragt', [Block::table(['bank' => 'Bank', 'holder:clear' => 'Inhaber', 'status:clear' => 'Stand'], \array_map(static fn (CaseFile $case): array => ['_route' => 'vorgaenge/' . $case->id, 'bank' => $case->party('bank')['name'], 'holder' => $case->party('customer')['name'], 'status' => self::status($case)], $pending))]);
        }
        if ($closed !== []) {
            $blocks[] = Block::details('Geschlossene Konten', [$this->table($c, $closed, '')]);
        }

        return new View('Konten', \array_values(\array_filter($blocks)), '', $c->figure() === null ? [] : [...($open === [] && $abroad === [] ? [] : [new Button('Überweisen', 'bank/ueberweisung', [], 'paper-plane', true)]), new Button('Konto eröffnen', 'bank/konten/neu', [], 'plus')]);
    }

    private function lastStatement(Context $c, CaseFile $case): string
    {
        $parts = [];
        foreach ($case->value('balances', []) as $row) {
            $parts[] = $this->money($c, $row['asset'] . (isset($row['issuer']) ? '@' . $row['issuer'] : ''), $row['closing']);
        }

        return $parts === [] ? 'noch keiner' : \implode(', ', $parts);
    }

    /** @param list<Account> $accounts */
    private function table(Context $c, array $accounts, string $empty): Block
    {
        $funds = $this->funds($c, $accounts);
        $names = $this->bank->names(\array_merge(...\array_map(static fn (Account $a): array => [$a->holderId, $a->bankId], $accounts)));

        return Block::table(['account' => 'Konto', 'holder:clear' => 'Inhaber', 'bank:clear' => 'Bank', 'balance:num' => 'Verfügbar'], \array_map(static fn (Account $a): array => [
            '_route' => 'bank/konten/' . $a->number, 'account' => Inline::stack($a->title ?: $a->kindTitle(), $a->formatted()), 'holder' => $names[$a->holderId], 'bank' => $names[$a->bankId],
            'balance' => $a->status !== 'active' ? Inline::badge(...self::STATUS[$a->status]) : ($a->type->money ? $funds[$a->number] : Inline::link('Bestand ansehen', 'bank/konten/' . $a->number)),
        ], $accounts), $empty);
    }

    private function open(Context $c): View|Response
    {
        $holders = $c->principalOptions('bank.account.open');
        $banks = [];
        $unstaffed = [];
        $staffed = $this->bank->banks()->staffed($c->state, 'bank.account.approve');
        // Führt eine Bank-App die Konten, prüft sie jeden Antrag selbst.
        $app = $this->bank->keeper()->isApp($c->state);
        $opens = $app || $this->bank->keepsBooks($c->state);
        foreach ($this->bank->banks()->all($c->state, true) as $bank) {
            if (!$app && !$bank['config']['autoApprove'] && !\in_array($bank['entity_id'], $staffed, true)) {
                $unstaffed[$bank['entity_id']] = $bank['entity']->name;
            }
            $banks[$bank['entity_id']] = $bank['entity']->name . (isset($unstaffed[$bank['entity_id']]) ? ' (zurzeit kein Amt besetzt)' : '');
        }
        // Eine Bank-App kann ohne Währung in µLink auskommen. Dann nimmt sie ihre eigene.
        $currencies = $this->bank->currencies()->options($c->state);
        if ($c->isPost()) {
            $holder = $this->node->entities()->local(self::picked($c, 'holder', $holders));
            $bankId = self::picked($c, 'bank', $banks);
            if (!$opens) {
                throw new UserError('Konten sind in diesem Staat ausgeschaltet.');
            }
            $asset = $currencies === [] && $app ? '' : self::picked($c, 'currency', $currencies);
            $bank = $this->bank->banks()->find($c->state, $bankId);
            if ($app || !$bank['config']['autoApprove']) {
                $case = $this->node->cases()->open($c->state, $c->actor(), 'bank.account', $holder->id, ['customer' => [$holder->id], 'bank' => [$bankId]], ['accountKind' => 'current'] + ($asset === '' ? [] : ['currency' => Money::parts($asset)[0]]) + ($c->post('title') === '' ? [] : ['purpose' => $c->post('title')]), ['title' => "Konto: {$holder->name}", 'step' => $c->stepId()]);

                return $this->done($c, 'vorgaenge/' . $case->id, $case, $app || $this->bank->banks()->isStaffed($c->state, $bankId, 'bank.account.approve') ? "{$case->party('bank')['name']} prüft deinen Antrag." : "Der Antrag ist gespeichert. {$case->party('bank')['name']} hat zurzeit kein besetztes Amt, die Betreiber wissen Bescheid.");
            }
            $account = $this->bank->banks()->openAccount($c->state, $bankId, $holder, asset: $asset, title: $c->post('title'));

            return $c->redirect('bank/konten/' . $account->number, 'Das Konto ist eröffnet.');
        }
        $known = [];
        foreach ($this->node->peers()->connected($c->state) as $peer) {
            $bank = \count($known) < 8 ? $this->bank->banks()->inState($c->state, $peer['peer_id'], \array_keys($holders)) : null;
            if ($bank !== null) {
                $known[] = new Button("{$bank['name']}, {$c->stateName($peer['peer_id'])}", 'vorgaenge/neu/bank.account', ['an' => $bank['id'], 'accountKind' => 'current']);
            }
        }
        $abroad = Block::section('Bei einer Bank in einem anderen Staat', [Block::buttons([...$known, new Button($known === [] ? 'Antrag stellen' : 'Andere Bank', 'vorgaenge/neu/bank.account')])], 'Du stellst einen Antrag. Die Bank eröffnet das Konto und nennt dir die Nummer.');
        if ($banks === [] || !$opens) {
            return new View('Konto eröffnen', [Block::notice('In diesem Staat eröffnet gerade keine Bank Konten.'), $abroad], '', [], ['bank/konten' => 'Konten']);
        }

        // Eine einzige Bank steht nicht zur Auswahl. Dann sagt es ein Hinweis.
        $hint = \count($banks) === 1 && $unstaffed !== [] ? [Block::notice('Bei ' . \reset($unstaffed) . ' ist zurzeit kein Amt besetzt. Dein Antrag bleibt liegen, bis jemand das Amt übernimmt. Die Betreiber erfahren davon.', 'warning')] : [];

        return new View('Konto eröffnen', [...$hint, Block::form('bank/konten/neu', [
            $this->pick($c, 'holder', 'Inhaber', $holders, $c->figure()->id), $this->pick($c, 'bank', 'Bank', $banks),
            ...($currencies === [] && $app ? [] : [$this->pick($c, 'currency', 'Währung', $currencies, $this->bank->currencies()->main($c->state))]),
            Field::text('title', 'Bezeichnung', $c->old('title'), ['max' => 120, 'placeholder' => 'Haushaltskasse']),
        ], 'Konto eröffnen', ['cancel' => 'bank/konten']), $abroad], '', [], ['bank/konten' => 'Konten']);
    }

    private function find(Context $c): Account
    {
        $account = $this->bank->keeper()->isApp($c->state) ? null : $this->bank->ledger()->find($c->state, $c->param('nr'));
        if ($account === null || !$this->sees($c, $account)) {
            throw UserError::notFound('Dieses Konto');
        }

        return $account;
    }

    private function show(Context $c): View|Response
    {
        $account = $this->find($c);
        $route = 'bank/konten/' . $account->number;
        $ledger = $this->bank->ledger();
        $owner = $account->isCustomer() && $this->can($c, $account->holderId, 'payment.transfer.open');
        $pays = $account->kind === 'current' && $account->status === 'active' && $c->may($account->holderId, 'payment.transfer.open');
        if ($c->isPost()) {
            return $this->change($c, $account, $route, $pays);
        }
        $page = self::pageNumber($c);
        $blocks = [];
        if ($account->status !== 'active') {
            $blocks[] = Block::notice($account->status === 'frozen' ? 'Die Bank hat dieses Konto gesperrt. Gutschriften kommen an, Abgänge sind nicht möglich.' : 'Dieses Konto ist geschlossen.', 'warning');
        }
        $balances = $ledger->balances($c->state, $account->number);
        if (!$account->type->money) {
            $blocks[] = Block::section('Bestand', [Block::table(['asset' => 'Wert', 'held:num' => 'Davon vorgemerkt'], \array_map(fn (string $asset): array => ['asset' => $this->value($c, $asset, $balances[$asset]['amount']), 'held' => $balances[$asset]['held'] === '0' ? '' : $this->money($c, $asset, $balances[$asset]['held'])], \array_map(\strval(...), \array_keys($balances))), 'Hier liegt gerade nichts.')]);
        } else {
            $tiles = [];
            foreach ($balances as $asset => $b) {
                $notes = \array_filter([$b['held'] === '0' ? '' : $this->money($c, $asset, $b['held']) . ' vorgemerkt', $b['available'] !== null && $b['available'] !== $b['amount'] ? $this->money($c, $asset, $b['available']) . ' verfügbar' : '']);
                $tiles[] = ['label' => $asset === $account->currency || !$account->isCustomer() ? 'Kontostand' : 'Weitere Währung', 'value' => $this->money($c, $asset, $b['amount']), 'note' => \implode(', ', $notes)];
            }
            $blocks[] = Block::tiles($tiles);
        }
        if ($account->kind === 'current' && $account->status === 'active' && !$pays && $c->isGameMaster() && $this->node->entities()->find($account->holderId)?->isPersonal() !== true) {
            $blocks[] = Block::notice("Überweisen kann von hier nur, wer beim Inhaber die Befugnis „Geld überweisen“ hat ({$this->name($account->holderId)}). Ein solches Amt vergibst du unter „Behörden und Ämter“.", 'info', new Button('Ämter vergeben', 'behoerden/' . $account->holderId));
        }
        $blocks[] = Block::facts([
            'Inhaber' => self::entityLink($account->holderId, $this->name($account->holderId)), 'Bank' => self::entityLink($account->bankId, $this->name($account->bankId)), 'Art' => $account->kindTitle(), 'Partnerbank' => $account->partnerId === '' ? '' : $this->name($account->partnerId),
            'Grenze' => $account->creditLimit === null || $account->creditLimit === '0' || !$account->type->money ? '' : $this->money($c, $account->currency, $account->creditLimit) . ' im Minus', 'Eröffnet' => Inline::time($account->openedAt, true), 'Vorgang' => $account->caseId === null ? '' : Inline::link('Akte des Kontos', 'vorgaenge/' . $account->caseId),
        ]);
        $holds = $ledger->holds($c->state, $account->number);
        if ($holds !== []) {
            $blocks[] = Block::section('Vorgemerkt', [Block::table(['at' => 'Seit', 'text:clear' => 'Wofür', 'amount:num' => 'Betrag'], \array_map(fn (array $h): array => [
                'at' => Inline::time((int)$h['created_at']), 'text' => $h['case_id'] === null ? $h['text'] : Inline::link($h['text'] ?: 'Vorgang öffnen', 'vorgaenge/' . $h['case_id']), 'amount' => $this->value($c, $h['asset'], $h['amount']),
            ], $holds))], 'Diese Beträge sind reserviert und noch nicht gebucht.');
        }
        $rows = $ledger->statement($c->state, $account->number, [], self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE);
        $shown = \array_slice($rows, 0, self::PER_PAGE);
        $blocks[] = Block::section('Umsätze', [
            Block::table(['at' => 'Wann', 'text:clear' => 'Zweck', 'amount:num' => 'Betrag', 'after:num' => 'Danach'], \array_map(fn (array $r, string $other): array => [
                'at' => Inline::time((int)$r['at']), 'text' => Inline::stack($r['case_id'] === null ? $r['text'] : Inline::link($r['text'] ?: 'Vorgang öffnen', 'vorgaenge/' . $r['case_id']), $other),
                'amount' => $this->value($c, $r['asset'], $r['amount']), 'after' => $this->money($c, $r['asset'], $r['balance_after']),
            ], $shown, $this->bank->payments()->counterparties($c->state, $shown)), 'Noch keine Umsätze.'),
            ...self::pages($page, ($page - 1) * self::PER_PAGE + \count($rows), $route),
        ], '', [new Button('Als Tabelle herunterladen', $route . '/auszug')]);
        if ($pays) {
            $currencies = $this->bank->currencies()->options($c->state);
            if (\count($currencies) > 1) {
                $blocks[] = Block::details('Geld umtauschen', [Block::form($route, [self::moneyField($c, 'amount', 'Abgeben', null, ['required' => true], 'exchange'), Field::select('to', 'Bekommen in', $currencies, $c->old('to', '', 'exchange'))], 'Umtauschen', ['id' => 'exchange'])], $c->form() === 'exchange');
            }
        }
        if ($account->kind === 'current' && $account->status !== 'closed') {
            if ($this->staff($c, $account)) {
                $blocks[] = Block::details('Kontoführung der Bank', [
                    Block::form($route, [self::numberField($c, 'limit', 'Das Konto darf so weit ins Minus', (string)$account->creditLimit, ['required' => true, 'help' => $this->overdraftHelp($c, $account)], 'limit')], 'Grenze speichern', ['id' => 'limit']),
                    Block::form($route, [Field::hidden('status', $account->status === 'frozen' ? 'active' : 'frozen')], $account->status === 'frozen' ? 'Konto freigeben' : 'Konto sperren', ['id' => 'status', 'style' => $account->status === 'frozen' ? '' : 'danger']),
                ], $c->form() === 'limit');
            }
            if ($account->caseId === null && ($owner || $this->staff($c, $account))) {
                $blocks[] = Block::details('Konto schließen', [Block::form($route, [], 'Konto schließen', ['id' => 'close', 'style' => 'danger', 'confirm' => 'Dieses Konto endgültig schließen?'])]);
            }
        }

        return new View(($account->title ?: $account->kindTitle()) . ' ' . $account->formatted(), $blocks, '', $pays ? [new Button('Überweisen', 'bank/ueberweisung', ['von' => $account->number], 'paper-plane', true)] : [], ['bank/konten' => 'Konten'], $account->status === 'active' ? null : Inline::badge(...self::STATUS[$account->status]));
    }

    private function overdraftHelp(Context $c, Account $account): string
    {
        if ($this->bank->banks()->find($c->state, $account->holderId) !== null) {
            return 'Dieses Konto gehört einer Bank. Ein Minus schafft neues Geld, deshalb erlaubt es nur die Zentralbank.';
        }
        $now = $this->bank->banks()->overdrafts($c->state, $account->bankId, $account->number);
        $main = $this->bank->currencies()->main($c->state);

        return 'Ein Minus schafft neues Geld und zählt zur Geldmenge. Die Bank darf ihren Kunden zusammen ' . $this->money($c, $main, $now['frame']) . ' erlauben, an andere Konten sind ' . $this->money($c, $main, $now['granted']) . ' vergeben.';
    }

    private function change(Context $c, Account $account, string $route, bool $pays): Response
    {
        if ($account->kind !== 'current') {
            throw new UserError($account->type->notes['change'] ?? 'Dieses Konto führt die Bank für sich selbst.');
        }
        switch ($c->form()) {
            case 'exchange':
                if (!$pays) {
                    throw UserError::denied('Geld umtauschen darf nur, wer von diesem Konto überweisen darf.');
                }
                [$amount, $asset] = self::moneyInput($c, 'amount', 'Abgeben');
                $to = self::picked($c, 'to', $this->bank->currencies()->options($c->state));
                $bought = $this->bank->currencies()->exchange($c->state, $c->actor(), $account->number, $asset, $to, $amount, $c->stepId());

                return $c->redirect($route, "Du hast {$this->money($c, $to, $bought)} erhalten.");
            case 'limit':
                $this->demand($c, $account->bankId, 'bank.manage');
                $this->bank->banks()->grantOverdraft($c->state, $account->number, self::decimal($c, 'limit', 'Grenze'), $this->isCentral($c));

                return $c->redirect($route, 'Die Grenze ist geändert.');
            case 'status':
                $this->demand($c, $account->bankId, 'bank.manage');
                if ($account->status === 'closed' || !\in_array($c->post('status'), ['active', 'frozen'], true)) {
                    throw new UserError('Das Konto ist schon geschlossen.');
                }
                $this->bank->ledger()->setStatus($c->state, $account->number, $c->post('status'));

                return $c->redirect($route, $c->post('status') === 'frozen' ? 'Das Konto ist gesperrt.' : 'Das Konto ist wieder frei.');
            case 'close':
                if (!$this->can($c, $account->holderId, 'payment.transfer.open') && !$this->staff($c, $account)) {
                    throw UserError::denied('Schließen darf das Konto nur der Inhaber oder die Bank.');
                }
                if ($account->caseId !== null) {
                    throw new UserError('Dieses Konto schließt du in der Akte des Kontos.');
                }
                $this->bank->ledger()->setStatus($c->state, $account->number, 'closed');

                return $c->redirect('bank/konten', 'Das Konto ist geschlossen.');
        }
        throw UserError::notFound('Diese Aktion');
    }

    private function export(Context $c): Response
    {
        $account = $this->find($c);
        $out = "\u{feff}Zeit;Zweck;Gegenseite;Betrag;Wert;Danach\r\n";
        $cell = static fn (string $v): string => '"' . \str_replace('"', '""', \preg_match('/^[=+\-@\t]/', $v) === 1 ? "'" . $v : $v) . '"';
        for ($offset = 0; ($rows = $this->bank->ledger()->statement($c->state, $account->number, [], 500, $offset)) !== [] && $offset < 20000; $offset += 500) {
            $others = $this->bank->payments()->counterparties($c->state, $rows);
            foreach ($rows as $i => $r) {
                $asset = Money::isCurrency($r['asset']) ? Money::parts($r['asset'])[0] : ($this->bank->assetName($c->state, $r['asset'])['name'] ?? $r['asset']);
                $out .= \implode(';', [$c->date((int)$r['at'], true), $cell($r['text']), $cell($others[$i]), \str_replace('.', ',', $r['amount']), $cell($asset), \str_replace('.', ',', $r['balance_after'])]) . "\r\n";
            }
        }

        return Response::download($out, "Konto {$account->number}.csv", 'text/csv; charset=utf-8');
    }

    // Überweisung

    /** @return array<string, string> `Nummer` oder `Bank|Nummer` bei Konten im Ausland */
    private function sources(Context $c): array
    {
        $holders = \array_keys($c->principalOptions('payment.transfer.open'));
        $options = [];
        $accounts = $this->bank->keeper()->isApp($c->state) ? [] : $this->ownFirst($c, $this->bank->ledger()->accounts($c->state, ['holders' => $holders, 'kinds' => ['current'], 'status' => 'active']));
        $funds = $this->funds($c, $accounts);
        $names = $this->bank->names(\array_map(static fn (Account $a): string => $a->holderId, $accounts));
        foreach ($accounts as $a) {
            $options[$a->number] = "{$names[$a->holderId]}: " . ($a->title ?: $a->kindTitle()) . " {$a->formatted()}, verfügbar {$funds[$a->number]}";
        }
        foreach ($this->bank->banks()->abroad($c->state, $holders) as $case) {
            if ($case->value('accountKind', 'current') === 'current') {
                $options[$case->partyId('bank') . '|' . $case->value('accountNumber')] = "{$case->party('customer')['name']}: {$case->value('accountNumber')} ({$case->party('bank')['name']}, " . $c->stateName($case->party('bank')['state']) . ')';
            }
        }

        return $options;
    }

    private function transfer(Context $c): View|Response
    {
        $sources = $this->sources($c);
        if ($sources === []) {
            return new View('Überweisung', [$this->bank->keeper()->isApp($c->state) ? $this->keeperNotice($c) : Block::notice('Du hast kein Girokonto, von dem du überweisen kannst.', 'info', new Button('Konto eröffnen', 'bank/konten/neu'))], '', [], ['bank/konten' => 'Konten']);
        }
        $currencies = $this->bank->currencies()->options($c->state);
        if ($c->isPost()) {
            [$amount, $asset] = self::moneyInput($c, 'amount', 'Betrag');
            $from = self::picked($c, 'from', $sources);
            [$fromBank, $number] = \str_contains($from, '|') ? \explode('|', $from, 2) : ['', $from];
            $bank = $c->post('bank') === '' ? null : CaseForm::resolve($c, $c->post('bank'), 'bank');
            $payee = $c->post('payee') === '' ? null : CaseForm::resolve($c, $c->post('payee'), 'payee');
            $to = $c->post('to') === '' ? throw new UserError('Bitte gib das Konto des Empfängers an.', 'to') : $c->post('to');
            $target = $bank === null && $fromBank === '' ? $this->bank->ledger()->find($c->state, $to) : null;
            if ($payee !== null && $target !== null && $target->holderId !== $payee->id) {
                throw new UserError("Dieses Konto gehört nicht {$payee->name}.", 'to');
            }
            $source = $c->post('source');
            $case = $this->bank->payments()->transfer($c->state, $c->actor(), [
                'from' => $number, 'fromBank' => $fromBank, 'to' => $to, 'amount' => $amount, 'asset' => $asset, 'purpose' => $c->post('purpose'), 'bank' => $bank === null ? '' : $bank->id, 'payee' => $payee === null ? '' : $payee->id,
                'source' => isset($currencies[$source]) ? $source : '', 'step' => $c->stepId(),
            ]);
            if ($case === null) {
                return $c->redirect('bank/konten/' . $this->bank->ledger()->get($c->state, $number)->number, $this->money($c, $asset, $amount) . ' sind überwiesen.');
            }

            return $this->done($c, $fromBank === '' ? 'bank/konten/' . Ledger::normalize($number) : 'vorgaenge/' . $case->id, $case, $case->status === 'completed' ? $this->money($c, $asset, $amount) . ' sind überwiesen.' : 'Die Überweisung ist beauftragt. Der Betrag ist vorgemerkt.');
        }
        $main = $this->bank->currencies()->main($c->state);

        return new View('Überweisung', [Block::form('bank/ueberweisung', [
            $this->pick($c, 'from', 'Vom Konto', $sources, $c->query('von')), self::moneyField($c, 'amount', 'Betrag', $main === '' ? null : ['amount' => ''] + Money::of($main, '0'), ['required' => true]),
            Field::text('to', 'Auf das Konto', $c->old('to', $c->query('an')), ['required' => true, 'max' => 60, 'placeholder' => 'NABA 4200 0123 45']), Field::text('purpose', 'Verwendungszweck', $c->old('purpose', $c->query('zweck')), ['required' => true, 'max' => 200]),
            Block::fieldset('Empfänger in einem anderen Staat', [
                Field::entity('payee', 'Empfänger', $c->old('payee', $c->query('empfaenger')), ['help' => 'Wem gehört das Konto?']), Field::entity('bank', 'Bank des Empfängers', $c->old('bank', $c->query('bank'))),
            ], 'Bei Konten im eigenen Staat bleiben diese Felder leer.', $c->error === null && $c->query('bank') === ''),
            ...(\count($currencies) < 2 ? [] : [Block::fieldset('In einer anderen Währung bezahlen', [Field::select('source', 'Abbuchen in', ['' => 'Währung des Betrags'] + $currencies, $c->old('source'), ['help' => 'Die Bank tauscht dann zum Tageskurs um.'])], '', $c->error === null)]),
        ], 'Überweisen', ['cancel' => 'bank/konten'])], '', [], ['bank/konten' => 'Konten']);
    }
}
