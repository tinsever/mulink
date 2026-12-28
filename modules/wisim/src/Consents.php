<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Was eine Geschäftsführung nur mit den Eigentümern entscheidet: neue Anteile, Auflösung und die Weitergabe von
 * Beteiligungen. Wem die Mehrheit gehört, der entscheidet sofort. Sonst liegt ein Vorschlag bei den Eigentümern, bis
 * mehr als die Hälfte der Anteile zustimmt. Gehört eine Firma einer anderen, zählt, wer dort die Mehrheit hat.
 */
final class Consents
{
    public const STATUS = ['open' => ['Wartet auf die Eigentümer', 'info'], 'done' => ['Zugestimmt', 'success'], 'refused' => ['Abgelehnt', 'neutral'], 'withdrawn' => ['Zurückgezogen', 'neutral']];

    private const MOST = 20;

    /** @var array<string, array{callable, callable}> Art → Beschreibung und Ausführung */
    private array $kinds = [];

    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    /**
     * Meldet eine Art von Entscheidung an, auch für andere Module.
     *
     * @param callable(State, array<string, mixed>): string $describe ein Satz ohne Punkt
     * @param callable(State, array<string, mixed>): void $execute bekommt die Zeile des Vorschlags mit `data` und `actor`, scheitert mit `UserError`
     */
    public function on(string $kind, callable $describe, callable $execute): void
    {
        $this->kinds[$kind] = [$describe, $execute];
    }

    // Wer entscheidet

    /**
     * Stimmen einer Person: ihre Figur und die Behörden oder Vereine, für die sie mit `wisim.company` spricht. Für eine Firma
     * aus dem Register spricht hier nur, wem sie mehrheitlich gehört.
     *
     * @return list<string>
     */
    public function voices(State $state, Actor $actor): array
    {
        $companies = $this->companies($state);

        return \array_values(\array_filter(
            \array_map(static fn (\MuLink\Identity\Entity $e): string => $e->id, $this->node->authority()->principals($actor, 'wisim.company')),
            fn (string $id): bool => $id === $actor->entity?->id || (!isset($companies[$id]) && !$this->wisim->companies()->isCustodian($state, $id))
        ));
    }

    /** Unternehmen aus dem Register, die es noch gibt. @return array<string, int> nach Kennung */
    private function companies(State $state): array
    {
        return $this->wisim->once('companies:' . $state->id, fn (): array => \array_flip(\array_column($this->node->db->all('SELECT entity_id FROM {wisim_company} WHERE state_id = ? AND dissolved_at IS NULL', [$state->id]), 'entity_id')));
    }

    /** Gehört die Mehrheit einer Firma dieser Person? */
    public function controls(State $state, ?Actor $actor, string $companyId): bool
    {
        return $actor?->entity !== null && $this->hasMajority($state, $companyId, $this->voices($state, $actor));
    }

    /** @param list<string> $yes @param list<string> $seen Firmen, die sich gegenseitig gehören, zählen nicht doppelt */
    private function hasMajority(State $state, string $companyId, array $yes, array $seen = []): bool
    {
        $seen[] = $companyId;
        $companies = $this->companies($state);
        $total = $agreed = 0;
        foreach ($this->wisim->companies()->beneficiaries($state, $companyId) as $owner) {
            $id = $owner['owner_id'];
            if (\in_array($id, $seen, true)) {
                continue;
            }
            $total += $owner['shares'];
            if (\in_array($id, $yes, true) || (isset($companies[$id]) && $this->hasMajority($state, $id, $yes, $seen))) {
                $agreed += $owner['shares'];
            }
        }

        return $agreed * 2 > $total;
    }

    /** Alle, die am Ende hinter einer Firma stehen. Firmen dazwischen sind durch ihre Eigentümer ersetzt. @param list<string> $seen @return list<string> */
    public function voters(State $state, string $companyId, array $seen = []): array
    {
        $seen[] = $companyId;
        $companies = $this->companies($state);
        $voters = [];
        foreach ($this->wisim->companies()->beneficiaries($state, $companyId) as $owner) {
            $id = $owner['owner_id'];
            if (!\in_array($id, $seen, true)) {
                \array_push($voters, ...(isset($companies[$id]) ? $this->voters($state, $id, $seen) : [$id]));
            }
        }

        return \array_values(\array_unique($voters));
    }

    // Vorschläge

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function row(array $row): array
    {
        return ['data' => Codec::stored($row['data']), 'votes' => Codec::stored($row['votes'])] + $row;
    }

    /** @return list<array<string, mixed>> älteste zuerst, mit `text` */
    public function open(State $state, string $companyId): array
    {
        $rows = \array_map(self::row(...), $this->node->db->all("SELECT * FROM {wisim_consent} WHERE state_id = ? AND company_id = ? AND status = 'open' ORDER BY created_at, id", [$state->id, $companyId]));

        return \array_map(fn (array $row): array => ['text' => isset($this->kinds[$row['kind']]) ? $this->kinds[$row['kind']][0]($state, $row['data']) : $row['kind']] + $row, $rows);
    }

