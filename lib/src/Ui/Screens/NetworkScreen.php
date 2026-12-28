<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Http\Response;
use MuLink\Http\Url;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Technik der Verbindungen: Partner, Abos, Zustellung und Verzeichnisse. Nur für Betreiber. */
final class NetworkScreen extends Screen
{
    public const STATUS = [
        'requested' => ['Angefragt', 'info'], 'invited' => ['Möchte sich verbinden', 'warning'], 'connected' => ['Verbunden', 'success'], 'declined' => ['Abgelehnt', 'neutral'], 'ended' => ['Beendet', 'neutral'], 'blocked' => ['Gesperrt', 'danger'],
    ];

    private const MESSAGE_STATUS = [
        'queued' => ['Wartet', 'info'], 'delivered' => ['Zugestellt', 'success'], 'rejected' => ['Abgelehnt', 'danger'], 'failed' => ['Gescheitert', 'danger'], 'cancelled' => ['Verworfen', 'neutral'], 'received' => ['Angenommen', 'success'],
    ];

    private const MESSAGE_TYPES = [
        'link.request' => 'Verbindungsanfrage', 'link.accept' => 'Verbindung angenommen', 'link.decline' => 'Verbindung abgelehnt', 'link.end' => 'Verbindung beendet', 'state.updated' => 'Neues Profil',
        'mail.send' => 'Post', 'event.publish' => 'Ereignis', 'event.subscribe' => 'Abo', 'event.unsubscribe' => 'Abo beendet', 'credential.issue' => 'Neuer Nachweis', 'credential.status' => 'Stand eines Nachweises',
        'case.step' => 'Schritt in einem Vorgang', 'case.entry' => 'Eintrag in einem Vorgang', 'case.sync' => 'Abgleich eines Vorgangs', 'case.list' => 'Abgleich der Vorgangsliste',
    ];

    public function register(Ui $ui): void
    {
        $o = ['operator' => true];
        $ui->route('verwaltung/partner', $this->partners(...), $o + ['nav' => 'partner']);
        $ui->route('verwaltung/partner/{id}', $this->partner(...), $o + ['nav' => 'partner']);
        $ui->route('verwaltung/zustellung', $this->messages(...), $o + ['nav' => 'zustellung']);
        $ui->route('verwaltung/zustellung/{id}', $this->message(...), $o + ['nav' => 'zustellung']);
        $ui->route('verwaltung/verzeichnis', $this->directory(...), $o + ['nav' => 'partner']);
        $operator = static fn (Context $c): bool => $c->isOperator();
        $ui->nav('admin', 'partner', 'Partner', 'verwaltung/partner', ['icon' => 'link', 'sort' => 20, 'visible' => $operator, 'count' => fn (Context $c): int => \count($this->node->peers()->list($c->state, 'invited'))]);
        $ui->nav('admin', 'zustellung', 'Zustellung', 'verwaltung/zustellung', ['icon' => 'paper-plane', 'under' => 'partner', 'visible' => $operator, 'count' => fn (Context $c): int => (int)$this->node->db->value("SELECT COUNT(*) FROM {message} WHERE state_id = ? AND direction = 'out' AND status = 'failed'", [$c->state->id])]);
    }

    private function log(Context $c, string $action, array $detail = []): void
    {
        $this->node->audit()->add($c->state->id, $c->accountId(), $action, $detail);
    }

