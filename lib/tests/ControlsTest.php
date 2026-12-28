<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Seltene Handgriffe: Jeder Knopf der Verwaltung, der Post und der Figuren tut, was darauf steht. */
final class ControlsTest extends TestCase
{
    private const PIXEL = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private World $w;

    private Node $a;

    private Node $b;

    private State $na;

    private State $sb;

    private Browser $opA;

    private Browser $opB;

    protected function setUp(): void
    {
        $this->w = new World();
        $this->a = $this->w->node('navaria.example');
        $this->b = $this->w->node('sorben.example');
        $this->na = $this->w->state('', 'Navaria', $this->a);
        $this->sb = $this->w->state('', 'Sorben', $this->b);
        $this->opA = new Browser($this->a, $this->na, new TestSession('betreiber', true, true));
        $this->opB = new Browser($this->b, $this->sb, new TestSession('betreiber', true, true));
    }

    private function player(Node $node, State $state, string $name): Browser
    {
        World::figure($node, $state, $name);

        return new Browser($node, $state, new TestSession('konto-' . \strtolower($name)));
    }

    /** Verlangt eine Seite ohne Beanstandung, auf der die Texte stehen. */
    private function shows(Browser $browser, string ...$texts): void
    {
        $text = self::text($browser);
        self::assertSame(200, $browser->page?->status, $text);
        foreach ($texts as $wanted) {
            self::assertStringContainsString($wanted, $text);
        }
    }

    private function hides(Browser $browser, string ...$texts): void
    {
        foreach ($texts as $unwanted) {
            self::assertStringNotContainsString($unwanted, self::text($browser));
        }
    }

    private function refuses(Browser $browser, int $status, string $text = ''): void
    {
        self::assertSame($status, $browser->page?->status, self::text($browser));
        self::assertStringContainsString($text, self::text($browser));
    }

    private static function text(Browser $browser): string
    {
        return \html_entity_decode(\trim((string)\preg_replace('/\s+/', ' ', \strip_tags(\str_replace('<', ' <', $browser->html)))));
    }

    /** @return array{name: string, type: string, content: string} */
    private static function picture(): array
    {
        return ['name' => 'bild.png', 'type' => 'image/png', 'content' => (string)\base64_decode(self::PIXEL)];
    }

    public function testPartnersCanBeEndedBlockedAndRestored(): void
    {
        $partnerA = 'verwaltung/partner/' . $this->sb->id;
        $partnerB = 'verwaltung/partner/' . $this->na->id;

        // Eine Anfrage lässt sich zurückziehen und ablehnen.
        $this->opA->get('verwaltung/partner');
        $this->opA->submit('Verbindung anfragen', ['address' => 'sorben.example']);
        $this->shows($this->opA, 'Die Anfrage ist unterwegs', 'Anfrage zurückziehen');
        $this->opA->submit('Anfrage zurückziehen', ['reason' => 'Versehen']);
        $this->shows($this->opA, 'Die Verbindung ist beendet');
        $this->w->run();
        $this->opB->get($partnerB);
        self::assertNotSame('invited', $this->b->peers()->find($this->sb, $this->na->id)['status'] ?? '');
        $this->opA->submit('Verbindung neu anfragen');
        $this->shows($this->opA, 'Die Anfrage ist unterwegs');
        $this->w->run();
        $this->opB->get($partnerB);
        $this->opB->submit('Ablehnen', ['note' => 'Wir kennen Sie noch nicht.']);
        $this->shows($this->opB, 'Die Anfrage ist abgelehnt');
        $this->w->run();
        $this->opA->get($partnerA);
        $this->shows($this->opA, 'Abgelehnt', 'Verbindung neu anfragen');
        $this->opA->submit('Verbindung neu anfragen');
        $this->w->run();
        $this->opB->get($partnerB);
        $this->opB->submit('Annehmen');
        $this->shows($this->opB, 'Die Verbindung steht');
        $this->w->run();
        self::assertTrue($this->a->peers()->isConnected($this->na, $this->sb->id));

        // Beenden erreicht auch die andere Seite, mit Begründung.
        $this->opB->get($partnerB);
        $this->opB->submit('Verbindung beenden', ['reason' => 'Wir schließen über den Winter.']);
        $this->w->run();
        self::assertFalse($this->a->peers()->isConnected($this->na, $this->sb->id));
        $this->opA->get('mitteilungen');
        $this->shows($this->opA, 'Wir schließen über den Winter.');

        // Gesperrte Staaten kommen nicht durch, bis die Sperre fällt.
        $this->opB->get($partnerB);
        $this->opB->submit('Sperren');
        $this->shows($this->opB, 'Der Staat ist gesperrt', 'Sperre aufheben');
        $this->opA->get($partnerA);
        $this->opA->submit('Verbindung neu anfragen');
        $this->w->run();
        self::assertSame('blocked', $this->b->peers()->find($this->sb, $this->na->id)['status']);
        $this->opB->get($partnerB);
        $this->opB->submit('Sperre aufheben');
        $this->shows($this->opB, 'Die Sperre ist aufgehoben');
        $this->opB->submit('Verbindung neu anfragen');
        $this->w->run();
        if ($this->a->peers()->find($this->na, $this->sb->id)['status'] === 'invited') {
            $this->opA->get($partnerA);
            $this->opA->submit('Annehmen');
            $this->w->run();
        }
        self::assertTrue($this->a->peers()->isConnected($this->na, $this->sb->id));
        self::assertTrue($this->b->peers()->isConnected($this->sb, $this->na->id));

        // Eine Warnung bleibt stehen, bis ein Mensch sie wegklickt.
        $this->a->peers()->alert($this->sb->id, 'Der Schlüssel hat sich unerwartet geändert.');
        $this->opA->get('verwaltung');
        $this->shows($this->opA, 'Warnung: Sorben', 'unerwartet geändert');
        $this->opA->get($partnerA);
        $this->opA->submit('Geklärt, Warnung entfernen');
        $this->shows($this->opA, 'Die Warnung ist entfernt');
        $this->hides($this->opA, 'unerwartet geändert');
        $this->opA->get('verwaltung/protokoll');
        $this->hides($this->opA, 'peer.');
    }

