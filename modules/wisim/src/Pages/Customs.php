<?php

declare(strict_types=1);

namespace MuLink\WiSim\Pages;

use MuLink\Events\Issuer;
use MuLink\Http\Response;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page as View;
use MuLink\Ui\Ui;
use MuLink\WiSim\Customs as Rules;

/** Abgaben, Steuersätze und Sanktionen. */
final class Customs extends Page
{
    public function register(Ui $ui): void
    {
        $this->route($ui, 'zoll', $this->levies(...), 'customs');
        $this->route($ui, 'zoll/saetze', $this->rates(...), 'customs');
        $this->route($ui, 'zoll/sanktionen', $this->sanctions(...), 'customs');
        $this->nav($ui, 'customs', 'Steuern und Zoll', 'zoll', 'stamp', 90, ['smallUnder' => 'wisim-start', 'visible' => $this->whenUsed(['taxes'], fn (Context $c): bool => $this->canState($c, 'wisim.customs'))]);
    }

    private function tabs(string $active): Block
    {
        return Block::tabs([
            ['title' => 'Abgaben', 'route' => 'wirtschaft/zoll', 'active' => $active === 'levies'], ['title' => 'Sätze', 'route' => 'wirtschaft/zoll/saetze', 'active' => $active === 'rates'], ['title' => 'Sanktionen', 'route' => 'wirtschaft/zoll/sanktionen', 'active' => $active === 'sanctions'],
        ]);
    }

