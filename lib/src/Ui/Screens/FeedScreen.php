<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Events\Events;
use MuLink\Feeds\Incoming;
use MuLink\Http\Response;
use MuLink\Http\Url;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Feeds: die eigenen zum Abonnieren und fremde, die der Staat einliest. */
final class FeedScreen extends Screen
{
    private const TRAIL = ['nachrichten' => 'Nachrichten', 'nachrichten/feeds' => 'Feeds'];

    /** Wer Beiträge herausgibt. Eine Figur kann auch selbst schreiben. */
    private const PUBLISHERS = ['organization', 'company', 'institution', 'state', 'bank'];

    public function register(Ui $ui): void
    {
        // Auch die Nachrichten eines eigenen Portals kommen am einfachsten über dessen Feed herein.
        $o = ['nav' => 'feeds', 'area' => 'news', 'abroad' => true];
        $ui->route('nachrichten/feeds', $this->overview(...), $o + ['public' => true]);
        $ui->route('nachrichten/feeds/neu', $this->add(...), $o);
        $ui->route('nachrichten/feeds/{id}', $this->show(...), $o);
        $ui->nav('world', 'feeds', 'Feeds', 'nachrichten/feeds', ['icon' => 'rss', 'under' => 'nachrichten', 'public' => true, 'visible' => self::isListed(...)]);
    }

    private static function isListed(Context $c): bool
    {
        $areas = $c->node->areas();

        return !$areas->isOff($c->state, 'news') && (($areas->isBuiltin($c->state, 'news') && $c->node->outgoingFeeds()->isEnabled($c->state)) || self::publishers($c) !== []);
    }

    /**
     * Adressen zum Kopieren unter einer Liste von Beiträgen.
     *
     * @param array{topic?: string, source?: string, partners?: string, register?: string} $what
     * @return list<Block>
     */
    public static function subscribe(Context $c, array $what = []): array
    {
        $feeds = $c->node->outgoingFeeds();
        if (!$feeds->isEnabled($c->state)) {
            return [];
        }

        return [Block::section('Als Feed abonnieren', [Block::columns([[Block::copy('RSS', $feeds->url($c->state, 'rss', $what))], [Block::copy('Atom', $feeds->url($c->state, 'atom', $what))]])], 'Kopiere eine der Adressen in dein Leseprogramm. Dann siehst du dort jeden neuen Eintrag. Die Feeds enthalten nur, was öffentlich ist.')];
    }

    /** Herausgeber, für die jemand Feeds verwalten darf. @return array<string, string> */
    private static function publishers(Context $c): array
    {
        if ($c->session->accountId() === null) {
            return [];
        }
        if (!$c->isGameMaster()) {
            return $c->figure() === null ? [] : $c->principalOptions('events.publish', self::PUBLISHERS);
        }
        $publishers = [];
        foreach ($c->node->entities()->listLocal($c->state, self::PUBLISHERS) as $entity) {
            if ($entity->status === 'active') {
                $publishers[$entity->id] = "{$entity->name} ({$entity->kindTitle()})";
            }
        }

        return $publishers;
    }

