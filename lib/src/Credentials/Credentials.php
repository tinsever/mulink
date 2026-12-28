<?php

declare(strict_types=1);

namespace MuLink\Credentials;

use MuLink\Cases\CaseFile;
use MuLink\Crypto\Jws;
use MuLink\Federation\Profile;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\Clock;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Version;

/**
 * Nachweise wie Ausweise, Visa und Akkreditierungen. Der Aussteller unterschreibt, jeder kann Echtheit und Widerruf
 * prüfen. Ein Nachweis ist entweder ausgestellt (`issued`), gehört einem eigenen Teilnehmer (`held`) oder wurde nur
 * geprüft (`seen`).
 */
final class Credentials
{
    public const KINDS = [
        'visa' => 'Visum', 'passport' => 'Reisepass', 'identity' => 'Personalausweis', 'citizenship' => 'Staatsangehörigkeit', 'accreditation' => 'Akkreditierung',
        'licence' => 'Genehmigung', 'certificate' => 'Bescheinigung', 'membership' => 'Mitgliedschaft',
    ];

    /** Arten, die für einen Staat sprechen. Eine Firma oder einen Verein gründet jeder. */
    public const OFFICIAL = ['identity', 'passport', 'citizenship', 'visa', 'accreditation'];

    /** Umfang eines Nachweises als JWS, in Byte. Wer ihn vorzeigt, schickt ihn mit. */
    private const MAX_BYTES = 131072;

    private const MAX_STATUS = 16384;

    public function __construct(private readonly Node $node)
    {
        $node->messenger()->on('credential.issue', $this->onIssue(...));
        $node->messenger()->on('credential.status', $this->onStatus(...));
        $node->cases()->prepare('*', $this->prepareStep(...));
        $node->cases()->guard('*', $this->guardStep(...));
        $node->cases()->effect('*', $this->afterEntry(...));
    }

    /**
     * Erstellt und unterschreibt einen Nachweis.
     *
     * @param array{id: string, name: string, address?: string} $subject
     * @param array<string, mixed> $claims
     */
    private function build(State $state, string $issuerId, string $kind, string $title, array $subject, array $claims, string $from, ?string $until, ?string $caseId): string
    {
        $issuer = $this->node->entities()->local($issuerId);
        // Gesandte empfangen nach dem Standard auch Organisationen, aber nur in einem Vorgang.
        if (!$issuer->isAuthority() && \in_array($kind, self::OFFICIAL, true) && !($kind === 'accreditation' && $caseId !== null)) {
            throw new UserError('„' . self::KINDS[$kind] . '“ stellen nur der Staat und seine Behörden aus.', 'kind');
        }
        $payload = [
            'mulink' => Version::PROTOCOL, 'id' => Codec::uuid(), 'kind' => $kind, 'title' => $title, 'issuer' => ['state' => $state->id, 'id' => $issuerId, 'name' => $issuer->name, 'kind' => $issuer->kind],
            'subject' => \array_intersect_key($subject, ['id' => 1, 'name' => 1, 'address' => 1]), 'claims' => $claims === [] ? new \stdClass() : $claims,
            'validFrom' => $from, 'issuedAt' => $this->node->clock->iso(), 'statusUrl' => $this->node->config->urls->endpoint('status', $state),
        ];
        if ($until !== null) {
            $payload['validUntil'] = $until;
        }
        if ($caseId !== null) {
            $payload['case'] = $caseId;
        }

        $jws = $this->node->states()->sign($state, Jws::CREDENTIAL, $payload);

        return \strlen($jws) <= self::MAX_BYTES ? $jws : throw new UserError('Der Nachweis enthält zu viele Angaben. Bitte kürze die Texte.');
    }

    /** Stellt einen Nachweis ohne Antrag aus. @param array<string, mixed> $claims */
    public function issue(State $state, Actor $actor, Entity $issuer, Entity $subject, string $kind, string $title, array $claims, ?string $until = null, ?string $from = null): string
    {
        $this->node->states()->requireHere($state);
        $this->node->authority()->require($actor, $issuer->id, 'credential.issue');
        $title = \trim($title);
        if ($title === '' || \mb_strlen($title) > 200) {
            throw new UserError('Bitte gib eine Bezeichnung mit höchstens 200 Zeichen an.', 'title');
        }
        $from ??= \substr($this->node->clock->iso(), 0, 10);
        self::checkPeriod($from, $until, 'until');
        if ($subject->stateId !== $state->id && !$this->node->peers()->offers($subject->stateId, 'credentials')) {
            throw new UserError($this->node->discovery()->name($subject->stateId) . ' nimmt keine Nachweise entgegen.', 'subject');
        }
        $jws = $this->build($state, $issuer->id, $kind, $title, $subject->reference(), $claims, $from, $until, null);
        $this->node->db->transaction(function () use ($state, $jws, $subject): void {
            $this->store($state, Jws::parse($jws, Jws::CREDENTIAL), 'issued');
            if ($subject->stateId === $state->id) {
                $this->store($state, Jws::parse($jws, Jws::CREDENTIAL), 'held');
            } else {
                $this->node->messenger()->send($state, $subject->stateId, 'credential.issue', ['credential' => $jws]);
            }
        });
        $this->node->flush();

        return Jws::parse($jws, Jws::CREDENTIAL)->payload['id'];
    }

