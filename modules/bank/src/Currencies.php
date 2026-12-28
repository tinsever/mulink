<?php

declare(strict_types=1);

namespace MuLink\Bank;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use MuLink\Crypto\KeyLog;
use MuLink\Events\Issuer;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Währungen, Geldschöpfung, Wechselkurse und Umtausch.
 *
 * Ein Kurs heißt immer: 1 Einheit `base` kostet `rate` Einheiten `quote`.
 */
final class Currencies
{
    public const MODES = ['fixed' => 'Fest: gilt, bis die Zentralbank ihn ändert', 'market' => 'Markt: folgt täglich der Nachfrage beim Umtausch', 'partner' => 'Vom Partner: übernimmt dessen veröffentlichten Kurs'];
    /** Größte Abweichung je Tag in Prozent, die ein Partnerkurs ohne die Zentralbank haben darf. */
    public const JUMP = 20;
    private const HIGHEST = '1000000000';
    public const SOURCES = ['central_bank' => 'Zentralbank', 'market' => 'Markt', 'partner' => 'Partner'];

    /** @var list<callable> */
    private array $closers = [];

    public function __construct(private readonly Node $node, private readonly Bank $bank)
    {
    }

    /** @return array<string, array<string, mixed>> nach Wertkennung */
    public function all(State $state): array
    {
        return $this->bank->once('currencies:' . $state->id, fn (): array => \array_column($this->node->db->all('SELECT * FROM {bank_currency} WHERE state_id = ? ORDER BY main DESC, issuer = ? DESC, code', [$state->id, $state->id]), null, 'asset'));
    }

    /** @return array<string, mixed>|null */
    public function find(State $state, string $asset): ?array
    {
        return $this->bank->isReading() ? $this->all($state)[$asset] ?? null : $this->node->db->one('SELECT * FROM {bank_currency} WHERE state_id = ? AND asset = ?', [$state->id, $asset]);
    }

    /** Wertkennung der Hauptwährung, leer ohne eigene Währung. */
    public function main(State $state): string
    {
        return $this->bank->once('main:' . $state->id, fn (): string => (string)($this->node->db->value('SELECT asset FROM {bank_currency} WHERE state_id = ? AND main = 1', [$state->id]) ?? ''));
    }

    public function decimals(State $state, string $asset): int
    {
        return (int)($this->find($state, $asset)['decimals'] ?? 2);
    }

    /** Legt eine eigene Währung an oder ändert Name und Nachkommastellen. */
    public function define(State $state, string $code, string $name, int $decimals): string
    {
        $code = \strtoupper(\trim($code));
        if (\preg_match('/^[A-Z][A-Z0-9]{1,7}$/', $code) !== 1) {
            throw new UserError('Das Kürzel braucht 2 bis 8 Großbuchstaben oder Ziffern und beginnt mit einem Buchstaben, etwa TAL.', 'code');
        }
        if (\trim($name) === '' || \mb_strlen($name) > 60) {
            throw new UserError('Bitte gib einen Namen mit höchstens 60 Zeichen an, etwa Taler.', 'name');
        }
        if ($decimals < 0 || $decimals > 4) {
            throw new UserError('Möglich sind 0 bis 4 Nachkommastellen.', 'decimals');
        }
        $asset = $code . '@' . $state->id;
        $known = $this->find($state, $asset);
        if ($known !== null) {
            if ($decimals < (int)$known['decimals'] && $this->node->db->value('SELECT 1 FROM {bank_entry} WHERE state_id = ? AND asset = ? LIMIT 1', [$state->id, $asset]) !== null) {
                throw new UserError('Mit dieser Währung wurde schon gebucht. Weniger Nachkommastellen sind deshalb nicht mehr möglich.', 'decimals');
            }
            $this->node->db->update('bank_currency', ['name' => \trim($name), 'decimals' => $decimals], ['state_id' => $state->id, 'asset' => $asset]);

            return $asset;
        }
        $this->node->db->insert('bank_currency', [
            'state_id' => $state->id, 'asset' => $asset, 'code' => $code, 'issuer' => $state->id, 'name' => \trim($name), 'decimals' => $decimals, 'main' => $this->main($state) === '', 'accepted' => true,
            'created_at' => $this->node->clock->now(),
        ]);

        return $asset;
    }

