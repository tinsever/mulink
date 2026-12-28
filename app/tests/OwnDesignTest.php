<?php

declare(strict_types=1);

namespace MuLink\Standalone\Tests;

use MuLink\Standalone\Http\Headers;
use MuLink\Standalone\Tests\Support\Instance;
use MuLink\Standalone\Tests\Support\Server;
use MuLink\Standalone\Tests\Support\Visitor;
use MuLink\Standalone\Ui\Color;
use MuLink\Standalone\Ui\Css;
use MuLink\Standalone\Ui\Design;
use MuLink\Standalone\Ui\DesignStore;
use MuLink\Standalone\Ui\FontFile;
use MuLink\Standalone\Ui\LogoCheck;
use MuLink\Support\UserError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Eigene Gestaltung: Entwurf, Übernahme, eigenes CSS, Dateien, Notausgang und die Trennung der Staaten. */
final class OwnDesignTest extends TestCase
{
    /** @return array{Instance, Visitor} */
    private static function instance(): array
    {
        $paths = Instance::paths();
        $server = new Server($paths->root, $paths->data);
        $instance = Instance::create(['allow_insecure' => true], $server->url, $paths);
        $visitor = new Visitor($server->url, $server);
        $visitor->login('Leitung');

        return [$instance, $visitor];
    }

    private static function font(): string
    {
        return (string)\file_get_contents(\dirname(__DIR__) . '/assets/fonts/sofia-sans-latin-ext.woff2');
    }

    private static function png(int $red = 200, int $green = 30, int $blue = 30): string
    {
        $image = \imagecreatetruecolor(60, 20);
        \imagefill($image, 0, 0, (int)\imagecolorallocate($image, $red, $green, $blue));
        \ob_start();
        \imagepng($image);

        return (string)\ob_get_clean();
    }

    /** @return list<string> */
    private static function stylesheets(Visitor $visitor): array
    {
        $files = [];
        foreach ($visitor->dom()->query('//link[@rel="stylesheet"]') as $link) {
            $files[] = $link->getAttribute('href');
        }

        return $files;
    }

    private static function ownStylesheet(Visitor $visitor): string
    {
        $own = \array_values(\array_filter(self::stylesheets($visitor), static fn (string $url): bool => \str_contains($url, 'auftritt=')));

        return $own === [] ? '' : \end($own);
    }

    public function testDraftIsVisibleOnlyToItsAccountUntilItIsApplied(): void
    {
        [$instance, $visitor] = self::instance();
        $guest = new Visitor($visitor->server->url);
        $instance->app->accounts()->create('Zweite', 'zweite@navaria.example', Instance::PASSWORD, true);
        $second = new Visitor($visitor->server->url);
        $second->login('Zweite');
        $visitor->get('/verwaltung/aussehen');
        $visitor->submit('Vorschau', ['template' => 'residenz', 'color' => '#7a1f2b', 'radius' => 'large']);
        self::assertStringContainsString('Dein Entwurf.', $visitor->text());
        self::assertStringContainsString('--mu-radius:18px', $visitor->html);
        self::assertStringContainsString('vorlagen/residenz/', $visitor->get('/'));
        foreach ([$guest, $second] as $other) {
            $other->get('/');
            self::assertStringContainsString('vorlagen/' . Design::DEFAULT . '/', $other->html);
            self::assertStringNotContainsString('Dein Entwurf', $other->text());
        }
        self::assertStringContainsString('app-front', $visitor->get('/verwaltung/startseite/vorschau'), 'Der Entwurf ist auch als Besucher zu sehen.');
        self::assertStringContainsString('vorlagen/residenz/', $visitor->html);
        $visitor->submit('Übernehmen');
        self::assertStringNotContainsString('Dein Entwurf', $visitor->text());
        self::assertStringContainsString('vorlagen/residenz/', $guest->get('/'));
        $state = $instance->reopen()->node()->states()->default();
        self::assertSame('#7a1f2b', $state->text('color'), 'Die Farbe steht im Profil, damit andere Staaten sie sehen.');
        $visitor->get('/verwaltung/protokoll');
        self::assertStringContainsString('Gestaltung geändert', $visitor->text());
    }

