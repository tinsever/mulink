<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Cases\CaseFile;
use MuLink\Events\Bulletin;
use MuLink\Events\Events;
use MuLink\Http\Response;
use MuLink\Http\Url;
use MuLink\Identity\Actor;
use MuLink\Support\Clock;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Landesnachrichten: Entwürfe, die von selbst entstehen, und was mit ihnen geschieht. */
final class BulletinScreen extends Screen
{
    private const TRAIL = ['nachrichten' => 'Nachrichten', 'nachrichten/entwuerfe' => 'Entwürfe'];

    public function register(Ui $ui): void
    {
        $o = ['nav' => 'entwuerfe', 'area' => 'news'];
        // Aus dem Feed eines eigenen Portals können Entwürfe kommen. Über sie entscheidet weiter jemand hier.
        $ui->route('nachrichten/entwuerfe', $this->drafts(...), $o + ['abroad' => true]);
        $ui->route('nachrichten/entwuerfe/{id}', $this->draft(...), $o + ['abroad' => true]);
        $ui->route('nachrichten/freigabe/{id}', $this->review(...), $o + ['abroad' => true]);
        $ui->route('nachrichten/einstellungen', $this->settings(...), $o);
        $ui->route('nachrichten/vertrag/{id}', $this->treaty(...), ['nav' => 'nachrichten', 'area' => 'news']);
        $ui->nav('world', 'entwuerfe', 'Entwürfe', 'nachrichten/entwuerfe', [
            'icon' => 'file-pen', 'under' => 'nachrichten', 'visible' => self::isListed(...), 'count' => static fn (Context $c): int => $c->node->bulletin()->countDrafts($c->state, self::sources($c)) + (self::may($c) ? $c->node->bulletin()->countWaiting($c->state) : 0),
        ]);
        $ui->extend('case:treaty', $this->offerTreaty(...));
    }

    private static function isListed(Context $c): bool
    {
        $areas = $c->node->areas();

        return !$areas->isOff($c->state, 'news') && ($areas->isBuiltin($c->state, 'news') || $c->node->incomingFeeds()->exists($c->state)) && (self::may($c) || self::sources($c) !== []);
    }

    /** Wer für den Staat veröffentlichen darf, sieht auch die Entwürfe. */
    private static function may(Context $c): bool
    {
        return $c->isGameMaster() || $c->may($c->state->entityId(), 'events.publish');
    }

    /**
     * Herausgeber, deren Entwürfe jemand sieht. Für den Staat braucht es die Befugnis dort, bei einer Zeitung mit eigenem Feed genügt die bei ihr.
     *
     * @return list<string>|null null: alle
     */
    private static function sources(Context $c): ?array
    {
        if ($c->isGameMaster()) {
            return null;
        }
        $sources = self::may($c) ? [$c->state->entityId()] : [];
        if ($c->figure() !== null && $c->node->incomingFeeds()->exists($c->state)) {
            $sources = [...$sources, ...\array_column($c->node->incomingFeeds()->list($c->state, \array_keys($c->principalOptions('events.publish'))), 'entity_id')];
        }

        return \array_values(\array_unique($sources));
    }

    private static function demand(Context $c): void
    {
        if (self::may($c)) {
            return;
        }
        foreach ($c->figures() as $figure) {
            if ($c->node->authority()->may(Actor::figure($figure), $c->state->entityId(), 'events.publish')) {
                throw UserError::otherFigure('Diese Seite', $figure);
            }
        }
        throw UserError::denied($c->missing($c->state->entityId(), 'events.publish'));
    }

    private static function actor(Context $c, ?string $source = null): Actor
    {
        return $c->may($source ?? $c->state->entityId(), 'events.publish') ? $c->actor() : Actor::system('Spielleitung');
    }

