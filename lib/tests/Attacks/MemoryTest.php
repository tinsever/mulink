<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Crypto\Jws;
use MuLink\Identity\Actor;
use MuLink\Storage\PdoConnection;
use MuLink\Tests\Support\World;

/**
 * Partner bestimmen, wie viel hier liegt. Seiten und Hintergrundlauf müssen trotzdem mit wenig Speicher auskommen. Die
 * Daten sind jeweils ein Vielfaches davon groß.
 */
final class MemoryTest extends AttackCase
{
    private const LIMIT = '40M';

    private string $dir;

    /** @var array<string, string> Host → Datei */
    private array $files = [];

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/mulink-' . \bin2hex(\random_bytes(6));
        \mkdir($this->dir);
        // Eine Datei statt der Datenbank im Speicher, damit ein zweiter Prozess dieselben Daten sieht.
        World::$wrap = function (): PdoConnection {
            $db = PdoConnection::sqlite($this->files[] = $this->dir . '/' . \count($this->files) . '.sqlite');
            $db->run('PRAGMA synchronous = OFF');

            return $db;
        };
    }

    protected function tearDown(): void
    {
        World::$wrap = null;
        foreach (\glob($this->dir . '/*') ?: [] as $file) {
            \unlink($file);
        }
        \rmdir($this->dir);
    }

    private function child(int $node, string $host, string ...$args): string
    {
        $command = [\PHP_BINARY, '-d', 'memory_limit=' . self::LIMIT, \dirname(__DIR__) . '/Support/child.php', $this->files[$node], $host, ...$args];

        return (string)\shell_exec(\implode(' ', \array_map(\escapeshellarg(...), $command)) . (\getenv('MULINK_SPEICHER') === false ? ' 2>/dev/null' : ''));
    }

    /** @param list<string> $pages @return array<string, string> was nicht geklappt hat */
    private function pages(int $node, string $host, string $account, array $pages): array
    {
        $results = [];
        foreach ($pages as $page) {
            $results[$page] = $this->child($node, $host, 'page', $account, $page);
        }

        return \array_filter($results, static fn (string $result): bool => $result !== 'fertig');
    }

    /** N1: Ein Briefwechsel und ein Vorgang mit vielen langen Beiträgen. */
    public function testLongContributions(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $mallory = World::figure($a, $na, 'Mallory');
        $milan = World::figure($b, $sb, 'Milan');
        $target = $a->entities()->resolve($milan->address);
        $case = $a->cases()->open($na, Actor::figure($mallory), 'document', $mallory->id, ['participant' => [$target->id]], ['name' => 'Entwurf', 'text' => 'x'])->id;
        $first = $a->db->value('SELECT mail_id FROM {mail} WHERE id = ?', [$a->mailbox()->send($na, Actor::figure($mallory), $mallory, [$target], 'Frage', 'Guten Tag')]);
        for ($i = 0; $i < 40; $i++) {
            $a->mailbox()->send($na, Actor::figure($mallory), $mallory, [$target], 'Frage', \str_repeat('😀', 100000), [], $first);
            $w->clock->advance(1);
            $w->network->log = $w->network->recorded = [];
        }
        for ($i = 0; $i < 300; $i++) {
            $a->cases()->act($na, $case, Actor::figure($mallory), $mallory->id, 'comment', ['comment' => \str_repeat('😀', 10000)]);
            $w->clock->advance(1);
            $w->network->log = $w->network->recorded = [];
        }
        $w->run(4, 5);
        self::assertSame([41, 301], [(int)$b->db->value("SELECT COUNT(*) FROM {mail} WHERE folder = 'inbox'"), $b->cases()->get($sb, $case)->headSeq], 'Voraussetzung: Alles ist angekommen.');
        $letter = $b->mailbox()->list([$milan->id], 'inbox')[0]['id'];
        self::assertSame([], $this->pages(1, 'sorben.example', 'konto-milan', ['', 'post', "post/{$letter}", 'vorgaenge', "vorgaenge/{$case}"]));
        self::assertSame('fertig', $this->child(1, 'sorben.example', 'evidence', $case), 'Auch ein sehr langer Vorgang braucht einen Beleg.');
        self::assertSame('fertig', $this->child(1, 'sorben.example', 'run'));
    }

    /** N1: Viele lange Akten auf Seiten, die nur Titel und Stand zeigen. */
    public function testLongFiles(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $milan = World::figure($b, $sb, 'Milan');
        World::figure($a, $na, 'Clara');
        $b->authority()->appoint($sb, $b->authority()->createPosition($sb, $b->entities()->local($sb->entityId()), 'Kanzler', ['*']), $milan, Actor::system());
        for ($i = 0; $i < 40; $i++) {
            $b->cases()->open($sb, Actor::figure($milan), 'treaty', $sb->entityId(), ['party' => [$na->entityId()]], ['name' => "Vertrag {$i}", 'text' => \str_repeat('😀', 200000)]);
            $w->clock->advance(1);
            $w->network->log = $w->network->recorded = [];
        }
        $w->run(3, 5);
        self::assertSame(40, $a->cases()->count($na), 'Voraussetzung: Alles ist angekommen.');
        self::assertSame([], $this->pages(0, 'navaria.example', 'betreiber', ['', 'vorgaenge', 'diplomatie', 'diplomatie/' . $sb->id, 'verwaltung']));
        self::assertSame('fertig', $this->child(0, 'navaria.example', 'run'));
    }

    /** N1: Mitgebrachte Beschreibungen knapp unter der Grenze, jede anders. */
    public function testManyLargeDescriptions(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $mallory = World::figure($a, $na, 'Mallory');
        $milan = World::figure($b, $sb, 'Milan');
        $cases = [];
        $refused = 0;
        $fields = \array_map(static fn (int $n): array => ['name' => "f{$n}", 'type' => 'text', 'title' => 'Angabe'], \range(1, 60));
        $actions = \array_fill_keys(\array_map(static fn (int $n): string => "ja{$n}", \range(1, 29)), ['title' => 'Annehmen', 'by' => ['b'], 'from' => ['offen'], 'to' => 'offen', 'fields' => $fields]);
        for ($i = 0; $i < 105; $i++) {
            $type = [
                'type' => "boese.example:liste{$i}", 'version' => 1, 'title' => 'Liste', 'roles' => ['a' => ['title' => 'A'], 'b' => ['title' => 'B']], 'opener' => 'a', 'host' => 'opener', 'states' => ['offen' => ['title' => 'Offen']],
                'actions' => ['open' => ['title' => 'Senden', 'to' => 'offen']] + $actions,
            ];
            $step = self::step($a, $na, [
                'type' => $type['type'], 'action' => 'open', 'role' => 'a', 'party' => $mallory->id, 'title' => 'x', 'definition' => $type,
                'parties' => ['a' => [['state' => $na->id] + $mallory->reference()], 'b' => [['state' => $sb->id] + $milan->reference()]],
            ]);
            $entry = $a->states()->sign($na, Jws::ENTRY, [
                'mulink' => '1.0', 'case' => $step['case'], 'type' => $type['type'], 'version' => 1, 'host' => $na->id, 'seq' => 1, 'prev' => null, 'time' => $a->clock->iso(), 'status' => 'offen', 'step' => $a->states()->sign($na, Jws::STEP, $step),
            ]);
            $receipt = self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'case.entry', ['entry' => $entry])));
            $cases[] = $step['case'];
            $refused += ($receipt['error']['code'] ?? null) === 'unsupported' ? 1 : 0;
            $w->clock->advance(1);
            $w->network->log = $w->network->recorded = [];
        }
        self::assertSame([100, 5], [$b->cases()->count($sb), $refused], 'Ein Staat bringt höchstens 100 verschiedene Beschreibungen mit.');
        self::assertGreaterThan(80000, (int)$b->db->value('SELECT MAX(LENGTH(definition)) FROM {definition} WHERE origin IS NOT NULL'), 'Voraussetzung: Die Beschreibungen sind groß.');
        self::assertSame([], $this->pages(1, 'sorben.example', 'konto-milan', ['', 'post', 'vorgaenge', "vorgaenge/{$cases[0]}"]));
        self::assertSame('fertig', $this->child(1, 'sorben.example', 'run'));
    }

    /** N1: Dieselben Mengen über die Schnittstelle, über den Zugang für Programme mit KI und in den öffentlichen Feeds. */
    public function testInterfaceAndFeeds(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $mallory = World::figure($a, $na, 'Mallory');
        $milan = World::figure($b, $sb, 'Milan');
        $target = $a->entities()->resolve($milan->address);
        $quiet = static function () use ($w): void {
            $w->clock->advance(1);
            $w->network->log = $w->network->recorded = [];
        };
        $first = $a->db->value('SELECT mail_id FROM {mail} WHERE id = ?', [$a->mailbox()->send($na, Actor::figure($mallory), $mallory, [$target], 'Frage', 'Guten Tag')]);
        // Viele leere Listen brauchen als JSON wenig Platz und im Speicher viel.
        $lists = ['liste' => \array_fill(0, 30000, [])];
        for ($i = 0; $i < 30; $i++) {
            $a->mailbox()->send($na, Actor::figure($mallory), $mallory, [$target], 'Frage', \str_repeat('😀', 100000), [], $first);
            $a->events()->publish($na, Actor::system(), $a->entities()->local($na->entityId()), 'news.article', "Nachricht {$i}", 'Lang', $i % 2 === 0 ? $lists : [], ['body' => \str_repeat('😀', $i % 2 === 0 ? 10000 : 170000)]);
            $quiet();
        }
        $claims = ['notes' => \str_repeat('😀', 20000)];
        for ($i = 0; $i < 60; $i++) {
            $a->credentials()->issue($na, Actor::system(), $a->entities()->local($na->entityId()), $target, 'license', "Erlaubnis {$i}", $claims);
            $quiet();
        }
        $case = $a->cases()->open($na, Actor::figure($mallory), 'document', $mallory->id, ['participant' => [$target->id]], ['name' => 'Entwurf', 'text' => 'x'])->id;
        for ($i = 0; $i < 150; $i++) {
            $a->cases()->act($na, $case, Actor::figure($mallory), $mallory->id, 'comment', ['comment' => \str_repeat('😀', 10000)]);
            $quiet();
        }
        for ($i = 0; $i < 60; $i++) {
            $a->cases()->open($na, Actor::figure($mallory), 'document', $mallory->id, ['participant' => [$target->id]], ['name' => "Akte {$i}", 'text' => \str_repeat('😀', 15000)]);
            $quiet();
        }
        for ($i = 0; $i < 50; $i++) {
            $b->bulletin()->submit($sb, $b->entities()->local($sb->entityId()), '1', "beitrag{$i}", $w->clock->now(), ['title' => "Beitrag {$i}", 'summary' => 'Lang', 'body' => \str_repeat('😀', 40000)], [], 0);
        }
        $w->run(4, 5);
        $register = $b->registers()->create($sb, '', 'Verträge');
        for ($i = 0; $i < 30; $i++) {
            $b->registers()->put($sb, $register, ['title' => "Vertrag {$i}", 'body' => \str_repeat('😀', 400000)]);
        }
        self::assertSame([31, 30, 60, 61, 50], [
            (int)$b->db->value("SELECT COUNT(*) FROM {mail} WHERE folder = 'inbox'"), \count($b->events()->list($sb, ['own' => false], 100)), $b->credentials()->count($sb, 'held'), $b->cases()->count($sb), $b->bulletin()->countDrafts($sb),
        ], 'Voraussetzung: Alles ist angekommen.');
        $portal = $b->apps()->create($sb, $b->entities()->local($sb->entityId()), 'Portal', ['*'], ['*'])['token'];
        $helper = $b->apps()->create($sb, $milan, 'Helfer', ['*'], ['*'])['token'];
        $thread = $b->mailbox()->list([$milan->id], 'inbox')[0]['thread_id'];
        $b->mcp()->enable($sb, true);
        $calls = [];
        foreach (['mail', "mail&thread={$thread}", 'credentials&limit=200', 'cases&limit=200', "cases/{$case}", "cases/{$case}/evidence", 'overview'] as $path) {
            $calls[] = ['api', $helper, 'path=' . $path];
        }
        foreach (['events&limit=200', 'drafts&limit=200', 'registers/vertraege', 'overview'] as $path) {
            $calls[] = ['api', $portal, 'path=' . $path];
        }
        foreach (['partners=1&limit=50', 'register=vertraege&limit=50', 'partners=1&format=atom'] as $query) {
            $calls[] = ['feed', '', $query];
        }
        foreach (['mail_read {"limit":50}', "mail_read {\"thread\":\"{$thread}\",\"limit\":50}", 'cases_find {"limit":50}', "case_read {\"id\":\"{$case}\"}", 'credentials_read {"limit":50}'] as $tool) {
            $calls[] = ['mcp', $helper, $tool];
        }
        foreach (['news_read {"limit":50}', 'news_read {"drafts":true,"limit":50}', 'registers_read {"register":"vertraege","limit":50}'] as $tool) {
            $calls[] = ['mcp', $portal, $tool];
        }
        $results = [];
        foreach ($calls as [$what, $first, $second]) {
            $results["{$what} {$second}"] = $this->child(1, 'sorben.example', $what, $first, $second);
        }
        self::assertSame([], \array_filter($results, static fn (string $result): bool => $result !== 'fertig'));
        self::assertSame('fertig', $this->child(1, 'sorben.example', 'run'));
    }
}