    public function testDraftCanBeDiscarded(): void
    {
        [$instance, $visitor] = self::instance();
        $visitor->get('/verwaltung/aussehen');
        $visitor->submit('Vorschau', ['template' => 'kanzlei']);
        $visitor->submit('Verwerfen');
        self::assertStringContainsString('vorlagen/' . Design::DEFAULT . '/', $visitor->html);
        $settings = $instance->reopen()->node()->settings;
        self::assertSame([[], []], [(array)$settings->get($instance->state->id, 'design', []), (array)$settings->get($instance->state->id, 'design_drafts', [])]);
    }

    public function testOwnFontLogoAndHeaderPictureAppear(): void
    {
        [, $visitor] = self::instance();
        $visitor->get('/verwaltung/aussehen');
        $visitor->submit('Vorschau', ['text' => 'own', 'banner_alt' => 'Hafen "Nord"', 'logo_ground' => 'light', 'field_own' => '1', 'field' => '#ffe600'], ['text_file' => ['meine-schrift.woff2', self::font()], 'logo' => ['logo.png', self::png()], 'banner' => ['hafen.png', self::png(10, 90, 160)]]);
        $visitor->submit('Übernehmen');
        $guest = new Visitor($visitor->server->url);
        $guest->get('/');
        self::assertStringContainsString('font-family:mulink-text', $guest->html);
        $dom = $guest->dom();
        self::assertSame('Republik Navaria', $dom->query('//h1//img[contains(@class, "app-logo-light")]')->item(0)?->getAttribute('alt'));
        $banner = $dom->query('//div[contains(@class, "app-banner")]/img')->item(0);
        self::assertSame('Hafen "Nord"', $banner?->getAttribute('alt'));
        \preg_match('/src:url\("([^"]+)"\)/', $guest->html, $m);
        foreach ([[$m[1], 'font/woff2'], [$banner->getAttribute('src'), 'image/png']] as [$url, $type]) {
            $guest->get($url);
            self::assertSame([200, $type, 'nosniff', "default-src 'none'; sandbox"], [$guest->status, $guest->headers['content-type'], $guest->headers['x-content-type-options'], $guest->headers['content-security-policy']], $url);
        }
        // Kopfbilder stehen für Angemeldete nur, wenn der Betreiber es will.
        self::assertSame(0, \substr_count($visitor->get('/'), 'class="app-banner'));
    }

    public function testBrokenUploadsAreRejectedWithoutTrace(): void
    {
        [$instance, $visitor] = self::instance();
        foreach (['text_file' => ['schrift.woff2', 'wOF2 kaputt'], 'logo' => ['logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'], 'banner' => ['bild.png', '<html>']] as $field => $file) {
            $visitor->get('/verwaltung/aussehen');
            $visitor->submit('Vorschau', [], [$field => $file]);
            self::assertStringNotContainsString('Dein Entwurf', $visitor->text(), $field);
            self::assertSame(1, $visitor->dom()->query("//input[@name='{$field}'][@aria-invalid='true']")->length, $field);
        }
        self::assertSame(0, (int)$instance->reopen()->node()->db->value('SELECT COUNT(*) FROM {site_file}'));
    }

