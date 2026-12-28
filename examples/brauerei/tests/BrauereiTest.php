<?php

declare(strict_types=1);

namespace MuLink\Beispiele;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__) . '/brauerei.php';

/** Die Beispielbrauerei verkauft an ein Forum, das alles von Hand macht. */
final class BrauereiTest extends TestCase
{
    private World $w;

    private Node $node;

    private State $navaria;

    private string $ordner;

    private string $schluessel;

    /** Diese Zahl von Antworten geht nach der Verarbeitung verloren. */
    private int $verloren = 0;

    protected function setUp(): void
    {
        // Bestellungen und Rechnungen gehören zum Fachmodul Wirtschaft. Die Stufe „Von Hand“ genügt.
        $this->w = new World([\dirname(__DIR__, 3) . '/modules/bank', \dirname(__DIR__, 3) . '/modules/wisim']);
        $this->node = $this->w->node('navaria.example');
        $this->navaria = $this->w->state('', 'Navaria', $this->node);
        $this->node->modules()->enable($this->navaria, 'wisim');
        $brauerei = $this->node->entities()->create($this->navaria, 'company', 'Brauerei Navhafen');
        $this->schluessel = $this->node->apps()->create($this->navaria, $brauerei, 'Brauautomat', ['trade.order.*', 'trade.invoice.*'], [])['token'];
        $this->ordner = \sys_get_temp_dir() . '/mulink-brauerei-' . \bin2hex(\random_bytes(4));
        \mkdir($this->ordner);
    }

    protected function tearDown(): void
    {
        \array_map(\unlink(...), \glob($this->ordner . '/*') ?: []);
        \rmdir($this->ordner);
    }

    /** @param array<string, mixed> $mehr @return list<string> */
    private function lauf(array $mehr = []): array
    {
        $rufe = function (string $methode, string $pfad, ?array $daten): array {
            $antwort = $this->w->network->send($methode, "https://navaria.example/{$this->navaria->handle}/mulink/api?path={$pfad}", $daten === null ? '' : \json_encode($daten, \JSON_THROW_ON_ERROR), ['Authorization' => 'Bearer ' . $this->schluessel]);
            if ($methode === 'POST' && $this->verloren > 0) {
                $this->verloren--;
                throw new \RuntimeException('Verbindung abgebrochen.');
            }

            return [$antwort->status, \json_decode($antwort->body, true)];
        };
        $einstellungen = $mehr + \json_decode((string)\file_get_contents(\dirname(__DIR__) . '/einstellungen-beispiel.json'), true);
        $brauerei = new \Brauerei($rufe, $einstellungen, $this->ordner . '/lager.json', $this->w->clock->now());
        $brauerei->lauf();
        $this->w->run();

        return $brauerei->protokoll;
    }

    /** @return array{Node, State, Entity} */
    private function forum(): array
    {
        $node = $this->w->node('sorben.example');
        $state = $this->w->state('', 'Sorben', $node);
        $node->modules()->enable($state, 'wisim');
        $this->w->connect($node, $state, $this->node, $this->navaria);

        return [$node, $state, World::figure($node, $state, 'Milan Horn')];
    }

    private function bestelle(Node $node, State $state, Entity $wer, int $kisten, ?string $preis, string $ware = 'Bier'): string
    {
        return $node->cases()->open($state, Actor::figure($wer), 'trade.order', $wer->id, ['seller' => [$node->entities()->resolve('brauerei.navhafen@navaria.example')->id]], [
            'items' => [['name' => $ware, 'quantity' => (string)$kisten, 'unit' => 'Kiste'] + ($preis === null ? [] : ['unitPrice' => ['amount' => $preis, 'currency' => 'NAD', 'issuer' => $this->navaria->id]])],
        ])->id;
    }

    public function testFiveHundredCrates(): void
    {
        [$node, $state, $milan] = $this->forum();
        $wer = Actor::figure($milan);
        $id = $this->bestelle($node, $state, $milan, 500, null);
        $this->lauf();
        self::assertSame('quoted', $node->cases()->get($state, $id)->status);
        self::assertSame('6250.00', $node->cases()->get($state, $id)->value('netTotal')['amount']);
        $node->cases()->act($state, $id, $wer, $milan->id, 'accept');
        $this->w->run();

        // Antworten gehen verloren, der nächste Lauf macht weiter. Es bleibt bei einer Rechnung.
        $this->verloren = 1;
        $this->lauf();
        $this->lauf();
        $rechnungen = $node->cases()->list($state, ['type' => 'trade.invoice']);
        self::assertCount(1, $rechnungen);
        self::assertSame('6687.50', $rechnungen[0]->value('total')['amount']);

        // Ohne Bank glaubt das Programm einer Zahlungsmeldung nur, wenn der Betreiber es erlaubt.
        $node->cases()->act($state, $rechnungen[0]->id, $wer, $milan->id, 'reportPayment', ['paidAmount' => $rechnungen[0]->value('total'), 'method' => 'transfer']);
        $this->w->run();
        $this->lauf();
        self::assertSame('reported', $node->cases()->get($state, $rechnungen[0]->id)->status);
        $this->lauf(['zahlungsmeldungenGlauben' => true]);
        self::assertSame('paid', $node->cases()->get($state, $rechnungen[0]->id)->status);
        self::assertSame('confirmed', $node->cases()->get($state, $id)->status, 'Erst 300 Kisten sind da.');

        $this->w->clock->advance(2 * 86400);
        $this->verloren = 1;
        $this->lauf();
        $this->lauf();
        $bestellung = $node->cases()->get($state, $id);
        self::assertSame('in_delivery', $bestellung->status);
        $lager = \json_decode((string)\file_get_contents($this->ordner . '/lager.json'), true);
        self::assertSame([0, []], [$lager['gebraut'], $lager['vergeben']]);

        $node->cases()->act($state, $id, $wer, $milan->id, 'receive', ['deliveryNote' => $bestellung->value('deliveryNote'), 'received' => [['position' => 1, 'quantity' => '500']]]);
        $this->w->run();
        $this->lauf();
        self::assertSame('completed', $node->cases()->get($state, $id)->status);
        self::assertSame(1, \count(\array_filter($node->cases()->entries($state, $id), static fn (array $e): bool => $e['action'] === 'ship')));
        self::assertSame([], $this->lauf(), 'Danach ist nichts mehr zu tun.');
        self::assertSame([], $this->w->errors);
    }

    public function testRefusalAndCancellation(): void
    {
        [$node, $state, $milan] = $this->forum();
        $wein = $this->bestelle($node, $state, $milan, 5, null, 'Wein');
        $viel = $this->bestelle($node, $state, $milan, 5000, '12.50');
        $bier = $this->bestelle($node, $state, $milan, 100, '12.50');
        $this->lauf();
        self::assertSame(['refused', 'refused', 'confirmed'], \array_map(fn (string $id): string => $node->cases()->get($state, $id)->status, [$wein, $viel, $bier]));
        $node->cases()->act($state, $bier, Actor::figure($milan), $milan->id, 'cancel', ['reason' => 'Fest abgesagt']);
        $this->w->run();
        $this->lauf();
        $lager = \json_decode((string)\file_get_contents($this->ordner . '/lager.json'), true);
        self::assertSame([300, []], [$lager['gebraut'], $lager['vergeben']]);
        self::assertSame([], $this->w->errors);
    }
}