    private function overview(Context $c): Page|Response
    {
        $feeds = $this->node->outgoingFeeds();
        if ($c->isPost()) {
            $c->requireGameMaster();
            $feeds->enable($c->state, $c->post('enabled') === '1');
            $this->node->audit()->add($c->state->id, $c->accountId(), 'settings.save', ['name' => 'Feeds']);

            return $c->redirect('nachrichten/feeds', $feeds->isEnabled($c->state) ? 'Die Feeds sind eingeschaltet.' : 'Die Feeds sind abgeschaltet.');
        }
        $blocks = [];
        if ($feeds->isEnabled($c->state)) {
            \array_push($blocks, ...self::subscribe($c));
            $blocks[] = Block::section('Weitere Feeds', [Block::table(['name' => 'Inhalt', 'rss:clear' => 'RSS', 'atom:clear' => 'Atom'], $this->choices($c))]);
        } else {
            $blocks[] = Block::notice("{$c->state->name} bietet zurzeit keine Feeds an.");
        }
        $publishers = self::publishers($c);
        if ($publishers !== []) {
            $blocks[] = $this->sources($c, $publishers);
        }
        if ($c->isGameMaster()) {
            $on = $feeds->isEnabled($c->state);
            $blocks[] = Block::section('Eigene Feeds anbieten', [Block::form('nachrichten/feeds', [Field::hidden('enabled', $on ? '0' : '1')], $on ? 'Abschalten' : 'Einschalten', ['style' => $on ? 'danger' : 'primary'])], $on ? 'Zurzeit kann jeder die öffentlichen Nachrichten abonnieren.' : 'Dann kann jeder die öffentlichen Nachrichten abonnieren.');
        }

        return new Page('Feeds', $blocks, '', $publishers === [] ? [] : [new Button('Fremden Feed einlesen', 'nachrichten/feeds/neu', [], 'plus', true)], ['nachrichten' => 'Nachrichten']);
    }

    /** @return list<array<string, string|Inline>> */
    private function choices(Context $c): array
    {
        $row = fn (string $name, array $what): array => [
            'name' => $name, 'rss' => Inline::link('RSS', $this->node->outgoingFeeds()->url($c->state, 'rss', $what), [], true), 'atom' => Inline::link('Atom', $this->node->outgoingFeeds()->url($c->state, 'atom', $what), [], true),
        ];
        $rows = [$row('Nachrichten mit denen der Partner', ['partners' => '1'])];
        foreach ($this->node->modules()->topics($c->state) as $topic => $title) {
            $rows[] = $row('Thema ' . $title . (\in_array($topic, Events::FIGURES, true) ? ' (laufende Zahlen)' : ''), ['topic' => (string)$topic]);
        }
        foreach ($this->node->events()->publishers($c->state, 20) as $id => $name) {
            $rows[] = $row('Herausgeber ' . $name, ['source' => (string)$id]);
        }
        foreach ($this->node->areas()->isOff($c->state, 'registers') ? [] : $this->node->registers()->list($c->state, true) as $register) {
            $rows[] = $row('Register ' . $register['title'], ['register' => (string)$register['slug']]);
        }

        return $rows;
    }

    /** @param array<string, string> $publishers */
    private function sources(Context $c, array $publishers): Block
    {
        return Block::section('Fremde Feeds', [Block::table(['title' => 'Feed', 'publisher:clear' => 'Herausgeber', 'state' => 'Zustand', 'last' => 'Letzter neuer Beitrag'], \array_map(fn (array $f): array => [
            '_route' => 'nachrichten/feeds/' . $f['id'], 'title' => Inline::stack($f['title'], (string)\parse_url($f['url'], \PHP_URL_HOST)), 'publisher' => $publishers[$f['entity_id']] ?? $this->node->entities()->name($f['entity_id']),
            'state' => self::badge($f), 'last' => $f['item_at'] === null ? 'Noch keiner' : Inline::time((int)$f['item_at']),
        ], $this->node->incomingFeeds()->list($c->state, $c->isGameMaster() ? null : \array_keys($publishers))), 'Noch keine. Hat deine Zeitung schon eine eigene Webseite mit Feed? Dann erscheinen ihre Beiträge hier von selbst.')], 'Beiträge von anderen Webseiten, die als Nachricht erscheinen.');
    }

    /** @param array<string, mixed> $feed */
    private static function badge(array $feed): Inline
    {
        return match (true) {
            !(bool)$feed['active'] => Inline::badge('Angehalten'),
            (int)$feed['failures'] > 0 => Inline::badge('Gestört', 'warning'),
            default => Inline::badge('Läuft', 'success'),
        };
    }

