<?php

declare(strict_types=1);

namespace MuLink\Standalone\Tests;

use MuLink\Standalone\Tests\Support\Instance;
use MuLink\Support\UserError;
use PHPUnit\Framework\TestCase;

final class MailTest extends TestCase
{
    /** @return array{int, string, resource} Port, Datei mit dem Gespräch, Prozess */
    private static function server(bool $reject = false): array
    {
        $file = Instance::folder() . '/post.txt';
        $process = \proc_open([\PHP_BINARY, __DIR__ . '/Support/smtp.php', $file, $reject ? 'nein' : ''], [], $pipes);
        self::assertIsResource($process);
        for ($i = 0; $i < 200 && (string)@\file_get_contents($file . '.port') === ''; $i++) {
            \usleep(20000);
        }

        return [(int)\file_get_contents($file . '.port'), $file, $process];
    }

    public function testSmtp(): void
    {
        $app = Instance::create()->app;
        self::assertFalse($app->mailer()->isReady());
        [$port, $file, $process] = self::server();
        $app->mailer()->save(['transport' => 'smtp', 'from' => 'amt@navaria.example', 'host' => '127.0.0.1', 'port' => $port, 'encryption' => 'none', 'user' => 'amt', 'password' => 'mail-geheim']);
        self::assertStringNotContainsString('mail-geheim', (string)\json_encode($app->options()->get('mail')));
        $app->mailer()->send('spieler@navaria.example', "Grüße\r\nBcc: alle@boese.example", "Schöne Grüße aus dem Amt.\n");
        \proc_close($process);
        $log = (string)\file_get_contents($file);
        self::assertStringContainsString('MAIL FROM:<amt@navaria.example>', $log);
        self::assertSame(1, \substr_count($log, 'RCPT TO:'));
        self::assertDoesNotMatchRegularExpression('/^Bcc:/mi', $log);
        self::assertStringContainsString('Auto-Submitted: auto-generated', $log);
        self::assertStringContainsString('Sch=C3=B6ne', $log);
        self::assertStringNotContainsString('PHPMailer', $log);
    }

    public function testRefusedLoginIsExplainedWithoutSecrets(): void
    {
        $app = Instance::create()->app;
        [$port, , $process] = self::server(true);
        try {
            $app->mailer()->send('spieler@navaria.example', 'Test', 'Text', ['transport' => 'smtp', 'from' => 'amt@navaria.example', 'host' => '127.0.0.1', 'port' => $port, 'encryption' => 'none', 'user' => 'amt', 'password' => 'mail-geheim']);
            self::fail('Der Versand hätte scheitern müssen.');
        } catch (UserError $e) {
            self::assertStringContainsString('ließ sich nicht verschicken', $e->getMessage());
            self::assertStringNotContainsString('mail-geheim', $e->getMessage());
        } finally {
            \proc_close($process);
        }
    }

    public function testDigestCollectsNotifications(): void
    {
        $instance = Instance::create();
        $app = $instance->app;
        $account = $app->accounts()->create('Spieler', 'spieler@navaria.example', Instance::PASSWORD);
        $quiet = $app->accounts()->setNotify($app->accounts()->create('Still', 'still@navaria.example', Instance::PASSWORD), false);
        $sent = [];
        $app->mailer()->fake = static function (string $to, string $subject, string $text) use (&$sent): void {
            $sent[] = [$to, $subject, $text];
        };
        $instance->clock->advance(10);
        foreach ([$account, $quiet] as $who) {
            $app->node()->notifications()->account($who->id, $instance->state->id, 'mail', 'Neue Post', 'Vom Hafenamt', 'post');
        }
        $app->mailer()->digests($app->pageUrl(...));
        self::assertSame([], $sent, 'Kurz warten, damit mehrere Ereignisse in eine Mail passen.');
        $app->node()->notifications()->account($account->id, $instance->state->id, 'case', 'Antrag entschieden', '', 'vorgaenge');
        $instance->clock->advance(400);
        self::assertSame(1, $app->mailer()->digests($app->pageUrl(...)));
        self::assertSame(['spieler@navaria.example', '2 neue Mitteilungen'], [$sent[0][0], $sent[0][1]]);
        self::assertStringContainsString('https://navaria.example/post', $sent[0][2]);
        $instance->clock->advance(400);
        $app->mailer()->digests($app->pageUrl(...));
        self::assertCount(1, $sent, 'Jede Mitteilung geht nur einmal hinaus.');
    }
}