    public function testSubscriptionsRulesAndDelivery(): void
    {
        $this->w->connect($this->a, $this->na, $this->b, $this->sb);
        $partnerA = 'verwaltung/partner/' . $this->sb->id;
        $partnerB = 'verwaltung/partner/' . $this->na->id;
        $active = fn (): array => \array_column(\array_filter($this->b->events()->subscriptions($this->sb, 'in'), static fn (array $s): bool => $s['status'] === 'active'), 'topic');

        $this->opA->get($partnerA);
        $this->opA->submit('Abonnieren', ['topic' => 'state.*']);
        $this->shows($this->opA, 'Das Abo ist angefragt');
        $this->opA->get($partnerA);
        $this->opA->submit('Abonnieren', ['other' => 'example.org:sport.ergebnis']);
        $this->opA->submit('Abonnieren', ['other' => 'Kein Thema!']);
        $this->refuses($this->opA, 422, 'Das Thema ist ungültig');
        $this->w->run();
        self::assertContains('example.org:sport.ergebnis', $active());
        self::assertContains('state.*', $active());
        $topics = \array_column($this->a->events()->subscriptions($this->na, 'out'), 'topic');
        $this->opA->get($partnerA);
        $this->opA->submit('Abbestellen#' . (\array_search('example.org:sport.ergebnis', $topics, true) + 1));
        $this->shows($this->opA, 'Das Abo ist beendet');
        $this->w->run();
        self::assertNotContains('example.org:sport.ergebnis', $active());

        // Die andere Seite beendet ein Abo und lässt es später wieder zu.
        $topics = \array_column($this->b->events()->subscriptions($this->sb, 'in'), 'topic');
        $this->opB->get($partnerB);
        $this->opB->submit('Abo beenden#' . (\array_search('state.*', $topics, true) + 1));
        $this->shows($this->opB, 'bekommt das Thema nicht mehr');
        self::assertNotContains('state.*', $active());
        $this->opA->get($partnerA);
        $this->opA->submit('Abonnieren', ['topic' => 'state.*']);
        $this->w->run();
        self::assertNotContains('state.*', $active());
        $this->opA->get($partnerA);
        $this->shows($this->opA, 'Abgelehnt');
        $this->opB->get($partnerB);
        $this->opB->submit('Wieder erlauben');
        $this->shows($this->opB, 'darf das Thema wieder abonnieren');
        $this->opA->get($partnerA);
        $this->opA->submit('Abonnieren', ['topic' => 'state.*']);
        $this->w->run();
        self::assertContains('state.*', $active());

        // Regeln für einen Staat: verborgen im Profil, bestimmte Vorgänge gesperrt.
        self::assertSame([$this->na->id], \array_column($this->b->peers()->publicList($this->sb), 'id'));
        $this->opB->get($partnerB);
        $this->opB->submit('Speichern', ['hidden' => '1', 'blockedTypes' => ['visa.application']]);
        $this->shows($this->opB, 'Gespeichert');
        self::assertSame([], $this->b->peers()->publicList($this->sb));
        $clara = $this->player($this->a, $this->na, 'Clara');
        World::office($this->b, $this->sb, 'Visaamt', 'Leitung', World::figure($this->b, $this->sb, 'Milan'), ['*']);
        $clara->get('vorgaenge/neu/visa.application', ['an' => 'visaamt@sorben.example']);
        $clara->submit('Absenden', ['purpose' => 'Urlaub', 'arrival' => '2027-01-10']);
        $this->w->run();
        self::assertSame([], $this->b->cases()->list($this->sb, ['type' => 'visa.application']));
        $this->opB->get($partnerB);
        self::assertStringContainsString('checked', $this->opB->html);

        // Nachrichten warten, solange der Partner fehlt. Der Betreiber sieht sie und schickt sie neu.
        $this->a->entities()->resolve('milan@sorben.example');
        $this->w->network->down['sorben.example'] = true;
        $clara->get('post/neu');
        $clara->submit('Absenden', ['to' => 'milan@sorben.example', 'subject' => 'Wetter', 'text' => 'Regnet es?']);
        $this->shows($clara, 'unterwegs');
        $this->opA->get($partnerA);
        $this->opA->submit('Jetzt prüfen und abgleichen');
        self::assertNotSame(200, $this->opA->page?->status);
        $this->opA->get('verwaltung/zustellung', ['staat' => $this->sb->id]);
        $this->shows($this->opA, 'Nur Nachrichten dieses Staats: Sorben', 'Wartet');
        $this->opA->submit('Fällige Nachrichten jetzt versenden');
        $this->shows($this->opA, 'Zustellung');
        $this->opA->get('verwaltung/zustellung');
        $this->opA->follow('#^verwaltung/zustellung/\d+$#');
        $this->shows($this->opA, 'Gesendet an: Sorben', 'Inhalt für die Fehlersuche');
        $detail = $this->opA->path;
        $this->w->network->down = [];
        $this->opA->submit('Neu versenden');
        $this->shows($this->opA, 'Die Nachricht wird neu versendet');
        $this->opA->post($detail, []);
        $this->refuses($this->opA, 422, 'schon erledigt');
        $this->opA->get($partnerA);
        $this->opA->submit('Jetzt prüfen und abgleichen');
        $this->shows($this->opA, 'Der Staat ist erreichbar');
        $this->w->run();
        self::assertCount(1, $this->b->mailbox()->list([$this->b->entities()->byName($this->sb, 'milan')->id], 'inbox'));
        foreach (['gesendet', 'empfangen'] as $view) {
            $this->opA->get('verwaltung/zustellung', ['ansicht' => $view]);
            $this->shows($this->opA, 'Sorben');
        }
        $clara->get($detail);
        $this->refuses($clara, 403);
    }

