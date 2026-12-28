<?php

declare(strict_types=1);

namespace MuLink\Apps\Routes;

use MuLink\Apps\Api;
use MuLink\Apps\Paging;
use MuLink\Apps\Portals;
use MuLink\Apps\Route;
use MuLink\Apps\Shape;
use MuLink\Credentials\Credentials;
use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Modules\Areas;
use MuLink\Support\Clock;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Pfade `portal/…` für Programme, die Bürger und Ausweise eines Staates selbst führen, siehe `spec/10-anwendungen.md`, Abschnitt 11.
 */
final class PortalRoutes extends Section
{
    /** So viele Einträge nimmt ein Aufruf an */
    public const MAX = 200;

    private const MAX_CLAIMS = 50;

    private const REASON = 1000;

    private const ISSUE = 'credential.issue';

    private const LINKS = ['asked', 'linked', 'declined', 'ended', 'none'];

    public function add(Api $api): void
    {
        $group = 'Eigenes Portal';
        $number = Shape::text('Eigene Nummer des Portals, 1 bis 80 Zeichen', Portals::MAX_NUMBER);
        $status = Shape::choice(['valid', 'suspended', 'revoked'], 'valid = gültig, suspended = ausgesetzt, revoked = widerrufen');
        $link = Shape::choice(self::LINKS, 'asked = wartet auf Zustimmung, linked = verknüpft, declined = abgelehnt, ended = beendet, none = nie verknüpft');
        $api->schema('PortalPerson', Shape::object([
            'number!' => $number, 'link!' => $link, 'by' => Shape::choice(['figure', 'login', 'gamemaster', 'portal'], 'Wer zuletzt gehandelt hat: Figur, Figur durch Anmeldung, Spielleitung oder Portal'),
            'since' => Shape::time(), 'figure' => Shape::ref('Entity'), 'figureStatus' => Shape::text('Status der Figur, etwa active'),
        ]));
        $api->schema('PortalCredential', Shape::object([
            'number!' => $number, 'id!' => Shape::uuid(), 'status!' => Shape::text('valid, expired, suspended oder revoked'), 'version!' => Shape::nullable(Shape::integer('Fassung des Portals')), 'kind!' => Shape::text(), 'title!' => Shape::text(),
            'subject!' => Shape::object([], 'Inhaber'), 'validUntil!' => Shape::nullable(Shape::text()), 'code!' => Shape::text('Prüfcode. Damit kann jeder den Nachweis prüfen.'),
        ]));
        // Ergebnis je Eintrag einer Liste: entweder die Angaben oder ein Fehler.
        $results = static fn (array $fields): array => Shape::object(['results!' => Shape::list(Shape::object(['number!' => Shape::nullable(Shape::text('Nummer aus der Anfrage'))] + $fields + [
            'error' => Shape::object(['code!' => Shape::text('Kürzel, etwa conflict'), 'message!' => Shape::text('Erklärung für Menschen'), 'temporary!' => Shape::flag('Hilft es, später erneut zu fragen?')], 'Steht nur bei Einträgen, die nicht gelungen sind. Die übrigen gelten trotzdem.'),
        ]), 'Ein Ergebnis je Eintrag, in derselben Reihenfolge')]);
        $only = ['number' => Shape::text('Nur diese Nummer')];

        $api->route('GET', 'portal', $this->overview(...), new Route(
            'Aufteilung mit dem Portal',
            'Für wen das Portal handelt, welche Bereiche es führt und wie viele Personen verknüpft sind.',
            output: Shape::object([
                'authority!' => Shape::ref('Entity'), 'areas!' => Shape::list(Shape::object([
                    'area!' => Shape::text('Bereich, etwa citizens'), 'title!' => Shape::text(), 'mode!' => Shape::choice(\array_keys(Areas::MODES), 'builtin = eingebaut, off = aus, portal = eigenes Portal'),
                    'types!' => Shape::list(Shape::text(), 'Vorgangsarten'), 'kinds!' => Shape::list(Shape::text(), 'Arten von Nachweisen'),
                ]), 'Die Bereiche'),
                'persons!' => Shape::object(['linked!' => Shape::integer('Verknüpft'), 'asked!' => Shape::integer('Warten auf Zustimmung')], 'Zahl der Personen'),
            ]),
            group: $group,
        ));
        $api->route('GET', 'portal/persons', $this->persons(...), new Route(
            'Verknüpfte Personen',
            'Welche Nummer des Portals zu welcher Figur gehört. Beendete und abgelehnte Verknüpfungen stehen mit in der Liste.',
            $only + Paging::input(self::MAX, self::MAX),
            Shape::page('persons', Shape::ref('PortalPerson')),
            self::ISSUE,
            example: ['number' => 'B-104'],
            group: $group,
        ));
        $api->route('POST', 'portal/persons', $this->link(...), new Route(
            'Personen verknüpfen',
            'Verknüpft Nummern des Portals mit Figuren. Eine Verknüpfung entsteht nur mit Zustimmung der Figur, durch ihre Anmeldung beim Portal oder durch die Spielleitung. Das kann nur eine Anwendung, die ein Betreiber als Portal gekennzeichnet hat.',
            ['persons!' => Shape::list(Shape::object([
                'number!' => $number, 'figure' => Shape::text('Kennung oder Adresse. Fragt die Figur, ob sie zustimmt.', 250), 'login' => Shape::text('id_token einer Anmeldung beim Portal. Verknüpft sofort.', 20000), 'link' => Shape::flag('false beendet die Verknüpfung'),
            ]), 'Je Eintrag number und genau eine der übrigen Angaben', self::MAX)],
            $results(['link' => $link, 'figure' => Shape::ref('Entity')]),
            self::ISSUE,
            example: ['persons' => [['number' => 'B-104', 'figure' => 'clara.degen@sorben.example']]],
            group: $group,
        ));
        $api->route('GET', 'portal/credentials', $this->credentials(...), new Route(
            'Nachweise des Portals',
            'Nachweise, die das Portal ausgestellt hat, mit ihrem Stand und dem Prüfcode.',
            $only + Paging::input(self::MAX, self::MAX),
            Shape::page('credentials', Shape::ref('PortalCredential')),
            self::ISSUE,
            example: ['number' => 'PA-2027-0104'],
            group: $group,
        ));
        $api->route('POST', 'portal/credentials', fn (State $state, Actor $actor, Request $request): array => $this->each($request->json(), 'credentials', fn (array $item): array => $this->credential($state, $actor, $item)), new Route(
            'Nachweise abgleichen',
            'Bringt Nachweise auf den Stand des Portals: ausstellen, erneuern, aussetzen oder widerrufen. Derselbe Aufruf noch einmal ändert nichts. Ein Eintrag ohne kind ändert nur den Status.',
            ['credentials!' => Shape::list(Shape::object([
                'number!' => $number, 'version' => Shape::integer('Steigt bei jeder Änderung. Ältere Angaben ändern dann nichts mehr.', 0), 'status' => $status, 'reason' => Shape::text('Grund für den Status', self::REASON), 'person' => Shape::text('Nummer einer verknüpften Person'),
                'subject' => Shape::text('Statt person: fremder Teilnehmer, eigene Behörde oder eigenes Unternehmen, als Kennung oder Adresse', 250), 'issuer' => Shape::text('Andere eigene Behörde als Aussteller, als Kennung'), 'kind' => Shape::text('Art, etwa identity, citizenship oder visa', 100), 'title' => Shape::text('Titel', 200),
                'claims' => Shape::object([], 'Angaben auf dem Nachweis, Name → Text, ganze Zahl oder ja/nein'), 'validFrom' => Shape::text('Gültig ab, etwa 2027-01-31'), 'validUntil' => Shape::text('Gültig bis'),
            ]), 'Die Nachweise', self::MAX)],
            $results([
                'id' => Shape::nullable(Shape::uuid()), 'status' => Shape::text(), 'version' => Shape::nullable(Shape::integer()),
                'change' => Shape::choice(['issued', 'renewed', 'status', 'none', 'outdated'], 'issued = ausgestellt, renewed = neu ausgestellt, status = nur der Status geändert, none = nichts zu tun, outdated = ältere Fassung, nichts geändert'),
            ]),
            self::ISSUE,
            'beim Aussteller',
            example: ['credentials' => [['number' => 'PA-2027-0104', 'version' => 1, 'person' => 'B-104', 'kind' => 'identity', 'title' => 'Personalausweis', 'claims' => ['fullName' => 'Clara Degen', 'number' => 'PA-2027-0104'], 'validFrom' => '2027-01-15', 'validUntil' => '2032-01-14']]],
            group: $group,
            final: true,
        ));
        $api->route('POST', 'portal/services', $this->services(...), new Route(
            'Leistungen einer Behörde ersetzen',
            'Setzt alle Leistungen einer Behörde auf einmal. Was in der Liste fehlt, bietet sie nicht mehr an.',
            [
                'services!' => Shape::list(Shape::object(['type!' => Shape::text('Vorgangsart, etwa visa.application', 100), 'title' => Shape::text('Titel, sonst der Name der Vorgangsart', 150), 'description' => Shape::text('Hinweise für Antragsteller', 3000)]), 'Die Leistungen', self::MAX),
                'institution' => Shape::text('Behörde als Kennung, sonst die der Anwendung'),
            ],
            Shape::object(['services!' => Shape::integer('Zahl der Leistungen')]),
            'service.manage',
            'bei der Behörde',
            example: ['services' => [['type' => 'visa.application', 'title' => 'Visum beantragen', 'description' => 'Bitte nenne den Zweck der Reise.']]],
            group: $group,
        ));
        $api->route('POST', 'portal/register', $this->entries(...), new Route(
            'Register abgleichen',
            'Legt Einträge eines Registers unter den Nummern des Portals an, ändert oder entfernt sie. Fehlt das Register, entsteht es. Einträge, die nicht vom Portal stammen, bleiben unberührt.',
            [
                'register!' => Shape::text('Kurzname, etwa vereine', 60), 'title' => Shape::text('Titel eines neuen Registers', 120), 'description' => Shape::text('Beschreibung eines neuen Registers', 2000),
                'items!' => Shape::list(Shape::object([
                    'number!' => $number, 'title' => Shape::text('Titel, nötig außer bei remove', 200), 'text' => Shape::text('Ganzer Text', 100000), 'data' => Shape::object([], 'Weitere Angaben, Bezeichnung → Text, ganze Zahl oder ja/nein'),
                    'status' => Shape::choice(['active', 'planned', 'ended'], 'active = gültig, planned = geplant, ended = aufgehoben'), 'effectiveAt' => Shape::text('Wirksam ab, etwa 2027-01-31'), 'remove' => Shape::flag('true entfernt den Eintrag'),
                ]), 'Die Einträge', self::MAX),
            ],
            $results(['id' => Shape::nullable(Shape::uuid())]),
            'register.manage',
            'am Staat selbst',
            example: ['register' => 'vereine', 'title' => 'Vereinsregister', 'items' => [['number' => 'VR-7', 'title' => 'Ruderclub Merow', 'data' => ['Sitz' => 'Merow']]]],
            group: $group,
            final: true,
        ));
    }

