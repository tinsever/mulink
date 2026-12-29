<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use MuLink\Bank\Bank;
use MuLink\Bank\Banks;
use MuLink\Bank\Currencies;
use MuLink\Bank\Kind;
use MuLink\Bank\Ledger;
use MuLink\Bank\Num;
use MuLink\Bank\Payments;
use MuLink\Bank\Tasks;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Modules\Extent;
use MuLink\Modules\Module;
use MuLink\Node;
use MuLink\Ui\Button;
use MuLink\Ui\Context;

/**
 * Wirtschaftssimulation auf der Grundlage des Bankmoduls. Diese Klasse verdrahtet die Bereiche, die Regeln stehen in den
 * einzelnen Diensten.
 */
final class WiSim extends Module
{
    /** Themen, die ein Staat mit WiSim bei seinen Partnern abonniert */
    private const SUBSCRIPTIONS = ['trade.offer', 'trade.sanction', 'economy.statistics'];

    /** @var array<string, object> */
    private array $services = [];

    private ?Tasks $tasks = null;

    public function boot(): void
    {
        $this->node->quotas()->define('goods', 'Neue Waren je Tag', 'Der Warenkatalog gehört allen im Staat', 50, 10, 86400, 'wisim');
        $this->joinBank();
        $this->trade()->register();
        $this->invoices()->register();
        $this->automation()->register();
        $this->loans()->register();
        $this->companies()->register();

        $this->task('publish-offers', fn (State $s, array $p) => $this->market()->publish($s, $p['seller']));
        $this->task('sanction-letter', fn (State $s, array $p) => $this->customs()->letterSoon($s, $p));
        $this->task('subscribe', fn (State $s, array $p) => $this->bank()->subscribeTo($s, $p['peer'], self::SUBSCRIPTIONS));
        $this->node->listen('peer.connected', function (array $e): void {
            $state = $this->node->states()->find($e['state']);
            if ($state !== null && $this->isActive($state)) {
                $this->soon($state, 'subscribe', ['peer' => $e['peer']], 1);
            }
        });
        $this->node->listen('event.stored', function (array $e): void {
            $state = $this->node->states()->find($e['state']);
            if ($state !== null && !$e['own'] && $this->isActive($state) && $e['event']['topic'] === 'trade.offer') {
                $this->market()->import($state, $e['event']);
            }
        });
        (new Api($this->node, $this))->register();
        \array_map(fn (string $class) => (new $class($this->node, $this))->register(), [Alerts::class, News::class, FirstSteps::class]);
        foreach (Pages\Page::ALL as $class) {
            (new $class($this->node, $this))->register($this->node->ui());
        }
        $this->node->extent()->offer(Extent::ECONOMY, new EconomyKit($this->node, $this), 30);
    }

    /** Was die Wirtschaft beim Bankmodul anmeldet. Das Bankmodul selbst kennt sie nicht. */
    private function joinBank(): void
    {
        $bank = $this->bank();
        $bank->kinds()->add(new Kind('household', 'Konto der Haushalte', customer: true, holder: 'Haushalte', overdraft: true, module: 'wisim'));
        $bank->kinds()->add(new Kind('depot', 'Depot', customer: true, money: false, requestable: true, notes: [
            'to' => 'Auf ein Depot kann man nichts überweisen. Bitte gib das Girokonto des Empfängers an.',
            'from' => 'Von einem Depot kann man nichts überweisen. Bitte wähle ein Girokonto.',
            'change' => 'Dieses Depot führt die Börse. Aufträge und Schließung laufen dort.',
        ], module: 'wisim'));
        $bank->payments()->serve('invoice', $this->invoices(), 'wisim', 'Kennung der bezahlten Rechnung');
        $bank->payments()->serve('loan', $this->loans(), 'wisim');
        $bank->banks()->rule('loans', 'Kreditanträge annehmen', true, 'wisim');
        $bank->ledger()->prefer(fn (State $state, string $holderId): ?string => $this->isActive($state) ? $this->companies()->chosenAccount($state, $holderId) : null);
        $bank->currencies()->leaveDaysTo($this->isActive(...));
        $bank->screen(function (State $state, array $parties, bool $protocol): void {
            if ($this->isActive($state)) {
                $this->customs()->assertAllowed($state, $parties, [], $protocol);
            }
        });
        $bank->offer(fn (Context $c, array $row): array => $this->isActive($c->state) && $row['config']['loans'] ? [new Button('Kredit beantragen', 'wirtschaft/kredite/neu', ['bank' => $row['entity_id']])] : []);
    }

    public function tables(): array
    {
        return Tables::all();
    }

    public function activate(State $state): void
    {
        $this->depth()->begin($state);
        $this->goods()->ensureCategories($state);
        foreach ($this->node->peers()->connected($state) as $peer) {
            $this->soon($state, 'subscribe', ['peer' => $peer['peer_id']], 1);
        }
    }

    public function tick(State $state): void
    {
        $this->automation()->tick($state);
        $this->loans()->tick($state);
    }

    // Aufgaben nach der laufenden Transaktion, siehe `MuLink\Bank\Tasks`

    private function tasks(): Tasks
    {
        return $this->tasks ??= new Tasks($this->node, 'wisim');
    }

    /** Meldet eine Aufgabe an: `fn(State, array $payload)`. Sie muss mehrfach laufen dürfen. Mit `false` kommt sie später noch einmal. */
    public function task(string $name, callable $handler): void
    {
        $this->tasks()->on($name, $handler);
    }

    /** @param array<string, mixed> $payload @param int $delay Sekunden bis zur Ausführung, 0: sofort */
    public function soon(State $state, string $name, array $payload = [], int $delay = 0): void
    {
        $this->tasks()->soon($state, $name, $payload, $delay);
    }

