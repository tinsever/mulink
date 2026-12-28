<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Renderer;
use MuLink\Ui\Text;
use PHPUnit\Framework\TestCase;

final class UiTest extends TestCase
{
    public function testOverviewForGuestsAndFigures(): void
    {
        $world = new World();
        $node = $world->node('navaria.example');
        $state = $world->state('navaria.example', 'Navaria', $node);
        $guest = new Browser($node, $state, new TestSession(null));
        self::assertStringContainsString('<h1>Navaria</h1>', $guest->get(''));
        World::figure($node, $state, 'Anna');
        $anna = new Browser($node, $state, new TestSession('konto-anna'));
        self::assertStringContainsString('Ungelesene Post', $anna->get(''));
        $anna->get('gibt-es-nicht');
        self::assertSame(404, $anna->page?->status);
    }

    public function testTextIsEscaped(): void
    {
        self::assertSame('<p>&lt;b&gt; <strong>fett</strong></p>', Text::html('<b> **fett**'));
        self::assertStringNotContainsString('javascript:', \strip_tags(Text::html('[x](javascript:alert(1))'), '<a>') === '' ? '' : (string)\preg_replace('/>[^<]*</', '><', Text::html('[x](javascript:alert(1))')));
        self::assertStringContainsString('<a href="https://a.example/?a=1&amp;b=2" rel="nofollow noopener ugc" target="_blank">', Text::html('Siehe https://a.example/?a=1&b=2.'));
        self::assertSame([['gleich', 'a'], ['weg', 'b'], ['neu', 'x'], ['gleich', 'c']], Text::diff("a\nb\nc", "a\nx\nc"));
    }

    public function testNumbers(): void
    {
        self::assertSame('1234.5', CaseForm::decimal('1.234,5'));
        self::assertSame('1234567', CaseForm::decimal('1.234.567'));
        self::assertSame('12.50', CaseForm::decimal('12.50'));
        self::assertSame('0.05', CaseForm::decimal('0,05'));
        self::assertSame('1.234.567,50', CaseForm::number('1234567.5', 2));
        self::assertSame('−12', CaseForm::number('-12'));
    }

    /** Achsen tragen runde Werte, beginnen bei null und zeigen nur dann einen Ausschnitt, wenn die Werte dicht beieinander liegen. */
    public function testChartAxisHasRoundValues(): void
    {
        $axis = static function (array $values, array $options = []): array {
            $points = \array_map(static fn (int $i, float $v): array => ['x' => \sprintf('%02d.12.2026', $i + 1), 'y' => $v], \array_keys($values), $values);
            $html = (new \ReflectionMethod(Renderer::class, 'chart'))->invoke(new Renderer(), $points, ['title' => 'Kurs'] + $options);
            \preg_match_all('#<text class="mu-chart-label"[^>]*text-anchor="end">([^<]+)</text>#', $html, $labels);
            self::assertStringContainsString('>01.12.</text>', $html);
            self::assertStringContainsString('<th scope="row">01.12.2026</th>', $html);

            return $labels[1];
        };
        self::assertSame(['0', '5.000', '10.000', '15.000'], $axis([3979.57, 10887.62, 4520.88]));
        self::assertSame(['0', '2.000', '4.000', '6.000'], $axis([0.0, 4900.0, 0.0]));
        self::assertSame(['0', '100.000', '200.000', '300.000'], $axis([236000.0, 236000.0]));
        self::assertSame(['0,83', '0,84', '0,85', '0,86', '0,87'], $axis([0.8312, 0.8655, 0.8421]));
        self::assertSame(['98', '100', '102', '104', '106'], $axis([99.34, 105.5]));
        self::assertSame(['−2.000', '0', '2.000', '4.000'], $axis([-1500.0, 3000.0]));
        self::assertSame(['0,0', '0,5', '1,0'], $axis([0.0, 0.0]));
        self::assertSame(['0', '200', '400', '600'], $axis([487.58, 600.0], ['type' => 'bar']));
    }
}
