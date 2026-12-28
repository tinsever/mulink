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

/** Eine neue Figur sieht, was sie in diesem Staat wirklich tun kann. */
final class FirstStepsTest extends TestCase
{
    private const BOX = 'Deine ersten Schritte';

    private World $w;

    private Node $node;

    private State $state;

    protected function setUp(): void
    {
        $this->w = new World();
        $this->node = $this->w->node('navaria.example');
        $this->state = $this->w->state('', 'Navaria', $this->node);
    }

    private function browser(string $account, bool $gameMaster = false): Browser
    {
        return new Browser($this->node, $this->state, new TestSession($account, false, $gameMaster));
    }

    private static function text(string $html): string
    {
        return \html_entity_decode(\trim((string)\preg_replace('/\s+/', ' ', \strip_tags(\str_replace('<', ' <', $html)))));
    }

    /** @return array<string, bool> Schritt → erledigt */
    private function steps(Browser $browser): array
    {
        $browser->get('figuren/erste-schritte');

        return \array_column($this->node->ui()->steps($browser->page->context, $browser->page->context->figure()), 'done', 'id');
    }

    public function testANewFigureFindsItsStepsAndChecksThemOff(): void
    {
        $browser = $this->browser('konto-clara');
        self::assertStringNotContainsString(self::BOX, self::text($browser->get('')), 'Ohne Figur gibt es nur den Hinweis, eine anzulegen.');
        $browser->get('figuren/neu');
        $browser->submit('Anlegen', ['name' => 'Clara']);
        self::assertStringContainsString('Deine ersten Schritte stehen auf der Übersicht', self::text($browser->html));
        $text = self::text($browser->get(''));
        self::assertStringContainsString(self::BOX, $text);
        self::assertStringContainsString('0 von 2 erledigt', $text);
        self::assertStringNotContainsString('beantragen', $text, 'Keine Behörde bietet das an.');

        $clara = $browser->page->context->figure();
        $browser->follow('#^figuren/' . \preg_quote($clara->id, '#') . '\?bearbeiten=1$#');
        self::assertStringContainsString('<details class="mu-details" open><summary>Angaben bearbeiten', $browser->html, 'Das Formular steht schon offen.');
        $browser->submit('Speichern', ['description' => 'Kapitänin aus Port Navaria.']);
        World::figure($this->node, $this->state, 'Nora');
        self::assertStringContainsString('1 von 2 erledigt', self::text($browser->get('')));
        $browser->follow('#^post/neu$#');
        $browser->submit('Absenden', ['to' => 'nora@navaria.example', 'subject' => 'Guten Tag', 'text' => 'Ich bin neu hier.']);
        self::assertStringNotContainsString(self::BOX, self::text($browser->get('')), 'Ist alles erledigt, verschwindet der Kasten.');
        self::assertSame(['profile' => true, 'mail' => true], $this->steps($browser));
    }

    public function testApplicationsAppearOnlyWhereSomeoneDecides(): void
    {
        $clara = World::figure($this->node, $this->state, 'Clara');
        $nora = World::figure($this->node, $this->state, 'Nora');
        $browser = $this->browser('konto-clara');
        $office = $this->node->entities()->create($this->state, 'institution', 'Bürgeramt');
        $position = $this->node->authority()->createPosition($this->state, $office, 'Leitung', ['identity.application.*']);
        self::assertSame(['profile', 'mail'], \array_keys($this->steps($browser)));
        $this->node->offers()->save($this->state, null, $office, 'identity.application', 'Personalausweis', '');
        $this->node->offers()->save($this->state, null, $office, 'citizenship.application', 'Staatsangehörigkeit', '');
        self::assertSame(['profile', 'mail'], \array_keys($this->steps($browser)), 'Das Amt ist nicht besetzt.');

        $mandate = $this->node->authority()->appoint($this->state, $position, $nora, Actor::system());
        self::assertSame(['profile', 'identity', 'mail'], \array_keys($this->steps($browser)), 'Über die Staatsangehörigkeit entscheidet niemand.');
        // Eine Regel entscheidet ebenso gut wie ein Mensch, aber nur, solange sie eingeschaltet ist.
        $rule = $this->node->automations()->save($this->state, null, 'Einbürgern', 'citizenship.application', 'submitted', $office->id, 'grant', ['validFrom' => '+0d'], []);
        self::assertSame(['profile', 'citizenship', 'identity', 'mail'], \array_keys($this->steps($browser)));
        $this->node->automations()->remove($this->state, $rule);

        self::assertStringContainsString('Zuständig ist: Bürgeramt.', self::text($browser->get('')));
        $browser->follow('#^vorgaenge/neu/identity.application#');
        self::assertSame(200, $browser->page?->status);
        $case = $this->node->cases()->open($this->state, Actor::figure($clara), 'identity.application', $clara->id, ['authority' => [$office->id]], ['fullName' => 'Clara Degen', 'birthDate' => '1990-01-01']);
        self::assertTrue($this->steps($browser)['identity']);
        // Der gestellte Antrag bleibt abgehakt, auch wenn das Amt danach leer steht. Nach einer Ablehnung ist der Schritt wieder offen.
        $this->node->authority()->end($this->state, $mandate, Actor::system());
        self::assertTrue($this->steps($browser)['identity']);
        self::assertSame(200, $browser->page?->status);
        $this->node->authority()->appoint($this->state, $position, $nora, Actor::system());
        $this->node->cases()->act($this->state, $case->id, Actor::figure($nora), $office->id, 'refuse', ['reason' => 'Bild fehlt']);
        self::assertFalse($this->steps($browser)['identity']);
    }

