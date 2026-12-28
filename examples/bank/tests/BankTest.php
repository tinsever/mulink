<?php

declare(strict_types=1);

namespace MuLink\Beispiele;

use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Support\UserError;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Bankwelt.php';

/** Die Beispielbank führt ihr eigenes Kontobuch. µLink trägt nur die Vorgänge. */
final class BankTest extends TestCase
{
    private Bankwelt $welt;

    protected function setUp(): void
    {
        $this->welt = new Bankwelt();
    }

    protected function tearDown(): void
    {
        $this->welt->raeumeAuf();
    }

    /** Kontobuch geht auf, nichts ist vergessen, und beide Banken haben denselben Stand mit umgekehrtem Vorzeichen. */
    private static function assertSpiegelgleich(Bankstaat $a, Bankstaat $b, int $schuldet, ?Bankstaat $herausgeber = null): void
    {
        self::assertSame([$schuldet, -$schuldet], [$a->verrechnung($b, $herausgeber ?? $a), $b->verrechnung($a, $herausgeber ?? $a)]);
        foreach ([$a, $b] as $s) {
            self::assertSame([], $s->einstellungen === [] ? [] : $s->bank()->pruefen());
        }
    }

    /** @return array{Bankstaat, Bankstaat} */
    private function zweiApps(): array
    {
        $merow = $this->welt->app('Merow', 'MER');
        $sorben = $this->welt->app('Sorben', 'SOK');
        $merow->nimmt($sorben);
        $sorben->nimmt($merow);
        $this->welt->verbinde($merow, $sorben);
        $this->welt->laeuft($merow, $sorben);

        return [$merow, $sorben];
    }

    public function testMoneyMovesBetweenTwoApps(): void
    {
        [$merow, $sorben] = $this->zweiApps();
        [$ina, $inaKonto] = $merow->kunde('Ina', '100.00');
        [$milan, $milanKonto] = $sorben->kunde('Milan', '50.00');

        // Vorgemerkt ist das Geld sofort, gebucht erst nach der Gutschrift.
        $merow->bank()->ueberweisen($inaKonto, '30,50', 'MER', $milanKonto, 'Hafenfest', $sorben->bank->address, $milan->address);
        self::assertSame([10000, 6950], [$merow->bank()->saldo($inaKonto, 'MER'), $merow->bank()->verfuegbar($inaKonto, 'MER')]);
        $this->welt->laeuft($merow, $sorben);
        self::assertSame([6950, 6950, 3050], [$merow->bank()->saldo($inaKonto, 'MER'), $merow->bank()->verfuegbar($inaKonto, 'MER'), $sorben->bank()->saldo($milanKonto, 'MER')]);
        self::assertSpiegelgleich($merow, $sorben, 3050);

        // Zurück in derselben Währung hebt sich die Schuld teilweise auf.
        $sorben->bank()->ueberweisen($milanKonto, '10', 'MER', $inaKonto, 'Wechselgeld', $merow->bank->address, $ina->address);
        $this->welt->laeuft($merow, $sorben);
        self::assertSpiegelgleich($merow, $sorben, 2050);
        self::assertSame([['amount' => '-30.50'], ['amount' => '10.00']], \array_map(static fn (array $e): array => ['amount' => $e['amount']], \array_slice($merow->bank()->auszug($inaKonto, '2020-01-01', '2100-01-01')['entries'], 1)));

        // Im eigenen Haus braucht es keinen Vorgang.
        [, $jan] = $merow->kunde('Jan');
        $kennung = 'klick-1';
        $merow->bank()->ueberweisen($inaKonto, '5', 'MER', $jan, 'Brot', kennung: $kennung);
        $merow->bank()->ueberweisen($inaKonto, '5', 'MER', $jan, 'Brot', kennung: $kennung);
        self::assertSame(500, $merow->bank()->saldo($jan, 'MER'));
        self::assertSame('', $merow->hinweise() . $sorben->hinweise());
    }

    public function testMoneyMovesToAndFromTheBuiltInLedger(): void
    {
        $merow = $this->welt->app('Merow', 'MER');
        $sorben = $this->welt->eingebaut('Sorben', 'SOK');
        $merow->nimmt($sorben);
        $this->welt->verbinde($merow, $sorben);
        $this->welt->laeuft($merow);
        [$ina, $inaKonto] = $merow->kunde('Ina', '100.00');
        [$milan, $milanKonto] = $sorben->kunde('Milan', '200');

        $sorben->eroeffne('payment.transfer', $milan, ['payerBank' => [$sorben->bank->id], 'payeeBank' => [$merow->bank->address], 'payee' => [$ina->address]], ['amount' => $sorben->geld('80.25'), 'payerAccount' => $milanKonto, 'payeeAccount' => \strtolower($inaKonto), 'purpose' => 'Miete']);
        $this->welt->laeuft($merow);
        self::assertSame([8025, '119.75'], [$merow->bank()->saldo($inaKonto, 'SOK'), $sorben->guthaben($milanKonto, $sorben)]);
        self::assertSpiegelgleich($sorben, $merow, 8025);

        $merow->bank()->ueberweisen($inaKonto, '20.05', 'SOK', $milanKonto, 'Kaution', $sorben->bank->address, $milan->address);
        $this->welt->laeuft($merow);
        self::assertSame([6020, '139.80'], [$merow->bank()->saldo($inaKonto, 'SOK'), $sorben->guthaben($milanKonto, $sorben)]);
        self::assertSpiegelgleich($sorben, $merow, 6020);

        // Sorben gleicht mit eigenem Geld aus. Das bestätigt die Bank-App von selbst.
        $sorben->eroeffne('payment.settlement', $sorben->bank, ['creditorBank' => [$merow->bank->address]], ['amount' => $sorben->geld('60.20'), 'method' => 'reserve']);
        $this->welt->laeuft($merow);
        self::assertSpiegelgleich($sorben, $merow, 0);
        self::assertSame(-6020, $merow->bank()->saldo('RESERVE', 'SOK'));
    }

