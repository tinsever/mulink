<?php

declare(strict_types=1);

namespace MuLink\Tests;

use MuLink\Apps\Api;
use MuLink\Apps\OpenApi;
use MuLink\Apps\Route;
use MuLink\Apps\Shape;
use MuLink\Federation\State;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Tests\Support\Browser;
use MuLink\Tests\Support\TestSession;
use MuLink\Tests\Support\World;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

/** Die Schnittstelle für Anwendungen: Selbstbeschreibung, neue Pfade, Blättern und Grenzen. */
final class InterfaceTest extends TestCase
{
    /** @param array<string, mixed>|null $body */
    private static function send(World $w, State $state, string $token, string $path, ?array $body = null): Response
    {
        return $w->network->send($body === null ? 'GET' : 'POST', "https://{$state->address}/{$state->handle}/mulink/api?path=" . $path, $body === null ? '' : Codec::json($body ?: new \stdClass()), $token === '' ? [] : ['Authorization' => 'Bearer ' . $token]);
    }

    /** @param array<string, mixed>|null $body @return array{int, array<string, mixed>} */
    private static function call(World $w, State $state, string $token, string $path, ?array $body = null): array
    {
        $response = self::send($w, $state, $token, $path, $body);

        return [$response->status, Codec::object($response->body)];
    }

    /** Zwei verbundene Staaten. In Sorben handelt eine Anwendung für den Staat selbst. @return array{World, Node, State, Node, State, string} */
    private function pair(): array
    {
        $w = new World();
        $a = $w->node('navaria.example');
        $b = $w->node('sorben.example');
        $na = $w->state('', 'Navaria', $a);
        $sb = $w->state('', 'Sorben', $b);
        $w->connect($a, $na, $b, $sb);
        $token = $b->apps()->create($sb, $b->entities()->local($sb->entityId()), 'Staatskanzlei', ['*'], ['*'])['token'];

        return [$w, $a, $na, $b, $sb, $token];
    }

    public function testEveryRouteDescribesItself(): void
    {
        $w = new World([\dirname(__DIR__, 2) . '/modules']);
        $node = $w->node('sorben.example');
        $state = $w->state('', 'Sorben', $node);
        foreach (\array_keys($node->modules()->all()) as $id) {
            $node->modules()->enable($state, $id);
        }
        $routes = $node->api()->routes();
        self::assertGreaterThan(60, \count($routes));
        self::assertSame(\count($routes), \count($node->api()->routes($state)));
        $names = [];
        foreach ($routes as $route) {
            $where = "{$route->method} {$route->path}";
            self::assertFalse($route->isPrefix, "{$where} hat keine Beschreibung.");
            self::assertNotSame('', $route->title, $where);
            self::assertStringEndsWith('.', $route->text, $where);
            self::assertDoesNotMatchRegularExpression('/ [–—] /u', $route->text . $route->title, $where);
            foreach ($route->placeholders() as $name) {
                self::assertArrayHasKey($name, $route->params, $where);
            }
            foreach ($route->shape()['properties'] ?? [] as $name => $shape) {
                self::assertNotSame('', $shape['description'] ?? (isset($shape['$ref']) ? 'Verweis' : ''), "{$where}: {$name} hat keine Erklärung.");
            }
            // Beispiele nennen nur Angaben, die es gibt. Beim Handeln passen sie genau zur Form.
            $known = [...\array_keys($route->shape()['properties'] ?? []), ...$route->placeholders()];
            self::assertSame([], \array_values(\array_diff(\array_keys($route->example), $known)), $where);
            self::assertExplained($route->output ?? [], $where);
            if (!$route->isRead()) {
                self::assertNotSame('', $route->scope, "{$where} nennt keine Befugnis.");
                self::assertMatches($node->api(), $route->shape(), Codec::json(\array_diff_key($route->example, \array_flip($route->placeholders())) ?: new \stdClass()), $where);
            }
            $names[] = $route->name();
        }
        self::assertSame($names, \array_unique($names));
        foreach ($node->api()->schemas() as $name => $shape) {
            self::assertExplained($shape, $name);
        }
        self::assertSame([], $w->errors);
    }

    /** Auch jedes Feld einer Antwort sagt, was es bedeutet. @param array<string, mixed> $shape */
    private static function assertExplained(array $shape, string $where): void
    {
        foreach ($shape['properties'] ?? [] as $name => $field) {
            self::assertTrue(isset($field['$ref']) || ($field['description'] ?? $field['anyOf'][0]['$ref'] ?? '') !== '', "{$where}: {$name} hat keine Erklärung.");
            self::assertExplained($field, "{$where}.{$name}");
        }
        if (isset($shape['items'])) {
            self::assertExplained((array)$shape['items'], $where . '[]');
        }
    }