    public function testTheBoxCanBeHiddenAndLeavesAfterAMonth(): void
    {
        World::figure($this->node, $this->state, 'Clara');
        World::figure($this->node, $this->state, 'Nora');
        $browser = $this->browser('konto-clara');
        $browser->get('');
        $browser->submit('Ausblenden');
        self::assertStringNotContainsString(self::BOX, self::text($browser->get('')));
        self::assertStringContainsString(self::BOX, self::text($this->browser('konto-nora')->get('')), 'Das gilt nur für das eigene Konto.');
        $browser->get('figuren');
        $browser->follow('#^figuren/erste-schritte$#');
        self::assertStringContainsString('Post schreiben', self::text($browser->html));
        $browser->submit('Wieder auf der Übersicht zeigen');
        self::assertStringContainsString(self::BOX, self::text($browser->get('')));
        $this->w->clock->advance(31 * 86400);
        self::assertStringNotContainsString(self::BOX, self::text($browser->get('')));
        self::assertStringContainsString('Post schreiben', self::text($browser->get('figuren/erste-schritte')), 'Die eigene Seite bleibt.');
    }

    public function testOnlyTheGameMasterWritesTheWelcome(): void
    {
        World::figure($this->node, $this->state, 'Clara');
        $clara = $this->browser('konto-clara');
        $clara->get('figuren/willkommen');
        self::assertSame(403, $clara->page?->status);
        $clara->post('figuren/willkommen', ['text' => 'Unfug']);
        self::assertStringNotContainsString('Unfug', self::text($clara->get('')));
        self::assertNotContains('figuren/willkommen', [$clara->get('figuren'), ...$clara->links()]);

        $master = $this->browser('konto-spielleitung', true);
        $master->get('figuren');
        $master->follow('#^figuren/willkommen$#');
        $master->submit('Speichern', ['text' => "Schön, dass du da bist.\n\n<b>Fragen</b> beantwortet Nora."]);
        $clara->get('');
        self::assertStringContainsString('Schön, dass du da bist.', $clara->html);
        self::assertStringContainsString('&lt;b&gt;Fragen', $clara->html);
        $master->get('figuren/willkommen');
        $master->submit('Speichern', ['text' => \str_repeat('a', 3001)]);
        self::assertSame(422, $master->page?->status);
        $master->get('figuren/willkommen');
        $master->submit('Speichern', ['text' => '']);
        self::assertStringNotContainsString('Schön, dass', self::text($clara->get('')));
    }

    public function testAPlayerGetsOnlyWhatPlayersCanDo(): void
    {
        $nora = World::figure($this->node, $this->state, 'Nora');
        $office = World::office($this->node, $this->state, 'Bürgeramt', 'Leitung', $nora, ['identity.application.*']);
        $this->node->offers()->save($this->state, null, $office, 'identity.application', 'Personalausweis', '');
        $this->node->entities()->create($this->state, 'player', 'Tim', null, [], true, 'konto-tim');
        self::assertSame(['profile', 'mail'], \array_keys($this->steps($this->browser('konto-tim'))));
    }

    public function testABrokenStepDoesNotTakeTheOverviewDown(): void
    {
        World::figure($this->node, $this->state, 'Clara');
        $this->node->ui()->step('kaputt', static fn (): array => throw new \RuntimeException('Defekt'));
        $this->node->ui()->step('fremd', static fn (): array => ['title' => 'Aus einem Modul', 'text' => '', 'route' => '', 'button' => 'Los', 'done' => false], ['module' => 'nicht-aktiv']);
        $browser = $this->browser('konto-clara');
        self::assertStringContainsString(self::BOX, self::text($browser->get('')));
        self::assertStringNotContainsString('Aus einem Modul', self::text($browser->html));
        self::assertSame(['Defekt'], \array_map(static fn (\Throwable $e): string => $e->getMessage(), $this->w->errors));
    }
}
