<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Http\Response;
use MuLink\Http\Url;
use MuLink\Modules\Extent;
use MuLink\Site\Home;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Übersicht, Benachrichtigungen und Wechsel der Figur. */
final class Start extends Screen
{
    public function register(Ui $ui): void
    {
        $ui->route('', $this->overview(...), ['public' => true, 'nav' => 'start']);
        $ui->route('mitteilungen', $this->notifications(...), ['nav' => 'mitteilungen']);
        $ui->route('figur-wechseln', $this->switch(...));
        $this->sections($this->node->site()->home);
        $ui->nav('start', 'start', 'Übersicht', '', ['icon' => 'house', 'sort' => 0, 'public' => true]);
        $ui->nav('start', 'mitteilungen', 'Mitteilungen', 'mitteilungen', [
            'icon' => 'bell', 'sort' => 10, 'in' => Extent::EVERY,
            // Im kleinen Umfang steht der Punkt nur da, wenn es etwas zu lesen gibt.
            'visible' => fn (Context $c): bool => !$this->node->extent()->isPlain($c->state) || $this->node->notifications()->unread($c->accountId()) > 0,
            'count' => fn (Context $c): int => $this->node->notifications()->unread($c->accountId()),
        ]);
    }

    /** Fertige Abschnitte der Startseite. Reihenfolge und Auswahl bestimmt der Betreiber, siehe `Site\Home`. */
    private function sections(Home $home): void
    {
        $guest = ['for' => ['guest']];
        $member = ['for' => ['member']];
        $home->section('vorstellung', 'Vorstellung des Staates', $this->about(...), $guest + ['sort' => 0, 'hint' => 'Beschreibung, Adresse und Kontakt aus dem Staatsprofil']);
        $home->section('meldungen', 'Das braucht Aufmerksamkeit', static fn (Context $c): array => AlertScreen::box($c), $member + ['sort' => 10, 'hint' => 'Erscheint nur, wenn etwas ansteht']);
        $home->section('erste-schritte', 'Erste Schritte', static fn (Context $c): array => FirstStepsScreen::box($c), $member + ['sort' => 20, 'hint' => 'Hilft neuen Figuren in den ersten Tagen']);
        $home->section('zahlen', 'Das Wichtigste in Zahlen', $this->numbers(...), $member + ['sort' => 30]);
        $home->section('aktuelles', 'Aktuelles', $this->news(...), ['sort' => 60, 'area' => 'news', 'hint' => 'Die neuesten Nachrichten aus diesem Staat und von Partnern']);
        $home->section('leistungen', 'Leistungen', $this->services(...), ['sort' => 70, 'area' => 'services', 'on' => false, 'hint' => 'Was die Behörden anbieten']);
        $home->section('partner', 'Verbundene Staaten', $this->partners(...), ['sort' => 80, 'on' => false, 'hint' => 'Mit Wappen oder Flagge']);
    }

    private function overview(Context $c): Page|Response
    {
        $extent = $this->node->extent();
        if ($c->session->accountId() !== null) {
            if ($c->isGameMaster() && $extent->isBeginning($c->state)) {
                return $c->redirect(ExtentScreen::SETUP);
            }
            $home = $extent->isPlain($c->state) ? $extent->home($c->state) ?? ($c->isGameMaster() ? ExtentScreen::SETTINGS : null) : null;
            if ($home !== null) {
                return Response::redirect($c->url($home), 303);
            }
        }
        $blocks = [];
        if ($c->session->accountId() !== null && $c->figure() === null && $c->session->mayCreateFigures()) {
            $blocks[] = Block::notice('Du hast noch keine Figur. ' . $this->purpose($c), 'info', new Button('Figur anlegen', 'figuren/neu', [], 'plus', true));
        }

        return new Page($c->state->name, [...$blocks, ...$this->node->site()->home->blocks($c)], $c->state->text('motto'));
    }

    /** @return list<Block> */
    private function about(Context $c): array
    {
        $website = $c->state->text('website');
        $text = $c->state->text('description');

        return [Block::split($text === '' ? [] : [Block::text($text)], [Block::facts([
            'Adresse' => $c->state->address, 'Webseite' => Url::isWeb($website) ? Inline::link((string)\preg_replace('#^https?://|/$#', '', $website), $website, [], true) : null, 'Kontakt' => $c->state->text('contact'),
        ])], false, 'about')];
    }

