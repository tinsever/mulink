<?php

declare(strict_types=1);

namespace MuLink\WiSim\Pages;

use MuLink\Bank\Account;
use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Http\Response;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page as View;
use MuLink\Ui\Ui;

/** Unternehmen: Gründung, Eigentümer, Regeln der Automatik. */
final class Companies extends Page
{
    public function register(Ui $ui): void
    {
        $this->route($ui, 'unternehmen', $this->list(...), 'companies', ['public' => true]);
        $this->route($ui, 'unternehmen/neu', $this->found(...), 'companies', ['figure' => true]);
        $this->route($ui, 'unternehmen/{id}', $this->show(...), 'companies', ['public' => true]);
        $this->route($ui, 'unternehmen/{id}/automatik', $this->rules(...), 'companies');
        $this->nav($ui, 'companies', 'Unternehmen', 'unternehmen', 'building', 40, ['public' => true]);
        $ui->extend('entity', function (Context $c, \MuLink\Identity\Entity $entity): array {
            $company = $this->wisim->isEnabled($c->state) && $entity->stateId === $c->state->id ? $this->wisim->companies()->find($c->state, $entity->id) : null;

            return $company === null ? [] : [Block::section('Unternehmen', [Block::facts(['Registernummer' => $company['number'], 'Zweck' => $company['purpose']]), $this->ownerTable($c, $company)], '', [new Button('Zur Unternehmensseite', 'wirtschaft/unternehmen/' . $entity->id)])];
        });
    }

    private function list(Context $c): View|Response
    {
        if ($c->isPost('adopt')) {
            $c->requireGameMaster();
            $company = $this->node->entities()->local($c->post('company'));
            $this->wisim->companies()->adopt($c->state, $company, CaseForm::resolve($c, $c->post('owner'), 'owner'), $this->who($c));

            return $c->redirect('wirtschaft/unternehmen/' . $company->id, "{$company->name} steht jetzt im Firmenregister.");
        }
        $mine = \array_keys($this->holders($c, 'wisim.company', ['company', 'bank']));
        $companies = $this->wisim->companies()->all($c->state);
        $owners = $this->wisim->companies()->largestOwners($c->state);
        $names = $this->wisim->names(\array_column($owners, 'owner_id'));
        $rows = static fn (array $list): Block => Block::table(['name' => 'Name', 'number' => 'Register', 'purpose:clear' => 'Zweck', 'owner' => 'Größter Eigentümer'], \array_map(static function (array $r) use ($owners, $names): array {
            $owner = $owners[$r['entity_id']] ?? null;

            return ['_route' => 'wirtschaft/unternehmen/' . $r['entity_id'], 'name' => $r['name'], 'number' => $r['number'], 'purpose' => \mb_strimwidth($r['purpose'], 0, 90, ' …'), 'owner' => $owner === null ? '' : $names[$owner['owner_id']] . ', ' . self::quantity($owner['percent']) . ' %'];
        }, $list), 'Noch keine Unternehmen.');
        $own = \array_values(\array_filter($companies, static fn (array $r): bool => \in_array($r['entity_id'], $mine, true)));
        $blocks = [];
        if ($own !== [] && !$c->isGameMaster()) {
            $blocks[] = Block::section('Meine Unternehmen', [$rows($own)]);
        }
        $blocks[] = Block::section('Alle Unternehmen', [$rows($companies)]);
        if ($c->isGameMaster()) {
            $known = \array_column($this->wisim->companies()->all($c->state, true), 'entity_id');
            $missing = [];
            foreach ($this->node->entities()->listLocal($c->state, ['company', 'bank']) as $entity) {
                if (!\in_array($entity->id, $known, true)) {
                    $missing[$entity->id] = $entity->name;
                }
            }
            if ($missing !== []) {
                $blocks[] = Block::details('Vorhandene Firma eintragen', [Block::form('wirtschaft/unternehmen', [Field::select('company', 'Firma', $missing, $c->old('company')), Field::entity('owner', 'Eigentümer', $c->old('owner'), ['required' => true])], 'Eintragen', ['id' => 'adopt'])], $c->form() === 'adopt');
            }
        }

        return new View('Unternehmen', $blocks, '', $c->figure() === null ? [] : [new Button('Unternehmen gründen', 'wirtschaft/unternehmen/neu', [], 'plus', true)]);
    }

