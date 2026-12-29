<?php

declare(strict_types=1);

namespace MuLink\WiSim\Pages;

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
use MuLink\WiSim\Customs as Duties;
use MuLink\WiSim\Trade;
use MuLink\WiSim\Unit;

/** Bestellungen: Liste, freie Bestellung und eine Seite, die Lieferung, Rechnung und Zahlung zusammen zeigt. */
final class Orders extends Page
{
    public function register(Ui $ui): void
    {
        $this->route($ui, 'bestellungen', $this->list(...), 'orders');
        $this->route($ui, 'bestellungen/neu', $this->create(...), 'orders', ['figure' => true]);
        $this->route($ui, 'bestellungen/{id}', $this->show(...), 'orders');
        $this->nav($ui, 'orders', 'Bestellungen und Rechnungen', 'bestellungen', 'cart-shopping', 30, ['small' => 'Bestellungen']);
    }

    public static function tabs(string $active): Block
    {
        return Block::tabs([
            ['title' => 'Bestellungen', 'route' => 'wirtschaft/bestellungen', 'active' => $active === 'orders'],
            ['title' => 'Rechnungen', 'route' => 'wirtschaft/rechnungen', 'active' => $active === 'invoices'],
        ]);
    }

    /** Filter für beide Listen. */
    public static function filterForm(string $route, string $open, string $search): Block
    {
        return Block::form($route, [
            Field::make('search', 'suche', 'Suche', $search), Field::select('stand', 'Stand', ['offen' => 'Laufende', 'fertig' => 'Abgeschlossene', 'alle' => 'Alle'], $open),
        ], 'Anzeigen', ['method' => 'get', 'compact' => true, 'style' => '']);
    }

    /** @return array{string, string, array<string, mixed>, int} Stand, Suche, Filter, Seite */
    public static function filter(Context $c, ?array $entities): array
    {
        $open = $c->query('stand', 'offen');
        $search = $c->query('suche');

        return [$open, $search, ($entities === null ? [] : ['entities' => $entities]) + (\in_array($open, ['offen', 'fertig'], true) ? ['open' => $open === 'offen'] : []) + ($search === '' ? [] : ['search' => $search]), self::pageNumber($c)];
    }

    private function list(Context $c): View
    {
        [$open, $search, $filter, $page] = self::filter($c, $this->visible($c));
        $total = $this->node->cases()->count($c->state, ['type' => 'trade.order'] + $filter);
        $orders = $this->node->cases()->list($c->state, ['type' => 'trade.order'] + $filter, self::PER_PAGE, ($page - 1) * self::PER_PAGE);

        return new View('Bestellungen', [
            self::tabs('orders'), self::filterForm('wirtschaft/bestellungen', $open, $search),
            Block::table(['title' => 'Bestellung', 'buyer' => 'Käufer', 'seller' => 'Verkäufer', 'total:num' => 'Netto', 'status:clear' => 'Stand', 'updated' => 'Geändert'], \array_map(fn (CaseFile $o): array => [
                '_route' => 'wirtschaft/bestellungen/' . $o->id, 'title' => Inline::stack($o->title, $this->content($o)), 'buyer' => $o->party('buyer')['name'], 'seller' => $o->party('seller')['name'], 'total' => $this->sum($c, $o->value('netTotal')), 'status' => self::status($o),
                'updated' => Inline::time($o->updatedAt),
            ], $orders), $open === 'offen' ? 'Keine laufenden Bestellungen.' : 'Keine Bestellungen gefunden.'),
            ...self::pages($page, $total, 'wirtschaft/bestellungen', ['stand' => $open, 'suche' => $search]),
        ], '', [new Button('Aus dem Markt bestellen', 'wirtschaft/markt', [], 'store', true), new Button('Freie Bestellung', 'wirtschaft/bestellungen/neu')]);
    }

    private function content(CaseFile $order): string
    {
        $item = $order->value('items', [])[0] ?? null;

        return $item === null ? '' : self::quantity($item['quantity'], $item['unit']) . ' ' . $item['name'];
    }