    /** Immer dieselbe Kennung für dieselbe Absicht. Damit löst auch ein zweiter Versuch nur einen Schritt aus. */
    public static function stepId(string $seed): string
    {
        return Tasks::stepId('wisim:' . $seed);
    }

    /** Mitteilung an alle, die für einen Teilnehmer handeln, siehe `Bank::tell()`. */
    public function tell(string $entityId, string $scope, string $title, string $text, string $route, string $kind = 'wisim'): bool
    {
        return $this->bank()->tell($entityId, $scope, $title, $text, $route, $kind);
    }

    /** Wie `tell()`. Ist kein Amt besetzt, bekommen die Betreiber die Mitteilung. */
    public function tellBank(State $state, string $bankId, string $scope, string $title, string $text, string $route): void
    {
        $this->bank()->tellBank($state, $bankId, $scope, $title, $text, $route, 'wisim');
    }

    /** Nächste Nummer einer Reihe, etwa für Rechnungen. */
    public function counter(State $state, string $name): int
    {
        return $this->node->db->transaction(function () use ($state, $name): int {
            $this->node->db->lock("wisim:counter:{$state->id}");
            $this->node->db->insertIfMissing('wisim_counter', ['state_id' => $state->id, 'name' => $name, 'value' => 0]);
            $value = (int)$this->node->db->value('SELECT value FROM {wisim_counter} WHERE state_id = ? AND name = ?', [$state->id, $name]) + 1;
            $this->node->db->update('wisim_counter', ['value' => $value], ['state_id' => $state->id, 'name' => $name]);

            return $value;
        });
    }

    /**
     * Grundeinrichtung in einem Schritt: Währung, Zentralbank und Staatskasse wie im Bankmodul, dazu das Konto der Haushalte.
     *
     * @param array{code: string, name: string, decimals: int, bank: string, treasury: string, households: string, step: string} $setup siehe `Banks::setUp()`, households: Anfangsgeld der Haushalte
     */
    public function setUp(State $state, Actor $actor, array $setup): void
    {
        $this->node->db->transaction(function () use ($state, $actor, $setup): void {
            $known = $this->customs()->treasury($state);
            $treasury = $this->banks()->setUp($state, $actor, ['account' => $known->number ?? ''] + $setup);
            if ($known === null) {
                $this->depth()->save($state, ['treasuryAccount' => $treasury->number]);
            }
            $households = $this->households()->setUp($state, (string)$this->banks()->central($state)?->id);
            if (Num::of($setup['households'])->isPositive()) {
                $this->currencies()->issue($state, $actor, $this->currencies()->main($state), $households->number, $setup['households'], 'Anfangsgeld', "{$setup['step']}:households");
            }
        });
        $this->node->flush();
    }

    // Anzeigen, siehe `Bank`

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function reading(callable $work): mixed
    {
        return $this->bank()->reading($work);
    }

    public function isReading(): bool
    {
        return $this->bank()->isReading();
    }

    /**
     * @template T
     * @param callable(): T $load
     * @return T
     */
    public function once(string $key, callable $load): mixed
    {
        return $this->bank()->once($key, $load);
    }

    /** @param iterable<string> $ids @return array<string, string> */
    public function names(iterable $ids): array
    {
        return $this->bank()->names($ids);
    }

    public function name(string $entityId): string
    {
        return $this->bank()->name($entityId);
    }

    public function isEnabled(State $state): bool
    {
        return $this->isActive($state);
    }

    // Dienste

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function service(string $class): object
    {
        return $this->services[$class] ??= new $class($this->node, $this);
    }

    /** Das Modul, auf dem die Wirtschaft aufbaut. */
    public function bank(): Bank
    {
        $bank = $this->node->modules()->find('bank');

        return $bank instanceof Bank ? $bank : throw new \RuntimeException('Das Modul Bank fehlt. Die Wirtschaft baut darauf auf.');
    }

    public function ledger(): Ledger
    {
        return $this->bank()->ledger();
    }

    public function currencies(): Currencies
    {
        return $this->bank()->currencies();
    }

    public function banks(): Banks
    {
        return $this->bank()->banks();
    }

    public function payments(): Payments
    {
        return $this->bank()->payments();
    }

    public function depth(): Depth
    {
        return $this->service(Depth::class);
    }

    public function receipts(): Receipts
    {
        return $this->service(Receipts::class);
    }

    public function arrivals(): Arrivals
    {
        return $this->service(Arrivals::class);
    }

    public function loans(): Loans
    {
        return $this->service(Loans::class);
    }

    public function goods(): Goods
    {
        return $this->service(Goods::class);
    }

    public function stock(): Stock
    {
        return $this->service(Stock::class);
    }

    public function consents(): Consents
    {
        return $this->service(Consents::class);
    }

    public function companies(): Companies
    {
        return $this->service(Companies::class);
    }

    public function market(): Market
    {
        return $this->service(Market::class);
    }

    public function trade(): Trade
    {
        return $this->service(Trade::class);
    }

    public function invoices(): Invoices
    {
        return $this->service(Invoices::class);
    }

    public function customs(): Customs
    {
        return $this->service(Customs::class);
    }

    public function production(): Production
    {
        return $this->service(Production::class);
    }

    public function households(): Households
    {
        return $this->service(Households::class);
    }

    public function nation(): Nation
    {
        return $this->service(Nation::class);
    }

    public function upkeep(): Upkeep
    {
        return $this->service(Upkeep::class);
    }

    public function automation(): Automation
    {
        return $this->service(Automation::class);
    }

    public function statistics(): Statistics
    {
        return $this->service(Statistics::class);
    }

    public function node(): Node
    {
        return $this->node;
    }
}
