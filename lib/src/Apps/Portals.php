<?php

declare(strict_types=1);

namespace MuLink\Apps;

use MuLink\Crypto\Jws;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Authority;
use MuLink\Identity\Entity;
use MuLink\Modules\Areas;
use MuLink\Node;
use MuLink\Services\Alert;
use MuLink\Storage\Like;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Eigene Portale eines Staates: Das Portal führt Bürger und Ausweise, µLink trägt nach außen, was andere Staaten wissen müssen.
 *
 * Nummern gehören der Behörde, für die eine Anwendung handelt. Bekommt sie später eine neue Anwendung, arbeitet diese damit weiter.
 */
final class Portals
{
    public const LINKS = ['asked' => 'Wartet auf Zustimmung', 'linked' => 'Verknüpft', 'declined' => 'Abgelehnt', 'ended' => 'Beendet'];

    /** Wer Nein gesagt hat, wird so lange nicht wieder gefragt */
    private const AGAIN = 30 * 86400;

    /** So beginnt der Schlüssel einer Absage, deren Nummer das Portal inzwischen für jemand anderen verwendet */
    private const PAST = 'past:';

    /** Zeichen in einer Nummer des Portals */
    public const MAX_NUMBER = 80;

    private const DAY = 86400;

    public function __construct(private readonly Node $node)
    {
        $node->listen('entity.changed', $this->onFigure(...));
        $node->alerts()->source($this->alerts(...));
    }

    // Personen

    /**
     * Nur ein gekennzeichnetes Portal wendet sich an Figuren. Sonst könnte jede Anwendung unter dem Namen einer Behörde fragen.
     *
     * @param array<string, mixed> $app
     */
    public function requirePortal(State $state, array $app): void
    {
        if (!$this->node->apps()->get($state, (string)$app['id'])['portal']) {
            throw new ProtocolError('not_allowed', 'Diese Anwendung ist kein Portal des Staates. Ein Betreiber kann sie unter „Anwendungen“ als Portal kennzeichnen.');
        }
    }

    /** Fragt eine Figur, ob das Portal sie unter seiner Nummer führen darf. @return array<string, mixed> */
    public function ask(State $state, Actor $actor, string $number, Entity $figure): array
    {
        $owner = self::owner($actor);
        $this->checkFigure($state, $figure);
        $asked = false;
        $row = $this->node->db->transaction(function () use ($state, $actor, $owner, $number, $figure, &$asked): array {
            $row = $this->locked($owner, $number);
            if ($row !== null && $row['entity_id'] === $figure->id && ($row['status'] === 'asked' || $row['status'] === 'linked' || $this->isRefused($row))) {
                return $row;
            }
            $this->checkFree($owner, $figure, $row);
            $asked = true;

            return $this->write($state, $owner, $number, $figure, 'asked', 'portal', $actor->label, $row);
        });
        if ($asked) {
            $this->node->notifications()->entity(
                $figure->id,
                'portal',
                "„{$actor->label}“ möchte {$figure->name} verknüpfen",
                "{$owner->name} führt dort die Nummer {$number}. Mit deiner Zustimmung bekommt die Figur Nachweise von dort. Von deinem Konto erfährt das Portal nichts.",
                'figuren/' . $figure->id
            );
            $this->node->flush();
        }

        return $row;
    }