    /** @return array<string, mixed> */
    private function persons(State $state, Actor $actor, Request $request): array
    {
        [$owner, $number, $page] = $this->asked($actor, $request);

        return $page->answer('persons', $this->node->portals()->persons($owner, $page->fetch(), $page->offset, '', $number), $this->node->portals()->view(...));
    }

    /** @return array<string, mixed> */
    private function credentials(State $state, Actor $actor, Request $request): array
    {
        [$owner, $number, $page] = $this->asked($actor, $request);

        return $page->answer('credentials', $this->node->portals()->credentials($state, $owner, $page->fetch(), $page->offset, $number));
    }

    /** @return array{Entity, string, Paging} */
    private function asked(Actor $actor, Request $request): array
    {
        $owner = Portals::owner($actor);
        $this->node->authority()->require($actor, $owner->id, self::ISSUE);
        $number = $request->query('number');

        return [$owner, $number === '' ? '' : Portals::number($number), Paging::from($request, self::MAX, self::MAX)];
    }

    /** @return array<string, mixed> */
    private function overview(State $state, Actor $actor): array
    {
        $areas = [];
        foreach ($this->node->areas()->all() as $key => $area) {
            $now = $this->node->areas()->get($state, $key);
            $areas[] = ['area' => $key, 'title' => $area['title'], 'mode' => $now['mode'], 'types' => $area['types'] ?? [], 'kinds' => $area['kinds'] ?? []];
        }

        return ['authority' => Portals::owner($actor)->reference(), 'areas' => $areas, 'persons' => $this->node->portals()->counts(Portals::owner($actor))];
    }

