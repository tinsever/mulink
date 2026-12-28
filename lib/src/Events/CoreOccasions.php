<?php

declare(strict_types=1);

namespace MuLink\Events;

use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Storage\Portions;
use MuLink\Support\Codec;
use MuLink\Ui\Button;
use MuLink\Ui\Context;

/** Anlässe, die der Kern selbst kennt: Ernennungen und Verträge. */
final class CoreOccasions
{
    /** Bekanntmachungen über einen Vorgang nennen nur ihn. Größere Daten gehören zu etwas anderem. */
    private const MAX_DATA = 20000;

    public const TREATY = 'diplomacy.treaty';

    /** Die Uhren zweier Staaten gehen nie genau gleich */
    private const SKEW = 300;

    public function __construct(private readonly Node $node)
    {
    }

    /** @return list<Occasion> */
    public function all(): array
    {
        return [
            new Occasion(
                'offices',
                'Ernennungen',
                'Jemand übernimmt ein Amt bei einer Behörde oder beim Staat. Wer nicht im Adressbuch steht, wird nicht genannt.',
                $this->offices(...),
                'state.office',
                static fn (Context $c, string $ref): Button => new Button('Zur Behörde', 'adressbuch/' . \explode(' ', $ref)[1]),
                fn (State $state, string $ref): bool => $this->appointments($state, 0, \explode(' ', $ref)[0]) !== []
            ),
            new Occasion(
                'treaties',
                'Verträge',
                'Ein Vertrag tritt in Kraft oder endet. Gemeldet wird er nur, wenn ihn eine andere Vertragspartei schon öffentlich bekannt gegeben hat.',
                $this->treaties(...),
                self::TREATY,
                fn (Context $c, string $ref): ?Button => $this->caseLink($c, \explode(':', $ref)[0]),
                function (State $state, string $ref): bool {
                    [$caseId, $status] = \explode(':', $ref);
                    $case = $this->node->cases()->find($state, $caseId);

                    return $case !== null && $case->status === $status && $this->evidence($state, $case) !== [] && !$this->isAnnounced($state, $case);
                }
            ),
        ];
    }

    // Ernennungen

    /** @return list<Story> */
    private function offices(State $state, int $since): array
    {
        return \array_map(fn (array $m): Story => new Story($m['id'], (int)$m['since'], [
            ['{holder} übernimmt das Amt „{office}“', '{institution} hat das Amt besetzt. {holder} führt es seit dem {date}.'],
            ['Neue Besetzung: {office}', '{holder} hat das Amt am {date} übernommen. Es gehört zu: {institution}.'],
            ['{institution}: {holder} im Amt', '{holder} hat am {date} eine neue Aufgabe übernommen. Das Amt heißt „{office}“.'],
        ], ['holder' => $m['holder'], 'office' => $m['title'], 'institution' => $m['institution'], 'date' => $this->node->bulletin()->date((int)$m['since'])], "{$m['id']} {$m['principal_id']}", [
            'office' => $m['title'], 'institution' => ['id' => $m['principal_id'], 'name' => $m['institution']], 'holder' => ['id' => $m['holder_id'], 'name' => $m['holder']],
        ]), $this->appointments($state, $since));
    }

    /**
     * Besetzungen, die jeder im Adressbuch nachlesen kann. Wer sein Amt nur verlängert bekommt, tritt es nicht neu an.
     *
     * @return list<array<string, mixed>>
     */
    private function appointments(State $state, int $since, string $id = ''): array
    {
        return $this->node->db->all(
            'SELECT m.id, m.title, m.since, m.holder_id, m.principal_id, h.name AS holder, e.name AS institution FROM {mandate} m JOIN {entity} h ON h.id = m.holder_id JOIN {entity} e ON e.id = m.principal_id'
            . ' WHERE m.state_id = ? AND m.position_id IS NOT NULL AND m.ended_at IS NULL AND m.since >= ?' . ($id === '' ? '' : ' AND m.id = ?')
            . " AND e.kind IN ('institution', 'state') AND e.listed = 1 AND e.status = 'active' AND h.listed = 1 AND h.status = 'active'"
            . ' AND NOT EXISTS (SELECT 1 FROM {mandate} p WHERE p.position_id = m.position_id AND p.holder_id = m.holder_id AND p.id <> m.id AND p.since <= m.since AND p.ended_at >= m.since) ORDER BY m.since, m.id',
            $id === '' ? [$state->id, $since] : [$state->id, $since, $id]
        );
    }