    /**
     * Verknüpft eine Figur, die sich gerade im Portal angemeldet hat. Der Ausweis der Anmeldung trägt die Unterschrift dieses Staates
     * und nennt den Dienst, für den er gilt. Einen fremden kann das Portal deshalb nicht verwenden.
     *
     * @return array<string, mixed>
     */
    public function prove(State $state, Actor $actor, string $number, string $idToken): array
    {
        $owner = self::owner($actor);
        $wrong = static fn (string $why): ProtocolError => new ProtocolError('not_allowed', $why, ['field' => 'login']);
        try {
            $jws = Jws::parse($idToken, 'JWT');
            $c = $jws->payload;
            $issuedAt = \is_int($c['iat'] ?? null) ? $c['iat'] : 0;
            $this->node->discovery()->get($state->id)->keys->check($jws, $issuedAt, true);
        } catch (ProtocolError) {
            throw $wrong('Der Ausweis der Anmeldung ist ungültig.');
        }
        $now = $this->node->clock->now();
        if (($c['iss'] ?? null) !== $this->node->login()->issuer($state) || $issuedAt > $now + 600 || !\is_int($c['exp'] ?? null) || $c['exp'] < $now - 600) {
            throw $wrong('Der Ausweis der Anmeldung ist abgelaufen. Er gilt nur kurz nach der Anmeldung.');
        }
        if (!\is_string($c['aud'] ?? null) || !\in_array(self::host($c['aud']), $this->hosts($state, $owner), true)) {
            throw $wrong('Der Ausweis gilt für einen anderen Dienst. Er muss für die Adresse des Portals ausgestellt sein.');
        }
        $figure = (\is_string($c['sub'] ?? null) ? $this->node->entities()->findLocal($c['sub']) : null) ?? throw $wrong('Der Ausweis nennt keine Figur dieses Staates.');
        $ended = $this->node->db->value("SELECT 1 FROM {portal_person} WHERE owner_id = ? AND entity_id = ? AND at >= ? AND (status = 'declined' OR (status = 'ended' AND origin <> 'portal')) LIMIT 1", [$owner->id, $figure->id, $issuedAt]);
        if ($ended !== null) {
            throw $wrong('Die Verknüpfung endete erst nach dieser Anmeldung. Nötig ist eine neue.');
        }

        $row = $this->link($state, $owner, $number, $figure, 'login', $actor->label, $fresh);
        if ($fresh) {
            $this->notify($row);
        }

        return $row;
    }

    /**
     * Die Spielleitung verknüpft selbst, etwa beim ersten Abgleich. Entweder gelten alle Paare oder keines.
     *
     * @param list<array{string, Entity}> $pairs Nummer und Figur
     * @return array<int, string> Fehler je Paar
     */
    public function assign(State $state, Entity $owner, string $label, array $pairs): array
    {
        $new = $errors = [];
        try {
            $this->node->db->transaction(function () use ($state, $owner, $label, $pairs, &$new, &$errors): void {
                $new = $errors = [];
                foreach ($pairs as $i => [$number, $figure]) {
                    try {
                        $row = $this->link($state, $owner, self::number($number), $figure, 'gamemaster', $label, $fresh);
                        if ($fresh) {
                            $new[] = $row;
                        }
                    } catch (ProtocolError $e) {
                        $errors[$i] = $e->getMessage();
                    }
                }
                if ($errors !== []) {
                    throw new ProtocolError('invalid_data', 'Übernommen ist noch nichts.');
                }
            });
        } catch (ProtocolError $e) {
            if ($errors === []) {
                throw $e;
            }

            return $errors;
        }
        \array_map($this->notify(...), $new);
        $this->node->flush();

        return [];
    }

    /** Die Figur antwortet auf eine Anfrage. */
    public function answer(State $state, Entity $figure, string $id, bool $agrees): void
    {
        $this->node->db->transaction(function () use ($state, $figure, $id, $agrees): void {
            $row = $this->ofId($state, $id);
            if ($row['entity_id'] !== $figure->id || $row['status'] !== 'asked') {
                throw new UserError('Diese Anfrage ist nicht mehr offen.');
            }
            $this->set($state, $row, $agrees ? 'linked' : 'declined', 'figure');
        });
    }

    /** @param string $by figure, gamemaster oder portal */
    public function end(State $state, string $id, string $by): void
    {
        $this->node->db->transaction(function () use ($state, $id, $by): void {
            $row = $this->ofId($state, $id);
            if ($row['status'] === 'linked' || $row['status'] === 'asked') {
                $this->set($state, $row, 'ended', $by);
            }
        });
    }

    /** @param-out bool $fresh Die Verknüpfung ist neu @return array<string, mixed> */
    private function link(State $state, Entity $owner, string $number, Entity $figure, string $by, string $label, ?bool &$fresh = null): array
    {
        $this->checkFigure($state, $figure);
        $fresh = false;

        return $this->node->db->transaction(function () use ($state, $owner, $number, $figure, $by, $label, &$fresh): array {
            $row = $this->locked($owner, $number);
            if ($row !== null && $row['entity_id'] === $figure->id && $row['status'] === 'linked') {
                return $row;
            }
            $this->checkFree($owner, $figure, $row, true);
            $fresh = true;
            $row = $this->write($state, $owner, $number, $figure, 'linked', $by, $label, $row);
            $this->tell($state, $row, 'person.linked');

            return $row;
        });
    }

