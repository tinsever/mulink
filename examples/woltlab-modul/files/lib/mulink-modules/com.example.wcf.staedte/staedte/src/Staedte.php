<?php

declare(strict_types=1);

namespace Example\Staedte;

use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Modules\Module;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;

/**
 * Führt eine öffentliche Liste der Partnerschaften. Den Vorgang selbst beschreibt nur die Datei in `types/`.
 */
final class Staedte extends Module
{
    private const TYPE = 'example.staedte:partnership';

    /** Das Forum legt die Tabelle über das Datenbankskript des Pakets an. */
    public function tables(): array
    {
        return ['staedte_partnership' => [
            'columns' => ['case_id' => 'key', 'state_id' => 'key', 'own_name' => 'string', 'partner_name' => 'string', 'occasion' => 'string', 'since' => 'int'],
            'primary' => ['state_id', 'case_id'],
        ]];
    }

    public function boot(): void
    {
        $this->node->cases()->effect(self::TYPE, $this->onPartnership(...));
        $options = ['module' => $this->id(), 'public' => true];
        $this->node->ui()->route('staedte', $this->page(...), $options + ['nav' => 'staedte']);
        $this->node->ui()->nav('state', 'staedte', 'Partnerstädte', 'staedte', $options + ['icon' => 'city', 'sort' => 55]);
    }

    /**
     * Läuft nach jedem Schritt des Vorgangs, auf beiden Seiten.
     *
     * @param array<string, mixed> $entry
     */
    private function onPartnership(State $state, CaseFile $case, array $entry): void
    {
        if ($entry['previousStatus'] === $case->status) {
            return;
        }
        if ($case->status !== 'active') {
            $this->node->db->delete('staedte_partnership', ['state_id' => $state->id, 'case_id' => $case->id]);

            return;
        }
        $proposer = $case->party('proposer');
        $partner = $case->party('partner');
        $isProposer = \str_starts_with($case->partyId('proposer'), $state->id . '.');
        $this->node->db->insertIfMissing('staedte_partnership', [
            'state_id' => $state->id,
            'case_id' => $case->id,
            'own_name' => (string)($isProposer ? $proposer : $partner)['name'],
            'partner_name' => (string)($isProposer ? $partner : $proposer)['name'],
            'occasion' => (string)$case->value('occasion'),
            'since' => $this->node->clock->now(),
        ]);
    }

    private function page(Context $c): Page
    {
        $rows = $this->node->db->all('SELECT * FROM {staedte_partnership} WHERE state_id = ? ORDER BY own_name, partner_name', [$c->state->id]);

        return new Page('Partnerstädte', [
            Block::table(
                ['own' => 'Unser Ort', 'partner' => 'Partnerort', 'occasion' => 'Anlass', 'since' => 'Seit'],
                \array_map(static fn (array $r): array => ['own' => $r['own_name'], 'partner' => $r['partner_name'], 'occasion' => $r['occasion'], 'since' => Inline::time((int)$r['since'], true)], $rows),
                'Noch keine Partnerschaften.'
            ),
        ], '', $c->principalOptions($this->node->definitions()->find(self::TYPE)?->scope('open'), ['institution']) === [] ? [] : [new Button('Partnerschaft vorschlagen', 'vorgaenge/neu/' . self::TYPE, [], 'handshake', true)]);
    }
}
