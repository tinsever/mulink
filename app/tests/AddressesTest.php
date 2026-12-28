<?php

declare(strict_types=1);

namespace MuLink\Standalone\Tests;

use MuLink\Federation\State;
use MuLink\Standalone\Http\Addresses;
use MuLink\Standalone\Http\Input;
use MuLink\Standalone\Tests\Support\Instance;
use MuLink\Standalone\Ui\Color;
use MuLink\Ui\Ui;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AddressesTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $server = [];

    /** @var array<string, mixed> */
    private array $query = [];

    protected function setUp(): void
    {
        [$this->server, $this->query] = [$_SERVER, $_GET];
    }

    protected function tearDown(): void
    {
        [$_SERVER, $_GET] = [$this->server, $this->query];
    }

    private static function state(string $handle, bool $default): State
    {
        return new State('st_' . $handle, $handle, \ucfirst($handle), $default, [], 'active', 0, 'spiel.example' . ($default ? '' : '/' . $handle), false, null);
    }

    public function testPagesWithAndWithoutRewriting(): void
    {
        $main = self::state('navaria', true);
        $second = self::state('suedmark', false);
        $short = new Addresses('https://spiel.example/staat', true);
        $long = new Addresses('https://spiel.example/staat', false);
        self::assertSame('https://spiel.example/staat/', $short->page('', $main));
        self::assertSame('https://spiel.example/staat/post/neu?an=mira%40navaria', $short->page('post/neu', $main, ['an' => 'mira@navaria']));
        self::assertSame('https://spiel.example/staat/index.php?r=post/neu&an=mira%40navaria', $long->page('post/neu', $main, ['an' => 'mira@navaria']));
        self::assertSame('https://spiel.example/staat/suedmark/post', $short->page('post', $second));
        self::assertSame('https://spiel.example/staat/index.php?r=suedmark', $long->page('', $second));
        self::assertSame('https://spiel.example/staat/index.php?r=post&ordner=alt#ende', $long->page('post?ordner=alt#ende', $main));
        self::assertSame('https://spiel.example/staat/figuren/M%C3%BCller%20%26%20Co', $short->page('figuren/Müller & Co', $main));
        self::assertSame($short->page('automatik/neu/modul:art', $main), $short->page('automatik/neu/' . \rawurlencode('modul:art'), $main));
    }

    public function testEndpointsNeverDependOnRewriting(): void
    {
        $state = self::state('navaria', true);
        foreach ([true, false] as $rewrite) {
            self::assertSame('https://spiel.example/index.php?x=inbox&s=navaria', (new Addresses('https://spiel.example', $rewrite))->endpoint('inbox', $state));
        }
    }

    public function testReservedHandleGetsATilde(): void
    {
        $addresses = new Addresses('https://spiel.example', true);
        $states = [self::state('navaria', true), self::state('post', false), self::state('suedmark', false)];
        self::assertSame('https://spiel.example/~post/figuren', $addresses->page('figuren', $states[1]));
        $resolve = static function (string $path) use ($states): array {
            [$state, $route] = Addresses::resolve($path, $states);

            return [$state?->handle, $route];
        };
        self::assertSame(['navaria', 'post/neu'], $resolve('post/neu'));
        self::assertSame(['post', 'figuren'], $resolve('~post/figuren'));
        self::assertSame(['suedmark', 'post'], $resolve('suedmark/post'));
        self::assertSame(['suedmark', ''], $resolve('suedmark'));
        self::assertSame(['navaria', ''], $resolve(''));
        self::assertSame(['navaria', 'gibtesnicht'], $resolve('gibtesnicht'));
        self::assertSame([null, 'post'], Addresses::resolve('post', []));
    }

    public function testEveryPageOfTheApplicationIsReserved(): void
    {
        $ui = Instance::create()->app->node()->ui();
        $routes = (new \ReflectionProperty(Ui::class, 'routes'))->getValue($ui);
        $first = \array_filter(\array_unique(\array_map(static fn (array $r): string => \explode('/', $r['pattern'])[0], $routes)), static fn (string $s): bool => $s !== '' && $s[0] !== '{');
        self::assertGreaterThan(20, \count($first));
        self::assertSame([], \array_values(\array_diff($first, Addresses::RESERVED)), 'Diese Wörter fehlen in Addresses::RESERVED.');
    }

    /** @param array<string, mixed> $query */
    private static function input(string $uri, string $script = '/index.php', array $query = [], array $server = []): Input
    {
        $_GET = $query;
        $_SERVER = $server + ['SCRIPT_NAME' => $script, 'REQUEST_URI' => $uri, 'HTTP_HOST' => 'Spiel.example', 'SERVER_PORT' => '80'];

        return Input::fromGlobals();
    }

    /** @return iterable<string, array{string, string, array<string, string>, string, string}> */
    public static function requests(): iterable
    {
        yield 'Startseite' => ['/', '/index.php', [], '', ''];
        yield 'umgeschrieben' => ['/post/neu?an=x', '/index.php', ['an' => 'x'], '', 'post/neu'];
        yield 'Unterordner' => ['/staat/post/neu', '/staat/index.php', [], '/staat', 'post/neu'];
        yield 'Unterordner ohne Schrägstrich' => ['/staat', '/staat/index.php', [], '/staat', ''];
        yield 'ohne Umschreiben' => ['/staat/index.php?r=post/neu', '/staat/index.php', ['r' => 'post/neu'], '/staat', 'post/neu'];
        yield 'mit index.php im Weg' => ['/index.php/post', '/index.php', [], '', 'post'];
        yield 'Umlaute' => ['/figuren/M%C3%BCller%20A', '/index.php', [], '', 'figuren/Müller A'];
    }

    /** @param array<string, string> $query */
    #[DataProvider('requests')]
    public function testRequestIsUnderstood(string $uri, string $script, array $query, string $base, string $path): void
    {
        $input = self::input($uri, $script, $query);
        self::assertSame([$base, $path, 'spiel.example', ''], [$input->base, $input->path, $input->host, $input->endpoint]);
        self::assertArrayNotHasKey('r', $_GET, 'Der Steuerparameter darf nicht in Rücksprungadressen geraten.');
    }

    public function testEndpointsAndAuthorizationHeader(): void
    {
        $input = self::input('/index.php?x=api&s=navaria&seite=2', '/index.php', ['x' => 'api', 's' => 'navaria', 'seite' => '2'], ['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer abc']);
        self::assertSame(['api', 'navaria'], [$input->endpoint, $input->handle]);
        self::assertSame(['seite' => '2'], $_GET);
        self::assertSame('Bearer abc', $_SERVER['HTTP_AUTHORIZATION']);
        self::assertSame('mulink', self::input('/.well-known/mulink.json')->endpoint);
        self::assertSame('mulink', self::input('/staat/.well-known/mulink.json', '/staat/index.php')->endpoint);
    }

    public function testHttpsBehindProxy(): void
    {
        self::assertFalse(self::input('/')->https);
        self::assertTrue(self::input('/', server: ['HTTPS' => 'on'])->https);
        self::assertTrue(self::input('/', server: ['HTTP_X_FORWARDED_PROTO' => 'https, http'])->https);
        self::assertFalse(self::input('/', server: ['HTTPS' => 'off'])->https);
    }

    public function testRewriteMarker(): void
    {
        self::assertTrue(self::input('/', server: ['SERVER_SOFTWARE' => 'Apache', 'REDIRECT_MULINK_REWRITE' => '1'])->rewriteSeen);
        self::assertFalse(self::input('/', server: ['SERVER_SOFTWARE' => 'Apache/2.4'])->rewriteSeen);
        self::assertNull(self::input('/', server: ['SERVER_SOFTWARE' => 'nginx'])->rewriteSeen);
    }

    public function testStateColorAlwaysReadable(): void
    {
        foreach (['#ffff00', '#ffffff', '#000000', '#1d5c63', '#ff8800', '#8fd3ff', '#7a7a7a', '#c00000', '#00ff00'] as $color) {
            foreach (['light' => ['#ffffff', Color::LIGHT_GROUND], 'dark' => ['#131417', Color::DARK_GROUND]] as $theme => $grounds) {
                $tokens = $theme === 'light' ? Color::light($color) : Color::dark($color);
                foreach ([['accent', 'on'], ['field', 'field-text'], ['field', 'field-muted'], ['field-hover', 'field-text'], ['deep', 'deep-text'], ['deep', 'deep-muted'], ['deep-hover', 'deep-text'], ['button', 'button-text'], ['button-hover', 'button-text']] as [$ground, $text]) {
                    self::assertGreaterThanOrEqual(4.5, Color::contrast($tokens[$ground], $tokens[$text]), "{$color} {$theme}: {$text} auf {$ground}");
                }
                foreach ([...$grounds, $tokens['soft']] as $ground) {
                    self::assertGreaterThanOrEqual(4.5, Color::contrast($tokens['accent'], $ground), "{$color} {$theme} auf {$ground}");
                }
            }
        }
        self::assertSame(Color::FALLBACK, Color::clean('rot; } body { display: none'));
    }
}
