<?php

declare(strict_types=1);

namespace MuLink\Bank\Tests;

use MuLink\Bank\Bank;
use MuLink\Bank\Keeper;
use MuLink\Bank\Ledger;
use MuLink\Cases\CaseFile;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

require_once __DIR__ . '/BankCase.php';

/** Wer die Konten führt: µLink, eine eigene Bank-App oder niemand. */
final class KeeperTest extends BankCase
{
    private Country $na;

    private Country $so;

    private Entity $clara;

    private Entity $milan;

    /** @var callable(string, string, ?array<string, mixed>): array<string, mixed> */
    private $app;

    /** Navarias Bank-App führt die Konten, in Sorben tut das µLink. */
    private function withApp(): void
    {
        $this->na = $this->country('Navaria', 'builtin', 'NAD');
        $this->so = $this->country('Sorben', 'builtin', 'SOT');
        $this->na->ledger(Keeper::APP);
        $this->connect($this->na, $this->so);
        $this->clara = $this->na->figure('Clara');
        $this->milan = $this->so->figure('Milan');
        $this->na->meet($this->milan, $this->so->bank());
        $this->so->meet($this->clara, $this->na->bank());
        $this->app = $this->na->app($this->na->bank(), ['bank.*', 'payment.transfer.*', 'payment.settlement.*', 'bank.account.*']);
    }

