<?php

declare(strict_types=1);

namespace MuLink\Services;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\UserError;

/**
 * Mengengrenzen je Konto. Sie verhindern, dass ein einzelnes Konto die Datenbank füllt oder Partner überschwemmt.
 *
 * Behörden, der Staat und die Automatik haben keine Grenze, denn dort handelt nur, wen die Spielleitung bestellt hat.
 */
final class Quotas
{
    private const HOUR = 3600;
    private const DAY = 86400;
    private const MONTH = 2592000;

    /** So lange gilt ein Konto als neu, in Tagen. */
    public const NEW_DAYS = 7;

    /** Vorgänge der Wirtschaft entstehen beim Handeln in großer Zahl. Für sie gilt ein Vielfaches. */
    public const TRADE = 10;

    /** Ein fremder Staat bringt über seine Gäste höchstens so viel wie so viele Konten. */
    private const GUESTS = 10;

    private const MB = 1048576;

    /** @var array<string, array{title: string, help: string, limit: int, new: int, seconds: int, when?: string}> Sekunden 0: Bestand statt Zeitraum, when: nur mit diesem Bereich, siehe `Areas::applies()` */
    private array $kinds = [
        'mails' => ['title' => 'Post je Stunde', 'help' => 'Verschickte Briefe', 'limit' => 60, 'new' => 20, 'seconds' => self::HOUR, 'when' => 'mail'],
        'recipients' => ['title' => 'Empfänger je Tag', 'help' => 'Alle Empfänger aller Briefe zusammen', 'limit' => 500, 'new' => 100, 'seconds' => self::DAY, 'when' => 'mail'],
        'posts' => ['title' => 'Beiträge je Tag', 'help' => 'Nachrichten und Bekanntmachungen', 'limit' => 20, 'new' => 5, 'seconds' => self::DAY, 'when' => 'news'],
        'steps' => ['title' => 'Vorgänge je Tag', 'help' => 'Eröffnen und jeder weitere Schritt[[bank:, in der Wirtschaft gilt das Zehnfache]]', 'limit' => 500, 'new' => 100, 'seconds' => self::DAY, 'when' => 'cases'],
        'figures' => ['title' => 'Aktive Figuren', 'help' => 'Ruhende Figuren zählen nicht', 'limit' => 10, 'new' => 3, 'seconds' => 0],
        'entities' => ['title' => 'Neue Figuren und Firmen je Tag', 'help' => 'Auch wenn sie danach ruhen', 'limit' => 10, 'new' => 6, 'seconds' => self::DAY],
        'apps' => ['title' => 'Anwendungen', 'help' => 'Angeschlossene Programme insgesamt', 'limit' => 10, 'new' => 3, 'seconds' => 0],
        'files' => ['title' => 'Anhänge je Tag', 'help' => '[[mail+cases:In Post und Vorgängen]][[mail+!cases:In der Post]][[!mail+cases:In Vorgängen]]', 'limit' => 100, 'new' => 20, 'seconds' => self::DAY, 'when' => 'mail|cases'],
        'data' => ['title' => 'Speicherplatz je Tag in MB', 'help' => 'Texte und Anhänge[[mail:. Jeder Empfänger eines Briefs zählt]]', 'limit' => 50, 'new' => 10, 'seconds' => self::DAY],
        'storage' => ['title' => 'Speicherplatz in 30 Tagen in MB', 'help' => 'Texte und Anhänge', 'limit' => 300, 'new' => 40, 'seconds' => self::MONTH],
    ];

    public function __construct(private readonly Node $node)
    {
    }

    /** Ein Modul ergänzt eine eigene Grenze. */
    public function define(string $kind, string $title, string $help, int $limit, int $new, int $seconds, string $when): void
    {
        $this->kinds[$kind] = \compact('title', 'help', 'limit', 'new', 'seconds', 'when');
    }

    /** Was in einem Staat vorkommt. @return array<string, array{title: string, help: string, limit: int, new: int, seconds: int, when?: string}> */
    public function kinds(State $state): array
    {
        $areas = $this->node->areas();

        return \array_map(
            static fn (array $k): array => ['help' => $areas->text($state, $k['help'])] + $k,
            \array_filter($this->kinds, static fn (array $k): bool => !isset($k['when']) || $areas->applies($state, $k['when']))
        );
    }

    /**
     * Geltende Werte je Art, erst für alle, dann für neue Konten. null: keine Grenze.
     *
     * @return array<string, array{?int, ?int}>
     */
    public function limits(): array
    {
        $stored = $this->node->settings->get('', 'limits', []);
        $limits = [];
        foreach ($this->kinds as $kind => $k) {
            $own = \is_array($stored) && \is_array($stored[$kind] ?? null) ? \array_values($stored[$kind]) : [$k['limit'], $k['new']];
            $limits[$kind] = [\is_int($own[0] ?? null) ? $own[0] : null, \is_int($own[1] ?? null) ? $own[1] : null];
        }

        return $limits;
    }

    /** Gespeichert wird nur, was von der Vorgabe abweicht. So wirken bessere Vorgaben späterer Fassungen. @param array<string, array{?int, ?int}> $limits */
    public function save(array $limits, int $newDays): void
    {
        $stored = $this->node->settings->get('', 'limits', []);
        $stored = \is_array($stored) ? $stored : [];
        foreach ($limits as $kind => $pair) {
            $k = $this->kinds[$kind];
            unset($stored[$kind]);
            if ($pair !== [$k['limit'], $k['new']]) {
                $stored[$kind] = $pair;
            }
        }
        $this->node->settings->set('', 'limits', $stored);
        $this->node->settings->set('', 'limits_new_days', $newDays);
    }

