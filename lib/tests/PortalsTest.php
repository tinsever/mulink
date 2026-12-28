<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Cases\Bulk;
use MuLink\Cases\CaseFile;
use MuLink\Cases\Todo;
use MuLink\Federation\State;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Modules\Areas;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use PHPUnit\Framework\TestCase;

/** Ein vorhandenes Portal führt Bürger und Ausweise und nutzt nur die Schnittstelle. */
final class PortalsTest extends TestCase
{
    private const URL = 'https://portal.navaria.example/';

    private World $w;

    private Node $a;

    private Node $b;

    private State $na;

    private State $sb;

    private Entity $clara;

    private Entity $office;

    /** @var array{id: string, token: string, secret: string} */
    private array $app;

    protected function setUp(): void
    {
        $this->w = new World();
        $this->a = $this->w->node('navaria.example');
        $this->b = $this->w->node('sorben.example');
        $this->na = $this->w->state('', 'Navaria', $this->a);
        $this->sb = $this->w->state('', 'Sorben', $this->b);
        $this->w->connect($this->a, $this->na, $this->b, $this->sb);
        $this->clara = World::figure($this->a, $this->na, 'Clara Degen');
        $this->office = World::office($this->a, $this->na, 'Bürgeramt', 'Leitung', World::figure($this->a, $this->na, 'Otto Brand'), ['*']);
        $this->app = $this->a->apps()->create($this->na, $this->office, 'Bürgerportal', ['credential.issue', 'visa.application.*', 'service.manage'], ['person.*', 'case.visa.application'], portal: true);
        $this->a->areas()->save($this->na, ['citizens' => ['mode' => Areas::PORTAL, 'title' => 'Bürgerportal', 'url' => self::URL], 'visa' => ['mode' => Areas::PORTAL, 'title' => 'Bürgerportal', 'url' => self::URL]]);
    }

    /** @param array<string, mixed>|string|null $body @return array<string, mixed> */
    private function call(string $method, string $path, array|string|null $body = null, int $status = 0, ?string $token = null): array
    {
        [$path, $query] = \explode('?', $path, 2) + ['', ''];
        $response = $this->w->network->send($method, "https://navaria.example/{$this->na->handle}/mulink/api?path={$path}" . ($query === '' ? '' : '&' . $query), \is_array($body) ? \json_encode($body, \JSON_THROW_ON_ERROR) : (string)$body, ['Authorization' => 'Bearer ' . ($token ?? $this->app['token'])]);
        self::assertSame($status ?: ($method === 'POST' ? 201 : 200), $response->status, $response->body);

        return \json_decode($response->body, true);
    }

    /** @param array<string, mixed> $item @return array<string, mixed> */
    private function person(array $item): array
    {
        return $this->call('POST', 'portal/persons', ['persons' => [$item]])['results'][0];
    }

    /** @param array<string, mixed> $item @return array<string, mixed> */
    private function card(array $item): array
    {
        return $this->call('POST', 'portal/credentials', ['credentials' => [$item]])['results'][0];
    }

    /** @return array<string, mixed> */
    private static function identity(string $number = 'PA-1', string $person = 'B-104'): array
    {
        return ['number' => $number, 'person' => $person, 'kind' => 'identity', 'title' => 'Personalausweis', 'claims' => ['fullName' => 'Clara Degen', 'number' => 'NAV 0104'], 'validUntil' => \gmdate('Y-m-d', \time() + 5 * 365 * 86400)];
    }

    private function link(Entity $figure, string $number = 'B-104'): void
    {
        self::assertSame([], $this->a->portals()->assign($this->na, $this->office, 'Bürgerportal', [[$number, $figure]]));
    }

    private function browser(string $account, bool $operator = false, bool $gameMaster = false): Browser
    {
        return new Browser($this->a, $this->na, new TestSession($account, $operator, $gameMaster));
    }

    /** @return list<string> */
    private function topics(): array
    {
        return \array_column($this->call('GET', 'stream')['events'], 'topic');
    }

    private function statusAbroad(string $id): string
    {
        return $this->b->credentials()->verify($this->sb, $this->a->credentials()->get($this->na, $id, 'issued')['jws'])['status'];
    }

    // Personen