    private function partners(Context $c): Page|Response
    {
        $peers = $this->node->peers();
        if ($c->isPost()) {
            if ($c->form() === 'cancel') {
                $peers->end($c->state, $c->post('id'));

                return $c->redirect('verwaltung/partner', 'Die Anfrage ist zurückgezogen.');
            }
            $id = $peers->request($c->state, $c->post('address'), $c->post('note'));
            $this->log($c, 'peer.request', ['peer' => $id]);
            $status = $peers->find($c->state, $id)['status'] ?? '';

            return $c->redirect('verwaltung/partner/' . $id, $status === 'connected' ? 'Die Verbindung steht.' : 'Die Anfrage ist unterwegs. Hier siehst du, wenn der andere Staat entschieden hat.');
        }
        $rows = [];
        foreach ($peers->list($c->state) as $peer) {
            [$title, $tone] = self::STATUS[$peer['status']] ?? [$peer['status'], 'neutral'];
            $trouble = (int)$peer['failures'] > 0 && $peer['status'] === 'connected' ? Inline::badge((int)$peer['failures'] === 1 ? 'Ein Versuch gescheitert' : "{$peer['failures']} Versuche gescheitert", 'warning') : null;
            $rows[] = [
                '_route' => 'verwaltung/partner/' . $peer['peer_id'], '_strong' => $peer['status'] === 'invited', 'name' => Inline::stack((string)($peer['name'] ?? 'Unbekannter Staat'), (string)$peer['address']),
                'status' => Inline::row(...\array_values(\array_filter([Inline::badge($title, $tone), $peer['alert'] !== null ? Inline::badge('Warnung', 'danger') : null, $trouble]))),
                'contact' => $peer['last_contact_at'] === null ? Inline::muted('Noch keiner') : Inline::time((int)$peer['last_contact_at']),
            ];
        }
        $blocks = [Block::table(['name' => 'Staat', 'status:clear' => 'Stand', 'contact' => 'Letzter Kontakt'], $rows, 'Noch keine Partner. Gib unten die Adresse eines anderen Staates ein.')];
        $blocks[] = Block::section('Staat verbinden', [Block::form('verwaltung/partner', [
            Field::text('address', 'Adresse des Staates', $c->old('address', $c->query('adresse')), ['required' => true, 'max' => 300, 'placeholder' => 'navaria.example', 'help' => 'Die Internetadresse des Forums oder der Anwendung. Ein Link von dort funktioniert auch.']),
            Field::textarea('note', 'Nachricht an die Betreiber', $c->old('note'), ['max' => 1000, 'rows' => 3]),
        ], 'Verbindung anfragen', ['id' => 'request'])], 'Beide Seiten müssen zustimmen. Es gibt keine zentrale Stelle, die Verbindungen genehmigt.');
        $suggestions = $peers->suggestions($c->state);
        if ($suggestions !== []) {
            $blocks[] = Block::section('Bekannte deiner Partner', [Block::table(['name' => 'Staat', 'via' => 'Verbunden mit', 'act' => ''], \array_map(static fn (array $s): array => [
                'name' => Inline::stack($s['name'], $s['address']), 'via' => \implode(', ', $s['via']), 'act' => Inline::link('Anfragen', 'verwaltung/partner', ['adresse' => $s['address']]),
            ], \array_slice($suggestions, 0, 30)))]);
        }

        return new Page('Partner', $blocks, 'Deine Adresse für andere Staaten: ' . $c->state->address, [new Button('Verzeichnisse', 'verwaltung/verzeichnis', [], 'book-atlas')]);
    }