    public function testCredentialsAreIssuedShownAndRevoked(): void
    {
        $this->w->connect($this->a, $this->na, $this->b, $this->sb);
        $clara = $this->player($this->a, $this->na, 'Clara');
        $milan = $this->player($this->b, $this->sb, 'Milan');
        $office = World::office($this->b, $this->sb, 'Wehramt', 'Leitung', $this->b->entities()->byName($this->sb, 'milan'), ['credential.issue']);
        $clara->get('nachweise/ausstellen');
        $this->refuses($clara, 403);

        $milan->get('nachweise/ausstellen');
        $milan->submit('Ausstellen', ['issuer' => $office->id, 'subject' => 'clara@navaria.example', 'title' => 'Ehrenkreuz', 'kind' => 'certificate', 'until' => '2020-01-01']);
        $this->refuses($milan, 422);
        $milan->submit('Ausstellen', ['until' => '2030-12-31', 'claims' => [['label' => 'Klasse', 'value' => 'Gold'], ['label' => '', 'value' => '']]]);
        $this->shows($milan, 'Der Nachweis ist ausgestellt', 'Ehrenkreuz', 'Clara');
        $this->w->run();

        $clara->get('nachweise');
        $clara->follow('#^nachweise/[0-9a-f-]{36}\?von=#');
        $this->shows($clara, 'Ehrenkreuz', 'Gold', 'Vorzeigen');
        $this->hides($clara, 'Nachweis widerrufen');
        $shown = $clara->path;
        \preg_match('#https://navaria\.example/navaria/seite/(nachweise/pruefen\?code=[^"&]+)#', \html_entity_decode($clara->html), $link);
        $guest = new Browser($this->a, $this->na, new TestSession(null));
        $guest->open($link[1]);
        $this->shows($guest, 'Echt und gültig', 'Ehrenkreuz', 'Wehramt');
        $foreign = new Browser($this->b, $this->sb, new TestSession(null));
        $foreign->get('nachweise/pruefen');
        $foreign->submit('Prüfen', ['code' => 'https://navaria.example/navaria/seite/' . $link[1]]);
        $this->shows($foreign, 'Echt und gültig');
        $nora = $this->player($this->a, $this->na, 'Nora');
        $nora->get($shown);
        $this->refuses($nora, 403);

        $milan->get('nachweise', ['ansicht' => 'ausgestellt']);
        $milan->follow('#^nachweise/[0-9a-f-]{36}$#');
        $milan->submit('Nachweis widerrufen', ['reason' => '']);
        $this->refuses($milan, 422, 'begründe');
        $milan->submit('Nachweis widerrufen', ['reason' => 'Falsche Person']);
        $this->shows($milan, 'Der Nachweis ist widerrufen', 'Begründung: Falsche Person');
        $clara->post($shown, ['reason' => 'x']);
        $this->refuses($clara, 403);
        $this->w->run();
        $clara->get($shown);
        $this->shows($clara, 'Widerrufen', 'Falsche Person');
        $guest->open($link[1]);
        $this->shows($guest, 'Echt, aber nicht gültig: Widerrufen');
    }

