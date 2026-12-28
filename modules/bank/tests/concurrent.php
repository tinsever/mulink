<?php

declare(strict_types=1);

// Ein eigener Prozess für ConcurrencyTest: richtet zwei Staaten auf einer Instanz ein, zahlt oder prüft das Ergebnis.
// Aufruf: concurrent.php <Datenbank> <Aufgabe> <Angaben>, beides als JSON. Die Antwort ist JSON.
// Die Datenbank nennt unter `addon` eine Datei mit weiteren Modulen (`modules`) und Aufgaben (`tasks`), siehe ConcurrencyCase.

use MuLink\Config;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Storage\PdoConnection;
use MuLink\Support\Clock;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Tests\Support\Network;
use MuLink\Tests\Support\TestUrls;

require \dirname(__DIR__, 3) . '/lib/vendor/autoload.php';

[, $target, $task, $input] = $argv;
$target = \json_decode($target, true);
$input = \json_decode($input, true);
$addon = ($target['addon'] ?? '') === '' ? [] : require $target['addon'];
$db = isset($target['sqlite']) ? PdoConnection::sqlite($target['sqlite']) : PdoConnection::mysql(...$target['mysql']);
$network = new Network();
$node = new Node($db, new Config('navaria.example', \str_repeat('geheim-', 6), new TestUrls('navaria.example'), moduleDirs: [\dirname(__DIR__), ...$addon['modules'] ?? []]), $network, new Clock(), static function (\Throwable $e) use ($task): void {
    // Kommen sich zwei Zustellungen in die Quere, bricht MySQL eine ab (Fehler 1213). Die Aufgabe „check“ holt sie nach.
    if ($task === 'check' || !$e instanceof \PDOException || ($e->errorInfo[1] ?? 0) !== 1213) {
        \fwrite(\STDERR, $e->getMessage());
    }
});
$network->hosts['navaria.example'] = $node;
if ($task === 'setup') {
    $node->migrate();
}
$node->boot();
$module = $node->modules()->find('bank');
if ($task === 'setup') {
    $result = [];
    foreach (['Navaria' => ['TAL', '100', 'Clara', 'Otto'], 'Marodien' => ['MAR', '1000', 'Rudi', 'Ida']] as $name => [$code, $money, $payer, $payee]) {
        $state = $states[] = $node->states()->create($name, \strtolower($name));
        $node->modules()->enable($state, 'bank');
        $module->banks()->setUp($state, Actor::system(), ['code' => $code, 'name' => $code, 'decimals' => 2, 'bank' => "Zentralbank {$name}", 'treasury' => '0', 'step' => 'test']);
        $bank = $module->banks()->central($state)->id;
        [$payer, $payee] = [$node->entities()->create($state, 'person', $payer, accountId: 'konto-' . $payer), $node->entities()->create($state, 'person', $payee, accountId: 'konto-' . $payee)];
        $from = $module->banks()->openAccount($state, $bank, $payer);
        $module->currencies()->issue($state, Actor::system(), $module->currencies()->main($state), $from->number, $money, 'Startgeld');
        $result[] = ['state' => $state->id, 'bank' => $bank, 'payer' => $payer->id, 'from' => $from->number, 'payee' => $payee->id, 'to' => $module->banks()->openAccount($state, $bank, $payee)->number];
    }
    $node->peers()->request($states[0], $states[1]->address);
    $node->peers()->accept($states[1], $states[0]->id);
    for ($i = 0; $i < 3; $i++) {
        $node->run();
    }
    $result = isset($addon['setup']) ? $addon['setup']($node, $states, $result) : $result;
    $module->ledger()->setLimit($states[0], $module->banks()->clearing($states[0], $result[0]['bank'], $result[1]['bank'])->number, '100');
    $node->run();
    echo \json_encode($result);
    exit;
}
$state = $node->states()->get($input['state']);
if ($task === 'check') {
    foreach ($node->states()->all() as $each) {
        $node->messenger()->wake($each->id, true);
    }
    for ($i = 0; $i < 3; $i++) {
        $node->run();
    }
    $balance = $module->ledger()->balance($state, $input['account'], $input['asset'] ?? $module->currencies()->main($state));
    echo \json_encode(['amount' => $balance['amount'], 'held' => $balance['held'], 'audit' => $module->ledger()->audit($state)]);
    exit;
}
$actor = Actor::figure($node->entities()->local($input['payer']));
// Auf einem beschäftigten Rechner kann der gemeinsame Zeitpunkt schon vorbei sein.
\usleep(\max(0, (int)(((float)$input['start'] - \microtime(true)) * 1e6)));
try {
    if (isset($addon['tasks'][$task])) {
        $addon['tasks'][$task]($node, $state, $actor, $input);
    } else {
        $module->payments()->transfer($state, $actor, \array_intersect_key($input, ['from' => 1, 'to' => 1, 'amount' => 1, 'bank' => 1, 'payee' => 1]) + ['asset' => $module->currencies()->main($state), 'purpose' => 'Gleichzeitig']);
    }
    echo \json_encode('gebucht');
} catch (ProtocolError $e) {
    echo \json_encode($e->errorCode);
} catch (UserError $e) {
    echo \json_encode($e->getMessage());
}
