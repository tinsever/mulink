<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Services\Alert;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Lagebericht: Was liegen bleibt, sehen die Zuständigen und sonst niemand. Neues wird höchstens einmal am Tag gemeldet. */
final class AlertsTest extends TestCase
{
    private const DAY = 86400;

    private const BOX = 'Das braucht Aufmerksamkeit';

    private World $w;

    private Node $node;

    private State $state;

    private Entity $clara;

    protected function setUp(): void
    {
        $this->w = new World();
        $this->node = $this->w->node('navaria.example');
        $this->state = $this->w->state('', 'Navaria', $this->node);
        $this->node->notifications()->setGameMasterAccounts(static fn (): array => ['konto-spielleitung']);
        $this->clara = World::figure($this->node, $this->state, 'Clara');
        $this->node->run();
    }

    private function browser(string $account, bool $gameMaster = false, bool $operator = false): Browser
    {
        return new Browser($this->node, $this->state, new TestSession($account, $operator, $gameMaster));
    }

    private function master(): Browser
    {
        return $this->browser('konto-spielleitung', true);
    }

    private function apply(Entity $office, string $subject = 'Geheimer Antrag'): CaseFile
    {
        return $this->node->cases()->open($this->state, Actor::figure($this->clara), 'application.general', $this->clara->id, ['authority' => [$office->id]], ['subject' => $subject, 'text' => 'Bitte.']);
    }

    private function wait(int $seconds): void
    {
        $this->w->clock->advance($seconds);
        $this->node->run();
        self::assertSame([], $this->w->errors);
    }

    private static function text(string $html): string
    {
        return \html_entity_decode(\trim((string)\preg_replace('/\s+/', ' ', \strip_tags(\str_replace('<', ' <', $html)))));
    }

    /** @return list<string> */
    private function ids(): array
    {
        return \array_map(static fn (Alert $a): string => $a->id, $this->node->alerts()->all($this->state));
    }

    /** @return list<array<string, mixed>> */
    private function told(string $account): array
    {
        return \array_values(\array_filter($this->node->notifications()->list($account), static fn (array $n): bool => $n['kind'] === 'alert'));
    }

    public function testVacantOfficeWithWaitingCases(): void
    {
        $office = $this->node->entities()->create($this->state, 'institution', 'Bürgeramt');
        $position = $this->node->authority()->createPosition($this->state, $office, 'Leitung des Bürgeramts', ['application.general.*']);
        self::assertStringNotContainsString(self::BOX, $this->master()->get(''), 'Ein leeres Amt ohne Arbeit stört niemanden.');
        $this->apply($office);
        self::assertSame([], $this->ids(), 'Regeln bekommen erst Zeit, den Antrag zu bearbeiten.');
        $this->wait(1000);

        $master = $this->master();
        $text = self::text($master->get(''));
        self::assertStringContainsString(self::BOX, $text);
        self::assertStringContainsString('Bürgeramt: niemand ist zuständig', $text);
        self::assertStringContainsString('Ein Vorgang wartet. Das Amt „Leitung des Bürgeramts“ ist nicht besetzt.', $text);
        self::assertStringNotContainsString('Geheimer Antrag', $text);
        self::assertContains('behoerden/' . $office->id, $master->links());

        // Die Antragstellerin hat kein Amt und erfährt hier nichts.
        self::assertStringNotContainsString(self::BOX, $this->browser('konto-clara')->get(''));
        self::assertStringNotContainsString('niemand ist zuständig', $this->browser('konto-clara')->get('lagebericht'));

        // Wer Ämter besetzen darf, sieht den Punkt, auch wenn er die Vorgänge nicht lesen darf.
        World::office($this->node, $this->state, 'Personalamt', 'Leitung', World::figure($this->node, $this->state, 'Nora'), ['office.manage']);
        $this->node->authority()->grant($this->state, $this->node->entities()->local($this->state->entityId()), $this->node->entities()->byName($this->state, 'nora'), 'Personal', ['office.manage'], Actor::system());
        self::assertStringContainsString('niemand ist zuständig', $this->browser('konto-nora')->get(''));

        $this->node->authority()->appoint($this->state, $position, World::figure($this->node, $this->state, 'Milan'), Actor::system());
        self::assertSame([], $this->ids());
        self::assertStringNotContainsString(self::BOX, $this->master()->get(''));
    }

