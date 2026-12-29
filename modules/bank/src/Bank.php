<?php

declare(strict_types=1);

namespace MuLink\Bank;

use MuLink\Cases\CaseFile;
use MuLink\Crypto\Jws;
use MuLink\Federation\State;
use MuLink\Identity\Entity;
use MuLink\Modules\Module;
use MuLink\Node;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;

/**
 * Banken, Konten, Währungen und Überweisungen. Diese Klasse verdrahtet die Bereiche, die Regeln stehen in den einzelnen Diensten.
 *
 * Andere Module bauen darauf auf und melden sich hier an: Arten von Konten (`kinds()`), Zwecke von Überweisungen
 * (`payments()->serve()`), Sperren (`screen()`), Namen für Werte (`nameAssets()`), Regeln der Banken (`banks()->rule()`) und
 * Knöpfe (`offer()`). Das Bankmodul kennt keines von ihnen.
 */
final class Bank extends Module
{
    /** Themen, die ein Staat mit Banken bei seinen Partnern abonniert */
    private const SUBSCRIPTIONS = ['economy.rate'];

    /** Diese Fähigkeit nennt ein Staat, in dem jemand ein Kontobuch führt. Partner wissen damit, dass er überweisen kann. */
    public const ACCOUNTS = 'bank.accounts';

    /** Einstellungen mit Vorgabe. Wer die Konten führt, steht in `Keeper`. */
    public const DEFAULTS = ['clearingLimit' => '100000', 'overdraftLimit' => '100000', 'startMoney' => '0'];

    /** @var array<string, object> */
    private array $services = [];

    private ?Tasks $tasks = null;

    /** @var list<callable> */
    private array $namers = [];

    /** @var list<callable> */
    private array $screens = [];

    /** @var list<callable> */
    private array $offers = [];

    /** @var array<string, mixed>|null Zwischenspeicher einer Seite, siehe reading() */
    private ?array $memo = null;

    public function boot(): void
    {
        $this->banks()->register();
        $this->payments()->register();
        $this->entrust();

        $this->tasks()->on('publish-rates', fn (State $s, array $p) => $this->currencies()->publish($s, $p['base']));
        $this->tasks()->on('account-approve', fn (State $s, array $p) => $this->banks()->approveSoon($s, $p));
        $this->tasks()->on('account-statement', fn (State $s, array $p) => $this->banks()->statementSoon($s, $p));
        $this->tasks()->on('subscribe', $this->subscribe(...));
        $this->tasks()->on('publish-profile', fn (State $s, array $p) => $this->publishProfile($s));
        $this->node->events()->rule('economy.rate', function (State $s, Entity $source): ?string {
            $central = $this->banks()->central($s);

            return $central === null || $central->id === $source->id ? null : "Kurse gibt hier nur {$central->name} heraus.";
        });
        $this->node->listen('peer.connected', function (array $e): void {
            $state = $this->node->states()->find($e['state']);
            if ($state !== null && $this->isActive($state)) {
                $this->soon($state, 'subscribe', ['peer' => $e['peer']], 1);
            }
        });
        $this->node->listen('event.stored', function (array $e): void {
            $state = $this->node->states()->find($e['state']);
            if ($state !== null && !$e['own'] && $this->isActive($state) && $e['event']['topic'] === 'economy.rate') {
                $this->currencies()->import($state, $e['event']);
            }
        });
        $this->node->listen('bank.ledger', function (array $e): void {
            $state = $this->node->states()->find($e['state']);
            if ($state === null || !$this->isActive($state)) {
                return;
            }
            $this->soon($state, 'publish-profile');
            if ($e['after'] === Keeper::BUILTIN) {
                $this->payments()->resume($state);
            }
        });
        $this->node->ui()->setCurrencies(fn (State $state): array => $this->isActive($state) ? $this->currencies()->options($state) : []);
        $this->node->ui()->present('payment.transfer', $this->presentTransfer(...));
        $this->node->ui()->present('bank.account', $this->presentAccount(...));
        (new Api($this->node, $this))->register();
        (new FirstSteps($this->node, $this))->register();
        $kit = new BankKit($this->node, $this);
        $this->node->extent()->offer('bank', $kit, 10);
        $this->node->extent()->tell('payment.transfer', $kit->news(...));
        foreach (Pages\Page::ALL as $class) {
            (new $class($this->node, $this))->register($this->node->ui());
        }
    }

    public function tables(): array
    {
        return Tables::all();
    }