    public function testTheDescriptionIsValidOpenApi(): void
    {
        $w = new World([\dirname(__DIR__, 2) . '/modules']);
        $node = $w->node('sorben.example');
        $state = $w->state('', 'Sorben', $node);
        $get = static fn (): array => Codec::object(self::send($w, $state, '', 'openapi')->body);
        self::assertArrayNotHasKey('/bank/accounts', $get()['paths']);
        $node->modules()->enable($state, 'wisim');
        $node->modules()->enable($state, 'boerse');
        $response = self::send($w, $state, '', 'openapi');
        self::assertSame(200, $response->status);
        $document = \json_decode($response->body);

        $validator = new Validator();
        $validator->setMaxErrors(10);
        $validator->parser()->setOption('allowDefaults', false);
        // Die Prüfbibliothek sucht `$dynamicRef` am falschen Ort. Gemeint ist die Form eines Schemas in derselben Datei.
        $schema = \json_decode(\str_replace('"$dynamicRef": "#meta"', '"$ref": "#/$defs/schema"', (string)\file_get_contents(__DIR__ . '/fixtures/openapi-3.1.schema.json')));
        $result = $validator->validate($document, $schema);
        self::assertTrue($result->isValid(), $result->isValid() ? '' : (string)\json_encode((new ErrorFormatter())->format($result->error()), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES));

        // Jeder Verweis führt zu einer Form, und jede Form ist gültiges JSON Schema.
        \preg_match_all('~"\$ref":"#/components/(schemas|responses)/([^"]+)"~', $response->body, $refs, \PREG_SET_ORDER);
        self::assertNotEmpty($refs);
        foreach ($refs as [, $part, $name]) {
            self::assertObjectHasProperty($name, $document->components->{$part});
        }
        $data = Codec::object($response->body);
        self::assertSame('https://sorben.example/sorben/x/api?path=', $data['servers'][0]['url']);
        self::assertSame([], $data['paths']['/openapi']['get']['security']);
        self::assertArrayHasKey('/bank/accounts/{number}/entries', $data['paths']);
        self::assertArrayHasKey('/boerse/orders', $data['paths']);
        self::assertSame(['Retry-After'], \array_keys($data['components']['responses']['Error429']['headers']));
    }

    /** Antworten müssen die Form haben, die die Beschreibung verspricht. */
    public function testAnswersMatchTheirDescription(): void
    {
        [$w, $a, $na, $b, $sb, $token] = $this->pair();
        $clara = World::figure($a, $na, 'Clara Degen');
        $milan = World::figure($b, $sb, 'Milan Horn');
        World::office($b, $sb, 'Archiv', 'Leitung', $milan, ['*']);
        $case = $a->cases()->open($na, Actor::figure($clara), 'application.general', $clara->id, ['authority' => [$sb->entityId()]], ['subject' => 'Bitte um Auskunft', 'text' => 'Wie alt ist Sorben?']);
        $a->mailbox()->send($na, Actor::figure($clara), $clara, [$a->entities()->resolve('sorben.example')], 'Gruß', 'Aus Navaria');
        $w->run();
        $call = static fn (string $path, ?array $body = null): array => self::call($w, $sb, $token, $path, $body);
        self::assertSame(201, $call('registers', ['title' => 'Gesetze'])[0]);
        $item = $call('registers/gesetze/items', ['title' => 'Verfassung', 'data' => ['Artikel' => 12]])[1]['id'];
        $service = $call('services', ['type' => 'application.general', 'institution' => 'archiv@sorben.example'])[1]['id'];
        $event = $call('events', ['topic' => 'news.article', 'title' => 'Hallo'])[1]['id'];
        $mail = $call('mail')[1]['mail'][0]['id'];
        $values = ['partners/{id}' => "partners/{$na->id}", 'definitions/{type}' => 'definitions/visa.application', 'entities/{id}' => "entities/{$clara->id}", 'cases/{id}' => "cases/{$case->id}", 'mail/{id}' => "mail/{$mail}", 'events/{id}' => "events/{$event}", 'registers/{slug}' => 'registers/gesetze'];
        $checked = 0;
        foreach ($b->api()->routes($sb) as $route) {
            if (!$route->isRead() || $route->output === null || $route->path === 'credentials/{code}') {
                continue;
            }
            $path = $route->path === 'registers/{slug}/items/{id}' ? "registers/gesetze/items/{$item}" : $route->path;
            foreach ($values as $pattern => $value) {
                $path = \str_starts_with($path . '/', $pattern . '/') ? $value . \substr($path, \strlen($pattern)) : $path;
            }
            self::assertStringNotContainsString('{', $path);
            $response = self::send($w, $sb, $token, $path);
            self::assertSame(200, $response->status, $path . ': ' . $response->body);
            self::assertMatches($b->api(), $route->output, $response->body, $path);
            $checked++;
        }
        self::assertGreaterThan(20, $checked);
        foreach ([["services/{$service}", 'services/{id}', ['active' => false]], ["mail/{$mail}/read", 'mail/{id}/read', []], ["events/{$event}/withdraw", 'events/{id}/withdraw', []]] as [$path, $pattern, $body]) {
            $response = self::send($w, $sb, $token, $path, $body);
            self::assertSame(201, $response->status, $path . ': ' . $response->body);
            self::assertMatches($b->api(), \array_values(\array_filter($b->api()->routes(), static fn (Route $r): bool => !$r->isRead() && $r->path === $pattern))[0]->output, $response->body, $path);
        }
        self::assertSame([], $w->errors);
    }

