<?php

declare(strict_types=1);

namespace MuLink\Flughafen;

use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Modules\Extent;
use MuLink\Modules\Module;
use MuLink\Support\Clock;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;

/**
 * Flüge zwischen Flughäfen verschiedener Staaten. Das Modul nutzt nur die öffentliche Modulschnittstelle.
 */
final class Flughafen extends Module
{
    public const FLIGHT = 'mulink.flughafen:flight';

    private const TOPIC = 'mulink.flughafen:flight.status';

    public function tables(): array
    {
        return ['flughafen_airport' => [
            'columns' => ['entity_id' => 'key', 'state_id' => 'key', 'code' => 'key', 'city' => 'string', 'offer_id' => 'key'],
            'primary' => ['entity_id'], 'unique' => [['state_id', 'code']],
        ]];
    }

    public function boot(): void
    {
        $this->node->cases()->guard(self::FLIGHT, $this->check(...));
        $this->node->cases()->effect(self::FLIGHT, $this->onFlight(...));
        $this->node->jobs()->on('flughafen-approve', $this->approve(...));
        $this->node->events()->rule(self::TOPIC, fn (State $s, Entity $source, array $data): ?string => isset($this->airports($s)[$source->id]) && \in_array($source->id, [$data['origin']['id'] ?? '', $data['destination']['id'] ?? ''], true)
            ? null : 'Einen Flug meldet nur ein Flughafen, an dem er startet oder landet.');
        $ui = $this->node->ui();
        $o = ['module' => $this->id(), 'nav' => 'flughafen'];
        $plain = new Plain($this->node, $this);
        $ui->route('flughafen', fn (Context $c): Page|Response => $this->node->extent()->isPlain($c->state) ? $plain->board($c) : $this->board($c), $o + ['public' => true]);
        $ui->route('flughafen/anmelden', $plain->file(...), $o + ['figure' => true]);
        $ui->route('flughafen/ziele', $this->destinations(...), $o);
        $ui->route('flughafen/verwaltung', $this->manage(...), $o);
        $ui->nav('state', 'flughafen', 'Flughafen', 'flughafen', ['module' => $this->id(), 'public' => true, 'icon' => 'plane', 'sort' => 50, 'visible' => fn (Context $c): bool => $this->airports($c->state) !== [] || $this->mayManage($c)]);
        $ui->nav('state', 'flughafen-einfach', 'Flughafen', 'flughafen', ['module' => $this->id(), 'public' => true, 'icon' => 'plane', 'sort' => 30, 'in' => Extent::SMALL]);
        $ui->extend('entity', $this->entity(...));
        $this->node->extent()->offer('flughafen', new AirportKit($this->node, $this), 20);
    }

    /** @return array<string, array<string, mixed>> Kennung → Flughafen */
    public function airports(State $state): array
    {
        return \array_column($this->node->db->all("SELECT a.*, e.name FROM {flughafen_airport} a JOIN {entity} e ON e.id = a.entity_id WHERE a.state_id = ? AND e.status = 'active' ORDER BY a.code", [$state->id]), null, 'entity_id');
    }

    private function mayManage(Context $c): bool
    {
        return $c->isGameMaster() || $c->may($c->state->entityId(), 'flughafen.manage');
    }

    // Regeln

    /** Prüft der Staat, der das Protokoll des Flugs führt. @param array<string, mixed> $step */
    private function check(State $state, ?CaseFile $case, array $step): void
    {
        $departure = $step['data']['departure'] ?? $case?->value('departure');
        $arrival = $step['data']['arrival'] ?? $case?->value('arrival');
        if (\is_string($departure) && \is_string($arrival) && Clock::parse($arrival) <= Clock::parse($departure)) {
            throw new ProtocolError('invalid_data', 'Die Ankunft muss nach dem Abflug liegen.', ['field' => 'arrival']);
        }
    }

