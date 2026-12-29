<?php

declare(strict_types=1);

namespace MuLink\Identity;

use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\Readable;
use MuLink\Support\UserError;

/**
 * Ämter und Vollmachten. Eine Figur handelt für sich selbst oder für einen Teilnehmer, der ihr ein Amt oder eine
 * Vollmacht gegeben hat. Endet beides, enden die Befugnisse sofort.
 *
 * Eine Behörde mit `actsForState` handelt auch für ihren Staat: Die Befugnisse ihrer Ämter gelten dann ebenso für den
 * Staat als Teilnehmer. Vollmachten der Behörde und alles aus `OWN` gehen dabei nicht über.
 */
final class Authority
{
    /** Allgemeine Befugnisse. Vorgangsarten und Module bringen weitere mit. */
    public const SCOPES = [
        '*' => 'Alle Befugnisse',
        'mail.send' => 'Amtliche Post schreiben und lesen',
        'events.publish' => 'Bekanntmachungen veröffentlichen',
        'office.manage' => 'Ämter besetzen und Vollmachten erteilen, soweit die eigenen Befugnisse reichen',
        'register.read' => 'Interne Register lesen',
        'register.manage' => 'Register führen',
        'credential.issue' => 'Nachweise ausstellen und widerrufen',
        'diplomacy.recognize' => 'Staaten anerkennen',
        'service.manage' => 'Leistungen anbieten',
        'app.manage' => 'Anwendungen anschließen',
    ];

    /** Vorlagen für Ämter im Format von `Module::offices()`. Module bringen weitere mit. area: Ohne diesen Bereich entfällt die Vorlage. */
    private const OFFICES = [
        'leitung' => ['title' => 'Leitung', 'text' => 'Darf hier alles, auch Ämter besetzen und Vollmachten erteilen.', 'scopes' => ['*']],
        'visastelle' => [
            'title' => 'Visastelle', 'area' => 'visa', 'text' => 'Prüft Anträge auf ein Visum, fragt nach, erteilt und widerruft.', 'office' => 'Leitung der Visastelle',
            'scopes' => ['visa.application.*', 'mail.send'], 'kinds' => ['institution', 'state'],
        ],
        'buergeramt' => [
            'title' => 'Bürgeramt', 'area' => 'citizens', 'text' => ['citizens' => 'bearbeitet Staatsangehörigkeit, Personalausweise und Reisepässe', 'permits' => 'nimmt allgemeine Anträge an'], 'office' => 'Leitung des Bürgeramts',
            'scopes' => ['citizenship.application.*', 'identity.application.*', 'passport.application.*', 'application.general.*', 'register.manage', 'mail.send'], 'kinds' => ['institution', 'state'],
        ],
        'genehmigungen' => [
            'title' => 'Genehmigungsstelle', 'area' => 'permits', 'text' => 'Entscheidet über Genehmigungen und beantwortet Anfragen.', 'office' => 'Leitung der Genehmigungsstelle',
            'scopes' => ['licence.application.*', 'application.general.*', 'information.request.*', 'mail.send'], 'kinds' => ['institution', 'state'],
        ],
        'aussenministerium' => [
            'title' => 'Außenministerium', 'area' => 'diplomacy', 'text' => 'Schließt Verträge, erkennt Staaten an und entsendet Vertreter.', 'office' => 'Leitung des Außenministeriums',
            'scopes' => ['treaty.*', 'diplomacy.relations.*', 'diplomacy.recognize', 'accreditation.*', 'events.publish', 'mail.send'], 'kinds' => ['institution', 'state'], 'state' => true,
        ],
        'pressestelle' => ['title' => 'Pressestelle', 'area' => 'news', 'text' => ['news' => 'veröffentlicht Bekanntmachungen', 'mail' => 'beantwortet Post'], 'office' => 'Leitung der Pressestelle', 'scopes' => ['events.publish', 'mail.send']],
    ];

    /** Verwaltung des Staates selbst. Sie verlangt immer ein Amt oder eine Vollmacht beim Staat. */
    public const OWN = ['office.manage', 'app.manage'];

