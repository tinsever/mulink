<?php

declare(strict_types=1);

namespace MuLink\Standalone\Tests;

use MuLink\Standalone\App;
use MuLink\Standalone\Paths;
use MuLink\Standalone\Tests\Support\Instance;
use PHPUnit\Framework\TestCase;

final class ConsoleTest extends TestCase
{
    /** @return array{int, string} */
    private static function call(string $data, string ...$arguments): array
    {
        $command = \implode(' ', \array_map(\escapeshellarg(...), [\PHP_BINARY, \dirname(__DIR__) . '/bin/console', ...$arguments, '--daten=' . $data]));
        \exec($command . ' 2>&1', $lines, $code);

        return [$code, \implode("\n", $lines)];
    }

    public function testInstanceWithoutBrowser(): void
    {
        $data = Instance::folder() . '/daten';
        [$code, $text] = self::call($data, 'status');
        self::assertSame(1, $code);
        self::assertStringContainsString('noch nicht eingerichtet', $text);
        self::assertSame(1, self::call($data, 'einrichten', '--adresse=http://staat.example', '--staat=Navaria', '--kuerzel=navaria')[0], 'HTTP ist nur auf dem eigenen Rechner erlaubt.');
        self::assertSame(1, self::call($data, 'einrichten', '--adresse=http://localhost:1', '--staat=Navaria', '--kuerzel=navaria', '--kennwort=kurz')[0]);
        self::assertFileDoesNotExist($data . '/config.php');

        [$code, $text] = self::call($data, 'einrichten', '--adresse=http://localhost:1', '--staat=Navaria', '--kuerzel=navaria', '--module=flughafen', '--kurz', '--unsicher');
        self::assertSame(0, $code, $text);
        self::assertSame(1, \preg_match('/Betreiber: Betreiber, Kennwort: (\S+)/', $text, $m));
        $app = new App(Paths::detect($data));
        self::assertTrue($app->config->allowsInsecure());
        self::assertSame('Betreiber', $app->accounts()->authenticate('Betreiber', $m[1], '192.0.2.1')->name);

        self::assertSame(1, self::call($data, 'einrichten', '--adresse=http://localhost:1', '--staat=Navaria', '--kuerzel=navaria')[0], 'Eine fertige Instanz bleibt unberührt.');
        self::assertSame(0, self::call($data, 'staat', '--staat=Südmark', '--kuerzel=suedmark')[0]);
        self::assertSame(0, self::call($data, 'konto', '--name=Spielleitung', '--kennwort=' . Instance::PASSWORD, '--spielleitung=suedmark')[0]);
        self::assertSame([0, 'Nachrichten: 0, Aufgaben: 0'], self::call($data, 'lauf', '--sekunden=2'));
        [$code, $text] = self::call($data, 'status');
        self::assertSame(0, $code);
        self::assertStringContainsString('Südmark, localhost:1/suedmark', $text);
        self::assertStringContainsString('Module: flughafen', $text);

        $file = Instance::folder() . '/kopie.mu';
        self::assertSame(0, self::call($data, 'sicherung', '--ziel=' . $file, '--kennwort=kennwort-der-kopie')[0]);
        self::assertSame(0, self::call($data, 'konto', '--name=Danach', '--kennwort=' . Instance::PASSWORD)[0]);
        self::assertSame(1, self::call($data, 'einspielen', '--datei=' . $file, '--kennwort=falsches-kennwort')[0]);
        \file_put_contents($file . '.kurz', \substr((string)\file_get_contents($file), 0, -1));
        self::assertSame([1, 'Das Kennwort passt nicht zu dieser Datei, oder die Datei ist beschädigt.'], self::call($data, 'einspielen', '--datei=' . $file . '.kurz', '--kennwort=kennwort-der-kopie'));
        self::assertNotNull((new App(Paths::detect($data)))->accounts()->byLogin('Danach'), 'Eine beschädigte Datei ändert nichts.');
        [$code, $text] = self::call($data, 'einspielen', '--datei=' . $file, '--kennwort=kennwort-der-kopie');
        self::assertSame(0, $code, $text);
        self::assertStringContainsString('Die Datei ist vollständig. Sie stammt vom', $text);
        $app = new App(Paths::detect($data));
        self::assertNull($app->accounts()->byLogin('Danach'));
        self::assertNotNull($app->accounts()->byLogin('Spielleitung'));
        self::assertSame(1, self::call($data, 'gibtesnicht')[0]);
        [$code, $text] = self::call($data, 'server', '--hilfe');
        self::assertSame(0, $code);
        self::assertStringStartsWith('Verwendung:', $text);
    }

    public function testServerStopsWithAllItsHelpers(): void
    {
        if (!\function_exists('pcntl_async_signals') || !\function_exists('posix_kill')) {
            self::markTestSkipped('Ohne pcntl endet der Testserver nur mit Strg+C.');
        }
        $socket = \stream_socket_server('tcp://127.0.0.1:0');
        $address = (string)\stream_socket_get_name($socket, false);
        \fclose($socket);
        $answers = static function () use ($address): bool {
            $connection = @\stream_socket_client('tcp://' . $address, $number, $error, 0.2);

            return $connection !== false && \fclose($connection);
        };
        $wait = static function (bool $wanted) use ($answers): bool {
            for ($i = 0; $i < 100 && $answers() !== $wanted; $i++) {
                \usleep(50000);
            }

            return $answers() === $wanted;
        };
        $data = Instance::folder() . '/daten';
        self::assertSame(0, self::call($data, 'einrichten', '--adresse=http://' . $address, '--staat=Navaria', '--kuerzel=navaria')[0]);
        $output = Instance::folder() . '/ausgabe.txt';
        $process = \proc_open([\PHP_BINARY, \dirname(__DIR__) . '/bin/console', 'server', '--port=' . \substr(\strrchr($address, ':'), 1), '--daten=' . $data], [['file', '/dev/null', 'r'], ['file', $output, 'w'], ['file', '/dev/null', 'w']], $pipes);
        self::assertTrue($wait(true), 'Der Server startet.');
        self::assertStringStartsWith("http://{$address}/ ", (string)\file_get_contents($output), 'Er nennt die Adresse, unter der die Anwendung eingerichtet ist.');
        \posix_kill(\proc_get_status($process)['pid'], \SIGTERM);
        self::assertTrue($wait(false), 'Kein Helferprozess bleibt zurück.');
        self::assertSame(0, \proc_close($process));
    }
}
