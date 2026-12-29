<?php

declare(strict_types=1);

namespace MuLink\Boerse\Pages;

use MuLink\Bank\Num;
use MuLink\Boerse\Distributions;
use MuLink\Boerse\Securities;
use MuLink\Http\Response;
use MuLink\Identity\Entity;
use MuLink\Modules\Extent;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page as View;
use MuLink\Ui\Ui;

/** Kurse und die Seite eines Wertpapiers mit Orderbuch und Auftrag. */
final class Market extends Page
{
    public function register(Ui $ui): void
    {
        $this->route($ui, 'boerse', $this->list(...), ['public' => true]);
        $this->route($ui, 'boerse/wertpapier/{id}', $this->show(...), ['public' => true]);
        $ui->nav('economy', 'boerse', 'Börse', 'boerse', [
            'module' => 'boerse', 'public' => true, 'icon' => 'arrow-trend-up', 'sort' => 95, 'in' => Extent::EVERY,
            'visible' => fn (Context $c): bool => $this->boerse->isEnabled($c->state) && ($this->boerse->venue()->find($c->state) !== null || $c->isGameMaster() || $this->boerse->abroad()->markets($c->state) !== []),
        ]);
        $ui->extend('entity', function (Context $c, Entity $entity): array {
            if (!$entity->isLocal || !$this->boerse->isEnabled($c->state) || $this->boerse->venue()->find($c->state) === null) {
                return [];
            }

            return $this->boerse->wisim()->reading(function () use ($c, $entity): array {
                $listed = \array_filter($this->boerse->securities()->ofIssuer($c->state, $entity->id), static fn (array $s): bool => $s['status'] === 'listed' || $s['status'] === 'suspended');

                return $listed === [] ? [] : [Block::section('An der Börse', [$this->table($c, \array_values($listed))])];
            });
        });
    }

    /** @param list<array<string, mixed>> $securities */
    private function table(Context $c, array $securities): Block
    {
        $days = $this->boerse->securities()->latest(\array_column($securities, 'id'));
        $today = $this->boerse->wisim()->depth()->day($this->node->clock->now());

        return Block::table(['name' => 'Wertpapier', 'kind:clear' => 'Art', 'price:num' => 'Letzter Kurs', 'change:num' => 'Veränderung', 'volume:num' => 'Umsatz heute'], \array_map(function (array $s) use ($c, $days, $today): array {
            $day = $days[$s['id']] ?? null;

            return [
                '_route' => 'boerse/wertpapier/' . $s['id'], 'name' => Inline::stack($s['name'], $s['symbol'] . ($s['status'] === 'suspended' ? ', ausgesetzt' : '')), 'kind' => Securities::KINDS[$s['kind']],
                'price' => $s['last_price'] === null ? 'Noch kein Handel' : $this->money($c, $s['last_price']), 'change' => self::change($day['change'] ?? null),
                'volume' => $day !== null && $day['day'] === $today ? self::count($day['volume']) . ' Stück' : '',
            ];
        }, $securities), 'Noch wird nichts gehandelt.');
    }

    private function list(Context $c): View
    {
        $venue = $this->boerse->venue()->find($c->state);
        if ($venue === null) {
            return new View('Börse', [
                $this->tabs($c, 'boerse'),
                Block::notice("{$c->state->name} hat noch keine Börse eingerichtet.", 'info', $c->isGameMaster() ? new Button('Börse einrichten', 'boerse/verwaltung') : null),
            ]);
        }
        $blocks = [$this->tabs($c, 'boerse')];
        if ($venue['status'] !== 'open') {
            $blocks[] = Block::notice('Die Börse ist zurzeit geschlossen. Bestände und offene Aufträge bleiben erhalten.', 'warning');
        } elseif (!$this->boerse->wisim()->depth()->has($c->state, 'accounts')) {
            $blocks[] = Block::notice('Der Staat führt zurzeit keine Konten. Solange ruht der Handel, alle Bestände bleiben erhalten.', 'warning');
        }
        $issues = $this->boerse->issues()->open($c->state);
        if ($issues !== []) {
            $blocks[] = Block::section('Neu zu zeichnen', [Block::table(['name' => 'Wertpapier', 'price:num' => 'Ausgabepreis', 'quantity:num' => 'Angebot', 'until' => 'Zeichnen bis'], \array_map(fn (array $i): array => [
                '_route' => 'boerse/wertpapier/' . $i['security_id'], 'name' => Inline::stack($i['name'], $i['symbol']), 'price' => $this->money($c, $i['price']), 'quantity' => self::count((int)$i['quantity']) . ' Stück', 'until' => Inline::time((int)$i['closes_at']),
            ], $issues))]);
        }
        $all = $this->boerse->securities()->all($c->state);
        foreach (Securities::KINDS as $kind => $title) {
            $rows = \array_values(\array_filter($all, static fn (array $s): bool => $s['kind'] === $kind));
            if ($rows !== [] || $kind === 'share') {
                $blocks[] = Block::section($kind === 'share' ? 'Aktien' : 'Anleihen', [$this->table($c, $rows)]);
            }
        }

        return new View('Börse', $blocks, $this->name($venue['entity_id']) . '. Gehandelt wird in ' . $this->currency($c) . (Num::of($venue['fee'])->isPositive() ? ', Gebühr ' . CaseForm::number($venue['fee']) . ' % vom Umsatz je Seite.' : ', ohne Gebühr.'));
    }