    /** @return list<array<string, mixed>> Felder für frei eingegebene Positionen */
    public static function itemFields(Context $c, \MuLink\WiSim\WiSim $wisim, bool $priced, bool $taxed = false): array
    {
        $options = [];
        foreach ($wisim->goods()->categories($c->state) as $value => $title) {
            $options[] = ['value' => $value, 'title' => $title];
        }

        return [['name' => 'items', 'type' => 'list', 'title' => 'Positionen', 'required' => true, 'fields' => [
            ['name' => 'name', 'type' => 'text', 'title' => 'Bezeichnung'], ['name' => 'quantity', 'type' => 'decimal', 'title' => 'Menge'], ['name' => 'unit', 'type' => 'text', 'title' => 'Einheit'],
            ['name' => 'unitPrice', 'type' => 'money', 'title' => $priced ? 'Preis je Einheit' : 'Preis je Einheit, falls vereinbart'], ['name' => 'category', 'type' => 'choice', 'title' => 'Warengruppe', 'options' => $options],
            ...($taxed ? [['name' => 'taxRate', 'type' => 'decimal', 'title' => 'Steuer in %']] : []),
        ]]];
    }

    /** @param list<array<string, mixed>> $items */
    public static function checkRows(array $items): void
    {
        foreach ($items as $i => $item) {
            foreach (['name' => 'Bezeichnung', 'quantity' => 'Menge', 'unit' => 'Einheit'] as $field => $title) {
                if (($item[$field] ?? '') === '') {
                    throw new UserError('In Zeile ' . ($i + 1) . " fehlt: {$title}.", 'items');
                }
            }
        }
    }

    private function create(Context $c): View|Response
    {
        $buyers = $c->principalOptions('trade.order.open');
        if ($buyers === []) {
            throw UserError::denied('Bestellen kannst du für dich oder mit einem Amt, das Bestellungen erlaubt.');
        }
        $fields = [...self::itemFields($c, $this->wisim, false), ['name' => 'requestedDelivery', 'type' => 'date', 'title' => 'Gewünschte Lieferung'], ['name' => 'partialDelivery', 'type' => 'boolean', 'title' => 'Teillieferungen sind in Ordnung', 'default' => true], ['name' => 'deliverTo', 'type' => 'text', 'title' => 'Lieferort', 'max' => 200], ['name' => 'remarks', 'type' => 'longtext', 'title' => 'Bemerkungen', 'max' => 5000]];
        if ($c->isPost()) {
            $buyer = self::picked($c, 'buyer', $buyers);
            $seller = CaseForm::resolve($c, $c->post('seller'), 'seller');
            $data = CaseForm::data($c, $fields);
            if (($data['items'] ?? []) === []) {
                throw new UserError('Bitte gib mindestens eine Position an.', 'items');
            }
            self::checkRows($data['items']);
            $case = $this->wisim->trade()->place($c->state, $c->actor(), $buyer, $seller->id, $data['items'], ['step' => $c->stepId()] + \array_diff_key($data, ['items' => 1]));

            return $this->done($c, 'wirtschaft/bestellungen/' . $case->id, $case, 'Die Bestellung ist beim Verkäufer.');
        }

        return new View('Freie Bestellung', [Block::form('wirtschaft/bestellungen/neu', [
            $this->pick($c, 'buyer', 'Bestellen für', $buyers), Field::entity('seller', 'Verkäufer', $c->old('seller', $c->query('an')), ['required' => true]), ...CaseForm::fields($c, $fields),
        ], 'Bestellung absenden', ['cancel' => 'wirtschaft/bestellungen'])], 'Für alles, was nicht am Markt steht. Ohne Preise ist es eine Anfrage, der Verkäufer antwortet mit einem Angebot.', [], ['wirtschaft/bestellungen' => 'Bestellungen']);
    }

    // Einzelne Bestellung

