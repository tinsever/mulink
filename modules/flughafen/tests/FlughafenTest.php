<?php

declare(strict_types=1);

namespace MuLink\Flughafen\Tests;

use MuLink\Federation\State;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Support\ProtocolError;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

final class FlughafenTest extends TestCase
{
    private const FLIGHT = 'mulink.flughafen:flight';

    private function airport(Node $node, State $state, string $city, string $code, string $figure): Browser
    {
        $person = World::figure($node, $state, $figure);
        World::office($node, $state, "Flughafen {$city}", 'Lotse', $person, [self::FLIGHT . '.*']);
        $operator = new Browser($node, $state, new TestSession('konto-betreiber', true, true));
        $operator->get('flughafen/verwaltung');
        $operator->submit('Eröffnen', ['city' => $city, 'code' => $code]);
        self::assertStringContainsString('Der Flughafen ist eröffnet', $operator->html);

        return new Browser($node, $state, new TestSession('konto-' . \strtolower($figure)));
    }

    public function testFlightBetweenTwoStates(): void
    {
        $w = new World([\dirname(__DIR__)]);
        $a = $w->node('navaria.example');
        $b = $w->node('sorben.example');
        $na = $w->state('', 'Navaria', $a);
        $sb = $w->state('', 'Sorben', $b);
        $w->connect($a, $na, $b, $sb);
        $a->modules()->setActive($na, 'flughafen', true);
        $b->modules()->setActive($sb, 'flughafen', true);
        $w->run();
        $clara = $this->airport($a, $na, 'Navhafen', 'NAV', 'Clara');
        $milan = $this->airport($b, $sb, 'Bautzen', 'BTZ', 'Milan');

        $clara->get('flughafen');
        $clara->follow('#^flughafen/ziele#');
        $clara->submit('Flughäfen anzeigen', ['staat' => $sb->id]);
        $clara->follow('#^vorgaenge/neu/mulink.flughafen:flight#');
        $zone = new \DateTimeZone('Europe/Berlin');
        $time = static fn (int $offset): string => (new \DateTimeImmutable('@' . ($w->clock->now() + $offset)))->setTimezone($zone)->format('Y-m-d\TH:i');
        $clara->submit('Absenden', ['number' => 'NA 101', 'departure' => $time(7200), 'arrival' => $time(3600), 'passengers' => [['name' => 'Olga Reise', 'document' => 'P-1']]]);
        self::assertStringContainsString('Die Ankunft muss nach dem Abflug liegen', $clara->html);
        $clara->submit('Absenden', ['arrival' => $time(10800)]);
        self::assertSame(200, $clara->page->status, $clara->html);
        $flight = $clara->page->context->param('id');
        self::assertStringContainsString('Olga Reise', $clara->html);
        $w->run();

        $guest = new Browser($b, $sb, new TestSession(null));
        $guest->get('flughafen');
        self::assertStringContainsString('NA 101', $guest->html);
        self::assertStringNotContainsString('Olga Reise', $guest->html);
        $milan->get('vorgaenge/' . $flight);
        $milan->submit('Landung genehmigen', ['gate' => 'B 4']);
        $w->run();
        $clara->get('vorgaenge/' . $flight);
        $clara->submit('Abflug melden');
        $w->run();
        $milan->get('flughafen');
        self::assertStringContainsString('In der Luft', $milan->html);
        $milan->get('vorgaenge/' . $flight);
        $milan->submit('Ankunft melden', ['gate' => 'B 4']);
        $w->run();
        $clara->get('flughafen');
        self::assertStringContainsString('Gelandet', $clara->html);
        self::assertSame($a->cases()->get($na, $flight)->headDigest, $b->cases()->get($sb, $flight)->headDigest);
        self::assertSame([], $w->errors);
    }