    /** @return list<Block> */
    private function numbers(Context $c): array
    {
        if ($c->figure() === null) {
            return [];
        }
        $ids = \array_map(static fn ($e): string => $e->id, $c->principals('mail.send'));
        $todo = CaseScreen::countTodo($c);

        return [Block::tiles([
            ['label' => 'Ungelesene Post', 'value' => (string)$this->node->mailbox()->unread($ids), 'route' => 'post'],
            ...(!CaseScreen::hasCases($c) ? [] : [
                ['label' => 'Vorgänge, die auf dich warten', 'value' => \number_format($todo, 0, ',', '.'), 'route' => 'vorgaenge?ansicht=wartend', 'tone' => $todo === 0 ? 'neutral' : 'warning'],
                ['label' => 'Laufende Vorgänge', 'value' => \number_format(CaseScreen::countReadable($c, ['open' => true]), 0, ',', '.'), 'route' => 'vorgaenge'],
            ]),
        ])];
    }

    /** @return list<Block> */
    private function news(Context $c): array
    {
        $news = $this->node->events()->list($c->state, ['figures' => false] + ($c->session->accountId() === null ? ['visibility' => ['public']] : []), 8);

        return [Block::section('Aktuelles', [Block::items(\array_map(fn (array $e): array => [
            'title' => $e['title'], 'text' => \mb_strimwidth((string)$e['summary'], 0, 220, '…'), 'route' => 'nachrichten/' . $e['id'],
            'meta' => [$c->stateName($e['origin']), Inline::time((int)$e['at'])],
        ], $news), 'Noch keine Nachrichten.')], '', [new Button('Alle Nachrichten', 'nachrichten')], 'aktuelles')];
    }

    /** @return list<Block> */
    private function services(Context $c): array
    {
        $offers = \array_map(static fn (array $o): array => ['description' => \mb_strimwidth((string)$o['description'], 0, 180, '…')] + $o, \array_slice($this->node->offers()->list($c->state), 0, 8));
        if ($offers === []) {
            return [];
        }

        return $c->session->accountId() !== null
            ? [Block::section('Leistungen', [CaseScreen::offers($c, $offers)], '', [new Button('Alle Leistungen', 'leistungen')], 'leistungen')]
            : [Block::section('Leistungen', [Block::items(\array_map(static fn (array $o): array => ['title' => $o['title'], 'text' => $o['description'], 'meta' => [$o['institution_name']]], $offers))], '', [], 'leistungen')];
    }

    /** @return list<Block> */
    private function partners(Context $c): array
    {
        $rows = [];
        foreach ($this->node->peers()->connected($c->state) as $peer) {
            $rows[] = ['name' => Inline::state((string)$peer['name'], (string)$peer['address'], $c->stateEmblem($peer['peer_id']))] + ($c->session->accountId() === null ? [] : ['_route' => 'diplomatie/' . $peer['peer_id']]);
        }

        return $rows === [] ? [] : [Block::section('Verbundene Staaten', [Block::table(['name' => 'Staat'], $rows)], '', [], 'partner')];
    }

    /** Wozu eine Figur in diesem Staat gut ist. */
    private function purpose(Context $c): string
    {
        $uses = \array_keys(\array_filter([
            'schreibst Post' => $this->node->areas()->isBuiltin($c->state, 'mail'), 'stellst Anträge' => $this->node->areas()->openable($c->state) !== [], 'übernimmst Ämter' => true,
        ]));
        $last = \array_pop($uses);
        $text = $uses === [] ? $last : \implode(', ', $uses) . " und {$last}";

        return 'Mit einer Figur ' . \preg_replace('/^\S+/u', '$0 du', $text) . '.';
    }

    private function notifications(Context $c): Page|Response
    {
        if ($c->isPost()) {
            $this->node->notifications()->markRead($c->accountId());

            return $c->redirect('mitteilungen', 'Alle Mitteilungen sind als gelesen markiert.');
        }
        $items = $this->node->notifications()->list($c->accountId(), 60);

        return new Page('Mitteilungen', [
            Block::items(\array_map(static fn (array $n): array => [
                'title' => $n['title'], 'text' => $n['body'], 'route' => $n['route'], 'unread' => $n['read_at'] === null, 'meta' => [Inline::time((int)$n['created_at'])],
            ], $items), 'Keine Mitteilungen.'),
            ...($items === [] ? [] : [Block::form('mitteilungen', [], 'Alle als gelesen markieren', ['style' => ''])]),
        ]);
    }

    private function switch(Context $c): Response
    {
        if ($c->isPost()) {
            $c->switchFigure($c->post('figure'));
        }
        $back = $c->post('back');

        return $c->redirect(\preg_match('#^[a-z0-9/:._-]*$#iD', $back) === 1 ? $back : '', $c->figure() === null ? '' : 'Du handelst jetzt als ' . $c->figure()->name . '.');
    }
}