    public function testFigureDecidesAboutTheLink(): void
    {
        $asked = $this->person(['number' => 'B-104', 'figure' => $this->clara->address]);
        self::assertSame('asked', $asked['link']);
        self::assertSame('asked', $this->person(['number' => 'B-104', 'figure' => $this->clara->id])['link'], 'Noch einmal fragen ändert nichts.');
        self::assertSame(1, $this->a->notifications()->unread('konto-clara degen'));
        self::assertStringNotContainsString('konto', \json_encode($asked, \JSON_THROW_ON_ERROR), 'Vom Konto erfährt das Portal nichts.');
        self::assertSame('unknown_recipient', $this->card(self::identity())['error']['code'], 'Ohne Zustimmung kein Ausweis.');

        // Nur wer die Figur führt, stimmt zu. Auch die Spielleitung tut das nicht in ihrem Namen.
        $link = $this->a->portals()->ofFigure($this->clara->id)[0]['id'];
        foreach ([$this->browser('konto-otto brand'), $this->browser('leitung', true, true)] as $other) {
            $other->post("figuren/{$this->clara->id}/portale", ['_form' => 'answer', 'link' => $link, 'decision' => 'yes']);
            self::assertSame(403, $other->page?->status);
        }
        $clara = $this->browser('konto-clara degen');
        $clara->get('figuren/' . $this->clara->id);
        self::assertStringContainsString('Nummer B-104', $clara->html);
        $clara->submit('Zustimmen');
        self::assertStringContainsString('Die Figur ist verknüpft.', $clara->html);
        self::assertSame(['link' => 'linked', 'by' => 'figure'], \array_intersect_key($this->call('GET', 'portal/persons?number=B-104')['persons'][0], ['link' => 1, 'by' => 1]));

        // Umbenennung und Ruhe kommen im Portal an, sonst nichts.
        $this->a->entities()->update($this->clara, 'Clara Horn', [], true);
        $this->a->entities()->update($this->a->entities()->local($this->clara->id), 'Clara Horn', ['description' => 'Hafenmeisterin'], true);
        $this->a->entities()->setStatus($this->clara, 'retired');
        $events = $this->call('GET', 'stream')['events'];
        self::assertSame(['person.linked', 'person.changed', 'person.changed'], \array_column($events, 'topic'));
        self::assertSame(['Clara Horn', 'active'], [$events[1]['data']['figure']['name'], $events[1]['data']['figureStatus']]);
        self::assertSame('retired', $events[2]['data']['figureStatus']);
        self::assertSame('unknown_recipient', $this->card(self::identity())['error']['code'], 'Eine ruhende Figur bekommt nichts Neues.');
        $this->a->entities()->setStatus($this->clara, 'active');

        $clara->get('figuren/' . $this->clara->id);
        $clara->post("figuren/{$this->clara->id}/portale", ['_form' => 'end', 'link' => $link]);
        self::assertSame('ended', $this->call('GET', 'portal/persons?number=B-104')['persons'][0]['link']);
        self::assertContains('person.ended', $this->topics());
        self::assertSame([], $this->w->errors);
    }

    public function testRefusalHoldsForThirtyDays(): void
    {
        $this->person(['number' => 'B-104', 'figure' => $this->clara->address]);
        $clara = $this->browser('konto-clara degen');
        $clara->get('figuren/' . $this->clara->id);
        $clara->submit('Ablehnen');
        self::assertStringContainsString('frühestens in 30 Tagen', $clara->html);
        self::assertSame('declined', $this->person(['number' => 'B-104', 'figure' => $this->clara->address])['link']);
        self::assertSame('not_allowed', $this->person(['number' => 'B-105', 'figure' => $this->clara->address])['error']['code'], 'Eine andere Nummer hilft nicht.');
        self::assertSame(1, $this->a->notifications()->unread('konto-clara degen') + 1, 'Die erste Mitteilung ist gelesen, eine zweite gibt es nicht.');
        $this->w->clock->advance(31 * 86400);
        self::assertSame('asked', $this->person(['number' => 'B-104', 'figure' => $this->clara->address])['link']);
        self::assertSame(['person.declined'], $this->topics());
    }

    /** Wer eine Nummer für jemand anderen verwendet, löscht damit die Absage nicht. */
    public function testRefusalSurvivesReusingTheNumber(): void
    {
        $anna = World::figure($this->a, $this->na, 'Anna Roth');
        $clara = $this->browser('konto-clara degen');
        $refuse = function () use ($clara): void {
            $clara->get('figuren/' . $this->clara->id);
            $clara->submit('Ablehnen');
        };
        $this->person(['number' => 'B-104', 'figure' => $this->clara->address]);
        $refuse();
        self::assertSame('asked', $this->person(['number' => 'B-104', 'figure' => $anna->address])['link'], 'Die Nummer darf jemand anderem gehören.');
        foreach (['B-105', 'B-106'] as $number) {
            self::assertSame('not_allowed', $this->person(['number' => $number, 'figure' => $this->clara->address])['error']['code'] ?? null);
        }
        $this->person(['number' => 'B-104', 'link' => false]);
        self::assertSame('not_allowed', $this->person(['number' => 'B-104', 'figure' => $this->clara->address])['error']['code'] ?? null);
        self::assertSame(['B-104'], \array_column($this->call('GET', 'portal/persons')['persons'], 'number'), 'Das Portal sieht je Nummer eine Zeile.');
        self::assertSame(0, $this->a->notifications()->unread('konto-clara degen'));
        self::assertSame([], $this->a->portals()->ofFigure($this->clara->id));

        // Nach 30 Tagen darf es wieder fragen. Danach bleibt nichts Altes liegen.
        $this->w->clock->advance(31 * 86400);
        self::assertSame('asked', $this->person(['number' => 'B-105', 'figure' => $this->clara->address])['link']);
        self::assertSame(2, (int)$this->a->db->value('SELECT COUNT(*) FROM {portal_person}'));
        self::assertSame([], $this->w->errors);
    }