    private function show(Context $c): View|Response
    {
        $order = $this->readable($c, $c->param('id'), 'trade.order');
        $route = 'wirtschaft/bestellungen/' . $order->id;
        if ($c->isPost()) {
            return $this->change($c, $order, $route);
        }
        $lines = $this->wisim->trade()->lines($c->state, $order);
        $deliveries = $this->wisim->trade()->deliveries($c->state, $order);
        $invoices = $this->wisim->trade()->invoicesOf($c->state, $order);
        $actions = $this->actions($c, $order);
        $blocks = \array_filter([$this->pending($order)]);
        foreach ($order->hostId === $c->state->id ? [] : $this->wisim->trade()->problems($order) as $problem) {
            $blocks[] = Block::notice($problem, 'warning');
        }
        $why = $this->waiting($c, $order);
        if ($why !== '') {
            $blocks[] = Block::notice($why);
        }
        $blocks[] = Block::section('Ablauf', [Block::items($this->chain($c, $order, $lines, $invoices))]);
        \array_push($blocks, ...Block::oneMain($this->forms($c, $order, $route, $actions, $lines, $deliveries)));
        $blocks[] = Block::section('Positionen', [
            Block::table(['position' => 'Nr.', 'name' => 'Ware', 'ordered:num' => 'Bestellt', 'shipped:num' => 'Versandt', 'received:num' => 'Eingegangen', 'open:num' => 'Offen', 'price:num' => 'Preis', 'net:num' => 'Netto'], \array_map(fn (int $position, array $l): array => [
                'position' => (string)$position, 'name' => Inline::stack($l['item']['name'], $this->remarks($c, $l)), 'ordered' => self::quantity($l['ordered'], $l['item']['unit']), 'shipped' => self::quantity($l['shipped']), 'received' => self::quantity($l['received']), 'open' => self::quantity($l['open']),
                'price' => $this->sum($c, $l['item']['unitPrice'] ?? null) ?: 'auf Anfrage',
                'net' => isset($l['item']['unitPrice']) ? $this->money($c, Money::asset($l['item']['unitPrice']), Num::plain(Trade::net($l['item'], (int)$order->value('decimals', 2)))) : '',
            ], \array_keys($lines), $lines)),
            Block::facts([
                'Summe netto' => $this->sum($c, $order->value('netTotal')), 'Käufer' => self::entityLink($order->partyId('buyer'), $order->party('buyer')['name']), 'Verkäufer' => self::entityLink($order->partyId('seller'), $order->party('seller')['name']),
                'Gewünschte Lieferung' => $order->value('requestedDelivery') === null ? '' : Inline::time($order->value('requestedDelivery'), true), 'Voraussichtliche Lieferung' => $order->value('deliveryDate') === null ? '' : Inline::time($order->value('deliveryDate'), true),
                'Angebot gültig bis' => $order->status === 'quoted' && $order->value('validUntil') !== null ? Inline::time($order->value('validUntil'), true) : '', 'Lieferort' => (string)$order->value('deliverTo', ''), 'Teillieferungen' => $order->value('partialDelivery', true) ? 'möglich' : 'ausgeschlossen',
                'Bemerkungen' => (string)$order->value('remarks', ''), 'Bedingungen' => (string)$order->value('terms', ''),
            ]),
        ]);
        if ($deliveries !== []) {
            $blocks[] = Block::section('Lieferungen', [Block::items(\array_map(fn (array $d): array => $this->delivery($d, $lines), \array_values($deliveries)))]);
        }
        $claim = $this->claimBlock($order);
        if ($claim !== null) {
            $blocks[] = $claim;
        }
        $blocks[] = Block::section('Rechnungen und Zahlungen', [$this->invoiceTable($c, $invoices)], '', $c->may($order->partyId('seller'), 'trade.invoice.open') && $this->wisim->invoices()->draft($c->state, $order) !== [] && \in_array($order->status, ['confirmed', 'in_delivery', 'claimed', 'completed'], true)
            ? [new Button('Rechnung stellen', 'wirtschaft/rechnungen/neu', ['bestellung' => $order->id], '', $invoices === [])] : []);
        $levies = \array_filter($this->wisim->customs()->levies($c->state, ['case' => $order->id]), fn (array $l): bool => $this->can($c, $l['payer_id'], 'bank.view') || $this->canState($c, 'wisim.customs'));
        if ($levies !== []) {
            $blocks[] = Block::section('Zoll und Abgaben', [Block::table(['kind' => 'Abgabe', 'payer' => 'Pflichtiger', 'amount:num' => 'Betrag', 'status:clear' => 'Stand'], \array_map(fn (array $l): array => [
                'kind' => Duties::KINDS[$l['kind']] . ', ' . self::quantity($l['rate']) . ' %', 'payer' => $this->name($l['payer_id']), 'amount' => $this->money($c, $l['asset'], $l['amount']), 'status' => Inline::badge(...Duties::STATUS[$l['status']]),
            ], \array_values($levies)))]);
        }

        return new View($order->title, \array_values($blocks), 'Bestellung vom ' . $c->date($order->openedAt) . '. Verwaltet von: ' . $c->stateName($order->hostId) . '.', [new Button('Akte mit Verlauf', 'vorgaenge/' . $order->id, [], 'folder-open')], ['wirtschaft/bestellungen' => 'Bestellungen'], self::status($order));
    }

