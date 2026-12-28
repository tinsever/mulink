<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Apps\Portals;
use MuLink\Http\Response;
use MuLink\Identity\Entity;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Verknüpfung von Figuren mit eigenen Portalen: Zustimmung auf der Seite der Figur, Übersicht für die Spielleitung. */
final class PortalScreen extends Screen
{
    private const TONES = ['asked' => 'warning', 'linked' => 'success', 'declined' => 'neutral', 'ended' => 'neutral'];

    private const WAYS = ['figure' => 'Figur hat zugestimmt', 'login' => 'Anmeldung im Portal', 'gamemaster' => 'Spielleitung'];

    private const PAGE = 100;

    /** So viele Zeilen nimmt das Feld für viele Personen an */
    private const LINES = 500;

    public function register(Ui $ui): void
    {
        $ui->route('figuren/{id}/portale', $this->answer(...), ['nav' => 'figuren']);
        $ui->route('anwendungen/{id}/personen', $this->persons(...), ['nav' => 'anwendungen', 'gameMaster' => true]);
        $ui->extend('figure', $this->ofFigure(...));
    }

    /** @return list<Block> */
    private function ofFigure(Context $c, Entity $figure): array
    {
        $route = "figuren/{$figure->id}/portale";
        $blocks = $items = [];
        foreach ($this->node->portals()->ofFigure($figure->id) as $row) {
            if ($row['status'] === 'asked') {
                $blocks[] = Block::form($route, [
                    Field::hidden('link', $row['id']),
                    Field::make('static', 'who', "„{$row['label']}“ möchte diese Figur verknüpfen", "{$row['owner']} führt dort die Nummer {$row['number']}. Mit deiner Zustimmung stellt das Portal der Figur Nachweise aus und erfährt, wenn sich ihr Name ändert oder sie ruht. Dein Konto und deine anderen Figuren bleiben verborgen."),
                ], 'Zustimmen', ['id' => 'answer', 'value' => ['decision', 'yes'], 'secondary' => [['Ablehnen', 'decision', 'no']]]);
            } else {
                $items[] = [
                    'title' => $row['label'], 'text' => "{$row['owner']}, Nummer {$row['number']}", 'meta' => [self::WAYS[$row['origin']] ?? '', Inline::day((int)$row['at'])],
                    'actions' => [Inline::post('Beenden', $route, ['_form' => 'end', 'link' => $row['id']], '', 'Verknüpfung beenden? Das Portal stellt der Figur dann nichts Neues mehr aus. Vorhandene Nachweise bleiben.')],
                ];
            }
        }
        if ($items !== []) {
            $blocks[] = Block::items($items);
        }

        return $blocks === [] ? [] : [Block::section('Eigene Portale', $blocks, 'Portale deines Staates, die diese Figur unter einer eigenen Nummer führen.', [], 'portale')];
    }

    private function answer(Context $c): Response
    {
        $figure = $this->node->entities()->findLocal($c->param('id'));
        if ($figure === null || $figure->stateId !== $c->state->id) {
            throw UserError::notFound('Diese Figur');
        }
        $route = 'figuren/' . $figure->id;
        if (!$c->isPost()) {
            return $c->redirect($route);
        }
        // Zustimmen kann nur, wer die Figur führt. Die Spielleitung trägt sich mit einem eigenen Weg ein, der als solcher sichtbar bleibt.
        if (!$this->node->entities()->isController($figure->id, $c->accountId())) {
            throw UserError::denied('Darüber entscheidet, wer die Figur führt.');
        }
        if ($c->form() === 'end') {
            if (!\in_array($c->post('link'), \array_column($this->node->portals()->ofFigure($figure->id), 'id'), true)) {
                throw UserError::notFound('Diese Verknüpfung');
            }
            $this->node->portals()->end($c->state, $c->post('link'), 'figure');

            return $c->redirect($route, 'Die Verknüpfung ist beendet.');
        }
        $agrees = $c->post('decision') === 'yes';
        $this->node->portals()->answer($c->state, $figure, $c->post('link'), $agrees);

        return $c->redirect($route, $agrees ? 'Die Figur ist verknüpft.' : 'Du hast abgelehnt. Das Portal kann frühestens in 30 Tagen noch einmal fragen.');
    }