    /** @param array<string, mixed> $row */
    private function notify(array $row): void
    {
        $this->node->notifications()->entity(
            $row['entity_id'],
            'portal',
            "„{$row['label']}“ ist mit {$this->node->entities()->name($row['entity_id'])} verknüpft",
            ($row['origin'] === 'login' ? 'Du hast dich dort angemeldet.' : 'Das hat die Spielleitung eingetragen.') . " Nummer: {$row['number']}. Auf der Seite der Figur kannst du die Verknüpfung beenden.",
            'figuren/' . $row['entity_id']
        );
    }

    private function checkFigure(State $state, Entity $figure): void
    {
        if ($figure->stateId !== $state->id || !$figure->isLocal) {
            throw new ProtocolError('unknown_recipient', 'Verknüpfen lassen sich nur Figuren dieses Staates.', ['field' => 'figure']);
        }
        if ($figure->kind !== 'person') {
            throw new ProtocolError('invalid_data', "„{$figure->name}“ ist keine Figur.", ['field' => 'figure']);
        }
        if ($figure->status !== 'active') {
            throw new ProtocolError('unknown_recipient', "„{$figure->name}“ ist nicht mehr aktiv.", ['field' => 'figure']);
        }
    }

    /**
     * Eine Nummer gehört zu einer Figur und umgekehrt.
     *
     * @param array<string, mixed>|null $row bisheriger Stand der Nummer
     * @param bool $sure Zustimmung oder Spielleitung liegt schon vor. Dann zählen eine frühere Absage und offene Fragen nicht.
     */
    private function checkFree(Entity $owner, Entity $figure, ?array $row, bool $sure = false): void
    {
        if ($row !== null && $row['status'] === 'linked') {
            throw new ProtocolError('conflict', "Die Nummer {$row['number']} gehört schon zu einer anderen Figur. Zuerst muss diese Verknüpfung enden.", ['field' => 'number']);
        }
        foreach ($this->node->db->all('SELECT * FROM {portal_person} WHERE owner_id = ? AND entity_id = ? AND id <> ?', [$owner->id, $figure->id, $row['id'] ?? '']) as $other) {
            if ($other['status'] === 'linked' || (!$sure && $other['status'] === 'asked')) {
                $what = $other['status'] === 'linked' ? 'ist schon verknüpft' : 'hat schon eine offene Anfrage';
                throw new ProtocolError('conflict', "„{$figure->name}“ {$what}, unter der Nummer {$other['number']}.", ['field' => 'figure']);
            }
            if (!$sure && $this->isRefused($other)) {
                throw new ProtocolError('not_allowed', "„{$figure->name}“ hat abgelehnt. Eine neue Anfrage ist erst nach 30 Tagen möglich.", ['field' => 'figure']);
            }
            if ($sure && $other['status'] === 'asked') {
                $this->node->db->update('portal_person', ['status' => 'ended', 'origin' => 'portal', 'at' => $this->node->clock->now()], ['id' => $other['id']]);
            }
        }
    }

    /** @param array<string, mixed> $row */
    private function isRefused(array $row): bool
    {
        return ($row['status'] === 'declined' || ($row['status'] === 'ended' && $row['origin'] === 'figure')) && (int)$row['at'] > $this->node->clock->now() - self::AGAIN;
    }

    /** @return array<string, mixed>|null */
    private function locked(Entity $owner, string $number): ?array
    {
        $this->node->db->lock('portal:' . \substr(\hash('sha256', $owner->id), 0, 40));

        return $this->person($owner, $number);
    }

    /** @param array<string, mixed>|null $row @return array<string, mixed> */
    private function write(State $state, Entity $owner, string $number, Entity $figure, string $status, string $by, string $label, ?array $row): array
    {
        $set = ['entity_id' => $figure->id, 'status' => $status, 'origin' => $by, 'label' => \mb_substr($label, 0, 100), 'at' => $this->node->clock->now()];
        if ($row !== null && $row['entity_id'] !== $figure->id && $this->isRefused($row)) {
            // Die Absage gilt der Figur, nicht der Nummer. Sie bleibt neben der neuen Zeile stehen.
            $this->node->db->update('portal_person', ['ref' => self::PAST . $row['id']], ['id' => $row['id']]);
            $row = null;
        }
        $this->node->db->run("DELETE FROM {portal_person} WHERE owner_id = ? AND ref LIKE '" . self::PAST . "%' AND at <= ?", [$owner->id, $set['at'] - self::AGAIN]);
        if ($row !== null) {
            $this->node->db->update('portal_person', $set, ['id' => $row['id']]);
        } else {
            $row = ['id' => Codec::uuid(), 'state_id' => $state->id, 'owner_id' => $owner->id, 'ref' => self::ref($number), 'number' => $number];
            $this->node->db->insert('portal_person', $row + $set);
        }

        return $set + $row;
    }

