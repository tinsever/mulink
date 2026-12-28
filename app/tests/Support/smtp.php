<?php

// Kleiner Postserver für MailTest: nimmt eine Nachricht an und schreibt das Gespräch in eine Datei.
declare(strict_types=1);

[, $file, $reject] = $argv + [2 => ''];
$server = \stream_socket_server('tcp://127.0.0.1:0');
\file_put_contents($file . '.port', (string)\substr((string)\strrchr((string)\stream_socket_get_name($server, false), ':'), 1));
$client = \stream_socket_accept($server, 20);
$log = '';
$say = static fn (string $line) => \fwrite($client, $line . "\r\n");
$say('220 post.example');
$data = $credentials = false;
while (($line = \fgets($client)) !== false) {
    $log .= $line;
    if ($data) {
        if ($line === ".\r\n") {
            $data = false;
            $say('250 angenommen');
        }
        continue;
    }
    if ($credentials) {
        $credentials = false;
        $say($reject === '' ? '235 willkommen' : '535 5.7.8 Zugang verweigert');
        continue;
    }
    $command = \strtoupper(\substr($line, 0, 4));
    match (true) {
        $command === 'EHLO' => $say("250-post.example\r\n250 AUTH PLAIN"),
        $command === 'AUTH' => [$credentials = true, $say('334 ')],
        $command === 'DATA' => [$data = true, $say('354 bitte')],
        $command === 'QUIT' => $say('221 bis bald'),
        default => $say('250 ok'),
    };
    if ($command === 'QUIT') {
        break;
    }
}
\file_put_contents($file, $log);