    public function testFiguresProxiesAndAccounts(): void
    {
        $clara = $this->player($this->a, $this->na, 'Clara');
        $nora = $this->player($this->a, $this->na, 'Nora');
        $id = $this->a->entities()->byName($this->na, 'clara')->id;
        $other = $this->a->entities()->byName($this->na, 'nora')->id;
        $clara->get('figuren/' . $id);
        $clara->submit('Speichern', ['title' => 'Kapitänin', 'website' => 'https://clara.example', 'description' => 'Zur See.'], ['image' => ['name' => 'x.svg', 'type' => 'image/png', 'content' => '<svg xmlns="http://www.w3.org/2000/svg"/>']]);
        $this->refuses($clara, 422, 'PNG, JPEG oder WebP');
        $clara->submit('Speichern', [], ['image' => self::picture()]);
        $this->shows($clara, 'Gespeichert', 'Bild entfernen');
        $figure = $this->a->entities()->local($id);
        self::assertSame(['Kapitänin', 'data:image/png;base64,' . self::PIXEL], [$figure->text('title'), $figure->text('image')]);
        $clara->submit('Speichern', ['remove_image' => '1']);
        self::assertSame('', $this->a->entities()->local($id)->text('image'));

        // Eine Vollmacht wirkt sofort und endet sofort.
        $nora->get('post', ['als' => $id]);
        $clara->submit('Erteilen', ['holder' => 'nora', 'title' => 'Postvollmacht', 'scopes' => ['mail.send'], 'until' => \gmdate('Y-m-d', $this->w->clock->now() + 5 * 86400)]);
        $this->shows($clara, 'Nora darf jetzt für Clara handeln', 'Postvollmacht');
        $nora->get('post/neu');
        $nora->submit('Absenden', ['from' => $id, 'to' => 'nora', 'subject' => 'Im Auftrag', 'text' => 'Gruß']);
        $this->shows($nora, 'Clara', 'Nora');
        $nora->get('figuren/' . $other);
        $this->shows($nora, 'Postvollmacht');
        $clara->get('figuren/' . $id);
        $clara->submit('Entziehen');
        $this->shows($clara, 'Die Vollmacht ist entzogen', 'Niemand außer dir');
        $nora->get('post/neu');
        self::assertStringNotContainsString($id, $nora->html);
        $clara->submit('Erteilen', ['holder' => 'nora', 'title' => 'Zweite Vollmacht', 'scopes' => ['mail.send']]);
        $nora->get('figuren/' . $other);
        $nora->submit('Niederlegen');
        $this->shows($nora, '„Zweite Vollmacht“ ist beendet', 'Noch keine Ämter');

        // Ruhende Figuren handeln nicht.
        $clara->get('figuren/' . $id);
        $clara->submit('Figur ruhen lassen');
        $this->shows($clara, 'Die Figur ruht jetzt');
        $clara->get('');
        $this->shows($clara, 'keine');
        $clara->get('figuren/' . $id);
        $clara->submit('Wieder aktivieren');
        $this->shows($clara, 'Die Figur ist wieder aktiv');

        // Die Spielleitung ordnet Konten zu. Andere können das nicht.
        $this->opA->get('figuren/alle', ['suche' => 'clar']);
        $this->shows($this->opA, 'Clara');
        $this->hides($this->opA, 'Nora');
        $this->opA->get('figuren/' . $id);
        $this->opA->submit('Konto hinzufügen', ['account' => 'nora']);
        $this->shows($this->opA, 'Gespeichert');
        self::assertTrue($this->a->entities()->isController($id, 'konto-nora'));
        $clara->post('figuren/' . $id, ['_form' => 'account-remove', 'account' => 'konto-nora']);
        $this->refuses($clara, 403);
        $this->opA->post('figuren/' . $id, ['_form' => 'account-remove', 'account' => 'konto-nora']);
        self::assertFalse($this->a->entities()->isController($id, 'konto-nora'));
        $nora->get('figuren/' . $id);
        $this->refuses($nora, 403);
        $nora->post('figuren/' . $id, ['_form' => 'retire']);
        $this->refuses($nora, 403);
        self::assertSame('active', $this->a->entities()->local($id)->status);
    }

