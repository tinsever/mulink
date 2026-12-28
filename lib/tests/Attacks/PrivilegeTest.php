<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Identity\Actor;
use MuLink\Support\Codec;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;

/** Rechte im eigenen Staat. */
final class PrivilegeTest extends AttackCase
{
    /** Wer nur Ämter besetzen darf, gibt sich selbst das Amt mit allen Befugnissen. */
    public function testNobodyAppointsAboveTheirOwnScopes(): void
    {
        [, $a, $na] = $this->two();
        $chancellor = World::figure($a, $na, 'Clara');
        $officer = World::figure($a, $na, 'Rolf');
        $home = $a->entities()->local($na->entityId());
        $office = $a->authority()->createPosition($na, $home, 'Kanzlerin', ['*']);
        $a->authority()->appoint($na, $office, $chancellor, Actor::system());
        $a->authority()->grant($na, $home, $officer, 'Personalreferat', ['office.manage'], Actor::system());
        self::assertFalse($a->authority()->may(Actor::figure($officer), $home->id, 'diplomacy.recognize'));

        $browser = new Browser($a, $na, new TestSession('konto-rolf'));
        // Gegenprobe: Bei einer Vollmacht greift die Regel „Niemand gibt mehr weiter, als er selbst hat“.
        $browser->get('behoerden/' . $home->id);
        $browser->post('behoerden/' . $home->id, ['_form' => 'proxy', 'holder' => $officer->address, 'title' => 'x', 'scopes' => ['*']]);
        self::assertStringContainsString('nur Befugnisse vergeben, die du selbst hast', (string)($browser->page->flash['text'] ?? '') . $browser->html);
        $browser->post('behoerden/' . $home->id, ['_form' => 'appoint', 'position' => $office, 'holder' => $officer->address, 'replace' => '1']);

        self::assertFalse($a->authority()->may(Actor::figure($officer), $home->id, 'diplomacy.recognize'), 'Der Referent ist jetzt Kanzler. Die Kanzlerin hat noch Befugnisse: ' . \json_encode($a->authority()->may(Actor::figure($chancellor), $home->id, 'diplomacy.recognize')));
    }

    /** Lesen darf die Akte auch, wer nichts entscheiden darf. Zurückziehen darf er trotzdem. */
    public function testReadersCannotWithdrawAStep(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $lead = World::figure($a, $na, 'Clara');
        $messenger = World::figure($a, $na, 'Bote');
        $a->authority()->grant($na, $lead, $messenger, 'Rücknahme', ['visa.application.withdraw'], Actor::system());
        $clerk = World::figure($b, $sb, 'Milan');
        $authority = World::office($b, $sb, 'Einwanderungsamt', 'Leitung', $clerk, ['*']);
        $w->network->down = [];
        $target = $a->entities()->resolve($authority->address);
        $w->network->down['sorben.example'] = true;
        $case = $a->cases()->open($na, Actor::figure($lead), 'visa.application', $lead->id, ['authority' => [$target->id]], ['purpose' => 'Reise', 'arrival' => '2030-01-10']);
        self::assertNotNull($case->pending);
        $w->clock->advance(120);
        $browser = new Browser($a, $na, new TestSession('konto-bote'));
        $browser->get('vorgaenge/' . $case->id);
        self::assertStringNotContainsString('Schritt zurückziehen', $browser->html, 'Die Oberfläche verbirgt den Knopf.');
        $browser->post('vorgaenge/' . $case->id, ['_form' => 'withdraw-step']);
        self::assertStringNotContainsString('wird zurückgezogen', $browser->html . \json_encode($browser->page?->flash, \JSON_UNESCAPED_UNICODE));
    }

    /** Eine geschlossene Behörde handelt nicht mehr. */
    public function testClosedInstitutionDoesNotAct(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $lead = World::figure($a, $na, 'Clara');
        $office = World::office($a, $na, 'Passamt', 'Leitung', $lead, ['*']);
        $a->entities()->setStatus($office, 'retired');
        $milan = World::figure($b, $sb, 'Milan');
        $this->expectException(\MuLink\Support\UserError::class);
        $a->mailbox()->send($na, Actor::figure($lead), $a->entities()->local($office->id), [$a->entities()->resolve($milan->address)], 'Bescheid', 'Amtlich.');
    }

    /** Eine Anwendung, die nur Post schreiben darf, liest keine Vorgänge des Amtes. */
    public function testAppWithoutScopeReadsNoCases(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $office = World::office($b, $sb, 'Einwanderungsamt', 'Leitung', $milan, ['*']);
        $app = $b->apps()->create($sb, $office, 'Rundbrief', ['events.publish'], ['news.*']);
        $case = $a->cases()->open($na, Actor::figure($clara), 'visa.application', $clara->id, ['authority' => [$a->entities()->resolve($office->address)->id]], ['purpose' => 'Geheimer Besuch', 'arrival' => '2030-01-10']);
        $w->run();
        $r = $w->network->send('GET', "https://sorben.example/sorben/mulink/api?path=cases/{$case->id}", '', ['Authorization' => 'Bearer ' . $app['token']]);
        self::assertSame(404, $r->status, \substr($r->body, 0, 300));
    }

