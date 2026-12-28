<?php

declare(strict_types=1);

namespace MuLink\Boerse;

use MuLink\Apps\Paging;
use MuLink\Apps\Route;
use MuLink\Apps\Shape;
use MuLink\Bank\Account;
use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\Clock;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;

/**
 * Pfade unter `boerse/…` für eigene Anwendungen, etwa einen Händler.
 */
final class Api
{
    public function __construct(private readonly Node $node, private readonly Boerse $boerse)
    {
    }

    public function register(): void
    {
        $this->node->api()->extend($this->add(...));
    }

    private function add(\MuLink\Apps\Api $api): void
    {
        $money = Shape::object(['amount!' => Shape::decimal(), 'currency!' => Shape::text(), 'issuer!' => Shape::text()], 'Geldbetrag');
        $order = [
            'id!' => Shape::text(), 'security!' => Shape::text('Kennung des Wertpapiers'), 'client!' => Shape::text('Kennung des Auftraggebers'), 'side!' => Shape::choice(['buy', 'sell'], 'buy = kaufen, sell = verkaufen'), 'kind!' => Shape::choice(['market', 'limit'], 'market = zum Marktpreis, limit = mit Grenzpreis'), 'price!' => Shape::nullable($money), 'quantity!' => Shape::integer(),
            'filled!' => Shape::integer('Davon ausgeführt'), 'status!' => Shape::text(), 'reason!' => Shape::nullable(Shape::text()), 'account!' => Shape::text(), 'depot!' => Shape::text('Depotnummer'), 'placedAt!' => Shape::time(), 'validUntil!' => Shape::nullable(Shape::time()),
        ];
        $api->schema('BoerseOrder', Shape::object($order + ['executions' => Shape::list(Shape::object(['id!' => Shape::text(), 'quantity!' => Shape::integer(), 'price!' => $money, 'fee!' => $money, 'time!' => Shape::time()]), 'Nur beim einzelnen Auftrag')]));
        $scope = 'boerse.trade';
        $id = ['id' => 'Kennung des Auftrags'];
        $this->route($api, 'GET', 'boerse', fn (State $state): array => $this->overview($state), new Route(
            'Börse und Kurse',
            'Ob gerade gehandelt wird, die Gebühr und alle Wertpapiere mit ihren Kursen.',
            output: Shape::object(['exchange!' => Shape::ref('Entity'), 'open!' => Shape::flag('Wird gerade gehandelt?'), 'fee!' => ['description' => 'Gebühr'], 'securities!' => Shape::list(Shape::object(['id!' => Shape::text(), 'symbol!' => Shape::text('Kürzel'), 'name!' => Shape::text(), 'kind!' => Shape::text(), 'price' => $money]), 'Gehandelte Wertpapiere')]),
        ));
        $this->route($api, 'GET', 'boerse/securities/{id}', fn (State $state, Actor $actor, Request $request, array $path): array => $this->security($state, $path[1]), new Route(
            'Ein Wertpapier',
            'Kurs, Orderbuch, letzte Abschlüsse und Tageswerte.',
            output: Shape::object([
                'id!' => Shape::text(), 'symbol!' => Shape::text('Kürzel'), 'name!' => Shape::text(), 'kind!' => Shape::text(), 'status!' => Shape::text(), 'price!' => Shape::nullable($money), 'bids!' => Shape::list(Shape::object(['price!' => $money, 'quantity!' => ['description' => 'Stück']]), 'Kaufaufträge'),
                'asks!' => Shape::list(Shape::object(['price!' => $money, 'quantity!' => ['description' => 'Stück']]), 'Verkaufsaufträge'), 'trades!' => Shape::list(Shape::object([]), 'Abschlüsse'), 'days!' => Shape::list(Shape::object([]), 'Tageswerte'),
            ]),
            params: ['id' => 'Kennung oder Kürzel'],
        ));
        $this->route($api, 'GET', 'boerse/orders', $this->orders(...), new Route(
            'Aufträge',
            'Kauf- und Verkaufsaufträge der eigenen Teilnehmer.',
            ['open' => Shape::choice(['1', '0'], '1 = offene, 0 = erledigte')] + Paging::input(200, 1000),
            Shape::page('orders', Shape::ref('BoerseOrder')),
            $scope,
            example: ['open' => '1'],
        ));
        $this->route($api, 'GET', 'boerse/orders/{id}', fn (State $state, Actor $actor, Request $request, array $path): array => $this->order($state, $actor, $path[1]), new Route('Ein Auftrag', 'Stand eines Auftrags mit allen Ausführungen.', output: Shape::ref('BoerseOrder'), scope: $scope, params: $id));
        $this->route($api, 'GET', 'boerse/depots', fn (State $state, Actor $actor, Request $request): array => Paging::from($request, null, 1000)->cut('depots', $this->depots($state, $actor)), new Route(
            'Depots',
            'Depots der eigenen Teilnehmer mit ihren Beständen.',
            Paging::input(null, 1000),
            Shape::page('depots', Shape::object(['number!' => Shape::text(), 'holder!' => Shape::text(), 'positions!' => Shape::list(Shape::object(['security!' => Shape::text('Kennung des Wertpapiers'), 'symbol!' => Shape::text('Kürzel'), 'quantity!' => ['description' => 'Bestand'], 'available!' => ['description' => 'Davon verfügbar']]))])),
            $scope,
        ));
        $this->route($api, 'POST', 'boerse/orders', fn (State $state, Actor $actor, Request $request): array => $this->place($state, $actor, $request->json()), new Route(
            'Auftrag aufgeben',
            'Kauft oder verkauft Wertpapiere. Ohne Preis wird zum besten Kurs gehandelt.',
            [
                'security!' => Shape::text('Kennung oder Kürzel des Wertpapiers'), 'quantity!' => Shape::integer('Stückzahl', 1), 'side!' => Shape::choice(['buy', 'sell'], 'buy = kaufen, sell = verkaufen'), 'price' => ['type' => ['string', 'object'], 'description' => 'Grenzpreis je Stück, als Text wie "12.50" oder als Geldbetrag'],
                'client' => Shape::text('Auftraggeber: Kennung eines eigenen Teilnehmers, sonst der Teilnehmer der Anwendung'), 'depot' => Shape::text('Depotnummer, sonst das erste Depot'), 'account' => Shape::text('Konto für das Geld, sonst das Hauptkonto'), 'validUntil' => Shape::time('Gültig bis'),
                'id' => Shape::text('Eigene UUID, damit eine Wiederholung keinen zweiten Auftrag aufgibt'),
            ],
            Shape::ref('BoerseOrder'),
            $scope,
            'beim Auftraggeber',
            example: ['security' => 'BIER', 'quantity' => 10, 'side' => 'buy', 'price' => '12.50', 'id' => '2d9e4b7c-6a1f-4f38-8b5d-9c0a7e3f1b88'],
            final: true,
        ));
        $this->route($api, 'POST', 'boerse/orders/{id}/cancel', $this->cancel(...), new Route('Auftrag streichen', 'Streicht, was von einem Auftrag noch nicht ausgeführt ist.', output: Shape::ref('BoerseOrder'), scope: $scope, scopeNote: 'beim Auftraggeber', params: $id));
    }

