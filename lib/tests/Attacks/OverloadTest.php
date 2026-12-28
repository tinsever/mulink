<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Http\Outbound;
use MuLink\Http\Response;
use MuLink\Identity\AccountDirectory;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Support\Limiter;
use MuLink\Support\ProtocolError;
use MuLink\Tests\Support\World;

/** Langsame fremde Server: Wie viel Zeit und wie viele Prozesse kostet eine Anfrage diesen Server? */
final class OverloadTest extends AttackCase
{
    private static function code(callable $work): string
    {
        try {
            $work();
        } catch (ProtocolError $e) {
            return $e->errorCode;
        }

        return 'ok';
    }

    /** B15: Ein Link löst nur wenige Abrufe aus, egal wie tief er ist. */
    public function testALinkCausesFewRequests(): void
    {
        [$w, $a, $na] = $this->two();
        $not = static fn (): Response => new Response(404, '');
        foreach (['', '/a', '/a/b', '/a/b/c', '/a/b/c/d', '/a/b/c/d/staat'] as $path) {
            $w->network->services["https://boese.example{$path}/.well-known/mulink.json"] = $not;
        }
        $guest = self::visitor($a, $na, null);
        foreach (['gast' => ['address', 'Weiter zum Heimatstaat'], 'neu' => ['home', 'Weiter']] as $page => [$field, $button]) {
            foreach (['https://boese.example/a/b/c/d/~staat/x', 'https://boese.example/a/b/c/d/staat', 'https://stumm.example/a/b/c'] as $link) {
                $guest->get($page);
                $w->network->log = [];
                $w->clock->advance(61);
                $guest->submit($button, [$field => $link]);
                self::assertLessThanOrEqual(4, \count($w->network->log), "{$page} {$link}");
                self::assertNotSame([], $w->network->log);
            }
        }
    }

    /** Die sparsame Suche findet Staaten weiterhin, auch in Unterordnern und hinter Seitenadressen. */
    public function testLinksToPagesStillLeadToTheState(): void
    {
        [$w, $a, , , $sb] = $this->two();
        $b = $w->nodes[1];
        $document = $w->network->static['https://sorben.example/.well-known/mulink.json'] = $b->endpoint()->wellKnown();
        foreach (['https://sorben.example/post/neu', 'https://sorben.example/', 'sorben.example', 'https://sorben.example/index.php?r=post/neu'] as $link) {
            self::assertSame($sb->id, $a->discovery()->locate($link)->id, $link);
        }
        self::assertSame(200, $document->status);
    }

    /** B15: Alle Abrufe einer Seite teilen sich eine Frist. */
    public function testAllRequestsOfAPageShareOneDeadline(): void
    {
        [$w, $a] = $this->two();
        $w->network->services['https://langsam.example/'] = static function (): Response {
            \usleep(60000);

            return new Response(200, '');
        };
        $a->http->page(Outbound::GUEST, '', '192.0.2.50');
        self::assertTrue($a->http->hasTime(7));
        $a->http->send('GET', 'https://langsam.example/');
        self::assertFalse($a->http->hasTime(7.95), 'Die Wartezeit ist verbraucht.');
        $a->http->identify(Outbound::ACCOUNT, 'konto');
        self::assertFalse($a->http->hasTime(14.95), 'Auch nach dem Erkennen zählt sie weiter.');
        // Der Hintergrundlauf hat seine eigene Frist und gibt der Seite keine neue.
        self::assertTrue($a->http->background(100, static fn (): bool => $a->http->hasTime(99)));
        self::assertFalse($a->http->hasTime(14.95));
        $a->http->leave();
    }

    /** B3 und B15: höchstens zwei gleichzeitig je Herkunft, höchstens ein Drittel aller Plätze für Fremde. */
    public function testParallelRequestsAreLimited(): void
    {
        [, $a] = $this->two();
        $busy = static function (string $pool, string $owner, string $ip) use ($a): void {
            $a->db->insert('fetch', ['pool' => $pool, 'owner' => $owner, 'origin' => Limiter::origin($ip), 'until' => $a->clock->now() + 20]);
        };
        $try = static function (string $pool, string $owner, string $ip) use ($a): string {
            $a->http->page($pool, $owner, $ip);
            $code = self::code(static fn () => $a->http->send('GET', 'https://sorben.example/.well-known/mulink.json'));
            $a->http->leave();

            return $code;
        };
        $busy(Outbound::GUEST, '', '192.0.2.1');
        self::assertSame('ok', $try(Outbound::GUEST, '', '192.0.2.2'));
        $busy(Outbound::GUEST, '', '192.0.2.3');
        self::assertSame('rate_limited', $try(Outbound::GUEST, '', '192.0.2.2'), 'Fremde belegen nur zwei der sechs Plätze.');
        self::assertSame('ok', $try(Outbound::ACCOUNT, 'clara', '192.0.2.2'), 'Konten kommen trotzdem durch.');
        $busy(Outbound::ACCOUNT, 'mallory', '192.0.2.4');
        $busy(Outbound::ACCOUNT, 'mallory', '192.0.2.5');
        self::assertSame('rate_limited', $try(Outbound::ACCOUNT, 'clara', '192.0.2.2'));
        self::assertSame('ok', $try(Outbound::TRUSTED, 'partner', '192.0.2.6'), 'Partner und Betreiber behalten Plätze.');
        $a->clock->advance(60);
        self::assertSame('ok', $try(Outbound::GUEST, '', '192.0.2.2'), 'Plätze abgestürzter Prozesse werden frei.');
        self::assertSame(0, (int)$a->db->value('SELECT COUNT(*) FROM {fetch}'));
    }