    /** @param array<string, mixed> $entry */
    private function onFlight(State $state, CaseFile $case, array $entry): void
    {
        if (!$this->isActive($state)) {
            return;
        }
        $settings = $this->settings($state);
        if ($case->status === 'planned' && $entry['action'] === 'open' && Entity::stateOf($case->partyId('destination')) === $state->id && $settings['approve'] !== 'manual') {
            $this->node->jobs()->add($state->id, 'flughafen-approve', ['case' => $case->id], 0, 'flughafen-approve:' . $state->id . ':' . $case->id);
        }
        // Jede Seite gibt nur bekannt, was sie selbst gemeldet hat.
        $airport = $this->airports($state)[$entry['party']] ?? null;
        if ($airport !== null && $entry['author'] === $state->id && $entry['previousStatus'] !== $case->status && $case->status !== 'planned') {
            $number = (string)$case->value('number');
            $this->node->events()->publish(
                $state,
                Actor::system('Flughafen'),
                $this->node->entities()->local($airport['entity_id']),
                self::TOPIC,
                "Flug {$number}: {$case->statusTitle()}",
                "{$case->party('origin')['name']}. Ziel: {$case->party('destination')['name']}.",
                [
                    'flight' => $case->id, 'number' => $number, 'status' => $case->status, 'origin' => $case->party('origin'), 'destination' => $case->party('destination'),
                    'departure' => $case->value('departure'), 'arrival' => $case->value('arrival'),
                ]
            );
        }
    }

    /** @param array<string, mixed> $payload */
    private function approve(State $state, array $payload): void
    {
        $case = $this->node->cases()->find($state, (string)($payload['case'] ?? ''));
        if (!$this->isActive($state) || $case === null || $case->status !== 'planned' || $case->pending !== null || !isset($this->airports($state)[$case->partyId('destination')])) {
            return;
        }
        $origin = Entity::stateOf($case->partyId('origin'));
        $rule = $this->settings($state)['approve'];
        if ($rule === 'all' || ($rule === 'recognized' && ($origin === $state->id || ($this->node->peers()->find($state, $origin)['recognition'] ?? '') === 'recognized'))) {
            $this->node->cases()->act($state, $case->id, Actor::system('Flugsicherung'), $case->partyId('destination'), 'approve');
        }
    }

    /** Meldet Abflug und Ankunft zur geplanten Zeit, wenn der Staat das möchte. */
    public function tick(State $state): void
    {
        if ($this->settings($state)['auto'] !== true) {
            return;
        }
        $now = $this->node->clock->now();
        foreach (['approved' => ['departure', 'depart', 'origin'], 'airborne' => ['arrival', 'arrive', 'destination']] as $status => [$time, $action, $role]) {
            foreach ($this->node->cases()->each($state, ['type' => self::FLIGHT, 'status' => $status]) as $case) {
                if (Entity::stateOf($case->partyId($role)) !== $state->id || $case->pending !== null || $case->frozen !== null || Clock::parse($case->value($time)) > $now) {
                    continue;
                }
                try {
                    $this->node->cases()->act($state, $case->id, Actor::system('Flugplan'), $case->partyId($role), $action);
                } catch (UserError | ProtocolError) {
                    // Die Gegenseite war schneller. Der nächste Lauf sieht den neuen Stand.
                }
            }
        }
    }

    // Seiten