    private function found(Context $c): View|Response
    {
        $banks = [];
        foreach ($this->wisim->depth()->has($c->state, 'accounts') ? $this->wisim->banks()->all($c->state, true) : [] as $bank) {
            $banks[$bank['entity_id']] = $bank['entity']->name;
        }
        $founders = $c->principalOptions('wisim.company');
        if ($c->isPost()) {
            $owner = $this->node->entities()->local(self::picked($c, 'owner', $founders));
            $bank = $c->post('bank');
            $company = $this->wisim->companies()->found($c->state, $c->figure(), $c->actor(), $c->post('name'), ['purpose' => $c->post('purpose'), 'shares' => (int)$c->post('shares', '100'), 'bank' => isset($banks[$bank]) ? $bank : '', 'owner' => $owner]);

            return $c->redirect('wirtschaft/unternehmen/' . $company->id, "{$company->name} ist gegründet. Du führst die Geschäfte.");
        }

        return new View('Unternehmen gründen', [Block::form('wirtschaft/unternehmen/neu', [
            Field::text('name', 'Name', $c->old('name'), ['required' => true, 'max' => 120]), Field::textarea('purpose', 'Zweck', $c->old('purpose'), ['required' => true, 'max' => 2000, 'rows' => 3, 'help' => 'Der Zweck steht öffentlich im Firmenregister.']),
            $this->pick($c, 'owner', 'Eigentümer', $founders, $c->figure()->id), Field::make('number', 'shares', 'Zahl der Anteile', $c->old('shares', '100'), ['required' => true, 'min' => 1, 'max' => 1000000000, 'help' => 'Anteile kannst du später verkaufen oder übertragen.']),
            ...($banks === [] ? [] : [Field::select('bank', 'Geschäftskonto', ['' => 'Noch kein Konto'] + $banks, $c->old('bank', (string)\array_key_first($banks)))]),
        ], 'Gründen', ['cancel' => 'wirtschaft/unternehmen'])], 'Deine Figur übernimmt die Geschäftsführung. Weitere Ämter vergibst du auf der Seite des Unternehmens.', [], ['wirtschaft/unternehmen' => 'Unternehmen']);
    }

    /** @param array<string, mixed> $company */
    private function ownerTable(Context $c, array $company): Block
    {
        $owners = $this->wisim->companies()->owners($c->state, $company['entity_id']);
        $names = $this->wisim->names(\array_column($owners, 'owner_id'));

        return Block::table(['owner' => 'Eigentümer', 'shares:num' => 'Anteile', 'percent:num' => 'Quote'], \array_map(static fn (array $o): array => [
            'owner' => self::entityLink($o['owner_id'], $names[$o['owner_id']]), 'shares' => \number_format($o['shares'], 0, ',', '.'), 'percent' => self::quantity($o['percent']) . ' %',
        ], $owners), 'Keine Eigentümer eingetragen.');
    }