    /**
     * Ein Tag bei der Bank: Geld geht hinaus, Geld kommt herein, ein Kunde aus einem dritten Staat zahlt, Banken gleichen aus.
     *
     * @param int|null $abbruch nach so vielen Schritten bricht die App von Merow ab und startet neu
     * @return array{array<string, mixed>, int, bool} Kontobuch danach, Zahl der Schritte, ob es einen Abbruch gab
     */
    private function einTag(?int $abbruch): array
    {
        $this->welt = new Bankwelt();
        [$merow, $sorben] = $this->zweiApps();
        $navaria = $this->welt->eingebaut('Navaria', 'NVK');
        $this->welt->verbinde($merow, $navaria);
        $this->welt->verbinde($sorben, $navaria);
        [$ina, $inaKonto] = $merow->kunde('Ina', '100.00');
        [$milan, $milanKonto] = $sorben->kunde('Milan', '100.00');
        [$clara] = $navaria->kunde('Clara');
        $antrag = $navaria->eroeffne('bank.account', $clara, ['bank' => [$merow->bank->address]], ['accountKind' => 'current']);
        $this->welt->laeuft($merow, $sorben);
        $merow->bank()->entscheiden($antrag, 'approve');
        $this->welt->laeuft($merow, $sorben);
        $claraKonto = $navaria->node->cases()->get($navaria->state, $antrag)->value('accountNumber');
        $merow->bank()->einzahlen($claraKonto, '40', 'MER');

        $merow->schritte = 0;
        $merow->abbruchNach = $abbruch;
        $versuche = function (callable $arbeit) use ($merow): void {
            try {
                $arbeit();
            } catch (Abbruch) {
                $merow->abbruchNach = null;
                $arbeit(); // Der nächste Cronjob, oder jemand drückt noch einmal.
            }
        };
        $lauf = function () use ($versuche, $merow, $sorben): void {
            for ($i = 0; $i < 3; $i++) {
                $this->welt->w->run(1, 60);
                $versuche($merow->lauf(...));
                $sorben->lauf();
            }
        };
        $versuche(fn () => $merow->bank()->ueberweisen($inaKonto, '30', 'MER', $milanKonto, 'Hin', $sorben->bank->address, $milan->address, 'k1'));
        $sorben->bank()->ueberweisen($milanKonto, '12', 'SOK', $inaKonto, 'Her', $merow->bank->address, $ina->address);
        $sorben->bank()->ueberweisen($milanKonto, '7', 'SOK', 'FALSCH', 'Verirrt', $merow->bank->address, $ina->address);
        $navaria->eroeffne('payment.transfer', $clara, ['payerBank' => [$merow->bank->address], 'payeeBank' => [$sorben->bank->address], 'payee' => [$milan->address]], ['amount' => $merow->geld('15'), 'payerAccount' => $claraKonto, 'payeeAccount' => $milanKonto, 'purpose' => 'Fremd']);
        $lauf();
        $sorben->bank()->ausgleichen($merow->bank->id, '12', 'SOK', 'reserve');
        $lauf();
        $schritte = $merow->schritte;
        $merow->abbruchNach = null;
        $this->welt->laeuft($merow, $sorben);

        self::assertSpiegelgleich($merow, $sorben, 4500);
        self::assertSpiegelgleich($sorben, $merow, 0, $sorben);
        self::assertSame([7000, 1200, 2500, 4500, 8800], [$merow->bank()->saldo($inaKonto, 'MER'), $merow->bank()->saldo($inaKonto, 'SOK'), $merow->bank()->saldo($claraKonto, 'MER'), $sorben->bank()->saldo($milanKonto, 'MER'), $sorben->bank()->saldo($milanKonto, 'SOK')]);
        self::assertSame([], $merow->kontobuch()['vormerkungen']);
        $buch = $merow->kontobuch();
        $this->welt->raeumeAuf();

        return [$buch, $schritte, $merow->abgebrochen];
    }

    /** Vor jedem Datenbankbefehl und vor und nach jeder Anfrage fällt einmal der Strom aus. Danach steht im Kontobuch dasselbe wie ohne Ausfall. */
    public function testStoppingAnywhereChangesNothing(): void
    {
        [$soll, $schritte] = $this->einTag(null);
        self::assertGreaterThan(50, $schritte);
        // Der Ausfall trifft die App und ihr eigenes Kontobuch. Mit MySQL hinter µLink dauert der Test zehn Minuten statt einer halben, dort genügt jeder siebte Schritt.
        $weite = (string)\getenv('MULINK_TEST_MYSQL') === '' ? 1 : 7;
        for ($n = 0; $n < $schritte; $n += $weite) {
            [$ist, , $abgebrochen] = $this->einTag($n);
            self::assertTrue($abgebrochen, "Schritt {$n}");
            self::assertSame($soll, $ist, "Abbruch nach Schritt {$n}");
        }
    }

