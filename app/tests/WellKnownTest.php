<?php

declare(strict_types=1);

namespace MuLink\Standalone\Tests;

use MuLink\Standalone\App;
use MuLink\Standalone\Paths;
use MuLink\Standalone\Tests\Support\Instance;
use PHPUnit\Framework\TestCase;

/** Mehrere Instanzen auf einer Domain teilen sich `/.well-known/mulink.json`. */
final class WellKnownTest extends TestCase
{
    private string $web;

    protected function setUp(): void
    {
        $this->web = Instance::folder();
    }

    private function instance(string $folder, bool $rewrite): Instance
    {
        $root = \rtrim($this->web . '/' . $folder, '/');
        @\mkdir($root, 0755, true);

        return Instance::create(['rewrite' => $rewrite], \rtrim('http://127.0.0.1:1/' . $folder, '/'), new Paths($root, $root . '/daten', \dirname(__DIR__, 2) . '/lib'));
    }

    /** @return array<string, array<string, mixed>> */
    private function published(): array
    {
        $document = \json_decode((string)\file_get_contents($this->web . '/.well-known/mulink.json'), true);

        return \array_column($document['states'], null, 'address');
    }

    public function testMainFolderAnswersItself(): void
    {
        $app = $this->instance('', true)->app;
        self::assertSame('dynamic', $app->wellKnown()->install());
        self::assertFileDoesNotExist($this->web . '/.well-known/mulink.json');
    }

    public function testInstancesShareOneFile(): void
    {
        $first = $this->instance('staat', true);
        self::assertSame('written', $first->app->wellKnown()->install());
        self::assertSame(['127.0.0.1:1/staat'], \array_keys($this->published()));
        self::assertFalse($this->published()['127.0.0.1:1/staat']['default']);

        $second = $this->instance('insel', false);
        self::assertSame('written', $second->app->wellKnown()->install());
        self::assertSame(['127.0.0.1:1/insel', '127.0.0.1:1/staat'], self::sorted($this->published()));

        // Die Instanz im Hauptordner antwortet sonst selbst. Hier verdeckt die Datei ihre Antwort.
        $main = $this->instance('', true);
        $main->clock->advance(4000);
        $main->app->backgroundRun()->run('cli', 1);
        self::assertSame(['127.0.0.1:1', '127.0.0.1:1/insel', '127.0.0.1:1/staat'], self::sorted($this->published()));
        self::assertTrue($this->published()['127.0.0.1:1']['default']);

        // Änderungen am Profil stehen sofort in der Datei, fremde Einträge bleiben.
        $before = $this->published();
        $first->app->node()->states()->update($first->state, 'Neuer Name', []);
        $first->app->node()->runDeferred();
        $after = $this->published();
        self::assertNotSame($before['127.0.0.1:1/staat']['profile'], $after['127.0.0.1:1/staat']['profile']);
        self::assertSame($before['127.0.0.1:1/insel'], $after['127.0.0.1:1/insel']);
    }

    /** @param array<string, mixed> $published @return list<string> */
    private static function sorted(array $published): array
    {
        $keys = \array_keys($published);
        \sort($keys);

        return $keys;
    }

    public function testReadOnlyMainFolderOffersTheFile(): void
    {
        if (\function_exists('posix_geteuid') && \posix_geteuid() === 0) {
            self::markTestSkipped('Als root ist jeder Ordner beschreibbar.');
        }
        $instance = $this->instance('staat', true);
        \chmod($this->web, 0555);
        try {
            self::assertSame('failed', $instance->app->wellKnown()->install());
            self::assertSame($instance->state->id, \json_decode($instance->app->wellKnown()->content(), true)['states'][0]['id']);
            self::assertSame('Redirect 302 /.well-known/mulink.json http://127.0.0.1:1/staat/index.php?x=mulink', $instance->app->wellKnown()->redirectRule());
        } finally {
            \chmod($this->web, 0755);
        }
    }

    public function testBrokenFileIsReplaced(): void
    {
        $app = $this->instance('staat', true)->app;
        \mkdir($this->web . '/.well-known');
        foreach (['kein JSON', '{"states":"x"}', '{"states":[1,{"address":5}]}'] as $content) {
            \file_put_contents($this->web . '/.well-known/mulink.json', $content);
            self::assertSame('written', (new App($app->paths))->wellKnown()->install());
            self::assertSame(['127.0.0.1:1/staat'], \array_keys($this->published()));
        }
    }
}
