<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use Brick\Math\BigDecimal;
use MuLink\Bank\Account;
use MuLink\Bank\Ledger;
use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Bank\Purpose;
use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Storage\Like;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Der Vorgang `trade.invoice`: Rechnung stellen, bezahlen, Zahlung melden und abgleichen.
 *
 * Eine Rechnung lässt sich auf drei Wegen begleichen: im eigenen Kontobuch, mit `payment.transfer` zwischen Banken oder
 * durch eine Meldung, die der Aussteller bestätigt. Führt nur eine Seite Konten, bucht sie gegen die Verrechnung mit
 * dem anderen Staat.
 */
final class Invoices implements Purpose
{
    /** Aktionen, mit denen der Aussteller eine Zahlung bestätigt */
    private const CONFIRMS = ['confirmPayment', 'confirmPartial'];

    /** @var array<string, string> Schrittkennung → Konto, das `pay()` für eine Meldung belastet. Von außen kommt es nie. */
    private array $debits = [];

    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    public function register(): void
    {
        $cases = $this->node->cases();
        $cases->prepare('trade.invoice', $this->prepare(...));
        $cases->guard('trade.invoice', $this->guard(...));
        $cases->effect('trade.invoice', $this->effect(...));
        $cases->rejected('trade.invoice', function (State $state, CaseFile $case, array $step): void {
            if ($step['action'] === 'reportPayment') {
                $this->wisim->ledger()->release($state, self::holdId($case->id, $step['step']));
            }
        });
        $this->wisim->task('payment-arrived', $this->paymentArrived(...));
        $this->wisim->task('payment-report', $this->reportSoon(...));
    }

    private static function holdId(string $caseId, string $stepId): string
    {
        return "report:{$caseId}:{$stepId}";
    }

    // Rechnung stellen

    /**
     * Positionen, die sich aus einer Bestellung noch berechnen lassen. Nach dem Abschluss zählt nur, was ankam.
     *
     * @return list<array<string, mixed>>
     */
    public function draft(State $state, CaseFile $order): array
    {
        $invoiced = [];
        foreach ($this->wisim->trade()->invoicesOf($state, $order) as $invoice) {
            foreach ($invoice->status === 'cancelled' ? [] : $invoice->value('items', []) as $item) {
                if (isset($item['position'])) {
                    $invoiced[$item['position']] = Num::of($invoiced[$item['position']] ?? '0')->plus(Num::of($item['quantity']));
                }
            }
        }
        $items = [];
        foreach ($this->wisim->trade()->lines($state, $order) as $position => $line) {
            $due = $order->status === 'completed' ? Num::of($line['received'])->minus(Num::of($line['replace'])) : Num::of($line['ordered']);
            $quantity = $due->minus(Num::of($line['refunded']))->minus(Num::of($invoiced[$position] ?? '0'));
            if ($quantity->isPositive() && isset($line['item']['unitPrice'])) {
                $items[] = ['position' => $position, 'quantity' => Num::plain($quantity)] + \array_intersect_key($line['item'], ['name' => 1, 'unit' => 1, 'unitPrice' => 1, 'category' => 1, 'product' => 1]);
            }
        }

        return $items;
    }

    /**
     * Stellt eine Rechnung. Ohne Positionen gelten die offenen der Bestellung.
     *
     * @param array{items?: list<array<string, mixed>>, dueDate?: string, remarks?: string, step?: string} $options
     */
    public function issue(State $state, Actor $actor, CaseFile $order, array $options = []): CaseFile
    {
        $items = $options['items'] ?? $this->draft($state, $order);
        if ($items === []) {
            throw new UserError('Zu dieser Bestellung ist nichts mehr zu berechnen.', 'items');
        }

        return $this->issueTo($state, $actor, $order->partyId('seller'), $order->partyId('buyer'), $items, ['order' => $order->id] + $options);
    }

    /** @param list<array<string, mixed>> $items @param array<string, mixed> $options wie bei `issue()`, dazu order */
    public function issueTo(State $state, Actor $actor, string $issuerId, string $recipientId, array $items, array $options = []): CaseFile
    {
        if ($issuerId === $recipientId) {
            throw new UserError('Aussteller und Empfänger sind gleich.', 'recipient');
        }

        return $this->node->cases()->open($state, $actor, 'trade.invoice', $issuerId, ['issuer' => [$issuerId], 'recipient' => [$recipientId]], ['items' => $items] + \array_intersect_key($options, ['order' => 1, 'dueDate' => 1, 'remarks' => 1]), [
            'title' => Trade::title('Rechnung', $items),
        ] + (isset($options['order']) ? ['related' => $options['order']] : []) + (isset($options['step']) ? ['step' => $options['step']] : []));
    }

    /** @param array<string, mixed> $step @return array<string, mixed> */
    private function prepare(State $state, ?CaseFile $case, array $step): array
    {
        $data = $step['data'];
        $today = $this->wisim->depth()->day($this->node->clock->now());
        if ($step['action'] === 'open') {
            return $this->complete($state, $step, $data, $today);
        }
        if ($step['action'] === 'reportPayment') {
            $debits = isset($this->debits[$step['step']]);
            $data += ['paidOn' => $today, 'method' => 'transfer', 'paidAmount' => $this->outstanding($state, $case)];
            if ($debits) {
                $this->admit($state, $case->id, $case->partyId('issuer'), $data['paidAmount'], '');
                $this->reserve($state, $case, $step, $this->debits[$step['step']], $data['paidAmount']);
            } elseif (!isset($data['payment'])) {
                $this->wisim->receipts()->assertBooked($state, $case->party('issuer')['state'], (string)$data['method'], $case->value('payeeBank'));
            }
        } elseif (\in_array($step['action'], self::CONFIRMS, true)) {
            $data += ['receivedOn' => $today];
            if ($step['action'] === 'confirmPayment') {
                $data += ['receivedAmount' => $this->outstanding($state, $case)];
            }
            if (!isset($data['payment']) && $case->status === 'reported' && $case->value('payment') !== null) {
                $data['payment'] = $case->value('payment');
            }
            if (!isset($data['payment']) && isset($data['receivedAmount']['amount'], $data['receivedAmount']['currency'], $data['receivedAmount']['issuer']) && ($transfer = $this->matching($state, $case, $data['receivedAmount'])) !== null) {
                // Das Geld ist schon als Überweisung gutgeschrieben. Mit ihrer Kennung zählt es nur einmal.
                $data['payment'] = $transfer->id;
            }
        }

        return $data;
    }

