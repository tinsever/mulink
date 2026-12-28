<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Storage\Backup;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Wiederherstellen alter Sicherungen, Schließen und Umziehen von Staaten. */
final class LifecycleTest extends TestCase
{
    private const PASSWORD = 'sehr geheimes Kennwort';

    /** @return array{World, Node, State, Entity, Node, State, Entity, Entity} */
    private function pair(): array
    {
        $w = new World();
        $a = $w->node('navaria.example');
        $b = $w->node('sorben.example');
        $na = $w->state('', 'Navaria', $a);
        $sb = $w->state('', 'Sorben', $b);
        $w->connect($a, $na, $b, $sb);
        $milan = World::figure($b, $sb, 'Milan Horn');

        return [$w, $a, $na, World::figure($a, $na, 'Clara Degen'), $b, $sb, $milan, World::office($b, $sb, 'Einwanderungsamt', 'Leitung', $milan, ['*'])];
    }

    private static function apply(Node $a, State $na, Entity $clara): string
    {
        return $a->cases()->open($na, Actor::figure($clara), 'visa.application', $clara->id, ['authority' => [$a->entities()->resolve('einwanderungsamt@sorben.example')->id]], ['purpose' => 'Urlaub', 'arrival' => '2027-01-10'])->id;
    }

    private static function restore(Node $node, string $file): void
    {
        $node->backup()->restore(Backup::read($file, self::PASSWORD));
    }

    /** Der Staat, der das Protokoll führt, verliert Einträge. Der Partner bringt sie zurück. */
    public function testHostGetsLostEntriesBack(): void
    {
        [$w, $a, $na, $clara, $b, $sb, $milan, $amt] = $this->pair();
        $id = self::apply($a, $na, $clara);
        $file = $b->backup()->export(self::PASSWORD);
        $w->clock->advance(60);
        $b->cases()->act($sb, $id, Actor::figure($milan), $amt->id, 'grant', ['validFrom' => '2026-01-01', 'validUntil' => '2030-12-31']);
        $late = self::apply($a, $na, $clara);
        $w->run();
        self::assertSame('granted', $a->cases()->get($na, $id)->status);

        $w->clock->advance(3600);
        self::restore($b, $file);
        $sb = $b->states()->get($sb->id);
        self::assertSame('submitted', $b->cases()->get($sb, $id)->status);
        $w->run(4, 30);
        self::assertSame('granted', $b->cases()->get($sb, $id)->status);
        self::assertSame('submitted', $b->cases()->get($sb, $late)->status, 'Auch ein seither eröffneter Vorgang kommt zurück.');
        self::assertCount(1, $a->credentials()->list($na, 'held', [$clara->id]));

        // Danach geht es ganz normal weiter.
        $b->cases()->act($sb, $late, Actor::figure($milan), $amt->id, 'grant', ['validFrom' => '2026-01-01', 'validUntil' => '2030-12-31']);
        $b->cases()->act($sb, $id, Actor::figure($milan), $amt->id, 'revoke', ['reason' => 'Falsche Angaben']);
        $w->run(4, 30);
        self::assertSame('granted', $a->cases()->get($na, $late)->status);
        self::assertSame('revoked', $a->cases()->get($na, $id)->status);
        self::assertNull($a->cases()->get($na, $id)->frozen);
        self::assertCount(2, $a->credentials()->list($na, 'held', [$clara->id]));
        self::assertCount(2, $b->credentials()->list($sb, 'issued'));
        self::assertSame([], $w->errors);
    }

    /** Der andere Beteiligte verliert Einträge und holt sie beim protokollführenden Staat. */
    public function testMemberGetsLostEntriesBack(): void
    {
        [$w, $a, $na, $clara, $b, $sb, $milan, $amt] = $this->pair();
        $id = self::apply($a, $na, $clara);
        $file = $a->backup()->export(self::PASSWORD);
        $b->cases()->act($sb, $id, Actor::figure($milan), $amt->id, 'grant', ['validFrom' => '2026-01-01', 'validUntil' => '2030-12-31']);
        $w->run();
        $late = self::apply($a, $na, $clara);
        $w->clock->advance(3600);
        self::restore($a, $file);
        $na = $a->states()->get($na->id);
        self::assertNull($a->cases()->find($na, $late));
        $w->run(4, 30);
        self::assertSame('granted', $a->cases()->get($na, $id)->status);
        self::assertSame('submitted', $a->cases()->get($na, $late)->status);
        self::assertSame([], $w->errors);
    }

