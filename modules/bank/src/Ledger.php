<?php

declare(strict_types=1);

namespace MuLink\Bank;

use Brick\Math\BigDecimal;
use MuLink\Federation\State;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;

/**
 * Kontobuch eines Staates mit doppelter Buchführung.
 *
 * Grundregeln:
 *
 * - Jeder Buchungssatz ergibt je Wert (Währung oder Wertpapier) in der Summe null. Positiv heißt Gutschrift, negativ
 *   Belastung. Auf Kundenkonten ist ein positiver Betrag Guthaben.
 * - Jeder Buchungssatz trägt einen eindeutigen Schlüssel. Derselbe Schlüssel bucht nie zweimal, `post()` liefert dann
 *   den vorhandenen Satz.
 * - Ein Konto hält beliebig viele Werte. Geld heißt `TAL@mn_…` (siehe `Money::asset()`), Wertpapiere bekommen eine
 *   eigene Kennung mit höchstens 100 Zeichen, etwa `sec:<uuid>`.
 * - Vormerkungen (`hold`) mindern den verfügbaren Betrag, ohne zu buchen. `post(..., ['holds' => [id]])` löst sie
 *   zusammen mit der Buchung ein, `release()` gibt sie frei.
 * - Verfügbar = Bestand − Vorgemerktes + Überziehungsgrenze. Eine Belastung darüber hinaus scheitert mit
 *   `insufficient_funds`, auf Verrechnungskonten mit `limit_exceeded`.
 *
 * Sperren: `post()` und `hold()` sperren die beteiligten Konten in sortierter Reihenfolge. Wer in einer Transaktion
 * mehrere Buchungen macht, ruft vorher `lock()` mit allen Konten auf. Reihenfolge der Bereiche: Vorgang, Konten, Lager.
 *
 * Führt eine eigene Bank-App die Konten, lehnt das Kontobuch jede Änderung ab, siehe `Keeper`.
 *
 * Alle Methoden dürfen in einer laufenden Transaktion aufgerufen werden. Sie prüfen vollständig, bevor sie schreiben.
 */
final class Ledger
{
    private const NUMBER = '/^[A-Z]{4}\d{10}$/';

    /** @var list<callable> */
    private array $preferences = [];

    public function __construct(private readonly Node $node, private readonly Bank $bank)
    {
    }

    /** Hat ein Teilnehmer ein Hauptkonto gewählt? `fn(State, string $holderId): ?string` nennt dessen Nummer. */
    public function prefer(callable $chosen): void
    {
        $this->preferences[] = $chosen;
    }

    // Kontonummern

    /** Bildet eine Kontonummer aus Bankkürzel und Ziffern. Die Prüfziffern folgen ISO 7064 (Modulo 97-10) wie bei der IBAN. */
    public static function number(string $bankCode, string $digits): string
    {
        $code = \str_pad(\substr((string)\preg_replace('/[^A-Z]/', '', \strtoupper($bankCode)), 0, 4), 4, 'X');
        $check = 98 - self::mod97($digits . $code . '00');

        return $code . \str_pad((string)$check, 2, '0', \STR_PAD_LEFT) . $digits;
    }

    private static function mod97(string $text): int
    {
        $rest = 0;
        foreach (\str_split($text) as $char) {
            $value = \ctype_digit($char) ? $char : (string)(\ord($char) - 55);
            foreach (\str_split($value) as $digit) {
                $rest = ($rest * 10 + (int)$digit) % 97;
            }
        }

        return $rest;
    }

    /** Entfernt Leerzeichen und Striche, wie Menschen sie eingeben. */
    public static function normalize(string $number): string
    {
        return \strtoupper((string)\preg_replace('/[\s.-]+/', '', $number));
    }

    /** Hat die Nummer die eigene Form und stimmen die Prüfziffern? */
    public static function isValidNumber(string $number): bool
    {
        return \preg_match(self::NUMBER, $number) === 1 && self::mod97(\substr($number, 6) . \substr($number, 0, 6)) === 1;
    }

    /** Vierergruppen für eigene Nummern, fremde bleiben unverändert. */
    public static function format(string $number): string
    {
        return \preg_match(self::NUMBER, $number) === 1 ? \implode(' ', \str_split($number, 4)) : $number;
    }

    // Konten