    /** @param array<string, mixed> $row */
    private function set(State $state, array $row, string $status, string $by): void
    {
        $row = ['status' => $status, 'origin' => $by, 'at' => $this->node->clock->now()] + $row;
        $this->node->db->update('portal_person', ['status' => $status, 'origin' => $by, 'at' => $row['at']], ['id' => $row['id']]);
        $this->tell($state, $row, 'person.' . $status);
    }

    /** @param array<string, mixed> $row */
    private function tell(State $state, array $row, string $topic): void
    {
        $this->node->stream()->add($state, $topic, [$row['owner_id']], $this->view($row));
    }

    /** Name, Titel und Stand einer Figur ändern sich in µLink. Das Portal erfährt davon, solange die Verknüpfung besteht. @param array<string, mixed> $e */
    private function onFigure(array $e): void
    {
        foreach ($this->node->db->all("SELECT * FROM {portal_person} WHERE entity_id = ? AND status = 'linked'", [$e['entity']]) as $row) {
            $this->tell($this->node->states()->get($row['state_id']), $row, 'person.changed');
        }
    }

    /** @return array<string, mixed>|null */
    public function person(Entity $owner, string $number): ?array
    {
        return $this->node->db->one('SELECT * FROM {portal_person} WHERE owner_id = ? AND ref = ?', [$owner->id, self::ref($number)]);
    }

    /** @return array<string, mixed> */
    private function ofId(State $state, string $id): array
    {
        return $this->node->db->one('SELECT * FROM {portal_person} WHERE state_id = ? AND id = ?', [$state->id, $id]) ?? throw UserError::notFound('Diese Verknüpfung');
    }

    /** @param string $number nur diese Nummer @return list<array<string, mixed>> */
    public function persons(Entity $owner, int $limit, int $offset = 0, string $search = '', string $number = ''): array
    {
        return $this->node->db->all(
            'SELECT p.*, e.name AS figure FROM {portal_person} p JOIN {entity} e ON e.id = p.entity_id WHERE p.owner_id = ? AND p.ref NOT LIKE \'' . self::PAST . '%\'' . ($number === '' ? '' : ' AND p.ref = ?') . ($search === '' ? '' : " AND (LOWER(p.number) LIKE ? ESCAPE '!' OR LOWER(e.name) LIKE ? ESCAPE '!')")
            . " ORDER BY p.ref LIMIT {$limit} OFFSET {$offset}",
            [$owner->id, ...($number === '' ? [] : [self::ref($number)]), ...($search === '' ? [] : [Like::contains($search), Like::contains($search)])]
        );
    }

    /** Offene Anfragen und Verknüpfungen einer Figur. @return list<array<string, mixed>> */
    public function ofFigure(string $entityId): array
    {
        return $this->node->db->all("SELECT p.*, o.name AS owner FROM {portal_person} p JOIN {entity} o ON o.id = p.owner_id WHERE p.entity_id = ? AND p.status IN ('asked', 'linked') ORDER BY p.at DESC", [$entityId]);
    }

    /** @return array{linked: int, asked: int} */
    public function counts(Entity $owner): array
    {
        $rows = \array_column($this->node->db->all("SELECT status, COUNT(*) AS n FROM {portal_person} WHERE owner_id = ? GROUP BY status", [$owner->id]), 'n', 'status');

        return ['linked' => (int)($rows['linked'] ?? 0), 'asked' => (int)($rows['asked'] ?? 0)];
    }

    /** Fassung für die Schnittstelle. @param array<string, mixed> $row @return array<string, mixed> */
    public function view(array $row): array
    {
        $figure = $this->node->entities()->local($row['entity_id']);

        return ['number' => $row['number'], 'link' => $row['status'], 'by' => $row['origin'], 'since' => $this->node->clock->iso((int)$row['at']), 'figure' => $figure->reference(), 'figureStatus' => $figure->status];
    }