    public function capabilities(State $state): array
    {
        return [...parent::capabilities($state), ...($this->keeper()->mode($state) === Keeper::MANUAL ? [] : [self::ACCOUNTS])];
    }

    /** Nennt das veröffentlichte Profil noch einen anderen Stand der Konten, bekommen alle Partner ein neues. */
    private function publishProfile(State $state): void
    {
        $announced = \in_array(self::ACCOUNTS, \array_column(Jws::parse($this->node->states()->profileJws($state), Jws::PROFILE)->payload['capabilities'] ?? [], 'id'), true);
        if ($announced !== \in_array(self::ACCOUNTS, $this->capabilities($state), true)) {
            $this->node->states()->publish($state->id);
            $this->node->peers()->announceProfile($this->node->states()->get($state->id));
        }
    }

    public function activate(State $state): void
    {
        foreach ($this->node->peers()->connected($state) as $peer) {
            $this->soon($state, 'subscribe', ['peer' => $peer['peer_id']], 1);
        }
    }

    public function tick(State $state): void
    {
        $this->publishProfile($state);
        $this->currencies()->tick($state);
    }

    /** @param array<string, mixed> $p */
    private function subscribe(State $state, array $p): void
    {
        $this->subscribeTo($state, $p['peer'], self::SUBSCRIPTIONS);
    }

    /** Abonniert Themen bei einem Partner, soweit sie noch fehlen. @param list<string> $topics */
    public function subscribeTo(State $state, string $peerId, array $topics): void
    {
        $known = \array_column(\array_filter($this->node->events()->subscriptions($state, 'out'), static fn (array $s): bool => $s['peer_id'] === $peerId), 'topic');
        foreach (\array_diff($topics, $known) as $topic) {
            $this->node->events()->subscribe($state, $peerId, $topic);
        }
    }

    // Eine eigene Bank-App

    /**
     * Führt eine Bank-App die Konten, macht sie alle Schritte der eigenen Banken. Auch Überweisungen ihrer Kunden beauftragt
     * nur sie: µLink kann nicht prüfen, ob das Geld da ist, und die Bank des Empfängers verlässt sich darauf. Dafür genügt
     * ihr die Befugnis bei der Bank. Sonst darf sie für niemanden handeln, auch nicht `cancel` für den Zahler.
     */
    private function entrust(): void
    {
        $this->node->ui()->extend('new:payment.transfer', fn (Context $c): array => $this->isActive($c->state) && $this->keeper()->isApp($c->state)
            ? [Block::notice("Von einem Konto in {$c->state->name} überweist du in der Bank-App. Hier geht es nur für Konten bei Banken anderer Staaten.", 'info', new Button('Bank-App öffnen', $this->keeper()->address($c->state)))] : []);
        foreach (['payment.transfer' => ['payerBank', 'payeeBank'], 'payment.settlement' => ['debtorBank', 'creditorBank'], 'bank.account' => ['bank']] as $type => $roles) {
            $this->node->cases()->entrust($type, function (State $state, string $action, string $role, string $partyId, array $parties) use ($type, $roles): ?string {
                if (!$this->isActive($state) || !$this->keeper()->isApp($state)) {
                    return null;
                }
                if (\in_array($role, $roles, true)) {
                    return $partyId;
                }
                $payerBank = $type === 'payment.transfer' && $action === 'open' ? $parties['payerBank'][0] ?? null : null;

                return $payerBank !== null && $payerBank['state'] === $state->id ? $payerBank['id'] : null;
            }, fn (State $state, string $title): string => "„{$title}“ geht hier nur in der Bank-App, denn sie führt die Konten: {$this->keeper()->address($state)}");
            $this->node->ui()->extend('case:' . $type, function (Context $c, CaseFile $case) use ($roles): array {
                $own = \array_filter($case->ownParties(), static fn (array $party): bool => \in_array($party['role'], $roles, true));
                if ($own === [] || $case->final || !$this->isActive($c->state) || !$this->keeper()->isApp($c->state)) {
                    return [];
                }
                $names = \implode(' und ', \array_unique(\array_column($own, 'name')));

                return [Block::notice("Die Schritte von {$names} macht eure Bank-App. Sie erscheinen hier von selbst.", 'info', new Button('Bank-App öffnen', $this->keeper()->address($c->state)))];
            });
        }
    }

    // Was andere Module anmelden

