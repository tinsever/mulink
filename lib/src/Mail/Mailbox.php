<?php

declare(strict_types=1);

namespace MuLink\Mail;

use MuLink\Cases\Cases;
use MuLink\Cases\Fields;
use MuLink\Federation\Profile;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Storage\Like;
use MuLink\Storage\Portions;
use MuLink\Support\Clock;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Persönliche und amtliche Post zwischen Teilnehmern.
 */
final class Mailbox
{
    public const FOLDERS = ['inbox' => 'Posteingang', 'sent' => 'Gesendet', 'archive' => 'Archiv', 'trash' => 'Papierkorb'];

    private const SHORT = "id, state_id, entity_id, folder, mail_id, origin, thread_id, subject, sender, CASE WHEN folder = 'sent' THEN recipients ELSE '[]' END AS recipients, "
        . 'SUBSTR(body, 1, 300) AS body, attachments, official, reply_to, sent_at, read_at, message_id, delivery';

    /** Umfang für `Portions::read()` */
    private const SIZE = 'id, LENGTH(body) + LENGTH(recipients) + LENGTH(attachments) AS size';

    public function __construct(private readonly Node $node)
    {
        $node->messenger()->on('mail.send', $this->onMail(...));
        $node->messenger()->onOutcome('mail.send', $this->onOutcome(...));
    }

    /**
     * @param list<Entity> $recipients
     * @param list<array<string, mixed>> $attachments mit Inhalt
     */
    public function send(State $state, Actor $actor, Entity $from, array $recipients, string $subject, string $text, array $attachments = [], ?string $replyTo = null, ?string $mailId = null): int
    {
        $this->node->states()->requireHere($state);
        $this->node->areas()->require($state, 'mail');
        $authority = $this->node->authority()->require($actor, $from->id, 'mail.send');
        $subject = \trim($subject);
        if ($recipients === []) {
            throw new UserError('Bitte gib mindestens einen Empfänger an.', 'to');
        }
        if (\count($recipients) > 50) {
            throw new UserError('Eine Nachricht geht an höchstens 50 Empfänger.', 'to');
        }
        if ($subject === '' || \mb_strlen($subject) > 200) {
            throw new UserError('Bitte gib einen Betreff mit höchstens 200 Zeichen an.', 'subject');
        }
        if (\trim($text) === '' || \mb_strlen($text) > 100000) {
            throw new UserError('Bitte schreib eine Nachricht mit höchstens 100.000 Zeichen.', 'text');
        }
        if ($replyTo !== null && !Codec::isUuid($replyTo)) {
            throw new UserError('replyTo muss die Kennung (UUID) der beantworteten Post sein.', 'replyTo');
        }
        $byState = [];
        foreach ($recipients as $recipient) {
            if ($recipient->stateId !== $state->id) {
                $this->node->peers()->requireConnected($state, $recipient->stateId);
                if (!$this->node->peers()->offers($recipient->stateId, 'mail')) {
                    throw new UserError($this->node->discovery()->name($recipient->stateId) . ' nimmt keine Post an.', 'to');
                }
            } elseif (!$this->node->areas()->readsMail($state, $recipient->id)) {
                throw new UserError("„{$recipient->name}“ liest hier keine Post. Die Post läuft in diesem Staat über ein eigenes Portal.", 'to');
            }
            $byState[$recipient->stateId][$recipient->id] = $recipient;
        }
        $id = $mailId ?? Codec::uuid();
        $sent = $this->node->db->value("SELECT id FROM {mail} WHERE entity_id = ? AND folder = 'sent' AND mail_id = ?", [$from->id, $id]);
        if ($sent !== null) {
            return (int)$sent;
        }
        $official = $from->kind !== 'person' && $from->kind !== 'player';
        $sender = $from->reference();
        if ($official || $actor->kind !== 'figure') {
            $sender['actor'] = $actor->signature($authority);
        }
        $thread = $replyTo === null ? $id : ($this->node->db->value('SELECT thread_id FROM {mail} WHERE entity_id = ? AND mail_id = ?', [$from->id, $replyTo]) ?? $id);
        $mail = [
            'id' => $id, 'thread' => $thread, 'from' => $sender, 'to' => \array_map(static fn (Entity $e): array => $e->reference(), \array_values($recipients)), 'subject' => $subject, 'text' => $text,
            'official' => $official, 'sentAt' => $this->node->clock->iso(),
        ];
        if ($replyTo !== null) {
            $mail['replyTo'] = $replyTo;
        }
        if ($attachments !== []) {
            $mail['attachments'] = Fields::files($attachments);
        }
        $payer = $this->node->quotas()->payer($actor, $from);
        // Der Text liegt bei jedem Empfänger, ein Anhang nur einmal je Staat.
        $size = \strlen($text) * (\count($recipients) + 1) + (int)\array_sum(\array_column($mail['attachments'] ?? [], 'size')) * \count($byState);
        $rowId = $this->node->db->transaction(function () use ($state, $from, $mail, $byState, $payer, $size, $recipients, $attachments): int {
            $this->node->quotas()->spend($payer, ['mails' => 1, 'recipients' => \count($recipients), 'files' => \count($attachments), 'data' => $size]);
            $delivery = [];
            foreach ($byState as $stateId => $entities) {
                if ($stateId === $state->id) {
                    foreach ($entities as $entity) {
                        $this->store($state, $entity->id, 'inbox', $mail, null);
                    }
                    $delivery[$stateId] = 'delivered';
                } else {
                    $this->node->messenger()->send($state, $stateId, 'mail.send', ['mail' => $mail, 'recipients' => \array_keys($entities)], 'mail:' . $mail['id']);
                    $delivery[$stateId] = 'queued';
                }
            }

            return $this->store($state, $from->id, 'sent', $mail, null, $delivery);
        });
        $this->node->flush();

        return $rowId;
    }