    // Nachweise

    /**
     * Bringt einen Nachweis auf den Stand des Portals. Derselbe Aufruf noch einmal ändert nichts.
     *
     * @param array{number: string, version: ?int, status: string, reason: string, complete: bool, content: array<string, mixed>|null} $item
     *        content: issuer, subject, kind, title, claims, validFrom, validUntil. Ohne Inhalt ändert sich nur der Status.
     *        complete: Der Aufruf nannte alle Angaben. Bei einem Widerruf werden sie nicht gebraucht und nicht geprüft.
     * @return array{number: string, id: ?string, status: string, version: ?int, change: string}
     */
    public function credential(State $state, Actor $actor, array $item): array
    {
        $owner = self::owner($actor);

        return $this->node->db->transaction(function () use ($state, $actor, $owner, $item): array {
            ['number' => $number, 'version' => $version, 'status' => $status, 'content' => $content] = $item;
            $this->node->db->lock('portal:' . \substr(\hash('sha256', $owner->id), 0, 40));
            $key = ['owner_id' => $owner->id, 'ref' => self::ref($number)];
            $row = $this->node->db->one('SELECT * FROM {portal_credential} WHERE owner_id = ? AND ref = ?', \array_values($key));
            if ($row === null && $status === 'revoked' && $item['complete']) {
                // Was schon vor dem ersten Abgleich widerrufen war, kennt draußen niemand.
                return ['number' => $number, 'id' => null, 'status' => 'revoked', 'version' => $version, 'change' => 'none'];
            }
            if ($row === null && $content === null) {
                throw new ProtocolError('not_found', "Unter der Nummer {$number} gibt es noch keinen Nachweis. Zum Ausstellen fehlen die Angaben.", ['field' => 'number']);
            }
            $now = $row === null ? null : $this->node->credentials()->get($state, $row['credential_id'], 'issued')['status'];
            // Ein abgelaufener Nachweis ist weder ausgesetzt noch widerrufen.
            $now = $now === 'expired' ? 'valid' : $now;
            $result = static fn (string $id, string $is, ?int $v, string $change): array => ['number' => $number, 'id' => $id, 'status' => $is, 'version' => $v, 'change' => $change];
            $known = $row === null || $row['version'] === null ? null : (int)$row['version'];
            if ($version !== null && $known !== null && $version < $known) {
                return $result($row['credential_id'], $now, $known, 'outdated');
            }
            $newer = $version !== null && $row !== null && ($known === null || $version > $known);
            if ($row !== null) {
                $this->node->authority()->require($actor, $row['issuer_id'], 'credential.issue');
            }
            if ($status === 'revoked') {
                if ($now !== 'revoked') {
                    $this->node->credentials()->setStatus($state, $row['credential_id'], 'revoked', $item['reason']);
                }
                $this->node->db->update('portal_credential', ['version' => $version ?? $known], $key);

                return $result($row['credential_id'], 'revoked', $version ?? $known, $now === 'revoked' ? 'none' : 'status');
            }
            $digest = $content === null ? $row['digest'] : self::digest($content);
            $id = $row['credential_id'] ?? '';
            $change = 'none';
            if ($row === null || $digest !== $row['digest'] || $now === 'revoked') {
                if ($now === 'revoked' && !$newer) {
                    throw new ProtocolError('conflict', "Der Nachweis {$number} ist widerrufen. Ein Widerruf ist endgültig. Neu ausstellen lässt er sich nur mit einer höheren version.", ['field' => 'status']);
                }
                if ($content === null) {
                    throw new ProtocolError('invalid_data', "Zum Erneuern von {$number} fehlen die Angaben.", ['field' => 'kind']);
                }
                $id = $this->issue($state, $actor, $content);
                if ($row !== null && $now !== 'revoked') {
                    $this->node->credentials()->setStatus($state, $row['credential_id'], 'revoked', 'Ersetzt durch eine neue Ausfertigung.');
                }
                $change = $row === null ? 'issued' : 'renewed';
                $now = 'valid';
            }
            if ($now !== $status) {
                $this->node->credentials()->setStatus($state, $id, $status, $item['reason']);
                $change = $change === 'none' ? 'status' : $change;
            }
            $set = ['credential_id' => $id, 'issuer_id' => $content['issuer'] ?? $row['issuer_id'], 'version' => $version ?? $known, 'digest' => $digest, 'at' => $this->node->clock->now()];
            if ($row === null) {
                $this->node->db->insert('portal_credential', $key + ['state_id' => $state->id, 'number' => $number] + $set);
            } elseif ($change !== 'none' || $newer) {
                $this->node->db->update('portal_credential', $set, $key);
            }

            return $result($id, $status, $version ?? $known, $change);
        });
    }

