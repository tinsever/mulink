<?php

declare(strict_types=1);

// Zweiter Prozess für MemoryTest: arbeitet mit wenig Arbeitsspeicher auf der Datenbankdatei eines Tests.
// Aufruf: php -d memory_limit=64M child.php <Datenbank> <Host> <run | announce | evidence | page | api | mcp | feed> [<Vorgang> | <Konto> <Seite> | <Schlüssel> <Anfrage>]
require \dirname(__DIR__, 2) . '/vendor/autoload.php';

use MuLink\Config;
use MuLink\Http\Request;
use MuLink\Node;
use MuLink\Storage\PdoConnection;
use MuLink\Support\Clock;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\Network;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\TestUrls;

[, $db, $host, $what, $first, $second] = $argv + [4 => '', 5 => ''];
\ini_set('display_errors', '0');
\register_shutdown_function(static function (): void {
    $error = \error_get_last();
    if ($error !== null && $error['type'] === \E_ERROR) {
        echo $error['message'];
    }
});
$node = new Node(PdoConnection::sqlite($db), new Config($host, \str_repeat('geheim-', 6) . $host, new TestUrls($host)), new Network(), new Clock(), static function (Throwable $e): void {
    echo $e->getMessage(), ' ';
});
$node->boot();
$node->notifications()->setOperatorAccounts(static fn (): array => ['betreiber']);
$state = \array_values($node->states()->all())[0];
switch ($what) {
    case 'run':
        $node->run();
        break;
    case 'announce':
        $node->peers()->announceProfile($state);
        break;
    case 'evidence':
        $file = $node->cases()->evidenceFile($state, $first);
        \rewind($file);
        echo $node->evidence()->verifyFile($file)['valid'] ? '' : 'Beleg ungültig ';
        break;
    case 'page':
        $browser = new Browser($node, $state, new TestSession($first, $first === 'betreiber', $first === 'betreiber'));
        $browser->get($second);
        // Anwendung und Forum zeigen das Menü mit seinen Zahlen auf jeder Seite.
        $node->ui()->menu($browser->page->context);
        echo $browser->page->status === 200 ? '' : "Status {$browser->page->status} ";
        break;
    case 'api':
    case 'feed':
        \parse_str($second, $query);
        $response = $node->endpoint()->handle($state, $what, new Request('GET', '/', $query, [], '', ['authorization' => 'Bearer ' . $first]));
        echo $response->status === 200 ? '' : "Status {$response->status} ";
        break;
    case 'mcp':
        [$tool, $args] = \explode(' ', $second, 2);
        $body = '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"' . $tool . '","arguments":' . $args . '}}';
        $response = $node->endpoint()->handle($state, 'mcp', new Request('POST', '/', [], [], $body, ['authorization' => 'Bearer ' . $first]));
        echo $response->status === 200 && !\str_contains($response->body, '"isError":true') && !\str_contains($response->body, 'zu groß für dich') ? '' : "Status {$response->status} " . \substr($response->body, 0, 300);
}
if (\getenv('MULINK_SPEICHER') !== false) {
    \fwrite(\STDERR, \sprintf("%-8s %-60s %5.1f MB\n", $what, \substr($second, 0, 60), \memory_get_peak_usage() / 1048576));
}
echo 'fertig';