    /** Fragen, zurückziehen, wieder fragen: Daraus wird keine Flut von Mitteilungen. */
    public function testAskingAgainAndAgainNotifiesOnce(): void
    {
        $anna = World::figure($this->a, $this->na, 'Anna Roth');
        for ($i = 0; $i < 6; $i++) {
            $number = 'B-' . ($i % 2);
            self::assertSame('asked', $this->person(['number' => $number, 'figure' => $this->clara->address])['link']);
            $i % 3 === 0 ? $this->person(['number' => $number, 'figure' => $anna->address]) : $this->person(['number' => $number, 'link' => false]);
            $i % 3 === 0 && $this->person(['number' => $number, 'link' => false]);
        }
        self::assertSame(1, $this->a->notifications()->unread('konto-clara degen'));
        self::assertSame(1, $this->a->notifications()->unread('konto-anna roth'));
    }

    public function testNumberAndFigureBelongTogether(): void
    {
        $this->link($this->clara);
        $anna = World::figure($this->a, $this->na, 'Anna Roth', 'konto-clara degen');
        self::assertSame('conflict', $this->person(['number' => 'B-104', 'figure' => $anna->address])['error']['code']);
        self::assertSame('conflict', $this->person(['number' => 'B-200', 'figure' => $this->clara->address])['error']['code']);
        // Zwei Figuren desselben Kontos sind für das Portal zwei Personen. Dass sie zusammengehören, sagt ihm niemand.
        self::assertSame('asked', $this->person(['number' => 'b-104', 'figure' => $anna->address])['link'], 'Große und kleine Buchstaben sind verschiedene Nummern.');
        self::assertCount(2, $this->call('GET', 'portal/persons')['persons']);
        self::assertSame('ended', $this->person(['number' => 'B-104', 'link' => false])['link']);
        self::assertSame('none', $this->person(['number' => 'B-999', 'link' => false])['link']);
        self::assertSame('asked', $this->person(['number' => 'B-105', 'figure' => $this->clara->address])['link'], 'Hat das Portal selbst beendet, darf es wieder fragen.');

        // Ein zweites Portal einer anderen Behörde hat seine eigenen Nummern und sieht diese nicht.
        $other = $this->a->apps()->create($this->na, $this->a->entities()->create($this->na, 'institution', 'Passamt'), 'Passstelle', ['credential.issue'], ['*'], portal: true)['token'];
        self::assertSame([], $this->call('GET', 'portal/persons?number=B-105', null, 0, $other)['persons']);
        self::assertSame([], $this->call('GET', 'portal/persons', null, 0, $other)['persons']);
        self::assertSame([], \array_filter($this->call('GET', 'stream', null, 0, $other)['events'], static fn (array $e): bool => \str_starts_with($e['topic'], 'person.')));
    }

    public function testLoginAtThePortalCountsAsConsent(): void
    {
        $now = $this->w->clock->now();
        $claims = ['iss' => 'https://' . $this->na->address, 'sub' => $this->clara->id, 'aud' => self::URL . 'client.json', 'iat' => $now, 'exp' => $now + 300, 'nonce' => 'n'];
        $login = fn (array $change): string => $this->a->states()->sign($this->na, 'JWT', $change + $claims);
        foreach ([['aud' => 'https://anderswo.example/client.json'], ['aud' => [self::URL]], ['iat' => $now - 7200, 'exp' => $now - 6900], ['iat' => 'heute'], ['iss' => 'https://sorben.example'], ['sub' => $this->na->id . '.gibtesnicht'], ['sub' => 5]] as $bad) {
            self::assertSame('not_allowed', $this->person(['number' => 'B-104', 'login' => $login($bad)])['error']['code'], \json_encode($bad, \JSON_THROW_ON_ERROR));
        }
        $foreign = $this->b->states()->sign($this->sb, 'JWT', $claims);
        self::assertSame('not_allowed', $this->person(['number' => 'B-104', 'login' => $foreign])['error']['code'], 'Unterschrieben hat ein anderer Staat.');
        self::assertSame('not_allowed', $this->person(['number' => 'B-104', 'login' => 'a.b.c'])['error']['code']);
        $linked = $this->person(['number' => 'B-104', 'login' => $login([])]);
        self::assertSame(['linked', 'login', $this->clara->id], [$linked['link'], $linked['by'], $linked['figure']['id']]);
        self::assertSame($linked, $this->person(['number' => 'B-104', 'login' => $login([])]));
        self::assertSame(1, $this->a->notifications()->unread('konto-clara degen'));
    }

