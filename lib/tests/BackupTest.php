<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Config;
use MuLink\Http\Request;
use MuLink\Http\Upload;
use MuLink\Node;
use MuLink\Storage\BackupFile;
use MuLink\Storage\Capacity;
use MuLink\Storage\Connection;
use MuLink\Storage\PdoConnection;
use MuLink\Storage\Schema;
use MuLink\Support\Codec;
use MuLink\Support\UserError;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\TestUrls;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Sicherungen: Rundlauf, beschädigte Dateien, frühere Form und Speicherbedarf. */
final class BackupTest extends TestCase
{
    private const PASSWORD = 'sehr geheimes Kennwort';

    /** Mit dem Stand vom 28. Dezember 2026 geschrieben, noch am Stück verschlüsselt. */
    private const OLD_FILE = __DIR__ . '/Support/sicherung-1.mu';

    private const OLD_PASSWORD = 'kennwort-von-damals';

    /** So lang ist ein Abschnitt in der Datei. Davor stehen Kennung, Salz und Kopf. */
    private const CHUNK = 65536 + 17;

    private const START = 19 + 16 + 24;

    private World $w;

    protected function setUp(): void
    {
        $this->w = new World([\dirname(__DIR__, 2) . '/modules']);
    }

    private function filled(string $host): Node
    {
        $node = $this->w->node($host);
        $state = $this->w->state('', 'Navaria', $node);
        World::figure($node, $state, 'Mira Größler');
        // Zufall lässt sich nicht packen. So entstehen mehrere Abschnitte.
        for ($i = 0; $i < 4; $i++) {
            $node->blobs()->store(\random_bytes(70000), 'application/octet-stream');
        }

        return $node;
    }

