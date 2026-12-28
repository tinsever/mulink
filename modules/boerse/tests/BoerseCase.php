<?php

declare(strict_types=1);

namespace MuLink\Boerse\Tests;

use MuLink\Bank\Account;
use MuLink\Boerse\Boerse;
use MuLink\Boerse\Securities;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Support\Codec;
use MuLink\Tests\Support\World;
use MuLink\WiSim\Tests\Country;
use MuLink\WiSim\Tests\EconomyCase;

require_once __DIR__ . '/../../wisim/tests/EconomyCase.php';

/** Gemeinsamer Aufbau: Staat mit Börse, Händlern und zugelassener Aktie. */
abstract class BoerseCase extends EconomyCase
{
    protected function setUp(): void
    {
        $modules = \dirname(__DIR__, 2);
        $this->w = new World([$modules . '/bank', $modules . '/wisim', $modules . '/boerse']);
    }

    protected static function boerse(Country $c): Boerse
    {
        $module = $c->node->modules()->find('boerse');
        self::assertInstanceOf(Boerse::class, $module, \implode(', ', $c->node->modules()->errors));

        return $module;
    }

    /** Staat mit eröffneter Börse. */
    protected function market(string $fee = '0', string $name = 'Navaria', string $code = 'NAD'): Country
    {
        $c = $this->country($name, 'accounts', $code);
        $c->node->modules()->setActive($c->state, 'boerse', true);
        $venue = $c->node->entities()->create($c->state, 'institution', "Börse {$name}");
        self::boerse($c)->venue()->open($c->state, $venue, $c->asset());
        self::boerse($c)->venue()->configure($c->state, $fee, $fee === '0' ? '' : $c->account($venue)->number, false, true);

        return $c;
    }

    /** @return array{Entity, Account, Account} Figur, Girokonto, Depot */
    protected function trader(Country $c, string $name, string $money = '0'): array
    {
        $figure = $c->figure($name);

        return [$figure, $c->account($figure, $money), self::boerse($c)->depots()->open($c->state, $figure)];
    }

    /** Unternehmen mit zugelassener Aktie. Alle Anteile liegen im Depot des Gründers. @return array{Entity, string} */
    protected function listed(Country $c, Entity $founder, string $symbol = 'BRAU'): array
    {
        $company = $c->company("Brauerei {$symbol}", $founder, true);
        $id = self::boerse($c)->securities()->apply($c->state, Actor::figure($founder), $company, ['kind' => 'share', 'symbol' => $symbol, 'name' => "Brauerei {$symbol}"]);
        self::boerse($c)->depots()->deposit($c->state, Actor::figure($founder), $id, self::boerse($c)->depots()->open($c->state, $founder)->number, 100, Codec::uuid());

        return [$company, $id];
    }

    /** @param array{Entity, Account, Account} $trader @return array<string, mixed> */
    protected static function order(Country $c, array $trader, string $security, string $side, int $quantity, ?string $price, ?string $id = null, ?int $until = null): array
    {
        return self::boerse($c)->orders()->place($c->state, Actor::figure($trader[0]), [
            'id' => $id ?? Codec::uuid(), 'security' => $security, 'client' => $trader[0]->id, 'depot' => $trader[2]->number, 'account' => $trader[1]->number, 'side' => $side, 'kind' => $price === null ? 'market' : 'limit', 'price' => $price, 'quantity' => $quantity, 'until' => $until,
        ]);
    }

    protected static function units(Country $c, Account $depot, string $security): string
    {
        return $c->balance($depot, Securities::asset($security));
    }

    protected static function assertBooks(Country $c): void
    {
        self::assertSame([], self::boerse($c)->depots()->audit($c->state));
    }

    /** Vorgemerkt ist nur, was zu offenen Aufträgen gehört. */
    protected static function assertNoHoldsExcept(Country $c, int $open): void
    {
        self::assertSame($open, (int)$c->node->db->value("SELECT COUNT(*) FROM {bank_hold} WHERE status = 'active'"));
        self::assertSame($open, (int)$c->node->db->value("SELECT COUNT(*) FROM {boerse_order} WHERE status = 'open'"));
    }

    /** @param array{Entity, Account, Account} $trader */
    protected static function subscribe(Country $c, array $trader, string $issue, int $quantity): void
    {
        self::boerse($c)->issues()->subscribe($c->state, Actor::figure($trader[0]), $issue, ['id' => Codec::uuid(), 'client' => $trader[0]->id, 'depot' => $trader[2]->number, 'account' => $trader[1]->number, 'quantity' => $quantity]);
    }
}
