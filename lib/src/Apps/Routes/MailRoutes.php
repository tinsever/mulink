<?php

declare(strict_types=1);

namespace MuLink\Apps\Routes;

use MuLink\Apps\Api;
use MuLink\Apps\Paging;
use MuLink\Apps\Route;
use MuLink\Apps\Shape;
use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Mail\Mailbox;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;

/**
 * Post lesen, schreiben, beantworten und ablegen.
 */
final class MailRoutes extends Section
{
    private const SCOPE = 'mail.send';

    public function add(Api $api): void
    {
        $group = 'Post';
        $folders = \array_keys(Mailbox::FOLDERS);
        $api->schema('Mail', Shape::object([
            'id!' => Shape::integer('Örtliche Nummer'), 'mail!' => Shape::uuid('Kennung der Post. Diesen Wert erwartet replyTo.'), 'folder!' => Shape::choice($folders), 'to!' => Shape::text('Eigenes Postfach'), 'from!' => Shape::object(['id!' => Shape::text(), 'name!' => Shape::text(), 'address' => Shape::text(), 'kind' => Shape::text()], 'Absender'),
            'recipients!' => Shape::list(Shape::object([]), 'Alle Empfänger'), 'subject!' => Shape::text(), 'text!' => Shape::text(), 'attachments!' => Shape::list(Shape::file(), 'Ohne Inhalt'), 'official!' => Shape::flag('Amtliche Post?'), 'thread!' => Shape::uuid('Schriftwechsel'),
            'replyTo!' => Shape::nullable(Shape::uuid()), 'sentAt!' => Shape::time(), 'read!' => Shape::flag(), 'delivery!' => ['type' => 'object', 'description' => 'Bei gesendeter Post: Staat → queued, delivered, partial oder failed'],
        ]));
        $id = ['id' => 'Örtliche Nummer der Post'];
        $api->route('GET', 'mail', $this->list(...), new Route(
            'Post finden',
            'Post der eigenen Teilnehmer, die neueste zuerst. Lesen allein markiert nichts als gelesen.',
            [
                'folder' => Shape::choice($folders, 'inbox = Posteingang, ohne Angabe; sent = gesendet; archive = Archiv; trash = Papierkorb'), 'box' => Shape::text('Nur dieses eigene Postfach, als Kennung'), 'q' => Shape::text('Suche in Betreff, Text und Absender'), 'unread' => Shape::choice(['1'], '1 = nur ungelesene'),
                'thread' => Shape::uuid('Nur dieser Schriftwechsel, aus allen Ordnern, der älteste Brief zuerst'),
            ] + Paging::input(100, 200),
            Shape::page('mail', Shape::ref('Mail')),
            self::SCOPE,
            example: ['unread' => '1'],
            group: $group,
        ));
        $api->route('GET', 'mail/{id}', fn (State $state, Actor $actor, Request $request, array $rest, array $auth): array => $this->view($this->visible($auth, $rest[0])), new Route(
            'Eine Post lesen',
            'Inhalt, Anhänge und Zustellung. Den Inhalt eines Anhangs holt files/{digest} mit mail.',
            output: Shape::ref('Mail'),
            scope: self::SCOPE,
            params: $id,
            group: $group,
        ));
        $api->route('GET', 'mail/{id}/evidence', fn (State $state, Actor $actor, Request $request, array $rest, array $auth): Response => Response::file($this->node->mailbox()->evidenceFile($state, $this->visible($auth, $rest[0]))), new Route(
            'Beleg einer Post',
            'Die unterschriebene Nachricht samt Quittung. Post innerhalb des eigenen Staates hat keine, dann ist receipts leer.',
            scope: self::SCOPE,
            params: $id,
            group: $group,
        ));
        $attachments = Shape::list(Shape::file(), 'Anhänge mit Inhalt', 20);
        $sent = Shape::object(['id!' => Shape::integer('Örtliche Nummer der gesendeten Post')]);
        $api->route('POST', 'mail', $this->send(...), new Route(
            'Post schreiben',
            'Schickt Post an bis zu 50 Empfänger, auch in anderen Staaten.',
            [
                'to!' => self::texts('Empfänger als Kennung oder Adresse, eine oder mehrere'), 'subject!' => Shape::text('Betreff', 200), 'text!' => Shape::text('Nachricht', 100000), 'from' => Shape::text('Absender: ' . self::PARTY), 'attachments' => $attachments,
                'replyTo' => Shape::uuid('Feld mail der beantworteten Post'), 'id' => Shape::uuid('Eigene Kennung, damit eine Wiederholung nichts doppelt schickt'),
            ],
            $sent,
            self::SCOPE,
            example: ['to' => ['mira@navaria.example'], 'subject' => 'Willkommen', 'text' => 'Dein Visum liegt bereit.', 'id' => '3f1b7f0e-6a55-4a49-9a3d-3f7a5b0f1c22'],
            group: $group,
        ));
        $api->route('POST', 'mail/{id}/reply', $this->reply(...), new Route(
            'Post beantworten',
            'Antwortet aus demselben Postfach. Empfänger, Betreff und Schriftwechsel ergeben sich von selbst. Bei eigener Post geht die Antwort an deren Empfänger.',
            ['text!' => Shape::text('Nachricht', 100000), 'subject' => Shape::text('Betreff, sonst „AW:“ und der alte', 200), 'attachments' => $attachments, 'id' => Shape::uuid('Eigene Kennung, damit eine Wiederholung nichts doppelt schickt')],
            $sent,
            self::SCOPE,
            params: $id,
            example: ['text' => 'Vielen Dank, wir melden uns.', 'id' => '9b0d4f6e-0b8e-4c5f-8a52-6d2b7a3a1e55'],
            group: $group,
        ));
        $api->route('POST', 'mail/{id}/read', $this->mark(...), new Route('Als gelesen markieren', 'Markiert eine Post als gelesen.', output: Shape::ref('Mail'), scope: self::SCOPE, params: $id, group: $group));
        $api->route('POST', 'mail/{id}/move', $this->move(...), new Route(
            'Post verschieben',
            'Legt eine empfangene Post in einen anderen Ordner. Endgültig löschen lässt sie sich nur in der Oberfläche.',
            ['folder!' => Shape::choice(['inbox', 'archive', 'trash'], 'inbox = Posteingang, archive = Archiv, trash = Papierkorb')],
            Shape::ref('Mail'),
            self::SCOPE,
            params: $id,
            example: ['folder' => 'archive'],
            group: $group,
        ));
    }

