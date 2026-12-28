<?php

declare(strict_types=1);

namespace MuLink\WiSim\Pages;

use MuLink\Bank\Money;
use MuLink\Http\Response;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page as View;
use MuLink\Ui\Ui;
use MuLink\WiSim\Depth;

/** Simulationstiefe und Grundeinrichtung, nur für die Spielleitung. */
final class Settings extends Page
{
    private const ROUTE = 'wirtschaft/einstellungen';

    public function register(Ui $ui): void
    {
        $this->route($ui, 'einstellungen', $this->show(...), 'settings');
        $this->nav($ui, 'settings', 'Einstellungen', 'einstellungen', 'sliders', 110, ['under' => 'wisim-start', 'visible' => static fn (Context $c): bool => $c->isGameMaster()]);
    }

    private function show(Context $c): View|Response
    {
        $c->requireGameMaster();
        if ($c->isPost()) {
            return $this->save($c);
        }
        $depth = $this->wisim->depth();
        $areas = $depth->areas($c->state);
        $current = Depth::presetOf($areas);
        $blocks = [];
        if ($depth->has($c->state, 'accounts') && !$this->isReady($c)) {
            $blocks[] = Block::notice('Konten brauchen noch Währung, Zentralbank und Staatskasse. Unten legst du alles in einem Schritt an.', 'warning');
        }
        $presets = [];
        foreach (Depth::PRESETS as $key => [$title, $text]) {
            $presets[$key] = [$title, $text];
        }
        $blocks[] = Block::section('Wie viel soll das Programm übernehmen?', [
            Block::form(self::ROUTE, [Field::radio('preset', 'Simulationstiefe', $presets, $c->old('preset', $current ?? '', 'preset'))], 'Tiefe übernehmen', ['id' => 'preset']),
        ], 'Du kannst die Tiefe jederzeit ändern. Konten, Bestände und Vorgänge bleiben erhalten. Staaten mit verschiedener Tiefe handeln ganz normal miteinander.');
        $restored = $c->error !== null && $c->form() === 'areas';
        $blocks[] = Block::details($current === null ? 'Eigene Auswahl ist aktiv' : 'Bereiche einzeln schalten', [Block::form(self::ROUTE, \array_map(static fn (string $key, array $area): Field => Field::checkbox("area_{$key}", $area[0], $restored ? $c->old("area_{$key}", '', 'areas') === '1' : \in_array($key, $areas, true), ['help' => "{$area[1]} Ohne: {$area[2]}"]), \array_keys(Depth::AREAS), Depth::AREAS), 'Auswahl übernehmen', ['id' => 'areas'])], $current === null || $restored);
        $app = $this->bank->keeper()->isApp($c->state);
        $blocks[] = $app ? $this->keeperNotice($c) : $this->setup($c);
        $settings = $depth->settings($c->state);
        $old = static fn (string $name): string => (string)$c->old($name, \str_replace('.', ',', (string)$settings[$name]), 'values');
        $accounts = ['' => 'Hauptkonto des Staates'];
        foreach ($this->wisim->ledger()->accounts($c->state, ['holders' => [$c->state->entityId()], 'kinds' => ['current'], 'status' => 'active']) as $account) {
            $accounts[$account->number] = ($account->title ?: $account->kindTitle()) . ' ' . $account->formatted();
        }
        $blocks[] = Block::section('Weitere Einstellungen', [Block::form(self::ROUTE, [
            Field::make('number', 'population', 'Einwohner', $old('population'), ['min' => 0, 'max' => 2000000000, 'help' => 'Danach richtet sich der Bedarf der Haushalte.']),
            Field::make('number', 'invoiceDays', 'Zahlungsziel neuer Rechnungen in Tagen', $old('invoiceDays'), ['min' => 0, 'max' => 365]),
            Field::make('number', 'catchUpDays', 'Versäumte Tage nachholen, höchstens', $old('catchUpDays'), ['min' => 1, 'max' => 60, 'help' => 'Stand der Server still, holt die Automatik so viele Tage nach.']),
            ...(\count($accounts) > 1 ? [Field::select('treasuryAccount', 'Steuern gehen auf', $accounts, $old('treasuryAccount'))] : []),
            Field::radio('publishStatistics', 'Statistik veröffentlichen', ['never' => 'Nie', 'daily' => 'Täglich', 'weekly' => 'Wöchentlich'], $old('publishStatistics')),
        ], 'Einstellungen speichern', ['id' => 'values'])], '', [new Button('Steuersätze', 'wirtschaft/zoll/saetze'), new Button('Haushalte', 'wirtschaft/produktion/haushalte'), new Button('Grenzen der Banken', 'bank/einstellungen')]);

        return new View('Einstellungen der Wirtschaft', $blocks, 'Aktuell: ' . $depth->title($c->state) . '.');
    }

    private function isReady(Context $c): bool
    {
        return $this->wisim->currencies()->main($c->state) !== '' && $this->wisim->banks()->central($c->state) !== null && $this->wisim->customs()->treasury($c->state) !== null && $this->wisim->households()->account($c->state) !== null;
    }

