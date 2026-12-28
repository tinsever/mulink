<?php

declare(strict_types=1);

namespace MuLink\Mcp;

use MuLink\Apps\Paging;
use MuLink\Apps\Shape;
use MuLink\Cases\Definition;
use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Identity\Authority;
use MuLink\Node;
use MuLink\Services\Diplomacy;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;

/**
 * Alle Werkzeuge für Programme mit KI. Jedes geht durch `Api::call()` mit demselben Schlüssel. Deshalb kann keines mehr
 * als die Schnittstelle.
 */
final class Tools
{
    /** Einträge je Liste, ohne eigene Angabe und höchstens */
    private const LISTED = 20;
    private const MAX_LISTED = 50;

    public function __construct(private readonly Node $node)
    {
    }

    /**
     * Werkzeuge, die zu den Befugnissen eines Schlüssels passen.
     *
     * @param array<string, mixed> $auth siehe `Apps::authenticate()`
     * @return array<string, Tool>
     */
    public function visible(State $state, array $auth): array
    {
        $tools = [];
        foreach ([...$this->reading($state, $auth), ...$this->writing(), ...(new ModuleTools($this->node))->all($state, $auth['app'])] as $tool) {
            if (($tool->isRead || !$auth['app']['read_only']) && $this->fits($state, $auth, $tool)) {
                $tools[$tool->name] = $tool;
            }
        }

        return $tools;
    }

    /** @param array<string, mixed> $auth */
    private function fits(State $state, array $auth, Tool $tool): bool
    {
        $scopes = $auth['app']['scopes'];

        return match (true) {
            $tool->area !== '' && $this->node->areas()->isOff($state, $tool->area) => false,
            $tool->scope === '' => true,
            $tool->scope === '<open>' || $tool->scope === '<act>' => \array_filter($this->node->definitions()->active($state), static fn (Definition $d): bool => \array_filter(
                $tool->scope === '<open>' ? ['open'] : \array_diff(\array_keys($d->actions()), ['open']),
                static fn (string $action): bool => Authority::covers($scopes, $d->scope($action))
            ) !== []) !== [],
            $tool->atState => $this->node->authority()->may($auth['actor'], $state->entityId(), $tool->scope),
            default => Authority::covers($scopes, $tool->scope),
        };
    }

    /**
     * @param array<string, mixed> $auth
     * @param array<string, mixed> $args
     */
    public function run(State $state, array $auth, Tool $tool, array $args): string
    {
        $shapes = $tool->schema()['properties'] ?? [];
        $args = \array_filter($args, static fn (mixed $value): bool => $value !== null);
        foreach (\array_keys($args) as $name) {
            if (!isset($shapes[$name])) {
                throw self::wrong("Die Angabe {$name} gibt es bei diesem Werkzeug nicht. Möglich sind: " . \implode(', ', \array_keys($shapes)) . '.', (string)$name);
            }
        }
        foreach ($tool->schema()['required'] ?? [] as $name) {
            if (!isset($args[$name])) {
                throw self::wrong("Die Angabe {$name} fehlt.", $name);
            }
        }
        $result = ($tool->run)($args, fn (string $method, string $path, array $fields = []): mixed => $this->api($state, $auth, $method, $path, $fields));

        return Answer::pack($this->node, $state, $result, $args, isset($shapes['offset']));
    }

    /**
     * @param array<string, mixed> $auth
     * @param array<string, mixed> $fields
     */
    public function api(State $state, array $auth, string $method, string $path, array $fields = []): mixed
    {
        if ($method === 'GET') {
            $query = ['path' => $path];
            foreach ($fields as $name => $value) {
                $query[$name] = \is_bool($value) ? ($value ? '1' : '0') : (\is_scalar($value) ? (string)$value : throw self::wrong("Die Angabe {$name} hat die falsche Form.", $name));
            }
            $request = new Request('GET', '/', $query);
        } else {
            $request = new Request('POST', '/', ['path' => $path], [], Codec::json($fields === [] ? new \stdClass() : $fields));
        }

        return \json_decode($this->node->api()->call($state, $auth, $request)->body, false, 512, \JSON_THROW_ON_ERROR);
    }

    public static function wrong(string $text, string $field): ProtocolError
    {
        return new ProtocolError('invalid_data', $text, ['field' => $field]);
    }

