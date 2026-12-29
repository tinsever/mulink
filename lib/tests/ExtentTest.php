<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Federation\State;
use MuLink\Modules\Extent;
use MuLink\Node;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Einrichtung nach Ziel und der Alltag ohne Verwaltung. */
final class ExtentTest extends TestCase
{
    private World $w;

    protected function setUp(): void
    {
        $modules = \dirname(__DIR__, 2) . '/modules';
        $this->w = new World(\array_map(static fn (string $m): string => "{$modules}/{$m}", ['bank', 'wisim', 'boerse', 'flughafen', 'gesetzblatt']));
    }

    /** @return array{Node, State, Browser} */
    private function land(string $name): array
    {
        $node = $this->w->node(\strtolower($name) . '.example');
        $state = $this->w->state('', $name, $node);
        $node->extent()->begin($state);

        return [$node, $state, new Browser($node, $node->states()->get($state->id), new TestSession('konto-chef' . \strtolower($name), true))];
    }

    /** @return list<string> */
    private static function menu(Browser $browser): array
    {
        return \array_merge(...\array_map(static fn (array $g): array => \array_column($g['items'], 'title'), $browser->page->context->node->ui()->menu($browser->page->context)));
    }

    private static function setUpPlain(Browser $chief, string $address = ''): void
    {
        $chief->get('');
        self::assertStringContainsString('Was möchtest du machen?', $chief->html);
        $chief->submit('Weiter', ['goal' => Extent::PLAIN]);
        self::assertStringContainsString('Was möchtest du verbinden?', $chief->html);
        $chief->submit('Weiter', ['kit_post' => '1']);
        self::assertStringContainsString('Mit welchem Land', $chief->html, \strip_tags($chief->html));
        $address === '' ? $chief->submit('Überspringen') : $chief->submit('Verbinden und fertig', ['address' => $address]);
        self::assertStringContainsString('ist eingerichtet', $chief->html);
    }

    /** @return array{array{Node, State, Browser}, array{Node, State, Browser}} */
    private function neighbours(): array
    {
        $a = $this->land('Navaria');
        $b = $this->land('Brauland');
        self::setUpPlain($a[2]);
        self::setUpPlain($b[2], $a[1]->address);
        $this->w->run();
        $a[2]->get('einstellungen');
        $a[2]->submit('Annehmen');
        self::assertStringContainsString('Die Verbindung steht', $a[2]->html);
        $this->w->run(3, 2);

        return [$a, $b];
    }

    public function testMembersSeeOnlyWhatTheirLandUses(): void
    {
        [, , $chief] = $a = $this->land('Navaria');
        self::setUpPlain($chief);
        self::assertSame('bank', $chief->path);
        self::assertSame(['Post', 'Bank', 'Flughafen', 'Einstellungen'], self::menu($chief));
        $member = new Browser($a[0], $a[1], new TestSession('konto-max'));
        $member->get('');
        self::assertSame('bank', $member->path);
        self::assertStringContainsString('Du bist jetzt als „konto-max“ dabei', $member->html);
        self::assertStringContainsString('1.000,00 NAT', $member->html);
        self::assertSame(['Post', 'Bank', 'Flughafen'], self::menu($member));
        $member->get('einstellungen');
        self::assertSame(403, $member->page->status);
        $member->get('');
        self::assertCount(1, $a[0]->entities()->controlledBy('konto-max', $a[1]));
        $chief->crawl('Betreiber');
        $member->crawl('Mitglied');
    }