    private function add(Context $c): Page|Response
    {
        $publishers = self::publishers($c);
        if ($publishers === []) {
            throw UserError::denied('Dafür brauchst du ein Amt, das für eine Organisation oder Behörde Bekanntmachungen veröffentlichen darf.');
        }
        if ($c->isPost()) {
            $id = $this->node->incomingFeeds()->add($c->state, $this->publisher($c, $publishers), $c->post('url'), $c->post('mode'), \ctype_digit($c->post('take')) ? (int)$c->post('take') : -1, $c->accountId());

            return $c->redirect('nachrichten/feeds/' . $id, 'Der Feed ist eingerichtet. Neue Beiträge erscheinen ab jetzt von selbst.');
        }

        return new Page('Fremden Feed einlesen', [Block::form('nachrichten/feeds/neu', [
            ...$this->fields($c, $publishers, ['url' => '', 'entity_id' => $c->query('als'), 'mode' => 'now']),
            Field::select('take', 'Vorhandene Beiträge', [0 => 'Keine übernehmen, nur neue', 1 => 'Den neuesten übernehmen', 3 => 'Die drei neuesten übernehmen', 5 => 'Die fünf neuesten übernehmen'], (string)$c->old('take', '0')),
        ], 'Einrichten', ['cancel' => 'nachrichten/feeds'])], 'Das Programm sieht alle halbe Stunde nach. Neue Beiträge erscheinen als Nachricht des gewählten Herausgebers, jeder nur einmal und mit Link zum Original.', [], self::TRAIL);
    }

    /** @param array<string, string> $publishers @param array<string, mixed> $values @return list<Field> */
    private function fields(Context $c, array $publishers, array $values): array
    {
        return [
            Field::text('url', 'Adresse', $c->old('url', $values['url']), ['required' => true, 'max' => 2000, 'placeholder' => 'zeitung.example/feed', 'help' => 'Die Adresse des Feeds. Oft genügt auch die der Webseite.']),
            Field::select('publisher', 'Herausgeber', $publishers, (string)$c->old('publisher', $values['entity_id']), ['required' => true, 'help' => 'In seinem Namen erscheinen die Beiträge, etwa die Zeitung als Organisation.']),
            Field::radio('mode', 'Neue Beiträge', ['now' => ['Sofort veröffentlichen', 'Sie erscheinen öffentlich und gehen an die Partner.'], 'draft' => ['Als Entwurf vorlegen', 'Jemand prüft jeden Beitrag unter „Entwürfe“, bevor er erscheint.']], (string)$c->old('mode', $values['mode']), ['required' => true]),
        ];
    }

    /** @param array<string, string> $publishers */
    private function publisher(Context $c, array $publishers): Entity
    {
        if (!isset($publishers[$c->post('publisher')])) {
            throw new UserError('Bitte wähle einen Herausgeber.', 'publisher');
        }

        return $this->node->entities()->local($c->post('publisher'));
    }

