<?php

declare(strict_types=1);

namespace MuLink\WiSim\Pages;

use MuLink\Bank\Account;
use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Cases\CaseFile;
use MuLink\Http\Response;
use MuLink\Support\Codec;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page as View;
use MuLink\Ui\Ui;
use MuLink\WiSim\Unit;

/** Rechnungen stellen, prüfen und bezahlen. */
final class Invoices extends Page
{
    private const METHODS = ['transfer' => 'Überweisung', 'cash' => 'Bar', 'offset' => 'Verrechnung', 'other' => 'Anderer Weg'];

    public function register(Ui $ui): void
    {
        $this->route($ui, 'rechnungen', $this->list(...), 'orders');
        $this->route($ui, 'rechnungen/neu', $this->create(...), 'orders', ['figure' => true]);
        $this->route($ui, 'rechnungen/{id}', $this->show(...), 'orders');
    }

    private function list(Context $c): View
    {
        [$open, $search, $filter, $page] = Orders::filter($c, $this->visible($c));
        $total = $this->node->cases()->count($c->state, ['type' => 'trade.invoice'] + $filter);
        $invoices = $this->node->cases()->list($c->state, ['type' => 'trade.invoice'] + $filter, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        $today = $this->wisim->depth()->day($this->node->clock->now());

        return new View('Rechnungen', [
            Orders::tabs('invoices'), Orders::filterForm('wirtschaft/rechnungen', $open, $search),
            Block::table(['title' => 'Rechnung', 'issuer' => 'Von', 'recipient' => 'An', 'total:num' => 'Betrag', 'due' => 'Zahlbar bis', 'status:clear' => 'Stand'], \array_map(fn (CaseFile $i): array => [
                '_route' => 'wirtschaft/rechnungen/' . $i->id, 'title' => Inline::stack((string)$i->value('number'), $i->title), 'issuer' => $i->party('issuer')['name'], 'recipient' => $i->party('recipient')['name'], 'total' => $this->sum($c, $i->value('total')),
                'due' => $i->value('dueDate') === null ? '' : ($i->status === 'issued' && $i->value('dueDate') < $today ? Inline::badge('überfällig seit ' . \MuLink\WiSim\Statistics::german($i->value('dueDate')), 'danger') : Inline::time($i->value('dueDate'), true)), 'status' => self::status($i),
            ], $invoices), $open === 'offen' ? 'Keine offenen Rechnungen.' : 'Keine Rechnungen gefunden.'),
            ...self::pages($page, $total, 'wirtschaft/rechnungen', ['stand' => $open, 'suche' => $search]),
        ], '', [new Button('Rechnung stellen', 'wirtschaft/rechnungen/neu')]);
    }

    private function create(Context $c): View|Response
    {
        $orderId = $c->isPost() || $c->error !== null ? $c->post('order') : $c->query('bestellung');
        $order = Codec::isUuid($orderId) ? $this->readable($c, $orderId, 'trade.order') : null;
        $issuers = $c->principalOptions('trade.invoice.open');
        if ($order !== null) {
            $issuers = \array_intersect_key($issuers, [$order->partyId('seller') => 1]);
        }
        if ($issuers === []) {
            throw UserError::denied('Rechnungen stellt der Verkäufer oder jemand mit einem passenden Amt bei ihm.');
        }
        $draft = $order === null ? [] : $this->wisim->invoices()->draft($c->state, $order);
        if ($order !== null && $draft === []) {
            throw new UserError('Zu dieser Bestellung ist nichts mehr zu berechnen.');
        }
        $itemFields = Orders::itemFields($c, $this->wisim, true, true);
        if ($c->isPost()) {
            $options = ['step' => $c->stepId()] + \array_filter(['dueDate' => $c->post('dueDate'), 'remarks' => $c->post('remarks')], static fn (string $v): bool => $v !== '');
            if ($order !== null) {
                $items = [];
                foreach ($draft as $item) {
                    $quantity = self::decimal($c, "q{$item['position']}", "Menge: {$item['name']}", false) ?: '0';
                    if (Num::of($quantity)->isGreaterThan(Num::of($item['quantity']))) {
                        throw new UserError('Offen sind nur ' . self::quantity($item['quantity'], $item['unit']) . '.', "q{$item['position']}");
                    }
                    $rate = self::decimal($c, "t{$item['position']}", 'Steuersatz', false);
                    if (Num::of($quantity)->isPositive()) {
                        $items[] = ['quantity' => Num::plain($quantity)] + $item + ($rate === '' ? [] : ['taxRate' => $rate]);
                    }
                }
                $case = $this->wisim->invoices()->issue($c->state, $c->actor(), $order, ['items' => $items] + $options);
            } else {
                $issuer = self::picked($c, 'issuer', $issuers);
                $recipient = CaseForm::resolve($c, $c->post('recipient'), 'recipient');
                $data = CaseForm::data($c, $itemFields);
                if (($data['items'] ?? []) === []) {
                    throw new UserError('Bitte gib mindestens eine Position an.', 'items');
                }
                Orders::checkRows($data['items']);
                $case = $this->wisim->invoices()->issueTo($c->state, $c->actor(), $issuer, $recipient->id, $data['items'], $options);
            }

            return $this->done($c, 'wirtschaft/rechnungen/' . $case->id, $case, "Die Rechnung {$case->value('number')} ist gestellt.");
        }
        $due = \MuLink\WiSim\Depth::addDays($this->wisim->depth()->day($this->node->clock->now()), (int)$this->wisim->depth()->setting($c->state, 'invoiceDays'));
        $fields = [];
        if ($order !== null) {
            $fields[] = Field::hidden('order', $order->id);
            foreach ($draft as $item) {
                $fields[] = Block::fieldset($item['name'] . ', ' . $this->sum($c, $item['unitPrice']) . " je {$item['unit']}", [
                    self::numberField($c, "q{$item['position']}", "Menge in " . Unit::many($item['unit']), $item['quantity']),
                    self::numberField($c, "t{$item['position']}", 'Umsatzsteuer in Prozent', $this->wisim->customs()->vatRate($c->state, $item['category'] ?? 'other', $order->partyId('buyer'))),
                ]);
            }
        } else {
            \array_push($fields, $this->pick($c, 'issuer', 'Aussteller', $issuers), Field::entity('recipient', 'Empfänger', $c->old('recipient', $c->query('an')), ['required' => true]), ...CaseForm::fields($c, $itemFields));
        }

        return new View('Rechnung stellen', [Block::form('wirtschaft/rechnungen/neu', [
            ...$fields, Field::make('date', 'dueDate', 'Zahlbar bis', $c->old('dueDate', $due)), Field::textarea('remarks', 'Bemerkungen', $c->old('remarks'), ['max' => 5000, 'rows' => 3]),
        ], 'Rechnung stellen', ['cancel' => $order === null ? 'wirtschaft/rechnungen' : 'wirtschaft/bestellungen/' . $order->id])], ($order === null ? '' : "Zur Bestellung vom {$c->date($order->openedAt)}. Käufer: {$order->party('buyer')['name']}. ") . 'Nummer, Summen und Kontonummer ergänzt das System.', [], ['wirtschaft/rechnungen' => 'Rechnungen']);
    }

    private function show(Context $c): View|Response
    {
        $invoice = $this->readable($c, $c->param('id'), 'trade.invoice');
        $route = 'wirtschaft/rechnungen/' . $invoice->id;
        if ($c->isPost()) {
            return $this->change($c, $invoice, $route);
        }
        $actions = $this->actions($c, $invoice);
        $outstanding = $this->wisim->invoices()->outstanding($c->state, $invoice);
        $received = $this->wisim->invoices()->received($c->state, $invoice);
        $running = $this->wisim->invoices()->running($c->state, $invoice);
        $order = $this->wisim->invoices()->orderOf($c->state, $invoice);
        $blocks = \array_filter([$this->pending($invoice)]);
        if ($invoice->party('recipient')['state'] === $c->state->id && !$invoice->final) {
            foreach ($this->wisim->invoices()->problems($c->state, $invoice) as $problem) {
                $blocks[] = Block::notice($problem, 'warning');
            }
            $doubt = $this->wisim->invoices()->taxDoubt($c->state, $invoice);
            if ($doubt !== null) {
                $blocks[] = Block::notice($doubt . ' Die Automatik bezahlt diese Rechnung deshalb nicht von selbst.', 'warning');
            }
        }
        foreach (['disputed' => 'Einspruch', 'cancelled' => 'Storniert'] as $status => $title) {
            if ($invoice->status === $status) {
                $blocks[] = Block::notice("{$title}: " . (string)$invoice->value('reason', ''), 'danger');
            }
        }
        if ($invoice->status === 'issued' && $invoice->value('answer') !== null) {
            $blocks[] = Block::notice('Antwort auf den Einspruch: ' . (string)$invoice->value('answer'));
        } elseif ($invoice->status === 'issued' && $invoice->value('reason') !== null) {
            $blocks[] = Block::notice('Die gemeldete Zahlung wurde nicht gefunden: ' . (string)$invoice->value('reason'), 'warning');
        }
        if ($running !== null && $invoice->status === 'issued') {
            $blocks[] = Block::notice($running->status === 'completed' ? 'Die Überweisung ist ausgeführt. Der Aussteller gleicht sie gerade ab.' : 'Eine Überweisung ist unterwegs.', 'info', new Button('Überweisung ansehen', 'vorgaenge/' . $running->id));
        }
        \array_push($blocks, ...Block::oneMain($this->forms($c, $invoice, $route, $actions, $outstanding, $running)));
        $blocks[] = Block::section('Positionen', [
            Block::table(['name' => 'Bezeichnung', 'quantity:num' => 'Menge', 'price:num' => 'Preis', 'tax:num' => 'Steuer', 'net:num' => 'Netto'], \array_map(fn (array $i): array => [
                'name' => $i['name'], 'quantity' => self::quantity($i['quantity'], $i['unit'] ?? ''), 'price' => $this->sum($c, $i['unitPrice']), 'tax' => isset($i['taxRate']) ? self::quantity($i['taxRate']) . ' %' : '', 'net' => $this->sum($c, $i['net']),
            ], $invoice->value('items', []))),
            Block::table(['title' => 'Summe', 'amount:num' => 'Betrag'], [
                ['title' => 'Netto', 'amount' => $this->sum($c, $invoice->value('netTotal'))],
                ...\array_map(fn (array $t): array => ['title' => 'Umsatzsteuer ' . self::quantity($t['rate']) . ' % auf ' . $this->sum($c, $t['base']), 'amount' => $this->sum($c, $t['amount'])], $invoice->value('taxes', [])),
                ['title' => 'Rechnungsbetrag', 'amount' => $this->sum($c, $invoice->value('total')), '_strong' => true],
                ...($received->isPositive() && $invoice->status !== 'paid' ? [['title' => 'Schon bezahlt', 'amount' => $this->money($c, Money::asset($outstanding), Num::plain($received))], ['title' => 'Noch offen', 'amount' => $this->sum($c, $outstanding), '_strong' => true]] : []),
            ]),
        ]);
        $bank = $invoice->value('payeeBank');
        $blocks[] = Block::section('Angaben', [Block::facts([
            'Aussteller' => self::entityLink($invoice->partyId('issuer'), $invoice->party('issuer')['name']), 'Empfänger' => self::entityLink($invoice->partyId('recipient'), $invoice->party('recipient')['name']), 'Rechnungsdatum' => Inline::time($invoice->value('invoiceDate'), true),
            'Zahlbar bis' => $invoice->value('dueDate') === null ? '' : Inline::time($invoice->value('dueDate'), true), 'Konto' => (string)$invoice->value('payeeAccount', ''), 'Bank' => $bank === null ? '' : self::entityLink($bank['id'], $bank['name']), 'Verwendungszweck' => (string)$invoice->value('paymentReference', ''),
            'Bestellung' => $order === null ? '' : Inline::link($order->title, 'wirtschaft/bestellungen/' . $order->id), 'Bemerkungen' => (string)$invoice->value('remarks', ''),
        ])]);

        return new View("Rechnung {$invoice->value('number')}", \array_values($blocks), '', [new Button('Akte mit Verlauf', 'vorgaenge/' . $invoice->id, [], 'folder-open')], ['wirtschaft/rechnungen' => 'Rechnungen'] + ($order === null ? [] : ['wirtschaft/bestellungen/' . $order->id => 'Bestellung']), self::status($invoice));
    }

    /**
     * @param array<string, string> $actions
     * @param array{amount: string, currency: string, issuer: string} $outstanding
     * @return list<Block>
     */
    private function forms(Context $c, CaseFile $invoice, string $route, array $actions, array $outstanding, ?CaseFile $running): array
    {
        $seq = Field::hidden('seq', (string)$invoice->headSeq);
        $text = fn (string $form, string $name, string $label): Field => Field::textarea($name, $label, $c->old($name, '', $form), ['required' => true, 'max' => 5000, 'rows' => 3]);
        $blocks = [];
        if (isset($actions['reportPayment']) && $running === null) {
            $accounts = $this->accounts($c, $invoice, $outstanding);
            $external = $this->wisim->invoices()->acceptsTransfer($c->state, $invoice);
            if ($accounts !== []) {
                $blocks[] = Block::section('Bezahlen', [Block::form($route, [$seq, $this->pick($c, 'account', 'Vom Konto', $accounts, '', 'pay')], $this->payButton($c, $accounts, $outstanding), ['id' => 'pay'])], $external ? 'Der Betrag wird sofort vorgemerkt und gutgeschrieben, sobald die Bank des Empfängers zustimmt.' : 'Der Aussteller führt kein Konto, das Überweisungen annimmt. Dein Konto wird belastet, und er bestätigt den Eingang von Hand.');
            }
            // Wer hier Konten führt, überweist oben. Die Meldung ist nur für Geld, das kein Konto kennt.
            $booked = $this->wisim->depth()->has($c->state, 'accounts') && $invoice->party('issuer')['state'] !== $c->state->id;
            $methods = $booked ? \array_diff_key(self::METHODS, ['transfer' => 1]) : self::METHODS;
            $report = Block::form($route, [
                $seq, self::moneyField($c, 'paidAmount', 'Gezahlter Betrag', $outstanding, ['required' => true], 'report'), Field::select('method', 'Zahlungsweg', $methods, $c->old('method', $accounts === [] && !$booked ? 'transfer' : 'cash', 'report')),
                Field::text('paymentNote', 'Hinweis zur Zahlung', $c->old('paymentNote', '', 'report'), ['max' => 250]),
            ], 'Zahlung melden', ['id' => 'report', 'style' => $accounts === [] ? 'primary' : '']);
            $report = [...($booked ? [Block::text('Auf den Konten bewegt sich dabei nichts, auch nicht beim Aussteller.')] : []), $report];
            $blocks[] = $accounts === [] ? Block::section('Zahlung melden', $report, 'Zahle wie vereinbart und melde es hier. Der Aussteller bestätigt den Eingang.') : Block::details('Auf anderem Weg bezahlt', $report, $c->form() === 'report');
        }
        if (isset($actions['confirmPayment']) && $running === null) {
            $reported = $invoice->status === 'reported' ? $invoice->value('paidAmount') : null;
            $fields = [$seq, self::moneyField($c, 'receivedAmount', 'Eingegangener Betrag', $reported ?? $outstanding, ['required' => true], 'confirm'), Field::make('date', 'receivedOn', 'Eingegangen am', $c->old('receivedOn', $this->wisim->depth()->day($this->node->clock->now()), 'confirm'))];
            $form = Block::form($route, $fields, 'Eingang bestätigen', ['id' => 'confirm']);
            if ($reported !== null) {
                $note = (string)$invoice->value('paymentNote', '');
                $credit = $this->wisim->invoices()->receiptAccount($c->state, $invoice, $invoice->status);
                $bare = $credit === null && $invoice->value('payment') === null && $this->wisim->invoices()->expectsTransfer($c->state, $invoice);
                $blocks[] = Block::section('Zahlung prüfen', [
                    Block::facts(['Gemeldet' => $this->sum($c, $reported), 'Zahlungsweg' => self::METHODS[$invoice->value('method', 'other')] ?? '', 'Gezahlt am' => $invoice->value('paidOn') === null ? '' : Inline::time($invoice->value('paidOn'), true), 'Hinweis' => $note]),
                    ...($credit === null ? [] : [Block::notice("Mit der Bestätigung schreibt {$this->name($credit->bankId)} den Betrag auf dem Konto {$credit->formatted()} gut. Das Geld schuldet ihr dann {$c->stateName($invoice->party('recipient')['state'])}. Bestätige nur, was {$invoice->party('recipient')['name']} wirklich gezahlt hat.", 'warning')]),
                    ...($bare ? [Block::notice("Es gibt keine Überweisung zu dieser Meldung. Bestätigst du sie, gilt die Rechnung als bezahlt, aber auf dem Konto kommt kein Geld an. Ist nichts bei dir angekommen, weise die Zahlung zurück. Dann kann {$invoice->party('recipient')['name']} den Betrag überweisen.", 'warning')] : []),
                    $form, Block::details('Zahlung ist nicht angekommen', [Block::form($route, [$seq, $text('reject', 'reason', 'Begründung')], 'Zurückweisen', ['id' => 'reject', 'style' => 'danger'])], $c->form() === 'reject'),
                ], 'Ist weniger angekommen, trägst du den Teilbetrag ein. Die Rechnung bleibt dann über den Rest offen.');
            } else {
                $blocks[] = Block::details('Zahlungseingang von Hand bestätigen', [$form], $c->form() === 'confirm');
            }
        }
        if (isset($actions['answerDispute'])) {
            $blocks[] = Block::section('Einspruch beantworten', [Block::form($route, [$seq, $text('answer', 'answer', 'Antwort')], 'Einspruch zurückweisen', ['id' => 'answer'])], 'Hat der Empfänger recht, stornierst du die Rechnung und stellst eine neue.');
        }
        foreach (['dispute' => ['Einspruch erheben', 'Was stimmt nicht?'], 'cancel' => ['Rechnung stornieren', 'Begründung']] as $action => [$title, $label]) {
            if (isset($actions[$action])) {
                $blocks[] = Block::details($title, [Block::form($route, [$seq, $text($action, 'reason', $label)], $title, ['id' => $action, 'style' => 'danger'])], $c->form() === $action);
            }
        }

        return $blocks;
    }

    /** Konten des Empfängers mit Guthaben in der Auswahl. @param array{amount: string, currency: string, issuer: string} $money @return array<string, string> */
    private function accounts(Context $c, CaseFile $invoice, array $money): array
    {
        $payer = $invoice->partyId('recipient');
        if (!$this->wisim->depth()->has($c->state, 'accounts') || !$c->may($payer, 'payment.transfer.open')) {
            return [];
        }
        // Ein Aussteller im eigenen Staat ohne Konto lässt sich nicht aus dem Kontobuch bezahlen.
        if ($invoice->party('issuer')['state'] === $c->state->id && !$this->wisim->invoices()->acceptsTransfer($c->state, $invoice)) {
            return [];
        }
        $options = [];
        $accounts = $this->wisim->ledger()->accounts($c->state, ['holders' => [$payer], 'kinds' => ['current'], 'status' => 'active']);
        $funds = $this->funds($c, $accounts);
        foreach ($accounts as $account) {
            $options[$account->number] = ($account->title ?: $account->kindTitle()) . " {$account->formatted()}, verfügbar {$funds[$account->number]}" . $this->cost($c, $account, $money, ', abgebucht werden ');
        }

        return $options;
    }

    /** Was eine Zahlung auf dem Konto kostet, wenn die Bank dafür umtauscht. Sonst leer. @param array{amount: string, currency: string, issuer: string} $money */
    private function cost(Context $c, Account $account, array $money, string $before = ''): string
    {
        [$asset, $amount] = $this->wisim->currencies()->charge($c->state, $account, $money);

        return $asset === Money::asset($money) ? '' : $before . $this->money($c, $asset, $amount);
    }

    /** Bei nur einem Konto nennt der Knopf auch, was dort abgeht. @param array<string, string> $accounts @param array{amount: string, currency: string, issuer: string} $money */
    private function payButton(Context $c, array $accounts, array $money): string
    {
        $cost = \count($accounts) === 1 ? $this->cost($c, $this->wisim->ledger()->get($c->state, (string)\array_key_first($accounts)), $money) : '';

        return $this->sum($c, $money) . ($cost === '' ? '' : " ({$cost} von deinem Konto)") . ' überweisen';
    }

    private function change(Context $c, CaseFile $invoice, string $route): Response
    {
        $outstanding = $this->wisim->invoices()->outstanding($c->state, $invoice);
        if ($c->form() === 'pay') {
            $account = self::picked($c, 'account', $this->accounts($c, $invoice, $outstanding));
            $case = $this->wisim->invoices()->pay($c->state, $c->actor(), $invoice->id, $account, ['step' => $c->stepId()]);

            return $this->done($c, $route, $case, $case->status === 'paid' ? 'Die Rechnung ist bezahlt.' : 'Die Zahlung ist beauftragt.');
        }
        $money = static function (string $name, string $title) use ($c): array {
            [$amount, $asset] = self::moneyInput($c, $name, $title);

            return Money::of($asset, $amount);
        };
        switch ($c->form()) {
            case 'report':
                $data = ['paidAmount' => $money('paidAmount', 'Gezahlter Betrag'), 'method' => $c->post('method'), 'paymentNote' => $c->post('paymentNote')];

                return $this->done($c, $route, $this->act($c, $invoice, 'reportPayment', $data), 'Die Zahlung ist gemeldet.');
            case 'confirm':
                $received = $money('receivedAmount', 'Eingegangener Betrag');
                $short = Num::of($received['amount'])->isLessThan(Num::of($outstanding['amount']));
                $data = ['receivedAmount' => $received] + ($c->post('receivedOn') === '' ? [] : ['receivedOn' => $c->post('receivedOn')]);

                return $this->done($c, $route, $this->act($c, $invoice, $short ? 'confirmPartial' : 'confirmPayment', $data), $short ? 'Die Teilzahlung ist bestätigt.' : 'Die Rechnung ist bezahlt.');
            case 'reject':
                return $this->done($c, $route, $this->act($c, $invoice, 'rejectPayment', ['reason' => $c->post('reason')]), 'Der Empfänger erfährt, dass die Zahlung fehlt.');
            case 'answer':
                return $this->done($c, $route, $this->act($c, $invoice, 'answerDispute', ['answer' => $c->post('answer')]), 'Die Antwort ist gesendet.');
            case 'dispute':
                return $this->done($c, $route, $this->act($c, $invoice, 'dispute', ['reason' => $c->post('reason')]), 'Der Einspruch ist beim Aussteller.');
            case 'cancel':
                return $this->done($c, $route, $this->act($c, $invoice, 'cancel', ['reason' => $c->post('reason')]), 'Die Rechnung ist storniert.');
        }
        throw UserError::notFound('Diese Aktion');
    }
}