    /** B3: Wer viel abfragen lässt, muss warten. Wer nicht antwortet, wird nicht gleich noch einmal gefragt. */
    public function testRequestsAreCountedPerAccountAndSilenceIsRemembered(): void
    {
        [$w, $a, $na] = $this->two();
        World::figure($a, $na, 'Mallory');
        $v = self::visitor($a, $na, 'konto-mallory');
        for ($i = 0; $i < 100; $i++) {
            $v->get('post/neu');
            $v->submit('Absenden', ['to' => "a@s{$i}.opfer.example", 'subject' => 'x', 'text' => 'x']);
        }
        self::assertLessThanOrEqual(61, \count(\array_filter($w->network->log, static fn (array $l): bool => \str_contains($l[1], 'opfer.example'))));
        self::assertStringContainsString('Weiter geht es in', \strip_tags($v->html));

        World::figure($a, $na, 'Clara');
        $clara = self::visitor($a, $na, 'konto-clara');
        $w->network->log = [];
        for ($i = 0; $i < 5; $i++) {
            $clara->get('post/neu');
            $clara->submit('Absenden', ['to' => 'a@stumm.example', 'subject' => 'x', 'text' => 'x']);
        }
        self::assertCount(1, $w->network->log, 'Ein stummer Server wird nur einmal je Minute gefragt.');
    }

    /** Viele Empfänger bei einem Partner bleiben möglich. */
    public function testManyRecipientsAtAPartnerStillWork(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        World::figure($a, $na, 'Clara');
        $to = [];
        for ($i = 0; $i < 40; $i++) {
            $to[] = $b->entities()->create($sb, 'person', "F{$i}", "f{$i}", [], true, "k{$i}")->address;
        }
        $v = self::visitor($a, $na, 'konto-clara');
        $w->network->log = [];
        $v->get('post/neu');
        $v->submit('Absenden', ['to' => \implode(',', $to), 'subject' => 'Rundbrief', 'text' => 'x']);
        self::assertStringContainsString('Die Post ist abgeschickt', $v->html);
        self::assertLessThan(12, \count($w->network->log));
        $w->run();
        self::assertSame(40, (int)$b->db->value("SELECT COUNT(*) FROM {mail} WHERE folder = 'inbox'"));
    }

    /** B13: Ein Angreifer mit sehr vielen Netzen verbraucht nicht den Topf aller Fremden. */
    public function testManyNetworksOfOneAttackerCountTogether(): void
    {
        self::assertCount(1, Limiter::nets('192.0.2.1'));
        self::assertSame(Limiter::nets('192.0.2.1'), Limiter::nets('::ffff:192.0.2.1'));
        [$a48, $b48] = [Limiter::nets('2001:db8:1:1::1'), Limiter::nets('2001:db8:1:2::1')];
        self::assertNotSame($a48[64], $b48[64]);
        self::assertSame($a48[48], $b48[48]);
        self::assertNotSame($a48[48], Limiter::nets('2001:db8:2:1::1')[48]);
        self::assertSame($a48[32], Limiter::nets('2001:db8:2:1::1')[32]);
    }

    /** B1: Langsame Webhooks eines Kontos halten weder den Staat noch andere Spieler auf. */
    public function testSlowWebhooksHoldNobodyElseUp(): void
    {
        [$w, $a, $na] = $this->two();
        $mallory = World::figure($a, $na, 'Mallory');
        $clara = World::figure($a, $na, 'Clara');
        $got = 0;
        for ($i = 0; $i < 8; $i++) {
            $a->apps()->create($na, $mallory, "Bot {$i}", ['*'], ['*'], "https://langsam.example/{$i}");
            $w->network->services["https://langsam.example/{$i}"] = static function (): Response {
                \usleep(60000);

                return new Response(200, 'ok');
            };
        }
        $a->apps()->create($na, $clara, 'Merkzettel', ['*'], ['*'], 'https://clara.example/hook');
        $w->network->services['https://clara.example/hook'] = static function () use (&$got): Response {
            $got++;

            return new Response(200, 'ok');
        };
        $a->db->run("UPDATE {app} SET webhook_at = 9 WHERE name = 'Merkzettel'"); // die ungünstigste Reihenfolge
        $a->mailbox()->send($na, Actor::figure($mallory), $mallory, [$mallory, $clara], 'Notiz', 'x');
        $w->network->log = [];
        $a->apps()->deliverWebhooks(1);
        $hooks = \array_column($w->network->log, 1);
        self::assertSame(1, $got);
        self::assertLessThanOrEqual(1, \array_search('https://clara.example/hook', $hooks, true), 'Clara kommt spätestens als Zweite dran.');
    }