    /** @param array<string, mixed> $shape */
    private static function assertMatches(Api $api, array $shape, string $body, string $where): void
    {
        $schema = \str_replace(Shape::REF, '#/$defs/', Codec::json($shape + ['$defs' => $api->schemas()]));
        $result = (new Validator())->validate(\json_decode($body), \json_decode($schema));
        self::assertTrue($result->isValid(), $where . ': ' . ($result->isValid() ? '' : (string)\json_encode((new ErrorFormatter())->format($result->error()), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)) . "\n{$body}");
    }

    public function testRegistersAndServicesCanBeKept(): void
    {
        [$w, $a, $na, $b, $sb, $token] = $this->pair();
        $archive = $b->entities()->create($sb, 'institution', 'Archiv');
        $weak = $b->apps()->create($sb, $archive, 'Archivprogramm', ['*'], [])['token'];
        $call = static fn (string $path, ?array $body = null): array => self::call($w, $sb, $token, $path, $body);
        $item = ['title' => 'Verfassung', 'number' => '1', 'text' => 'Artikel 1', 'effective' => '2027-01-01', 'data' => ['Seiten' => 12], 'id' => Codec::uuid()];

        // Eine Behörde hält keine Register des Staates.
        self::assertSame(403, self::call($w, $sb, $weak, 'registers', ['title' => 'Eigenes'])[0]);
        self::assertSame([201, ['id' => 'gesetze', 'title' => 'Gesetze', 'description' => '', 'public' => false, 'items' => 0]], $call('registers', ['title' => 'Gesetze', 'public' => false]));
        self::assertSame(403, self::call($w, $sb, $weak, 'registers/gesetze/items', $item)[0]);
        [$status, $first] = $call('registers/gesetze/items', $item);
        self::assertSame([201, $item['id'], 'Artikel 1', ['Seiten' => 12], '2027-01-01T00:00:00Z', false], [$status, $first['id'], $first['text'], $first['data'], $first['effectiveAt'], $first['fromCase']]);
        self::assertSame($first, $call('registers/gesetze/items', $item)[1], 'Dieselbe Kennung legt nichts doppelt an.');
        // Interne Register verlangen eine Befugnis beim Staat.
        $land = $b->entities()->local($sb->entityId());
        $reader = $b->apps()->create($sb, $land, 'Statistik', ['register.read'], [])['token'];
        $other = $b->apps()->create($sb, $land, 'Kalender', ['mail.send'], [])['token'];
        foreach ([[$reader, ['gesetze'], 200], [$weak, [], 404], [$other, [], 404]] as [$key, $seen, $expected]) {
            self::assertSame($seen, \array_column(self::call($w, $sb, $key, 'registers')[1]['registers'], 'id'));
            self::assertSame([$expected, $expected], [self::call($w, $sb, $key, 'registers/gesetze')[0], self::call($w, $sb, $key, "registers/gesetze/items/{$first['id']}")[0]]);
        }
        self::assertSame(403, self::call($w, $sb, $reader, 'registers/gesetze/items', $item)[0], 'Lesen ist nicht führen.');
        self::assertSame('ended', $call("registers/gesetze/items/{$first['id']}", ['status' => 'ended'])[1]['status']);
        self::assertSame(['Artikel 1', '1'], [($now = $call("registers/gesetze/items/{$first['id']}")[1])['text'], $now['number']], 'Was fehlt, bleibt.');
        self::assertSame(422, $call("registers/gesetze/items/{$first['id']}", ['status' => 'kaputt'])[0]);
        self::assertSame(422, $call("registers/gesetze/items/{$first['id']}", ['data' => ['tief' => ['a' => 1]]])[0]);
        self::assertSame(422, $call("registers/gesetze/items/{$first['id']}", ['effective' => 'morgen'])[0]);
        $call('registers/gesetze/items', ['title' => 'Haushalt', 'number' => '2']);
        $page = $call('registers/gesetze&limit=1')[1];
        self::assertSame([['1'], 1], [\array_column($page['items'], 'number'), $page['nextOffset']]);
        $page = $call('registers/gesetze&limit=1&offset=1')[1];
        self::assertSame([['2'], false], [\array_column($page['items'], 'number'), isset($page['nextOffset'])]);
        self::assertTrue($call('registers/gesetze', ['public' => true])[1]['public']);

        // Aus einem Vorgang übernommene Einträge bleiben.
        $register = $b->registers()->bySlug($sb, 'gesetze');
        $kept = $b->registers()->put($sb, $register['id'], ['title' => 'Vertrag', 'source' => 'fall:1']);
        self::assertSame(409, $call("registers/gesetze/items/{$kept}/remove", [])[0]);
        self::assertSame(201, $call("registers/gesetze/items/{$first['id']}/remove", [])[0]);
        self::assertSame(404, $call("registers/gesetze/items/{$first['id']}")[0]);
        self::assertSame(404, $call('registers/fehlt')[0]);

        // Leistungen
        self::assertSame(403, self::call($w, $sb, $weak, 'services', ['type' => 'application.general', 'institution' => $archive->id])[0]);
        self::assertSame(422, $call('services', ['type' => 'treaty', 'institution' => $archive->id])[0]);
        self::assertSame(422, $call('services', ['type' => 'application.general', 'institution' => $na->entityId()])[0]);
        $offer = ['type' => 'application.general', 'institution' => 'archiv@sorben.example', 'title' => 'Auskunft', 'id' => Codec::uuid()];
        self::assertSame($call('services', $offer), $call('services', $offer));
        self::assertSame(['Auskunft'], \array_column($call('services')[1]['services'], 'title'));
        $foreign = $a->apps()->create($na, $a->entities()->local($na->entityId()), 'Kanzlei', ['*'], [])['token'];
        [, $theirs] = self::call($w, $na, $foreign, 'services&state=' . $sb->id);
        self::assertSame([[null, 'Auskunft']], \array_map(static fn (array $s): array => [$s['id'], $s['title']], $theirs['services']));
        $call("services/{$offer['id']}", ['active' => false]);
        self::assertSame([[], ['Auskunft']], [$call('services')[1]['services'], \array_column($call('services&all=1')[1]['services'], 'title')]);
        self::assertSame(403, self::call($w, $sb, $weak, 'services&all=1')[0]);
        self::assertSame(201, $call("services/{$offer['id']}/remove", [])[0]);
        self::assertSame(404, $call("services/{$offer['id']}", [])[0]);
        self::assertSame([], $w->errors);
    }