    private function partner(Context $c): Page|Response
    {
        $id = $c->param('id');
        $peer = $this->node->peers()->find($c->state, $id) ?? throw UserError::notFound('Dieser Partner');
        $route = 'verwaltung/partner/' . $id;
        if ($c->isPost()) {
            return $this->change($c, $id, $route);
        }
        $profile = $this->node->discovery()->known($id);
        $name = $profile->name ?? 'Unbekannter Staat';
        [$title, $tone] = self::STATUS[$peer['status']] ?? [$peer['status'], 'neutral'];
        $error = $this->node->db->value('SELECT error FROM {known_state} WHERE id = ?', [$id]);
        $blocks = [];
        if ($peer['alert'] !== null) {
            $blocks[] = Block::notice($peer['alert'], 'danger');
            $blocks[] = Block::form($route, [], 'Geklärt, Warnung entfernen', ['id' => 'alert', 'style' => '', 'confirm' => 'Hast du dich beim Betreiber vergewissert, dass alles in Ordnung ist?']);
        }
        if ($peer['status'] === 'invited') {
            $blocks[] = Block::notice("{$name} möchte sich mit dir verbinden." . (($peer['note'] ?? '') === '' ? '' : " Nachricht: „{$peer['note']}“"), 'info');
            $blocks[] = Block::form($route, [Field::textarea('note', 'Nachricht bei einer Ablehnung', $c->old('note'), ['max' => 1000, 'rows' => 2])], 'Annehmen', ['id' => 'decide', 'value' => ['decision', 'accept'], 'secondary' => [['Ablehnen', 'decision', 'decline']]]);
        }
        if ($error !== null && $error !== '') {
            $blocks[] = Block::notice('Zuletzt nicht erreichbar: ' . $error, 'warning');
        }
        $blocks[] = Block::facts([
            'Adresse' => $profile?->address, 'Kennung' => Inline::code($id), 'Stand' => Inline::badge($title, $tone), 'Verbunden seit' => $peer['connected_at'] === null || $peer['status'] !== 'connected' ? null : Inline::time((int)$peer['connected_at'], true),
            'Letzter Kontakt' => $peer['last_contact_at'] === null ? 'Noch keiner' : Inline::time((int)$peer['last_contact_at']), 'Kontakt' => $profile?->text('contact'),
            'Schlüssel geändert' => $profile === null ? null : match ($changes = \count($profile->keys->entries) - 1) {
                0 => 'Noch nie', 1 => 'Einmal', default => "{$changes} Mal",
            },
        ]);
        if ($profile !== null) {
            $capabilities = \array_column(\array_filter($profile->capabilities(), fn (array $x): bool => $this->shares($c, $x['id'])), 'title');
            $blocks[] = Block::details('Gemeinsame Möglichkeiten', [Block::text($capabilities === [] ? 'Dieser Staat nennt keine Vorgangsarten.' : 'Dieser Staat bearbeitet: ' . \implode(', ', $capabilities) . '.')]);
        }
        if ($peer['status'] === 'connected') {
            \array_push($blocks, ...($this->node->areas()->hasEvents($c->state) ? [$this->subscriptions($c, $id, $route)] : []), ...[$this->policy($c, $peer, $route)]);
        }
        $blocks[] = Block::section('Verbindung', [Block::buttons([new Button('Nachrichten an diesen Staat', 'verwaltung/zustellung', ['staat' => $id], 'paper-plane')]), ...$this->actions($c, $peer, $route)]);

        return new Page($name, $blocks, '', [new Button('Diplomatie', 'diplomatie/' . $id, [], 'handshake')], ['verwaltung/partner' => 'Partner'], Inline::badge($title, $tone));
    }

    /** Können beide Staaten mit dieser Vorgangsart arbeiten? Unbekannte bringt der Partner selbst mit. */
    private function shares(Context $c, string $type): bool
    {
        $definitions = $this->node->definitions();

        return $definitions->find($type) === null ? !$this->node->areas()->isOff($c->state, 'foreign') : $definitions->isActive($c->state, $type);
    }

    /** @param array<string, mixed> $peer @return list<Block> */
    private function actions(Context $c, array $peer, string $route): array
    {
        $blocks = [Block::form($route, [], 'Jetzt prüfen und abgleichen', ['id' => 'check', 'style' => ''])];
        if (\in_array($peer['status'], ['declined', 'ended'], true)) {
            $blocks[] = Block::form($route, [], 'Verbindung neu anfragen', ['id' => 'again', 'style' => '']);
        }
        if (\in_array($peer['status'], ['connected', 'requested'], true)) {
            $end = $peer['status'] === 'connected' ? 'Verbindung beenden' : 'Anfrage zurückziehen';
            $blocks[] = Block::details($end, [
                Block::form($route, [Field::textarea('reason', 'Begründung für die andere Seite', $c->old('reason', '', 'end'), ['max' => 1000, 'rows' => 2, 'help' => 'Vorgänge und Belege bleiben auf beiden Seiten erhalten.'])], $end, ['id' => 'end', 'style' => 'danger']),
            ]);
        }
        $blocks[] = $peer['status'] === 'blocked'
            ? Block::form($route, [], 'Sperre aufheben', ['id' => 'unblock', 'style' => ''])
            : Block::details('Staat sperren', [Block::text('Ein gesperrter Staat kann keine Nachrichten mehr zustellen und keine neue Verbindung anfragen.'), Block::form($route, [], 'Sperren', ['id' => 'block', 'style' => 'danger', 'confirm' => 'Diesen Staat wirklich sperren?'])]);

        return $blocks;
    }

