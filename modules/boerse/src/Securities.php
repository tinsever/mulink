<?php

declare(strict_types=1);

namespace MuLink\Boerse;

use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\UserError;

/**
 * Wertpapiere: Aktien von Unternehmen und Anleihen, ihre Zulassung und ihr Kursverlauf.
 */
final class Securities
{
    public const KINDS = ['share' => 'Aktie', 'bond' => 'Anleihe'];

    public const STATUS = [
        'requested' => ['Zulassung beantragt', 'info'],
        'refused' => ['Abgelehnt', 'danger'],
        'listed' => ['Gehandelt', 'success'],
        'suspended' => ['Ausgesetzt', 'warning'],
        'ended' => ['Beendet', 'neutral'],
    ];

    /** Zinstermine einer Anleihe: Monate → Bezeichnung */
    public const INTERVALS = [1 => 'monatlich', 3 => 'vierteljährlich', 6 => 'halbjährlich', 12 => 'jährlich'];

    public function __construct(private readonly Node $node, private readonly Boerse $boerse)
    {
    }

    /** Wertkennung im Kontobuch. */
    public static function asset(string $id): string
    {
        return 'sec:' . $id;
    }

    /** Alle Wertpapiere eines Staates, beim Anzeigen nur einmal gelesen. @return array<string, array<string, mixed>> nach Kennung */
    private function known(State $state): array
    {
        return $this->boerse->wisim()->once('securities:' . $state->id, fn (): array => \array_column($this->node->db->all('SELECT * FROM {boerse_security} WHERE state_id = ? ORDER BY created_at, id', [$state->id]), null, 'id'));
    }

    /** @return array<string, mixed>|null */
    public function find(State $state, string $id): ?array
    {
        return $this->boerse->wisim()->isReading() ? $this->known($state)[$id] ?? null : $this->node->db->one('SELECT * FROM {boerse_security} WHERE state_id = ? AND id = ?', [$state->id, $id]);
    }

    /** @return array<string, mixed> */
    public function get(State $state, string $id): array
    {
        return $this->find($state, $id) ?? throw UserError::notFound('Das Wertpapier');
    }

    /** Sucht nach Kennung oder Kürzel. @return array<string, mixed>|null */
    public function lookup(State $state, string $text): ?array
    {
        return $this->node->db->one('SELECT * FROM {boerse_security} WHERE state_id = ? AND (id = ? OR symbol = ?)', [$state->id, $text, \strtoupper($text)]);
    }

    /** @param list<string> $status @return list<array<string, mixed>> */
    public function all(State $state, array $status = ['listed', 'suspended']): array
    {
        return $this->node->db->all('SELECT * FROM {boerse_security} WHERE state_id = ? AND status IN (' . \implode(',', \array_fill(0, \count($status), '?')) . ') ORDER BY symbol', [$state->id, ...$status]);
    }

    /** @return list<array<string, mixed>> */
    public function ofIssuer(State $state, string $issuerId): array
    {
        if ($this->boerse->wisim()->isReading()) {
            return \array_values(\array_filter($this->known($state), static fn (array $s): bool => $s['issuer_id'] === $issuerId && $s['status'] !== 'refused'));
        }

        return $this->node->db->all("SELECT * FROM {boerse_security} WHERE state_id = ? AND issuer_id = ? AND status <> 'refused' ORDER BY created_at, id", [$state->id, $issuerId]);
    }

    /** Beschriftung im Kontobuch. @return array{name: string, unit: string, route: string}|null */
    public function describe(State $state, string $asset): ?array
    {
        $security = \str_starts_with($asset, 'sec:') ? $this->find($state, \substr($asset, 4)) : null;

        return $security === null ? null : ['name' => $security['name'], 'unit' => 'Stück', 'route' => 'boerse/wertpapier/' . $security['id']];
    }

    // Zulassung