    private function levies(Context $c): View|Response
    {
        $office = $this->canState($c, 'wisim.customs');
        $mine = \array_keys($c->principalOptions('bank.view'));
        $customs = $this->wisim->customs();
        if ($c->isPost()) {
            $levy = $customs->levy($c->state, $c->post('levy'));
            if ($c->form() === 'pay') {
                if (!$office) {
                    $this->demand($c, $levy['payer_id'], 'payment.transfer.open');
                }
                $customs->collect($c->state, $levy['id'], $this->label($c));

                return $c->redirect('wirtschaft/zoll', 'Die Abgabe ist bezahlt.');
            }
            $this->demand($c, $c->state->entityId(), 'wisim.customs', 'Das darf nur der Zoll oder die Finanzverwaltung des Staates.');
            $status = $c->form() === 'waive' ? 'waived' : 'paid';
            $customs->close($c->state, $levy['id'], $status);

            return $c->redirect('wirtschaft/zoll', $status === 'paid' ? 'Die Abgabe ist als bezahlt vermerkt.' : 'Die Abgabe ist erlassen.');
        }
        $status = $c->query('stand', 'open');
        $filter = ['status' => isset(Rules::STATUS[$status]) ? $status : '', 'kind' => isset(Rules::KINDS[$c->query('art')]) ? $c->query('art') : ''] + ($office ? [] : ['payers' => $mine]);
        $page = self::pageNumber($c);
        $rows = $customs->levies($c->state, $filter, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        $accounts = $this->wisim->depth()->has($c->state, 'accounts');
        $blocks = [
            $this->tabs('levies'), $this->areaNotice($c, 'taxes'),
            Block::form('wirtschaft/zoll', [
                Field::select('stand', 'Stand', \array_map(static fn (array $s): string => $s[0], Rules::STATUS) + ['alle' => 'Alle'], $status), Field::select('art', 'Art', ['' => 'Alle'] + Rules::KINDS, $c->query('art')),
            ], 'Anzeigen', ['method' => 'get', 'compact' => true, 'style' => '']),
            Block::table(['kind' => 'Abgabe', 'payer' => 'Wer zahlt', 'base:num' => 'Grundlage', 'amount:num' => 'Betrag', 'status:clear' => 'Stand', 'action' => ''], \array_map(function (array $l) use ($c, $office, $accounts): array {
                $post = static fn (string $form, string $text, string $style = '', ?string $confirm = null): Inline => Inline::post($text, 'wirtschaft/zoll', ['_form' => $form, 'levy' => $l['id']], $style, $confirm);
                $note = $l['case_id'] === null ? $l['note'] : Inline::link($l['note'] ?: 'Vorgang öffnen', 'vorgaenge/' . $l['case_id']);
                $actions = $l['status'] !== 'open' ? [] : [...($accounts ? [$post('pay', 'Vom Konto bezahlen')] : []), ...($office ? [$post('paid', 'Bezahlt'), $post('waive', 'Erlassen', 'danger', 'Diese Abgabe erlassen?')] : [])];

                return [
                    'kind' => Inline::stack(Rules::KINDS[$l['kind']] . ', ' . self::quantity($l['rate']) . ' %', $note), 'payer' => Inline::stack($this->name($l['payer_id']), Inline::time((int)$l['at'], true)), 'base' => $this->money($c, $l['asset'], $l['base']),
                    'amount' => $this->money($c, $l['asset'], $l['amount']), 'status' => Inline::badge(...Rules::STATUS[$l['status']]), 'action' => $actions === [] ? '' : Inline::row(...$actions),
                ];
            }, $rows), $status === 'open' ? 'Keine offenen Abgaben.' : 'Keine Abgaben gefunden.'),
            ...self::pages($page, $customs->countLevies($c->state, $filter), 'wirtschaft/zoll', ['stand' => $status, 'art' => $c->query('art')]),
        ];

        return new View('Steuern und Zoll', \array_values(\array_filter($blocks)), $office ? '' : 'Du siehst Abgaben, die dich oder deine Unternehmen betreffen.');
    }

    private function rates(Context $c): View|Response
    {
        $customs = $this->wisim->customs();
        $office = $this->canState($c, 'wisim.customs');
        $route = 'wirtschaft/zoll/saetze';
        if ($c->isPost()) {
            $this->demand($c, $c->state->entityId(), 'wisim.customs', 'Steuersätze legt nur die Finanzverwaltung des Staates fest.');
            if ($c->form() === 'remove') {
                $customs->removeRule($c->state, $c->post('rule'));

                return $c->redirect($route, 'Der Satz gilt nicht mehr.');
            }
            if ($c->form() === 'options') {
                $this->wisim->depth()->save($c->state, ['importTax' => $c->post('importTax') === '1', 'exportTax' => $c->post('exportTax') === '1']);

                return $c->redirect($route, 'Die Regeln sind gespeichert.');
            }
            $customs->setRule($c->state, $c->post('kind'), $c->post('category'), $c->post('partner'), self::decimal($c, 'rate', 'Satz'), $c->post('treaty'), $c->post('note'));

            return $c->redirect($route, 'Der Satz gilt ab sofort.');
        }
        $blocks = [$this->tabs('rates'), $this->areaNotice($c, 'taxes')];
        $blocks[] = Block::table(['kind' => 'Abgabe', 'category:clear' => 'Warengruppe', 'partner' => 'Staat', 'rate:num' => 'Satz', 'note' => 'Grundlage', 'action' => ''], \array_map(fn (array $r): array => [
            'kind' => Rules::RATES[$r['kind']], 'category' => $r['category'] === '*' ? 'Alle' : $this->wisim->goods()->categoryTitle($c->state, $r['category']), 'partner' => $r['partner_id'] === '' ? 'Alle' : $c->stateName($r['partner_id']), 'rate' => self::quantity($r['rate']) . ' %',
            'note' => $r['treaty_id'] === null ? $r['note'] : Inline::stack(Inline::link('Vertrag', 'vorgaenge/' . $r['treaty_id']), $customs->applies($c->state, $r) ? $r['note'] : 'nicht in Kraft, der Satz ruht'), 'action' => $office ? Inline::post('Löschen', $route, ['_form' => 'remove', 'rule' => $r['id']], 'danger', 'Diesen Satz löschen?') : '',
        ], $customs->rules($c->state)), 'Noch keine Sätze. Solange fallen keine Steuern und Zölle an.');
        if ($office) {
            $blocks[] = Block::section('Satz festlegen', [Block::form($route, [
                Field::radio('kind', 'Abgabe', ['vat' => ['Umsatzsteuer', 'Auf Verkäufe im eigenen Staat und an die Haushalte.'], 'import' => ['Einfuhrzoll', 'Auf Waren, die aus einem anderen Staat eingehen.'], 'export' => ['Ausfuhrzoll', 'Auf Waren, die in einen anderen Staat gehen.']], $c->old('kind', 'vat', 'rate')),
                Field::select('category', 'Warengruppe', ['' => 'Alle Warengruppen'] + $this->wisim->goods()->categories($c->state), $c->old('category', '', 'rate')), Field::select('partner', 'Partnerstaat, nur bei Zöllen', ['' => 'Alle Staaten'] + $c->partnerOptions(), $c->old('partner', '', 'rate')),
                self::numberField($c, 'rate', 'Satz in Prozent', '', ['required' => true, 'help' => 'Mit 0 befreist du eine Warengruppe oder einen Staat.'], 'rate'),
                Field::select('treaty', 'Grundlage in einem Vertrag', ['' => 'Kein Vertrag'] + $customs->treaties($c->state), $c->old('treaty', '', 'rate'), ['help' => 'Der Satz ruht, sobald der Vertrag nicht mehr in Kraft ist.']), Field::text('note', 'Hinweis', $c->old('note', '', 'rate'), ['max' => 250]),
            ], 'Satz speichern', ['id' => 'rate'])], 'Es gilt immer der genaueste Satz: zuerst Staat und Warengruppe, dann der Staat, dann die Warengruppe, dann der allgemeine Satz.');
            $settings = $this->wisim->depth()->settings($c->state);
            $blocks[] = Block::details('Umsatzsteuer an der Grenze', [Block::form($route, [
                Field::checkbox('importTax', 'Umsatzsteuer auch auf eingeführte Waren erheben', (bool)$settings['importTax'], ['help' => 'So zahlen Käufer für fremde und heimische Waren gleich viel Steuer.']),
                Field::checkbox('exportTax', 'Umsatzsteuer auch auf Verkäufe ins Ausland erheben', (bool)$settings['exportTax'], ['help' => 'Üblich ist, Ausfuhren zu befreien.']),
            ], 'Speichern', ['id' => 'options'])]);
        }

        return new View('Steuersätze', \array_values(\array_filter($blocks)), '', [], ['wirtschaft/zoll' => 'Steuern und Zoll']);
    }

    private function sanctions(Context $c): View|Response
    {
        $customs = $this->wisim->customs();
        $office = $this->canState($c, 'wisim.customs');
        $route = 'wirtschaft/zoll/sanktionen';
        if ($c->isPost()) {
            $this->demand($c, $c->state->entityId(), 'wisim.customs', 'Sanktionen verhängt nur ein Amt beim Staat.');
            if ($c->form() === 'end') {
                $customs->endSanction($c->state, $this->who($c), $c->post('sanction'));

                return $c->redirect($route, 'Die Sanktion ist aufgehoben.');
            }
            $kind = $c->post('kind');
            $target = ['kind' => $kind, 'category' => $c->post('category'), 'reason' => $c->post('reason'), 'until' => $c->post('until') === '' ? null : $this->wisim->depth()->dayStart(\MuLink\WiSim\Depth::addDays(self::date($c->post('until')), 1))];
            if ($kind === 'state') {
                $target['id'] = $c->post('state');
            } elseif ($kind === 'entity') {
                $entity = CaseForm::resolve($c, $c->post('entity'), 'entity');
                $target += ['id' => $entity->id, 'name' => $entity->name];
            } elseif ($kind !== 'category') {
                throw new UserError('Bitte wähle, gegen wen sich die Sanktion richtet.', 'kind');
            }
            $customs->sanction($c->state, $this->who($c), $target);

            return $c->redirect($route, 'Die Sanktion gilt ab sofort und ist veröffentlicht.');
        }
        $all = $customs->sanctions($c->state, false);
        $blocks = [$this->tabs('sanctions')];
        $blocks[] = Block::section('Eigene Sanktionen', [Block::table(['target' => 'Gegen', 'reason:clear' => 'Begründung', 'since' => 'Seit', 'until' => 'Bis', 'action' => ''], \array_map(fn (array $s): array => [
            'target' => $customs->describe($c->state, $s), 'reason' => $s['reason'], 'since' => Inline::time((int)$s['since'], true),
            'until' => $s['ended_at'] !== null ? Inline::badge('Aufgehoben') : ($s['until'] === null ? 'auf Weiteres' : Inline::time((int)$s['until'] - 1, true)), 'action' => $office && $customs->isActive($s) ? Inline::post('Aufheben', $route, ['_form' => 'end', 'sanction' => $s['id']], '', 'Diese Sanktion aufheben?') : '',
        ], $all), 'Keine Sanktionen.')], 'Eine Sanktion sperrt neue Bestellungen und Zahlungen. Laufende Bestellungen dürfen zu Ende gehen.');
        $foreign = [];
        foreach ($this->node->events()->each($c->state, ['topic' => 'trade.sanction', 'own' => false], 100, 0, 1048576) as $event) {
            $data = $event['data'];
            if ($event['origin'] === $c->state->id || !Issuer::isValid($event) || ($data['status'] ?? '') !== 'active' || (\is_string($data['until'] ?? null) && \strtotime($data['until']) <= $this->node->clock->now())) {
                continue;
            }
            $target = \is_string($data['target']['name'] ?? null) ? $data['target']['name'] : '';
            $category = \is_string($data['category'] ?? null) ? $this->wisim->goods()->categoryTitle($c->state, $data['category']) : '';
            $foreign[] = ['state' => $c->stateName($event['origin']), 'target' => \implode(', nur ', \array_filter([$target, $category])), 'reason' => \is_string($data['reason'] ?? null) ? $data['reason'] : '', 'until' => \is_string($data['until'] ?? null) ? Inline::time((int)\strtotime($data['until']) - 1, true) : 'auf Weiteres'];
        }
        $blocks[] = Block::section('Sanktionen anderer Staaten', [Block::table(['state' => 'Staat', 'target' => 'Gegen', 'reason:clear' => 'Begründung', 'until' => 'Bis'], $foreign, 'Kein Partnerstaat meldet Sanktionen.')]);
        if ($office) {
            $blocks[] = Block::section('Sanktion verhängen', [Block::form($route, [
                Field::radio('kind', 'Gegen wen?', ['state' => 'Einen Staat', 'entity' => 'Ein Unternehmen oder eine Person', 'category' => 'Eine Warengruppe, gleich von wem'], $c->old('kind', 'state')), Field::select('state', 'Staat', ['' => 'Bitte wähle'] + $c->partnerOptions(), $c->old('state')),
                Field::entity('entity', 'Unternehmen oder Person', $c->old('entity')), Field::select('category', 'Nur für diese Warengruppe', ['' => 'Alle Warengruppen'] + $this->wisim->goods()->categories($c->state), $c->old('category'), ['help' => 'Zahlungen sind nur gesperrt, wenn alle Warengruppen betroffen sind.']),
                Field::textarea('reason', 'Begründung', $c->old('reason'), ['required' => true, 'max' => 3000, 'rows' => 3]), Field::make('date', 'until', 'Letzter Tag', $c->old('until'), ['help' => 'Leer: Die Sanktion gilt, bis du sie aufhebst.']),
            ], 'Sanktion verhängen', ['id' => 'sanction', 'style' => 'danger', 'confirm' => 'Die Sanktion wird sofort allen verbundenen Staaten gemeldet. Fortfahren?'])], 'Begründung und Dauer sind öffentlich.');
        }

        return new View('Sanktionen', $blocks, '', [], ['wirtschaft/zoll' => 'Steuern und Zoll']);
    }

    private static function date(string $day): string
    {
        return \preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) === 1 && \checkdate((int)\substr($day, 5, 2), (int)\substr($day, 8, 2), (int)\substr($day, 0, 4)) ? $day : throw new UserError('Dieses Datum gibt es nicht.', 'until');
    }
}
