<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Services\Administration;
use MuLink\Storage\Connection;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\CountingConnection;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** „Verwaltung aufbauen“: Behörden, Ämter und Leistungen in einem Schritt. */
final class AdministrationTest extends TestCase
{
    private const PAGE = 'behoerden/aufbauen';

    private const MODULES = __DIR__ . '/../../modules';

    /** @return array{World, Node, State, Browser} */
    private function land(array $modules = []): array
    {
        $w = new World($modules === [] ? [] : [self::MODULES]);
        $a = $w->node('navaria.example');
        $na = $w->state('', 'Navaria', $a);
        foreach ($modules as $module) {
            $a->modules()->enable($na, $module);
        }

        return [$w, $a, $na, new Browser($a, $na, new TestSession('konto-leitung', gameMaster: true))];
    }

    /** @return array{int, int, int} Behörden, Ämter, Leistungen */
    private static function counts(Node $a, State $na): array
    {
        return [\count($a->entities()->listLocal($na, ['institution'])), \count(\array_merge(...\array_values($a->authority()->positionsByEntity($na)))), \count($a->offers()->list($na, false))];
    }

    private static function body(Node $a, State $na, string $name): Entity
    {
        foreach ($a->entities()->listLocal($na) as $entity) {
            if ($entity->name === $name) {
                return $entity;
            }
        }
        self::fail("„{$name}“ fehlt.");
    }

    public function testOnePersonSetsUpAWholeCountryInOneStep(): void
    {
        [, $a, $na, $browser] = $this->land();
        $browser->get('behoerden');
        self::assertStringContainsString('Hier gibt es noch keine Behörden.', $browser->html);
        $browser->follow('#^behoerden/aufbauen$#');
        foreach (['Klein', 'Mittel', 'Groß'] as $size) {
            self::assertStringContainsString($size, $browser->html);
        }
        $browser->follow('/groesse=mittel$/');
        self::assertStringContainsString('Außenministerium', $browser->html);
        $browser->submit('Anlegen');
        self::assertSame('Angelegt: 5 Behörden, 6 Ämter und 7 Leistungen.', $browser->page?->flash['text'] ?? '');
        self::assertSame([5, 6, 7], self::counts($a, $na));

        $foreign = self::body($a, $na, 'Außenministerium');
        self::assertTrue($foreign->actsForState);
        self::assertFalse(self::body($a, $na, 'Bürgeramt')->actsForState);
        self::assertContains('treaty.*', $a->authority()->positions($foreign->id)[0]['scopes']);
        $offers = \array_column($a->offers()->list($na), 'institution_name', 'type');
        self::assertSame(['Visastelle', 'Bürgeramt', 'Ordnungsamt'], [$offers['visa.application'], $offers['passport.application'], $offers['licence.application']]);

        $browser->get(self::PAGE);
        self::assertStringContainsString('6 Ämter sind noch frei.', $browser->html);
        $browser->get('behoerden');
        self::assertStringNotContainsString('Hier gibt es noch keine Behörden.', $browser->html);
    }

    /** Ein zweiter Klick, ein zweiter Lauf und eine andere Größe legen nichts doppelt an. */
    public function testRunningTwiceCreatesNothingTwice(): void
    {
        [, $a, $na, $browser] = $this->land();
        $browser->get(self::PAGE, ['groesse' => 'mittel']);
        $browser->submit('Anlegen');
        $before = self::counts($a, $na);
        // Der zweite Klick schickt noch einmal dasselbe Formular.
        $all = \array_column($a->administration()->plan($na, 'mittel'), 'key');
        $browser->post(self::PAGE, ['_form' => 'build', 'groesse' => 'mittel', 'pick' => $all]);
        self::assertStringContainsString('Neu angelegt wurde nichts.', $browser->page?->flash['text'] ?? '');
        self::assertSame($before, self::counts($a, $na));

        $browser->get(self::PAGE, ['groesse' => 'mittel']);
        self::assertStringNotContainsString('name="pick[]"', $browser->html);
        $browser->get(self::PAGE, ['groesse' => 'gross']);
        $browser->submit('Anlegen');
        $names = \array_count_values(\array_map(static fn (Entity $e): string => $e->name, $a->entities()->listLocal($na, ['institution'])));
        self::assertSame([1], \array_values(\array_unique($names)));
        self::assertArrayHasKey('Wirtschaftsministerium', $names);
        $types = \array_count_values(\array_column($a->offers()->list($na), 'type'));
        self::assertSame([1, 3], [$types['visa.application'], $types['licence.application']], 'Gewerbe und Verkehr bieten eigene Genehmigungen an.');
    }