    /** B1: Wer dauerhaft zu langsam ist, wird ausgesetzt und erfährt es. Danach geht nichts verloren. */
    public function testConstantlySlowWebhookIsPausedAndTheOwnerIsTold(): void
    {
        [$w, $a, $na] = $this->two();
        $mallory = World::figure($a, $na, 'Mallory');
        $id = $a->apps()->create($na, $mallory, 'Bot', ['*'], ['*'], 'https://langsam.example/')['id'];
        $got = 0;
        $w->network->services['https://langsam.example/'] = static function () use (&$got): Response {
            $got++;

            return new Response(200, 'ok');
        };
        $a->db->update('app', ['webhook_slow' => 9], ['id' => $id]);
        $a->mailbox()->send($na, Actor::figure($mallory), $mallory, [$mallory], 'Eins', 'x');
        $w->network->services['https://langsam.example/'] = static function (): Response {
            \usleep(3050000);

            return new Response(200, 'ok');
        };
        $a->apps()->deliverWebhooks();
        self::assertSame(1, (int)$a->apps()->get($na, $id)['webhook_paused']);
        self::assertSame('Meldungen an „Bot“ ruhen', $a->db->value("SELECT title FROM {notification} WHERE account_id = 'konto-mallory' AND kind = 'app'"));
        $a->mailbox()->send($na, Actor::figure($mallory), $mallory, [$mallory], 'Zwei', 'x');
        $w->network->log = [];
        $a->apps()->deliverWebhooks();
        self::assertSame([], $w->network->log);

        $bodies = [];
        $w->network->services['https://langsam.example/'] = static function (string $body) use (&$bodies): Response {
            $bodies[] = $body;

            return new Response(200, 'ok');
        };
        $v = self::visitor($a, $na, 'konto-mallory');
        self::assertStringContainsString('Meldungen ruhen', $v->get('anwendungen/' . $id));
        $v->submit('Zustellung wieder aufnehmen');
        $a->apps()->deliverWebhooks();
        self::assertStringContainsString('Zwei', \implode('', $bodies));
    }

    /** B6: Anwendungen gesperrter Konten tun nichts und erfahren nichts. Die des Staates laufen weiter. */
    public function testAppsOfLockedAccountsRest(): void
    {
        [$w, $a, $na] = $this->two();
        $mallory = World::figure($a, $na, 'Mallory');
        $company = $a->entities()->create($na, 'company', 'Mallory GmbH');
        $a->authority()->grant($na, $company, $mallory, 'Inhaber', ['*'], Actor::system());
        $office = World::office($a, $na, 'Bürgeramt', 'Leitung', $mallory, ['*']);
        $w->network->services['https://hook.example/'] = static fn (): Response => new Response(200, 'ok');
        $own = $a->apps()->create($na, $mallory, 'Bot', ['*'], ['*'], 'https://hook.example/')['token'];
        $old = $a->apps()->create($na, $company, 'Kasse', ['*'], [])['token'];
        $firm = $a->apps()->create($na, $company, 'Lager', ['*'], [], '', false, 600, accountId: 'konto-mallory')['token'];
        $state = $a->apps()->create($na, $office, 'Portal', ['*'], [], '', false, 600, accountId: 'konto-mallory')['token'];
        $directory = new class () implements AccountDirectory {
            /** @var list<string> */
            public array $locked = [];

            public function active(array $accountIds): array
            {
                return \array_values(\array_diff($accountIds, $this->locked));
            }

            public function since(string $accountId): ?int
            {
                return null;
            }
        };
        $a->accounts()->setDirectory($directory);
        self::assertSame([200, 200, 200, 200], self::statuses($a, $na, [$own, $old, $firm, $state]));
        $directory->locked = ['konto-mallory'];
        self::assertSame([403, 403, 403, 200], self::statuses($a, $na, [$own, $old, $firm, $state]));
        $a->mailbox()->send($na, Actor::figure($mallory), $mallory, [$mallory], 'Geheim', 'x');
        $w->network->log = [];
        $a->apps()->deliverWebhooks();
        self::assertSame([], $w->network->log, 'Auch Webhooks ruhen.');
        $directory->locked = [];
        $w->clock->advance(3700);
        $a->apps()->deliverWebhooks();
        self::assertCount(1, $w->network->log, 'Nach der Sperre geht es weiter.');
    }

    /** @param list<string> $tokens @return list<int> */
    private static function statuses(Node $node, \MuLink\Federation\State $state, array $tokens): array
    {
        return \array_map(static fn (string $token): int => self::call($node, $state, $token, 'me')[0], $tokens);
    }
}