    /**
     * Eröffnet ein Konto. Inhaber kann jeder Teilnehmer sein, auch einer eines anderen Staates.
     *
     * @param string $kind siehe `Kinds`
     * @param string $currency Hauptwährung als Wertkennung
     * @param array{title?: string, limit?: string|null, partner?: string, case?: string} $options limit: null bedeutet unbegrenzt
     */
    public function open(State $state, string $bankId, string $holderId, string $kind, string $currency, array $options = []): Account
    {
        $this->bank->keeper()->assertOwn($state);

        return $this->node->db->transaction(function () use ($state, $bankId, $holderId, $kind, $currency, $options): Account {
            $code = (string)$this->node->db->value('SELECT code FROM {bank_bank} WHERE state_id = ? AND entity_id = ?', [$state->id, $bankId]);
            do {
                $number = self::number($code === '' ? 'BANK' : $code, \str_pad((string)\random_int(1, 99999999), 8, '0', \STR_PAD_LEFT));
            } while ($this->find($state, $number) !== null);
            $customer = $this->bank->kinds()->get($kind, $holderId !== $bankId)->customer;
            $this->node->db->insert('bank_account', [
                'state_id' => $state->id, 'number' => $number, 'bank_id' => $bankId, 'holder_id' => $holderId, 'kind' => $kind, 'title' => \mb_substr($options['title'] ?? '', 0, 120), 'currency' => $currency,
                'credit_limit' => \array_key_exists('limit', $options) ? $options['limit'] : ($customer ? '0' : null), 'status' => 'active', 'partner_id' => $options['partner'] ?? '',
                'case_id' => $options['case'] ?? null, 'opened_at' => $this->node->clock->now(),
            ]);

            return $this->get($state, $number);
        });
    }

    /**
     * Konto, das eine Bank für sich selbst führt. Es entsteht beim ersten Gebrauch.
     *
     * @param string $partnerId bei `clearing` die Partnerbank
     * @param string|null $limit Grenze beim Anlegen, null bedeutet unbegrenzt
     */
    public function internal(State $state, string $bankId, string $kind, string $partnerId = '', ?string $limit = null): Account
    {
        $find = fn (): ?array => $this->node->db->one(
            'SELECT * FROM {bank_account} WHERE state_id = ? AND bank_id = ? AND kind = ? AND partner_id = ? ORDER BY opened_at, number LIMIT 1',
            [$state->id, $bankId, $kind, $partnerId]
        );
        $row = $find();
        if ($row !== null) {
            return $this->accountsOf($state, [$row])[0];
        }

        return $this->node->db->transaction(function () use ($state, $bankId, $kind, $partnerId, $limit, $find): Account {
            $this->node->db->lock("bank:internal:{$state->id}");
            $row = $find();

            return $row !== null ? $this->accountsOf($state, [$row])[0] : $this->open($state, $bankId, $bankId, $kind, '', ['partner' => $partnerId, 'limit' => $limit, 'title' => $this->bank->kinds()->get($kind)->title]);
        });
    }

    public function find(State $state, string $number): ?Account
    {
        $row = $this->node->db->one('SELECT * FROM {bank_account} WHERE state_id = ? AND number = ?', [$state->id, self::normalize($number)]);

        return $row === null ? null : $this->accountsOf($state, [$row])[0];
    }

    public function get(State $state, string $number): Account
    {
        return $this->find($state, $number) ?? throw new ProtocolError('not_found', 'Das Konto ' . self::format($number) . ' ist nicht bekannt.');
    }

    /**
     * @param array{numbers?: list<string>, holders?: list<string>, bank?: string, kinds?: list<string>, status?: string, partner?: string} $filter
     * @return list<Account>
     */
    public function accounts(State $state, array $filter = []): array
    {
        $where = ['state_id = ?'];
        $params = [$state->id];
        foreach (['numbers' => 'number', 'holders' => 'holder_id', 'kinds' => 'kind'] as $key => $column) {
            if (isset($filter[$key])) {
                if ($filter[$key] === []) {
                    return [];
                }
                $where[] = "{$column} IN (" . \implode(',', \array_fill(0, \count($filter[$key]), '?')) . ')';
                \array_push($params, ...$filter[$key]);
            }
        }
        foreach (['bank' => 'bank_id', 'status' => 'status', 'partner' => 'partner_id'] as $key => $column) {
            if (isset($filter[$key])) {
                $where[] = "{$column} = ?";
                $params[] = $filter[$key];
            }
        }

        return $this->accountsOf($state, $this->node->db->all('SELECT * FROM {bank_account} WHERE ' . \implode(' AND ', $where) . ' ORDER BY opened_at, number', $params));
    }