    private function show(Context $c): View|Response
    {
        $this->requireVenue($c);
        $security = $this->boerse->securities()->get($c->state, $c->param('id'));
        $internal = \in_array($security['status'], ['requested', 'refused'], true);
        if ($internal && !$this->manages($c) && !isset($this->issuers($c)[$security['issuer_id']])) {
            throw UserError::notFound('Das Wertpapier');
        }
        $route = 'boerse/wertpapier/' . $security['id'];
        if ($c->isPost('order')) {
            return $this->order($c, $security, $route);
        }
        if ($c->isPost('subscribe')) {
            return $this->subscribe($c, $security, $route);
        }
        $issue = $this->boerse->issues()->running($c->state, $security['id']);
        $history = $this->boerse->securities()->history($security['id']);
        $last = \end($history) ?: null;
        $blocks = [];
        if ($security['reason'] !== '' && $security['status'] !== 'listed') {
            $blocks[] = Block::notice($security['reason'], Securities::STATUS[$security['status']][1] === 'neutral' ? 'info' : Securities::STATUS[$security['status']][1]);
        }
        $outstanding = $this->boerse->securities()->outstanding($c->state, $security);
        $tiles = [['label' => 'Letzter Kurs', 'value' => $security['last_price'] === null ? 'Keiner' : $this->money($c, $security['last_price']), 'note' => $security['last_at'] === null ? '' : $c->date((int)$security['last_at'], true)]];
        if ($last !== null) {
            $tiles[] = ['label' => 'Spanne am ' . self::day($last['day']), 'value' => $this->price($c, $last['lowest']) . ' bis ' . $this->price($c, $last['highest']), 'note' => self::count((int)$last['volume']) . ' Stück gehandelt'];
        }
        if ($security['last_price'] !== null) {
            $tiles[] = ['label' => $security['kind'] === 'share' ? 'Börsenwert' : 'Umlauf', 'value' => $this->money($c, Num::plain(Num::of($security['last_price'])->multipliedBy($outstanding))), 'note' => self::count($outstanding) . ' Stück'];
        }
        $blocks[] = Block::tiles($tiles);
        if (\count($history) > 1) {
            $blocks[] = Block::chart(\array_map(static fn (array $d): array => ['x' => \substr($d['day'], 8, 2) . '.' . \substr($d['day'], 5, 2) . '.', 'y' => Num::float($d['closing'])], $history), ['type' => 'line', 'title' => 'Schlusskurse', 'unit' => $this->currency($c)]);
        }
        if ($issue !== null) {
            $blocks[] = $this->issueSection($c, $issue, $route);
        }
        if ($security['status'] === 'listed') {
            $blocks[] = $this->orderSection($c, $security, $route);
        }
        if (!$internal && $security['status'] !== 'ended') {
            $side = fn (string $side, string $title): Block => Block::section($title, [Block::table(['price:num' => 'Preis', 'quantity:num' => 'Stück'], \array_map(fn (array $l): array => [
                'price' => $this->price($c, $l['price']), 'quantity' => self::count($l['quantity']),
            ], $this->boerse->orders()->book($security['id'], $side)), $side === 'buy' ? 'Niemand will gerade kaufen.' : 'Niemand will gerade verkaufen.')]);
            $blocks[] = Block::columns([[$side('buy', 'Kaufgebote')], [$side('sell', 'Verkaufsangebote')]]);
        }
        $trades = $this->boerse->orders()->trades($security['id'], 10);
        if ($trades !== []) {
            $blocks[] = Block::section('Letzte Abschlüsse', [Block::table(['at' => 'Zeit', 'price:num' => 'Preis', 'quantity:num' => 'Stück'], \array_map(fn (array $t): array => ['at' => Inline::time((int)$t['at']), 'price' => $this->money($c, $t['price']), 'quantity' => self::count((int)$t['quantity'])], $trades))]);
        }
        $blocks[] = Block::section('Angaben', [
            Block::facts([
                'Herausgeber' => Inline::link($this->name($security['issuer_id']), 'adressbuch/' . $security['issuer_id']), 'Art' => Securities::KINDS[$security['kind']], 'Ausgegeben' => $outstanding === 0 ? 'Noch keine' : self::count($outstanding) . ' Stück',
                'Nennwert' => $security['nominal'] === null ? null : $this->money($c, $security['nominal']),
                'Zins' => $security['coupon'] === null ? null : CaseForm::number($security['coupon']) . ' % im Jahr, Zahlung ' . Securities::INTERVALS[(int)$security['coupon_months']],
                'Nächste Zinszahlung' => self::day($security['next_coupon']), 'Fällig am' => self::day($security['maturity']),
            ]),
            ...($security['description'] === '' ? [] : [Block::text($security['description'])]),
        ]);
        $payments = $this->boerse->distributions()->ofSecurity($c->state, $security['id']);
        if ($payments !== []) {
            $blocks[] = Block::section($security['kind'] === 'share' ? 'Dividenden' : 'Zinsen und Rückzahlung', [Block::table(['due' => 'Termin', 'kind:clear' => 'Art', 'per:num' => 'Je Stück', 'status:clear' => 'Stand'], \array_map(fn (array $d): array => [
                'due' => Inline::time((int)$d['due_at'], true), 'kind' => Distributions::KINDS[$d['kind']], 'per' => $this->money($c, $d['per_unit']), 'status' => Inline::badge(...Distributions::STATUS[$d['status']]),
            ], $payments))]);
        }

        return new View($security['name'], $blocks, '', [], ['boerse' => 'Börse'], Inline::badge($security['status'] === 'listed' ? (string)$security['symbol'] : Securities::STATUS[$security['status']][0], Securities::STATUS[$security['status']][1]));
    }