    /** @param array<string, mixed> $line */
    private function remarks(Context $c, array $line): string
    {
        $parts = [$this->wisim->goods()->categoryTitle($c->state, $line['item']['category'] ?? 'other')];
        foreach (['transit' => 'unterwegs', 'missing' => 'fehlten beim Eingang', 'replace' => 'als Ersatz zugesagt', 'refunded' => 'erstattet'] as $key => $text) {
            if ($line[$key] !== '0') {
                $parts[] = self::quantity($line[$key]) . ' ' . $text;
            }
        }

        return \implode(', ', $parts);
    }

    /** Warum eine Bestellung an die Automatik liegen bleibt. */
    private function waiting(Context $c, CaseFile $order): string
    {
        $policy = $order->party('seller')['state'] === $c->state->id ? $this->wisim->companies()->activePolicy($c->state, $order->partyId('seller')) : null;
        if ($order->status !== 'submitted' || $policy === null || !$policy['acceptOrders']) {
            return '';
        }
        $obstacle = $this->wisim->automation()->obstacle($c->state, $order, $policy);

        return $obstacle === null ? '' : "Die Automatik hat diese Bestellung nicht selbst angenommen. {$obstacle}";
    }

    /**
     * Die Kette von der Bestellung bis zur Zahlung.
     *
     * @param array<int, array<string, mixed>> $lines
     * @param list<CaseFile> $invoices
     * @return list<array<string, mixed>>
     */
    private function chain(Context $c, CaseFile $order, array $lines, array $invoices): array
    {
        $at = [];
        foreach ($this->node->cases()->eachEntry($c->state, $order->id) as $entry) {
            $at[$entry['action']] = (int)$entry['at'];
        }
        $step = static fn (string $title, string $text, string $tone, ?int $time = null): array => ['title' => $title, 'text' => $text, 'tone' => $tone, 'meta' => $time === null ? [] : [Inline::time($time)]];
        $chain = [$step('Bestellung', $order->headSeq === 0 ? 'Wird übermittelt.' : 'Beim Verkäufer eingegangen.', $order->headSeq === 0 ? 'neutral' : 'success', $order->openedAt)];
        if (\in_array($order->status, ['refused', 'cancelled'], true)) {
            $chain[] = $step($order->statusTitle(), (string)$order->value('reason', ''), 'danger', $order->updatedAt);

            return $chain;
        }
        $confirmed = $at['confirm'] ?? $at['accept'] ?? null;
        $chain[] = $confirmed !== null ? $step('Bestätigung', isset($at['accept']) ? 'Der Käufer hat das Angebot angenommen.' : 'Der Verkäufer hat bestätigt.', 'success', $confirmed)
            : ($order->status === 'quoted' ? $step('Bestätigung', 'Der Käufer prüft das Angebot.', 'warning', $at['quote'] ?? null) : $step('Bestätigung', 'Der Verkäufer muss antworten.', 'warning'));
        $active = \array_values(\array_filter($invoices, static fn (CaseFile $i): bool => $i->status !== 'cancelled'));
        $paid = \array_filter($active, static fn (CaseFile $i): bool => $i->status === 'paid');
        $chain[] = $active === [] ? $step('Rechnung', 'Noch keine Rechnung.', 'neutral') : $step('Rechnung', \implode(', ', \array_map(fn (CaseFile $i): string => "{$i->value('number')} über {$this->sum($c, $i->value('total'))}", $active)), 'success', $active[0]->openedAt);
        $chain[] = $active === [] ? $step('Zahlung', 'Folgt nach der Rechnung.', 'neutral') : $step('Zahlung', \count($paid) === \count($active) ? 'Vollständig bezahlt.' : \implode(', ', \array_map(static fn (CaseFile $i): string => "{$i->value('number')}: {$i->statusTitle()}", $active)), \count($paid) === \count($active) ? 'success' : 'warning', \count($paid) === \count($active) ? \end($active)->updatedAt : null);
        $open = \array_filter($lines, static fn (array $l): bool => $l['open'] !== '0');
        $shipped = \array_filter($lines, static fn (array $l): bool => $l['shipped'] !== '0');
        $transit = \array_filter($lines, static fn (array $l): bool => $l['transit'] !== '0');
        $chain[] = $shipped === [] ? $step('Versand', $order->value('deliveryDate') === null ? 'Noch nichts versandt.' : 'Geplant für den ' . self::german($order->value('deliveryDate')) . '.', 'neutral') : $step('Versand', $open === [] ? 'Alles versandt.' : 'Ein Teil ist versandt.', $open === [] ? 'success' : 'warning', $at['ship'] ?? null);
        $chain[] = $shipped === [] ? $step('Eingang', 'Folgt nach dem Versand.', 'neutral') : ($transit !== [] ? $step('Eingang', 'Der Käufer muss den Eingang bestätigen.', 'warning') : $step('Eingang', $open === [] ? 'Alles eingegangen.' : 'Bisherige Lieferungen sind eingegangen.', $open === [] ? 'success' : 'warning', $at['receive'] ?? null));
        if ($order->status === 'completed') {
            $chain[] = $step('Abschluss', 'Die Bestellung ist abgeschlossen.', 'success', $at['complete'] ?? null);
        }

        return $chain;
    }