    /** @param array<string, mixed> $content */
    private function issue(State $state, Actor $actor, array $content): string
    {
        $subject = $this->node->entities()->resolve($content['subject']);
        if ($subject->status !== 'active') {
            throw new ProtocolError('unknown_recipient', "„{$subject->name}“ ist nicht mehr aktiv.", ['field' => 'person']);
        }

        return $this->node->credentials()->issue($state, $actor, $this->node->entities()->local($content['issuer']), $subject, $content['kind'], $content['title'], $content['claims'], $content['validUntil'], $content['validFrom']);
    }

    /** Figur hinter einer Nummer des Portals. Ohne Verknüpfung stellt es niemandem etwas aus. */
    public function holder(Entity $owner, string $number): string
    {
        $row = $this->person($owner, $number);
        if (($row['status'] ?? '') !== 'linked') {
            throw new ProtocolError('unknown_recipient', "Die Person {$number} ist mit keiner Figur verknüpft.", ['field' => 'person', 'link' => $row['status'] ?? 'none']);
        }

        return $row['entity_id'];
    }

    /** Lädt einen Nachweis nach dem anderen, denn jeder kann viele Angaben haben. @return \Generator<int, array<string, mixed>> */
    public function credentials(State $state, Entity $owner, int $limit, int $offset = 0, string $number = ''): \Generator
    {
        $rows = $this->node->db->all(
            'SELECT * FROM {portal_credential} WHERE owner_id = ?' . ($number === '' ? '' : ' AND ref = ?') . " ORDER BY ref LIMIT {$limit} OFFSET {$offset}",
            [$owner->id, ...($number === '' ? [] : [self::ref($number)])]
        );

        foreach ($rows as $row) {
            $credential = $this->node->credentials()->get($state, $row['credential_id'], 'issued');

            yield [
                'number' => $row['number'], 'id' => $row['credential_id'], 'status' => $credential['status'], 'version' => $row['version'] === null ? null : (int)$row['version'], 'kind' => $credential['kind'], 'title' => $credential['title'],
                'subject' => $credential['subject'], 'validUntil' => $credential['content']['validUntil'] ?? null, 'code' => $credential['jws'],
            ];
        }
    }

    /** Nummer des Portals zu einem Nachweis, solange dort eine Anwendung läuft, die ihn führt. */
    public function numberOf(State $state, string $credentialId): ?string
    {
        $row = $this->node->db->one('SELECT * FROM {portal_credential} WHERE state_id = ? AND credential_id = ?', [$state->id, $credentialId]);

        return $row !== null && $this->node->apps()->handling($state, $row['issuer_id'], 'credential.issue') !== null ? $row['number'] : null;
    }

    // Anschluss

    /** Aktive Portale, die einen Bereich führen können. @return list<array<string, mixed>> */
    public function appsFor(State $state, string $area): array
    {
        return $this->able($state, $area, \array_filter($this->node->apps()->list($state), static fn (array $app): bool => $app['portal']));
    }

