<?php

/**
 * Misst, wie schnell die Seiten einer lange bespielten Instanz antworten.
 *
 * Aufruf: php scripts/measure.php [Größe]   1 entspricht etwa einem Jahr einer lebhaften Micronation, Vorgabe 1
 * Mit MULINK_TEST_MYSQL=mysql://nutzer:kennwort@host:port gegen MySQL oder MariaDB, sonst SQLite im Arbeitsspeicher.
 */

declare(strict_types=1);

use MuLink\Identity\Actor;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Storage\Connection;
use MuLink\Tests\Support\CountingConnection;
use MuLink\Tests\Support\World;
use MuLink\WiSim\Depth;

require __DIR__ . '/../lib/vendor/autoload.php';
error_reporting(E_ALL & ~E_DEPRECATED);

$size = max(0.05, (float)($argv[1] ?? 1));
$n = static fn (int $count): int => max(1, (int)round($count * $size));
$begin = microtime(true);
$note = static function (string $text) use ($begin): void {
    fprintf(STDERR, "%6.1f s  %s\n", microtime(true) - $begin, $text);
};

World::$wrap = static fn (Connection $db): Connection => new CountingConnection($db);
$w = new World([dirname(__DIR__) . '/modules']);
$a = $w->node('navaria.example');
$b = $w->node('sorben.example');
$sa = $w->state('', 'Navaria', $a);
$sb = $w->state('', 'Sorben', $b);
$w->connect($a, $sa, $b, $sb);
foreach ([[$a, $sa], [$b, $sb]] as [$node, $state]) {
    foreach (['bank', 'wisim', 'boerse', 'gesetzblatt', 'flughafen'] as $module) {
        $node->modules()->setActive($state, $module, true);
    }
}
$wisim = $a->modules()->find('wisim');
$wisim->depth()->change($sa, Depth::PRESETS['accounts'][2]);
$wisim->setUp($sa, Actor::system(), ['code' => 'NAV', 'name' => 'Mark', 'decimals' => 2, 'bank' => 'Zentralbank Navaria', 'treasury' => '0', 'households' => '0', 'step' => 'messung']);
$a->events()->subscribe($sa, $sb->id, 'news.*');
$w->run();

$figures = [];
for ($i = 0; $i < $n(300); $i++) {
    $figures[] = $a->entities()->create($sa, 'person', "Person {$i}", null, [], true, 'konto-' . ($i % 100));
}
$lena = World::figure($a, $sa, 'Lena', 'konto-lena');
$office = World::office($a, $sa, 'Ministerium', 'Leitung', $lena, ['*']);
$guest = World::figure($b, $sb, 'Gast', 'konto-gast');
$abroad = World::office($b, $sb, 'Grenzamt', 'Leitung', $guest, ['*']);
$w->run();
$note(count($figures) . ' Figuren');

for ($i = 0; $i < $n(3000); $i++) {
    $a->mailbox()->send($sa, Actor::figure($lena), $lena, [$i % 3 === 0 ? $guest : $figures[$i % count($figures)]], "Betreff {$i}", str_repeat("Text der Nachricht {$i}. ", 20));
    if ($i % 2 === 0) {
        $b->mailbox()->send($sb, Actor::figure($guest), $guest, [$lena], "Antwort {$i}", str_repeat("Text der Antwort {$i}. ", 20));
    }
    if ($i % 40 === 39) {
        $w->run(1, 61);
    }
}
$note($n(3000) . ' Nachrichten');

for ($i = 0; $i < $n(3000); $i++) {
    [$node, $state, $source, $actor] = $i % 2 ? [$a, $sa, $office, $lena] : [$b, $sb, $abroad, $guest];
    $node->events()->publish($state, Actor::figure($actor), $source, 'news.article', "Meldung {$i}", 'Kurze Zusammenfassung', [], ['body' => str_repeat("Absatz {$i}. ", 60)]);
    if ($i % 40 === 39) {
        $w->run(1, 61);
    }
}
$note($n(3000) . ' Bekanntmachungen');