    public function testMoneyReachesPeopleInsteadOfAccounts(): void
    {
        [$a, $b] = $this->neighbours();
        $max = new Browser($a[0], $a[1], new TestSession('konto-max'));
        $max->get('bank');
        $money = static fn (string $amount): array => ['amount' => $amount, 'unit' => 'NAT@' . $a[1]->id];
        // Lena war noch nie da und bekommt trotzdem ihr Geld.
        $max->submit('Überweisen', ['payee' => 'Lena', 'amount' => $money('50')]);
        self::assertStringContainsString('50,00 NAT gingen an Lena', $max->html);
        $lena = $a[0]->entities()->controlledBy('konto-lena', $a[1])[0];
        self::assertFalse($lena->listed);
        $browser = new Browser($a[0], $a[1], new TestSession('konto-lena'));
        self::assertStringContainsString('1.050,00 NAT', $browser->get('bank'));
        self::assertTrue($a[0]->entities()->local($lena->id)->listed);

        // Ins Ausland geht es genauso, ohne Bank und Kontonummer.
        (new Browser($b[0], $b[1], new TestSession('konto-ida')))->get('bank');
        $max->get('bank');
        $max->submit('Überweisen', ['payee' => 'konto.ida@brauland.example', 'amount' => $money('100'), 'purpose' => 'Karten']);
        self::assertStringContainsString('unterwegs zu konto-ida', $max->html, \strip_tags($max->html));
        $this->w->run(4, 60);
        self::assertStringContainsString('850,00 NAT', $max->get('bank'));
        $ida = new Browser($b[0], $b[1], new TestSession('konto-ida'));
        $ida->get('bank');
        self::assertStringContainsString('100,00 NAT', $ida->html);
        self::assertStringContainsString('Karten', $ida->html);
        // Nur wer Geld bekommt, erfährt davon. Die Leitung geht es nichts an.
        $titles = static fn (array $land, string $account): array => \array_column($land[0]->notifications()->list($account), 'title');
        self::assertContains('100,00 NAT von konto-max', $titles($b, 'konto-ida'));
        self::assertSame([], $titles($a, 'konto-max'));
        foreach ([[$a, 'konto-chefnavaria'], [$b, 'konto-chefbrauland']] as [$land, $account]) {
            self::assertSame([], \preg_grep('/NAT|Überweis/', $titles($land, $account)));
        }

        // Auch Briefe finden Mitglieder im anderen Land.
        $max->get('post/neu');
        $max->submit('Absenden', ['to' => 'konto.ida@brauland.example', 'subject' => 'Servus', 'text' => 'Kommst du?']);
        $this->w->run();
        self::assertStringContainsString('Servus', $ida->get('post'));

        $max->get('bank');
        $max->submit('Überweisen', ['payee' => 'konto-max', 'amount' => $money('1')]);
        self::assertStringContainsString('Das bist du selbst', $max->html);
    }

    public function testMoneyComesBackWhenTheOtherLandNeedsAnAccountNumber(): void
    {
        [$a, $b] = $this->neighbours();
        // Im anderen Land eröffnet jeder sein Konto selbst. So verhält sich auch eine ältere Fassung.
        $b[0]->extent()->change($b[1], Extent::WHOLE);
        $b[0]->members()->setAutomatic($b[1], false);
        $ida = $b[0]->entities()->create($b[1], 'person', 'Ida', null, [], true, 'konto-ida');
        $this->w->run();
        $max = new Browser($a[0], $a[1], new TestSession('konto-max'));
        $order = ['payee' => 'ida@brauland.example', 'amount' => ['amount' => '100', 'unit' => 'NAT@' . $a[1]->id]];
        $max->get('bank');
        $max->submit('Überweisen', $order);
        $this->w->run(4, 60);
        self::assertStringContainsString('Die Überweisung an Ida kam zurück', $max->get('bank'));
        self::assertContains('100,00 NAT an Ida kamen zurück', \array_column($a[0]->notifications()->list('konto-max'), 'title'));
        self::assertStringContainsString('1.000,00 NAT', $max->html);

        $bank = $b[0]->modules()->find('bank')->banks();
        $number = $bank->openAccount($b[1], $bank->central($b[1])->id, $ida)->number;
        $max->submit('Überweisen', $order + ['to' => $number]);
        $this->w->run(4, 60);
        self::assertStringContainsString('900,00 NAT', $max->get('bank'));
        self::assertStringContainsString('100,00 NAT', (new Browser($b[0], $b[1], new TestSession('konto-ida')))->get("bank/konten/{$number}"));
    }

    public function testOnlySeveralFiguresNeedAChoice(): void
    {
        [$node, $state, $chief] = $this->land('Navaria');
        self::setUpPlain($chief);
        $max = new Browser($node, $state, new TestSession('konto-max'));
        $max->get('bank');
        $figures = static fn (): array => \array_values($node->entities()->controlledBy('konto-max', $state));
        self::assertFalse($node->members()->showsFigure($state, $figures()));
        // Eine zweite Figur bekommt kein zweites Startguthaben.
        $second = $node->entities()->create($state, 'person', 'Zweite', null, [], true, 'konto-max');
        self::assertTrue($node->members()->showsFigure($state, $figures()));
        $account = $node->modules()->find('bank')->banks()->welcome($state, $second);
        self::assertSame([], \array_filter($node->modules()->find('bank')->ledger()->balances($state, $account->number), static fn (array $b): bool => (float)$b['amount'] > 0));
        // Wer nicht mehr leitet, darf nichts mehr für das Land tun.
        $former = new Browser($node, $state, new TestSession('konto-chefnavaria'));
        self::assertStringNotContainsString('Kasse', $former->get('bank'));
    }

