<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Services\Alert;

/** Was die Wirtschaft für den Lagebericht meldet: Engpässe, wartende Zahlungseingänge und eine stockende Einfuhr. */
final class Alerts
{
    private const DAY = 86400;

    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    public function register(): void
    {
        $this->node->alerts()->source($this->all(...), 'wisim');
    }

    /** @return list<Alert> */
    public function all(State $state): array
    {
        $known = [];

        return [...$this->needs($state, $known), ...$this->arrivals($state), ...$this->imports($state, $known)];
    }

    /** @param array<string, true> $known Waren, zu denen der Bericht den Grund schon nennt @return list<Alert> */
    private function needs(State $state, array &$known): array
    {
        $alerts = [];
        foreach ((new Shortages($this->node, $this->wisim))->all($state) as $short) {
            $known[$short['code']] = true;
            $plant = $short['plant'];
            $alerts[] = new Alert(
                'wisim.need:' . $short['id'],
                $short['share'] < 50 ? 'danger' : 'warning',
                "Engpass: {$short['name']}",
                ($short['share'] <= 0 ? 'Die Haushalte bekommen nichts davon.' : "Die Haushalte bekommen nur {$short['share']} Prozent ihres Bedarfs.") . ' ' . $short['reason'],
                $plant === null ? 'wirtschaft/produktion/haushalte' : 'wirtschaft/produktion/betriebe/' . $plant['id'],
                $plant === null ? 'Bedarf ansehen' : 'Betrieb ansehen',
                $short['since'],
                // Warum ein Betrieb steht, geht außer der Spielleitung nur das Unternehmen selbst etwas an.
                [[$plant['company_id'] ?? $state->entityId(), 'wisim.produce']]
            );
        }

        return $alerts;
    }

    /** Zu jedem Eingang bekommt die Bank schon eine eigene Mitteilung, siehe `Arrivals::receive()`. @return list<Alert> */
    private function arrivals(State $state): array
    {
        $alerts = [];
        foreach ($this->node->db->all("SELECT bank_id, COUNT(*) AS number, MIN(created_at) AS since FROM {wisim_arrival} WHERE state_id = ? AND status = 'open' GROUP BY bank_id", [$state->id]) as $row) {
            $count = (int)$row['number'];
            $alerts[] = new Alert(
                'wisim.arrivals:' . $row['bank_id'],
                (int)$row['since'] < $this->node->clock->now() - 3 * self::DAY ? 'danger' : 'warning',
                $this->wisim->name($row['bank_id']) . ': ' . ($count === 1 ? 'Ein Zahlungseingang wartet' : "{$count} Zahlungseingänge warten"),
                ($count === 1 ? 'Er wurde' : 'Sie wurden') . ' nicht von selbst gebucht. Die Bank schreibt das Geld gut oder weist es zurück.',
                'bank/banken/' . $row['bank_id'],
                'Zur Bank',
                (int)$row['since'],
                [[$row['bank_id'], 'bank.manage']],
                notify: false
            );
        }

        return $alerts;
    }

    /** @param array<string, true> $known @return list<Alert> */
    private function imports(State $state, array $known): array
    {
        $notes = [];
        foreach ($this->wisim->nation()->data($state)['sectors'] ?? [] as $code => $sector) {
            // Der Hinweis bleibt stehen, wenn eine Branche später nicht mehr einführt.
            if ($sector['mode'] === 'import' && ($sector['note'] ?? '') !== '' && !isset($known[$code])) {
                $notes[(string)$sector['note']][] = Sectors::ALL[$code]['good'] ?? (string)$code;
            }
        }
        $alerts = [];
        foreach ($notes as $note => $goods) {
            $rate = \str_contains((string)$note, 'urs');
            $alerts[] = new Alert(
                // Ohne Hinweistext in der Kennung gälte ein zweiter Grund nicht als neu.
                'wisim.import:' . \substr(\hash('sha256', (string)$note), 0, 32),
                'warning',
                'Die Einfuhr stockt: ' . \implode(', ', \array_slice($goods, 0, 3)) . (\count($goods) > 3 ? ' und ' . (\count($goods) - 3) . ' weitere' : ''),
                (string)$note,
                $rate ? 'bank/waehrung' : 'wirtschaft/markt',
                $rate ? 'Kurse ansehen' : 'Zum Markt',
                null,
                [[$state->entityId(), 'wisim.produce']]
            );
        }

        return $alerts;
    }
}
