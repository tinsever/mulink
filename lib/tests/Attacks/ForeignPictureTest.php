<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Federation\State;
use MuLink\Http\Response;
use MuLink\Node;
use MuLink\Services\Pictures;
use MuLink\Tests\Support\World;

/** Bilder fremder Server kommen über den eigenen. Kein fremder Server sieht, wer hier liest. */
final class ForeignPictureTest extends AttackCase
{
    private const FLAG = 'https://bilder.boese.example/flagge.png';

    private static function png(int $width = 30, int $height = 20): string
    {
        $chunk = static fn (string $type, string $data): string => \pack('N', \strlen($data)) . $type . $data . \pack('N', \crc32($type . $data));

        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', \pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)) . $chunk('IDAT', (string)\gzcompress('')) . $chunk('IEND', '');
    }

    /** Navaria kennt Sorben, dessen Flagge auf einem fremden Server liegt. @return array{World, Node, State, State} */
    private function world(Response|\Closure|null $answer = null): array
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        if ($answer !== null) {
            self::serve($w, self::FLAG, $answer);
        }
        $b->states()->update($sb, 'Sorben', ['flag' => self::FLAG]);
        $a->discovery()->refresh($sb->id);

        return [$w, $a, $na, $sb];
    }

    private static function serve(World $w, string $url, Response|\Closure $answer): void
    {
        $w->network->services[$url] = $answer instanceof Response ? static fn (): Response => $answer : $answer;
    }

    private static function asked(World $w, string $url): int
    {
        return \count(\array_filter($w->network->log, static fn (array $e): bool => $e[1] === $url));
    }

    public function testReadersNeverContactForeignServers(): void
    {
        [$w, $a, $na, $sb] = $this->world(new Response(200, self::png()));
        $operator = self::visitor($a, $na, 'konto-1', true);

        self::assertStringNotContainsString('boese.example', $operator->get('diplomatie'));
        self::assertSame(0, self::asked($w, self::FLAG), 'Die Seite wartet nicht auf den fremden Server.');
        $a->pictures()->fetchDue();
        $html = $operator->get('diplomatie');
        self::assertStringNotContainsString('boese.example', $html);
        $id = \hash('sha256', self::FLAG);
        self::assertStringContainsString($id, $html);

        $r = $a->pictures()->response($id);
        self::assertSame([200, 'image/png', 'nosniff'], [$r->status, $r->headers['Content-Type'], $r->headers['X-Content-Type-Options']]);
        self::assertSame(self::png(), $r->body);
        self::assertStringContainsString('sandbox', $r->headers['Content-Security-Policy']);

        $a->pictures()->fetchDue();
        $operator->get('diplomatie');
        self::assertSame(1, self::asked($w, self::FLAG), 'Das Bild bleibt eine Woche hier liegen.');
    }

    public function testProfilePicturesTakeTheSameWay(): void
    {
        [$w, $a, $na] = $this->two();
        self::serve($w, self::FLAG, new Response(200, self::png()));
        $figure = World::figure($a, $na, 'Milan', 'konto-2');
        $a->entities()->update($figure, 'Milan', ['image' => self::FLAG], true);
        $reader = self::visitor($a, $na, 'konto-1');

        foreach ([1, 2] as $round) {
            $html = $reader->get('adressbuch/' . $figure->id);
            self::assertStringNotContainsString('src="https://bilder', $html, "Aufruf {$round}");
            $a->pictures()->fetchDue();
        }
        self::assertStringContainsString(\hash('sha256', self::FLAG), $html);
    }

    public function testOnlyRealPicturesOfModestSizeAreKept(): void
    {
        $bad = [
            'svg' => new Response(200, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', ['content-type' => 'image/png']),
            'html' => new Response(200, '<!doctype html><title>x</title>', ['content-type' => 'image/png']),
            'bombe' => new Response(200, self::png(60000, 60000)),
            'gross' => new Response(200, self::png() . \str_repeat('x', Pictures::MAX_BYTES)),
            'fehler' => new Response(404, self::png()),
            'leer' => new Response(200, ''),
        ];
        [$w, $a, $na] = $this->two();
        foreach ($bad as $name => $answer) {
            self::serve($w, "https://boese.example/{$name}", $answer);
            self::assertSame('', $a->pictures()->url($na, "https://boese.example/{$name}"));
        }
        $a->pictures()->fetchDue();
        foreach (\array_keys($bad) as $name) {
            self::assertSame(1, self::asked($w, "https://boese.example/{$name}"), $name);
            self::assertSame('', $a->pictures()->url($na, "https://boese.example/{$name}"), $name);
            self::assertSame(404, $a->pictures()->response(\hash('sha256', "https://boese.example/{$name}"))->status, $name);
        }
    }

    public function testTheServerIsNoOpenProxy(): void
    {
        [$w, $a, $na] = $this->two();
        $reader = self::visitor($a, $na, null);
        foreach ([\hash('sha256', 'https://ziel.example/'), \rawurlencode('https://ziel.example/'), 'x'] as $id) {
            $reader->get('seiten/fremdbild/' . $id);
            self::assertSame(404, $a->pictures()->response($id)->status);
        }
        foreach (['http://ziel.example/a.png', 'ftp://ziel.example/a.png', 'https://' . \str_repeat('a', 2100), 'file:///etc/passwd', 'https:///a'] as $url) {
            self::assertSame('', $a->pictures()->url($na, $url));
        }
        $a->pictures()->fetchDue();
        self::assertSame(0, (int)$a->db->value('SELECT COUNT(*) FROM {picture}'));
    }

    public function testASlowServerHoldsUpOnlyOneFetch(): void
    {
        [$w, $a, $na] = $this->two();
        $calls = 0;
        foreach (\range(1, 5) as $n) {
            self::serve($w, "https://boese.example/{$n}.png", static function () use (&$calls): Response {
                $calls++;
                throw new \MuLink\Support\ProtocolError('unavailable', 'Keine Antwort.');
            });
            $a->pictures()->url($na, "https://boese.example/{$n}.png");
        }
        self::serve($w, 'https://gut.example/a.png', new Response(200, self::png()));
        $a->pictures()->url($na, 'https://gut.example/a.png');
        $a->pictures()->fetchDue();

        self::assertSame(1, $calls);
        self::assertNotSame('', $a->pictures()->url($na, 'https://gut.example/a.png'));
    }

    public function testAnOldPictureStaysWhenTheServerFails(): void
    {
        [$w, $a, $na] = $this->two();
        self::serve($w, self::FLAG, new Response(200, self::png()));
        $a->pictures()->url($na, self::FLAG);
        $a->pictures()->fetchDue();
        $before = $a->pictures()->url($na, self::FLAG);
        self::serve($w, self::FLAG, new Response(200, '<html>'));
        $w->clock->advance(8 * 86400);
        $a->pictures()->fetchDue();

        self::assertSame(2, self::asked($w, self::FLAG));
        self::assertSame($before, $a->pictures()->url($na, self::FLAG));
        $w->clock->advance(40 * 86400);
        $a->pictures()->cleanup();
        self::assertSame(0, (int)$a->db->value('SELECT COUNT(*) FROM {picture}'), 'Was niemand ansieht, verschwindet.');
    }

    public function testOneRequestAddsOnlySomePictures(): void
    {
        [, $a, $na] = $this->two();
        foreach (\range(1, 400) as $n) {
            $a->pictures()->url($na, "https://boese.example/{$n}.png");
        }
        self::assertLessThanOrEqual(50, (int)$a->db->value('SELECT COUNT(*) FROM {picture}'));
    }
}