    public function testCasesLeftAloneForDays(): void
    {
        $milan = World::figure($this->node, $this->state, 'Milan');
        $office = World::office($this->node, $this->state, 'Bürgeramt', 'Leitung', $milan, ['application.general.*']);
        World::office($this->node, $this->state, 'Forstamt', 'Leitung', World::figure($this->node, $this->state, 'Nora'), ['application.general.*']);
        $first = $this->apply($office);
        $this->w->clock->advance(60);
        $this->apply($office);
        $this->wait(4 * self::DAY);
        self::assertSame([], $this->ids());
        $this->wait(2 * self::DAY);

        $browser = $this->browser('konto-milan');
        $text = self::text($browser->get(''));
        self::assertStringContainsString('Bürgeramt: 2 Vorgänge bleiben liegen', $text);
        self::assertStringContainsString('Der älteste wartet seit 6 Tagen auf Bearbeitung.', $text);
        self::assertStringNotContainsString('Geheimer Antrag', \explode('Aktuelles', \explode(self::BOX, $text)[1])[0]);
        $browser->follow('#^vorgaenge/' . $first->id . '$#');
        self::assertSame(200, $browser->page?->status);
        self::assertStringNotContainsString(self::BOX, $this->browser('konto-nora')->get(''), 'Ein anderes Amt geht das nichts an.');

        // Nach einer Rückfrage ist die Antragstellerin am Zug.
        foreach ($this->node->cases()->list($this->state, ['open' => true]) as $case) {
            $this->node->cases()->act($this->state, $case->id, Actor::figure($milan), $office->id, 'ask', ['question' => 'Wozu?']);
        }
        $this->wait(20 * self::DAY);
        self::assertSame([], $this->ids());
        $this->node->cases()->act($this->state, $first->id, Actor::figure($this->clara), $this->clara->id, 'answer', ['answer' => 'Darum.']);
        $this->wait(20 * self::DAY);
        self::assertSame('danger', $this->node->alerts()->all($this->state)[0]->tone);
    }

    public function testTermsThatEnd(): void
    {
        $office = $this->node->entities()->create($this->state, 'institution', 'Parlament');
        $position = $this->node->authority()->createPosition($this->state, $office, 'Vorsitz', ['mail.send']);
        $until = \intdiv($this->w->clock->now(), self::DAY) * self::DAY + 10 * self::DAY - 1;
        $this->node->authority()->appoint($this->state, $position, $this->clara, Actor::system(), $until);
        self::assertSame([], $this->ids());
        $this->wait(5 * self::DAY);
        $text = self::text($this->master()->get('lagebericht'));
        self::assertStringContainsString('Parlament: Das Amt „Vorsitz“ läuft aus', $text);
        self::assertStringContainsString('endet am ' . \gmdate('d.m.Y', $until), $text);
        $this->wait(6 * self::DAY);
        self::assertStringContainsString('Parlament: „Vorsitz“ ist nicht mehr besetzt', self::text($this->master()->get('lagebericht')));
        $this->node->authority()->appoint($this->state, $position, $this->clara, Actor::system());
        self::assertSame([], $this->ids());
    }

    public function testSilentPartnersConcernOnlyOperators(): void
    {
        $b = $this->w->node('sorben.example');
        $sorben = $this->w->state('', 'Sorben', $b);
        $this->w->connect($this->node, $this->state, $b, $sorben);
        $this->w->network->down['sorben.example'] = true;
        $this->node->mailbox()->send($this->state, Actor::figure($this->clara), $this->clara, [$this->node->entities()->resolve('staat@sorben.example')], 'Hallo', 'Seid ihr da?');
        for ($i = 0; $i < 6; $i++) {
            $this->wait(8 * 3600);
        }
        self::assertStringContainsString('Sorben ist nicht erreichbar', $this->browser('betreiber', true, true)->get(''));
        self::assertStringNotContainsString('nicht erreichbar', $this->master()->get(''));
        self::assertCount(1, $this->told('betreiber'));
        self::assertSame([], $this->told('konto-spielleitung'));
        unset($this->w->network->down['sorben.example']);
        $this->wait(8 * 3600);
        $this->wait(8 * 3600);
        self::assertSame([], $this->ids());
    }