    private function show(Context $c): View|Response
    {
        $company = $this->wisim->companies()->find($c->state, $c->param('id')) ?? throw UserError::notFound('Dieses Unternehmen');
        $id = $company['entity_id'];
        $route = 'wirtschaft/unternehmen/' . $id;
        $manages = $this->can($c, $id, 'wisim.company');
        $votes = $c->figure() !== null && \array_intersect($this->wisim->consents()->voters($c->state, $id), $this->wisim->consents()->voices($c->state, $c->actor())) !== [];
        $sellers = [];
        $mine = \array_column($c->principals('wisim.company'), 'id');
        foreach ($this->wisim->companies()->owners($c->state, $id) as $owner) {
            if (\MuLink\Identity\Entity::stateOf($owner['owner_id']) === $c->state->id && !$this->wisim->companies()->isCustodian($c->state, $owner['owner_id']) && ($c->isGameMaster() || \in_array($owner['owner_id'], $mine, true))) {
                $sellers[$owner['owner_id']] = $this->name($owner['owner_id']) . ', ' . \number_format($owner['shares'], 0, ',', '.') . ' Anteile';
            }
        }
        if ($c->isPost()) {
            return $c->form() === 'vote' ? $this->vote($c, $id, $route, $manages) : $this->change($c, $company, $route, $manages, $sellers);
        }
        $entity = $this->node->entities()->local($id);
        $blocks = [];
        if ($company['dissolved_at'] !== null) {
            $blocks[] = Block::notice('Dieses Unternehmen ist aufgelöst.', 'warning');
        } elseif ($manages || $votes) {
            \array_push($blocks, ...$this->proposals($c, $id, $route, $manages, $votes));
        }
        $blocks[] = Block::facts(['Registernummer' => $company['number'], 'Gegründet' => Inline::time((int)$company['founded_at'], true), 'Zweck' => $company['purpose'], 'Adresse' => $entity->address, 'Anteile insgesamt' => \number_format((int)$company['shares'], 0, ',', '.')]);
        $seesMoney = $this->can($c, $id, 'bank.view');
        $accounts = $this->wisim->ledger()->accounts($c->state, ['holders' => [$id], 'kinds' => $this->bank->kinds()->customers(), 'status' => 'active']);
        if ($seesMoney && $accounts !== []) {
            $funds = $this->funds($c, $accounts);
            $blocks[] = Block::section('Konten', [Block::table(['account' => 'Konto', 'balance:num' => 'Verfügbar'], \array_map(static fn (Account $a): array => [
                '_route' => 'bank/konten/' . $a->number, 'account' => Inline::stack($a->title ?: $a->kindTitle(), $a->formatted()), 'balance' => $a->kind === 'depot' ? Inline::link('Bestand ansehen', 'bank/konten/' . $a->number) : $funds[$a->number],
            ], $accounts))]);
        }
        if (($seesMoney || $votes) && $this->wisim->currencies()->main($c->state) !== '') {
            $blocks[] = $this->result($c, $id);
        }
        $offers = $this->wisim->market()->offers($c->state, ['sellers' => [$id], 'active' => true]);
        $blocks[] = Block::section('Angebote', [Block::table(['name' => 'Ware', 'price:num' => 'Preis'], \array_map(fn (array $o): array => ['_route' => 'wirtschaft/markt/' . $o['id'], 'name' => $o['name'], 'price' => $this->money($c, $o['asset'], $o['price']) . ' je ' . $o['unit']], $offers), 'Gerade keine Angebote.')], '', $this->can($c, $id, 'wisim.offer') ? [new Button('Neues Angebot', 'wirtschaft/angebote/neu', ['firma' => $id])] : []);
        $blocks[] = Block::section('Eigentümer', [$this->ownerTable($c, $company)]);
        if ($sellers !== [] && $company['dissolved_at'] === null) {
            $blocks[] = Block::details('Anteile übertragen', [Block::form($route, [
                $this->pick($c, 'from', 'Von', $sellers, '', 'shares'), Field::entity('to', 'An', $c->old('to', '', 'shares'), ['required' => true]), Field::make('number', 'shares', 'Zahl der Anteile', $c->old('shares', '', 'shares'), ['required' => true, 'min' => 1]), Field::text('text', 'Anlass', $c->old('text', '', 'shares'), ['max' => 250, 'placeholder' => 'Verkauf, Schenkung, Erbe']),
            ], 'Anteile übertragen', ['id' => 'shares'])], $c->form() === 'shares');
        }
        $history = $this->wisim->companies()->shareHistory($c->state, $id, 20);
        if (\count($history) > 1) {
            $names = $this->wisim->names(\array_filter(\array_merge(\array_column($history, 'from_id'), \array_column($history, 'to_id'))));
            $blocks[] = Block::details('Verlauf der Anteile', [Block::table(['at' => 'Wann', 'from' => 'Von', 'to' => 'An', 'shares:num' => 'Anteile', 'text:clear' => 'Anlass'], \array_map(static fn (array $m): array => [
                'at' => Inline::time((int)$m['at']), 'from' => $m['from_id'] === null ? 'Ausgabe' : $names[$m['from_id']], 'to' => $m['to_id'] === null ? 'Einzug' : $names[$m['to_id']], 'shares' => \number_format((int)$m['shares'], 0, ',', '.'), 'text' => $m['text'],
            ], $history))]);
        }
        if ($manages && $company['dissolved_at'] === null) {
            \array_push($blocks, ...$this->management($c, $company, $route, $accounts));
        }

        return new View($company['name'], $blocks, '', $manages ? [new Button('Ämter vergeben', 'behoerden/' . $id, [], 'users'), new Button('Automatik', $route . '/automatik', [], 'robot')] : [], ['wirtschaft/unternehmen' => 'Unternehmen']);
    }