    /**
     * Rechnet eine Rechnung durch und ergänzt Nummer, Fristen und Konto.
     *
     * @param array<string, mixed> $step
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function complete(State $state, array $step, array $data, string $today): array
    {
        $items = \is_array($data['items'] ?? null) ? $data['items'] : [];
        if ($items === []) {
            throw new UserError('Bitte gib mindestens eine Position an.', 'items');
        }
        foreach ($items as $i => $item) {
            if (!\is_array($item['unitPrice'] ?? null) || !Num::of($item['quantity'] ?? '0')->isPositive()) {
                throw new UserError('Position ' . ($i + 1) . ' braucht eine Menge und einen Preis.', 'items');
            }
        }
        $issuer = $step['parties']['issuer'][0]['id'];
        $asset = Money::asset($items[0]['unitPrice']);
        $decimals = $this->wisim->currencies()->decimals($state, $asset);
        $taxed = $this->wisim->depth()->has($state, 'taxes');
        foreach ($items as &$item) {
            $item['net'] = Money::of(Money::asset($item['unitPrice']), Trade::net($item, $decimals), $decimals);
            if ($taxed && !isset($item['taxRate'])) {
                $item['taxRate'] = $this->wisim->customs()->vatRate($state, $item['category'] ?? 'other', $step['parties']['recipient'][0]['id']);
            }
        }
        unset($item, $data['taxes']);
        $data = self::sums($items, $decimals) + $data;
        if (($data['number'] ?? '') === '') {
            // Nach einer Rücksicherung zählt der Zähler Nummern noch einmal, die schon vergeben sind. Am ersten Tag fehlen
            // vielleicht noch Rechnungen, die nur die Partner haben. So lange bekommt jede Nummer einen Zusatz.
            $restored = (int)$this->node->settings->get('', 'restored_at', 0);
            $suffix = $restored > $this->node->clock->now() - 86400 ? '-' . \gmdate('dHi', $restored) : '';
            do {
                $data['number'] = 'RE-' . \substr($today, 0, 4) . '-' . \str_pad((string)$this->wisim->counter($state, 'invoice'), 5, '0', \STR_PAD_LEFT) . $suffix;
            } while ($this->numbered($state, $issuer, $data['number']) !== []);
        }
        $data += ['invoiceDate' => $today];
        $data += ['dueDate' => Depth::addDays($data['invoiceDate'], (int)$this->wisim->depth()->setting($state, 'invoiceDays'))];
        // Ohne Angabe gilt das Hauptkonto. Nennt ein Programm nur die Nummer eines eigenen Kontos, kommt die Bank dazu. Ohne sie wüsste der Empfänger nicht, wohin er überweist.
        $account = isset($data['payeeAccount']) ? $this->wisim->ledger()->find($state, Ledger::normalize((string)$data['payeeAccount'])) : $this->wisim->ledger()->primary($state, $issuer);
        if (!isset($data['payeeBank']) && $account !== null && $account->holderId === $issuer && $account->kind === 'current' && $this->wisim->depth()->has($state, 'accounts')) {
            $bank = $this->node->entities()->local($account->bankId);
            $data['payeeAccount'] = $account->formatted();
            $data['payeeBank'] = ['id' => $bank->id, 'name' => $bank->name, 'address' => $bank->address];
        }

        return $data + ['paymentReference' => $data['number']];
    }

    /**
     * Summen einer Rechnung: Steuer je Satz auf die Summe der gerundeten Zeilen, kaufmännisch gerundet.
     *
     * @param list<array<string, mixed>> $items mit `net`
     * @return array<string, mixed>
     */
    public static function sums(array $items, int $decimals): array
    {
        $asset = Money::asset($items[0]['net']);
        $net = BigDecimal::zero();
        $bases = [];
        foreach ($items as $item) {
            $net = $net->plus(Num::of($item['net']['amount']));
            if (isset($item['taxRate'])) {
                $rate = Num::plain($item['taxRate']);
                $bases['r' . $rate] = Num::of($bases['r' . $rate] ?? '0')->plus(Num::of($item['net']['amount']));
            }
        }
        $taxes = [];
        $tax = BigDecimal::zero();
        foreach ($bases as $key => $base) {
            $rate = \substr($key, 1);
            $amount = Num::percent($base, $rate, $decimals);
            if ($rate !== '0') {
                $taxes[] = ['rate' => $rate, 'base' => Money::of($asset, $base, $decimals), 'amount' => Money::of($asset, $amount, $decimals)];
                $tax = $tax->plus($amount);
            }
        }

        return ['items' => $items, 'netTotal' => Money::of($asset, $net, $decimals)] + ($taxes === [] ? [] : ['taxes' => $taxes]) + [
            'taxTotal' => Money::of($asset, $tax, $decimals), 'total' => Money::of($asset, $net->plus($tax), $decimals), 'decimals' => $decimals,
        ];
    }

