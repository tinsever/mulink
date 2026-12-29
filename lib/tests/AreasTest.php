<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Apps\Route;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Mcp\Tool;
use MuLink\Modules\Areas;
use MuLink\Services\Alert;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\Neighbours;
use MuLink\Tests\Support\TestSession;
use PHPUnit\Framework\TestCase;

/** Bereiche und Module lassen sich einzeln abschalten, ohne dass irgendwo ein Rest bleibt. */
final class AreasTest extends TestCase
{
    private const PORTAL = ['mode' => Areas::PORTAL, 'title' => 'Bürgerportal', 'url' => 'https://portal.navaria.example/start'];

    private const OFF = ['mode' => Areas::OFF];

    private const BUILTIN = ['mode' => Areas::BUILTIN];

    /** Reihenfolge zum Ausschalten: Die Börse baut auf der Wirtschaft auf, die Wirtschaft auf der Bank. */
    private const MODULES = ['boerse', 'wisim', 'bank', 'flughafen', 'gesetzblatt'];

    /** Woran jemand erkennt, dass es einen Bereich gibt. */
    private const WORDS = [
        'citizens' => 'Staatsangehörig|Personalausweis|Reisep[aä]ss|Ausweis beantragen|Ausweisantr',
        'visa' => 'Visa|Visum',
        'permits' => 'Genehmigung|Allgemeiner Antrag|Auskunftsersuchen|Ordnungsamt',
        'documents' => 'Dokument|Zustellung an|Schriftstück|förmlich',
        'diplomacy' => 'Vertr[aä]g|Diploma|diploma|Anerkenn|erkennt|Akkredit|Außenminister|Beziehungen',
        'news' => '(?<!Wartende |Gescheiterte )Nachrichten\b(?! an | mit | mehr zustellen)|Bekanntmachung|Entwürfe|Pressestelle|Beitrag',
        'mail' => '\bPost\b|Postf[aä]ch|anschreiben',
        'registers' => 'Register',
        'services' => 'Leistung',
        'login' => 'Als Gast|Anmelden mit|fremden Diensten|Heimatadresse',
    ];

    private const MODULE_WORDS = 'Wirtschaft(?!sministerium)|Börse|Flughafen|\bFl[uü]g|Gesetzblatt|Gesetzentwu|Parlament|Zentralbank|\bBank(?! Organisation)|Währung|Überweis|Lager\b|Handel\b(?! und Gewerbe)|Bestellung|Rechnung|Aktie|Unternehmen gründen|Zoll|WiSim';

    // Alle Seiten mit allen Rechten, dazu Spieler, Neuling und Gast: überall eine Antwort, nirgends ein toter Verweis.

    public function testEveryPageWorksWithoutEachModule(): void
    {
        $n = self::full();
        foreach (self::MODULES as $module) {
            $n->a->modules()->setActive($n->na, $module, false);
            $this->crawl($n, "ohne {$module}");
            if (!\in_array($module, ['boerse', 'wisim'], true)) {
                // Mit der Wirtschaft kommt auch die Bank zurück.
                $n->a->modules()->enable($n->na, $module === 'bank' ? 'wisim' : $module);
            }
        }
    }

    public function testEveryPageWorksWithoutEachArea(): void
    {
        $n = self::full();
        $n->a->modules()->setActive($n->na, 'gesetzblatt', false);
        foreach (\array_keys($n->a->areas()->all()) as $key) {
            $n->a->areas()->save($n->na, [$key => self::OFF]);
            $this->crawl($n, "{$key} aus");
            $n->a->areas()->save($n->na, [$key => self::BUILTIN]);
        }
    }

    public function testEveryPageWorksWithEachPortal(): void
    {
        $n = self::full();
        $n->a->modules()->setActive($n->na, 'gesetzblatt', false);
        $keys = $this->portals($n);
        foreach ($keys as $key) {
            $n->a->areas()->save($n->na, [$key => self::PORTAL]);
            $this->crawl($n, "{$key} im Portal");
            $n->a->areas()->save($n->na, [$key => self::BUILTIN]);
        }
        $n->a->areas()->save($n->na, \array_fill_keys($keys, self::PORTAL));
        $this->crawl($n, 'alles im Portal');
    }