    public function setMain(State $state, string $asset): void
    {
        if (($this->find($state, $asset)['issuer'] ?? '') !== $state->id) {
            throw new UserError('Hauptwährung kann nur eine eigene Währung sein.');
        }
        $this->node->db->transaction(function () use ($state, $asset): void {
            $this->node->db->update('bank_currency', ['main' => false], ['state_id' => $state->id]);
            $this->node->db->update('bank_currency', ['main' => true], ['state_id' => $state->id, 'asset' => $asset]);
        });
    }

    /** Merkt sich eine fremde Währung. Angaben ihres Staates überschreiben Vermutungen. */
    public function learn(State $state, string $asset, ?string $name = null, ?int $decimals = null): void
    {
        [$code, $issuer] = Money::parts($asset);
        if (!Money::isCurrency($asset) || $issuer === $state->id) {
            return;
        }
        $set = \array_filter(['name' => $name === null ? null : \mb_substr($name, 0, 60), 'decimals' => $decimals === null ? null : \max(0, \min(4, $decimals))], static fn ($v): bool => $v !== null);
        $new = $this->node->db->insertIfMissing('bank_currency', $set + [
            'state_id' => $state->id, 'asset' => $asset, 'code' => $code, 'issuer' => $issuer, 'name' => $code, 'decimals' => 2, 'main' => false, 'accepted' => true, 'created_at' => $this->node->clock->now(),
        ]);
        // Solange hier feinere Beträge liegen, bleiben die Stellen. Sonst ließe sich der Rest nicht mehr überweisen.
        if (!$new && isset($set['decimals']) && $set['decimals'] < $this->decimals($state, $asset) && $this->hasFiner($state, $asset, $set['decimals'])) {
            unset($set['decimals']);
        }
        if (!$new && $set !== []) {
            $this->node->db->update('bank_currency', $set, ['state_id' => $state->id, 'asset' => $asset]);
        }
    }

    /** Liegt auf einem Konto ein Betrag mit mehr Nachkommastellen? */
    private function hasFiner(State $state, string $asset, int $decimals): bool
    {
        foreach ($this->node->db->all('SELECT amount FROM {bank_balance} WHERE state_id = ? AND asset = ?', [$state->id, $asset]) as $row) {
            if (Num::scale($row['amount']) > $decimals) {
                return true;
            }
        }

        return false;
    }

    public function setAccepted(State $state, string $asset, bool $accepted): void
    {
        $this->node->db->update('bank_currency', ['accepted' => $accepted], ['state_id' => $state->id, 'asset' => $asset]);
    }

    /** Nimmt der Staat Zahlungen in dieser Währung an? Eigene immer, fremde außer bei ausdrücklicher Sperre. */
    public function isAccepted(State $state, string $asset): bool
    {
        [, $issuer] = Money::parts($asset);

        return $issuer === $state->id ? $this->find($state, $asset) !== null : (bool)($this->find($state, $asset)['accepted'] ?? true);
    }

    /** Kennt dieser Staat noch eine andere Währung mit demselben Kürzel? Dann muss der Name des Staates dabeistehen. */
    public function isAmbiguous(State $state, string $asset): bool
    {
        [$code, $issuer] = Money::parts($asset);
        // Die eigene Währung erkennt jeder, erklärt wird die fremde.
        return $issuer !== $state->id && \array_filter($this->all($state), static fn (array $c): bool => $c['code'] === $code && $c['asset'] !== $asset) !== [];
    }

    /** Auswahl für Geldfelder. @return array<string, string> */
    public function options(State $state): array
    {
        $options = [];
        foreach ($this->all($state) as $asset => $currency) {
            $options[$asset] = $currency['code'] . ($currency['issuer'] === $state->id ? '' : ' (' . $this->node->discovery()->name($currency['issuer']) . ')');
        }

        return $options;
    }

    // Geldmenge

    /**
     * Schafft oder vernichtet Geld. Der Gegenposten bleibt für immer auf dem Konto „Geldschöpfung“ sichtbar.
     *
     * @param string $amount positiv: neues Geld auf das Konto, negativ: Geld vom Konto einziehen
     */
    public function issue(State $state, Actor $actor, string $asset, string $account, string $amount, string $reason, ?string $key = null): void
    {
        $currency = $this->find($state, $asset);
        if ($currency === null || $currency['issuer'] !== $state->id) {
            throw new UserError('Die Zentralbank kann nur eigenes Geld schaffen.', 'amount');
        }
        if (Num::of($amount)->isZero() || Num::scale($amount) > (int)$currency['decimals']) {
            throw new UserError('Der Betrag passt nicht zur Währung.', 'amount');
        }
        if (\trim($reason) === '') {
            throw new UserError('Bitte gib einen Grund an. Alle können ihn später nachlesen.', 'reason');
        }
        $central = $this->bank->banks()->central($state) ?? throw new UserError('Richte zuerst eine Zentralbank ein.');
        $target = $this->bank->ledger()->get($state, $account);
        $source = $this->bank->ledger()->internal($state, $central->id, 'issue');
        $this->bank->ledger()->post($state, 'issue:' . ($key ?? Codec::uuid()), [
            ['account' => $source->number, 'asset' => $asset, 'amount' => Num::of($amount)->negated()],
            ['account' => $target->number, 'asset' => $asset, 'amount' => $amount],
        ], ['kind' => 'issue', 'text' => $reason, 'actor' => $actor->label]);
    }