    private static function german(string $day): string
    {
        return \MuLink\WiSim\Statistics::german($day);
    }

    /** @param array<string, mixed> $d @param array<int, array<string, mixed>> $lines @return array<string, mixed> */
    private function delivery(array $d, array $lines): array
    {
        $list = static function (array $quantities) use ($lines): string {
            $parts = [];
            foreach ($quantities as $position => $quantity) {
                $parts[] = self::quantity($quantity, $lines[$position]['item']['unit'] ?? '') . ' ' . ($lines[$position]['item']['name'] ?? '');
            }

            return \implode(', ', $parts);
        };
        $differs = $d['received'] !== null && \array_filter($d['shipped'], static fn (string $q, int $p): bool => !Num::of($q)->isEqualTo(Num::of($d['received'][$p] ?? '0')), \ARRAY_FILTER_USE_BOTH) !== [];
        $text = "Versandt: {$list($d['shipped'])}.";
        if ($d['received'] !== null) {
            $text .= $differs ? " Eingegangen: {$list($d['received'])}." : ' Vollständig eingegangen.';
        }
        foreach (['carrier' => 'Transport', 'shippingNote' => 'Hinweis'] as $field => $title) {
            $text .= isset($d['data'][$field]) ? " {$title}: {$d['data'][$field]}." : '';
        }

        return [
            'title' => 'Lieferschein ' . $d['note'], 'text' => $text . (isset($d['receipt']['receiptNote']) ? " Abweichung: {$d['receipt']['receiptNote']}" : ''),
            'meta' => [Inline::badge($d['received'] === null ? 'Unterwegs' : ($differs ? 'Mit Abweichung' : 'Eingegangen'), $d['received'] === null ? 'info' : ($differs ? 'warning' : 'success')), Inline::time($d['at'])],
        ];
    }

    private function claimBlock(CaseFile $order): ?Block
    {
        if ($order->value('claimReason') === null) {
            return null;
        }
        $titles = ['replacement' => 'Ersatz wird geliefert', 'refund' => 'Geld wird erstattet', 'rejected' => 'Reklamation abgelehnt'];
        $claimed = \implode(', ', \array_map(static fn (array $r): string => self::quantity($r['quantity'], $order->value('items')[$r['position'] - 1]['unit'] ?? '') . ' ' . ($order->value('items')[$r['position'] - 1]['name'] ?? ''), $order->value('claimed', [])));

        return Block::section('Reklamation', [Block::facts(['Mangel' => (string)$order->value('claimReason'), 'Betroffen' => $claimed, 'Entscheidung' => $titles[$order->value('resolution', '')] ?? 'steht noch aus', 'Erläuterung' => (string)$order->value('resolutionNote', '')])]);
    }

    /** @param list<CaseFile> $invoices */
    private function invoiceTable(Context $c, array $invoices): Block
    {
        return Block::table(['number' => 'Rechnung', 'total:num' => 'Betrag', 'due' => 'Zahlbar bis', 'status:clear' => 'Stand', 'payment' => 'Überweisung'], \array_map(function (CaseFile $i) use ($c): array {
            $payment = $this->node->cases()->list($c->state, ['type' => 'payment.transfer', 'related' => $i->id], 1)[0] ?? null;

            return [
                '_route' => 'wirtschaft/rechnungen/' . $i->id, 'number' => (string)$i->value('number'), 'total' => $this->sum($c, $i->value('total')), 'due' => $i->value('dueDate') === null ? '' : Inline::time($i->value('dueDate'), true), 'status' => self::status($i),
                'payment' => $payment === null ? '' : self::status($payment),
            ];
        }, $invoices), 'Noch keine Rechnung.');
    }