    /** @param array<string, mixed> $record */
    private static function isMixed(array $record): bool
    {
        $assets = [Money::asset($record['total']) => true, Money::asset($record['netTotal']) => true];
        foreach ([...$record['items'], ...$record['taxes'] ?? []] as $row) {
            foreach (['unitPrice', 'net', 'base', 'amount'] as $field) {
                if (\is_array($row[$field] ?? null)) {
                    $assets[Money::asset($row[$field])] = true;
                }
            }
        }

        return \count($assets) > 1;
    }

    /** Rechenfehler einer Rechnung. @param array<string, mixed> $record @return list<string> */
    private static function miscounted(array $record): array
    {
        $decimals = $record['decimals'] ?? 2;
        $problems = [];
        foreach ($record['items'] as $i => $item) {
            $net = Trade::net($item, $decimals);
            if (!$net->isEqualTo(Num::of($item['net']['amount']))) {
                $problems[] = 'Position ' . ($i + 1) . ': Menge mal Preis ergibt ' . \str_replace('.', ',', (string)$net) . ', berechnet sind ' . \str_replace('.', ',', $item['net']['amount']) . '.';
            }
        }
        if (self::isMixed($record)) {
            return [...$problems, 'Die Rechnung mischt mehrere Währungen.'];
        }
        $sums = self::sums($record['items'], $decimals);
        foreach (['netTotal' => 'Die Summe netto', 'taxTotal' => 'Die Steuer', 'total' => 'Der Rechnungsbetrag'] as $field => $title) {
            $given = $record[$field]['amount'] ?? '0';
            if (!Num::of($given)->isEqualTo(Num::of($sums[$field]['amount']))) {
                $problems[] = "{$title} müsste " . \str_replace('.', ',', $sums[$field]['amount']) . ' betragen, angegeben sind ' . \str_replace('.', ',', $given) . '.';
            }
        }

        return $problems;
    }

    /** Rechnungen eines Ausstellers mit dieser Nummer, auch stornierte. @return list<string> Vorgangskennungen */
    private function numbered(State $state, string $issuerId, string $number): array
    {
        $rows = $this->node->db->all(
            "SELECT c.id, c.record FROM {case} c JOIN {case_party} p ON p.state_id = c.state_id AND p.case_id = c.id WHERE c.state_id = ? AND c.type = 'trade.invoice' AND c.status <> '_rejected' AND p.role = 'issuer' AND p.entity_id = ? AND c.record LIKE ? ESCAPE '!'",
            [$state->id, $issuerId, '%' . Like::startsWith('"number":' . Codec::json($number))]
        );

        return \array_column(\array_filter($rows, static fn (array $row): bool => (Codec::stored($row['record'])['number'] ?? null) === $number), 'id');
    }

    /**
     * Prüft eine Rechnung, bevor jemand sie bezahlt.
     *
     * @return list<string> Fehler in klaren Worten, leer: alles stimmt
     */
    public function problems(State $state, CaseFile $case): array
    {
        $record = $case->record;
        $problems = self::miscounted($record);
        if ($problems !== [] && self::isMixed($record)) {
            return $problems;
        }
        if (\array_diff($this->numbered($state, $case->partyId('issuer'), (string)$record['number']), [$case->id]) !== []) {
            $problems[] = "Unter der Nummer {$record['number']} gibt es von diesem Aussteller schon eine andere Rechnung.";
        }
        $order = $this->orderOf($state, $case);
        if (\is_string($record['order'] ?? null) && $order === null) {
            $problems[] = 'Die genannte Bestellung gibt es bei uns nicht, oder sie gehört anderen Beteiligten.';
        }
        if ($order !== null) {
            $lines = $this->wisim->trade()->lines($state, $order);
            $invoiced = [];
            foreach ($this->wisim->trade()->invoicesOf($state, $order) as $invoice) {
                foreach ($invoice->status === 'cancelled' ? [] : $invoice->value('items', []) as $item) {
                    $invoiced[$item['position'] ?? 0] = Num::of($invoiced[$item['position'] ?? 0] ?? '0')->plus(Num::of($item['quantity']));
                }
            }
            foreach ($record['items'] as $i => $item) {
                $line = $lines[$item['position'] ?? 0] ?? null;
                if ($line === null) {
                    $problems[] = 'Position ' . ($i + 1) . ' gehört nicht zur Bestellung.';
                } elseif ($invoiced[$item['position']]->isGreaterThan(Num::of($line['ordered']))) {
                    $problems[] = 'Position ' . ($i + 1) . ': Berechnet sind insgesamt ' . \str_replace('.', ',', Num::plain($invoiced[$item['position']])) . ", bestellt waren {$line['ordered']}.";
                } elseif (isset($line['item']['unitPrice']) && (Money::asset($line['item']['unitPrice']) !== Money::asset($item['unitPrice']) || Num::of($item['unitPrice']['amount'])->isGreaterThan(Num::of($line['item']['unitPrice']['amount'])))) {
                    $problems[] = 'Position ' . ($i + 1) . ': Der Preis ist höher als bestellt.';
                }
            }
        }

        return $problems;
    }

