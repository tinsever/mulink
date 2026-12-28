<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Credentials\Credentials;
use MuLink\Crypto\Jws;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Federation\State;
use MuLink\Support\Codec;
use MuLink\Support\UserError;
use MuLink\Tests\Support\World;

/** Ausweise gibt der Staat aus. Eine Firma, die wie ein Amt heißt, ist keines. */
final class OfficialPaperTest extends AttackCase
{
    /** Nachweis, wie ihn der Server eines Angreifers unterschreibt. @param array<string, mixed> $issuer */
    private static function paper(Node $node, State $from, Entity $issuer, Entity $subject, string $kind, array $more = [], array $rest = []): string
    {
        return $node->states()->sign($from, Jws::CREDENTIAL, [
            ...$rest, 'mulink' => '1.0', 'id' => Codec::uuid(), 'kind' => $kind, 'title' => 'Personalausweis', 'issuer' => $more + ['state' => $from->id, 'id' => $issuer->id, 'name' => $issuer->name],
            'subject' => ['id' => $subject->id, 'name' => $subject->name], 'claims' => new \stdClass(), 'validFrom' => '2026-01-01', 'issuedAt' => $node->clock->iso(),
        ]);
    }

    private static function page(Node $node, State $state, string $code): string
    {
        $visitor = self::visitor($node, $state, null);
        $visitor->get('nachweise/pruefen');

        return \trim((string)\preg_replace('/\s+/', ' ', \strip_tags($visitor->submit('Prüfen', ['code' => $code]))));
    }

    public function testOnlyAuthoritiesIssueOfficialPapers(): void
    {
        [, $a, $na, $b, $sb] = $this->two();
        $mallory = World::figure($a, $na, 'Mallory');
        $victim = World::figure($a, $na, 'Opfer');
        $company = $a->entities()->create($na, 'company', 'Meldeamt Navaria');
        $a->authority()->appoint($na, $a->authority()->createPosition($na, $company, 'Inhaberin', ['*']), $mallory, Actor::system());
        $player = self::visitor($a, $na, 'konto-mallory');
        $html = $player->get('nachweise/ausstellen');
        foreach (Credentials::OFFICIAL as $kind) {
            self::assertStringNotContainsString('value="' . $kind . '"', $html);
            foreach ([$company, $mallory] as $issuer) {
                try {
                    $a->credentials()->issue($na, Actor::figure($mallory), $issuer, $victim, $kind, 'Personalausweis', []);
                    self::fail("{$kind} von {$issuer->name}");
                } catch (UserError $e) {
                    self::assertStringContainsString('Behörden', $e->getMessage());
                }
            }
        }
        $office = $a->entities()->create($na, 'institution', 'Meldeamt');
        $id = $a->credentials()->issue($na, Actor::system(), $office, $victim, 'identity', 'Personalausweis', []);
        $page = self::page($a, $na, $a->credentials()->get($na, $id)['jws']);
        self::assertStringContainsString('Echt und gültig', $page);
        self::assertStringNotContainsString('keine Behörde', $page);

        // Der Titel ist frei. Deshalb steht auf der Prüfseite, wer da bescheinigt.
        $id = $a->credentials()->issue($na, Actor::figure($mallory), $company, $victim, 'certificate', 'Personalausweis der Republik Navaria', []);
        $jws = $a->credentials()->get($na, $id)['jws'];
        foreach ([[$a, $na], [$b, $sb]] as [$node, $state]) {
            $page = self::page($node, $state, $jws);
            self::assertStringContainsString('Meldeamt Navaria (Unternehmen, keine Behörde)', $page);
            self::assertStringContainsString('hat keine Behörde ausgestellt', $page);
        }
    }

    public function testForeignPapersNameTheirRealIssuer(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $milan = World::figure($b, $sb, 'Milan');
        $company = $a->entities()->create($na, 'company', 'Passamt');
        $deliver = static fn (string $jws): array => self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'credential.issue', ['credential' => $jws])));
        $receipt = $deliver(self::paper($a, $na, $company, $milan, 'passport', ['kind' => 'company']));
        self::assertSame(['rejected', 'invalid_data'], [$receipt['status'], $receipt['error']['code']]);

        // Fehlt die Art, wie in älteren Fassungen, hilft das Profil des Ausstellers.
        $jws = self::paper($a, $na, $company, $milan, 'passport');
        self::assertSame('accepted', $deliver($jws)['status']);
        self::assertNull($b->credentials()->issuerKind(Jws::parse($jws, Jws::CREDENTIAL)->payload));
        $page = self::page($b, $sb, $jws);
        self::assertStringContainsString('Das ist kein amtlicher Nachweis', $page);
        self::assertStringContainsString('Passamt (Unternehmen, keine Behörde)', $page);
        self::assertFalse($b->credentials()->verify($sb, $jws)['official']);

        // Ist der Staat nicht zu erreichen, bleibt die Frage offen und steht auch so da.
        $other = $a->entities()->create($na, 'company', 'Visastelle');
        $w->network->down['navaria.example'] = true;
        self::assertStringContainsString('Art des Ausstellers unbekannt', self::page($b, $sb, self::paper($a, $na, $other, $milan, 'visa')));
    }

    /** @return array<string, array{string, string, string}> */
    public static function casePapers(): array
    {
        return ['Pass von einer Firma' => ['company', 'passport', 'invalid_data'], 'Akkreditierung von einer Firma' => ['company', 'accreditation', 'invalid_data'], 'Pass von einer Behörde' => ['institution', 'passport', 'accepted'], 'Zeugnis von einer Firma' => ['company', 'certificate', 'accepted']];
    }

    /** Eine eigene Vorgangsart macht aus einer Firma kein Amt. */
    #[\PHPUnit\Framework\Attributes\DataProvider('casePapers')]
    public function testACaseDoesNotTurnACompanyIntoAnAuthority(string $issuer, string $kind, string $expected): void
    {
        [, $a, $na, $b, $sb] = $this->two();
        $milan = World::figure($b, $sb, 'Milan');
        $office = $a->entities()->create($na, $issuer, 'Passamt');
        $type = [
            'type' => 'navaria.example:ausgabe', 'version' => 1, 'title' => 'Ausgabe', 'roles' => ['amt' => ['title' => 'Amt'], 'inhaber' => ['title' => 'Inhaber']], 'opener' => 'amt', 'host' => 'inhaber',
            'states' => ['fertig' => ['title' => 'Ausgegeben', 'final' => true]],
            'actions' => ['open' => ['title' => 'Ausgeben', 'to' => 'fertig', 'issues' => ['kind' => $kind, 'title' => 'Personalausweis', 'subject' => 'inhaber']]],
        ];
        $case = Codec::uuid();
        $step = self::step($a, $na, [
            'case' => $case, 'type' => $type['type'], 'action' => 'open', 'role' => 'amt', 'party' => $office->id, 'title' => 'Ausgabe', 'definition' => $type,
            'parties' => ['amt' => [['state' => $na->id] + $office->reference()], 'inhaber' => [['state' => $sb->id] + $milan->reference()]],
            'data' => ['credential' => self::paper($a, $na, $office, $milan, $kind, ['kind' => $issuer], ['case' => $case])],
        ]);
        $receipt = self::receipt($b->messenger()->accept($sb, self::message($a, $na, $sb->id, 'case.step', ['step' => $a->states()->sign($na, Jws::STEP, $step)])));
        self::assertSame($expected, $receipt['error']['code'] ?? $receipt['status'], \json_encode($receipt));
    }
}
