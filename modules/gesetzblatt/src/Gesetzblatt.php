<?php

declare(strict_types=1);

namespace MuLink\Gesetzblatt;

use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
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
 * Trägt Verträge und Gesetze in das Gesetzesverzeichnis ein. Das Modul nutzt nur die öffentliche Modulschnittstelle.
 */
final class Gesetzblatt extends Module
{
    private const BILL = 'mulink.gesetzblatt:bill';

    private const PER_PAGE = 50;

    public function boot(): void
    {
        $this->node->cases()->guard(self::BILL, $this->checkBill(...));
        $this->node->cases()->effect('treaty', $this->onTreaty(...));
        $this->node->cases()->effect(self::BILL, $this->onBill(...));
        $this->node->listen('administration.office', $this->onOffice(...));
        (new News($this->node))->register();
        $ui = $this->node->ui();
        $o = ['module' => $this->id(), 'public' => true];
        $ui->route('gesetzblatt', $this->page(...), $o + ['nav' => 'gesetzblatt']);
        $ui->nav('state', 'gesetzblatt', 'Gesetzblatt', 'gesetzblatt', $o + ['icon' => 'scale-balanced', 'sort' => 40]);
        $ui->extend('case:treaty', $this->reference(...));
        $ui->extend('case:' . self::BILL, $this->reference(...));
    }

    public function activate(State $state): void
    {
        $this->register($state);
    }

    private function register(State $state): string
    {
        return $this->node->registers()->ensure($state, 'gesetzblatt', 'Gesetzblatt', 'Gesetze und Verträge in ihrer verkündeten Fassung.');
    }

    /** Handelt dieser Beteiligte für den ganzen Staat? Das tut der Staat selbst oder eine Behörde, die dafür bestimmt ist. */
    private function speaksForState(State $state, string $entityId): bool
    {
        $entity = $this->node->entities()->findLocal($entityId);

        return $entity !== null && $entity->stateId === $state->id && ($entity->kind === 'state' || $entity->actsForState);
    }

    /**
     * Wer die Verwaltung aufbaut, bekommt mit dem Amt gleich das zuständige Parlament.
     *
     * @param array<string, mixed> $event
     */
    private function onOffice(array $event): void
    {
        $state = $this->node->states()->get($event['state']);
        if ($event['office'] !== 'parlament' || $event['delegate'] !== true || !$this->isActive($state) || \is_array($this->settings($state)['parliament'] ?? null) || $this->speaksForState($state, $event['institution'])) {
            return;
        }
        $this->node->modules()->saveSettings($state, $this->id(), ['parliament' => $this->node->entities()->local($event['institution'])->reference()] + $this->settings($state));
    }

    /**
     * Gesetze beschließt nur das Parlament des Staates. Sonst könnte jede Behörde für sich allein welche erlassen.
     *
     * @param array<string, mixed> $step
     */
    private function checkBill(State $state, ?CaseFile $case, array $step): void
    {
        $id = $case === null ? $step['parties']['parliament'][0]['id'] : $case->partyId('parliament');
        $chosen = $this->settings($state)['parliament'] ?? null;
        if (\in_array($step['action'], ['open', 'pass', 'promulgate'], true) && !$this->speaksForState($state, $id) && (!\is_array($chosen) || ($chosen['id'] ?? null) !== $id)) {
            $where = \is_array($chosen) ? "Zuständig ist {$chosen['name']}" . (isset($chosen['address']) ? " ({$chosen['address']})." : '.') : "Zuständig ist {$state->name} selbst. Die Spielleitung kann in den Einstellungen des Moduls ein Parlament festlegen.";
            throw new ProtocolError('invalid_data', "Diese Stelle beschließt keine Gesetze. {$where}", ['field' => 'party_parliament']);
        }
    }

    /** @param array<string, mixed> $entry */
    private function onTreaty(State $state, CaseFile $case, array $entry): void
    {
        if (!$this->isActive($state) || $this->settings($state)['treaties'] !== true || $entry['previousStatus'] === $case->status) {
            return;
        }
        // Verträge zwischen Vereinen und Firmen gehen den Staat nichts an.
        if (\array_filter($case->ownParties(), fn (array $p): bool => $this->speaksForState($state, $p['id'])) === []) {
            return;
        }
        if ($case->status === 'in_force') {
            $partners = \array_values(\array_filter(\array_column($case->parties['party'], 'name'), static fn (string $name): bool => $name !== $state->name));
            $this->enter($state, $case, 'Vertrag', ['Vertragspartner' => \implode(', ', $partners)], $this->node->clock->now());
        } elseif ($case->status === 'terminated') {
            $this->end($state, $case);
        }
    }