    // Verträge

    /** @return list<Story> */
    private function treaties(State $state, int $since): array
    {
        $stories = [];
        foreach ($this->mentioned($state, $since) as $id) {
            $case = $this->node->cases()->find($state, $id);
            if ($case === null || $case->type() !== 'treaty') {
                continue;
            }
            $evidence = $this->evidence($state, $case);
            if ($evidence === [] || $this->isAnnounced($state, $case)) {
                continue;
            }
            $text = \implode("\n", \array_merge(...\array_map(static fn (array $e): array => [$e['title'], $e['summary'], $e['body']], $evidence)));
            $stories[] = $this->treaty($state, $case, (int)\max(\array_column($evidence, 'at')), $text, \array_map(static fn (array $e): string => $e['source']['id'], $evidence));
        }

        return $stories;
    }

    /**
     * Meldung über einen Vertrag. Sie nennt den Namen und die Parteien nur, soweit sie in `$public` stehen oder selbst gesprochen haben.
     *
     * @param string|null $public was schon öffentlich ist, null: Ein Mensch entscheidet und sieht den Text vorher.
     * @param list<string> $speakers Parteien, die den Vertrag selbst bekannt gegeben haben
     */
    public function treaty(State $state, CaseFile $case, int $at, ?string $public = null, array $speakers = []): Story
    {
        $isPublic = static fn (string $name): bool => $public === null || \mb_stripos($public, $name) !== false;
        $own = \array_column($case->ownParties(), 'name', 'id');
        $partners = [];
        foreach ($case->parties['party'] ?? [] as $party) {
            if (!isset($own[$party['id']]) && (\in_array($party['id'], $speakers, true) || $isPublic($party['name']))) {
                $partners[] = $party['name'];
            }
        }
        $name = (string)$case->value('name', $case->title);
        $isNamed = $isPublic($name);
        $variants = $case->status === 'terminated' ? ($isNamed ? [
            ['Der Vertrag „{name}“ ist beendet', 'Beteiligt waren: {own} und {partners}. Seit dem {date} gilt er nicht mehr.'],
            ['{own} und {partners}: Vertrag endet', '„{name}“ gilt seit dem {date} nicht mehr.'],
        ] : [
            ['{own} und {partners}: Vertrag endet', 'Der Vertrag gilt seit dem {date} nicht mehr.'],
        ]) : ($isNamed ? [
            ['Der Vertrag „{name}“ ist in Kraft', '{own} und {partners} haben ihn geschlossen. Er gilt seit dem {date}.'],
            ['{own} und {partners} schließen einen Vertrag', '„{name}“ ist am {date} in Kraft getreten.'],
            ['Neuer Vertrag: {own} und {partners}', '„{name}“ gilt seit dem {date}. Alle Seiten haben ihn ratifiziert.'],
        ] : [
            ['{own} und {partners} schließen einen Vertrag', 'Er ist am {date} in Kraft getreten.'],
            ['Neuer Vertrag: {own} und {partners}', 'Er gilt seit dem {date}. Alle Seiten haben ihn ratifiziert.'],
        ]);

        return new Story("{$case->id}:{$case->status}", $at, $variants, [
            'own' => \implode(' und ', $own) ?: $state->name, 'partners' => Bulletin::listing($partners), 'name' => $name, 'date' => $this->node->bulletin()->date($this->reached($state, $case)),
        ], "{$case->id}:{$case->status}", ['case' => $case->id, 'status' => $case->status]);
    }