    public function testOwnCssReachesEveryPageExceptItsEditor(): void
    {
        [, $visitor] = self::instance();
        $visitor->get('/verwaltung/aussehen/css');
        $visitor->submit('Vorschau', ['css' => ".app-head { background: url(muster.png) }\n.app-title::before { content: '\\2605' }"], ['file[]' => ['muster.png', self::png()]]);
        self::assertStringContainsString('Dein Entwurf.', $visitor->text());
        self::assertSame('', self::ownStylesheet($visitor), 'Der Editor bleibt auch bei kaputtem CSS bedienbar.');
        self::assertStringContainsString('Dein Entwurf ohne eigenes CSS.', $visitor->get('/?gestaltung=aus'));
        $visitor->get('/?gestaltung=an');
        self::assertNotSame('', self::ownStylesheet($visitor));
        $visitor->get('/verwaltung/aussehen/css');
        $guest = new Visitor($visitor->server->url);
        $guest->get('/');
        self::assertSame('', self::ownStylesheet($guest));
        $visitor->submit('Übernehmen');
        $guest->get('/');
        $url = self::ownStylesheet($guest);
        self::assertSame($url, self::stylesheets($guest)[3] ?? '', 'Eigenes CSS steht nach allen anderen.');
        self::assertGreaterThan(\strpos($guest->html, '</style>'), \strpos($guest->html, \htmlspecialchars($url)));
        $css = $guest->get($url);
        self::assertSame(['text/css; charset=utf-8', 'nosniff'], [$guest->headers['content-type'], $guest->headers['x-content-type-options']]);
        self::assertSame(1, \preg_match('/url\("(\?auftritt=navaria&datei=[0-9a-f]{40})"\)/', $css, $m));
        $guest->get('/index.php' . $m[1]);
        self::assertSame([200, 'image/png'], [$guest->status, $guest->headers['content-type']]);
        // Notausgang
        $guest->get('/?gestaltung=aus');
        self::assertSame('', self::ownStylesheet($guest));
        self::assertStringContainsString('ohne eigenes CSS', $guest->text());
        $guest->get('/');
        self::assertSame('', self::ownStylesheet($guest));
        $guest->get('/?gestaltung=an');
        self::assertSame($url, self::ownStylesheet($guest));
        self::assertStringNotContainsString('gestaltung=an', $guest->url);
    }