    private static function checkPeriod(string $from, ?string $until, ?string $field): void
    {
        if ($until !== null && Clock::isDateOrTime($from) && Clock::isDateOrTime($until) && Clock::endOf($until) < Clock::startOf($from)) {
            throw new UserError('Der Nachweis wäre nie gültig: „Gültig bis“ liegt vor „Gültig ab“.', $field);
        }
    }

    // Nachweise aus Vorgängen

    /** @param array<string, mixed> $step */
    private function prepareStep(State $state, ?CaseFile $case, array $step): ?array
    {
        $spec = $case?->definition->action($step['action'])['issues'] ?? null;
        if (!\is_array($spec)) {
            return null;
        }
        $data = $step['data'];
        $subject = $case->party($spec['subject']) ?? throw new UserError('Der Inhaber des Nachweises fehlt.');
        $value = static fn (string $key): mixed => isset($spec[$key]) ? ($data[$spec[$key]] ?? $case->value($spec[$key])) : null;
        $claims = [];
        foreach ((array)($spec['claims'] ?? []) as $field) {
            $claim = $data[$field] ?? $case->value($field);
            if ($claim !== null && $claim !== '') {
                $claims[$field] = $claim;
            }
        }
        $from = (string)($value('validFrom') ?: \substr($this->node->clock->iso(), 0, 10));
        $until = $value('validUntil') ?: null;
        self::checkPeriod($from, $until, $spec['validUntil'] ?? null);
        $data['credential'] = $this->build(
            $state,
            $step['party'],
            $spec['kind'],
            (string)($spec['title'] ?? $case->definition->title()),
            $subject,
            $claims,
            $from,
            $until,
            $case->id
        );

        return $data;
    }

    /** @param array<string, mixed> $step */
    private function guardStep(State $state, ?CaseFile $case, array $step): void
    {
        $spec = $case?->definition->action($step['action'])['issues'] ?? null;
        if (\is_array($spec)) {
            $this->checkIssued($case, $step, $spec);
        }
    }

    /** Nennt sich amtlich, obwohl der Aussteller keine Behörde ist. Die Art fehlt in älteren Nachweisen. @param array<string, mixed> $content */
    private static function isPretended(array $content): bool
    {
        return \in_array($content['kind'] ?? null, self::OFFICIAL, true) && isset($content['issuer']['kind']) && !\in_array($content['issuer']['kind'], Entity::AUTHORITIES, true);
    }

    /** Art des Ausstellers: aus dem Nachweis, sonst nach dem, was hier über ihn bekannt ist. null: unbekannt @param array<string, mixed> $content */
    public function issuerKind(array $content): ?string
    {
        $kind = $content['issuer']['kind'] ?? $this->node->entities()->find((string)($content['issuer']['id'] ?? ''))?->kind;

        return \is_string($kind) && isset(Entity::KINDS[$kind]) ? $kind : null;
    }

    /** Zusatz hinter dem Namen eines Ausstellers, leer bei Staat und Behörden. @param array<string, mixed> $content */
    public function issuerNote(array $content): string
    {
        $kind = $this->issuerKind($content);

        return match (true) {
            $kind === null => 'Art des Ausstellers unbekannt',
            \in_array($kind, Entity::AUTHORITIES, true) => '',
            default => ($kind === 'company' ? 'Unternehmen' : Entity::KINDS[$kind]) . ', keine Behörde',
        };
    }