    private function board(Context $c): Page
    {
        $airports = $this->airports($c->state);
        $selected = isset($airports[$c->query('ort')]) ? [$c->query('ort') => $airports[$c->query('ort')]] : $airports;
        $departures = $arrivals = [];
        $since = $this->node->clock->now() - 86400;
        foreach ($this->node->cases()->list($c->state, ['type' => self::FLIGHT, 'entities' => \array_keys($selected), 'updatedAfter' => $since - 90 * 86400], 500) as $case) {
            $origin = $case->party('origin');
            $destination = $case->party('destination');
            $visible = $c->isGameMaster() || ($c->figure() !== null && $this->node->cases()->visibleTo($c->actor(), $case));
            foreach (['departure' => [$origin, $destination], 'arrival' => [$destination, $origin]] as $field => [$here, $there]) {
                $time = Clock::parse($case->value($field));
                if (!isset($selected[$here['id']]) || ($case->final && $time < $since)) {
                    continue;
                }
                $row = [
                    '_route' => $visible ? 'vorgaenge/' . $case->id : null, 'at' => $time, 'time' => Inline::time($time), 'number' => Inline::stack((string)$case->value('number'), (string)$case->value('airline', '')),
                    'where' => Inline::stack($there['name'], $c->stateName($there['state'])), 'gate' => (string)$case->value('gate', ''), 'status' => Inline::badge($case->statusTitle(), $case->tone()),
                ];
                $field === 'departure' ? $departures[] = $row : $arrivals[] = $row;
            }
        }
        $table = static function (array $rows, string $where, string $empty): Block {
            \usort($rows, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

            return Block::table(['time' => 'Zeit', 'number' => 'Flug', 'where' => $where, 'gate' => 'Flugsteig', 'status:clear' => 'Stand'], \array_map(static fn (array $r): array => \array_diff_key($r, ['at' => 1]), $rows), $empty);
        };
        $actions = [];
        if ($c->principalOptions(self::FLIGHT . '.open', ['institution', 'company']) !== [] && $airports !== []) {
            $actions[] = new Button('Flug anmelden', 'flughafen/ziele', [], 'plane-departure', true);
        }
        if ($this->mayManage($c)) {
            $actions[] = new Button('Flughäfen einrichten', 'flughafen/verwaltung', [], 'gear');
        }

        return new Page('Flughafen', [
            ...(\count($airports) < 2 ? [] : [Block::tabs([
                ['title' => 'Alle', 'route' => 'flughafen', 'active' => \count($selected) > 1],
                ...\array_values(\array_map(static fn (array $a): array => ['title' => "{$a['city']} ({$a['code']})", 'route' => 'flughafen', 'params' => ['ort' => $a['entity_id']], 'active' => \count($selected) === 1 && isset($selected[$a['entity_id']])], $airports)),
            ])]),
            ...($airports === [] ? [Block::notice('Dieser Staat hat noch keinen Flughafen eingerichtet.')] : [
                Block::section('Abflüge', [$table($departures, 'Nach', 'Keine Abflüge geplant.')]), Block::section('Ankünfte', [$table($arrivals, 'Aus', 'Keine Ankünfte erwartet.')]),
            ]),
        ], '', $actions);
    }

    /** Flughäfen der Partner. Sie bieten die Landung als Leistung an. */
    private function destinations(Context $c): Page
    {
        $partners = $c->partnerOptions(true);
        $stateId = isset($partners[$c->query('staat')]) ? $c->query('staat') : '';
        $blocks = [Block::form('flughafen/ziele', [Field::select('staat', 'Zielstaat', ['' => 'Bitte wähle'] + $partners, $stateId, ['required' => true])], 'Flughäfen anzeigen', ['method' => 'get', 'compact' => true, 'style' => ''])];
        if ($stateId !== '') {
            try {
                $items = [];
                foreach ($this->node->offers()->remote($stateId) as $offer) {
                    if ($offer['type'] === self::FLIGHT) {
                        $items[] = ['title' => $offer['institution']['name'], 'text' => $offer['title'], 'route' => 'vorgaenge/neu/' . self::FLIGHT . '?an=' . $offer['institution']['id']];
                    }
                }
                $blocks[] = Block::section('Flughäfen (' . $c->stateName($stateId) . ')', [Block::items($items, 'Dieser Staat bietet keinen Flughafen an. Du kannst den Flug trotzdem bei einer Behörde anmelden, wenn du ihre Adresse kennst.')], '', $items === [] ? [new Button('Flug anmelden', 'vorgaenge/neu/' . self::FLIGHT)] : []);
            } catch (ProtocolError $e) {
                $blocks[] = Block::notice($e->getMessage(), 'warning');
            }
        }

        return new Page('Wohin geht der Flug?', $blocks, '', [], ['flughafen' => 'Flughafen']);
    }

    /** Nimmt einen Flughafen auf die Tafel. Partner finden ihn über seine Leistung. */
    public function add(State $state, Entity $operator, string $code, string $city): void
    {
        $city = \mb_substr($city, 0, 100);
        $this->node->db->transaction(function () use ($state, $operator, $code, $city): void {
            $offer = $this->node->offers()->save($state, null, $operator, self::FLIGHT, 'Landung in ' . $city, 'Hier meldest du einen Flug zu diesem Flughafen an.');
            $this->node->db->insert('flughafen_airport', ['entity_id' => $operator->id, 'state_id' => $state->id, 'code' => $code, 'city' => $city, 'offer_id' => $offer]);
        });
    }

    private function manage(Context $c): Page|Response
    {
        if (!$this->mayManage($c)) {
            throw UserError::denied();
        }
        $airports = $this->airports($c->state);
        if ($c->isPost()) {
            if ($c->form() === 'remove') {
                $airport = $airports[$c->post('id')] ?? throw UserError::notFound('Dieser Flughafen');
                $this->node->offers()->remove($c->state, $airport['offer_id']);
                $this->node->db->delete('flughafen_airport', ['entity_id' => $airport['entity_id']]);

                return $c->redirect('flughafen/verwaltung', 'Der Flughafen ist von der Tafel genommen. Laufende Flüge bleiben bestehen.');
            }
            $entity = $this->node->entities()->local($c->post('entity'));
            $code = \mb_strtoupper($c->post('code'));
            if ($entity->stateId !== $c->state->id || !\in_array($entity->kind, ['institution', 'company'], true)) {
                throw new UserError('Bitte wähle eine Behörde oder ein Unternehmen.', 'entity');
            }
            if (\preg_match('/^[A-Z]{3}$/D', $code) !== 1) {
                throw new UserError('Das Kürzel besteht aus drei Buchstaben.', 'code');
            }
            if ($c->post('city') === '') {
                throw new UserError('Bitte gib den Ort an.', 'city');
            }
            if (isset($airports[$entity->id]) || \in_array($code, \array_column($airports, 'code'), true)) {
                throw new UserError('Diesen Flughafen oder dieses Kürzel gibt es schon.', 'code');
            }
            $this->add($c->state, $entity, $code, $c->post('city'));

            return $c->redirect('flughafen/verwaltung', 'Der Flughafen ist eröffnet.');
        }
        $options = [];
        foreach ($this->node->entities()->search($c->state, '', ['institution', 'company'], $c->state->id, 500) as $entity) {
            if (!isset($airports[$entity->id])) {
                $options[$entity->id] = $entity->name;
            }
        }

        return new Page('Flughäfen einrichten', [
            Block::table(['code' => 'Kürzel', 'city:clear' => 'Ort', 'name' => 'Betreiber', 'act' => ''], \array_values(\array_map(static fn (array $a): array => [
                'code' => Inline::code($a['code']), 'city' => $a['city'], 'name' => $a['name'], 'act' => Inline::post('Entfernen', 'flughafen/verwaltung', ['_form' => 'remove', 'id' => $a['entity_id']], '', 'Diesen Flughafen von der Tafel nehmen?'),
            ], $airports)), 'Noch kein Flughafen.'),
            Block::section('Flughafen eröffnen', $options === [] ? [Block::notice('Lege zuerst eine Behörde oder ein Unternehmen als Betreiber an.', 'info', new Button('Betreiber anlegen', 'behoerden/neu'))] : [Block::form('flughafen/verwaltung', [
                Field::select('entity', 'Betreiber', $options, $c->old('entity'), ['required' => true]), Field::text('city', 'Ort', $c->old('city'), ['required' => true, 'max' => 100]), Field::text('code', 'Kürzel', $c->old('code'), ['required' => true, 'max' => 3, 'placeholder' => 'NAV']),
            ], 'Eröffnen')]),
        ], 'Wer beim Betreiber die Befugnis für Flüge hat, meldet sie an und genehmigt Landungen.', [], ['flughafen' => 'Flughafen']);
    }

    /** @return list<Block> */
    private function entity(Context $c, Entity $entity): array
    {
        $airport = $entity->isLocal && $this->isActive($c->state) ? ($this->airports($c->state)[$entity->id] ?? null) : null;

        return $airport === null ? [] : [Block::notice("Flughafen {$airport['city']} ({$airport['code']})", 'info', new Button('Zur Tafel', 'flughafen', ['ort' => $entity->id]))];
    }
}