    public function testOfficesServicesAndRegisters(): void
    {
        $clara = $this->player($this->a, $this->na, 'Clara');
        $this->player($this->a, $this->na, 'Nora');
        $office = $this->a->entities()->create($this->na, 'institution', 'Meldeamt');
        $route = 'behoerden/' . $office->id;
        $this->opA->get($route . '/aemter/neu');
        $this->opA->submit('Amt schaffen', ['title' => 'Schalter', 'scopes' => ['mail.send']]);
        $this->opA->submit('Besetzen', ['holder' => 'clara']);
        $this->opA->submit('Besetzen', ['holder' => 'nora', 'replace' => '0']);
        $this->shows($this->opA, 'Clara', 'Nora');
        $claraId = $this->a->entities()->byName($this->na, 'clara');
        $may = fn (string $scope): bool => $this->a->authority()->may(\MuLink\Identity\Actor::figure($claraId), $office->id, $scope);
        self::assertTrue($may('mail.send'));

        // Ein Amt ändern, jemanden entlassen, das Amt abschaffen.
        $this->opA->follow('#/aemter/#');
        $this->opA->open($route);
        \preg_match('#aemter/([0-9a-f-]{36})#', $this->opA->html, $position);
        $this->opA->get("{$route}/aemter/{$position[1]}");
        $this->opA->submit('Speichern', ['title' => 'Schalterdienst', 'scopes' => []]);
        $this->refuses($this->opA, 422, 'mindestens eine Befugnis');
        $this->opA->submit('Speichern', ['title' => 'Schalterdienst', 'scopes' => ['credential.issue']]);
        $this->shows($this->opA, 'Neue Befugnisse gelten sofort', 'Schalterdienst');
        self::assertSame([false, true], [$may('mail.send'), $may('credential.issue')]);
        $this->opA->submit('Entlassen#1');
        $this->shows($this->opA, 'Beendet. Die Befugnisse sind sofort erloschen');
        $this->opA->submit('Vollmacht erteilen', ['holder' => 'clara', 'title' => 'Aushilfe', 'scopes' => ['mail.send'], 'note' => 'Bis zur Rückkehr']);
        $this->shows($this->opA, 'Clara ist bevollmächtigt', 'Aushilfe');
        self::assertTrue($may('mail.send'));
        $this->opA->submit('Entziehen');
        self::assertFalse($may('mail.send'));
        $this->opA->get("{$route}/aemter/{$position[1]}");
        $this->opA->submit('Amt abschaffen');
        $this->shows($this->opA, 'Das Amt ist abgeschafft', 'Noch keine Ämter');
        self::assertFalse($may('credential.issue'));
        $clara->get($route);
        $this->hides($clara, 'Amt schaffen', 'Schließen');
        $clara->post($route, ['_form' => 'close']);
        $this->refuses($clara, 403);

        // Leistung ändern und entfernen
        $this->opA->get('leistungen/bearbeiten');
        $this->opA->submit('Speichern', ['type' => 'identity.application', 'institution' => $office->id, 'title' => 'Ausweis für alle', 'active' => '1']);
        $this->shows($this->opA, 'Ausweis für alle');
        $clara->get('leistungen');
        $this->shows($clara, 'Ausweis für alle');
        $this->opA->follow('#^leistungen/bearbeiten\?id=#');
        $this->opA->submit('Speichern', ['title' => 'Personalausweis', 'active' => '']);
        $clara->get('leistungen');
        $this->hides($clara, 'Personalausweis');
        $this->opA->follow('#^leistungen/bearbeiten\?id=#');
        $this->opA->submit('Entfernen');
        $this->shows($this->opA, 'Die Leistung ist entfernt');

        // Angaben, Schließen, Wiedereröffnen
        $this->opA->get($route);
        $this->opA->submit('Speichern#' . (\str_contains($this->opA->html, 'Darf für den Staat handeln') ? 2 : 1), ['name' => 'Bürgeramt', 'website' => 'https://amt.example'], ['image' => self::picture()]);
        $this->shows($this->opA, 'Gespeichert', 'Bürgeramt');
        $this->opA->submit('Schließen');
        $this->shows($this->opA, 'Geschlossen');
        self::assertSame('retired', $this->a->entities()->local($office->id)->status);
        $this->opA->submit('Wieder eröffnen');
        $this->shows($this->opA, 'Wieder eröffnet');

        // Register ändern, Eintrag ändern und löschen
        $this->opA->get('register/neu');
        $this->opA->submit('Anlegen', ['title' => 'Fahrzeuge', 'public' => '']);
        $register = $this->opA->page->context->param('id');
        $this->opA->get("register/{$register}/eintrag");
        $this->opA->submit('Speichern', ['title' => 'Kutsche', 'number' => 'K 1', 'effective' => '2026-12-01', 'body' => 'Zwei Pferde']);
        $this->shows($this->opA, 'Gespeichert', 'Kutsche', 'Zwei Pferde', '01.12.2026');
        $item = $this->opA->path;
        $guest = new Browser($this->a, $this->na, new TestSession(null));
        $guest->get($item);
        $this->refuses($guest, 404);
        $clara->get($item);
        $this->hides($clara, 'Eintrag löschen');
        $clara->post($item, []);
        self::assertNotNull($this->a->registers()->item(\basename($item)));
        $this->opA->get($item);
        $this->opA->follow('#/eintrag\?id=#');
        $this->opA->submit('Speichern', ['status' => 'ended']);
        $this->shows($this->opA, 'Gespeichert', 'Kutsche');
        $this->opA->get("register/{$register}/bearbeiten");
        $this->opA->submit('Speichern', ['title' => 'Fuhrpark', 'description' => 'Alles mit Rädern', 'public' => '1']);
        $this->shows($this->opA, 'Fuhrpark', 'Kutsche');
        self::assertSame('Alles mit Rädern', $this->opA->page->intro);
        $api = fn (string $name, array $query = []): Response => $this->a->endpoint()->handle($this->na, $name, new Request('GET', '/', $query));
        $list = $api('registers')->decode()['registers'];
        self::assertSame(['Fuhrpark', 1], [$list[0]['title'], $list[0]['items']]);
        $items = $api('registers', ['register' => $list[0]['id']])->decode()['items'];
        self::assertSame(['K 1', 'Kutsche', 'ended', '2026-12-01T00:00:00Z'], [$items[0]['number'], $items[0]['title'], $items[0]['status'], $items[0]['effectiveAt']]);
        self::assertSame(404, $api('registers', ['register' => 'gibt-es-nicht'])->status);
        $this->opA->get($item);
        $this->opA->submit('Eintrag löschen');
        $this->shows($this->opA, 'Der Eintrag ist gelöscht', 'Keine Einträge');
    }