    /**
     * Anwendungen aus älteren Fassungen tragen noch keine Kennzeichnung. Portal bleibt, worauf ein Bereich zeigt: über den Host der
     * Meldungen oder den Namen. Passt nichts davon, zählt eine Anwendung nur, wenn sie die einzige mit eigens gewählten Befugnissen ist.
     * Bleibt es unklar, entscheidet ein Betreiber.
     *
     * @param list<array<string, mixed>> $apps alle Anwendungen des Staates
     */
    public function adopt(State $state, array $apps): void
    {
        $portals = $served = $unclear = [];
        foreach (\array_keys($this->node->areas()->all()) as $area) {
            $target = $this->node->areas()->portal($state, $area);
            if ($target === null) {
                continue;
            }
            $able = $this->able($state, $area, \array_filter($apps, static fn (array $app): bool => \in_array($app['entity_kind'], Entity::AUTHORITIES, true)));
            $named = \array_filter($able, static fn (array $app): bool => self::host((string)$app['webhook_url']) === self::host($target['url']) || \mb_strtolower($app['name']) === \mb_strtolower($target['title']));
            $chosen = \array_filter($able, static fn (array $app): bool => !\in_array('*', $app['scopes'], true));
            $found = $named ?: (\count($chosen) === 1 ? $chosen : []);
            $portals += \array_column($found, 'id', 'id');
            if ($found !== []) {
                $served[$target['url']] = true;
            } elseif ($able !== []) {
                $unclear[$target['url']] = true;
            }
        }
        $changed = 0;
        foreach ($apps as $app) {
            $changed += $this->node->db->run('UPDATE {app} SET portal = ? WHERE id = ? AND portal IS NULL', [isset($portals[$app['id']]) ? 1 : 0, $app['id']]);
        }
        if ($changed > 0 && \array_diff_key($unclear, $served) !== []) {
            $this->node->notifications()->operators(
                $state->id,
                'Bitte kennzeichne dein Portal',
                'Seit dieser Aktualisierung führt nur noch ein gekennzeichnetes Portal Bereiche deines Staates. Bei mindestens einem Bereich ist unklar, welche Anwendung das Portal ist. Öffne sie und kreuze „Eigenes Portal des Staates“ an. Bis dahin bearbeiten deine Behörden neue Anträge hier.',
                'anwendungen'
            );
        }
    }

    /**
     * Aktive Anwendungen mit den Befugnissen für einen Bereich.
     *
     * @param array<array<string, mixed>> $apps
     * @return list<array<string, mixed>>
     */
    private function able(State $state, string $area, array $apps): array
    {
        $scopes = $this->scopes($state, $area);

        return \array_values(\array_filter(
            $apps,
            static fn (array $app): bool => (bool)$app['active'] && (!$app['read_only'] || $area === 'mail') && \array_filter($scopes, static fn (string $scope): bool => Authority::covers($app['scopes'], $scope)) !== []
        ));
    }

    /** Befugnisse, die ein Portal für einen Bereich braucht. @return list<string> */
    private function scopes(State $state, string $area): array
    {
        $spec = $this->node->areas()->all()[$area];
        $scopes = [...$spec['scopes'] ?? [], ...(isset($spec['kinds']) ? ['credential.issue'] : [])];
        foreach ($spec['types'] ?? [] as $type) {
            \array_push($scopes, "{$type}.*", ...\array_map(static fn (string $action): string => "{$type}.{$action}", \array_keys($this->node->definitions()->get($type)->actions())));
        }

        return \array_values(\array_intersect($scopes, \array_keys($this->node->authority()->scopes($state))));
    }

    /**
     * Vorschlag für den Zugang eines Portals: nur, was die Bereiche brauchen, die es führt.
     *
     * @return array{name: string, entity: string, scopes: list<string>, topics: list<string>}|null
     */
    public function proposal(State $state, string $area): ?array
    {
        $areas = $this->node->areas();
        $portal = isset($areas->all()[$area]) ? $areas->portal($state, $area) : null;
        if ($portal === null) {
            return null;
        }
        $scopes = $topics = [];
        $entity = '';
        foreach ($areas->all() as $key => $spec) {
            if ($areas->portal($state, $key) !== $portal) {
                continue;
            }
            $types = $spec['types'] ?? [];
            \array_push($scopes, ...\array_map(static fn (string $type): string => $type . '.*', $types), ...($spec['scopes'] ?? []), ...(isset($spec['kinds']) ? ['credential.issue'] : []));
            \array_push($topics, ...\array_map(static fn (string $type): string => 'case.' . $type, $types), ...(isset($spec['kinds']) ? ['person.*'] : []), ...($key === 'mail' ? ['mail.received'] : []));
            foreach ($this->node->offers()->list($state) as $offer) {
                $entity = $entity === '' && \in_array($offer['type'], $types, true) ? $offer['institution_id'] : $entity;
            }
        }

        return ['name' => $portal['title'], 'entity' => $entity, 'scopes' => \array_values(\array_unique($scopes)), 'topics' => \array_values(\array_unique($topics))];
    }