    public function testRowsCanBeLeftOutAndRenamed(): void
    {
        [, $a, $na, $browser] = $this->land();
        $browser->get(self::PAGE, ['groesse' => 'mittel']);
        $browser->submit('Anlegen', [
            'pick' => ['aussen', 'aussen/aussenministerium', 'visastelle/visastelle'],
            'name' => ['aussen' => 'Auswärtiges Amt', 'aussen/aussenministerium' => 'Außenministerin'],
        ]);
        self::assertSame([1, 1, 0], self::counts($a, $na));
        self::assertStringContainsString('weil ihre Behörde nicht angekreuzt war', $browser->page?->flash['text'] ?? '');
        self::assertSame('Außenministerin', $a->authority()->positions(self::body($a, $na, 'Auswärtiges Amt')->id)[0]['title']);

        // Auch unter neuem Namen und nach einer weiteren Umbenennung bleibt es dieselbe Behörde.
        $body = self::body($a, $na, 'Auswärtiges Amt');
        $a->entities()->update($body, 'Amt für Äußeres', [], true);
        $browser->get(self::PAGE, ['groesse' => 'gross']);
        self::assertStringContainsString('Amt für Äußeres', $browser->html);
        $browser->submit('Anlegen');
        self::assertNotContains('Außenministerium', \array_map(static fn (Entity $e): string => $e->name, $a->entities()->listLocal($na)));
    }

    /** Was von Hand angelegt wurde, bleibt unverändert und wird nur ergänzt. */
    public function testExistingBodiesAreCompletedNotChanged(): void
    {
        [, $a, $na, $browser] = $this->land();
        $body = $a->entities()->create($na, 'institution', 'Bürgeramt', null, ['description' => 'Unser altes Amt.']);
        $a->authority()->createPosition($na, $body, 'Bürgermeisterin', $a->authority()->templates($na, 'institution')['buergeramt']['scopes']);
        $a->offers()->save($na, null, $body, 'visa.application', 'Einreise', '');
        $browser->get(self::PAGE, ['groesse' => 'mittel']);
        self::assertStringContainsString('Vorhanden', $browser->html);
        $browser->submit('Anlegen');
        $same = self::body($a, $na, 'Bürgeramt');
        self::assertSame([$body->id, 'Unser altes Amt.', false], [$same->id, $same->text('description'), $same->actsForState]);
        self::assertSame(['Bürgermeisterin'], \array_column($a->authority()->positions($body->id), 'title'), 'Ein Amt mit denselben Befugnissen genügt.');
        self::assertSame(['Einreise'], \array_column(\array_filter($a->offers()->list($na), static fn (array $o): bool => $o['type'] === 'visa.application'), 'title'));
    }

