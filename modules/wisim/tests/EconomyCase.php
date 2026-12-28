<?php

declare(strict_types=1);

namespace MuLink\WiSim\Tests;

use MuLink\Bank\Tests\BankCase;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Tests\Support\World;
use MuLink\WiSim\Depth;
use MuLink\WiSim\WiSim;

require_once \dirname(__DIR__, 2) . '/bank/tests/BankCase.php';

/** Gemeinsamer Aufbau: Staaten mit eigener Instanz, Währung, Banken und Firmen. */
abstract class EconomyCase extends BankCase
{
    protected function setUp(): void
    {
        $this->w = new World([\dirname(__DIR__, 2) . '/bank', \dirname(__DIR__)]);
    }

    /** @param string $preset siehe `Depth::PRESETS` */
    protected function country(string $name, string $preset = 'manual', string $code = ''): Country
    {
        $node = $this->w->node(\strtolower($name) . '.example');
        $state = $this->w->state('', $name, $node);
        $node->modules()->enable($state, 'wisim');
        $wisim = $node->modules()->find('wisim');
        self::assertInstanceOf(WiSim::class, $wisim, \implode(', ', $node->modules()->errors));
        $wisim->depth()->change($state, Depth::PRESETS[$preset][2]);
        $country = new Country($node, $state, $wisim, $this->w);
        if ($code !== '') {
            $wisim->setUp($state, Actor::system(), ['code' => $code, 'name' => $code, 'decimals' => 2, 'bank' => "Zentralbank {$name}", 'treasury' => '0', 'households' => '0', 'step' => 'test']);
        }

        return $country;
    }
}

/** Ein Staat mit seiner Instanz und Abkürzungen für Tests. */
final class Country extends \MuLink\Bank\Tests\Country
{
    public function __construct(Node $node, State $state, public readonly WiSim $wisim, World $world)
    {
        parent::__construct($node, $state, $wisim->bank(), $world);
    }

    public function company(string $name, Entity $founder, bool $account = false): Entity
    {
        return $this->wisim->companies()->found($this->state, $founder, self::actor($founder), $name, ['purpose' => "Zweck von {$name}", 'bank' => $account ? $this->bank()->id : '']);
    }

    public function stock(Entity $holder, string $good): string
    {
        return $this->wisim->stock()->level($this->state, $holder->id, $good)['quantity'];
    }

    public function depth(string $preset): void
    {
        $this->wisim->depth()->change($this->state, Depth::PRESETS[$preset][2]);
    }
}