    public function testMailCanBeAnsweredAndFiled(): void
    {
        [$w, $a, $na, $b, $sb, $token] = $this->pair();
        $clara = World::figure($a, $na, 'Clara Degen');
        $other = $b->apps()->create($sb, $b->entities()->create($sb, 'institution', 'Archiv'), 'Archiv', ['*'], ['*'])['token'];
        $a->mailbox()->send($na, Actor::figure($clara), $clara, [$a->entities()->resolve('sorben.example')], 'Frage', 'Wann ist geöffnet?');
        $w->run();
        $call = static fn (string $path, ?array $body = null): array => self::call($w, $sb, $token, $path, $body);
        [$mail] = $call('mail&unread=1')[1]['mail'];
        self::assertSame(404, self::call($w, $sb, $other, "mail/{$mail['id']}")[0]);
        self::assertSame(404, self::call($w, $sb, $other, "mail/{$mail['id']}/reply", ['text' => 'x'])[0]);
        self::assertFalse($call("mail/{$mail['id']}")[1]['read'], 'Lesen allein markiert nichts.');
        self::assertTrue($call("mail/{$mail['id']}/read", [])[1]['read']);
        self::assertSame([], $call('mail&unread=1')[1]['mail']);

        $answer = ['text' => 'Um neun.', 'id' => Codec::uuid()];
        [$status, $sent] = $call("mail/{$mail['id']}/reply", $answer);
        self::assertSame([201, $sent], [$status, $call("mail/{$mail['id']}/reply", $answer)[1]]);
        $w->run();
        [$got] = $a->mailbox()->list([$clara->id], 'inbox');
        self::assertSame(['AW: Frage', 'Um neun.', $mail['mail']], [$got['subject'], $got['body'], $got['reply_to']]);
        self::assertCount(1, $a->mailbox()->list([$clara->id], 'inbox'));
        self::assertSame(['Frage', 'AW: Frage'], \array_column($call("mail&thread={$mail['thread']}")[1]['mail'], 'subject'));
        self::assertSame(['delivered'], \array_values($call('mail&folder=sent')[1]['mail'][0]['delivery']));

        self::assertSame('archive', $call("mail/{$mail['id']}/move", ['folder' => 'archive'])[1]['folder']);
        self::assertSame(422, $call("mail/{$mail['id']}/move", ['folder' => 'keller'])[0]);
        self::assertSame(422, $call("mail/{$sent['id']}/move", ['folder' => 'trash'])[0]);
        self::assertSame(422, $call('mail&folder=keller')[0]);
        self::assertCount(1, $call("mail/{$mail['id']}/evidence")[1]['receipts']);
        self::assertSame([], $w->errors);
    }