    public function testAutomaticFlightAndPartnerWithoutModule(): void
    {
        $w = new World([\dirname(__DIR__)]);
        $a = $w->node('navaria.example');
        $b = $w->node('sorben.example');
        $na = $w->state('', 'Navaria', $a);
        $sb = $w->state('', 'Sorben', $b);
        $w->connect($a, $na, $b, $sb);
        $a->modules()->setActive($na, 'flughafen', true);
        $b->modules()->setActive($sb, 'flughafen', true);
        $a->modules()->saveSettings($na, 'flughafen', ['auto' => true, 'approve' => 'all']);
        $b->modules()->saveSettings($sb, 'flughafen', ['auto' => true, 'approve' => 'recognized']);
        $w->run();
        $this->airport($a, $na, 'Navhafen', 'NAV', 'Clara');
        $this->airport($b, $sb, 'Bautzen', 'BTZ', 'Milan');
        $clara = $a->entities()->byName($na, 'clara');
        $from = $a->entities()->byName($na, 'flughafen.navhafen');
        $to = $a->entities()->resolve('flughafen.bautzen@sorben.example');
        $open = fn (string $number): string => $a->cases()->open($na, Actor::figure($clara), self::FLIGHT, $from->id, ['destination' => [$to->id]], ['number' => $number, 'departure' => $w->clock->iso($w->clock->now() + 3600), 'arrival' => $w->clock->iso($w->clock->now() + 7200)])->id;
        $first = $open('NA 1');
        $w->run();
        self::assertSame('planned', $a->cases()->get($na, $first)->status, 'Navaria ist noch nicht anerkannt.');
        $b->diplomacy()->declare($sb, Actor::system(), $na->id, 'recognized', '');
        $second = $open('NA 2');
        $w->run();
        self::assertSame('approved', $a->cases()->get($na, $second)->status);
        $w->run(3, 1300);
        self::assertSame('airborne', $a->cases()->get($na, $second)->status);
        $w->run(3, 1300);
        self::assertSame('landed', $a->cases()->get($na, $second)->status);
        self::assertSame('landed', $b->cases()->get($sb, $second)->status);

        // Ein dritter Staat kennt das Modul nicht und bearbeitet den Flug trotzdem, allein aus der mitgelieferten Beschreibung.
        $d = $this->withoutModules($w, 'delmara.example');
        $ds = $d->states()->create('Delmara', 'delmara');
        $w->connect($a, $na, $d, $ds);
        $dora = World::figure($d, $ds, 'Dora');
        World::office($d, $ds, 'Hafenamt', 'Leiterin', $dora, ['*']);
        $third = $a->cases()->open($na, Actor::figure($clara), self::FLIGHT, $from->id, ['destination' => [$a->entities()->resolve('hafenamt@delmara.example')->id]], ['number' => 'NA 3', 'departure' => $w->clock->iso($w->clock->now() + 3600), 'arrival' => $w->clock->iso($w->clock->now() + 7200)])->id;
        $w->run();
        $browser = new Browser($d, $ds, new TestSession('konto-dora'));
        $browser->get('vorgaenge/' . $third);
        self::assertStringContainsString('NA 3', $browser->html);
        $browser->submit('Landung genehmigen', ['gate' => 'Wiese']);
        $w->run();
        self::assertSame('Wiese', $a->cases()->get($na, $third)->value('gate'));
        self::assertSame([], $w->errors);
    }

    private function withoutModules(World $w, string $host): Node
    {
        $node = new Node(World::database(), new \MuLink\Config($host, \str_repeat('geheim-', 6) . $host, new \MuLink\Tests\Support\TestUrls($host)), $w->network, $w->clock);
        $node->migrate();
        $node->boot();
        $w->network->hosts[$host] = $node;
        $w->nodes[] = $node;

        return $node;
    }