    /** Geschlossene Behörden kommen nicht zurück, abgeschaffte Ämter nur auf Wunsch. */
    public function testClosedAndRemovedRowsStayAway(): void
    {
        [, $a, $na, $browser] = $this->land();
        $browser->get(self::PAGE, ['groesse' => 'mittel']);
        $browser->submit('Anlegen');
        $a->entities()->setStatus(self::body($a, $na, 'Ordnungsamt'), 'retired');
        $visa = self::body($a, $na, 'Visastelle');
        $a->authority()->closePosition($na, $a->authority()->positions($visa->id)[0]['id'], Actor::system());
        $browser->get(self::PAGE, ['groesse' => 'mittel']);
        self::assertStringContainsString('Geschlossen', $browser->html);
        self::assertStringContainsString('Früher entfernt', $browser->html);
        self::assertStringNotContainsString(' checked', $browser->html);
        $browser->submit('Anlegen', ['pick' => ['ordnungsamt', 'ordnungsamt/genehmigungen', 'visastelle/visastelle']]);
        self::assertCount(1, $a->authority()->positions($visa->id));
        self::assertSame('retired', self::body($a, $na, 'Ordnungsamt')->status);
    }

    public function testModulesAddTheirOfficesOnlyWhileActive(): void
    {
        [, $a, $na, $browser] = $this->land(['flughafen', 'gesetzblatt', 'wisim', 'boerse']);
        $browser->get(self::PAGE, ['groesse' => 'gross']);
        $browser->submit('Anlegen');
        foreach (['Flughafen' => 'mulink.flughafen:flight.*', 'Parlament' => 'mulink.gesetzblatt:bill.*', 'Zentralbank' => 'bank.central', 'Finanzamt' => 'wisim.customs', 'Börse' => 'boerse.manage'] as $name => $scope) {
            self::assertContains($scope, $a->authority()->positions(self::body($a, $na, $name)->id)[0]['scopes'], $name);
        }
        self::assertContains('mulink.gesetzblatt:bill', \array_column($a->offers()->list($na), 'type'));
        $parliament = self::body($a, $na, 'Parlament');
        self::assertFalse($parliament->actsForState);
        $clara = World::figure($a, $na, 'Clara');
        $bill = $a->cases()->open($na, Actor::figure($clara), 'mulink.gesetzblatt:bill', $clara->id, ['parliament' => [$parliament->id]], ['name' => 'Flaggengesetz', 'text' => 'Die Flagge ist blau.']);
        self::assertSame('introduced', $bill->status, 'Das neue Parlament ist gleich zuständig.');

        [, $b, $nb, $other] = $this->land();
        $other->get(self::PAGE, ['groesse' => 'gross']);
        foreach (['Flughafen', 'Parlament', 'Zentralbank', 'Finanzamt', 'Börse'] as $name) {
            self::assertStringNotContainsString("value=\"{$name}\"", $other->html);
        }
        self::assertStringContainsString('Finanzministerium', $other->html);
    }

    /** Die Zentralbank, die beim Einrichten der Wirtschaft entsteht, bekommt ihr Amt und keine Doppelgängerin. */
    public function testTheCentralBankOfTheEconomyIsRecognised(): void
    {
        [, $a, $na, $browser] = $this->land(['wisim']);
        $bank = $a->entities()->create($na, 'institution', 'Zentralbank Navaria');
        foreach (['klein', 'mittel'] as $size) {
            $browser->get(self::PAGE, ['groesse' => $size]);
            $browser->submit('Anlegen');
        }
        self::assertSame(['Leitung der Zentralbank'], \array_column($a->authority()->positions($bank->id), 'title'));
        self::assertNotContains('Zentralbank', \array_map(static fn (Entity $e): string => $e->name, $a->entities()->listLocal($na)));
    }

    public function testSmallKeepsEverythingUnderOneRoof(): void
    {
        [, $a, $na, $browser] = $this->land(['flughafen', 'gesetzblatt', 'wisim']);
        $browser->get(self::PAGE, ['groesse' => 'klein']);
        $browser->submit('Anlegen');
        self::assertSame([1, 7, 8], self::counts($a, $na));
        self::assertTrue(self::body($a, $na, 'Staatskanzlei')->actsForState);
    }