    /** Beide Seiten haben seit der Sicherung Verschiedenes festgehalten: Der Vorgang hält an, nichts wird überschrieben. */
    public function testContradictionsStopTheCase(): void
    {
        [$w, $a, $na, $clara, $b, $sb, $milan, $amt] = $this->pair();
        $id = self::apply($a, $na, $clara);
        $w->run();
        $file = $b->backup()->export(self::PASSWORD);
        $b->cases()->act($sb, $id, Actor::figure($milan), $amt->id, 'grant', ['validFrom' => '2026-01-01', 'validUntil' => '2030-12-31']);
        $w->run();
        self::restore($b, $file);
        $sb = $b->states()->get($sb->id);
        // Ehe der Abgleich gelungen ist, vergibt der Staat keine neue Nummer in diesem Vorgang.
        $w->network->down['navaria.example'] = true;
        $refuse = fn () => $b->cases()->act($sb, $id, Actor::figure($milan), $amt->id, 'refuse', ['reason' => 'Doch nicht']);
        try {
            $refuse();
            self::fail('Der Abgleich fehlt noch.');
        } catch (ProtocolError $e) {
            self::assertSame('unavailable', $e->errorCode);
            self::assertStringContainsString('Abgleich mit Navaria', $e->getMessage());
        }
        // Bleibt der Partner einen Tag stumm, geht es ohne ihn weiter.
        $w->clock->advance(86401);
        $refuse();
        $w->run(2, 10);
        $w->network->down['navaria.example'] = false;
        $w->run(6, 3600);
        self::assertSame('granted', $a->cases()->get($na, $id)->status);
        self::assertNotNull($a->cases()->get($na, $id)->frozen);
        self::assertNotNull($b->cases()->get($sb, $id)->frozen);
        self::assertSame([], $w->errors);
    }

    /** Ein Schritt des Partners trifft vor dem Abgleich ein. Er wartet und gilt danach. */
    public function testStepsWaitUntilTheHostHasCaughtUp(): void
    {
        [$w, $a, $na, $clara, $b, $sb, $milan, $amt] = $this->pair();
        $id = self::apply($a, $na, $clara);
        $file = $b->backup()->export(self::PASSWORD);
        $b->cases()->act($sb, $id, Actor::figure($milan), $amt->id, 'ask', ['question' => 'Wo wohnen Sie?']);
        $lost = self::apply($a, $na, $clara);
        $w->run();
        $w->clock->advance(3600);
        self::restore($b, $file);
        $sb = $b->states()->get($sb->id);
        $a->cases()->act($na, $id, Actor::figure($clara), $clara->id, 'answer', ['answer' => 'Im Hotel']);
        $a->cases()->act($na, $lost, Actor::figure($clara), $clara->id, 'withdraw', []);
        // Der Partner meldet sich zuerst, noch weiß der Staat nichts von seinen verlorenen Einträgen.
        $a->messenger()->deliverDue();
        self::assertSame(1, $b->cases()->get($sb, $id)->headSeq);
        self::assertNotNull($a->cases()->get($na, $id)->pending);
        self::assertNotNull($a->cases()->get($na, $lost)->pending);
        $w->run(5, 300);
        self::assertSame(3, $b->cases()->get($sb, $id)->headSeq);
        self::assertSame('withdrawn', $b->cases()->get($sb, $lost)->status);
        foreach ([$id, $lost] as $case) {
            self::assertNull($a->cases()->get($na, $case)->pending);
            self::assertNull($a->cases()->get($na, $case)->frozen);
            self::assertSame($a->cases()->get($na, $case)->headDigest, $b->cases()->get($sb, $case)->headDigest);
        }
        self::assertSame([], $w->errors);
    }

    /** Der Partner hat die Nachricht vom Umzug nie bekommen und findet den neuen Server trotzdem beim ersten Versuch. */
    public function testPartnersFollowAMove(): void
    {
        [$w, $a, $na, $clara, $b, $sb, $milan, $amt] = $this->pair();
        $id = self::apply($a, $na, $clara);
        $w->run();
        $new = $w->node('neu.example');
        self::restore($new, $b->backup()->export(self::PASSWORD));
        $new->db->run("DELETE FROM {message} WHERE type = 'state.updated'");
        $b->states()->setStatus($sb, 'moved', 'neu.example');
        $b->db->run("DELETE FROM {message} WHERE type = 'state.updated'");
        self::assertSame('sorben.example', $a->discovery()->known($sb->id)?->address);

        $a->cases()->act($na, $id, Actor::figure($clara), $clara->id, 'withdraw', []);
        $a->run();
        self::assertSame('neu.example', $a->discovery()->known($sb->id)?->address);
        $w->run(3, 300);
        self::assertSame('withdrawn', $new->cases()->get($new->states()->get($sb->id), $id)->status);
        self::assertSame('submitted', $b->cases()->get($b->states()->get($sb->id), $id)->status);
        self::assertNull($a->cases()->get($na, $id)->pending);
        self::assertSame([], $w->errors);
    }