    /** @param array<string, mixed> $step @param array<string, mixed> $spec */
    private function checkIssued(CaseFile $case, array $step, array $spec): Jws
    {
        $wrong = static fn (): ProtocolError => new ProtocolError('invalid_data', 'Der beigefügte Nachweis passt nicht zum Vorgang.');
        try {
            $jws = Jws::parse($step['data']['credential'] ?? null, Jws::CREDENTIAL);
        } catch (ProtocolError) {
            throw $wrong();
        }
        $c = $jws->payload;
        if (
            $jws->signer() !== $step['author'] || !self::isComplete($jws) || ($c['kind'] ?? null) !== $spec['kind'] || ($c['issuer']['id'] ?? null) !== $step['party']
            || $c['subject']['id'] !== $case->partyId($spec['subject']) || ($c['case'] ?? null) !== $case->id
            || ($step['type'] !== 'accreditation' && self::isPretended($c)) // Gesandte empfängt auch eine Organisation.
        ) {
            throw $wrong();
        }
        try {
            $this->node->discovery()->known($jws->signer())?->keys->check($jws, Clock::parse($c['issuedAt'] ?? null));
        } catch (ProtocolError $e) {
            // Bei unbekanntem Schlüssel ist unser Profil vielleicht veraltet. Das klärt sich bei der nächsten Prüfung.
            if ($e->errorCode !== 'unknown_key') {
                throw $wrong();
            }
        }

        return $jws;
    }

    /** Aufbau und Zugehörigkeit: Der Aussteller im Inhalt muss zum unterzeichnenden Staat gehören. */
    private static function isComplete(Jws $jws): bool
    {
        $c = $jws->payload;
        if (\strlen($jws->compact) > self::MAX_BYTES) {
            throw new ProtocolError('too_large', 'Ein Nachweis darf höchstens 128 KB groß sein.');
        }
        $text = static fn (mixed $value, int $max): bool => \is_string($value) && \trim($value) !== '' && \mb_strlen($value) <= $max;

        return Codec::isUuid($c['id'] ?? null) && $text($c['kind'] ?? null, 100) && $text($c['title'] ?? null, 200)
            && Entity::isReference($c['subject'] ?? null) && Entity::isReference($c['issuer'] ?? null)
            && ($c['issuer']['state'] ?? null) === $jws->signer() && Entity::stateOf($c['issuer']['id']) === $jws->signer()
            && $jws->original('claims') instanceof \stdClass && Clock::isTime($c['issuedAt'] ?? null)
            && Clock::isDateOrTime($c['validFrom'] ?? null) && (!isset($c['validUntil']) || Clock::isDateOrTime($c['validUntil']));
    }

    /** @param array<string, mixed> $step */
    private function afterEntry(State $state, CaseFile $case, array $step): void
    {
        $action = $case->definition->action($step['action']);
        if (\is_array($action['issues'] ?? null)) {
            $jws = $this->checkIssued($case, $step, $action['issues']);
            if ($step['author'] === $state->id) {
                $this->store($state, $jws, 'issued', $case->id);
            }
            if (Entity::stateOf($jws->payload['subject']['id']) === $state->id) {
                $this->store($state, $jws, 'held', $case->id);
            }
        }
        $status = \is_string($action['credentialStatus'] ?? null) ? $action['credentialStatus'] : null;
        if ($status !== null) {
            $reason = (string)($step['data']['reason'] ?? '');
            foreach ($this->node->db->all("SELECT id, issuer_id, side FROM {credential} WHERE state_id = ? AND case_id = ? AND status <> 'revoked'", [$state->id, $case->id]) as $row) {
                if ($row['side'] === 'issued') {
                    $this->setStatus($state, $row['id'], $status, $reason);
                } else {
                    $this->node->db->update('credential', ['status' => $status, 'status_reason' => $reason, 'status_at' => $this->node->clock->now()], ['state_id' => $state->id, 'id' => $row['id'], 'issuer_id' => $row['issuer_id'], 'side' => $row['side']]);
                }
            }
        }
    }