    /** Teil eines Pfads. Mit einem Schrägstrich ließe sich sonst ein anderer Pfad treffen. */
    public static function part(mixed $value, string $field): string
    {
        $value = \is_int($value) ? (string)$value : $value;
        if (!\is_string($value) || $value === '' || \str_contains($value, '/')) {
            throw self::wrong("Die Angabe {$field} hat die falsche Form.", $field);
        }

        return $value;
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private static function without(array $args, string ...$names): array
    {
        return \array_diff_key($args, \array_flip($names));
    }

    /** Angaben für eine Liste, mit kleinen Seiten. @param array<string, mixed> $args @return array<string, mixed> */
    private static function paged(array $args): array
    {
        return ['limit' => \is_int($args['limit'] ?? null) ? \min(self::MAX_LISTED, $args['limit']) : self::LISTED] + self::without($args, 'textStart');
    }

    /** Die Schnittstelle nennt die eigene Kennung je nach Pfad `step` oder `id`. @param array<string, mixed> $args @return array<string, mixed> */
    private static function known(array $args): array
    {
        return isset($args['step']) ? ['id' => $args['step']] + self::without($args, 'step') : $args;
    }

    /** @param array<string, mixed> $auth @return list<Tool> */
    private function reading(State $state, array $auth): array
    {
        $page = Paging::input(self::LISTED, self::MAX_LISTED);
        $rest = ['textStart' => Shape::integer('Ist ein Text gekürzt, geht es mit dieser Zahl von Zeichen weiter', 0)];

        return [
            new Tool(
                'overview',
                'Lage',
                'Der beste Anfang. Nennt den Staat, für wen du handelst, deine Befugnisse und was gerade Aufmerksamkeit braucht, etwa wartende Vorgänge und Punkte des Lageberichts.',
                [],
                static fn (array $args, \Closure $api): \stdClass => (object)((array)$api('GET', 'me') + (array)$api('GET', 'overview')),
            ),
            new Tool(
                'news_read',
                'Nachrichten lesen',
                'Nachrichten, amtliche Bekanntmachungen und Termine aus dem eigenen und aus anderen Staaten, die neuesten zuerst. Mit id kommt eine einzelne mit ganzem Text. Mit drafts=true kommen Entwürfe, die auf eine Entscheidung warten.',
                [
                    'id' => Shape::uuid('Nur diese Nachricht'), 'topic' => Shape::text('Thema oder Muster. Ohne Angabe news.*. Mit * kommt alles, auch Kurse und Preislisten.'), 'since' => Shape::time('Nur ab diesem Zeitpunkt, etwa 2027-01-31T00:00:00Z'), 'own' => Shape::flag('true = nur aus dem eigenen Staat, false = nur aus anderen'),
                    'origin' => Shape::text('Nur aus diesem Staat, als Kennung'), 'source' => Shape::text('Nur dieser Herausgeber, als Kennung'), 'q' => Shape::text('Suche in Überschrift und Zusammenfassung'), 'drafts' => Shape::flag('Entwürfe statt veröffentlichter Nachrichten'),
                ] + $page + $rest,
                static fn (array $args, \Closure $api): mixed => match (true) {
                    isset($args['id']) => $api('GET', 'events/' . self::part($args['id'], 'id'), \array_intersect_key($args, ['origin' => 1])),
                    ($args['drafts'] ?? false) === true => $api('GET', 'drafts', self::paged(\array_intersect_key($args, ['limit' => 1, 'offset' => 1]))),
                    default => $api('GET', 'events', self::paged(self::without($args, 'drafts')) + ['topic' => 'news.*']),
                },
                area: 'news',
            ),
            new Tool(
                'case_types',
                'Vorgangsarten',
                'Welche Arten von Vorgängen es gibt, etwa Visum, Vertrag oder Bestellung. Mit type kommen die Rollen, die Zustände und für jede Aktion die nötigen Angaben als JSON Schema. Frage das immer ab, bevor du einen Vorgang eröffnest oder bearbeitest.',
                ['type' => Shape::text('Name der Vorgangsart, etwa visa.application')],
                fn (array $args, \Closure $api): mixed => $this->types($state, $auth, $args, $api),
            ),
            new Tool(
                'cases_find',
                'Vorgänge finden',
                'Vorgänge der Teilnehmer, für die du handelst, die zuletzt geänderten zuerst. Mit waiting=true kommen nur die, in denen du jetzt etwas tun kannst. Die Liste nennt Stand und mögliche Aktionen. Die ganze Akte zeigt case_read.',
                [
                    'waiting' => Shape::flag('Nur Vorgänge, die auf eine eigene Entscheidung warten'), 'open' => Shape::flag('true = nur laufende, false = nur abgeschlossene'), 'type' => Shape::text('Nur diese Vorgangsart'), 'status' => Shape::text('Nur dieser Stand'),
                    'q' => Shape::text('Teil des Titels'), 'related' => Shape::uuid('Bezieht sich auf diesen Vorgang'), 'updatedAfter' => Shape::time('Nur danach geänderte'),
                ] + $page,
                static function (array $args, \Closure $api): mixed {
                    $found = $api('GET', 'cases', self::paged(($args['waiting'] ?? null) === false ? self::without($args, 'waiting') : $args));
                    foreach ($found->cases as $case) {
                        // Die Felder stehen in case_types und case_read. In einer Liste wären sie nur Ballast.
                        $case->actions = \array_map(static fn (\stdClass $a): array => ['action' => $a->action, 'title' => $a->title, 'allowed' => $a->allowed], $case->actions);
                    }

                    return $found;
                },
            ),
            new Tool(
                'case_read',
                'Vorgang lesen',
                'Die ganze Akte eines Vorgangs mit Beteiligten, Verlauf und den Aktionen, die jetzt möglich sind. allowed sagt, ob deine Befugnisse reichen. seq brauchst du für case_act.',
                ['id!' => Shape::uuid('Kennung des Vorgangs'), 'after' => Shape::integer('Verlauf erst nach diesem Eintrag. Steht in der Antwort next, geht es mit diesem Wert weiter.', 0)] + $rest,
                static fn (array $args, \Closure $api): mixed => $api('GET', 'cases/' . self::part($args['id'], 'id'), \array_intersect_key($args, ['after' => 1])),
            ),
            new Tool(
                'mail_read',
                'Post lesen',
                'Post der Teilnehmer, für die du handelst, die neueste zuerst. Mit id kommt ein einzelner Brief mit ganzem Text, mit thread der ganze Schriftwechsel. Lesen markiert nichts als gelesen.',
                [
                    'id' => Shape::integer('Nur dieser Brief, als örtliche Nummer aus dem Feld id'), 'folder' => Shape::choice(['inbox', 'sent', 'archive', 'trash'], 'inbox = Posteingang, ohne Angabe; sent = gesendet; archive = Archiv; trash = Papierkorb'), 'unread' => Shape::flag('Nur ungelesene'),
                    'q' => Shape::text('Suche in Betreff, Text und Absender'), 'thread' => Shape::uuid('Nur dieser Schriftwechsel'), 'box' => Shape::text('Nur dieses eigene Postfach, als Kennung'),
                ] + $page + $rest,
                static fn (array $args, \Closure $api): mixed => isset($args['id']) ? $api('GET', 'mail/' . self::part($args['id'], 'id')) : $api('GET', 'mail', self::paged($args)),
                scope: 'mail.send',
                area: 'mail',
            ),
            new Tool(
                'address_book',
                'Adressbuch',
                'Figuren, Behörden, Unternehmen, Banken und Staaten, eigene und die der Partner. Hier findest du die Kennung oder Adresse, die andere Werkzeuge verlangen. Mit address kommt ein einzelner Teilnehmer mit Profil. Mit offices=true kommen die Behörden des eigenen Staates mit ihren Ämtern.',
                [
                    'q' => Shape::text('Teil des Namens oder der Adresse'), 'kind' => Shape::choice(['person', 'institution', 'company', 'bank', 'organization', 'state'], 'person = Figur, institution = Behörde, company = Unternehmen, bank = Bank, organization = Organisation, state = Staat'),
                    'state' => Shape::text('Nur dieser Staat, als Kennung'), 'address' => Shape::text('Genau dieser Teilnehmer, als Adresse oder Kennung'), 'offices' => Shape::flag('Behörden und Ämter des eigenen Staates'),
                ] + $page,
                static fn (array $args, \Closure $api): mixed => match (true) {
                    \str_starts_with(\is_string($args['address'] ?? null) ? $args['address'] : '', 'mn_') => $api('GET', 'entities/' . self::part($args['address'], 'address')),
                    ($args['offices'] ?? false) === true => $api('GET', 'offices', self::paged(\array_intersect_key($args, ['limit' => 1, 'offset' => 1]))),
                    default => $api('GET', 'entities', self::paged(self::without($args, 'offices'))),
                },
            ),
            new Tool(
                'partners_read',
                'Partnerstaaten',
                'Staaten, mit denen eine Verbindung besteht, und die gegenseitige Anerkennung. Mit id kommt ein einzelner Staat mit Profil und Begründung.',
                ['id' => Shape::text('Staatskennung')] + $page,
                static fn (array $args, \Closure $api): mixed => isset($args['id']) ? $api('GET', 'partners/' . self::part($args['id'], 'id')) : $api('GET', 'partners', self::paged($args)),
            ),
            new Tool(
                'services_read',
                'Leistungen der Behörden',
                'Welche Behörde welche Anträge annimmt, im eigenen oder in einem anderen Staat. So findest du die Behörde für case_open.',
                ['state' => Shape::text('Staatskennung, ohne Angabe der eigene Staat')] + $page,
                static fn (array $args, \Closure $api): mixed => $api('GET', 'services', self::paged($args)),
                area: 'services',
            ),
            new Tool(
                'registers_read',
                'Register lesen',
                'Verzeichnisse des Staates, etwa Gesetze oder Unternehmen. Ohne Angabe kommen alle Register, mit register die Einträge, mit item ein Eintrag mit ganzem Text. public=false bedeutet: nur für den eigenen Staat bestimmt.',
                ['register' => Shape::text('Kurzname des Registers aus dem Feld id'), 'item' => Shape::uuid('Nur dieser Eintrag'), 'q' => Shape::text('Suche in Nummer, Titel und Text')] + $page + $rest,
                static function (array $args, \Closure $api): mixed {
                    if (!isset($args['register'])) {
                        return isset($args['item']) ? throw self::wrong('Bitte nenne auch das Register.', 'register') : $api('GET', 'registers', self::paged(self::without($args, 'q')));
                    }
                    $path = 'registers/' . self::part($args['register'], 'register');

                    return isset($args['item']) ? $api('GET', $path . '/items/' . self::part($args['item'], 'item')) : $api('GET', $path, self::paged(self::without($args, 'register')));
                },
                area: 'registers',
            ),
            new Tool(
                'credentials_read',
                'Nachweise prüfen',
                'Prüft mit code einen Ausweis, ein Visum oder einen anderen Nachweis: Unterschrift, Gültigkeit und den aktuellen Stand beim Aussteller. Ohne code kommen die Nachweise der Teilnehmer, für die du handelst.',
                [
                    'code' => Shape::text('Nummer oder Prüfcode'), 'issuer' => Shape::text('Staatskennung des Ausstellers, wenn die Nummer nicht eindeutig ist'), 'side' => Shape::choice(['held', 'issued'], 'held = eigene, ohne Angabe; issued = selbst ausgestellte'), 'kind' => Shape::text('Nur diese Art, etwa visa'),
                ] + $page,
                static fn (array $args, \Closure $api): mixed => isset($args['code']) ? $api('GET', 'credentials/' . self::part($args['code'], 'code'), \array_intersect_key($args, ['issuer' => 1])) : $api('GET', 'credentials', self::paged(self::without($args, 'issuer'))),
            ),
        ];
    }

    /**
     * Vorgangsarten, zugeschnitten auf das, was für das Eröffnen und Bearbeiten nötig ist.
     *
     * @param array<string, mixed> $auth
     * @param array<string, mixed> $args
     */
    private function types(State $state, array $auth, array $args, \Closure $api): mixed
    {
        $definitions = $this->node->definitions()->active($state);
        $may = static fn (string $type, string $action): bool => !$auth['app']['read_only'] && isset($definitions[$type]) && Authority::covers($auth['app']['scopes'], $definitions[$type]->scope($action));
        if (!isset($args['type'])) {
            return (object)['types' => \array_map(static fn (\stdClass $d): \stdClass => (object)['type' => $d->type, 'title' => $d->title, 'description' => $d->description ?? '', 'mayOpen' => $may($d->type, 'open')], $api('GET', 'definitions')->definitions)];
        }
        $found = $api('GET', 'definitions/' . self::part($args['type'], 'type'));
        $d = $found->definition;
        $actions = [];
        foreach ((array)$found->inputs as $name => $input) {
            $spec = $d->actions->{$name};
            $actions[] = \array_filter(['action' => $name, 'title' => $spec->title, 'by' => $spec->by ?? null, 'from' => $spec->from ?? null, 'to' => $spec->to ?? null], static fn (mixed $v): bool => $v !== null) + ['allowed' => $may($d->type, $name), 'input' => $input];
        }

        return (object)[
            'type' => $d->type, 'title' => $d->title, 'description' => $d->description ?? '',
            'roles' => $d->roles, 'opener' => $d->opener, 'states' => (object)\array_map(static fn (\stdClass $s): string => $s->title . (($s->final ?? false) ? ' (Ende)' : ''), (array)$d->states),
            'actions' => $actions,
        ];
    }

    /** @return list<Tool> */
    private function writing(): array
    {
        $step = Shape::uuid('Eigene zufällige UUID. Wiederholst du denselben Aufruf mit ihr, wirkt er nicht noch einmal.');
        $party = Shape::text('Kennung des eigenen Teilnehmers, der handelt. Ohne Angabe der aus overview.');
        $visibility = Shape::choice(['public', 'partners', 'selected', 'internal'], 'public = öffentlich, ohne Angabe; partners = verbundene Staaten; selected = nur die in audience; internal = nur im eigenen Staat');

        return [
            new Tool(
                'case_open',
                'Vorgang eröffnen',
                'Stellt einen Antrag oder beginnt einen anderen Vorgang. Frage zuerst case_types mit type ab: Dort stehen die Rollen und unter der Aktion open die Angaben für data. Der Schritt ist unterschrieben und geht an die anderen Beteiligten.',
                [
                    'type!' => Shape::text('Vorgangsart, etwa visa.application'), 'parties!' => ['type' => 'object', 'description' => 'Rolle → Kennungen oder Adressen der übrigen Beteiligten, etwa {"authority": ["einwanderungsamt@sorben.example"]}', 'additionalProperties' => Shape::list(Shape::text())],
                    'data' => Shape::object([], 'Angaben der Aktion open'), 'party' => $party, 'title' => Shape::text('Eigener Titel', 200), 'related' => Shape::uuid('Vorgang, auf den sich dieser bezieht'), 'step' => $step,
                ],
                static fn (array $args, \Closure $api): mixed => $api('POST', 'cases', $args),
                isRead: false,
                scope: '<open>',
            ),
            new Tool(
                'case_act',
                'Vorgang bearbeiten',
                'Führt eine Aktion in einem Vorgang aus, etwa erteilen, ablehnen, bezahlen oder antworten. Lies den Vorgang vorher mit case_read: Dort stehen die möglichen Aktionen mit ihren Feldern und seq. Der Schritt ist unterschrieben und lässt sich meist nicht zurücknehmen.',
                [
                    'id!' => Shape::uuid('Kennung des Vorgangs'), 'action!' => Shape::text('Name der Aktion aus actions'), 'seq!' => Shape::integer('seq aus case_read. Hat sich der Vorgang inzwischen geändert, geschieht nichts.', 0), 'data' => Shape::object([], 'Angaben der Aktion'), 'party' => $party, 'step' => $step,
                ],
                static fn (array $args, \Closure $api): mixed => $api('POST', 'cases/' . self::part($args['id'], 'id') . '/actions', self::without($args, 'id')),
                isRead: false,
                scope: '<act>',
                isFinal: true,
            ),
            new Tool(
                'cases_act',
                'Viele Vorgänge bearbeiten',
                'Führt dieselbe Aktion in bis zu 100 Vorgängen aus. Das geht nur mit Aktionen, die nichts oder nur eine Begründung verlangen. Die Antwort nennt für jeden Vorgang das Ergebnis und bei übersprungenen den Grund.',
                [
                    'action!' => Shape::text('Name der Aktion'), 'cases!' => Shape::list(Shape::object(['id!' => Shape::uuid(), 'seq!' => Shape::integer('seq aus cases_find', 0)]), 'Die Vorgänge', 100), 'reason' => Shape::text('Begründung, wenn die Aktion eine verlangt'),
                    'role' => Shape::text('Rolle, in der gehandelt wird, wenn es mehrere gibt'), 'step' => $step,
                ],
                static fn (array $args, \Closure $api): mixed => $api('POST', 'cases/actions', $args),
                isRead: false,
                scope: '<act>',
                isFinal: true,
            ),
            new Tool(
                'case_withdraw',
                'Offenen Schritt zurückziehen',
                'Zieht einen eigenen Schritt zurück, den die Gegenseite noch nicht bestätigt hat. Das geht nur, solange pending gesetzt ist.',
                ['id!' => Shape::uuid('Kennung des Vorgangs')],
                static fn (array $args, \Closure $api): mixed => $api('POST', 'cases/' . self::part($args['id'], 'id') . '/withdraw'),
                isRead: false,
                scope: '<act>',
                isRepeatable: true,
            ),
            new Tool(
                'mail_send',
                'Post schreiben',
                'Schickt einen Brief an Teilnehmer im eigenen oder in anderen Staaten. Mit replyTo beantwortest du einen Brief: Dann ergeben sich Empfänger und Betreff von selbst. Ein verschickter Brief lässt sich nicht zurückholen.',
                [
                    'text!' => Shape::text('Der Brief. Einfache Auszeichnung ist möglich: Absätze, **fett**, Listen mit -', 100000), 'to' => Shape::list(Shape::text(), 'Empfänger als Kennung oder Adresse. Nötig, wenn replyTo fehlt.', 50), 'subject' => Shape::text('Betreff. Nötig, wenn replyTo fehlt.', 200),
                    'replyTo' => Shape::integer('Beantwortet diesen Brief. Örtliche Nummer aus dem Feld id von mail_read.'), 'from' => $party, 'step' => $step,
                ],
                static function (array $args, \Closure $api): mixed {
                    if (!isset($args['replyTo'])) {
                        return $api('POST', 'mail', self::known($args) + ['to' => [], 'subject' => '']);
                    }
                    if (isset($args['to']) || isset($args['from'])) {
                        throw self::wrong('Bei einer Antwort stehen Absender und Empfänger schon fest. Lass to und from weg.', isset($args['to']) ? 'to' : 'from');
                    }

                    return $api('POST', 'mail/' . self::part($args['replyTo'], 'replyTo') . '/reply', self::known(self::without($args, 'replyTo')));
                },
                isRead: false,
                scope: 'mail.send',
                isFinal: true,
                area: 'mail',
            ),
            new Tool(
                'mail_file',
                'Post ablegen',
                'Markiert einen Brief als gelesen oder legt ihn in einen Ordner. Beides lässt sich in der Oberfläche ändern.',
                ['id!' => Shape::integer('Örtliche Nummer aus mail_read'), 'folder' => Shape::choice(['inbox', 'archive', 'trash'], 'Neuer Ordner. Ohne Angabe wird der Brief nur als gelesen markiert.')],
                static fn (array $args, \Closure $api): mixed => $api('POST', 'mail/' . self::part($args['id'], 'id') . (isset($args['folder']) ? '/move' : '/read'), self::without($args, 'id')),
                isRead: false,
                scope: 'mail.send',
                isRepeatable: true,
                area: 'mail',
            ),
            new Tool(
                'news_publish',
                'Nachricht veröffentlichen',
                'Veröffentlicht eine Nachricht, eine amtliche Bekanntmachung oder einen Termin. Ohne visibility ist sie öffentlich und geht an andere Staaten. Steht in der Antwort status = review, erscheint sie erst, wenn der Staat sie freigibt. Zeige deinem Nutzer den Text vorher.',
                [
                    'topic!' => Shape::text('news.article = Nachricht, news.announcement = amtliche Bekanntmachung (nur Staat und Behörden), news.event = Termin', 100), 'title!' => Shape::text('Überschrift', 200), 'summary' => Shape::text('Zusammenfassung', 2000), 'body' => Shape::text('Ganzer Text', 200000),
                    'source' => Shape::text('Herausgeber als Kennung, ohne Angabe der eigene Teilnehmer'), 'data' => Shape::object([], 'Bei Terminen startsAt, endsAt und place'), 'visibility' => $visibility, 'audience' => Shape::list(Shape::text(), 'Staatskennungen bei selected'),
                    'replaces' => Shape::uuid('Eigene Nachricht, die diese ersetzt'), 'step' => $step,
                ],
                static fn (array $args, \Closure $api): mixed => $api('POST', 'events', self::known($args)),
                isRead: false,
                scope: 'events.publish',
                area: 'news',
            ),
            new Tool(
                'news_withdraw',
                'Nachricht zurückziehen',
                'Zieht eine eigene Nachricht zurück. Andere haben sie vielleicht schon gelesen.',
                ['id!' => Shape::uuid('Kennung der Nachricht')],
                static fn (array $args, \Closure $api): mixed => $api('POST', 'events/' . self::part($args['id'], 'id') . '/withdraw'),
                isRead: false,
                scope: 'events.publish',
                isFinal: true,
                isRepeatable: true,
                area: 'news',
            ),
            new Tool(
                'draft_decide',
                'Über einen Entwurf entscheiden',
                'Veröffentlicht oder verwirft einen Entwurf aus news_read mit drafts=true. Beim Veröffentlichen kannst du Überschrift und Texte ändern. Was du nicht nennst, bleibt.',
                [
                    'id!' => Shape::text('Kennung des Entwurfs'), 'decision!' => Shape::choice(['publish', 'discard'], 'publish = veröffentlichen, discard = verwerfen'), 'title' => Shape::text('Überschrift', 200), 'summary' => Shape::text('Zusammenfassung', 2000),
                    'body' => Shape::text('Ganzer Text', 200000), 'visibility' => Shape::choice(['public', 'partners', 'internal'], 'public = öffentlich, partners = verbundene Staaten, internal = nur im eigenen Staat'),
                ],
                static fn (array $args, \Closure $api): mixed => match ($args['decision']) {
                    'publish' => $api('POST', 'drafts/' . self::part($args['id'], 'id') . '/publish', self::without($args, 'id', 'decision')),
                    'discard' => $api('POST', 'drafts/' . self::part($args['id'], 'id') . '/discard'),
                    default => throw self::wrong('decision heißt publish oder discard.', 'decision'),
                },
                isRead: false,
                scope: 'events.publish',
                isFinal: true,
                area: 'news',
            ),
            new Tool(
                'recognition_set',
                'Staat anerkennen',
                'Erklärt öffentlich, wie der eigene Staat zu einem anderen steht. Das ist eine Entscheidung der Außenpolitik. Frage deinen Nutzer vorher.',
                ['id!' => Shape::text('Staatskennung des anderen Staates'), 'status!' => Shape::choice(\array_keys(Diplomacy::STATUS), 'none = nicht anerkannt, recognized = anerkannt, suspended = ausgesetzt'), 'note' => Shape::text('Begründung', 2000)],
                static fn (array $args, \Closure $api): mixed => $api('POST', 'partners/' . self::part($args['id'], 'id') . '/recognition', self::without($args, 'id')),
                isRead: false,
                scope: 'diplomacy.recognize',
                atState: true,
                isRepeatable: true,
                area: 'diplomacy',
            ),
            new Tool(
                'register_write',
                'Eintrag in ein Register schreiben',
                'Legt einen Eintrag in einem Register an, etwa ein Gesetz. Mit item änderst du einen vorhandenen. Was du dann nicht nennst, bleibt. Soll etwas nicht mehr gelten, setze status auf ended.',
                [
                    'register!' => Shape::text('Kurzname des Registers aus registers_read'), 'item' => Shape::uuid('Eintrag, der geändert wird'), 'title' => Shape::text('Titel. Nötig bei einem neuen Eintrag.', 200), 'number' => Shape::text('Nummer, etwa 12/2027', 100),
                    'status' => Shape::choice(['active', 'planned', 'ended'], 'active = gültig, planned = geplant, ended = aufgehoben'), 'text' => Shape::text('Ganzer Text', 500000), 'effective' => Shape::date('Gilt ab diesem Tag'), 'step' => $step,
                ],
                static fn (array $args, \Closure $api): mixed => $api('POST', 'registers/' . self::part($args['register'], 'register') . '/items' . (isset($args['item']) ? '/' . self::part($args['item'], 'item') : ''), isset($args['item']) ? self::without($args, 'register', 'item', 'step') : self::known(self::without($args, 'register'))),
                isRead: false,
                scope: 'register.manage',
                atState: true,
                area: 'registers',
            ),
        ];
    }
}