    /** Hat der eigene Staat über diesen Stand schon etwas veröffentlicht? Auch was er zurückgezogen hat, meldet niemand von selbst noch einmal. */
    public function isAnnounced(State $state, CaseFile $case): bool
    {
        foreach ($this->announcements($state, $case, true) as $event) {
            if ($this->isAbout($event, $case)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Öffentliche Bekanntmachungen anderer Vertragsparteien über den jetzigen Stand. Nur sie erlauben eine Meldung ohne Zutun eines
     * Menschen, denn Verhandlungen und Verträge dürfen vertraulich bleiben.
     *
     * @return list<array<string, mixed>>
     */
    private function evidence(State $state, CaseFile $case): array
    {
        if (!\in_array($case->status, ['in_force', 'terminated'], true)) {
            return [];
        }
        $parties = \array_column($case->parties['party'] ?? [], 'id');

        return \array_values(\array_filter(
            $this->announcements($state, $case, false),
            fn (array $e): bool => \in_array($e['source']['id'] ?? '', $parties, true) && $this->isAbout($e, $case)
        ));
    }

    /** Von einem Ende muss die Bekanntmachung ausdrücklich sprechen. @param array<string, mixed> $event */
    private function isAbout(array $event, CaseFile $case): bool
    {
        return ($event['data']['case'] ?? null) === $case->id && ($event['data']['status'] ?? 'in_force') === $case->status;
    }

    /** Seit wann der Vorgang diesen Stand hat. */
    private function reached(State $state, CaseFile $case): int
    {
        return (int)$this->node->db->value('SELECT MIN(at) FROM {case_entry} WHERE state_id = ? AND case_id = ? AND status = ?', [$state->id, $case->id, $case->status]);
    }

    /** Vorgänge, die andere Staaten in ihren öffentlichen Bekanntmachungen nennen. @return list<string> */
    private function mentioned(State $state, int $since): array
    {
        $index = $this->node->db->all(
            "SELECT id, LENGTH(data) AS size FROM {event} WHERE state_id = ? AND topic IN ('" . self::TREATY . "', 'news.announcement') AND at >= ? AND own = 0 AND visibility = 'public' AND withdrawn_at IS NULL"
            . ' AND LENGTH(data) < ' . self::MAX_DATA . " AND data LIKE '%\"case\":\"%' ORDER BY at DESC, id DESC LIMIT 2000",
            [$state->id, $since]
        );
        $found = [];
        foreach (Portions::read($this->node->db, 'event', $index) as $row) {
            $id = Codec::stored($row['data'])['case'] ?? null;
            if (Codec::isUuid($id)) {
                $found[$id] = $id;
            }
        }

        return \array_values($found);
    }

    /**
     * Ereignisse über einen Vorgang, seit er seinen jetzigen Stand hat: alle eigenen oder die öffentlichen der anderen,
     * die noch gelten. Lange Texte und Daten schreibt ein anderer Staat. Mehr als den Anfang braucht hier niemand.
     *
     * @return list<array<string, mixed>>
     */
    private function announcements(State $state, CaseFile $case, bool $own): array
    {
        $rows = $this->node->db->all(
            "SELECT title, summary, SUBSTR(body, 1, 5000) AS body, source, data, at FROM {event} WHERE state_id = ? AND topic IN ('" . self::TREATY . "', 'news.announcement') AND at >= ? AND "
            . ($own ? 'own = 1' : "own = 0 AND visibility = 'public' AND withdrawn_at IS NULL") . ' AND LENGTH(data) < ' . self::MAX_DATA . ' AND data LIKE ? ORDER BY at, id LIMIT 200',
            [$state->id, $this->reached($state, $case) - self::SKEW, '%"case":"' . $case->id . '"%']
        );

        $rows = \array_map(static fn (array $row): array => ['source' => Codec::stored($row['source']), 'data' => Codec::stored($row['data'])] + $row, $rows);

        return \array_values(\array_filter($rows, static fn (array $row): bool => Issuer::isAuthority($row['source'])));
    }

    /** Verweis auf einen Vorgang für alle, die ihn lesen dürfen. */
    public function caseLink(Context $c, mixed $id): ?Button
    {
        if (!Codec::isUuid($id) || $c->session->accountId() === null) {
            return null;
        }
        $case = $this->node->cases()->find($c->state, $id);

        return $case !== null && ($c->isGameMaster() || ($c->figure() !== null && $this->node->cases()->visibleTo($c->actor(), $case))) ? new Button('Zum Vorgang', 'vorgaenge/' . $case->id) : null;
    }
}