    public function testEverythingOffAndBackAgain(): void
    {
        $n = self::full();
        $before = $this->crawl($n, 'eingebaut');
        foreach (self::MODULES as $module) {
            $n->a->modules()->setActive($n->na, $module, false);
        }
        $this->crawl($n, 'alle Module aus');
        $all = \array_keys($n->a->areas()->all());
        $n->a->areas()->save($n->na, \array_fill_keys($all, self::OFF));
        $this->crawl($n, 'alles aus');
        $n->a->areas()->save($n->na, \array_fill_keys($all, self::BUILTIN));
        foreach (\array_reverse(self::MODULES) as $module) {
            $n->a->modules()->setActive($n->na, $module, true);
        }
        $n->w->run();
        foreach ($this->crawl($n, 'wieder eingebaut') as $who => $pages) {
            self::assertSame([], \array_values(\array_diff($before[$who], $pages, ['mitteilungen'])), $who);
        }
    }

    public function testOnlyBankStillWorksEverywhere(): void
    {
        $n = (new Neighbours(['bank']))->live();
        $n->a->areas()->onlyBank($n->na);
        $this->crawl($n, 'nur Bank');
        self::assertStringContainsString('Konto eröffnen', $n->people()['Clara']->get('bank/konten'));
    }

    private static function full(): Neighbours
    {
        return (new Neighbours(['boerse', 'flughafen', 'gesetzblatt']))->live();
    }

    /** @return list<string> Bereiche, die ein eigenes Portal übernehmen kann */
    private function portals(Neighbours $n): array
    {
        return \array_keys(\array_filter($n->a->areas()->all(), static fn (array $a): bool => !isset($a['portal'])));
    }

    /** @return array<string, list<string>> besuchte Seiten je Person */
    private function crawl(Neighbours $n, string $what): array
    {
        $pages = [];
        foreach ($n->people() as $who => $browser) {
            $browser->crawl("{$what}, {$who}");
            // Schritte im Formular tragen eine Kennung, die jedes Mal neu ist.
            $pages[$who] = \array_values(\array_filter(\array_keys($browser->visited), static fn (string $p): bool => !\str_contains($p, '_step=')));
        }
        self::assertSame([], \array_map(static fn (\Throwable $e): string => "{$what}: {$e->getMessage()} {$e->getFile()}:{$e->getLine()}", $n->w->errors));

        return $pages;
    }

    /** Ein Forum nur mit dem Grundpaket kennt keine Module. Es zeigt auch keine Hinweise auf sie. */
    public function testStateWithoutModulesShowsNoTraceOfThem(): void
    {
        foreach ([false, true] as $installed) {
            $n = (new Neighbours([], $installed))->live();
            // Wer Module mitliefert, nennt sie auf ihrer eigenen Seite.
            self::assertSame([], $this->words($n, self::MODULE_WORDS, 'Module', $installed ? '#^(verwaltung/(module|protokoll)|einrichten)#' : '#^verwaltung/protokoll#'));
        }
    }

    /** Die Beispiele zur Schnittstelle dürfen jede Vorgangsart nennen. Ihre Pfade prüft ein eigener Test. */
    private const EXCEPT = '#^(verwaltung/(bereiche|module|protokoll|zustellung)|anwendungen/schnittstelle|einrichten)#';

    /** Ein ausgeschalteter Bereich ohne alte Daten hinterlässt kein Wort. */
    public function testSwitchedOffAreasLeaveNoWord(): void
    {
        $n = new Neighbours([], false);
        $found = [];
        foreach (self::WORDS as $area => $words) {
            $n->a->areas()->save($n->na, [$area => self::OFF]);
            \array_push($found, ...$this->words($n, $words, $area, self::EXCEPT));
            $n->a->areas()->save($n->na, [$area => self::BUILTIN]);
        }
        self::assertSame([], $found);
    }

    public function testStateWithoutAnyAreaLeavesNoWord(): void
    {
        $n = new Neighbours([], false);
        $n->a->areas()->save($n->na, \array_fill_keys(\array_keys($n->a->areas()->all()), self::OFF));
        self::assertSame([], $this->words($n, \implode('|', self::WORDS) . '|Neuer Vorgang|Beantragen', 'alles', self::EXCEPT));
    }

