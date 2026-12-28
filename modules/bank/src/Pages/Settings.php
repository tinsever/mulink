<?php

declare(strict_types=1);

namespace MuLink\Bank\Pages;

use MuLink\Bank\Account;
use MuLink\Bank\Keeper;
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

/** Wer die Konten führt, Grundeinrichtung und Grenzen, nur für die Spielleitung. */
final class Settings extends Page
{
    private const ROUTE = 'bank/einstellungen';

    public function register(Ui $ui): void
    {
        $this->route($ui, 'einstellungen', $this->show(...), 'banks');
    }

    private function show(Context $c): View|Response
    {
        $c->requireGameMaster();
        if ($c->isPost()) {
            return $this->save($c);
        }
        $keeper = $this->bank->keeper();
        $blocks = [];
        if ($keeper->isBuiltin($c->state) && !$this->isReady($c)) {
            $blocks[] = Block::notice('Konten brauchen noch Währung, Zentralbank und Staatskasse. Unten legst du alles in einem Schritt an.', 'warning');
        }
        $blocks[] = Block::section('Wer führt die Konten?', [Block::form(self::ROUTE, [
            Field::radio('ledger', 'Kontobuch', Keeper::MODES, $c->old('ledger', $keeper->mode($c->state), 'ledger')),
            Field::text('appUrl', 'Adresse der Bank-App', $c->old('appUrl', $keeper->address($c->state), 'ledger'), ['max' => 500, 'placeholder' => 'https://bank.beispiel.de', 'help' => 'Nur für eine eigene Bank-App. Dorthin führen die Verweise in µLink.']),
        ], 'Übernehmen', ['id' => 'ledger'])], 'Du kannst jederzeit wechseln. Vorhandene Konten und Buchungen bleiben erhalten, µLink überträgt sie aber nicht in eine App.');
        if (!$keeper->isApp($c->state)) {
            $blocks[] = $this->setup($c);
            $old = fn (string $name): string => (string)$c->old($name, \str_replace('.', ',', $this->bank->setting($c->state, $name)), 'values');
            $blocks[] = Block::section('Grenzen', [Block::form(self::ROUTE, [
                Field::text('clearingLimit', 'Verrechnungslimit je Partnerstaat', $old('clearingLimit'), ['inputmode' => 'decimal', 'max' => 30, 'help' => 'So viel dürfen alle Banken eines Partnerstaates zusammen einer deiner Banken je Währung schulden. Was darüber liegt, wird abgelehnt.']),
                Field::text('overdraftLimit', 'Überziehungen je Bank', $old('overdraftLimit'), ['inputmode' => 'decimal', 'max' => 30, 'help' => 'So viel darf jede Bank ihren Kunden zusammen als Minus erlauben, in der Hauptwährung. Für einzelne Banken kann die Zentralbank davon abweichen.']),
            ], 'Grenzen speichern', ['id' => 'values'])]);
        }

        return new View('Einstellungen der Bank', $blocks, '', [], ['bank/banken' => 'Banken']);
    }

    private function treasury(Context $c): ?Account
    {
        return $this->bank->ledger()->primary($c->state, $c->state->entityId());
    }

    private function isReady(Context $c): bool
    {
        return $this->bank->currencies()->main($c->state) !== '' && $this->bank->banks()->central($c->state) !== null && $this->treasury($c) !== null;
    }

