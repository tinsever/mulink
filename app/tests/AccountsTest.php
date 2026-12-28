<?php

declare(strict_types=1);

namespace MuLink\Standalone\Tests;

use MuLink\Http\Request;
use MuLink\Standalone\Accounts\Accounts;
use MuLink\Standalone\Accounts\Passwords;
use MuLink\Standalone\Accounts\Totp;
use MuLink\Standalone\Accounts\WebSession;
use MuLink\Standalone\App;
use MuLink\Standalone\Tests\Support\Instance;
use MuLink\Support\Clock;
use MuLink\Support\UserError;
use MuLink\Ui\Page;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccountsTest extends TestCase
{
    private App $app;

    private Accounts $accounts;

    private Clock $clock;

    protected function setUp(): void
    {
        $instance = Instance::create();
        $this->app = $instance->app;
        $this->accounts = $instance->app->accounts();
        $this->clock = $instance->clock;
        $_COOKIE = [];
    }

    private static function assertRefused(callable $work, string $message, ?string $field = null): void
    {
        try {
            $work();
        } catch (UserError $e) {
            self::assertStringContainsString($message, $e->getMessage());
            if ($field !== null) {
                self::assertSame($field, $e->field);
            }

            return;
        }
        self::fail("Erwartet war eine Ablehnung mit „{$message}“.");
    }

    public function testLoginWithNameOrEmail(): void
    {
        $id = $this->accounts->authenticate('Leitung', Instance::PASSWORD, '192.0.2.1')->id;
        self::assertSame($id, $this->accounts->authenticate('  LEITUNG ', Instance::PASSWORD, '192.0.2.1')->id);
        self::assertSame($id, $this->accounts->authenticate('Leitung@Navaria.example', Instance::PASSWORD, '192.0.2.1')->id);
        $hash = (string)$this->app->connection()->value('SELECT password FROM {user} WHERE id = ?', [$id]);
        self::assertStringStartsWith('$2y$', $hash);
        self::assertStringNotContainsString(Instance::PASSWORD, $hash);
    }

    public function testUnknownNameAndWrongPasswordLookTheSame(): void
    {
        self::assertRefused(fn () => $this->accounts->authenticate('Leitung', 'falsch-falsch', '192.0.2.1'), 'Name oder Kennwort stimmt nicht.', 'password');
        self::assertRefused(fn () => $this->accounts->authenticate('Niemand', 'falsch-falsch', '192.0.2.1'), 'Name oder Kennwort stimmt nicht.', 'password');
    }

    public function testLoginThrottle(): void
    {
        for ($i = 0; $i < 6; $i++) {
            self::assertRefused(fn () => $this->accounts->authenticate('Leitung', 'falsch-falsch', '192.0.2.1'), 'stimmt nicht');
        }
        self::assertRefused(fn () => $this->accounts->authenticate('Leitung', Instance::PASSWORD, '192.0.2.1'), 'Zu viele Versuche');
        // Andere Anschriften bleiben frei, sonst könnte jeder das Konto von außen aussperren.
        self::assertSame('Leitung', $this->accounts->authenticate('Leitung', Instance::PASSWORD, '192.0.2.2')->name);
        $this->clock->advance(901);
        self::assertSame('Leitung', $this->accounts->authenticate('Leitung', Instance::PASSWORD, '192.0.2.1')->name);
    }

    public function testThrottleAcrossManyNames(): void
    {
        for ($i = 0; $i < 40; $i++) {
            self::assertRefused(fn () => $this->accounts->authenticate('Name ' . $i, 'falsch-falsch', '192.0.2.1'), 'stimmt nicht');
        }
        self::assertRefused(fn () => $this->accounts->authenticate('Leitung', Instance::PASSWORD, '192.0.2.1'), 'Zu viele Versuche');
    }

    public function testSuccessfulLoginResetsThrottle(): void
    {
        for ($round = 0; $round < 3; $round++) {
            for ($i = 0; $i < 5; $i++) {
                self::assertRefused(fn () => $this->accounts->authenticate('Leitung', 'falsch-falsch', '192.0.2.1'), 'stimmt nicht');
            }
            self::assertSame('Leitung', $this->accounts->authenticate('Leitung', Instance::PASSWORD, '192.0.2.1')->name);
        }
    }

    public function testNamesAndEmailsAreUnique(): void
    {
        $this->accounts->create('Änne Küster', 'aenne@navaria.example', Instance::PASSWORD);
        self::assertRefused(fn () => $this->accounts->create('änne  KÜSTER'), 'verwendet schon jemand', 'name');
        self::assertRefused(fn () => $this->accounts->create('Andere', 'AENNE@navaria.example'), 'gehört schon', 'email');
        self::assertRefused(fn () => $this->accounts->create('a@b.example'), 'darf Buchstaben', 'name');
        self::assertRefused(fn () => $this->accounts->create('Andere', 'keine adresse'), 'keine gültige', 'email');
        // Mehrere Konten ohne E-Mail stören einander nicht.
        $this->accounts->create('Ohne eins');
        $this->accounts->create('Ohne zwei');
        self::assertSame(4, $this->accounts->count());
        self::assertSame(['Ohne eins', 'Ohne zwei'], \array_map(static fn ($a): string => $a->name, $this->accounts->list('ohne')));
        self::assertSame(0, $this->accounts->count('%'));
    }

    /** @return iterable<string, array{string}> */
    public static function weakPasswords(): iterable
    {
        yield 'zu kurz' => ['kurz-7'];
        yield 'ein Zeichen' => ['aaaaaaaaaaaa'];
        yield 'bekannt' => ['Passwort123!'];
        yield 'eigener Name' => ['Leitung2026!'];
        yield 'zu lang' => [\str_repeat('Leuchtturm-', 7)];
    }

    #[DataProvider('weakPasswords')]
    public function testWeakPasswordsAreRefused(string $password): void
    {
        $this->expectException(UserError::class);
        Passwords::check($password, ['Leitung', 'leitung@navaria.example']);
    }

    public function testLockedAndWaitingAccounts(): void
    {
        $account = $this->accounts->create('Spieler', '', Instance::PASSWORD);
        $this->accounts->setStatus($account, 'locked');
        self::assertRefused(fn () => $this->accounts->authenticate('Spieler', Instance::PASSWORD, '192.0.2.1'), 'gesperrt');
        $this->accounts->setStatus($account, 'waiting');
        self::assertRefused(fn () => $this->accounts->authenticate('Spieler', Instance::PASSWORD, '192.0.2.1'), 'Freigabe');
        // Der Zustand eines Kontos bleibt für alle verborgen, die das Kennwort nicht kennen.
        self::assertRefused(fn () => $this->accounts->authenticate('Spieler', 'falsch-falsch', '192.0.2.1'), 'Name oder Kennwort stimmt nicht.');
    }

    public function testLastOperatorStays(): void
    {
        $operator = $this->accounts->byLogin('Leitung');
        self::assertNotNull($operator);
        self::assertRefused(fn () => $this->accounts->setOperator($operator, false), 'Betreiber bleiben');
        self::assertRefused(fn () => $this->accounts->setStatus($operator, 'locked'), 'letzte Betreiber');
        self::assertRefused(fn () => $this->accounts->delete($operator), 'letzte Betreiber');
        $second = $this->accounts->create('Zweite', '', Instance::PASSWORD, true);
        $this->accounts->delete($operator);
        self::assertSame([$second->id], $this->accounts->operators());
    }

    public function testTotpMatchesTheStandard(): void
    {
        // Prüfwerte aus RFC 6238, Anhang B, letzte sechs Stellen
        $secret = Totp::base32('12345678901234567890');
        self::assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret);
        foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037', 20000000000 => '353130'] as $time => $code) {
            self::assertSame($code, Totp::code($secret, \intdiv($time, 30)));
        }
        self::assertSame(1, Totp::verify($secret, '287 082', 59));
        self::assertSame(1, Totp::verify($secret, '287082', 89), 'Ein Schritt Abweichung ist erlaubt.');
        self::assertNull(Totp::verify($secret, '287082', 120));
        self::assertNull(Totp::verify($secret, '287082', 59, 1), 'Ein Code gilt nur einmal.');
        self::assertNull(Totp::verify($secret, '', 59));
        self::assertSame('otpauth://totp/Republik%20Navaria%3ALeitung?secret=ABC&issuer=Republik%20Navaria', Totp::uri('ABC', 'Leitung', 'Republik Navaria'));
    }

    public function testSecondFactorAndRecoveryCodes(): void
    {
        $account = $this->accounts->create('Spieler', '', Instance::PASSWORD);
        $secret = Totp::newSecret();
        self::assertRefused(fn () => $this->accounts->enableSecondFactor($account, $secret, '000000'), 'stimmt nicht', 'code');
        $first = Totp::code($secret, \intdiv($this->clock->now(), 30));
        $codes = $this->accounts->enableSecondFactor($account, $secret, $first);
        $account = $this->accounts->get($account->id);
        self::assertTrue($account->hasSecondFactor);
        self::assertCount(10, \array_unique($codes));
        $stored = (string)\json_encode($this->app->connection()->one('SELECT totp, recovery FROM {user} WHERE id = ?', [$account->id]));
        self::assertStringNotContainsString($secret, $stored);
        self::assertStringNotContainsString($codes[0], $stored);

        self::assertFalse($this->accounts->checkSecondFactor($account, $first), 'Der Code vom Einschalten ist verbraucht.');
        $this->clock->advance(60);
        $next = Totp::code($secret, \intdiv($this->clock->now(), 30));
        self::assertTrue($this->accounts->checkSecondFactor($account, $next));
        self::assertFalse($this->accounts->checkSecondFactor($account, $next));

        self::assertTrue($this->accounts->checkSecondFactor($account, ' ' . \strtoupper(\str_replace('-', '', $codes[3]))));
        self::assertFalse($this->accounts->checkSecondFactor($account, $codes[3]));
        self::assertSame(9, $this->accounts->get($account->id)->recoveryCodes);
    }

    public function testSecondFactorThrottle(): void
    {
        $account = $this->accounts->create('Spieler', '', Instance::PASSWORD);
        $secret = Totp::newSecret();
        $this->accounts->enableSecondFactor($account, $secret, Totp::code($secret, \intdiv($this->clock->now(), 30)));
        for ($i = 0; $i < 8; $i++) {
            self::assertFalse($this->accounts->checkSecondFactor($account, 'falsch'));
        }
        $this->clock->advance(60);
        self::assertRefused(fn () => $this->accounts->checkSecondFactor($account, Totp::code($secret, \intdiv($this->clock->now(), 30))), 'Zu viele Versuche');
    }

    public function testInvitationCountsAndExpires(): void
    {
        $token = $this->accounts->createToken('invite', null, 86400, ['label' => 'Gilde'], 2);
        self::assertSame('Gilde', $this->accounts->token('invite', $token)['data']['label'] ?? null);
        self::assertNull($this->accounts->token('reset', $token), 'Ein Link gilt nur für seinen Zweck.');
        self::assertTrue($this->accounts->useToken('invite', $token));
        self::assertTrue($this->accounts->useToken('invite', $token));
        self::assertFalse($this->accounts->useToken('invite', $token));
        $late = $this->accounts->createToken('invite', null, 86400);
        $this->clock->advance(86401);
        self::assertNull($this->accounts->token('invite', $late));
        self::assertSame(0, (int)$this->app->connection()->value('SELECT COUNT(*) FROM {user_token} WHERE id = ?', [$late]), 'Die Datenbank kennt nur den Fingerabdruck.');
    }

    public function testNewPasswordEndsOtherSessions(): void
    {
        $account = $this->accounts->create('Spieler', 'spieler@navaria.example', Instance::PASSWORD);
        $one = $this->session();
        $one->logIn($account);
        $two = $this->session();
        $two->logIn($account);
        $reset = $this->accounts->createToken('reset', $account->id, 7200);
        self::assertCount(2, $this->accounts->sessions($account->id));
        $this->accounts->setPassword($account, 'Anderer-Hafen-88', $one->sessionId());
        self::assertSame([$one->sessionId()], \array_column($this->accounts->sessions($account->id), 'id'));
        self::assertNull($this->accounts->token('reset', $reset));
        self::assertRefused(fn () => $this->accounts->authenticate('Spieler', Instance::PASSWORD, '192.0.2.1'), 'stimmt nicht');
    }

    private function session(): WebSession
    {
        return new WebSession($this->app->node(), $this->accounts, $this->app->options(), $this->app->addresses(), '/', true);
    }

    public function testSessionChangesItsIdAtLogin(): void
    {
        $session = $this->session();
        $csrf = $session->csrfToken();
        $session->set('flash', 'Hinweis');
        $session->save();
        $before = $session->sessionId();
        self::assertNotNull($before);
        self::assertTrue($session->checkCsrf($csrf));
        $account = $this->accounts->byLogin('Leitung');
        self::assertNotNull($account);
        $session->logIn($account);
        self::assertNotSame($before, $session->sessionId());
        self::assertFalse($session->checkCsrf($csrf));
        self::assertNull($this->app->connection()->one('SELECT id FROM {user_session} WHERE id = ?', [$before]));
        self::assertTrue($session->isOperator());
        $session->logOut();
        self::assertNull($session->accountId());
        self::assertSame([], $this->accounts->sessions($account->id));
    }

    /** Ein Formular anzusehen legt nichts in der Datenbank ab. Der Schlüssel gilt trotzdem nur für diesen Browser. */
    public function testGuestsLeaveNoTraceUntilNeeded(): void
    {
        $db = $this->app->connection();
        $count = static fn (): int => (int)$db->value('SELECT COUNT(*) FROM {user_session}');
        $_COOKIE['__Host-mulink'] = \str_repeat('a', 43);
        $session = $this->session();
        $csrf = $session->csrfToken();
        $session->save();
        self::assertSame(0, $count());
        self::assertTrue($this->session()->checkCsrf($csrf));
        $_COOKIE['__Host-mulink'] = \str_repeat('b', 43);
        self::assertFalse($this->session()->checkCsrf($csrf));
        self::assertFalse($this->session()->checkCsrf(''));
        unset($_COOKIE['__Host-mulink']);
        self::assertFalse($this->session()->checkCsrf($csrf));
        // Merkt sich der Server doch etwas, gelten schon geöffnete Formulare weiter.
        $_COOKIE['__Host-mulink'] = \str_repeat('a', 43);
        $session = $this->session();
        $session->set('flash', 'Hinweis');
        $session->save();
        self::assertSame(1, $count());
        self::assertTrue($this->session()->checkCsrf($csrf));
        self::assertSame('Hinweis', $this->session()->get('flash'));
    }

    public function testGuestSessionsAreLimitedPerNetwork(): void
    {
        $before = $_SERVER['REMOTE_ADDR'] ?? null;
        $count = fn (): int => (int)$this->app->connection()->value('SELECT COUNT(*) FROM {user_session}');
        $visit = function (string $ip): void {
            $_SERVER['REMOTE_ADDR'] = $ip;
            $session = $this->session();
            $session->set('flash', 'Hinweis');
            $session->save();
        };
        for ($i = 0; $i < 150; $i++) {
            $visit('192.0.2.7');
        }
        self::assertSame(120, $count());
        for ($i = 0; $i < 300; $i++) {
            $visit('2001:db8:1:' . \dechex($i) . '::1');
        }
        self::assertSame(360, $count(), 'Viele Netze eines Anschlusses zählen zusammen.');
        $visit('198.51.100.1');
        self::assertSame(361, $count());
        $_SERVER['REMOTE_ADDR'] = $before;
    }

    /** Jeder Versuch kommt von einem anderen Anschluss. @return int zugelassene Versuche */
    private function guess(int $times, int $offset = 0, string $login = 'Leitung'): int
    {
        $let = 0;
        for ($i = $offset; $i < $offset + $times; $i++) {
            try {
                $this->accounts->authenticate($login, 'falsch', \sprintf('10.%d.%d.1', $i >> 8, $i & 255));
            } catch (UserError $e) {
                $let += $e->field === 'password' ? 1 : 0;
            }
        }

        return $let;
    }

    /** B7: Fremde Fehlversuche halten den Betreiber nicht draußen. */
    public function testStrangersCannotLockAnyoneOut(): void
    {
        $account = $this->accounts->authenticate('Leitung', Instance::PASSWORD, '192.0.2.1');
        $device = $this->accounts->rememberDevice($account->id, null);
        self::assertSame(150, $this->guess(150));
        // Unbekannte Geräte bekommen dann nur noch zwei Versuche, der richtige reicht aber.
        self::assertSame('Leitung', $this->accounts->authenticate('Leitung', Instance::PASSWORD, '192.0.2.2')->name);
        for ($i = 0; $i < 2; $i++) {
            self::assertRefused(fn () => $this->accounts->authenticate('Leitung', 'falsch', '192.0.2.3'), 'stimmt nicht');
        }
        self::assertRefused(fn () => $this->accounts->authenticate('Leitung', Instance::PASSWORD, '192.0.2.3'), 'Zu viele Versuche');
        // Gegen ein Heer von Rechnern hilft nur noch das bekannte Gerät.
        self::assertLessThan(1000, $this->guess(1100, 200));
        self::assertRefused(fn () => $this->accounts->authenticate('Leitung', Instance::PASSWORD, '192.0.2.4'), 'sehr viele Fehlversuche');
        self::assertSame('Leitung', $this->accounts->authenticate('Leitung', Instance::PASSWORD, '192.0.2.4', $device)->name);
        self::assertRefused(fn () => $this->accounts->authenticate('Leitung', Instance::PASSWORD, '192.0.2.5', \str_repeat('x', 43)), 'sehr viele Fehlversuche');
        // Ein neues Kennwort öffnet den Weg wieder und vergisst die Geräte.
        $this->accounts->setPassword($account, 'Anderer-Hafen-88');
        self::assertSame('Leitung', $this->accounts->authenticate('Leitung', 'Anderer-Hafen-88', '192.0.2.6')->name);
        self::assertSame(0, (int)$this->app->connection()->value('SELECT COUNT(*) FROM {user_device}'));
    }

    /** Ein Gerätecookie ist kein Freibrief zum Raten und gilt nur für sein Konto. */
    public function testKnownDevicesAreThrottledToo(): void
    {
        $account = $this->accounts->authenticate('Leitung', Instance::PASSWORD, '192.0.2.1');
        $this->accounts->create('Spieler', '', Instance::PASSWORD);
        $device = $this->accounts->rememberDevice($account->id, null);
        for ($i = 0; $i < 10; $i++) {
            self::assertRefused(fn () => $this->accounts->authenticate('Leitung', 'falsch', "192.0.2.{$i}", $device), 'stimmt nicht');
        }
        self::assertRefused(fn () => $this->accounts->authenticate('Leitung', Instance::PASSWORD, '192.0.2.99', $device), 'Zu viele Versuche');
        for ($i = 0; $i < 6; $i++) {
            self::assertRefused(fn () => $this->accounts->authenticate('Spieler', 'falsch', '192.0.2.50', $device), 'stimmt nicht');
        }
        self::assertRefused(fn () => $this->accounts->authenticate('Spieler', Instance::PASSWORD, '192.0.2.50', $device), 'Zu viele Versuche');
        // Unbekannte Namen verhalten sich wie bekannte.
        $this->accounts->create('Zweiter', '', Instance::PASSWORD);
        self::assertSame($this->guess(1200, 0, 'Zweiter'), $this->guess(1200, 0, 'Niemand'));
    }

    /** Ein Anschluss mit IPv6 besitzt viele Netze. Sie zählen zusammen und füllen die Zählung des Kontos nicht. */
    public function testManyNetworksOfOneLineCountTogether(): void
    {
        $let = 0;
        for ($i = 0; $i < 200; $i++) {
            try {
                $this->accounts->authenticate('Leitung', 'falsch', \sprintf('2001:db8:1:%x::1', $i));
            } catch (UserError $e) {
                $let += $e->field === 'password' ? 1 : 0;
            }
        }
        self::assertSame(12, $let);
        self::assertSame('Leitung', $this->accounts->authenticate('Leitung', Instance::PASSWORD, '192.0.2.200')->name);
    }

    /** B9: Die Registrierung verrät nicht, ob eine Adresse schon ein Konto hat. */
    public function testRegistrationDoesNotRevealAddresses(): void
    {
        $sent = [];
        $app = $this->app;
        $app->options()->set('registration', 'open');
        $app->mailer()->fake = static function (string $to, string $subject, string $text) use (&$sent): void {
            $sent[$to][] = $subject . $text;
        };
        $app->mailer()->save(['transport' => 'mail', 'from' => 'staat@navaria.example'] + $app->mailer()->settings());
        $state = $app->node()->states()->default();
        self::assertNotNull($state);
        $n = 0;
        $register = function (string $name, string $email) use ($app, $state, &$n): string {
            $_COOKIE['__Host-mulink'] = \str_repeat('a', 43);
            $session = $this->session();
            $session->useState($state);
            $request = new Request('POST', '/registrieren', [], [
                '_schluessel' => $session->csrfToken(), '_form' => '', 'name' => $name, 'email' => $email, 'password' => Instance::PASSWORD, 'repeat' => Instance::PASSWORD,
            ], clientIp: '192.0.2.' . ++$n);
            $page = $app->node()->ui()->handle($state, $request, $session);

            return \json_encode($page instanceof Page ? [$page->title, $page->status, $page->blocks] : [$page->status], \JSON_THROW_ON_ERROR);
        };
        $free = $register('Neu Eins', 'frei@navaria.example');
        self::assertStringContainsString('Fast fertig', $free);
        self::assertSame($free, $register('Neu Zwei', 'LEITUNG@navaria.example'));
        self::assertStringContainsString('bestaetigen/', $sent['frei@navaria.example'][0]);
        self::assertStringContainsString('Du hast schon ein Konto', $sent['leitung@navaria.example'][0]);
        self::assertStringNotContainsString('bestaetigen/', $sent['leitung@navaria.example'][0]);
        // Auch danach verhalten sich beide gleich: Der Name ist vergeben, die Anmeldung verlangt die Bestätigung.
        self::assertSame($register('Neu Eins', 'x@navaria.example'), \str_replace('Neu Zwei', 'Neu Eins', $register('Neu Zwei', 'x@navaria.example')));
        foreach (['Neu Eins', 'Neu Zwei'] as $name) {
            self::assertRefused(fn () => $this->accounts->authenticate($name, Instance::PASSWORD, '192.0.2.1'), 'bestätige zuerst');
        }
        self::assertSame('Leitung', $this->accounts->byLogin('leitung@navaria.example')?->name);
    }

    public function testReturnAddressStaysInside(): void
    {
        $session = $this->session();
        $state = $this->app->node()->states()->default();
        self::assertNotNull($state);
        self::assertSame('https://navaria.example/post/neu?an=a%40b', $session->returnUrl('post/neu?an=a%40b', $state));
        foreach (['', '//boese.example', '/\\boese.example', 'https://boese.example', 'javascript:alert(1)', "post\r\nX: 1", '\\\\boese.example'] as $evil) {
            self::assertSame('https://navaria.example/', $session->returnUrl($evil, $state), $evil);
        }
    }

    public function testGameMastersOfAStateAndTheirPreferences(): void
    {
        $state = $this->app->node()->states()->default();
        $account = $this->accounts->setGameMasterOf($this->accounts->create('Spielleitung', '', Instance::PASSWORD), [$state->id]);
        $notifications = $this->app->node()->notifications();
        self::assertSame([$account->id], $this->accounts->gameMasters($state->id));
        self::assertSame([...$this->accounts->operators(), $account->id], $notifications->gameMasterAccounts($state->id));
        $this->app->node()->alerts()->mute($account->id, $state, true);
        self::assertSame([['staat' => $state->id, 'name' => 'alerts-muted', 'wert' => true]], $this->accounts->export($account)['einstellungen']);
        $this->accounts->delete($account);
        self::assertSame([], $this->accounts->gameMasters($state->id));
        self::assertFalse($this->app->node()->alerts()->isMuted($account->id, $state));
    }

    public function testDeletedAccountLeavesFiguresAtRest(): void
    {
        $node = $this->app->node();
        $state = $node->states()->default();
        self::assertNotNull($state);
        $account = $this->accounts->create('Spieler', 'spieler@navaria.example', Instance::PASSWORD);
        $figure = $node->entities()->create($state, 'person', 'Mira Salm', null, [], true, $account->id);
        $export = $this->accounts->export($account);
        self::assertSame('Mira Salm', $export['figuren'][0]['name']);
        self::assertStringNotContainsString('$2y$', (string)\json_encode($export));
        $this->accounts->delete($account);
        self::assertNull($this->accounts->find($account->id));
        self::assertSame('retired', $node->entities()->local($figure->id)->status);
        self::assertSame([], $node->entities()->accountsOf($figure->id));
    }

    public function testGameMasterOnlyForOwnState(): void
    {
        $other = $this->app->node()->states()->create('Südmark', 'suedmark');
        $state = $this->app->node()->states()->default();
        self::assertNotNull($state);
        $account = $this->accounts->setGameMasterOf($this->accounts->create('Spielleitung', '', Instance::PASSWORD), [$other->id, 'st_gibtesnicht']);
        self::assertSame([$other->id], $account->gameMasterOf);
        $session = $this->session();
        $session->logIn($account);
        self::assertTrue($session->isGameMaster($other->id));
        self::assertFalse($session->isGameMaster($state->id));
        self::assertFalse($session->isOperator());
    }
}