    public function testMailFoldersForwardingAndEvents(): void
    {
        $this->w->connect($this->a, $this->na, $this->b, $this->sb);
        $clara = $this->player($this->a, $this->na, 'Clara');
        $nora = $this->player($this->a, $this->na, 'Nora');
        $milan = $this->player($this->b, $this->sb, 'Milan');
        $milan->get('post/neu');
        $milan->submit('Absenden', ['to' => 'clara@navaria.example', 'subject' => 'Bericht', 'text' => 'Siehe Anhang.'], ['files' => ['name' => 'bericht.txt', 'type' => 'text/plain', 'content' => 'Alles ruhig']]);
        $this->w->run();
        $clara->get('post');
        $clara->follow('#^post/\d+$#');
        $mail = $clara->path;
        $clara->submit('Ablegen');
        $this->shows($clara, 'Verschoben nach');
        $clara->get('post', ['ordner' => 'archive']);
        $this->shows($clara, 'Bericht');
        $clara->get($mail);
        $clara->submit('In den Papierkorb');
        $clara->get($mail);
        $clara->submit('Wiederherstellen');
        $clara->get('post');
        $this->shows($clara, 'Bericht');
        $clara->post($mail, ['folder' => 'nirgends']);
        self::assertSame(422, $clara->page?->status, $clara->html);

        // Weiterleiten nimmt den Anhang mit, ohne ihn neu hochzuladen.
        $clara->get($mail);
        $clara->follow('#^post/neu\?weiter=#');
        $this->shows($clara, 'Weiterleiten', 'bericht.txt');
        $clara->submit('Absenden', ['to' => 'nora']);
        $this->shows($clara, 'WG: Bericht', 'bericht.txt');
        $nora->get('post');
        $nora->follow('#^post/\d+$#');
        $nora->follow('#/datei/#');
        self::assertSame('Alles ruhig', $nora->response?->body);
        $clara->get($mail . '/beleg');
        self::assertNotSame([], Codec::object((string)$clara->response?->body));
        $clara->get($mail);
        $clara->submit('In den Papierkorb');
        $clara->get($mail);
        $clara->submit('Endgültig löschen');
        $this->shows($clara, 'Die Post ist gelöscht');
        $clara->get($mail);
        $this->refuses($clara, 404);

        // Termin mit Zeiten, Rückzug auf beiden Seiten
        $office = World::office($this->a, $this->na, 'Festamt', 'Leitung', $this->a->entities()->byName($this->na, 'clara'), ['events.publish']);
        $clara->get('nachrichten/neu');
        $clara->submit('Veröffentlichen', ['source' => $office->id, 'topic' => 'news.event', 'title' => 'Sommerfest']);
        $this->refuses($clara, 422, 'Beginn');
        $clara->submit('Veröffentlichen', ['start' => '2027-07-10T18:00', 'end' => '2027-07-10T23:00', 'place' => 'Marktplatz']);
        $this->shows($clara, 'Sommerfest', 'Marktplatz', '10.07.2027, 18:00');
        $event = $clara->path;
        $this->w->run();
        $milan->get('nachrichten', ['ansicht' => 'international', 'thema' => 'news.event', 'staat' => $this->na->id]);
        $milan->follow('#^nachrichten/\d+$#');
        $this->shows($milan, 'Sommerfest', 'Marktplatz');
        $this->hides($milan, 'Beitrag zurückziehen');
        $copy = $milan->path;
        $nora->post($event, []);
        $this->refuses($nora, 403);
        $clara->get($event);
        $clara->submit('Beitrag zurückziehen');
        $this->shows($clara, 'zurückgezogen');
        $this->w->run();
        $milan->get($copy);
        $this->shows($milan, 'Der Herausgeber hat diesen Beitrag zurückgezogen');
        $milan->get('nachrichten', ['thema' => 'news.event']);
        $this->hides($milan, 'Marktplatz');
    }

