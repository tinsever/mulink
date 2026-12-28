<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Events\CoreOccasions;
use MuLink\Events\Events;
use MuLink\Events\Issuer;
use MuLink\Http\Response;
use MuLink\Identity\Entity;
use MuLink\Services\Diplomacy;
use MuLink\Support\Clock;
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

/** Nachrichten und Bekanntmachungen aus dem eigenen Staat und von Partnern. */
final class NewsScreen extends Screen
{
    private const PER_PAGE = 20;

    /** Themen, zu denen Menschen Beiträge schreiben. */
    private const WRITABLE = ['news.article', 'news.announcement', 'news.event'];

    public function register(Ui $ui): void
    {
        $o = ['nav' => 'nachrichten', 'public' => true, 'area' => 'news'];
        $ui->route('nachrichten', $this->list(...), $o);
        $ui->route('nachrichten/neu', $this->write(...), ['nav' => 'nachrichten', 'figure' => true, 'area' => 'news']);
        $ui->route('nachrichten/{id}', $this->read(...), $o);
        $ui->nav('world', 'nachrichten', 'Nachrichten', 'nachrichten', ['icon' => 'newspaper', 'sort' => 10, 'public' => true, 'area' => 'news']);
    }

    private function list(Context $c): Page
    {
        $view = $c->query('ansicht', 'alle');
        $topic = $c->query('thema');
        $page = $c->page();
        $filter = $c->session->accountId() === null ? ['visibility' => ['public']] : [];
        if ($view === 'eigene') {
            $filter['own'] = true;
        } elseif ($view === 'international') {
            $filter['own'] = false;
        }
        $origin = $c->query('staat');
        if ($origin !== '') {
            $filter['origin'] = $origin;
        }
        // Preislisten und Kurse kommen täglich. Zwischen den Nachrichten stehen sie nur, wenn jemand nach ihnen fragt.
        $topics = ['' => 'Alle Themen'] + $this->node->modules()->topics($c->state);
        $hasFigures = \array_intersect(Events::FIGURES, \array_keys($topics)) !== [];
        if ($topic !== '') {
            $filter['topic'] = $topic;
        } elseif ($hasFigures) {
            $filter['figures'] = $view === 'zahlen';
        }
        $rows = $this->node->events()->list($c->state, $filter, self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE);
        $may = $c->principalOptions('events.publish') !== [];

        return new Page('Nachrichten', [
            Block::tabs([
                ['title' => 'Alle', 'route' => 'nachrichten', 'active' => $view === 'alle'],
                ['title' => $c->state->name, 'route' => 'nachrichten', 'params' => ['ansicht' => 'eigene'], 'active' => $view === 'eigene'],
                ['title' => 'International', 'route' => 'nachrichten', 'params' => ['ansicht' => 'international'], 'active' => $view === 'international'],
                ...($hasFigures ? [['title' => 'Preise und Kurse', 'route' => 'nachrichten', 'params' => ['ansicht' => 'zahlen'], 'active' => $view === 'zahlen']] : []),
            ]),
            Block::form('nachrichten', [
                Field::hidden('ansicht', $view), Field::select('thema', 'Thema', $topics, $topic), Field::select('staat', 'Staat', ['' => 'Alle Staaten'] + $c->partnerOptions(true), $origin),
            ], 'Filtern', ['method' => 'get', 'compact' => true, 'style' => '']),
            Block::items(\array_map(fn (array $e): array => self::item($c, $e, $topics), \array_slice($rows, 0, self::PER_PAGE)), 'Keine Nachrichten gefunden.'),
            Block::pages($page, \count($rows) > self::PER_PAGE ? $page + 1 : $page, 'nachrichten', \array_filter(['ansicht' => $view, 'thema' => $topic, 'staat' => $origin])),
            ...FeedScreen::subscribe($c, \array_filter(['topic' => $topic, 'partners' => $view === 'eigene' || $origin === $c->state->id ? '' : '1'])),
        ], '', $may ? [new Button('Beitrag schreiben', 'nachrichten/neu', [], 'pen', true)] : []);
    }

    /** @param array<string, mixed> $e @param array<string, string> $topics @return array<string, mixed> */
    private static function item(Context $c, array $e, array $topics): array
    {
        return [
            'title' => $e['title'], 'text' => \mb_strimwidth((string)$e['summary'], 0, 260, '…'), 'route' => 'nachrichten/' . $e['id'],
            'meta' => [$c->stateName($e['origin']) . ($e['source']['id'] === $e['origin'] . '.state' ? '' : ", {$e['source']['name']}"), Events::topicTitle($e, $topics), Inline::time((int)$e['at'])],
        ];
    }