    public function testAHoldEndsWithARefusalAndSurvivesAnOutage(): void
    {
        [$merow, $sorben] = $this->zweiApps();
        [, $inaKonto] = $merow->kunde('Ina', '100.00');
        [$milan, $milanKonto] = $sorben->kunde('Milan');
        $frei = fn (): int => $merow->bank()->verfuegbar($inaKonto, 'MER');
        $schicke = fn (string $betrag, string $konto): string => $merow->bank()->ueberweisen($inaKonto, $betrag, 'MER', $konto, 'Test', $sorben->bank->address, $milan->address);

        // Abgelehnt: Das Geld ist wieder frei, niemand hat gebucht.
        $schicke('10', 'GIBTESNICHT');
        self::assertSame(9000, $frei());
        $this->welt->laeuft($merow, $sorben);
        self::assertSame(10000, $frei());
        self::assertSpiegelgleich($merow, $sorben, 0);

        // Sorben ist weg. Der Auftrag bleibt vorgemerkt und kommt später an.
        $this->welt->w->network->down['sorben.example'] = true;
        $schicke('20', $milanKonto);
        $this->welt->laeuft($merow);
        self::assertSame([8000, 10000], [$frei(), $merow->bank()->saldo($inaKonto, 'MER')]);
        $this->welt->w->network->down = [];
        $this->welt->w->run(2, 7200);
        $this->welt->laeuft($merow, $sorben);
        self::assertSame(2000, $sorben->bank()->saldo($milanKonto, 'MER'));
        self::assertSpiegelgleich($merow, $sorben, 2000);

        // Noch einmal weg. Diesmal zieht die Bank zurück. Frei ist das Geld erst, wenn Sorben bestätigt, dass der Auftrag nie galt.
        $this->welt->w->network->down['sorben.example'] = true;
        $schicke('30', $milanKonto);
        $this->welt->laeuft($merow);
        $offen = \array_column($merow->bank()->lage()['vorgaenge'], 'id')[0];
        $merow->bank()->zurueckziehen($offen);
        $this->welt->laeuft($merow);
        self::assertSame(5000, $frei());
        $this->welt->w->network->down = [];
        $this->welt->w->run(2, 7200);
        $this->welt->laeuft($merow, $sorben);
        self::assertSame(8000, $frei());
        self::assertSpiegelgleich($merow, $sorben, 2000);

        // Der eigene Server ist weg: Die Bank nimmt weiter Aufträge an, und der Lauf meldet die Störung.
        $this->welt->w->network->down['merow.example'] = true;
        $schicke('1', $milanKonto);
        self::assertFalse($merow->lauf());
        self::assertSame('Der Server deines Staates ist nicht erreichbar.', $merow->bank()->lage()['stoerung']);
        self::assertSame(7900, $frei());
        $this->welt->w->network->down = [];
        $this->welt->laeuft($merow, $sorben);
        self::assertSpiegelgleich($merow, $sorben, 2100);
    }

    /** Die Antwort geht verloren, und beim zweiten Versuch lehnt der Server ab. Der Vorgang läuft trotzdem und muss gebucht werden. */
    public function testARefusedRetryDoesNotReleaseMoneyThatIsAlreadyMoving(): void
    {
        [$merow, $sorben] = $this->zweiApps();
        [$ina, $inaKonto] = $merow->kunde('Ina', '100.00');
        [$milan, $milanKonto] = $sorben->kunde('Milan');
        $merow->bank()->ueberweisen($inaKonto, '10', 'MER', $milanKonto, 'Test', $sorben->bank->address, $milan->address);
        $erst = true;
        $merow->nachAntwort = static function (string $methode, string $ziel) use (&$erst): array|false|null {
            if ($methode === 'GET') {
                return null;
            }
            [$war, $erst] = [$erst, false];

            return $war ? false : [404, '{"error":{"code":"not_found","message":"Diesen Empfänger gibt es nicht mehr.","temporary":false}}'];
        };
        self::assertFalse($merow->lauf());
        self::assertSame(9000, $merow->bank()->verfuegbar($inaKonto, 'MER'));
        self::assertTrue($merow->lauf());
        self::assertFalse($erst);
        self::assertSame([9000, ''], [$merow->bank()->verfuegbar($inaKonto, 'MER'), $merow->hinweise()]);
        // Kommt statt der Absage „später“, findet die Bank ihren Vorgang über die Meldungen und merkt nichts doppelt vor.
        $merow->bank()->ueberweisen($inaKonto, '5', 'MER', $milanKonto, 'Test', $sorben->bank->address, $milan->address);
        $erst = true;
        $merow->nachAntwort = static function (string $methode, string $ziel) use (&$erst): array|false|null {
            if ($methode === 'GET') {
                return null;
            }
            [$war, $erst] = [$erst, false];

            return $war ? false : [503, '{"error":{"code":"unavailable","message":"Sorben antwortet gerade nicht.","temporary":true}}'];
        };
        self::assertFalse($merow->lauf());
        self::assertTrue($merow->lauf());
        self::assertSame([8500, 0], [$merow->bank()->verfuegbar($inaKonto, 'MER'), $merow->bank()->lage()['offen']]);
        $merow->nachAntwort = null;
        $this->welt->laeuft($merow, $sorben);
        self::assertSpiegelgleich($merow, $sorben, 1500);

        // Handelt die Kundin nicht mehr, geht nichts Neues hinaus, und das Geld ist gleich wieder frei.
        $merow->node->entities()->setStatus($ina, 'retired');
        $merow->bank()->ueberweisen($inaKonto, '10', 'MER', $milanKonto, 'Test', $sorben->bank->address, $milan->address);
        self::assertTrue($merow->lauf());
        self::assertSame(8500, $merow->bank()->verfuegbar($inaKonto, 'MER'));
        self::assertStringContainsString('ist geschlossen und handelt nicht mehr', $merow->hinweise());
    }