    private function route(\MuLink\Apps\Api $api, string $method, string $path, callable $handler, Route $about): void
    {
        // Diese Pfade prüfen ihre Angaben selbst und übergehen manche falsche. Dabei bleibt es, damit alte Programme weiterlaufen.
        $about->isChecked = false;
        $api->route($method, $path, function (State $state, Actor $actor, Request $request, array $rest) use ($handler, $method): array {
            $this->requireActive($state);
            $run = static fn (): array => $handler($state, $actor, $request, $rest);

            return $method === 'GET' ? $this->boerse->wisim()->reading($run) : $run();
        }, $about);
    }

    /** @return array<string, mixed> */
    private function orders(State $state, Actor $actor, Request $request): array
    {
        $page = Paging::from($request, 200, 1000);
        $open = $request->query('open') === '' ? null : $request->query('open') === '1';

        return $page->cut('orders', $this->boerse->orders()->list($state, $this->clients($actor), $open, \min($page->offset, 10000) + $page->fetch()), fn (array $o): array => $this->view($state, $o));
    }

    /** @param list<string> $path @return array<string, mixed> */
    private function cancel(State $state, Actor $actor, Request $request, array $path): array
    {
        $this->order($state, $actor, $path[1]);
        $this->boerse->orders()->cancel($state, $actor, $path[1]);

        return $this->order($state, $actor, $path[1]);
    }

