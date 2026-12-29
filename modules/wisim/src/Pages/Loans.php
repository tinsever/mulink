<?php

declare(strict_types=1);

namespace MuLink\WiSim\Pages;

use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Cases\CaseFile;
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
use MuLink\WiSim\LoanPlan;
use MuLink\WiSim\Loans as Service;
use MuLink\WiSim\Statistics as Stats;

/** Kredite: beantragen, anbieten, auszahlen, tilgen. Eine Seite für Kunde und Bank. */
final class Loans extends Page
{
    private const REPAYMENT = ['annuity' => 'Gleich hohe Raten', 'linear' => 'Gleich hohe Tilgung, die Raten sinken', 'bullet' => 'Nur Zinsen, Tilgung mit der letzten Rate'];

    private const EXTRA = ['shorter' => 'verkürzt die Laufzeit', 'lower' => 'senkt die Raten'];

    private const METHODS = ['transfer' => 'Überweisung', 'cash' => 'Bar', 'other' => 'Anderer Weg'];

    private const ROWS = ['paid' => ['Bezahlt', 'success'], 'partial' => ['Teilweise bezahlt', 'info'], 'overdue' => ['Überfällig', 'danger'], 'open' => ['Offen', 'neutral']];

    /** Von längeren Plänen steht zuerst nur dieser Ausschnitt auf der Seite */
    private const SHOWN = 12;

    /** So viele der letzten Zahlungen stehen auf der Seite */
    private const PAYMENTS = 500;

    public function register(Ui $ui): void
    {
        $ui->extend('bank:business', $this->ofBank(...));
        $this->route($ui, 'kredite', $this->list(...), 'loans');
        $this->route($ui, 'kredite/neu', $this->create(...), 'loans', ['figure' => true]);
        $this->route($ui, 'kredite/{id}', $this->show(...), 'loans');
        $this->nav($ui, 'loans', 'Kredite', 'kredite', 'hand-holding-dollar', 75, ['under' => 'bank-accounts', 'smallUnder' => 'wisim-start']);
        $ui->extend('case:bank.loan', fn (Context $c, CaseFile $case): array => $this->wisim->isEnabled($c->state) ? [Block::notice('Tilgungsplan und Zahlungen stehen auf der Kreditseite.', 'info', new Button('Kredit öffnen', 'wirtschaft/kredite/' . $case->id, [], '', true))] : []);
    }
    /** Anträge und Kreditgeschäft auf der Seite einer Bank. @param array<string, mixed> $bank @return list<Block> */
    private function ofBank(Context $c, array $bank): array
    {
        if (!$this->wisim->isEnabled($c->state)) {
            return [];
        }
        $id = $bank['entity_id'];
        $blocks = [];
        $requests = \array_values(\array_filter($this->node->cases()->list($c->state, ['type' => 'bank.loan', 'status' => 'applied', 'entities' => [$id]], 100), static fn (CaseFile $case): bool => $case->partyId('bank') === $id));
        if ($requests !== []) {
            $blocks[] = Block::section('Kreditanträge', [Block::table(['purpose' => 'Wofür', 'customer' => 'Kunde', 'amount:num' => 'Betrag'], \array_map(fn (CaseFile $case): array => [
                '_route' => 'wirtschaft/kredite/' . $case->id, 'purpose' => (string)$case->value('purpose'), 'customer' => Inline::stack($case->party('customer')['name'], $c->stateName($case->party('customer')['state'])), 'amount' => $this->sum($c, $case->value('amount')),
            ], $requests))]);
        }
        $book = $this->loanBook($c, $id, 'Kredite');

        return $book === null ? $blocks : [...$blocks, $book];
    }


    private function today(): string
    {
        return $this->wisim->depth()->day($this->node->clock->now());
    }

    // Liste und Antrag