    /** @return array{Bankstaat, Bankstaat, Bankstaat, Entity, string, Entity, string} */
    private function kontoImAusland(string $guthaben): array
    {
        [$merow, $sorben] = $this->zweiApps();
        $navaria = $this->welt->eingebaut('Navaria', 'NVK');
        $this->welt->verbinde($merow, $navaria);
        $this->welt->verbinde($sorben, $navaria);
        [$milan, $milanKonto] = $sorben->kunde('Milan');
        [$clara] = $navaria->kunde('Clara');
        $antrag = $navaria->eroeffne('bank.account', $clara, ['bank' => [$merow->bank->address]], ['accountKind' => 'current']);
        $this->welt->laeuft($merow, $sorben);
        self::assertStringContainsString('Clara möchte ein Konto', $merow->hinweise());
        $merow->bank()->entscheiden($antrag, 'approve');
        $this->welt->laeuft($merow, $sorben);
        $konto = $navaria->node->cases()->get($navaria->state, $antrag)->value('accountNumber');
        $merow->bank()->einzahlen($konto, $guthaben, 'MER');

        return [$merow, $sorben, $navaria, $clara, $konto, $milan, $milanKonto];
    }

    public function testOnlyTheBanksOwnReleaseMovesMoneyOfForeignCustomers(): void
    {
        [$merow, $sorben, $navaria, $clara, $konto, $milan, $milanKonto] = $this->kontoImAusland('50');
        [, $inaKonto] = $merow->kunde('Ina', '100.00');
        $zahle = fn (string $betrag, string $von): string => $navaria->eroeffne('payment.transfer', $clara, ['payerBank' => [$merow->bank->address], 'payeeBank' => [$sorben->bank->address], 'payee' => [$milan->address]], ['amount' => $merow->geld($betrag), 'payerAccount' => $von, 'payeeAccount' => $milanKonto, 'purpose' => 'Fremd']);

        $gut = $zahle('20', $konto);
        $this->welt->laeuft($merow, $sorben);
        self::assertSame(['completed', 3000], [$merow->stand($gut), $merow->bank()->saldo($konto, 'MER')]);
        self::assertSpiegelgleich($merow, $sorben, 2000);

        // Zu wenig Geld, fremdes Konto, unbekanntes Konto: Die Bank verweigert, und niemand bucht.
        $schlecht = [$zahle('30.01', $konto), $zahle('5', $inaKonto), $zahle('5', 'GIBTESNICHT')];
        $this->welt->laeuft($merow, $sorben);
        self::assertSame(['declined', 'declined', 'declined'], \array_map($merow->stand(...), $schlecht));
        self::assertSame([3000, 10000], [$merow->bank()->saldo($konto, 'MER'), $merow->bank()->saldo($inaKonto, 'MER')]);

        // Zwei Aufträge zusammen sind zu viel: Der erste ist vorgemerkt, der zweite scheitert.
        $paar = [$zahle('20', $konto), $zahle('20', $konto)];
        $this->welt->laeuft($merow, $sorben);
        $staende = \array_map($merow->stand(...), $paar);
        \sort($staende);
        self::assertSame(['completed', 'declined'], $staende);
        self::assertSpiegelgleich($merow, $sorben, 4000);
    }

