<?php

declare(strict_types=1);

namespace MuLink\Services;

use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Identity\Authority;
use MuLink\Node;

/** Punkte des Lageberichts, die der Kern selbst kennt: Vorgänge, Ämter, Partner und der Zustand des Servers. */
final class CoreAlerts
{
    private const DAY = 86400;

    /** Nach so vielen Tagen ohne Bearbeitung ist ein Vorgang liegen geblieben */
    private const LATE = 5;

    private const VERY_LATE = 14;

    /** So viele Sekunden haben Regeln und Hintergrundlauf Zeit, bevor ein Vorgang ohne Zuständigen auffällt */
    private const GRACE = 900;

    /** Wer für diese Arten von Teilnehmern handelt, hat dort ein Amt */
    private const KINDS = ['institution', 'state', 'bank'];

    /** Ein befristetes Amt meldet sich so viele Tage vor seinem Ende und so lange danach */
    private const ENDING = 7;

    private const ENDED = 30;

    /** Mehr offene Vorgänge sieht der Bericht nicht durch, die ältesten gehen vor */
    private const CASES = 1000;

    /** Stände, die mit Absicht andauern: ausgesetzte Beziehungen, eine Order, die auf ihren Kurs wartet */
    private const RESTING = ['diplomacy.relations:suspended', 'securities.order:working'];

    public function __construct(private readonly Node $node)
    {
    }

    /** @return list<Alert> */
    public function all(State $state): array
    {
        return $this->node->authority()->reading(function () use ($state): array {
            [$alerts, $vacant] = $this->cases($state);

            return [...$alerts, ...$this->terms($state, $vacant), ...$this->partners($state), ...$this->drafts($state), ...$this->system($state)];
        });
    }

    /**
     * Vorgänge, die auf eine Behörde, eine Bank oder den Staat warten. Der Text nennt nur Anzahl und Art, denn den Titel darf
     * nicht jeder lesen, der Ämter besetzt.
     *
     * @return array{list<Alert>, list<string>} Punkte und die unbesetzten Ämter, die sie schon nennen
     */
    private function cases(State $state): array
    {
        $now = $this->node->clock->now();
        $rows = $this->node->db->all(
            'SELECT c.id, (SELECT h.party_id FROM {case_entry} h WHERE h.state_id = c.state_id AND h.case_id = c.id AND h.seq = c.head_seq) AS last_party FROM {case} c'
            . ' WHERE c.state_id = ? AND c.final = 0 AND c.frozen IS NULL AND EXISTS (SELECT 1 FROM {case_party} p JOIN {entity} e ON e.id = p.entity_id'
            . " WHERE p.state_id = c.state_id AND p.case_id = c.id AND e.state_id = c.state_id AND e.kind IN ('" . \implode("', '", self::KINDS) . "')) ORDER BY c.updated_at, c.id LIMIT " . self::CASES,
            [$state->id]
        );
        $holders = $unstaffed = $late = [];
        foreach ($this->load($state, $rows) as $lastParty => $case) {
            foreach ($case->ownParties() as $party) {
                $scopes = $this->expected($case, $party, $lastParty);
                if ($scopes === [] || !$this->node->entities()->isKind($party['id'], self::KINDS)) {
                    continue;
                }
                // Was ein Portal bearbeitet, braucht hier niemanden im Amt. Liegen bleiben kann es trotzdem.
                $staffed = $this->node->areas()->handler($state, $case, $party['id']) !== null || $this->isEntrusted($state, $case, $party);
                foreach ($scopes as $scope) {
                    $staffed = $staffed || ($holders["{$party['id']} {$scope}"] ??= $this->node->authority()->holdersOf($party['id'], $scope)) !== [];
                }
                if (!$staffed) {
                    if ($case->updatedAt > $now - self::GRACE) {
                        continue;
                    }
                    $unstaffed[$party['id']] ??= ['since' => $case->updatedAt, 'count' => 0, 'scopes' => []];
                    $unstaffed[$party['id']]['count']++;
                    $unstaffed[$party['id']]['scopes'] += \array_fill_keys($scopes, true);
                } elseif ($case->updatedAt <= $now - self::LATE * self::DAY) {
                    // Die Zeilen kommen nach Alter, der erste Vorgang ist also der älteste.
                    $late["{$party['id']} {$case->type()}"] ??= ['case' => $case, 'party' => $party['id'], 'count' => 0, 'scopes' => []];
                    $late["{$party['id']} {$case->type()}"]['count']++;
                    $late["{$party['id']} {$case->type()}"]['scopes'] += \array_fill_keys($scopes, true);
                }
            }
        }
        $alerts = $vacant = [];
        foreach ($unstaffed as $id => ['since' => $since, 'count' => $count, 'scopes' => $scopes]) {
            $positions = $this->vacancies($id, \array_keys($scopes));
            \array_push($vacant, ...\array_keys($positions));
            $alerts[] = $this->unstaffed($state, $id, $since, $count, \array_keys($scopes), \array_values($positions));
        }
        foreach ($late as ['case' => $case, 'party' => $id, 'count' => $count, 'scopes' => $scopes]) {
            $days = \intdiv($now - $case->updatedAt, self::DAY);
            $alerts[] = new Alert(
                self::id('case.late', $id, $case->type()),
                $days >= self::VERY_LATE ? 'danger' : 'warning',
                $this->node->entities()->name($id) . ': ' . ($count === 1 ? 'Ein Vorgang bleibt' : "{$count} Vorgänge bleiben") . ' liegen',
                ($count === 1 ? 'Er wartet' : 'Der älteste wartet') . " seit {$days} Tagen auf Bearbeitung. Art: {$case->definition->title()}.",
                'vorgaenge/' . $case->id,
                $count === 1 ? 'Vorgang öffnen' : 'Ältesten Vorgang öffnen',
                $case->updatedAt,
                \array_map(static fn (string $scope): array => [$id, $scope], \array_keys($scopes))
            );
        }

        return [$alerts, $vacant];
    }