    private function requireActive(State $state): void
    {
        if (!$this->boerse->isEnabled($state) || $this->boerse->venue()->find($state) === null) {
            throw new ProtocolError('not_found', "{$state->name} führt keine Börse.");
        }
    }

    /** @return list<string> */
    private function clients(Actor $actor): array
    {
        return \array_map(static fn (Entity $e): string => $e->id, $this->node->authority()->principals($actor, 'boerse.trade'));
    }

    /** @return list<array<string, mixed>> */
    private function depots(State $state, Actor $actor): array
    {
        $depots = $this->boerse->depots()->of($state, $this->clients($actor));
        $holdings = $this->boerse->depots()->holdings($state, $depots);

        return \array_map(static fn (Account $a): array => ['number' => $a->number, 'holder' => $a->holderId, 'positions' => \array_map(static fn (array $h): array => [
            'security' => $h['security']['id'], 'symbol' => $h['security']['symbol'], 'quantity' => $h['amount'], 'available' => $h['available'],
        ], $holdings[$a->number])], $depots);
    }

    /** @return array<string, mixed> */
    private function overview(State $state): array
    {
        $venue = $this->boerse->venue()->get($state);

        return ['exchange' => $this->node->entities()->local($venue['entity_id'])->reference(), 'open' => $venue['status'] === 'open', 'fee' => $venue['fee'], 'securities' => $this->boerse->securities()->quotes($state)];
    }

    /** @return array<string, mixed> */
    private function security(State $state, string $id): array
    {
        $security = $this->boerse->securities()->lookup($state, $id) ?? throw new ProtocolError('not_found', 'Dieses Wertpapier gibt es nicht.');
        $money = fn (string $v): array => $this->boerse->venue()->money($state, $v);
        $orders = $this->boerse->orders();
        $level = static fn (array $l): array => ['price' => $money($l['price']), 'quantity' => $l['quantity']];

        return [
            'id' => $security['id'], 'symbol' => $security['symbol'], 'name' => $security['name'], 'kind' => $security['kind'], 'status' => $security['status'], 'price' => $security['last_price'] === null ? null : $money($security['last_price']),
            'outstanding' => $this->boerse->securities()->outstanding($state, $security),
            'bids' => \array_map($level, $orders->book($security['id'], 'buy', 20)), 'asks' => \array_map($level, $orders->book($security['id'], 'sell', 20)),
            'trades' => \array_map(fn (array $t): array => ['id' => $t['id'], 'price' => $money($t['price']), 'quantity' => (int)$t['quantity'], 'time' => $this->node->clock->iso((int)$t['at'])], $orders->trades($security['id'], 50)),
            'days' => \array_map(static fn (array $d): array => ['day' => $d['day'], 'open' => $d['opening'], 'high' => $d['highest'], 'low' => $d['lowest'], 'close' => $d['closing'], 'volume' => (int)$d['volume'], 'turnover' => $d['turnover']], $this->boerse->securities()->history($security['id'], 365)),
        ];
    }

    /** @return array<string, mixed> */
    private function order(State $state, Actor $actor, string $id): array
    {
        $order = $this->boerse->orders()->find($state, $id);
        if ($order === null || !\in_array($order['client_id'], $this->clients($actor), true)) {
            throw new ProtocolError('not_found', 'Diesen Auftrag gibt es nicht.');
        }

        return $this->view($state, $order) + ['executions' => \array_map(fn (array $t): array => [
            'id' => $t['id'], 'quantity' => (int)$t['quantity'], 'price' => $this->boerse->venue()->money($state, $t['price']), 'fee' => $this->boerse->venue()->money($state, $t['fee']), 'time' => $this->node->clock->iso((int)$t['at']),
        ], $this->boerse->orders()->fills($id))];
    }