    /** Wer die Verknüpfung beendet, ist frei. Das Portal hebt den Ausweis der letzten Anmeldung nicht für später auf. */
    public function testAnOldLoginDoesNotBringTheLinkBack(): void
    {
        $now = $this->w->clock->now();
        $login = fn (int $at): string => $this->a->states()->sign($this->na, 'JWT', ['iss' => 'https://' . $this->na->address, 'sub' => $this->clara->id, 'aud' => self::URL . 'client.json', 'iat' => $at, 'exp' => $at + 300, 'nonce' => 'n']);
        $old = $login($now);
        self::assertSame('linked', $this->person(['number' => 'B-104', 'login' => $old])['link']);
        $this->w->clock->advance(60);
        $this->a->portals()->end($this->na, $this->a->portals()->ofFigure($this->clara->id)[0]['id'], 'figure');
        foreach (['B-104', 'B-105'] as $number) {
            self::assertSame('not_allowed', $this->person(['number' => $number, 'login' => $old])['error']['code'] ?? null, $number);
        }
        $this->w->clock->advance(60);
        self::assertSame('linked', $this->person(['number' => 'B-105', 'login' => $login($this->w->clock->now())])['link'], 'Eine neue Anmeldung zählt.');
    }

    public function testConsentPageNamesTheOwnPortal(): void
    {
        foreach (['portal.navaria.example' => true, 'dienst.example' => false] as $host => $own) {
            $this->w->network->static["https://{$host}/client.json"] = Response::json(['client_id' => "https://{$host}/client.json", 'client_name' => 'Dienst', 'redirect_uris' => ["https://{$host}/zurueck"]]);
            $clara = $this->browser('konto-clara degen');
            $clara->get('anmeldung/freigabe', ['client_id' => "https://{$host}/client.json", 'redirect_uri' => "https://{$host}/zurueck", 'response_type' => 'code', 'code_challenge' => \str_repeat('a', 43), 'code_challenge_method' => 'S256', 'state' => 's', 'nonce' => 'n']);
            self::assertSame($own, \str_contains($clara->html, 'eigenes Portal deines Staates'), $host);
        }
    }

    public function testGameMasterLinksManyAtOnce(): void
    {
        $lines = [];
        for ($i = 1; $i <= 40; $i++) {
            $lines[] = "N-{$i}; " . $this->a->entities()->create($this->na, 'person', "Person {$i}")->address;
        }
        $master = $this->browser('leitung', false, true);
        $route = "anwendungen/{$this->app['id']}/personen";
        $master->get($route);
        $master->submit('Alle verknüpfen', ['lines' => \implode("\n", [...$lines, 'N-41', 'N-42;niemand@navaria.example', 'N-1;' . $this->clara->address])]);
        self::assertStringContainsString('Zeile 41: Es fehlt das Semikolon', $master->html);
        self::assertStringContainsString('Zeile 42: niemand@navaria.example gibt es hier nicht.', $master->html);
        $master->submit('Alle verknüpfen', ['lines' => \implode("\n", [...$lines, 'N-1;' . $this->clara->address])]);
        self::assertStringContainsString('Zeile 41: Die Nummer N-1 gehört schon zu einer anderen Figur.', $master->html);
        self::assertSame(['linked' => 0, 'asked' => 0], $this->a->portals()->counts($this->office), 'Stimmt eine Zeile nicht, gilt keine.');
        self::assertSame([], $this->topics());
        $master->submit('Alle verknüpfen', ['lines' => "\n" . \implode("\r\n\r\n", $lines) . "\n"]);
        self::assertStringContainsString('40 Personen sind verknüpft.', $master->html);
        $master->submit('Verknüpfen', ['number' => 'B-104', 'figure' => $this->clara->address]);
        self::assertStringContainsString('hat eine Mitteilung bekommen', $master->html);
        self::assertSame(1, $this->a->notifications()->unread('konto-clara degen'));
        $master->get($route, ['suche' => 'clara']);
        self::assertStringContainsString('B-104', $master->html);
        self::assertStringNotContainsString('N-12', $master->html);
        self::assertSame('gamemaster', $this->call('GET', 'portal/persons?number=B-104')['persons'][0]['by']);
        $player = $this->browser('konto-otto brand');
        $player->get($route);
        self::assertSame(403, $player->page?->status);
    }

    // Nachweise