    /** Ein Verrechnungskonto ohne eigene Grenze folgt der Vorgabe. So wirkt eine Änderung sofort bei allen Partnern. @param list<array<string, mixed>> $rows @return list<Account> */
    private function accountsOf(State $state, array $rows): array
    {
        $limits = [];

        return \array_map(function (array $row) use ($state, &$limits): Account {
            $kind = $this->bank->kinds()->get($row['kind'], $row['holder_id'] !== $row['bank_id']);
            if ($row['kind'] !== 'clearing' || $row['credit_limit'] !== null) {
                return Account::fromRow($row, $kind);
            }
            $partner = Entity::stateOf($row['partner_id']);

            return Account::fromRow($row, $kind, $limits[$row['bank_id'] . $partner] ??= $this->bank->banks()->partnerLimit($state, $row['bank_id'], $partner));
        }, $rows);
    }

    /** Hauptkonto eines Teilnehmers, sonst sein erstes aktives Girokonto. */
    public function primary(State $state, string $holderId): ?Account
    {
        foreach ($this->preferences as $preference) {
            $chosen = (string)$preference($state, $holderId);
            $account = $chosen === '' ? null : $this->find($state, $chosen);
            if ($account !== null && $account->status === 'active' && $account->holderId === $holderId) {
                return $account;
            }
        }

        return $this->accounts($state, ['holders' => [$holderId], 'kinds' => ['current'], 'status' => 'active'])[0] ?? null;
    }

    /** Konto für einen Eingang: das erste aktive, sonst ein gesperrtes. Gutschriften nimmt es trotz der Sperre an. */
    public function receiving(State $state, string $holderId): ?Account
    {
        return $this->primary($state, $holderId) ?? $this->accounts($state, ['holders' => [$holderId], 'kinds' => ['current'], 'status' => 'frozen'])[0] ?? null;
    }

    /** @param string|null $limit null: unbegrenzt, bei Verrechnungskonten wie die Vorgabe der Bank */
    public function setLimit(State $state, string $number, ?string $limit): void
    {
        $this->bank->keeper()->assertOwn($state);
        if ($limit !== null && Num::of($limit)->isNegative()) {
            throw new ProtocolError('invalid_data', 'Die Grenze darf nicht negativ sein.', ['field' => 'limit']);
        }
        $this->node->db->update('bank_account', ['credit_limit' => $limit === null ? null : Num::plain($limit)], ['state_id' => $state->id, 'number' => $number]);
    }

    /** active: alles erlaubt, frozen: nur Gutschriften, closed: keine Buchungen. Schließen geht nur ohne Bestand und Vormerkung. */
    public function setStatus(State $state, string $number, string $status): void
    {
        $this->bank->keeper()->assertOwn($state);
        $this->node->db->transaction(function () use ($state, $number, $status): void {
            $this->lock($state, [$number]);
            if ($status === 'closed') {
                foreach ($this->balances($state, $number) as $balance) {
                    if (!Num::of($balance['amount'])->isZero() || !Num::of($balance['held'])->isZero()) {
                        throw new ProtocolError('conflict', 'Das Konto ' . self::format($number) . ' ist nicht leer. Überweise zuerst das Guthaben und warte offene Zahlungen ab.');
                    }
                }
            }
            $this->node->db->update('bank_account', ['status' => $status, 'closed_at' => $status === 'closed' ? $this->node->clock->now() : null], ['state_id' => $state->id, 'number' => $number]);
        });
    }

    // Bestände

    /**
     * Alle Werte eines Kontos.
     *
     * @return array<string, array{amount: string, held: string, available: string|null}> available null: unbegrenzt
     */
    public function balances(State $state, string $number): array
    {
        $account = $this->get($state, $number);

        return $this->balancesOf($state, [$account])[$account->number];
    }