    /**
     * Steuer, die der Empfänger vor dem Bezahlen selbst ansehen soll. Falsch gerechnet ist die Rechnung deshalb nicht.
     *
     * @return string|null null: nichts auffällig
     */
    public function taxDoubt(State $state, CaseFile $case): ?string
    {
        if (!Num::of($case->value('taxTotal')['amount'] ?? '0')->isPositive()) {
            return null;
        }
        if ($case->party('issuer')['state'] !== $state->id) {
            return 'Diese Lieferung kommt aus einem anderen Staat und enthält trotzdem Umsatzsteuer. Üblich sind Lieferungen ins Ausland steuerfrei.';
        }
        foreach ($case->value('items') as $i => $item) {
            $rate = $this->wisim->customs()->vatRate($state, $item['category'] ?? 'other', $case->partyId('recipient'));
            if (Num::of($item['taxRate'] ?? '0')->isGreaterThan(Num::of($rate))) {
                return 'Position ' . ($i + 1) . ': Berechnet sind ' . \str_replace('.', ',', $item['taxRate']) . ' % Umsatzsteuer, in diesem Staat gelten ' . \str_replace('.', ',', $rate) . ' %.';
            }
        }

        return null;
    }

    /** Bestellung zu einer Rechnung, wenn Käufer und Verkäufer passen. */
    public function orderOf(State $state, CaseFile $invoice): ?CaseFile
    {
        $id = $invoice->value('order') ?? $invoice->related;
        $order = \is_string($id) ? $this->node->cases()->find($state, $id) : null;

        return $order !== null && $order->type() === 'trade.order' && $order->partyId('seller') === $invoice->partyId('issuer') && $order->partyId('buyer') === $invoice->partyId('recipient') ? $order : null;
    }

    /** Schon bestätigte Teilzahlungen. */
    public function received(State $state, CaseFile $case): BigDecimal
    {
        $sum = BigDecimal::zero();
        foreach ($this->node->cases()->eachEntry($state, $case->id, ['confirmPartial', 'confirmPayment']) as $entry) {
            $sum = $sum->plus(Num::of($entry['data']['receivedAmount']['amount']));
        }

        return $sum;
    }

    /** Noch zu zahlen. @return array{amount: string, currency: string, issuer: string} */
    public function outstanding(State $state, CaseFile $case): array
    {
        $total = $case->value('total');

        return Money::of(Money::asset($total), Num::max(Num::of($total['amount'])->minus($this->received($state, $case)), BigDecimal::zero()), $case->value('decimals', 2));
    }

    // Prüfung durch den Aussteller

    /** @param array<string, mixed> $step */
    private function guard(State $state, ?CaseFile $case, array $step): void
    {
        $data = $step['data'];
        if ($step['action'] === 'open') {
            if (self::isMixed($data)) {
                throw new ProtocolError('invalid_data', 'Alle Preise einer Rechnung brauchen dieselbe Währung.', ['field' => 'items']);
            }
            $problems = self::miscounted($data);
            if ($problems !== []) {
                throw new ProtocolError('invalid_data', $problems[0], ['field' => 'total']);
            }
            $issuer = $step['parties']['issuer'][0]['id'];
            $this->node->db->lock("wisim:numbers:{$issuer}");
            if (\array_diff($this->numbered($state, $issuer, (string)$data['number']), [$step['case']]) !== []) {
                throw new ProtocolError('conflict', "Die Rechnungsnummer {$data['number']} ist schon vergeben.", ['field' => 'number']);
            }

            return;
        }
        $amount = $data['paidAmount'] ?? $data['receivedAmount'] ?? null;
        if ($amount === null || !\in_array($step['action'], ['reportPayment', ...self::CONFIRMS], true)) {
            return;
        }
        [$counted, $reported] = $this->wisim->receipts()->counted($state, $case, self::CONFIRMS);
        $payment = $data['payment'] ?? ($step['action'] === 'reportPayment' ? null : $reported);
        if ($payment !== null) {
            $this->wisim->receipts()->assertUnused($state, $payment, $counted);
        }
        $outstanding = $this->outstanding($state, $case);
        $field = isset($data['paidAmount']) ? 'paidAmount' : 'receivedAmount';
        if (Money::asset($amount) !== Money::asset($outstanding)) {
            throw new ProtocolError('invalid_data', "Die Rechnung lautet auf {$outstanding['currency']}. Bitte nenne den Betrag in dieser Währung.", ['field' => $field]);
        }
        if (!Num::of($amount['amount'])->isPositive()) {
            throw new ProtocolError('invalid_data', 'Der Betrag muss größer als null sein.', ['field' => $field]);
        }
        $short = Num::of($amount['amount'])->isLessThan(Num::of($outstanding['amount']));
        if ($step['action'] === 'confirmPayment' && $short) {
            throw new ProtocolError('invalid_data', "Offen sind noch {$outstanding['amount']} {$outstanding['currency']}. Bestätige eine Teilzahlung.", ['field' => $field]);
        }
        if ($step['action'] === 'confirmPartial' && !$short) {
            throw new ProtocolError('invalid_data', 'Damit ist die Rechnung vollständig bezahlt. Bestätige die ganze Zahlung.', ['field' => $field]);
        }
        if ($step['action'] === 'reportPayment') {
            return;
        }
        $account = $this->receiptAccount($state, $case, $case->status, $data);
        if ($account === null && $case->value('method') === 'transfer' && $this->comesByClearing($state, $case, $case->status, $data)) {
            // Der Zahler ist schon belastet. Ohne Konto käme das Geld nie an.
            throw new ProtocolError('rejected_by_policy', "{$case->party('issuer')['name']} hat kein Girokonto, auf dem das Geld ankommen kann. Eröffne zuerst eines und bestätige die Zahlung danach.");
        }
        if ($account !== null) {
            $this->wisim->banks()->assertPartnerLimit($state, $account->bankId, $case->party('recipient')['state'] . '.state', Money::asset($amount), $amount['amount']);
        }
    }

    // Folgen

