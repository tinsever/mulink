<?php

declare(strict_types=1);

namespace MuLink\Flughafen;

use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Federation\States;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Modules\Kit;
use MuLink\Node;
use MuLink\Support\UserError;
use MuLink\Ui\Context;
use MuLink\Ui\Field;

/** Baustein „Flughafen“: ein Flughafen, an dem jedes Mitglied Flüge anmeldet. */
final class AirportKit implements Kit
{
    private const WHO = ['alle' => 'Alle Mitglieder', 'leitung' => 'Nur Betreiber'];

    private const APPROVE = ['manual' => 'Von Hand', 'all' => 'Von selbst'];

    public function __construct(private readonly Node $node, private readonly Flughafen $module)
    {
    }

    public function title(): string
    {
        return 'Flughafen';
    }

    public function text(): string
    {
        return 'Flüge in andere Länder und Landungen von dort.';
    }

    public function route(): string
    {
        return 'flughafen';
    }

    public function isOn(State $state): bool
    {
        return $this->node->modules()->isActive($state, 'flughafen');
    }

    public function isReady(State $state): bool
    {
        return $this->module->airports($state) !== [];
    }

    public function defaults(State $state): array
    {
        $letters = \strtoupper((string)\preg_replace('/[^a-z]/', '', $state->handle));

        return ['flughafen_city' => \mb_substr(States::shortName($state->name), 0, 100), 'flughafen_code' => \str_pad(\substr($letters, 0, 3), 3, 'X')];
    }

    public function fields(Context $c): array
    {
        $values = $this->defaults($c->state);

        return [
            Field::text('flughafen_city', 'Ort', $c->old('flughafen_city', $values['flughafen_city']), ['max' => 100, 'settled' => true]),
            Field::text('flughafen_code', 'Kürzel', $c->old('flughafen_code', $values['flughafen_code']), ['max' => 3, 'settled' => true, 'help' => 'Drei Buchstaben, wie auf einem Gepäckschein.']),
        ];
    }

    public function start(State $state, Actor $actor, array $values): void
    {
        $this->node->modules()->enable($state, 'flughafen');
        if ($this->isReady($state)) {
            return;
        }
        $city = \trim($values['flughafen_city']);
        $code = \mb_strtoupper(\trim($values['flughafen_code']));
        if (\preg_match('/^[A-Z]{3}$/D', $code) !== 1) {
            throw new UserError('Das Kürzel besteht aus drei Buchstaben.', 'flughafen_code');
        }
        try {
            $airport = $this->node->entities()->create($state, 'institution', 'Flughafen ' . $city);
        } catch (UserError $e) {
            throw new UserError($e->getMessage(), 'flughafen_city');
        }
        $this->module->add($state, $airport, $code, $city);
        $this->node->members()->lead($state, $airport->id);
        $this->share($state, true);
        $this->node->modules()->saveSettings($state, 'flughafen', ['approve' => 'manual', 'auto' => true]);
    }

    /** Dürfen alle Mitglieder Flüge anmelden? Landungen genehmigt immer die Leitung. */
    private function share(State $state, bool $all): void
    {
        foreach (\array_keys($this->module->airports($state)) as $airport) {
            $this->node->authority()->share($state, (string)$airport, $all ? [Flughafen::FLIGHT . '.open'] : []);
        }
    }

    public function stop(State $state): void
    {
        $this->node->modules()->setActive($state, 'flughafen', false);
    }

    public function controls(Context $c): array
    {
        $settings = $this->node->modules()->settings($c->state, 'flughafen');
        $first = (string)\array_key_first($this->module->airports($c->state));
        $shared = $first !== '' && $this->node->authority()->sharedAt($c->state, $first) !== [];

        return [
            Field::radio('flughafen_who', 'Wer darf Flüge anmelden?', self::WHO, (string)$c->old('flughafen_who', $shared ? 'alle' : 'leitung'), ['required' => true]),
            Field::radio('flughafen_approve', 'Landungen genehmigen', self::APPROVE, (string)$c->old('flughafen_approve', $settings['approve'] === 'all' ? 'all' : 'manual'), ['required' => true]),
            Field::checkbox('flughafen_auto', 'Abflug und Ankunft zur geplanten Zeit von selbst melden', (bool)$c->old('flughafen_auto', (bool)$settings['auto'])),
        ];
    }

    /** Die Leitung erfährt, wenn ein Flug landen möchte. Wer ihn angemeldet hat, erfährt die Antwort. @param array<string, mixed> $step @return list<array{0: string, 1: string, 2: string, 3: string}> */
    public function news(State $state, CaseFile $case, array $step): array
    {
        [$flight, $origin, $destination] = ["Flug {$case->value('number')}", $case->party('origin')['name'], $case->party('destination')['name']];
        if ($step['action'] === 'open') {
            return Entity::stateOf($case->partyId('destination')) !== $state->id || $this->node->modules()->settings($state, 'flughafen')['approve'] !== 'manual' ? []
                : \array_map(fn (string $id): array => [$id, "{$flight} möchte landen", "Von: {$origin}", $this->route()], $this->node->authority()->holdersOf($case->partyId('destination'), Flughafen::FLIGHT . '.approve'));
        }
        $text = ['approve' => 'darf landen', 'refuse' => 'darf nicht landen', 'divert' => 'wurde umgeleitet', '_rejected' => 'wurde nicht angenommen'][$step['action']] ?? null;
        if ($text === null || Entity::stateOf($case->partyId('origin')) !== $state->id) {
            return [];
        }
        $pilot = $step['action'] === '_rejected' ? $step['actor'] : $this->node->cases()->entries($state, $case->id)[0]['actor'] ?? [];

        return isset($pilot['id']) ? [[(string)$pilot['id'], "{$flight} {$text}", "Ziel: {$destination}", $this->route()]] : [];
    }

    public function save(Context $c): void
    {
        if (!isset(self::WHO[$c->post('flughafen_who')], self::APPROVE[$c->post('flughafen_approve')])) {
            throw new UserError('Bitte triff eine Auswahl.', isset(self::WHO[$c->post('flughafen_who')]) ? 'flughafen_approve' : 'flughafen_who');
        }
        $this->share($c->state, $c->post('flughafen_who') === 'alle');
        $this->node->modules()->saveSettings($c->state, 'flughafen', ['approve' => $c->post('flughafen_approve'), 'auto' => $c->post('flughafen_auto') === '1'] + $this->node->modules()->settings($c->state, 'flughafen'));
    }
}