    /** @param array<string, mixed> $entry */
    private function onBill(State $state, CaseFile $case, array $entry): void
    {
        // Ein Gesetz gehört in das Gesetzblatt des Staates, dessen Parlament es beschlossen hat.
        if (!$this->isActive($state) || $case->hostId !== $state->id || $entry['previousStatus'] === $case->status) {
            return;
        }
        if ($case->status === 'promulgated') {
            $votes = \array_filter(['Ja' => $case->value('yes'), 'Nein' => $case->value('no'), 'Enthaltungen' => $case->value('abstain')], static fn (mixed $v): bool => $v !== null);
            $this->enter($state, $case, 'Gesetz', ['Abstimmung' => \implode(', ', \array_map(static fn (string $k, int $v): string => "{$k} {$v}", \array_keys($votes), $votes))], (int)Clock::startOf($case->value('effective')));
        } elseif ($case->status === 'repealed') {
            $this->end($state, $case);
        }
    }

    /** @param array<string, string> $facts */
    private function enter(State $state, CaseFile $case, string $kind, array $facts, int $effective): void
    {
        $this->node->db->lock('gesetzblatt:' . $state->id);
        $register = $this->register($state);
        $known = $this->node->registers()->bySource($register, 'case:' . $case->id);
        $number = $known['number'] ?? $this->nextNumber($register);
        $title = \trim((string)$case->value('name', $case->title)) ?: 'Ohne Titel';
        $item = $this->node->registers()->put($state, $register, [
            'number' => $number, 'title' => $title, 'status' => $effective > $this->node->clock->now() ? 'planned' : 'active', 'body' => (string)$case->value('text'), 'effective_at' => $effective, 'source' => 'case:' . $case->id,
            'data' => ['Art' => $kind, 'case' => $case->id] + $facts + ['Prüfsumme des Textes' => \hash('sha256', (string)$case->value('text'))],
        ]);
        if ($known === null && $this->settings($state)['announce'] === true && $this->node->areas()->hasTopic($state, 'news.announcement')) {
            $this->announce($state, $case, $kind, $number, $title, $item, $effective);
        }
    }

    private function announce(State $state, CaseFile $case, string $kind, string $number, string $title, string $item, int $effective): void
    {
        $text = (string)$case->value('text');
        $short = \strlen($text) <= 100000;
        try {
            $this->node->events()->publish(
                $state,
                Actor::system('Gesetzblatt'),
                $this->node->entities()->local($state->entityId()),
                'news.announcement',
                \mb_strimwidth("Gesetzblatt {$number}: {$title}", 0, 200, '…', 'UTF-8'),
                $kind . ' veröffentlicht. Wirksam ab ' . \gmdate('d.m.Y', $effective) . '.' . ($short ? '' : ' Der vollständige Text steht im Gesetzblatt.'),
                // Mit dem Vorgang erkennen auch die anderen Vertragsparteien, dass der Vertrag jetzt öffentlich ist.
                ['register' => 'gesetzblatt', 'item' => $item, 'number' => $number] + ($kind === 'Vertrag' ? ['case' => $case->id, 'status' => $case->status] : []),
                ['body' => $short ? $text : '']
            );
        } catch (UserError | ProtocolError $e) {
            // Der Vertrag gilt auch dann, wenn sich die Bekanntmachung nicht verschicken lässt.
            $this->node->log($e);
        }
    }

    private function end(State $state, CaseFile $case): void
    {
        $register = $this->register($state);
        $item = $this->node->registers()->bySource($register, 'case:' . $case->id);
        if ($item !== null) {
            $data = $item['data'] + ['Aufgehoben am' => \gmdate('d.m.Y', $this->node->clock->now())];
            $this->node->registers()->put($state, $register, [
                'number' => $item['number'], 'title' => $item['title'], 'status' => 'ended', 'body' => $item['body'], 'data' => $data, 'effective_at' => (int)$item['effective_at'],
            ], $item['id']);
        }
    }