    private function subscriptions(Context $c, string $id, string $route): Block
    {
        $topics = $this->node->modules()->topics($c->state);
        $title = static function (string $topic) use ($topics): string {
            $groups = ['*' => 'Alles', 'news.*' => 'Nachrichten und Bekanntmachungen', 'diplomacy.*' => 'Diplomatie', 'state.*' => 'Amtswechsel und Staatsangelegenheiten', 'trade.*' => 'Handel', 'economy.*' => 'Wirtschaft'];

            return $groups[$topic] ?? $topics[$topic] ?? $topic;
        };
        $states = ['requested' => ['Angefragt', 'info'], 'active' => ['Aktiv', 'success'], 'denied' => ['Abgelehnt', 'danger'], 'revoked' => ['Beendet', 'neutral']];
        $rows = fn (array $list, string $form, string $label): array => \array_map(static fn (array $s): array => [
            'topic' => $title($s['topic']), 'status' => Inline::badge(...($states[$s['status']] ?? [$s['status'], 'neutral'])), 'act' => $s['status'] === 'revoked' ? Inline::post('Wieder erlauben', $route, ['_form' => 'allow', 'topic' => $s['topic']]) : Inline::post($label, $route, ['_form' => $form, 'topic' => $s['topic']]),
        ], \array_values(\array_filter($list, fn (array $s): bool => $s['peer_id'] === $id && !$this->node->modules()->sleeps($c->state, $s['topic']))));
        $options = [];
        foreach (['news.*', 'diplomacy.*', 'state.*'] as $group) {
            $options += $this->node->modules()->sleeps($c->state, $group) ? [] : [$group => $title($group)];
        }
        $options += $topics + ['*' => 'Alles'];

        return Block::section('Abos', [
            Block::table(['topic' => 'Wir bekommen', 'status:clear' => 'Stand', 'act' => ''], $rows($this->node->events()->subscriptions($c->state, 'out'), 'unsubscribe', 'Abbestellen'), 'Kein Abo.'),
            Block::form($route, [Field::select('topic', 'Thema', $options, $c->old('topic', \array_key_first($options), 'subscribe')), Field::text('other', 'Anderes Thema', $c->old('other', '', 'subscribe'), ['max' => 100, 'help' => 'Nur für Themen eigener Erweiterungen, etwa example.org:sport.ergebnis'])], 'Abonnieren', ['id' => 'subscribe', 'compact' => true, 'style' => '']),
            Block::table(['topic' => 'Dieser Staat bekommt', 'status:clear' => 'Stand', 'act' => ''], $rows($this->node->events()->subscriptions($c->state, 'in'), 'revoke', 'Abo beenden'), 'Kein Abo.'),
        ], 'Veröffentlichtes kommt nur an, wenn ein Abo besteht.');
    }

    /** @param array<string, mixed> $peer */
    private function policy(Context $c, array $peer, string $route): Block
    {
        $types = [];
        foreach ($this->node->definitions()->active($c->state) as $definition) {
            $types[$definition->type()] = $definition->title();
        }
        \asort($types);

        return Block::details('Regeln für diesen Staat', [Block::form($route, [
            Field::checks('blockedTypes', 'Keine neuen Vorgänge dieser Arten annehmen', $types, (array)$c->old('blockedTypes', (array)($peer['policy']['blockedTypes'] ?? []), 'policy')),
            Field::checkbox('hidden', 'Verbindung nicht im öffentlichen Profil nennen', (bool)$c->old('hidden', (bool)($peer['policy']['hidden'] ?? false), 'policy')),
        ], 'Speichern', ['id' => 'policy'])], $c->error !== null && $c->form() === 'policy');
    }