    private function drafts(Context $c): Page|Response
    {
        $sources = self::sources($c);
        if ($sources === []) {
            self::demand($c);
        }
        $bulletin = $this->node->bulletin();
        if ($c->isPost()) {
            $count = $bulletin->discardAll($c->state, $sources);

            return $c->redirect('nachrichten/entwuerfe', $count === 1 ? 'Der Entwurf ist verworfen.' : "{$count} Entwürfe sind verworfen.");
        }
        $drafts = $bulletin->drafts($c->state, $sources);
        $waiting = self::may($c) ? $bulletin->waiting($c->state) : [];
        $blocks = $waiting === [] ? [] : [Block::section('Warten auf Freigabe', [Block::items(\array_map(static fn (array $d): array => [
            'title' => $d['title'], 'text' => \mb_strimwidth($d['summary'], 0, 260, '…'), 'route' => 'nachrichten/freigabe/' . $d['id'],
            'meta' => [$bulletin->publisher($c->state, $d)->name, Inline::time((int)$d['updated_at']), Inline::row('Verfällt am', Inline::day((int)$d['created_at'] + Bulletin::EXPIRES * 86400))],
        ], $waiting))], 'Diese Beiträge haben Figuren und Firmen eingereicht.')];
        $blocks[] = Block::items(\array_map(static fn (array $d): array => [
            'title' => $d['title'], 'text' => \mb_strimwidth($d['summary'], 0, 260, '…'), 'route' => 'nachrichten/entwuerfe/' . $d['id'],
            'meta' => [
                Inline::badge($bulletin->occasionTitle($d['occasion']), 'neutral'), ...($d['source'] === null ? [] : [$bulletin->publisher($c->state, $d)->name]), Inline::time((int)$d['at']),
                Inline::row('Verfällt am', Inline::day((int)$d['created_at'] + Bulletin::EXPIRES * 86400)),
            ],
        ], $drafts), 'Zurzeit gibt es keine Entwürfe.' . ($this->node->areas()->isBuiltin($c->state, 'news') ? ' Geschieht etwas im Staat, steht hier ein Vorschlag für eine Nachricht.' : ''));
        if (\count($drafts) > 1) {
            $blocks[] = Block::form('nachrichten/entwuerfe', [], 'Alle verwerfen', ['style' => 'danger', 'confirm' => 'Alle ' . \count($drafts) . ' Entwürfe verwerfen? Veröffentlicht wird davon nichts.']);
        }

        return new Page('Entwürfe', $blocks, 'Diese Meldungen sind von selbst entstanden. Veröffentlicht ist davon noch nichts.', self::may($c) ? [new Button('Einstellungen', 'nachrichten/einstellungen', [], 'gear')] : [], ['nachrichten' => 'Nachrichten']);
    }

    private function draft(Context $c): Page|Response
    {
        $sources = self::sources($c);
        if ($sources === []) {
            self::demand($c);
        }
        $bulletin = $this->node->bulletin();
        $draft = $bulletin->draft($c->state, $c->param('id'));
        if ($sources !== null && !\in_array($draft['source'] ?? $c->state->entityId(), $sources, true)) {
            throw UserError::denied($c->missing($draft['source'] ?? $c->state->entityId(), 'events.publish'));
        }
        $route = 'nachrichten/entwuerfe/' . $draft['id'];
        if ($c->isPost()) {
            $todo = $c->post('tun');
            if ($todo === 'verwerfen') {
                $bulletin->discard($c->state, $draft['id']);

                return $c->redirect('nachrichten/entwuerfe', 'Der Entwurf ist verworfen.');
            }
            if ($todo === 'speichern') {
                $bulletin->edit($c->state, $draft['id'], self::text($c), $c->post('visibility'));

                return $c->redirect($route, 'Der Entwurf ist gespeichert.');
            }
            $id = $bulletin->publish($c->state, self::actor($c, $draft['source']), $draft['id'], self::text($c), $c->post('visibility'), $c->isGameMaster());
            if ($bulletin->statusOf($c->state, $id) !== 'published') {
                return $c->redirect('nachrichten/entwuerfe', 'Der Beitrag ist eingereicht. Er erscheint, sobald ihn jemand freigibt.');
            }

            return $c->redirect('nachrichten/' . $id, 'Die Nachricht ist veröffentlicht.');
        }
        $link = $bulletin->draftLink($c, $draft);
        $original = $draft['data']['link'] ?? null;

        return new Page('Entwurf', [
            Block::facts([
                'Anlass' => $bulletin->occasionTitle($draft['occasion']), 'Herausgeber' => $draft['source'] === null ? null : $bulletin->publisher($c->state, $draft)->name,
                'Original' => \is_string($original) && Url::isWeb($original) ? Inline::link($original, $original, [], true) : null, 'Geschehen' => Inline::time((int)$draft['at']), 'Verfällt am' => Inline::day((int)$draft['created_at'] + Bulletin::EXPIRES * 86400),
            ]),
            ...($link === null ? [] : [Block::buttons([$link])]),
            Block::form($route, self::fields($c, $draft), 'Veröffentlichen', ['value' => ['tun', 'veroeffentlichen'], 'secondary' => [['Speichern', 'tun', 'speichern'], ['Verwerfen', 'tun', 'verwerfen']]]),
        ], 'Prüfe den Text. Du kannst ihn ändern, bevor er erscheint.', [], self::TRAIL);
    }