    private function read(Context $c): Page|Response
    {
        // Kennungen vergibt jeder Staat selbst. Eindeutig sind nur die Zeile oder die eigenen Kennungen.
        $id = $c->param('id');
        $event = $this->node->events()->find($c->state, (\ctype_digit($id) ? ['row' => (int)$id] : ['id' => $id, 'own' => true]) + ['withdrawn' => true]) ?? throw UserError::notFound('Diese Nachricht');
        if ($event['visibility'] !== 'public' && $c->session->accountId() === null) {
            throw UserError::denied('Bitte melde dich an, um diese Nachricht zu lesen.');
        }
        $mayWithdraw = (bool)$event['own'] && $event['withdrawn_at'] === null && $c->figure() !== null && $this->node->entities()->findLocal($event['source']['id']) !== null && $c->may($event['source']['id'], 'events.publish');
        if ($c->isPost()) {
            if (!$mayWithdraw) {
                throw UserError::denied();
            }
            $this->node->events()->withdraw($c->state, $c->actor(), $event['event_id']);

            return $c->redirect('nachrichten', 'Der Beitrag ist zurückgezogen. Abonnenten sind informiert.');
        }
        $topics = $this->node->modules()->topics($c->state);
        $actor = $event['source']['actor'] ?? null;
        $blocks = [];
        if ($event['withdrawn_at'] !== null) {
            $blocks[] = Block::notice('Der Herausgeber hat diesen Beitrag zurückgezogen oder ersetzt.', 'warning');
        }
        if ($event['summary'] !== '') {
            $blocks[] = Block::text($event['summary']);
        }
        if ($event['body'] !== '') {
            $blocks[] = Block::text($event['body'], $event['topic'] === 'news.announcement' && Issuer::isAuthority($event['source']));
        }
        $data = $event['data'];
        $facts = [];
        if ($event['topic'] === 'news.event') {
            // `start` und `end` stehen in Terminen, die vor der Angleichung an die Spezifikation entstanden sind.
            $time = static fn (mixed $value): ?Inline => \is_string($value) && Clock::isDateOrTime($value) ? Inline::time($value) : null;
            $facts = [
                'Beginn' => $time($data['startsAt'] ?? $data['start'] ?? null), 'Ende' => $time($data['endsAt'] ?? $data['end'] ?? null),
                'Ort' => \is_string($data['place'] ?? null) ? \mb_strimwidth($data['place'], 0, 200, '…') : null,
            ];
        }
        // Profile aus anderen Staaten sehen nur Angemeldete.
        $linked = Entity::isId($event['source']['id'] ?? null) && ($c->session->accountId() !== null || Entity::stateOf($event['source']['id']) === $c->state->id);
        $blocks[] = Block::facts($facts + [
            'Herausgeber' => $linked ? Inline::link($event['source']['name'], 'adressbuch/' . $event['source']['id']) : (string)$event['source']['name'],
            'Unterzeichnet von' => \is_array($actor) ? CaseForm::actor($actor) : null, 'Staat' => $c->stateName($event['origin']),
            'Veröffentlicht' => Inline::time((int)$event['at']), 'Thema' => Events::topicTitle($event, $topics), 'Sichtbar für' => Events::VISIBILITY[$event['visibility']],
        ]);
        $link = $this->node->bulletin()->link($c, $event);
        if ($link !== null) {
            $blocks[] = Block::buttons([$link]);
        }
        \array_push($blocks, ...$this->node->ui()->extensions('event:' . $event['topic'], $c, $event));
        if ($data !== [] && !\in_array($event['topic'], [...self::WRITABLE, Diplomacy::TOPIC, CoreOccasions::TREATY, 'state.office'], true)) {
            $blocks[] = Block::details('Angaben für Programme', [Block::copy('Daten', (string)\json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES))]);
        }
        if ($mayWithdraw) {
            $blocks[] = Block::form('nachrichten/' . $event['id'], [], 'Beitrag zurückziehen', ['style' => 'danger', 'confirm' => 'Den Beitrag zurückziehen? Partner bekommen einen Hinweis.']);
        }

