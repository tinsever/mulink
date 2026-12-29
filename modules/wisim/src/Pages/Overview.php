<?php

declare(strict_types=1);

namespace MuLink\WiSim\Pages;

use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Inline;
use MuLink\Ui\Page as View;
use MuLink\Ui\Screens\CaseScreen;
use MuLink\Ui\Ui;
use MuLink\WiSim\Depth;
use MuLink\WiSim\Statistics as Stats;

/** Einstieg in die Wirtschaft: was ansteht, eigene Konten, Lage des Staates. */
final class Overview extends Page
{
    public function register(Ui $ui): void
    {
        $this->route($ui, '', $this->show(...), 'start');
        $this->nav($ui, 'start', 'Überblick', '', 'chart-line', 10, ['small' => 'Wirtschaft']);
        // Die allgemeine Akte verweist auf die Seite, die alles im Zusammenhang zeigt.
        $ui->extend('case:trade.order', fn (Context $c, CaseFile $case): array => $this->wisim->isEnabled($c->state) ? [Block::notice('Mengen, Rechnungen und Zahlungen zu dieser Bestellung stehen auf einer eigenen Seite zusammen.', 'info', new Button('Bestellung öffnen', 'wirtschaft/bestellungen/' . $case->id, [], '', true))] : []);
        $ui->extend('case:trade.invoice', fn (Context $c, CaseFile $case): array => $this->wisim->isEnabled($c->state) ? [Block::notice('Bezahlen und prüfen kannst du auf der Rechnungsseite.', 'info', new Button('Rechnung öffnen', 'wirtschaft/rechnungen/' . $case->id, [], '', true))] : []);
    }

    /** Seite, auf der ein Vorgang der Wirtschaft am besten zu bearbeiten ist. */
    public static function routeOf(CaseFile $case): string
    {
        return match ($case->type()) {
            'trade.order' => 'wirtschaft/bestellungen/',
            'trade.invoice' => 'wirtschaft/rechnungen/',
            'bank.loan' => 'wirtschaft/kredite/',
            default => 'vorgaenge/',
        } . $case->id;
    }

    /** @return list<CaseFile> */
    private function todo(Context $c): array
    {
        return \array_values(\array_filter(CaseScreen::todo($c), static fn (CaseFile $case): bool => $case->definition->category() === 'economy'));
    }