    public function testNewsAreCollectedOnceADayAndCanBeSwitchedOff(): void
    {
        $points = ['a'];
        $this->node->alerts()->source(static function () use (&$points): array {
            return \array_map(static fn (string $id): Alert => new Alert($id, 'warning', "Punkt {$id}", 'Text', '', 'Ansehen', null), $points);
        });
        $this->wait(3600);
        self::assertSame(['Punkt a'], \array_column($this->told('konto-spielleitung'), 'title'));
        self::assertSame('lagebericht', $this->told('konto-spielleitung')[0]['route']);
        self::assertSame([], $this->told('konto-clara'));
        $this->node->notifications()->markRead('konto-spielleitung');

        // Bekanntes meldet sich nicht noch einmal, Neues wartet bis zum nächsten Tag und kommt dann zusammen.
        $this->wait(3600);
        $points = ['a', 'b', 'c'];
        $this->wait(3600);
        self::assertCount(1, $this->told('konto-spielleitung'));
        $this->wait(self::DAY);
        $told = $this->told('konto-spielleitung');
        self::assertCount(2, $told);
        self::assertSame('2 neue Punkte brauchen Aufmerksamkeit', $told[0]['title']);
        self::assertSame('Punkt b. Punkt c.', $told[0]['body']);

        // Fehlt ein Punkt nur kurz, ist er danach nicht neu.
        $points = ['b', 'c'];
        $this->wait(self::DAY);
        $points = ['a', 'b', 'c'];
        $this->wait(self::DAY);
        self::assertCount(2, $this->told('konto-spielleitung'));

        $master = $this->master();
        $master->get('lagebericht');
        $master->submit('Mitteilungen ausschalten');
        self::assertStringContainsString('ausgeschaltet', $master->get('lagebericht'));
        $points[] = 'd';
        $this->wait(2 * self::DAY);
        self::assertCount(2, $this->told('konto-spielleitung'));
        self::assertStringContainsString('Punkt d', $master->get(''));
        $master->get('lagebericht');
        $master->submit('Mitteilungen einschalten');
        $this->wait(2 * self::DAY);
        self::assertCount(2, $this->told('konto-spielleitung'), 'Was auf der Seite schon stand, kommt nicht nachträglich.');
        $points[] = 'e';
        $this->wait(3600);
        self::assertCount(3, $this->told('konto-spielleitung'));
    }

    public function testBoxShowsTenAndTheMostImportantFirst(): void
    {
        $this->node->alerts()->source(static fn (): array => \array_map(static fn (int $i): Alert => new Alert("p{$i}", $i === 12 ? 'danger' : 'info', "Punkt Nummer {$i}.", '', 'hilfe', "Knopf {$i}", 1000 + $i), \range(1, 12)));
        $this->node->alerts()->source(static fn (): array => throw new \RuntimeException('kaputt'));
        $master = $this->master();
        $text = self::text($master->get(''));
        self::assertLessThan(\strpos($text, 'Punkt Nummer 1.'), \strpos($text, 'Punkt Nummer 12.'));
        self::assertStringContainsString('Punkt Nummer 9.', $text);
        self::assertStringNotContainsString('Punkt Nummer 10.', $text);
        self::assertStringContainsString('2 weitere stehen im Lagebericht.', $text);
        self::assertStringContainsString('Knopf 1', $text);
        self::assertStringContainsString('Punkt Nummer 10.', $master->get('lagebericht'));
        self::assertSame('kaputt', $this->w->errors[0]->getMessage());
    }

    public function testBackgroundRunFindsNoMoreThanItNeeds(): void
    {
        $calls = 0;
        $this->node->alerts()->source(static function () use (&$calls): array {
            $calls++;

            return [];
        });
        $this->browser('konto-clara')->get('');
        self::assertSame(0, $calls, 'Wer für nichts zuständig ist, löst keine Rechnung aus.');
        $this->wait(4000);
        $this->wait(60);
        self::assertSame(1, $calls);
    }
}