    /** Ein eingereichter Beitrag: lesen, freigeben oder ablehnen, aber nicht umschreiben. Er spricht für seinen Herausgeber. */
    private function review(Context $c): Page|Response
    {
        self::demand($c);
        $bulletin = $this->node->bulletin();
        $row = $bulletin->submission($c->state, $c->param('id'));
        $route = 'nachrichten/freigabe/' . $row['id'];
        if ($c->isPost()) {
            if ($c->post('tun') === 'ablehnen') {
                $bulletin->reject($c->state, $row['id'], $c->post('reason'));

                return $c->redirect('nachrichten/entwuerfe', 'Der Beitrag ist abgelehnt.');
            }
            $bulletin->release($c->state, $row['id']);

            return $c->redirect('nachrichten/' . $row['id'], 'Der Beitrag ist veröffentlicht.');
        }
        $by = $row['submission']['by'] ?? '';
        $source = $bulletin->publisher($c->state, $row);
        ['link' => $link, 'startsAt' => $start, 'place' => $place] = $row['data'] + ['link' => null, 'startsAt' => null, 'place' => null];
        $audience = \array_map($c->stateName(...), \array_filter((array)($row['submission']['audience'] ?? []), \is_string(...)));

        return new Page('Beitrag freigeben', [
            Block::facts([
                'Überschrift' => $row['title'], 'Herausgeber' => Inline::link($source->name, 'adressbuch/' . $source->id), 'Geschrieben von' => $by === '' ? 'Eingelesener Feed' : $this->node->entities()->name($by) . (isset($row['submission']['app']) ? " über „{$row['submission']['app']}“" : ''),
                'Art' => $this->node->modules()->topics($c->state)[$row['topic']] ?? $row['topic'], 'Sichtbar für' => (Events::VISIBILITY[$row['visibility']] ?? '') . ($audience === [] ? '' : ': ' . \implode(', ', $audience)),
                'Beginn' => \is_string($start) && Clock::isDateOrTime($start) ? Inline::time($start) : null, 'Ort' => \is_string($place) ? $place : null,
                'Original' => \is_string($link) && Url::isWeb($link) ? Inline::link($link, $link, [], true) : null, 'Verfällt am' => Inline::day((int)$row['created_at'] + Bulletin::EXPIRES * 86400),
            ]),
            ...($row['summary'] === '' ? [] : [Block::text($row['summary'])]),
            ...($row['body'] === '' ? [] : [Block::text($row['body'])]),
            Block::form($route, [Field::textarea('reason', 'Begründung, falls du ablehnst', $c->old('reason'), ['max' => 1000, 'rows' => 3])], 'Freigeben', ['value' => ['tun', 'freigeben'], 'secondary' => [['Ablehnen', 'tun', 'ablehnen']]]),
        ], 'Der Beitrag erscheint so, wie er hier steht.', [], self::TRAIL);
    }

    /** @param array{title: string, summary: string, body: string, visibility: string} $values @return list<Field> */
    private static function fields(Context $c, array $values): array
    {
        return [
            Field::text('title', 'Überschrift', $c->old('title', $values['title']), ['required' => true, 'max' => 200]),
            Field::textarea('summary', 'Kurzfassung', $c->old('summary', $values['summary']), ['max' => 2000, 'rows' => 3, 'help' => 'Steht in Übersichten und bei Partnern.']),
            Field::textarea('body', 'Text', $c->old('body', $values['body']), ['max' => 200000, 'rows' => 8]),
            Field::radio('visibility', 'Sichtbar für', self::visibility(), (string)$c->old('visibility', $values['visibility']), ['required' => true]),
        ];
    }

    /** @return array<string, string> */
    private static function visibility(): array
    {
        return \array_intersect_key(Events::VISIBILITY, \array_flip(Bulletin::VISIBILITY));
    }

    /** @return array{title: string, summary: string, body: string} */
    private static function text(Context $c): array
    {
        return ['title' => $c->post('title'), 'summary' => $c->post('summary'), 'body' => $c->post('body')];
    }

