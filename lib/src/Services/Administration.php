<?php

declare(strict_types=1);

namespace MuLink\Services;

use MuLink\Federation\Address;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\UserError;

/**
 * Legt Behörden, Ämter und Leistungen eines Staates in einem Schritt an. Die Vorlagen stehen in
 * `resources/administration/templates.json`, eingeschaltete Module ergänzen sie mit `body` in ihren `offices()`.
 *
 * Was es schon gibt, bleibt unverändert. Der Staat merkt sich, was aus welcher Zeile entstanden ist. So erkennt ein
 * zweiter Lauf auch umbenannte Behörden wieder.
 *
 * @phpstan-type Row array{key: string, kind: 'body'|'office'|'service', name: string, text: string, state: bool, scopes: list<string>, type: string, status: 'new'|'exists'|'closed'|'removed', entity: ?Entity, where: string, lacksState: bool}
 */
final class Administration
{
    /** Vermerk an Ämtern, die eine Figur nur übernommen hat, bis sich jemand findet. */
    public const INTERIM = 'Vorläufig';

    private const SETTING = 'administration';

    /** @var array{services: array<string, string>, sizes: array<string, array<string, mixed>>}|null */
    private ?array $templates = null;

    public function __construct(private readonly Node $node)
    {
    }

    /** @return array{services: array<string, string>, sizes: array<string, array<string, mixed>>} */
    private function templates(): array
    {
        return $this->templates ??= \json_decode((string)\file_get_contents(\dirname(__DIR__, 2) . '/resources/administration/templates.json'), true, 32, \JSON_THROW_ON_ERROR);
    }

    /** Größen zur Auswahl. @return array<string, array{title: string, text: string}> */
    public function sizes(): array
    {
        return \array_map(static fn (array $s): array => ['title' => $s['title'], 'text' => $s['text']], $this->templates()['sizes']);
    }

    /**
     * Alle Zeilen einer Größe in der Reihenfolge, in der sie entstehen: jede Behörde, danach ihre Ämter und Leistungen.
     *
     * @param array<array-key, mixed> $names eigene Namen, Schlüssel der Zeile → Name
     * @return list<Row>
     */
    public function plan(State $state, string $size, array $names = []): array
    {
        $known = $this->known($state);
        $entities = [];
        // Firmen, Banken und Vereine gründet jeder und nennt sie, wie er will. Verglichen wird deshalb nur mit Behörden.
        foreach ($this->node->entities()->listLocal($state, ['institution']) as $entity) {
            $entities[$entity->id] = $entity;
        }
        $positions = $this->node->authority()->positionsByEntity($state);
        $offers = $this->node->offers()->list($state, false);
        $templates = $rows = [];
        foreach ($this->bodies($state, $size, $known, $entities) as $body) {
            $name = self::name($names, $body['key'], $body['name']);
            $entity = self::entity($body, $name, $known, $entities);
            $status = match ($entity?->status) {
                null => 'new', 'active' => 'exists', default => 'closed',
            };
            $rows[] = ['key' => $body['key'], 'kind' => 'body', 'name' => $entity->name ?? $name, 'text' => $body['text'], 'state' => $entity->actsForState ?? $body['state'], 'scopes' => [], 'type' => '', 'status' => $status, 'entity' => $entity, 'where' => '', 'lacksState' => $status === 'exists' && $body['state'] && !$entity?->actsForState];
            $templates[$entity->kind ?? 'institution'] ??= $this->node->authority()->templates($state, $entity->kind ?? 'institution');
            foreach ($body['offices'] as $office) {
                if ($office['template'] !== '' && !isset($templates[$entity->kind ?? 'institution'][$office['template']])) {
                    continue;
                }
                $key = "{$body['key']}/{$office['key']}";
                $name = self::name($names, $key, $office['title']);
                $found = null;
                foreach ($entity === null ? [] : $positions[$entity->id] ?? [] as $position) {
                    if ($position['id'] === ($known['offices'][$key] ?? '') || \in_array(self::plain($position['title']), [self::plain($office['title']), self::plain($name)], true) || self::sameScopes($position['scopes'], $office['scopes'])) {
                        $found = $position;
                        break;
                    }
                }
                $rows[] = [
                    'key' => $key, 'kind' => 'office', 'name' => $found['title'] ?? $name, 'text' => $office['text'], 'state' => false, 'scopes' => $office['scopes'], 'type' => '',
                    'status' => $found !== null ? 'exists' : ($status === 'closed' ? 'closed' : (isset($known['offices'][$key]) ? 'removed' : 'new')), 'entity' => $entity, 'where' => '', 'lacksState' => false,
                ];
            }
            foreach ($body['services'] as $service) {
                $key = "{$body['key']}:" . $service['type'] . ($service['title'] === '' ? '' : ':' . Address::slug($service['title']));
                $title = $service['title'] ?: $this->node->definitions()->get($service['type'])->title();
                $name = self::name($names, $key, $title);
                $found = null;
                foreach ($offers as $offer) {
                    if ($offer['id'] === ($known['services'][$key] ?? '') || ($offer['type'] === $service['type'] && ($service['title'] === '' || \in_array(self::plain($offer['title']), [self::plain($title), self::plain($name)], true)))) {
                        $found = $offer;
                        break;
                    }
                }
                $rows[] = [
                    'key' => $key, 'kind' => 'service', 'name' => $found['title'] ?? $name, 'text' => $service['text'], 'state' => false, 'scopes' => [], 'type' => $service['type'],
                    'status' => $found !== null ? 'exists' : ($status === 'closed' ? 'closed' : (isset($known['services'][$key]) ? 'removed' : 'new')), 'entity' => $entity, 'where' => $found['institution_name'] ?? '', 'lacksState' => false,
                ];
            }
        }

        return $rows;
    }