    /** Hat das Unternehmen zuletzt verdient oder verloren? */
    private function result(Context $c, string $id): Block
    {
        $main = $this->wisim->currencies()->main($c->state);
        $r = $this->wisim->companies()->result($c->state, $id);
        $loss = Num::of($r['result'])->isNegative();
        $money = fn (string $amount): string => $this->money($c, $main, $amount);
        $facts = Block::facts(['Verkäufe' => $money($r['sales']), 'Einkäufe' => $money($r['purchases']), 'Löhne' => $money($r['wages']), 'Zölle' => $r['duties'] === '0' ? '' : $money($r['duties']), $loss ? 'Verlust' : 'Gewinn' => $money(Num::plain(Num::of($r['result'])->abs()))]);

        return Block::section('Ergebnis der letzten 30 Tage', [
            ...($loss ? [Block::notice('Das Unternehmen gibt mehr aus, als es einnimmt. Prüfe, ob deine Preise Löhne und Rohstoffe decken und ob du mehr herstellst, als du verkaufst.', 'warning')] : []), $facts,
        ], 'Gerechnet ohne Umsatzsteuer. Ausschüttungen, Kredite und Einlagen zählen nicht mit.');
    }

    /** Vorschläge der Geschäftsführung, über die die Eigentümer entscheiden. @return list<Block> */
    private function proposals(Context $c, string $id, string $route, bool $manages, bool $votes): array
    {
        $open = $this->wisim->consents()->open($c->state, $id);
        if ($open === []) {
            return [];
        }
        $button = static fn (string $text, array $row, string $how, string $style = '', ?string $confirm = null): Inline => Inline::post($text, $route, ['_form' => 'vote', 'proposal' => $row['id'], 'how' => $how], $style, $confirm);

        return [Block::section('Wartet auf die Eigentümer', [Block::table(['text' => 'Vorschlag', 'votes:clear' => 'Stimmen', 'action' => ''], \array_map(fn (array $row): array => [
            'text' => Inline::stack($row['text'], $row['actor'] . ', ' . $c->date((int)$row['created_at'])),
            'votes' => $row['votes'] === [] ? 'noch keine' : \implode(', ', \array_map(fn (string $voter, bool $yes): string => $this->name($voter) . ($yes ? ': ja' : ': nein'), \array_map(\strval(...), \array_keys($row['votes'])), $row['votes'])),
            'action' => Inline::row(...($votes || $c->isGameMaster() ? [$button('Zustimmen', $row, 'yes', 'primary', 'Mit der Mehrheit der Anteile gilt das sofort. Zustimmen?'), $button('Ablehnen', $row, 'no')] : []), ...($manages ? [$button('Zurückziehen', $row, 'withdraw')] : [])),
        ], $open))], $c->isGameMaster() ? 'Es entscheidet die Mehrheit der Anteile. Stimmst du als Spielleitung ab, gilt das für alle Eigentümer.' : 'Es entscheidet die Mehrheit der Anteile.')];
    }

