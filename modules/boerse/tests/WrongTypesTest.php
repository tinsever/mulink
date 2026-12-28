<?php

declare(strict_types=1);

namespace MuLink\Boerse\Tests;

use MuLink\Http\Request;
use MuLink\Identity\Actor;
use MuLink\Support\Codec;
use MuLink\Tests\Support\WrongTypes;
use MuLink\WiSim\Depth;
use MuLink\WiSim\Tests\Country;

require_once __DIR__ . '/BoerseCase.php';

/** Falsche Felder unter `wisim/…` und `boerse/…` ergeben eine Meldung mit 4xx, nie einen Absturz. */
final class WrongTypesTest extends BoerseCase
{
    use WrongTypes;

    /** @param array<string, mixed> $body @return array{int, array<string, mixed>} */
    private static function call(Country $c, string $token, string $path, array $body): array
    {
        $r = $c->node->endpoint()->handle($c->state, 'api', new Request('POST', '/', ['path' => $path], [], Codec::json($body === [] ? new \stdClass() : $body), ['authorization' => 'Bearer ' . $token, 'content-type' => 'application/json'], '192.0.2.7'));

        return [$r->status, (array)\json_decode($r->body, true)];
    }

    public function testEveryPathChecksItsFields(): void
    {
        $c = $this->market();
        $c->wisim->depth()->change($c->state, Depth::PRESETS['stock'][2]);
        [$clara, $account, $depot] = $this->trader($c, 'Clara', '1000');
        [$company, $security] = $this->listed($c, $clara);
        $other = $c->account($company);
        $token = $c->node->apps()->create($c->state, $clara, 'Bot', ['*'], [])['token'];
        $firm = $c->node->apps()->create($c->state, $company, 'Kasse', ['*'], [])['token'];
        // Die Lagerführung des Staates bucht Zugänge ohne Beleg.
        $c->node->authority()->appoint($c->state, $c->node->authority()->createPosition($c->state, $c->node->entities()->local($c->state->entityId()), 'Lager', ['*']), $clara, Actor::system());
        $money = ['amount' => '1.00', 'currency' => 'NAD', 'issuer' => $c->state->id];
        $calls = [
            'boerse/orders' => [$token, ['id' => 'NEU', 'security' => $security, 'client' => $clara->id, 'depot' => $depot->number, 'account' => $account->number, 'side' => 'buy', 'price' => $money, 'quantity' => 1, 'validUntil' => $c->node->clock->iso($c->node->clock->now() + 86400)]],
            'bank/transfers' => [$token, ['step' => 'NEU', 'from' => $account->number, 'to' => $other->number, 'amount' => $money, 'purpose' => 'x', 'bank' => '', 'payee' => $company->id, 'invoice' => '']],
            'wisim/goods' => [$firm, ['name' => 'Bier', 'unit' => 'Fass', 'category' => 'other', 'service' => false, 'description' => 'x']],
            'wisim/offers' => [$firm, ['seller' => $company->id, 'good' => 'WARE', 'price' => $money, 'available' => '5', 'minQuantity' => '1', 'description' => 'x', 'deliveryDays' => 3, 'export' => true, 'active' => true]],
            'wisim/stock' => [$token, ['step' => 'NEU', 'holder' => $clara->id, 'good' => 'WARE', 'quantity' => '5', 'text' => 'x']],
            'wisim/loans' => [$token, ['step' => 'NEU', 'customer' => $clara->id, 'bank' => $c->wisim->banks()->all($c->state)[0]['entity']->id, 'amount' => $money, 'installments' => 3, 'interval' => 'month', 'purpose' => 'x', 'collateral' => 'x', 'remarks' => 'x']],
        ];
        $good = '';
        $fill = static function (array $body) use (&$good): array {
            return \array_map(static fn (mixed $v): mixed => $v === 'NEU' ? Codec::uuid() : ($v === 'WARE' ? $good : $v), $body);
        };
        foreach ($calls as $path => [$key, $body]) {
            [$status, $data] = self::call($c, $key, $path, $fill($body));
            self::assertLessThan(300, $status, "Voraussetzung: {$path} klappt mit richtigen Angaben. " . Codec::json($data));
            $good = $path === 'wisim/goods' ? $data['id'] : $good;
        }
        $errors = [];
        $n = 0;
        foreach ($calls as $path => [$key, $body]) {
            foreach (self::wrongly($body, '', [null, true, 7, -1.5, 'x', '', [], ['a'], ['x' => ['y' => 'z']]]) as [$name, $v]) {
                $n++;
                $this->w->clock->advance(1);
                self::tolerates($errors, "{$path} {$name}", static function () use ($c, $key, $path, $v, $fill): void {
                    [$status, $data] = self::call($c, $key, $path, $fill($v));
                    if ($status >= 500 && $status !== 503) {
                        throw new \RuntimeException("HTTP {$status}: " . Codec::json($data));
                    }
                });
            }
        }
        \ksort($errors);
        self::assertSame([], $errors + $this->w->errors, "{$n} Varianten");
        foreach (['price' => 7, 'id' => 'x', 'quantity' => '1'] as $field => $value) {
            [$status, $data] = self::call($c, $token, 'boerse/orders', [$field => $value] + $fill($calls['boerse/orders'][1]));
            self::assertSame([422, 'invalid_data', $field], [$status, $data['error']['code'], $data['error']['details']['field'] ?? null], $field);
        }
        self::assertSame([], $c->wisim->ledger()->audit($c->state));
    }
}
