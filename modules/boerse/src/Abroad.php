<?php

declare(strict_types=1);

namespace MuLink\Boerse;

use MuLink\Bank\Ledger;
use MuLink\Bank\Money;
use MuLink\Cases\CaseFile;
use MuLink\Events\Issuer;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Support\Clock;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\WiSim\WiSim;

/**
 * Aufträge aus Partnerstaaten über den Vorgang `securities.order`. Der Vorgang trägt den Auftrag, das Orderbuch
 * entscheidet, und jede Ausführung wandert als Meldung zurück in den Vorgang.
 */
final class Abroad
{
    public const TYPE = 'securities.order';

    /** So viele Ausführungen passen in eine Meldung. */
    private const PAGE = 200;

    /** So viele Wertpapiere eines Partners zeigen wir. */
    private const SECURITIES = 500;

    /** So viele Byte lesen wir je Partner und Thema. */
    private const SHARE = 2097152;

    public function __construct(private readonly Node $node, private readonly Boerse $boerse)
    {
    }

    public function register(): void
    {
        $this->node->cases()->guard(self::TYPE, $this->guard(...));
        $this->node->cases()->effect(self::TYPE, $this->effect(...));
        $this->boerse->wisim()->task('boerse-order', $this->process(...));
        $this->boerse->wisim()->task('boerse-report', $this->send(...));
    }

    /** Führt dieser Staat den Auftrag in seinem Orderbuch? */
    private function runs(State $state, string $exchangeId): bool
    {
        return $this->boerse->isEnabled($state) && $this->boerse->venue()->entityId($state) === $exchangeId;
    }

    /** @param array<string, mixed> $step */
    private function guard(State $state, ?CaseFile $case, array $step): void
    {
        if ($step['action'] === 'open' && isset($step['data']['validUntil']) && Clock::parse($step['data']['validUntil']) <= $this->node->clock->now()) {
            throw new ProtocolError('invalid_data', 'Die Gültigkeit muss in der Zukunft enden.', ['field' => 'validUntil']);
        }
    }

    /** @param array<string, mixed> $entry */
    private function effect(State $state, CaseFile $case, array $entry): void
    {
        if ($case->isHost && $this->runs($state, $case->partyId('exchange')) && \in_array($entry['action'], ['open', 'requestCancel'], true)) {
            $this->boerse->wisim()->soon($state, 'boerse-order', ['case' => $case->id, 'action' => $entry['action']]);
        }
    }

    public static function orderId(string $caseId): string
    {
        return WiSim::stepId('boerse:case:' . $caseId);
    }

    /** Stellt den Auftrag in das Buch oder streicht ihn. @param array<string, mixed> $p */
    private function process(State $state, array $p): bool
    {
        $case = $this->node->cases()->find($state, $p['case']);
        if ($case === null || $case->final || $case->frozen !== null || !$this->runs($state, $case->partyId('exchange'))) {
            return true;
        }
        $actor = Actor::system('Börse');
        $order = $this->boerse->orders()->find($state, self::orderId($case->id));
        try {
            if ($order === null && $p['action'] === 'requestCancel') {
                // Der Auftrag ist nie ins Orderbuch gekommen, etwa wegen einer Störung. Dann bleibt es dabei.
                $this->node->db->transaction(function () use ($state, $case, $actor): void {
                    $this->node->db->lock('boerse:order:' . self::orderId($case->id));
                    if ($this->boerse->orders()->find($state, self::orderId($case->id)) !== null) {
                        throw new ProtocolError('unavailable', 'Der Auftrag kommt gerade ins Orderbuch.');
                    }
                    $this->node->cases()->act($state, $case->id, $actor, $case->partyId('exchange'), 'end', ['filled' => 0, 'reason' => 'Auf Wunsch gestrichen.'], WiSim::stepId('boerse:end:' . $case->id));
                });
            } elseif ($order === null) {
                $this->place($state, $case, $actor);
            } elseif ($p['action'] === 'requestCancel' && $order['status'] === 'open') {
                $this->boerse->orders()->cancel($state, $actor, $order['id']);
            } else {
                $this->report($state, [$order['id']]);
            }
        } catch (UserError | ProtocolError $e) {
            if ($order !== null || ($e instanceof ProtocolError && $e->isTemporary())) {
                throw $e;
            }
            $this->node->cases()->act($state, $case->id, $actor, $case->partyId('exchange'), 'refuse', ['reason' => $e->getMessage()], WiSim::stepId('boerse:refuse:' . $case->id));
        }

        return true;
    }