    private function vote(Context $c, string $id, string $route, bool $manages): Response
    {
        if ($c->post('how') === 'withdraw') {
            if (!$manages) {
                throw UserError::denied('Zurückziehen kann den Vorschlag nur die Geschäftsführung.');
            }
            $this->wisim->consents()->withdraw($c->state, $id, $c->post('proposal'));

            return $c->redirect($route, 'Der Vorschlag ist zurückgezogen.');
        }
        $status = $this->wisim->consents()->vote($c->state, $this->who($c), $id, $c->post('proposal'), $c->post('how') === 'yes', $c->isGameMaster());

        return $c->redirect($route, ['done' => 'Der Vorschlag ist angenommen und gilt jetzt.', 'refused' => 'Der Vorschlag ist abgelehnt.'][$status] ?? 'Deine Stimme zählt. Noch fehlt eine Mehrheit.');
    }

    /** Darf die Person das ohne Rückfrage bei den Eigentümern entscheiden? */
    private function decides(Context $c, string $companyId): bool
    {
        return $c->isGameMaster() || $this->wisim->consents()->controls($c->state, $c->actor(), $companyId);
    }

    /** @param array<string, mixed> $company @param list<Account> $accounts @return list<Block> */
    private function management(Context $c, array $company, string $route, array $accounts): array
    {
        $blocks = [];
        $current = \array_filter($accounts, static fn (Account $a): bool => $a->kind === 'current');
        if (\count($current) > 1) {
            $options = [];
            foreach ($current as $account) {
                $options[$account->number] = ($account->title ?: $account->kindTitle()) . ' ' . $account->formatted();
            }
            $blocks[] = Block::details('Geschäftskonto wählen', [Block::form($route, [Field::select('account', 'Rechnungen, Löhne und Steuern laufen über', $options, $c->old('account', (string)$company['account'], 'account'))], 'Speichern', ['id' => 'account'])], $c->form() === 'account');
        }
        $ask = $this->decides($c, $company['entity_id']) ? [] : [Block::text('Darüber entscheidet die Mehrheit der Eigentümer. Du machst einen Vorschlag, und sie bekommen eine Mitteilung.')];
        $blocks[] = Block::details('Neue Anteile ausgeben', [...$ask, Block::form($route, [Field::entity('to', 'An', $c->old('to', '', 'issue'), ['required' => true]), Field::make('number', 'shares', 'Zahl der Anteile', $c->old('shares', '', 'issue'), ['required' => true, 'min' => 1])], 'Anteile ausgeben', ['id' => 'issue'])], $c->form() === 'issue');
        $blocks[] = Block::details('Unternehmen auflösen', [...$ask, Block::form($route, [], 'Unternehmen auflösen', ['id' => 'dissolve', 'style' => 'danger', 'confirm' => "{$company['name']} wirklich auflösen? Betriebe und Angebote halten an. Konten und Lager bleiben bestehen, bis du sie leerst."])]);

        return $blocks;
    }