    private function show(Context $c): View
    {
        $state = $c->state;
        $depth = $this->wisim->depth();
        $main = $this->wisim->currencies()->main($state);
        $blocks = [];
        // Wer bewusst von Hand arbeitet und schon Firmen hat, braucht den Hinweis nicht mehr.
        if ($c->isGameMaster() && $main === '' && ($depth->has($state, 'accounts') || $this->wisim->companies()->all($state) === [])) {
            $blocks[] = Block::section('Womit fängst du an?', [
                Block::text("- **Ein ganzes Land:** Du nennst die Einwohnerzahl. Das Programm legt Währung, Bank, Branchen und Arbeitsplätze an. Danach läuft die Wirtschaft von selbst, und Spieler gründen eigene Firmen dazu.\n- **Nur Währung und Bank:** Das Programm führt Konten. Alle Firmen gründen die Spieler.\n- **Von Hand:** Du musst nichts einrichten. Bestellungen und Rechnungen sind Vorgänge, niemand rechnet nach."),
                Block::buttons([new Button('Land aufbauen', 'wirtschaft/land', [], '', true), new Button('Währung und Bank einrichten', 'wirtschaft/einstellungen')]),
            ], 'Es gibt drei Wege. Du kannst später jederzeit wechseln.');
        }
        $todo = $this->todo($c);
        if ($c->figure() !== null) {
            $blocks[] = Block::section('Zu erledigen', [Block::items(\array_map(fn (CaseFile $case): array => [
                'title' => $case->title, 'text' => $this->hint($c, $case), 'meta' => [self::status($case), Inline::time($case->updatedAt)], 'route' => self::routeOf($case),
            ], \array_slice($todo, 0, 10)), 'Gerade wartet nichts auf dich.')]);
            $accounts = $this->ownAccounts($c);
            if ($accounts !== []) {
                $blocks[] = Block::section('Meine Konten', [$this->accountTable($c, $accounts)], '', [new Button('Überweisen', 'bank/ueberweisung')]);
            }
        }
        $series = $this->wisim->statistics()->series($state, 30);
        if ($series !== []) {
            $week = Stats::summary(\array_slice($series, -7));
            $before = Stats::summary(\array_slice($series, -14, -7));
            $code = $main === '' ? '' : Money::parts($main)[0];
            $tiles = [];
            foreach (['turnover', 'valueAdded', 'exports', 'imports', 'moneySupply', 'priceIndex'] as $name) {
                [$title, , $isMoney] = Stats::VALUES[$name];
                if ($week[$name] !== '' && ($main !== '' || !$isMoney)) {
                    $tiles[] = ['label' => $title, 'value' => CaseForm::compact(Num::float($week[$name]), $isMoney ? 0 : 1) . ($isMoney ? ' ' . $code : ''), 'note' => self::change($before[$name], $week[$name]), 'route' => 'wirtschaft/statistik'];
                }
            }
            $blocks[] = Block::section('Die letzten sieben Tage', [
                Block::tiles($tiles),
                Block::chart(\array_map(static fn (array $r): array => ['x' => Stats::german($r['day']), 'y' => Num::float($r['turnover']), 'y2' => Num::float($r['valueAdded'])], $series), ['type' => 'line', 'title' => 'Umsatz und Wertschöpfung', 'unit' => $code, 'label' => 'Umsatz', 'label2' => 'Wertschöpfung']),
            ]);
        }
        $offers = \array_slice($this->wisim->market()->listing($state), 0, 200);
        \usort($offers, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);
        $blocks[] = Block::section('Neu am Markt', [Block::table(['name' => 'Ware', 'seller' => 'Verkäufer', 'price:num' => 'Preis'], \array_map(fn (array $o): array => [
            '_route' => 'wirtschaft/markt/' . $o['key'], 'name' => $o['name'], 'seller' => $o['sellerName'] . ($o['own'] ? '' : ', ' . $c->stateName($o['state'])), 'price' => $this->sum($c, $o['unitPrice']) . ' je ' . $o['unit'],
        ], \array_slice($offers, 0, 5)), 'Noch gibt es keine Angebote.')], '', [new Button('Zum Markt', 'wirtschaft/markt')]);

        return new View('Wirtschaft', $blocks, self::depthNote($depth, $state));
    }

    /** Ein Satz dazu, was das Programm übernimmt. Einzelheiten stehen in den Einstellungen. */
    private static function depthNote(Depth $depth, State $state): string
    {
        $areas = $depth->areas($state);

        return $areas === [] ? 'In diesem Staat läuft die Wirtschaft von Hand.' : 'Das Programm übernimmt: ' . \implode(', ', \array_map(static fn (string $area): string => Depth::AREAS[$area][0], $areas)) . '.';
    }

    private function hint(Context $c, CaseFile $case): string
    {
        $titles = \array_map(static fn (string $name): string => (string)$case->definition->action($name)['title'], \array_keys($this->actions($c, $case)));

        return $titles === [] ? '' : 'Möglich: ' . \implode(', ', \array_slice($titles, 0, 3));
    }

    private static function change(string $before, string $now): string
    {
        if ($before === '' || $now === '' || !Num::of($before)->isPositive()) {
            return '';
        }
        $percent = Num::round(Num::div(Num::of($now)->minus(Num::of($before))->multipliedBy(100), $before), 1);

        return ($percent->isPositive() ? '+' : '') . CaseForm::number(Num::plain($percent)) . ' % zur Vorwoche';
    }
}