    /** @param array<string, mixed> $entry */
    private function effect(State $state, CaseFile $case, array $entry): void
    {
        $issues = $case->party('issuer')['state'] === $state->id;
        $pays = $case->party('recipient')['state'] === $state->id;
        switch ($entry['action']) {
            case 'open':
                $order = $this->orderOf($state, $case);
                if ($order !== null) {
                    $this->wisim->trade()->invoiced($state, $order, $case->id);
                }
                if ($issues) {
                    $this->reportLowTax($state, $case);
                }
                break;
            case 'reportPayment':
                if ($pays) {
                    $this->bookReport($state, $case, $entry);
                }
                break;
            case 'confirmPayment':
            case 'confirmPartial':
                $payment = $case->isHost ? $this->wisim->receipts()->counted($state, $case, self::CONFIRMS)[0][(int)$entry['seq']] ?? null : null;
                if ($payment !== null) {
                    $this->wisim->receipts()->markUsed($state, $payment, $case->id);
                }
                $this->bookReceipt($state, $case, $entry);
                if ($pays) {
                    $this->refundRest($state, $case, $entry);
                }
                if ($issues && $entry['action'] === 'confirmPayment') {
                    $this->tax($state, $case);
                }
                break;
            case 'rejectPayment':
            case 'dispute':
            case 'cancel':
                if ($pays) {
                    $this->undoReport($state, $case, (int)$entry['seq']);
                }
                break;
            case 'answerDispute':
                $payment = $issues ? $this->running($state, $case) : null;
                if ($payment !== null && $payment->status === 'completed') {
                    $this->wisim->soon($state, 'payment-arrived', ['invoice' => $case->id, 'payee' => $case->partyId('issuer'), 'amount' => $payment->value('amount'), 'payment' => $payment->id]);
                }
                break;
        }
    }

    /** Der Verkäufer trägt den Steuersatz selbst ein. Liegt er unter dem geltenden, sieht das Finanzamt nach. */
    private function reportLowTax(State $state, CaseFile $case): void
    {
        foreach ($case->value('items') as $i => $item) {
            // Kennt der Katalog die Ware, zählt seine Warengruppe und nicht die auf der Rechnung.
            $category = $this->wisim->goods()->known($state, $item)['category'] ?? $item['category'] ?? 'other';
            $rate = $this->wisim->customs()->vatRate($state, $category, $case->partyId('recipient'));
            if (Num::of($item['taxRate'] ?? '0')->isLessThan(Num::of($rate))) {
                $this->wisim->tellBank($state, $state->entityId(), 'wisim.customs', 'Zu wenig Umsatzsteuer berechnet', "{$case->party('issuer')['name']} berechnet auf der Rechnung {$case->value('number')} für Position " . ($i + 1) . ' (' . $item['name'] . ') nur ' . \str_replace('.', ',', $item['taxRate'] ?? '0') . ' % Umsatzsteuer. Es gelten ' . \str_replace('.', ',', $rate) . ' %.', 'wirtschaft/rechnungen/' . $case->id);

                return;
            }
        }
    }

    /** Umsatzsteuer entsteht mit der vollständigen Zahlung. */
    private function tax(State $state, CaseFile $case): void
    {
        foreach ($case->value('taxes', []) as $tax) {
            $this->wisim->customs()->charge($state, "invoice:{$case->id}:vat:{$tax['rate']}", [
                'kind' => 'vat', 'payer' => $case->partyId('issuer'), 'partner' => $case->party('recipient')['state'] === $state->id ? '' : $case->party('recipient')['state'], 'base' => $tax['base']['amount'], 'rate' => $tax['rate'], 'amount' => $tax['amount']['amount'],
                'asset' => Money::asset($tax['amount']), 'case' => $case->id, 'note' => (string)$case->value('number'),
            ]);
        }
    }

    // Zahlungen, die nur eine Seite im Kontobuch führt

    /** Verrechnungskonto mit einem Staat, dessen Bank keine Überweisungen annimmt. */
    private function clearing(State $state, Account $account, string $partnerStateId): Account
    {
        return $this->wisim->banks()->clearing($state, $account->bankId, $partnerStateId . '.state');
    }

    /** @param array<string, mixed> $step @param array{amount: string, currency: string, issuer: string} $money */
    private function reserve(State $state, CaseFile $case, array $step, string $number, array $money): void
    {
        $account = $this->wisim->ledger()->find($state, $number);
        if ($account === null || $account->holderId !== $step['party'] || $account->kind !== 'current') {
            throw new UserError('Bitte wähle ein Girokonto des Rechnungsempfängers.', 'account');
        }
        if ($case->party('issuer')['state'] === $state->id) {
            throw new UserError($case->party('issuer')['name'] . ' hat kein Konto genannt. Zahle auf anderem Weg und melde die Zahlung ohne Konto.', 'account');
        }
        $asset = Money::asset($money);
        $this->wisim->currencies()->learn($state, $asset);
        $this->wisim->currencies()->hold($state, self::holdId($case->id, $step['step']), $account, $money, ['text' => $case->title, 'case' => $case->id]);
    }

    /** @param array<string, mixed> $entry */
    private function bookReport(State $state, CaseFile $case, array $entry): void
    {
        $ledger = $this->wisim->ledger();
        $id = self::holdId($case->id, $entry['step']);
        $hold = $ledger->findHold($state, $id);
        if ($hold === null || $hold['status'] !== 'active') {
            return;
        }
        $account = $ledger->get($state, $hold['account']);
        $money = $entry['data']['paidAmount'];
        $asset = Money::asset($money);
        $lines = $this->wisim->currencies()->heldExchange($state, $hold);
        $lines[] = ['account' => $account->number, 'asset' => $asset, 'amount' => Num::of($money['amount'])->negated()];
        $lines[] = ['account' => $this->clearing($state, $account, $case->party('issuer')['state'])->number, 'asset' => $asset, 'amount' => $money['amount']];
        $ledger->post($state, "report:{$case->id}:{$entry['seq']}", $lines, ['kind' => 'payment', 'text' => (string)$case->value('paymentReference', $case->title), 'case' => $case->id, 'holds' => [$id], 'force' => true]);
    }