    /**
     * Wie `balances()`, aber für viele Konten auf einmal.
     *
     * @param list<Account> $accounts
     * @return array<string, array<string, array{amount: string, held: string, available: string|null}>> nach Kontonummer
     */
    public function balancesOf(State $state, array $accounts): array
    {
        $rows = $this->rows($state, $accounts);
        $result = [];
        foreach ($accounts as $account) {
            $values = \array_map(static fn (array $row): array => self::balanceOf($account, $row['asset'], $row['amount'], $row['held']), $rows[$account->number] ?? []);
            if ($account->currency !== '' && $account->type->money && !isset($values[$account->currency])) {
                $values = [$account->currency => self::balanceOf($account, $account->currency, '0', '0')] + $values;
            }
            $result[$account->number] = $values;
        }

        return $result;
    }

    /** @param list<Account> $accounts @return array<string, array<string, array{account: string, asset: string, amount: string, held: string}>> */
    private function rows(State $state, array $accounts): array
    {
        $rows = [];
        foreach (\array_chunk(\array_map(static fn (Account $a): string => $a->number, $accounts), 500) as $part) {
            foreach ($this->node->db->all('SELECT account, asset, amount, held FROM {bank_balance} WHERE state_id = ? AND account IN (' . \implode(',', \array_fill(0, \count($part), '?')) . ') ORDER BY account, asset', [$state->id, ...$part]) as $row) {
                $rows[$row['account']][$row['asset']] = $row;
            }
        }

        return $rows;
    }

    /** @return array{amount: string, held: string, available: string|null} */
    public function balance(State $state, string $number, string $asset): array
    {
        $account = $this->get($state, $number);
        $row = $this->node->db->one('SELECT amount, held FROM {bank_balance} WHERE state_id = ? AND account = ? AND asset = ?', [$state->id, $account->number, $asset]);

        return self::balanceOf($account, $asset, $row['amount'] ?? '0', $row['held'] ?? '0');
    }

    /** @return array{amount: string, held: string, available: string|null} */
    private static function balanceOf(Account $account, string $asset, string $amount, string $held): array
    {
        $limit = $account->limitFor($asset);

        return ['amount' => $amount, 'held' => $held, 'available' => $limit === null ? null : Num::plain(Num::of($amount)->minus(Num::of($held))->plus(Num::of($limit)))];
    }

    /**
     * Wie `balance()`, aber für viele Konten auf einmal. Das ist für Listen und Auswahlfelder gedacht.
     *
     * @param list<Account> $accounts
     * @param string $asset leer: die Hauptwährung jedes Kontos
     * @return array<string, array{amount: string, held: string, available: string|null}> nach Kontonummer
     */
    public function many(State $state, array $accounts, string $asset = ''): array
    {
        $rows = $this->rows($state, $accounts);
        $result = [];
        foreach ($accounts as $account) {
            $wanted = $asset ?: $account->currency;
            $row = $rows[$account->number][$wanted] ?? null;
            $result[$account->number] = self::balanceOf($account, $wanted, $row['amount'] ?? '0', $row['held'] ?? '0');
        }

        return $result;
    }

    /** Reicht der verfügbare Betrag? */
    public function covers(State $state, string $number, string $asset, string|BigDecimal $amount): bool
    {
        $available = $this->balance($state, $number, $asset)['available'];

        return $available === null || Num::of($available)->isGreaterThanOrEqualTo(Num::of($amount));
    }

    // Buchen

    /** Sperrt Konten bis zum Ende der Transaktion, immer in derselben Reihenfolge. @param list<string> $numbers */
    public function lock(State $state, array $numbers): void
    {
        $numbers = \array_unique($numbers);
        \sort($numbers);
        foreach ($numbers as $number) {
            $this->node->db->lock("bank:account:{$state->id}:{$number}");
        }
    }