    /** @return array{World, Node, State, Node, State, string, string} zwei Staaten mit dem Modul, dazu je eine Behörde */
    private function pair(string $here): array
    {
        $w = new World([\dirname(__DIR__)]);
        $a = $w->node('navaria.example');
        $b = $w->node('sorben.example');
        $na = $w->state('', 'Navaria', $a);
        $sb = $w->state('', 'Sorben', $b);
        $w->connect($a, $na, $b, $sb);
        $a->modules()->setActive($na, 'flughafen', true);
        $b->modules()->setActive($sb, 'flughafen', true);
        $w->run();
        $target = World::office($a, $na, $here, 'Leitung', World::figure($a, $na, 'Clara'), ['*']);
        $from = World::office($b, $sb, 'Flughafen Bautzen', 'Leitung', World::figure($b, $sb, 'Milan'), ['*']);

        return [$w, $a, $na, $b, $sb, $target->id, $from->id];
    }

    private static function flight(World $w, Node $b, State $sb, string $from, string $to, int $n = 1): string
    {
        $milan = $b->entities()->findLocal($b->db->value("SELECT id FROM {entity} WHERE name = 'Milan'"));

        return $b->cases()->open($sb, Actor::figure($milan), self::FLIGHT, $from, ['destination' => [$b->entities()->resolve($to)->id]], ['number' => "SB {$n}", 'departure' => $w->clock->iso($w->clock->now() + 60), 'arrival' => $w->clock->iso($w->clock->now() + 120)])->id;
    }

    /** „Landungen von selbst genehmigen“ gilt für Flughäfen, nicht für jede Behörde. */
    public function testOnlyAirportsApproveByThemselves(): void
    {
        [$w, $a, $na, $b, $sb, $office, $from] = $this->pair('Staatskanzlei');
        $a->modules()->saveSettings($na, 'flughafen', ['approve' => 'all', 'auto' => false]);
        $id = self::flight($w, $b, $sb, $from, $a->entities()->local($office)->address);
        $w->run(3, 60);
        self::assertSame('planned', $a->cases()->get($na, $id)->status);
        $a->db->insert('flughafen_airport', ['entity_id' => $office, 'state_id' => $na->id, 'code' => 'NAV', 'city' => 'Navhafen', 'offer_id' => '']);
        $id = self::flight($w, $b, $sb, $from, $a->entities()->local($office)->address, 2);
        $w->run(3, 60);
        self::assertSame('approved', $a->cases()->get($na, $id)->status);
    }

    /** Ankünfte bei einem langsamen Partner halten den Hintergrundlauf nicht über seine Zeit hinaus fest. */
    public function testArrivalsKeepToTheTimeOfTheRun(): void
    {
        [$w, $a, $na, $b, $sb, $here, $from] = $this->pair('Flughafen Navhafen');
        $clara = $a->entities()->findLocal($a->db->value("SELECT id FROM {entity} WHERE name = 'Clara'"));
        $milan = $b->entities()->findLocal($b->db->value("SELECT id FROM {entity} WHERE name = 'Milan'"));
        for ($i = 0; $i < 12; $i++) {
            $id = self::flight($w, $b, $sb, $from, $a->entities()->local($here)->address, $i);
            $w->run(1);
            $a->cases()->act($na, $id, Actor::figure($clara), $here, 'approve', []);
            $w->run(1);
            $b->cases()->act($sb, $id, Actor::figure($milan), $from, 'depart', []);
            $w->run(1);
        }
        $a->modules()->saveSettings($na, 'flughafen', ['approve' => 'manual', 'auto' => true]);
        $calls = 0;
        $w->network->services[$b->config->urls->endpoint('inbox', $sb)] = static function () use (&$calls): Response {
            $calls++;
            \usleep(300000);

            return Response::error(new ProtocolError('rate_limited', 'später'));
        };
        $w->clock->advance(600);
        $start = \microtime(true);
        $a->run(1);
        self::assertGreaterThan(0, $calls);
        self::assertLessThan(2.5, \microtime(true) - $start, 'Der Lauf sollte eine Sekunde dauern.');
    }
}