    private function change(Context $c, string $id, string $route): Response
    {
        $peers = $this->node->peers();
        $done = function (string $action, string $message, string $to = '') use ($c, $id, $route): Response {
            $this->log($c, $action, ['peer' => $id]);

            return $c->redirect($to === '' ? $route : $to, $message);
        };
        switch ($c->form()) {
            case 'decide':
                if ($c->post('decision') === 'accept') {
                    $peers->accept($c->state, $id);

                    return $done('peer.accept', 'Die Verbindung steht. Jetzt könnt ihr gemeinsam spielen.');
                }
                $peers->decline($c->state, $id, $c->post('note'));

                return $done('peer.decline', 'Die Anfrage ist abgelehnt.');
            case 'end':
                $peers->end($c->state, $id, $c->post('reason'));

                return $done('peer.end', 'Die Verbindung ist beendet.');
            case 'block':
                $peers->block($c->state, $id);

                return $done('peer.block', 'Der Staat ist gesperrt.');
            case 'unblock':
                $peers->unblock($c->state, $id);

                return $done('peer.unblock', 'Die Sperre ist aufgehoben. Für neue Nachrichten braucht es wieder eine Verbindung.');
            case 'again':
                $address = $this->node->discovery()->get($id)->address;
                $peers->request($c->state, $address);

                return $done('peer.request', 'Die Anfrage ist unterwegs.');
            case 'alert':
                $peers->clearAlert($c->state, $id);

                return $done('peer.alert-cleared', 'Die Warnung ist entfernt.');
            case 'check':
                $this->node->discovery()->refresh($id);
                $this->node->messenger()->wake($id, true);
                if ($peers->isConnected($c->state, $id)) {
                    $next = $this->node->entities()->syncDirectory($id);
                    if ($next !== null) {
                        $this->node->jobs()->add($c->state->id, 'sync-entities', ['peer' => $id] + $next);
                    }
                    $this->node->cases()->reconcile($c->state, $id);
                }
                $this->node->flush();

                return $c->redirect($route, 'Der Staat ist erreichbar. Offene Nachrichten und Vorgänge werden abgeglichen.');
            case 'subscribe':
                $topic = $c->post('other') ?: $c->post('topic');
                $this->node->events()->subscribe($c->state, $id, $topic);

                return $done('subscription.add', 'Das Abo ist angefragt.');
            case 'unsubscribe':
                $this->node->events()->unsubscribe($c->state, $id, $c->post('topic'));

                return $done('subscription.remove', 'Das Abo ist beendet.');
            case 'revoke':
                $this->node->events()->revoke($c->state, $id, $c->post('topic'));

                return $done('subscription.revoke', 'Dieser Staat bekommt das Thema nicht mehr.');
            case 'allow':
                $this->node->events()->allow($c->state, $id, $c->post('topic'));

                return $done('subscription.allow', 'Dieser Staat darf das Thema wieder abonnieren.');
            case 'policy':
                // Sperren für Abgeschaltetes stehen nicht im Formular. Sie gelten wieder, sobald es zurückkommt.
                $before = (array)($peers->find($c->state, $id)['policy']['blockedTypes'] ?? []);
                $resting = \array_diff($before, \array_keys($this->node->definitions()->active($c->state)));
                $peers->setPolicy($c->state, $id, ['blockedTypes' => \array_values(\array_unique([...$c->postList('blockedTypes'), ...$resting])), 'hidden' => $c->post('hidden') === '1']);
                $this->node->states()->publish($c->state->id);

                return $done('peer.policy', 'Gespeichert.');
        }
        throw UserError::notFound('Diese Aktion');
    }

