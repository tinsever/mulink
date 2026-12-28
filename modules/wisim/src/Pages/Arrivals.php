<?php

declare(strict_types=1);

namespace MuLink\WiSim\Pages;

use MuLink\Bank\Ledger;
use MuLink\Http\Response;
use MuLink\Identity\Entity;
use MuLink\Ui\Block;
use MuLink\Ui\Context;
use MuLink\Ui\Inline;
use MuLink\Ui\Ui;

/** Gemeldete Zahlungen aus anderen Staaten, die eine Bank freigeben muss. Sie stehen auf der Seite der Bank. */
final class Arrivals extends Page
{
    public function register(Ui $ui): void
    {
        $this->route($ui, 'eingaenge/{id}', $this->decide(...), 'accounts');
        $ui->extend('bank:incoming', $this->ofBank(...));
    }

    /** @param array<string, mixed> $bank @return list<Block> */
    private function ofBank(Context $c, array $bank): array
    {
        $arrivals = $this->wisim->isEnabled($c->state) ? $this->wisim->arrivals()->open($c->state, $bank['entity_id']) : [];
        if ($arrivals === []) {
            return [];
        }
        $route = 'wirtschaft/eingaenge/' . $bank['entity_id'];

        return [Block::section('Zahlungseingänge zur Freigabe', [Block::table(['from' => 'Von', 'account' => 'Für das Konto', 'amount:num' => 'Betrag', 'reason:clear' => 'Warum er wartet', 'action' => ''], \array_map(function (array $a) use ($c, $route): array {
            $state = $c->stateName(Entity::stateOf($a['partner_id']));

            return [
                'from' => Inline::stack($a['case_id'] === null ? $state : Inline::link($state, 'vorgaenge/' . $a['case_id']), (string)($a['info']['text'] ?? '')), 'account' => Ledger::format($a['account']),
                'amount' => $this->money($c, $a['asset'], $a['amount']), 'reason' => $a['reason'], 'action' => Inline::row(
                    Inline::post('Gutschreiben', $route, ['_form' => 'arrival', 'key' => $a['posting_key'], 'accept' => '1'], 'primary', 'Der andere Staat schuldet deiner Bank dann diesen Betrag, auch über das Limit hinaus. Fortfahren?'),
                    Inline::post('Zurückweisen', $route, ['_form' => 'arrival', 'key' => $a['posting_key'], 'accept' => '0'], '', 'Der Kunde bekommt dieses Geld dann nicht. Fortfahren?')
                ),
            ];
        }, $arrivals))], 'Ein anderer Staat meldet diese Zahlungen. Schreib nur gut, was du ihm als Schuld zutraust.')];
    }

    private function decide(Context $c): Response
    {
        $id = $c->param('id');
        if ($c->isPost()) {
            $this->demand($c, $id, 'bank.manage', 'Das darf nur, wer bei dieser Bank ein passendes Amt hat.');
            $this->wisim->arrivals()->decide($c->state, $this->who($c), $id, $c->post('key'), $c->post('accept') === '1', $this->isCentral($c, $id));

            return $c->redirect('bank/banken/' . $id, $c->post('accept') === '1' ? 'Der Betrag ist gutgeschrieben.' : 'Der Eingang ist zurückgewiesen.');
        }

        return $c->redirect('bank/banken/' . $id, $c->error?->getMessage() ?? '', [], 'danger');
    }
}