    /**
     * @param array<string, mixed> $mail
     * @param array<string, string>|null $delivery
     */
    private function store(State $state, string $entityId, string $folder, array $mail, ?string $messageId, ?array $delivery = null): int
    {
        $files = $this->node->blobs()->strip($mail['attachments'] ?? []);
        $origin = Entity::stateOf($mail['from']['id']);
        $known = $this->node->db->value('SELECT id FROM {mail} WHERE entity_id = ? AND origin = ? AND mail_id = ? AND ' . ($folder === 'sent' ? "folder = 'sent'" : "folder <> 'sent'"), [$entityId, $origin, $mail['id']]);
        if ($known !== null) {
            return (int)$known;
        }
        $id = $this->node->db->insert('mail', [
            'state_id' => $state->id, 'entity_id' => $entityId, 'folder' => $folder, 'mail_id' => $mail['id'], 'origin' => $origin, 'thread_id' => $mail['thread'], 'subject' => $mail['subject'], 'sender' => $mail['from'],
            'recipients' => $mail['to'], 'body' => $mail['text'], 'attachments' => $files === [] ? '[]' : $files, 'official' => $mail['official'], 'reply_to' => $mail['replyTo'] ?? null,
            'sent_at' => Clock::parse($mail['sentAt']), 'read_at' => $folder === 'sent' ? $this->node->clock->now() : null, 'message_id' => $messageId, 'delivery' => $delivery,
        ]);
        if ($folder === 'inbox') {
            $this->node->notifications()->entity($entityId, 'mail', 'Neue Post: ' . $mail['from']['name'], $mail['subject'], 'post/' . $id);
            foreach ($this->node->authority()->holdersOf($entityId, 'mail.send') as $holder) {
                $this->node->notifications()->entity($holder, 'mail', 'Amtliche Post: ' . $mail['from']['name'], $mail['subject'], 'post/' . $id);
            }
            $this->node->stream()->add($state, 'mail.received', [$entityId], [
                'mail' => $mail['id'], 'to' => $entityId, 'from' => $mail['from'], 'subject' => $mail['subject'], 'text' => $mail['text'], 'official' => $mail['official'], 'attachments' => $files,
            ]);
        }

        return $id;
    }