    /**
     * Behörden einer Größe mit allem, was Menschen in diesem Staat in µLink tun. Was zu ausgeschalteten Modulen und Bereichen
     * gehört oder in einem eigenen Portal liegt, entfällt, ebenso Behörden, die dadurch leer wären.
     *
     * @param array{bodies: array<string, string>, offices: array<string, string>, services: array<string, string>} $known
     * @param array<string, Entity> $entities
     * @return list<array{key: string, name: string, aliases: list<string>, text: string, state: bool, offices: list<array{key: string, template: string, title: string, text: string, scopes: list<string>}>, services: list<array{type: string, title: string, text: string}>}>
     */
    private function bodies(State $state, string $size, array $known, array $entities): array
    {
        $template = $this->templates()['sizes'][$size] ?? throw UserError::notFound('Diese Größe');
        $offices = $this->node->authority()->templates($state, 'institution');
        $scopes = $this->node->authority()->scopes($state);
        $areas = $this->node->areas();
        $wanted = $template['bodies'];
        $used = \array_column(\array_merge(...\array_column($wanted, 'offices')), 'template');
        foreach ($this->node->modules()->offices($state) as $key => $office) {
            $body = $office['body'] ?? null;
            if (\is_array($body) && \is_string($body['name'] ?? null) && \trim($body['name']) !== '' && isset($offices[$key]) && !\in_array((string)$key, $used, true)) {
                $wanted[] = ['key' => 'modul-' . Address::slug($body['name']), 'state' => $offices[$key]['state'], 'offices' => [['template' => (string)$key]]] + $body;
            }
        }
        $bodies = [];
        foreach ($wanted as $body) {
            if (!$areas->applies($state, (string)($body['when'] ?? ''))) {
                continue;
            }
            $name = \mb_substr(\trim($body['name']), 0, 120);
            $row = [
                'key' => $body['key'], 'name' => $name, 'text' => $areas->sentence($state, $body['text'] ?? ''), 'state' => ($body['state'] ?? false) === true, 'offices' => [], 'services' => [],
                'aliases' => \array_map(static fn (string $a): string => \str_replace('{staat}', $state->name, $a), \array_values(\array_filter((array)($body['aliases'] ?? []), \is_string(...)))),
            ];
            foreach ($body['offices'] as $office) {
                $from = $offices[$office['template'] ?? ''] ?? null;
                $area = (string)($from['area'] ?? $office['area'] ?? '');
                $granted = \array_values(\array_filter($from['scopes'] ?? $office['scopes'] ?? [], static fn (string $s): bool => ($from !== null || isset($scopes[$s])) && $areas->isManual($state, $s)));
                if ($granted !== [] && ($area === '' || $areas->isBuiltin($state, $area)) && ($from !== null || !isset($office['template']))) {
                    $row['offices'][] = ['key' => $office['key'] ?? $office['template'], 'template' => $office['template'] ?? '', 'title' => $office['title'] ?? $from['office'] ?? '', 'text' => $areas->sentence($state, $office['text'] ?? $from['text'] ?? ''), 'scopes' => $granted];
                }
            }
            foreach ($areas->isBuiltin($state, 'services') ? (array)($body['services'] ?? []) : [] as $service) {
                $service = \is_array($service) ? $service : ['type' => $service];
                if (\is_string($service['type'] ?? null) && $this->node->definitions()->isActive($state, $service['type']) && $areas->portalFor($state, $service['type']) === null) {
                    $row['services'][] = ['type' => $service['type'], 'title' => (string)($service['title'] ?? ''), 'text' => (string)($service['text'] ?? $this->templates()['services'][$service['type']] ?? $this->node->definitions()->get($service['type'])->description())];
                }
            }
            if ($row['offices'] === [] && $row['services'] === []) {
                continue;
            }
            $same = \array_search($row['key'], \array_column($bodies, 'key'), true);
            // Eine Behörde für alles nimmt auf, was es noch nicht als eigene Behörde gibt.
            $into = $same !== false ? $same : (($template['gather'] ?? false) === true && $bodies !== [] && self::entity($row, $row['name'], $known, $entities) === null ? 0 : null);
            if ($into === null) {
                $bodies[] = $row;
            } else {
                $bodies[$into]['state'] = $bodies[$into]['state'] || $row['state'];
                \array_push($bodies[$into]['offices'], ...$row['offices']);
                \array_push($bodies[$into]['services'], ...$row['services']);
            }
        }

        return $bodies;
    }