    /**
     * Beantragt die Zulassung. Mit offener Zulassung beginnt der Handel sofort.
     *
     * @param array{kind: string, symbol: string, name: string, description?: string, nominal?: string, coupon?: string, months?: int, maturity?: string, account?: string} $data
     */
    public function apply(State $state, Actor $actor, Entity $issuer, array $data): string
    {
        $venue = $this->boerse->venue()->requireOpen($state);
        $this->node->authority()->require($actor, $issuer->id, 'boerse.issue');
        $symbol = \strtoupper(\trim($data['symbol']));
        if (\preg_match('/^[A-Z][A-Z0-9]{1,7}$/D', $symbol) !== 1) {
            throw new UserError('Das Kürzel hat 2 bis 8 Zeichen, nur Großbuchstaben und Ziffern, und beginnt mit einem Buchstaben.', 'symbol');
        }
        if ($this->lookup($state, $symbol) !== null) {
            throw new UserError('Dieses Kürzel ist schon vergeben.', 'symbol');
        }
        $name = \trim($data['name']);
        if ($name === '' || \mb_strlen($name) > 120) {
            throw new UserError('Bitte gib eine Bezeichnung mit höchstens 120 Zeichen an.', 'name');
        }
        $row = ['nominal' => null, 'coupon' => null, 'coupon_months' => 0, 'maturity' => null, 'account' => null];
        if ($data['kind'] === 'share') {
            $company = $this->boerse->wisim()->companies()->find($state, $issuer->id);
            if ($company === null || $company['dissolved_at'] !== null) {
                throw new UserError('Aktien ausgeben kann nur ein Unternehmen, das im Firmenregister steht.', 'issuer');
            }
            foreach ($this->ofIssuer($state, $issuer->id) as $other) {
                if ($other['kind'] === 'share' && $other['status'] !== 'ended') {
                    throw new UserError('Für dieses Unternehmen gibt es schon eine Aktie oder einen Antrag.', 'issuer');
                }
            }
        } elseif ($data['kind'] === 'bond') {
            $row = $this->bond($state, $issuer, $data);
        } else {
            throw new UserError('Bitte wähle Aktie oder Anleihe.', 'kind');
        }
        $id = Codec::uuid();
        $this->node->db->transaction(function () use ($state, $actor, $issuer, $data, $venue, $symbol, $name, $row, $id): void {
            $this->node->db->insert('boerse_security', $row + [
                'id' => $id, 'state_id' => $state->id, 'symbol' => $symbol, 'kind' => $data['kind'], 'issuer_id' => $issuer->id, 'name' => $name, 'description' => \mb_substr(\trim($data['description'] ?? ''), 0, 5000),
                'status' => 'requested', 'reason' => '', 'created_at' => $this->node->clock->now(),
            ]);
            if ($venue['admission'] === 'open') {
                $this->admit($state, $id, $actor);
            } else {
                $this->boerse->wisim()->tell($venue['entity_id'], 'boerse.manage', 'Zulassung beantragt', "{$issuer->name} möchte „{$name}“ ({$symbol}) an die Börse bringen.", 'boerse/verwaltung', 'boerse');
            }
        });

        return $id;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function bond(State $state, Entity $issuer, array $data): array
    {
        $nominal = Num::of($data['nominal'] ?? '0');
        $coupon = Num::of($data['coupon'] ?? '0');
        $months = (int)($data['months'] ?? 12);
        $maturity = (string)($data['maturity'] ?? '');
        if (!$nominal->isPositive() || Num::scale($nominal) > $this->boerse->venue()->decimals($state)) {
            throw new UserError('Bitte gib einen Nennwert an, der sich in der Währung der Börse darstellen lässt.', 'nominal');
        }
        if ($coupon->isNegative() || $coupon->isGreaterThan(100) || Num::scale($coupon) > 4) {
            throw new UserError('Der Zins liegt zwischen 0 und 100 Prozent im Jahr.', 'coupon');
        }
        if (!isset(self::INTERVALS[$months])) {
            throw new UserError('Bitte wähle einen Zinstermin.', 'months');
        }
        $today = $this->boerse->wisim()->depth()->day($this->node->clock->now());
        if (\preg_match('/^\d{4}-\d{2}-\d{2}$/D', $maturity) !== 1 || $maturity <= $today || $maturity > (((int)\substr($today, 0, 4)) + 50) . '-12-31') {
            throw new UserError('Die Fälligkeit muss in der Zukunft liegen, höchstens 50 Jahre voraus.', 'maturity');
        }
        $account = $this->boerse->wisim()->ledger()->find($state, (string)($data['account'] ?? ''));
        if ($account === null || $account->holderId !== $issuer->id || $account->kind !== 'current' || $account->status !== 'active') {
            throw new UserError('Bitte wähle ein aktives Girokonto des Herausgebers. Davon werden Zinsen und Rückzahlung abgebucht.', 'account');
        }

        return ['nominal' => Num::plain($nominal), 'coupon' => Num::plain($coupon), 'coupon_months' => $months, 'maturity' => $maturity, 'account' => $account->number];
    }

    public function admit(State $state, string $id, Actor $actor): void
    {
        $this->node->db->transaction(function () use ($state, $id, $actor): void {
            if ($this->node->db->update('boerse_security', ['status' => 'listed'], ['id' => $id, 'state_id' => $state->id, 'status' => 'requested']) !== 1) {
                throw new UserError('Über diesen Antrag ist schon entschieden.');
            }
            $security = $this->get($state, $id);
            $this->node->audit()->add($state->id, (string)$actor->accountId, 'boerse.admit', ['Wertpapier' => "{$security['name']} ({$security['symbol']})", 'durch' => $actor->label]);
            $this->boerse->wisim()->tell($security['issuer_id'], 'boerse.issue', 'An der Börse zugelassen', "„{$security['name']}“ wird jetzt unter {$security['symbol']} geführt.", 'boerse/wertpapier/' . $id, 'boerse');
            $this->announce($state, $security, self::KINDS[$security['kind']] . " {$security['name']} zugelassen", "Kürzel {$security['symbol']}, Herausgeber: {$this->node->entities()->name($security['issuer_id'])}.", ['event' => 'admitted']);
        });
    }

    public function refuse(State $state, string $id, string $reason): void
    {
        if (\trim($reason) === '') {
            throw new UserError('Bitte begründe die Ablehnung.', 'reason');
        }
        $security = $this->get($state, $id);
        // Das Kürzel wird wieder frei.
        if ($this->node->db->update('boerse_security', ['status' => 'refused', 'reason' => \mb_substr(\trim($reason), 0, 250), 'symbol' => 'x-' . $id], ['id' => $id, 'state_id' => $state->id, 'status' => 'requested']) !== 1) {
            throw new UserError('Über diesen Antrag ist schon entschieden.');
        }
        $this->boerse->wisim()->tell($security['issuer_id'], 'boerse.issue', 'Zulassung abgelehnt', "„{$security['name']}“: {$reason}", 'boerse/emittent', 'boerse');
    }

    /** Setzt den Handel aus oder nimmt ihn wieder auf. Offene Aufträge bleiben stehen. */
    public function suspend(State $state, string $id, bool $suspended, string $reason = ''): void
    {
        [$from, $to] = $suspended ? ['listed', 'suspended'] : ['suspended', 'listed'];
        if ($this->node->db->update('boerse_security', ['status' => $to, 'reason' => \mb_substr(\trim($reason), 0, 250)], ['id' => $id, 'state_id' => $state->id, 'status' => $from]) !== 1) {
            throw new UserError('Das ist im jetzigen Stand nicht möglich.');
        }
    }

    /** Nimmt eine Aktie von der Börse. Alle Stücke gehen zurück in das Eigentumsregister. */
    public function delist(State $state, string $id, Actor $actor, string $reason): void
    {
        $this->node->db->transaction(function () use ($state, $id, $actor, $reason): void {
            $this->lock($id);
            $security = $this->get($state, $id);
            if ($security['kind'] !== 'share' || !\in_array($security['status'], ['listed', 'suspended'], true)) {
                throw new UserError('Beenden lässt sich nur der Handel mit einer Aktie. Anleihen enden mit ihrer Rückzahlung.');
            }
            if ($this->boerse->issues()->running($state, $id) !== null) {
                throw new UserError('Beende zuerst die laufende Emission.');
            }
            $this->boerse->orders()->cancelAll($state, $id, 'Der Handel wurde beendet.');
            $this->boerse->depots()->returnAll($state, $security, $actor);
            $this->node->db->update('boerse_security', ['status' => 'ended', 'reason' => \mb_substr(\trim($reason), 0, 250)], ['id' => $id]);
            $this->announce($state, $security, "Handel beendet: {$security['name']}", \trim($reason), ['event' => 'ended']);
        });
    }

    /** Reihenfolge der Sperren überall: Wertpapier, Konten, Anteile. */
    public function lock(string $id): void
    {
        $this->node->db->lock('boerse:security:' . $id);
    }

    /** @param array<string, mixed> $security @param array<string, mixed> $data */
    public function announce(State $state, array $security, string $title, string $text, array $data): void
    {
        $entity = $this->node->entities()->findLocal($this->boerse->venue()->entityId($state));
        if ($entity !== null && $entity->status === 'active') {
            $this->node->events()->publish($state, Actor::system('Börse'), $entity, 'exchange.listing', $title, $text, $data + ['security' => $security['id'], 'symbol' => $security['symbol'], 'name' => $security['name'], 'kind' => $security['kind'], 'currency' => $this->boerse->venue()->currency($state)], ['visibility' => 'partners']);
        }
    }

    // Kurse

    /** Schreibt einen Handel in den Kursverlauf. Aufrufer hält die Sperre des Wertpapiers. */
    public function recordPrice(State $state, string $id, string $price, int $quantity, string $amount): void
    {
        $now = $this->node->clock->now();
        $day = $this->boerse->wisim()->depth()->day($now);
        $known = $this->node->db->one('SELECT * FROM {boerse_day} WHERE security_id = ? AND day = ?', [$id, $day]);
        if ($known === null) {
            $this->node->db->insert('boerse_day', ['security_id' => $id, 'day' => $day, 'state_id' => $state->id, 'opening' => $price, 'highest' => $price, 'lowest' => $price, 'closing' => $price, 'volume' => $quantity, 'turnover' => $amount]);
        } else {
            $this->node->db->update('boerse_day', [
                'highest' => Num::plain(Num::max(Num::of($known['highest']), Num::of($price))), 'lowest' => Num::plain(Num::min(Num::of($known['lowest']), Num::of($price))), 'closing' => $price,
                'volume' => (int)$known['volume'] + $quantity, 'turnover' => Num::plain(Num::of($known['turnover'])->plus(Num::of($amount))),
            ], ['security_id' => $id, 'day' => $day]);
        }
        $this->node->db->update('boerse_security', ['last_price' => $price, 'last_at' => $now], ['id' => $id]);
    }

    /** Kursverlauf, älteste Tage zuerst. @return list<array<string, mixed>> */
    public function history(string $id, int $days = 90): array
    {
        return \array_reverse($this->node->db->all("SELECT * FROM {boerse_day} WHERE security_id = ? ORDER BY day DESC LIMIT {$days}", [$id]));
    }

    /**
     * Letzter Handelstag vieler Wertpapiere.
     *
     * @param list<string> $ids
     * @return array<string, array{day: string, volume: int, change: string|null}> change: Veränderung zum Schlusskurs davor in Prozent, null ohne Vergleich
     */
    public function latest(array $ids): array
    {
        $latest = [];
        foreach (\array_chunk($ids, 500) as $part) {
            foreach ($this->node->db->all(
                'SELECT d.security_id, d.day, d.volume, d.closing, (SELECT p.closing FROM {boerse_day} p WHERE p.security_id = d.security_id AND p.day < d.day ORDER BY p.day DESC LIMIT 1) AS before_closing'
                . ' FROM {boerse_day} d JOIN (SELECT security_id, MAX(day) AS last_day FROM {boerse_day} WHERE security_id IN (' . \implode(',', \array_fill(0, \count($part), '?')) . ') GROUP BY security_id) l ON l.security_id = d.security_id AND l.last_day = d.day',
                $part
            ) as $d) {
                $before = Num::of($d['before_closing'] ?? '0');
                $latest[$d['security_id']] = [
                    'day' => $d['day'], 'volume' => (int)$d['volume'],
                    'change' => $before->isPositive() ? Num::plain(Num::round(Num::div(Num::of($d['closing'])->minus($before)->multipliedBy(100), $before), 2)) : null,
                ];
            }
        }

        return $latest;
    }

    /** Zahl der ausgegebenen Stücke. @param array<string, mixed> $security */
    public function outstanding(State $state, array $security): int
    {
        return $security['kind'] === 'share' ? (int)($this->boerse->wisim()->companies()->find($state, $security['issuer_id'])['shares'] ?? 0) : $this->boerse->depots()->total($state, $security['id']);
    }

    /** Kursliste für Partner und Programme. @return list<array<string, mixed>> */
    public function quotes(State $state): array
    {
        $all = $this->all($state);
        $days = $this->latest(\array_column($all, 'id'));
        $issues = \array_column($this->boerse->issues()->open($state), 'price', 'security_id');
        $issuers = \array_column($this->node->db->all('SELECT * FROM {entity} WHERE id IN (SELECT issuer_id FROM {boerse_security} WHERE state_id = ?)', [$state->id]), null, 'id');
        $venue = $this->boerse->venue()->find($state);
        $decimals = $venue === null ? 2 : $this->boerse->venue()->decimals($state);
        $money = static fn (?string $amount): ?array => $amount === null || $venue === null ? null : Money::of($venue['currency'], $amount, $decimals);

        return \array_map(static function (array $s) use ($state, $days, $issues, $issuers, $money): array {
            $day = $days[$s['id']] ?? null;

            return \array_filter([
                'id' => $s['id'], 'symbol' => $s['symbol'], 'name' => $s['name'], 'kind' => $s['kind'], 'issuer' => Entity::fromRow($issuers[$s['issuer_id']], $state->address)->reference(), 'status' => $s['status'],
                'price' => $money($s['last_price']), 'priceDay' => $day['day'] ?? null, 'change' => $day['change'] ?? null, 'volume' => $day['volume'] ?? null,
                'issuePrice' => $money($issues[$s['id']] ?? null),
            ], static fn (mixed $v): bool => $v !== null);
        }, $all);
    }
}