    /** @param list<array{id: string, last_party: ?string}> $rows @return \Generator<string, CaseFile> Beteiligter des letzten Schritts → Vorgang */
    private function load(State $state, array $rows): \Generator
    {
        foreach (\array_chunk($rows, 100) as $part) {
            $cases = [];
            foreach ($this->node->cases()->list($state, ['ids' => \array_column($part, 'id')], 100) as $case) {
                $cases[$case->id] = $case;
            }
            foreach ($part as $row) {
                if (isset($cases[$row['id']])) {
                    yield (string)$row['last_party'] => $cases[$row['id']];
                }
            }
        }
    }

    /** Wartet der Vorgang hier auf eine eigene Anwendung? @param array{role: string, id: string, name: string} $party */
    private function isEntrusted(State $state, CaseFile $case, array $party): bool
    {
        foreach (\array_keys($case->actionsFor($party['role'], $party['id'])) as $name) {
            if ($this->node->cases()->entrustedTo($state, $case->definition, $name, $party['role'], $party['id'], $case->parties) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Befugnisse der Schritte, auf die ein Vorgang bei diesem Beteiligten wartet. Leer, wenn gerade ein anderer am Zug ist.
     *
     * @param array{role: string, id: string, name: string} $party
     * @return list<string>
     */
    private function expected(CaseFile $case, array $party, string $lastParty): array
    {
        if ($case->tone() === 'success' || \in_array($case->type() . ':' . $case->status, self::RESTING, true)) {
            return [];
        }
        $scopes = [];
        foreach ($case->actionsFor($party['role'], $party['id']) as $name => $action) {
            // Nur der vorgesehene nächste Schritt zählt, keine Nachfrage, Anmerkung oder Ablehnung.
            if (($action['style'] ?? '') === 'primary' && !($action['concurrent'] ?? false)) {
                $scopes[] = $case->definition->scope($name);
            }
        }
        if ($scopes === [] || $lastParty !== $party['id']) {
            return $scopes;
        }
        // Wer zuletzt selbst gehandelt hat, etwa mit einer Rückfrage oder einem Angebot, wartet auf die anderen.
        foreach ($case->definition->actions() as $action) {
            if (
                \in_array($case->status, (array)($action['from'] ?? []), true) && ($action['style'] ?? '') !== 'danger' && !($action['concurrent'] ?? false)
                && ($action['internal'] ?? false) !== true && !\in_array($party['role'], (array)($action['by'] ?? []), true)
            ) {
                return [];
            }
        }

        return $scopes;
    }

    /** Unbesetzte Ämter mit einer dieser Befugnisse. @param list<string> $scopes @return array<string, string> Kennung → Bezeichnung */
    private function vacancies(string $entityId, array $scopes): array
    {
        $found = [];
        foreach ($this->node->authority()->positions($entityId) as $position) {
            if ($position['holders'] === [] && \array_filter($scopes, static fn (string $s): bool => Authority::covers($position['scopes'], $s)) !== []) {
                $found[(string)$position['id']] = "„{$position['title']}“";
            }
        }

        return $found;
    }

    /**
     * @param list<string> $scopes
     * @param list<string> $titles unbesetzte Ämter, die zuständig wären
     */
    private function unstaffed(State $state, string $id, int $since, int $count, array $scopes, array $titles): Alert
    {
        $known = $this->node->authority()->scopes($state);
        $closed = $this->node->entities()->findLocal($id)?->status !== 'active';
        $entity = $this->node->entities()->name($id);

        return new Alert(
            self::id('office.vacant', $id),
            'danger',
            "{$entity}: niemand ist zuständig",
            ($count === 1 ? 'Ein Vorgang wartet. ' : "{$count} Vorgänge warten. ") . match (true) {
                $closed => 'Die Stelle ist geschlossen.',
                \count($titles) === 1 => "Das Amt {$titles[0]} ist nicht besetzt.",
                $titles !== [] => 'Diese Ämter sind nicht besetzt: ' . \implode(', ', $titles) . '.',
                default => 'Kein besetztes Amt hat die Befugnis „' . ($known[$scopes[0]] ?? $scopes[0]) . '“.',
            },
            'behoerden/' . $id,
            $closed ? 'Ansehen' : 'Amt besetzen',
            $since,
            self::managers($state, $id)
        );
    }

    /**
     * Befristete Ämter kurz vor und nach ihrem Ende, solange niemand nachgefolgt ist.
     *
     * @param list<string> $vacant Ämter, die der Bericht schon als unbesetzt nennt
     * @return list<Alert>
     */
    private function terms(State $state, array $vacant): array
    {
        $now = $this->node->clock->now();
        $rows = $this->node->db->all(
            'SELECT m.position_id, m.until, p.title, p.institution_id, e.name, h.name AS holder FROM {mandate} m JOIN {position} p ON p.id = m.position_id JOIN {entity} e ON e.id = p.institution_id JOIN {entity} h ON h.id = m.holder_id'
            . " WHERE m.state_id = ? AND m.ended_at IS NULL AND m.until >= ? AND m.until <= ? AND p.closed_at IS NULL AND e.status = 'active'"
            . ' AND NOT EXISTS (SELECT 1 FROM {mandate} n WHERE n.position_id = m.position_id AND n.ended_at IS NULL AND (n.until IS NULL OR n.until > m.until)) ORDER BY m.until, m.id',
            [$state->id, $now - self::ENDED * self::DAY, $now + self::ENDING * self::DAY]
        );
        $alerts = [];
        foreach ($rows as $row) {
            if (\in_array($row['position_id'], $vacant, true)) {
                continue;
            }
            $until = (int)$row['until'];
            $over = $until < $now;
            // Der letzte Tag zählt nach Weltzeit, wie ihn das Formular gespeichert hat.
            $date = \gmdate('d.m.Y', $until);
            $alerts[] = new Alert(
                self::id($over ? 'office.ended' : 'office.ending', $row['position_id'], $row['until']),
                $over ? 'warning' : 'info',
                $over ? "{$row['name']}: „{$row['title']}“ ist nicht mehr besetzt" : "{$row['name']}: Das Amt „{$row['title']}“ läuft aus",
                $over ? "Die Amtszeit von {$row['holder']} endete am {$date}." : "Die Amtszeit von {$row['holder']} endet am {$date}. Danach ist das Amt unbesetzt.",
                'behoerden/' . $row['institution_id'],
                'Amt besetzen',
                $over ? $until : $until - self::ENDING * self::DAY,
                self::managers($state, $row['institution_id'])
            );
        }

        return $alerts;
    }

    /** Partner, die seit über einem Tag nicht antworten. „Zustand“ zeigt davon bisher nur die liegen gebliebenen Nachrichten. @return list<Alert> */
    private function partners(State $state): array
    {
        $now = $this->node->clock->now();
        $alerts = [];
        foreach ($this->node->peers()->connected($state) as $peer) {
            $last = (int)($peer['last_contact_at'] ?? $peer['connected_at'] ?? $peer['updated_at']);
            if ((int)$peer['failures'] === 0 || $last > $now - self::DAY) {
                continue;
            }
            $days = \intdiv($now - $last, self::DAY);
            $alerts[] = new Alert(
                self::id('peer.silent', $peer['peer_id']),
                $days >= 7 ? 'danger' : 'warning',
                "{$peer['name']} ist nicht erreichbar",
                'Der letzte Kontakt liegt ' . ($days === 1 ? 'einen Tag' : "{$days} Tage") . ' zurück. Nachrichten warten und gehen später von selbst hinaus.',
                'verwaltung/partner/' . $peer['peer_id'],
                'Verbindung ansehen',
                $last,
                technical: true
            );
        }

        return $alerts;
    }

    /** Entwürfe für Nachrichten, die schon einen Tag warten. @return list<Alert> */
    private function drafts(State $state): array
    {
        if ($this->node->areas()->isOff($state, 'news')) {
            return [];
        }
        $alerts = [];
        foreach ($this->node->db->all("SELECT source, COUNT(*) AS number, MIN(created_at) AS since FROM {story} WHERE state_id = ? AND status = 'draft' GROUP BY source", [$state->id]) as $row) {
            if ((int)$row['since'] > $this->node->clock->now() - self::DAY) {
                continue;
            }
            $count = (int)$row['number'];
            $title = $count === 1 ? 'Ein Entwurf für die Nachrichten wartet' : "{$count} Entwürfe für die Nachrichten warten";
            $alerts[] = new Alert(
                $row['source'] === null ? 'news.drafts' : self::id('news.drafts', $row['source']),
                'info',
                $row['source'] === null ? $title : $this->node->entities()->name($row['source']) . ": {$title}",
                ($count === 1 ? 'Er ist von selbst entstanden.' : 'Sie sind von selbst entstanden.') . ' Du entscheidest, ob daraus eine Nachricht wird.',
                'nachrichten/entwuerfe',
                $count === 1 ? 'Entwurf ansehen' : 'Entwürfe ansehen',
                (int)$row['since'],
                [[$row['source'] ?? $state->entityId(), 'events.publish']]
            );
        }

        return $alerts;
    }

    /**
     * Was „Zustand“ ausführlich zeigt, steht hier nur als ein Punkt. Mitteilungen dazu verschickt der Kern schon einzeln,
     * und ein stehender Hintergrundlauf könnte ohnehin keine verschicken.
     *
     * @return list<Alert>
     */
    private function system(State $state): array
    {
        $text = [];
        $run = $this->node->ui()->background();
        if ($run['tone'] === 'danger') {
            $text[] = $run['title'] . '.';
        }
        $frozen = $this->node->cases()->count($state, ['frozen' => true]);
        if ($frozen > 0) {
            $text[] = $frozen === 1 ? 'Ein Vorgang ist angehalten.' : "{$frozen} Vorgänge sind angehalten.";
        }
        $warnings = \count(\array_filter($this->node->peers()->list($state), static fn (array $p): bool => $p['alert'] !== null));
        if ($warnings > 0) {
            $text[] = $warnings === 1 ? 'Zu einem Partner liegt eine Warnung vor.' : "Zu {$warnings} Partnern liegen Warnungen vor.";
        }

        return $text === [] ? [] : [new Alert(
            'system',
            'danger',
            'Der Zustand des Servers braucht deinen Blick',
            \implode(' ', $text),
            'verwaltung',
            'Zustand ansehen',
            $run['tone'] === 'danger' && $run['at'] > 0 ? $run['at'] : null,
            technical: true,
            notify: false
        )];
    }

    /** @return list<array{string, string}> */
    private static function managers(State $state, string $entityId): array
    {
        return [[$entityId, 'office.manage'], [$state->entityId(), 'office.manage']];
    }

    /** Kennungen haben höchstens 100 Zeichen, die Teile zusammen manchmal mehr. */
    private static function id(string $kind, string|int ...$parts): string
    {
        $id = $kind . ':' . \implode(':', $parts);

        return \strlen($id) <= 100 ? $id : $kind . ':' . \hash('sha256', $id);
    }
}