    /**
     * Bearbeitet eine Liste. Ein Fehler betrifft nur seinen Eintrag, die übrigen gelten.
     *
     * @param array<string, mixed> $body
     * @param callable(array<string, mixed>): array<string, mixed> $work
     * @return array{results: list<array<string, mixed>>}
     */
    private function each(array $body, string $field, callable $work): array
    {
        $results = [];
        foreach (self::items($body, $field) as $item) {
            try {
                $results[] = $work($item);
            } catch (ProtocolError | UserError $e) {
                $results[] = ['number' => \is_string($item['number'] ?? null) ? \mb_strcut($item['number'], 0, 320) : null, 'error' => ($e instanceof UserError ? ProtocolError::fromUser($e) : $e)->toArray()];
            }
        }
        $this->node->flush();

        return ['results' => $results];
    }

    /** @param array<string, mixed> $body @return list<array<string, mixed>> */
    private static function items(array $body, string $field, int $max = self::MAX): array
    {
        $items = $body[$field] ?? null;
        if (!\is_array($items) || !\array_is_list($items) || \array_filter($items, static fn (mixed $i): bool => !\is_array($i)) !== []) {
            throw self::wrong($field, 'muss eine Liste von Objekten sein.');
        }
        if (\count($items) > $max) {
            throw new ProtocolError('too_large', "Ein Aufruf nimmt höchstens {$max} Einträge an.", ['field' => $field]);
        }

        return $items;
    }

