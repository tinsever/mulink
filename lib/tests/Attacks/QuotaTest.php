<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Identity\AccountDirectory;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\UserError;
use MuLink\Tests\Support\World;

/** B16: Ein einzelnes Konto füllt weder die Datenbank noch die Partner. */
final class QuotaTest extends AttackCase
{
    /** @param array<string, int> $since */
    private static function ages(Node $node, array $since): void
    {
        $node->accounts()->setDirectory(new class ($since) implements AccountDirectory {
            /** @param array<string, int> $since */
            public function __construct(private readonly array $since)
            {
            }

            public function active(array $accountIds): array
            {
                return $accountIds;
            }

            public function since(string $accountId): ?int
            {
                return $this->since[$accountId] ?? null;
            }
        });
    }

    /** Wie oft gelingt etwas, bevor eine Grenze greift? */
    private static function until(callable $work, int $most = 700): int
    {
        for ($i = 0; $i < $most; $i++) {
            try {
                $work($i);
            } catch (UserError $e) {
                self::assertSame([429, 'rate_limited'], [$e->status, $e->errorCode], $e->getMessage());
                self::assertMatchesRegularExpression('/Weiter geht es (heute|morgen|am \d\d\.\d\d\.\d{4}) um \d\d:\d\d Uhr|auf einmal zu viel/', $e->getMessage());

                return $i;
            }
        }

        return $most;
    }

    public function testMailPostsAndCasesAreLimitedPerAccount(): void
    {
        [$w, $a, $na] = $this->two();
        $now = $w->clock->now();
        self::ages($a, ['konto-anna' => $now - 100 * 86400, 'konto-neu' => $now - 3600]);
        $anna = World::figure($a, $na, 'Anna');
        $second = $a->entities()->create($na, 'person', 'Annas Zweite', null, [], true, 'konto-anna');
        $new = World::figure($a, $na, 'Neu');
        $friend = World::figure($a, $na, 'Freund');
        $mail = static fn (Entity $from): callable => static fn (int $i) => $a->mailbox()->send($na, Actor::figure($from), $from, [$friend], "Brief {$i}", 'Text');
        self::assertSame(60, self::until($mail($anna)));
        self::assertSame(0, self::until($mail($second)), 'Eine zweite Figur hat keinen eigenen Vorrat.');
        self::assertSame(20, self::until($mail($new)));
        $w->clock->advance(3601);
        self::assertSame(60, self::until($mail($second)), 'Danach geht es weiter.');

        $post = static fn (Entity $from): callable => static fn (int $i) => $a->events()->publish($na, Actor::figure($from), $from, 'news.article', "Beitrag {$i}");
        self::assertSame(20, self::until($post($anna)));
        self::assertSame(5, self::until($post($new)));
        $app = Actor::app($anna, 'Bot', ['*'], 'konto-anna');
        self::assertSame(0, self::until(static fn () => $a->events()->publish($na, $app, $anna, 'news.article', 'Über eine Anwendung')));

        $open = static fn (int $i) => $a->cases()->open($na, Actor::figure($new), 'document', $new->id, ['participant' => [$friend->id]], ['name' => "Akte {$i}", 'text' => 'x']);
        self::assertSame(100, self::until($open));
        $w->clock->advance(86401);
        $open(101);
    }

    /** Wer wenige große Sendungen verschickt, stößt an den Speicherplatz. */
    public function testStorageIsLimited(): void
    {
        [$w, $a, $na] = $this->two();
        self::ages($a, ['konto-neu' => $w->clock->now()]);
        $new = World::figure($a, $na, 'Neu');
        $many = \array_map(static fn (int $i): Entity => $a->entities()->create($na, 'person', "Ziel {$i}"), \range(1, 30));
        $send = static fn (int $i) => $a->mailbox()->send($na, Actor::figure($new), $new, $many, "Brief {$i}", \str_repeat('x', 100000));
        self::assertSame(3, self::until($send));
        self::assertLessThan(11 * 1048576, (int)$a->db->value('SELECT SUM(LENGTH(body)) FROM {mail}'));
        // Ein abgelehnter Versuch kostet nichts, kleinere Post geht noch.
        $a->mailbox()->send($na, Actor::figure($new), $new, [$many[0]], 'Kurz', 'Hallo');
    }