    /** Alles Geld, das im Staat entstanden ist: von der Zentralbank geschaffen oder durch überzogene Konten. */
    public function supply(State $state, string $asset): string
    {
        $origin = $this->origin($state, $asset);

        return Num::plain(Num::of($origin['issued'])->plus(Num::of($origin['overdrawn'])));
    }

    /**
     * Woher das Guthaben auf den Konten der Kunden kommt. Die vier Teile ergeben zusammen immer genau dieses Guthaben.
     *
     * @return array{issued: string, overdrawn: string, exchanged: string, abroad: string, total: string}
     *         issued: Zentralbank, overdrawn: überzogene Konten, exchanged: Umtausch, abroad: Zahlungen aus dem Ausland samt Ausgleich der Banken
     */
    public function origin(State $state, string $asset): array
    {
        $sums = \array_fill_keys(['issued', 'overdrawn', 'exchanged', 'abroad', 'total'], BigDecimal::zero());
        // Zusammengezählt wird hier, weil Beträge als Text gespeichert sind und die Datenbank sie nicht genau addiert.
        foreach ($this->node->db->all("SELECT a.kind, a.holder_id, a.bank_id, b.amount FROM {bank_balance} b JOIN {bank_account} a ON a.state_id = b.state_id AND a.number = b.account WHERE b.state_id = ? AND b.asset = ? AND b.amount <> '0'", [$state->id, $asset]) as $row) {
            $amount = Num::of($row['amount']);
            if ($this->bank->kinds()->get($row['kind'], $row['holder_id'] !== $row['bank_id'])->customer) {
                $part = $amount->isNegative() ? 'overdrawn' : 'total';
                $sums[$part] = $sums[$part]->plus($amount->abs());
                continue;
            }
            $part = ['issue' => 'issued', 'exchange' => 'exchanged'][$row['kind']] ?? 'abroad';
            $sums[$part] = $sums[$part]->minus($amount);
        }

        return \array_map(Num::plain(...), $sums);
    }

    // Kurse

    /** @return list<array<string, mixed>> */
    public function pairs(State $state): array
    {
        return $this->node->db->all('SELECT * FROM {bank_pair} WHERE state_id = ? ORDER BY base, quote', [$state->id]);
    }

    /** @return array<string, mixed>|null */
    public function pair(State $state, string $base, string $quote): ?array
    {
        return $this->node->db->one('SELECT * FROM {bank_pair} WHERE state_id = ? AND base = ? AND quote = ?', [$state->id, $base, $quote]);
    }

    /** @param string $spread Aufschlag der Bank in Prozent, @param string $step größte Änderung je Tag in Prozent bei Marktkursen */
    public function configurePair(State $state, string $base, string $quote, string $mode, string $spread = '0', string $step = '2'): void
    {
        if (!isset(self::MODES[$mode])) {
            throw new UserError('Bitte wähle, wie der Kurs entsteht.', 'mode');
        }
        foreach (['spread' => $spread, 'step' => $step] as $field => $value) {
            if (Num::of($value)->isNegative() || Num::of($value)->isGreaterThan(50)) {
                throw new UserError('Möglich sind 0 bis 50 Prozent.', $field);
            }
        }
        $this->ensurePair($state, $base, $quote);
        $this->node->db->update('bank_pair', ['mode' => $mode, 'spread' => Num::plain($spread), 'step' => Num::plain($step)], ['state_id' => $state->id, 'base' => $base, 'quote' => $quote]);
    }