    /** Wer von „Mittel“ auf „Groß“ wächst, bekommt kein Amt zweimal. */
    public function testGrowingAddsOnlyWhatIsMissing(): void
    {
        [, $a, $na, $browser] = $this->land(['flughafen', 'gesetzblatt', 'wisim', 'boerse']);
        foreach (['mittel', 'gross'] as $size) {
            $browser->get(self::PAGE, ['groesse' => $size]);
            $browser->submit('Anlegen');
        }
        $titles = \array_count_values(\array_column(\array_merge(...\array_values($a->authority()->positionsByEntity($na))), 'title'));
        self::assertSame([1], \array_values(\array_unique($titles)));
        self::assertSame(\array_sum($titles), \count(\array_filter($a->administration()->plan($na, 'gross'), static fn (array $r): bool => $r['kind'] === 'office')));
    }

    /** Die Übersicht der Behörden fragt nicht je Behörde nach. */
    public function testTheOverviewStaysFastInALargeCountry(): void
    {
        World::$wrap = static fn (Connection $db): Connection => new CountingConnection($db);
        try {
            [, , , $browser] = $this->land();
            $browser->get(self::PAGE, ['groesse' => 'gross']);
            $browser->submit('Anlegen');
            foreach (['behoerden' => 20, self::PAGE => 40] as $page => $most) {
                CountingConnection::$count = 0;
                $browser->get($page);
                self::assertLessThan($most, CountingConnection::$count, $page);
            }
        } finally {
            World::$wrap = null;
        }
    }

    public function testOneFigureTakesOverEverythingForNow(): void
    {
        [, $a, $na, $browser] = $this->land();
        $clara = World::figure($a, $na, 'Clara');
        $browser->get(self::PAGE, ['groesse' => 'mittel']);
        $browser->submit('Anlegen', ['holder' => $clara->address]);
        self::assertStringContainsString('Clara führt vorläufig 6 Ämter.', $browser->page?->flash['text'] ?? '');
        self::assertCount(6, $a->authority()->officesOf($clara->id));
        self::assertTrue($a->authority()->may(Actor::figure($clara), $na->entityId(), 'treaty.open'));
        self::assertCount(1, \array_filter($a->notifications()->list('konto-clara'), static fn (array $n): bool => $n['kind'] === 'office'), 'Eine Mitteilung für alle Ämter.');
        $browser->get(self::PAGE);
        self::assertStringContainsString('Kein Amt ist frei.', $browser->html);
        self::assertStringContainsString('Vorläufig besetzt', $browser->html);

        // Wer ein Amt richtig besetzt, löst die Figur dort ab.
        $milan = World::figure($a, $na, 'Milan');
        $visa = self::body($a, $na, 'Visastelle');
        $browser->get('behoerden/' . $visa->id);
        self::assertStringContainsString('vorläufig', $browser->html);
        $browser->submit('Besetzen', ['holder' => $milan->address]);
        self::assertSame(['Milan'], \array_column($a->authority()->positions($visa->id)[0]['holders'], 'name'));
        self::assertCount(5, $a->administration()->vacancies($na));
    }

    public function testFreeOfficesCanBeFilledLaterAndNobodyIsReplaced(): void
    {
        [, $a, $na, $browser] = $this->land();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($a, $na, 'Milan');
        World::office($a, $na, 'Archiv', 'Archivarin', $milan, ['register.manage']);
        $browser->get(self::PAGE, ['groesse' => 'klein']);
        $browser->submit('Anlegen');
        $browser->get(self::PAGE);
        $browser->submit('Alle vorläufig besetzen', ['holder' => $clara->address]);
        self::assertSame(['Archivarin'], \array_column($a->authority()->officesOf($milan->id), 'title'));
        self::assertCount(2, $a->authority()->officesOf($clara->id));
        $browser->post(self::PAGE, ['_form' => 'interim', 'holder' => $clara->address]);
        self::assertCount(2, $a->authority()->officesOf($clara->id));
        self::assertSame('Es war kein Amt mehr frei.', $browser->page?->flash['text'] ?? '');
    }