    /** @var array<string, mixed>|null Zwischenspeicher, siehe reading() */
    private ?array $memo = null;

    public function __construct(private readonly Node $node)
    {
    }

    /**
     * Liest Ämter und Vollmachten nur einmal, solange `$work` läuft. Nur für reines Lesen, etwa beim Aufbau einer Seite:
     * Eine Liste fragt sonst für jeden Vorgang mehrmals nach denselben Befugnissen. Vor einer Handlung wird immer neu geprüft.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function reading(callable $work): mixed
    {
        $outer = $this->memo;
        $this->memo ??= [];
        try {
            return $work();
        } finally {
            $this->memo = $outer;
        }
    }

    /**
     * Merkt sich ein Ergebnis, solange `reading()` läuft.
     *
     * @template T
     * @param callable(): T $load
     * @return T
     */
    public function once(string $key, callable $load): mixed
    {
        if ($this->memo === null) {
            return $load();
        }
        if (!\array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $load();
        }

        return $this->memo[$key];
    }

    /**
     * Prüft, ob jemand für einen Teilnehmer handeln darf.
     *
     * @return array<string, string> Angaben für das Protokoll: office, mandate
     */
    public function require(Actor $actor, string $principalId, string $scope): array
    {
        return $this->check($actor, $principalId, $scope)
            ?? throw UserError::denied($this->missing($actor, $principalId, $scope));
    }

    /** Erklärt, was für eine Handlung fehlt. */
    public function missing(Actor $actor, string $principalId, string $scope): string
    {
        $name = $this->node->entities()->name($principalId);
        if (($this->node->entities()->findLocal($principalId)->status ?? 'active') === 'retired') {
            return "„{$name}“ ist geschlossen und handelt nicht mehr.";
        }
        $close = $this->onlyInstitution($actor, $principalId, $scope);
        if ($close !== null) {
            return $close;
        }
        $state = $this->node->states()->find(Entity::stateOf($principalId));
        $title = $state === null ? null : ($this->scopes($state)[$scope] ?? null);

        return "Für diese Handlung fehlt ein Amt oder eine Vollmacht bei „{$name}“" . ($title === null ? '.' : " mit der Befugnis „{$title}“.");
    }

    public function may(Actor $actor, string $principalId, string $scope): bool
    {
        return $this->check($actor, $principalId, $scope) !== null;
    }

    /** Wie `may()`, gilt aber auch noch für geschlossene Behörden. Deren Akten bleiben lesbar. */
    public function knows(Actor $actor, string $principalId, string $scope): bool
    {
        return $this->check($actor, $principalId, $scope, true) !== null;
    }

    /** Erklärung, wenn jemand die Befugnis zwar bei einer Behörde hat, sie aber für den Staat braucht. */
    public function onlyInstitution(Actor $actor, string $principalId, string $scope): ?string
    {
        if ($actor->entity === null || !self::isState($principalId) || !self::passes([$scope], $scope) || $this->may($actor, $principalId, $scope)) {
            return null;
        }
        $found = null;
        foreach ($this->mandates($actor->entity->id) as $mandate) {
            if ($mandate['principal_kind'] === 'institution' && $mandate['state_id'] === Entity::stateOf($principalId) && self::covers($mandate['scopes'], $scope)) {
                // Einem Amt hilft das Kästchen bei der Behörde, einer Vollmacht nicht. Der nähere Weg geht vor.
                $found = $found === null || $mandate['position_id'] !== null ? $mandate : $found;
            }
        }
        if ($found === null) {
            return null;
        }

        return "„{$found['title']}“ gilt nur für „{$found['principal_name']}“, nicht für den Staat „{$this->node->entities()->name($principalId)}“. " . ($found['position_id'] === null
            ? 'Nötig ist ein Amt oder eine Vollmacht beim Staat selbst.'
            : 'Wer alle Befugnisse des Staates hat oder zur Spielleitung gehört, kann bei dieser Behörde „Darf für den Staat handeln“ einschalten.');
    }