    /** @return array<string, array<string, mixed>> */
    private static function tables(Node $node): array
    {
        return \array_diff_key(Schema::core() + $node->modules()->tables(), ['lock' => 1, 'rate' => 1, 'login_code' => 1]);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private static function content(Node $node): array
    {
        $content = [];
        foreach (self::tables($node) as $name => $table) {
            $rows = $node->db->all("SELECT * FROM {{$name}}");
            \usort($rows, static fn (array $a, array $b): int => \strcmp(Codec::json($a), Codec::json($b)));
            $content[$name] = $rows;
        }

        return $content;
    }

    /** @return array<string, list<array<string, mixed>>> */
    private static function rows(BackupFile $backup): array
    {
        $rows = [];
        foreach ($backup->rows() as [$name, $row]) {
            $rows[$name][] = $row;
        }

        return $rows;
    }

    /** @return resource */
    private static function file(string $content)
    {
        $file = \fopen('php://temp', 'w+b');
        \fwrite($file, $content);

        return $file;
    }

    private static function assertRejected(callable $work, string $message, string $what): void
    {
        try {
            $work();
        } catch (UserError $e) {
            self::assertStringContainsString($message, $e->getMessage(), $what);

            return;
        }
        self::fail("Nicht erkannt: {$what}");
    }

    public function testEveryRowIsInTheFileOnce(): void
    {
        $node = $this->filled('navaria.example');
        // Mehrere Seiten, zusammengesetzter Schlüssel, Umlaute und Zeilen sehr verschiedener Länge
        $values = [];
        for ($i = 0; $i < 1300; $i++) {
            \array_push($values, 'Staat ' . \intdiv($i, 400), "wert.{$i}", Codec::json("Ä🏝 {$i}" . \str_repeat('x', $i % 200 === 7 ? 700000 : $i % 90)));
        }
        foreach (\array_chunk($values, 300) as $part) {
            $node->db->run('INSERT INTO {setting} (state_id, name, value) VALUES ' . \implode(', ', \array_fill(0, \intdiv(\count($part), 3), '(?, ?, ?)')), $part);
        }
        $file = $node->backup()->temporary(self::PASSWORD);
        $backup = new BackupFile($file, self::PASSWORD);
        $rows = self::rows($backup);
        self::assertSame(\array_sum(\array_map('count', $rows)), $backup->count);
        foreach (self::content($node) as $name => $expected) {
            foreach ($expected as &$row) {
                $row = \array_diff_key($row, ['root_secret' => 1, 'secret' => 1, 'webhook_secret' => 1]);
            }
            unset($row);
            $found = \array_map(static fn (array $r): array => \array_diff_key($r, ['root_secret' => 1, 'secret' => 1, 'webhook_secret' => 1]), $rows[$name] ?? []);
            $sort = static fn (array $a, array $b): int => \strcmp(Codec::json($a), Codec::json($b));
            \usort($found, $sort);
            \usort($expected, $sort);
            self::assertTrue($expected == $found, "Tabelle {$name}: " . \count($expected) . ' Zeilen, gesichert ' . \count($found));
        }
        foreach ([...\array_column($node->db->all('SELECT root_secret AS s FROM {state}'), 's'), ...\array_column($node->db->all("SELECT secret AS s FROM {state_key} WHERE secret <> ''"), 's')] as $sealed) {
            self::assertStringContainsString(\json_encode(\base64_encode($node->vault->open($sealed)), \JSON_UNESCAPED_SLASHES), Codec::json($backup->head['secrets']));
        }

        $new = $this->w->node('neu.example');
        $new->backup()->restore($backup);
        $before = self::content($node);
        $after = self::content($new);
        foreach (['entity', 'account_link', 'blob', 'known_state'] as $name) {
            self::assertTrue(($before[$name] ?? []) == ($after[$name] ?? []), $name);
        }
        self::assertCount(1300, $new->db->all("SELECT name FROM {setting} WHERE state_id LIKE 'Staat %'"));
        self::assertSame($node->states()->default()->id, $new->states()->default()->id);
        $this->w->run();
    }

    /** Beim Weiterlesen hinter der letzten Zeile zählt der Schlüssel. Zeilen mit leerem Schlüssel fielen heraus. */
    public function testEveryTableHasACompleteKey(): void
    {
        foreach (self::tables($this->w->node('navaria.example')) as $name => $table) {
            foreach ($table['primary'] ?? ['id'] as $column) {
                self::assertStringEndsNotWith('?', $table['columns'][$column] ?? '?', "{$name}.{$column}");
            }
        }
    }

    public function testFileOfAnEarlierVersion(): void
    {
        $content = (string)\file_get_contents(self::OLD_FILE);
        self::assertStringStartsWith("MuLink-Sicherung 1\n", $content);
        self::assertRejected(static fn () => new BackupFile(self::file($content), self::PASSWORD), 'Kennwort', 'falsches Kennwort');
        self::assertRejected(static fn () => new BackupFile(self::file(\substr($content, 0, -1)), self::OLD_PASSWORD), 'beschädigt', 'abgeschnitten');
        self::assertRejected(static fn () => new BackupFile(self::file(\substr($content, 0, 30)), self::OLD_PASSWORD), 'beschädigt', 'nur der Anfang');

        $first = $this->w->node('neu.example');
        $first->backup()->restore(BackupFile::open(self::OLD_FILE, self::OLD_PASSWORD));
        // Dieselben Daten noch einmal, diesmal in der heutigen Form
        $second = $this->w->node('zwei.example');
        $new = $first->backup()->export(self::PASSWORD);
        self::assertStringStartsWith("MuLink-Sicherung 2\n", $new);
        $second->backup()->restore(new BackupFile(self::file($new), self::PASSWORD));

        foreach ([$first, $second] as $node) {
            $state = $node->states()->default();
            self::assertSame(['mn_xoyjl76veygmov5467grb4lemzpfcjkw', 'Republik Navaria'], [$state->id, $state->name]);
            self::assertSame('Mira Größler', $node->entities()->find($state->id . '.mye6sx533lkc3cyi')?->name);
            self::assertSame('Karte der Insel 🏝', $node->db->value("SELECT subject FROM {mail} WHERE subject <> ''"));
            $blob = $node->db->one('SELECT * FROM {blob} WHERE size = 20000');
            self::assertSame('48224b622f7d43c5fc3a70938cc035a1218dd2bc0734cf329f225cf873069610', \hash('sha256', (string)\base64_decode($blob['content'])));
            self::assertSame('65128c2e500942eb62f8f37c7cb5839130e38c708c48e2ca98465d61acdc3aaa', \hash('sha256', $node->vault->open($node->db->value('SELECT root_secret FROM {state}'))));
            self::assertSame('e4e8205c44abb41d6031f0b2b8188f326be2c84702c36008accfd813bd4d51fb', \hash('sha256', $node->vault->open($node->db->value('SELECT webhook_secret FROM {app}'))));
            self::assertSame(['gesetzblatt', 'wisim'], $this->sorted(\array_keys($node->modules()->active($state))));
        }
    }

    /** @param list<string> $list @return list<string> */
    private function sorted(array $list): array
    {
        \sort($list);

        return $list;
    }

    public function testDamagedFilesAreRecognised(): void
    {
        $node = $this->filled('navaria.example');
        $good = $node->backup()->export(self::PASSWORD);
        $head = \substr($good, 0, self::START);
        $chunks = \str_split(\substr($good, self::START), self::CHUNK);
        self::assertGreaterThan(4, \count($chunks));
        $last = \count($chunks) - 1;
        $join = static fn (array $order): string => $head . \implode('', \array_map(static fn (int $i): string => $chunks[$i], $order));
        self::assertSame($good, $join(\range(0, $last)));
        $flip = static function (int $at) use ($good): string {
            $good[$at] = \chr(\ord($good[$at]) ^ 1);

            return $good;
        };
        $other = \substr($node->backup()->export(self::PASSWORD), self::START);
        $damaged = [
            'erster Abschnitt fehlt' => $join(\range(1, $last)),
            'mittlerer Abschnitt fehlt' => $join([0, 1, ...\range(3, $last)]),
            'letzter Abschnitt fehlt' => $join(\range(0, $last - 1)),
            'nur der erste Abschnitt' => $join([0]),
            'gar kein Abschnitt' => $head,
            'ohne Kopf' => \substr($good, 0, 40),
            'vertauscht' => $join([0, 2, 1, ...\range(3, $last)]),
            'doppelt' => $join([0, 1, 1, ...\range(2, $last)]),
            'letzter doppelt' => $join([...\range(0, $last), $last]),
            'mitten im Abschnitt abgeschnitten' => \substr($good, 0, self::START + 2 * self::CHUNK + 1000),
            'letztes Byte fehlt' => \substr($good, 0, -1),
            'etwas angehängt' => $good . "\n",
            'zweite Sicherung angehängt' => $good . $good,
            'Salz verändert' => $flip(25),
            'Kopf verändert' => $flip(40),
            'erster Abschnitt verändert' => $flip(self::START + 5),
            'mittlerer Abschnitt verändert' => $flip(self::START + 2 * self::CHUNK + 5),
            'letztes Byte verändert' => $flip(\strlen($good) - 1),
            'Abschnitt einer anderen Sicherung' => $head . $chunks[0] . \substr($other, self::CHUNK),
        ];
        foreach ($damaged as $what => $content) {
            self::assertRejected(static fn () => new BackupFile(self::file($content), self::PASSWORD), 'beschädigt', $what);
        }
        self::assertRejected(static fn () => new BackupFile(self::file($good), 'ein anderes Kennwort'), 'Kennwort', 'falsches Kennwort');
        self::assertRejected(static fn () => new BackupFile(self::file(\str_replace('Sicherung 2', 'Sicherung 3', $good)), self::PASSWORD), 'neueren Version', 'spätere Form');
        self::assertRejected(static fn () => new BackupFile(self::file(\random_bytes(200)), self::PASSWORD), 'keine Sicherung', 'fremde Datei');
        self::assertRejected(static fn () => new BackupFile(self::file(''), self::PASSWORD), 'keine Sicherung', 'leere Datei');
    }

    public function testContentMustBeComplete(): void
    {
        $head = Codec::json(['version' => '0.1.0', 'time' => '2026-01-01T00:00:00Z', 'address' => 'x.example', 'secrets' => [], 'extra' => []]);
        $row = '["setting",{"state_id":"","name":"a","value":"1"}]';
        $read = static fn (array $lines): BackupFile => new BackupFile(self::file(\implode('', \iterator_to_array(BackupFile::seal($lines, self::PASSWORD), false))), self::PASSWORD);
        self::assertSame(2, $read([$head, $row, $row, '{"end":2}'])->count);
        self::assertSame(0, $read([$head, '{"end":0}'])->count);
        foreach ([
            'ohne Ende' => [$head, $row], 'falsche Anzahl' => [$head, $row, '{"end":2}'], 'Zeile nach dem Ende' => [$head, $row, '{"end":1}', $row],
            'zweites Ende' => [$head, $row, '{"end":1}', '{"end":1}'], 'kein JSON' => [$head, 'x', '{"end":1}'], 'leer' => [], 'nur Kopf' => [$head],
            'ohne Kopf' => [$row, '{"end":0}'], 'Kopf ohne Angaben' => ['{}', '{"end":0}'],
        ] as $what => $lines) {
            self::assertRejected(static fn () => $read($lines), 'beschädigt', $what);
        }
        self::assertRejected(static fn () => $read([\str_replace('0.1.0', '99.0.0', $head), '{"end":0}']), '99.0.0', 'neuere Version');
    }

    /** Auch wenn die Datei erst nach der Prüfung Schaden nimmt, bleiben alle Daten, wie sie sind. */
    public function testFailureWhileRestoringChangesNothing(): void
    {
        $file = self::file($this->filled('navaria.example')->backup()->export(self::PASSWORD));
        $node = $this->filled('sorben.example');
        $before = self::content($node);
        $backup = new BackupFile($file, self::PASSWORD);
        \fseek($file, -5, \SEEK_END);
        \fwrite($file, 'kaput');
        self::assertRejected(static fn () => $node->backup()->restore($backup), 'beschädigt', 'nachträglich verändert');
        self::assertEquals($before, self::content($node));
        self::assertFalse($node->db->inTransaction());
        $this->w->run();
    }

    public function testFailedBackupKeepsTheEarlierFile(): void
    {
        $folder = \sys_get_temp_dir() . '/mulink-' . \bin2hex(\random_bytes(6));
        \mkdir($folder);
        try {
            $node = $this->filled('navaria.example');
            $node->backup()->save($folder . '/a.mu', self::PASSWORD);
            $content = \file_get_contents($folder . '/a.mu');
            self::assertRejected(static fn () => $node->backup()->save($folder . '/a.mu', 'kurz'), 'mindestens 10 Zeichen', 'kurzes Kennwort');
            $node->backup()->setHost(static fn (): array => throw new UserError('Mittendrin ist Schluss.'), static function (): void {
            });
            self::assertRejected(static fn () => $node->backup()->save($folder . '/a.mu', self::PASSWORD), 'Mittendrin', 'Fehler beim Lesen');
            self::assertRejected(static fn () => $node->backup()->save($folder . '/fehlt/a.mu', self::PASSWORD), 'Schreibrechte', 'kein Ordner');
            self::assertSame($content, \file_get_contents($folder . '/a.mu'));
            self::assertSame([$folder . '/a.mu'], \glob($folder . '/*'));
            self::assertFalse($node->db->inTransaction());
        } finally {
            \array_map('unlink', \glob($folder . '/*') ?: []);
            \rmdir($folder);
        }
    }

    /** Während eine lange Sicherung läuft, schreiben andere Anfragen weiter. Die Datei zeigt trotzdem einen Augenblick. */
    public function testChangesDuringTheBackupStayOut(): void
    {
        $path = \sys_get_temp_dir() . '/mulink-' . \bin2hex(\random_bytes(6)) . '.sqlite';
        $url = \getenv('MULINK_TEST_MYSQL') ?: '';
        $db = $url === '' ? PdoConnection::sqlite($path) : World::database();
        $open = static function () use ($db, $path, $url): Connection {
            $p = \parse_url($url);

            return $url === '' ? PdoConnection::sqlite($path) : PdoConnection::mysql($p['host'], (string)$db->value('SELECT DATABASE()'), $p['user'], $p['pass'] ?? '', $p['port'] ?? 3306);
        };
        try {
            $node = new Node($db, new Config('navaria.example', \str_repeat('x', 40), new TestUrls('navaria.example')), $this->w->network, $this->w->clock);
            $node->migrate();
            $node->boot();
            $this->w->state('', 'Navaria', $node);
            $node->settings->set('', 'vorher', 1);
            $node->backup()->setHost(static function () use ($open): array {
                $other = $open();
                $other->insert('setting', ['state_id' => '', 'name' => 'nebenbei', 'value' => '1']);
                $other->run("DELETE FROM {setting} WHERE name = 'vorher'");

                return [];
            }, static function (): void {
            });
            $names = \array_column(self::rows(new BackupFile($node->backup()->temporary(self::PASSWORD), self::PASSWORD))['setting'], 'name');
            self::assertContains('vorher', $names);
            self::assertNotContains('nebenbei', $names);
            self::assertSame('nebenbei', $db->value("SELECT name FROM {setting} WHERE name IN ('vorher', 'nebenbei')"));
        } finally {
            \array_map('unlink', \glob($path . '*') ?: []);
        }
    }

    public function testMemoryStaysFlatForLargeData(): void
    {
        if (!\function_exists('memory_reset_peak_usage')) {
            self::markTestSkipped('Erst ab PHP 8.2 lässt sich der Höchststand zurücksetzen. scripts/measure-backup.php misst auch hier.');
        }
        $node = $this->w->node('navaria.example');
        $this->w->state('', 'Navaria', $node);
        // Anhänge in der größten erlaubten Länge und viele kleine Zeilen, zusammen etwa 140 MB. Gegen MySQL genügt die Hälfte,
        // denn in scripts/test-matrix.sh liegen die Daten im Arbeitsspeicher.
        $attachments = $node->db->driver() === 'sqlite' ? 30 : 14;
        for ($i = 0; $i < $attachments; $i++) {
            $node->blobs()->store(\str_repeat(\random_bytes(999), 2900), 'application/octet-stream');
        }
        for ($i = 0; $i < 100; $i++) {
            $values = [];
            for ($n = 0; $n < 300; $n++) {
                \array_push($values, 'groß', "{$i}.{$n}", '"' . \str_repeat("{$n} ", 120) . '"');
            }
            $node->db->run('INSERT INTO {setting} (state_id, name, value) VALUES ' . \implode(', ', \array_fill(0, 300, '(?, ?, ?)')), $values);
        }
        if ($node->db->driver() !== 'sqlite') {
            $node->db->all('ANALYZE TABLE {blob}, {setting}');
        }
        $size = $node->backup()->capacity()->size();
        self::assertGreaterThan($attachments * 3 * 1048576, $size);
        unset($values);
        $extra = static function (callable $work): float {
            \gc_collect_cycles();
            \memory_reset_peak_usage();
            $before = \memory_get_usage();
            $work();

            return (\memory_get_peak_usage() - $before) / 1048576;
        };
        $file = $backup = null;
        $used = [
            'Schreiben' => $extra(static function () use ($node, &$file): void {
                $file = $node->backup()->temporary(self::PASSWORD);
            }),
            'Prüfen' => $extra(static function () use (&$file, &$backup): void {
                $backup = new BackupFile($file, self::PASSWORD);
            }),
            'Einspielen' => $extra(static fn () => $node->backup()->restore($backup)),
        ];
        foreach ($used as $step => $megabytes) {
            self::assertLessThan(40, $megabytes, "{$step} bei " . \intdiv($size, 1048576) . ' MB Daten');
        }
        self::assertSame([$attachments, 30000], [(int)$node->db->value('SELECT COUNT(*) FROM {blob}'), (int)$node->db->value("SELECT COUNT(*) FROM {setting} WHERE state_id = 'groß'")]);
    }

    public function testUploadIsReadFromTheDisk(): void
    {
        $node = $this->filled('navaria.example');
        $state = $node->states()->default();
        $path = (string)\tempnam(\sys_get_temp_dir(), 'mulink');
        try {
            $node->backup()->save($path, self::PASSWORD);
            $upload = new Upload('staat.mu', 'application/octet-stream', $path);
            self::assertSame(['staat.mu', \file_get_contents($path)], [$upload['name'], $upload['content']]);
            self::assertNull((new Request('POST', '/'))->open('file'));
            World::figure($node, $state, 'Danach');
            $operator = new Browser($node, $state, new TestSession('betreiber', true));
            $operator->get('verwaltung/sicherung');
            self::assertStringContainsString('Dieser Server nimmt Dateien bis', $operator->html);
            $operator->post('verwaltung/sicherung', ['_form' => 'restore', 'password' => self::PASSWORD, 'sure' => '1'], ['file' => $upload]);
            self::assertSame(['Mira Größler'], \array_column($node->db->all("SELECT name FROM {entity} WHERE kind = 'person'"), 'name'));
        } finally {
            \unlink($path);
        }
    }

    public function testWarningsBeforeSpaceRunsOut(): void
    {
        $mb = 1048576;
        self::assertSame([], Capacity::judge(70 * $mb, 512 * $mb, 300 * $mb, 400 * $mb));
        self::assertSame([], Capacity::judge(70 * $mb, null, 300 * $mb, null), 'Ohne Grenze oder Angabe gibt es nichts zu melden.');
        [$memory, $space] = Capacity::judge(70 * $mb + 1, 64 * $mb, 1536 * $mb, 200 * $mb);
        self::assertSame('Der Arbeitsspeicher ist knapp', $memory['title']);
        self::assertStringContainsString('64 MB nutzen', $memory['text']);
        self::assertStringContainsString('etwa 71 MB nötig', $memory['text']);
        self::assertSame('Der Speicherplatz ist knapp', $space['title']);
        self::assertStringContainsString('noch 200 MB frei', $space['text']);
        self::assertStringContainsString('etwa 1.536 MB nötig', $space['text']);

        // Ein Server, der sehr große Nachrichten annimmt, braucht mehr, als er hat.
        $node = new Node(World::database(), new Config('navaria.example', \str_repeat('x', 40), new TestUrls('navaria.example'), maxMessageBytes: 200 * $mb), $this->w->network, $this->w->clock);
        $node->migrate();
        $node->boot();
        $operator = new Browser($node, $this->w->state('', 'Navaria', $node), new TestSession('betreiber', true));
        $limit = (string)\ini_get('memory_limit');
        try {
            \ini_set('memory_limit', '-1');
            self::assertStringNotContainsString('knapp', $operator->get('verwaltung'));
            \ini_set('memory_limit', '600M');
            self::assertStringContainsString('Der Arbeitsspeicher ist knapp', $operator->get('verwaltung'));
        } finally {
            \ini_set('memory_limit', $limit);
        }
    }

    /** Eine ältere Sicherung bringt zurück, was seitdem entzogen wurde. Das sagt sie dem Betreiber, eine frische nicht. */
    public function testAnOldBackupRemindsTheOperator(): void
    {
        $node = $this->filled('navaria.example');
        $file = $node->backup()->temporary(self::PASSWORD);
        $titles = static fn (): array => \array_column($node->notifications()->list('betreiber'), 'title');
        $node->backup()->restore(new BackupFile($file, self::PASSWORD));
        self::assertSame([], $titles());
        $this->w->clock->advance(3 * 86400);
        $node->backup()->restore(new BackupFile($file, self::PASSWORD));
        self::assertSame(['Bitte sieh nach: Eine ältere Sicherung ist eingespielt'], $titles());
    }

    /** In einer anderen Umgebung gehört dieselbe Kontonummer jemand anderem. Das Protokoll darf ihm nichts zuschreiben. */
    public function testTheLogFollowsTheAccounts(): void
    {
        $node = $this->filled('navaria.example');
        $state = \array_values($node->states()->all())[0];
        $node->db->run('DELETE FROM {audit} WHERE 1 = 1');
        foreach (['1', '2', '3', 'system', ''] as $account) {
            $node->audit()->add($state->id, $account, 'test.' . ($account ?: 'leer'));
        }
        $node->audit()->reassign(['1' => '2', '2' => '1', '9' => '3']);
        self::assertSame(['test.1' => '2', 'test.2' => '1', 'test.3' => '', 'test.leer' => '', 'test.system' => 'system'], (static function (array $rows): array {
            $list = \array_column($rows, 'account_id', 'action');
            \ksort($list);

            return $list;
        })($node->audit()->list($state->id)));
    }
}