    public function testPortalLeadsTheCredential(): void
    {
        $this->link($this->clara);
        $first = $this->card(self::identity());
        self::assertSame(['issued', 'valid'], [$first['change'], $first['status']]);
        self::assertSame(\array_replace($first, ['change' => 'none']), $this->card(self::identity()), 'Derselbe Aufruf noch einmal ändert nichts.');
        self::assertCount(1, $this->a->credentials()->list($this->na, 'held', [$this->clara->id]));
        self::assertSame('valid', $this->statusAbroad($first['id']));

        self::assertSame('status', $this->card(['number' => 'PA-1', 'status' => 'suspended', 'reason' => 'Verloren gemeldet'])['change']);
        self::assertSame('suspended', $this->statusAbroad($first['id']));
        self::assertSame('valid', $this->card(self::identity())['status']);
        self::assertSame('valid', $this->statusAbroad($first['id']));

        // Neue Angaben heißen neuer Ausweis, der alte gilt nicht mehr.
        $renewed = $this->card(['claims' => ['fullName' => 'Clara Horn']] + self::identity());
        self::assertSame('renewed', $renewed['change']);
        self::assertNotSame($first['id'], $renewed['id']);
        self::assertSame(['revoked', 'valid'], [$this->statusAbroad($first['id']), $this->statusAbroad($renewed['id'])]);

        self::assertSame('revoked', $this->card(['number' => 'PA-1', 'status' => 'revoked', 'reason' => 'Eingezogen'])['status']);
        self::assertSame('none', $this->card(['number' => 'PA-1', 'status' => 'revoked'])['change']);
        self::assertSame('revoked', $this->statusAbroad($renewed['id']));
        self::assertSame('conflict', $this->card(['claims' => ['fullName' => 'Clara Horn']] + self::identity())['error']['code'], 'Ein verspäteter alter Aufruf hebt keinen Widerruf auf.');
        self::assertSame('conflict', $this->card(['number' => 'PA-1', 'status' => 'valid'])['error']['code']);
        self::assertSame('not_found', $this->card(['number' => 'PA-l', 'status' => 'revoked'])['error']['code'], 'Ein Tippfehler in der Nummer fällt auf.');

        $again = $this->card(['version' => 7, 'claims' => ['fullName' => 'Clara Horn']] + self::identity());
        self::assertSame(['renewed', 7], [$again['change'], $again['version']]);
        self::assertSame(['valid', 'outdated'], \array_values(\array_intersect_key($this->card(['number' => 'PA-1', 'version' => 6, 'status' => 'revoked']), ['change' => 1, 'status' => 1])));
        self::assertSame('valid', $this->statusAbroad($again['id']));
        [$view] = $this->call('GET', 'portal/credentials?number=PA-1')['credentials'];
        self::assertSame([$again['id'], 7, 'valid', 'identity'], [$view['id'], $view['version'], $view['status'], $view['kind']]);
        self::assertTrue($this->b->credentials()->verify($this->sb, $view['code'])['live']);
        self::assertSame([$view], $this->call('GET', 'portal/credentials')['credentials']);
        self::assertSame([], $this->w->errors);
    }

    public function testOfficeLeavesPortalCredentialsAlone(): void
    {
        $this->link($this->clara);
        $id = $this->card(self::identity())['id'];
        $otto = $this->browser('konto-otto brand');
        $otto->get('nachweise/' . $id);
        self::assertStringContainsString('unter der Nummer PA-1', $otto->html);
        self::assertStringNotContainsString('Nachweis widerrufen', $otto->html);
        $otto->post('nachweise/' . $id, ['reason' => 'Trotzdem']);
        self::assertSame(403, $otto->page?->status);
        // Ohne die Anwendung gäbe es sonst niemanden, der ihn noch widerrufen kann.
        $this->a->apps()->remove($this->na, $this->app['id']);
        $otto->get('nachweise/' . $id);
        $otto->submit('Nachweis widerrufen', ['reason' => 'Portal abgeschaltet']);
        self::assertSame('revoked', $this->statusAbroad($id));
        // Eine neue Anwendung derselben Behörde arbeitet mit den alten Nummern weiter.
        $token = $this->a->apps()->create($this->na, $this->office, 'Neues Portal', ['credential.issue'], [], portal: true)['token'];
        self::assertSame('revoked', $this->call('GET', 'portal/credentials?number=PA-1', null, 0, $token)['credentials'][0]['status']);
        self::assertSame('linked', $this->call('GET', 'portal/persons?number=B-104', null, 0, $token)['persons'][0]['link']);
    }

    public function testFirstSyncOfManyCitizens(): void
    {
        $persons = $cards = [];
        for ($i = 1; $i <= 200; $i++) {
            $persons[] = ["N-{$i}", $this->a->entities()->create($this->na, 'person', "Person {$i}")];
            $cards[] = self::identity("PA-{$i}", "N-{$i}");
        }
        self::assertSame([], $this->a->portals()->assign($this->na, $this->office, 'Bürgerportal', $persons));
        $cards[20]['status'] = 'revoked';
        $cards[30]['person'] = 'N-unbekannt';
        $cards[40]['validUntil'] = '2027-02-30';
        $cards[50]['status'] = 'suspended';
        $results = $this->call('POST', 'portal/credentials', ['credentials' => $cards])['results'];
        self::assertCount(200, $results);
        self::assertSame(197, \count(\array_filter($results, static fn (array $r): bool => ($r['change'] ?? '') === 'issued')));
        self::assertSame([null, 'revoked', 'none'], [$results[20]['id'], $results[20]['status'], $results[20]['change']], 'Alte Widerrufe kennt draußen niemand.');
        self::assertSame(['unknown_recipient', 'invalid_data'], [$results[30]['error']['code'], $results[40]['error']['code']]);
        self::assertSame('suspended', $this->statusAbroad($results[50]['id']));

        // Nach einem Abbruch schickt das Portal alles noch einmal.
        $again = $this->call('POST', 'portal/credentials', ['credentials' => $cards])['results'];
        self::assertSame(\array_column($results, 'id'), \array_column($again, 'id'));
        self::assertSame(['none'], \array_values(\array_unique(\array_column($again, 'change'))));
        $this->call('POST', 'portal/credentials', ['credentials' => [...$cards, self::identity()]], 413);

        $this->link($this->clara);
        $this->call('POST', 'portal/credentials', ['credentials' => \array_map(static fn (int $i): array => self::identity("PA-{$i}"), \range(201, 206))]);
        $page = $this->call('GET', 'portal/credentials');
        $rest = $this->call('GET', 'portal/credentials?offset=' . $page['nextOffset']);
        self::assertSame([200, 3], [\count($page['credentials']), \count($rest['credentials'])]);
        self::assertCount(203, \array_unique(\array_column([...$page['credentials'], ...$rest['credentials']], 'number')));
    }