    public function testNewsSinceATimeWithdrawalAndDrafts(): void
    {
        [$w, $a, $na, $b, $sb, $token] = $this->pair();
        $call = static fn (string $path, ?array $body = null): array => self::call($w, $sb, $token, $path, $body);
        $old = $call('events', ['topic' => 'news.article', 'title' => 'Alt'])[1]['id'];
        $w->clock->advance(3600);
        $since = $b->clock->iso();
        $new = $call('events', ['topic' => 'news.article', 'title' => 'Neu'])[1]['id'];
        $a->events()->publish($na, Actor::system(), $a->entities()->local($na->entityId()), 'news.article', 'Aus Navaria');
        $w->run();
        $titles = static fn (string $filter): array => \array_column($call('events&' . $filter)[1]['events'], 'title');
        self::assertSame(['Neu'], $titles('own=1&since=' . \rawurlencode($since)));
        self::assertSame(['Aus Navaria'], $titles('origin=' . $na->id));
        self::assertSame(['Aus Navaria'], $titles('own=0'));
        self::assertSame(['Alt'], $titles('q=alt'));
        self::assertSame(400, $call('events&since=gestern')[0]);
        $page = $call('events&own=1&limit=1')[1];
        self::assertSame([['Neu'], 1], [\array_column($page['events'], 'title'), $page['nextOffset']]);

        $paper = $b->apps()->create($sb, $b->entities()->create($sb, 'company', 'Morgenblatt'), 'Redaktion', ['*'], ['*'])['token'];
        self::assertSame(403, self::call($w, $sb, $paper, "events/{$old}/withdraw", [])[0]);
        self::assertTrue($call("events/{$old}/withdraw", [])[1]['withdrawn']);
        self::assertSame(201, $call("events/{$old}/withdraw", [])[0], 'Ein zweites Mal ändert nichts.');
        self::assertNotContains('Alt', $titles('own=1'));
        self::assertTrue($call("events/{$old}")[1]['withdrawn']);
        self::assertSame('Neu', $call("events/{$new}")[1]['title']);
        self::assertSame(404, $call('events/' . Codec::uuid())[0]);

        // Entwürfe sieht nur, wer beim Herausgeber veröffentlichen darf.
        $w->clock->advance(5);
        $bulletin = $b->bulletin();
        $source = $b->entities()->local($sb->entityId());
        $draft = static fn (string $key): bool => $bulletin->submit($sb, $source, 'feed-1', $key, $b->clock->now(), ['title' => "Entwurf {$key}", 'summary' => 'Kurz', 'body' => ''], ['link' => "https://zeitung.example/{$key}"], 0);
        $draft('a');
        $draft('b');
        self::assertSame([], self::call($w, $sb, $paper, 'drafts')[1]['drafts']);
        $drafts = $call('drafts')[1]['drafts'];
        self::assertCount(2, $drafts);
        self::assertSame(2, $call('overview')[1]['counts']['drafts']);
        self::assertSame(403, self::call($w, $sb, $paper, "drafts/{$drafts[0]['id']}/publish", [])[0]);
        [$status, $published] = $call("drafts/{$drafts[0]['id']}/publish", ['title' => 'Endfassung']);
        self::assertSame([201, 'Endfassung', 'Kurz'], [$status, ($event = $call("events/{$published['id']}")[1])['title'], $event['summary']]);
        self::assertSame(201, $call("drafts/{$drafts[1]['id']}/discard", [])[0]);
        self::assertSame([], $call('drafts')[1]['drafts']);
        self::assertSame([], $w->errors);
    }