    private function settings(Context $c): Page|Response
    {
        self::demand($c);
        $bulletin = $this->node->bulletin();
        $settings = $bulletin->settings($c->state);
        if ($c->isPost()) {
            $modes = [];
            foreach (\array_keys($settings['modes']) as $id) {
                $modes[$id] = $c->post('mode_' . $id);
            }
            $limit = $c->post('limit');
            $bulletin->save($c->state, $modes, \ctype_digit($limit) ? (int)$limit : -1, $c->post('visibility'), $c->post('review') === '1');

            return $c->redirect('nachrichten/einstellungen', 'Gespeichert.');
        }
        $fields = [];
        foreach ($bulletin->occasions($c->state) as $id => $occasion) {
            $fields[] = Field::select('mode_' . $id, $occasion->title, Bulletin::MODES, (string)$c->old('mode_' . $id, $settings['modes'][$id]), ['help' => $occasion->text]);
        }

        return new Page('Nachrichten von selbst', [
            Block::form('nachrichten/einstellungen', [
                Block::fieldset('Anlässe', $fields),
                Block::fieldset('Für alle Anlässe', [
                    Field::make('number', 'limit', 'Höchstens so viele Meldungen am Tag sofort', $c->old('limit', (string)$settings['limit']), ['required' => true, 'min' => 0, 'max' => 50, 'help' => 'Was darüber hinausgeht, wird ein Entwurf.']),
                    Field::radio('visibility', 'Sichtbar für', self::visibility(), (string)$c->old('visibility', $settings['visibility']), ['required' => true, 'help' => 'Bei einem Entwurf kannst du das noch ändern.']),
                ]),
                Block::fieldset('Beiträge von Figuren und Firmen', [
                    Field::checkbox('review', 'Erst nach Freigabe veröffentlichen', $settings['review'], ['help' => 'Jeder Beitrag wartet dann unter „Entwürfe“, bis jemand ihn freigibt, der für den Staat veröffentlichen darf. Behörden schreiben weiter ohne Freigabe.']),
                ]),
            ], 'Speichern'),
        ], 'Geschieht etwas im Staat, entsteht daraus eine Meldung in festen Worten. Du bestimmst, ob sie gleich erscheint oder erst als Entwurf auf dich wartet. Entwürfe verfallen nach ' . Bulletin::EXPIRES . ' Tagen.', [], self::TRAIL);
    }

    // Verträge gibt ein Mensch bekannt, solange die andere Seite schweigt

    /** @return list<Block> */
    private function offerTreaty(Context $c, CaseFile $case): array
    {
        return $this->mayAnnounce($c, $case) ? [Block::buttons([new Button('Öffentlich bekannt geben', 'nachrichten/vertrag/' . $case->id, [], 'newspaper')])] : [];
    }

    private function mayAnnounce(Context $c, CaseFile $case): bool
    {
        return $case->type() === 'treaty' && \in_array($case->status, ['in_force', 'terminated'], true) && $case->frozen === null
            && \in_array($c->state->entityId(), \array_column($case->ownParties(), 'id'), true) && self::may($c) && !$this->node->bulletin()->core()->isAnnounced($c->state, $case);
    }

    private function treaty(Context $c): Page|Response
    {
        $case = $this->node->cases()->find($c->state, $c->param('id'));
        if ($case === null || (!$c->isGameMaster() && ($c->figure() === null || !$this->node->cases()->visibleTo($c->actor(), $case)))) {
            throw UserError::notFound('Der Vertrag');
        }
        self::demand($c);
        if (!$this->mayAnnounce($c, $case)) {
            throw new UserError('Dieser Vertrag lässt sich nicht bekannt geben. Er gilt noch nicht, oder es gibt schon eine Bekanntmachung.');
        }
        if ($c->isPost()) {
            $id = $this->node->bulletin()->announceTreaty($c->state, self::actor($c), $case, self::text($c), $c->post('visibility'));

            return $c->redirect('nachrichten/' . $id, 'Der Vertrag ist bekannt gegeben.');
        }

        return new Page('Vertrag bekannt geben', [
            Block::notice('Sprich dich vorher mit den anderen Vertragsparteien ab. Der Vertragstext selbst wird nicht veröffentlicht.', 'warning'),
            Block::form('nachrichten/vertrag/' . $case->id, self::fields($c, $this->node->bulletin()->core()->treaty($c->state, $case, 0)->text() + ['visibility' => 'public']), 'Veröffentlichen', ['cancel' => 'vorgaenge/' . $case->id]),
        ], '', [], ['nachrichten' => 'Nachrichten']);
    }
}