    private function ensurePair(State $state, string $base, string $quote): void
    {
        if ($base === $quote || $this->find($state, $base) === null || $this->find($state, $quote) === null) {
            throw new UserError('Bitte wähle zwei verschiedene Währungen.', 'quote');
        }
        $this->node->db->insertIfMissing('bank_pair', ['state_id' => $state->id, 'base' => $base, 'quote' => $quote, 'rate' => '', 'mode' => 'fixed', 'spread' => '0', 'step' => '2', 'updated_at' => 0]);
    }

    /**
     * Setzt einen Kurs, hält ihn im Verlauf fest und veröffentlicht ihn. Auch andere Module melden Kurse hier.
     * Gilt für die Gegenrichtung ein eigener Kurs und ergäbe Hin- und Rücktausch jetzt einen Gewinn, zieht dieser mit.
     *
     * @param string $source central_bank, market oder partner
     */
    public function setRate(State $state, string $base, string $quote, string $rate, string $source, string $actor = '', bool $publish = true): void
    {
        $value = Num::of($rate);
        if (!$value->isPositive() || $value->isGreaterThan(self::HIGHEST)) {
            throw new UserError('Der Kurs muss größer als null sein.', 'rate');
        }
        $rate = Num::plain(Num::round($value, 8));
        if ($rate === '0') {
            throw new UserError('Der Kurs ist zu klein.', 'rate');
        }
        $this->ensurePair($state, $base, $quote);
        $this->node->db->transaction(function () use ($state, $base, $quote, $rate, $source, $actor): void {
            $now = $this->node->clock->now();
            $this->node->db->update('bank_pair', ['rate' => $rate, 'updated_at' => $now], ['state_id' => $state->id, 'base' => $base, 'quote' => $quote]);
            $this->node->db->insert('bank_rate', ['state_id' => $state->id, 'origin' => $state->id, 'base' => $base, 'quote' => $quote, 'rate' => $rate, 'source' => $source, 'actor' => \mb_substr($actor, 0, 200), 'at' => $now]);
            if ($this->contradicts($state, $base, $quote)) {
                // Abgerundet, damit auch der letzte Bruchteil keinen Gewinn ergibt.
                $back = Num::floor(Num::div(1, $rate, 14), 8);
                $back = Num::plain($back->isZero() ? '0.00000001' : $back);
                $this->node->db->update('bank_pair', ['rate' => $back, 'updated_at' => $now], ['state_id' => $state->id, 'base' => $quote, 'quote' => $base]);
                $this->node->db->insert('bank_rate', ['state_id' => $state->id, 'origin' => $state->id, 'base' => $quote, 'quote' => $base, 'rate' => $back, 'source' => $source, 'actor' => \mb_substr($actor, 0, 200), 'at' => $now]);
            }
        });
        if ($publish) {
            $this->bank->soon($state, 'publish-rates', ['base' => $base]);
            if ($this->pair($state, $quote, $base) !== null) {
                $this->bank->soon($state, 'publish-rates', ['base' => $quote]);
            }
        }
    }

    /** Ergäben beide Richtungen nacheinander mehr Geld, als man am Anfang hatte? */
    private function contradicts(State $state, string $base, string $quote): bool
    {
        $there = $this->pair($state, $base, $quote)['rate'] ?? '';
        $back = $this->pair($state, $quote, $base)['rate'] ?? '';

        return $there !== '' && $back !== '' && Num::of($there)->multipliedBy($back)->isGreaterThan(1);
    }

    /** Veröffentlicht alle Kurse einer eigenen Währung als Ereignis `economy.rate`. */
    public function publish(State $state, string $base): void
    {
        $central = $this->bank->banks()->central($state);
        $currency = $this->find($state, $base);
        if ($central === null || $currency === null || $currency['issuer'] !== $state->id) {
            return;
        }
        $rates = [];
        foreach ($this->pairs($state) as $pair) {
            if ($pair['base'] === $base && $pair['rate'] !== '') {
                [$code, $issuer] = Money::parts($pair['quote']);
                $rates[] = ['currency' => $code, 'issuer' => $issuer, 'rate' => $pair['rate'], 'mode' => $pair['mode'] === 'market' ? 'market' : 'central_bank'];
            }
        }
        $text = \implode(', ', \array_map(fn (array $r): string => \str_replace('.', ',', $r['rate']) . ' ' . $r['currency'], $rates));
        $this->node->events()->publish($state, Actor::system($central->name), $central, 'economy.rate', "Wechselkurs {$currency['name']}", $text === '' ? "Währung {$currency['name']} ({$currency['code']})" : "1 {$currency['code']} = {$text}", [
            'currency' => ['code' => $currency['code'], 'issuer' => $state->id, 'name' => $currency['name'], 'decimals' => (int)$currency['decimals']], 'rates' => $rates,
        ]);
    }