        return new Page($event['title'], $blocks, '', [], ['nachrichten' => 'Nachrichten'], Inline::badge(Events::topicTitle($event, $topics), 'neutral'));
    }

    private function write(Context $c): Page|Response
    {
        $sources = $c->principalOptions('events.publish');
        if ($sources === []) {
            throw UserError::denied('Für Bekanntmachungen brauchst du ein Amt mit dieser Befugnis.');
        }
        if ($c->isPost()) {
            $source = $c->post('source');
            $topic = $c->post('topic');
            if (!isset($sources[$source]) || !\in_array($topic, self::WRITABLE, true)) {
                throw new UserError('Bitte wähle Herausgeber und Art des Beitrags.', 'source');
            }
            $data = [];
            if ($topic === 'news.event') {
                if ($c->post('start') === '') {
                    throw new UserError('Ein Termin braucht einen Beginn.', 'start');
                }
                $data = \array_filter([
                    'startsAt' => CaseForm::datetime($c, $c->post('start'), 'Beginn', 'start'), 'endsAt' => $c->post('end') === '' ? null : CaseForm::datetime($c, $c->post('end'), 'Ende', 'end'),
                    'place' => \mb_substr($c->post('place'), 0, 200),
                ], static fn (?string $value): bool => $value !== null && $value !== '');
                // Beide Zeiten stehen in UTC und gleicher Schreibweise.
                if (isset($data['endsAt']) && $data['endsAt'] < $data['startsAt']) {
                    throw new UserError('Das Ende liegt vor dem Beginn.', 'end');
                }
            }
            $bulletin = $this->node->bulletin();
            $id = $bulletin->present($c->state, $c->actor(), $this->node->entities()->local($source), $topic, $c->post('title'), $c->post('summary'), $data, [
                'visibility' => $c->post('visibility'), 'audience' => $c->postList('audience'), 'body' => \mb_substr($c->post('body'), 0, 200000), 'id' => $c->stepId(),
            ], $c->isGameMaster());
            if ($bulletin->statusOf($c->state, $id) !== 'published') {
                return $c->redirect('nachrichten', 'Dein Beitrag ist eingereicht. Er erscheint, sobald ihn jemand freigibt. Du bekommst Bescheid.');
            }

            return $c->redirect('nachrichten/' . $id, 'Der Beitrag ist veröffentlicht.');
        }
        $partners = $c->partnerOptions();
        $kinds = [
            'news.article' => ['Nachricht', 'Berichte und Neuigkeiten'], 'news.announcement' => ['Amtliche Bekanntmachung', 'Beschlüsse, Verordnungen, Hinweise einer Behörde. Nur für den Staat und seine Behörden.'], 'news.event' => ['Termin', 'Mit Beginn und Ort'],
        ];
        if (\array_filter(\array_keys($sources), fn (string $id): bool => $this->node->entities()->local($id)->isAuthority()) === []) {
            unset($kinds['news.announcement']);
        }

        return new Page('Beitrag schreiben', [Block::form('nachrichten/neu', [
            Field::select('source', 'Herausgeber', $sources, (string)$c->old('source', $c->query('als')), ['required' => true] + ($c->isGameMaster() || !$this->node->bulletin()->settings($c->state)['review'] ? [] : ['help' => 'Beiträge von Figuren und Firmen erscheinen erst, wenn der Staat sie freigibt.'])),
            Field::radio('topic', 'Art', $kinds, (string)$c->old('topic', 'news.article'), ['required' => true]),
            Field::text('title', 'Überschrift', $c->old('title'), ['required' => true, 'max' => 200]),
            Field::textarea('summary', 'Kurzfassung', $c->old('summary'), ['max' => 2000, 'rows' => 3, 'help' => 'Steht in Übersichten und bei Partnern.']),
            Field::textarea('body', 'Text', $c->old('body'), ['max' => 200000, 'rows' => 14]),
            Block::fieldset('Nur für Termine', [
                Field::make('datetime', 'start', 'Beginn', $c->old('start')), Field::make('datetime', 'end', 'Ende', $c->old('end')), Field::text('place', 'Ort', $c->old('place'), ['max' => 200]),
            ], '', $c->old('topic') !== 'news.event'),
            Field::radio('visibility', 'Sichtbar für', Events::VISIBILITY, (string)$c->old('visibility', 'public'), ['required' => true]),
            ...($partners === [] ? [] : [Field::checks('audience', 'Ausgewählte Staaten', $partners, (array)$c->old('audience', []), ['help' => 'Nur bei „Ausgewählte Staaten“.'])]),
        ], 'Veröffentlichen', ['cancel' => 'nachrichten'])], '', [], ['nachrichten' => 'Nachrichten']);
    }
}