    /** @return list<string> Fundstellen */
    private function words(Neighbours $n, string $words, string $what, string $except): array
    {
        $found = [];
        foreach ($n->people() as $who => $browser) {
            $browser->crawl("{$what}, {$who}");
            foreach ($browser->visited as $page => $text) {
                $text = (string)\preg_replace('/\s+/', ' ', $text);
                if (\preg_match($except, $page) !== 1 && \preg_match("/{$words}/u", $text, $m, \PREG_OFFSET_CAPTURE) === 1) {
                    $found[] = "{$what}, {$who}, {$page}: " . \mb_strcut($text, \max(0, $m[0][1] - 60), 140);
                }
            }
        }

        return $found;
    }

    /** Partner bekommen eine klare Auskunft, laufende Vorgänge gehen zu Ende, und nach dem Einschalten geht alles weiter. */
    public function testPartnersLearnWhatIsOffAndRunningCasesFinish(): void
    {
        $n = (new Neighbours())->live();
        [$a, $na, $b, $sb] = [$n->a, $n->na, $n->b, $n->sb];
        $areas = $a->areas();
        self::assertContains('visa.application', $this->offered($n));
        $areas->save($na, ['visa' => self::OFF, 'mail' => self::OFF, 'news' => self::OFF, 'registers' => self::OFF, 'services' => self::OFF, 'login' => self::OFF]);
        $n->w->run();
        self::assertSame([], \array_intersect(['visa.application', 'mail', 'login'], $this->offered($n)), 'Der Partner kennt das neue Profil schon.');
        foreach (['services', 'registers', 'jwks'] as $endpoint) {
            $response = $n->w->network->send('GET', "https://navaria.example/navaria/mulink/{$endpoint}", '', []);
            self::assertSame('unsupported', \json_decode($response->body, true)['error']['code'] ?? '', $endpoint . ' ' . $response->body);
        }
        self::assertSame(200, $n->w->network->send('GET', 'https://navaria.example/navaria/mulink/events', '', [])->status, 'Die Diplomatie braucht die Ereignisse noch.');

        // Ein neuer Antrag aus Sorben scheitert mit einer Begründung.
        $this->refused(fn () => $b->cases()->open($sb, Actor::figure($n->milan), 'visa.application', $n->milan->id, ['authority' => [$n->office->id]], ['purpose' => 'Noch einmal', 'arrival' => '2027-03-01']), $n);
        // Der alte lässt sich entscheiden, das Visum gilt.
        $browser = $n->people()['Betreiber'];
        $browser->get('vorgaenge/' . $n->cases['foreign']->id);
        $browser->submit('Visum erteilen', ['validFrom' => '2020-01-01', 'validUntil' => '2099-12-31']);
        self::assertSame(200, $browser->page?->status, \strip_tags($browser->html));
        $n->w->run();
        self::assertSame('granted', $b->cases()->get($sb, $n->cases['foreign']->id)->status);
        self::assertTrue($b->credentials()->holds($sb, $n->milan->id, 'visa', $na->id));

        // Neue Meldungen kommen nicht mehr an, die alten sind noch da, aber nicht zu sehen.
        self::assertSame([], $a->events()->list($na, ['topic' => 'news.*']));
        $this->unsupported(fn () => $a->events()->publish($na, Actor::figure($n->otto), $a->entities()->local($na->entityId()), 'news.article', 'Neu', ''));
        $b->events()->publish($sb, Actor::figure($n->milan), $b->entities()->local($sb->entityId()), 'news.article', 'Neues aus Sorben', '');
        $n->w->run();
        self::assertNull($a->db->value('SELECT 1 FROM {event} WHERE state_id = ? AND title = ?', [$na->id, 'Neues aus Sorben']), 'Das Abo ruht auch beim Partner.');
        $this->unsupported(fn () => $a->mailbox()->send($na, Actor::figure($n->clara), $n->clara, [$a->entities()->find($n->milan->id)], 'Hallo', 'Text'));

        $areas->save($na, \array_fill_keys(\array_keys($areas->all()), self::BUILTIN));
        $n->w->run();
        self::assertSame(['Neues aus Sorben', 'Hafenfest'], \array_column($a->events()->list($na, ['topic' => 'news.*']), 'title'), 'Was inzwischen erschien, kommt nach.');
        self::assertContains('visa.application', $this->offered($n));
        $b->events()->publish($sb, Actor::figure($n->milan), $b->entities()->local($sb->entityId()), 'news.article', 'Wieder da', '');
        $n->w->run();
        self::assertContains('Wieder da', \array_column($a->events()->list($na, ['topic' => 'news.*']), 'title'), 'Das Abo beim Partner läuft wieder.');
        $case = $b->cases()->open($sb, Actor::figure($n->milan), 'visa.application', $n->milan->id, ['authority' => [$n->office->id]], ['purpose' => 'Noch einmal', 'arrival' => '2027-03-01']);
        self::assertSame('submitted', $case->status);
    }

