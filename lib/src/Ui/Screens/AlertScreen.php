<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Services\Alert;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Lagebericht: was stehen geblieben ist und wer sich darum kümmern kann. */
final class AlertScreen extends Screen
{
    /** So viele Punkte zeigt der Kasten auf der Übersicht */
    private const SHORT = 10;

    public function register(Ui $ui): void
    {
        $ui->route('lagebericht', $this->show(...), ['nav' => 'lagebericht']);
        $ui->nav('start', 'lagebericht', 'Lagebericht', 'lagebericht', ['icon' => 'triangle-exclamation', 'under' => 'mitteilungen', 'visible' => self::concerns(...)]);
    }

    /** Bekommt diese Person überhaupt je einen Punkt? */
    private static function concerns(Context $c): bool
    {
        return $c->isGameMaster() || \array_filter($c->figures(), static fn (Entity $f): bool => $c->node->authority()->officesOf($f->id) !== []) !== [];
    }

    /** Punkte für alle Figuren des Kontos: Wer ein Amt mit der zweiten Figur führt, soll es auch dann erfahren. @return list<Alert> */
    private static function alerts(Context $c): array
    {
        return $c->node->alerts()->visible($c->state, \array_map(static fn (Entity $f): Actor => Actor::figure($f), $c->figures()), $c->isGameMaster(), $c->isOperator());
    }

    /** Kasten für die Übersicht. Er fehlt, wenn nichts ansteht. @return list<Block> */
    public static function box(Context $c): array
    {
        $alerts = $c->session->accountId() === null ? [] : self::alerts($c);
        $more = \count($alerts) - self::SHORT;

        return $alerts === [] ? [] : [Block::section(
            'Das braucht Aufmerksamkeit',
            [self::items(\array_slice($alerts, 0, self::SHORT))],
            $more > 0 ? 'Hier stehen die wichtigsten Punkte. ' . ($more === 1 ? 'Einer steht noch' : "{$more} weitere stehen") . ' im Lagebericht.' : '',
            [new Button($more > 0 ? 'Alle Punkte' : 'Lagebericht', 'lagebericht')]
        )];
    }

    /** @param list<Alert> $alerts */
    private static function items(array $alerts): Block
    {
        return Block::items(\array_map(static fn (Alert $a): array => [
            'title' => Inline::strong($a->title), 'text' => $a->text,
            'meta' => [Inline::badge(Alert::TONES[$a->tone], $a->tone), Inline::row('Seit', Inline::time($a->since, true))],
            'actions' => [Inline::button($a->button, $a->route)],
        ], $alerts), 'Gerade braucht nichts deine Aufmerksamkeit.');
    }

    private function show(Context $c): Page|Response
    {
        $alerts = $this->node->alerts();
        if ($c->isPost()) {
            $muted = $c->post('mitteilen') === '0';
            $alerts->mute($c->accountId(), $c->state, $muted);

            return $c->redirect('lagebericht', $muted ? 'Du bekommst keine Mitteilungen mehr zu neuen Punkten. Auf der Übersicht stehen sie weiterhin.' : 'Du bekommst wieder eine Mitteilung, wenn ein neuer Punkt dazukommt.');
        }
        $muted = $alerts->isMuted($c->accountId(), $c->state);

        return new Page('Lagebericht', [
            self::items(self::alerts($c)),
            Block::section('Mitteilungen', [Block::form('lagebericht', [
                Field::hidden('mitteilen', $muted ? '1' : '0'),
            ], $muted ? 'Mitteilungen einschalten' : 'Mitteilungen ausschalten', ['style' => ''])], $muted
                ? 'Die Mitteilungen zum Lagebericht sind ausgeschaltet.'
                : 'Kommt ein neuer Punkt dazu, bekommst du eine Mitteilung. Mehrere Punkte kommen zusammen, höchstens einmal am Tag.'),
        ], 'Hier steht, was liegen geblieben ist oder bald abläuft. Erledigtes verschwindet von selbst.');
    }
}