    /** Liest ein fremdes Ereignis `economy.rate`. Unbrauchbare Angaben werden übergangen. @param array<string, mixed> $event */
    public function import(State $state, array $event): void
    {
        $data = $event['data'];
        $code = $data['currency']['code'] ?? null;
        if (!Issuer::isValid($event) || !\is_string($code) || ($data['currency']['issuer'] ?? null) !== $event['origin'] || !Money::isCurrency($code . '@' . $event['origin'])) {
            return;
        }
        $base = $code . '@' . $event['origin'];
        $this->learn($state, $base, \is_string($data['currency']['name'] ?? null) ? $data['currency']['name'] : null, \is_int($data['currency']['decimals'] ?? null) ? $data['currency']['decimals'] : null);
        foreach (\array_slice((array)($data['rates'] ?? []), 0, 100) as $item) {
            $rate = \is_array($item) ? ($item['rate'] ?? null) : null;
            if (!\is_string($rate) || \preg_match('/^\d{1,10}(\.\d{1,10})?$/', $rate) !== 1 || !Num::of($rate)->isPositive() || !\is_string($item['currency'] ?? null) || !KeyLog::isStateId($item['issuer'] ?? null)) {
                continue;
            }
            $quote = $item['currency'] . '@' . $item['issuer'];
            if (!Money::isCurrency($quote)) {
                continue;
            }
            $waiting = $this->offered($state, $quote, $base) !== null;
            $this->node->db->insert('bank_rate', ['state_id' => $state->id, 'origin' => $event['origin'], 'base' => $base, 'quote' => $quote, 'rate' => Num::plain($rate), 'source' => 'partner', 'actor' => \mb_substr((string)($event['source']['name'] ?? ''), 0, 200), 'at' => $this->node->clock->now()]);
            $own = $this->pair($state, $quote, $base);
            $new = self::inverse($rate);
            // Folgen sich zwei Staaten gegenseitig, endet der Austausch, sobald sich nichts mehr ändert.
            if ($own === null || $own['mode'] !== 'partner' || $new === null || $new === $own['rate']) {
                continue;
            }
            if ($this->jumps($state, $quote, $base, $new)) {
                $central = $this->bank->banks()->central($state);
                if (!$waiting && $central !== null) {
                    $this->bank->tellBank($state, $central->id, 'bank.central', "Kurssprung bei {$code}", 'Der Partner meldet einen Kurs, der um mehr als ' . self::JUMP . ' Prozent vom bisherigen abweicht. Es gilt weiter der bisherige, bis du den neuen übernimmst.', 'bank/waehrung');
                }
                continue;
            }
            $this->setRate($state, $quote, $base, $new, 'partner', (string)($event['source']['name'] ?? ''));
        }
    }

    /** Der Kurs aus der Gegenrichtung, null: nicht mehr darstellbar. */
    private static function inverse(string $rate): ?string
    {
        $value = Num::div(1, $rate, 8);

        return $value->isZero() || $value->isGreaterThan(self::HIGHEST) ? null : Num::plain($value);
    }

    /**
     * Weicht ein gemeldeter Kurs zu stark ab? Verglichen wird mit dem Kurs vor 24 Stunden oder mit dem letzten, den die
     * Zentralbank selbst bestätigt hat. So führen auch viele kleine Schritte an einem Tag nicht weit.
     */
    private function jumps(State $state, string $base, string $quote, string $rate): bool
    {
        $where = 'SELECT rate FROM {bank_rate} WHERE state_id = ? AND origin = ? AND base = ? AND quote = ?';
        $key = [$state->id, $state->id, $base, $quote];
        $before = $this->node->db->value($where . " AND (source = 'central_bank' OR at <= ?) ORDER BY at DESC, id DESC LIMIT 1", [...$key, $this->node->clock->now() - 86400])
            ?? $this->node->db->value($where . ' ORDER BY at, id LIMIT 1', $key);
        if (!\is_string($before)) {
            return false;
        }
        [$low, $high] = Num::of($before)->isLessThan($rate) ? [$before, $rate] : [$rate, $before];

        return Num::of($high)->multipliedBy(100)->isGreaterThan(Num::of($low)->multipliedBy(100 + self::JUMP));
    }