    private function setup(Context $c): Block
    {
        $main = $this->bank->currencies()->main($c->state);
        $central = $this->bank->banks()->central($c->state);
        $treasury = $this->treasury($c);
        $missing = Inline::badge('Fehlt', 'warning');
        $facts = Block::facts([
            'Währung' => $main === '' ? $missing : Inline::link($this->bank->currencies()->find($c->state, $main)['name'] . ' (' . Money::parts($main)[0] . ')', 'bank/waehrung'), 'Zentralbank' => $central === null ? $missing : Inline::link($central->name, 'bank/banken/' . $central->id),
            'Staatskasse' => $treasury === null ? $missing : Inline::link($treasury->formatted(), 'bank/konten/' . $treasury->number),
        ]);
        if ($this->isReady($c)) {
            return Block::section('Grundeinrichtung', [$facts, ...$this->nextSteps($c)]);
        }

        return Block::section('Grundeinrichtung', [$facts, Block::form(self::ROUTE, [...$this->setupFields($c), self::numberField($c, 'treasury', 'Anfangsgeld der Staatskasse', '100000', ['help' => 'Weiteres Geld schafft später die Zentralbank.'], 'setup')], 'Alles anlegen', ['id' => 'setup'])], 'Konten brauchen eine Währung, eine Zentralbank und eine Staatskasse.');
    }

    /** Wer die Kassen führt und wie Geld zu den Spielern kommt. @return list<Block> */
    private function nextSteps(Context $c): array
    {
        $state = $c->state->entityId();
        $central = $this->bank->banks()->central($c->state);

        return [
            Block::facts([
                'Aus der Staatskasse überweisen' => $this->officials($state, 'payment.transfer.open'), 'Konten der Zentralbank' => $this->officials($central->id, 'bank.manage'), 'Währung und Geldmenge' => $this->officials($central->id, 'bank.central'),
            ]),
            Block::text("So kommt Geld zu den Spielern:\n\n1. Jede Figur eröffnet unter „Konten“ ein Girokonto.\n2. Das Geld kommt als Gehalt oder Zuschuss aus der Staatskasse.\n3. Wer aus der Staatskasse überweisen soll, braucht ein Amt beim Staat mit der Befugnis „Überweisung: Geld überweisen“.\n4. Wer bei der Zentralbank arbeitet, braucht dort ein Amt. Ohne Amt bearbeitet niemand Anträge."),
            Block::buttons([new Button('Amt für die Staatskasse', "behoerden/{$state}/aemter/neu", ['vorlage' => 'staatskasse']), new Button('Amt bei der Zentralbank', "behoerden/{$central->id}/aemter/neu", ['vorlage' => 'zentralbank'])]),
        ];
    }

    private function save(Context $c): Response
    {
        $keeper = $this->bank->keeper();
        switch ($c->form()) {
            case 'ledger':
                $keeper->change($c->state, $c->post('ledger'), $c->post('appUrl'));

                return $c->redirect(self::ROUTE, match ($keeper->mode($c->state)) {
                    Keeper::APP => 'Die Konten führt jetzt eure Bank-App.', Keeper::MANUAL => 'Die Konten sind ausgeschaltet.', default => 'Die Konten führt jetzt µLink.' . ($this->isReady($c) ? '' : ' Lege jetzt noch Währung und Konten an.'),
                });
            case 'setup':
                $this->bank->banks()->setUp($c->state, $this->who($c), self::setupInput($c));
                // Wer eine Bank einrichtet, will auch Konten. Sonst wäre alles angelegt und nichts davon zu sehen.
                if ($keeper->mode($c->state) === Keeper::MANUAL) {
                    $keeper->change($c->state, Keeper::BUILTIN);
                }

                return $c->redirect(self::ROUTE, 'Währung, Zentralbank und Staatskasse sind angelegt. Unten steht, wer jetzt ein Amt braucht.');
            case 'values':
                $set = [];
                foreach (['clearingLimit' => 'Verrechnungslimit', 'overdraftLimit' => 'Überziehungen je Bank'] as $name => $title) {
                    $set[$name] = self::decimal($c, $name, $title);
                    if (\str_starts_with($set[$name], '-')) {
                        throw new UserError('Das Limit darf nicht negativ sein.', $name);
                    }
                }
                $this->bank->save($c->state, $set);

                return $c->redirect(self::ROUTE, 'Die Grenzen sind gespeichert.');
        }
        throw UserError::notFound('Diese Aktion');
    }
}
