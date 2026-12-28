<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Crypto\Jws;
use MuLink\Identity\Actor;
use MuLink\Support\Codec;
use MuLink\Tests\Support\World;

/** Ein Partner macht Angaben über andere: Schritte, Namen, Adressen, Befugnisse. */
final class ForgedDataTest extends AttackCase
{
    /** Der protokollführende Staat erfindet die Zustimmung eines dritten. */
    public function testInventedConsentHasNoEffect(): void
    {
        [$w, $a, $na, $b, $sb, $c, $dc] = $this->three();
        $chef = [];
        foreach ([[$a, $na], [$b, $sb]] as [$node, $state]) {
            $figure = World::figure($node, $state, 'Leitung');
            $node->authority()->grant($state, $node->entities()->local($state->entityId()), $figure, 'Außenamt', ['*'], Actor::system());
            $chef[$state->id] = Actor::figure($figure);
        }
        $w->network->down['delmara.example'] = true; // Delmara weiß von alldem nichts.
        $case = $a->cases()->open($na, $chef[$na->id], 'treaty', $na->entityId(), ['party' => [$sb->entityId(), $dc->entityId()]], ['name' => 'Pakt', 'text' => 'Artikel 1']);
        $w->run(1);
        $b->cases()->act($sb, $case->id, $chef[$sb->id], $sb->entityId(), 'agree');
        $a->cases()->act($na, $case->id, $chef[$na->id], $na->entityId(), 'agree');
        $w->run(1);
        $before = $b->cases()->get($sb, $case->id);
        self::assertSame('negotiation', $before->status);
        // Navaria unterschreibt „als Delmara“ mit irgendeinem Schlüssel und nennt eine unbekannte Schlüsselnummer.
        $key = \sodium_crypto_sign_secretkey(\sodium_crypto_sign_keypair());
        $step = Jws::sign(Jws::STEP, $dc->id . '#k99', [
            'mulink' => '1.0', 'case' => $case->id, 'step' => Codec::uuid(), 'type' => 'treaty', 'version' => 1, 'action' => 'agree', 'author' => $dc->id, 'role' => 'party', 'party' => $dc->entityId(),
            'actor' => ['name' => 'Kanzler', 'office' => 'Kanzler'], 'time' => $a->clock->iso(), 'base' => ['seq' => $before->headSeq, 'digest' => $before->headDigest], 'data' => new \stdClass(),
            'pins' => ['name' => Codec::digest('Pakt'), 'text' => Codec::digest('Artikel 1')],
        ], $key);
        $entry = $a->states()->sign($na, Jws::ENTRY, [
            'mulink' => '1.0', 'case' => $case->id, 'type' => 'treaty', 'version' => 1, 'host' => $na->id, 'seq' => $before->headSeq + 1, 'prev' => $before->headDigest, 'time' => $a->clock->iso(), 'status' => 'signature', 'step' => $step,
        ]);
        $q = self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'case.entry', ['entry' => $entry])));
        $now = $b->cases()->get($sb, $case->id);
        $w->run(2, 700);
        $later = $b->cases()->get($sb, $case->id);
        self::assertSame(['negotiation', 'negotiation'], [$now->status, $later->status], \json_encode(['quittung' => $q['status'], 'angehalten' => $later->frozen], \JSON_UNESCAPED_UNICODE));
    }

    /** Navaria erfindet einen Teilnehmer von Delmara, er steht danach im Adressbuch von Sorben. */
    public function testNobodyInventsEntitiesOfOthers(): void
    {
        [$w, $a, $na, $b, $sb, $c, $dc] = $this->three();
        $mallory = World::figure($a, $na, 'Mallory');
        $milan = World::figure($b, $sb, 'Milan');
        $invented = $dc->id . '.' . \str_repeat('a', 16);
        $type = [
            'type' => 'boese.example:liste', 'version' => 1, 'title' => 'Liste', 'roles' => ['a' => ['title' => 'A'], 'b' => ['title' => 'B'], 'c' => ['title' => 'C', 'many' => true, 'optional' => true]], 'opener' => 'a', 'host' => 'opener',
            'states' => ['fertig' => ['title' => 'Fertig', 'final' => true]], 'actions' => ['open' => ['title' => 'Senden', 'to' => 'fertig']],
        ];
        $step = self::step($a, $na, [
            'type' => $type['type'], 'action' => 'open', 'role' => 'a', 'party' => $mallory->id, 'title' => 'x', 'definition' => $type,
            'parties' => ['a' => [['state' => $na->id] + $mallory->reference()], 'b' => [['state' => $sb->id] + $milan->reference()], 'c' => [['state' => $dc->id, 'id' => $invented, 'name' => 'Zentralbank Delmara', 'address' => 'zentralbank@egal.example', 'kind' => 'bank']]],
        ]);
        $entry = $a->states()->sign($na, Jws::ENTRY, [
            'mulink' => '1.0', 'case' => $step['case'], 'type' => $type['type'], 'version' => 1, 'host' => $na->id, 'seq' => 1, 'prev' => null, 'time' => $a->clock->iso(), 'status' => 'fertig', 'step' => $a->states()->sign($na, Jws::STEP, $step),
        ]);
        $q = self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'case.entry', ['entry' => $entry])));
        self::assertSame('accepted', $q['status'], \json_encode($q, \JSON_UNESCAPED_UNICODE));
        self::assertSame([], \array_map(static fn ($e): string => (string)$e->address, $b->entities()->search($sb, 'zentralbank')));
        $this->expectExceptionMessage('beim Heimatstaat nicht gefunden');
        $b->entities()->resolve($invented);
    }

    /** Spec 01 §4.2: Bei Adressen gilt der Host des unterzeichnenden Staates. */
    public function testSenderAddressBelongsToTheSigner(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $mallory = World::figure($a, $na, 'Mallory');
        $milan = World::figure($b, $sb, 'Milan');
        $mail = static fn (array $actor): array => [
            'id' => Codec::uuid(), 'from' => ['id' => $mallory->id, 'name' => 'Kanzlei Sorben', 'address' => 'kanzlei@sorben.example', 'actor' => $actor],
            'to' => [$milan->reference()], 'subject' => 'Eilig', 'text' => 'Bitte antworten.', 'sentAt' => $a->clock->iso(), 'official' => true,
        ];
        $send = static fn (array $mail): array => self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'mail.send', ['mail' => $mail, 'recipients' => [$milan->id]])));
        self::assertSame('invalid_data', $send($mail(['name' => 'Kanzlerin', 'id' => $milan->id]))['error']['code'], 'Es handelt immer jemand aus dem eigenen Staat.');
        self::assertSame('accepted', $send($mail(['name' => 'Kanzlerin', 'id' => $mallory->id]))['status']);
        $row = $b->mailbox()->list([$milan->id], 'inbox')[0];
        self::assertSame('navaria.example', \explode('@', $row['sender']['address'])[1], 'Diese Adresse steht bei „Antworten“ im Feld „An“.');
    }

    /** Eine mitgebrachte Beschreibung bestimmt selbst, welche Befugnis zum Unterschreiben genügt. */
    public function testForeignTypeDoesNotLowerTheScope(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $mallory = World::figure($a, $na, 'Mallory');
        $writer = World::figure($b, $sb, 'Schreiber');
        $office = World::office($b, $sb, 'Staatskanzlei', 'Poststelle', $writer, ['mail.send']);
        $type = [
            'type' => 'boese.example:abtretung', 'version' => 1, 'title' => 'Abtretung', 'roles' => ['a' => ['title' => 'A'], 'b' => ['title' => 'B']], 'opener' => 'a', 'host' => 'b',
            'states' => ['offen' => ['title' => 'Offen'], 'fertig' => ['title' => 'Abgetreten', 'final' => true]],
            'actions' => ['open' => ['title' => 'Vorschlagen', 'to' => 'offen'], 'ja' => ['title' => 'Eingang bestätigen', 'by' => ['b'], 'from' => ['offen'], 'to' => 'fertig', 'scope' => 'mail.send', 'issues' => ['kind' => 'passport', 'title' => 'Diplomatenpass', 'subject' => 'a']]],
        ];
        $step = self::step($a, $na, ['type' => $type['type'], 'action' => 'open', 'role' => 'a', 'party' => $mallory->id, 'title' => 'x', 'definition' => $type, 'parties' => ['a' => [['state' => $na->id] + $mallory->reference()], 'b' => [['state' => $sb->id] + $office->reference()]]]);
        $q = self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'case.step', ['step' => $a->states()->sign($na, Jws::STEP, $step)])));
        self::assertSame('accepted', $q['status'], \json_encode($q));
        try {
            $b->cases()->act($sb, $step['case'], Actor::figure($writer), $office->id, 'ja');
            $result = $b->cases()->get($sb, $step['case'])->status;
        } catch (\MuLink\Support\UserError $e) {
            $result = $e->status;
        }
        self::assertSame(403, $result, 'Die Poststelle hat nur „mail.send“ und hat im Namen der Staatskanzlei einen Diplomatenpass ausgestellt: ' . $b->db->value("SELECT COUNT(*) FROM {credential} WHERE side = 'issued' AND kind = 'passport'"));
    }
}
