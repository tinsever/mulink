<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Http\SafeClient;
use MuLink\Support\ProtocolError;
use PHPUnit\Framework\TestCase;

/** Der echte HTTP-Client gegen einen Server, der sich Zeit lässt. */
final class SafeClientTest extends TestCase
{
    private static string $url;

    /** @var resource */
    private static $process;

    public static function setUpBeforeClass(): void
    {
        $socket = \stream_socket_server('tcp://127.0.0.1:0');
        $address = (string)\stream_socket_get_name($socket, false);
        \fclose($socket);
        self::$url = 'http://' . $address . '/';
        self::$process = \proc_open([\PHP_BINARY, '-S', $address, \dirname(__DIR__) . '/fixtures/langsam.php'], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 100 && ($c = @\stream_socket_client('tcp://' . $address, $code, $message, 0.2)) === false; $i++) {
            \usleep(50000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        \proc_terminate(self::$process);
        \proc_close(self::$process);
    }

    /** @return array{string, float, int} Ergebnis, Sekunden, Anfragen */
    private static function fetch(string $query, float $seconds, int $requests = 4): array
    {
        $client = new SafeClient(true);
        $client->allow($seconds, $requests);
        $start = \microtime(true);
        try {
            $result = (string)$client->send('GET', self::$url . $query)->status;
        } catch (ProtocolError $e) {
            $result = $e->errorCode;
        }

        return [$result, \microtime(true) - $start, $client->sent];
    }

    public function testRedirectsShareTheDeadlineAndCount(): void
    {
        self::assertSame('200', self::fetch('?weiter=3', 5)[0]);
        [$result, $seconds] = self::fetch('?weiter=3&warten=300', 0.7);
        self::assertSame('unavailable', $result);
        self::assertLessThan(1.2, $seconds, 'Vier Abrufe zu je 0,3 Sekunden brauchen zusammen mehr als die Frist.');
        [$result, , $sent] = self::fetch('?weiter=3', 5, 2);
        self::assertSame(['unavailable', 2], [$result, $sent]);
    }

    public function testDrippingAnswerEndsAtTheDeadline(): void
    {
        [$result, $seconds] = self::fetch('?tropfen=40', 0.6);
        self::assertSame('unavailable', $result);
        self::assertLessThan(1.2, $seconds);
    }

    /** Ein Vermittler aus der Umgebung löste Namen selbst auf und umginge die Prüfung interner Adressen. */
    public function testProxyFromTheEnvironmentIsIgnored(): void
    {
        $names = ['http_proxy', 'HTTPS_PROXY', 'https_proxy', 'ALL_PROXY', 'all_proxy'];
        \array_map(static fn (string $name): bool => \putenv("{$name}=http://127.0.0.1:9"), $names);
        try {
            self::assertSame('200', self::fetch('', 3)[0]);
        } finally {
            \array_map(static fn (string $name): bool => \putenv($name), $names);
        }
    }
}
