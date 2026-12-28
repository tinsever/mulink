<?php

declare(strict_types=1);

namespace MuLink\Boerse\Pages;

use MuLink\Boerse\Abroad;
use MuLink\Cases\CaseFile;
use MuLink\Identity\Entity;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Inline;
use MuLink\Ui\Page as View;
use MuLink\Ui\Ui;

/** Kurse der Partnerstaaten und eigene Aufträge dort. */
final class Partners extends Page
{
    public function register(Ui $ui): void
    {
        $this->route($ui, 'boerse/ausland', $this->show(...));
    }

    private function show(Context $c): View
    {
        $blocks = [$this->tabs($c, 'boerse/ausland')];
        $figure = $c->figure() !== null;
        foreach ($this->boerse->abroad()->markets($c->state) as $stateId => $market) {
            $rows = [];
            $own = $figure ? $this->accounts($c, $stateId) : [];
            $currency = $market['currency'] ?? null;
            if ($currency !== null) {
                $own['limit'] = $currency['code'] . '@' . $currency['issuer'];
            }
            foreach (\array_slice($market['securities'], 0, 200) as $s) {
                $price = $s['price'];
                $given = ['an' => $market['exchange']['id'], 'symbol' => $s['symbol']] + $own;
                $rows[] = [
                    '_route' => $figure ? 'vorgaenge/neu/' . Abroad::TYPE . '?' . \http_build_query($given, '', '&', \PHP_QUERY_RFC3986) : null, 'name' => Inline::stack($s['name'], $s['symbol']),
                    'price' => $price === null ? '' : CaseForm::number($price['amount'], 2) . ' ' . $price['currency'], 'change' => $s['change'] === null ? '' : self::change($s['change']),
                ];
            }
            $blocks[] = Block::section($c->stateName($stateId), [Block::table(['name' => 'Wertpapier', 'price:num' => 'Kurs', 'change:num' => 'Veränderung'], $rows)], (string)($market['exchange']['name'] ?? '') . ', Stand ' . $c->date($market['at']) . '.', $figure ? $this->openings($c, $stateId, $own) : []);
        }
        if (\count($blocks) === 1) {
            $blocks[] = Block::notice('Noch hat kein Partner Börsenkurse veröffentlicht.');
        }
        if ($figure) {
            $ids = \array_map(static fn (Entity $e): string => $e->id, $c->principals());
            $cases = \array_filter($this->node->cases()->list($c->state, ['type' => Abroad::TYPE, 'entities' => $ids], 50), static fn (CaseFile $case): bool => \in_array($case->partyId('client'), $ids, true));
            $blocks[] = Block::section('Eigene Aufträge im Ausland', [Block::table(['title' => 'Auftrag', 'filled:num' => 'Ausgeführt', 'status:clear' => 'Stand'], \array_values(\array_map(static fn (CaseFile $case): array => [
                '_route' => 'vorgaenge/' . $case->id, 'title' => Inline::stack(($case->value('side') === 'sell' ? 'Verkauf ' : 'Kauf ') . self::count((int)$case->value('quantity')) . ' ' . $case->value('symbol'), $case->party('exchange')['name']),
                'filled' => self::count((int)$case->value('filled', 0)), 'status' => Inline::badge($case->statusTitle(), $case->tone()),
            ], $cases)), 'Noch keine Aufträge.')], 'Du brauchst im Staat der Börse ein Girokonto und ein Depot. Beides beantragst du mit den Knöpfen über den Kursen.');
        }

        return new View('Börsen im Ausland', $blocks, 'Hier stehen die Schlusskurse, die deine Partner nach jedem Handelstag veröffentlichen.', [], ['boerse' => 'Börse']);
    }

    /** Anträge für das, was im Staat der Börse noch fehlt. Die Bank steht schon im Formular, wenn sie bekannt ist. @param array<string, string> $own @return list<Button> */
    private function openings(Context $c, string $stateId, array $own): array
    {
        $bank = $this->boerse->wisim()->banks()->inState($c->state, $stateId, [$c->figure()->id]);
        $buttons = [];
        foreach (['account' => ['current', 'Girokonto dort eröffnen'], 'depot' => ['depot', 'Depot dort eröffnen']] as $key => [$kind, $title]) {
            if (!isset($own[$key])) {
                $buttons[] = new Button($title, 'vorgaenge/neu/bank.account', ($bank === null ? [] : ['an' => $bank['id']]) + ['accountKind' => $kind]);
            }
        }

        return $buttons;
    }

    /** Eigenes Girokonto und Depot in einem anderen Staat, damit niemand Nummern abtippen muss. @return array<string, string> */
    private function accounts(Context $c, string $stateId): array
    {
        $given = [];
        foreach ($this->boerse->wisim()->banks()->abroad($c->state, [$c->figure()->id]) as $case) {
            if ($case->party('bank')['state'] === $stateId) {
                $given[$case->value('accountKind') === 'depot' ? 'depot' : 'account'] ??= (string)$case->value('accountNumber');
            }
        }

        return $given;
    }
}