    public function testPartnersAndRecognition(): void
    {
        [$w, $a, $na, , $sb, $token] = $this->pair();
        $call = static fn (string $path, ?array $body = null): array => self::call($w, $sb, $token, $path, $body);
        [$status, $done] = $call("partners/{$na->id}/recognition", ['status' => 'recognized', 'note' => 'Gute Nachbarn', 'id' => $id = Codec::uuid()]);
        self::assertSame([201, ['id' => $id]], [$status, $done]);
        self::assertSame(201, $call("partners/{$na->id}/recognition", ['status' => 'recognized', 'id' => $id])[0]);
        $w->run();
        self::assertSame(['recognized', 'Gute Nachbarn', 'Navaria'], [($p = $call("partners/{$na->id}")[1])['recognition'], $p['recognitionNote'], $p['profile']['name']]);
        self::assertSame('recognized', $a->peers()->find($na, $sb->id)['their_recognition']);
        self::assertSame(422, $call("partners/{$na->id}/recognition", ['status' => 'verliebt'])[0]);
        self::assertSame(404, $call('partners/mn_' . \str_repeat('a', 32))[0]);
        self::assertSame([], $w->errors);
    }

    public function testCasesWaitingAndEditedTogether(): void
    {
        [$w, $a, $na, $b, $sb, $token] = $this->pair();
        $clara = World::figure($a, $na, 'Clara Degen');
        $call = static fn (string $path, ?array $body = null): array => self::call($w, $sb, $token, $path, $body);
        $open = static fn (string $subject): string => $a->cases()->open($na, Actor::figure($clara), 'application.general', $clara->id, ['authority' => [$sb->entityId()]], ['subject' => $subject, 'text' => 'Bitte.'])->id;
        $ids = [$open('Eins'), $open('Zwei'), $open('Drei')];
        $w->run();
        $waiting = $call('cases&waiting=1')[1]['cases'];
        self::assertCount(3, $waiting);
        self::assertSame(3, $call('overview')[1]['counts']['waitingCases']);
        self::assertSame(['Zwei'], \array_map(static fn (array $c): string => $c['data']['subject'], $call('cases&q=zwei')[1]['cases']));
        $page = $call('cases&limit=2')[1];
        self::assertSame([2, 2], [\count($page['cases']), $page['nextOffset']]);
        self::assertArrayNotHasKey('nextOffset', $call('cases&limit=2&offset=2')[1]);

        // Eine Aktion, die eine Begründung verlangt, gilt für alle. Fremdes und Unbekanntes wird übersprungen.
        $name = \array_values(\array_filter($waiting[0]['actions'], static fn (array $x): bool => \array_column(\array_filter($x['fields'], static fn (array $f): bool => $f['required'] ?? false), 'name') === ['reason']))[0]['action'];
        $picked = \array_map(static fn (array $c): array => ['id' => $c['id'], 'seq' => $c['seq']], $waiting);
        self::assertSame(422, $call('cases/actions', ['action' => $name, 'cases' => $picked])[0]);
        $body = ['action' => $name, 'reason' => 'Nicht zuständig', 'step' => Codec::uuid(), 'cases' => [...$picked, ['id' => $stranger = Codec::uuid()]]];
        [$status, $done] = $call('cases/actions', $body);
        self::assertSame(201, $status);
        $results = \array_column($done['results'], 'result', 'id');
        self::assertSame(['done', 'done', 'done', 'skipped'], [...\array_map(static fn (string $id): string => $results[$id], $ids), $results[$stranger]]);
        self::assertSame('done', $call('cases/actions', $body)[1]['results'][0]['result'], 'Eine Wiederholung zählt nicht doppelt.');
        self::assertSame([], $call('cases&waiting=1')[1]['cases']);
        self::assertSame(422, $call('cases/actions', ['action' => $name, 'cases' => []])[0]);
        self::assertSame([], $w->errors);
    }

    /** Teilnehmer lassen sich als Adresse nennen. Ein hängender Schritt lässt sich zurückziehen. */
    public function testOpeningIsForgivingAndAPendingStepCanBeWithdrawn(): void
    {
        [$w, $a, $na, , $sb, $token] = $this->pair();
        $clara = World::figure($a, $na, 'Clara Degen');
        $call = static fn (string $path, ?array $body = null): array => self::call($w, $sb, $token, $path, $body);
        [$status, $case] = $call('cases', ['type' => 'application.general', 'parties' => ['authority' => 'navaria.example'], 'data' => ['subject' => 'Bitte', 'text' => 'Text']]);
        self::assertSame([201, 'application.general'], [$status, $case['type']]);
        self::assertSame(422, $call('cases', ['type' => 'application.general', 'parties' => ['authority' => [7]], 'data' => []])[0]);
        self::assertSame(409, $call("cases/{$case['id']}/withdraw", [])[0]);
        $w->network->down['navaria.example'] = true;
        $withdraw = \array_values(\array_filter($call("cases/{$case['id']}")[1]['actions'], static fn (array $x): bool => \array_filter($x['fields'], static fn (array $f): bool => $f['required'] ?? false) === []));
        self::assertNotEmpty($withdraw);
        self::assertTrue($withdraw[0]['allowed']);
        [, $after] = $call("cases/{$case['id']}/actions", ['action' => $withdraw[0]['action'], 'party' => $withdraw[0]['party']]);
        self::assertNotNull($after['pending']);
        self::assertSame(201, $call("cases/{$case['id']}/withdraw", [])[0]);
        unset($w->network->down['navaria.example']);
        $w->run(4, 600);
        self::assertNull($call("cases/{$case['id']}")[1]['pending']);
        self::assertSame($clara->id, $a->entities()->byName($na, 'clara.degen')->id);
    }