    /** @param array<string, mixed> $company @param array<string, string> $sellers */
    private function change(Context $c, array $company, string $route, bool $manages, array $sellers): Response
    {
        $companies = $this->wisim->companies();
        $id = $company['entity_id'];
        if ($company['dissolved_at'] !== null) {
            throw new UserError('Dieses Unternehmen ist aufgelöst.');
        }
        if ($c->form() === 'shares') {
            $from = self::picked($c, 'from', $sellers);
            $to = $this->owner($c);
            $holding = $companies->find($c->state, $from);
            if ($holding !== null && $holding['dissolved_at'] === null && !$this->decides($c, $from)) {
                if ((int)$c->post('shares') < 1 || (int)$c->post('shares') > $companies->sharesOf($c->state, $id, $from)) {
                    throw new UserError('So viele Anteile besitzt ' . $this->name($from) . ' nicht.', 'shares');
                }
                $this->wisim->consents()->propose($c->state, $c->actor(), $c->stepId(), $from, 'transfer', ['company' => $id, 'to' => $to->id, 'shares' => (int)$c->post('shares'), 'text' => $c->post('text')]);

                return $c->redirect('wirtschaft/unternehmen/' . $from, "Dein Vorschlag liegt bei den Eigentümern von {$this->name($from)}.", [], 'info');
            }
            $companies->transferShares($c->state, $id, $from, $to->id, (int)$c->post('shares'), 'ui:' . $c->stepId(), $c->post('text'), $this->label($c));

            return $c->redirect($route, "Die Anteile gehören jetzt {$to->name}.");
        }
        if (!$manages) {
            throw UserError::denied('Das darf nur die Geschäftsführung.');
        }
        switch ($c->form()) {
            case 'account':
                $companies->setAccount($c->state, $id, $c->post('account'));

                return $c->redirect($route, 'Das Geschäftskonto ist geändert.');
            case 'issue':
                $to = $this->owner($c);
                $shares = (int)$c->post('shares');
                if (!$this->decides($c, $id)) {
                    if ($shares < 1 || $shares > \MuLink\WiSim\Companies::MOST_SHARES - (int)$company['shares']) {
                        throw new UserError('Ein Unternehmen kann höchstens ' . \number_format(\MuLink\WiSim\Companies::MOST_SHARES, 0, ',', '.') . ' Anteile haben.', 'shares');
                    }

                    return $this->proposed($c, $id, $route, 'issue', ['to' => $to->id, 'shares' => $shares]);
                }
                $this->wisim->consents()->inform($c->state, $id, 'issue', ['to' => $to->id, 'shares' => $shares], $this->label($c), $c->figure()?->id);
                $companies->issueShares($c->state, $id, $to->id, $shares, 'ui:' . $c->stepId(), 'Kapitalerhöhung', $this->label($c));

                return $c->redirect($route, "{$to->name} hat neue Anteile erhalten.");
            case 'dissolve':
                if (!$this->decides($c, $id)) {
                    return $this->proposed($c, $id, $route, 'dissolve', []);
                }
                $companies->dissolve($c->state, $id);
                $this->wisim->consents()->inform($c->state, $id, 'dissolve', [], $this->label($c), $c->figure()?->id);

                return $c->redirect($route, 'Das Unternehmen ist aufgelöst. Betriebe und Angebote ruhen.');
        }
        throw UserError::notFound('Diese Aktion');
    }

    /** @param array<string, mixed> $data */
    private function proposed(Context $c, string $id, string $route, string $kind, array $data): Response
    {
        $this->wisim->consents()->propose($c->state, $c->actor(), $c->stepId(), $id, $kind, $data);

        return $c->redirect($route, 'Dein Vorschlag liegt bei den Eigentümern. Stimmt die Mehrheit zu, gilt er sofort.', [], 'info');
    }

    /** Der neue Eigentümer aus dem Formular. */
    private function owner(Context $c): \MuLink\Identity\Entity
    {
        $to = CaseForm::resolve($c, $c->post('to'), 'to');
        if ($this->wisim->companies()->isCustodian($c->state, $to->id)) {
            throw new UserError("{$to->name} verwahrt Anteile nur für andere. Liefere die Anteile über dein Depot ein.", 'to');
        }

        return $to;
    }

    // Automatik