    /** @param array<string, mixed> $security */
    private function orderSection(Context $c, array $security, string $route): Block
    {
        if ($c->figure() === null) {
            return Block::section('Handeln', [Block::notice('Zum Handeln meldest du dich mit einer Figur an.')]);
        }
        $accounts = $this->cashOptions($c);
        if ($accounts === []) {
            return Block::section('Handeln', [$this->noAccount()]);
        }
        $owned = [];
        $depots = $this->boerse->depots()->of($c->state, \array_map(static fn (Entity $e): string => $e->id, $c->principals('boerse.trade')));
        $units = $this->boerse->wisim()->ledger()->many($c->state, $depots, Securities::asset($security['id']));
        foreach ($depots as $depot) {
            [$amount, $held, $free] = [(int)$units[$depot->number]['amount'], (int)$units[$depot->number]['held'], (int)$units[$depot->number]['available']];
            if ($amount !== 0) {
                $owned[] = $this->name($depot->holderId) . ': ' . self::count($free) . ' Stück frei' . ($held > 0 ? ', ' . self::count($held) . ' in Aufträgen' : '');
            }
        }

        return Block::section('Auftrag erteilen', [Block::form($route, [
            Field::radio('side', 'Richtung', ['buy' => 'Kaufen', 'sell' => 'Verkaufen'], $c->old('side', 'buy', 'order'), ['required' => true, 'help' => $owned === [] ? '' : 'Im Depot: ' . \implode('; ', $owned) . '.']),
            Field::text('quantity', 'Stückzahl', $c->old('quantity', '', 'order'), ['required' => true, 'inputmode' => 'numeric', 'max' => 13]),
            Field::text('price', 'Preisgrenze je Stück in ' . $this->currency($c), $c->old('price', $security['last_price'] === null ? '' : $this->price($c, $security['last_price']), 'order'), ['inputmode' => 'decimal', 'max' => 20, 'help' => 'Kaufen höchstens zu diesem Preis, verkaufen mindestens zu diesem Preis. Ohne Angabe wird sofort zum besten Preis gehandelt, der Rest verfällt.']),
            Field::make('date', 'until', 'Gültig bis', $c->old('until', '', 'order'), ['help' => 'Ohne Angabe gilt der Auftrag, bis du ihn streichst.']),
            Field::select('account', 'Konto', $accounts, $c->old('account', '', 'order'), ['required' => true]),
        ], 'Auftrag erteilen', ['id' => 'order'])], 'Der Auftrag muss gedeckt sein. Das Geld oder die Stücke werden bis zur Ausführung vorgemerkt.');
    }