    // Schritte

    /**
     * @param array<string, string> $actions
     * @param array<int, array<string, mixed>> $lines
     * @param array<string, array<string, mixed>> $deliveries
     * @return list<Block>
     */
    private function forms(Context $c, CaseFile $order, string $route, array $actions, array $lines, array $deliveries): array
    {
        if ($actions === []) {
            return [];
        }
        $seq = Field::hidden('seq', (string)$order->headSeq);
        $reason = fn (string $form): Field => Field::textarea('reason', 'Begründung', $c->old('reason', '', $form), ['required' => true, 'max' => 5000, 'rows' => 3]);
        $blocks = [];
        $more = [];
        if (isset($actions['confirm'])) {
            if ($order->value('netTotal') !== null) {
                $blocks[] = Block::section('Bestellung bestätigen', [Block::form($route, [$seq, Field::make('date', 'deliveryDate', 'Voraussichtliche Lieferung', $c->old('deliveryDate', '', 'confirm')), Field::textarea('terms', 'Bedingungen', $c->old('terms', '', 'confirm'), ['max' => 5000, 'rows' => 3])], 'Bestellung bestätigen', ['id' => 'confirm'])], 'Damit gelten Mengen und Preise als vereinbart.');
            }
            $quote = $this->quoteForm($c, $order, $route, $seq);
            $blocks[] = $order->value('netTotal') === null ? Block::section('Angebot machen', [$quote], 'Der Käufer fragt nach Preisen.') : Block::details('Anderes Angebot machen', [$quote], $c->form() === 'quote');
        } elseif (isset($actions['quote'])) {
            $more[] = Block::details('Angebot ändern', [$this->quoteForm($c, $order, $route, $seq)], $c->form() === 'quote');
        }
        if (isset($actions['accept'])) {
            $blocks[] = Block::section('Angebot annehmen', [Block::form($route, [$seq], 'Angebot über ' . $this->sum($c, $order->value('netTotal')) . ' annehmen', ['id' => 'accept'])], 'Damit gelten die Mengen und Preise unter „Positionen“ als vereinbart.');
        }
        if (isset($actions['ship']) && \array_filter($lines, static fn (array $l): bool => $l['open'] !== '0') !== []) {
            $blocks[] = Block::section('Ware versenden', [$this->shipForm($c, $order, $route, $seq, $lines)], $order->value('partialDelivery', true) ? '' : 'Der Käufer möchte alles in einer Lieferung.');
        }
        if (isset($actions['receive'])) {
            foreach ($deliveries as $delivery) {
                if ($delivery['received'] === null) {
                    $blocks[] = $this->receiveForm($c, $route, $delivery, $lines);
                }
            }
        }
        if (isset($actions['resolve'])) {
            $blocks[] = Block::section('Reklamation beantworten', [Block::form($route, [$seq, Field::radio('resolution', 'Entscheidung', ['replacement' => 'Ersatz wird geliefert', 'refund' => 'Geld wird erstattet', 'rejected' => 'Reklamation abgelehnt'], $c->old('resolution', '', 'resolve'), ['required' => true]), Field::textarea('resolutionNote', 'Erläuterung', $c->old('resolutionNote', '', 'resolve'), ['max' => 5000, 'rows' => 3])], 'Antwort senden', ['id' => 'resolve'])]);
        }
        if (isset($actions['complete']) && \array_filter($lines, static fn (array $l): bool => $l['shipped'] !== '0') !== []) {
            $open = \array_filter($lines, static fn (array $l): bool => $l['open'] !== '0') !== [];
            $blocks[] = Block::section('Bestellung abschließen', [Block::form($route, [$seq], 'Bestellung abschließen', ['id' => 'complete', 'style' => '', 'confirm' => $open ? 'Es ist noch Ware offen. Trotzdem abschließen?' : null])], $open ? 'Noch offene Mengen verfallen.' : 'Tust du nichts, schließt sich die Bestellung drei Tage nach dem letzten Eingang von selbst.');
        }
        if (isset($actions['claim']) && \array_filter($lines, static fn (array $l): bool => $l['received'] !== '0') !== []) {
            $more[] = Block::details('Ware reklamieren', [$this->claimForm($c, $order, $route, $seq, $lines)], $c->form() === 'claim');
        }
        if (isset($actions['refuse'])) {
            $more[] = Block::details('Bestellung ablehnen', [Block::form($route, [$seq, $reason('refuse')], 'Ablehnen', ['id' => 'refuse', 'style' => 'danger'])], $c->form() === 'refuse');
        }
        if (isset($actions['cancel'])) {
            $more[] = Block::details('Bestellung stornieren', [Block::form($route, [$seq, $reason('cancel')], 'Stornieren', ['id' => 'cancel', 'style' => 'danger'])], $c->form() === 'cancel');
        }

        return [...$blocks, ...$more];
    }

