<?php

declare(strict_types=1);

namespace MuLink\Standalone\Tests\Support;

/** Startet die Anwendung im Testserver von PHP und beendet ihn mit dem Objekt. */
final class Server
{
    public readonly string $url;

    /** @var resource */
    private $process;

    public function __construct(public readonly string $root, public readonly string $data, int $workers = 1)
    {
        $socket = \stream_socket_server('tcp://127.0.0.1:0');
        \assert($socket !== false);
        $port = (int)\substr((string)\strrchr((string)\stream_socket_get_name($socket, false), ':'), 1);
        \fclose($socket);
        $this->url = 'http://127.0.0.1:' . $port;
        $environment = ['MULINK_DATA' => $data] + ($workers > 1 ? ['PHP_CLI_SERVER_WORKERS' => (string)$workers] : []) + \getenv();
        $process = \proc_open([\PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root, \dirname(__DIR__, 2) . '/bin/router.php'], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', $data . '.log', 'a']], $pipes, $root, $environment);
        \assert($process !== false);
        $this->process = $process;
        for ($i = 0; $i < 250; $i++) {
            // Keine Probeverbindung: Schließt sie sich sofort wieder, verwirft PHP 8.1 manchmal auch die nächste Anfrage.
            if (\str_contains((string)@\file_get_contents($data . '.log'), "127.0.0.1:{$port}) started")) {
                return;
            }
            \usleep(20000);
        }
        throw new \RuntimeException('Der Testserver startet nicht: ' . \file_get_contents($data . '.log'));
    }

    public function __destruct()
    {
        \proc_terminate($this->process);
        \proc_close($this->process);
    }
}
