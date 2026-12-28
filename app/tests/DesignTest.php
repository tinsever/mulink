<?php

declare(strict_types=1);

namespace MuLink\Standalone\Tests;

use MuLink\Standalone\Ui\Color;
use MuLink\Standalone\Ui\Design;
use MuLink\Standalone\Ui\Wordmark;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DesignTest extends TestCase
{
    /** @return array<string, array<string, string>> Farben je Ansicht, wie die Vorlage sie am Ende sieht */
    private static function tokens(string $template): array
    {
        $assets = \dirname(__DIR__) . '/assets/';
        $found = [];
        foreach ([$assets . 'app.css', $assets . "vorlagen/{$template}/vorlage.css"] as $file) {
            $css = (string)\file_get_contents($file);
            $start = \strpos($css, ':root {');
            self::assertNotFalse($start, $file);
            $block = \substr($css, $start, (int)\strpos($css, "\n}", $start) - $start);
            \preg_match_all('/--((?:mu|app)-[a-z0-9-]+):\s*light-dark\((#[0-9a-f]{6}),\s*(#[0-9a-f]{6})\)/', $block, $m, \PREG_SET_ORDER);
            foreach ($m as [, $name, $light, $dark]) {
                $found['hell'][$name] = $light;
                $found['dunkel'][$name] = $dark;
            }
        }

        return $found;
    }

    /** @return iterable<string, array{string}> */
    public static function templates(): iterable
    {
        foreach (\glob(\dirname(__DIR__) . '/assets/vorlagen/*/vorlage.json') ?: [] as $file) {
            yield \basename(\dirname($file)) => [\basename(\dirname($file))];
        }
    }

    #[DataProvider('templates')]
    public function testTextIsReadableOnEveryGround(string $template): void
    {
        foreach (self::tokens($template) as $view => $t) {
            foreach (['mu-text', 'mu-muted', 'mu-accent', 'mu-info', 'mu-success', 'mu-warning', 'mu-danger'] as $text) {
                foreach (['app-page', 'mu-surface', 'mu-surface-2', 'app-hover'] as $ground) {
                    self::assertGreaterThanOrEqual(4.5, Color::contrast($t[$text], $t[$ground]), "{$view}: {$text} auf {$ground}");
                }
            }
            foreach (['info', 'success', 'warning', 'danger'] as $tone) {
                self::assertGreaterThanOrEqual(4.5, Color::contrast($t["mu-{$tone}"], $t["mu-{$tone}-background"]), "{$view}: {$tone}");
                self::assertGreaterThanOrEqual(4.5, Color::contrast($t['mu-text'], $t["mu-{$tone}-background"]), "{$view}: Text auf {$tone}");
            }
            foreach (['mu-surface', 'mu-surface-2', 'app-page'] as $ground) {
                self::assertGreaterThanOrEqual(3.0, Color::contrast($t['app-input'], $t[$ground]), "{$view}: Rand der Eingabefelder auf {$ground}");
            }
        }
    }

    #[DataProvider('templates')]
    public function testGroundsMatchTheOnesTheStateColorIsMadeFor(string $template): void
    {
        $tokens = self::tokens($template);
        foreach (['app-page', 'mu-surface', 'mu-surface-2', 'app-hover'] as $ground) {
            self::assertGreaterThanOrEqual(Color::contrast(Color::LIGHT_GROUND, '#000000'), Color::contrast($tokens['hell'][$ground], '#000000'), "hell: {$ground}");
            self::assertGreaterThanOrEqual(Color::contrast(Color::DARK_GROUND, '#ffffff'), Color::contrast($tokens['dunkel'][$ground], '#ffffff'), "dunkel: {$ground}");
        }
    }

    public function testDefaultsWithoutAStateColorMatchTheCalculatedOnes(): void
    {
        $css = (string)\preg_replace('/\s+/', '', (string)\file_get_contents(\dirname(__DIR__) . '/assets/app.css'));
        \preg_match('/:root\{(.*?)\}@supports.*?\{:root\{(.*?)\}\}/', Color::css(Color::FALLBACK), $m);
        foreach (\array_filter(\explode(';', $m[1] . ';' . $m[2])) as $line) {
            self::assertStringContainsString($line . ';', $css);
        }
    }

    public function testBrowsersWithoutLightDarkSeeTheLightView(): void
    {
        $css = (string)\file_get_contents(\dirname(__DIR__) . '/assets/app.css');
        $start = (int)\strpos($css, '@supports not (color: light-dark(');
        \preg_match_all('/--((?:mu|app)-[a-z0-9-]+):\s*(#[0-9a-f]{6})\b/', \substr($css, $start, (int)\strpos($css, "\n}", $start) - $start), $m);
        \preg_match_all('/--((?:mu|app)-[a-z0-9-]+):\s*light-dark\((#[0-9a-f]{6}),/', \substr($css, 0, $start), $all);
        self::assertEqualsCanonicalizing(\array_combine($all[1], $all[2]), \array_combine($m[1], $m[2]));
    }

    #[DataProvider('templates')]
    public function testEveryTemplateIsComplete(string $template): void
    {
        $assets = \dirname(__DIR__) . '/assets/';
        $data = \json_decode((string)\file_get_contents($assets . "vorlagen/{$template}/vorlage.json"), true, 8, \JSON_THROW_ON_ERROR);
        self::assertContains($data['head'], Design::HEADS);
        self::assertContains($data['menu'], Design::MENUS);
        self::assertNotSame('', \trim((string)$data['title']));
        self::assertNotSame('', \trim((string)$data['description']));
        $font = Design::FONTS[$data['font']]['file'];
        self::assertFileExists($assets . 'fonts/' . $font);
        self::assertStringContainsString('fonts/' . $font, (string)\file_get_contents($assets . 'app.css'));
        self::assertStringContainsString(Design::FONTS[$data['font']]['stack'], (string)\file_get_contents($assets . "vorlagen/{$template}/vorlage.css"), 'Schrift in vorlage.json und vorlage.css');
    }

    public function testEveryFontIsPresentAndHasItsLicense(): void
    {
        $assets = \dirname(__DIR__) . '/assets/';
        \preg_match_all('#url\((fonts/[a-z-]+\.woff2)\)#', (string)\file_get_contents($assets . 'app.css'), $m);
        $files = \array_map(static fn (string $file): string => 'fonts/' . \basename($file), \glob($assets . 'fonts/*.woff2') ?: []);
        self::assertEqualsCanonicalizing($files, \array_unique($m[1]));
        foreach (['archivo' => 'ARCHIVO', 'sofia-sans' => 'SOFIA-SANS', 'ysabeau-office' => 'YSABEAU'] as $font => $license) {
            self::assertNotSame([], \array_filter($files, static fn (string $file): bool => \str_starts_with($file, "fonts/{$font}-")));
            self::assertStringContainsString('SIL OPEN FONT LICENSE', \strtoupper((string)\file_get_contents($assets . "lizenzen/{$license}.txt")));
        }
    }

    public function testNothingIsLoadedFromElsewhere(): void
    {
        $assets = \dirname(__DIR__) . '/assets/';
        foreach ([$assets . 'app.css', $assets . 'app.js', ...(\glob($assets . 'vorlagen/*/vorlage.css') ?: []), \dirname(__DIR__, 2) . '/lib/resources/ui/mu.css', \dirname(__DIR__, 2) . '/lib/resources/ui/mu.js'] as $file) {
            $text = \str_replace('http://www.w3.org/', '', (string)\file_get_contents($file));
            self::assertDoesNotMatchRegularExpression('#(url\(["\']?|import |src=["\'])(https?:)?//#', $text, $file);
        }
    }

    public function testStateNameIsSetAsAWordmark(): void
    {
        self::assertSame(['form' => 'Republik', 'own' => 'Navaria'], Wordmark::split('Republik Navaria'));
        self::assertSame(['form' => 'Freie Stadt', 'own' => 'Süderhaven'], Wordmark::split('Freie Stadt Süderhaven'));
        self::assertSame(['form' => '', 'own' => 'Oa'], Wordmark::split('Oa'));
        self::assertStringContainsString('&lt;b&gt;', Wordmark::html('Republik <b>'));
        self::assertGreaterThan(Wordmark::fit('Republik Navaria'), Wordmark::fit('Großherzogtum Niederwaldkirchen-Hohentannensee'));
    }
}