    /** Sorben schreibt gut, ohne auf die Freigabe zu warten. */
    public function testACreditWithoutReleaseIsNeverBooked(): void
    {
        [$merow, $sorben, $navaria, $clara, $konto, $milan, $milanKonto] = $this->kontoImAusland('50');
        $sorben->betruegt();
        $id = $navaria->eroeffne('payment.transfer', $clara, ['payerBank' => [$merow->bank->address], 'payeeBank' => [$sorben->bank->address], 'payee' => [$milan->address]], ['amount' => $merow->geld('50'), 'payerAccount' => $konto, 'payeeAccount' => $milanKonto, 'purpose' => 'Raub']);
        $sorben->handle($id, $sorben->bank, 'credit');
        for ($i = 0; $i < 3; $i++) {
            $this->welt->w->clock->advance(60);
            \array_map(static fn ($node) => $node->run(), $this->welt->w->nodes);
            $merow->lauf();
        }
        $this->welt->w->errors = [];
        self::assertSame([5000, 0], [$merow->bank()->saldo($konto, 'MER'), $merow->bank()->saldo('verrechnung:' . $sorben->bank->id, 'MER')]);
        self::assertSame([], $merow->bank()->pruefen());
        // Nähme der Server den Eintrag doch auf, hielte die App selbst dagegen.
        $ungeprueft = (new \ReflectionMethod($bank = $merow->bank(), 'bucheUeberweisung'))->invoke(...);
        $v = ['id' => $id, 'title' => 'Raub', 'freigegeben' => false, 'data' => ['amount' => $merow->geld('50'), 'payerAccount' => $konto, 'payeeAccount' => $milanKonto, 'purpose' => 'Raub'], 'parties' => $merow->node->cases()->get($merow->state, $id)->parties];
        $ungeprueft($bank, $v, 2);
        self::assertSame(5000, $merow->bank()->saldo($konto, 'MER'));
        self::assertStringContainsString('Deine Bank hat die Zahlung nie freigegeben', $merow->hinweise());
    }

    public function testTheLimitCountsForTheWholeState(): void
    {
        [$merow, $sorben] = $this->zweiApps();
        [$ina, $inaKonto] = $merow->kunde('Ina');
        $merow->einstellungen['limits'][$sorben->state->id] = ['SOK' => '100.00'];
        $zweite = $sorben->node->entities()->create($sorben->state, 'institution', 'Zweitbank');
        $sorben->node->modules()->find('bank')->banks()->create($sorben->state, $zweite);
        [$milan] = $sorben->kunde('Milan');
        $sende = fn (Entity $bank, string $betrag, array $geld = []): string => $sorben->eroeffne('payment.transfer', $milan, ['payerBank' => [$bank->id], 'payeeBank' => [$merow->bank->address], 'payee' => [$ina->address]], ['amount' => $geld + $sorben->geld($betrag), 'payerAccount' => 'X', 'payeeAccount' => $inaKonto, 'purpose' => 'Test']);

        // Sorben bucht hier nicht mit. Es geht nur darum, was Merow annimmt.
        $ids = [$sende($sorben->bank, '60'), $sende($zweite, '41'), $sende($zweite, '40'), $sende($zweite, '0.01')];
        $this->welt->w->run(3, 60);
        $merow->lauf();
        self::assertSame(['completed', 'rejected', 'completed', 'rejected'], \array_map($merow->stand(...), $ids));
        self::assertSame([10000, 10000], [$merow->bank()->schulden($sorben->state->id, 'SOK'), $merow->bank()->saldo($inaKonto, 'SOK')]);

        // Dasselbe Kürzel aus einem anderen Staat ist anderes Geld. Zu viele Nachkommastellen und null sind keine Beträge.
        $ids = [$sende($sorben->bank, '1', ['amount' => '1', 'currency' => 'MER', 'issuer' => $sorben->state->id]), $sende($sorben->bank, '0.001'), $sende($sorben->bank, '0')];
        $this->welt->w->run(3, 60);
        $merow->lauf();
        $this->welt->w->run(1, 60);
        self::assertSame(['rejected', 'rejected'], \array_map($merow->stand(...), \array_slice($ids, 0, 2)));
        self::assertSame('_rejected', $sorben->stand($ids[2]));
        self::assertSame(10000, $merow->bank()->saldo($inaKonto, 'SOK'));

        // Ohne Limit für einen Staat nimmt die Bank nichts an.
        $merow->einstellungen['limits'] = [];
        $id = $sende($sorben->bank, '0.01');
        $this->welt->w->run(3, 60);
        $merow->lauf();
        self::assertSame('rejected', $merow->stand($id));
    }