    /** Bevor eine Bank mit jemandem Geschäfte macht: `fn(State, list<array{id: string, state: string}> $parties, bool $protocol): void`. Ablehnen mit UserError, bei `$protocol` mit ProtocolError. */
    public function screen(callable $check): void
    {
        $this->screens[] = $check;
    }

    /** @param list<array{id: string, state: string, name?: string}> $parties */
    public function assertAllowed(State $state, array $parties, bool $protocol = false): void
    {
        foreach ($this->screens as $check) {
            $check($state, $parties, $protocol);
        }
    }

    /** Weitere Knöpfe auf der Seite einer Bank für alle, die dort kein Amt haben: `fn(Context, array $bank): list<Button>`. */
    public function offer(callable $buttons): void
    {
        $this->offers[] = $buttons;
    }

    /** @param array<string, mixed> $bank @return list<Button> */
    public function offers(Context $c, array $bank): array
    {
        return \array_merge(...\array_map(static fn (callable $buttons): array => $buttons($c, $bank), $this->offers));
    }

    /**
     * Gibt Werten im Kontobuch, die keine Währung sind, einen Namen. Kontoseiten zeigen ihn dann statt der Kennung.
     *
     * @param callable(State, string): (array{name: string, unit: string, route: string}|null) $namer null: unbekannt, route: Seite zum Wert oder leer
     */
    public function nameAssets(callable $namer): void
    {
        $this->namers[] = $namer;
    }