    /** @param array<string, mixed> $auth @return list<string> */
    private function boxes(array $auth): array
    {
        return \array_values(\array_filter($auth['entities'], fn (string $id): bool => $this->node->authority()->may($auth['actor'], $id, self::SCOPE)));
    }

    /** @param list<string> $rest @param array<string, mixed> $auth @return array<string, mixed> */
    private function list(State $state, Actor $actor, Request $request, array $rest, array $auth): array
    {
        $boxes = $this->boxes($auth);
        if ($request->query('box') !== '') {
            $boxes = \array_values(\array_intersect($boxes, [$request->query('box')]));
        }
        $page = Paging::from($request, 100, 200);
        if ($request->query('thread') !== '') {
            return $page->answer('mail', $this->node->mailbox()->eachInThread($boxes, $request->query('thread'), $page->fetch(), $page->offset), $this->view(...));
        }
        $folder = $request->query('folder') ?: 'inbox';
        if (!isset(Mailbox::FOLDERS[$folder])) {
            throw new ProtocolError('invalid_data', 'Diesen Ordner gibt es nicht.', ['field' => 'folder']);
        }

        return $page->answer('mail', $this->node->mailbox()->each($boxes, $folder, $page->fetch(), $page->offset, \mb_substr($request->query('q'), 0, 100), $request->query('unread') === '1'), $this->view(...));
    }

    /** @param array<string, mixed> $auth @return array<string, mixed> */
    private function visible(array $auth, string $id): array
    {
        $mail = \ctype_digit($id) && \strlen($id) < 19 ? $this->node->mailbox()->find((int)$id) : null;
        if ($mail === null || !\in_array($mail['entity_id'], $this->boxes($auth), true)) {
            throw new ProtocolError('not_found', 'Diese Post ist für die Anwendung nicht sichtbar.');
        }

        return $mail;
    }

    /** @param array<string, mixed> $m @return array<string, mixed> */
    private function view(array $m): array
    {
        return [
            'id' => (int)$m['id'], 'mail' => $m['mail_id'], 'folder' => $m['folder'], 'to' => $m['entity_id'], 'from' => $m['sender'], 'recipients' => $m['recipients'], 'subject' => $m['subject'], 'text' => $m['body'], 'attachments' => $m['attachments'], 'official' => (bool)$m['official'],
            'thread' => $m['thread_id'], 'replyTo' => $m['reply_to'], 'sentAt' => $this->time($m['sent_at']), 'read' => $m['read_at'] !== null, 'delivery' => $m['delivery'] ?: new \stdClass(),
        ];
    }

    /** @return array<string, mixed> */
    private function send(State $state, Actor $actor, Request $request): array
    {
        $body = self::body($request);
        $entities = $this->node->entities();
        $from = isset($body['from']) ? $entities->local($body['from']) : $actor->entity;
        $to = \array_values(\array_map(static fn (string $a): Entity => $entities->resolve($a), (array)($body['to'] ?? [])));

        return ['id' => $this->node->mailbox()->send($state, $actor, $from, $to, $body['subject'] ?? '', $body['text'] ?? '', $body['attachments'] ?? [], $body['replyTo'] ?? null, $body['id'] ?? null)];
    }

    /** @param list<string> $rest @param array<string, mixed> $auth @return array<string, mixed> */
    private function reply(State $state, Actor $actor, Request $request, array $rest, array $auth): array
    {
        $body = self::body($request);
        $mail = $this->visible($auth, $rest[0]);
        $to = \array_map(fn (array $e): Entity => $this->node->entities()->resolve((string)$e['id']), $mail['folder'] === 'sent' ? $mail['recipients'] : [$mail['sender']]);

        return ['id' => $this->node->mailbox()->send($state, $actor, $this->node->entities()->local($mail['entity_id']), $to, $body['subject'] ?? Mailbox::replySubject($mail['subject']), $body['text'] ?? '', $body['attachments'] ?? [], $mail['mail_id'], $body['id'] ?? Codec::uuid())];
    }

    /** @param list<string> $rest @param array<string, mixed> $auth @return array<string, mixed> */
    private function mark(State $state, Actor $actor, Request $request, array $rest, array $auth): array
    {
        $this->node->mailbox()->markRead((int)$this->visible($auth, $rest[0])['id']);

        return $this->view($this->visible($auth, $rest[0]));
    }

    /** @param list<string> $rest @param array<string, mixed> $auth @return array<string, mixed> */
    private function move(State $state, Actor $actor, Request $request, array $rest, array $auth): array
    {
        $mail = $this->visible($auth, $rest[0]);
        if ($mail['folder'] === 'sent') {
            throw new ProtocolError('invalid_data', 'Gesendete Post bleibt im Ordner „Gesendet“.', ['field' => 'folder']);
        }
        $this->node->mailbox()->move((int)$mail['id'], self::body($request)['folder'] ?? '');

        return $this->view($this->visible($auth, $rest[0]));
    }
}