    /** @param array<string, mixed> $security */
    private function order(Context $c, array $security, string $route): Response
    {
        $account = $this->pickedAccount($c, $this->cashOptions($c));
        $side = $c->post('side');
        $quantity = self::whole($c, 'quantity', 'Stückzahl');
        $depot = $this->depotFor($c, $account->holderId, $side === 'sell' ? $security['id'] : null, $quantity);
        $order = $this->boerse->orders()->place($c->state, $c->actor(), [
            'id' => $c->stepId(), 'security' => $security['id'], 'client' => $account->holderId, 'depot' => $depot, 'account' => $account->number, 'side' => $side, 'kind' => $c->post('price') === '' ? 'market' : 'limit',
            'price' => $c->post('price') === '' ? null : CaseForm::decimal($c->post('price'), 'Preisgrenze', 'price'), 'quantity' => $quantity, 'until' => $this->endOfDay($c, 'until'),
        ]);
        $done = self::count((int)$order['filled']);

        return match (true) {
            $order['status'] === 'filled' => $c->redirect($route, "Ausgeführt: {$done} Stück."),
            $order['status'] === 'open' => $c->redirect($route, (int)$order['filled'] === 0 ? 'Der Auftrag steht im Orderbuch.' : "Sofort ausgeführt: {$done} Stück. Der Rest steht im Orderbuch."),
            default => $c->redirect($route, "Ausgeführt: {$done} Stück. {$order['reason']}", [], (int)$order['filled'] === 0 ? 'warning' : 'info'),
        };
    }

    /** Beim Verkauf das Depot, in dem genug Stücke liegen, sonst das erste. Fehlt eines, wird es eröffnet. */
    private function depotFor(Context $c, string $holder, ?string $sell = null, int $quantity = 0): string
    {
        $depots = $this->boerse->depots()->of($c->state, [$holder]);
        if ($sell !== null) {
            foreach ($depots as $depot) {
                if ((int)$this->boerse->wisim()->ledger()->balance($c->state, $depot->number, Securities::asset($sell))['available'] >= $quantity) {
                    return $depot->number;
                }
            }
        }

        return ($depots[0] ?? $this->boerse->depots()->open($c->state, $this->node->entities()->local($holder)))->number;
    }

    /** @param array<string, mixed> $issue */
    private function issueSection(Context $c, array $issue, string $route): Block
    {
        $blocks = [Block::facts([
            'Ausgabepreis' => $this->money($c, $issue['price']), 'Angebot' => self::count((int)$issue['quantity']) . ' Stück', 'Mindestens' => (int)$issue['minimum'] === 0 ? null : self::count((int)$issue['minimum']) . ' Stück, sonst fällt die Emission aus',
            'Zeichnen bis' => Inline::time((int)$issue['closes_at']),
        ])];
        $accounts = $c->figure() === null ? [] : $this->cashOptions($c);
        if ($accounts !== []) {
            $blocks[] = Block::form($route, [
                Field::text('units', 'Stückzahl', $c->old('units', '', 'subscribe'), ['required' => true, 'inputmode' => 'numeric', 'max' => 13]),
                Field::select('payFrom', 'Konto', $accounts, $c->old('payFrom', '', 'subscribe'), ['required' => true]),
            ], 'Zeichnen', ['id' => 'subscribe']);
        } elseif ($c->figure() !== null) {
            $blocks[] = $this->noAccount();
        }

        return Block::section('Emission', $blocks, 'Hier werden neue Stücke verkauft. Zeichnen heißt: Du bestellst zum festen Preis. Wollen alle zusammen mehr als angeboten, bekommt jeder den gleichen Anteil seiner Zeichnung.');
    }

    /** @param array<string, mixed> $security */
    private function subscribe(Context $c, array $security, string $route): Response
    {
        $issue = $this->boerse->issues()->running($c->state, $security['id']) ?? throw new UserError('Die Zeichnungsfrist ist vorbei.');
        $account = $this->pickedAccount($c, $this->cashOptions($c), 'payFrom');
        try {
            $this->boerse->issues()->subscribe($c->state, $c->actor(), $issue['id'], ['id' => $c->stepId(), 'client' => $account->holderId, 'depot' => $this->depotFor($c, $account->holderId), 'account' => $account->number, 'quantity' => self::whole($c, 'units', 'Stückzahl')]);
        } catch (\MuLink\Support\ProtocolError $e) {
            throw new UserError($e->getMessage(), 'units');
        }

        return $c->redirect($route, 'Gezeichnet. Das Geld ist vorgemerkt, abgebucht wird bei der Zuteilung.');
    }
}