    private function place(State $state, CaseFile $case, Actor $actor): void
    {
        $security = $this->boerse->securities()->lookup($state, (string)$case->value('symbol')) ?? throw new UserError('Dieses Wertpapier wird hier nicht gehandelt.');
        $limit = $case->value('limit');
        if ($limit !== null && \MuLink\Bank\Money::asset($limit) !== $this->boerse->venue()->get($state)['currency']) {
            throw new UserError('Die Preisgrenze muss in der Währung der Börse stehen.');
        }
        $until = $case->value('validUntil');
        $order = [
            'id' => self::orderId($case->id), 'security' => $security['id'], 'client' => $case->partyId('client'), 'depot' => Ledger::normalize((string)$case->value('depot')), 'account' => Ledger::normalize((string)$case->value('account')),
            'side' => (string)$case->value('side'), 'kind' => $limit === null ? 'market' : 'limit', 'price' => $limit['amount'] ?? null, 'quantity' => (int)$case->value('quantity'),
            'until' => $until === null ? null : Clock::parse($until), 'case' => $case->id,
        ];
        $this->node->db->transaction(function () use ($state, $case, $actor, $order): void {
            $this->node->db->lock('boerse:order:' . $order['id']);
            if (!$this->node->cases()->get($state, $case->id)->final) {
                $this->boerse->orders()->place($state, $actor, $order);
            }
        });
    }

    /** Meldet den Stand von Aufträgen, die über einen Vorgang gekommen sind. @param list<string> $orderIds */
    public function report(State $state, array $orderIds): void
    {
        foreach ($orderIds as $id) {
            $case = $this->boerse->orders()->find($state, $id)['case_id'] ?? null;
            if ($case !== null) {
                $this->boerse->wisim()->soon($state, 'boerse-report', ['order' => $id]);
            }
        }
    }

    /** @param array<string, mixed> $p */
    private function send(State $state, array $p): bool
    {
        $order = $this->boerse->orders()->find($state, $p['order']);
        $case = $order === null ? null : $this->node->cases()->find($state, (string)$order['case_id']);
        if ($case === null || $case->final || $case->frozen !== null) {
            return true;
        }
        if ($case->pending !== null) {
            return false;
        }
        $filled = (int)$order['filled'];
        if ($order['status'] === 'open' && $case->status === 'working' && (int)$case->value('filled', 0) === $filled) {
            return true;
        }
        $venue = $this->boerse->venue();
        $orders = $this->boerse->orders();
        $fills = fn (int $offset): array => \array_map(fn (array $t): array => [
            'id' => $t['id'], 'quantity' => (int)$t['quantity'], 'price' => $venue->money($state, $t['price']), 'fee' => $venue->money($state, $t['fee']), 'time' => $this->node->clock->iso((int)$t['at']),
        ], $orders->fills($order['id'], self::PAGE, $offset));
        $party = $case->partyId('exchange');
        $actor = Actor::system('Börse');
        $count = $orders->countFills($order['id']);
        $sent = $done = 0;
        while ($done < $count && $sent < (int)$case->value('filled', 0)) {
            foreach ($orders->fills($order['id'], self::PAGE, $done) as $fill) {
                if ($sent < (int)$case->value('filled', 0)) {
                    $sent += (int)$fill['quantity'];
                    $done++;
                }
            }
        }
        // Eine Meldung trägt höchstens 200 Ausführungen. Stehen mehr aus, gehen sie auf mehrere Meldungen verteilt hinaus.
        // Vor dem Ende eines gestrichenen Auftrags kommen immer erst die letzten Ausführungen.
        while ($count - $done > self::PAGE || ($done < $count && !\in_array($order['status'], ['open', 'filled'], true))) {
            $sent += \array_sum(\array_column($orders->fills($order['id'], self::PAGE, $done), 'quantity'));
            $done = \min($count, $done + self::PAGE);
            $this->node->cases()->act($state, $case->id, $actor, $party, 'report', ['filled' => $sent, 'executions' => $fills(\max(0, $done - self::PAGE))], WiSim::stepId("boerse:report:{$order['id']}:{$sent}"));
        }
        $executions = $fills(\max(0, $count - self::PAGE));
        [$action, $data] = match ($order['status']) {
            'open' => ['report', ['filled' => $filled] + ($executions === [] ? [] : ['executions' => $executions])],
            'filled' => ['complete', ['filled' => $filled, 'executions' => $executions]],
            default => ['end', ['filled' => $filled, 'reason' => (string)$order['reason']]],
        };
        $this->node->cases()->act($state, $case->id, $actor, $party, $action, $data, WiSim::stepId("boerse:{$action}:{$order['id']}:{$filled}"));

        return true;
    }