    /**
     * Findet die Behörde zu einer Zeile: zuerst die, die früher daraus entstanden ist, sonst eine offene mit gleichem Namen.
     *
     * @param array{key: string, name: string, aliases: list<string>} $body
     * @param array{bodies: array<string, string>, offices: array<string, string>, services: array<string, string>} $known
     * @param array<string, Entity> $entities
     */
    private static function entity(array $body, string $name, array $known, array $entities): ?Entity
    {
        $remembered = $entities[$known['bodies'][$body['key']] ?? ''] ?? null;
        if ($remembered !== null) {
            return $remembered;
        }
        foreach ([$body['name'], ...$body['aliases'], $name] as $wanted) {
            foreach ($entities as $entity) {
                if ($entity->status === 'active' && self::plain($entity->name) === self::plain($wanted)) {
                    return $entity;
                }
            }
        }

        return null;
    }

    /** @param array<array-key, mixed> $names */
    private static function name(array $names, string $key, string $default): string
    {
        $name = $names[$key] ?? null;

        return \is_string($name) && \trim($name) !== '' ? \trim($name) : $default;
    }

    private static function plain(string $name): string
    {
        return \mb_strtolower(\trim($name));
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     */
    private static function sameScopes(array $a, array $b): bool
    {
        \sort($a);
        \sort($b);

        return $a === $b;
    }

    /** @return array{bodies: array<string, string>, offices: array<string, string>, services: array<string, string>} */
    private function known(State $state): array
    {
        return (array)$this->node->settings->get($state->id, self::SETTING, []) + ['bodies' => [], 'offices' => [], 'services' => []];
    }

    /**
     * Legt die gewählten Zeilen an, die es noch nicht gibt. Alles geschieht ganz oder gar nicht.
     *
     * @param list<string> $picked Schlüssel der gewählten Zeilen
     * @param array<array-key, mixed> $names eigene Namen
     * @param callable(list<string>, Entity): void $grant wirft einen Fehler, wenn jemand diese Befugnisse dort nicht vergeben darf
     * @param bool $delegate Darf eine neue Behörde für den Staat handeln?
     * @param bool $serve Darf jemand Leistungen anbieten?
     * @return array{bodies: int, offices: int, services: int, existing: int, orphaned: int} existing: gewählt, aber schon da, orphaned: ohne ihre Behörde gewählt
     */
    public function build(State $state, string $size, array $picked, array $names, string $accountId, callable $grant, bool $delegate, bool $serve): array
    {
        return $this->node->db->transaction(function () use ($state, $size, $picked, $names, $accountId, $grant, $delegate, $serve): array {
            // Ein zweiter Klick wartet hier und findet danach alles vor.
            $this->node->db->lock('administration:' . $state->id);
            $this->node->settings->forget();
            $known = $this->known($state);
            $done = ['bodies' => 0, 'offices' => 0, 'services' => 0, 'existing' => 0, 'orphaned' => 0];
            $taken = [];
            $entity = null;
            $sort = 0;
            foreach ($this->plan($state, $size, $names) as $row) {
                $chosen = \in_array($row['key'], $picked, true);
                if ($row['kind'] === 'body') {
                    $entity = $row['status'] === 'exists' ? $row['entity'] : null;
                    $sort = 0;
                }
                $sort++;
                if (!$chosen || $row['status'] === 'closed') {
                    continue;
                }
                if ($row['status'] === 'exists') {
                    $done['existing']++;
                    continue;
                }
                if ($row['kind'] !== 'body' && $entity === null) {
                    $done['orphaned']++;
                    continue;
                }
                $same = $row['kind'] . '|' . ($row['kind'] === 'office' ? $entity?->id : $row['type']) . '|' . self::plain($row['name']);
                if (isset($taken[$same])) {
                    throw new UserError("„{$row['name']}“ steht zweimal auf der Liste. Bitte vergib verschiedene Namen.");
                }
                $taken[$same] = true;
                switch ($row['kind']) {
                    case 'body':
                        $entity = $this->node->entities()->create($state, 'institution', $row['name'], null, ['description' => $row['text']]);
                        $this->node->audit()->add($state->id, $accountId, 'entity.created', ['entity' => $entity->id, 'name' => $entity->name]);
                        if ($row['state'] && $delegate) {
                            $this->node->entities()->setActsForState($entity, true);
                            $this->node->audit()->add($state->id, $accountId, 'entity.state-on', ['entity' => $entity->id, 'name' => $entity->name]);
                            $entity = $this->node->entities()->local($entity->id);
                        }
                        $known['bodies'][$row['key']] = $entity->id;
                        $done['bodies']++;
                        break;
                    case 'office':
                        $grant($row['scopes'], $entity);
                        $known['offices'][$row['key']] = $this->node->authority()->createPosition($state, $entity, $row['name'], $row['scopes'], $sort);
                        $done['offices']++;
                        // Ein Modul darf seinem neuen Amt eine Aufgabe des Staates geben, wenn der Handelnde das selbst dürfte.
                        $this->node->fire('administration.office', ['state' => $state->id, 'office' => \explode('/', $row['key'], 2)[1], 'institution' => $entity->id, 'delegate' => $delegate]);
                        break;
                    case 'service':
                        if (!$serve) {
                            throw UserError::denied('Leistungen anbieten darf nur, wer dafür ein Amt beim Staat hat, oder die Spielleitung.');
                        }
                        $known['services'][$row['key']] = $this->node->offers()->save($state, null, $entity, $row['type'], $row['name'], $row['text']);
                        $done['services']++;
                        break;
                }
            }
            if ($done['bodies'] + $done['offices'] + $done['services'] > 0) {
                $this->node->settings->set($state->id, self::SETTING, $known);
                $this->node->audit()->add($state->id, $accountId, 'administration.built', ['size' => $size] + \array_slice($done, 0, 3));
            }

            return $done;
        });
    }

    /**
     * Ämter der Behörden und des Staates, die niemand oder nur vorläufig jemand führt.
     *
     * @return list<array{id: string, title: string, scopes: list<string>, entity: Entity, interim: ?string}> interim: Name der Figur
     */
    public function vacancies(State $state): array
    {
        $positions = $this->node->authority()->positionsByEntity($state);
        $found = [];
        foreach ($positions === [] ? [] : $this->node->entities()->listLocal($state, ['state', 'institution']) as $entity) {
            foreach ($entity->status === 'active' ? $positions[$entity->id] ?? [] : [] as $position) {
                $settled = \array_filter($position['holders'], static fn (array $h): bool => $h['note'] !== self::INTERIM);
                if ($settled === []) {
                    $found[] = ['id' => $position['id'], 'title' => $position['title'], 'scopes' => $position['scopes'], 'entity' => $entity, 'interim' => $position['holders'][0]['name'] ?? null];
                }
            }
        }

        return $found;
    }

    /**
     * Eine Figur übernimmt vorläufig alle freien Ämter. Wer eines davon später besetzt, löst sie dort ab.
     *
     * @param callable(list<string>, Entity): void $grant wirft einen Fehler, wenn jemand diese Befugnisse dort nicht vergeben darf
     * @return array{taken: int, refused: int} refused: Ämter mit Befugnissen, die der Handelnde nicht vergeben darf
     */
    public function takeOver(State $state, Entity $holder, Actor $by, callable $grant): array
    {
        if ($holder->stateId !== $state->id) {
            throw new UserError('Ämter gehen nur an aktive Figuren des eigenen Staates.', 'holder');
        }

        return $this->node->db->transaction(function () use ($state, $holder, $by, $grant): array {
            $this->node->db->lock('administration:' . $state->id);
            $result = ['taken' => 0, 'refused' => 0];
            foreach ($this->vacancies($state) as $vacancy) {
                if ($vacancy['interim'] !== null) {
                    continue;
                }
                try {
                    $grant($vacancy['scopes'], $vacancy['entity']);
                } catch (UserError) {
                    $result['refused']++;
                    continue;
                }
                $this->node->authority()->appoint($state, $vacancy['id'], $holder, $by, null, false, self::INTERIM, false);
                $result['taken']++;
            }
            if ($result['taken'] > 0) {
                $this->node->notifications()->entity($holder->id, 'office', $result['taken'] === 1 ? 'Ein Amt vorläufig übernommen' : "{$result['taken']} Ämter vorläufig übernommen", $result['taken'] === 1 ? 'Du führst es, bis jemand anders es übernimmt.' : 'Du führst sie, bis jemand anders sie übernimmt.', 'figuren/' . $holder->id);
            }

            return $result;
        });
    }
}