    public function testCredentialsForOthers(): void
    {
        $milan = World::figure($this->b, $this->sb, 'Milan Horn');
        $permit = ['number' => 'G-1', 'subject' => $milan->address, 'kind' => 'licence', 'title' => 'Fischereischein'];
        $id = $this->card($permit)['id'];
        $this->w->run();
        self::assertSame('valid', $this->b->credentials()->get($this->sb, $id, 'held')['status']);
        $this->card(['number' => 'G-1', 'status' => 'revoked', 'reason' => 'Fangzeit vorbei']);
        $this->w->run();
        self::assertSame(['revoked', 'Fangzeit vorbei'], \array_values(\array_intersect_key($this->b->credentials()->get($this->sb, $id, 'held'), ['status' => 1, 'status_reason' => 1])));

        self::assertSame('not_allowed', $this->card(['number' => 'G-2', 'subject' => $this->clara->address] + $permit)['error']['code'], 'Eigene Figuren nur über die Verknüpfung.');
        $this->a->areas()->save($this->na, ['citizens' => ['mode' => Areas::OFF]]);
        $this->link($this->clara);
        self::assertSame('unsupported', $this->card(self::identity())['error']['code']);
    }

    // Grenzen

    public function testHostileInput(): void
    {
        $this->link($this->clara);
        foreach (['', 'kein json', '[]', '{"credentials":{}}', '{"credentials":[1]}', '{"credentials":"x"}', '{"credentials":[[]]}', '{}'] as $body) {
            $response = $this->w->network->send('POST', "https://navaria.example/{$this->na->handle}/mulink/api?path=portal/credentials", $body, ['Authorization' => 'Bearer ' . $this->app['token']]);
            self::assertContains($response->status, [201, 400, 422], $body);
        }
        $bad = [
            ['number' => ''], ['number' => 5], ['number' => \str_repeat('x', 81)], ['number' => "a\nb"], ['number' => ['x']], ['version' => -1], ['version' => '3'], ['version' => 1.5], ['status' => 'expired'], ['status' => ['valid']], ['kind' => 'Quatsch'], ['kind' => 7],
            ['title' => ''], ['title' => \str_repeat('x', 201)], ['title' => ['a' => 1]], ['claims' => 'x'], ['claims' => ['a', 'b']], ['claims' => ['a' => ['b' => 1]]], ['claims' => ['a' => 1.5]], ['claims' => ['a' => null]], ['claims' => \array_fill_keys(\range(100, 151), 'x')],
            ['claims' => ['a' => \str_repeat('x', 2001)]], ['validUntil' => 'morgen'], ['validUntil' => 20270101], ['validFrom' => '2027-05-01', 'validUntil' => '2027-04-01'], ['person' => ['B-104']], ['subject' => $this->clara->address], ['issuer' => $this->na->entityId()], ['issuer' => 'x'], ['reason' => 5], ['Titel' => 'Tippfehler'],
        ];
        foreach ($bad as $change) {
            $result = $this->card($change + self::identity());
            self::assertContains($result['error']['code'] ?? $result, ['invalid_data', 'not_allowed', 'not_found'], \json_encode($change, \JSON_THROW_ON_ERROR));
        }
        foreach ([['figure' => 'x'], ['figure' => 'clara.degen@sorben.example'], ['figure' => $this->office->address], ['figure' => ['x']], ['login' => 5], [], ['figure' => $this->clara->address, 'konto' => '1']] as $change) {
            self::assertArrayHasKey('error', $this->person(['number' => 'B-1'] + $change), \json_encode($change, \JSON_THROW_ON_ERROR));
        }
        self::assertSame([], $this->a->credentials()->list($this->na, 'issued'));
        $this->call('GET', 'portal/quatsch', null, 404);
        $this->call('POST', 'portal', '{}', 404);
        $weak = $this->a->apps()->create($this->na, $this->office, 'Nur Visa', ['visa.application.*'], ['*'], portal: true)['token'];
        $this->call('GET', 'portal/persons', null, 403, $weak);
        self::assertSame('not_allowed', $this->call('POST', 'portal/persons', ['persons' => [['number' => 'B-1', 'figure' => $this->clara->address]]], 0, $weak)['results'][0]['error']['code']);
        self::assertSame([], $this->w->errors);
    }