    private function show(Context $c): Page|Response
    {
        $incoming = $this->node->incomingFeeds();
        $feed = $incoming->get($c->state, \ctype_digit($c->param('id')) ? (int)$c->param('id') : 0);
        $id = (int)$feed['id'];
        $publishers = self::publishers($c);
        if (!$c->isGameMaster() && !isset($publishers[$feed['entity_id']])) {
            foreach ($c->figures() as $figure) {
                if ($this->node->authority()->may(Actor::figure($figure), $feed['entity_id'], 'events.publish')) {
                    throw UserError::otherFigure('Dieser Feed', $figure);
                }
            }
            throw UserError::denied($c->missing($feed['entity_id'], 'events.publish'));
        }
        $route = 'nachrichten/feeds/' . $id;
        if ($c->isPost()) {
            return $this->change($c, $id, $publishers, $route);
        }
        $active = (bool)$feed['active'];
        $blocks = [];
        if ($feed['error'] !== null) {
            $blocks[] = Block::notice($feed['error'] . ($active ? " Der nächste Versuch läuft am {$c->date((int)$feed['next_at'], true)} Uhr." : ''), 'warning');
        } elseif (!$active) {
            $blocks[] = Block::notice('Der Feed ist angehalten. Was in der Pause erscheint, holt das Programm später nicht nach.');
        }
        $blocks[] = Block::facts([
            'Adresse' => Url::isWeb($feed['url']) ? Inline::link($feed['url'], $feed['url'], [], true) : $feed['url'], 'Herausgeber' => Inline::link($this->node->entities()->name($feed['entity_id']), 'adressbuch/' . $feed['entity_id']), 'Neue Beiträge' => Incoming::MODES[$feed['mode']] ?? '',
            'Zuletzt abgerufen' => $feed['checked_at'] === null ? null : Inline::time((int)$feed['checked_at']), 'Letzter neuer Beitrag' => $feed['item_at'] === null ? 'Noch keiner' : Inline::time((int)$feed['item_at']),
            'Nächster Abruf' => $active ? Inline::row('Frühestens', Inline::time((int)$feed['next_at'])) : null,
        ]);
        $blocks[] = Block::form($route, [], $active ? 'Jetzt abrufen' : 'Fortsetzen', ['value' => ['tun', $active ? 'abrufen' : 'fortsetzen'], 'secondary' => $active ? [['Anhalten', 'tun', 'anhalten']] : []]);
        $blocks[] = Block::section('Eingelesene Beiträge', [Block::items(\array_map(static fn (array $s): array => [
            'title' => $s['title'], 'text' => \mb_strimwidth($s['summary'], 0, 200, '…'), 'route' => ['published' => 'nachrichten/' . $s['id'], 'draft' => 'nachrichten/entwuerfe/' . $s['id']][$s['status']] ?? null,
            'meta' => [['published' => Inline::badge('Veröffentlicht', 'success'), 'draft' => Inline::badge('Entwurf', 'info'), 'review' => Inline::badge('Wartet auf Freigabe', 'info'), 'discarded' => Inline::badge('Verworfen')][$s['status']] ?? Inline::badge('Verfallen'), Inline::time((int)$s['at'])],
        ], $this->node->bulletin()->fromFeed($c->state, (string)$id, 10)), 'Noch keine. Neue Beiträge erscheinen hier, sobald der Feed welche nennt.')]);
        $blocks[] = Block::details('Einstellungen', [
            Block::form($route, [Field::hidden('tun', 'speichern'), ...$this->fields($c, $publishers + [$feed['entity_id'] => $this->node->entities()->name($feed['entity_id'])], $feed)], 'Speichern'),
            Block::form($route, [Field::hidden('tun', 'entfernen')], 'Feed entfernen', ['id' => 'remove', 'style' => 'danger', 'confirm' => 'Diesen Feed nicht mehr einlesen? Veröffentlichte Beiträge bleiben stehen, offene Entwürfe aus ihm verschwinden.']),
        ], $c->error !== null);

        return new Page($feed['title'], $blocks, '', [], self::TRAIL, self::badge($feed));
    }

    /** @param array<string, string> $publishers */
    private function change(Context $c, int $id, array $publishers, string $route): Response
    {
        $incoming = $this->node->incomingFeeds();
        switch ($c->post('tun')) {
            case 'abrufen':
                $incoming->fetchNow($c->state, $id);
                $feed = $incoming->get($c->state, $id);

                return $feed['error'] === null ? $c->redirect($route, 'Der Feed ist abgerufen.') : $c->redirect($route, 'Der Abruf hat nicht geklappt.', [], 'warning');
            case 'anhalten':
                $incoming->setActive($c->state, $id, false);

                return $c->redirect($route, 'Der Feed ist angehalten.');
            case 'fortsetzen':
                $incoming->setActive($c->state, $id, true);

                return $c->redirect($route, 'Der Feed läuft wieder. Übernommen wird, was ab jetzt neu dazukommt.');
            case 'entfernen':
                $incoming->remove($c->state, $id);

                return $c->redirect('nachrichten/feeds', 'Der Feed ist entfernt.');
            default:
                $incoming->update($c->state, $id, $this->publisher($c, $publishers), $c->post('url'), $c->post('mode'));

                return $c->redirect($route, 'Gespeichert.');
        }
    }
}
