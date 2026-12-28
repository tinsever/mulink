<?php

declare(strict_types=1);

namespace MuLink\Gesetzblatt\Tests;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\UserError;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

final class GesetzblattTest extends TestCase
{
    public function testTreatiesAndLawsReachTheRegister(): void
    {
        $w = new World([\dirname(__DIR__)]);
        $a = $w->node('navaria.example');
        $b = $w->node('sorben.example');
        $na = $w->state('', 'Navaria', $a);
        $sb = $w->state('', 'Sorben', $b);
        $w->connect($a, $na, $b, $sb);
        // Nur Navaria führt ein Gesetzblatt. Sorben braucht das Modul nicht.
        $a->modules()->setActive($na, 'gesetzblatt', true);
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        foreach ([[$a, $na, $clara], [$b, $sb, $milan]] as [$node, $state, $figure]) {
            $position = $node->authority()->createPosition($state, $node->entities()->local($state->entityId()), 'Ministerin', ['*']);
            $node->authority()->appoint($state, $position, $figure, Actor::system());
        }
        $treaty = $a->cases()->open($na, Actor::figure($clara), 'treaty', $na->entityId(), ['party' => [$sb->entityId()]], ['name' => 'Seevertrag', 'text' => 'Beide Seiten fischen friedlich.']);
        foreach (['agree', 'sign', 'ratify'] as $action) {
            $a->cases()->act($na, $treaty->id, Actor::figure($clara), $na->entityId(), $action);
            $w->run();
            $b->cases()->act($sb, $treaty->id, Actor::figure($milan), $sb->entityId(), $action);
            $w->run();
        }
        $register = $a->registers()->bySlug($na, 'gesetzblatt');
        $items = \iterator_to_array($a->registers()->each($register['id']), false);
        self::assertCount(1, $items);
        self::assertSame('Seevertrag', $items[0]['title']);
        self::assertSame('Beide Seiten fischen friedlich.', $items[0]['body']);
        self::assertSame('Sorben', $items[0]['data']['Vertragspartner']);
        self::assertSame(\gmdate('Y', $w->clock->now()) . '/001', $items[0]['number']);
        self::assertNull($b->registers()->bySlug($sb, 'gesetzblatt'));
        self::assertSame(['Gesetzblatt ' . $items[0]['number'] . ': Seevertrag'], \array_column($b->events()->list($sb, ['topic' => 'news.*']), 'title'));

        // Ein eigenes Gesetz vom Entwurf bis zur Aufhebung, über die Oberfläche
        $browser = new Browser($a, $na, new TestSession('konto-clara'));
        $browser->get('gesetzblatt');
        $browser->follow('#^vorgaenge/neu/mulink.gesetzblatt:bill#');
        $browser->submit('Absenden', ['party_parliament' => 'navaria.example', 'name' => 'Flaggengesetz', 'text' => 'Die Flagge ist blau.']);
        self::assertSame(200, $browser->page->status, $browser->html);
        $bill = $browser->page->context->param('id');
        $browser->submit('Gesetz beschließen', ['yes' => '12', 'no' => '3']);
        $browser->get('vorgaenge/' . $bill);
        $browser->submit('Gesetz verkünden', ['effective' => \gmdate('Y-m-d', $w->clock->now() + 3 * 86400)]);
        self::assertStringContainsString('Im Gesetzblatt unter Nummer', $browser->html);
        $browser->get('gesetzblatt');
        self::assertStringContainsString('Noch nicht in Kraft', $browser->html);
        $w->run(1, 4 * 86400);
        $browser->get('gesetzblatt', ['suche' => 'flagge']);
        self::assertStringNotContainsString('Noch nicht in Kraft', $browser->html);
        self::assertStringContainsString('In Kraft', $browser->html);
        $browser->get('vorgaenge/' . $bill);
        $browser->submit('Gesetz aufheben', ['reason' => 'Neue Flagge']);
        $a->cases()->act($na, $treaty->id, Actor::figure($clara), $na->entityId(), 'terminate', ['reason' => 'Streit um Fisch']);
        $w->run();
        self::assertSame(['ended', 'ended'], \array_column($a->registers()->items($register['id']), 'status'));

        // Ausgeschaltet verschwindet das Modul aus Menü und Seiten, die Einträge bleiben.
        $a->modules()->setActive($na, 'gesetzblatt', false);
        $browser->get('gesetzblatt');
        self::assertSame(404, $browser->page->status);
        self::assertCount(2, $a->registers()->items($register['id']));
        self::assertSame([], $w->errors);
    }

    /** Navaria und Sorben, Navaria führt ein Gesetzblatt. @return array{World, Node, State, Node, State} */
    private function pair(): array
    {
        $w = new World([\dirname(__DIR__)]);
        $a = $w->node('navaria.example');
        $b = $w->node('sorben.example');
        $na = $w->state('', 'Navaria', $a);
        $sb = $w->state('', 'Sorben', $b);
        $w->connect($a, $na, $b, $sb);
        $a->modules()->setActive($na, 'gesetzblatt', true);

        return [$w, $a, $na, $b, $sb];
    }