    /**
     * Bucht einen Satz.
     *
     * @param string $key eindeutiger Schlüssel mit höchstens 100 Zeichen, etwa `payment:<Vorgang>:credit`
     * @param list<array{account: string, asset: string, amount: string|BigDecimal}> $lines Beträge mit Vorzeichen
     * @param array{kind?: string, text?: string, actor?: string, case?: string|null, holds?: list<string>, meta?: array<string, mixed>, force?: bool} $info
     *        holds: Vormerkungen, die mit dieser Buchung eingelöst werden, force: ohne Prüfung von Grenzen und Sperren,
     *        nur für Buchungen, die ein abgeschlossener Vorgang schon verbindlich festgelegt hat
     * @return array{id: string, new: bool}
     */
    public function post(State $state, string $key, array $lines, array $info = []): array
    {
        if ($key === '' || \strlen($key) > 100) {
            throw new \InvalidArgumentException('Der Buchungsschlüssel braucht 1 bis 100 Zeichen.');
        }
        $this->bank->keeper()->assertOwn($state);

        return $this->node->db->transaction(function () use ($state, $key, $lines, $info): array {
            $force = $info['force'] ?? false;
            $holds = $this->activeHolds($state, $info['holds'] ?? []);
            $this->lock($state, [...\array_map(static fn (array $l): string => self::normalize($l['account']), $lines), ...\array_column($holds, 'account')]);
            $known = $this->node->db->value('SELECT id FROM {bank_transaction} WHERE state_id = ? AND posting_key = ?', [$state->id, $key]);
            if ($known !== null) {
                return ['id' => $known, 'new' => false];
            }

            $change = [];
            $sums = [];
            foreach ($lines as $line) {
                $number = self::normalize($line['account']);
                $amount = Num::of($line['amount']);
                $change[$number][$line['asset']] = ($change[$number][$line['asset']] ?? BigDecimal::zero())->plus($amount);
                $sums[$line['asset']] = ($sums[$line['asset']] ?? BigDecimal::zero())->plus($amount);
            }
            foreach ($sums as $asset => $sum) {
                if (!$sum->isZero()) {
                    throw new \LogicException("Der Buchungssatz {$key} ergibt für {$asset} nicht null, sondern {$sum}.");
                }
            }
            // Nach dem Sperren neu lesen: Ein anderer Vorgang kann die Vormerkung inzwischen aufgelöst haben.
            $holds = $this->activeHolds($state, $info['holds'] ?? []);
            $release = [];
            foreach ($holds as $hold) {
                $release[$hold['account']][$hold['asset']] = ($release[$hold['account']][$hold['asset']] ?? BigDecimal::zero())->plus(Num::of($hold['amount']));
                $change[$hold['account']][$hold['asset']] ??= BigDecimal::zero();
            }

            $writes = [];
            foreach ($change as $number => $assets) {
                $account = $this->get($state, (string)$number);
                foreach ($assets as $asset => $amount) {
                    $row = $this->node->db->one('SELECT amount, held FROM {bank_balance} WHERE state_id = ? AND account = ? AND asset = ?', [$state->id, $account->number, $asset]);
                    $held = Num::of($row['held'] ?? '0')->minus($release[$number][$asset] ?? BigDecimal::zero());
                    $after = Num::of($row['amount'] ?? '0')->plus($amount);
                    if (!$force) {
                        $this->check($account, (string)$asset, $amount, $after, $held);
                    }
                    $writes[] = [$account->number, (string)$asset, $amount, $after, $held, $row !== null];
                }
            }

            $now = $this->node->clock->now();
            $id = Codec::uuid();
            $this->node->db->insert('bank_transaction', [
                'state_id' => $state->id, 'id' => $id, 'posting_key' => $key, 'kind' => $info['kind'] ?? 'transfer', 'text' => \mb_substr($info['text'] ?? '', 0, 250), 'actor' => \mb_substr($info['actor'] ?? '', 0, 200),
                'case_id' => $info['case'] ?? null, 'meta' => ($info['meta'] ?? []) ?: null, 'at' => $now,
            ]);
            foreach ($writes as [$number, $asset, $amount, $after, $held, $exists]) {
                if (!$amount->isZero()) {
                    $this->node->db->insert('bank_entry', [
                        'state_id' => $state->id, 'transaction_id' => $id, 'account' => $number, 'asset' => $asset, 'amount' => Num::plain($amount), 'balance_after' => Num::plain($after), 'at' => $now,
                    ]);
                }
                $this->writeBalance($state, $number, $asset, $after, $held, $exists);
            }
            foreach ($holds as $hold) {
                $this->node->db->update('bank_hold', ['status' => 'captured', 'closed_at' => $now], ['state_id' => $state->id, 'id' => $hold['id']]);
            }

            return ['id' => $id, 'new' => true];
        });
    }

    private function check(Account $account, string $asset, BigDecimal $change, BigDecimal $after, BigDecimal $held): void
    {
        if ($account->status === 'closed' || ($account->status === 'frozen' && $change->isNegative())) {
            throw new ProtocolError('rejected_by_policy', "Das Konto {$account->formatted()} ist " . ($account->status === 'closed' ? 'geschlossen.' : 'gesperrt.'));
        }
        $limit = $account->limitFor($asset);
        if ($change->isNegative() && $limit !== null && $after->minus($held)->plus(Num::of($limit))->isNegative()) {
            throw $account->kind === 'clearing'
                ? new ProtocolError('limit_exceeded', 'Das Verrechnungslimit zwischen den beiden Banken ist ausgeschöpft. Die Banken müssen erst ihre offenen Beträge ausgleichen.')
                : new ProtocolError('insufficient_funds', "Das Guthaben auf dem Konto {$account->formatted()} reicht nicht aus.");
        }
    }