    private function setup(Context $c): Block
    {
        $main = $this->wisim->currencies()->main($c->state);
        $central = $this->wisim->banks()->central($c->state);
        $treasury = $this->wisim->customs()->treasury($c->state);
        $households = $this->wisim->households()->account($c->state);
        $account = static fn (?\MuLink\Bank\Account $a): Inline => $a === null ? Inline::badge('Fehlt', 'warning') : Inline::link($a->formatted(), 'bank/konten/' . $a->number);
        $facts = Block::facts([
            'Währung' => $main === '' ? Inline::badge('Fehlt', 'warning') : Inline::link($this->wisim->currencies()->find($c->state, $main)['name'] . ' (' . Money::parts($main)[0] . ')', 'bank/waehrung'), 'Zentralbank' => $central === null ? Inline::badge('Fehlt', 'warning') : Inline::link($central->name, 'bank/banken/' . $central->id),
            'Staatskasse' => $account($treasury), 'Konto der Haushalte' => $account($households),
        ]);
        if ($this->isReady($c)) {
            return Block::section('Grundeinrichtung', [$facts, ...$this->nextSteps($c)]);
        }

        return Block::section('Grundeinrichtung', [$facts, Block::form(self::ROUTE, [
            ...$this->setupFields($c),
            self::numberField($c, 'treasury', 'Anfangsgeld der Staatskasse', '100000', [], 'setup'), self::numberField($c, 'households', 'Anfangsgeld der Haushalte', '100000', ['help' => 'Weiteres Geld schafft später die Zentralbank.'], 'setup'),
        ], 'Alles anlegen', ['id' => 'setup'])], 'Konten brauchen eine Währung, eine Zentralbank und zwei Konten: eines für den Staat und eines für alle Haushalte zusammen. Soll gleich eine ganze Wirtschaft mit Betrieben entstehen, nimm stattdessen „Land und Branchen“.');
    }

    /** Wer die Kassen führt und wie Geld zu den Spielern kommt. @return list<Block> */
    private function nextSteps(Context $c): array
    {
        $state = $c->state->entityId();
        $central = $this->wisim->banks()->central($c->state);

        return [
            Block::facts([
                'Aus der Staatskasse überweisen' => $this->officials($state, 'payment.transfer.open'), 'Konten und Kredite der Zentralbank' => $this->officials($central->id, 'bank.manage'), 'Währung und Geldmenge' => $this->officials($central->id, 'bank.central'),
            ]),
            Block::text("So kommt Geld zu den Spielern:\n\n1. Jede Figur und jede Firma eröffnet unter „Konten“ ein Girokonto.\n2. Das Geld kommt als Gehalt oder Zuschuss aus der Staatskasse, als Kredit einer Bank oder aus Verkäufen am Markt.\n3. Wer aus der Staatskasse überweisen soll, braucht ein Amt beim Staat mit der Befugnis „Überweisung: Geld überweisen“.\n4. Wer bei der Zentralbank arbeitet, braucht dort ein Amt. Ohne Amt bearbeitet niemand Anträge."),
            Block::buttons([new Button('Amt für die Staatskasse', "behoerden/{$state}/aemter/neu", ['vorlage' => 'staatskasse']), new Button('Amt bei der Zentralbank', "behoerden/{$central->id}/aemter/neu", ['vorlage' => 'zentralbank'])]),
        ];
    }

    private function save(Context $c): Response
    {
        $depth = $this->wisim->depth();
        if ($c->form() === 'setup') {
            $this->wisim->setUp($c->state, $this->who($c), self::setupInput($c) + ['households' => self::decimal($c, 'households', 'Haushalte', false) ?: '0']);

            // Wer eine Bank einrichtet, will auch Konten. Sonst wäre alles angelegt und nichts davon zu sehen.
            if (!$depth->has($c->state, 'accounts')) {
                $depth->change($c->state, \array_values(\array_unique(['accounts', ...$depth->areas($c->state)])));
            }

            return $c->redirect(self::ROUTE, 'Währung, Zentralbank und Konten sind angelegt. Unten steht, wer jetzt ein Amt braucht.');
        }
        if ($c->form() === 'values') {
            $publish = $c->post('publishStatistics');
            $depth->save($c->state, [
                'population' => \max(0, \min(2000000000, (int)$c->post('population'))), 'invoiceDays' => \max(0, \min(365, (int)$c->post('invoiceDays'))), 'catchUpDays' => \max(1, \min(60, (int)$c->post('catchUpDays'))),
                'publishStatistics' => \in_array($publish, ['never', 'daily', 'weekly'], true) ? $publish : 'weekly', 'treasuryAccount' => $c->post('treasuryAccount', (string)$depth->setting($c->state, 'treasuryAccount')),
            ]);

            return $c->redirect(self::ROUTE, 'Die Einstellungen sind gespeichert.');
        }
        if ($c->form() === 'preset') {
            $areas = Depth::PRESETS[$c->post('preset')][2] ?? throw new UserError('Bitte wähle eine Tiefe.', 'preset');
        } else {
            $areas = \array_values(\array_filter(\array_keys(Depth::AREAS), static fn (string $key): bool => $c->post("area_{$key}") === '1'));
        }
        $before = $depth->areas($c->state);
        $depth->change($c->state, $areas);
        $hints = [];
        if (\in_array('accounts', $areas, true) && !$this->isReady($c)) {
            $hints[] = 'Lege jetzt noch Währung und Konten an.';
        }
        if (\in_array('stock', $areas, true) && !\in_array('stock', $before, true) && $this->wisim->stock()->movements($c->state, [], 1) !== []) {
            $hints[] = 'Während der Pause hat niemand die Bestände geführt. Eine Inventur unter „Lager“ bringt sie auf den heutigen Stand.';
        }

        return $c->redirect(self::ROUTE, 'Die Simulationstiefe ist jetzt: ' . $depth->title($c->state) . '. ' . \implode(' ', $hints));
    }
}