    /** Was das Portal bearbeitet, wartet bei ihm und bei niemandem sonst, auch nicht in der Liste für viele auf einmal. */
    public function testWaitingCasesBelongToThePortal(): void
    {
        $milan = World::figure($this->b, $this->sb, 'Milan Horn');
        $office = $this->b->entities()->resolve($this->office->address)->id;
        $cases = \array_map(fn (string $purpose): CaseFile => $this->b->cases()->open($this->sb, Actor::figure($milan), 'visa.application', $milan->id, ['authority' => [$office]], ['purpose' => $purpose, 'arrival' => '2027-05-01']), ['Besuch', 'Handel', 'Studium']);
        $this->w->run();
        $clerk = Actor::figure($this->a->entities()->byName($this->na, 'otto.brand'));
        $open = fn (): array => $this->a->cases()->list($this->na, ['type' => 'visa.application', 'open' => true]);
        $todo = fn (Actor $actor): int => ($waiting = (new Todo($this->a, $this->na, $actor))->waiting([$this->office->id])) === ['steps' => [], 'ids' => []] ? 0 : $this->a->cases()->count($this->na, ['waiting' => $waiting]);
        self::assertSame([0, []], [$todo($clerk), (new Todo($this->a, $this->na, $clerk))->actions($open()[0])]);
        self::assertSame(3, $this->call('GET', 'overview')['counts']['waitingCases']);
        self::assertCount(3, $this->call('GET', 'cases?waiting=1')['cases']);
        $picked = \array_fill_keys(\array_column($open(), 'id'), 1);
        $results = (new Bulk($this->a))->run($this->na, $clerk, $picked, \array_column($open(), null, 'id'), 'refuse', '', 'Zu spät', static fn (string $id): string => Codec::uuid());
        self::assertSame(['skipped'], \array_values(\array_unique(\array_column($results, 'result'))));
        self::assertStringContainsString('eigenes Portal', $results[0]['reason']);

        // Darf die Anwendung nur lesen, kann sie nichts entscheiden. Dann ist wieder das Amt an der Reihe.
        $this->a->apps()->update($this->na, $this->app['id'], 'Bürgerportal', ['visa.application.*'], ['case.visa.application'], '', true, true);
        self::assertSame(3, $todo($clerk));
        $this->a->apps()->update($this->na, $this->app['id'], 'Bürgerportal', ['visa.application.*'], ['case.visa.application'], '', true, false);
        $results = $this->call('POST', 'cases/actions', ['action' => 'refuse', 'reason' => 'Die Grenze ist zu.', 'cases' => \array_map(static fn (CaseFile $c): array => ['id' => $c->id, 'seq' => 1], $cases)])['results'];
        self::assertSame(['done'], \array_values(\array_unique(\array_column($results, 'result'))));
        $this->w->run();
        self::assertSame('refused', $this->b->cases()->get($this->sb, $cases[0]->id)->status);
        self::assertSame([], $this->w->errors);
    }

    public function testServicesAndRegistersFollowThePortal(): void
    {
        $services = fn (): array => \array_column($this->b->offers()->remote($this->na->id), 'title');
        $visa = ['type' => 'visa.application', 'title' => 'Touristenvisum', 'description' => 'Bis 90 Tage'];
        $this->call('POST', 'portal/services', ['services' => [$visa, ['type' => 'visa.application', 'title' => 'Arbeitsvisum']]]);
        self::assertSame(['Arbeitsvisum', 'Touristenvisum'], $services());
        $this->call('POST', 'portal/services', ['services' => [['description' => 'Bis 60 Tage'] + $visa]]);
        self::assertSame(['Touristenvisum'], $services());
        self::assertSame('Bis 60 Tage', $this->b->offers()->remote($this->na->id)[0]['description']);
        $this->call('POST', 'portal/services', ['services' => [['type' => 'gibt.es.nicht']]], 422);

        $items = ['register' => 'vereine', 'title' => 'Vereinsregister', 'items' => [['number' => 'V 1', 'title' => 'Segelverein Navhafen', 'data' => ['Sitz' => 'Navhafen']]]];
        $this->call('POST', 'portal/register', $items, 403);
        $registrar = $this->a->apps()->create($this->na, $this->a->entities()->local($this->na->entityId()), 'Registerportal', ['register.manage'], [])['token'];
        $id = $this->call('POST', 'portal/register', $items, 0, $registrar)['results'][0]['id'];
        $items['items'][0]['title'] = 'Segelverein Navhafen e. V.';
        $items['items'][] = ['number' => 'V 2', 'title' => 'Chor', 'status' => 'quatsch'];
        $results = $this->call('POST', 'portal/register', $items, 0, $registrar)['results'];
        self::assertSame([$id, 'invalid_data'], [$results[0]['id'], $results[1]['error']['code']]);
        $register = $this->a->registers()->bySlug($this->na, 'vereine');
        self::assertSame(['Segelverein Navhafen e. V.'], \array_column($this->a->registers()->items($register['id']), 'title'));
        $this->call('POST', 'portal/register', ['register' => 'vereine', 'items' => [['number' => 'V 1', 'remove' => true]]], 0, $registrar);
        self::assertSame([], $this->a->registers()->items($register['id']));
    }

