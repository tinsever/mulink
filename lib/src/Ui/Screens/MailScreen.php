<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Http\Response;
use MuLink\Identity\Entity;
use MuLink\Mail\Mailbox;
use MuLink\Modules\Extent;
use MuLink\Support\Codec;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Persönliche und amtliche Post. */
final class MailScreen extends Screen
{
    private const PER_PAGE = 30;

    public function register(Ui $ui): void
    {
        $o = ['nav' => 'post', 'figure' => true, 'area' => 'mail'];
        $ui->route('post', $this->list(...), $o);
        $ui->route('post/neu', $this->compose(...), $o);
        $ui->route('post/{id}', $this->read(...), $o);
        $ui->route('post/{id}/beleg', $this->evidence(...), $o);
        $ui->route('post/{id}/datei/{digest}', $this->file(...), $o);
        $ui->nav('personal', 'post', 'Post', 'post', ['icon' => 'envelope', 'sort' => 10, 'area' => 'mail', 'in' => Extent::EVERY, 'count' => fn (Context $c): int => $this->node->mailbox()->unread(\array_keys(self::boxes($c)))]);
    }

    /** Postfächer der aktiven Figur: das eigene und die ihrer Ämter. @return array<string, string> */
    private static function boxes(Context $c): array
    {
        return $c->principalOptions('mail.send');
    }

    private function list(Context $c): Page
    {
        $boxes = self::boxes($c);
        $folder = isset(Mailbox::FOLDERS[$c->query('ordner')]) ? $c->query('ordner') : 'inbox';
        $box = isset($boxes[$c->query('fach')]) ? $c->query('fach') : '';
        $search = \mb_substr($c->query('suche'), 0, 100);
        $page = $c->page();
        $ids = $box === '' ? \array_keys($boxes) : [$box];
        $mails = $this->node->mailbox()->list($ids, $folder, self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE, $search);
        $more = \count($mails) > self::PER_PAGE;
        $items = [];
        foreach (\array_slice($mails, 0, self::PER_PAGE) as $mail) {
            $names = \implode(', ', \array_column($mail['recipients'], 'name'));
            $items[] = [
                'title' => $mail['subject'], 'text' => \mb_strimwidth((string)\preg_replace('/\s+/', ' ', $mail['body']), 0, 160, '…'), 'route' => 'post/' . $mail['id'], 'unread' => $mail['read_at'] === null,
                'meta' => \array_values(\array_filter([
                    $folder === 'sent' ? 'An: ' . \mb_strimwidth($names, 0, 80, '…') : 'Von: ' . $mail['sender']['name'], Inline::time((int)$mail['sent_at']),
                    \count($boxes) > 1 && $box === '' ? 'Postfach ' . ($boxes[$mail['entity_id']] ?? '') : null, $mail['official'] ? Inline::badge('Amtlich', 'info') : null, self::isPlayer($mail) ? Inline::badge('Spieler') : null,
                    $mail['attachments'] === [] ? null : \count($mail['attachments']) . (\count($mail['attachments']) === 1 ? ' Anhang' : ' Anhänge'), self::delivery($mail),
                ])),
            ];
        }
        $filter = [Field::hidden('ordner', $folder), Field::make('search', 'suche', 'Suche', $search)];
        if (\count($boxes) > 1) {
            $filter[] = Field::select('fach', 'Postfach', ['' => 'Alle Postfächer'] + $boxes, $box);
        }
        $params = \array_filter(['ordner' => $folder, 'fach' => $box, 'suche' => $search]);

        return new Page('Post', [
            Block::tabs(\array_map(static fn (string $key, string $title): array => ['title' => $title, 'route' => 'post', 'params' => \array_filter(['ordner' => $key, 'fach' => $box]), 'active' => $key === $folder], \array_keys(Mailbox::FOLDERS), Mailbox::FOLDERS)),
            Block::form('post', $filter, 'Suchen', ['method' => 'get', 'compact' => true, 'style' => '']),
            Block::items($items, $search === '' ? 'Hier liegt keine Post.' : 'Keine Post gefunden.'),
            Block::pages($page, $more ? $page + 1 : $page, 'post', $params),
        ], '', [new Button('Schreiben', 'post/neu', [], 'pen', true)]);
    }

    /** Schreibt hier der Mensch selbst und keine Figur? @param array<string, mixed> $mail */
    private static function isPlayer(array $mail): bool
    {
        return ($mail['sender']['kind'] ?? '') === 'player';
    }