    public function testFlightNeedsNoOffice(): void
    {
        [$a, $b] = $this->neighbours();
        $max = new Browser($a[0], $a[1], new TestSession('konto-max'));
        $max->get('flughafen');
        $max->follow('#^flughafen/anmelden#');
        $max->submit('Anmelden', ['number' => 'NA 101', 'destination' => \array_key_first($b[0]->modules()->find('flughafen')->airports($b[1]))]);
        self::assertStringContainsString('NA 101 ist angemeldet', $max->html, \strip_tags($max->html));
        self::assertStringNotContainsString('Genehmigen', $max->html);
        $this->w->run();
        $b[2]->get('flughafen');
        $b[2]->submit('Genehmigen');
        self::assertStringContainsString('Landung genehmigt', $b[2]->html);
        self::assertContains('Flug NA 101 möchte landen', \array_column($b[0]->notifications()->list('konto-chefbrauland'), 'title'));
        $this->w->run();
        self::assertContains('Flug NA 101 darf landen', \array_column($a[0]->notifications()->list('konto-max'), 'title'));
        // Abflug und Ankunft melden sich zur geplanten Zeit von selbst.
        $this->w->run(4, 3600);
        self::assertStringContainsString('In der Luft', $max->get('flughafen'));
        $this->w->run(3, 3600);
        self::assertStringContainsString('Gelandet', $max->get('flughafen'));

        // Ohne Freigabe für alle meldet nur noch die Leitung Flüge an.
        $a[2]->get('einstellungen');
        $a[2]->submit('Speichern#2', ['flughafen_who' => 'leitung']);
        self::assertStringNotContainsString('Flug anmelden', $max->get('flughafen'));
        $max->get('flughafen/anmelden');
        self::assertSame(403, $max->page->status);
        self::assertStringContainsString('Flug anmelden', $a[2]->get('flughafen'));
    }

    public function testBiggerExtentKeepsEverything(): void
    {
        [$a] = $this->neighbours();
        [$node, $state, $chief] = $a;
        $max = new Browser($node, $state, new TestSession('konto-max'));
        $max->get('bank');
        $chief->get('einrichten/ziel');
        $chief->submit('Übernehmen', ['goal' => Extent::WHOLE]);
        $chief->submit('Weiter');
        $chief->submit('Weiter');
        self::assertStringContainsString('Mit welchem Land', $chief->html, \strip_tags($chief->html));
        $chief->submit('Überspringen');
        self::assertContains('Behörden und Ämter', self::menu($chief));
        $chief->crawl('Betreiber, ganzer Staat');
        self::assertStringContainsString('1.000,00 NAT', $max->get('bank/konten'));
        $chief->get('einrichten/ziel');
        $chief->submit('Übernehmen', ['goal' => Extent::PLAIN]);
        self::assertStringContainsString('Der Umfang ist jetzt kleiner', $chief->html);
        self::assertSame(['Post', 'Bank', 'Flughafen', 'Einstellungen'], self::menu($chief));
        self::assertStringContainsString('1.000,00 NAT', $max->get('bank'));
    }

    public function testEconomyAddsMarketAndCompanies(): void
    {
        [$node, $state, $chief] = $this->land('Navaria');
        $chief->get('');
        $chief->submit('Weiter', ['goal' => Extent::ECONOMY]);
        $chief->submit('Weiter');
        self::assertStringContainsString('Wie soll die Wirtschaft laufen?', $chief->html, \strip_tags($chief->html));
        $chief->submit('Weiter', ['wirtschaft_depth' => 'full', 'wirtschaft_population' => '2 Mio.', 'wirtschaft_exchange' => '1']);
        self::assertStringContainsString('Mit welchem Land', $chief->html, \strip_tags($chief->html));
        $chief->submit('Überspringen');
        self::assertContains('Markt', self::menu($chief));
        self::assertContains('Börse', self::menu($chief));
        self::assertNotContains('Behörden und Ämter', self::menu($chief));
        $chief->crawl('Betreiber mit Wirtschaft');
        (new Browser($node, $state, new TestSession('konto-max')))->crawl('Mitglied mit Wirtschaft');
    }
}