    private function quoteForm(Context $c, CaseFile $order, string $route, Field $seq): Block
    {
        $fields = [$seq];
        $asset = $order->value('netTotal') !== null ? Money::asset($order->value('netTotal')) : $this->wisim->currencies()->main($c->state);
        foreach ($order->value('items') as $i => $item) {
            $fields[] = Block::fieldset(($i + 1) . '. ' . $item['name'], [
                self::numberField($c, "q{$i}", "Menge in " . Unit::many($item['unit']), $item['quantity'], ['required' => true], 'quote'),
                self::moneyField($c, "p{$i}", "Preis je {$item['unit']}, netto", $item['unitPrice'] ?? ($asset === '' ? null : ['amount' => ''] + Money::of($asset, '0')), ['required' => true], 'quote'),
            ]);
        }

        return Block::form($route, [...$fields, Field::make('date', 'validUntil', 'Angebot gültig bis', $c->old('validUntil', '', 'quote')), Field::make('date', 'deliveryDate', 'Voraussichtliche Lieferung', $c->old('deliveryDate', '', 'quote')), Field::textarea('terms', 'Bedingungen', $c->old('terms', '', 'quote'), ['max' => 5000, 'rows' => 3])], 'Angebot senden', ['id' => 'quote', 'style' => $order->value('netTotal') === null ? 'primary' : '']);
    }

    /** @param array<int, array<string, mixed>> $lines */
    private function shipForm(Context $c, CaseFile $order, string $route, Field $seq, array $lines): Block
    {
        $fields = [$seq];
        $stock = $this->wisim->depth()->has($c->state, 'stock');
        foreach ($lines as $position => $line) {
            if ($line['open'] === '0') {
                continue;
            }
            $ready = $line['open'];
            $help = 'Offen: ' . self::quantity($line['open'], $line['item']['unit']) . '.';
            if ($stock && ($line['item']['service'] ?? false) !== true) {
                $good = $this->wisim->trade()->good($c->state, $order, $position);
                $level = $this->wisim->stock()->level($c->state, $order->partyId('seller'), $good);
                $have = Num::of($level['available'])->plus(Num::of($this->wisim->stock()->reserved($c->state, $order->id, $order->partyId('seller'), $good)));
                $ready = Num::plain(Num::min(Num::of($ready), Num::max($have, Num::of('0'))));
                $help .= ' Im Lager verfügbar: ' . self::quantity(Num::plain($have)) . '.';
            }
            $fields[] = self::numberField($c, "q{$position}", "{$line['item']['name']}, Menge in " . Unit::many($line['item']['unit']), $ready, ['help' => $help], 'ship');
        }

        return Block::form($route, [
            ...$fields, Field::text('carrier', 'Transport', $c->old('carrier', '', 'ship'), ['max' => 120, 'placeholder' => 'Schiff, Spedition, Abholung']), Field::make('date', 'expectedArrival', 'Voraussichtliche Ankunft', $c->old('expectedArrival', '', 'ship')),
            Field::text('deliveryNote', 'Nummer des Lieferscheins', $c->old('deliveryNote', '', 'ship'), ['max' => 60, 'help' => 'Lass das Feld leer, dann vergibt das System eine Nummer.']), Field::textarea('shippingNote', 'Hinweise zur Lieferung', $c->old('shippingNote', '', 'ship'), ['max' => 5000, 'rows' => 3]),
        ], 'Versand melden', ['id' => 'ship']);
    }