    public function testStateProfileSettingsAndFurtherStates(): void
    {
        $this->w->connect($this->a, $this->na, $this->b, $this->sb);
        $this->opA->get('verwaltung');
        $this->opA->submit('Erreichbarkeit von außen prüfen');
        $this->shows($this->opA, 'Alles in Ordnung');
        $this->opA->get('verwaltung/staat');
        $this->opA->submit('Speichern', ['website' => 'javascript:alert(1)']);
        $this->refuses($this->opA, 422, 'https://');
        $this->opA->submit('Speichern', ['website' => 'https://navaria.example/', 'motto' => 'Mit Bedacht', 'color' => '#AA3300'], ['flag' => self::picture()]);
        $this->shows($this->opA, 'Deine Partner bekommen das neue Profil', 'Flagge entfernen');
        $this->w->run();
        $known = $this->b->discovery()->get($this->na->id);
        self::assertSame(['https://navaria.example/', '#aa3300'], [$known->text('website'), $known->text('color')]);
        $guest = new Browser($this->a, $this->na, new TestSession(null));
        $guest->get('');
        self::assertSame('Mit Bedacht', $guest->page?->intro);
        $this->opA->submit('Speichern', ['flag_remove' => '1']);
        self::assertSame('', $this->a->states()->get($this->na->id)->text('flag'));

        $this->opA->get('verwaltung/einstellungen');
        $this->opA->submit('Speichern', ['auto_accept' => '1', 'share_peers' => '', 'timezone' => 'Europe/Lisbon']);
        $this->shows($this->opA, 'Gespeichert');
        $this->opA->get('verwaltung/staaten');
        $this->opA->submit('Anlegen', ['name' => 'Inselstaat', 'handle' => 'Insel!']);
        $this->refuses($this->opA, 422);
        $this->opA->submit('Anlegen', ['name' => 'Inselstaat', 'handle' => 'insel']);
        $this->shows($this->opA, 'Inselstaat ist angelegt', 'navaria.example/insel');

        // Mit der Einstellung nimmt der Staat Anfragen von selbst an.
        $third = $this->w->node('delmara.example');
        $delmara = $this->w->state('', 'Delmara', $third);
        $third->peers()->request($delmara, 'https://navaria.example/nachrichten/5?ansicht=alle');
        $this->w->run();
        self::assertTrue($third->peers()->isConnected($delmara, $this->na->id));
        $insel = $third->peers()->request($delmara, 'https://navaria.example/insel/register');
        self::assertSame('Inselstaat', $third->discovery()->get($insel)->name);

        // Ankündigung des Endes, zurück in Betrieb
        $this->opA->get('verwaltung/umzug');
        $this->opA->submit('Speichern', ['status' => 'moved', 'successor' => '']);
        $this->refuses($this->opA, 422, 'neue Adresse');
        $this->opA->submit('Speichern', ['status' => 'closing']);
        $this->shows($this->opA, 'Deine Partner bekommen Bescheid');
        $this->w->run();
        self::assertSame('closing', $this->b->discovery()->get($this->na->id)->status);
        $this->opA->submit('Speichern', ['status' => 'active']);
        $this->w->run();
        self::assertSame('active', $this->b->discovery()->get($this->na->id)->status);
    }

