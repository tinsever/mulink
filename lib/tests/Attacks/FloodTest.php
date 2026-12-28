<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Crypto\Jws;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Tests\Support\World;

/** Ein Partner antwortet mit sehr viel, sehr langsam oder ohne Ende. Die anderen dürfen davon nichts merken. */
final class FloodTest extends AttackCase
{
    private const LATER = ['rejected', [], ['code' => 'rate_limited', 'message' => 'später', 'temporary' => true]];

    private static function queued(Node $node, string $type): int
    {
        return (int)$node->db->value("SELECT COUNT(*) FROM {message} WHERE direction = 'out' AND type = ?", [$type]);
    }

    /** N10: Spec 05 erlaubt 500 Einträge je Antwort. Mehr führen nicht zu mehr eigenen Nachrichten. */
    public function testOneAnswerDoesNotCauseThousandsOfMessages(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $list = \array_map(static fn (int $i): array => ['case' => self::uuid($i), 'seq' => 1, 'digest' => 'x', 'host' => $sb->id], \range(1, 3000));
        self::answers($w, $b, $sb, static fn (string $type): array => $type === 'case.list' ? ['accepted', ['cases' => $list]] : self::LATER);
        $a->cases()->reconcile($na, $sb->id);
        $a->messenger()->deliverDue(1);
        self::assertLessThanOrEqual(500, self::queued($a, 'case.sync'));
    }

    /** N10: Ein `next`, das nicht steigt, und eine Liste ohne Ende. */
    public function testReconcilingComesToAnEnd(): void
    {
        foreach (['bleibt gleich' => static fn (int $n): string => self::uuid(7), 'steigt immer' => static fn (int $n): string => self::uuid($n)] as $name => $next) {
            [$w, $a, $na, $b, $sb] = $this->two();
            $n = 0;
            self::answers($w, $b, $sb, static function (string $type) use (&$n, $next): ?array {
                return $type === 'case.list' ? ['accepted', ['cases' => [], 'next' => $next(++$n)]] : null;
            });
            $a->cases()->reconcile($na, $sb->id);
            for ($i = 0; $i < 8; $i++) {
                $w->clock->advance(60);
                $a->run();
            }
            self::assertLessThanOrEqual($name === 'bleibt gleich' ? 2 : 201, $n, $name);
        }
    }

    /** Eine lange, aber ehrliche Liste wird nicht abgeschnitten. Sind genug Fragen offen, geht es später an derselben Stelle weiter. */
    public function testALongListContinuesLater(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        self::answers($w, $b, $sb, static function (string $type, array $message) use ($sb): array {
            if ($type !== 'case.list') {
                return self::LATER;
            }
            $first = isset($message['body']['after']) ? (int)\hexdec(\substr($message['body']['after'], 0, 8)) + 1 : 1;
            $last = \min(1200, $first + 499);

            return ['accepted', ['cases' => \array_map(static fn (int $i): array => ['case' => self::uuid($i), 'seq' => 1, 'digest' => 'x', 'host' => $sb->id], $first > $last ? [] : \range($first, $last))] + ($last < 1200 ? ['next' => self::uuid($last)] : [])];
        });
        $a->cases()->reconcile($na, $sb->id);
        for ($i = 0; $i < 3; $i++) {
            $a->db->run("UPDATE {message} SET next_at = ? WHERE type = 'case.sync' AND status = 'queued'", [$w->clock->now() + 86400]);
            $a->messenger()->deliverDue(1);
        }
        self::assertSame(1000, self::queued($a, 'case.sync'));
        $a->db->run("UPDATE {message} SET status = 'delivered' WHERE type = 'case.sync'");
        $w->clock->advance(700);
        $a->jobs()->runDue(5);
        $a->messenger()->deliverDue(1);
        self::assertSame(1200, self::queued($a, 'case.sync'));
    }

    /** `case.sync` fragt nur weiter, solange die Antworten den Vorgang voranbringen. */
    public function testAskingForEntriesComesToAnEnd(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $id = $b->cases()->open($sb, Actor::figure($milan), 'document', $milan->id, ['participant' => [$b->entities()->resolve($clara->address)->id]], ['name' => 'x', 'text' => 'y'])->id;
        $w->run();
        $entries = \array_column($b->db->all('SELECT jws FROM {case_entry} WHERE case_id = ? ORDER BY seq', [$id]), 'jws');
        $n = 0;
        self::answers($w, $b, $sb, static function (string $type) use ($entries, &$n): ?array {
            if ($type !== 'case.sync') {
                return null;
            }
            $n++;

            return ['accepted', ['entries' => $entries, 'head' => ['seq' => 99, 'digest' => 'x']]];
        });
        $a->messenger()->send($na, $sb->id, 'case.sync', ['case' => $id, 'after' => 0]);
        for ($i = 0; $i < 6; $i++) {
            $w->clock->advance(60);
            $a->run();
        }
        self::assertLessThanOrEqual(2, $n);
    }