    /** @param array<string, mixed> $delivery @param array<int, array<string, mixed>> $lines */
    private function receiveForm(Context $c, string $route, array $delivery, array $lines): Block
    {
        $form = 'receive-' . $delivery['note'];
        $fields = [Field::hidden('deliveryNote', $delivery['note'])];
        foreach ($delivery['shipped'] as $position => $quantity) {
            $unit = $lines[$position]['item']['unit'] ?? '';
            $fields[] = self::numberField($c, "q{$position}", ($lines[$position]['item']['name'] ?? "Position {$position}") . ", eingegangen in {$unit}", $quantity, ['required' => true, 'help' => 'Laut Lieferschein: ' . self::quantity($quantity, $unit) . '.'], $form);
        }

        return Block::section('Eingang bestätigen: Lieferschein ' . $delivery['note'], [Block::form($route, [...$fields, Field::textarea('receiptNote', 'Abweichungen', $c->old('receiptNote', '', $form), ['max' => 5000, 'rows' => 2])], 'Eingang bestätigen', ['id' => $form])], 'Kam weniger an, trägst du die tatsächliche Menge ein. Der Verkäufer kann den Rest nachliefern.');
    }

    /** @param array<int, array<string, mixed>> $lines */
    private function claimForm(Context $c, CaseFile $order, string $route, Field $seq, array $lines): Block
    {
        $fields = [$seq, Field::textarea('claimReason', 'Was ist nicht in Ordnung?', $c->old('claimReason', '', 'claim'), ['required' => true, 'max' => 5000, 'rows' => 3])];
        foreach ($lines as $position => $line) {
            if ($line['received'] !== '0') {
                $fields[] = self::numberField($c, "q{$position}", "{$line['item']['name']}, mangelhaft in " . Unit::many($line['item']['unit']), '', ['help' => 'Eingegangen: ' . self::quantity($line['received']) . '.'], 'claim');
            }
        }

        return Block::form($route, [...$fields, Field::file('claimFiles', 'Belege', ['multiple' => true])], 'Reklamation senden', ['id' => 'claim', 'style' => 'danger']);
    }

    private function change(Context $c, CaseFile $order, string $route): Response
    {
        $form = \explode('-', $c->form(), 2)[0];
        $quantities = static function (string $key, bool $zero = false) use ($c, $order): array {
            $rows = [];
            foreach (\array_keys($order->value('items', [])) as $i) {
                $value = self::decimal($c, 'q' . ($i + 1), 'Menge', false);
                if ($value !== '' && ($zero || Num::of($value)->isPositive())) {
                    $rows[] = ['position' => $i + 1, 'quantity' => Num::plain($value)];
                }
            }
            if ($rows === [] && $key !== '') {
                throw new UserError('Bitte gib mindestens eine Menge an.', $key);
            }

            return $rows;
        };
        $texts = static fn (string ...$names): array => \array_filter(\array_combine($names, \array_map($c->post(...), $names)), static fn (string $v): bool => $v !== '');
        [$data, $message] = match ($form) {
            'confirm' => [$texts('deliveryDate', 'terms'), 'Die Bestellung ist bestätigt.'],
            'quote' => [['items' => $this->quoted($c, $order)] + $texts('validUntil', 'deliveryDate', 'terms'), 'Das Angebot ist beim Käufer.'],
            'accept' => [[], 'Das Angebot ist angenommen.'],
            'refuse' => [$texts('reason'), 'Die Bestellung ist abgelehnt.'],
            'cancel' => [$texts('reason'), 'Die Bestellung ist storniert.'],
            'ship' => [['shipped' => $quantities('shipped')] + $texts('deliveryNote', 'carrier', 'expectedArrival', 'shippingNote'), 'Der Versand ist gemeldet.'],
            'receive' => [['received' => $quantities('received', true)] + $texts('deliveryNote', 'receiptNote'), 'Der Eingang ist bestätigt.'],
            'claim' => [['claimed' => $quantities('')] + $texts('claimReason') + ['claimFiles' => $this->node->blobs()->fromUploads($c->request->files, 'claimFiles')], 'Die Reklamation ist beim Verkäufer.'],
            'resolve' => [$texts('resolution', 'resolutionNote'), 'Die Antwort ist gesendet.'],
            'complete' => [[], 'Die Bestellung ist abgeschlossen.'],
            default => throw UserError::notFound('Diese Aktion'),
        };

        return $this->done($c, $route, $this->act($c, $order, $form, $data), $message);
    }

    /** @return list<array<string, mixed>> */
    private function quoted(Context $c, CaseFile $order): array
    {
        $items = [];
        foreach ($order->value('items') as $i => $item) {
            [$price, $asset] = self::moneyInput($c, "p{$i}", "Preis: {$item['name']}");
            $items[] = ['quantity' => Num::plain(self::decimal($c, "q{$i}", "Menge: {$item['name']}")), 'unitPrice' => Money::of($asset, $price)] + $item;
        }

        return $items;
    }
}