    public function testReadOnlyKeysAndRates(): void
    {
        [$w, , , $b, $sb] = $this->pair();
        $state = $b->entities()->local($sb->entityId());
        $app = $b->apps()->create($sb, $state, 'Anzeigetafel', ['*'], ['*'], '', true, 12);
        $call = static fn (string $path, ?array $body = null): array => self::call($w, $sb, $app['token'], $path, $body);
        self::assertSame([true, 12], [($me = $call('me')[1]['app'])['readOnly'], $me['requestsPerMinute']]);
        self::assertSame(200, $call('mail')[0]);
        foreach ($b->api()->routes($sb) as $route) {
            if (!$route->isRead()) {
                [$status, $error] = $call(\str_replace(['{', '}'], '', $route->path), []);
                self::assertSame([403, 'not_allowed'], [$status, $error['error']['code']], $route->path);
                $b->limiter()->clear('app:' . $app['id']);
            }
        }
        for ($i = 0; $i < 12; $i++) {
            self::assertSame(200, $call('me')[0]);
        }
        $w->clock->advance(20);
        $response = self::send($w, $sb, $app['token'], 'me');
        $error = Codec::object($response->body)['error'];
        self::assertSame([429, 'rate_limited', true, (string)$error['details']['retryAfter']], [$response->status, $error['code'], $error['temporary'], $response->headers['Retry-After']]);
        // Die Uhr läuft im Test weiter.
        self::assertThat($error['details']['retryAfter'], self::logicalAnd(self::greaterThan(30), self::lessThanOrEqual(40)));
        self::assertStringContainsString('12 je Minute', $error['message']);
        $w->clock->advance(41);
        self::assertSame(200, $call('me')[0]);
        $b->apps()->update($sb, $app['id'], 'Anzeigetafel', ['*'], ['*'], '', true);
        self::assertTrue($call('me')[1]['app']['readOnly'], 'Ohne Angabe bleibt es beim Nur-Lesen.');
        $b->apps()->update($sb, $app['id'], 'Anzeigetafel', ['*'], ['*'], '', true, false, 600);
        self::assertSame(201, $call('mail', ['to' => 'navaria.example', 'subject' => 'Gruß', 'text' => 'Hallo'])[0]);
    }

    public function testPathsFromGeneratedClientsAndWrongMethods(): void
    {
        [$w, , , , $sb, $token] = $this->pair();
        // Programme aus der Beschreibung hängen den Pfad mit Schrägstrich an und Parameter mit einem zweiten Fragezeichen.
        self::assertSame([200, 1], [($r = self::call($w, $sb, $token, '/entities?kind=state&limit=1'))[0], \count($r[1]['entities'])]);
        [$status, $error] = self::call($w, $sb, $token, 'cases/actions');
        self::assertSame(404, $status);
        [$status, $error] = self::call($w, $sb, $token, 'me', []);
        self::assertSame([404, 'Diesen Pfad gibt es nur mit GET.'], [$status, $error['error']['message']]);
        self::assertSame(401, self::send($w, $sb, '', 'me')->status);
    }

    /** Der Weg ohne Beschreibung bleibt für Module aus älteren Fassungen. */
    public function testRoutesWithoutDescriptionStillWork(): void
    {
        [$w, , , $b, $sb, $token] = $this->pair();
        $b->api()->route('GET', 'alt', static fn (State $state, Actor $actor, $request, array $rest): array => ['rest' => $rest]);
        $b->api()->route('GET', 'alt/genau', static fn (): array => ['genau' => true], new Route('Genau', 'Ein genauer Pfad.'));
        self::assertSame(['rest' => ['a', 'b']], self::call($w, $sb, $token, 'alt/a/b')[1]);
        self::assertSame(['genau' => true], self::call($w, $sb, $token, 'alt/genau')[1]);
        self::assertStringNotContainsString('/alt"', self::send($w, $sb, '', 'openapi')->body);
    }