    private function writeBalance(State $state, string $number, string $asset, BigDecimal $amount, BigDecimal $held, bool $exists): void
    {
        $row = ['amount' => Num::plain($amount), 'held' => Num::plain($held), 'updated_at' => $this->node->clock->now()];
        $key = ['state_id' => $state->id, 'account' => $number, 'asset' => $asset];
        if ($exists) {
            $this->node->db->update('bank_balance', $row, $key);
        } else {
            $this->node->db->insert('bank_balance', $key + $row);
        }
    }

    /** Kurzform für eine Zahlung zwischen zwei Konten. @param array<string, mixed> $info wie bei `post()` @return array{id: string, new: bool} */
    public function transfer(State $state, string $key, string $from, string $to, string $asset, string|BigDecimal $amount, array $info = []): array
    {
        if (!Num::of($amount)->isPositive()) {
            throw new ProtocolError('invalid_data', 'Der Betrag muss größer als null sein.', ['field' => 'amount']);
        }
        if (self::normalize($from) === self::normalize($to)) {
            throw new ProtocolError('invalid_data', 'Beide Konten sind gleich.', ['field' => 'to']);
        }

        return $this->post($state, $key, [
            ['account' => $from, 'asset' => $asset, 'amount' => Num::of($amount)->negated()],
            ['account' => $to, 'asset' => $asset, 'amount' => $amount],
        ], $info);
    }

    /** Macht einen Buchungssatz durch eine Gegenbuchung rückgängig. Gibt es ihn nicht, geschieht nichts. */
    public function reverse(State $state, string $key, string $text, string $actor = '', bool $force = false): bool
    {
        $transaction = $this->transaction($state, $key);
        if ($transaction === null) {
            return false;
        }
        $lines = \array_map(static fn (array $e): array => ['account' => $e['account'], 'asset' => $e['asset'], 'amount' => Num::of($e['amount'])->negated()], $transaction['entries']);

        return $this->post($state, \substr('reverse:' . $key, 0, 100), $lines, ['kind' => 'reversal', 'text' => $text, 'actor' => $actor, 'case' => $transaction['case_id'], 'force' => $force])['new'];
    }

    /** Buchungssatz mit seinen Zeilen. @return array<string, mixed>|null */
    public function transaction(State $state, string $key): ?array
    {
        $row = $this->node->db->one('SELECT * FROM {bank_transaction} WHERE state_id = ? AND posting_key = ?', [$state->id, $key]);
        if ($row !== null) {
            $row['meta'] = Codec::stored($row['meta']);
            $row['entries'] = $this->node->db->all('SELECT account, asset, amount FROM {bank_entry} WHERE state_id = ? AND transaction_id = ? ORDER BY id', [$state->id, $row['id']]);
        }

        return $row;
    }

    /** Schlüssel der Buchungen zu einem Vorgang, die so beginnen. @return list<string> */
    public function keysOf(State $state, string $caseId, string $prefix): array
    {
        return \array_values(\array_filter(\array_column($this->node->db->all('SELECT posting_key FROM {bank_transaction} WHERE state_id = ? AND case_id = ?', [$state->id, $caseId]), 'posting_key'), static fn (string $key): bool => \str_starts_with($key, $prefix)));
    }

    // Vormerkungen

