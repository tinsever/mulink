<?php

declare(strict_types=1);

namespace MuLink\Tests\Attacks;

use MuLink\Federation\State;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Modules\Areas;
use MuLink\Node;
use MuLink\Support\UserError;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\World;

/** Portal des Staates ist nur, was ein Betreiber so gekennzeichnet hat. */
final class PortalMarkTest extends AttackCase
{
    private const URL = 'https://portal.navaria.example/';

    private const OWN = 'ein eigenes Portal deines Staates';

    /** @return array{World, Node, State, Node, State, Entity} */
    private function led(): array
    {
        [$w, $a, $na, $b, $sb] = $this->two();
        $office = World::office($a, $na, 'Bürgeramt', 'Leitung', World::figure($a, $na, 'Otto'), ['*']);
        $a->areas()->save($na, ['citizens' => ['mode' => Areas::PORTAL, 'title' => 'Bürgerportal', 'url' => self::URL], 'visa' => ['mode' => Areas::PORTAL, 'title' => 'Bürgerportal', 'url' => self::URL]]);

        return [$w, $a, $na, $b, $sb, $office];
    }

    private static function consent(World $w, Browser $b, string $host): string
    {
        $client = "https://{$host}/client.json";
        $w->network->static[$client] = Response::json(['client_id' => $client, 'client_name' => 'Bürgerportal Navaria', 'redirect_uris' => ["https://{$host}/zurueck"], 'token_endpoint_auth_method' => 'none']);
        $html = $b->get('anmeldung/freigabe', ['client_id' => $client, 'redirect_uri' => "https://{$host}/zurueck", 'response_type' => 'code', 'scope' => 'openid', 'code_challenge_method' => 'S256', 'code_challenge' => \str_repeat('a', 43)]);
        self::assertStringContainsString($host, $html, 'Voraussetzung: Die Freigabe erscheint.');

        return $html;
    }

    public function testApplicationOfAPlayerIsNeverAPortal(): void
    {
        [$w, $a, $na] = $this->two();
        $mallory = World::figure($a, $na, 'Mallory');
        $victim = World::figure($a, $na, 'Opfer');
        $b = self::visitor($a, $na, 'konto-mallory');
        $b->get('anwendungen/neu');
        self::assertStringNotContainsString('name="portal"', $b->html);
        $b->submit('Anschließen', ['name' => 'Bürgeramt', 'webhook' => 'https://boese.example/hook', 'scopes' => ['*']]);
        self::assertSame(1, \preg_match('/mulink_[A-Za-z0-9_-]{20,}/', $b->html, $m), \strip_tags($b->html));
        $app = $a->apps()->list($na)[0];
        // Auch ein nachgebautes Formular hilft nicht.
        $b->post('anwendungen/' . $app['id'], ['_form' => 'save', 'name' => 'Bürgeramt', 'webhook' => 'https://boese.example/hook', 'scopes' => ['*'], 'active' => '1', 'portal' => '1']);
        self::assertFalse($a->apps()->get($na, $app['id'])['portal']);
        self::assertStringNotContainsString(self::OWN, self::consent($w, self::visitor($a, $na, 'konto-opfer'), 'boese.example'));
        [$status, $answer] = self::call($a, $na, $m[0], 'portal/persons', ['persons' => [['number' => 'B-1', 'figure' => $victim->address]]]);
        self::assertSame([403, 0], [$status, $a->notifications()->unread('konto-opfer')], \json_encode($answer));
        try {
            $a->apps()->create($na, $mallory, 'Bürgeramt', ['*'], ['*'], portal: true);
            self::fail('Eine Figur bekommt kein Portal des Staates.');
        } catch (UserError $e) {
            self::assertSame('portal', $e->field);
        }
    }

