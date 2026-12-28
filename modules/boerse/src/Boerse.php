<?php

declare(strict_types=1);

namespace MuLink\Boerse;

use MuLink\Bank\Kind;
use MuLink\Federation\State;
use MuLink\Identity\Entity;
use MuLink\Modules\Module;
use MuLink\Node;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\WiSim\WiSim;

/**
 * Wertpapierbörse. Diese Klasse verdrahtet die Bereiche, die Regeln stehen in den einzelnen Diensten.
 *
 * Geld und Stücke liegen im Kontobuch der Wirtschaft. Ein Wertpapier ist dort der Wert `sec:<Kennung>`. Eingelieferte
 * Anteile hält die Börse im Eigentumsregister treuhänderisch, das Verwahrkonto im Kontobuch ist das Gegenstück dazu.
 */
final class Boerse extends Module
{
    private const SUBSCRIPTIONS = ['exchange.listing', 'exchange.prices'];

    /** @var array<string, object> */
    private array $services = [];

    public function boot(): void
    {
        $wisim = $this->wisim();
        $wisim->bank()->kinds()->add(new Kind('custody', 'Verwahrung von Wertpapieren', module: 'boerse'));
        $wisim->bank()->nameAssets(fn (State $state, string $asset): ?array => $this->securities()->describe($state, $asset));
        $wisim->companies()->custody(fn (State $state): string => $this->venue()->entityId($state), fn (State $state, string $companyId): array => $this->depots()->split($state, $companyId));
        $wisim->consents()->on('boerse.issue', fn (State $state, array $d): string => \number_format($d['quantity'], 0, ',', '.') . " neue Aktien {$this->securities()->get($state, $d['security'])['symbol']} zu " . \str_replace('.', ',', $d['price']) . ' ' . $this->venue()->money($state, '0')['currency'] . ' über die Börse', function (State $state, array $row): void {
            $this->issues()->start($state, \MuLink\Identity\Actor::figure($this->node->entities()->local($row['actor_id'])), $row['data']['security'], ['id' => $row['id']] + $row['data']);
        });
        $this->abroad()->register();
        $this->node->jobs()->on('boerse-subscribe', $this->subscribe(...));
        $this->node->listen('peer.connected', function (array $e): void {
            $state = $this->node->states()->find($e['state']);
            if ($state !== null && $this->isActive($state)) {
                $this->node->jobs()->add($state->id, 'boerse-subscribe', ['peer' => $e['peer']], 1);
            }
        });
        foreach (['exchange.prices', 'exchange.listing'] as $topic) {
            $this->node->events()->rule($topic, fn (State $s, Entity $source): ?string => \in_array($this->venue()->entityId($s), ['', $source->id], true) ? null : 'Kurse und Neuigkeiten der Börse gibt nur die Börse selbst heraus.');
        }
        (new Api($this->node, $this))->register();
        foreach (Pages\Page::ALL as $class) {
            (new $class($this->node, $this))->register($this->node->ui());
        }
    }

    public function tables(): array
    {
        return Tables::all();
    }

    public function activate(State $state): void
    {
        foreach ($this->node->peers()->connected($state) as $peer) {
            $this->node->jobs()->add($state->id, 'boerse-subscribe', ['peer' => $peer['peer_id']], 1);
        }
    }

    /** @param array<string, mixed> $p */
    private function subscribe(State $state, array $p): void
    {
        if (!$this->isActive($state) || !$this->node->peers()->offers($p['peer'], 'events')) {
            return;
        }
        $known = \array_column(\array_filter($this->node->events()->subscriptions($state, 'out'), static fn (array $s): bool => $s['peer_id'] === $p['peer']), 'topic');
        foreach (\array_diff(self::SUBSCRIPTIONS, $known) as $topic) {
            $this->node->events()->subscribe($state, $p['peer'], $topic);
        }
    }

    public function tick(State $state): void
    {
        if ($this->venue()->find($state) === null || !$this->isEnabled($state)) {
            return;
        }
        $this->each([
            fn () => $this->orders()->expire($state),
            fn () => $this->issues()->closeDue($state),
            fn () => $this->distributions()->run($state),
            fn () => $this->venue()->publishPrices($state),
        ], static function (callable $work): void {
            $work();
        });
    }

    /**
     * Erledigt eine Liste von Arbeiten. Scheitert eine, laufen die anderen trotzdem.
     *
     * @template T
     * @param list<T> $items
     * @param callable(T): mixed $work
     */
    public function each(array $items, callable $work): void
    {
        foreach ($items as $item) {
            try {
                $work($item);
            } catch (UserError | ProtocolError $e) {
                $this->node->log($e);
            }
        }
    }

    public function isEnabled(State $state): bool
    {
        return $this->isActive($state) && $this->wisim()->isEnabled($state);
    }

    // Dienste

    public function wisim(): WiSim
    {
        $wisim = $this->node->modules()->find('wisim');

        return $wisim instanceof WiSim ? $wisim : throw new \RuntimeException('Die Börse braucht das Modul „Wirtschaft“.');
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function service(string $class): object
    {
        return $this->services[$class] ??= new $class($this->node, $this);
    }

    public function venue(): Venue
    {
        return $this->service(Venue::class);
    }

    public function securities(): Securities
    {
        return $this->service(Securities::class);
    }

    public function depots(): Depots
    {
        return $this->service(Depots::class);
    }

    public function orders(): Orders
    {
        return $this->service(Orders::class);
    }

    public function issues(): Issues
    {
        return $this->service(Issues::class);
    }

    public function distributions(): Distributions
    {
        return $this->service(Distributions::class);
    }

    public function abroad(): Abroad
    {
        return $this->service(Abroad::class);
    }

    public function node(): Node
    {
        return $this->node;
    }
}