    /** Wer allein anfängt, übernimmt mit einem Klick selbst. Beim Anlegen bleibt das Feld leer. */
    public function testOwnFigureIsSuggestedForFreeOffices(): void
    {
        [, $a, $na, $browser] = $this->land();
        $vera = World::figure($a, $na, 'Vera', 'konto-leitung');
        $browser->get(self::PAGE, ['groesse' => 'mittel']);
        $browser->submit('Anlegen');
        self::assertSame([], $a->authority()->officesOf($vera->id));
        $browser->get(self::PAGE);
        $browser->submit('Alle vorläufig besetzen');
        self::assertCount(6, $a->authority()->officesOf($vera->id));
    }

    /** Ein Amt beim Staat reicht nur so weit, wie die eigenen Befugnisse reichen. */
    public function testNobodyGrantsMoreThanTheyHave(): void
    {
        [, $a, $na] = $this->land();
        $rolf = World::figure($a, $na, 'Rolf');
        $position = $a->authority()->createPosition($na, $a->entities()->local($na->entityId()), 'Personalchef', ['office.manage', 'events.publish', 'mail.send']);
        $a->authority()->appoint($na, $position, $rolf, Actor::system());
        $browser = new Browser($a, $na, new TestSession('konto-rolf'));
        $browser->get(self::PAGE, ['groesse' => 'mittel']);
        self::assertStringContainsString('Dafür fehlt dir die Befugnis.', $browser->html);
        self::assertStringNotContainsString('value="aussen/aussenministerium"', $browser->html);
        self::assertStringContainsString('value="kanzlei/pressestelle"', $browser->html);
        $browser->submit('Anlegen', ['pick' => ['kanzlei', 'kanzlei/pressestelle']]);
        $body = self::body($a, $na, 'Staatskanzlei');
        self::assertSame(['Leitung der Pressestelle'], \array_column($a->authority()->positions($body->id), 'title'));
        self::assertFalse($body->actsForState, 'Für den Staat handeln lässt nur, wer alle Befugnisse des Staates hat.');

        // Von Hand zusammengestellte Anfragen legen gar nichts an, auch nicht die erlaubten Zeilen davor.
        $before = self::counts($a, $na);
        foreach (['aussen/aussenministerium', 'visastelle:visa.application', 'kanzlei/leitung'] as $key) {
            $browser->post(self::PAGE, ['_form' => 'build', 'groesse' => 'mittel', 'pick' => ['aussen', 'visastelle', $key]]);
            self::assertContains($browser->page?->status, [403, 422], $key);
            self::assertSame($before, self::counts($a, $na), $key);
        }

        // Freie Ämter mit mehr Befugnissen bleiben frei.
        $a->authority()->createPosition($na, $body, 'Kanzlerin', ['*']);
        $browser->post(self::PAGE, ['_form' => 'interim', 'holder' => $rolf->address]);
        self::assertSame('Rolf führt vorläufig ein Amt. Ein Amt bleibt frei, weil es mehr Befugnisse hat als du.', $browser->page?->flash['text'] ?? '');
        self::assertFalse($a->authority()->may(Actor::figure($rolf), $body->id, 'treaty.sign'));
    }

    public function testOthersStayOutside(): void
    {
        [$w, $a, $na, $browser] = $this->land();
        World::figure($a, $na, 'Clara');
        foreach ([new TestSession('konto-clara'), new TestSession(null)] as $session) {
            $other = new Browser($a, $na, $session);
            $other->get(self::PAGE);
            self::assertNotSame(200, $other->page?->status);
            $other->post(self::PAGE, ['_form' => 'build', 'groesse' => 'klein', 'pick' => ['kanzlei']]);
        }
        self::assertSame([0, 0, 0], self::counts($a, $na));

        // Figuren anderer Staate auf demselben Server übernehmen kein Amt.
        $eb = $w->state('', 'Esterlin', $a);
        $fremd = World::figure($a, $eb, 'Fremd');
        $browser->get(self::PAGE, ['groesse' => 'klein']);
        $browser->submit('Anlegen', ['holder' => $fremd->id]);
        self::assertSame(422, $browser->page?->status);
        self::assertSame([0, 0, 0], self::counts($a, $na), 'Alles oder nichts.');
        self::assertStringContainsString('value="Staatskanzlei"', $browser->html, 'Die Eingaben bleiben stehen.');
    }