    /** @return array{name: string, unit: string, route: string}|null */
    public function assetName(State $state, string $asset): ?array
    {
        foreach ($this->namers as $namer) {
            $found = $namer($state, $asset);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** Arten von Konten, die Kunden in diesem Staat beantragen können. @return array<string, string> Art → Bezeichnung */
    public function requestable(State $state): array
    {
        return \array_map(static fn (Kind $k): string => $k->title, \array_filter($this->kinds()->all(), fn (Kind $k): bool => $k->requestable && ($k->module === '' || $this->node->modules()->isActive($state, $k->module))));
    }

    // Vorgangsarten so zeigen, wie es sie hier gibt

    /** Ein Feld für einen Zweck erscheint nur, solange das Modul dazu eingeschaltet ist. @param array<string, mixed> $type @return array<string, mixed> */
    private function presentTransfer(State $state, array $type): array
    {
        $purposes = $this->payments()->purposes($state);
        $type['actions']['open']['fields'] = \array_values(\array_filter($type['actions']['open']['fields'], static fn (array $f): bool => $f['type'] !== 'reference' || isset($purposes[$f['name']])));

        return $type;
    }

    /** Gibt es hier nur Girokonten, ist von anderen Arten und Werten keine Rede. @param array<string, mixed> $type @return array<string, mixed> */
    private function presentAccount(State $state, array $type): array
    {
        $kinds = $this->requestable($state);
        if (\count($kinds) > 1) {
            return $type;
        }
        $type['description'] = 'Ein Teilnehmer eröffnet ein Konto bei einer Bank, auch in einem anderen Staat. Der Vorgang bleibt für die Dauer des Kontos offen und liefert Kontoauszüge.';
        foreach ($type['actions'] as &$action) {
            foreach ($action['fields'] ?? [] as $i => $field) {
                if (isset($field['options']) && $field['name'] === 'accountKind') {
                    $action['fields'][$i]['options'] = \array_values(\array_filter($field['options'], static fn (array $o): bool => isset($kinds[$o['value']])));
                }
                foreach ($field['fields'] ?? [] as $j => $part) {
                    if ($part['name'] === 'asset') {
                        $action['fields'][$i]['fields'][$j]['title'] = 'Währung';
                    }
                }
            }
        }

        return $type;
    }

    // Aufgaben nach der laufenden Transaktion, siehe `Tasks`

    public function tasks(): Tasks
    {
        return $this->tasks ??= new Tasks($this->node, 'bank');
    }

    /** @param array<string, mixed> $payload */
    public function soon(State $state, string $name, array $payload = [], int $delay = 0): void
    {
        $this->tasks()->soon($state, $name, $payload, $delay);
    }

    /** Immer dieselbe Kennung für dieselbe Absicht. Damit löst auch ein zweiter Versuch nur einen Schritt aus. */
    public static function stepId(string $seed): string
    {
        return Tasks::stepId('bank:' . $seed);
    }

    /**
     * Schickt eine Mitteilung an alle, die für einen Teilnehmer handeln: an die Figur selbst und an jeden, der bei ihm ein Amt
     * mit dieser Befugnis hat. Banken und Firmen haben kein eigenes Konto bei µLink, sie erreicht man nur über ihre Ämter.
     *
     * @return bool ob es jemanden gibt, der sie bekommt
     */
    public function tell(string $entityId, string $scope, string $title, string $text, string $route, string $kind = 'bank'): bool
    {
        $told = false;
        foreach (\array_unique([$entityId, ...$this->node->authority()->holdersOf($entityId, $scope)]) as $recipient) {
            $told = $told || $this->node->entities()->accountsOf($recipient) !== [];
            $this->node->notifications()->entity($recipient, $kind, $title, $text, $route);
        }

        return $told;
    }

    /** Wie `tell()`. Ist kein Amt besetzt, bekommen die Betreiber die Mitteilung. */
    public function tellBank(State $state, string $bankId, string $scope, string $title, string $text, string $route, string $kind = 'bank'): void
    {
        if (!$this->tell($bankId, $scope, $title, $text, $route, $kind)) {
            $this->node->notifications()->operators($state->id, $title, $text, $route);
        }
    }

    // Anzeigen

    /**
     * Baut eine Seite auf. Was in jeder Zeile steht, etwa Währung und Name, liest sie dabei nur einmal. Vor einer
     * Buchung gilt der Zwischenspeicher nicht: In einer Transaktion wird immer neu gelesen.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function reading(callable $work): mixed
    {
        $outer = $this->memo;
        $this->memo ??= [];
        try {
            return $work();
        } finally {
            $this->memo = $outer;
        }
    }

    public function isReading(): bool
    {
        return $this->memo !== null && !$this->node->db->inTransaction();
    }

    /**
     * Liest etwas je Seite nur einmal, sonst jedes Mal.
     *
     * @template T
     * @param callable(): T $load
     * @return T
     */
    public function once(string $key, callable $load): mixed
    {
        if (!$this->isReading()) {
            return $load();
        }

        return $this->memo[$key] ??= $load();
    }

    /** Namen vieler Teilnehmer auf einmal. Danach kennt auch `name()` sie. @param iterable<string> $ids @return array<string, string> */
    public function names(iterable $ids): array
    {
        $names = [];
        foreach ($ids as $id) {
            $names[$id] = $this->memo["name:{$id}"] ?? null;
        }
        foreach (['entity', 'known_entity'] as $table) {
            foreach (\array_chunk(\array_map(\strval(...), \array_keys($names, null, true)), 500) as $part) {
                foreach ($this->node->db->all("SELECT id, name FROM {{$table}} WHERE id IN (" . \implode(',', \array_fill(0, \count($part), '?')) . ')', $part) as $row) {
                    $names[$row['id']] = $row['name'];
                    $this->once("name:{$row['id']}", static fn (): string => $row['name']);
                }
            }
        }

        return \array_map(static fn (?string $name): string => $name ?? 'Unbekannt', $names);
    }

    public function name(string $entityId): string
    {
        return $this->once("name:{$entityId}", fn (): string => $this->node->entities()->name($entityId));
    }

    public function isEnabled(State $state): bool
    {
        return $this->isActive($state);
    }

    // Einstellungen

    public function setting(State $state, string $name): string
    {
        return (string)($this->settings($state)[$name] ?? self::DEFAULTS[$name] ?? '');
    }

    /** @param array<string, mixed> $set */
    public function save(State $state, array $set): void
    {
        $this->node->modules()->saveSettings($state, 'bank', $set + $this->settings($state));
    }

    /** Führt µLink hier das Kontobuch? Nur dann bucht, prüft und entscheidet es selbst. */
    public function keepsBooks(State $state): bool
    {
        return $this->keeper()->isBuiltin($state);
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

    public function keeper(): Keeper
    {
        return $this->services[Keeper::class] ??= new Keeper($this->node);
    }

    public function days(): Days
    {
        return $this->services[Days::class] ??= new Days($this->node);
    }

    public function kinds(): Kinds
    {
        return $this->services[Kinds::class] ??= new Kinds();
    }

    public function ledger(): Ledger
    {
        return $this->service(Ledger::class);
    }

    public function currencies(): Currencies
    {
        return $this->service(Currencies::class);
    }

    public function banks(): Banks
    {
        return $this->service(Banks::class);
    }

    public function payments(): Payments
    {
        return $this->service(Payments::class);
    }

    public function node(): Node
    {
        return $this->node;
    }
}