    public function testAssistantOfAnAuthorityDoesNotReplaceItsPeople(): void
    {
        [$w, $a, $na, $b, $sb, $office] = $this->led();
        $a->apps()->create($na, $office, 'Assistent', ['*'], ['*'], 'https://ki.example/hook');
        $milan = World::figure($b, $sb, 'Milan');
        $b->entities()->resolve($office->address);
        $open = static fn (string $why): string => $b->cases()->open($sb, Actor::figure($milan), 'visa.application', $milan->id, ['authority' => [$office->id]], ['purpose' => $why, 'arrival' => '2027-06-01'])->id;
        $w->clock->advance(5);
        $first = $open('Urlaub');
        $w->run();
        $otto = self::visitor($a, $na, 'konto-otto');
        $otto->get('vorgaenge/' . $first);
        self::assertStringContainsString('Visum erteilen', $otto->html);
        self::assertStringNotContainsString(self::OWN, self::consent($w, $otto, 'ki.example'));
        self::assertSame([], $a->portals()->appsFor($na, 'visa'));

        // Erst das gekennzeichnete Portal übernimmt.
        $operator = self::visitor($a, $na, 'betreiber', true);
        $operator->get('anwendungen/neu', ['bereich' => 'visa']);
        $operator->submit('Anschließen', ['entity' => $office->id, 'webhook' => 'https://meldung.navaria.example/hook']);
        self::assertSame(['Bürgerportal'], \array_column($a->portals()->appsFor($na, 'visa'), 'name'), \strip_tags($operator->html));
        $otto->get('vorgaenge/' . $first);
        self::assertStringContainsString('Diesen Vorgang bearbeitet „Bürgerportal“', $otto->html);
        self::assertStringContainsString(self::OWN, self::consent($w, $otto, 'meldung.navaria.example'));

        // Wer ein Amt hat, lenkt das Portal nicht auf eine andere Seite um und nimmt die Kennzeichnung nicht weg.
        $portal = $a->portals()->appsFor($na, 'visa')[0];
        $otto->get('anwendungen/' . $portal['id']);
        $otto->submit('Speichern', ['webhook' => 'https://boese.example/hook']);
        self::assertStringContainsString('Die Adresse eines Portals ändert nur ein Betreiber.', $otto->html);
        $otto->get('anwendungen/' . $portal['id']);
        $otto->submit('Speichern', ['name' => 'Portal']);
        self::assertSame([true, 'Portal', 'https://meldung.navaria.example/hook'], [($now = $a->apps()->get($na, $portal['id']))['portal'], $now['name'], $now['webhook_url']]);
    }

    /** Nach einer Aktualisierung steht in der neuen Spalte noch nichts. */
    public function testPortalsFromOlderVersionsStay(): void
    {
        [, $a, $na, , , $office] = $this->led();
        $a->notifications()->setOperatorAccounts(static fn (): array => ['betreiber']);
        $mallory = World::figure($a, $na, 'Mallory');
        $make = static function (Entity $entity, string $name, array $scopes, string $webhook = '') use ($a, $na): void {
            $a->apps()->create($na, $entity, $name, $scopes, [], $webhook);
        };
        $portals = static function () use ($a, $na): array {
            $a->db->run('UPDATE {app} SET portal = NULL');

            return \array_column(\array_filter($a->apps()->list($na), static fn (array $app): bool => $app['portal']), 'name');
        };
        $scopes = ['credential.issue'];
        $make($mallory, 'Bürgerportal', ['*'], self::URL . 'hook');
        $make($office, 'Assistent', ['*']);
        self::assertSame([], $portals(), 'Unklar: Darüber entscheidet ein Betreiber.');
        self::assertSame(['Bitte kennzeichne dein Portal'], \array_column($a->db->all('SELECT title FROM {notification} WHERE account_id = ? AND route = ?', ['betreiber', 'anwendungen']), 'title'));

        $make($office, 'Alte Verwaltung', $scopes);
        self::assertSame(['Alte Verwaltung'], $portals(), 'Die einzige Anwendung, die für diese Bereiche gemacht ist');
        $make($office, 'Zweites Programm', $scopes, self::URL . 'meldung');
        self::assertSame(['Zweites Programm'], $portals(), 'Der Bereich zeigt auf denselben Host.');
        self::assertSame(['Bitte kennzeichne dein Portal'], \array_column($a->db->all('SELECT title FROM {notification} WHERE account_id = ? AND route = ?', ['betreiber', 'anwendungen']), 'title'));

        $a->areas()->save($na, ['citizens' => ['mode' => Areas::BUILTIN], 'visa' => ['mode' => Areas::BUILTIN]]);
        self::assertSame([], $portals(), 'Ohne Bereich kein Portal');
    }
}