    public function testExamplesForTheCommandLine(): void
    {
        [, , , $b, $sb] = $this->pair();
        $open = new OpenApi($b, $b->api());
        $routes = [];
        foreach ($b->api()->routes($sb) as $route) {
            $routes[$route->name()] = $route;
        }
        self::assertSame("curl -H \"Authorization: Bearer \$SCHLUESSEL\" \\\n  \"https://sorben.example/sorben/x/api?path=mail&unread=1\"", $open->curl($sb, $routes['get_mail']));
        self::assertStringContainsString("-d '{\"folder\":\"archive\"}'", $open->curl($sb, $routes['post_mail_id_move']));
        self::assertStringContainsString('path=mail/ID/move', $open->curl($sb, $routes['post_mail_id_move']));
        self::assertStringContainsString('path=mail/ID/reply', $open->curl($sb, $routes['post_mail_id_reply']), 'Die Kennung aus dem Inhalt ist nicht die Nummer der Post.');
        self::assertSame('Nötig ist die Befugnis mail.send.', OpenApi::scope($routes['get_mail']));
        self::assertInstanceOf(Entity::class, $b->entities()->local($sb->entityId()));
    }

    /** Jeder Pfad steht auf der Seite zum Nachschlagen, und das Formular stellt Nur-Lesen und die Grenze ein. */
    public function testPagesForPeople(): void
    {
        $w = new World([\dirname(__DIR__, 2) . '/modules']);
        $node = $w->node('sorben.example');
        $state = $w->state('', 'Sorben', $node);
        $node->modules()->enable($state, 'wisim');
        $operator = new Browser($node, $state, new TestSession('konto-betreiber', true, true));
        $start = $operator->get('anwendungen/schnittstelle');
        self::assertStringContainsString('https://sorben.example/sorben/x/api?path=openapi', $start);
        \preg_match_all('~seite/(anwendungen/schnittstelle/[a-z-]+)"~', $start, $tabs);
        $pages = '';
        foreach (\array_unique($tabs[1]) as $tab) {
            $pages .= $operator->get($tab);
            self::assertSame(200, $operator->page?->status, $tab);
        }
        foreach ($node->api()->routes($state) as $route) {
            self::assertStringContainsString(\htmlspecialchars("{$route->title} · {$route->method} {$route->path}"), $pages);
        }
        self::assertStringNotContainsString('boerse/', $pages);
        self::assertStringContainsString('<code class="mu-code">cases[].actions[].action</code>', $pages);
        self::assertStringContainsString('Text oder Liste, nötig', $pages, 'Empfänger einer Post dürfen mehrere sein.');
        $operator->get('anwendungen/schnittstelle/fehlt');
        self::assertSame(404, $operator->page?->status);

        $operator->get('anwendungen/neu');
        $operator->submit('Anschließen', ['name' => 'Tafel', 'entity' => $state->entityId(), 'read_only' => '1', 'rate' => '5', 'scopes' => ['mail.send']]);
        self::assertSame(422, $operator->page?->status);
        $operator->submit('Anschließen', ['name' => 'Tafel', 'entity' => $state->entityId(), 'read_only' => '1', 'rate' => '30', 'scopes' => ['mail.send']]);
        [$app] = $node->apps()->list($state);
        self::assertSame([true, 30, ['mail.send']], [$app['read_only'], $app['rate_limit'], $app['scopes']]);
        self::assertStringContainsString('Darf nur lesen', $operator->get('anwendungen'));

        // Wer die Befugnis selbst nicht hat, darf den Schlüssel auch nicht vom Nur-Lesen befreien.
        $milan = World::figure($node, $state, 'Milan Horn');
        World::office($node, $state, 'Kanzlei', 'Technik', $milan, ['app.manage']);
        $player = new Browser($node, $state, new TestSession('konto-milan horn'));
        $own = $node->apps()->create($state, $node->entities()->byName($state, 'kanzlei'), 'Bot', ['treaty.sign'], [], '', true)['id'];
        $fields = ['_form' => 'save', 'name' => 'Bot', 'scopes' => ['treaty.sign'], 'topics' => [], 'active' => '1', 'rate' => '600'];
        $player->post("anwendungen/{$own}", $fields);
        self::assertSame([422, true], [$player->page?->status, $node->apps()->get($state, $own)['read_only']]);
        $player->post("anwendungen/{$own}", $fields + ['read_only' => '1']);
        self::assertSame(200, $player->page?->status);
        $operator->post("anwendungen/{$own}", $fields);
        self::assertFalse($node->apps()->get($state, $own)['read_only']);
        self::assertSame([], $w->errors);
    }
}