    // Personen

    /** @param list<string> $rest @param array<string, mixed> $auth @return array<string, mixed> */
    private function link(State $state, Actor $actor, Request $request, array $rest, array $auth): array
    {
        $this->node->portals()->requirePortal($state, $auth['app']);

        return $this->each($request->json(), 'persons', fn (array $item): array => $this->person($state, $actor, $item));
    }

    /** @param array<string, mixed> $item @return array<string, mixed> */
    private function person(State $state, Actor $actor, array $item): array
    {
        self::known($item, ['number', 'figure', 'login', 'link']);
        $owner = Portals::owner($actor);
        $this->node->authority()->require($actor, $owner->id, self::ISSUE);
        $portals = $this->node->portals();
        $number = Portals::number($item['number'] ?? null);
        if (($item['link'] ?? true) === false) {
            $row = $portals->person($owner, $number);
            if ($row === null) {
                return ['number' => $number, 'link' => 'none'];
            }
            $portals->end($state, $row['id'], 'portal');

            return $portals->view($portals->person($owner, $number) ?? $row);
        }
        if (isset($item['login'])) {
            return $portals->view($portals->prove($state, $actor, $number, self::text($item, 'login', 20000)));
        }

        $figure = self::text($item, 'figure', 250);
        $local = Entity::isId($figure) ? $this->node->entities()->findLocal($figure) : $this->byAddress($state, $figure);

        return $portals->view($portals->ask($state, $actor, $number, $local ?? throw new ProtocolError('unknown_recipient', 'Diese Figur gibt es hier nicht.', ['field' => 'figure'])));
    }

    /** Eigene Figuren stehen im eigenen Bestand. Eine fremde Adresse löst deshalb keinen Abruf aus. */
    private function byAddress(State $state, string $address): ?Entity
    {
        [$name, $host] = \explode('@', \strtolower($address), 2) + ['', ''];

        return $host === \strtolower($state->address) ? $this->node->entities()->byName($state, $name) : null;
    }

    // Nachweise

    /** @param array<string, mixed> $item @return array<string, mixed> */
    private function credential(State $state, Actor $actor, array $item): array
    {
        self::known($item, ['number', 'version', 'status', 'reason', 'issuer', 'person', 'subject', 'kind', 'title', 'claims', 'validFrom', 'validUntil']);
        $version = $item['version'] ?? null;
        if ($version !== null && (!\is_int($version) || $version < 0 || $version > \PHP_INT_MAX >> 11)) {
            throw self::wrong('version', 'muss eine ganze Zahl ab 0 sein.');
        }
        $status = $item['status'] ?? 'valid';
        if (!\in_array($status, ['valid', 'suspended', 'revoked'], true)) {
            throw self::wrong('status', 'ist valid, suspended oder revoked.');
        }

        return $this->node->portals()->credential($state, $actor, [
            'number' => Portals::number($item['number'] ?? null), 'version' => $version, 'status' => $status, 'reason' => self::text($item, 'reason', self::REASON, ''),
            'complete' => isset($item['kind']), 'content' => isset($item['kind']) && $status !== 'revoked' ? $this->content($state, $actor, $item) : null,
        ]);
    }

