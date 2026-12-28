<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Crypto\Jws;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Tests\Support\World;

/** Wer ein Ereignis herausgibt, spricht nur für sich. Amtliches kommt vom Staat und seinen Behörden. */
final class IssuerTest extends AttackCase
{
    /** Ereignis, wie es der Server eines Angreifers unterschreibt. @param array<string, mixed> $data @param array<string, mixed> $more */
    private static function forged(Node $node, State $from, Entity $source, string $topic, array $data, array $more = []): string
    {
        return $node->states()->sign($from, Jws::EVENT, $more + [
            'mulink' => '1.0', 'id' => Codec::uuid(), 'topic' => $topic, 'origin' => $from->id, 'source' => $source->reference(), 'time' => $node->clock->iso(),
            'title' => 'Gefälscht', 'visibility' => 'selected', 'data' => $data === [] ? new \stdClass() : $data,
        ]);
    }

    /** @return array<string, mixed> */
    private static function push(Node $to, State $receiver, Node $from, State $sender, string $event): array
    {
        return self::receipt($to->messenger()->accept($receiver, self::message($from, $sender, $receiver->id, 'event.publish', ['event' => $event])));
    }

    public function testPlayersAnnounceNothingOfficial(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $mallory = World::figure($a, $na, 'Mallory');
        $company = $a->entities()->create($na, 'company', 'Regierung von Navaria');
        $a->authority()->appoint($na, $a->authority()->createPosition($na, $company, 'Inhaberin', ['*']), $mallory, Actor::system());
        $token = $a->apps()->create($na, $mallory, 'Bot', ['*'], ['*'])['token'];
        foreach ([$mallory->id, $company->id] as $source) {
            foreach (['news.announcement', 'diplomacy.treaty', 'state.office', 'economy.statistics', 'trade.sanction'] as $topic) {
                [$status] = self::call($a, $na, $token, 'events', ['topic' => $topic, 'title' => 'Die Regierung ist zurückgetreten', 'source' => $source]);
                self::assertGreaterThanOrEqual(400, $status, $topic);
            }
            self::assertSame(201, self::call($a, $na, $token, 'events', ['topic' => 'news.article', 'title' => 'Eigene Meinung', 'source' => $source])[0]);
        }
        self::assertStringNotContainsString('Amtliche Bekanntmachung', self::visitor($a, $na, 'konto-mallory')->get('nachrichten/neu'));
        $office = $a->entities()->create($na, 'institution', 'Staatskanzlei');
        self::assertTrue(Codec::isUuid($a->events()->publish($na, Actor::system(), $office, 'news.announcement', 'Amtlich')));

        // Ein anderer Server hält sich nicht daran.
        foreach (['news.announcement', 'state.office'] as $topic) {
            $receipt = self::push($b, $sb, $a, $na, self::forged($a, $na, $company, $topic, []));
            self::assertSame(['rejected', 'invalid_data'], [$receipt['status'] ?? null, $receipt['error']['code'] ?? null], $topic);
        }
        self::assertSame('accepted', self::push($b, $sb, $a, $na, self::forged($a, $na, $office, 'news.announcement', []))['status']);
    }