    /** Dateien sind nur über den eigenen Vorgang abrufbar. */
    public function testKnownDigestOpensNoFile(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $content = 'Streng vertraulich';
        $digest = $b->blobs()->store($content, 'text/plain');
        $milan = World::figure($b, $sb, 'Milan');
        $app = $b->apps()->create($sb, $milan, 'Fremd', ['*'], []);
        $clara = World::figure($a, $na, 'Clara');
        $body = Codec::json(['type' => 'document.delivery', 'parties' => ['recipient' => [$clara->address]], 'data' => ['kind' => 'other', 'name' => 'x', 'text' => 'x', 'annexes' => [['name' => 'x.txt', 'mediaType' => 'text/plain', 'size' => 1, 'digest' => $digest]]]]);
        $r = $w->network->send('POST', 'https://sorben.example/sorben/mulink/api?path=cases', $body, ['Authorization' => 'Bearer ' . $app['token'], 'Content-Type' => 'application/json']);
        self::assertSame(['invalid_data', 'annexes'], [\json_decode($r->body, true)['error']['code'], \json_decode($r->body, true)['error']['details']['field']], $r->body);
    }

    /** `POST cases` mit einer schon benutzten Schrittkennung gibt den fremden Vorgang zurück. */
    public function testKnownStepIdOpensNoCase(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $clara = World::figure($a, $na, 'Clara');
        $milan = World::figure($b, $sb, 'Milan');
        $office = World::office($b, $sb, 'Einwanderungsamt', 'Leitung', $milan, ['*']);
        $case = $a->cases()->open($na, Actor::figure($clara), 'visa.application', $clara->id, ['authority' => [$a->entities()->resolve($office->address)->id]], ['purpose' => 'Geheimer Besuch', 'arrival' => '2031-01-10']);
        $w->run();
        $step = (string)$b->db->value('SELECT step_id FROM {case_entry} WHERE case_id = ?', [$case->id]);
        $outsider = World::figure($b, $sb, 'Fremd');
        $app = $b->apps()->create($sb, $outsider, 'Bot', ['mail.send'], []);
        $r = $w->network->send('POST', 'https://sorben.example/sorben/mulink/api?path=cases', Codec::json(['type' => 'visa.application', 'step' => $step]), ['Authorization' => 'Bearer ' . $app['token'], 'Content-Type' => 'application/json']);
        self::assertStringNotContainsString('Geheimer Besuch', $r->body);
    }

    /** Wer nur Ämter besetzen darf, entmachtet auch niemanden, der mehr darf. */
    public function testNobodyRemovesScopesTheyDoNotHave(): void
    {
        [, $a, $na] = $this->two();
        $chancellor = World::figure($a, $na, 'Clara');
        $officer = World::figure($a, $na, 'Rolf');
        $home = $a->entities()->local($na->entityId());
        $office = $a->authority()->createPosition($na, $home, 'Kanzlerin', ['*']);
        $a->authority()->appoint($na, $office, $chancellor, Actor::system());
        $a->authority()->grant($na, $home, $officer, 'Personalreferat', ['office.manage', 'mail.send'], Actor::system());
        $mandate = (string)$a->db->value('SELECT id FROM {mandate} WHERE holder_id = ?', [$chancellor->id]);
        $browser = new Browser($a, $na, new TestSession('konto-rolf'));
        $browser->get('behoerden/' . $home->id);
        $browser->post('behoerden/' . $home->id, ['_form' => 'end', 'mandate' => $mandate]);
        self::assertStringContainsString('mehr Befugnisse als du', $browser->html);
        foreach (['close' => [], '' => ['title' => 'Bote', 'scopes' => ['mail.send']]] as $form => $values) {
            $browser->post("behoerden/{$home->id}/aemter/{$office}", ['_form' => $form] + $values);
            self::assertStringContainsString('mehr Befugnisse als du', $browser->html, $form);
        }
        self::assertTrue($a->authority()->may(Actor::figure($chancellor), $home->id, 'diplomacy.recognize'));

        // Ihr eigenes Amt gibt die Kanzlerin jederzeit ab.
        $browser = new Browser($a, $na, new TestSession('konto-clara'));
        $browser->post('behoerden/' . $home->id, ['_form' => 'end', 'mandate' => $mandate]);
        self::assertFalse($a->authority()->may(Actor::figure($chancellor), $home->id, 'diplomacy.recognize'));
    }
}