    /** @return array<string, string>|null */
    private function check(Actor $actor, string $principalId, string $scope, bool $closed = false): ?array
    {
        if ($actor->kind === 'system') {
            return [];
        }
        if ($actor->entity === null || $actor->entity->status !== 'active') {
            return null;
        }
        // Wer mit dem Teilnehmer nichts zu tun hat, darf nichts. Das steht fest, ohne ihn zu laden.
        $mandates = $actor->entity->id === $principalId ? [] : $this->mandates($actor->entity->id, $principalId);
        if ($mandates === [] && $actor->entity->id !== $principalId && !self::isState($principalId)) {
            return null;
        }
        // Eine geschlossene Behörde handelt nicht mehr, auch wenn ihre Ämter noch besetzt sind.
        if (!$closed && $this->once('status:' . $principalId, fn (): string => $this->node->entities()->findLocal($principalId)->status ?? '') !== 'active') {
            return null;
        }
        if ($actor->scopes !== null && !self::covers($actor->scopes, $scope)) {
            return null;
        }
        if ($actor->entity->id === $principalId) {
            return [];
        }
        foreach ($mandates as $mandate) {
            if (self::covers($mandate['scopes'], $scope)) {
                // Was alle dürfen, ist kein Amt. Im Protokoll steht dann nur die Figur.
                return $mandate['id'] === '' ? [] : ['office' => $mandate['title'], 'mandate' => $mandate['id']];
            }
        }
        foreach (self::isState($principalId) ? $this->forState($actor->entity->id, Entity::stateOf($principalId)) : [] as $mandate) {
            if (self::passes($mandate['scopes'], $scope)) {
                // Das Protokoll lässt für das Amt 200 Zeichen zu, die Bezeichnung hat höchstens 120.
                return ['office' => \mb_substr($mandate['title'], 0, 120) . ' (' . \mb_strimwidth($mandate['principal_name'], 0, 77, '…') . ')', 'mandate' => $mandate['id']];
            }
        }

        return null;
    }

    private static function isState(string $entityId): bool
    {
        return $entityId === Entity::stateOf($entityId) . '.state';
    }

    /** Ämter einer Figur bei Behörden, die für den Staat handeln. @return list<array<string, mixed>> */
    private function forState(string $holderId, string $stateId): array
    {
        $now = $this->node->clock->now();

        return $this->once("state:{$holderId}:{$stateId}", fn (): array => \array_map(self::row(...), $this->node->db->all(
            'SELECT m.*, e.name AS principal_name, e.kind AS principal_kind FROM {mandate} m JOIN {entity} e ON e.id = m.principal_id'
            . ' WHERE m.holder_id = ? AND m.position_id IS NOT NULL AND m.ended_at IS NULL AND m.since <= ? AND (m.until IS NULL OR m.until >= ?)'
            . " AND e.state_id = ? AND e.kind = 'institution' AND e.status = 'active' AND e.acts_for_state = 1 ORDER BY e.name, m.title",
            [$holderId, $now, $now, $stateId]
        )));
    }

    /**
     * Geht eine Befugnis von der Behörde auf den Staat über? Ohne `$scope`: Geht überhaupt eine über?
     *
     * @param list<string> $granted
     */
    private static function passes(array $granted, ?string $scope): bool
    {
        foreach (self::OWN as $own) {
            // `*` und `office.*` als Ganzes schließen die Verwaltung des Staates ein.
            if ($scope !== null && self::covers([$scope], $own)) {
                return false;
            }
        }

        return $scope === null
            ? \array_filter($granted, static fn (string $s): bool => $s === '*' || self::passes([$s], $s)) !== []
            : self::covers($granted, $scope);
    }