    public function testSettlementsNeverExceedTheClaim(): void
    {
        [$merow, $sorben] = $this->zweiApps();
        [, $inaKonto] = $merow->kunde('Ina', '500.00');
        [$milan, $milanKonto] = $sorben->kunde('Milan', '500.00');
        $merow->bank()->ueberweisen($inaKonto, '200', 'MER', $milanKonto, 'Test', $sorben->bank->address, $milan->address);
        $this->welt->laeuft($merow, $sorben);
        self::assertSpiegelgleich($merow, $sorben, 20000);

        // Mehr als die Schuld bietet die eigene App nicht an, auch nicht in zwei Teilen.
        $merow->bank()->ausgleichen($sorben->bank->id, '150', 'MER', 'reserve');
        try {
            $merow->bank()->ausgleichen($sorben->bank->id, '51', 'MER', 'reserve');
            self::fail('So viel schuldet die Bank nicht mehr.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('So viel schuldet', $e->getMessage());
        }
        $this->welt->laeuft($merow, $sorben);
        self::assertSpiegelgleich($merow, $sorben, 5000);

        // An der App vorbei angeboten: zu viel, dann zweimal dasselbe. Sorben nimmt nur an, was offen ist.
        $biete = fn (string $betrag): string => $merow->eroeffne('payment.settlement', $merow->bank, ['creditorBank' => [$sorben->bank->address]], ['amount' => $merow->geld($betrag), 'method' => 'reserve']);
        $ids = [$biete('50.01'), $biete('30'), $biete('30')];
        $this->welt->laeuft($merow, $sorben);
        self::assertSame(['refused', 'settled', 'refused'], \array_map($sorben->stand(...), $ids));
        self::assertSpiegelgleich($merow, $sorben, 2000);

    }

    public function testPeopleDecideOnExchangeAndWaiver(): void
    {
        [$merow, $sorben] = $this->zweiApps();
        [, $inaKonto] = $merow->kunde('Ina', '500.00');
        [$milan, $milanKonto] = $sorben->kunde('Milan');
        $merow->bank()->ueberweisen($inaKonto, '20', 'MER', $milanKonto, 'Test', $sorben->bank->address, $milan->address);
        $this->welt->laeuft($merow, $sorben);
        try {
            $merow->bank()->ausgleichen($sorben->bank->id, '15', 'MER', 'exchange', '7.50', 'SOK');
            self::fail('Fremdes Geld hat die Bank noch nicht.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('nicht in Reserve', $e->getMessage());
        }
        $merow->bank()->einzahlen($inaKonto, '10', 'SOK');
        $merow->bank()->ausgleichen($sorben->bank->id, '15', 'MER', 'exchange', '7.50', 'SOK');
        $this->welt->laeuft($merow, $sorben);
        self::assertSpiegelgleich($merow, $sorben, 2000);
        self::assertStringContainsString('schlägt einen Ausgleich vor', $sorben->hinweise());
        $id = \array_column($sorben->bank()->lage()['vorgaenge'], 'id')[0];
        $sorben->bank()->entscheiden($id, 'confirm');
        $this->welt->laeuft($merow, $sorben);
        self::assertSpiegelgleich($merow, $sorben, 500);
        self::assertSame([-250, 750, -750], [$merow->bank()->saldo('RESERVE', 'SOK'), $sorben->bank()->saldo('TAUSCH', 'SOK'), $sorben->bank()->saldo('RESERVE', 'SOK')]);

        $merow->bank()->ausgleichen($sorben->bank->id, '5', 'MER', 'waiver');
        $this->welt->laeuft($merow, $sorben);
        $sorben->bank()->entscheiden(\array_column($sorben->bank()->lage()['vorgaenge'], 'id')[0], 'confirm');
        $this->welt->laeuft($merow, $sorben);
        self::assertSpiegelgleich($merow, $sorben, 0);
    }

    public function testStatementsAndClosing(): void
    {
        [$merow, $sorben, $navaria, $clara, $konto, $milan, $milanKonto] = $this->kontoImAusland('50');
        $antrag = \array_column(\array_filter($merow->bank()->lage()['vorgaenge'], static fn (array $v): bool => $v['art'] === 'bank.account'), 'id')[0];
        $navaria->handle($antrag, $clara, 'requestStatement', ['requestedFrom' => '2020-01-01', 'requestedTo' => '2100-01-01']);
        $this->welt->laeuft($merow, $sorben);
        $akte = $navaria->node->cases()->get($navaria->state, $antrag)->record;
        self::assertSame([['asset' => 'MER', 'issuer' => $merow->state->id, 'opening' => '0.00', 'closing' => '50.00']], $akte['balances']);
        self::assertSame(['Einzahlung', '50.00'], [$akte['entries'][0]['text'], $akte['entries'][0]['amount']]);
        $anzahl = $merow->node->cases()->get($merow->state, $antrag)->headSeq;
        $this->welt->laeuft($merow, $sorben);
        self::assertSame($anzahl, $merow->node->cases()->get($merow->state, $antrag)->headSeq, 'Ein Auszug je Anfrage.');

        try {
            $merow->bank()->entscheiden($antrag, 'close');
            self::fail('Auf dem Konto ist Geld.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('noch Geld', $e->getMessage());
        }
        // Die Kundin kann es nicht schließen, denn µLink kennt den Stand der App nicht.
        $navaria->handle($antrag, $clara, 'close');
        $this->welt->laeuft($merow, $sorben);
        self::assertSame(['active', 'active'], [$merow->stand($antrag), $navaria->stand($antrag)]);
        self::assertStringContainsString('Nur die Bank kann das Konto schließen', (string)$navaria->node->db->value("SELECT body FROM {notification} WHERE title LIKE 'Nicht angenommen%'"));
        // Schließt ein anderer Zugang der Bank es trotzdem, bleibt das Geld stehen, und die Bank erfährt es.
        $merow->handle($antrag, $merow->bank, 'close');
        $this->welt->laeuft($merow, $sorben);
        self::assertSame(5000, $merow->bank()->saldo($konto, 'MER'));
        self::assertStringContainsString('geschlossen, aber nicht leer', $merow->hinweise());
        $this->expectExceptionMessage('nicht offen');
        $merow->bank()->einzahlen($konto, '1', 'MER');
    }

    /** Ein Bürger will in der Oberfläche von µLink zahlen statt in der Bank. Und falls doch etwas an ihr vorbeiläuft, stimmt ihr Buch. */
    public function testPaymentsPastTheBankAreBookedAndReported(): void
    {
        [$merow, $sorben] = $this->zweiApps();
        [$ina, $inaKonto] = $merow->kunde('Ina', '10.00');
        [, $janKonto] = $merow->kunde('Jan', '100.00');
        [$milan, $milanKonto] = $sorben->kunde('Milan');
        try {
            $merow->node->cases()->open($merow->state, Actor::figure($ina), 'payment.transfer', $ina->id, ['payerBank' => [$merow->bank->id], 'payeeBank' => [$sorben->bank->id], 'payee' => [$milan->id]], ['amount' => $merow->geld('5'), 'payerAccount' => $inaKonto, 'payeeAccount' => $milanKonto, 'purpose' => 'Vorbei']);
            self::fail('Nur die Bank darf beauftragen.');
        } catch (UserError $e) {
            self::assertStringContainsString("nur in der Bank-App, denn sie führt die Konten: https://bank.{$merow->state->address}/", $e->getMessage());
        }
        // Ein zweiter Zugang der Bank kommt daran vorbei, etwa ein altes Programm.
        $zahle = fn (string $betrag, string $konto): string => $merow->eroeffne('payment.transfer', $ina, ['payerBank' => [$merow->bank->id], 'payeeBank' => [$sorben->bank->address], 'payee' => [$milan->address]], ['amount' => $merow->geld($betrag), 'payerAccount' => $konto, 'payeeAccount' => $milanKonto, 'purpose' => 'Vorbei']);

        // Ist die eigene Bank schneller, verweigert sie.
        $id = $zahle('25', $inaKonto);
        $merow->lauf();
        $this->welt->laeuft($merow, $sorben);
        self::assertSame('declined', $merow->stand($id));

        // Ist die andere Bank schneller, steht die Zahlung fest. Der eigene Staat hat sie beauftragt.
        $zahle('25', $inaKonto);
        $zahle('40', $janKonto);
        $sorben->lauf();
        $this->welt->laeuft($sorben, $merow);
        self::assertSame([-1500, 10000, -4000], [$merow->bank()->saldo($inaKonto, 'MER'), $merow->bank()->saldo($janKonto, 'MER'), $merow->bank()->saldo('KLAERUNG', 'MER')], 'Das Konto eines anderen bleibt unberührt.');
        self::assertSpiegelgleich($merow, $sorben, 6500);
        self::assertStringContainsString('ohne Prüfung dieser Bank', $merow->hinweise());
    }

    public function testTheWebhookOnlyWakesTheBank(): void
    {
        [$merow] = $this->zweiApps();
        $zeit = (string)$this->welt->w->clock->now();
        $koerper = '{"state":"x","app":"y","events":[{"id":1,"topic":"case.payment.transfer","data":{"case":"9516014f-6aa8-870b-aa96-6a36d922e127","type":"payment.transfer","action":"credit"}}]}';
        $unterschrift = static fn (string $zeit, string $geheimnis): string => 'sha256=' . \hash_hmac('sha256', "{$zeit}.{$koerper}", $geheimnis);
        $geheimnis = $merow->einstellungen['webhookGeheimnis'];
        self::assertTrue($merow->bank()->klingel($koerper, $zeit, $unterschrift($zeit, $geheimnis)));
        self::assertFalse($merow->bank()->klingel($koerper . ' ', $zeit, $unterschrift($zeit, $geheimnis)));
        self::assertFalse($merow->bank()->klingel($koerper, $zeit, $unterschrift($zeit, 'geraten')));
        self::assertFalse($merow->bank()->klingel($koerper, $zeit, ''));
        $alt = (string)((int)$zeit - 601);
        self::assertFalse($merow->bank()->klingel($koerper, $alt, $unterschrift($alt, $geheimnis)));
        // Auch mit richtiger Unterschrift bucht der Inhalt nichts.
        $vorher = $merow->kontobuch();
        $merow->lauf();
        self::assertSame($vorher, $merow->kontobuch());
    }

    /** Zwanzig Aufträge zugleich, jeder als eigener Prozess. Das Geld reicht für fünf. */
    public function testParallelOrdersCannotSpendTheSameMoney(): void
    {
        [$merow, $sorben] = $this->zweiApps();
        [, $inaKonto] = $merow->kunde('Ina', '50.00');
        [$milan, $milanKonto] = $sorben->kunde('Milan');
        $datei = \dirname($merow->einstellungen['datenbank']) . '/einstellungen.json';
        \file_put_contents($datei, \json_encode(['datenbank' => 'bank.sqlite'] + $merow->einstellungen, \JSON_THROW_ON_ERROR));
        $prozesse = [];
        for ($i = 0; $i < 20; $i++) {
            $prozesse[] = [\proc_open([\PHP_BINARY, \dirname(__DIR__) . '/bank.php', "--einstellungen={$datei}", 'ueberweisen', $inaKonto, '10', 'MER', $milanKonto, 'Test', $sorben->bank->address, $milan->address], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre), $rohre];
        }
        $gut = 0;
        foreach ($prozesse as [$prozess, $rohre]) {
            $fehler = \stream_get_contents($rohre[2]);
            $code = \proc_close($prozess);
            self::assertSame($code === 0 ? '' : "Das Guthaben reicht nicht.\n", $fehler);
            $gut += (int)($code === 0);
        }
        self::assertSame(5, $gut);
        self::assertSame(0, $merow->bank()->verfuegbar($inaKonto, 'MER'));
        $this->welt->laeuft($merow, $sorben);
        self::assertSame(5000, $sorben->bank()->saldo($milanKonto, 'MER'));
        self::assertSpiegelgleich($merow, $sorben, 5000);
    }

    /** Zwei Läufe lesen denselben Eintrag, und der zweite schreibt erst, wenn der erste fertig ist. */
    public function testTwoRunsAtOnceBookOnce(): void
    {
        [$merow, $sorben] = $this->zweiApps();
        [$ina, $inaKonto] = $merow->kunde('Ina');
        [$milan, $milanKonto] = $sorben->kunde('Milan', '100.00');
        $sorben->bank()->ueberweisen($milanKonto, '10', 'SOK', $inaKonto, 'Test', $merow->bank->address, $ina->address);
        $sorben->lauf();
        $sorben->lauf();
        $id = \array_column($sorben->bank()->lage()['vorgaenge'], 'id')[0];
        $dabei = 0;
        $merow->nachAntwort = function (string $methode, string $ziel) use ($merow, &$dabei, $id): ?bool {
            // Mitten in jedem Lesen des Vorgangs arbeitet ein zweiter Lauf, ohne sich um die Sperrdatei zu kümmern.
            if ($methode === 'GET' && \str_contains($ziel, "path=cases/{$id}") && $dabei++ < 5) {
                (new \ReflectionMethod($bank = $merow->bank(), 'lies'))->invoke($bank, $id);
                (new \ReflectionMethod($bank, 'sende'))->invoke($bank);
            }

            return null;
        };
        $this->welt->laeuft($merow, $sorben);
        self::assertGreaterThan(1, $dabei);
        self::assertSame(1000, $merow->bank()->saldo($inaKonto, 'SOK'));
        self::assertSpiegelgleich($sorben, $merow, 1000);
        // Selbst wenn der Lesestand verloren geht, bucht derselbe Eintrag nicht noch einmal.
        (new \PDO('sqlite:' . $merow->einstellungen['datenbank']))->exec("DELETE FROM vorgang; UPDATE merker SET wert = '0' WHERE name IN ('meldung', 'ganz')");
        self::assertTrue($merow->lauf());
        self::assertSame(1000, $merow->bank()->saldo($inaKonto, 'SOK'));
        // Wer die Sperre nicht bekommt, arbeitet nicht.
        $sperre = \fopen($merow->einstellungen['datenbank'] . '.sperre', 'c');
        \flock($sperre, \LOCK_EX);
        self::assertFalse($merow->lauf());
    }

    public function testExchangeIsExactAndNeverProfitable(): void
    {
        [$merow] = $this->zweiApps();
        [, $inaKonto] = $merow->kunde('Ina', '100.00');
        $merow->einstellungen['kurse'] = [['von' => 'MER', 'nach' => 'SOK', 'kurs' => '0.3333'], ['von' => 'SOK', 'nach' => 'MER', 'kurs' => '3.0003']];
        self::assertSame('3.33', $merow->bank()->umtauschen($inaKonto, '10', 'MER', 'SOK'));
        self::assertSame('9.99', $merow->bank()->umtauschen($inaKonto, '3.33', 'SOK', 'MER'));
        self::assertSame([9999, 0, []], [$merow->bank()->saldo($inaKonto, 'MER'), $merow->bank()->saldo($inaKonto, 'SOK'), $merow->bank()->pruefen()]);
        foreach ([['0.01', 'zu klein'], ['1000', 'Guthaben'], ['1.005', 'kein Betrag'], ['-5', 'kein Betrag'], ['1e3', 'kein Betrag'], ['0', 'kein Betrag']] as [$betrag, $grund]) {
            try {
                $merow->bank()->umtauschen($inaKonto, $betrag, 'MER', 'SOK');
                self::fail($betrag);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($grund, $e->getMessage());
            }
        }
        $merow->einstellungen['kurse'][1]['kurs'] = '3.0100';
        $this->expectExceptionMessage('bringt Hin- und Hertauschen Gewinn');
        $merow->bank();
    }

    /** Falsche Bank, geänderte Nachkommastellen: Die App rührt das Kontobuch dann nicht an. */
    public function testTheLedgerBelongsToOneBank(): void
    {
        [$merow] = $this->zweiApps();
        $gut = $merow->einstellungen;
        $andere = $merow->node->entities()->create($merow->state, 'institution', 'Zweitbank');
        $merow->einstellungen['bank'] = $andere->address;
        self::assertFalse($merow->lauf());
        self::assertStringContainsString('handelt nicht für', $merow->bank()->lage()['stoerung']);
        $merow->einstellungen['zugangsschluessel'] = $merow->node->apps()->create($merow->state, $andere, 'Zweite App', ['payment.transfer.*'], [])['token'];
        self::assertFalse($merow->lauf());
        self::assertSame('Dieses Kontobuch gehört einer anderen Bank.', $merow->bank()->lage()['stoerung']);
        $merow->einstellungen = $gut;
        self::assertTrue($merow->lauf());
        $merow->einstellungen['waehrungen']['MER']['stellen'] = 0;
        $this->expectExceptionMessage('schon mit anderen Angaben in Gebrauch');
        $merow->bank();
    }
}