    /** @param array<string, mixed> $item @return array<string, mixed> */
    private function content(State $state, Actor $actor, array $item): array
    {
        $owner = Portals::owner($actor);
        $kind = self::text($item, 'kind', 100);
        if (!isset(Credentials::KINDS[$kind]) && \preg_match('/^(?:[a-z0-9-]+\.)+[a-z0-9-]+:[a-z0-9_.-]+$/D', $kind) !== 1) {
            throw self::wrong('kind', 'ist eine Art aus Kapitel 07 oder trägt einen Namensraum.');
        }
        $area = Areas::ofKind($kind);
        if ($area !== '' && $this->node->areas()->isOff($state, $area)) {
            throw $this->node->areas()->unsupported($state, 'Nachweise dieser Art');
        }
        if (isset($item['person']) === isset($item['subject'])) {
            throw self::wrong('person', 'oder subject muss angegeben sein, aber nicht beides.');
        }
        if (isset($item['person'])) {
            $subject = $this->node->portals()->holder($owner, Portals::number($item['person'], 'person'));
        } else {
            $entity = $this->node->entities()->resolve(self::text($item, 'subject', 250));
            if ($entity->stateId === $state->id && $entity->isPersonal()) {
                throw new ProtocolError('not_allowed', 'Eine eigene Figur bekommt Nachweise über person. Vorher muss sie der Verknüpfung zustimmen.', ['field' => 'subject']);
            }
            $subject = $entity->id;
        }
        $dates = [];
        foreach (['validFrom', 'validUntil'] as $field) {
            $dates[$field] = $item[$field] ?? null;
            if ($dates[$field] !== null && !Clock::isDateOrTime($dates[$field])) {
                throw self::wrong($field, 'ist ein Datum wie 2027-01-31.');
            }
        }

        return ['issuer' => isset($item['issuer']) ? $this->node->entities()->local(self::text($item, 'issuer', 100))->id : $owner->id, 'subject' => $subject, 'kind' => $kind, 'title' => self::text($item, 'title', 200, Credentials::KINDS[$kind] ?? ''), 'claims' => self::claims($item['claims'] ?? [])] + $dates;
    }

    /** Angaben auf dem Nachweis sind einfache Werte. Sie sind für jeden lesbar, dem jemand den Nachweis zeigt. @return array<string, string|int|bool> */
    private static function claims(mixed $claims): array
    {
        if (!\is_array($claims) || \count($claims) > self::MAX_CLAIMS || ($claims !== [] && \array_is_list($claims))) {
            throw self::wrong('claims', 'ist ein Objekt mit höchstens ' . self::MAX_CLAIMS . ' Angaben.');
        }
        foreach ($claims as $name => $value) {
            if (!\is_string($name) || \mb_strlen($name) > 60 || !(\is_int($value) || \is_bool($value) || (\is_string($value) && \mb_strlen($value) <= 2000))) {
                throw self::wrong('claims', 'enthält nur Texte bis 2000 Zeichen, ganze Zahlen und Ja oder Nein.');
            }
        }

        return $claims;
    }

    // Leistungen und Register