    /**
     * Merkt einen Betrag vor. Dieselbe Kennung merkt nur einmal vor, nach einer Freigabe darf sie neu verwendet werden.
     *
     * @param string $id frei gewählte Kennung, etwa `payment:<Vorgang>`
     * @param array{text?: string, case?: string, meta?: array<string, mixed>} $info
     */
    public function hold(State $state, string $id, string $number, string $asset, string|BigDecimal $amount, array $info = []): void
    {
        $number = self::normalize($number);
        $amount = Num::of($amount);
        if (!$amount->isPositive()) {
            throw new ProtocolError('invalid_data', 'Der Betrag muss größer als null sein.', ['field' => 'amount']);
        }
        $this->bank->keeper()->assertOwn($state);
        $this->node->db->transaction(function () use ($state, $id, $number, $asset, $amount, $info): void {
            $this->lock($state, [$number]);
            $known = $this->findHold($state, $id);
            if ($known !== null && $known['status'] !== 'released') {
                return;
            }
            if ($known !== null) {
                // Ein zweiter Versuch nach einer Freigabe beginnt von vorn.
                $this->node->db->delete('bank_hold', ['state_id' => $state->id, 'id' => $id]);
            }
            $account = $this->get($state, $number);
            $row = $this->node->db->one('SELECT amount, held FROM {bank_balance} WHERE state_id = ? AND account = ? AND asset = ?', [$state->id, $number, $asset]);
            $current = Num::of($row['amount'] ?? '0');
            $held = Num::of($row['held'] ?? '0')->plus($amount);
            $this->check($account, $asset, $amount->negated(), $current, $held);
            $this->node->db->insert('bank_hold', [
                'state_id' => $state->id, 'id' => $id, 'account' => $number, 'asset' => $asset, 'amount' => Num::plain($amount), 'status' => 'active', 'text' => \mb_substr($info['text'] ?? '', 0, 250),
                'meta' => ($info['meta'] ?? []) ?: null, 'case_id' => $info['case'] ?? null, 'created_at' => $this->node->clock->now(),
            ]);
            $this->writeBalance($state, $number, $asset, $current, $held, $row !== null);
        });
    }

    /** Gibt eine Vormerkung frei. @return bool ob sie noch offen war */
    public function release(State $state, string $id): bool
    {
        return $this->node->db->transaction(function () use ($state, $id): bool {
            $hold = $this->findHold($state, $id);
            if ($hold === null) {
                return false;
            }
            $this->lock($state, [$hold['account']]);
            $hold = $this->findHold($state, $id);
            if ($hold['status'] !== 'active') {
                return false;
            }
            $row = $this->node->db->one('SELECT amount, held FROM {bank_balance} WHERE state_id = ? AND account = ? AND asset = ?', [$state->id, $hold['account'], $hold['asset']]);
            $this->writeBalance($state, $hold['account'], $hold['asset'], Num::of($row['amount']), Num::of($row['held'])->minus(Num::of($hold['amount'])), true);
            $this->node->db->update('bank_hold', ['status' => 'released', 'closed_at' => $this->node->clock->now()], ['state_id' => $state->id, 'id' => $id]);

            return true;
        });
    }

    /** @return array<string, mixed>|null */
    public function findHold(State $state, string $id): ?array
    {
        $row = $this->node->db->one('SELECT * FROM {bank_hold} WHERE state_id = ? AND id = ?', [$state->id, $id]);
        if ($row !== null) {
            $row['meta'] = Codec::stored($row['meta']);
        }

        return $row;
    }

    /** @param list<string> $ids @return list<array<string, mixed>> */
    private function activeHolds(State $state, array $ids): array
    {
        return \array_values(\array_filter(\array_map(fn (string $id): ?array => $this->findHold($state, $id), $ids), static fn (?array $h): bool => $h !== null && $h['status'] === 'active'));
    }

    /** Offene Vormerkungen eines Kontos. @return list<array<string, mixed>> */
    public function holds(State $state, string $number): array
    {
        return $this->node->db->all("SELECT * FROM {bank_hold} WHERE state_id = ? AND account = ? AND status = 'active' ORDER BY created_at, id", [$state->id, self::normalize($number)]);
    }

    // Auskunft

