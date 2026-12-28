<?php

declare(strict_types=1);

namespace MuLink\Apps\Routes;

use MuLink\Apps\Api;
use MuLink\Apps\Paging;
use MuLink\Apps\Route;
use MuLink\Apps\Shape;
use MuLink\Cases\Definition;
use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Identity\Actor;
use MuLink\Services\Stream;
use MuLink\Support\Clock;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;

/**
 * Register, Leistungen der Behörden und Nachweise.
 */
final class Records extends Section
{
    private const REGISTER = 'register.manage';
    private const INTERNAL = 'Interne nur mit register.read oder register.manage beim Staat.';

    private const SERVICE = 'service.manage';

    private const AT_STATE = 'am Staat selbst';

    private const STATUS = ['active', 'planned', 'ended'];

    /** Zusätzliche Angaben eines Eintrags: so viele, und jede höchstens so lang */
    private const MAX_DATA = 100;

    private const MAX_VALUE = 2000;

    public function add(Api $api): void
    {
        $this->registers($api);
        $this->services($api);
        $this->credentials($api);
    }

    private function registers(Api $api): void
    {
        $group = 'Register';
        $status = Shape::choice(self::STATUS, 'active = gültig, planned = geplant, ended = aufgehoben');
        $register = ['id!' => Shape::text('Kurzname, etwa handelsregister'), 'title!' => Shape::text(), 'description!' => Shape::text(), 'public!' => Shape::flag('Auch ohne Anmeldung und für andere Staaten lesbar?')];
        $api->schema('Register', Shape::object($register + ['items!' => Shape::integer('Zahl der Einträge')]));
        $api->schema('RegisterItem', Shape::object([
            'id!' => Shape::uuid(), 'number!' => Shape::text(), 'title!' => Shape::text(), 'status!' => $status, 'text!' => Shape::text(), 'data!' => Shape::object([], 'Weitere Angaben'), 'effectiveAt!' => Shape::nullable(Shape::time()), 'updatedAt!' => Shape::time(),
            'fromCase!' => Shape::flag('Aus einem Vorgang übernommen? Dann lässt er sich nicht entfernen.'),
        ]));
        $slug = ['slug' => 'Kurzname des Registers'];
        $item = $slug + ['id' => 'Kennung des Eintrags'];
        $api->route('GET', 'registers', fn (State $state, Actor $actor, Request $request): array => Paging::from($request, null, 200)->cut('registers', $this->node->registers()->list($state, !$this->seesInternal($state, $actor)), self::register(...)), new Route(
            'Alle Register',
            'Verzeichnisse des Staates, etwa Gesetze, Unternehmen oder Fahrzeuge. ' . self::INTERNAL,
            Paging::input(null, 200),
            Shape::page('registers', Shape::ref('Register')),
            group: $group,
        ));
        $api->route('GET', 'registers/{slug}', $this->items(...), new Route(
            'Einträge eines Registers',
            'Die Einträge, nach Nummer geordnet. ' . self::INTERNAL,
            ['q' => Shape::text('Suche in Nummer, Titel und Text')] + Paging::input(100, 200),
            Shape::object($register + ['items!' => Shape::list(Shape::ref('RegisterItem'), 'Die Einträge'), 'nextOffset' => Shape::integer('Steht nur da, wenn es mehr gibt')]),
            params: $slug,
            example: ['q' => 'Verfassung'],
            group: $group,
        ));
        $api->route('GET', 'registers/{slug}/items/{id}', fn (State $state, Actor $actor, Request $request, array $rest): array => $this->item($this->find($state, $rest[0], $rest[2], $actor)), new Route('Ein Eintrag', 'Ein Eintrag mit ganzem Text. ' . self::INTERNAL, output: Shape::ref('RegisterItem'), params: $item, group: $group));
        $edit = ['title' => Shape::text('Titel', 120), 'description' => Shape::text('Beschreibung', 2000), 'public' => Shape::flag('Öffentlich, auch für andere Staaten')];
        $api->route('POST', 'registers', $this->create(...), new Route(
            'Register anlegen',
            'Legt ein Register an. Der Kurzname entsteht aus dem Titel.',
            ['title!' => $edit['title']] + $edit,
            Shape::ref('Register'),
            self::REGISTER,
            self::AT_STATE,
            example: ['title' => 'Handelsregister', 'description' => 'Alle Unternehmen des Landes', 'public' => true],
            group: $group,
        ));
        $api->route('POST', 'registers/{slug}', $this->change(...), new Route('Register ändern', 'Ändert Titel, Beschreibung oder Zugang. Was fehlt, bleibt.', $edit, Shape::ref('Register'), self::REGISTER, self::AT_STATE, $slug, ['public' => false], $group));
        $fields = [
            'title' => Shape::text('Titel', 200), 'number' => Shape::text('Nummer, etwa BGBl. 12', 100), 'status' => $status, 'text' => Shape::text('Ganzer Text', 500000), 'effective' => Shape::date('Wirksam ab, etwa 2027-01-31'),
            'data' => ['type' => 'object', 'description' => 'Weitere Angaben, Bezeichnung → Text, Zahl oder ja/nein', 'additionalProperties' => ['type' => ['string', 'number', 'boolean']]],
        ];
        $api->route('POST', 'registers/{slug}/items', $this->append(...), new Route(
            'Eintrag hinzufügen',
            'Fügt einem Register einen Eintrag hinzu.',
            ['title!' => $fields['title']] + $fields + ['id' => Shape::uuid('Eigene Kennung, damit eine Wiederholung nichts doppelt anlegt')],
            Shape::ref('RegisterItem'),
            self::REGISTER,
            self::AT_STATE,
            $slug,
            ['title' => 'Brauerei Hopfental', 'number' => 'HR 17', 'text' => 'Gegründet am 3. Januar.', 'data' => ['Sitz' => 'Hopfental'], 'id' => '5a4c2f0e-93a1-4c43-8a7b-1d0f3c9b7e21'],
            $group,
        ));
        $api->route('POST', 'registers/{slug}/items/{id}', $this->edit(...), new Route('Eintrag ändern', 'Ändert einen Eintrag. Was fehlt, bleibt.', $fields, Shape::ref('RegisterItem'), self::REGISTER, self::AT_STATE, $item, ['status' => 'ended'], $group));
        $api->route('POST', 'registers/{slug}/items/{id}/remove', $this->remove(...), new Route('Eintrag entfernen', 'Löscht einen Eintrag endgültig. Meist ist es besser, ihn auf ended zu setzen, dann bleibt er nachlesbar.', output: Shape::object(['id!' => Shape::uuid()]), scope: self::REGISTER, scopeNote: self::AT_STATE, params: $item, group: $group, final: true));
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function register(array $r): array
    {
        return ['id' => $r['slug'], 'title' => $r['title'], 'description' => $r['description'], 'public' => (bool)$r['public']] + (isset($r['items']) ? ['items' => (int)$r['items']] : []);
    }

    /** @return array<string, mixed> */
    private function bySlug(State $state, string $slug, ?Actor $reader = null): array
    {
        $register = $this->node->registers()->bySlug($state, $slug);
        if ($register === null || ($reader !== null && !(bool)$register['public'] && !$this->seesInternal($state, $reader))) {
            throw new ProtocolError('not_found', 'Dieses Register gibt es nicht.');
        }

        return $register;
    }

    /** In der Oberfläche liest interne Register, wer angemeldet ist. Eine Anwendung braucht dafür eine Befugnis. */
    private function seesInternal(State $state, Actor $actor): bool
    {
        return $this->node->authority()->may($actor, $state->entityId(), 'register.read') || $this->node->authority()->may($actor, $state->entityId(), self::REGISTER);
    }

    /** @return array<string, mixed> */
    private function find(State $state, string $slug, string $id, ?Actor $reader = null): array
    {
        $item = $this->node->registers()->item($id);
        if ($item === null || $item['register_id'] !== $this->bySlug($state, $slug, $reader)['id']) {
            throw new ProtocolError('not_found', 'Diesen Eintrag gibt es nicht.');
        }

        return $item;
    }

    /** @param array<string, mixed> $i @return array<string, mixed> */
    private function item(array $i): array
    {
        return [
            'id' => $i['id'], 'number' => $i['number'], 'title' => $i['title'], 'status' => $i['status'], 'text' => $i['body'], 'data' => $i['data'] ?: new \stdClass(), 'effectiveAt' => $this->time($i['effective_at']), 'updatedAt' => $this->time($i['updated_at']), 'fromCase' => $i['source'] !== null,
        ];
    }

    /** @param list<string> $rest @return array<string, mixed> */
    private function items(State $state, Actor $actor, Request $request, array $rest): array
    {
        $register = $this->bySlug($state, $rest[0], $actor);
        $page = Paging::from($request, 100, 200);

        return self::register($register) + $page->answer('items', $this->node->registers()->each($register['id'], \mb_substr($request->query('q'), 0, 100), $page->fetch(), $page->offset), $this->item(...));
    }

    private function keep(State $state, Actor $actor): void
    {
        $this->node->authority()->require($actor, $state->entityId(), self::REGISTER);
    }

    /** @return array<string, mixed> */
    private function create(State $state, Actor $actor, Request $request): array
    {
        $this->keep($state, $actor);
        $body = self::body($request);
        $id = $this->node->registers()->create($state, '', $body['title'] ?? '', $body['description'] ?? '', $body['public'] ?? true);

        return $this->shown($state, $id);
    }

    /** @return array<string, mixed> */
    private function shown(State $state, string $id): array
    {
        return self::register(\array_column($this->node->registers()->list($state), null, 'id')[$id]);
    }

    /** @param list<string> $rest @return array<string, mixed> */
    private function change(State $state, Actor $actor, Request $request, array $rest): array
    {
        $this->keep($state, $actor);
        $register = $this->bySlug($state, $rest[0]);
        $body = self::body($request);
        if (\trim($body['title'] ?? 'x') === '') {
            throw new ProtocolError('invalid_data', 'Ein Register braucht einen Titel.', ['field' => 'title']);
        }
        $this->node->registers()->update($state, $register['id'], $body['title'] ?? $register['title'], $body['description'] ?? $register['description'], $body['public'] ?? (bool)$register['public']);

        return $this->shown($state, $register['id']);
    }

    /** @param list<string> $rest @return array<string, mixed> */
    private function append(State $state, Actor $actor, Request $request, array $rest): array
    {
        $this->keep($state, $actor);
        $register = $this->bySlug($state, $rest[0]);
        $body = self::body($request);
        $known = isset($body['id']) ? $this->node->registers()->item($body['id']) : null;
        if ($known !== null && $known['register_id'] !== $register['id']) {
            throw new ProtocolError('conflict', 'Diese Kennung ist schon vergeben.', ['field' => 'id']);
        }

        return $this->item($known ?? $this->write($state, $register['id'], $body, null));
    }

    /** @param list<string> $rest @return array<string, mixed> */
    private function edit(State $state, Actor $actor, Request $request, array $rest): array
    {
        $this->keep($state, $actor);
        $item = $this->find($state, $rest[0], $rest[2]);

        return $this->item($this->write($state, $item['register_id'], self::body($request), $item));
    }

    /** @param array<string, mixed> $body @param array<string, mixed>|null $item @return array<string, mixed> */
    private function write(State $state, string $registerId, array $body, ?array $item): array
    {
        if (!\in_array($body['status'] ?? 'active', self::STATUS, true)) {
            throw new ProtocolError('invalid_data', 'status muss active, planned oder ended sein.', ['field' => 'status']);
        }
        if (isset($body['effective']) && \preg_match('/^\d{4}-\d{2}-\d{2}$/D', $body['effective']) !== 1) {
            throw new ProtocolError('invalid_data', 'effective muss ein Datum wie 2027-01-31 sein.', ['field' => 'effective']);
        }
        $data = $body['data'] ?? $item['data'] ?? [];
        foreach (isset($body['data']) ? $data : [] as $name => $value) {
            if (!\is_scalar($value) || \strlen((string)$value) > self::MAX_VALUE || \strlen((string)$name) > 200 || \count($data) > self::MAX_DATA) {
                throw new ProtocolError('invalid_data', 'data nimmt höchstens ' . self::MAX_DATA . ' kurze Angaben auf, je Text, Zahl oder ja/nein.', ['field' => 'data']);
            }
        }
        $id = $this->node->registers()->put($state, $registerId, [
            'number' => $body['number'] ?? $item['number'] ?? '', 'title' => $body['title'] ?? $item['title'] ?? '', 'status' => $body['status'] ?? $item['status'] ?? 'active', 'body' => \mb_substr($body['text'] ?? $item['body'] ?? '', 0, 500000), 'data' => $data,
            'effective_at' => isset($body['effective']) ? Clock::startOf($body['effective']) : ($item === null || $item['effective_at'] === null ? null : (int)$item['effective_at']),
        ], $item['id'] ?? null, $body['id'] ?? null);

        return $this->node->registers()->item($id) ?? throw new \LogicException('Der Eintrag fehlt nach dem Speichern.');
    }

    /** @param list<string> $rest @return array<string, mixed> */
    private function remove(State $state, Actor $actor, Request $request, array $rest): array
    {
        $this->keep($state, $actor);
        $item = $this->find($state, $rest[0], $rest[2]);
        if ($item['source'] !== null) {
            throw new ProtocolError('conflict', 'Dieser Eintrag stammt aus einem Vorgang und lässt sich nicht löschen. Setze den Stand auf ended.');
        }
        $this->node->registers()->remove($state, $item['id']);

        return ['id' => $item['id']];
    }

    // Leistungen

    private function services(Api $api): void
    {
        $group = 'Leistungen';
        $api->schema('Service', Shape::object([
            'id!' => Shape::nullable(Shape::uuid('null bei Leistungen anderer Staaten')), 'type!' => Shape::text('Vorgangsart, die ein Antrag eröffnet'), 'title!' => Shape::text(), 'description!' => Shape::text('Hinweise für Antragsteller'),
            'institution!' => Shape::object(['id!' => Shape::text(), 'name!' => Shape::text(), 'address!' => Shape::text()], 'Zuständige Behörde'), 'active!' => Shape::flag('Wird angeboten?'),
        ]));
        $edit = [
            'type' => Shape::text('Vorgangsart, etwa visa.application'), 'institution' => Shape::text('Zuständige Behörde als Kennung oder Adresse'), 'title' => Shape::text('Titel, sonst der Name der Vorgangsart', 150), 'description' => Shape::text('Hinweise für Antragsteller', 3000), 'active' => Shape::flag('Wird angeboten?'),
        ];
        $id = ['id' => 'Kennung der Leistung'];
        $api->route('GET', 'services', $this->offers(...), new Route(
            'Leistungen',
            'Welche Behörde welche Anträge annimmt, im eigenen Staat oder bei einem Partner. Mit type und institution lässt sich ein Vorgang eröffnen.',
            ['state' => Shape::text('Staatskennung eines Partners, ohne Angabe der eigene Staat'), 'all' => Shape::choice(['1'], '1 = auch eigene, die gerade nicht angeboten werden. Dafür braucht es ' . self::SERVICE . '.')] + Paging::input(null, 200),
            Shape::page('services', Shape::ref('Service')),
            group: $group,
        ));
        $api->route('POST', 'services', $this->offer(...), new Route(
            'Leistung anbieten',
            'Legt fest, welche Behörde eine Art von Anträgen bearbeitet.',
            ['type!' => $edit['type'], 'institution!' => $edit['institution']] + $edit + ['id' => Shape::uuid('Eigene Kennung, damit eine Wiederholung nichts doppelt anlegt')],
            Shape::ref('Service'),
            self::SERVICE,
            self::AT_STATE,
            example: ['type' => 'visa.application', 'institution' => 'einwanderungsamt@sorben.example', 'title' => 'Visum beantragen', 'description' => 'Bitte leg ein Foto bei.'],
            group: $group,
        ));
        $api->route('POST', 'services/{id}', $this->offer(...), new Route('Leistung ändern', 'Ändert eine Leistung. Was fehlt, bleibt.', $edit, Shape::ref('Service'), self::SERVICE, self::AT_STATE, $id, ['active' => false], $group));
        $api->route('POST', 'services/{id}/remove', $this->withdrawOffer(...), new Route('Leistung entfernen', 'Entfernt eine Leistung. Laufende Vorgänge bleiben bestehen.', output: Shape::object(['id!' => Shape::uuid()]), scope: self::SERVICE, scopeNote: self::AT_STATE, params: $id, group: $group, final: true));
    }

    /** @return array<string, mixed> */
    private function offers(State $state, Actor $actor, Request $request): array
    {
        $page = Paging::from($request, null, 200);
        $stateId = $request->query('state') ?: $state->id;
        if ($stateId !== $state->id) {
            $this->node->peers()->requireConnected($state, $stateId);

            return $page->cut('services', $this->node->offers()->remote($stateId), static fn (array $s): array => ['id' => null] + $s + ['active' => true]);
        }
        $all = $request->query('all') === '1';
        if ($all) {
            $this->node->authority()->require($actor, $state->entityId(), self::SERVICE);
        }

        return $page->cut('services', $this->node->offers()->list($state, !$all), $this->service(...));
    }

    /** @param array<string, mixed> $s @return array<string, mixed> */
    private function service(array $s): array
    {
        return ['id' => $s['id'], 'type' => $s['type'], 'title' => $s['title'], 'description' => $s['description'], 'institution' => \array_diff_key($this->node->entities()->local($s['institution_id'])->reference(), ['kind' => 1]), 'active' => (bool)$s['active']];
    }

    /** @return array<string, mixed>|null */
    private function findOffer(State $state, string $id): ?array
    {
        return \array_column($this->node->offers()->list($state, false), null, 'id')[$id] ?? null;
    }

    /** @param list<string> $rest @return array<string, mixed> */
    private function offer(State $state, Actor $actor, Request $request, array $rest): array
    {
        $this->node->authority()->require($actor, $state->entityId(), self::SERVICE);
        $body = self::body($request);
        $current = isset($rest[0]) ? $this->findOffer($state, $rest[0]) ?? throw new ProtocolError('not_found', 'Diese Leistung gibt es nicht.') : null;
        $known = $current === null && isset($body['id']) ? $this->findOffer($state, $body['id']) : null;
        if ($known !== null) {
            return $this->service($known);
        }
        $type = $body['type'] ?? $current['type'] ?? '';
        $definition = $this->node->definitions()->active($state)[$type] ?? null;
        if ($definition?->category() !== 'administration') {
            $types = \array_keys(\array_filter($this->node->definitions()->active($state), static fn (Definition $d): bool => $d->category() === 'administration'));
            throw new ProtocolError('invalid_data', 'Diese Vorgangsart lässt sich nicht als Leistung anbieten. Möglich sind: ' . \implode(', ', $types) . '.', ['field' => 'type']);
        }
        $institution = isset($body['institution']) ? $this->node->entities()->resolve($body['institution']) : ($current === null ? null : $this->node->entities()->local($current['institution_id']));
        if ($institution === null || $institution->stateId !== $state->id || $institution->status !== 'active' || !\in_array($institution->kind, ['institution', 'state', 'organization'], true)) {
            throw new ProtocolError('invalid_data', 'Zuständig kann nur eine offene Behörde des eigenen Staates sein.', ['field' => 'institution']);
        }
        $id = $this->node->offers()->save($state, $current['id'] ?? null, $institution, $type, $body['title'] ?? $current['title'] ?? '', $body['description'] ?? $current['description'] ?? '', $body['active'] ?? (bool)($current['active'] ?? true), $body['id'] ?? null);

        return $this->service($this->findOffer($state, $id) ?? throw new \LogicException('Die Leistung fehlt nach dem Speichern.'));
    }

    /** @param list<string> $rest @return array<string, mixed> */
    private function withdrawOffer(State $state, Actor $actor, Request $request, array $rest): array
    {
        $this->node->authority()->require($actor, $state->entityId(), self::SERVICE);
        $offer = $this->findOffer($state, $rest[0]) ?? throw new ProtocolError('not_found', 'Diese Leistung gibt es nicht.');
        $this->node->offers()->remove($state, $offer['id']);

        return ['id' => $offer['id']];
    }

    // Nachweise

    private function credentials(Api $api): void
    {
        $group = 'Nachweise';
        $status = Shape::text('valid, expired, suspended, revoked oder unknown');
        $api->route('GET', 'credentials', $this->held(...), new Route(
            'Eigene und ausgestellte Nachweise',
            'Ausweise, Visa, Genehmigungen und andere Nachweise. Eigene zeigt der Server, wenn die Anwendung das Thema credential.received lesen darf, ausgestellte nur mit credential.issue beim Aussteller.',
            ['side' => Shape::choice(['held', 'issued'], 'held = eigene, ohne Angabe; issued = selbst ausgestellte'), 'kind' => Shape::text('Nur diese Art, etwa visa')] + Paging::input(50, 200),
            Shape::page('credentials', Shape::object([
                'id!' => Shape::uuid('Nummer'), 'kind!' => Shape::text(), 'title!' => Shape::text(), 'status!' => $status, 'subject!' => Shape::object([], 'Inhaber'), 'issuer!' => Shape::object([], 'Aussteller'), 'validFrom!' => Shape::nullable(Shape::text()), 'validUntil!' => Shape::nullable(Shape::text()), 'code!' => Shape::text('Prüfcode. Damit kann jeder den Nachweis prüfen.'),
            ])),
            group: $group,
        ));
        $api->route('GET', 'credentials/{code}', $this->verify(...), new Route(
            'Nachweis prüfen',
            'Prüft Unterschrift, Gültigkeit und den aktuellen Stand beim Aussteller. Der Prüfcode ist immer eindeutig. Gibt es eine Nummer von mehreren Ausstellern, ist die Antwort conflict.',
            ['issuer' => Shape::text('Staatskennung des Ausstellers, wenn die Nummer nicht eindeutig ist')],
            Shape::object([
                'authentic!' => Shape::flag('Stimmt die Unterschrift?'), 'status!' => $status, 'live!' => Shape::flag('Hat der Aussteller gerade geantwortet?'), 'credential!' => Shape::object([], 'Inhalt des Nachweises'), 'issuer!' => Shape::nullable(Shape::text('Name des Staates, der unterschrieben hat. Die ausstellende Stelle steht in credential.issuer.')), 'official!' => Shape::nullable(Shape::flag('Hat der Staat oder eine Behörde ihn ausgestellt? null = nicht bekannt')), 'notes!' => Shape::list(Shape::text(), 'Hinweise für Menschen'),
            ]),
            params: ['code' => 'Nummer oder Prüfcode'],
            group: $group,
        ));
    }

    /** @param list<string> $rest @param array<string, mixed> $auth @return array<string, mixed> */
    private function held(State $state, Actor $actor, Request $request, array $rest, array $auth): array
    {
        $page = Paging::from($request, 50, 200);
        $issued = $request->query('side') === 'issued';
        if (!$issued && !Stream::matches($auth['app']['topics'], 'credential.received')) {
            throw new ProtocolError('not_allowed', 'Dafür muss die Anwendung das Thema credential.received lesen dürfen.');
        }
        $issuers = $issued ? \array_filter($auth['entities'], fn (string $id): bool => $this->node->authority()->may($actor, $id, 'credential.issue')) : [];
        $rows = $this->node->credentials()->each($state, $issued ? 'issued' : 'held', $issued ? null : $auth['entities'], $request->query('kind') ?: null, $issued ? \array_values($issuers) : null, $page->fetch(), $page->offset);

        return $page->answer('credentials', $rows, static fn (array $r): array => [
            'id' => $r['id'], 'kind' => $r['kind'], 'title' => $r['title'], 'status' => $r['status'], 'subject' => $r['subject'], 'issuer' => $r['content']['issuer'] ?? new \stdClass(), 'validFrom' => $r['content']['validFrom'] ?? null, 'validUntil' => $r['content']['validUntil'] ?? null, 'code' => $r['jws'],
        ]);
    }

    /** @param list<string> $rest @return array<string, mixed> */
    private function verify(State $state, Actor $actor, Request $request, array $rest): array
    {
        $check = $this->node->credentials()->verify($state, $rest[0], $request->query('issuer') ?: null);
        if ($check['starts'] !== null) {
            $check['notes'][] = 'Der Nachweis gilt erst ab ' . \gmdate('d.m.Y', $check['starts']) . '.';
        }

        return ['authentic' => $check['authentic'], 'status' => $check['status'], 'live' => $check['live'], 'credential' => $check['contents'], 'issuer' => $check['issuer']?->name, 'official' => $check['official'], 'notes' => $check['notes']];
    }
}