    /** @return list<string> Fähigkeiten im öffentlichen Profil, wie Sorben sie kennt */
    private function offered(Neighbours $n): array
    {
        return \array_column($n->b->discovery()->known($n->na->id)->capabilities(), 'id');
    }

    private function unsupported(callable $work): void
    {
        try {
            $work();
            self::fail('Das gibt es hier nicht mehr.');
        } catch (ProtocolError $e) {
            self::assertSame('unsupported', $e->errorCode);
        }
    }

    /** Der eigene Staat lehnt gleich ab, oder der andere antwortet mit einer Absage. */
    private function refused(callable $open, Neighbours $n): void
    {
        try {
            $case = $open();
            $n->w->run();
            self::assertSame('_rejected', $n->b->cases()->get($n->sb, $case->id)->status);
        } catch (UserError | ProtocolError $e) {
            self::assertStringContainsString('Navaria', $e->getMessage());
        }
    }

    /** Was der Bereich an Pfaden, Werkzeugen und Feeds mitbringt, verschwindet mit ihm und kommt mit ihm zurück. */
    public function testInterfaceToolsAndFeedsFollowTheAreas(): void
    {
        $n = (new Neighbours())->live();
        [$a, $na] = [$n->a, $n->na];
        $token = $a->apps()->create($na, $a->entities()->local($na->entityId()), 'Alles', ['*'], ['*'])['token'];
        $send = static function (string $path, ?array $body = null, string $endpoint = 'api') use ($n, $na, $token): Response {
            return $n->w->network->send($body === null ? 'GET' : 'POST', "https://navaria.example/{$na->handle}/mulink/{$endpoint}" . ($path === '' ? '' : "?path={$path}"), $body === null ? '' : Codec::json($body ?: new \stdClass()), ['Authorization' => 'Bearer ' . $token]);
        };
        $paths = static fn (): array => \array_map(static fn (Route $r): string => "{$r->method} {$r->path}", $a->api()->routes($na));
        $tools = static fn (): array => \array_map(static fn (Tool $t): string => $t->name, $a->mcp()->catalogue($na));
        $all = [$paths(), $tools()];
        $news = \current($a->events()->list($na, ['own' => true]))['event_id'];
        // Bereich → Pfade, Werkzeuge, Aufrufe, die es dann nicht mehr gibt
        $gone = [
            'mail' => ['#^(GET|POST) mail\b#', ['mail_read', 'mail_send', 'mail_file'], [['mail'], ['mail', ['to' => $n->clara->id, 'subject' => 'Gruß', 'text' => 'Hallo']]]],
            'news' => ['#^(GET|POST) (events|drafts)\b#', ['news_read', 'news_publish', 'news_withdraw', 'draft_decide'], [['events'], ["events/{$news}"], ['drafts'], ['events', ['topic' => 'news.article', 'title' => 'Neu']]]],
            'registers' => ['#^(GET|POST) (registers\b|portal/register$)#', ['registers_read', 'register_write'], [['registers'], ['registers/vereine'], ['portal/register', ['register' => 'vereine', 'items' => []]]]],
            'services' => ['#^(GET|POST) (portal/)?services\b#', ['services_read'], [['services'], ['portal/services', ['services' => []]]]],
            'diplomacy' => ['#/recognition$#', ['recognition_set'], [["partners/{$n->sb->id}/recognition", ['status' => 'none']]]],
        ];
        foreach ($gone as $area => [$pattern, $names, $calls]) {
            foreach ([self::PORTAL, self::OFF] as $change) {
                $a->areas()->save($na, [$area => $change]);
                $isOff = $change === self::OFF;
                self::assertSame($isOff ? \array_values((array)\preg_grep($pattern, $all[0], \PREG_GREP_INVERT)) : $all[0], $paths(), $area);
                self::assertSame($isOff ? \array_values(\array_diff($all[1], $names)) : $all[1], $tools(), $area);
                self::assertSame($isOff ? 0 : 1, \min(1, \count((array)\preg_grep($pattern, $paths()))), $area);
                $documented = \json_decode($send('openapi')->body, true)['paths'];
                foreach ($calls as $call) {
                    [$path, $body] = $call + [1 => null];
                    $response = $isOff ? $send($path, $body) : null;
                    self::assertSame($isOff ? 'unsupported' : null, $response === null ? null : Codec::object($response->body)['error']['code'], "{$area}: {$path}");
                }
                self::assertSame(!$isOff, (array)\preg_grep($pattern, \array_merge(...\array_map(static fn (string $p, array $methods): array => \array_map(static fn (string $m): string => \strtoupper($m) . ' ' . \ltrim($p, '/'), \array_keys($methods)), \array_keys($documented), $documented))) !== [], $area);
                self::assertSame(200, $send('overview')->status, $area);
            }
            $a->areas()->save($na, [$area => self::BUILTIN]);
        }
        self::assertSame($all, [$paths(), $tools()]);

        // Hinweise für Programme mit KI nennen nur, was es gibt.
        $discover = static fn (): string => $send('', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []], 'mcp')->body;
        self::assertStringContainsString('Vorgänge, Nachweise, Post, Nachrichten, Register.', $discover());
        $a->areas()->save($na, ['mail' => self::OFF, 'registers' => self::OFF]);
        self::assertStringContainsString('Vorgänge, Nachweise, Nachrichten.', $discover());
        $resources = $send('', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/list'], 'mcp')->body;
        self::assertStringNotContainsString('registers', $resources);
        $help = Codec::object($send('', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/read', 'params' => ['uri' => 'mulink://help/spieler']], 'mcp')->body)['result']['contents'][0]['text'];
        self::assertStringNotContainsString('[[', $help);
        self::assertDoesNotMatchRegularExpression('/' . self::WORDS['mail'] . '|' . self::WORDS['registers'] . '/u', $help);

        // Eigene Feeds
        $feed = static fn (array $query): int => $a->endpoint()->handle($na, 'feed', new Request('GET', '/', $query))->status;
        self::assertSame([200, 404], [$feed([]), $feed(['register' => 'vereine'])]);
        $a->areas()->save($na, ['registers' => self::BUILTIN]);
        self::assertSame([200, 200], [$feed([]), $feed(['register' => 'vereine'])]);
        $a->areas()->save($na, ['news' => self::OFF]);
        self::assertSame([404, 404], [$feed([]), $feed(['register' => 'vereine'])]);
        self::assertNull(Codec::object($send('state')->body)['feeds']);
        self::assertSame([], $n->w->errors);
    }

    /** Führt ein Portal die Nachrichten, kommen sie über dessen Feed herein. Ist der Bereich aus, ruht auch der Feed. */
    public function testNewsOfAPortalArriveThroughItsFeed(): void
    {
        $n = (new Neighbours())->live();
        [$a, $na, $w] = [$n->a, $n->na, $n->w];
        $a->areas()->save($na, ['news' => ['title' => 'Hafenbote', 'url' => 'https://zeitung.example/'] + self::PORTAL]);
        $operator = $n->people()['Betreiber'];
        $operator->get('verwaltung/bereiche/news');
        $operator->follow('#nachrichten/feeds$#');
        self::assertStringContainsString('Fremden Feed einlesen', $operator->html);
        $operator->get('nachrichten/entwuerfe');
        self::assertStringContainsString('Fischpreise steigen', $operator->html);
        $operator->get('nachrichten/neu');
        self::assertStringContainsString('Zum Portal', $operator->html);

        $url = 'https://zeitung.example/feed';
        $a->incomingFeeds()->update($na, 1, $a->entities()->resolve('hafenbote@navaria.example'), $url, 'now');
        $w->network->static[$url] = Neighbours::feed('Leuchtturm brennt wieder', 'Fischpreise steigen');
        $w->clock->advance(3600);
        $w->run();
        self::assertContains('Leuchtturm brennt wieder', \array_column($n->b->events()->list($n->sb, ['topic' => 'news.*']), 'title'), 'Partner merken keinen Unterschied.');
        $xml = $a->endpoint()->handle($na, 'feed', new Request('GET', '/', []))->body;
        self::assertStringContainsString('Hafenfest', $xml);
        self::assertStringContainsString('https://zeitung.example/', $xml);
        self::assertStringNotContainsString('seite/nachrichten', $xml);

        $w->clock->advance(2 * 86400);
        $drafts = static fn (): array => \array_filter(\array_map(static fn (Alert $x): string => $x->route, $a->alerts()->all($na)), static fn (string $r): bool => \str_starts_with($r, 'nachrichten/'));
        self::assertNotSame([], $drafts());
        $a->areas()->save($na, ['news' => self::OFF]);
        self::assertSame([], $drafts());
        $w->network->static[$url] = Neighbours::feed('Während der Pause', 'Leuchtturm brennt wieder', 'Fischpreise steigen');
        $w->run();
        $a->areas()->save($na, ['news' => self::BUILTIN]);
        $w->clock->advance(3600);
        $w->run();
        $w->network->static[$url] = Neighbours::feed('Nach der Pause', 'Während der Pause', 'Leuchtturm brennt wieder', 'Fischpreise steigen');
        $w->clock->advance(3600);
        $w->run();
        $titles = \array_column($a->events()->list($na, ['topic' => 'news.*']), 'title');
        self::assertContains('Nach der Pause', $titles);
        self::assertNotContains('Während der Pause', $titles);
        self::assertSame([], $w->errors);
    }

    /** Beim eigenen Portal führt das Menü dorthin. Eigene Formulare fehlen, Anträge im Ausland gehen weiter. */
    public function testOwnPortalReplacesTheForms(): void
    {
        $n = (new Neighbours())->live();
        $n->w->clock->advance(60);
        $areas = $n->a->areas();
        $operator = $n->people()['Betreiber'];
        $operator->get('verwaltung/bereiche');
        $operator->follow('#bereiche/citizens#');
        $operator->submit('Speichern', ['mode' => 'portal', 'title' => '', 'url' => 'https://portal.navaria.example/']);
        self::assertStringContainsString('wie das Portal im Menü heißt', $operator->html);
        foreach (['http://portal.navaria.example/', 'javascript:alert(1)', 'portal.navaria.example', 'https://portal.navaria.example/' . \str_repeat('a', 500)] as $bad) {
            $operator->submit('Speichern', ['mode' => 'portal', 'title' => 'Bürgerportal', 'url' => $bad]);
            self::assertStringContainsString('muss mit https:// beginnen', $operator->html, $bad);
        }
        $operator->submit('Speichern', ['mode' => 'portal', 'title' => 'Bürgerportal', 'url' => self::PORTAL['url'], 'more' => ['visa', 'registers']]);
        self::assertStringContainsString('Diese Bereiche führt jetzt dein Portal.', $operator->html);
        self::assertSame(['title' => 'Bürgerportal', 'url' => self::PORTAL['url']], $areas->portal($n->na, 'visa'));

        $clara = $n->people()['Clara'];
        $clara->crawl('Clara');
        self::assertStringContainsString('Bürgerportal', $clara->visited['Menü']);
        self::assertSame(1, \substr_count($clara->visited['Menü'], 'Bürgerportal'), 'Ein Portal für mehrere Bereiche steht nur einmal im Menü.');
        self::assertStringNotContainsString("Register\n", $clara->visited['Menü'] . "\n");
        $clara->get('vorgaenge/neu');
        self::assertStringContainsString('Bürgerportal', $clara->html);
        self::assertStringContainsString('href="' . self::PORTAL['url'] . '"', $clara->html);
        // Das eigene Amt nimmt hier nichts mehr an, das fremde schon.
        $clara->get('vorgaenge/neu/visa.application', ['an' => $n->office->id]);
        $clara->submit('Absenden', ['party_authority' => $n->office->address, 'purpose' => 'Urlaub', 'arrival' => '2027-05-01']);
        self::assertNotSame(200, $clara->page?->status);
        self::assertStringContainsString('Bürgerportal', $clara->html);
        $clara->get('vorgaenge/neu/visa.application', ['an' => $n->abroad->id]);
        $clara->submit('Absenden', ['purpose' => 'Urlaub', 'arrival' => '2027-05-01']);
        self::assertSame(200, $clara->page->status, \strip_tags($clara->html));
        $clara->get('register');
        self::assertStringContainsString('Zum Portal', $clara->html);
        self::assertContains('visa.application', $this->offered($n), 'Partner merken keinen Unterschied.');

        // Ältere Vorgänge kennt das Portal nicht. Über sie entscheiden weiter Menschen, über neue die angeschlossene Anwendung.
        $operator->get('vorgaenge/' . $n->cases['foreign']->id);
        self::assertStringContainsString('Visum erteilen', $operator->html);
        $new = $n->b->cases()->open($n->sb, Actor::figure($n->milan), 'visa.application', $n->milan->id, ['authority' => [$n->office->id]], ['purpose' => 'Zweite Reise', 'arrival' => '2027-06-01']);
        $operator->get('vorgaenge/' . $new->id);
        self::assertStringContainsString('Diesen Vorgang bearbeitet „Bürgerportal“', $operator->html);
        self::assertStringNotContainsString('Visum erteilen', $operator->html);
    }

    /** Was an einem Bereich hängt, steht auf der Seite. Was ein Modul braucht, lässt sich nicht abschalten. */
    public function testDependenciesAreNamedFirst(): void
    {
        $n = new Neighbours(['gesetzblatt', 'flughafen']);
        $operator = $n->people()['Betreiber'];
        $operator->get('verwaltung/bereiche/registers');
        self::assertStringContainsString('Modul Gesetzblatt', $operator->html);
        $operator->submit('Speichern', ['mode' => 'off']);
        self::assertStringContainsString('Schalte zuerst das Modul „Gesetzblatt“ aus.', $operator->html);
        $operator->get('verwaltung/bereiche/services');
        self::assertStringContainsString('Flughäfen dann nicht mehr in der Liste der Ziele', $operator->html);
        $n->a->modules()->setActive($n->na, 'gesetzblatt', false);
        $operator->get('verwaltung/bereiche/registers');
        self::assertStringNotContainsString('Gesetzblatt', $operator->html);
        $operator->submit('Speichern', ['mode' => 'off']);
        self::assertStringContainsString('ausgeschaltet', $operator->html);
        $operator->get('verwaltung/module/gesetzblatt');
        $operator->submit('Einschalten');
        self::assertStringContainsString('braucht einen eingebauten Bereich: Register', $operator->html);
        $operator->get('verwaltung/bereiche/login');
        self::assertStringNotContainsString('value="portal"', $operator->html);
        $clara = $n->people()['Clara'];
        $clara->get('verwaltung/bereiche');
        self::assertSame(403, $clara->page?->status);
    }

    /** „Verwaltung aufbauen“ und die ersten Schritte richten sich nach den Bereichen. */
    public function testTemplatesAndFirstStepsFollowTheAreas(): void
    {
        $n = (new Neighbours())->live();
        $administration = $n->a->administration();
        $names = fn (string $size): array => \array_column($administration->plan($n->na, $size), 'name');
        self::assertContains('Leitung des Bürgeramts', $names('mittel'));
        $n->a->areas()->save($n->na, ['citizens' => self::PORTAL, 'diplomacy' => self::OFF]);
        foreach (['klein', 'mittel', 'gross'] as $size) {
            $rows = $administration->plan($n->na, $size);
            self::assertSame([], \array_intersect(['Bürgeramt', 'Ausweisstelle', 'Außenministerium', 'Protokollabteilung', 'Personalausweis', 'Reisepass'], \array_column($rows, 'name')), $size);
            foreach ($rows as $row) {
                self::assertDoesNotMatchRegularExpression('/citizenship|identity|passport|treaty|diplomacy|accreditation/', \implode(' ', [...$row['scopes'], $row['type']]));
            }
        }
        $browser = new Browser($n->a, $n->na, new TestSession('konto-spielleitung', false, true));
        $browser->get('behoerden/aufbauen', ['groesse' => 'mittel']);
        self::assertStringContainsString('Ein eigenes Portal führt: Bürgerangelegenheiten.', $browser->html);

        $steps = fn (): array => \array_column($n->a->ui()->steps($this->visit($n), $n->clara), null, 'id');
        self::assertSame(self::PORTAL['url'], $steps()['identity']['route']);
        self::assertFalse($steps()['identity']['done']);
        $n->a->credentials()->issue($n->na, Actor::figure($n->otto), $n->office, $n->clara, 'identity', 'Personalausweis', []);
        self::assertTrue($steps()['identity']['done']);
        $n->a->areas()->save($n->na, ['citizens' => self::OFF, 'mail' => self::OFF]);
        self::assertSame(['profile'], \array_keys($steps()));
    }

    private function visit(Neighbours $n): \MuLink\Ui\Context
    {
        $clara = $n->people()['Clara'];
        $clara->get('');

        return $clara->page->context;
    }
}