    public function testDesignFolderSurvivesInTheDataDirectory(): void
    {
        [$instance, $visitor] = self::instance();
        $visitor->get('/verwaltung/aussehen/css');
        $visitor->submit('Ordner anlegen');
        $folder = $instance->app->paths->data('gestaltung/navaria');
        self::assertFileExists($folder . '/.htaccess');
        \file_put_contents($folder . '/stil.css', '.app-foot { background: url("wellen.svg") }');
        \file_put_contents($folder . '/wellen.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
        \file_put_contents($folder . '/geheim.php', '<?php echo 1;');
        $guest = new Visitor($visitor->server->url);
        $guest->get('/');
        $css = $guest->get(self::ownStylesheet($guest));
        self::assertStringContainsString('url("?auftritt=navaria&ordner=wellen.svg")', $css);
        $guest->get('/index.php?auftritt=navaria&ordner=wellen.svg');
        self::assertSame([200, 'image/svg+xml', "default-src 'none'; style-src 'unsafe-inline'; sandbox"], [$guest->status, $guest->headers['content-type'], $guest->headers['content-security-policy']]);
        foreach (['geheim.php', '../../config.php', '..%2f..%2fconfig.php', '.htaccess', 'fehlt.png', 'index.php'] as $name) {
            $guest->get('/index.php?auftritt=navaria&ordner=' . $name);
            self::assertSame(404, $guest->status, $name);
        }
        \sleep(1);
        \file_put_contents($folder . '/stil.css', '@import "https://boese.example/x.css"; body { color: red }');
        $guest->get('/');
        self::assertStringNotContainsString('boese', $guest->get(self::ownStylesheet($guest)));
        $visitor->get('/verwaltung/aussehen/css');
        self::assertStringContainsString('stil.css im Ordner gilt nicht. Zeile 1: @import ist nicht erlaubt.', $visitor->text());
    }

    public function testStatesOnOneServerDoNotInfluenceEachOther(): void
    {
        [$instance, $visitor] = self::instance();
        $node = $instance->app->node();
        $second = $node->states()->create('Freistaat Sorben', 'sorben', ['color' => '#336600']);
        $store = new DesignStore($instance->app);
        $account = $instance->app->accounts()->operators()[0];
        $css = $store->addCss($instance->state, 'body { background: url(a.png) }', ['a.png' => $store->addCssFile($instance->state, self::png(), 'a.png', 'file')]);
        $store->saveDraft($instance->state, $account, ['template' => 'kanzlei', 'css' => $css]);
        $store->apply($instance->state, $account);
        $guest = new Visitor($visitor->server->url);
        $guest->get('/');
        self::assertNotSame('', self::ownStylesheet($guest));
        $guest->get('/sorben');
        self::assertSame(200, $guest->status);
        self::assertSame('', self::ownStylesheet($guest));
        self::assertStringContainsString('vorlagen/' . Design::DEFAULT . '/', $guest->html);
        $file = (string)$node->db->value("SELECT id FROM {site_file} WHERE kind = 'image'");
        foreach (['datei=' . $file, 'stil=' . $css] as $query) {
            $guest->get('/index.php?auftritt=navaria&' . $query);
            self::assertSame(200, $guest->status, $query);
            $guest->get('/index.php?auftritt=sorben&' . $query);
            self::assertSame(404, $guest->status, $query);
            $guest->get('/index.php?auftritt=unbekannt&' . $query);
            self::assertSame(404, $guest->status, $query);
        }
        // CSS verrät sich nicht als Datei, eine Datei nicht als CSS.
        foreach (['datei=' . $css, 'stil=' . $file, 'datei[]=x', ''] as $query) {
            $guest->get('/index.php?auftritt=navaria&' . $query);
            self::assertSame(404, $guest->status, $query);
        }
        self::assertSame([], (array)$node->settings->get($second->id, 'design', []));
    }

    public function testDesignTravelsAsAFile(): void
    {
        [$instance, $visitor] = self::instance();
        $visitor->get('/verwaltung/aussehen/css');
        $visitor->submit('Vorschau', ['css' => '.mu-tile { background: url(muster.png) }'], ['file[]' => ['muster.png', self::png()]]);
        $visitor->get('/verwaltung/aussehen');
        $visitor->submit('Vorschau', ['template' => 'kanzlei', 'heading' => 'own', 'density' => 'roomy', 'scheme' => 'dark', 'color' => '#7a1f2b'], ['heading_file' => ['titel.woff2', self::font()], 'banner' => ['b.png', self::png(1, 2, 3)]]);
        $visitor->submit('Übernehmen');
        $json = $visitor->get('/verwaltung/aussehen/ausgeben');
        self::assertStringStartsWith('attachment;', $visitor->headers['content-disposition']);
        self::assertStringNotContainsString('leitung@', $json);
        $before = $instance->reopen();
        $saved = (array)$before->node()->settings->get($instance->state->id, 'design');
        $visitor->get('/verwaltung/aussehen/datei');
        $visitor->submit('Gestaltung zurücksetzen');
        $other = $instance->reopen();
        self::assertSame([], (array)$other->node()->settings->get($instance->state->id, 'design'));
        $visitor->get('/verwaltung/aussehen/datei');
        $visitor->submit('Als Entwurf öffnen', [], ['file' => ['gestaltung.json', $json]]);
        self::assertStringContainsString('Sie enthält eigenes CSS.', $visitor->text());
        $visitor->submit('Übernehmen');
        self::assertEquals($saved, (array)$instance->reopen()->node()->settings->get($instance->state->id, 'design'));
    }

    public function testManipulatedDesignFilesAreRejected(): void
    {
        [$instance] = self::instance();
        $store = new DesignStore($instance->app);
        $file = static fn (array $design, array $files = [], int $version = 1): string => (string)\json_encode(['format' => 'mulink-gestaltung', 'version' => $version, 'design' => $design, 'files' => $files]);
        $id = \str_repeat('a', 40);
        foreach ([
            '', '[]', '{"format":"anderes"}', $file([], [], 2), $file(['logo' => ['id' => $id]]), $file(['logo' => ['id' => $id]], [$id => ['data' => \base64_encode('<svg/>')]]), $file(['textFile' => ['id' => $id]], [$id => ['data' => \base64_encode('OTTO')]]),
            $file(['css' => ['css' => '@import "x"', 'files' => []]]), $file(['css' => ['css' => 'a{}', 'files' => ['../x.png' => $id]]], [$id => ['data' => \base64_encode(self::png())]]), $file(['css' => ['css' => 'a{background:url(https://boese.example)}']]),
        ] as $json) {
            try {
                $store->import($instance->state, $json);
                self::fail('Angenommen: ' . $json);
            } catch (UserError $e) {
                self::assertSame('file', $e->field, $json);
            }
        }
        // Unbekannte und falsche Angaben fallen still weg.
        $clean = $store->import($instance->state, $file(['template' => '../x', 'radius' => '1px;}body{', 'color' => 'red;', 'head' => ['x'], 'text' => 'own', 'css' => 'body{}', 'banner' => 'x', 'fremd' => 1]));
        self::assertSame(Design::clean([]), $clean);
        self::assertStringNotContainsString('body{', Design::of($instance->app, $instance->state, ['radius' => '1px;}body{'])->style('X'));
    }

    public function testConsoleResetsTheDesign(): void
    {
        [$instance, $visitor] = self::instance();
        $visitor->get('/verwaltung/aussehen/css');
        $visitor->submit('Vorschau', ['css' => 'body { display: none }']);
        $visitor->submit('Übernehmen');
        $folder = $instance->app->paths->prepareData('gestaltung') . '/navaria';
        \mkdir($folder);
        \file_put_contents($folder . '/stil.css', 'body{}');
        $run = static fn (string ...$arguments): string => (string)\shell_exec(\implode(' ', \array_map(\escapeshellarg(...), [\PHP_BINARY, \dirname(__DIR__) . '/bin/console', 'gestaltung', '--daten=' . $instance->app->paths->data, ...$arguments])) . ' 2>&1');
        self::assertStringContainsString('Eigenes CSS ist abgeschaltet', $run('--kuerzel=navaria'));
        self::assertFileDoesNotExist($folder . '/stil.css');
        self::assertFileExists($folder . '/stil.aus.css');
        $visitor->get('/');
        self::assertSame('', self::ownStylesheet($visitor));
        $visitor->get('/verwaltung/aussehen');
        $visitor->submit('Vorschau', ['template' => 'kanzlei']);
        $visitor->submit('Übernehmen');
        self::assertStringContainsString('übliche Vorlage', $run('--kuerzel=navaria', '--alles'));
        self::assertStringContainsString('vorlagen/' . Design::DEFAULT . '/', $visitor->get('/'));
        self::assertStringContainsString('gibt es hier nicht', $run('--kuerzel=fehlt'));
    }

    public function testOnlyOperatorsMayChangeTheDesign(): void
    {
        [$instance, $visitor] = self::instance();
        $instance->app->accounts()->create('Elin', 'elin@navaria.example', Instance::PASSWORD, false);
        $player = new Visitor($visitor->server->url);
        $player->login('Elin');
        foreach (['', '/css', '/datei', '/ausgeben', '/entwurf'] as $page) {
            $player->get('/verwaltung/aussehen' . $page);
            self::assertSame(403, $player->status, $page);
        }
        // Ein Entwurf wirkt nicht mehr, wenn das Konto seine Rechte verliert.
        $store = new DesignStore($instance->app);
        $store->saveDraft($instance->state, (string)$instance->app->accounts()->byLogin('Elin')?->id, ['template' => 'kanzlei']);
        self::assertStringNotContainsString('vorlagen/kanzlei/', $player->get('/'));
    }

    public function testContentSecurityPolicyStaysStrict(): void
    {
        self::assertSame("default-src 'none'; script-src 'self'; style-src 'self' 'nonce-x'; img-src 'self' data:; font-src 'self'; connect-src 'self'; form-action 'self' https:; base-uri 'none'; frame-ancestors 'none'", Headers::page("'self' 'nonce-x'", false, true)['Content-Security-Policy']);
    }

    // CSS

    /** @return iterable<string, array{string}> */
    public static function goodCss(): iterable
    {
        foreach (['', ':root { --mu-radius: 12px; --x: calc(1px + 2 * var(--y)) }', '@media (min-width: 40rem) { a:hover > b + i ~ u { color: #fff !important } }', ".x::before { content: '\\201C \"' }", '/* url(https://x.example) */ a {}', '@font-face { font-family: F; src: url("f.woff2") format("woff2") }', '.a { background: URL( a.png ) }', '.a { background: url(data:image/png;base64,AAAA) }', '.a { mask: url(#maske); scroll-behavior: smooth }', '.größe { color: red }', "@keyframes x { from { opacity: 0 } }\n@supports (display: grid) { b {} }", '@layer a, b;'] as $css) {
            yield $css => [$css];
        }
    }

    #[DataProvider('goodCss')]
    public function testUsualCssIsAccepted(string $css): void
    {
        $built = Css::build($css, static fn (string $name): ?string => \in_array($name, ['a.png', 'f.woff2'], true) ? '?datei=' . $name : null);
        self::assertStringNotContainsString('url(a.png', \strtolower(\str_replace(' ', '', $built)));
        self::assertSame($built, Css::build(\str_replace(['?datei=a.png', '?datei=f.woff2'], ['a.png', 'f.woff2'], $built), static fn (string $name): string => '?datei=' . $name));
    }

    /** @return iterable<string, array{string}> */
    public static function badCss(): iterable
    {
        foreach ([
            '@import "x.css";', '@IMPORT url(a.png);', '@\\69mport "x";', '@namespace url(http://x);', '@document url(http://x) { a {} }', 'a { background: url(https://boese.example/a.png) }', 'a { background: url(//boese.example/a) }', 'a { background: url("ht\\74ps://boese.example") }',
            'a { background: u\\72l(https://boese.example) }', 'a { background: url(../a.png) }', 'a { background: url(a.png?x=1) }', 'a { background: url(b.png) }', 'a { background: image-set("https://boese.example/a" 1x) }', 'a { background: -webkit-image-set("x" 1x) }', 'a { src: src("x") }',
            'a { background: url(var(--x)) }', 'a { background: url("data:text/html,x") }', 'a { background: url(data:font/woff2;base64,AAAA) }', 'a { width: expression(alert(1)) }', 'a { behavior: url(a.png) }', 'a { -moz-binding: url(a.png) }', 'a { color: red', 'a {}}', "a { content: 'x\ny' }", '/* offen', "a { content: \"x", "a{\0}", "\xff{}", 'a { background: url(a.png', "a { background: url('a.png\") }",
        ] as $css) {
            yield \json_encode($css, \JSON_INVALID_UTF8_SUBSTITUTE) => [$css];
        }
        yield 'zu lang' => [\str_repeat('a{}', 30000)];
    }

    #[DataProvider('badCss')]
    public function testCssThatLoadsOrHidesSomethingIsRejected(string $css): void
    {
        $this->expectException(UserError::class);
        Css::build($css, static fn (string $name): ?string => $name === 'a.png' ? '?datei=a' : null);
    }

    public function testDocumentedNamesExist(): void
    {
        $root = \dirname(__DIR__, 2);
        $docs = (string)\file_get_contents($root . '/docs/GESTALTUNG.md');
        $css = \file_get_contents($root . '/lib/resources/ui/mu.css') . \file_get_contents($root . '/app/assets/app.css');
        $html = $css;
        foreach (['lib/src/Ui/Renderer.php', 'app/src/Ui/Frame.php', 'app/src/Ui/Emblem.php', 'app/src/Ui/Wordmark.php', 'app/src/Ui/Design.php'] as $file) {
            $html .= \file_get_contents($root . '/' . $file);
        }
        \preg_match_all('/--(?:mu|app)-[a-z0-9-]*[a-z0-9]/', $docs, $values);
        \preg_match_all('/`\.((?:mu|app)-[a-z0-9-]+)`/', $docs, $classes);
        \preg_match_all('/`(data-app-[a-z]+)`/', $docs, $attributes);
        self::assertGreaterThan(50, \count(\array_unique($values[0])));
        foreach (\array_unique($values[0]) as $name) {
            self::assertMatchesRegularExpression('/var\(' . $name . '[,)]/', $css, $name);
        }
        foreach ([...\array_unique($classes[1]), ...$attributes[1]] as $name) {
            self::assertMatchesRegularExpression('/(?<![a-z-])' . $name . '(?![a-z-])/', $html, $name);
        }
        $help = (string)\file_get_contents($root . '/lib/resources/help/betreiber.md');
        \preg_match_all('/\*\*(--[a-z0-9-]+|\.(?:mu|app)-[a-z-]+)\*\*/', $help, $m);
        self::assertGreaterThan(15, \count($m[1]));
        foreach (\array_diff($m[1], ['--alles']) as $name) {
            self::assertStringContainsString('`' . $name . '`', $docs, $name);
        }
        foreach (\array_diff(\array_unique($values[0]), ['--app-cell', '--app-side', '--app-side-ground']) as $name) {
            self::assertStringContainsString($name . ':', $css . Color::css('#123456'), "{$name} hat keinen Grundwert.");
        }
    }

    // Schriften und Farben

    public function testOnlyCompleteFontFilesAreAccepted(): void
    {
        $font = self::font();
        self::assertSame(['variable' => true], FontFile::read($font));
        foreach (['', 'wOF2', \substr($font, 0, -1), $font . 'x', 'wOFF' . \substr($font, 4), \str_repeat('wOF2', 100), \substr($font, 0, 48) . \str_repeat("\xff", 200)] as $content) {
            self::assertNull(FontFile::read($content));
        }
    }

    public function testEveryChoiceOfColorsStaysReadable(): void
    {
        $colors = ['#000000', '#ffffff', '#ffe600', '#0000ff', '#808080', '#ff00aa', '#7fffd4', '#123456', '#fafafa'];
        foreach ($colors as $field) {
            foreach ($colors as $link) {
                foreach (Color::contrasts($field, $link) as $place => [$light, $dark]) {
                    self::assertGreaterThanOrEqual(4.5, $light, "{$place}, hell: {$field} und {$link}");
                    self::assertGreaterThanOrEqual(4.5, $dark, "{$place}, dunkel: {$field} und {$link}");
                }
            }
        }
        self::assertStringContainsString('#ffe600 zu blass', \implode(' ', Color::changes('#123456', '#ffe600')));
        self::assertStringNotContainsString('zu blass', \implode(' ', Color::changes('#123456')));
    }

    public function testLogoWithoutContrastIsNoticed(): void
    {
        [$instance] = self::instance();
        $design = static fn (string $ground, string $head = 'bar'): Design => Design::of($instance->app, $instance->state, ['head' => $head, 'color' => '#1c3faa', 'logo' => ['id' => \str_repeat('a', 40), 'width' => 60, 'height' => 20, 'ground' => $ground]]);
        self::assertSame(['dunklen'], LogoCheck::weakViews(self::png(10, 10, 20), $design('')));
        self::assertSame(['hellen'], LogoCheck::weakViews(self::png(250, 250, 250), $design('')));
        self::assertSame([], LogoCheck::weakViews(self::png(10, 10, 20), $design('light')));
        self::assertSame([], LogoCheck::weakViews(self::png(250, 250, 250), $design('', 'band')));
        self::assertSame([], LogoCheck::weakViews('kein Bild', $design('')));
    }

    /** 3 KB mit 23 Millionen Bildpunkten: Die Seite „Aussehen“ brach damit bei 128 MB ab. */
    public function testHugeLogoIsNotOpenedWithoutEnoughMemory(): void
    {
        [$instance] = self::instance();
        $design = Design::of($instance->app, $instance->state, ['head' => 'bar', 'color' => '#1c3faa', 'logo' => ['id' => \str_repeat('a', 40), 'width' => 60, 'height' => 60, 'ground' => '']]);
        $part = static fn (string $name, string $data): string => \pack('N', \strlen($data)) . $name . $data . \pack('N', \crc32($name . $data));
        $logo = "\x89PNG\r\n\x1a\n" . $part('IHDR', \pack('NNCCCCC', 4800, 4800, 1, 0, 0, 0, 0)) . $part('IDAT', (string)\gzcompress(\str_repeat("\0", 601 * 4800))) . $part('IEND', '');
        $limit = (string)\ini_get('memory_limit');
        try {
            \ini_set('memory_limit', '-1');
            self::assertSame(['dunklen'], LogoCheck::weakViews($logo, $design));
            \ini_set('memory_limit', (string)(\memory_get_usage(true) + 128 * 1024 * 1024));
            self::assertSame([], LogoCheck::weakViews($logo, $design));
            self::assertSame(['dunklen'], LogoCheck::weakViews(self::png(10, 10, 20), $design));
        } finally {
            \ini_set('memory_limit', $limit);
        }
    }
}