    /**
     * Der Kurs, den der Partner zuletzt gemeldet hat, wenn er noch nicht gilt.
     *
     * @return array{rate: string, at: int}|null aus Sicht dieses Staates: 1 base = rate quote
     */
    public function offered(State $state, string $base, string $quote): ?array
    {
        $pair = $this->pair($state, $base, $quote);
        $last = $pair === null || $pair['mode'] !== 'partner' ? [] : $this->history($state, $quote, $base, 1, Money::parts($quote)[1]);
        $rate = $last === [] ? null : self::inverse($last[0]['rate']);

        return $rate === null || $rate === $pair['rate'] || (int)$last[0]['at'] < (int)$pair['updated_at'] ? null : ['rate' => $rate, 'at' => (int)$last[0]['at']];
    }

    /** Übernimmt den gemeldeten Kurs des Partners, auch bei einem großen Sprung. */
    public function adopt(State $state, string $base, string $quote, string $actor): void
    {
        $offered = $this->offered($state, $base, $quote) ?? throw new UserError('Der Partner hat keinen neuen Kurs gemeldet.');
        $this->setRate($state, $base, $quote, $offered['rate'], 'central_bank', $actor);
    }

    /** Kurs zwischen zwei Währungen, notfalls über die Hauptwährung. null: kein Kurs bekannt */
    public function rate(State $state, string $from, string $to): ?BigDecimal
    {
        if ($from === $to) {
            return BigDecimal::one();
        }
        $direct = $this->directRate($state, $from, $to);
        $main = $this->main($state);
        if ($direct !== null || $main === '' || $from === $main || $to === $main) {
            return $direct;
        }
        $first = $this->directRate($state, $from, $main);
        $second = $this->directRate($state, $main, $to);

        return $first === null || $second === null ? null : $first->multipliedBy($second);
    }

    private function directRate(State $state, string $from, string $to): ?BigDecimal
    {
        $rate = $this->pair($state, $from, $to)['rate'] ?? '';
        $inverse = $this->pair($state, $to, $from)['rate'] ?? '';
        $back = $inverse === '' ? null : Num::div(1, $inverse, 14);
        if ($rate === '') {
            return $back;
        }

        // Ältere Kurse können sich widersprechen. Dann gilt der ungünstigere, sonst entstünde beim Hin- und Rücktausch Geld.
        return $back === null ? Num::of($rate) : Num::min(Num::of($rate), $back);
    }

    /** Umgerechneter Betrag zum Mittelkurs, gerundet auf die Zielwährung. null: kein Kurs bekannt */
    public function convert(State $state, string|BigDecimal $amount, string $from, string $to): ?string
    {
        $rate = $this->rate($state, $from, $to);

        return $rate === null ? null : Num::plain(Num::round(Num::of($amount)->multipliedBy($rate), $this->decimals($state, $to)));
    }

    /** In der Hauptwährung, null ohne Kurs oder ohne Hauptwährung. */
    public function inMain(State $state, string|BigDecimal $amount, string $asset): ?string
    {
        $main = $this->main($state);

        return $main === '' ? null : $this->convert($state, $amount, $asset, $main);
    }

    /** Aufschlag der Bank in Prozent. */
    private function spread(State $state, string $from, string $to): string
    {
        return (string)($this->pair($state, $from, $to)['spread'] ?? $this->pair($state, $to, $from)['spread'] ?? '0');
    }

    /** Was der Kunde für `$amount` in `$from` bekommt, abzüglich Aufschlag. */
    public function sell(State $state, string $amount, string $from, string $to): string
    {
        $rate = $this->rate($state, $from, $to) ?? throw $this->noRate($from, $to);
        $gross = Num::of($amount)->multipliedBy($rate);

        return Num::plain(Num::floor(Num::round($gross->minus($gross->multipliedBy($this->spread($state, $from, $to))->dividedBy(100, 14, RoundingMode::HALF_UP)), 8), $this->decimals($state, $to)));
    }

    /** Was der Kunde in `$from` zahlt, um genau `$amount` in `$to` zu bekommen, zuzüglich Aufschlag. */
    public function cost(State $state, string $amount, string $from, string $to): string
    {
        $rate = $this->rate($state, $to, $from) ?? throw $this->noRate($from, $to);
        $gross = Num::of($amount)->multipliedBy($rate);

        return Num::plain(Num::round($gross->plus($gross->multipliedBy($this->spread($state, $from, $to))->dividedBy(100, 14, RoundingMode::HALF_UP)), 8)->toScale($this->decimals($state, $from), RoundingMode::CEILING));
    }

