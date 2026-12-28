<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Modules\Areas;
use MuLink\Support\Codec;
use MuLink\Tests\Support\World;

/** Kleine Lücken, durch die etwas unbemerkt verloren ging. */
final class SmallGapsTest extends AttackCase
{
    public function testTheHostHearsWhenAPartnerCannotKeepALaterEntry(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $clara = World::figure($a, $na, 'Clara', 'konto-clara');
        $milan = World::figure($b, $sb, 'Milan');
        $actor = Actor::figure($clara);
        $case = $a->cases()->open($na, $actor, 'document.delivery', $clara->id, ['recipient' => [$a->entities()->resolve($milan->address)->id]], ['kind' => 'note', 'name' => 'x', 'text' => 'x']);
        $w->run();
        $a->db->run('DELETE FROM {notification}');
        self::answers($w, $b, $sb, static fn (string $type): ?array => $type === 'case.entry' ? ['rejected', null, ['code' => 'too_large', 'message' => 'Die Akte wird zu groß.']] : null);
        $a->cases()->act($na, $case->id, $actor, $clara->id, 'reply', ['reply' => 'Nachtrag']);
        $w->run();

        $texts = \array_column($a->notifications()->list('konto-clara'), 'body');
        self::assertCount(1, $texts);
        self::assertStringContainsString('Eintrag 2 fehlt dort', $texts[0]);
        self::assertNull($a->cases()->get($na, $case->id)->frozen);
    }

    public function testATooLargeRecordStopsOnlyTheOneWhoCannotKeepIt(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan', 'konto-milan');
        $actor = Actor::figure($clara);
        $case = $a->cases()->open($na, $actor, 'document.delivery', $clara->id, ['recipient' => [$a->entities()->resolve($milan->address)->id]], ['kind' => 'note', 'name' => 'x', 'text' => 'x']);
        $w->run();
        $b->db->run('DELETE FROM {notification}');
        $b->db->update('case', ['record' => Codec::json(['text' => \str_repeat('x', 6300000)])], ['state_id' => $sb->id, 'id' => $case->id]);
        foreach (['Nachtrag', 'Noch einer'] as $text) {
            $a->cases()->act($na, $case->id, $actor, $clara->id, 'reply', ['reply' => $text]);
            $w->run();
        }

        self::assertNull($b->cases()->get($sb, $case->id)->frozen, 'Der Eintrag ist erlaubt. Sorben kann ihm nur nicht folgen.');
        self::assertSame(1, $b->cases()->get($sb, $case->id)->headSeq);
        self::assertNull($a->cases()->get($na, $case->id)->frozen, 'Für Navaria geht der Vorgang weiter.');
        self::assertSame(3, $a->cases()->get($na, $case->id)->headSeq);
        self::assertSame(["Vorgang zu groß: {$case->title}"], \array_column($b->notifications()->list('konto-milan'), 'title'));
    }

    public function testAWebhookCatchesUpAfterAnAreaReturns(): void
    {
        [$w, $a, $na] = $this->two();
        $office = $a->entities()->listLocal($na, ['state'])[0];
        $url = 'https://portal.navaria.example/hook';
        $a->apps()->create($na, $office, 'Portal', ['*'], ['*'], $url);
        $got = [];
        $up = true;
        $w->network->services[$url] = static function (string $body) use (&$got, &$up): Response {
            if (!$up) {
                return new Response(500);
            }
            foreach (Codec::object($body)['events'] as $event) {
                $got[$event['id']][] = $event['topic'];
            }

            return new Response(200);
        };
        $deliver = static function () use ($a, $w): void {
            $w->clock->advance(4000);
            $a->apps()->deliverWebhooks();
        };
        $deliver();
        $got = [];

        // Das Portal fehlt gerade, als die Nachricht erscheint. Danach geht der Bereich aus und andere Post läuft weiter.
        $up = false;
        $a->stream()->add($na, 'news.article', [], ['event' => 'eins']);
        $deliver();
        $a->areas()->save($na, ['news' => ['mode' => Areas::OFF]]);
        $up = true;
        $a->stream()->add($na, 'case.cases.generic', [], ['case' => 'zwei']);
        $deliver();
        self::assertSame([['case.cases.generic']], \array_values($got));

        $a->areas()->save($na, ['news' => ['mode' => Areas::BUILTIN]]);
        $deliver();
        self::assertContains(['news.article'], $got, 'Die liegen gebliebene Meldung kommt nach.');
        $count = \count($got, \COUNT_RECURSIVE);
        $a->areas()->save($na, ['news' => ['mode' => Areas::OFF]]);
        $a->areas()->save($na, ['news' => ['mode' => Areas::BUILTIN]]);
        $deliver();
        self::assertSame($count, \count($got, \COUNT_RECURSIVE), 'Ohne Rückstand kommt nichts noch einmal.');
        self::assertSame([], (array)$a->settings->get($na->id, 'webhooks_held', []));
    }

    public function testTheDirectoryKeepsUpWithManyEntries(): void
    {
        [$w, $a] = $this->two();
        $a->settings->set('', 'directory_enabled', true);
        for ($i = 0; $i < 60; $i++) {
            $a->db->insert('directory_item', ['id' => self::uuid($i), 'address' => "weg{$i}.example", 'name' => 'Weg', 'description' => '', 'status' => 'listed', 'checked_at' => $w->clock->now() - 30 * 86400, 'added_at' => 0]);
        }
        for ($i = 0; $i < 4; $i++) {
            $w->clock->advance(60);
            $a->run();
        }
        self::assertSame(0, (int)$a->db->value('SELECT COUNT(*) FROM {directory_item} WHERE tried_at IS NULL'));
        $before = \count($w->network->log);
        $w->clock->advance(60);
        $a->run();
        self::assertSame([], \array_filter(\array_slice($w->network->log, $before), static fn (array $e): bool => \str_contains($e[1], '//weg')), 'Jeden Eintrag höchstens einmal am Tag.');
    }
}