    private function store(State $state, Jws $jws, string $side, ?string $caseId = null): void
    {
        $c = $jws->payload;
        // Ein anderer Aussteller mit derselben Nummer stört nicht. Sonst könnte ein Fremder einen Vorgang aufhalten.
        $key = ['state_id' => $state->id, 'id' => $c['id'], 'issuer_id' => $jws->signer(), 'side' => $side];
        $other = $this->node->db->value('SELECT jws FROM {credential} WHERE state_id = ? AND id = ? AND issuer_id = ? AND side = ?', \array_values($key));
        // Aus einem Vorgang kann einer stammen, dessen Unterschrift noch niemand prüfen konnte. Der echte tritt an seine Stelle.
        $replace = $other !== null && $other !== $jws->compact && !$this->isGenuine(Jws::parse($other, Jws::CREDENTIAL)) && $this->isGenuine($jws);
        // Derselbe Inhalt darf nach einem Schlüsselwechsel mit neuer Unterschrift kommen.
        if ($other !== null && !$replace && !Codec::same(Jws::parse($other, Jws::CREDENTIAL)->payload, $c)) {
            throw new ProtocolError('conflict', 'Diese Nummer trägt hier schon ein anderer Nachweis.');
        }
        $row = [
            'state_id' => $state->id, 'id' => $c['id'], 'side' => $side, 'issuer_id' => $jws->signer(), 'kind' => (string)$c['kind'], 'title' => \mb_substr((string)($c['title'] ?? ''), 0, 200),
            'subject_id' => $c['subject']['id'], 'subject' => $c['subject'], 'claims' => (array)($c['claims'] ?? []) ?: '{}', 'jws' => $jws->compact, 'valid_from' => Clock::startOf($c['validFrom'] ?? null) ?? 0,
            'valid_until' => Clock::endOf($c['validUntil'] ?? null), 'status' => 'valid', 'status_at' => $this->node->clock->now(), 'case_id' => $caseId, 'issued_at' => Clock::parse($c['issuedAt'] ?? null),
        ];
        if ($replace) {
            // Der Status gehört zur Nummer und bleibt.
            $this->node->db->update('credential', \array_diff_key($row, $key, ['status' => 1, 'status_at' => 1, 'case_id' => 1]), $key);
        } elseif ($this->node->db->insertIfMissing('credential', $this->knownStatus($state, $c['id'], $jws->signer()) + $row) && $side === 'held') {
            $this->node->notifications()->entity($c['subject']['id'], 'credential', 'Neuer Nachweis: ' . $row['title'], 'Ausgestellt von ' . (string)($c['issuer']['name'] ?? ''), $this->route($state, $c['id'], $jws->signer()));
            $this->node->stream()->add($state, 'credential.received', [$c['subject']['id']], ['credential' => $c['id'], 'kind' => $row['kind'], 'title' => $row['title'], 'subject' => $c['subject'], 'issuer' => $c['issuer']]);
        }
    }

    // Status

    /**
     * Was hier über eine Nummer bekannt ist. Der Status gehört zur Nummer und nicht zu der Stelle, an der ein Nachweis
     * liegt. Ein Widerruf geht vor, sonst gilt der neueste Stand.
     *
     * @return array<string, mixed> leer, wenn die Nummer unbekannt ist
     */
    private function knownStatus(State $state, string $id, string $issuerId): array
    {
        return $this->node->db->one(
            "SELECT status, status_reason, status_jws, status_at FROM {credential} WHERE state_id = ? AND id = ? AND issuer_id = ? ORDER BY CASE status WHEN 'revoked' THEN 0 ELSE 1 END, status_at DESC LIMIT 1",
            [$state->id, $id, $issuerId]
        ) ?? [];
    }

    /** Ändert den Status eines ausgestellten Nachweises: valid, suspended oder revoked. */
    public function setStatus(State $state, string $id, string $status, string $reason = ''): void
    {
        if (!\in_array($status, ['valid', 'suspended', 'revoked'], true)) {
            throw new \InvalidArgumentException('Unbekannter Status.');
        }
        $row = $this->node->db->one("SELECT * FROM {credential} WHERE state_id = ? AND id = ? AND side = 'issued'", [$state->id, $id]) ?? throw UserError::notFound('Der Nachweis');
        if ($row['status'] === 'revoked') {
            throw new UserError('Ein widerrufener Nachweis bleibt widerrufen. Stelle bei Bedarf einen neuen aus.');
        }
        $this->node->db->run('UPDATE {credential} SET status = ?, status_reason = ?, status_at = ? WHERE state_id = ? AND id = ? AND issuer_id = ?', [$status, $reason, $this->node->clock->now(), $state->id, $id, $state->id]);
        $holder = Entity::stateOf($row['subject_id']);
        if ($holder !== $state->id && $this->node->peers()->isConnected($state, $holder) && $this->node->peers()->offers($holder, 'credentials')) {
            $this->node->messenger()->send($state, $holder, 'credential.status', ['status' => $this->statusJws($state, $id)] + ($reason === '' ? [] : ['reason' => $reason]));
        } elseif ($holder === $state->id) {
            $this->notifyStatus($state, $row, $status, $reason);
        }
    }

    public function revoke(State $state, Actor $actor, string $id, string $reason): void
    {
        $row = $this->get($state, $id, 'issued');
        $this->node->authority()->require($actor, (string)($row['content']['issuer']['id'] ?? ''), 'credential.issue');
        $this->node->db->transaction(fn () => $this->setStatus($state, $id, 'revoked', \mb_substr($reason, 0, 1000)));
        $this->node->flush();
    }

    /** @param array<string, mixed> $row */
    private function notifyStatus(State $state, array $row, string $status, string $reason): void
    {
        $word = ['valid' => 'Wieder gültig', 'suspended' => 'Ausgesetzt', 'revoked' => 'Widerrufen'][$status];
        $this->node->notifications()->entity($row['subject_id'], 'credential', "{$word}: {$row['title']}", $reason, $this->route($state, $row['id'], $row['issuer_id']));
    }