    private function noRate(string $from, string $to): ProtocolError
    {
        return new ProtocolError('rejected_by_policy', 'Für den Umtausch von ' . Money::parts($from)[0] . ' in ' . Money::parts($to)[0] . ' gibt es keinen Kurs. Die Zentralbank kann einen festlegen.');
    }

    /** Buchungszeilen eines Umtauschs auf einem Konto. @return list<array{account: string, asset: string, amount: BigDecimal}> */
    public function exchangeLines(State $state, Account $account, string $from, string $sold, string $to, string $bought): array
    {
        $bank = $this->bank->ledger()->internal($state, $account->bankId, 'exchange')->number;

        return [
            ['account' => $account->number, 'asset' => $from, 'amount' => Num::of($sold)->negated()], ['account' => $bank, 'asset' => $from, 'amount' => Num::of($sold)],
            ['account' => $bank, 'asset' => $to, 'amount' => Num::of($bought)->negated()], ['account' => $account->number, 'asset' => $to, 'amount' => Num::of($bought)],
        ];
    }

    /**
     * Merkt eine Zahlung auf einem Konto vor. Liegt die Währung dort nicht, wird die Hauptwährung des Kontos belastet und
     * erst mit der Buchung getauscht.
     *
     * @param array{amount: string, currency: string, issuer: string} $money
     * @param array{text?: string, case?: string} $info
     * @param string $source Währung, die belastet wird, leer: die passende
     */
    public function hold(State $state, string $id, Account $account, array $money, array $info = [], string $source = ''): void
    {
        $asset = Money::asset($money);
        [$source, $amount] = $this->charge($state, $account, $money, $source);
        $this->bank->ledger()->hold($state, $id, $account->number, $source, $amount, $info + ['meta' => $source === $asset ? [] : ['bought' => $money['amount'], 'asset' => $asset]]);
    }

    /**
     * Welche Währung ein Konto für eine Zahlung hergibt und wie viel davon.
     *
     * @param array{amount: string, currency: string, issuer: string} $money
     * @return array{string, string} Währung und Betrag
     */
    public function charge(State $state, Account $account, array $money, string $source = ''): array
    {
        $asset = Money::asset($money);
        if ($source === '') {
            $source = $asset === $account->currency || $this->bank->ledger()->covers($state, $account->number, $asset, $money['amount']) || $this->rate($state, $account->currency, $asset) === null ? $asset : $account->currency;
        }

        return [$source, $source === $asset ? $money['amount'] : $this->cost($state, $money['amount'], $source, $asset)];
    }

    /**
     * Buchungszeilen für den Umtausch, den eine Zahlung ohne Vormerkung braucht, etwa beim Nachholen nach einer Rücksicherung.
     *
     * @param array{amount: string, currency: string, issuer: string} $money
     * @return list<array{account: string, asset: string, amount: BigDecimal}>
     */
    public function neededExchange(State $state, Account $account, array $money): array
    {
        [$source, $amount] = $this->charge($state, $account, $money);

        return $source === Money::asset($money) ? [] : $this->exchangeLines($state, $account, $source, $amount, Money::asset($money), $money['amount']);
    }

    /** Buchungszeilen für den Umtausch, den `hold()` vorgesehen hat. @param array<string, mixed>|null $hold @return list<array{account: string, asset: string, amount: BigDecimal}> */
    public function heldExchange(State $state, ?array $hold): array
    {
        return isset($hold['meta']['bought']) ? $this->exchangeLines($state, $this->bank->ledger()->get($state, $hold['account']), $hold['asset'], $hold['amount'], $hold['meta']['asset'], $hold['meta']['bought']) : [];
    }

    /** Tauscht Geld auf einem Konto um. @return string erhaltener Betrag */
    public function exchange(State $state, Actor $actor, string $number, string $from, string $to, string $amount, ?string $key = null): string
    {
        $account = $this->bank->ledger()->get($state, $number);
        if (!Num::of($amount)->isPositive() || Num::scale($amount) > $this->decimals($state, $from)) {
            throw new UserError('Der Betrag passt nicht zur Währung.', 'amount');
        }
        $bought = $this->sell($state, $amount, $from, $to);
        if (!Num::of($bought)->isPositive()) {
            throw new UserError('Der Betrag ist zu klein für einen Umtausch.', 'amount');
        }
        $this->bank->ledger()->post($state, 'exchange:' . ($key ?? Codec::uuid()), $this->exchangeLines($state, $account, $from, $amount, $to, $bought), [
            'kind' => 'exchange', 'text' => 'Umtausch ' . Money::parts($from)[0] . ' in ' . Money::parts($to)[0], 'actor' => $actor->label,
        ]);

        return $bought;
    }