    private function list(Context $c): View
    {
        [$open, $search, $filter, $page] = Orders::filter($c, $this->visible($c));
        $total = $this->node->cases()->count($c->state, ['type' => 'bank.loan'] + $filter);
        $loans = $this->node->cases()->list($c->state, ['type' => 'bank.loan'] + $filter, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        $plans = $this->wisim->loans()->plans($c->state, \array_values(\array_filter($loans, static fn (CaseFile $case): bool => \in_array($case->status, Service::RUNNING, true))));
        $undelivered = $this->wisim->loans()->undelivered($c->state, $loans);
        $blocks = [
            Orders::filterForm('wirtschaft/kredite', $open, $search),
            Block::table(['title' => 'Kredit', 'customer' => 'Kunde', 'bank:clear' => 'Bank', 'outstanding:num' => 'Restschuld', 'next' => 'Nächste Rate', 'status:clear' => 'Stand'], \array_map(fn (CaseFile $case): array => $this->row($c, $case, $plans[$case->id] ?? null, \in_array($case->id, $undelivered, true)), $loans), $open === 'offen' ? 'Keine laufenden Kredite.' : 'Keine Kredite gefunden.'),
            ...self::pages($page, $total, 'wirtschaft/kredite', ['stand' => $open, 'suche' => $search]),
        ];
        $mine = \array_column($c->principals('bank.manage'), 'id');
        foreach ($this->wisim->banks()->all($c->state) as $bank) {
            $book = \in_array($bank['entity_id'], $mine, true) ? $this->loanBook($c, $bank['entity_id'], $bank['entity']->name) : null;
            if ($book !== null) {
                $blocks[] = $book;
            }
        }

        return new View('Kredite', $blocks, '', $c->figure() === null ? [] : [new Button('Kredit beantragen', 'wirtschaft/kredite/neu', [], 'plus', true)]);
    }

    /** @return array<string, mixed> */
    private function row(Context $c, CaseFile $case, ?LoanPlan $plan, bool $undelivered): array
    {
        $next = $plan?->nextDue();

        return [
            '_route' => 'wirtschaft/kredite/' . $case->id, 'title' => Inline::stack((string)$case->value('purpose'), $this->sum($c, $case->value('principal') ?? $case->value('amount'))), 'customer' => $case->party('customer')['name'], 'bank' => $case->party('bank')['name'],
            'outstanding' => $plan === null ? '' : $this->money($c, Service::asset($case), Num::plain($plan->outstanding())),
            'next' => $next === null ? '' : ($next < $this->today() ? Inline::badge('überfällig seit ' . Stats::german($next), 'danger') : Inline::time($next, true)), 'status' => $undelivered ? self::undelivered() : self::status($case),
        ];
    }

    private static function undelivered(): Inline
    {
        return Inline::badge('nicht ausgezahlt', 'danger');
    }

    private function create(Context $c): View|Response
    {
        $customers = $c->principalOptions('bank.loan.open');
        if ($customers === []) {
            throw UserError::denied('Einen Kredit beantragst du für dich oder mit einem Amt, das Kredite erlaubt.');
        }
        $banks = [];
        foreach ($this->wisim->banks()->all($c->state, true) as $bank) {
            if ($bank['config']['loans']) {
                $banks[$bank['entity_id']] = $bank['entity']->name;
            }
        }
        $wanted = $c->query('bank');
        if ($c->isPost()) {
            $customer = self::picked($c, 'customer', $customers);
            $bank = $c->post('other') !== '' ? CaseForm::resolve($c, $c->post('other'), 'other')->id : ($banks === [] ? throw new UserError('Bitte gib die Bank an.', 'other') : self::picked($c, 'bank', $banks));
            [$amount, $asset] = self::moneyInput($c, 'amount', 'Betrag');
            if ($c->post('purpose') === '') {
                throw new UserError('Bitte schreib, wofür du das Geld brauchst.', 'purpose');
            }
            $case = $this->wisim->loans()->apply($c->state, $c->actor(), $customer, $bank, $asset, $amount, $c->post('purpose'), [
                'installments' => $this->count($c, 'installments'), 'interval' => self::picked($c, 'interval', Service::INTERVALS), 'collateral' => $c->post('collateral'), 'remarks' => $c->post('remarks'), 'step' => $c->stepId(),
            ]);

            return $this->done($c, 'wirtschaft/kredite/' . $case->id, $case, 'Der Antrag ist bei der Bank.');
        }
        foreach (\array_diff(\array_keys($banks), $this->wisim->banks()->staffed($c->state, 'bank.loan.offer')) as $id) {
            $banks[$id] .= ' (zurzeit kein Amt besetzt)';
        }
        $main = $this->wisim->currencies()->main($c->state);
        $other = Field::entity('other', $banks === [] ? 'Bank' : 'Bank in einem anderen Staat', $c->old('other', isset($banks[$wanted]) ? '' : $wanted), ['required' => $banks === [], 'help' => $banks === [] ? '' : 'Nur ausfüllen, wenn der Kredit nicht von einer Bank im eigenen Staat kommen soll.']);

        return new View('Kredit beantragen', [Block::form('wirtschaft/kredite/neu', [
            $this->pick($c, 'customer', 'Kredit für', $customers, $c->figure()->id), ...($banks === [] ? [] : [Field::select('bank', 'Bank', $banks, $c->old('bank', $wanted))]), $other,
            self::moneyField($c, 'amount', 'Betrag', $main === '' ? null : ['amount' => ''] + Money::of($main, '0'), ['required' => true]), Field::text('purpose', 'Wofür brauchst du das Geld?', $c->old('purpose'), ['required' => true, 'max' => 200]),
            Field::make('number', 'installments', 'Gewünschte Zahl der Raten', $c->old('installments', '12'), ['required' => true, 'min' => 1, 'max' => 120]), Field::select('interval', 'Abstand der Raten', Service::INTERVALS, $c->old('interval', 'month')),
            Field::textarea('collateral', 'Sicherheiten', $c->old('collateral'), ['max' => 5000, 'rows' => 3, 'help' => 'Was bekommt die Bank, wenn du nicht zahlen kannst?']), Field::textarea('remarks', 'Bemerkungen', $c->old('remarks'), ['max' => 5000, 'rows' => 3]),
        ], 'Antrag senden', ['cancel' => 'wirtschaft/kredite'])], 'Die Bank antwortet mit einem Angebot. Erst wenn du es annimmst, kommt der Kredit zustande.', [], ['wirtschaft/kredite' => 'Kredite']);
    }

    private function count(Context $c, string $name): int
    {
        $text = $c->post($name);
        if (!\ctype_digit($text) || (int)$text < 1 || (int)$text > 120) {
            throw new UserError('Möglich sind 1 bis 120 Raten.', $name);
        }

        return (int)$text;
    }

    // Einzelner Kredit

    private function show(Context $c): View|Response
    {
        $loan = $this->readable($c, $c->param('id'), 'bank.loan');
        $route = 'wirtschaft/kredite/' . $loan->id;
        if ($c->isPost()) {
            return $this->change($c, $loan, $route);
        }
        $plan = $this->wisim->loans()->plan($c->state, $loan);
        $running = \in_array($loan->status, Service::RUNNING, true);
        $amounts = $running && $plan !== null ? $this->wisim->loans()->amounts($loan, $plan) : null;
        $blocks = [...\array_filter([$this->pending($loan)]), ...$this->notices($c, $loan), ...$this->missing($c, $loan)];
        $money = fn (string $amount): string => $this->money($c, Service::asset($loan), $amount);
        if ($amounts !== null) {
            $next = $plan->nextDue();
            $late = Num::of($amounts['overdue'])->isPositive();
            $blocks[] = Block::tiles([
                ['label' => 'Restschuld', 'value' => $money($amounts['outstanding']), 'note' => 'von ' . $this->sum($c, $loan->value('principal'))],
                ['label' => 'Jetzt fällig', 'value' => $money($amounts['due']), 'note' => $late ? 'überfällig: ' . $money($amounts['overdue']) : ''] + ($late ? ['tone' => 'danger'] : []),
                ...($next === null || $loan->status === 'called' ? [] : [['label' => 'Nächste offene Rate', 'value' => Stats::german($next)]]),
                ['label' => 'Ablösung heute', 'value' => $money($amounts['payoff']), 'note' => 'mit den Zinsen bis zur nächsten Rate'],
            ]);
        }
        \array_push($blocks, ...Block::oneMain([...$this->bankForms($c, $loan, $route, $plan, $amounts), ...$this->customerForms($c, $loan, $route, $plan, $amounts)]));
        if ($plan !== null) {
            $blocks[] = $this->terms($c, $loan);
            \array_push($blocks, ...$this->schedule($c, $loan, $plan));
        }
        $history = $this->history($c, $loan);
        if ($history !== null) {
            $blocks[] = $history;
        }
        $blocks[] = Block::section('Antrag', [Block::facts([
            'Kunde' => self::entityLink($loan->partyId('customer'), $loan->party('customer')['name']), 'Bank' => self::entityLink($loan->partyId('bank'), $loan->party('bank')['name']), 'Gewünscht' => $this->sum($c, $loan->value('amount')), 'Wofür' => (string)$loan->value('purpose'),
            'Gewünschte Raten' => $loan->value('installmentsWanted') === null ? '' : $loan->value('installmentsWanted') . ', ' . (Service::INTERVALS[$loan->value('intervalWanted', 'month')] ?? ''), 'Angebotene Sicherheiten' => (string)$loan->value('collateralOffered', ''), 'Bemerkungen' => (string)$loan->value('remarks', ''),
        ])]);

        return new View('Kredit: ' . $loan->value('purpose'), \array_values($blocks), "Kunde: {$loan->party('customer')['name']}. Bank: {$loan->party('bank')['name']}. Beantragt am {$c->date($loan->openedAt)}.", [new Button('Akte mit Verlauf', 'vorgaenge/' . $loan->id, [], 'folder-open')], ['wirtschaft/kredite' => 'Kredite'], $this->wisim->loans()->undelivered($c->state, [$loan]) === [] ? self::status($loan) : self::undelivered());
    }

    /** @return list<Block> */
    private function notices(Context $c, CaseFile $loan): array
    {
        $blocks = [];
        if ($loan->status === 'offered' && $loan->party('customer')['state'] === $c->state->id) {
            foreach ($this->wisim->loans()->problems($c->state, $loan) as $problem) {
                $blocks[] = Block::notice($problem, 'warning');
            }
        }
        $until = $loan->value('validUntil');
        if ($loan->status === 'offered' && $until !== null) {
            $blocks[] = $until < $this->today() ? Block::notice('Dieses Angebot ist abgelaufen. Die Bank kann ein neues machen.', 'warning') : Block::notice('Das Angebot gilt bis zum ' . Stats::german($until) . '.');
        }
        $day = static fn (string $field): string => $loan->value($field) === null ? '' : ' Zahlbar bis zum ' . Stats::german($loan->value($field)) . '.';
        $reason = (string)$loan->value('reason', '');
        $notice = match ($loan->status) {
            'refused' => ["Die Bank hat den Kredit abgelehnt: {$reason}", 'danger'],
            'declined' => ['Der Kunde hat das Angebot ausgeschlagen' . ($reason === '' ? '.' : ": {$reason}"), 'neutral'],
            'accepted' => ['Der Kunde hat angenommen. Die Auszahlung steht noch aus.', 'info'],
            'overdue' => ["Die Bank hat gemahnt: {$this->sum($c, $loan->value('overdueAmount'))}." . $day('payUntil') . ((string)$loan->value('reminderNote', '') === '' ? '' : ' ' . $loan->value('reminderNote')), 'warning'],
            'called' => ["Die Bank hat den Kredit gekündigt. Alles ist sofort fällig.{$day('payUntil')} Begründung: {$loan->value('callReason')}", 'danger'],
            'repaid' => ['Der Kredit ist vollständig getilgt.', 'success'],
            'waived' => ["Die Bank hat {$this->sum($c, $loan->value('waivedAmount'))} erlassen. " . (string)$loan->value('waiveNote', ''), 'info'],
            default => null,
        };
        if ($notice !== null) {
            $blocks[] = Block::notice(\trim($notice[0]), $notice[1]);
        }
        if (!\in_array($loan->status, [...Service::RUNNING, 'accepted'], true)) {
            return $blocks;
        }
        if ($loan->status !== 'accepted' && $reason !== '') {
            $blocks[] = Block::notice("Die letzte gemeldete Zahlung wurde nicht verbucht: {$reason}", 'warning');
        }
        $transfer = $this->wisim->loans()->running($c->state, $loan, $loan->status === 'accepted' ? 'bank' : 'customer');
        if ($transfer !== null) {
            $blocks[] = Block::notice($transfer->status === 'completed' ? 'Eine Überweisung ist ausgeführt und wird gerade verbucht.' : 'Eine Überweisung ist unterwegs.', 'info', new Button('Überweisung ansehen', 'vorgaenge/' . $transfer->id));
        }
        $report = $this->wisim->loans()->openReport($c->state, $loan);
        if ($report !== null) {
            $blocks[] = Block::notice($this->sum($c, $report['data']['reportedAmount']) . ($report['data']['method'] === 'account' ? ' werden gerade vom Konto abgebucht.' : ' sind gemeldet. Die Bank muss den Eingang noch bestätigen.'));
        }

        return $blocks;
    }

    /** Was noch fehlt, damit es weitergeht, mit dem nächsten Schritt. @return list<Block> */
    private function missing(Context $c, CaseFile $loan): array
    {
        $blocks = [];
        $customer = $loan->party('customer');
        $borrows = $customer['state'] === $c->state->id && $c->may($customer['id'], 'bank.loan.open');
        if ($loan->status === 'applied' && !$this->wisim->banks()->isStaffed($c->state, $loan->partyId('bank'), $loan->definition->scope('offer'))) {
            $blocks[] = Block::notice("{$loan->party('bank')['name']} hat zurzeit kein besetztes Amt. Der Antrag bleibt liegen, bis jemand das Amt übernimmt. Die Betreiber wissen Bescheid.", 'warning', $c->isGameMaster() ? new Button('Amt besetzen', 'behoerden/' . $loan->partyId('bank')) : null);
        }
        if ($borrows && $this->wisim->depth()->has($c->state, 'accounts') && \in_array($loan->status, ['applied', 'offered', 'accepted'], true) && (string)$loan->value('payoutAccount', '') === '' && $this->accounts($c, $loan) === []) {
            $blocks[] = Block::notice(($customer['id'] === $c->figure()?->id ? 'Du hast' : "{$customer['name']} hat") . ' noch kein Girokonto. Ohne Konto kann die Bank den Kredit nicht überweisen. Eröffne eines, bevor du das Angebot annimmst.', 'warning', new Button('Konto eröffnen', 'bank/konten/neu'));
        }
        if ($borrows && $this->wisim->arrivals()->waits($c->state, $loan->id)) {
            $blocks[] = Block::notice('Die Auszahlung ist gemeldet. Deine eigene Bank muss den Eingang noch freigeben, dann steht das Geld auf deinem Konto.');
        }
        if ($this->wisim->loans()->undelivered($c->state, [$loan]) !== []) {
            $blocks[] = Block::notice("Nicht ausgezahlt: Die Bank des Kunden hat den Eingang zurückgewiesen. {$customer['name']} hat kein Geld bekommen, und es gehen keine Raten von selbst ab. {$loan->party('bank')['name']} kann das Geld auf anderem Weg auszahlen oder den Kredit erlassen.", 'danger');
        }

        return $blocks;
    }

    private function terms(Context $c, CaseFile $loan): Block
    {
        $bank = $loan->value('payeeBank');
        $target = $loan->value('payoutBank');

        return Block::section(\in_array($loan->status, ['offered', 'declined'], true) ? 'Angebot der Bank' : 'Vereinbarung', [Block::facts([
            'Kreditbetrag' => $this->sum($c, $loan->value('principal')), 'Zins im Jahr' => self::quantity($loan->value('annualRate')) . ' %', 'Zinsen nach dem ersten Plan' => $this->sum($c, $loan->value('totalInterest')), 'Raten' => $loan->value('installments') . ', ' . Service::INTERVALS[$loan->value('interval')],
            'Tilgung' => self::REPAYMENT[$loan->value('repayment')], 'Eine Sondertilgung' => self::EXTRA[$loan->value('extraEffect')], 'Gebühr je Mahnung' => $loan->value('lateFee') === null ? '' : $this->money($c, Service::asset($loan), $loan->value('lateFee')),
            'Sicherheiten' => (string)$loan->value('collateral', ''), 'Weitere Bedingungen' => (string)$loan->value('terms', ''), 'Raten auf das Konto' => (string)$loan->value('payeeAccount', '') . ($bank === null ? '' : " ({$bank['name']})"),
            'Auszahlung auf das Konto' => (string)$loan->value('payoutAccount', '') . ($target === null ? '' : " ({$target['name']})"), 'Raten werden' => $loan->value('payoutAccount') === null ? '' : ($loan->value('directDebit') === true ? 'automatisch von diesem Konto gezahlt' : 'vom Kunden selbst gezahlt'),
            'Ausgezahlt am' => $loan->value('disbursedOn') === null ? '' : Inline::time($loan->value('disbursedOn'), true),
        ])]);
    }

    /** @return list<Block> */
    private function schedule(Context $c, CaseFile $loan, LoanPlan $plan): array
    {
        $started = \in_array($loan->status, [...Service::RUNNING, 'repaid', 'waived'], true);
        $money = fn (string $amount): string => CaseForm::number($amount, $plan->terms['decimals']);
        $rows = \array_map(static fn (array $r): array => [
            'number' => (string)$r['number'], 'due' => Inline::time($r['due'], true), 'payment' => $money($r['payment']), 'interest' => $money($r['interest']), 'principal' => $money($r['principal']),
        ] + ($started ? ['status' => $r['status'] === 'partial' || ($r['status'] === 'overdue' && $r['open'] !== $r['payment']) ? Inline::stack(Inline::badge(...self::ROWS[$r['status']]), 'offen: ' . $money($r['open'])) : Inline::badge(...self::ROWS[$r['status']])] : []), $all = $plan->rows($this->today()));
        $columns = ['number' => 'Nr.', 'due' => 'Fällig am', 'payment:num' => 'Rate', 'interest:num' => 'Zinsen', 'principal:num' => 'Tilgung'] + ($started ? ['status' => 'Stand'] : []);
        $code = Money::parts(Service::asset($loan))[0];
        if (\count($rows) <= self::SHOWN + 3) {
            return [Block::section('Tilgungsplan', [Block::table($columns, $rows)], "Alle Beträge in {$code}.")];
        }
        $first = 0;
        foreach ($all as $i => $row) {
            if ($row['status'] !== 'paid') {
                $first = \min($i, \count($rows) - self::SHOWN);
                break;
            }
        }

        return [Block::section('Tilgungsplan', [
            Block::table($columns, \array_slice($rows, $first, self::SHOWN)), Block::details('Alle ' . \count($rows) . ' Raten', [Block::table($columns, $rows)]),
        ], 'Die nächsten ' . self::SHOWN . " Raten. Alle Beträge in {$code}.")];
    }

    /** Festgehaltene Zahlungen. */
    private function history(Context $c, CaseFile $loan): ?Block
    {
        $rows = [];
        foreach ($this->node->cases()->eachEntry($c->state, $loan->id, Service::RECORDS) as $entry) {
            $data = $entry['data'];
            $money = fn (string $part): string => $this->money($c, Service::asset($loan), $data[$part]);
            $rows[] = [
                'on' => Inline::time($data['receivedOn'], true), 'amount' => $this->sum($c, $data['received']), 'interest' => $money('interestPart'), 'principal' => $money('principalPart'), 'rest' => $this->sum($c, $data['outstanding']),
                'note' => \implode(' ', \array_filter([Num::of($data['feePart'])->isPositive() ? "Gebühren: {$money('feePart')}." : '', ($data['schedule'] ?? []) === [] ? '' : 'Danach neuer Plan.', $data['recordNote'] ?? ''])),
            ];
            if (\count($rows) > self::PAYMENTS) {
                \array_shift($rows);
            }
        }

        return $rows === [] ? null : Block::section('Zahlungen', [Block::table(['on' => 'Eingang', 'amount:num' => 'Betrag', 'interest:num' => 'Zinsen', 'principal:num' => 'Tilgung', 'rest:num' => 'Restschuld', 'note:clear' => 'Hinweis'], \array_reverse($rows))]);
    }

    // Formulare der Bank

    /** @param array<string, string>|null $amounts @return list<Block> */
    private function bankForms(Context $c, CaseFile $loan, string $route, ?LoanPlan $plan, ?array $amounts): array
    {
        $actions = $this->actions($c, $loan);
        $seq = Field::hidden('seq', (string)$loan->headSeq);
        $text = fn (string $form, string $name, string $label, bool $required = true): Field => Field::textarea($name, $label, $c->old($name, '', $form), ['required' => $required, 'max' => 5000, 'rows' => 3]);
        $day = fn (string $form, string $name, string $label, string $value = ''): Field => Field::make('date', $name, $label, $c->old($name, $value, $form));
        $blocks = [];
        if (isset($actions['offer'])) {
            $form = $this->offerForm($c, $loan, $route, $seq);
            $blocks[] = $loan->status === 'applied' ? Block::section('Angebot machen', [$form], 'Den Tilgungsplan mit allen Raten rechnet das Programm aus. Bis der Kunde annimmt, kannst du das Angebot ändern.') : Block::details('Angebot ändern', [$form], $c->form() === 'offer');
        }
        $paying = $this->wisim->loans()->running($c->state, $loan, 'bank') !== null;
        if (isset($actions['disburse']) && !$paying) {
            \array_push($blocks, ...$this->payoutForms($c, $loan, $route, $seq, $day));
        }
        if (isset($actions['recordPayment']) || isset($actions['recordPartial'])) {
            \array_push($blocks, ...$this->recordForms($c, $loan, $route, $seq, $amounts, $text, $day));
        }
        if (isset($actions['remind']) && $plan?->dueUpTo(\MuLink\WiSim\Depth::addDays($this->today(), -1)) > 0) {
            $fee = (string)$loan->value('lateFee', '0');
            $charge = Num::of($fee)->isZero() ? [] : [self::numberField($c, 'reminderFee', 'Gebühr', $fee, ['help' => 'Vereinbart sind höchstens ' . $this->money($c, Service::asset($loan), $fee) . '.'], 'remind')];
            $blocks[] = Block::details('Mahnen', [Block::form($route, [$seq, ...$charge, $day('remind', 'payUntil', 'Zahlbar bis', \MuLink\WiSim\Depth::addDays($this->today(), 7)), $text('remind', 'reminderNote', 'Text', false)], 'Mahnung senden', ['id' => 'remind'])], $c->form() === 'remind');
        }
        if (isset($actions['call'])) {
            $blocks[] = Block::details('Kredit kündigen', [Block::form($route, [$seq, $day('call', 'payUntil', 'Zahlbar bis', \MuLink\WiSim\Depth::addDays($this->today(), 14)), $text('call', 'callReason', 'Begründung')], 'Kredit kündigen', ['id' => 'call', 'style' => 'danger', 'confirm' => 'Damit ist die ganze Restschuld sofort fällig. Fortfahren?'])], $c->form() === 'call');
        }
        if (isset($actions['waive'])) {
            $blocks[] = Block::details('Restschuld erlassen', [Block::form($route, [$seq, $text('waive', 'waiveNote', 'Begründung', false)], 'Restschuld erlassen', ['id' => 'waive', 'style' => 'danger', 'confirm' => 'Der Kunde schuldet danach nichts mehr. Fortfahren?'])], $c->form() === 'waive');
        }
        if (isset($actions['refuse']) && !$paying) {
            $blocks[] = Block::details('Kredit ablehnen', [Block::form($route, [$seq, $text('refuse', 'reason', 'Begründung')], 'Kredit ablehnen', ['id' => 'refuse', 'style' => 'danger'])], $c->form() === 'refuse');
        }

        return $blocks;
    }

    /** Auszahlen vom Konto der Bank. Ist das nicht möglich, steht da, was fehlt. @return list<Block> */
    private function payoutForms(Context $c, CaseFile $loan, string $route, Field $seq, callable $day): array
    {
        $byHand = fn (string $id, array $methods, string $style, array $options = []): Block => Block::form($route, [
            $seq, Field::select('payoutMethod', 'Zahlungsweg', $methods, $c->old('payoutMethod', (string)\array_key_first($methods), $id)), $day($id, 'disbursedOn', 'Ausgezahlt am', $this->today()), Field::text('payoutNote', 'Hinweis', $c->old('payoutNote', '', $id), ['max' => 250]),
        ], 'Auszahlung festhalten', ['id' => $id, 'style' => $style] + $options);
        if (!$this->wisim->depth()->has($c->state, 'accounts')) {
            return [Block::section('Auszahlen', [$byHand('disburse', self::METHODS, 'primary')], 'Übergib das Geld wie vereinbart und halte es hier fest. Damit beginnt der Tilgungsplan.')];
        }
        $blocks = [];
        $customer = $loan->party('customer');
        $obstacle = $this->wisim->loans()->payoutObstacle($c->state, $loan);
        $till = $this->wisim->loans()->till($c->state, $loan->partyId('bank'));
        if ($obstacle === null) {
            $account = (string)$loan->value('payoutAccount', '') ?: "des Kunden ({$customer['name']})";
            $blocks[] = Block::section('Auszahlen', [Block::form($route, [$seq], $this->sum($c, $loan->value('principal')) . ' auszahlen', ['id' => 'payout'])], "Das Geld geht vom Konto der Bank auf das Konto {$account}.");
        } elseif ($customer['state'] !== $c->state->id && $till !== null && \in_array($obstacle[0], ['target', 'reach'], true)) {
            $blocks[] = Block::section('Auszahlen', [$byHand('disburse', ['transfer' => 'Überweisung über die Verrechnung'], 'primary')], "{$obstacle[1]} Das Konto der Bank wird trotzdem belastet. Den Betrag schuldet sie dann {$c->stateName($customer['state'])}, und dort bekommt {$customer['name']} das Geld.");
        } else {
            $central = $this->wisim->banks()->central($c->state)?->id === $loan->partyId('bank');
            $creates = $central && $this->can($c, $loan->partyId('bank'), 'bank.central');
            $next = match (true) {
                $obstacle[0] !== 'money' => '',
                $creates => ' Die Zentralbank kann neues Geld auf dieses Konto buchen.',
                $central => ' Neues Geld schafft die Spielleitung oder wer bei dieser Bank das Amt für Währung und Geldmenge hat.',
                default => ' Überweise zuerst Geld auf dieses Konto.',
            };
            $blocks[] = Block::section('Auszahlen', [Block::notice($obstacle[1] . $next, 'warning', match (true) {
                $obstacle[0] === 'till' => new Button('Zur Seite der Bank', 'bank/banken/' . $loan->partyId('bank')),
                $obstacle[0] === 'money' && $creates => new Button('Geld schaffen', 'bank/waehrung', ['konto' => $till->number]),
                default => null,
            })]);
        }
        $blocks[] = Block::details('Auf anderem Weg ausgezahlt', [
            Block::notice("Damit entsteht nur die Schuld. Auf den Konten bewegt sich kein Geld. Nutze das nur, wenn {$customer['name']} das Geld schon hat.", 'warning'), $byHand('byhand', \array_diff_key(self::METHODS, ['transfer' => 1]), '', ['confirm' => "Es wird kein Geld gebucht. Hat {$customer['name']} das Geld wirklich schon bekommen?"]),
        ], $c->form() === 'byhand');

        return $blocks;
    }

    private function offerForm(Context $c, CaseFile $loan, string $route, Field $seq): Block
    {
        $old = static fn (string $name, mixed $value): mixed => $c->old($name, $value, 'offer');
        $interval = (string)$loan->value('interval', $loan->value('intervalWanted', 'month'));

        return Block::form($route, [
            $seq, self::moneyField($c, 'principal', 'Kreditbetrag', $loan->value('principal') ?? $loan->value('amount'), ['required' => true], 'offer'), self::numberField($c, 'annualRate', 'Zins im Jahr in Prozent', (string)$loan->value('annualRate', ''), ['required' => true], 'offer'),
            Field::make('number', 'installments', 'Zahl der Raten', $old('installments', (string)$loan->value('installments', $loan->value('installmentsWanted', 12))), ['required' => true, 'min' => 1, 'max' => 120]), Field::select('interval', 'Abstand der Raten', Service::INTERVALS, $old('interval', $interval)),
            Field::make('date', 'firstDue', 'Erste Rate am', $old('firstDue', $loan->value('firstDue', LoanPlan::dueDate($this->today(), $interval, 2)))), Field::radio('repayment', 'Tilgung', self::REPAYMENT, $old('repayment', $loan->value('repayment', 'annuity'))),
            Field::radio('extraEffect', 'Eine Sondertilgung', self::EXTRA, $old('extraEffect', $loan->value('extraEffect', 'shorter'))),
            Block::fieldset('Weitere Bedingungen', [
                self::numberField($c, 'lateFee', 'Gebühr je Mahnung', (string)$loan->value('lateFee', ''), ['help' => 'In der Währung des Kredits.'], 'offer'), Field::textarea('collateral', 'Sicherheiten', $old('collateral', $loan->value('collateral', $loan->value('collateralOffered', ''))), ['max' => 5000, 'rows' => 3]),
                Field::textarea('terms', 'Bedingungen', $old('terms', $loan->value('terms', '')), ['max' => 10000, 'rows' => 3]), Field::make('date', 'validUntil', 'Angebot gilt bis', $old('validUntil', $loan->value('validUntil', ''))),
            ]),
        ], $loan->status === 'applied' ? 'Angebot senden' : 'Neues Angebot senden', ['id' => 'offer']);
    }

    /** @param array<string, string>|null $amounts @return list<Block> */
    private function recordForms(Context $c, CaseFile $loan, string $route, Field $seq, ?array $amounts, callable $text, callable $day): array
    {
        $report = $this->wisim->loans()->openReport($c->state, $loan);
        if (($report['data']['method'] ?? '') === 'account' && $this->wisim->loans()->till($c->state, $loan->partyId('bank')) !== null) {
            return [];
        }
        $due = $amounts !== null && Num::of($amounts['due'])->isPositive() ? Money::of(Service::asset($loan), $amounts['due']) : ['amount' => ''] + Money::of(Service::asset($loan), '0');
        $form = Block::form($route, [
            $seq, self::moneyField($c, 'received', 'Eingegangener Betrag', $report['data']['reportedAmount'] ?? $due, ['required' => true], 'record'), $day('record', 'receivedOn', 'Eingegangen am', $report['data']['paidOn'] ?? $this->today()), Field::text('recordNote', 'Hinweis', $c->old('recordNote', '', 'record'), ['max' => 250]),
        ], 'Eingang festhalten', ['id' => 'record', 'style' => $report === null && !\in_array($loan->status, ['overdue', 'called'], true) ? '' : 'primary']);
        if ($report === null) {
            return [Block::details('Zahlung von Hand festhalten', [$form], $c->form() === 'record')];
        }
        $data = $report['data'];

        return [Block::section('Zahlung prüfen', [
            Block::facts(['Gemeldet' => $this->sum($c, $data['reportedAmount']), 'Zahlungsweg' => self::METHODS[$data['method']] ?? 'Konto im Staat der Bank', 'Gezahlt am' => Inline::time($data['paidOn'], true), 'Hinweis' => (string)($data['paymentNote'] ?? '')]), $form,
            Block::details('Zahlung ist nicht angekommen', [Block::form($route, [$seq, $text('reject', 'reason', 'Begründung')], 'Zurückweisen', ['id' => 'reject', 'style' => 'danger'])], $c->form() === 'reject'),
        ], 'Wie sich der Betrag auf Zinsen und Tilgung verteilt, rechnet das System aus.')];
    }

    // Formulare des Kunden

    /** @param array<string, string>|null $amounts @return list<Block> */
    private function customerForms(Context $c, CaseFile $loan, string $route, ?LoanPlan $plan, ?array $amounts): array
    {
        $actions = $this->actions($c, $loan);
        $seq = Field::hidden('seq', (string)$loan->headSeq);
        $blocks = [];
        if (isset($actions['accept'])) {
            $accounts = $this->accounts($c, $loan);
            $blocks[] = Block::section('Angebot annehmen', [Block::form($route, [
                $seq, ...($accounts === [] ? [] : [
                    Field::select('account', 'Auszahlung auf das Konto', $accounts + ['' => 'Kein Konto, die Auszahlung läuft auf anderem Weg'], $c->old('account', (string)\array_key_first($accounts), 'accept')),
                    Field::checkbox('directDebit', 'Raten automatisch von diesem Konto zahlen', $c->error === null || $c->old('directDebit', '', 'accept') === '1', ['help' => 'Reicht das Guthaben am Fälligkeitstag nicht, versucht es die Bank jeden Tag wieder.']),
                ]),
            ], 'Angebot annehmen', ['id' => 'accept'])], $accounts === [] ? 'Ohne Konto zahlt die Bank auf anderem Weg aus. Kläre vorher, wie du das Geld bekommst.' : '');
        }
        if (isset($actions['decline'])) {
            $blocks[] = Block::details('Angebot ausschlagen', [Block::form($route, [$seq, Field::textarea('reason', 'Begründung', $c->old('reason', '', 'decline'), ['max' => 5000, 'rows' => 3])], 'Angebot ausschlagen', ['id' => 'decline', 'style' => 'danger'])], $c->form() === 'decline');
        }
        if (isset($actions['withdraw'])) {
            $blocks[] = Block::details('Antrag zurückziehen', [Block::form($route, [$seq], 'Antrag zurückziehen', ['id' => 'withdraw', 'style' => 'danger'])]);
        }
        if (!isset($actions['reportPayment']) || $plan === null || $amounts === null || $this->wisim->loans()->openReport($c->state, $loan) !== null || $this->wisim->loans()->running($c->state, $loan, 'customer') !== null) {
            return $blocks;
        }
        $sources = $this->sources($c, $loan);
        $what = $this->choices($c, $loan, $plan, $amounts);
        $amount = static fn (string $form): array => [Field::radio('what', 'Wie viel?', $what, $c->old('what', (string)\array_key_first($what), $form)), self::numberField($c, 'amount', 'Anderer Betrag', '', ['help' => 'Was über die laufende Rate hinausgeht, senkt die Restschuld.'], $form)];
        if ($sources !== []) {
            $blocks[] = Block::section('Zahlen', [Block::form($route, [$seq, ...$amount('pay'), $this->pick($c, 'account', 'Vom Konto', $sources, '', 'pay')], 'Zahlen', ['id' => 'pay'])], $loan->value('directDebit') === true ? 'Fällige Raten gehen von selbst ab. Hier kannst du früher oder mehr zahlen.' : '');
        }
        // Wer hier Konten führt, überweist oben. Die Meldung ist nur für Geld, das kein Konto kennt.
        $booked = $this->wisim->depth()->has($c->state, 'accounts') && $loan->party('bank')['state'] !== $c->state->id;
        $methods = $booked ? \array_diff_key(self::METHODS, ['transfer' => 1]) : self::METHODS;
        $report = Block::form($route, [
            $seq, ...$amount('report'), Field::select('method', 'Zahlungsweg', $methods, $c->old('method', $sources === [] && !$booked ? 'transfer' : 'cash', 'report')), Field::make('date', 'paidOn', 'Gezahlt am', $c->old('paidOn', $this->today(), 'report')),
            Field::text('paymentNote', 'Hinweis zur Zahlung', $c->old('paymentNote', '', 'report'), ['max' => 250]),
        ], 'Zahlung melden', ['id' => 'report', 'style' => $sources === [] ? 'primary' : '']);
        $report = [...($booked ? [Block::text('Auf den Konten bewegt sich dabei nichts, auch nicht bei der Bank.')] : []), $report];
        $blocks[] = $sources === [] ? Block::section('Zahlung melden', $report, 'Zahle wie vereinbart und melde es hier. Die Bank bestätigt den Eingang.') : Block::details('Auf anderem Weg bezahlt', $report, $c->form() === 'report');

        return $blocks;
    }

    /** Beträge zur Auswahl. @param array<string, string> $amounts @return array<string, string> */
    private function choices(Context $c, CaseFile $loan, LoanPlan $plan, array $amounts): array
    {
        $money = fn (string $amount): string => $this->money($c, Service::asset($loan), $amount);
        $options = [];
        if (Num::of($amounts['due'])->isPositive() && $loan->status !== 'called') {
            $options['due'] = 'Alles Fällige: ' . $money($amounts['due']);
        } elseif ($this->nextAmount($plan) !== null) {
            $options['next'] = 'Die nächste Rate: ' . $money($this->nextAmount($plan));
        }

        return ($loan->status === 'called' ? [] : $options) + ['payoff' => 'Den ganzen Kredit ablösen: ' . $money($amounts['payoff']), 'other' => 'Einen anderen Betrag'];
    }

    /** Offener Betrag der Rate des laufenden Abstands. */
    private function nextAmount(LoanPlan $plan): ?string
    {
        foreach ($plan->rows($this->today()) as $row) {
            if ($row['due'] > $this->today()) {
                return Num::of($row['open'])->isPositive() ? $row['open'] : null;
            }
        }

        return null;
    }

    private function chosenAmount(Context $c, CaseFile $loan): string
    {
        $plan = $this->wisim->loans()->plan($c->state, $loan) ?? throw new UserError('Auf diesen Kredit ist gerade nichts zu zahlen.');
        $amounts = $this->wisim->loans()->amounts($loan, $plan);

        return match (self::picked($c, 'what', $this->choices($c, $loan, $plan, $amounts))) {
            'due' => $amounts['due'],
            'next' => (string)$this->nextAmount($plan),
            'payoff' => $amounts['payoff'],
            default => self::decimal($c, 'amount', 'Anderer Betrag'),
        };
    }

    /** Konten des Kunden für die Auszahlung. @return array<string, string> `Nummer` oder `Bank|Nummer` */
    private function accounts(Context $c, CaseFile $loan): array
    {
        $holder = $loan->partyId('customer');
        $options = [];
        if ($this->wisim->depth()->has($c->state, 'accounts')) {
            $accounts = $this->wisim->ledger()->accounts($c->state, ['holders' => [$holder], 'kinds' => ['current'], 'status' => 'active']);
            $funds = $this->funds($c, $accounts);
            foreach ($accounts as $a) {
                $options[$a->number] = ($a->title ?: $a->kindTitle()) . " {$a->formatted()}, verfügbar {$funds[$a->number]}";
            }
        }
        foreach ($this->wisim->banks()->abroad($c->state, [$holder]) as $case) {
            if ($case->value('accountKind') !== 'depot') {
                $options[$case->partyId('bank') . '|' . $case->value('accountNumber')] = "{$case->value('accountNumber')} ({$case->party('bank')['name']}, {$c->stateName($case->party('bank')['state'])})";
            }
        }

        return $options;
    }

    /** Konten, von denen sich dieser Kredit bezahlen lässt. @return array<string, string> */
    private function sources(Context $c, CaseFile $loan): array
    {
        if (!$c->may($loan->partyId('customer'), 'payment.transfer.open')) {
            return [];
        }
        $lender = $loan->party('bank')['state'];
        $reaches = $lender !== $c->state->id && $this->wisim->payments()->reaches($c->state, $loan->value('payeeBank'), (string)$loan->value('payeeAccount', ''));

        return \array_filter($this->accounts($c, $loan), function (string $key) use ($c, $loan, $lender, $reaches): bool {
            $state = \str_contains($key, '|') ? Entity::stateOf(\explode('|', $key, 2)[0]) : $c->state->id;

            return $reaches || ($state !== $lender ? $state === $c->state->id : $lender !== $c->state->id || $this->wisim->loans()->till($c->state, $loan->partyId('bank')) !== null);
        }, \ARRAY_FILTER_USE_KEY);
    }

    // Absenden

    private function change(Context $c, CaseFile $loan, string $route): Response
    {
        $loans = $this->wisim->loans();
        $given = static fn (string ...$names): array => \array_filter(\array_combine($names, \array_map(static fn (string $n): string => $c->post($n), $names)), static fn (string $v): bool => $v !== '');
        $optional = static function (string $name, string $title) use ($c): array {
            $value = self::decimal($c, $name, $title, false);

            return $value === '' ? [] : [$name => $value];
        };
        switch ($c->form()) {
            case 'offer':
                [$amount, $asset] = self::moneyInput($c, 'principal', 'Kreditbetrag');
                $case = $this->act($c, $loan, 'offer', [
                    'principal' => Money::of($asset, $amount), 'annualRate' => self::decimal($c, 'annualRate', 'Zins im Jahr'), 'installments' => $this->count($c, 'installments'), 'interval' => self::picked($c, 'interval', Service::INTERVALS), 'repayment' => self::picked($c, 'repayment', self::REPAYMENT),
                    'extraEffect' => self::picked($c, 'extraEffect', self::EXTRA),
                ] + $given('firstDue', 'collateral', 'terms', 'validUntil') + $optional('lateFee', 'Gebühr je Mahnung'));

                return $this->done($c, $route, $case, 'Das Angebot ist beim Kunden.');
            case 'accept':
                $accounts = $this->accounts($c, $loan);
                $key = $accounts === [] ? '' : self::picked($c, 'account', $accounts + ['' => '']);
                $data = $key === '' ? [] : ['payoutAccount' => $key, 'directDebit' => $c->post('directDebit') === '1'];
                foreach (\str_contains($key, '|') ? $this->wisim->banks()->abroad($c->state, [$loan->partyId('customer')]) : [] as $case) {
                    if ($key === $case->partyId('bank') . '|' . $case->value('accountNumber')) {
                        $data = ['payoutBank' => \array_intersect_key($case->party('bank'), ['id' => 1, 'name' => 1, 'address' => 1, 'kind' => 1]), 'payoutAccount' => (string)$case->value('accountNumber')] + $data;
                    }
                }

                return $this->done($c, $route, $this->act($c, $loan, 'accept', $data), $key === '' ? 'Der Kredit ist angenommen. Kläre mit der Bank, wie du das Geld bekommst.' : 'Der Kredit ist angenommen. Die Bank zahlt ihn jetzt aus.');
            case 'payout':
                $case = isset($this->actions($c, $loan)['disburse']) ? $loans->payOut($c->state, $c->actor(), $loan->id, $c->stepId()) : throw UserError::denied('Auszahlen kann nur die Bank.');

                return $this->done($c, $route, $case, $case->status === 'active' ? 'Der Kredit ist ausgezahlt.' : 'Die Überweisung ist beauftragt.');
            case 'disburse':
            case 'byhand':
                return $this->done($c, $route, $this->act($c, $loan, 'disburse', ['payoutMethod' => self::picked($c, 'payoutMethod', self::METHODS)] + $given('disbursedOn', 'payoutNote')), 'Die Auszahlung ist festgehalten.' . ($this->wisim->depth()->has($c->state, 'accounts') && $c->post('payoutMethod') !== 'transfer' ? ' Auf den Konten hat sich nichts bewegt.' : ''));
            case 'pay':
                $case = $loans->pay($c->state, $c->actor(), $loan->id, self::picked($c, 'account', $this->sources($c, $loan)), $this->chosenAmount($c, $loan), ['step' => $c->stepId()]);

                return $this->done($c, $route, $case, 'Die Zahlung ist beauftragt.');
            case 'report':
                $case = $loans->pay($c->state, $c->actor(), $loan->id, '', $this->chosenAmount($c, $loan), ['method' => self::picked($c, 'method', self::METHODS), 'note' => $c->post('paymentNote'), 'paidOn' => $c->post('paidOn'), 'step' => $c->stepId()]);

                return $this->done($c, $route, $case, 'Die Zahlung ist gemeldet.');
            case 'record':
                $party = $this->actions($c, $loan);
                if (!isset($party['recordPayment']) && !isset($party['recordPartial'])) {
                    throw UserError::denied('Zahlungen hält die Bank fest.');
                }
                [$amount, $asset] = self::moneyInput($c, 'received', 'Eingegangener Betrag');
                $case = $loans->record($c->state, $c->actor(), $loan->id, Money::of($asset, $amount), ['receivedOn' => $c->post('receivedOn') ?: $this->today(), 'note' => $c->post('recordNote'), 'step' => $c->stepId(), 'seq' => \ctype_digit($c->post('seq')) ? (int)$c->post('seq') : null]);

                return $this->done($c, $route, $case, $case->status === 'repaid' ? 'Der Kredit ist getilgt.' : 'Die Zahlung ist festgehalten.');
            case 'reject':
                return $this->done($c, $route, $this->act($c, $loan, 'rejectReport', ['reason' => $c->post('reason')]), 'Der Kunde erfährt, dass die Zahlung fehlt.');
            case 'remind':
                return $this->done($c, $route, $this->act($c, $loan, 'remind', $given('payUntil', 'reminderNote') + $optional('reminderFee', 'Gebühr')), 'Die Mahnung ist verschickt.');
            case 'call':
                return $this->done($c, $route, $this->act($c, $loan, 'call', $given('payUntil', 'callReason')), 'Der Kredit ist gekündigt.');
            case 'waive':
                return $this->done($c, $route, $this->act($c, $loan, 'waive', $given('waiveNote')), 'Die Restschuld ist erlassen.');
            case 'refuse':
                return $this->done($c, $route, $this->act($c, $loan, 'refuse', $given('reason')), 'Der Kunde erfährt deine Entscheidung.');
            case 'decline':
                return $this->done($c, $route, $this->act($c, $loan, 'decline', $given('reason')), 'Das Angebot ist ausgeschlagen.');
            case 'withdraw':
                return $this->done($c, $route, $this->act($c, $loan, 'withdraw'), 'Der Antrag ist zurückgezogen.');
        }
        throw UserError::notFound('Diese Aktion');
    }
}
