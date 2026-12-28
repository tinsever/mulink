<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Http\Request;
use MuLink\Tests\Support\World;
use MuLink\Ui\Text;

/** Unsinnige und übergroße Eingaben kosten wenig und führen nicht zu Serverfehlern. */
final class InputTest extends AttackCase
{
    /** B14: Jede Seite mit Blättern kommt mit jeder Seitenzahl zurecht. */
    public function testPageNumbersNeverOverflow(): void
    {
        [, $a, $na] = $this->two();
        World::figure($a, $na, 'Anna');
        $admin = self::visitor($a, $na, 'konto-anna', true);
        foreach (['nachrichten', 'post', 'vorgaenge', 'nachweise', 'verwaltung/zustellung', 'verwaltung/protokoll'] as $path) {
            foreach (['99999999999999999999', '9223372036854775807', '1e999', '-5', 'abc', "\xff"] as $number) {
                $admin->get($path, ['seite' => $number]);
                self::assertSame(200, $admin->page?->status, "{$path} {$number}");
            }
        }
    }

    /** B14: Kaputte Zeichen verschwinden, bevor sie Datenbank und JSON erreichen, auch in Listen. */
    public function testBrokenTextIsCleanedAtTheDoor(): void
    {
        $r = new Request('POST', "/a\xff", ['suche' => "x\xfe"], ['name' => "Ärger\xff", 'liste' => ["a\xc3", ['b' => "\xf0"]]]);
        self::assertSame(['/a?', 'x?', 'Ärger?', ['a?', ['b' => '?']]], [$r->path, $r->query('suche'), $r->post('name'), $r->post['liste']]);
    }

    /** B4: Der Vergleich bleibt auch bei zehntausenden Zeilen schnell und verschweigt keine Änderung. */
    public function testComparingLongTextsIsFast(): void
    {
        $lines = \str_repeat("\n", 99000);
        $mixed = static fn (string $x): string => \implode("\n", \array_map(static fn (int $i): string => $i % 2 === 0 ? 'gleich' : "{$x}{$i}", \range(1, 40000)));
        $start = \hrtime(true);
        foreach ([[$lines . 'a', $lines . 'b'], ['a' . $lines, 'b' . $lines], ['a' . $lines . 'b', 'a' . $lines . 'c'], [$mixed('x'), $mixed('y')], [$lines, ''], ['', $lines]] as [$before, $after]) {
            $diff = Text::diff($before, $after);
            self::assertSame($before, \implode("\n", \array_column(\array_filter($diff, static fn (array $l): bool => $l[0] !== 'neu'), 1)));
            self::assertSame($after, \implode("\n", \array_column(\array_filter($diff, static fn (array $l): bool => $l[0] !== 'weg'), 1)));
        }
        self::assertLessThan(1.0, (\hrtime(true) - $start) / 1e9);
    }

    /** B20: Nach vielen Problemen endet die Prüfung eines Belegs. */
    public function testEvidenceCheckStopsAfterManyProblems(): void
    {
        [, $a, $na] = $this->two();
        $head = '{"mulink":"1.0","kind":"evidence",';
        $empty = \rtrim(\str_repeat('"",', 900000), ',');
        $logs = \implode(',', \array_map(static fn (int $i): string => "\"mn_{$i}\":[]", \range(1, 5000)));
        $start = \hrtime(true);
        foreach (["{$head}\"keyLogs\":{},\"entries\":[{$empty}],\"receipts\":[]}", "{$head}\"keyLogs\":{},\"entries\":[],\"receipts\":[{$empty}]}", "{$head}\"keyLogs\":{{$logs}},\"entries\":[]}"] as $json) {
            $file = \fopen('php://temp', 'w+b');
            \fwrite($file, $json);
            \rewind($file);
            $result = $a->evidence()->verifyFile($file);
            self::assertFalse($result['valid']);
            self::assertCount(101, $result['problems']);
        }
        self::assertLessThan(3.0, (\hrtime(true) - $start) / 1e9);
        $upload = ['file' => ['name' => 'x.json', 'type' => 'application/json', 'content' => \str_repeat(' ', 4194305)]];
        self::assertStringContainsString('bis 4 MB', self::visitor($a, $na, null)->post('belege/pruefen', [], $upload));
        self::assertStringNotContainsString('bis 4 MB', self::visitor($a, $na, 'konto-anna')->post('belege/pruefen', [], $upload));
    }
}