    public function testClosingAndClosedStates(): void
    {
        [$w, $a, $na, $clara, $b, $sb, $milan, $amt] = $this->pair();
        $id = self::apply($a, $na, $clara);
        $b->cases()->act($sb, $id, Actor::figure($milan), $amt->id, 'grant', ['validFrom' => '2026-01-01', 'validUntil' => '2030-12-31']);
        $b->states()->setStatus($sb, 'closing');
        $w->run();
        self::assertSame('closing', $a->discovery()->known($sb->id)?->status);
        $late = self::apply($a, $na, $clara);
        self::assertSame('submitted', $a->cases()->get($na, $late)->status, 'Bis zum Ende läuft alles weiter.');

        $b->states()->setStatus($b->states()->get($sb->id), 'closed');
        $w->run();
        self::assertSame('closed', $a->discovery()->known($sb->id)?->status);
        try {
            self::apply($a, $na, $clara);
            self::fail('Ein geschlossener Staat nimmt nichts Neues an.');
        } catch (UserError $e) {
            self::assertNotSame('', $e->getMessage());
        }
        // Belege bleiben auch ohne den Server prüfbar.
        $w->network->down['sorben.example'] = true;
        $held = $a->credentials()->get($na, $a->credentials()->list($na, 'held', [$clara->id])[0]['id']);
        $check = $a->credentials()->verify($na, $held['jws']);
        self::assertTrue($check['authentic']);
        self::assertFalse($check['live']);
        self::assertSame([], $w->errors);
    }

    /** Ein bekannter Widerruf bleibt, wer auch immer danach prüft und was der Aussteller danach behauptet. */
    public function testAKnownRevocationStays(): void
    {
        [$w, $a, $na, $clara, $b, $sb, $milan, $amt] = $this->pair();
        $number = $b->credentials()->issue($sb, Actor::system('Test'), $amt, $clara, 'licence', 'Angelschein', []);
        $other = $b->credentials()->issue($sb, Actor::system('Test'), $amt, $clara, 'licence', 'Jagdschein', []);
        $w->run();
        $code = $a->credentials()->get($na, $number, 'held')['jws'];
        $b->credentials()->revoke($sb, Actor::system('Test'), $number, 'Falsche Angaben');
        $w->run();
        self::assertSame('revoked', $a->credentials()->get($na, $number, 'held')['status']);

        // Beim Prüfen entsteht eine zweite Zeile. Sie ist neuer als der Widerruf, sagt über ihn aber nichts.
        $w->clock->advance(60);
        $w->network->down['sorben.example'] = true;
        for ($i = 0; $i < 2; $i++) {
            $check = $a->credentials()->verify($na, $code);
            self::assertSame(['revoked', false, true], [$check['status'], $check['live'], $check['authentic']]);
            $w->clock->advance(60);
        }
        self::assertSame('Falsche Angaben', $a->db->value("SELECT status_reason FROM {credential} WHERE id = ? AND side = 'seen'", [$number]));

        // Der Aussteller überlegt es sich anders. Der Widerruf ist trotzdem endgültig.
        $w->network->down = [];
        $b->db->run("UPDATE {credential} SET status = 'valid' WHERE id = ?", [$number]);
        $check = $a->credentials()->verify($na, $code);
        self::assertSame(['revoked', true], [$check['status'], $check['live']]);
        self::assertStringContainsString('endgültig', \implode(' ', $check['notes']));
        self::assertSame(['revoked'], \array_unique(\array_column($a->db->all('SELECT status FROM {credential} WHERE id = ?', [$number]), 'status')));

        // Der Status gehört zur Nummer: Was beim Prüfen bekannt wurde, gilt auch, wenn der Nachweis erst danach ankommt.
        $a->db->delete('credential', ['id' => $other, 'side' => 'held']);
        $b->db->run("UPDATE {credential} SET status = 'suspended' WHERE id = ?", [$other]);
        $code = $b->credentials()->get($sb, $other, 'issued')['jws'];
        self::assertSame('suspended', $a->credentials()->verify($na, $code)['status']);
        $b->messenger()->send($sb, $na->id, 'credential.issue', ['credential' => $code]);
        $w->run();
        self::assertSame('suspended', $a->credentials()->get($na, $other, 'held')['status']);
        self::assertSame([], $w->errors);
    }
}