    public function testOfficesAndAutomationHaveNoLimit(): void
    {
        [, $a, $na] = $this->two();
        $anna = World::figure($a, $na, 'Anna');
        $friend = World::figure($a, $na, 'Freund');
        $office = $a->entities()->create($na, 'institution', 'Presseamt');
        $a->authority()->appoint($na, $a->authority()->createPosition($na, $office, 'Leitung', ['*']), $anna, Actor::system());
        self::assertSame(70, self::until(static fn (int $i) => $a->mailbox()->send($na, Actor::figure($anna, 'konto-anna'), $office, [$friend], "Bescheid {$i}", 'Text'), 70));
        self::assertSame(30, self::until(static fn (int $i) => $a->events()->publish($na, Actor::app($office, 'Bot', ['*']), $office, 'news.article', "Meldung {$i}"), 30));
        self::assertSame(30, self::until(static fn (int $i) => $a->events()->publish($na, Actor::system(), $anna, 'news.article', "Regel {$i}"), 30));
    }

    /** B5 und B16: Weder Anlegen noch Aufwecken führt über die Obergrenze. */
    public function testFiguresAreLimitedEvenWhenWokenUp(): void
    {
        [$w, $a, $na] = $this->two();
        $v = self::visitor($a, $na, 'konto-mallory');
        for ($day = 0; $day < 3; $day++) {
            for ($i = 0; $i < 12; $i++) {
                $v->post('figuren/neu', ['kind' => 'person', 'name' => "Figur {$day}-{$i}", 'listed' => '1']);
                foreach ($a->entities()->controlledBy('konto-mallory') as $figure) {
                    $figure->status !== 'active' || $v->post('figuren/' . $figure->id, ['_form' => 'retire']);
                }
            }
            $w->clock->advance(86401);
        }
        $all = $a->entities()->controlledBy('konto-mallory');
        self::assertCount(30, $all, 'Zehn neue je Tag, auch wenn sie danach ruhen.');
        foreach ($all as $figure) {
            $v->post('figuren/' . $figure->id, ['_form' => 'activate']);
        }
        self::assertCount(10, \array_filter($a->entities()->controlledBy('konto-mallory'), static fn (Entity $e): bool => $e->status === 'active'));
    }

    public function testApplicationsAreLimited(): void
    {
        [, $a, $na] = $this->two();
        $anna = World::figure($a, $na, 'Anna');
        $create = static fn (int $i) => $a->apps()->create($na, $anna, "App {$i}", ['*'], [], accountId: 'konto-anna');
        for ($i = 0; $i < 10; $i++) {
            $create($i);
        }
        $this->expectExceptionMessage('Entferne zuerst etwas anderes.');
        $create(11);
    }

    public function testOperatorsChangeTheLimits(): void
    {
        [, $a, $na] = $this->two();
        $anna = World::figure($a, $na, 'Anna');
        $boss = self::visitor($a, $na, 'konto-boss', true);
        $boss->get('verwaltung/grenzen');
        $boss->submit('Speichern', ['posts' => '2', 'mails' => '', 'new_days' => '3', 'parallel' => '9']);
        self::assertStringContainsString('Die Grenzen gelten ab sofort', $boss->html);
        self::assertSame([[2, 5], [null, 20], [500, 100]], [$a->quotas()->limits()['posts'], $a->quotas()->limits()['mails'], $a->quotas()->limits()['recipients']]);
        self::assertSame([3, 9], [$a->quotas()->newDays(), $a->http->parallel()]);
        self::assertEqualsCanonicalizing(['posts', 'mails'], \array_keys($a->settings->get('', 'limits')), 'Gespeichert ist nur, was abweicht.');
        self::assertSame(2, self::until(static fn (int $i) => $a->events()->publish($na, Actor::figure($anna), $anna, 'news.article', "Beitrag {$i}")));
        $boss->submit('Speichern', ['posts' => '-1']);
        self::assertStringContainsString('ganze Zahl von 0 bis', $boss->html);
        self::visitor($a, $na, 'konto-anna')->get('verwaltung/grenzen');
        self::assertSame([2, 5], $a->quotas()->limits()['posts']);
    }
}