    /** @param array<string, mixed> $o @return array<string, mixed> */
    private function view(State $state, array $o): array
    {
        return [
            'id' => $o['id'], 'security' => $o['security_id'], 'client' => $o['client_id'], 'side' => $o['side'], 'kind' => $o['kind'], 'price' => $o['price'] === null ? null : $this->boerse->venue()->money($state, $o['price']),
            'quantity' => (int)$o['quantity'], 'filled' => (int)$o['filled'], 'status' => $o['status'], 'reason' => $o['reason'], 'account' => $o['account'], 'depot' => $o['depot'], 'placedAt' => $this->node->clock->iso((int)$o['created_at']),
            'validUntil' => $o['valid_until'] === null ? null : $this->node->clock->iso((int)$o['valid_until']),
        ];
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    private function place(State $state, Actor $actor, array $body): array
    {
        $text = static function (string $key) use ($body): string {
            $value = $body[$key] ?? '';

            return \is_string($value) ? $value : throw new ProtocolError('invalid_data', "{$key} muss ein Text sein.", ['field' => $key]);
        };
        $client = $text('client') ?: (string)$actor->entity?->id;
        $security = $this->boerse->securities()->lookup($state, $text('security')) ?? throw new ProtocolError('invalid_data', 'Dieses Wertpapier gibt es nicht.', ['field' => 'security']);
        if (!\is_int($body['quantity'] ?? null)) {
            throw new ProtocolError('invalid_data', 'quantity muss eine ganze Zahl sein.', ['field' => 'quantity']);
        }
        $depot = $text('depot') ?: ($this->boerse->depots()->of($state, [$client])[0]->number ?? '');
        $account = $text('account') ?: (string)$this->boerse->wisim()->ledger()->primary($state, $client)?->number;
        $price = $body['price'] ?? '';
        $price = \is_array($price) ? $price['amount'] ?? null : $price;
        $given = $body['price'] ?? null;
        $trading = $this->boerse->venue()->money($state, '0');
        if (\is_array($given) && (($given['currency'] ?? $trading['currency']) !== $trading['currency'] || ($given['issuer'] ?? $trading['issuer']) !== $trading['issuer'])) {
            throw new ProtocolError('invalid_data', "Diese Börse handelt in {$trading['currency']}. Gib den Preis in dieser Währung an.", ['field' => 'price']);
        }
        if ($price !== '' && !\is_string($price)) {
            throw new ProtocolError('invalid_data', 'price muss ein Text wie "12.50" oder ein Geldbetrag sein.', ['field' => 'price']);
        }
        if ($price !== '' && \preg_match('/^\d{1,12}(\.\d{1,8})?$/D', $price) !== 1) {
            throw new ProtocolError('invalid_data', 'price muss eine Zahl wie 12.50 sein.', ['field' => 'price']);
        }
        // Eine falsche Kennung darf nicht still ersetzt werden, sonst wirkt eine Wiederholung doppelt.
        $id = $body['id'] ?? Codec::uuid();
        if (!Codec::isUuid($id)) {
            throw new ProtocolError('invalid_data', 'id muss eine UUID sein. Mit derselben Kennung entsteht kein zweiter Auftrag.', ['field' => 'id']);
        }
        $order = $this->boerse->orders()->place($state, $actor, [
            'id' => $id, 'security' => $security['id'], 'client' => $client, 'depot' => $depot, 'account' => $account, 'side' => $text('side'), 'kind' => $price === '' ? 'market' : 'limit',
            'price' => $price === '' ? null : $price, 'quantity' => $body['quantity'], 'until' => $text('validUntil') === '' ? null : Clock::parse($text('validUntil')),
        ]);

        return $this->order($state, $actor, $order['id']);
    }
}