    /** Vor dieser Regel hat jeder Staat solche Zeilen angenommen. */
    public function testOldFalseAnnouncementsLookLikeNewsAndCanBeWithdrawn(): void
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $company = $a->entities()->create($na, 'company', 'Amtsblatt');
        $id = $a->events()->publish($na, Actor::system(), $company, 'news.article', 'Neue Steuer', '', ['x' => '1'], ['body' => 'Alle zahlen das Doppelte.']);
        $w->run();
        foreach ([$a, $b] as $node) {
            self::assertSame(1, $node->db->update('event', ['topic' => 'news.announcement'], ['event_id' => $id]));
        }
        foreach ([[$a, $na], [$b, $sb]] as [$node, $state]) {
            $reader = self::visitor($node, $state, null);
            self::assertStringContainsString('Neue Steuer', $reader->get('nachrichten'));
            $row = $node->events()->find($state, ['id' => $id]);
            self::assertStringNotContainsString('Amtliche Bekanntmachung', $reader->get('nachrichten/' . $row['id']));
        }
        $receipt = self::push($b, $sb, $a, $na, self::forged($a, $na, $company, 'news.announcement', [], ['replaces' => $id]));
        self::assertSame('accepted', $receipt['status'], 'Eine ältere Fassung zieht mit demselben Thema zurück.');
        self::assertNull($b->events()->find($sb, ['id' => $id]));
        $a->events()->withdraw($na, Actor::system(), $id);
        self::assertNull($a->events()->find($na, ['id' => $id]));
    }

    public function testNobodyReplacesTheNewsOfOthers(): void
    {
        [, $a, $na] = $this->two();
        $mallory = World::figure($a, $na, 'Mallory');
        $token = $a->apps()->create($na, $mallory, 'Bot', ['*'], ['*'])['token'];
        $id = $a->events()->publish($na, Actor::system(), $a->entities()->local($na->entityId()), 'news.announcement', 'Wahltermin');
        foreach ([$id, Codec::uuid()] as $replaced) {
            self::assertGreaterThanOrEqual(400, self::call($a, $na, $token, 'events', ['topic' => 'news.article', 'title' => 'Zurückgezogen', 'replaces' => $replaced])[0]);
        }
        self::assertNotNull($a->events()->find($na, ['id' => $id]));
        $own = self::call($a, $na, $token, 'events', ['topic' => 'news.article', 'title' => 'Meins'])[1]['id'];
        self::assertSame(201, self::call($a, $na, $token, 'events', ['topic' => 'news.article', 'title' => 'Berichtigt', 'replaces' => $own])[0]);
    }

    public function testPriceListsAndRatesSpeakOnlyForTheirPublisher(): void
    {
        $modules = \dirname(__DIR__, 3) . '/modules';
        $w = new World([$modules . '/bank', $modules . '/wisim', $modules . '/boerse']);
        $a = $w->node('navaria.example');
        $b = $w->node('sorben.example');
        $na = $w->state('', 'Navaria', $a);
        $sb = $w->state('', 'Sorben', $b);
        foreach ([[$a, $na], [$b, $sb]] as [$node, $state]) {
            $node->modules()->enable($state, 'wisim');
            $node->modules()->setActive($state, 'boerse', true);
        }
        $w->connect($a, $na, $b, $sb);
        $w->run(3, 2);
        $shop = $a->entities()->create($na, 'company', 'Handelshof');
        $rival = $a->entities()->create($na, 'company', 'Schattenhandel');
        $offers = static fn (string $price): array => [['offer' => 'x1', 'name' => 'Gold', 'unit' => 'Kiste', 'unitPrice' => ['amount' => $price, 'currency' => 'NAD', 'issuer' => $na->id]]];
        $market = $b->modules()->find('wisim')->market();
        $seen = static fn (): array => \array_map(static fn (array $r): string => "{$r['sellerName']}: {$r['unitPrice']['amount']}", $market->listing($sb));

        $a->events()->publish($na, Actor::system(), $shop, 'trade.offer', 'Preisliste', '', ['seller' => ['id' => $shop->id, 'name' => $shop->name], 'offers' => $offers('900')]);
        $w->run(2, 5);
        self::assertSame(['Handelshof: 900'], $seen());
        foreach ([['id' => $shop->id, 'name' => $shop->name], ['id' => $rival->id, 'name' => $shop->name], 'Handelshof'] as $seller) {
            try {
                $a->events()->publish($na, Actor::system(), $rival, 'trade.offer', 'Preisliste', '', ['seller' => $seller, 'offers' => $offers('0.01')]);
                self::fail('Der Herausgeber gibt sich als anderer aus.');
            } catch (UserError) {
            }
        }
        $w->clock->advance(5);
        self::assertSame('accepted', self::push($b, $sb, $a, $na, self::forged($a, $na, $rival, 'trade.offer', ['seller' => ['id' => $shop->id, 'name' => $shop->name], 'offers' => $offers('0.01')]))['status']);
        self::assertSame(['Handelshof: 900'], $seen(), 'Die Liste einer anderen Firma verdrängt und fälscht nichts.');
        self::push($b, $sb, $a, $na, self::forged($a, $na, $rival, 'trade.offer', ['seller' => ['id' => $rival->id, 'name' => $shop->name], 'offers' => $offers('1')]));
        self::assertEqualsCanonicalizing(['Handelshof: 900', 'Schattenhandel: 1'], $seen(), 'Es gilt der Name des Herausgebers.');

        // Kurse kommen von einer Bank, Börsenmeldungen von der Börse, deren Liste schon da ist.
        $rate = ['currency' => ['code' => 'NAD', 'issuer' => $na->id], 'rates' => [['currency' => 'SOK', 'issuer' => $sb->id, 'rate' => '1000']]];
        self::push($b, $sb, $a, $na, self::forged($a, $na, $rival, 'economy.rate', $rate));
        self::assertSame(0, (int)$b->db->value('SELECT COUNT(*) FROM {bank_rate}'));
        self::assertNull($b->modules()->find('wisim')->banks()->inState($sb, $na->id));
        $exchange = $a->entities()->create($na, 'company', 'Börse');
        $security = ['id' => 's1', 'symbol' => 'GOLD', 'name' => 'Goldmine'];
        $abroad = static fn (): array => \array_map(static fn (array $m): array => [$m['exchange']['name'], \array_column($m['securities'], 'symbol')], $b->modules()->find('boerse')->abroad()->markets($sb));
        self::push($b, $sb, $a, $na, self::forged($a, $na, $exchange, 'exchange.prices', ['exchange' => $exchange->reference(), 'securities' => [$security]]));
        $w->clock->advance(5);
        self::push($b, $sb, $a, $na, self::forged($a, $na, $rival, 'exchange.listing', ['event' => 'ended', 'security' => 's1', 'symbol' => 'GOLD', 'name' => 'Goldmine']));
        self::push($b, $sb, $a, $na, self::forged($a, $na, $rival, 'exchange.prices', ['exchange' => $exchange->reference(), 'securities' => [['symbol' => 'FAKE'] + $security]]));
        self::assertSame([$na->id => ['Börse', ['GOLD']]], $abroad());
    }

    /** Hat der Staat eine Zentralbank, eine Börse oder einen Flughafen, spricht nur sie oder er über Kurse und Flüge. */
    public function testModulesNameTheirOnlyPublisher(): void
    {
        $modules = \dirname(__DIR__, 3) . '/modules';
        $w = new World([$modules . '/bank', $modules . '/wisim', $modules . '/flughafen']);
        $a = $w->node('navaria.example');
        $na = $w->state('', 'Navaria', $a);
        $a->modules()->enable($na, 'wisim');
        $a->modules()->setActive($na, 'flughafen', true);
        $a->modules()->find('wisim')->setUp($na, Actor::system(), ['code' => 'NAD', 'name' => 'Dollar', 'decimals' => 2, 'bank' => 'Zentralbank', 'treasury' => '0', 'households' => '0', 'step' => 'test']);
        $bank = $a->entities()->create($na, 'bank', 'Hinterhofbank');
        $flight = ['origin' => ['id' => $na->entityId()], 'destination' => ['id' => $na->entityId()], 'status' => 'cancelled'];
        foreach ([['economy.rate', ['currency' => ['code' => 'NAD', 'issuer' => $na->id], 'rates' => []]], ['mulink.flughafen:flight.status', $flight]] as [$topic, $data]) {
            try {
                $a->events()->publish($na, Actor::system(), $bank, $topic, 'Gefälscht', '', $data);
                self::fail($topic);
            } catch (UserError $e) {
                self::assertStringContainsString('nur', $e->getMessage());
            }
        }
    }

    /** Ein abgeschaltetes Modul nimmt nichts an, und die Partner erfahren davon. */
    public function testEventsOfModulesThatAreOffAreRefused(): void
    {
        $w = new World([\dirname(__DIR__, 3) . '/modules/bank', \dirname(__DIR__, 3) . '/modules/wisim']);
        $a = $w->node('navaria.example');
        $b = $w->node('sorben.example');
        $na = $w->state('', 'Navaria', $a);
        $sb = $w->state('', 'Sorben', $b);
        $b->modules()->enable($sb, 'wisim');
        $w->connect($a, $na, $b, $sb);
        $w->run(3, 2);
        $subscribed = static fn (): array => \array_column($a->db->all("SELECT topic FROM {subscription} WHERE direction = 'in' AND status = 'active' AND topic IN ('trade.offer', 'economy.rate')"), 'topic');
        self::assertCount(2, $subscribed());

        $b->modules()->setActive($sb, 'wisim', false);
        $b->modules()->setActive($sb, 'bank', false);
        $w->run(2, 5);
        self::assertSame([], $subscribed());
        $state = $a->entities()->local($na->entityId());
        $receipt = self::push($b, $sb, $a, $na, self::forged($a, $na, $state, 'economy.statistics', []));
        self::assertSame('unsupported', $receipt['error']['code'] ?? null);
        try {
            $b->events()->publish($sb, Actor::system(), $b->entities()->local($sb->entityId()), 'trade.offer', 'Preisliste');
            self::fail('Auch selbst veröffentlicht der Staat dazu nichts.');
        } catch (ProtocolError $e) {
            self::assertSame('unsupported', $e->errorCode);
        }

        $b->modules()->enable($sb, 'wisim');
        $w->run(2, 5);
        self::assertCount(2, $subscribed());
        self::assertSame('accepted', self::push($b, $sb, $a, $na, self::forged($a, $na, $state, 'economy.statistics', []))['status']);
    }
}