    private function messages(Context $c): Page|Response
    {
        if ($c->isPost()) {
            $sent = $this->node->messenger()->deliverDue(50, 20);
            $this->node->runDeferred();

            return $c->redirect('verwaltung/zustellung', $sent === 0 ? 'Gerade ist nichts zu versenden.' : ($sent === 1 ? 'Eine Nachricht versucht zuzustellen.' : "{$sent} Nachrichten versucht zuzustellen."), [], 'info');
        }
        $views = ['offen' => ['Offen', "direction = 'out' AND status IN ('queued', 'failed')"], 'gesendet' => ['Gesendet', "direction = 'out' AND status NOT IN ('queued', 'failed')"], 'empfangen' => ['Empfangen', "direction = 'in'"]];
        $view = isset($views[$c->query('ansicht')]) ? $c->query('ansicht') : 'offen';
        $where = 'state_id = ? AND ' . $views[$view][1];
        $params = [$c->state->id];
        if ($c->query('staat') !== '') {
            $where .= ' AND peer_id = ?';
            $params[] = $c->query('staat');
        }
        $page = $c->page();
        $count = (int)$this->node->db->value("SELECT COUNT(*) FROM {message} WHERE {$where}", $params);
        $rows = $this->node->db->all("SELECT id, type, peer_id, status, attempts, next_at, error, created_at FROM {message} WHERE {$where} ORDER BY id DESC LIMIT 50 OFFSET " . ($page - 1) * 50, $params);
        $filter = $c->query('staat') === '' ? [] : ['staat' => $c->query('staat')];

        return new Page('Zustellung', [
            Block::tabs(\array_map(static fn (string $k, array $v): array => ['title' => $v[0], 'route' => 'verwaltung/zustellung', 'params' => ['ansicht' => $k] + $filter, 'active' => $k === $view], \array_keys($views), $views)),
            ...($filter === [] ? [] : [Block::notice('Nur Nachrichten dieses Staats: ' . $c->stateName($filter['staat']) . '.', 'info', new Button('Alle zeigen', 'verwaltung/zustellung', ['ansicht' => $view]))]),
            Block::table(['type' => 'Inhalt', 'peer:clear' => 'Staat', 'status:clear' => 'Stand', 'time:clear' => 'Zeit'], \array_map(static fn (array $m): array => [
                '_route' => 'verwaltung/zustellung/' . $m['id'], 'type' => self::MESSAGE_TYPES[$m['type']] ?? $m['type'], 'peer' => $c->stateName($m['peer_id']),
                'status' => Inline::stack(Inline::badge(...(self::MESSAGE_STATUS[$m['status']] ?? [$m['status'], 'neutral'])), $m['status'] === 'queued' && (int)$m['attempts'] > 0 ? "{$m['attempts']} Versuche, nächster " . $c->date((int)$m['next_at'], true) : null),
                'time' => Inline::time((int)$m['created_at']),
            ], $rows), $view === 'offen' ? 'Alles zugestellt.' : 'Keine Nachrichten.'),
            ...($count > 50 ? [Block::pages($page, (int)\ceil($count / 50), 'verwaltung/zustellung', ['ansicht' => $view] + $filter)] : []),
            ...($view === 'offen' ? [Block::form('verwaltung/zustellung', [], 'Fällige Nachrichten jetzt versenden', ['style' => ''])] : []),
        ], 'Ist ein Partner nicht erreichbar, versucht der Server es von selbst weiter. Nach 30 Tagen gilt eine Nachricht als gescheitert.');
    }

