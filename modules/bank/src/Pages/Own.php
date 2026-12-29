<?php

declare(strict_types=1);

namespace MuLink\Bank\Pages;

use MuLink\Bank\Account;
use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Http\Response;
use MuLink\Identity\Entity;
use MuLink\Modules\Extent;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page as View;
use MuLink\Ui\Ui;

/**
 * „Dein Konto“: Guthaben, Überweisen und Umsätze auf einer Seite. Das Konto entsteht von selbst, und wer Geld schickt, wählt eine
 * Person statt einer Kontonummer.
 */
final class Own extends Page
{
    public const ROUTE = 'bank';

    /** So lange steht eine zurückgewiesene Überweisung oben auf der Seite. */
    private const RECENT = 7 * 86400;

    public function register(Ui $ui): void
    {
        $ui->route(self::ROUTE, $this->page(...), ['module' => 'bank', 'nav' => 'bank-own', 'figure' => true]);
        $ui->nav('economy', 'bank-own', 'Bank', self::ROUTE, ['icon' => 'building-columns', 'sort' => 20, 'module' => 'bank', 'in' => Extent::SMALL]);
    }

    private function page(Context $c): View|Response
    {
        $figure = $c->figure() ?? throw new UserError('Lege zuerst eine Figur an.');
        $notice = $this->keeperNotice($c);
        if ($notice !== null) {
            return new View('Bank', [$notice]);
        }
        // Vor dem Lesen, denn danach merkt sich die Seite ihre Abfragen.
        $this->bank->banks()->welcome($c->state, $figure);

        return $c->isPost() ? $this->pay($c, $this->accounts($c)) : $this->bank->reading(fn (): View => $this->show($c, $this->accounts($c)));
    }

    /** Das eigene Konto, für Betreiber auch die Kassen. Leere Kassen der Banken selbst fehlen. @return array<string, Account> */
    private function accounts(Context $c): array
    {
        $holders = \array_map(static fn (Entity $e): string => $e->id, $c->principals('payment.transfer.open'));
        $accounts = $this->ownFirst($c, $this->bank->ledger()->accounts($c->state, ['holders' => $holders, 'kinds' => ['current'], 'status' => 'active']));
        $balances = $this->bank->ledger()->many($c->state, $accounts);
        $found = [];
        foreach ($accounts as $account) {
            if ($account->holderId !== $account->bankId || !Num::of($balances[$account->number]['available'] ?? '0')->isZero()) {
                $found[$account->number] = $account;
            }
        }

        return $found;
    }

    private function title(Context $c, Account $account): string
    {
        return $account->holderId === $c->figure()?->id ? 'Dein Konto' : ($account->holderId === $c->state->entityId() ? 'Kasse' : $this->name($account->holderId));
    }

    /** @param array<string, Account> $accounts */
    private function show(Context $c, array $accounts): View
    {
        if ($accounts === []) {
            return new View('Bank', [Block::notice('Dein Konto ist gesperrt oder geschlossen. Bitte wende dich an die Betreiber.', 'warning')]);
        }
        $number = isset($accounts[$c->query('konto')]) ? $c->query('konto') : (string)$c->old('from', (string)\array_key_first($accounts));
        $account = $accounts[$number] ?? \reset($accounts);
        $ledger = $this->bank->ledger();
        $blocks = [];
        if (\count($accounts) > 1) {
            $blocks[] = Block::tabs(\array_values(\array_map(fn (Account $a): array => ['title' => $this->title($c, $a), 'route' => self::ROUTE, 'params' => ['konto' => $a->number], 'active' => $a->number === $account->number], $accounts)));
        }
        \array_push($blocks, ...$this->returned($c, $account));
        $tiles = [];
        foreach ($ledger->balances($c->state, $account->number) as $asset => $b) {
            if ($asset === $account->currency || !Num::of($b['amount'])->isZero()) {
                $tiles[] = ['label' => $asset === $account->currency ? 'Guthaben' : 'Weitere Währung', 'value' => $this->money($c, $asset, $b['amount']), 'note' => $b['held'] === '0' ? '' : $this->money($c, $asset, $b['held']) . ' sind unterwegs'];
            }
        }
        $blocks[] = Block::tiles($tiles);
        $blocks[] = Block::section('Überweisen', [Block::form(self::ROUTE, [
            Field::hidden('from', $account->number),
            Field::entity('payee', 'An wen?', $c->old('payee', $c->query('an')), ['required' => true, 'kinds' => ['person', 'company'], 'placeholder' => 'Name', 'help' => 'Ein Mitglied, auch aus einem Partnerland.']),
            self::moneyField($c, 'amount', 'Betrag', ['amount' => ''] + Money::of($account->currency, '0'), ['required' => true]),
            Field::text('purpose', 'Wofür?', $c->old('purpose'), ['max' => 200]),
            Block::fieldset('Kontonummer angeben', [Field::text('to', 'Kontonummer', $c->old('to'), ['max' => 60])], 'Nur nötig, wenn das andere Land dich darum bittet.', (string)$c->old('to') === ''),
        ], 'Überweisen')]);
        $page = self::pageNumber($c);
        $rows = $ledger->statement($c->state, $account->number, [], self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE);
        $shown = \array_slice($rows, 0, self::PER_PAGE);
        // Woher neues Geld kommt, ist hier nicht wichtig. Der Grund genügt.
        $issue = $this->bank->kinds()->get('issue')->title;
        $blocks[] = Block::section('Umsätze', [
            Block::table(['at' => 'Wann', 'who:clear' => 'Mit wem', 'amount:num' => 'Betrag'], \array_map(fn (array $r, string $other): array => [
                'at' => Inline::time((int)$r['at']), 'who' => $other === '' || $other === $issue ? (string)$r['text'] : Inline::stack($other, (string)$r['text']), 'amount' => $this->money($c, $r['asset'], $r['amount']),
            ], $shown, $this->bank->payments()->counterparties($c->state, $shown)), 'Noch keine Umsätze.'),
            ...self::pages($page, ($page - 1) * self::PER_PAGE + \count($rows), self::ROUTE, ['konto' => $account->number]),
        ]);
        $blocks[] = Block::details('Angaben zum Konto', [Block::facts(['Kontonummer' => $account->formatted(), 'Bank' => $this->name($account->bankId), 'Eröffnet' => Inline::time($account->openedAt, true)])]);

        return new View('Bank', $blocks);
    }