    /** @param array<string, mixed> $mail */
    private static function delivery(array $mail): ?Inline
    {
        $states = \array_values($mail['delivery']);

        return match (true) {
            \in_array('failed', $states, true) => Inline::badge('Nicht zugestellt', 'danger'),
            \in_array('partial', $states, true) => Inline::badge('Teilweise zugestellt', 'warning'),
            \in_array('queued', $states, true) => Inline::badge('Unterwegs', 'neutral'),
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private function mail(Context $c): array
    {
        $mail = $this->node->mailbox()->find((int)$c->param('id'));
        if ($mail === null || $mail['state_id'] !== $c->state->id) {
            throw UserError::notFound('Diese Post');
        }
        if (!isset(self::boxes($c)[$mail['entity_id']])) {
            foreach ($c->figures() as $figure) {
                if ($this->node->authority()->may(\MuLink\Identity\Actor::figure($figure), $mail['entity_id'], 'mail.send')) {
                    throw UserError::otherFigure('Diese Post', $figure);
                }
            }
            throw UserError::denied('Dieses Postfach gehört nicht zu dir.');
        }

        return $mail;
    }

    private function read(Context $c): Page|Response
    {
        $mail = $this->mail($c);
        $id = (int)$mail['id'];
        if ($c->isPost()) {
            $target = $c->post('folder');
            if ($target === 'delete') {
                $this->node->mailbox()->delete($id);

                return $c->redirect('post', 'Die Post ist gelöscht.', ['ordner' => $mail['folder']]);
            }
            $this->node->mailbox()->move($id, $target);

            return $c->redirect('post', 'Verschoben nach „' . Mailbox::FOLDERS[$target] . '“.', ['ordner' => $mail['folder']]);
        }
        $this->node->mailbox()->markRead($id);
        $blocks = [];
        foreach ($mail['delivery'] as $stateId => $status) {
            if ($status === 'failed') {
                $blocks[] = Block::notice("{$c->stateName($stateId)} hat die Post nicht angenommen.", 'danger');
            } elseif ($status === 'partial') {
                $blocks[] = Block::notice("{$c->stateName($stateId)} kennt einen Teil der Empfänger nicht.", 'warning');
            } elseif ($status === 'queued') {
                $blocks[] = Block::notice("Die Post ist unterwegs. Ziel: {$c->stateName($stateId)}. Die Zustellung wiederholt sich von selbst.");
            }
        }
        $people = static fn (array $list): Inline => Inline::row(...\array_map(static fn (array $p): Inline => Entity::isId($p['id'] ?? null) ? Inline::link($p['name'], 'adressbuch/' . $p['id']) : Inline::muted((string)$p['name']), $list));
        $actor = $mail['sender']['actor'] ?? null;
        $blocks[] = Block::facts([
            'Von' => $people([$mail['sender']]), 'Staat' => $mail['origin'] === $c->state->id ? null : $c->stateName($mail['origin']), 'Unterzeichnet von' => \is_array($actor) ? CaseForm::actor($actor) : null, 'An' => $people($mail['recipients']),
            'Datum' => Inline::time((int)$mail['sent_at']),
            'Anhänge' => $mail['attachments'] === [] ? null : Inline::row(...\array_map(static fn (array $f): Inline => Inline::link($f['name'] . ' (' . CaseForm::size((int)$f['size']) . ')', "post/{$id}/datei/{$f['digest']}"), $mail['attachments'])),
        ]);
        $blocks[] = Block::text($mail['body'], (bool)$mail['official']);
        $buttons = [new Button('Antworten', 'post/neu', ['antwort' => $id], 'reply', true), new Button('Weiterleiten', 'post/neu', ['weiter' => $id], 'share')];
        if ($mail['message_id'] !== null || \array_diff(\array_keys($mail['delivery']), [$c->state->id]) !== []) {
            $buttons[] = new Button('Beleg herunterladen', "post/{$id}/beleg", [], 'file-shield');
        }
        $moves = match ($mail['folder']) {
            'inbox' => [['archive', 'Ablegen'], ['trash', 'In den Papierkorb']],
            'archive' => [['inbox', 'In den Posteingang'], ['trash', 'In den Papierkorb']],
            'trash' => [['inbox', 'Wiederherstellen'], ['delete', 'Endgültig löschen']],
            default => [['delete', 'Endgültig löschen']],
        };
        $blocks[] = Block::form("post/{$id}", [], $moves[0][1], [
            'style' => $moves[0][0] === 'delete' ? 'danger' : '', 'id' => 'folder', 'secondary' => \array_map(static fn (array $m): array => [$m[1], 'folder', $m[0]], \array_slice($moves, 1)), 'params' => [], 'confirm' => $moves[0][0] === 'delete' ? 'Diese Post endgültig löschen?' : null,
            'value' => ['folder', $moves[0][0]],
        ]);
        $page = $c->page();
        $thread = $this->node->mailbox()->thread($mail, self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE);
        if ($thread !== [] || $page > 1) {
            $blocks[] = Block::section('Schriftwechsel', [Block::items(\array_map(static fn (array $m): array => [
                'title' => $m['subject'], 'text' => \mb_strimwidth($m['body'], 0, 160, '…'), 'route' => 'post/' . $m['id'], 'meta' => [$m['sender']['name'], Inline::time((int)$m['sent_at'])],
            ], \array_slice($thread, 0, self::PER_PAGE))), Block::pages($page, \count($thread) > self::PER_PAGE ? $page + 1 : $page, 'post/' . $id)], 'Die neueste Post steht oben.');
        }

        return new Page($mail['subject'], $blocks, '', $buttons, ['post' => 'Post'], $mail['official'] ? Inline::badge('Amtliche Post', 'info') : (self::isPlayer($mail) ? Inline::badge('Von einem Spieler') : null));
    }

    private function compose(Context $c): Page|Response
    {
        $boxes = self::boxes($c);
        if ($c->isPost()) {
            $from = $c->post('from');
            if (!isset($boxes[$from])) {
                throw new UserError('Bitte wähle einen Absender.', 'from');
            }
            $recipients = [];
            foreach (\preg_split('/[,;\n]+/', $c->post('to')) ?: [] as $address) {
                if (\trim($address) !== '') {
                    $entity = CaseForm::resolve($c, $address, 'to');
                    $recipients[$entity->id] = $entity;
                }
            }
            $files = $this->node->blobs()->fromUploads($c->request->files, 'files');
            foreach ($c->postList('keep') as $digest) {
                $source = $this->node->mailbox()->find((int)$c->post('source'));
                foreach ($source !== null && isset($boxes[$source['entity_id']]) ? $source['attachments'] : [] as $file) {
                    if ($file['digest'] === $digest) {
                        $files[] = $file + ['content' => (string)$this->node->db->value('SELECT content FROM {blob} WHERE digest = ?', [$digest])];
                    }
                }
            }
            $reply = $c->post('reply_to');
            $id = $this->node->mailbox()->send($c->state, $c->actor(), $this->node->entities()->local($from), \array_values($recipients), $c->post('subject'), $c->post('text'), $files, Codec::isUuid($reply) ? $reply : null, $c->stepId());

            return $c->redirect('post/' . $id, 'Die Post ist abgeschickt.');
        }
        $source = null;
        $sourceId = (int)($c->query('antwort') ?: $c->query('weiter') ?: $c->old('source', '0'));
        if ($sourceId > 0) {
            $source = $this->node->mailbox()->find($sourceId);
            $source = $source !== null && isset($boxes[$source['entity_id']]) ? $source : null;
        }
        $isReply = $source !== null && $c->query('weiter') === '';
        $quote = $source === null ? '' : "\n\n\nAm {$c->date((int)$source['sent_at'], true)} schrieb {$source['sender']['name']}:\n\n" . (string)\preg_replace('/^/m', '> ', $source['body']);
        $to = CaseForm::addressOf($c, $c->query('an'));
        if ($isReply) {
            $to = $source['folder'] === 'sent' ? \implode(', ', \array_column($source['recipients'], 'address')) : (string)($source['sender']['address'] ?? '');
        }
        $subject = $source === null ? $c->query('betreff') : (\preg_match('/^(AW|WG):/', $source['subject']) === 1 ? $source['subject'] : ($isReply ? 'AW: ' : 'WG: ') . $source['subject']);
        $from = $source['entity_id'] ?? ($c->query('als') ?: (string)\array_key_first($boxes));
        $fields = [
            \count($boxes) > 1 ? Field::select('from', 'Absender', $boxes, (string)$c->old('from', $from), ['required' => true]) : Field::hidden('from', (string)\array_key_first($boxes)),
            Field::entity('to', 'An', $c->old('to', $to), ['required' => true, 'multiple' => true, 'max' => 5000, 'help' => 'Trenne mehrere Adressen mit Komma.']),
            Field::text('subject', 'Betreff', $c->old('subject', \mb_substr($subject, 0, 200)), ['required' => true, 'max' => 200]),
            Field::textarea('text', 'Nachricht', $c->old('text', $quote), ['required' => true, 'max' => 100000, 'rows' => 14]),
            Field::file('files', 'Anhänge', ['multiple' => true]),
        ];
        if ($source !== null) {
            $fields[] = Field::hidden('source', (string)$source['id']);
            if ($isReply) {
                $fields[] = Field::hidden('reply_to', $source['mail_id']);
            } elseif ($source['attachments'] !== []) {
                $files = \array_column($source['attachments'], 'name', 'digest');
                $fields[] = Field::checks('keep', 'Anhänge weiterleiten', $files, \array_keys($files));
            }
        }

        return new Page($isReply ? 'Antworten' : ($source === null ? 'Post schreiben' : 'Weiterleiten'), [Block::form('post/neu', $fields, 'Absenden', ['cancel' => 'post'])], '', [], ['post' => 'Post']);
    }

    private function evidence(Context $c): Response
    {
        $mail = $this->mail($c);

        return Response::download($this->node->mailbox()->evidenceFile($c->state, $mail), 'beleg-post-' . \substr($mail['mail_id'], 0, 8) . '.json', 'application/json');
    }

    private function file(Context $c): Response
    {
        foreach ($this->mail($c)['attachments'] as $file) {
            if ($file['digest'] === $c->param('digest')) {
                return $this->node->blobs()->response($file['digest'], $file['name']);
            }
        }
        throw UserError::notFound('Die Datei');
    }
}
