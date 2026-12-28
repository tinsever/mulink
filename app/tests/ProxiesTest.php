<?php

declare(strict_types=1);

namespace MuLink\Standalone\Tests;

use MuLink\Standalone\Http\Input;
use MuLink\Standalone\Http\Proxies;
use MuLink\Standalone\Tests\Support\Instance;
use MuLink\Standalone\Tests\Support\Server;
use MuLink\Standalone\Tests\Support\Visitor;
use MuLink\Support\UserError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** B8: Hinter einem Vorschaltserver zählt der Besucher, und niemand fälscht seine Adresse. */
final class ProxiesTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $server;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
    }

    /** @return iterable<string, array{string, string, list<string>, string, string}> */
    public static function requests(): iterable
    {
        $traefik = ['172.18.0.0/16'];
        yield 'ohne Vorschaltserver' => ['203.0.113.5', '', [], '203.0.113.5', ''];
        yield 'Kopf eines Fremden' => ['203.0.113.5', '1.2.3.4', $traefik, '203.0.113.5', 'unlisted'];
        yield 'nichts eingetragen' => ['172.18.0.2', '203.0.113.5', [], '172.18.0.2', 'unlisted'];
        yield 'eingetragen' => ['172.18.0.2', '203.0.113.5', $traefik, '203.0.113.5', ''];
        yield 'einzelne Adresse' => ['172.18.0.2', '203.0.113.5', ['172.18.0.2'], '203.0.113.5', ''];
        yield 'andere Adresse' => ['172.18.0.3', '203.0.113.5', ['172.18.0.2'], '172.18.0.3', 'unlisted'];
        yield 'Besucher erfindet Vorgänger' => ['172.18.0.2', '9.9.9.9, 172.18.0.9, 203.0.113.5', $traefik, '203.0.113.5', ''];
        yield 'zwei Vorschaltserver' => ['172.18.0.2', '9.9.9.9, 203.0.113.5, 100.64.0.7', ['172.18.0.2', '100.64.0.0/10'], '203.0.113.5', ''];
        yield 'zweiter fehlt' => ['172.18.0.2', '203.0.113.5, 100.64.0.7', $traefik, '100.64.0.7', 'chain'];
        yield 'ohne Kopf' => ['172.18.0.2', '', $traefik, '172.18.0.2', 'silent'];
        yield 'Unsinn' => ['172.18.0.2', '203.0.113.5, <script>', $traefik, '172.18.0.2', 'silent'];
        yield 'IPv6' => ['fd00::2', '[2001:db8::7]:443', ['fd00::/8'], '2001:db8::7', ''];
        yield 'IPv4 in IPv6' => ['::ffff:172.18.0.2', '203.0.113.5:5000', $traefik, '203.0.113.5', ''];
    }

    /** @param list<string> $trusted */
    #[DataProvider('requests')]
    public function testOnlyListedProxiesNameTheVisitor(string $from, string $header, array $trusted, string $visitor, string $problem): void
    {
        $_SERVER = ['REMOTE_ADDR' => $from, 'HTTP_X_FORWARDED_PROTO' => 'https', 'SERVER_PORT' => '80'] + ($header === '' ? [] : ['HTTP_X_FORWARDED_FOR' => $header]);
        Proxies::apply($trusted);
        self::assertSame([$visitor, $problem], [$_SERVER['REMOTE_ADDR'], Proxies::state()['problem']]);
        self::assertSame($problem !== '', \str_contains(Proxies::warning(), 'dieselbe Adresse'), 'Der Selbsttest warnt.');
        self::assertSame(Proxies::state()['trusted'], Input::isHttps(), 'HTTPS gilt nur, wenn ein eingetragener Server es sagt.');
        self::assertTrue(Proxies::claimsHttps());
    }

    public function testInputIsChecked(): void
    {
        self::assertSame(['10.0.0.5', '172.18.0.0/16', 'fd00::/8'], Proxies::parse("10.0.0.5\n172.18.0.0/16, FD00::/8 10.0.0.5"));
        self::assertTrue(Proxies::isIn('172.18.0.6', ['172.18.0.4/30']));
        self::assertFalse(Proxies::isIn('172.18.0.8', ['172.18.0.4/30']));
        foreach (['traefik', '10.0.0.0/33', '0.0.0.0/0', '10.0.0', '::/0', '10.0.0.0/-1'] as $wrong) {
            try {
                Proxies::parse($wrong);
                self::fail($wrong);
            } catch (UserError $e) {
                self::assertSame('proxies', $e->field);
            }
        }
    }

    public function testVisitorsBehindAProxyDoNotShareALimit(): void
    {
        $paths = Instance::paths();
        $server = new Server($paths->root, $paths->data);
        Instance::create(['allow_insecure' => true], $server->url, $paths);
        $boss = new Visitor($server->url, $server);
        $boss->login('Leitung');
        $boss->get('verwaltung/server', true, ['X-Forwarded-For' => '203.0.113.5']);
        self::assertStringContainsString('Diese Anfrage kam über 127.0.0.1', $boss->text());
        \preg_match('/name="_schluessel" value="([^"]+)"/', $boss->html, $m);
        $boss->post('verwaltung/server', ['_schluessel' => $m[1], '_form' => 'vorschaltserver', 'proxies' => '127.0.0.1']);
        self::assertStringContainsString('Gespeichert', $boss->text());
        $try = static function (string $ip, string $name, string $password) use ($server): string {
            $v = new Visitor($server->url, $server);
            $v->get('anmelden', true, ['X-Forwarded-For' => $ip]);
            \preg_match('/name="_schluessel" value="([^"]+)"/', $v->html, $m);
            $v->post('anmelden', ['_schluessel' => $m[1], 'login' => $name, 'password' => $password], false, ['X-Forwarded-For' => $ip]);

            return $v->status === 303 ? 'drin' : $v->text();
        };
        for ($n = 0; $n < 40; $n++) {
            $try('198.51.100.66', "Name {$n}", 'falsch-falsch');
        }
        self::assertStringContainsString('Zu viele Versuche', $try('9.9.9.9, 198.51.100.66', 'Leitung', Instance::PASSWORD), 'Ein erfundener Vorgänger hilft nicht.');
        self::assertSame('drin', $try('203.0.113.5', 'Leitung', Instance::PASSWORD));
    }
}