for ($i = 0; $i < $n(2000); $i++) {
    $home = $i % 2 === 0;
    $figure = $home ? $guest : $figures[$i % count($figures)];
    [$node, $state] = $home ? [$b, $sb] : [$a, $sa];
    $node->cases()->open($state, Actor::system(), 'application.general', $figure->id, ['applicant' => [$figure->id], 'authority' => [$home ? $office->id : $abroad->id]], ['subject' => "Antrag {$i}", 'text' => 'Ich beantrage etwas.']);
    if ($i % 40 === 39) {
        $w->run(1, 61);
    }
}
$note($n(2000) . ' Vorgänge');

$accounts = [];
foreach (array_slice($figures, 0, 100) as $figure) {
    $accounts[] = $wisim->banks()->openAccount($sa, $wisim->banks()->central($sa)->id, $figure)->number;
}
$mine = $wisim->banks()->openAccount($sa, $wisim->banks()->central($sa)->id, $lena)->number;
$asset = $wisim->currencies()->main($sa);
$wisim->currencies()->issue($sa, Actor::system(), $asset, $mine, '100000000', 'Startgeld');
for ($i = 0; $i < $n(20000); $i++) {
    $wisim->ledger()->transfer($sa, "messung:{$i}", $mine, $accounts[$i % count($accounts)], $asset, '1.00', ['text' => "Zahlung {$i}"]);
}
$note($n(20000) . ' Buchungen');
$w->run(2, 86401);

$slow = [];
$queries = [];
$repeated = [];
$measure = static function (string $name, callable $work) use (&$slow, &$queries, &$repeated): void {
    $times = [];
    CountingConnection::$count = 0;
    CountingConnection::$seen = [];
    $work();
    $queries[$name] = CountingConnection::$count;
    arsort(CountingConnection::$seen);
    $repeated[$name] = array_slice(CountingConnection::$seen, 0, 4, true);
    for ($i = 0; $i < 3; $i++) {
        $start = hrtime(true);
        $work();
        $times[] = (hrtime(true) - $start) / 1e6;
    }
    sort($times);
    $slow[$name] = $times[1];
};

foreach (['Spielerin' => new TestSession('konto-lena'), 'Betreiber' => new TestSession('betreiber', true, true)] as $who => $session) {
    $browser = new Browser($a, $sa, $session);
    // Von jeder Art von Seite eine, also eine einzelne Nachricht und nicht dreitausend.
    $routes = ['' => ''];
    for ($i = 0; $i < count($routes); $i++) {
        $browser->open(array_values($routes)[$i]);
        if ($browser->page !== null && $browser->page->status !== 200) {
            echo "{$who}: /", array_values($routes)[$i], ' antwortet mit ', $browser->page->status, "\n";
        }
        foreach ($browser->links() as $next) {
            $routes[(string)preg_replace(['/mn_[a-z0-9.]+/', '/[0-9a-f-]{36}/', '/[A-Z]*\d+/', '/=[^&]*/'], ['*', '*', '*', '=*'], $next)] ??= $next;
        }
    }
    foreach ($routes as $link) {
        $measure("{$who}: /{$link}", static fn () => $browser->open($link));
    }
}
$measure('Hintergrundlauf ohne Neues', static fn () => $a->run());
$measure('Abgleich mit Partnern nach einem Tag', static function () use ($w, $a): void {
    $w->clock->advance(86401);
    $a->run();
});

arsort($slow);
$note(count($slow) . ' Messungen');
foreach (array_slice($slow, 0, 25, true) as $name => $ms) {
    printf("%8.1f ms %5d Abfragen  %s\n", $ms, $queries[$name], $name);
}
arsort($queries);
echo "\nSeiten mit den meisten Abfragen\n";
foreach (array_slice($queries, 0, 12, true) as $name => $count) {
    printf("%5d  %s\n", $count, $name);
    foreach (getenv('ABFRAGEN') === false ? [] : $repeated[$name] as $sql => $times) {
        printf("       %4d mal %s\n", $times, mb_substr((string)preg_replace('/\s+/', ' ', $sql), 0, 170));
    }
}
echo "\n";
printf("%8.1f ms  Mittelwert aller %d Messungen\n", array_sum($slow) / count($slow), count($slow));
printf("%8.1f MB  Speicher\n", memory_get_peak_usage() / 1048576);
foreach ($w->errors as $error) {
    echo 'Meldung: ', $error->getMessage(), "\n";
}
