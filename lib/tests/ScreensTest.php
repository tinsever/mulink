<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Bedient die Oberfläche beider Staaten wie im Browser: Formulare ausfüllen, abschicken, Verweisen folgen. */
final class ScreensTest extends TestCase
{
    private World $w;

    private Node $a;

    private Node $b;

    private State $na;

    private State $sb;

    private Browser $opA;

    private Browser $opB;

    private const PIXEL = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        $this->w = new World();
        $this->a = $this->w->node('navaria.example');
        $this->b = $this->w->node('sorben.example');
        $this->na = $this->w->state('', 'Navaria', $this->a);
        $this->sb = $this->w->state('', 'Sorben', $this->b);
        $this->opA = $this->browser($this->a, $this->na, 'betreiber', true);
        $this->opB = $this->browser($this->b, $this->sb, 'betreiber', true);
    }

    private function browser(Node $node, State $state, ?string $account, bool $operator = false): Browser
    {
        return new Browser($node, $state, new TestSession($account === null ? null : 'konto-' . $account, $operator, $operator));
    }

    private function connect(): void
    {
        $this->opA->get('verwaltung/partner');
        $this->ok($this->opA->submit('Verbindung anfragen', ['address' => 'https://sorben.example/', 'note' => 'Guten Tag']), 'Die Anfrage ist unterwegs');
        $this->opB->get('verwaltung/partner/' . $this->na->id);
        $this->ok($this->opB->html, 'Guten Tag');
        $this->ok($this->opB->submit('Annehmen'), 'Die Verbindung steht');
        $this->w->run();
        $this->ok($this->opA->get('verwaltung/partner'), 'Verbunden');
    }

    /** Schickt ein Formular ab, das ohne Beanstandung angenommen werden muss. @param array<string, mixed> $values */
    private function send(Browser $browser, string $button, array $values = [], array $files = []): string
    {
        $html = $browser->submit($button, $values, $files);
        self::assertSame(200, $browser->page?->status, \mb_substr(\strip_tags(\str_replace('<', ' <', $html)), 0, 600));

        return $html;
    }

    private function ok(string $html, string ...$texts): void
    {
        foreach ($texts as $text) {
            self::assertStringContainsString(\htmlspecialchars($text), $html, \trim((string)\preg_replace('/\s+/', ' ', \strip_tags(\str_replace('<', ' <', $html)))));
        }
    }

    private function figure(Browser $browser, string $name): string
    {
        $browser->get('figuren/neu');
        $this->ok($browser->submit('Anlegen', ['name' => $name]), $name);

        return $browser->page->context->figure()->id;
    }

    public function testVisaThroughTheInterface(): void
    {
        $this->connect();
        $clara = $this->browser($this->a, $this->na, 'clara');
        $this->ok($clara->get(''), 'Du hast noch keine Figur');
        $this->figure($clara, 'Clara Degen');
        $milan = $this->browser($this->b, $this->sb, 'milan');
        $this->figure($milan, 'Milan Horn');

        // Behörde, Amt, Besetzung und Leistung
        $this->opB->get('behoerden/neu');
        $this->ok($this->opB->submit('Anlegen', ['name' => 'Einwanderungsamt']), 'Einwanderungsamt');
        $office = $this->opB->page->context->param('id');
        $this->opB->get("behoerden/{$office}/aemter/neu");
        $this->ok($this->opB->submit('Amt schaffen', ['title' => '']), 'Bitte');
        $this->ok($this->opB->submit('Amt schaffen', ['title' => 'Visabeamter', 'scopes' => ['visa.application.*', 'credential.issue']]), 'Das Amt ist geschaffen');
        $this->ok($this->opB->submit('Besetzen', ['holder' => 'milan horn']), 'Milan Horn hat das Amt übernommen');
        $this->opB->get('leistungen/bearbeiten');
        $this->ok($this->opB->submit('Speichern', ['type' => 'visa.application', 'institution' => $office, 'title' => 'Visum für Sorben']), 'Visum für Sorben');

        // Antrag aus dem anderen Staat
        $clara->get('leistungen', ['staat' => $this->sb->id]);
        $this->ok($clara->html, 'Visum für Sorben');
        $clara->follow('#^vorgaenge/neu/visa.application#');
        $this->ok($clara->submit('Absenden', ['purpose' => '', 'arrival' => '2027-01-10']), 'Zweck');
        self::assertSame(422, $clara->page->status);
        $this->ok($this->send($clara, 'Absenden', ['purpose' => 'Staatsbesuch', 'arrival' => '2027-01-10']), 'Staatsbesuch', 'Einwanderungsamt');
        $case = $clara->page->context->param('id');
        $this->w->run();

        // Unbeteiligte sehen nichts.
        $fremd = $this->browser($this->b, $this->sb, 'fremd');
        $this->figure($fremd, 'Frieda Fremd');
        $fremd->get('vorgaenge/' . $case);
        self::assertSame(403, $fremd->page->status);

        $this->ok($milan->get(''), 'Vorgänge, die auf dich warten');
        $this->ok($milan->get('vorgaenge/' . $case), 'Staatsbesuch', 'Clara Degen');
        $this->ok($milan->submit('Visum erteilen', ['validFrom' => '2026-01-01', 'validUntil' => '2030-12-31']), 'Erteilt');
        $this->w->run();
        $this->ok($clara->get('vorgaenge/' . $case), 'Erteilt');
        $this->ok($clara->get('nachweise'), 'Gültig');
        $clara->follow('#^nachweise/[0-9a-f-]{36}\?von=#');
        \preg_match('/eyJ[\w-]+\.[\w-]+\.[\w-]+/', $clara->html, $code);
        $guest = $this->browser($this->a, $this->na, null);
        $guest->get('nachweise/pruefen');
        $this->ok($guest->submit('Prüfen', ['code' => $code[0]]), 'Echt', 'Gültig');

        $clara->crawl('Clara');
        $milan->crawl('Milan');
        $this->opA->crawl('Betreiber A');
        $this->opB->crawl('Betreiber B');
        $guest->crawl('Gast');

        $milan->get('vorgaenge/' . $case);
        $this->ok($milan->submit('Visum widerrufen', ['reason' => 'Falsche Angaben']), 'Widerrufen');
        $this->w->run();
        $this->ok($clara->get('vorgaenge/' . $case), 'Widerrufen', 'Falsche Angaben');
        $guest->get('nachweise/pruefen');
        $this->ok($guest->submit('Prüfen', ['code' => $code[0]]), 'Widerrufen');

        // Beleg herunterladen und anderswo prüfen
        $clara->get("vorgaenge/{$case}/beleg");
        $file = $clara->response->body;
        $guest->get('belege/pruefen');
        $this->ok($guest->submit('Prüfen', [], ['file' => ['name' => 'beleg.json', 'type' => 'application/json', 'content' => $file]]), 'Clara Degen', 'Widerrufen');
    }

    /** Post einer anderen eigenen Figur lässt sich mit einem Klick öffnen. Ein fremdes Konto bekommt das Angebot nicht. */
    public function testForeignFigureCanBeSwitched(): void
    {
        $nora = World::figure($this->a, $this->na, 'Nora', 'konto-mia');
        World::figure($this->a, $this->na, 'Clara', 'konto-mia');
        $milan = World::figure($this->a, $this->na, 'Milan', 'konto-milan');
        $this->a->mailbox()->send($this->na, Actor::figure($milan), $milan, [$nora], 'Nur für Nora', 'Guten Tag', [], null, '0b8f4a52-7f0c-4e55-8a11-6f3a1d2c9e01');
        $this->w->run();
        $id = (int)$this->a->db->value('SELECT id FROM {mail} WHERE entity_id = ?', [$nora->id]);
        $mia = $this->browser($this->a, $this->na, 'mia');
        $mia->get('');
        if ($mia->page?->context->figure()?->id === $nora->id) {
            $mia->post('figur-wechseln', ['figure' => $this->a->entities()->byName($this->na, 'clara')->id, 'back' => '']);
        }
        $mia->get("post/{$id}");
        self::assertSame(403, $mia->page->status);
        $this->ok($mia->html, 'Diese Post gehört zu deiner Figur „Nora“.');
        $this->ok($mia->submit('Weiter als Nora'), 'Nur für Nora', 'Du handelst jetzt als Nora');
        $other = $this->browser($this->a, $this->na, 'milan');
        $other->get("post/{$id}");
        self::assertSame(403, $other->page?->status);
        self::assertStringNotContainsString('Nora', $other->html);
    }

    /** Verweise von Leistungen und Kursseiten nennen nur die Kennung. Der Empfänger war hier vorher unbekannt. */
    public function testLinksIntroduceUnknownPartners(): void
    {
        $this->connect();
        $office = $this->b->entities()->create($this->sb, 'institution', 'Bergamt');
        World::figure($this->a, $this->na, 'Clara', 'konto-clara');
        $clara = $this->browser($this->a, $this->na, 'clara');
        self::assertNull($this->a->entities()->find($office->id));
        self::assertStringContainsString('value="bergamt@sorben.example"', $clara->get('vorgaenge/neu/application.general', ['an' => $office->id]));
        self::assertSame(200, $clara->page?->status);
        $clara->get('vorgaenge/neu/application.general', ['an' => $this->sb->id . '.' . \str_repeat('a', 16)]);
        self::assertSame(200, $clara->page->status);
    }

    public function testMailNewsAndRegisters(): void
    {
        $this->connect();
        $clara = $this->browser($this->a, $this->na, 'clara');
        $claraId = $this->figure($clara, 'Clara Degen');
        $milan = $this->browser($this->b, $this->sb, 'milan');
        $milanId = $this->figure($milan, 'Milan Horn');
        $this->w->run();

        // Post mit Anhang
        $clara->get('post/neu');
        $this->ok($clara->submit('Absenden', ['to' => 'niemand@sorben.example', 'subject' => 'Einladung', 'text' => 'Kommen Sie?']), 'niemand');
        self::assertSame(422, $clara->page->status);
        $this->ok($clara->html, 'Kommen Sie?');
        $this->ok($this->send($clara, 'Absenden', ['to' => 'milan.horn@sorben.example'], ['files' => ['name' => 'karte.txt', 'type' => 'text/plain', 'content' => 'Lageplan']]), 'Einladung');
        $this->w->run();
        $this->ok($milan->get('post'), 'Einladung', 'Clara Degen');
        $this->ok($milan->follow('#^post/\d+#'), 'Kommen Sie?', 'karte.txt');
        $mail = $milan->path;
        $milan->follow('#/datei/#');
        $file = $milan->path;
        self::assertSame('Lageplan', $milan->response->body);
        $milan->open($mail);
        $milan->follow('#^post/neu\?antwort#');
        $this->ok($this->send($milan, 'Absenden', ['text' => 'Gern.']), 'Gern.');
        $this->w->run();
        $this->ok($clara->get('post'), 'Milan Horn');
        $fremd = $this->browser($this->b, $this->sb, 'fremd');
        $this->figure($fremd, 'Frieda Fremd');
        $fremd->open($mail);
        self::assertContains($fremd->page->status, [403, 404]);
        $fremd->open($file);
        self::assertContains($fremd->page?->status, [403, 404]);

        // Bekanntmachung mit verschiedener Sichtbarkeit
        $this->figure($this->opA, 'Olga Ober');
        $this->opA->get('behoerden/neu');
        $this->opA->submit('Anlegen', ['name' => 'Staatskanzlei']);
        $office = $this->opA->page->context->param('id');
        $this->opA->get("behoerden/{$office}/aemter/neu");
        $this->opA->submit('Amt schaffen', ['title' => 'Sprecherin', 'scopes' => ['events.publish', 'register.manage', 'diplomacy.recognize']]);
        $this->opA->submit('Besetzen', ['holder' => 'clara.degen']);
        $clara->get('nachrichten/neu');
        $this->ok($clara->submit('Veröffentlichen', ['source' => $office, 'topic' => 'news.announcement', 'title' => 'Flaggentag', 'body' => 'Am Montag wehen **Fahnen**.', 'visibility' => 'partners']), 'Flaggentag', 'Fahnen');
        $clara->get('nachrichten/neu');
        $clara->submit('Veröffentlichen', ['source' => $office, 'topic' => 'news.article', 'title' => 'Nur für uns', 'body' => 'Intern', 'visibility' => 'internal']);
        $this->w->run();
        $this->ok($milan->get('nachrichten'), 'Flaggentag');
        self::assertStringNotContainsString('Nur für uns', $milan->html);
        $guest = $this->browser($this->a, $this->na, null);
        self::assertStringNotContainsString('Flaggentag', $guest->get(''));

        // Anerkennung durch ein Amt des Staates
        $this->opA->get('behoerden/' . $this->na->id . '.state/aemter/neu');
        $this->opA->submit('Amt schaffen', ['title' => 'Außenministerin', 'scopes' => ['diplomacy.recognize', 'treaty.*']]);
        $this->opA->submit('Besetzen', ['holder' => 'clara.degen']);
        $clara->get('diplomatie/' . $this->sb->id);
        $this->ok($clara->submit('Veröffentlichen', ['status' => 'recognized', 'note' => 'Auf gute Nachbarschaft.']), 'Anerkannt');
        $this->w->run();
        $this->ok($milan->get('diplomatie/' . $this->na->id), 'Auf gute Nachbarschaft.');

        // Register: öffentlich und auch vom Partner lesbar
        $this->opA->get('register/neu');
        $this->ok($this->opA->submit('Anlegen', ['title' => 'Gesetzblatt', 'public' => '1']), 'Gesetzblatt');
        $register = $this->opA->page->context->param('id');
        $this->opA->get("register/{$register}/eintrag");
        $this->ok($this->opA->submit('Speichern', ['title' => 'Flaggengesetz', 'number' => '1/2026', 'body' => 'Die Flagge ist blau.']), 'Flaggengesetz');
        $this->ok($this->opA->get("register/{$register}", ['suche' => 'FLAGGE']), 'Flaggengesetz');
        $this->ok($guest->get('register'), 'Gesetzblatt');

        self::assertNotSame($claraId, $milanId);
        foreach (['Clara' => $clara, 'Milan' => $milan, 'Betreiber' => $this->opA, 'Gast' => $guest] as $who => $browser) {
            $browser->crawl($who);
        }
    }

    /** Amt des Staates mit allen Befugnissen, über die Oberfläche geschaffen und besetzt. */
    private function minister(Browser $operator, State $state, string $holder, string $title = 'Außenministerin'): void
    {
        $operator->get("behoerden/{$state->id}.state/aemter/neu");
        $operator->submit('Amt schaffen', ['title' => $title, 'scopes' => ['*']]);
        $this->ok($operator->submit('Besetzen', ['holder' => $holder]), 'hat das Amt übernommen');
    }

    public function testTreatyOfficesAndOfflineEvidence(): void
    {
        $this->connect();
        $anna = $this->browser($this->a, $this->na, 'anna');
        $this->figure($anna, 'Anna Alt');
        $neu = $this->browser($this->a, $this->na, 'nora');
        $this->figure($neu, 'Nora Neu');
        $boris = $this->browser($this->b, $this->sb, 'boris');
        $this->figure($boris, 'Boris Bock');
        $this->minister($this->opA, $this->na, 'anna.alt');
        $this->minister($this->opB, $this->sb, 'boris.bock', 'Kanzler');

        $anna->get('vorgaenge/neu/treaty');
        $this->ok($this->send($anna, 'Absenden', ['party_party' => 'sorben.example', 'name' => 'Freundschaftsvertrag', 'text' => "Artikel 1\n\nEwige Freundschaft."]), 'Freundschaftsvertrag', 'Ewige Freundschaft');
        $case = $anna->page->context->param('id');
        $this->w->run();
        $this->ok($boris->get('vorgaenge/' . $case), 'Ewige Freundschaft');
        $this->ok($boris->submit('Neue Fassung vorschlagen', ['name' => 'Freundschaftsvertrag', 'text' => "Artikel 1\n\nGute Nachbarschaft."]), 'Gute Nachbarschaft');
        $this->w->run();
        $anna->get("vorgaenge/{$case}/fassungen");
        $this->ok($anna->html, 'Ewige Freundschaft', 'Gute Nachbarschaft');
        foreach (['Fassung zustimmen', 'Unterzeichnen'] as $action) {
            foreach ([$anna, $boris] as $browser) {
                $browser->get('vorgaenge/' . $case);
                $browser->submit($action);
                self::assertSame(200, $browser->page->status, $browser->html);
                $this->w->run();
            }
        }

        // Amtswechsel vor der Ratifikation: Die alte Ministerin darf sofort nichts mehr.
        $anna->get('vorgaenge/' . $case);
        $this->opA->get("behoerden/{$this->na->id}.state");
        $this->ok($this->opA->submit('Besetzen', ['holder' => 'nora.neu']), 'Nora Neu hat das Amt übernommen');
        $anna->submit('Ratifikation erklären');
        self::assertSame(403, $anna->page->status);
        $neu->get('vorgaenge/' . $case);
        $this->ok($neu->submit('Ratifikation erklären', ['basis' => 'Beschluss vom Montag']), 'Beschluss vom Montag');
        $this->w->run();
        $boris->get('vorgaenge/' . $case);
        $this->ok($boris->submit('Ratifikation erklären'), 'In Kraft');
        $this->w->run();
        $this->ok($neu->get('diplomatie'), 'Freundschaftsvertrag', 'In Kraft');
        self::assertSame($this->a->cases()->get($this->na, $case)->record['text'], $this->b->cases()->get($this->sb, $case)->record['text']);
        self::assertSame($this->a->cases()->get($this->na, $case)->headDigest, $this->b->cases()->get($this->sb, $case)->headDigest);

        // Die Gegenseite verschwindet. Der Beleg bleibt prüfbar, auch bei einem Dritten, der niemanden kennt.
        $this->w->network->down['sorben.example'] = true;
        $neu->get("vorgaenge/{$case}/beleg");
        $file = ['file' => ['name' => 'beleg.json', 'type' => 'application/json', 'content' => $neu->response->body]];
        $third = $this->w->node('delmara.example');
        $reader = $this->browser($third, $this->w->state('', 'Delmara', $third), null);
        $reader->get('belege/pruefen');
        $this->ok($reader->submit('Prüfen', [], $file), 'Alle Unterschriften und die Reihenfolge der Einträge stimmen', 'In Kraft', 'Nora Neu', 'Boris Bock', 'Hier nicht bekannt');
        $file['file']['content'] = \str_replace(\substr($file['file']['content'], 900, 4), 'AAAA', $file['file']['content']);
        $reader->get('belege/pruefen');
        self::assertStringNotContainsString('Alle Unterschriften und die Reihenfolge', $reader->submit('Prüfen', [], $file));

        $this->w->network->down = [];
        $neu->crawl('Nora');
        $anna->crawl('Anna');
        $boris->crawl('Boris');
    }

    public function testSharedDocumentAndDelivery(): void
    {
        $this->connect();
        $anna = $this->browser($this->a, $this->na, 'anna');
        $this->figure($anna, 'Anna Alt');
        $boris = $this->browser($this->b, $this->sb, 'boris');
        $this->figure($boris, 'Boris Bock');

        $anna->get('vorgaenge/neu/document');
        $this->ok($this->send($anna, 'Absenden', ['party_participant' => 'boris.bock@sorben.example', 'name' => 'Festprogramm', 'text' => 'Umzug um 10 Uhr']), 'Festprogramm');
        $case = $anna->page->context->param('id');
        $this->w->run();
        // Beide bearbeiten dieselbe Fassung. Wer zu spät kommt, überschreibt nichts.
        $boris->get('vorgaenge/' . $case);
        $anna->get('vorgaenge/' . $case);
        $anna->submit('Neue Fassung speichern', ['name' => 'Festprogramm', 'text' => 'Umzug um 11 Uhr']);
        $this->w->run();
        $this->ok($boris->submit('Neue Fassung speichern', ['name' => 'Festprogramm', 'text' => 'Umzug um 9 Uhr']), 'Umzug um 9 Uhr');
        self::assertSame(422, $boris->page->status);
        self::assertSame('Umzug um 11 Uhr', $this->a->cases()->get($this->na, $case)->value('text'));
        $anna->get('vorgaenge/' . $case);
        $anna->submit('Zur Unterschrift vorlegen', ['signUntil' => \gmdate('Y-m-d', $this->w->clock->now() + 86400), 'validUntil' => \gmdate('Y-m-d', $this->w->clock->now() + 10 * 86400)]);
        $anna->get('vorgaenge/' . $case);
        $anna->submit('Unterschreiben');
        $this->w->run();
        $boris->get('vorgaenge/' . $case);
        $this->ok($boris->submit('Unterschreiben'), 'Wirksam');
        $boris->get('vorgaenge/' . $case);
        $boris->submit('Empfang bestätigen');
        $this->w->run();
        $this->w->clock->advance(12 * 86400);
        $this->w->run();
        self::assertSame('expired', $this->b->cases()->get($this->sb, $case)->status);

        $anna->get('vorgaenge/neu/document.delivery');
        $anna->submit('Absenden', ['party_recipient' => 'boris.bock@sorben.example', 'name' => 'Bußgeldbescheid', 'text' => 'Zehn Taler']);
        self::assertSame(422, $anna->page->status);
        $this->ok($this->send($anna, 'Absenden', ['kind' => 'decision']), 'Bußgeldbescheid');
        $served = $anna->page->context->param('id');
        $this->w->run();
        $boris->get('vorgaenge/' . $served);
        $this->ok($boris->submit('Annahme verweigern', ['reason' => 'Nicht zuständig']), 'Nicht zuständig');
        $this->w->run();
        $this->ok($anna->get('dokumente'), 'Festprogramm', 'Bußgeldbescheid');
    }

    public function testStolenBackupRevokesAllEarlierKeys(): void
    {
        $this->connect();
        $this->opA->get('verwaltung/schluessel');
        $this->ok($this->opA->submit('Schlüssel tauschen', ['reason' => 'routine']), 'Alte Belege bleiben gültig');
        $this->ok($this->opA->submit('Schlüssel tauschen', ['reason' => 'backup']), 'Alle bisherigen Schlüssel sind widerrufen', 'Stammschlüssel');
        self::assertSame(['active', 'revoked', 'revoked'], \array_column($this->a->states()->keys($this->na), 'status'));
        $this->ok($this->opA->get('verwaltung/protokoll'), 'Alle bisherigen Schlüssel widerrufen', 'Schlüssel getauscht');
        $this->w->run();
        $known = $this->b->discovery()->get($this->na->id)->keys;
        self::assertSame([true, true, false], [$known->isRevoked('k1'), $known->isRevoked('k2'), $known->isRevoked('k3')]);
    }

    public function testKeysBackupAndMove(): void
    {
        $this->connect();
        $anna = $this->browser($this->a, $this->na, 'anna');
        $this->figure($anna, 'Anna Alt');
        $this->ok($this->opA->get('verwaltung'), 'Wiederherstellungsdatei fehlt', 'Noch keine Sicherung');
        $this->opA->get('verwaltung/schluessel');
        $this->opA->submit('Datei laden');
        $recovery = $this->opA->response->body;
        self::assertStringContainsString('rootSecret', $recovery);
        $this->opA->get('verwaltung/schluessel');
        $this->ok($this->opA->submit('Entfernen', []), 'Bitte bestätige');
        $this->ok($this->opA->submit('Entfernen', ['sure' => '1']), 'liegt nicht mehr auf dem Server');
        $this->ok($this->opA->submit('Schlüssel tauschen', ['reason' => 'compromised']), 'Wiederherstellungsdatei');
        self::assertSame(422, $this->opA->page->status);
        $file = ['recovery' => ['name' => 'r.json', 'type' => 'application/json', 'content' => $recovery]];
        $this->ok($this->opA->submit('Schlüssel tauschen', ['reason' => 'compromised'], $file), 'Der alte Schlüssel ist widerrufen');
        $this->w->run();
        self::assertCount(2, $this->b->discovery()->get($this->na->id)->keys->entries);
        $this->opA->get('verwaltung/schluessel');
        $this->ok($this->opA->submit('Ersetzen', ['sure' => '1'], $file), 'Der Stammschlüssel ist ersetzt');
        $this->w->run();
        self::assertCount(3, $this->b->discovery()->get($this->na->id)->keys->entries);

        // Post läuft mit dem neuen Schlüssel weiter.
        $anna->get('post/neu');
        $this->send($anna, 'Absenden', ['to' => 'staat@sorben.example', 'subject' => 'Vor dem Umzug', 'text' => 'Hallo']);
        $this->w->run();

        // Umzug: sichern, auf einem neuen Server unter anderer Adresse einspielen.
        $this->opA->get('verwaltung/sicherung');
        $this->ok($this->opA->submit('Sicherung laden', ['password' => 'kurz', 'repeat' => 'kurz']), 'mindestens 10 Zeichen');
        $this->opA->submit('Sicherung laden', ['password' => 'ein langes Kennwort', 'repeat' => 'ein langes Kennwort']);
        $backup = $this->opA->response->body;
        self::assertStringNotContainsString('Anna', $backup);
        $fresh = $this->w->node('neu.example');
        $temporary = $this->w->state('', 'Start', $fresh);
        $operator = $this->browser($fresh, $temporary, 'betreiber', true);
        $operator->get('verwaltung/sicherung');
        $this->ok($operator->submit('Einspielen', ['password' => 'falsches Kennwort', 'sure' => '1'], ['file' => ['name' => 's.mu', 'type' => '', 'content' => $backup]]), 'Kennwort');
        try {
            $operator->submit('Einspielen', ['password' => 'ein langes Kennwort', 'sure' => '1'], ['file' => ['name' => 's.mu', 'type' => '', 'content' => $backup]]);
        } catch (\MuLink\Support\UserError) {
            // Der vorläufige Staat ist weg, der Browser zeigte noch auf ihn.
        }
        $moved = $fresh->states()->get($this->na->id);
        self::assertSame('neu.example', $moved->address);
        $this->opA->get('verwaltung/umzug');
        $this->ok($this->opA->submit('Speichern', ['status' => 'moved', 'successor' => 'https://neu.example']), 'Deine Partner bekommen Bescheid');
        $visitor = new Browser($this->a, $this->a->states()->get($this->na->id), new TestSession(null));
        $this->ok($visitor->get('nachrichten'), 'Navaria ist umgezogen', 'Zur neuen Adresse');
        self::assertStringContainsString('href="https://neu.example"', $visitor->html);
        $this->w->run();
        self::assertSame('neu.example', $this->b->discovery()->get($this->na->id)->address);
        self::assertSame('active', $this->b->discovery()->get($this->na->id)->status);
        $this->w->network->down['navaria.example'] = true;
        self::assertSame('Anna Alt', $this->b->entities()->resolve('anna.alt@neu.example')->name);
        $anna = $this->browser($fresh, $moved, 'anna');
        $this->ok($anna->get('post', ['ordner' => 'sent']), 'Vor dem Umzug');
        $boris = $this->browser($this->b, $this->sb, 'boris');
        $this->figure($boris, 'Boris Bock');
        $boris->get('post/neu');
        $this->send($boris, 'Absenden', ['to' => 'anna.alt@neu.example', 'subject' => 'Nach dem Umzug', 'text' => 'Willkommen']);
        $this->w->run();
        $this->ok($anna->get('post'), 'Nach dem Umzug');

        // Ein Dritter kennt nur die alte Adresse und landet beim neuen Server.
        $this->w->network->down = [];
        $third = $this->w->node('delmara.example');
        $this->w->state('', 'Delmara', $third);
        self::assertSame('neu.example', $third->discovery()->find('navaria.example')->address);
    }

    public function testAppsAndAutomation(): void
    {
        $this->connect();
        $anna = $this->browser($this->a, $this->na, 'anna');
        $this->figure($anna, 'Anna Alt');
        $this->opB->get('behoerden/neu');
        $this->opB->submit('Anlegen', ['name' => 'Visaamt']);
        $office = $this->opB->page->context->param('id');

        $this->opB->get('automatik');
        $this->opB->follow('#^automatik/neu/visa.application#');
        $this->opB->submit('Weiter', ['schritt' => 'submitted|grant']);
        $this->ok($this->opB->submit('Speichern', ['party' => $office, 'validFrom' => '0', 'validUntil' => '90', 'states' => [$this->na->id]]), 'Die Regel ist gespeichert');
        $anna->get('vorgaenge/neu/visa.application', ['an' => 'visaamt@sorben.example']);
        $this->send($anna, 'Absenden', ['purpose' => 'Urlaub', 'arrival' => '2027-01-10']);
        $case = $anna->page->context->param('id');
        $this->w->run();
        $this->ok($anna->get('vorgaenge/' . $case), 'Erteilt');
        self::assertSame([], \array_filter(\array_column($this->b->automations()->list($this->sb), 'last_error')));

        // Eine Anwendung für die eigene Figur
        $anna->get('anwendungen/neu');
        $this->ok($anna->submit('Anschließen', ['name' => 'Annas Bot', 'topics' => ['mail.received'], 'scopes' => ['mail.send']]), 'Kopiere die Schlüssel jetzt');
        \preg_match('/mulink_[\w-]{20,}/', $anna->html, $token);
        $anna->get($anna->path);
        self::assertStringNotContainsString($token[0], $anna->html);
        $api = fn (string $method, string $path, string $body = ''): \MuLink\Http\Response => $this->a->endpoint()->handle($this->na, 'api', new \MuLink\Http\Request($method, '/', ['path' => $path], body: $body, headers: ['authorization' => 'Bearer ' . $token[0], 'content-type' => 'application/json']));
        self::assertSame('Annas Bot', $api('GET', 'me')->decode()['app']['name']);
        $sent = $api('POST', 'mail', '{"to":["staat@sorben.example"],"subject":"Vom Bot","text":"Hallo"}');
        self::assertSame(201, $sent->status, $sent->body);
        $anna->submit('Neuen Zugangsschlüssel erzeugen');
        self::assertSame(401, $api('GET', 'me')->status);
        $anna->get($anna->path);
        $this->ok($anna->submit('Anwendung entfernen'), 'Die Anwendung ist entfernt');
        $anna->crawl('Anna');
        $this->opB->crawl('Betreiber B');
    }

    public function testGuestLogin(): void
    {
        $this->connect();
        $anna = $this->browser($this->a, $this->na, 'anna');
        $id = $this->figure($anna, 'Anna Alt');
        $this->figure($anna, 'Geheime Zweitfigur');
        $guest = $this->browser($this->b, $this->sb, null);
        $guest->get('gast');
        $guest->submit('Weiter zum Heimatstaat', ['address' => 'anna.alt@navaria.example']);
        $location = $guest->response->headers['Location'];
        self::assertStringStartsWith('https://navaria.example/navaria/', $location);
        \parse_str((string)\parse_url($location, \PHP_URL_QUERY), $query);
        $anna->get('anmeldung/freigabe', $query);
        if ($anna->page === null) {
            \parse_str((string)\parse_url($anna->response->headers['Location'], \PHP_URL_QUERY), $query);
        }
        $this->ok($anna->html, 'Anna Alt');
        $anna->submit('Freigeben und anmelden', ['figure' => $id]);
        self::assertTrue($anna->page === null, $anna->html);
        \parse_str((string)\parse_url($anna->response->headers['Location'], \PHP_URL_QUERY), $query);
        self::assertArrayHasKey('code', $query);
        $this->ok($guest->get('gast/zurueck', $query), 'Anna Alt');
        self::assertStringNotContainsString('Zweitfigur', \json_encode($guest->session->get('guest:' . $this->sb->id)));
    }
}