    /** Der Aussteller hat die Zahlung nicht gefunden: Das Geld kommt zurück aufs Konto. */
    private function undoReport(State $state, CaseFile $case, int $seq): void
    {
        $last = null;
        foreach ($this->node->cases()->eachEntry($state, $case->id, ['reportPayment', 'confirmPartial']) as $entry) {
            $last = (int)$entry['seq'] < $seq ? $entry : $last;
        }
        if ($last !== null && $last['action'] === 'reportPayment') {
            $this->wisim->ledger()->reverse($state, "report:{$case->id}:{$last['seq']}", 'Zahlung nicht angekommen', '', true);
        }
    }

    /** Der Aussteller hat weniger bekommen als gemeldet: Der Rest kommt zurück aufs Konto. @param array<string, mixed> $entry */
    private function refundRest(State $state, CaseFile $case, array $entry): void
    {
        $last = null;
        foreach ($this->node->cases()->eachEntry($state, $case->id, ['reportPayment', 'rejectPayment', ...self::CONFIRMS]) as $earlier) {
            $last = (int)$earlier['seq'] < (int)$entry['seq'] ? $earlier : $last;
        }
        if ($last !== null && $last['action'] === 'reportPayment') {
            // Nennt die Bestätigung eine Überweisung, meint sie anderes Geld als die gemeldete Zahlung vom Konto.
            $received = isset($entry['data']['payment']) ? '0' : $entry['data']['receivedAmount']['amount'];
            $this->wisim->receipts()->refundReport($state, $case, "report:{$case->id}:{$last['seq']}", $received, "refund:{$case->id}:{$entry['seq']}", 'wirtschaft/rechnungen/' . $case->id);
        }
    }

    /** Muss der Zahler diese Rechnung überweisen, damit Geld fließt? Eine bloße Meldung bucht dann nichts. */
    public function expectsTransfer(State $state, CaseFile $case): bool
    {
        return $case->party('issuer')['state'] === $state->id && $this->wisim->receipts()->expectsTransfer($state, $case->party('recipient')['state'], $case->value('payeeBank'), (string)$case->value('payeeAccount', ''));
    }

    /** @param array<string, mixed> $data Angaben der Bestätigung */
    private function comesByClearing(State $state, CaseFile $case, string $statusBefore, array $data): bool
    {
        return $case->party('issuer')['state'] === $state->id && $statusBefore === 'reported' && !isset($data['payment']) && $case->value('payment') === null
            && $this->wisim->receipts()->comesByClearing($state, $case->party('recipient')['state'], (string)$case->value('method', ''), $case->value('payeeBank'), (string)$case->value('payeeAccount', ''));
    }

    /**
     * Konto, dem eine Bestätigung Geld gutschreibt. Der Zahler kann nicht überweisen und hat die Zahlung gemeldet: Das Geld kommt
     * über die Verrechnung mit seinem Staat. null: Die Bestätigung bewegt hier kein Geld.
     *
     * @param array<string, mixed> $data Angaben der Bestätigung
     */
    public function receiptAccount(State $state, CaseFile $case, string $statusBefore, array $data = []): ?Account
    {
        return $this->comesByClearing($state, $case, $statusBefore, $data) ? $this->wisim->ledger()->receiving($state, $case->partyId('issuer')) : null;
    }

    /** @param array<string, mixed> $entry */
    private function bookReceipt(State $state, CaseFile $case, array $entry): void
    {
        $account = $this->receiptAccount($state, $case, $entry['previousStatus'], $entry['data']);
        if ($account === null) {
            return;
        }
        $money = $entry['data']['receivedAmount'];
        $asset = Money::asset($money);
        $this->wisim->currencies()->learn($state, $asset);
        // Das Limit hat die Prüfung vor dem Eintrag gesehen.
        $this->wisim->ledger()->post($state, "receipt:{$case->id}:{$entry['seq']}", [
            ['account' => $this->clearing($state, $account, $case->party('recipient')['state'])->number, 'asset' => $asset, 'amount' => Num::of($money['amount'])->negated()],
            ['account' => $account->number, 'asset' => $asset, 'amount' => $money['amount']],
        ], ['kind' => 'payment', 'text' => (string)$case->value('paymentReference', $case->title), 'case' => $case->id, 'force' => true]);
    }

    // Bezahlen

    /** Nimmt die Bank des Ausstellers Überweisungen an? */
    public function acceptsTransfer(State $state, CaseFile $case): bool
    {
        return $this->wisim->payments()->reaches($state, $case->value('payeeBank'), (string)$case->value('payeeAccount', ''));
    }