    /**
     * Neueste Kurslisten der Partner. Neuigkeiten, die jünger sind als die Liste, sind schon eingearbeitet.
     *
     * @return array<string, array<string, mixed>> Staat → exchange, at, currency (code, issuer), securities (id, symbol, name, price, change)
     */
    public function markets(State $state): array
    {
        $found = [];
        foreach ($this->node->events()->each($state, ['topic' => 'exchange.prices', 'own' => false], 200, 0, self::SHARE) as $event) {
            $data = $event['data'];
            if (!isset($found[$event['origin']]) && \is_array($data['securities'] ?? null) && Issuer::isValid($event)) {
                // Maßgeblich ist der geprüfte Herausgeber, nicht die Angabe in den Daten.
                $found[$event['origin']] = [
                    'exchange' => $event['source'], 'at' => (int)$event['at'], 'currency' => self::currency($data['currency'] ?? null),
                    'securities' => \array_values(\array_filter(\array_map(self::security(...), \array_slice($data['securities'], 0, self::SECURITIES)))),
                ];
            }
        }
        // Vom ältesten zum neuesten, damit die letzte Meldung gilt.
        $news = [];
        foreach ($this->node->events()->each($state, ['topic' => 'exchange.listing', 'own' => false], 200, 0, self::SHARE) as $event) {
            if (!Issuer::isValid($event)) {
                continue;
            }
            $data = $event['data'];
            $news[] = ['origin' => $event['origin'], 'source' => $event['source'], 'at' => $event['at'], 'data' => [
                'security' => $data['security'] ?? null, 'event' => $data['event'] ?? '', 'currency' => self::currency($data['currency'] ?? null),
                'row' => self::security(['id' => $data['security'] ?? null, 'symbol' => $data['symbol'] ?? null, 'name' => $data['name'] ?? null]),
            ]];
        }
        foreach (\array_reverse($news) as $event) {
            $data = $event['data'];
            $known = $found[$event['origin']] ?? null;
            // Eine andere Firma desselben Staates ändert die Liste seiner Börse nicht.
            if ($known !== null && ($known['exchange']['id'] ?? null) !== ($event['source']['id'] ?? null)) {
                continue;
            }
            if (!\is_string($data['security']) || ($known !== null && $known['at'] >= (int)$event['at'] && !isset($known['news']))) {
                continue;
            }
            $known ??= ['exchange' => $event['source'], 'securities' => [], 'news' => true];
            $known['at'] = \max($known['at'] ?? 0, (int)$event['at']);
            $known['currency'] ??= $data['currency'];
            $others = \array_values(\array_filter($known['securities'], static fn (array $s): bool => $s['id'] !== $data['security']));
            if ($data['event'] === 'ended') {
                $known['securities'] = $others;
            } elseif ($data['row'] !== null && \count($others) === \count($known['securities'])) {
                $known['securities'][] = $data['row'];
            }
            $found[$event['origin']] = $known;
        }

        return \array_filter($found, static fn (array $market): bool => $market['securities'] !== []);
    }

    /** Fremde Angaben zu einem Wertpapier, soweit sie brauchbar sind. @return array{id: string, symbol: string, name: string, price: array{amount: string, currency: string}|null, change: string|null}|null */
    private static function security(mixed $s): ?array
    {
        if (!\is_array($s) || !\is_string($s['symbol'] ?? null) || !\is_string($s['name'] ?? null)) {
            return null;
        }
        $price = $s['price'] ?? null;
        $known = \is_array($price) && \is_string($price['amount'] ?? null) && \preg_match('/^\d{1,15}(\.\d{1,8})?$/D', $price['amount']) === 1;

        return [
            'id' => \is_string($s['id'] ?? null) ? \mb_substr($s['id'], 0, 100) : '', 'symbol' => \mb_substr($s['symbol'], 0, 30), 'name' => \mb_substr($s['name'], 0, 200),
            'price' => $known ? ['amount' => $price['amount'], 'currency' => \is_string($price['currency'] ?? null) ? \mb_substr($price['currency'], 0, 10) : ''] : null,
            'change' => \is_string($s['change'] ?? null) && \preg_match('/^-?\d{1,10}(\.\d{1,8})?$/D', $s['change']) === 1 ? $s['change'] : null,
        ];
    }

    /** @return array{code: string, issuer: string}|null */
    private static function currency(mixed $currency): ?array
    {
        return \is_array($currency) && \is_string($currency['code'] ?? null) && \is_string($currency['issuer'] ?? null) && Money::isCurrency($currency['code'] . '@' . $currency['issuer']) ? ['code' => $currency['code'], 'issuer' => $currency['issuer']] : null;
    }
}