    public function testStrangeInputIsRefused(): void
    {
        [, $a, $na, $browser] = $this->land();
        $browser->get(self::PAGE, ['groesse' => 'riesig']);
        self::assertStringContainsString('Wie groß soll die Verwaltung sein?', $browser->html);
        $wrong = [
            ['groesse' => 'riesig', 'pick' => ['kanzlei']], ['groesse' => 'klein'], ['groesse' => 'klein', 'pick' => 'kanzlei'], ['groesse' => 'klein', 'pick' => ['gibt-es-nicht', ['kanzlei']]], ['groesse' => 'klein', 'pick' => ['kanzlei/leitung']],
            ['groesse' => 'klein', 'pick' => ['kanzlei'], 'name' => ['kanzlei' => \str_repeat('x', 121)]],
            ['groesse' => 'mittel', 'pick' => ['kanzlei', 'aussen'], 'name' => ['kanzlei' => 'Amt', 'aussen' => 'amt ']],
        ];
        foreach ($wrong as $post) {
            $browser->post(self::PAGE, ['_form' => 'build'] + $post);
            self::assertContains($browser->page?->status, [404, 422], (string)\json_encode($post));
            self::assertSame([0, 0, 0], self::counts($a, $na));
        }
        $browser->post(self::PAGE, ['_form' => 'build', 'groesse' => 'klein', 'pick' => ['kanzlei'], 'name' => 'x']);
        self::assertSame('Staatskanzlei', self::body($a, $na, 'Staatskanzlei')->name);
        $browser->post(self::PAGE, ['_form' => 'build', 'groesse' => 'mittel', 'pick' => ['aussen'], 'name' => ['aussen' => '<b>Amt</b>']]);
        $browser->get(self::PAGE);
        self::assertStringNotContainsString('<b>Amt</b>', $browser->get('behoerden'));
    }

    /** Jede Vorlage passt zu den Vorgangsarten und Befugnissen, die es wirklich gibt. */
    public function testTemplatesOnlyNameWhatExists(): void
    {
        [, $a, $na] = $this->land(['flughafen', 'gesetzblatt', 'wisim', 'boerse']);
        $file = \json_decode((string)\file_get_contents(__DIR__ . '/../resources/administration/templates.json'), true);
        $scopes = $a->authority()->scopes($na);
        $templates = $a->authority()->templates($na, 'institution');
        foreach ($file['sizes'] as $size => $template) {
            $keys = [];
            foreach ($template['bodies'] as $body) {
                foreach ($body['offices'] as $office) {
                    self::assertTrue(!isset($office['template']) || isset($templates[$office['template']]), "{$size}: " . ($office['template'] ?? ''));
                    self::assertSame([], \array_diff($office['scopes'] ?? [], \array_keys($scopes)), "{$size}: {$body['name']}");
                }
                foreach ($body['services'] ?? [] as $service) {
                    self::assertSame('administration', $a->definitions()->get($service['type'] ?? $service)->category());
                }
            }
            foreach ($a->administration()->plan($na, $size) as $row) {
                $keys[] = $row['key'];
                self::assertNotSame('', $row['text'], $row['key']);
            }
            self::assertSame($keys, \array_values(\array_unique($keys)));
        }
        self::assertSame('Vorläufig', Administration::INTERIM);
    }
}