    /** Fortlaufend je Jahr, mit Nullen aufgefüllt, damit die Reihenfolge stimmt. */
    private function nextNumber(string $register): string
    {
        $year = \gmdate('Y', $this->node->clock->now());
        $last = 0;
        foreach ($this->node->db->all('SELECT number FROM {register_item} WHERE register_id = ? AND number LIKE ?', [$register, $year . '/%']) as $item) {
            if (\preg_match('#^' . $year . '/(\d{1,9})$#D', $item['number'], $m) === 1) {
                $last = \max($last, (int)$m[1]);
            }
        }

        return \sprintf('%s/%03d', $year, $last + 1);
    }

    /** Geplante Gesetze werden am Stichtag wirksam. */
    public function tick(State $state): void
    {
        $register = $this->node->registers()->bySlug($state, 'gesetzblatt');
        foreach ($register === null ? [] : $this->node->db->all("SELECT id FROM {register_item} WHERE register_id = ? AND status = 'planned' AND effective_at <= ?", [$register['id'], $this->node->clock->now()]) as $row) {
            $this->node->db->update('register_item', ['status' => 'active'], ['id' => $row['id'], 'status' => 'planned']);
        }
    }

    private function page(Context $c): Page
    {
        $register = $this->register($c->state);
        $search = \mb_substr($c->query('suche'), 0, 100);
        $page = $c->page();
        $items = $this->node->registers()->items($register, $search, self::PER_PAGE, ($page - 1) * self::PER_PAGE, true);
        $status = ['active' => ['In Kraft', 'success'], 'planned' => ['Noch nicht in Kraft', 'info'], 'ended' => ['Aufgehoben', 'neutral']];
        $blocks = [
            Block::form('gesetzblatt', [Field::make('search', 'suche', 'Suche in Titel und Text', $search)], 'Suchen', ['method' => 'get', 'compact' => true, 'style' => '']),
            Block::table(['number' => 'Nummer', 'title' => 'Bezeichnung', 'from' => 'Wirksam ab', 'status:clear' => 'Stand'], \array_map(static fn (array $i): array => [
                '_route' => "register/{$register}/eintrag/{$i['id']}", 'number' => $i['number'], 'title' => Inline::stack($i['title'], (string)($i['data']['Art'] ?? '')),
                'from' => $i['effective_at'] === null ? '' : Inline::time((int)$i['effective_at'], true), 'status' => Inline::badge(...($status[$i['status']] ?? [$i['status'], 'neutral'])),
            ], $items), $search === '' ? 'Noch nichts verkündet.' : 'Nichts gefunden.'),
            Block::pages($page, (int)\ceil($this->node->registers()->count($register, $search) / self::PER_PAGE), 'gesetzblatt', \array_filter(['suche' => $search])),
        ];
        $actions = [];
        if ($c->figure() !== null) {
            $running = \array_values(\array_filter($this->node->cases()->list($c->state, ['type' => self::BILL, 'open' => true], 100), static fn (CaseFile $case): bool => \in_array($case->status, ['introduced', 'passed'], true)));
            if ($running !== []) {
                $blocks[] = Block::section('In Beratung', [Block::table(['title' => 'Entwurf', 'status:clear' => 'Stand', 'date' => 'Zuletzt geändert'], \array_map(fn (CaseFile $case): array => [
                    '_route' => $c->isGameMaster() || $this->node->cases()->visibleTo($c->actor(), $case) ? 'vorgaenge/' . $case->id : null, 'title' => $case->title, 'status' => Inline::badge($case->statusTitle(), $case->tone()), 'date' => Inline::time($case->updatedAt, true),
                ], $running))]);
            }
            $actions[] = new Button('Gesetzentwurf einbringen', 'vorgaenge/neu/' . self::BILL, [], 'scale-balanced', true);
        }

        return new Page('Gesetzblatt', $blocks, 'Gesetze und Verträge in der Fassung, die beschlossen wurde.', $actions);
    }

    /** @return list<Block> */
    private function reference(Context $c, CaseFile $case): array
    {
        $register = $this->isActive($c->state) ? $this->node->registers()->bySlug($c->state, 'gesetzblatt') : null;
        $item = $register === null ? null : $this->node->registers()->bySource($register['id'], 'case:' . $case->id);

        return $item === null ? [] : [Block::notice("Im Gesetzblatt unter Nummer {$item['number']} veröffentlicht.", 'success', new Button('Zum Eintrag', "register/{$register['id']}/eintrag/{$item['id']}"))];
    }
}