    /** @param array<string, mixed> $message */
    private function onMail(State $state, Profile $peer, array $message): array
    {
        $this->node->areas()->require($state, 'mail');
        $mail = $message['body']['mail'] ?? null;
        $recipients = $message['body']['recipients'] ?? null;
        if (
            !\is_array($mail) || !Codec::isUuid($mail['id'] ?? null) || !\is_array($recipients) || $recipients === [] || \count($recipients) > 50
            || !\is_string($mail['subject'] ?? null) || \trim($mail['subject']) === '' || \mb_strlen($mail['subject']) > 200
            || !\is_string($mail['text'] ?? null) || \trim($mail['text']) === '' || \mb_strlen($mail['text']) > 100000
            || !Entity::isReference($mail['from'] ?? null) || !\is_array($mail['to'] ?? null) || !\array_is_list($mail['to']) || $mail['to'] === [] || \count($mail['to']) > 50
            || \array_filter($mail['to'], static fn (mixed $to): bool => !Entity::isReference($to)) !== []
        ) {
            throw new ProtocolError('invalid_data', 'Die Post ist unvollständig.');
        }
        if (Entity::stateOf($mail['from']['id']) !== $peer->id) {
            throw new ProtocolError('not_allowed', 'Der Absender gehört nicht zum sendenden Staat.');
        }
        if (isset($mail['from']['actor'])) {
            Cases::checkActor($mail['from']['actor'], $peer->id);
        }
        Clock::parse($mail['sentAt'] ?? null);
        $mail['attachments'] = isset($mail['attachments']) ? Fields::files($mail['attachments']) : [];
        foreach ($mail['attachments'] as $file) {
            // Anders als in einem Vorgang gibt es keinen früheren Eintrag, der den Inhalt enthalten könnte.
            if (!isset($file['content'])) {
                throw new ProtocolError('invalid_data', "Der Inhalt von „{$file['name']}“ fehlt.", ['field' => 'attachments']);
            }
        }
        $mail['official'] = ($mail['official'] ?? false) === true;
        $mail['thread'] = Codec::isUuid($mail['thread'] ?? null) ? $mail['thread'] : $mail['id'];
        $mail['replyTo'] = Codec::isUuid($mail['replyTo'] ?? null) ? $mail['replyTo'] : null;
        $mail['from'] = \array_intersect_key($mail['from'], ['id' => 1, 'name' => 1, 'address' => 1, 'kind' => 1, 'actor' => 1]);
        // Hinter dem @ steht immer der Staat, der unterschrieben hat. Sonst ginge die Antwort an jemand anderen.
        $mail['from']['address'] = $this->node->entities()->trustedAddress($peer->id, (string)($mail['from']['address'] ?? ''));
        $unknown = [];
        $known = [];
        $unread = false;
        foreach ($recipients as $id) {
            $entity = Entity::isId($id) ? $this->node->entities()->findLocal($id) : null;
            $unread = $unread || ($entity !== null && !$this->node->areas()->readsMail($state, $entity->id));
            if ($entity === null || $entity->stateId !== $state->id || $entity->status !== 'active' || !$this->node->areas()->readsMail($state, $entity->id)) {
                $unknown[] = Codec::text($id, 100);
            } else {
                $known[] = $entity;
            }
        }
        if ($known === []) {
            // Lieber gleich absagen als etwas annehmen, das niemand liest.
            throw new ProtocolError('unknown_recipient', $unread ? "{$state->name} führt die Post in einem eigenen Portal. Es holt für keinen der Empfänger Post ab." : 'Keiner der Empfänger ist hier bekannt.');
        }
        $this->node->entities()->mention($mail['from']['id'], $mail['from']['name'], $mail['from']['address'], $mail['from']['kind'] ?? 'person');
        foreach ($known as $entity) {
            $this->store($state, $entity->id, 'inbox', $mail, $message['id']);
        }

        return ['delivered' => \array_map(static fn (Entity $e): string => $e->id, $known)] + ($unknown === [] ? [] : ['unknown' => $unknown]);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $receipt
     * @param array<string, mixed>|null $error
     */
    private function onOutcome(State $state, array $row, ?array $receipt, ?array $error): void
    {
        $mailId = \substr((string)$row['ref'], 5);
        $mail = $this->node->db->one("SELECT id, entity_id, subject, delivery FROM {mail} WHERE state_id = ? AND mail_id = ? AND folder = 'sent'", [$state->id, $mailId]);
        if ($mail === null) {
            return;
        }
        $delivery = Codec::stored($mail['delivery']);
        $unknown = (array)($receipt['result']['unknown'] ?? []);
        $delivery[$row['peer_id']] = $error !== null ? 'failed' : ($unknown === [] ? 'delivered' : 'partial');
        $this->node->db->update('mail', ['delivery' => $delivery], ['id' => $mail['id']]);
        if ($error !== null || $unknown !== []) {
            $this->node->notifications()->entity($mail['entity_id'], 'mail', 'Nicht zugestellt: ' . $mail['subject'], $error['message'] ?? 'Ein Teil der Empfänger ist dort nicht bekannt.', 'post/' . $mail['id']);
        }
    }

    /**
     * Post eines Ordners, die neueste zuerst. `body` ist nur der Anfang, die Empfänger stehen nur bei gesendeter Post dabei.
     *
     * @param list<string> $entityIds
     * @return list<array<string, mixed>>
     */
    public function list(array $entityIds, string $folder, int $limit = 30, int $offset = 0, string $search = '', bool $unread = false): array
    {
        return \array_map(self::row(...), $this->select(self::SHORT, $entityIds, $folder, $limit, $offset, $search, $unread));
    }

    /** Dasselbe mit allen Angaben, nach und nach geladen. @param list<string> $entityIds @return \Generator<int, array<string, mixed>> */
    public function each(array $entityIds, string $folder, int $limit = 30, int $offset = 0, string $search = '', bool $unread = false): \Generator
    {
        foreach (Portions::read($this->node->db, 'mail', $this->select(self::SIZE, $entityIds, $folder, $limit, $offset, $search, $unread)) as $row) {
            yield self::row($row);
        }
    }

    /** Ein Schriftwechsel aus allen Ordnern, der älteste Brief zuerst, nach und nach geladen. @param list<string> $entityIds @return \Generator<int, array<string, mixed>> */
    public function eachInThread(array $entityIds, string $threadId, int $limit, int $offset = 0): \Generator
    {
        $index = $entityIds === [] ? [] : $this->node->db->all(
            'SELECT ' . self::SIZE . ' FROM {mail} WHERE entity_id IN (' . \implode(',', \array_fill(0, \count($entityIds), '?')) . ") AND thread_id = ? ORDER BY sent_at, id LIMIT {$limit} OFFSET {$offset}",
            [...$entityIds, $threadId]
        );
        foreach (Portions::read($this->node->db, 'mail', $index) as $row) {
            yield self::row($row);
        }
    }

    /** @param list<string> $entityIds @return list<array<string, mixed>> */
    private function select(string $columns, array $entityIds, string $folder, int $limit, int $offset, string $search, bool $unread): array
    {
        if ($entityIds === []) {
            return [];
        }
        $params = [...$entityIds, $folder];
        $where = 'entity_id IN (' . \implode(',', \array_fill(0, \count($entityIds), '?')) . ') AND folder = ?' . ($unread ? ' AND read_at IS NULL' : '');
        if ($search !== '') {
            $where .= " AND (LOWER(subject) LIKE ? ESCAPE '!' OR LOWER(body) LIKE ? ESCAPE '!' OR LOWER(sender) LIKE ? ESCAPE '!')";
            $like = Like::contains($search);
            \array_push($params, $like, $like, $like);
        }

        return $this->node->db->all("SELECT {$columns} FROM {mail} WHERE {$where} ORDER BY sent_at DESC, id DESC LIMIT {$limit} OFFSET {$offset}", $params);
    }

    /** @param list<string> $entityIds */
    public function unread(array $entityIds): int
    {
        return $entityIds === [] ? 0 : (int)$this->node->db->value(
            "SELECT COUNT(*) FROM {mail} WHERE folder = 'inbox' AND read_at IS NULL AND entity_id IN (" . \implode(',', \array_fill(0, \count($entityIds), '?')) . ')',
            $entityIds
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $row = $this->node->db->one('SELECT * FROM {mail} WHERE id = ?', [$id]);

        return $row === null ? null : self::row($row);
    }

    /** Schriftwechsel zu einer Post ohne sie selbst, der neueste Brief zuerst. @param array<string, mixed> $mail @return list<array<string, mixed>> wie `list()` */
    public function thread(array $mail, int $limit = 20, int $offset = 0): array
    {
        return \array_map(self::row(...), $this->node->db->all(
            'SELECT ' . self::SHORT . " FROM {mail} WHERE entity_id = ? AND thread_id = ? AND id <> ? ORDER BY sent_at DESC, id DESC LIMIT {$limit} OFFSET {$offset}",
            [$mail['entity_id'], $mail['thread_id'], $mail['id']]
        ));
    }

    /** Betreff einer Antwort. Ein zweites „AW:“ kommt nicht dazu. */
    public static function replySubject(string $subject): string
    {
        return \mb_substr(\preg_match('/^(AW|WG):/', $subject) === 1 ? $subject : 'AW: ' . $subject, 0, 200);
    }

    public function markRead(int $id): void
    {
        $this->node->db->run('UPDATE {mail} SET read_at = ? WHERE id = ? AND read_at IS NULL', [$this->node->clock->now(), $id]);
    }

    public function move(int $id, string $folder): void
    {
        if (!isset(self::FOLDERS[$folder]) || $folder === 'sent') {
            throw new UserError('Diesen Ordner gibt es nicht.');
        }
        $this->node->db->run("UPDATE {mail} SET folder = ? WHERE id = ? AND folder <> 'sent'", [$folder, $id]);
    }

    public function delete(int $id): void
    {
        $this->node->db->run("DELETE FROM {mail} WHERE id = ? AND folder IN ('trash', 'sent')", [$id]);
    }

    /** Beleg für eine Post: die signierte Nachricht samt Quittung. @param array<string, mixed> $mail @return resource */
    public function evidenceFile(State $state, array $mail): mixed
    {
        $filter = $mail['message_id'] === null ? ['direction' => 'out', 'ref' => 'mail:' . $mail['mail_id']] : ['direction' => 'in', 'peer_id' => $mail['origin'], 'message_id' => $mail['message_id']];

        return $this->node->evidence()->write(['title' => $mail['subject'], 'exportedBy' => $state->id], [], $this->node->messenger()->receipts($state, $filter));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function row(array $row): array
    {
        foreach (['sender', 'recipients', 'attachments', 'delivery'] as $column) {
            $row[$column] = Codec::stored($row[$column]);
        }

        return $row;
    }
}