    private function message(Context $c): Page|Response
    {
        $row = $this->node->db->one('SELECT * FROM {message} WHERE id = ? AND state_id = ?', [(int)$c->param('id'), $c->state->id]) ?? throw UserError::notFound('Diese Nachricht');
        $route = 'verwaltung/zustellung/' . $row['id'];
        $open = $row['direction'] === 'out' && \in_array($row['status'], ['queued', 'failed'], true);
        if ($c->isPost()) {
            if (!$open) {
                throw new UserError('Diese Nachricht ist schon erledigt.');
            }
            $this->node->messenger()->retry($c->state, (int)$row['id']);
            $this->node->flush();
            $this->log($c, 'message.retry', ['message' => $row['message_id']]);

            return $c->redirect($route, 'Die Nachricht wird neu versendet.', [], 'info');
        }
        $error = Codec::stored($row['error']);
        $payload = \json_decode((string)\base64_decode(\strtr(\explode('.', $row['jws'])[1] ?? '', '-_', '+/')), true);

        return new Page(self::MESSAGE_TYPES[$row['type']] ?? $row['type'], [
            ...($error === [] ? [] : [Block::notice((string)($error['message'] ?? 'Unbekannter Fehler') . (isset($error['code']) ? " ({$error['code']})" : '') . (isset($error['reason']) ? " Grund: {$error['reason']}" : ''), 'warning')]),
            Block::facts([
                'Richtung' => $row['direction'] === 'out' ? 'Gesendet an: ' . $c->stateName($row['peer_id']) : 'Empfangen von: ' . $c->stateName($row['peer_id']), 'Versuche' => $row['direction'] === 'out' ? (int)$row['attempts'] : null, 'Erstellt' => Inline::time((int)$row['created_at']),
                'Nächster Versuch' => $row['status'] === 'queued' && $row['next_at'] !== null ? Inline::time((int)$row['next_at']) : null, 'Gültig bis' => $row['expires_at'] === null ? null : Inline::time((int)$row['expires_at']), 'Kennung' => Inline::code($row['message_id']), 'Prüfsumme' => Inline::code($row['digest']),
            ]),
            ...($open ? [Block::form($route, [], 'Neu versenden', ['style' => ''])] : []),
            Block::details('Inhalt für die Fehlersuche', [Block::copy('Inhalt', \mb_substr((string)\json_encode($payload, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 0, 20000))]),
        ], '', [], ['verwaltung/zustellung' => 'Zustellung'], Inline::badge(...(self::MESSAGE_STATUS[$row['status']] ?? [$row['status'], 'neutral'])));
    }

    private function directory(Context $c): Page|Response
    {
        $directory = $this->node->directory();
        $settings = $this->node->settings;
        $route = 'verwaltung/verzeichnis';
        $sources = \array_values(\array_filter((array)$settings->get('', 'directories', []), \is_string(...)));
        if ($c->isPost()) {
            switch ($c->form()) {
                case 'source':
                    $url = $c->post('url');
                    if (!Url::isWeb($url, $this->node->config->allowInsecure)) {
                        throw new UserError('Bitte gib die vollständige Adresse des Verzeichnisses an. Sie beginnt mit https://.', 'url');
                    }
                    $this->node->discovery()->directory($url);
                    $settings->set('', 'directories', \array_values(\array_unique([...$sources, $url])));

                    return $c->redirect($route, 'Das Verzeichnis ist gespeichert.', ['quelle' => $url]);
                case 'remove-source':
                    $settings->set('', 'directories', \array_values(\array_diff($sources, [$c->post('url')])));

                    return $c->redirect($route, 'Entfernt.');
                case 'announce':
                    if (!\in_array($c->post('url'), $sources, true)) {
                        throw UserError::notFound('Dieses Verzeichnis');
                    }
                    $status = $directory->announce($c->state, $c->post('url'));

                    return $c->redirect($route, $status === 'listed' ? 'Dein Staat steht jetzt in diesem Verzeichnis.' : 'Die Eintragung ist eingereicht und wartet auf Freigabe.', ['quelle' => $c->post('url')]);
                case 'own':
                    $settings->set('', 'directory_enabled', $c->post('enabled') === '1');
                    $settings->set('', 'directory_open', $c->post('open') === '1');
                    $settings->set('', 'directory_title', \mb_substr($c->post('title') ?: 'Verzeichnis', 0, 120));
                    $this->log($c, 'directory.settings');

                    return $c->redirect($route, 'Gespeichert.');
                case 'add':
                    $directory->add($c->post('address'), true);

                    return $c->redirect($route, 'Der Staat ist eingetragen.');
                case 'item':
                    if ($c->post('do') === 'remove') {
                        $directory->remove($c->post('id'));
                    } elseif (\in_array($c->post('do'), ['listed', 'hidden'], true)) {
                        $directory->setStatus($c->post('id'), $c->post('do'));
                    }

                    return $c->redirect($route, 'Gespeichert.');
            }
            throw UserError::notFound('Diese Aktion');
        }
        $blocks = [];
        $source = $c->query('quelle');
        $rows = \array_map(static fn (string $url): array => ['url' => Inline::link((string)\parse_url($url, \PHP_URL_HOST), $route, ['quelle' => $url]), 'act' => Inline::row(Inline::post('Eigenen Staat eintragen', $route, ['_form' => 'announce', 'url' => $url]), Inline::post('Entfernen', $route, ['_form' => 'remove-source', 'url' => $url]))], $sources);
        $blocks[] = Block::section('Verzeichnisse anderer Betreiber', [
            Block::table(['url' => 'Verzeichnis', 'act' => ''], $rows, 'Noch kein Verzeichnis gespeichert.'),
            Block::form($route, [Field::text('url', 'Adresse eines Verzeichnisses', $c->old('url', '', 'source'), ['max' => 500, 'placeholder' => 'https://'])], 'Hinzufügen', ['id' => 'source', 'compact' => true, 'style' => '']),
        ], 'Ein Verzeichnis hilft beim Finden. Verbindungen funktionieren auch ganz ohne.');
        if (\in_array($source, $sources, true)) {
            try {
                $found = $this->node->discovery()->directory($source);
                $known = \array_column($this->node->peers()->list($c->state), 'status', 'peer_id');
                $blocks[] = Block::section('Staaten bei ' . \parse_url($source, \PHP_URL_HOST), [Block::table(['name' => 'Staat', 'about:clear' => 'Beschreibung', 'act' => ''], \array_map(static fn (array $s): array => [
                    'name' => Inline::stack($s['name'], $s['address']), 'about' => \mb_strimwidth($s['description'], 0, 160, '…'),
                    'act' => $s['id'] === $c->state->id ? Inline::muted('Eigener Staat') : (isset($known[$s['id']]) ? Inline::link(self::STATUS[$known[$s['id']]][0] ?? 'Bekannt', 'verwaltung/partner/' . $s['id']) : Inline::link('Anfragen', 'verwaltung/partner', ['adresse' => $s['address']])),
                ], \array_slice($found, 0, 200)), 'Dieses Verzeichnis ist leer.')]);
            } catch (ProtocolError $e) {
                $blocks[] = Block::notice($e->getMessage(), 'warning');
            }
        }
        $own = [Block::form($route, [
            Field::checkbox('enabled', 'Eigenes Verzeichnis betreiben', (bool)$c->old('enabled', $directory->isEnabled(), 'own')),
            Field::text('title', 'Name', $c->old('title', (string)$settings->get('', 'directory_title', 'Verzeichnis der Micronationen'), 'own'), ['max' => 120]),
            Field::checkbox('open', 'Neue Eintragungen sofort zeigen', (bool)$c->old('open', $settings->get('', 'directory_open', true) === true, 'own'), ['help' => 'Sonst gibst du jede Eintragung frei.']),
        ], 'Speichern', ['id' => 'own'])];
        if ($directory->isEnabled()) {
            $titles = ['listed' => ['Sichtbar', 'success'], 'waiting' => ['Wartet', 'warning'], 'hidden' => ['Verborgen', 'neutral']];
            $own[] = Block::copy('Adresse deines Verzeichnisses', $this->node->config->urls->endpoint('directory', $c->state));
            $own[] = Block::table(['name' => 'Staat', 'status:clear' => 'Stand', 'act' => ''], \array_map(static fn (array $i): array => [
                'name' => Inline::stack($i['name'], $i['address']), 'status' => Inline::badge(...($titles[$i['status']] ?? [$i['status'], 'neutral'])),
                'act' => Inline::row($i['status'] === 'listed' ? Inline::post('Verbergen', $route, ['_form' => 'item', 'id' => $i['id'], 'do' => 'hidden']) : Inline::post('Zeigen', $route, ['_form' => 'item', 'id' => $i['id'], 'do' => 'listed']), Inline::post('Entfernen', $route, ['_form' => 'item', 'id' => $i['id'], 'do' => 'remove'])),
            ], $directory->list()));
            $own[] = Block::form($route, [Field::text('address', 'Staat eintragen', $c->old('address', '', 'add'), ['max' => 300, 'placeholder' => 'navaria.example'])], 'Eintragen', ['id' => 'add', 'compact' => true, 'style' => '']);
        }
        $blocks[] = Block::section('Eigenes Verzeichnis', $own);

        return new Page('Verzeichnisse', $blocks, '', [], ['verwaltung/partner' => 'Partner']);
    }
}