    /**
     * Umsätze eines Kontos, neueste zuerst.
     *
     * @param array{asset?: string, from?: int, to?: int} $filter
     * @return list<array<string, mixed>> mit `counterparts`: übrige Konten desselben Satzes
     */
    public function statement(State $state, string $number, array $filter = [], int $limit = 50, int $offset = 0): array
    {
        $where = ['e.state_id = ?', 'e.account = ?'];
        $params = [$state->id, self::normalize($number)];
        foreach (['asset' => 'e.asset = ?', 'from' => 'e.at >= ?', 'to' => 'e.at <= ?'] as $key => $condition) {
            if (isset($filter[$key])) {
                $where[] = $condition;
                $params[] = $filter[$key];
            }
        }
        $rows = $this->node->db->all(
            'SELECT e.*, t.kind, t.text, t.actor, t.case_id, t.posting_key FROM {bank_entry} e JOIN {bank_transaction} t ON t.state_id = e.state_id AND t.id = e.transaction_id WHERE '
            . \implode(' AND ', $where) . " ORDER BY e.id DESC LIMIT {$limit} OFFSET {$offset}",
            $params
        );
        $others = [];
        foreach (\array_chunk(\array_values(\array_unique(\array_column($rows, 'transaction_id'))), 500) as $part) {
            foreach ($this->node->db->all(
                'SELECT DISTINCT transaction_id, account FROM {bank_entry} WHERE state_id = ? AND transaction_id IN (' . \implode(',', \array_fill(0, \count($part), '?')) . ') AND account <> ?',
                [$state->id, ...$part, self::normalize($number)]
            ) as $other) {
                $others[$other['transaction_id']][] = $other['account'];
            }
        }

        return \array_map(static fn (array $row): array => $row + ['counterparts' => $others[$row['transaction_id']] ?? []], $rows);
    }

    /** Bestand eines Kontos unmittelbar vor einem Zeitpunkt. */
    public function balanceAt(State $state, string $number, string $asset, int $before): string
    {
        return (string)($this->node->db->value(
            'SELECT balance_after FROM {bank_entry} WHERE state_id = ? AND account = ? AND asset = ? AND at < ? ORDER BY id DESC LIMIT 1',
            [$state->id, self::normalize($number), $asset, $before]
        ) ?? '0');
    }

    /**
     * Prüft das ganze Buch: Bestände je Wert, Buchungen je Wert und Vormerkungen. Leer bedeutet in Ordnung.
     *
     * @return list<string> gefundene Fehler
     */
    public function audit(State $state): array
    {
        $errors = [];
        $balances = [];
        $sums = [];
        foreach ($this->node->db->all('SELECT account, asset, amount, held FROM {bank_balance} WHERE state_id = ?', [$state->id]) as $row) {
            $balances[$row['account']][$row['asset']] = $row;
            $sums[$row['asset']] = ($sums[$row['asset']] ?? BigDecimal::zero())->plus(Num::of($row['amount']));
        }
        foreach ($sums as $asset => $sum) {
            if (!$sum->isZero()) {
                $errors[] = "Die Bestände in {$asset} ergeben {$sum} statt null.";
            }
        }
        $booked = [];
        $transactions = [];
        for ($last = 0; ($rows = $this->node->db->all('SELECT id, transaction_id, account, asset, amount FROM {bank_entry} WHERE state_id = ? AND id > ? ORDER BY id LIMIT 2000', [$state->id, $last])) !== []; $last = (int)\end($rows)['id']) {
            foreach ($rows as $row) {
                $amount = Num::of($row['amount']);
                $booked[$row['account']][$row['asset']] = ($booked[$row['account']][$row['asset']] ?? BigDecimal::zero())->plus($amount);
                $sum = ($transactions[$row['transaction_id'] . ' ' . $row['asset']] ?? BigDecimal::zero())->plus($amount);
                if ($sum->isZero()) {
                    unset($transactions[$row['transaction_id'] . ' ' . $row['asset']]);
                } else {
                    $transactions[$row['transaction_id'] . ' ' . $row['asset']] = $sum;
                }
            }
        }
        foreach ($transactions as $key => $sum) {
            $errors[] = "Der Buchungssatz {$key} ergibt {$sum} statt null.";
        }
        $held = [];
        foreach ($this->node->db->all("SELECT account, asset, amount FROM {bank_hold} WHERE state_id = ? AND status = 'active'", [$state->id]) as $row) {
            $held[$row['account']][$row['asset']] = ($held[$row['account']][$row['asset']] ?? BigDecimal::zero())->plus(Num::of($row['amount']));
        }
        foreach ($balances as $account => $assets) {
            foreach ($assets as $asset => $row) {
                if (!Num::of($row['amount'])->isEqualTo($booked[$account][$asset] ?? BigDecimal::zero())) {
                    $errors[] = "Der Bestand von {$account} in {$asset} passt nicht zu den Buchungen.";
                }
                if (!Num::of($row['held'])->isEqualTo($held[$account][$asset] ?? BigDecimal::zero())) {
                    $errors[] = "Die Vormerkungen von {$account} in {$asset} passen nicht zusammen.";
                }
            }
        }

        return $errors;
    }
}