    /**
     * Was mit der Verbindung zu einem Portal nicht stimmt.
     *
     * @param array<string, mixed> $app
     */
    public function trouble(array $app): ?string
    {
        if ($app['webhook_error'] !== null) {
            return "Die Adresse für Meldungen antwortet nicht: {$app['webhook_error']}";
        }
        // Mit einer Adresse für Meldungen muss sich das Portal nicht von selbst melden.
        if ($app['webhook_url'] !== null || (int)($app['last_used_at'] ?? $app['created_at']) > $this->node->clock->now() - self::DAY) {
            return null;
        }

        return $app['last_used_at'] === null ? 'Das Portal hat sich noch nie gemeldet.' : 'Das Portal hat sich seit dem ' . \gmdate('d.m.Y', (int)$app['last_used_at']) . ' nicht gemeldet.';
    }

    /** @return list<Alert> */
    private function alerts(State $state): array
    {
        $apps = [];
        foreach ($this->node->areas()->all() as $area => $spec) {
            if ($this->node->areas()->isPortal($state, $area)) {
                $apps += \array_column($this->appsFor($state, $area), null, 'id');
            }
        }
        $alerts = [];
        foreach ($apps as $app) {
            $trouble = $this->trouble($app);
            // Ein einzelner Aussetzer ist kein Ausfall. Die Zustellung versucht es erst nach Minuten wieder.
            if ($trouble !== null && ($app['webhook_error'] === null || (int)$app['webhook_failures'] >= 3)) {
                $alerts[] = new Alert(
                    'portal.down:' . $app['id'],
                    'warning',
                    "„{$app['name']}“ ist nicht erreichbar",
                    $trouble . ' µLink zeigt den letzten Stand. Sobald das Portal wieder antwortet, holt es alles nach.',
                    'anwendungen/' . $app['id'],
                    'Anwendung ansehen',
                    null,
                    technical: true
                );
            }
        }

        return $alerts;
    }

    /** Gehört diese Adresse zu einem Portal des Staates? */
    public function isOwn(State $state, string $host): bool
    {
        return \in_array(\strtolower($host), $this->hosts($state, null), true);
    }

    /** Hosts der eigenen Portale: aus den Bereichen und aus den Adressen für Meldungen gekennzeichneter Portale. @return list<string> */
    private function hosts(State $state, ?Entity $owner): array
    {
        $hosts = [];
        foreach (\array_keys($this->node->areas()->all()) as $area) {
            $hosts[] = self::host($this->node->areas()->portal($state, $area)['url'] ?? '');
        }
        foreach ($this->node->apps()->list($state) as $app) {
            $covers = $app['portal'] && (bool)$app['active'] && Authority::covers($app['scopes'], 'credential.issue') && ($owner === null || $app['entity_id'] === $owner->id);
            $hosts[] = $covers ? self::host((string)$app['webhook_url']) : '';
        }

        return \array_values(\array_unique(\array_filter($hosts, static fn (string $h): bool => $h !== '')));
    }

    private static function host(string $url): string
    {
        return \strtolower((string)\parse_url($url, \PHP_URL_HOST));
    }

    // Werkzeug

    public static function owner(Actor $actor): Entity
    {
        return $actor->entity ?? throw new \LogicException('Nur Anwendungen führen Nummern.');
    }

    /** Eigene Nummer des Portals, etwa `B-104` oder `PA 2027/0012`. */
    public static function number(mixed $value, string $field = 'number'): string
    {
        $value = \is_string($value) ? \trim($value) : '';
        if ($value === '' || \mb_strlen($value) > self::MAX_NUMBER || \preg_match('/^[^\p{C}\p{Z}](?:[^\p{C}]*[^\p{C}\p{Z}])?$/u', $value) !== 1) {
            throw new ProtocolError('invalid_data', 'Eine Nummer hat 1 bis ' . self::MAX_NUMBER . ' sichtbare Zeichen.', ['field' => $field]);
        }

        return $value;
    }

    /** Schlüssel zu einer Nummer. Datenbanken vergleichen Groß- und Kleinschreibung verschieden, Prüfsummen überall gleich. */
    private static function ref(string $number): string
    {
        return \hash('sha256', $number);
    }

    /** @param array<string, mixed> $content */
    private static function digest(array $content): string
    {
        \ksort($content['claims']);
        \ksort($content);

        return \hash('sha256', Codec::json($content));
    }
}