    private function persons(Context $c): Page|Response
    {
        $app = $this->node->apps()->get($c->state, $c->param('id'));
        $owner = $this->node->entities()->local($app['entity_id']);
        $route = "anwendungen/{$app['id']}/personen";
        if ($c->isPost()) {
            return $this->change($c, $app, $owner, $route);
        }
        $search = \mb_substr($c->query('suche'), 0, 80);
        $page = $c->page();
        $rows = $this->node->portals()->persons($owner, self::PAGE + 1, ($page - 1) * self::PAGE, $search);
        $more = \count($rows) > self::PAGE;
        $rows = \array_slice($rows, 0, self::PAGE);
        $counts = $this->node->portals()->counts($owner);

        return new Page('Verknüpfte Personen', [
            Block::form($route, [Field::make('search', 'suche', 'Nummer oder Name', $search)], 'Suchen', ['method' => 'get', 'compact' => true, 'style' => '']),
            Block::table(['number' => 'Nummer', 'figure' => 'Figur', 'status' => 'Stand', 'way' => 'Grundlage', 'at' => 'Seit', 'action' => ''], \array_map(fn (array $r): array => [
                'number' => $r['number'], 'figure' => Inline::link((string)$r['figure'], 'adressbuch/' . $r['entity_id']), 'status' => Inline::badge(Portals::LINKS[$r['status']] ?? $r['status'], self::TONES[$r['status']] ?? 'neutral'),
                'way' => $r['status'] === 'linked' ? (self::WAYS[$r['origin']] ?? '') : '', 'at' => Inline::day((int)$r['at']),
                'action' => \in_array($r['status'], ['asked', 'linked'], true) ? Inline::post('Beenden', $route, ['_form' => 'end', 'link' => $r['id']], '', 'Diese Verknüpfung beenden?') : '',
            ], $rows), $search === '' ? 'Noch keine Personen. Das Portal fragt die Figuren über die Schnittstelle, oder du trägst sie hier ein.' : 'Nichts gefunden.'),
            Block::pages($page, $more ? $page + 1 : $page, $route, \array_filter(['suche' => $search])),
            Block::details('Person verknüpfen', [Block::form($route, [
                Field::text('number', 'Nummer im Portal', $c->old('number', '', 'link'), ['required' => true, 'max' => 80, 'placeholder' => 'B-104']), Field::entity('figure', 'Figur', $c->old('figure', '', 'link'), ['required' => true, 'kinds' => ['person']]),
            ], 'Verknüpfen', ['id' => 'link'])], $c->form() === 'link'),
            Block::details('Viele auf einmal', [Block::form($route, [
                Field::textarea('lines', 'Nummer und Adresse', $c->old('lines', '', 'list'), ['required' => true, 'max' => 200000, 'rows' => 10, 'placeholder' => "B-104;clara.degen@{$c->state->address}", 'help' => 'Je Zeile eine Person, getrennt durch ein Semikolon. Höchstens ' . self::LINES . ' Zeilen. Stimmt eine Zeile nicht, wird keine übernommen.']),
            ], 'Alle verknüpfen', ['id' => 'list'])], $c->form() === 'list'),
        ], "{$counts['linked']} verknüpft, {$counts['asked']} " . ($counts['asked'] === 1 ? 'wartet' : 'warten') . ' auf Zustimmung. Trage nur Personen ein, die davon wissen. Jede bekommt eine Mitteilung und kann die Verknüpfung beenden.', [], ['anwendungen' => 'Anwendungen', 'anwendungen/' . $app['id'] => $app['name']]);
    }

    /** @param array<string, mixed> $app */
    private function change(Context $c, array $app, Entity $owner, string $route): Response
    {
        $portals = $this->node->portals();
        switch ($c->form()) {
            case 'end':
                $portals->end($c->state, $c->post('link'), 'gamemaster');
                $this->log($c, 'person.end', $app, 1);

                return $c->redirect($route, 'Die Verknüpfung ist beendet.');
            case 'link':
                $figure = CaseForm::resolve($c, $c->post('figure'), 'figure');
                foreach ($portals->assign($c->state, $owner, $app['name'], [[$c->post('number'), $figure]]) as $error) {
                    throw new UserError($error, 'number');
                }
                $this->log($c, 'person.link', $app, 1);

                return $c->redirect($route, 'Die Figur ist verknüpft und hat eine Mitteilung bekommen.');
            case 'list':
                $count = $this->import($c, $app, $owner);
                $this->log($c, 'person.link', $app, $count);

                return $c->redirect($route, $count === 1 ? 'Eine Person ist verknüpft.' : "{$count} Personen sind verknüpft.");
        }
        throw UserError::notFound('Diese Aktion');
    }

    /** @param array<string, mixed> $app */
    private function import(Context $c, array $app, Entity $owner): int
    {
        $lines = \array_values(\array_filter(\array_map(\trim(...), \explode("\n", $c->post('lines'))), static fn (string $line): bool => $line !== ''));
        if ($lines === [] || \count($lines) > self::LINES) {
            throw new UserError('Bitte gib 1 bis ' . self::LINES . ' Zeilen ein.', 'lines');
        }
        $pairs = $errors = [];
        foreach ($lines as $i => $line) {
            [$number, $address] = \array_map(\trim(...), \preg_split('/[;\t]/', $line, 2) + ['', '']);
            $figure = $this->node->entities()->byName($c->state, \explode('@', \strtolower($address))[0]);
            if ($figure === null || \strtolower($address) !== $figure->address) {
                $errors[$i] = $address === '' ? 'Es fehlt das Semikolon mit der Adresse dahinter.' : "{$address} gibt es hier nicht.";
                continue;
            }
            $pairs[$i] = [$number, $figure];
        }
        if ($errors === []) {
            $errors = $this->node->portals()->assign($c->state, $owner, $app['name'], $pairs);
        }
        if ($errors !== []) {
            $shown = \array_slice($errors, 0, 5, true);
            throw new UserError(\implode(' ', \array_map(static fn (int $i, string $why): string => 'Zeile ' . ($i + 1) . ": {$why}", \array_keys($shown), $shown)) . (\count($errors) > 5 ? ' Dazu ' . (\count($errors) - 5) . ' weitere Fehler.' : '') . ' Übernommen ist noch nichts.', 'lines');
        }

        return \count($pairs);
    }

    /** @param array<string, mixed> $app */
    private function log(Context $c, string $action, array $app, int $count): void
    {
        $this->node->audit()->add($c->state->id, $c->accountId(), $action, ['name' => $app['name'], 'count' => $count]);
    }
}