    /**
     * Bezahlt den offenen Betrag vom angegebenen Konto auf dem passenden Weg.
     *
     * @param string $number leer: Zahlung nur melden, das Geld fließt außerhalb des Kontobuchs
     * @param array{source?: string, method?: string, note?: string, step?: string} $options
     */
    public function pay(State $state, Actor $actor, string $caseId, string $number, array $options = []): CaseFile
    {
        $case = $this->node->cases()->get($state, $caseId);
        if ($case->type() !== 'trade.invoice' || $case->party('recipient')['state'] !== $state->id) {
            throw UserError::notFound('Diese Rechnung');
        }
        if ($case->status !== 'issued') {
            throw new UserError('Diese Rechnung ist nicht mehr offen.');
        }
        $payer = $case->partyId('recipient');
        $money = $this->outstanding($state, $case);
        if ($number === '') {
            return $this->node->cases()->act($state, $case->id, $actor, $payer, 'reportPayment', ['method' => $options['method'] ?? 'other', 'paymentNote' => $options['note'] ?? ''], $options['step'] ?? null);
        }
        if ($this->running($state, $case) !== null) {
            throw new UserError('Zu dieser Rechnung läuft schon eine Überweisung.');
        }
        $account = $this->wisim->ledger()->find($state, $number);
        if ($account === null || $account->holderId !== $payer) {
            throw new UserError('Bitte wähle ein Konto des Rechnungsempfängers.', 'account');
        }
        if (!$this->acceptsTransfer($state, $case)) {
            $this->node->authority()->require($actor, $payer, 'payment.transfer.open');
            $step = $options['step'] ?? Codec::uuid();
            $this->debits[$step] = $account->number;
            try {
                return $this->node->cases()->act($state, $case->id, $actor, $payer, 'reportPayment', ['method' => 'transfer'], $step);
            } finally {
                unset($this->debits[$step]);
            }
        }
        $bank = $case->value('payeeBank')['id'];
        // Fehlt dem Konto die Währung der Rechnung, tauscht die Bank um. Der Knopf nennt dann beide Beträge.
        $source = $this->wisim->currencies()->charge($state, $account, $money, $options['source'] ?? '')[0];
        $this->wisim->payments()->transfer($state, $actor, [
            'from' => $account->number, 'amount' => $money['amount'], 'asset' => Money::asset($money), 'to' => (string)$case->value('payeeAccount'), 'purpose' => (string)$case->value('paymentReference', $case->title), 'bank' => $bank,
            'payee' => $case->partyId('issuer'), 'invoice' => $case->id, 'source' => $source,
        ] + (isset($options['step']) ? ['step' => $options['step']] : []));

        return $this->node->cases()->get($state, $case->id);
    }

    /** Überweisung zu einer Rechnung, die noch unterwegs ist oder gerade ankam. */
    public function running(State $state, CaseFile $case): ?CaseFile
    {
        foreach ($this->unconfirmed($state, $case) as $payment) {
            if ($payment['transfer'] !== null && !$payment['refused']) {
                return $payment['transfer'];
            }
        }

        return null;
    }

    /**
     * Frühester Zeitpunkt, zu dem die Automatik wieder zahlen soll. Lehnt eine Bank ab, etwa weil ein Limit erreicht ist,
     * wartet sie eine Stunde, danach jedes Mal doppelt so lange, höchstens einen Tag.
     */
    public function nextTry(State $state, CaseFile $case): int
    {
        $refused = $this->node->cases()->list($state, ['type' => 'payment.transfer', 'related' => $case->id, 'status' => '_rejected'], 6);

        return $refused === [] ? 0 : $refused[0]->updatedAt + \min(86400, 3600 * 2 ** (\count($refused) - 1));
    }

    /** Zahlungen, die der Aussteller noch nicht bestätigt hat. @return list<array{id: string, amount: array{amount: string, currency: string, issuer: string}, transfer: CaseFile|null, refused: bool}> */
    public function unconfirmed(State $state, CaseFile $case): array
    {
        return $this->wisim->receipts()->unconfirmed($state, $case, $case->partyId('issuer'), Money::asset($case->value('total')), self::CONFIRMS);
    }

    /** Eine Überweisung im eigenen Staat hat bezahlt. @param array<string, mixed> $payment */
    public function booked(State $state, string $id, array $payment): void
    {
        $this->wisim->soon($state, 'payment-arrived', ['invoice' => $id] + $payment);
    }

    /** Eine Überweisung zwischen zwei Staaten hat bezahlt. */
    public function credited(State $state, string $id, CaseFile $transfer): void
    {
        if ($transfer->party('payee')['state'] === $state->id) {
            $this->wisim->soon($state, 'payment-arrived', ['invoice' => $id, 'payee' => $transfer->partyId('payee'), 'amount' => $transfer->value('amount'), 'payment' => $transfer->id]);
        } elseif ($transfer->party('payer')['state'] === $state->id) {
            // Gleicht die Gegenseite den Eingang nicht selbst ab, melden wir die Zahlung nach einer Stunde.
            $this->wisim->soon($state, 'payment-report', ['invoice' => $id, 'payment' => $transfer->id], 3600);
        }
    }

    /**
     * Lässt eine Zahlung nur zu, solange auf der Rechnung noch so viel offen ist. Läuft in der Transaktion, die das Geld
     * vormerkt oder bucht. Die Sperre hält eine zweite Zahlung auf, bis die erste zu sehen ist.
     *
     * @param array{amount: string, currency: string, issuer: string} $money
     * @param string $key Buchung oder Vorgang, der gerade entsteht oder wiederholt wird
     */
    public function admit(State $state, string $caseId, string $payeeId, array $money, string $key): void
    {
        $this->node->db->lock("wisim:pay:{$state->id}:{$caseId}");
        $case = $this->node->cases()->find($state, $caseId);
        if ($case === null || $case->type() !== 'trade.invoice' || $case->partyId('issuer') !== $payeeId || Money::asset($case->value('total')) !== Money::asset($money)) {
            return;
        }
        if ($case->final) {
            throw new UserError($case->status === 'cancelled' ? 'Diese Rechnung ist storniert.' : 'Diese Rechnung ist schon bezahlt.', 'invoice');
        }
        $running = Num::sum(\array_map(static fn (array $p): string => $p['amount']['amount'], \array_filter($this->unconfirmed($state, $case), static fn (array $p): bool => $p['id'] !== $key && !$p['refused'])));
        $open = Num::of($this->outstanding($state, $case)['amount']);
        if ($running->plus(Num::of($money['amount']))->isGreaterThan($open)) {
            throw new UserError($running->isPositive() ? 'Zu dieser Rechnung läuft schon eine Überweisung.' : 'Auf dieser Rechnung sind nur noch ' . \str_replace('.', ',', Num::plain($open)) . " {$money['currency']} offen.", 'invoice');
        }
    }