    public function testModulesRulesAndApps(): void
    {
        $this->w->connect($this->a, $this->na, $this->b, $this->sb);
        $clara = $this->player($this->a, $this->na, 'Clara');
        $office = $this->a->entities()->create($this->na, 'institution', 'Meldeamt');

        // Eine Regel mit Bedingung anlegen, ändern, abschalten, löschen
        $this->opA->get('automatik/neu/identity.application');
        $steps = $this->opA->html;
        self::assertStringContainsString('submitted|', $steps);
        $this->opA->submit('Weiter', ['schritt' => 'submitted|refuse']);
        $this->opA->submit('Speichern', ['party' => $office->id, 'reason' => '']);
        $this->refuses($this->opA, 422);
        $this->opA->submit('Speichern', ['title' => 'Alles ablehnen', 'reason' => 'Amt geschlossen']);
        $this->shows($this->opA, 'Die Regel ist gespeichert', 'Alles ablehnen', 'Noch nie');
        $this->opA->follow('#^automatik/[0-9a-f-]{36}$#');
        $rule = $this->opA->path;
        $clara->get($rule);
        $this->refuses($clara, 403);
        $clara->post('automatik', ['id' => \basename($rule)]);
        $this->refuses($clara, 404);
        $this->opA->submit('Speichern', ['active' => '']);
        $this->shows($this->opA, 'Aus');
        $clara->get('vorgaenge/neu/identity.application', ['an' => $office->id]);
        $clara->submit('Absenden', $this->required($clara));
        $this->shows($clara, 'Meldeamt');
        $case = $clara->page->context->param('id');
        $this->w->run();
        self::assertSame('submitted', $this->a->cases()->get($this->na, $case)->status);
        $this->opA->get($rule);
        $this->opA->submit('Regel löschen');
        $this->shows($this->opA, 'Die Regel ist gelöscht', 'Noch keine Regeln');

        // Eine Anwendung ändern und abschalten
        $this->opA->get('anwendungen/neu');
        $this->opA->submit('Anschließen', ['name' => 'Bot', 'entity' => $office->id, 'scopes' => ['mail.send'], 'webhook' => 'http://10.0.0.1/']);
        $this->refuses($this->opA, 422);
        $this->opA->submit('Anschließen', ['webhook' => '']);
        $this->shows($this->opA, 'Kopiere die Schlüssel jetzt');
        \preg_match('/mulink_[\w-]{20,}/', $this->opA->html, $token);
        $me = fn (): int => $this->a->endpoint()->handle($this->na, 'api', new Request('GET', '/', ['path' => 'me'], headers: ['authorization' => 'Bearer ' . $token[0]]))->status;
        self::assertSame(200, $me());
        $app = $this->opA->path;
        $clara->get($app);
        $this->refuses($clara, 403);
        $clara->post($app, ['_form' => 'token']);
        $this->refuses($clara, 403);
        $this->opA->submit('Speichern', ['name' => 'Schreibbot', 'active' => '']);
        $this->shows($this->opA, 'Gespeichert');
        self::assertSame(401, $me());
        $this->opA->get('anwendungen');
        $this->shows($this->opA, 'Schreibbot', 'Abgeschaltet');
    }

    /** Gültige Werte für alle Pflichtfelder eines Antrags. @return array<string, string> */
    private function required(Browser $browser): array
    {
        $values = [];
        foreach (['fullName' => 'Clara', 'birthDate' => '1990-05-01', 'birthPlace' => 'Hafen', 'residence' => 'Am Markt 1', 'reason' => 'Neu'] as $name => $value) {
            if (\str_contains($browser->html, 'name="' . $name . '"')) {
                $values[$name] = $value;
            }
        }

        return $values;
    }
}