    /**
     * Legt den Eigentümern etwas vor.
     *
     * @param string $id eindeutige Kennung, Wiederholungen ändern nichts
     * @param array<string, mixed> $data
     */
    public function propose(State $state, Actor $actor, string $id, string $companyId, string $kind, array $data): void
    {
        $text = $this->kinds[$kind][0]($state, $data);
        $name = $this->node->entities()->name($companyId);
        $this->node->db->transaction(function () use ($state, $actor, $id, $companyId, $kind, $data, $text, $name): void {
            $this->node->db->lock('wisim:consent:' . $companyId);
            if (\count($this->open($state, $companyId)) >= self::MOST) {
                throw new UserError('Bei den Eigentümern liegen schon ' . self::MOST . ' Vorschläge. Warte ihre Antwort ab oder zieh einen zurück.');
            }
            $voters = $this->voters($state, $companyId);
            // Wer vorschlägt und selbst Anteile hat, ist dafür.
            $votes = \array_fill_keys(\array_intersect($voters, $this->voices($state, $actor)), true);
            if (!$this->node->db->insertIfMissing('wisim_consent', [
                'state_id' => $state->id, 'id' => $id, 'company_id' => $companyId, 'kind' => $kind, 'data' => $data, 'votes' => $votes, 'actor_id' => (string)$actor->entity?->id, 'actor' => \mb_substr($actor->label, 0, 200), 'status' => 'open',
                'created_at' => $this->node->clock->now(), 'closed_at' => null,
            ])) {
                return;
            }
            $this->tellOwners($voters, $companyId, "{$name}: Deine Zustimmung ist gefragt", "{$actor->label} schlägt vor: {$text}. Das geht nur mit der Mehrheit der Anteile.", $actor->entity?->id);
            // Eigentümer aus anderen Staaten können hier nicht abstimmen. Reichen die übrigen nicht, entscheidet die Spielleitung.
            if (!$this->hasMajority($state, $companyId, \array_values(\array_filter($voters, static fn (string $v): bool => \MuLink\Identity\Entity::stateOf($v) === $state->id)))) {
                $this->node->notifications()->operators($state->id, "{$name}: Vorschlag an die Eigentümer", "{$actor->label} schlägt vor: {$text}. Die Mehrheit gehört Teilnehmern anderer Staaten. Entscheide du für sie.", 'wirtschaft/unternehmen/' . $companyId);
            }
        });
    }

    /** @param list<string> $owners */
    private function tellOwners(array $owners, string $companyId, string $title, string $text, ?string $except = null): void
    {
        foreach ($owners as $owner) {
            if ($owner !== $except) {
                $this->wisim->tell($owner, 'wisim.company', $title, $text, 'wirtschaft/unternehmen/' . $companyId);
            }
        }
    }

    /** Sagt den Eigentümern, was ohne sie entschieden wurde. */
    public function inform(State $state, string $companyId, string $kind, array $data, string $actor, ?string $actorId): void
    {
        $this->tellOwners($this->voters($state, $companyId), $companyId, $this->node->entities()->name($companyId) . ': Entscheidung zu deiner Firma', "{$actor} hat entschieden: {$this->kinds[$kind][0]($state, $data)}.", $actorId);
    }

    /**
     * Stimmt ab. Mit der Mehrheit wird der Vorschlag gleich ausgeführt, ohne Aussicht darauf ist er abgelehnt.
     *
     * @param bool $all die Spielleitung entscheidet für alle
     * @return string neuer Stand
     */
    public function vote(State $state, Actor $actor, string $companyId, string $id, bool $agree, bool $all = false): string
    {
        $status = $this->node->db->transaction(function () use ($state, $actor, $companyId, $id, $agree, $all): string {
            $this->node->db->lock('wisim:consent:' . $companyId);
            $row = $this->pending($state, $companyId, $id);
            $voters = $this->voters($state, $companyId);
            $mine = $all ? $voters : \array_values(\array_intersect($voters, $this->voices($state, $actor)));
            if ($mine === []) {
                throw UserError::denied('Darüber stimmen nur die Eigentümer ab.');
            }
            $votes = \array_fill_keys($mine, $agree) + $row['votes'];
            $no = \array_keys(\array_filter($votes, static fn (bool $v): bool => !$v));
            $status = match (true) {
                $this->hasMajority($state, $companyId, \array_map(\strval(...), \array_keys(\array_filter($votes)))) => 'done',
                !$this->hasMajority($state, $companyId, \array_values(\array_diff($voters, $no))) => 'refused',
                default => 'open',
            };
            $this->node->db->update('wisim_consent', ['votes' => $votes, 'status' => $status, 'closed_at' => $status === 'open' ? null : $this->node->clock->now()], ['state_id' => $state->id, 'id' => $id]);
            if ($status === 'done') {
                try {
                    $this->kinds[$row['kind']][1]($state, $row);
                } catch (ProtocolError $e) {
                    throw new UserError($e->getMessage());
                }
            }
            if ($status !== 'open') {
                $text = $this->kinds[$row['kind']][0]($state, $row['data']);
                $this->tellOwners(\array_values(\array_unique([...$voters, ...($row['actor_id'] === '' ? [] : [$row['actor_id']])])), $companyId, $this->node->entities()->name($companyId) . ($status === 'done' ? ': Vorschlag angenommen' : ': Vorschlag abgelehnt'), $text . '.', $actor->entity?->id);
            }

            return $status;
        });
        $this->node->flush();

        return $status;
    }

    public function withdraw(State $state, string $companyId, string $id): void
    {
        $this->pending($state, $companyId, $id);
        $this->node->db->update('wisim_consent', ['status' => 'withdrawn', 'closed_at' => $this->node->clock->now()], ['state_id' => $state->id, 'id' => $id, 'status' => 'open']);
    }

    /** @return array<string, mixed> */
    private function pending(State $state, string $companyId, string $id): array
    {
        $row = $this->node->db->one("SELECT * FROM {wisim_consent} WHERE state_id = ? AND company_id = ? AND id = ? AND status = 'open'", [$state->id, $companyId, $id]);

        return $row === null ? throw new UserError('Dieser Vorschlag ist schon entschieden.') : self::row($row);
    }
}