    /** @return array{list<string>, list<string>} Einträge im Gesetzblatt und amtliche Bekanntmachungen */
    private static function published(Node $node, State $state): array
    {
        $register = $node->registers()->bySlug($state, 'gesetzblatt');

        return [$register === null ? [] : \array_column($node->registers()->items($register['id']), 'title'), \array_column($node->events()->list($state, ['topic' => 'news.announcement', 'own' => true]), 'title')];
    }

    /** Zwei Vereine schließen einen Vertrag, das Hafenamt beschließt ein Gesetz. Beides spricht nicht für den Staat. */
    public function testOnlyTheStateSpeaksInTheGazette(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        [$here, $there] = \array_map(static function (array $x): Entity {
            [$node, $state, $chair] = $x;
            $club = $node->entities()->create($state, 'organization', "Kegelverein {$state->name}");
            $node->authority()->appoint($state, $node->authority()->createPosition($state, $club, 'Vorsitz', ['*']), $chair, Actor::system());

            return $club;
        }, [[$a, $na, $clara], [$b, $sb, $milan]]);
        $id = $a->cases()->open($na, Actor::figure($clara), 'treaty', $here->id, ['party' => [$a->entities()->resolve($there->address)->id]], ['name' => 'Navaria tritt aus allen Bündnissen aus', 'text' => 'Erfunden.'])->id;
        foreach (['agree', 'sign', 'ratify'] as $action) {
            $a->cases()->act($na, $id, Actor::figure($clara), $here->id, $action);
            $w->run();
            $b->cases()->act($sb, $id, Actor::figure($milan), $there->id, $action);
            $w->run();
        }
        self::assertSame('in_force', $a->cases()->get($na, $id)->status);
        self::assertSame([[], []], self::published($a, $na));

        $bill = static fn (string $parliament) => $a->cases()->open($na, Actor::figure($clara), 'mulink.gesetzblatt:bill', $clara->id, ['parliament' => [$parliament]], ['name' => 'Ermächtigungsgesetz', 'text' => 'Das Hafenamt regiert.']);
        try {
            $bill(World::office($a, $na, 'Hafenamt', 'Leitung', $clara, ['*'])->id);
            self::fail('Das Hafenamt nimmt keine Gesetzentwürfe an.');
        } catch (UserError $e) {
            self::assertStringContainsString('Zuständig ist Navaria selbst', $e->getMessage());
        }
        $parliament = World::office($a, $na, 'Volkskammer', 'Präsidium', $clara, ['*']);
        $a->modules()->saveSettings($na, 'gesetzblatt', ['parliament' => $parliament->reference()]);
        $id = $bill($parliament->id)->id;
        // Verliert die Behörde diese Aufgabe mitten im Verfahren, beschließt sie nichts mehr.
        $a->modules()->saveSettings($na, 'gesetzblatt', []);
        try {
            $a->cases()->act($na, $id, Actor::figure($clara), $parliament->id, 'pass', ['yes' => 1, 'no' => 0]);
            self::fail('Die Volkskammer ist nicht mehr zuständig.');
        } catch (UserError $e) {
            self::assertStringContainsString('Diese Stelle beschließt keine Gesetze', $e->getMessage());
        }
        self::assertSame([[], []], self::published($a, $na));
    }

    /** „Gesetzblatt 2026/001: “ und ein erlaubter Name sind zusammen länger als eine Überschrift sein darf. */
    public function testALongNameDoesNotStopTheTreaty(): void
    {
        [$w, $a, $na, $b, $sb] = $this->pair();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        foreach ([[$a, $na, $clara], [$b, $sb, $milan]] as [$node, $state, $figure]) {
            $node->authority()->appoint($state, $node->authority()->createPosition($state, $node->entities()->local($state->entityId()), 'Ministerin', ['*']), $figure, Actor::system());
        }
        $name = \str_repeat('Vertrag ', 24) . 'Ende';
        $id = $b->cases()->open($sb, Actor::figure($milan), 'treaty', $sb->entityId(), ['party' => [$na->entityId()]], ['name' => $name, 'text' => 'Text.'])->id;
        $w->run();
        foreach (['agree', 'sign', 'ratify'] as $action) {
            $b->cases()->act($sb, $id, Actor::figure($milan), $sb->entityId(), $action);
            $w->run();
            $a->cases()->act($na, $id, Actor::figure($clara), $na->entityId(), $action);
            $w->run();
        }
        self::assertSame(['in_force', 'in_force'], [$a->cases()->get($na, $id)->status, $b->cases()->get($sb, $id)->status]);
        [$titles, $news] = self::published($a, $na);
        self::assertSame([$name], $titles);
        self::assertStringEndsWith('…', $news[0]);
    }
}