    /**
     * Gutgeschriebene Überweisung, die zu einer Bestätigung passt und noch für nichts anderes zählt.
     *
     * @param array{amount: string, currency: string, issuer: string} $money
     */
    public function matching(State $state, CaseFile $case, array $money): ?CaseFile
    {
        // Ältere Überweisungen können nicht zu dieser Rechnung gehören. Ein Tag Spielraum, weil die Uhren zweier Staaten abweichen.
        $transfers = $this->node->cases()->each($state, ['type' => 'payment.transfer', 'status' => 'completed', 'entities' => [$case->partyId('recipient')], 'role' => 'payer', 'updatedAfter' => $case->openedAt - 86400]);
        // Eine Überweisung ohne Verweis zählt nur, wenn der Empfänger der Rechnung eine gemeldet hat.
        $reported = $case->status === 'reported' && \in_array($case->value('method'), ['transfer', 'other'], true);
        $fits = [];
        foreach ($transfers as $transfer) {
            $target = $transfer->value('invoice') ?? $transfer->value('loan');
            if ($transfer->partyId('payee') === $case->partyId('issuer') && ($target === $case->id || ($target === null && $reported && $transfer->openedAt >= $case->openedAt))
                && Money::asset($transfer->value('amount')) === Money::asset($money) && Num::of($transfer->value('amount')['amount'])->isEqualTo(Num::of($money['amount'])) && !$this->wisim->receipts()->isUsed($state, $transfer->id)) {
                $fits[$target === null ? 1 : 0] ??= $transfer;
            }
        }
        \ksort($fits);

        return \array_values($fits)[0] ?? null;
    }

    /**
     * Ein Zahlungseingang zu einer Rechnung wird abgeglichen. Führt ein anderer Staat das Protokoll, wird er ihm gemeldet.
     *
     * @param array<string, mixed> $p invoice, payee, amount und payment (Vorgang) oder key (Buchung)
     */
    private function paymentArrived(State $state, array $p): bool
    {
        $case = $this->node->cases()->find($state, $p['invoice']);
        if ($case === null || $case->type() !== 'trade.invoice' || $case->partyId('issuer') !== $p['payee']) {
            return true;
        }
        $outstanding = $this->outstanding($state, $case);
        if (Money::asset($outstanding) !== Money::asset($p['amount'])) {
            return true;
        }
        if (!$case->isHost) {
            return !isset($p['key']) || $this->reportCredit($state, $case, $p);
        }
        if (!\in_array($case->status, ['issued', 'reported'], true)) {
            return true;
        }
        $action = Num::of($p['amount']['amount'])->isLessThan(Num::of($outstanding['amount'])) ? 'confirmPartial' : 'confirmPayment';
        $this->node->cases()->act($state, $case->id, Actor::system('Kontobuch'), $case->partyId('issuer'), $action, ['receivedAmount' => $p['amount']] + (isset($p['payment']) ? ['payment' => $p['payment']] : []), WiSim::stepId('arrived:' . ($p['payment'] ?? $p['key'])));

        return true;
    }

    /** Der Aussteller sitzt in einem anderen Staat und hat hier ein Konto. Er erfährt von der Gutschrift durch die Meldung. @param array<string, mixed> $p */
    private function reportCredit(State $state, CaseFile $case, array $p): bool
    {
        if ($case->final || $case->status === 'disputed' || $case->partyId('recipient') !== $p['payer']) {
            return true;
        }
        if ($case->pending !== null || $case->status !== 'issued') {
            return false;
        }
        $this->node->cases()->act($state, $case->id, Actor::system('Kontobuch'), $case->partyId('recipient'), 'reportPayment', [
            'paidAmount' => $p['amount'], 'method' => 'transfer', 'paymentNote' => 'Gutgeschrieben auf dem Konto ' . $case->value('payeeAccount', 'des Ausstellers'),
        ], WiSim::stepId('reported:' . $p['key']));

        return true;
    }

    /** Meldet eine ausgeführte Überweisung, falls der Aussteller sie nicht selbst abgeglichen hat. @param array<string, mixed> $p */
    private function reportSoon(State $state, array $p): bool
    {
        $case = $this->node->cases()->find($state, $p['invoice']);
        $payment = $this->node->cases()->find($state, $p['payment']);
        if ($case === null || $payment === null || $case->type() !== 'trade.invoice' || $case->status !== 'issued' || $case->party('recipient')['state'] !== $state->id) {
            return true;
        }
        foreach ($this->node->cases()->eachEntry($state, $case->id) as $entry) {
            if (($entry['data']['payment'] ?? null) === $payment->id) {
                return true;
            }
        }
        if ($case->pending !== null) {
            return false;
        }
        $this->node->cases()->act($state, $case->id, Actor::system('Kontobuch'), $case->partyId('recipient'), 'reportPayment', ['paidAmount' => $payment->value('amount'), 'method' => 'transfer', 'payment' => $payment->id], WiSim::stepId('reported:' . $payment->id));

        return true;
    }
}