    // Betrieb

    /** Fällt das Portal aus, bleibt der letzte Stand, der Betreiber sieht es, und danach geht es von selbst weiter. */
    public function testOutageAndReturn(): void
    {
        $this->a->apps()->update($this->na, $this->app['id'], 'Bürgerportal', ['credential.issue', 'visa.application.*'], ['person.*', 'case.visa.application'], self::URL . 'meldung', true);
        $received = [];
        $up = false;
        $this->w->network->services[self::URL . 'meldung'] = static function (string $body) use (&$received, &$up): Response {
            if (!$up) {
                return new Response(502, '');
            }
            \array_push($received, ...\array_column(\json_decode($body, true)['events'], 'topic'));

            return new Response(204, '');
        };
        $this->link($this->clara);
        $id = $this->card(self::identity())['id'];
        $milan = World::figure($this->b, $this->sb, 'Milan Horn');
        $case = $this->b->cases()->open($this->sb, Actor::figure($milan), 'visa.application', $milan->id, ['authority' => [$this->b->entities()->resolve($this->office->address)->id]], ['purpose' => 'Besuch', 'arrival' => '2027-05-01']);
        $titles = fn (): array => \array_column($this->a->alerts()->all($this->na), 'title');
        $this->w->run();
        self::assertNotContains('„Bürgerportal“ ist nicht erreichbar', $titles(), 'Ein Aussetzer ist noch kein Ausfall.');
        for ($i = 0; $i < 8; $i++) {
            $this->w->clock->advance(3600);
            $this->w->run(1);
        }
        self::assertContains('„Bürgerportal“ ist nicht erreichbar', $titles());
        self::assertSame('valid', $this->statusAbroad($id));
        self::assertSame('submitted', $this->b->cases()->get($this->sb, $case->id)->status, 'Der Antrag ist angekommen und wartet.');
        $operator = $this->browser('betreiber', true);
        $operator->get('verwaltung/bereiche/visa');
        self::assertStringContainsString('Gestört', $operator->html);
        self::assertStringContainsString('HTTP 502', $operator->html);

        // Liegt etwas zu lange im Portal, fällt auch das auf.
        $this->w->clock->advance(6 * 86400);
        self::assertContains('Bürgeramt: Ein Vorgang bleibt liegen', $titles());

        // Das Portal kommt zurück und fragt selbst nach. Die Meldungen folgen dann gleich, nicht erst nach Stunden.
        $up = true;
        self::assertSame('visa.application', $this->call('GET', 'cases?open=1')['cases'][0]['type']);
        $this->w->run(1);
        self::assertSame(['person.linked', 'case.visa.application'], $received);
        self::assertNotContains('„Bürgerportal“ ist nicht erreichbar', $titles());
        $this->call('POST', "cases/{$case->id}/actions", ['action' => 'grant', 'data' => ['validFrom' => '2027-05-01', 'validUntil' => '2027-05-20'], 'seq' => 1]);
        $this->w->run();
        self::assertSame('granted', $this->b->cases()->get($this->sb, $case->id)->status);
        self::assertSame([], $this->w->errors);
    }

    public function testConnectingSuggestsOnlyWhatIsNeeded(): void
    {
        $this->a->apps()->remove($this->na, $this->app['id']);
        $operator = $this->browser('betreiber', true);
        $operator->get('verwaltung/bereiche/visa');
        self::assertStringContainsString('Noch ist keine Anwendung angeschlossen', $operator->html);
        $operator->follow('#anwendungen/neu#');
        self::assertStringContainsString('value="Bürgerportal"', $operator->html);
        $operator->submit('Anschließen', ['entity' => $this->office->id]);
        $app = $this->a->apps()->list($this->na)[0];
        self::assertEqualsCanonicalizing(['citizenship.application.*', 'identity.application.*', 'passport.application.*', 'visa.application.*', 'credential.issue'], $app['scopes']);
        self::assertEqualsCanonicalizing(['case.citizenship.application', 'case.identity.application', 'case.passport.application', 'case.visa.application', 'person.*'], $app['topics']);
        $operator->follow('#/personen#');
        self::assertStringContainsString('Noch keine Personen', $operator->html);
        $operator->get('verwaltung/bereiche/citizens');
        self::assertStringContainsString('Wartet auf das Portal', $operator->html);
        $overview = $this->call('GET', 'portal', null, 0, $this->a->apps()->renewToken($this->na, $app['id']));
        self::assertSame(['citizens', 'visa'], \array_column(\array_filter($overview['areas'], static fn (array $a): bool => $a['mode'] === 'portal'), 'area'));
        $operator->get('verwaltung/bereiche/citizens');
        self::assertStringContainsString('Verbunden', $operator->html);
        $this->a->portals()->ask($this->na, Actor::app($this->office, 'Bürgerportal', ['*']), 'B-1', $this->clara);
        $operator->get('anwendungen');
        $operator->crawl('Betreiber');
    }
}