    private function rules(Context $c): View|Response
    {
        $company = $this->wisim->companies()->find($c->state, $c->param('id')) ?? throw UserError::notFound('Dieses Unternehmen');
        $id = $company['entity_id'];
        $route = "wirtschaft/unternehmen/{$id}/automatik";
        $this->demand($c, $id, 'wisim.company', 'Die Automatik stellt nur die Geschäftsführung ein.');
        $listed = [];
        foreach ($this->wisim->market()->listing($c->state) as $offer) {
            if ($offer['seller'] !== $id && !$offer['service']) {
                $listed[$offer['sellerName']][$offer['key']] = "{$offer['name']}, {$this->sum($c, $offer['unitPrice'])} je {$offer['unit']}";
            }
        }
        if ($c->isPost('reorder')) {
            $offer = $this->wisim->market()->listed($c->state, self::picked($c, 'offer', $listed));
            $this->wisim->automation()->saveReorder($c->state, $id, $offer, self::decimal($c, 'minStock', 'Mindestbestand'), self::decimal($c, 'quantity', 'Bestellmenge'), self::decimal($c, 'priceMax', 'Höchstpreis'));
            $this->wisim->automation()->sweep($c->state, $id);

            return $c->redirect($route, 'Die Regel ist gespeichert.');
        }
        if ($c->isPost('remove')) {
            $this->wisim->automation()->removeReorder($c->state, $id, $c->post('rule'));

            return $c->redirect($route, 'Die Regel ist gelöscht.');
        }
        if ($c->isPost('rules')) {
            $on = static fn (string $name): bool => $c->post($name) === '1';
            $amount = static fn (string $name, string $title): string => self::decimal($c, $name, $title, false) ?: '0';
            $this->wisim->companies()->setPolicy($c->state, $id, [
                'acceptOrders' => $on('acceptOrders'), 'acceptMax' => $amount('acceptMax', 'Höchstwert je Bestellung'), 'acceptPartners' => $c->postList('acceptPartners'), 'requireStock' => $on('requireStock'), 'invoice' => $on('invoice'),
                'shipWhen' => \in_array($c->post('shipWhen'), ['manual', 'confirmed', 'paid'], true) ? $c->post('shipWhen') : 'manual', 'acceptReports' => $on('acceptReports'), 'acceptReportsMax' => $amount('acceptReportsMax', 'Höchstwert gemeldeter Zahlungen'),
                'receive' => $on('receive'), 'pay' => $on('pay'), 'payMax' => $amount('payMax', 'Höchstwert je Zahlung'), 'payoutPercent' => $amount('payoutPercent', 'Ausschüttung'), 'payoutReserve' => $amount('payoutReserve', 'Rücklage'),
                'restock' => $on('restock'), 'serviceWages' => $amount('serviceWages', 'Lohnanteil'),
            ] + $company['policy']);

            return $c->redirect($route, 'Die Regeln sind gespeichert.');
        }
        $p = $company['policy'];
        $main = $this->wisim->currencies()->main($c->state);
        $code = $main === '' ? 'der Hauptwährung' : Money::parts($main)[0];
        $check = fn (string $name, string $label, string $help = ''): Field => Field::checkbox($name, $label, $c->error === null || $c->form() !== 'rules' ? (bool)$p[$name] : $c->old($name, '', 'rules') === '1', ['help' => $help]);
        $money = fn (string $name, string $label): Field => self::numberField($c, $name, "{$label} in {$code}", (string)$p[$name], [], 'rules');
        $partners = $c->partnerOptions(true);
        $blocks = \array_filter([$this->areaNotice($c, 'automation')]);
        $blocks[] = Block::form($route, [
            Block::fieldset('Verkauf', [
                $check('acceptOrders', 'Bestellungen selbst bestätigen', 'Nur wenn Ware, Einheit und Preis zu einem deiner Angebote passen.'), $money('acceptMax', 'Höchstwert je Bestellung'),
                Field::checks('acceptPartners', 'Nur aus diesen Staaten', $partners, $c->error === null || $c->form() !== 'rules' ? $p['acceptPartners'] : $c->postList('acceptPartners'), ['help' => 'Ohne Auswahl gelten alle verbundenen Staaten.']), $check('requireStock', 'Nur bestätigen, wenn genug Ware da ist'),
                $check('invoice', 'Nach der Bestätigung gleich die Rechnung stellen'), Field::radio('shipWhen', 'Ware versenden', ['manual' => 'Von Hand', 'confirmed' => 'Sofort nach der Bestätigung', 'paid' => 'Nach Zahlungseingang'], $c->old('shipWhen', $p['shipWhen'], 'rules')),
                $check('acceptReports', 'Gemeldeten Zahlungen glauben', 'Nur für Käufer, die nicht überweisen können, etwa aus Staaten ohne Konten. Niemand prüft dann nach, ob wirklich Geld geflossen ist.'), $money('acceptReportsMax', 'Glauben bis zu einem Wert von'),
            ]),
            Block::fieldset('Einkauf', [$check('restock', 'Rohstoffe für die eigene Produktion täglich im Inland nachkaufen', 'Gekauft wird beim günstigsten heimischen Angebot, so viel wie die Betriebe in drei Tagen brauchen.'), $check('receive', 'Eingehende Ware gleich einbuchen'), $check('pay', 'Rechnungen zu eigenen Bestellungen bezahlen', 'Nur wenn die Rechnung rechnerisch stimmt und zur Bestellung passt.'), $money('payMax', 'Höchstwert je Zahlung')]),
            Block::fieldset('Löhne und Gewinn', [self::numberField($c, 'serviceWages', 'Anteil der Einnahmen aus Diensten, der täglich als Lohn an die Haushalte geht, in Prozent', (string)$p['serviceWages'], ['help' => 'Dienste haben keine Produktion, die Löhne zahlt.'], 'rules'), self::numberField($c, 'payoutPercent', 'Täglich an die Eigentümer ausschütten, in Prozent', (string)$p['payoutPercent'], ['help' => 'Gerechnet wird mit dem Guthaben, das über der Rücklage liegt.'], 'rules'), $money('payoutReserve', 'Rücklage')]),
        ], 'Regeln speichern', ['id' => 'rules']);
        $blocks[] = Block::section('Nachbestellen', [
            Block::table(['good' => 'Ware', 'rule' => 'Regel', 'last' => 'Zuletzt', 'action' => ''], \array_map(fn (array $r): array => [
                'good' => Inline::stack($r['name'], 'Verkäufer: ' . $r['seller_name']), 'rule' => 'Unter ' . self::quantity($r['min_stock'], $r['unit']) . ' werden ' . self::quantity($r['quantity']) . ' bestellt, höchstens zu ' . $this->money($c, $r['asset'], $r['price_max']),
                'last' => $r['last_error'] !== null ? Inline::badge($r['last_error'], 'warning') : ($r['last_case'] === null ? 'noch nie' : Inline::link('Bestellung', 'wirtschaft/bestellungen/' . $r['last_case'])),
                'action' => Inline::post('Löschen', $route, ['_form' => 'remove', 'rule' => $r['id']], 'danger', 'Diese Regel löschen?'),
            ], $this->wisim->automation()->reorders($c->state, [$id])), 'Noch keine Regeln.'),
            ...($listed === [] ? [] : [Block::details('Neue Regel', [Block::form($route, [
                Field::select('offer', 'Angebot', $listed, $c->old('offer', '', 'reorder'), ['required' => true]), self::numberField($c, 'minStock', 'Bestellen, wenn der Bestand fällt unter', '', ['required' => true], 'reorder'), self::numberField($c, 'quantity', 'Menge je Bestellung', '', ['required' => true], 'reorder'),
                self::numberField($c, 'priceMax', 'Höchstpreis je Einheit in der Währung des Angebots', '', ['required' => true], 'reorder'),
            ], 'Regel speichern', ['id' => 'reorder'])], $c->form() === 'reorder')]),
        ], 'Rohstoffe und Handelsware kommen so von selbst nach.');

        return new View('Automatik', \array_values($blocks), 'Was außerhalb dieser Grenzen liegt, bleibt für eine Person liegen.', [], ['wirtschaft/unternehmen' => 'Unternehmen', "wirtschaft/unternehmen/{$id}" => $company['name']]);
    }
}