    /** Seite eines Nachweises. Der Aussteller steht nur dabei, wenn die Nummer allein nicht reicht. */
    private function route(State $state, string $id, string $issuerId): string
    {
        $shared = $this->node->db->value('SELECT 1 FROM {credential} WHERE state_id = ? AND id = ? AND issuer_id <> ?', [$state->id, $id, $issuerId]) !== null;

        return 'nachweise/' . $id . ($shared ? '?von=' . $issuerId : '');
    }

    /** Signierte Auskunft über einen ausgestellten Nachweis. */
    public function statusJws(State $state, string $id): string
    {
        if (!Codec::isUuid($id)) {
            throw new ProtocolError('invalid_request', 'Der Parameter id muss die Nummer eines Nachweises sein.');
        }
        $row = $this->node->db->one("SELECT * FROM {credential} WHERE state_id = ? AND id = ? AND side = 'issued'", [$state->id, $id]);
        $payload = ['mulink' => Version::PROTOCOL, 'credential' => $id, 'issuer' => $state->id, 'status' => 'unknown', 'checkedAt' => $this->node->clock->iso()];
        if ($row !== null) {
            $payload['status'] = $row['status'] === 'valid' && $row['valid_until'] !== null && (int)$row['valid_until'] < $this->node->clock->now() ? 'expired' : $row['status'];
            $payload['changedAt'] = $this->node->clock->iso((int)$row['status_at']);
        }

        return $this->node->states()->sign($state, Jws::STATUS, $payload);
    }

    /** @param array<string, mixed> $message */
    private function onIssue(State $state, Profile $peer, array $message): array
    {
        $jws = Jws::parse($message['body']['credential'] ?? null, Jws::CREDENTIAL);
        $c = $jws->payload;
        if ($jws->signer() !== $peer->id || !self::isComplete($jws)) {
            throw new ProtocolError('invalid_data', 'Der Nachweis ist unvollständig.');
        }
        if (self::isPretended($c)) {
            throw new ProtocolError('invalid_data', 'Diesen Nachweis stellen nur der Staat und seine Behörden aus.', ['field' => 'issuer.kind']);
        }
        $peer->keys->check($jws, Clock::parse($c['issuedAt'] ?? null));
        $subject = $this->node->entities()->findLocal($c['subject']['id']);
        if ($subject === null || $subject->stateId !== $state->id) {
            throw new ProtocolError('unknown_recipient', 'Der Inhaber ist hier nicht bekannt.');
        }
        $this->store($state, $jws, 'held');

        return [];
    }

    /** @param array<string, mixed> $message */
    private function onStatus(State $state, Profile $peer, array $message): array
    {
        $reason = $message['body']['reason'] ?? '';
        $s = $this->applyStatus($state, $peer, $message['body']['status'] ?? null, \is_string($reason) ? \mb_substr($reason, 0, 1000) : '');

        return ['known' => $s !== null];
    }

    /** @return array<string, mixed>|null */
    private function applyStatus(State $state, Profile $issuer, mixed $compact, string $reason = ''): ?array
    {
        $jws = Jws::parse($compact, Jws::STATUS);
        if (\strlen($jws->compact) > self::MAX_STATUS) {
            throw new ProtocolError('too_large', 'Eine Statusauskunft darf höchstens 16 KB groß sein.');
        }
        $s = $jws->payload;
        $issuer->keys->check($jws, Clock::parse($s['checkedAt'] ?? null), true);
        if (($s['issuer'] ?? null) !== $issuer->id || !Codec::isUuid($s['credential'] ?? null) || !\in_array($s['status'] ?? null, ['valid', 'suspended', 'revoked', 'expired', 'unknown'], true)) {
            throw new ProtocolError('invalid_data', 'Die Statusauskunft ist ungültig.');
        }
        $rows = $this->node->db->all("SELECT * FROM {credential} WHERE state_id = ? AND id = ? AND issuer_id = ? AND side <> 'issued'", [$state->id, $s['credential'], $issuer->id]);
        $revoked = \in_array('revoked', \array_column($rows, 'status'), true);
        foreach ($rows as $row) {
            $known = $row['status_jws'] === null ? 0 : Clock::parse(Jws::parse($row['status_jws'], Jws::STATUS)->payload['checkedAt']);
            // Ein Widerruf ist endgültig, auch wenn der Aussteller später etwas anderes behauptet.
            if ($known > Clock::parse($s['checkedAt']) || ($revoked && $s['status'] !== 'revoked')) {
                continue;
            }
            // Nur die Nachricht nennt einen Grund, die Auskunft nicht. Ein bekannter Grund bleibt, solange der Status bleibt.
            $why = $reason === '' && $row['status'] === $s['status'] ? (string)$row['status_reason'] : $reason;
            $this->node->db->update('credential', ['status' => $s['status'], 'status_reason' => $why, 'status_jws' => $jws->compact, 'status_at' => $this->node->clock->now()], ['state_id' => $state->id, 'id' => $row['id'], 'issuer_id' => $row['issuer_id'], 'side' => $row['side']]);
            if ($row['side'] === 'held' && $row['status'] !== $s['status'] && isset(['valid' => 1, 'suspended' => 1, 'revoked' => 1][$s['status']])) {
                $this->notifyStatus($state, $row, $s['status'], $reason);
            }
        }

        return $rows === [] ? null : $s;
    }