    public function newDays(): int
    {
        return (int)$this->node->settings->get('', 'limits_new_days', self::NEW_DAYS);
    }

    /** Grenze eines Kontos, null: keine */
    private function limit(string $kind, string $account): ?int
    {
        [$limit, $new] = $this->limits()[$kind];
        $age = $this->node->accounts()->age($account);

        return $age !== null && $age < $this->newDays() * self::DAY ? $new : $limit;
    }

    /**
     * Wem eine Handlung zählt. null: niemandem, weil die Automatik, eine Behörde oder der Staat handelt.
     *
     * @param Entity|null $for für wen gehandelt wird, etwa der Absender
     */
    public function payer(Actor $actor, ?Entity $for = null): ?string
    {
        if ($actor->entity === null || $for?->isOfficial() === true || $actor->entity->isOfficial()) {
            return null;
        }

        return $actor->accountId ?? $this->node->accounts()->behind($actor->entity)[0] ?? $actor->entity->id;
    }

    /**
     * Verbraucht von mehreren Grenzen auf einmal und lehnt ab, wenn eine nicht reicht. Gehört in die Transaktion, die auch
     * die Arbeit macht, damit ein Fehlschlag nichts kostet.
     *
     * @param array<string, int> $amounts Art → Menge, bei `data` in Byte
     */
    public function spend(?string $payer, array $amounts, int $factor = 1): void
    {
        if ($payer === null) {
            return;
        }
        $this->node->db->transaction(function () use ($payer, $amounts, $factor): void {
            foreach ($amounts as $kind => $amount) {
                // Der Tag begrenzt den Schwall, der Monat das Wachstum.
                foreach ($kind === 'data' ? ['data', 'storage'] : [$kind] as $k) {
                    $this->charge($payer, $k, $amount, $kind === 'data' ? self::MB : ($kind === 'steps' ? $factor : 1));
                }
            }
        });
    }

    private function charge(string $payer, string $kind, int $amount, int $unit): void
    {
        $limit = $this->limit($kind, $payer);
        if ($limit === null || $amount < 1) {
            return;
        }
        $seconds = $this->kinds[$kind]['seconds'];
        $suffix = $unit === 1 ? '' : ":{$unit}";
        $buckets = [["quota:{$kind}{$suffix}:{$payer}", $limit * $unit]];
        $home = Entity::isId($payer) ? Entity::stateOf($payer) : '';
        if ($home !== '' && $this->node->entities()->findLocal($payer) === null) {
            $buckets[] = ["quota:{$kind}{$suffix}:{$home}", $limit * $unit * self::GUESTS];
        }
        foreach ($buckets as [$bucket, $most]) {
            if ($this->node->limiter()->take($bucket, $amount, $most, $seconds)) {
                continue;
            }
            $title = $this->kinds[$kind]['title'];
            if ($amount > $most) {
                throw self::refused("Das ist auf einmal zu viel. Die Grenze deines Kontos: {$title} {$limit}.");
            }
            throw self::refused("Dein Konto hat seine Grenze erreicht: {$title} " . \number_format($limit * ($kind === 'steps' ? $unit : 1), 0, ',', '.') . '. Weiter geht es ' . $this->when($this->node->limiter()->wait($bucket)) . '.');
        }
    }

    /**
     * Lehnt ab, wenn ein Konto schon genug davon hat.
     *
     * @param callable(): int $count zählt den Bestand
     */
    public function room(?string $payer, string $kind, callable $count): void
    {
        $limit = $payer === null ? null : $this->limit($kind, $payer);
        if ($payer === null || $limit === null) {
            return;
        }
        if ($this->node->db->inTransaction()) {
            $this->node->db->lock('quota:' . \substr(\hash('sha256', $kind . $payer), 0, 40));
        }
        if ($count() >= $limit) {
            $all = $this->limits()[$kind][0];
            throw self::refused("Dein Konto hat seine Grenze erreicht: {$this->kinds[$kind]['title']} {$limit}. " . ($all === null || $all > $limit
                ? "Nach {$this->newDays()} Tagen darf dein Konto mehr." : ($kind === 'figures' ? 'Lege zuerst eine andere Figur still.' : 'Entferne zuerst etwas anderes.')));
        }
    }

    /** Hat ein Konto Platz für eine weitere aktive Figur? */
    public function requireFigure(string $accountId): void
    {
        $this->room($accountId, 'figures', fn (): int => \count(\array_filter($this->node->entities()->controlledBy($accountId), static fn (Entity $e): bool => $e->status === 'active')));
    }

    /** Größe von Angaben samt Anhängen in Byte. @param array<mixed> $data */
    public static function size(array $data): int
    {
        return \strlen(Codec::json($data));
    }

    private static function refused(string $message): UserError
    {
        return new UserError($message, null, 429, 'rate_limited');
    }

    /** Zeitpunkt in der Zeitzone des Servers, etwa „heute um 14:30 Uhr“ */
    private function when(int $seconds): string
    {
        $zone = new \DateTimeZone((string)$this->node->settings->get('', 'timezone', 'Europe/Berlin'));
        $day = static fn (int $time): string => (new \DateTimeImmutable("@{$time}"))->setTimezone($zone)->format('d.m.Y');
        $now = $this->node->clock->now();
        // Auf die nächste volle Minute, sonst wäre es dann noch zu früh.
        $at = (int)\ceil(($now + $seconds) / 60) * 60;
        $date = match ($day($at)) {
            $day($now) => 'heute',
            $day($now + self::DAY) => 'morgen',
            default => 'am ' . $day($at),
        };

        return "{$date} um " . (new \DateTimeImmutable("@{$at}"))->setTimezone($zone)->format('H:i') . ' Uhr';
    }
}