    /** Was sich im Kontobuch von Navaria nie ändern darf, solange die App es führt. @return array<string, int> */
    private function books(): array
    {
        $count = fn (string $table): int => (int)$this->na->node->db->value("SELECT COUNT(*) FROM {{$table}} WHERE state_id = ?", [$this->na->id]);

        return ['bank_account' => $count('bank_account'), 'bank_entry' => $count('bank_entry'), 'bank_hold' => $count('bank_hold')];
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    private function post(string $path, array $body, int $status = 201): array
    {
        $answer = ($this->app)('POST', $path, $body);
        self::assertSame($status, $answer['status'], (string)\json_encode($answer, \JSON_UNESCAPED_UNICODE));

        return $answer;
    }

    /** Die App führt eine Aktion aus und sieht sie vorher als erlaubt. @param array<string, mixed> $data */
    private function step(string $case, string $action, array $data = []): void
    {
        $seen = ($this->app)('GET', 'cases/' . $case, null);
        self::assertContains([$action, true], \array_map(static fn (array $a): array => [$a['action'], $a['allowed']], $seen['actions'] ?? []));
        $this->post("cases/{$case}/actions", ['action' => $action, 'data' => $data]);
        $this->w->run(3);
    }

    /** Überweisung aus Sorben an Clara in Navaria. */
    private function incoming(string $amount): CaseFile
    {
        $from = $this->so->account($this->milan, $amount);
        $case = $this->so->module->payments()->transfer($this->so->state, Country::actor($this->milan), ['from' => $from->number, 'amount' => $amount, 'asset' => $this->so->asset(), 'to' => 'NA-1', 'purpose' => 'Miete', 'bank' => $this->na->bank()->id, 'payee' => $this->clara->id]);
        $this->w->run(3);

        return $case;
    }

    public function testStatesAnnounceTheirAccounts(): void
    {
        $na = $this->country('Navaria', 'builtin', 'NAD');
        $ma = $this->country('Marodien', 'manual');
        $this->connect($na, $ma);
        self::assertTrue($ma->module->payments()->keepsAccounts($ma->state, $na->id));
        self::assertFalse($na->module->payments()->keepsAccounts($na->state, $ma->id));
        $ma->ledger('builtin');
        $na->ledger('manual');
        $this->w->run(2);
        self::assertFalse($ma->module->payments()->keepsAccounts($ma->state, $na->id));
        self::assertTrue($na->module->payments()->keepsAccounts($na->state, $ma->id));

        // Nach einer Aktualisierung steht die Angabe noch nicht im Profil. Der Hintergrundlauf holt das nach.
        $modules = $ma->node->modules();
        $settings = $modules->settings($ma->state, 'bank');
        $modules->saveSettings($ma->state, 'bank', ['ledger' => Keeper::MANUAL] + $settings);
        $ma->node->states()->publish($ma->id);
        $modules->saveSettings($ma->state, 'bank', $settings);
        self::assertStringNotContainsString(Bank::ACCOUNTS, (string)\base64_decode(\strtr(\explode('.', $ma->node->states()->profileJws($ma->state))[1], '-_', '+/')));
        $revision = $ma->node->states()->get($ma->id)->revision;
        $this->w->run(3);
        self::assertSame($revision + 1, $ma->node->states()->get($ma->id)->revision);
        self::assertTrue($na->module->payments()->keepsAccounts($na->state, $ma->id));
    }

    public function testTheAppDecidesOnIncomingMoney(): void
    {
        $this->withApp();
        $before = $this->books();
        $case = $this->incoming('50');
        $this->w->run(5, 86400);
        self::assertNotContains($this->na->case($case->id)->status, ['completed', 'rejected', 'declined'], 'µLink entscheidet nichts, auch nicht nach Tagen.');
        self::assertAmount('0', $this->so->available($this->so->account($this->milan)));
        $this->step($case->id, 'credit');
        self::assertSame('completed', $this->so->case($case->id)->status);
        self::assertAmount('0', $this->so->balance($this->so->account($this->milan)));

        $other = $this->incoming('20');
        $this->step($other->id, 'reject', ['reason' => 'Dieses Konto gibt es nicht.']);
        self::assertSame('rejected', $this->so->case($other->id)->status);
        self::assertAmount('20', $this->so->available($this->so->account($this->milan)), 'Das Geld ist wieder frei.');
        self::assertSame($before, $this->books());
        self::assertSame([], $this->w->errors);
        self::assertSound($this->na, $this->so);
    }

    /** Die App beauftragt für ihre Kunden, und in Sorben schreibt µLink gut. */
    public function testTheAppSendsMoneyForItsCustomers(): void
    {
        $this->withApp();
        $before = $this->books();
        $to = $this->so->account($this->milan);
        $case = $this->post('cases', [
            'type' => 'payment.transfer', 'party' => $this->clara->id, 'parties' => ['payerBank' => [$this->na->bank()->id], 'payee' => [$this->milan->id], 'payeeBank' => [$this->so->bank()->id]],
            'data' => ['amount' => ['amount' => '12.50', 'currency' => 'NAD'], 'payerAccount' => 'NA-1', 'payeeAccount' => $to->number, 'purpose' => 'Fass'], 'step' => '11111111-1111-4111-8111-111111111111',
        ]);
        $this->w->run(3);
        if ($this->na->case($case['id'])->status === 'submitted') {
            $this->step($case['id'], 'authorize');
        }
        self::assertSame('completed', $this->na->case($case['id'])->status);
        self::assertAmount('12.5', $this->so->balance($to, $this->na->asset()));
        self::assertSame($before, $this->books());

        // Eine andere App ohne Amt bei der Bank kann das nicht, auch nicht Claras eigene.
        $hers = $this->na->app($this->clara, ['*']);
        $answer = $hers('POST', 'cases', [
            'type' => 'payment.transfer', 'parties' => ['payerBank' => [$this->na->bank()->id], 'payee' => [$this->milan->id], 'payeeBank' => [$this->so->bank()->id]],
            'data' => ['amount' => ['amount' => '1000', 'currency' => 'NAD'], 'payerAccount' => 'NA-1', 'payeeAccount' => $to->number, 'purpose' => 'Umsonst'],
        ]);
        self::assertSame(403, $answer['status']);
        self::assertStringContainsString('https://bank.example/', $answer['error']['message']);
        self::assertAmount('12.5', $this->so->balance($to, $this->na->asset()));

        // Clara weiß Bescheid, und das Protokoll nennt überall ihre Bank als Handelnde.
        self::assertStringContainsString("Geld überweisen ({$this->na->bank()->name} (Werkzeug))", $this->na->notices('konto-clara'));
        foreach ([$this->na, $this->so] as $country) {
            $entry = $country->node->cases()->entries($country->state, $case['id'])[0];
            self::assertSame([$this->clara->id, ['name' => "{$this->na->bank()->name} (Werkzeug)", 'automated' => true]], [$entry['party_id'], $entry['actor']]);
        }
    }

    /** Die App vertritt Kunden nur beim Beauftragen. Es entsteht kein Weg, sonst für fremde Figuren zu handeln. */
    public function testTheAppActsForCustomersOnlyWhenSendingMoney(): void
    {
        $this->withApp();
        $to = $this->so->account($this->milan);
        $transfer = fn (string $payer, string $bank): array => [
            'type' => 'payment.transfer', 'party' => $payer, 'parties' => ['payerBank' => [$bank], 'payee' => [$this->milan->id], 'payeeBank' => [$this->so->bank()->id]],
            'data' => ['amount' => $this->na->money('5'), 'payerAccount' => 'NA-1', 'payeeAccount' => $to->number, 'purpose' => 'x'],
        ];
        // Weder andere Vorgänge noch andere Aktionen im Namen des Kunden.
        $this->post('cases', ['type' => 'bank.account', 'party' => $this->clara->id, 'parties' => ['bank' => [$this->so->bank()->id]], 'data' => []], 403);
        $this->so->isDown(true);
        $case = $this->post('cases', $transfer($this->clara->id, $this->na->bank()->id));
        $this->so->isDown(false);
        $this->post("cases/{$case['id']}/withdraw", []);
        $this->w->run(4, 900);
        self::assertSame('_rejected', $this->na->case($case['id'])->status, 'Den eigenen Auftrag darf sie zurückziehen, solange er unterwegs ist.');
        $case = $this->incoming('5');
        $this->post("cases/{$case->id}/actions", ['action' => 'cancel', 'party' => $this->clara->id, 'data' => []], 403);
        // Kein Zahler aus einem anderen Staat, keine geschlossene Figur, keine Bank aus einem anderen Staat.
        self::assertGreaterThanOrEqual(400, ($this->app)('POST', 'cases', $transfer($this->milan->id, $this->na->bank()->id))['status']);
        $this->post('cases', $transfer($this->clara->id, $this->so->bank()->id), 403);
        $old = $this->na->figure('Olga');
        $this->na->node->entities()->setStatus($old, 'retired');
        $this->post('cases', $transfer($old->id, $this->na->bank()->id), 403);
        // Wer sich selbst zur Bank erklärt, bekommt nichts gutgeschrieben: Bank ist nur, was die Spielleitung einträgt.
        $firm = $this->na->node->entities()->create($this->na->state, 'company', 'Kasse Nord');
        $answer = $this->na->app($firm, ['*'])('POST', 'cases', $transfer($this->clara->id, $firm->id));
        self::assertSame(422, $answer['status']);
        self::assertStringContainsString('führt hier keine Konten', $answer['error']['message']);

        // Führt µLink die Konten, gilt nichts davon.
        $this->na->ledger(Keeper::BUILTIN);
        $this->post('cases', $transfer($this->clara->id, $this->na->bank()->id), 403);
        self::assertAmount('0', $this->so->balance($to, $this->na->asset()));
    }

    /** In der Oberfläche geht keine Zahlung an der Bank vorbei. Von einem Konto im Ausland schon, dort prüft die andere Bank. */
    public function testPeopleArePointedToTheBankApp(): void
    {
        $this->withApp();
        $to = $this->so->account($this->milan);
        $page = $this->na->browser('Clara');
        self::assertStringContainsString('https://bank.example/', $page->get('vorgaenge/neu/payment.transfer'));
        $fields = ['party_payeeBank' => $this->so->bank()->address, 'party_payee' => $this->milan->address, 'amount' => ['amount' => '5', 'unit' => $this->na->asset()], 'payeeAccount' => $to->number, 'purpose' => 'x'];
        $page->submit('Absenden', ['party_payerBank' => $this->na->bank()->address] + $fields);
        self::assertStringContainsString('geht hier nur in der Bank-App', $page->html);
        self::assertSame([], $this->na->cases('payment.transfer'));
        $page->get('vorgaenge/neu/payment.transfer');
        $page->submit('Absenden', ['party_payerBank' => $this->so->bank()->address] + $fields);
        self::assertCount(1, $this->na->cases('payment.transfer'));
    }

    /** Wer gleich mit einer Bank-App anfängt, hat in µLink keine Währung. Ein Konto beantragen geht trotzdem. */
    public function testAccountsCanBeRequestedWithoutACurrencyInMuLink(): void
    {
        $state = $this->country('Navaria', 'app');
        $bank = $state->node->entities()->create($state->state, 'institution', 'Bank Navaria');
        $state->module->banks()->create($state->state, $bank);
        $state->figure('Clara');
        $page = $state->browser('Clara');
        self::assertStringNotContainsString('name="currency"', $page->get('bank/konten/neu'));
        $page->submit('Konto eröffnen', ['title' => 'Haushalt']);
        [$case] = $state->cases('bank.account');
        self::assertSame('applied', $case->status);
        self::assertSame('', (string)$case->value('currency', ''));
        self::assertSame('Haushalt', $case->value('purpose'));
    }

    /** Ob ein Konto leer ist, weiß nur die App. Deshalb schließt nur sie, auch wenn der Kunde im eigenen Staat lebt. */
    public function testOnlyTheAppClosesAccounts(): void
    {
        $this->withApp();
        $bank = ['bank' => [$this->na->bank()->id]];
        foreach ([[$this->so, $this->milan], [$this->na, $this->clara]] as $i => [$home, $customer]) {
            $case = $home->open('bank.account', $customer, $bank, ['accountKind' => 'current', 'currency' => 'NAD']);
            $this->w->run(3);
            $this->step($case->id, 'approve', ['accountNumber' => 'NA-' . $i]);
            try {
                $home->act($case->id, $customer, 'close');
                self::assertSame($this->so, $home, 'Im eigenen Staat kommt die Absage sofort.');
                $this->w->run(3);
                $refusal = $home->notices('konto-milan');
            } catch (UserError $e) {
                self::assertSame('conflict', $e->errorCode);
                $refusal = $e->getMessage();
            }
            self::assertStringContainsString('Nur die Bank kann das Konto schließen', $refusal);
            self::assertNull($home->case($case->id)->pending);
            self::assertSame(['active', 'active'], [$home->case($case->id)->status, $this->na->case($case->id)->status]);
            $this->step($case->id, 'close');
            self::assertSame('closed', $home->case($case->id)->status);
        }
        self::assertSame([], $this->w->errors);
    }

    /** Ein Kunde aus Sorben hat sein Konto in Navaria. Nur die App prüft, ob er zahlen kann. */
    public function testTheAppAuthorizesOrDeclinesForeignCustomers(): void
    {
        $this->withApp();
        $to = $this->so->account($this->milan);
        foreach (['authorize' => 'completed', 'decline' => 'declined'] as $action => $status) {
            $case = $this->so->open('payment.transfer', $this->milan, ['payer' => [$this->milan->id], 'payerBank' => [$this->na->bank()->id], 'payee' => [$this->milan->id], 'payeeBank' => [$this->so->bank()->id]], ['amount' => $this->na->money('30'), 'payerAccount' => 'NA-7', 'payeeAccount' => $to->number, 'purpose' => 'Nach Hause']);
            $this->w->run(3, 600);
            self::assertSame('submitted', $this->na->case($case->id)->status);
            $this->step($case->id, $action, $action === 'decline' ? ['reason' => 'Kein Guthaben'] : []);
            self::assertSame($status, $this->so->case($case->id)->status);
        }
        self::assertAmount('30', $this->so->balance($to, $this->na->asset()));
    }

    public function testTheAppRunsAccountsFromRequestToClosing(): void
    {
        $this->withApp();
        $before = $this->books();
        $page = $this->so->browser('Milan');
        $page->get('vorgaenge/neu/bank.account');
        $page->submit('Absenden', ['party_bank' => $this->na->bank()->address, 'currency' => 'NAD', 'purpose' => 'Reisekasse']);
        $this->w->run(5, 600);
        $case = $this->so->cases('bank.account')[0];
        self::assertSame('applied', $case->status, 'µLink genehmigt nichts von selbst.');
        $this->step($case->id, 'approve', ['accountNumber' => 'NA-7']);
        self::assertSame(['active', 'NA-7'], [$this->so->case($case->id)->status, $this->so->case($case->id)->value('accountNumber')]);

        $page->get('vorgaenge/' . $case->id);
        $page->submit('Kontoauszug anfordern');
        $this->w->run(4, 600);
        self::assertNull($this->so->case($case->id)->value('balances'), 'Den Auszug schreibt nur die App.');
        $this->step($case->id, 'statement', ['periodFrom' => '2026-01-01', 'periodTo' => '2026-01-31', 'balances' => [['asset' => 'NAD', 'opening' => '0', 'closing' => '70']], 'entries' => []]);
        self::assertAmount('70', $this->so->case($case->id)->value('balances')[0]['closing']);
        $this->step($case->id, 'close', ['reason' => 'Ruht seit einem Jahr']);
        self::assertSame('closed', $this->so->case($case->id)->status);

        $page->get('vorgaenge/neu/bank.account');
        $page->submit('Absenden', ['party_bank' => $this->na->bank()->address, 'currency' => 'NAD', 'purpose' => 'Noch eins']);
        $this->w->run(3);
        $case = \array_values(\array_filter($this->so->cases('bank.account'), static fn (CaseFile $c): bool => $c->status === 'applied'))[0];
        $this->step($case->id, 'refuse', ['reason' => 'Nur ein Konto je Person']);
        self::assertSame('refused', $this->so->case($case->id)->status);
        self::assertSame($before, $this->books());
        self::assertSame([], $this->w->errors);
    }

    /** Die Banken gleichen aus. In Navaria schlägt nur die App vor und bestätigt nur sie. */
    public function testTheAppSettlesInBothDirections(): void
    {
        $this->withApp();
        $this->step($this->incoming('50')->id, 'credit');
        $sot = $this->so->money('50');
        $parties = ['debtorBank' => [$this->so->bank()->id], 'creditorBank' => [$this->na->bank()->id]];
        $case = $this->so->open('payment.settlement', $this->so->bank(), $parties, ['amount' => $sot, 'method' => 'reserve']);
        $this->w->run(4, 86400);
        self::assertSame('proposed', $this->na->case($case->id)->status);
        self::assertCount(1, ($this->app)('GET', 'cases&type=payment.settlement&waiting=1', null)['cases']);
        $this->step($case->id, 'confirm');
        self::assertSame('settled', $this->so->case($case->id)->status);
        self::assertMirroredZero($this->so, $this->na);

        $to = $this->so->account($this->milan);
        $sent = $this->post('cases', [
            'type' => 'payment.transfer', 'party' => $this->clara->id, 'parties' => ['payerBank' => [$this->na->bank()->id], 'payee' => [$this->milan->id], 'payeeBank' => [$this->so->bank()->id]],
            'data' => ['amount' => $this->na->money('80'), 'payeeAccount' => $to->number, 'purpose' => 'Fass'],
        ]);
        $this->w->run(3);
        self::assertSame('completed', $this->na->case($sent['id'])->status);
        $case = $this->post('cases', ['type' => 'payment.settlement', 'parties' => ['creditorBank' => [$this->so->bank()->id]], 'data' => ['amount' => $this->na->money('80'), 'method' => 'reserve']]);
        $this->w->run(3);
        $this->so->act($case['id'], $this->so->bank(), 'confirm');
        $this->w->run(3);
        self::assertSame('settled', $this->na->case($case['id'])->status);
        self::assertSound($this->so);
    }

    private static function assertMirroredZero(Country $books, Country $partner): void
    {
        self::assertAmount('0', $books->module->ledger()->balance($books->state, $books->module->banks()->clearing($books->state, $books->bank()->id, $partner->bank()->id)->number, $books->asset())['amount']);
    }

    /** Niemand bucht oder entscheidet an der App vorbei: keine Person, keine Seite, keine Schnittstelle, keine Automatik. */
    public function testNobodyActsInPlaceOfTheApp(): void
    {
        $this->withApp();
        $account = $this->na->module->ledger()->primary($this->na->state, $this->na->state->entityId());
        $before = $this->books();
        $case = $this->incoming('50');
        $position = $this->na->node->authority()->createPosition($this->na->state, $this->na->bank(), 'Leitung', ['*']);
        $this->na->node->authority()->appoint($this->na->state, $position, $this->na->figure('Nora'), Actor::system());
        $page = $this->na->browser('Nora');
        $page->get('vorgaenge/' . $case->id);
        self::assertStringNotContainsString('Gutschreiben</button>', $page->html);
        self::assertStringContainsString('macht eure Bank-App', $page->html);
        self::assertStringContainsString('https://bank.example/', $page->html);
        foreach ([Actor::figure($this->na->figure('Nora')), Actor::system()] as $actor) {
            try {
                $this->na->node->cases()->act($this->na->state, $case->id, $actor, $this->na->bank()->id, 'credit');
                self::fail('Nur die App schreibt gut.');
            } catch (UserError $e) {
                self::assertSame(403, $e->status);
            }
        }
        $ledger = $this->na->module->ledger();
        foreach ([
            fn () => $ledger->post($this->na->state, 'x', [['account' => $account->number, 'asset' => $this->na->asset(), 'amount' => '1']]),
            fn () => $ledger->hold($this->na->state, 'x', $account->number, $this->na->asset(), '1'),
            fn () => $ledger->setStatus($this->na->state, $account->number, 'closed'),
            fn () => $this->na->module->banks()->openAccount($this->na->state, $this->na->bank()->id, $this->clara),
            fn () => $this->na->module->currencies()->issue($this->na->state, Actor::system(), $this->na->asset(), $account->number, '1', 'x'),
        ] as $i => $book) {
            try {
                $book();
                self::fail("µLink hat gebucht ({$i}).");
            } catch (ProtocolError $e) {
                self::assertSame('rejected_by_policy', $e->errorCode);
            }
        }
        // Die Seiten bieten keine Konten an und führen zur App.
        $page = $this->na->browser('Clara');
        self::assertStringContainsString('https://bank.example/', $page->get('bank/konten'));
        self::assertStringNotContainsString('Überweisen</button>', $page->get('bank/ueberweisung'));
        self::assertSame(['accounts' => []], \array_intersect_key(($this->app)('GET', 'bank/accounts', null), ['accounts' => 1]));
        $answer = ($this->app)('GET', 'bank', null);
        self::assertSame(['app', 'https://bank.example/'], [$answer['ledger'], $answer['appUrl']]);
        self::assertGreaterThanOrEqual(400, ($this->app)('POST', 'bank/transfers', ['from' => $account->number, 'to' => $account->number, 'amount' => $this->na->money('1'), 'purpose' => 'x', 'step' => '11111111-1111-4111-8111-111111111111'])['status']);
        self::assertSame($before, $this->books());
        self::assertContains(Bank::ACCOUNTS, $this->na->module->capabilities($this->na->state), 'Partner sehen, dass hier jemand Konten führt.');
    }

    public function testTheSwitchKeepsLedgerAndMoney(): void
    {
        $na = $this->country('Navaria', 'builtin', 'NAD');
        $so = $this->country('Sorben', 'builtin', 'SOT');
        $this->connect($na, $so);
        [$clara, $milan] = [$na->figure('Clara'), $so->figure('Milan')];
        $account = $na->account($clara, '100');
        $to = $so->account($milan);
        $page = $na->gameMaster();
        $page->get('bank/einstellungen');
        $page->submit('Übernehmen', ['ledger' => 'app', 'appUrl' => '']);
        self::assertStringContainsString('Adresse eurer Bank-App', $page->html);
        $page->submit('Übernehmen', ['ledger' => 'app', 'appUrl' => 'http://bank.example/']);
        self::assertStringContainsString('https://', $page->html);
        self::assertSame(Keeper::BUILTIN, $na->module->keeper()->mode($na->state));

        // Vorgemerktes Geld gehört zu einer laufenden Zahlung. Erst danach darf die App übernehmen.
        $na->meet($milan, $so->bank());
        $so->isDown(true);
        $na->module->payments()->transfer($na->state, Country::actor($clara), ['from' => $account->number, 'amount' => '10', 'asset' => $na->asset(), 'to' => $to->number, 'purpose' => 'x', 'bank' => $so->bank()->id, 'payee' => $milan->id]);
        try {
            $na->ledger(Keeper::APP);
            self::fail('Eine Zahlung läuft noch.');
        } catch (UserError $e) {
            self::assertStringContainsString('vorgemerkt', $e->getMessage());
        }
        $so->isDown(false);
        $this->w->run(4, 900);
        $page->get('bank/einstellungen');
        $page->submit('Übernehmen', ['ledger' => 'app', 'appUrl' => 'https://bank.example/']);
        self::assertStringContainsString('führt jetzt eure Bank-App', $page->html);
        self::assertAmount('90', $na->balance($account));
        $na->ledger(Keeper::BUILTIN);
        self::assertAmount('90', $na->balance($account), 'Die ruhenden Konten sind unverändert.');
        self::assertTrue(Ledger::isValidNumber($account->number));
        self::assertSound($na, $so);
    }
}