    /** Hat jemand eine Befugnis aus eigenem Amt oder eigener Vollmacht beim Teilnehmer, nicht nur über eine Behörde? */
    public function holds(Actor $actor, string $principalId, string $scope): bool
    {
        if ($actor->kind === 'system' || $actor->entity === null || $actor->entity->id === $principalId || !$this->may($actor, $principalId, $scope)) {
            return $this->may($actor, $principalId, $scope);
        }
        foreach ($this->mandates($actor->entity->id, $principalId) as $mandate) {
            if (self::covers($mandate['scopes'], $scope)) {
                return true;
            }
        }

        return false;
    }

    /** Wer eine Behörde für den Staat handeln lässt, gibt Befugnisse des Staates weiter und braucht sie deshalb alle. */
    public function mayDelegateState(Actor $actor, string $stateId): bool
    {
        return $this->holds($actor, $stateId . '.state', '*');
    }

    /**
     * Darf jemand eine Befugnis bei einem Teilnehmer vergeben, ändern oder entziehen? Niemand gibt mehr weiter, als er
     * selbst hat. Ein Amt bei einer Behörde, die für den Staat handelt, wiegt so viel wie dieselbe Befugnis beim Staat.
     */
    public function mayPass(Actor $actor, Entity $principal, string $scope, bool $office): bool
    {
        if ($this->holds($actor, $principal->stateId . '.state', $scope)) {
            return true;
        }
        if (!$this->holds($actor, $principal->id, $scope)) {
            return false;
        }
        // Was nicht auf den Staat übergeht, wiegt bei der Behörde nicht mehr als sonst.
        if (!$office || !$principal->actsForState || $actor->entity === null || !self::passes([$scope], null)) {
            return true;
        }
        foreach ($this->mandates($actor->entity->id, $principal->id) as $mandate) {
            if ($mandate['position_id'] !== null && self::covers($mandate['scopes'], $scope)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $granted */
    public static function covers(array $granted, string $scope): bool
    {
        foreach ($granted as $pattern) {
            if ($pattern === '*' || $pattern === $scope || (\str_ends_with($pattern, '.*') && \str_starts_with($scope, \substr($pattern, 0, -1)))) {
                return true;
            }
        }

        return false;
    }

    /** Gültige Ämter und Vollmachten einer Figur bei einem Teilnehmer. @return list<array<string, mixed>> */
    public function mandates(string $holderId, ?string $principalId = null): array
    {
        if ($this->memo !== null) {
            $all = $this->once('mandates:' . $holderId, fn (): array => $this->load($holderId, null));

            return $principalId === null ? $all : \array_values(\array_filter($all, static fn (array $m): bool => $m['principal_id'] === $principalId));
        }

        return $this->load($holderId, $principalId);
    }

    /** @return list<array<string, mixed>> */
    private function load(string $holderId, ?string $principalId): array
    {
        $now = $this->node->clock->now();
        $rows = $this->node->db->all(
            'SELECT m.*, e.name AS principal_name, e.kind AS principal_kind, e.acts_for_state AS principal_acts_for_state FROM {mandate} m JOIN {entity} e ON e.id = m.principal_id'
            . ' WHERE m.holder_id = ? AND m.ended_at IS NULL AND m.since <= ? AND (m.until IS NULL OR m.until >= ?)'
            . ($principalId === null ? '' : ' AND m.principal_id = ?') . ' ORDER BY e.name, m.title',
            $principalId === null ? [$holderId, $now, $now] : [$holderId, $now, $now, $principalId]
        );

        return [...\array_map(self::row(...), $rows), ...$this->shared($holderId, $principalId)];
    }

    // Befugnisse für alle

    /**
     * Gibt allen Figuren des Staates Befugnisse bei einem Teilnehmer, ohne dass jemand ein Amt braucht. Etwa: Jedes Mitglied darf
     * am Flughafen Flüge anmelden. Eine leere Liste nimmt sie zurück.
     *
     * @param list<string> $scopes
     */
    public function share(State $state, string $principalId, array $scopes): void
    {
        $shared = (array)$this->node->settings->get($state->id, 'shared_scopes', []);
        unset($shared[$principalId]);
        if ($scopes !== []) {
            $shared[$principalId] = self::cleanScopes($scopes);
        }
        $this->node->settings->set($state->id, 'shared_scopes', $shared === [] ? new \stdClass() : $shared);
    }

    /** @return list<string> Befugnisse, die alle Figuren bei diesem Teilnehmer haben */
    public function sharedAt(State $state, string $principalId): array
    {
        return \array_values((array)(((array)$this->node->settings->get($state->id, 'shared_scopes', []))[$principalId] ?? []));
    }

    /** Gemeinsame Befugnisse in der Form von Mandaten. Sie stehen in keinem Profil, denn ein Amt sind sie nicht. @return list<array<string, mixed>> */
    private function shared(string $holderId, ?string $principalId): array
    {
        $stateId = Entity::stateOf($holderId);
        $shared = (array)$this->node->settings->get($stateId, 'shared_scopes', []);
        $shared = $principalId === null ? $shared : \array_intersect_key($shared, [$principalId => 1]);
        if ($shared === [] || $this->node->entities()->findLocal($holderId)?->kind !== 'person') {
            return [];
        }
        $rows = [];
        foreach ($shared as $id => $scopes) {
            $principal = $this->node->entities()->findLocal((string)$id);
            if ($principal !== null) {
                $rows[] = [
                    'id' => '', 'state_id' => $stateId, 'principal_id' => $principal->id, 'holder_id' => $holderId, 'position_id' => null, 'title' => 'Mitglied', 'scopes' => $scopes,
                    'since' => 0, 'until' => null, 'ended_at' => null, 'note' => '', 'principal_name' => $principal->name, 'principal_kind' => $principal->kind, 'principal_acts_for_state' => $principal->actsForState,
                ];
            }
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public function officesOf(string $holderId): array
    {
        return \array_values(\array_filter($this->mandates($holderId), static fn (array $m): bool => $m['position_id'] !== null));
    }

    /**
     * Teilnehmer, für die eine Figur mit einer Befugnis handeln darf, sie selbst und der Staat über eine Behörde
     * eingeschlossen.
     *
     * @return list<Entity>
     */
    public function principals(Actor $actor, ?string $scope = null): array
    {
        if ($actor->entity === null) {
            return [];
        }
        $found = [$actor->entity->id => $actor->entity];
        foreach ($this->mandates($actor->entity->id) as $mandate) {
            if ($scope === null || self::covers($mandate['scopes'], $scope)) {
                $found[$mandate['principal_id']] ??= $this->node->entities()->local($mandate['principal_id']);
            }
        }
        $stateId = $actor->entity->stateId;
        foreach (isset($found[$stateId . '.state']) ? [] : $this->forState($actor->entity->id, $stateId) as $mandate) {
            if (self::passes($mandate['scopes'], $scope)) {
                $found[$stateId . '.state'] ??= $this->node->entities()->local($stateId . '.state');
            }
        }

        return \array_values($found);
    }

    /** Alle Mandate eines Teilnehmers, auch beendete. @return list<array<string, mixed>> */
    public function history(string $principalId): array
    {
        return \array_map(self::row(...), $this->node->db->all(
            'SELECT m.*, e.name AS holder_name FROM {mandate} m LEFT JOIN {entity} e ON e.id = m.holder_id WHERE m.principal_id = ? ORDER BY m.ended_at IS NOT NULL, m.since DESC',
            [$principalId]
        ));
    }

    /** @return list<array<string, mixed>> */
    public function positions(string $institutionId): array
    {
        $now = $this->node->clock->now();
        $rows = $this->node->db->all('SELECT * FROM {position} WHERE institution_id = ? AND closed_at IS NULL ORDER BY sort, title', [$institutionId]);
        foreach ($rows as &$row) {
            $row['scopes'] = Codec::stored($row['scopes']);
            $row['holders'] = $this->node->db->all(
                'SELECT m.id, m.holder_id, m.since, m.until, m.note, e.name FROM {mandate} m JOIN {entity} e ON e.id = m.holder_id WHERE m.position_id = ? AND m.ended_at IS NULL AND (m.until IS NULL OR m.until >= ?) ORDER BY m.since',
                [$row['id'], $now]
            );
        }

        return $rows;
    }

    /**
     * Ämter aller Teilnehmer eines Staates mit ihren Inhabern, mit zwei Abfragen.
     *
     * @return array<string, list<array<string, mixed>>> Kennung des Teilnehmers → Ämter wie bei `positions()`
     */
    public function positionsByEntity(State $state): array
    {
        $now = $this->node->clock->now();
        $holders = [];
        foreach ($this->node->db->all(
            'SELECT m.id, m.position_id, m.holder_id, m.since, m.until, m.note, e.name FROM {mandate} m JOIN {entity} e ON e.id = m.holder_id WHERE m.state_id = ? AND m.position_id IS NOT NULL AND m.ended_at IS NULL AND (m.until IS NULL OR m.until >= ?) ORDER BY m.since',
            [$state->id, $now]
        ) as $row) {
            $holders[$row['position_id']][] = $row;
        }
        $positions = [];
        foreach ($this->node->db->all('SELECT * FROM {position} WHERE state_id = ? AND closed_at IS NULL ORDER BY sort, title', [$state->id]) as $row) {
            $positions[$row['institution_id']][] = ['scopes' => Codec::stored($row['scopes']), 'holders' => $holders[$row['id']] ?? []] + $row;
        }

        return $positions;
    }

    /** @param list<string> $scopes */
    public function createPosition(State $state, Entity $institution, string $title, array $scopes, int $sort = 0): string
    {
        $id = Codec::uuid();
        $this->node->db->insert('position', [
            'id' => $id, 'state_id' => $state->id, 'institution_id' => $institution->id, 'title' => self::validTitle($title), 'scopes' => self::cleanScopes($scopes), 'sort' => $sort,
        ]);

        return $id;
    }

    /** @param list<string> $scopes */
    public function updatePosition(State $state, string $id, string $title, array $scopes): void
    {
        $title = self::validTitle($title);
        $scopes = self::cleanScopes($scopes);
        $this->node->db->transaction(function () use ($state, $id, $title, $scopes): void {
            $this->node->db->update('position', ['title' => $title, 'scopes' => $scopes], ['id' => $id, 'state_id' => $state->id]);
            $this->node->db->run('UPDATE {mandate} SET title = ?, scopes = ? WHERE position_id = ? AND state_id = ? AND ended_at IS NULL', [$title, $scopes, $id, $state->id]);
        });
    }

    private static function validTitle(string $title): string
    {
        $title = Readable::name($title);
        if ($title === '' || \mb_strlen($title) > 120) {
            throw new UserError('Bitte gib eine Amtsbezeichnung mit höchstens 120 Zeichen an.', 'title');
        }

        return $title;
    }

    public function closePosition(State $state, string $id, Actor $actor): void
    {
        $this->node->db->transaction(function () use ($state, $id, $actor): void {
            $now = $this->node->clock->now();
            $this->node->db->run('UPDATE {mandate} SET ended_at = ?, ended_by = ? WHERE position_id = ? AND state_id = ? AND ended_at IS NULL', [$now, $actor->entity?->id, $id, $state->id]);
            $this->node->db->update('position', ['closed_at' => $now], ['id' => $id, 'state_id' => $state->id]);
        });
    }

    /**
     * Besetzt ein Amt. Mit `$replace` scheiden die bisherigen Inhaber im selben Augenblick aus.
     *
     * @param bool $notify Ohne Mitteilung besetzt nur, wer selbst eine gemeinsame schickt.
     */
    public function appoint(State $state, string $positionId, Entity $holder, Actor $by, ?int $until = null, bool $replace = true, string $note = '', bool $notify = true): string
    {
        $position = $this->node->db->one('SELECT * FROM {position} WHERE id = ? AND state_id = ? AND closed_at IS NULL', [$positionId, $state->id])
            ?? throw UserError::notFound('Das Amt');
        self::checkHolder($holder);

        return $this->node->db->transaction(function () use ($state, $position, $holder, $by, $until, $replace, $note, $notify): string {
            $this->node->db->lock('position:' . $position['id']);
            $now = $this->node->clock->now();
            if ($replace) {
                $this->node->db->run('UPDATE {mandate} SET ended_at = ?, ended_by = ? WHERE position_id = ? AND ended_at IS NULL', [$now, $by->entity?->id, $position['id']]);
            }
            $id = Codec::uuid();
            $this->node->db->insert('mandate', [
                'id' => $id, 'state_id' => $state->id, 'principal_id' => $position['institution_id'], 'holder_id' => $holder->id, 'position_id' => $position['id'], 'title' => $position['title'],
                'scopes' => $position['scopes'], 'since' => $now, 'until' => $until, 'granted_by' => $by->entity?->id, 'note' => \mb_substr($note, 0, 1000),
            ]);
            if ($notify) {
                $institution = $this->node->entities()->local($position['institution_id']);
                $this->node->notifications()->entity($holder->id, 'office', 'Neues Amt: ' . $position['title'], "Du handelst jetzt für „{$institution->name}“" . ($institution->actsForState ? ' und damit auch für den Staat.' : '.'), 'figuren/' . $holder->id);
            }
            $this->node->fire('office.changed', ['state' => $state->id, 'institution' => $position['institution_id'], 'title' => $position['title'], 'holder' => $holder->id]);

            return $id;
        });
    }

    /**
     * Erteilt eine Vollmacht mit genau umrissenen Befugnissen.
     *
     * @param list<string> $scopes
     */
    public function grant(State $state, Entity $principal, Entity $holder, string $title, array $scopes, Actor $by, ?int $until = null, string $note = ''): string
    {
        self::checkHolder($holder);
        $scopes = self::cleanScopes($scopes);
        if ($scopes === []) {
            throw new UserError('Bitte wähle mindestens eine Befugnis.', 'scopes');
        }
        if ($principal->kind === 'player') {
            throw new UserError('Ein Spieler tritt immer selbst auf. Vollmachten erteilen nur Figuren.', 'holder');
        }
        if ($principal->id === $holder->id) {
            throw new UserError('Niemand kann sich selbst bevollmächtigen.', 'holder');
        }
        $id = Codec::uuid();
        $this->node->db->insert('mandate', [
            'id' => $id, 'state_id' => $state->id, 'principal_id' => $principal->id, 'holder_id' => $holder->id, 'title' => \mb_substr(\trim($title), 0, 120) ?: 'Vollmacht',
            'scopes' => $scopes, 'since' => $this->node->clock->now(), 'until' => $until, 'granted_by' => $by->entity?->id, 'note' => \mb_substr($note, 0, 1000),
        ]);
        $this->node->notifications()->entity($holder->id, 'office', 'Neue Vollmacht: ' . (\trim($title) ?: 'Vollmacht'), "Du darfst jetzt für „{$principal->name}“ handeln.", 'figuren/' . $holder->id);

        return $id;
    }

    private static function checkHolder(Entity $holder): void
    {
        if (!$holder->isLocal || $holder->kind !== 'person' || $holder->status !== 'active') {
            throw new UserError('Ämter und Vollmachten gehen nur an aktive Figuren des eigenen Staates.', 'holder');
        }
    }

    public function end(State $state, string $mandateId, Actor $by): void
    {
        $row = $this->node->db->one('SELECT * FROM {mandate} WHERE id = ? AND state_id = ?', [$mandateId, $state->id]) ?? throw UserError::notFound('Das Amt oder die Vollmacht');
        if ($this->node->db->run('UPDATE {mandate} SET ended_at = ?, ended_by = ? WHERE id = ? AND ended_at IS NULL', [$this->node->clock->now(), $by->entity?->id, $mandateId]) > 0) {
            $this->node->notifications()->entity($row['holder_id'], 'office', 'Beendet: ' . $row['title'], 'Deine Befugnisse für „' . $this->node->entities()->name($row['principal_id']) . '“ sind erloschen.', 'figuren/' . $row['holder_id']);
            $this->node->fire('office.changed', ['state' => $state->id, 'institution' => $row['principal_id'], 'title' => $row['title'], 'holder' => null]);
        }
    }

    /**
     * Figuren, die eine Befugnis für einen Teilnehmer haben. Sie bekommen Benachrichtigungen.
     *
     * @return list<string>
     */
    public function holdersOf(string $principalId, string $scope): array
    {
        $now = $this->node->clock->now();
        $holders = [];
        foreach ($this->node->db->all('SELECT holder_id, scopes FROM {mandate} WHERE principal_id = ? AND ended_at IS NULL AND since <= ? AND (until IS NULL OR until >= ?)', [$principalId, $now, $now]) as $row) {
            if (self::covers(Codec::stored($row['scopes']), $scope)) {
                $holders[] = $row['holder_id'];
            }
        }
        if (self::isState($principalId)) {
            $rows = $this->node->db->all(
                'SELECT m.holder_id, m.scopes FROM {mandate} m JOIN {entity} e ON e.id = m.principal_id WHERE m.position_id IS NOT NULL AND m.ended_at IS NULL AND m.since <= ? AND (m.until IS NULL OR m.until >= ?)'
                . " AND e.state_id = ? AND e.kind = 'institution' AND e.status = 'active' AND e.acts_for_state = 1",
                [$now, $now, Entity::stateOf($principalId)]
            );
            foreach ($rows as $row) {
                if (self::passes(Codec::stored($row['scopes']), $scope)) {
                    $holders[] = $row['holder_id'];
                }
            }
        }

        return \array_values(\array_unique($holders));
    }

    /** Alle bekannten Befugnisse mit Bezeichnung. @return array<string, string> */
    public function scopes(State $state): array
    {
        $scopes = \array_filter(self::SCOPES, fn (string $scope): bool => $this->node->areas()->hasScope($state, $scope), \ARRAY_FILTER_USE_KEY);
        foreach ($this->node->definitions()->active($state) as $definition) {
            $scopes[$definition->type() . '.*'] = "{$definition->title()}: alles";
            foreach ($definition->actions() as $name => $action) {
                $scopes[$definition->scope($name)] ??= "{$definition->title()}: {$action['title']}";
            }
        }

        return $scopes + $this->node->modules()->scopes($state);
    }

    /**
     * Vorlagen für Ämter bei einer Art von Teilnehmer.
     *
     * @return array<string, array{title: string, text: string, office: string, scopes: list<string>, state: bool, area: string}>
     */
    public function templates(State $state, string $kind): array
    {
        $known = $this->scopes($state);
        $templates = [];
        foreach (self::OFFICES + $this->node->modules()->offices($state) as $key => $office) {
            $scopes = \array_values(\array_filter((array)$office['scopes'], static fn (mixed $s): bool => \is_string($s) && isset($known[$s])));
            $area = (string)($office['area'] ?? '');
            if ($scopes !== [] && ($area === '' || !$this->node->areas()->isOff($state, $area)) && \in_array($kind, $office['kinds'] ?? [$kind], true)) {
                $templates[(string)$key] = ['title' => (string)$office['title'], 'text' => $this->node->areas()->sentence($state, $office['text'] ?? ''), 'office' => (string)($office['office'] ?? $office['title']), 'scopes' => $scopes, 'state' => ($office['state'] ?? false) === true, 'area' => $area];
            }
        }

        return $templates;
    }

    /**
     * @param list<string> $scopes
     * @return list<string>
     */
    private static function cleanScopes(array $scopes): array
    {
        return \array_values(\array_unique(\array_filter($scopes, static fn ($s): bool => \is_string($s) && \preg_match('/^(\*|[a-z0-9:_.-]{1,95}(\.\*)?)$/D', $s) === 1)));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function row(array $row): array
    {
        $row['scopes'] = Codec::stored($row['scopes']);

        return $row;
    }
}