    /** Überweisungen, die das andere Land gerade zurückgewiesen hat. Das Geld ist dann wieder da. @return list<Block> */
    private function returned(Context $c, Account $account): array
    {
        $found = [];
        foreach ($this->node->cases()->list($c->state, ['type' => 'payment.transfer', 'entities' => [$account->holderId], 'updatedAfter' => $this->node->clock->now() - self::RECENT], 30) as $case) {
            if ($case->partyId('payer') === $account->holderId && \in_array($case->status, ['rejected', 'declined', '_rejected'], true)) {
                $reason = (string)($case->status === '_rejected' ? $case->value('_error', '') : $case->value('reason', ''));
                $found[] = Block::notice("Die Überweisung an {$case->party('payee')['name']} kam zurück. Das Geld ist wieder auf dem Konto." . ($reason === '' ? '' : " Grund: {$reason}"), 'warning');
            }
        }

        return \array_slice($found, 0, 3);
    }

    /** @param array<string, Account> $accounts */
    private function pay(Context $c, array $accounts): Response
    {
        $account = $accounts[$c->post('from')] ?? throw new UserError('Von diesem Konto darfst du nichts überweisen.', 'from');
        [$amount, $asset] = self::moneyInput($c, 'amount', 'Betrag') ?? ['', ''];
        $payee = $this->payee($c, $c->post('payee'));
        if ($payee->id === $account->holderId) {
            throw new UserError('Das bist du selbst. Bitte wähle ein anderes Mitglied.', 'payee');
        }
        $order = ['from' => $account->number, 'amount' => $amount, 'asset' => $asset, 'purpose' => $c->post('purpose') ?: 'Überweisung', 'payee' => $payee->id, 'step' => $c->stepId()];
        if ($payee->stateId === $c->state->id) {
            $target = $this->bank->banks()->welcome($c->state, $payee) ?? $this->bank->ledger()->receiving($c->state, $payee->id) ?? throw new UserError("{$payee->name} hat hier kein Konto.", 'payee');
            $order += ['to' => $target->number];
        } else {
            $bank = $this->bank->banks()->bankOf($c->state, $payee) ?? throw new UserError($c->stateName($payee->stateId) . ' hat noch keine Bank, die Geld annimmt.', 'payee');
            // Ohne Kontonummer nennt der Auftrag die Person. Ihre Bank kennt das Konto.
            $order += ['to' => $c->post('to') ?: $payee->id, 'bank' => $bank];
        }
        $case = $this->bank->payments()->transfer($c->state, $c->actor(), $order);
        $sum = $this->money($c, $asset, $amount);

        return $c->redirect(self::ROUTE, $case === null || $case->status === 'completed' ? "{$sum} gingen an {$payee->name}." : "{$sum} sind unterwegs zu {$payee->name}.", ['konto' => $account->number]);
    }

    /** Empfänger nach Name oder Adresse. Ein Konto, das noch nie hier war, bekommt dafür seine Figur. */
    private function payee(Context $c, string $name): Entity
    {
        try {
            return CaseForm::resolve($c, $name, 'payee');
        } catch (UserError $e) {
            // Mit @ ist es die Adresse in einem anderen Land. Als E-Mail-Adresse verriete sie, wem ein Konto gehört.
            if ($name === '' || \str_contains($name, '@') || !$this->node->members()->isAutomatic($c->state)) {
                throw $e;
            }
            $account = $c->session->findAccount($name) ?? throw new UserError("„{$name}“ ist hier nicht bekannt.", 'payee');

            return $this->node->members()->expect($c->state, $account, $c->session->namesOfAccounts([$account])[$account] ?? $name);
        }
    }
}