    /**
     * Findet den Prüfcode in dem, was jemand eingefügt hat: den Code mit Vorspann oder Umbrüchen, einen Link zum Prüfen
     * eines beliebigen Staates oder die Nummer.
     */
    private static function extract(string $text): string
    {
        $plain = (string)\preg_replace('/\s+/', '', $text);
        // Ein Code besteht aus drei Teilen. Der erste beginnt mit einem JSON-Objekt, der letzte ist eine Unterschrift mit 64 Byte.
        if (\preg_match('/eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]{86}/', $plain, $m) === 1) {
            return $m[0];
        }

        return \preg_match('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $plain, $m) === 1 ? \strtolower($m[0]) : $plain;
    }

    /**
     * Prüft einen vorgelegten Nachweis: Unterschrift, Gültigkeit und aktueller Status beim Aussteller.
     * `official`: Der Aussteller ist der Staat oder eine Behörde, null: nicht bekannt.
     * `starts` nennt den Beginn der Gültigkeit, wenn er noch bevorsteht.
     *
     * @return array{credential: array<string, mixed>, contents: \stdClass, issuer: ?Profile, authentic: bool, status: string, statusAt: ?int, live: bool, starts: ?int, notes: list<string>, official: ?bool}
     */
    public function verify(State $state, string $code, ?string $issuerId = null): array
    {
        $code = self::extract($code);
        if (Codec::isUuid($code)) {
            if ($issuerId === null && \count($this->node->db->all('SELECT DISTINCT issuer_id FROM {credential} WHERE state_id = ? AND id = ?', [$state->id, $code])) > 1) {
                // Einen auszuwählen wäre gefährlich: Ein Fremder könnte zu einer bekannten Nummer seinen eigenen Nachweis ausstellen.
                throw new UserError('Unter dieser Nummer gibt es Nachweise mehrerer Aussteller. Füge bitte den vollständigen Prüfcode ein.', 'code', 409);
            }
            $code = (string)($this->find($state, $code, null, $issuerId)['jws'] ?? throw new UserError('Unter dieser Nummer ist hier kein Nachweis bekannt. Füge bitte den vollständigen Prüfcode ein.', 'code'));
        }
        try {
            $jws = Jws::parse($code, Jws::CREDENTIAL);
        } catch (ProtocolError) {
            throw new UserError('Das ist kein vollständiger Prüfcode eines Nachweises.', 'code');
        }
        $c = $jws->payload;
        $notes = [];
        $result = ['credential' => $c, 'contents' => $jws->contents(), 'issuer' => null, 'authentic' => false, 'status' => 'unknown', 'statusAt' => null, 'live' => false, 'starts' => null, 'notes' => [], 'official' => null];
        $issuer = $this->node->discovery()->known($jws->signer());
        if ($issuer === null) {
            $result['notes'] = ['Der ausstellende Staat ist hier nicht bekannt. Verbinde dich zuerst mit ihm oder prüfe den Nachweis bei einem seiner Partner.'];

            return $result;
        }
        $result['issuer'] = $issuer;
        try {
            $issuer->keys->check($jws, Clock::parse($c['issuedAt'] ?? null));
            if (!self::isComplete($jws)) {
                throw new ProtocolError('invalid_data', 'Der Nachweis ist unvollständig oder nennt einen anderen Aussteller als den Unterzeichner.');
            }
            $result['authentic'] = true;
        } catch (ProtocolError $e) {
            $result['notes'] = [$e->getMessage()];

            return $result;
        }
        if ($this->issuerKind($c) === null) {
            try {
                $this->node->entities()->resolve($c['issuer']['id']);
            } catch (ProtocolError|UserError) {
                // Dann steht dabei, dass die Art unbekannt ist.
            }
        }
        $kind = $this->issuerKind($c);
        $result['official'] = $kind === null ? null : \in_array($kind, Entity::AUTHORITIES, true);
        if ($issuer->keys->isRevoked($jws->keyName())) {
            $notes[] = 'Der verwendete Schlüssel wurde später widerrufen. Frag im Zweifel beim Aussteller nach.';
        }
        if ($issuer->id !== $state->id) {
            try {
                $this->store($state, $jws, 'seen');
            } catch (ProtocolError) {
                $notes[] = 'Unter dieser Nummer wurde hier schon ein anderer Nachweis geprüft. Vergleiche die Angaben genau.';
            }
        }
        $status = null;
        try {
            $data = $this->node->discovery()->query($issuer->id, 'status', ['id' => $c['id']])->decode();
            $compact = $data['status'] ?? null;
            $check = Jws::parse($compact, Jws::STATUS);
            $checkedAt = Clock::parse($check->payload['checkedAt'] ?? null);
            $issuer->keys->check($check, $checkedAt, true);
            if (\abs($this->node->clock->now() - $checkedAt) > 600) {
                throw new ProtocolError('expired', 'Die Auskunft ist veraltet.');
            }
            if (($check->payload['credential'] ?? null) === $c['id']) {
                $status = $check->payload;
                $result['live'] = true;
                if ($issuer->id !== $state->id) {
                    $this->applyStatus($state, $issuer, $compact);
                }
            }
        } catch (ProtocolError $e) {
            $notes[] = "Der Aussteller antwortet gerade nicht ({$e->getMessage()}). Gezeigt wird der letzte bekannte Stand.";
        }
        $known = $this->knownStatus($state, $c['id'], $issuer->id);
        if ($status !== null && ($status['status'] === 'revoked' || ($known['status'] ?? '') !== 'revoked')) {
            $result['status'] = $status['status'];
            $result['statusAt'] = Clock::parse($status['checkedAt']);
        } else {
            $result['status'] = $known['status'] ?? 'unknown';
            $result['statusAt'] = isset($known['status_at']) ? (int)$known['status_at'] : null;
            if ($status !== null) {
                $notes[] = 'Der Aussteller nennt inzwischen einen anderen Status. Ein Widerruf ist aber endgültig.';
            }
        }
        $now = $this->node->clock->now();
        if ($result['status'] === 'valid' && (Clock::startOf($c['validFrom'] ?? null) ?? 0) > $now) {
            $result['starts'] = Clock::startOf($c['validFrom']);
        }
        if ($result['status'] === 'valid' && (Clock::endOf($c['validUntil'] ?? null) ?? \PHP_INT_MAX) < $now) {
            $result['status'] = 'expired';
        }
        $result['notes'] = $notes;

        return $result;
    }

    /**
     * Nachweise ohne ihre Angaben, die neuesten zuerst. Vollständig liefert sie `get()`.
     *
     * @param list<string>|null $subjects
     * @return list<array<string, mixed>> dazu `issuer`: die Stelle, die ihn ausgestellt hat
     */
    public function list(State $state, string $side, ?array $subjects = null, int $limit = 100, int $offset = 0): array
    {
        $rows = [];
        foreach ($this->each($state, $side, $subjects, null, null, $limit, $offset) as $row) {
            $rows[] = ['jws' => null, 'content' => null, 'issuer' => \array_intersect_key($row['content']['issuer'], ['state' => 1, 'id' => 1, 'name' => 1])] + $row;
        }

        return $rows;
    }

    /**
     * Nachweise mit der Urkunde in `jws` und ihrem Inhalt in `content`, die neuesten zuerst.
     *
     * @param list<string>|null $subjects
     * @param list<string>|null $issuers nur was diese Stellen ausgestellt haben
     * @return \Generator<int, array<string, mixed>>
     */
    public function each(State $state, string $side, ?array $subjects, ?string $kind, ?array $issuers, int $limit, int $offset = 0): \Generator
    {
        [$where, $params] = self::filter($state, $side, $subjects);
        if ($kind !== null) {
            $where .= ' AND kind = ?';
            $params[] = $kind;
        }
        // Die Stelle steht nur in der Urkunde. Dann lässt sich erst beim Lesen zählen, was zu überspringen ist.
        [$start, $skip] = $issuers === null ? [$offset, 0] : [0, $offset];
        while ($limit > 0) {
            // Wie lang Nachweise sind, bestimmt der Aussteller. Im Speicher stehen deshalb immer nur wenige ganz.
            $part = $this->node->db->all(
                "SELECT id, side, issuer_id, kind, title, subject_id, subject, jws, valid_from, valid_until, status, case_id, issued_at FROM {credential} WHERE {$where} ORDER BY issued_at DESC, id, issuer_id LIMIT 20 OFFSET {$start}",
                $params
            );
            foreach ($part as $row) {
                $content = Jws::parse($row['jws'], Jws::CREDENTIAL)->payload;
                if ($limit === 0 || ($issuers !== null && !\in_array($content['issuer']['id'] ?? '', $issuers, true)) || $skip-- > 0) {
                    continue;
                }
                $limit--;
                yield ['content' => $content, 'status' => $this->statusOf($row), 'subject' => \array_intersect_key(Codec::stored($row['subject']), ['id' => 1, 'name' => 1, 'address' => 1])] + $row;
            }
            if (\count($part) < 20) {
                return;
            }
            $start += 20;
        }
    }

    /** @param list<string>|null $subjects */
    public function count(State $state, string $side, ?array $subjects = null): int
    {
        [$where, $params] = self::filter($state, $side, $subjects);

        return (int)$this->node->db->value("SELECT COUNT(*) FROM {credential} WHERE {$where}", $params);
    }

    /** @param list<string>|null $subjects @return array{string, list<string>} */
    private static function filter(State $state, string $side, ?array $subjects): array
    {
        if ($subjects === []) {
            return ['1 = 0', []];
        }

        return ['state_id = ? AND side = ?' . ($subjects === null ? '' : ' AND subject_id IN (' . \implode(',', \array_fill(0, \count($subjects), '?')) . ')'), [$state->id, $side, ...($subjects ?? [])]];
    }

    /** @return array<string, mixed> */
    public function get(State $state, string $id, ?string $side = null, ?string $issuerId = null): array
    {
        return $this->row($this->find($state, $id, $side, $issuerId) ?? throw UserError::notFound('Der Nachweis'));
    }

    /**
     * Ohne Aussteller zählt bei gleicher Nummer zuerst der eigene Bestand, dann der Nachweis aus einem Vorgang.
     *
     * @return array<string, mixed>|null
     */
    private function find(State $state, string $id, ?string $side = null, ?string $issuerId = null): ?array
    {
        return $this->node->db->one(
            'SELECT * FROM {credential} WHERE state_id = ? AND id = ?' . ($side === null ? '' : ' AND side = ?') . ($issuerId === null ? '' : ' AND issuer_id = ?')
            . " ORDER BY CASE side WHEN 'held' THEN 0 WHEN 'issued' THEN 1 ELSE 2 END, CASE WHEN case_id IS NULL THEN 1 ELSE 0 END, status_at",
            [$state->id, $id, ...($side === null ? [] : [$side]), ...($issuerId === null ? [] : [$issuerId])]
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function row(array $row): array
    {
        $row['subject'] = Codec::stored($row['subject']);
        $row['claims'] = Codec::stored($row['claims']);
        $row['content'] = Jws::parse($row['jws'], Jws::CREDENTIAL)->payload;
        $row['status'] = $this->statusOf($row);

        return $row;
    }

    /** @param array<string, mixed> $row */
    private function statusOf(array $row): string
    {
        return $row['status'] === 'valid' && $row['valid_until'] !== null && (int)$row['valid_until'] < $this->node->clock->now() ? 'expired' : $row['status'];
    }

    /** Hat ein Teilnehmer gerade einen gültigen Nachweis dieser Art von diesem Staat? */
    public function holds(State $state, string $subjectId, string $kind, ?string $issuerId = null): bool
    {
        $now = $this->node->clock->now();
        $where = "state_id = ? AND subject_id = ? AND kind = ? AND status = 'valid' AND valid_from <= ? AND (valid_until IS NULL OR valid_until >= ?)" . ($issuerId === null ? '' : ' AND issuer_id = ?');
        foreach ($this->node->db->all("SELECT id, issuer_id, side FROM {credential} WHERE {$where} ORDER BY issued_at DESC LIMIT 1000", [$state->id, $subjectId, $kind, $now, $now, ...($issuerId === null ? [] : [$issuerId])]) as $row) {
            $jws = $this->node->db->value('SELECT jws FROM {credential} WHERE state_id = ? AND id = ? AND issuer_id = ? AND side = ?', [$state->id, $row['id'], $row['issuer_id'], $row['side']]);
            // Bei der Aufnahme war der Schlüssel vielleicht noch unbekannt.
            if ($jws !== null && $this->isGenuine(Jws::parse($jws, Jws::CREDENTIAL))) {
                return true;
            }
        }

        return false;
    }

    private function isGenuine(Jws $jws): bool
    {
        try {
            $issuer = $this->node->discovery()->known($jws->signer()) ?? throw new ProtocolError('unknown_key', 'Der Aussteller ist nicht bekannt.');
            $issuer->keys->check($jws, Clock::parse($jws->payload['issuedAt'] ?? null));

            return true;
        } catch (ProtocolError) {
            return false;
        }
    }
}