    /** N9: Zwei Partner antworten langsam und halten viele Nachrichten offen. Die Post an den dritten geht trotzdem hinaus. */
    public function testSlowPartnersDoNotDelayTheOthers(): void
    {
        [$w, $a, $na, $b, $sb, $c, $dc] = $this->three();
        $e = $w->node('eldoria.example');
        $el = $w->state('', 'Eldoria', $e);
        $w->connect($a, $na, $e, $el);
        $clara = World::figure($a, $na, 'Clara');
        $dora = World::figure($c, $dc, 'Dora');
        $target = $a->entities()->resolve($dora->address);
        foreach ([[$b, $sb], [$e, $el]] as [$node, $state]) {
            for ($i = 0; $i < 10; $i++) {
                $a->messenger()->send($na, $state->id, 'case.sync', ['case' => self::uuid($i), 'after' => 0]);
            }
            self::answers($w, $node, $state, static function (): array {
                \usleep(1050000);

                return self::LATER;
            });
        }
        $w->clock->advance(5);
        // Die Eingabe selbst wartet nicht auf die Langsamen, sobald sie als langsam bekannt sind.
        $a->run(2);
        $start = \microtime(true);
        $a->mailbox()->send($na, Actor::figure($clara), $clara, [$target], 'Eilig', 'Bitte heute noch antworten.');
        self::assertLessThan(1.0, \microtime(true) - $start);
        self::assertCount(1, $c->mailbox()->list([$dora->id], 'inbox'));
        // Auch im Hintergrundlauf kommen sie jetzt nach den anderen dran.
        $a->events()->subscribe($na, $dc->id, 'news.*');
        $a->messenger()->send($na, $dc->id, 'case.sync', ['case' => self::uuid(99), 'after' => 0]);
        $w->clock->advance(5);
        $w->network->log = [];
        $a->run(1);
        self::assertStringContainsString('delmara.example', $w->network->log[0][1] ?? '');
    }

    /** N11: Einträge unbekannter Verfasser führen nicht zu Abrufen bei beliebig vielen Servern. */
    public function testInventedAuthorsCauseFewRequests(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $secret = \sodium_crypto_sign_secretkey(\sodium_crypto_sign_keypair());
        $entries = [];
        for ($i = 0; $i < 60; $i++) {
            $id = 'mn_' . \substr(\str_pad(\strtr(\base_convert((string)$i, 10, 26), '0189', 'wxyz'), 32, 'a', \STR_PAD_LEFT), 0, 32);
            $step = Jws::sign(Jws::STEP, $id . '#k1', ['case' => Codec::uuid(), 'parties' => ['a' => [['state' => $id, 'address' => "x@opfer{$i}.example"]]]], $secret);
            $entries[] = $b->states()->sign($sb, Jws::ENTRY, ['step' => $step]);
        }
        self::answers($w, $b, $sb, static fn (string $type): ?array => $type === 'case.sync' ? ['accepted', ['entries' => $entries]] : null);
        $a->messenger()->send($na, $sb->id, 'case.sync', ['case' => Codec::uuid(), 'after' => 0]);
        $w->network->log = [];
        $a->messenger()->deliverDue(1);
        $hosts = \array_filter(\array_map(static fn (array $l): string => (string)\parse_url($l[1], \PHP_URL_HOST), $w->network->log), static fn (string $h): bool => \str_contains($h, 'opfer'));
        self::assertLessThanOrEqual(10, \count(\array_unique($hosts)));
    }

    /** Hunderte Briefe ergeben wenige Mitteilungen, und eine Warnung an den Betreiber geht nicht unter. */
    public function testManyLettersCauseFewNotifications(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $mallory = World::figure($b, $sb, 'Mallory');
        $clara = World::figure($a, $na, 'Clara');
        $sent = 0;
        $a->notifications()->setTransport(static function () use (&$sent): void {
            $sent++;
        });
        // Sorben begrenzt seine Konten nicht.
        $b->settings->set('', 'limits', ['mails' => [null, null]]);
        $target = $b->entities()->resolve($clara->address);
        for ($i = 0; $i < 60; $i++) {
            $b->mailbox()->send($sb, Actor::figure($mallory), $mallory, [$target], "Brief {$i}", 'x');
        }
        $w->run();
        self::assertCount(60, $a->mailbox()->list([$clara->id], 'inbox', 100));
        $list = $a->notifications()->list('konto-clara', 100);
        self::assertCount(21, $list);
        self::assertSame(21, $sent);
        self::assertContains('Viel neue Post', \array_column($list, 'title'));
        // Wer alles gelesen hat, bekommt wieder einzelne Mitteilungen.
        $a->notifications()->markRead('konto-clara');
        $b->mailbox()->send($sb, Actor::figure($mallory), $mallory, [$target], 'Letzter Brief', 'x');
        $w->run();
        self::assertStringContainsString('Letzter Brief', \json_encode($a->notifications()->list('konto-clara', 1, true), \JSON_UNESCAPED_UNICODE));

        for ($i = 0; $i < 30; $i++) {
            $a->notifications()->operators($na->id, "Fremd {$i} möchte sich verbinden", '', "verwaltung/partner/{$i}", 'request');
        }
        $a->notifications()->operators($na->id, 'Warnung zu Sorben', '', 'verwaltung/partner/' . $sb->id);
        self::assertContains('Warnung zu Sorben', \array_column($a->notifications()->list('betreiber', 100), 'title'));
    }
}