    /** Schließt ein anderes Modul den Tag selbst ab, ruft es `closeDay()` auf: `fn(State): bool`. */
    public function leaveDaysTo(callable $closes): void
    {
        $this->closers[] = $closes;
    }

    /** Wird im Hintergrund etwa einmal je Minute aufgerufen. Versäumte Tage holt der Lauf nach, höchstens eine Woche. */
    public function tick(State $state): void
    {
        foreach ($this->closers as $closes) {
            if ($closes($state)) {
                return;
            }
        }
        $yesterday = Days::addDays($this->bank->days()->today(), -1);
        $done = $this->lastDay($state);
        for ($day = $done === null ? $yesterday : \max(Days::addDays($done, 1), Days::addDays($yesterday, -6)); $day <= $yesterday; $day = Days::addDays($day, 1)) {
            $this->closeDay($state, $day);
        }
    }

    private function lastDay(State $state): ?string
    {
        $value = $this->node->db->value("SELECT value FROM {bank_counter} WHERE state_id = ? AND name = 'day'", [$state->id]);

        return $value === null ? null : (new \DateTimeImmutable((string)$value))->format('Y-m-d');
    }

    /** Bewegt die Marktkurse eines abgelaufenen Tages. Jeder Tag zählt einmal. */
    public function closeDay(State $state, string $day): void
    {
        $this->node->db->transaction(function () use ($state, $day): void {
            $this->node->db->lock("bank:day:{$state->id}");
            $done = $this->lastDay($state);
            if ($done !== null && $done >= $day) {
                return;
            }
            if ($this->bank->keepsBooks($state)) {
                $this->moveMarket($state, $day);
            }
            $this->node->db->insertIfMissing('bank_counter', ['state_id' => $state->id, 'name' => 'day', 'value' => 0]);
            $this->node->db->update('bank_counter', ['value' => (int)\str_replace('-', '', $day)], ['state_id' => $state->id, 'name' => 'day']);
        });
    }

    /**
     * Marktkurse eines Tages: Haben die Kunden mehr fremdes Geld gekauft als verkauft, verliert die eigene Währung,
     * höchstens um `step` Prozent.
     */
    private function moveMarket(State $state, string $day): void
    {
        $from = $this->bank->days()->dayStart($day);
        $to = $this->bank->days()->dayStart(Days::addDays($day, 1));
        foreach ($this->pairs($state) as $pair) {
            if ($pair['mode'] !== 'market' || $pair['rate'] === '') {
                continue;
            }
            $bought = BigDecimal::zero();
            $sold = BigDecimal::zero();
            foreach ($this->node->db->all("SELECT e.amount FROM {bank_entry} e JOIN {bank_account} a ON a.state_id = e.state_id AND a.number = e.account JOIN {bank_transaction} t ON t.state_id = e.state_id AND t.id = e.transaction_id WHERE e.state_id = ? AND a.kind = 'exchange' AND t.kind <> 'settlement' AND e.asset = ? AND e.at >= ? AND e.at < ?", [$state->id, $pair['quote'], $from, $to]) as $row) {
                $amount = Num::of($row['amount']);
                $amount->isNegative() ? $bought = $bought->minus($amount) : $sold = $sold->plus($amount);
            }
            $volume = $bought->plus($sold);
            if ($volume->isZero() || $bought->isEqualTo($sold)) {
                continue;
            }
            $change = Num::div($sold->minus($bought), $volume, 8)->multipliedBy(Num::of($pair['step']))->dividedBy(100, 10, RoundingMode::HALF_UP);
            $this->setRate($state, $pair['base'], $pair['quote'], (string)Num::of($pair['rate'])->multipliedBy($change->plus(1)), 'market', 'Markt');
        }
    }

    /** Verlauf eines Paars, älteste zuerst. @return list<array<string, mixed>> */
    public function history(State $state, string $base, string $quote, int $limit = 90, ?string $origin = null): array
    {
        return \array_reverse($this->node->db->all(
            "SELECT * FROM {bank_rate} WHERE state_id = ? AND base = ? AND quote = ? AND origin = ? ORDER BY at DESC, id DESC LIMIT {$limit}",
            [$state->id, $base, $quote, $origin ?? $state->id]
        ));
    }
}