    /** Die Liste gilt als Ganzes: Was fehlt, bietet die Behörde nicht mehr an. @return array<string, mixed> */
    private function services(State $state, Actor $actor, Request $request): array
    {
        $body = $request->json();
        self::known($body, ['institution', 'services']);
        $institution = isset($body['institution']) ? $this->node->entities()->local(self::text($body, 'institution', 100)) : Portals::owner($actor);
        $this->node->authority()->require($actor, $institution->id, 'service.manage');
        $wanted = [];
        foreach (self::items($body, 'services') as $item) {
            self::known($item, ['type', 'title', 'description']);
            $type = self::text($item, 'type', 100);
            if (!$this->node->definitions()->isActive($state, $type)) {
                throw new ProtocolError('unsupported', "Die Vorgangsart {$type} bietet der Staat nicht an.", ['field' => 'type']);
            }
            $wanted[] = [$type, self::text($item, 'title', 150, $this->node->definitions()->get($type)->title()), self::text($item, 'description', 3000, '')];
        }

        return $this->node->db->transaction(function () use ($state, $institution, $wanted): array {
            $this->node->db->lock('portal:' . \substr(\hash('sha256', $institution->id), 0, 40));
            $old = \array_values(\array_filter($this->node->offers()->list($state, false), static fn (array $o): bool => $o['institution_id'] === $institution->id));
            foreach ($wanted as [$type, $title, $description]) {
                $id = null;
                foreach ($old as $i => $offer) {
                    if ($offer['type'] === $type && $offer['title'] === $title) {
                        $id = $offer['id'];
                        unset($old[$i]);
                        break;
                    }
                }
                $this->node->offers()->save($state, $id, $institution, $type, $title, $description);
            }
            foreach ($old as $offer) {
                $this->node->offers()->remove($state, $offer['id']);
            }

            return ['services' => \count($wanted)];
        });
    }

    /** Legt Einträge eines Registers an, ändert oder entfernt sie. @return array<string, mixed> */
    private function entries(State $state, Actor $actor, Request $request): array
    {
        $body = $request->json();
        self::known($body, ['register', 'title', 'description', 'items']);
        $this->node->authority()->require($actor, $state->entityId(), 'register.manage');
        $slug = self::text($body, 'register', 60);
        if (\preg_match('/^[a-z0-9][a-z0-9-]*$/D', $slug) !== 1) {
            throw self::wrong('register', 'besteht aus Kleinbuchstaben, Ziffern und Bindestrich.');
        }
        $registers = $this->node->registers();
        $id = $registers->ensure($state, $slug, self::text($body, 'title', 120, $slug), self::text($body, 'description', 2000, ''));

        return $this->each($body, 'items', function (array $item) use ($state, $registers, $id, $actor): array {
            self::known($item, ['number', 'title', 'status', 'text', 'data', 'effectiveAt', 'remove']);
            $number = Portals::number($item['number'] ?? null);
            // Fremde Einträge mit derselben Nummer bleiben unberührt.
            $source = 'portal:' . \hash('sha256', Portals::owner($actor)->id . ' ' . $number);
            if (($item['remove'] ?? false) === true) {
                $old = $registers->bySource($id, $source);
                if ($old !== null) {
                    $registers->remove($state, $old['id']);
                }

                return ['number' => $number, 'id' => null];
            }
            $status = self::text($item, 'status', 20, 'active');
            if (!\in_array($status, ['active', 'planned', 'ended'], true)) {
                throw self::wrong('status', 'ist active, planned oder ended.');
            }
            $at = $item['effectiveAt'] ?? null;
            if ($at !== null && !Clock::isDateOrTime($at)) {
                throw self::wrong('effectiveAt', 'ist ein Datum wie 2027-01-31.');
            }
            $entry = ['number' => $number, 'title' => self::text($item, 'title', 200), 'status' => $status, 'body' => self::text($item, 'text', 100000, ''), 'data' => self::claims($item['data'] ?? []), 'source' => $source];

            return ['number' => $number, 'id' => $registers->put($state, $id, $entry + ($at === null ? [] : ['effective_at' => (int)Clock::startOf($at)]))];
        });
    }

    // Werkzeug

    /** @param array<string, mixed> $item */
    private static function text(array $item, string $field, int $max, ?string $default = null): string
    {
        $value = $item[$field] ?? $default;
        if (!\is_string($value) || (\trim($value) === '' && $default === null) || \mb_strlen($value) > $max || \preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $value) === 1) {
            throw self::wrong($field, "muss ein Text mit höchstens {$max} Zeichen sein.");
        }

        return \trim($value);
    }

    /** Ein Tippfehler fällt sofort auf. @param array<string, mixed> $item @param list<string> $fields */
    private static function known(array $item, array $fields): void
    {
        foreach (\array_keys($item) as $field) {
            if (!\in_array($field, $fields, true)) {
                throw self::wrong(\mb_substr((string)$field, 0, 60), 'ist hier nicht bekannt.');
            }
        }
    }

    private static function wrong(string $field, string $why): ProtocolError
    {
        return new ProtocolError('invalid_data', "{$field} {$why}", ['field' => $field]);
    }
}
