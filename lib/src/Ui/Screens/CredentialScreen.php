<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Credentials\Credentials;
use MuLink\Http\Response;
use MuLink\Identity\Entity;
use MuLink\Support\Limiter;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Ausweise, Visa und andere Nachweise: ansehen, ausstellen, widerrufen, prüfen. Dazu die Prüfung von Belegdateien. */
final class CredentialScreen extends Screen
{
    /** Längere Adressen weisen manche Server ab. Dann nennt der Link die Nummer statt des Prüfcodes. */
    private const MAX_LINK = 3000;

    private const PER_PAGE = 50;

    /** So große Belege prüft der Server ohne Anmeldung, in Byte. */
    private const GUEST_SIZE = 4194304;

    private const STATUS = [
        'valid' => ['Gültig', 'success'], 'expired' => ['Abgelaufen', 'neutral'], 'revoked' => ['Widerrufen', 'danger'], 'suspended' => ['Ausgesetzt', 'warning'], 'unknown' => ['Stand unbekannt', 'warning'],
    ];

    /** Angaben, die Vorgangsarten des Standards in Nachweise schreiben. */
    private const CLAIMS = [
        'fullName' => 'Name', 'number' => 'Nummer', 'birthDate' => 'Geburtsdatum', 'birthPlace' => 'Geburtsort', 'residence' => 'Wohnort', 'nationality' => 'Staatsangehörigkeit', 'purpose' => 'Zweck', 'conditions' => 'Auflagen', 'subject' => 'Gegenstand',
        'rank' => 'Rang', 'mission' => 'Vertretung',
    ];

    public function register(Ui $ui): void
    {
        $o = ['nav' => 'nachweise'];
        $ui->route('nachweise', $this->list(...), $o);
        $ui->route('nachweise/ausstellen', $this->issue(...), $o + ['figure' => true]);
        $ui->route('nachweise/pruefen', $this->verify(...), ['nav' => 'pruefen', 'public' => true]);
        $ui->route('nachweise/{id}', $this->show(...), $o);
        $ui->route('belege/pruefen', $this->evidence(...), ['nav' => 'pruefen', 'public' => true]);
        $ui->nav('personal', 'nachweise', 'Nachweise', 'nachweise', ['icon' => 'id-card', 'sort' => 40]);
        $ui->nav('world', 'pruefen', 'Nachweis prüfen', 'nachweise/pruefen', ['icon' => 'magnifying-glass', 'sort' => 40, 'public' => true]);
    }

    private function list(Context $c): Page
    {
        $view = $c->query('ansicht', 'eigene');
        $issuers = \array_keys($c->principalOptions('credential.issue', ['institution', 'state', 'company', 'organization', 'bank']));
        $issued = $view === 'ausgestellt' && ($issuers !== [] || $c->isGameMaster());
        $page = $pages = 1;
        if ($issued) {
            $rows = \array_values(\array_filter($this->node->credentials()->list($c->state, 'issued', null, 500), static fn (array $r): bool => $c->isGameMaster() || \in_array($r['issuer']['id'], $issuers, true)));
        } else {
            $holders = \array_map(static fn (Entity $e): string => $e->id, $c->principals());
            $pages = (int)\ceil($this->node->credentials()->count($c->state, 'held', $holders) / self::PER_PAGE);
            $page = $c->page($pages);
            $rows = $this->node->credentials()->list($c->state, 'held', $holders, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        }
        $tabs = [['title' => 'Eigene', 'route' => 'nachweise', 'active' => !$issued]];
        if ($issuers !== [] || $c->isGameMaster()) {
            $tabs[] = ['title' => 'Ausgestellt', 'route' => 'nachweise', 'params' => ['ansicht' => 'ausgestellt'], 'active' => $issued];
        }

        return new Page('Nachweise', [
            Block::tabs($tabs),
            Block::table(['title' => 'Nachweis', 'who' => $issued ? 'Inhaber' : 'Aussteller', 'until' => 'Gültig bis', 'status:clear' => 'Stand'], \array_map(fn (array $r): array => [
                '_route' => 'nachweise/' . $r['id'] . ($r['issuer_id'] === $c->state->id ? '' : '?von=' . $r['issuer_id']), 'title' => Inline::stack($r['title'], Credentials::KINDS[$r['kind']] ?? $r['kind']), 'who' => $issued ? (string)$r['subject']['name'] : $this->issuer(['issuer' => $r['issuer']]) . ', ' . $c->stateName($r['issuer_id']),
                'until' => $r['valid_until'] === null ? 'Unbefristet' : Inline::day((int)$r['valid_until']), 'status' => self::badge($r['status']),
            ], $rows), $issued ? 'Noch nichts ausgestellt.' : $this->hint($c)),
            ...($pages > 1 ? [Block::pages($page, $pages, 'nachweise')] : []),
        ], '', [...($issuers === [] ? [] : [new Button('Nachweis ausstellen', 'nachweise/ausstellen', [], 'stamp', true)]), new Button('Beantragen', 'vorgaenge/neu', [], 'plus')]);
    }

    /** Wo es Nachweise gibt: über einen Vorgang oder in einem eigenen Portal. */
    private function hint(Context $c): string
    {
        $where = [];
        foreach (['citizens' => 'Ausweise', 'visa' => 'Visa'] as $area => $what) {
            if (!$this->node->areas()->isOff($c->state, $area)) {
                $where[$this->node->areas()->portal($c->state, $area)['title'] ?? 'Neuer Vorgang'][] = $what;
            }
        }

        return \implode(' ', ['Noch keine Nachweise.', ...\array_map(static fn (string $place, array $what): string => \implode(' und ', $what) . " beantragst du unter „{$place}“.", \array_keys($where), $where)]);
    }

    /** Arten, die es hier von Hand gibt. Amtliche nur, wenn eine Behörde zur Wahl steht. @param array<string, string> $issuers @return array<string, string> */
    private function kinds(Context $c, array $issuers): array
    {
        $official = \array_filter(\array_keys($issuers), fn (string $id): bool => $this->node->entities()->local($id)->isAuthority()) !== [];

        return \array_filter(Credentials::KINDS, fn (string $kind): bool => $this->node->areas()->hasKind($c->state, $kind) && ($official || !\in_array($kind, Credentials::OFFICIAL, true)), \ARRAY_FILTER_USE_KEY);
    }

    /** @param array<string, mixed> $content */
    private function issuer(array $content): string
    {
        $note = $this->node->credentials()->issuerNote($content);

        return (string)($content['issuer']['name'] ?? '') . ($note === '' ? '' : " ({$note})");
    }

    private static function badge(string $status): Inline
    {
        [$title, $tone] = self::STATUS[$status] ?? [$status, 'neutral'];

        return Inline::badge($title, $tone);
    }

    /** @param array<string, mixed> $content */
    private function card(Context $c, array $content, string $status, string $image = ''): Block
    {
        $facts = [];
        foreach ((array)($content['claims'] ?? []) as $key => $value) {
            if (\is_scalar($value) && !($key === 'fullName' && $value === ($content['subject']['name'] ?? ''))) {
                $text = $key === 'rank' ? (['ambassador' => 'Botschafter', 'charge' => 'Geschäftsträger', 'consul' => 'Konsul', 'attache' => 'Attaché', 'special' => 'Sondergesandter'][$value] ?? $value) : $value;
                $facts[self::CLAIMS[$key] ?? (string)$key] = \mb_substr(\is_bool($text) ? ($text ? 'Ja' : 'Nein') : (string)$text, 0, 500);
            }
        }
        $facts += ['Gültig ab' => Inline::time((string)($content['validFrom'] ?? ''), true), 'Gültig bis' => isset($content['validUntil']) ? Inline::time((string)$content['validUntil'], true) : 'Unbefristet', 'Ausgestellt' => Inline::time((string)($content['issuedAt'] ?? ''), true)];
        [$title, $tone] = self::STATUS[$status] ?? [$status, 'neutral'];

        return Block::document((string)($content['title'] ?? ''), $this->issuer($content) . ', ' . $c->stateName((string)($content['issuer']['state'] ?? '')), (string)($content['subject']['name'] ?? ''), $facts, $title, $tone, $image, $c->stateEmblem((string)($content['issuer']['state'] ?? '')));
    }

    private function show(Context $c): Page|Response
    {
        $row = $this->node->credentials()->get($c->state, $c->param('id'), null, $c->query('von') ?: null);
        $issuerId = (string)($row['content']['issuer']['id'] ?? '');
        $isIssuer = $row['issuer_id'] === $c->state->id;
        $mayIssue = $isIssuer && $c->figure() !== null && $this->node->entities()->findLocal($issuerId) !== null && $c->may($issuerId, 'credential.issue');
        $isHolder = \in_array($row['subject_id'], \array_map(static fn (Entity $e): string => $e->id, $c->principals()), true);
        if (!$mayIssue && !$isHolder && !$c->isGameMaster()) {
            throw UserError::denied('Diesen Nachweis sehen nur Inhaber und Aussteller. Zum Prüfen brauchst du den Prüfcode.');
        }
        $route = 'nachweise/' . $row['id'];
        if ($c->isPost()) {
            if (!$mayIssue || $this->node->portals()->numberOf($c->state, $row['id']) !== null) {
                throw UserError::denied();
            }
            if (\trim($c->post('reason')) === '') {
                throw new UserError('Bitte begründe den Widerruf.', 'reason');
            }
            $this->node->credentials()->revoke($c->state, $c->actor(), $row['id'], $c->post('reason'));

            return $c->redirect($route, 'Der Nachweis ist widerrufen. Der Heimatstaat des Inhabers wird informiert.');
        }
        $image = '';
        if ($row['case_id'] !== null) {
            foreach ((array)($this->node->cases()->find($c->state, $row['case_id'])?->value('photo', []) ?? []) as $file) {
                if (\in_array($file['mediaType'] ?? '', ['image/png', 'image/jpeg', 'image/webp'], true)) {
                    $image = 'data:' . $file['mediaType'] . ';base64,' . (string)$this->node->db->value('SELECT content FROM {blob} WHERE digest = ?', [$file['digest']]);
                    break;
                }
            }
        }
        $blocks = [$this->card($c, $row['content'], $row['status'], $image ?: ($this->node->entities()->find($row['subject_id'])?->text('image') ?? ''))];
        if (($row['status_reason'] ?? '') !== '' && $row['status'] !== 'valid') {
            $blocks[] = Block::notice('Begründung: ' . $row['status_reason'], 'warning');
        }
        if ($isHolder) {
            $whole = \strlen($row['jws']) <= self::MAX_LINK;
            $blocks[] = Block::section('Vorzeigen', [
                Block::copy('Link zum Prüfen', $c->url('nachweise/pruefen', $whole ? ['code' => $row['jws']] : ['code' => $row['id'], 'von' => $row['issuer_id']]), 'Wer den Link öffnet, sieht sofort, ob der Nachweis echt und gültig ist. Ein Konto braucht dafür niemand.'
                    . ($whole ? ' Jeder andere Staat nimmt den Link auch auf seiner Seite „Nachweis prüfen“ an.' : ' Andere Staaten brauchen den Prüfcode.')),
                Block::details('Prüfcode ohne Link', [Block::copy('Prüfcode', $row['jws'], 'Der Code enthält genau die Angaben oben. Er lässt sich bei jedem Staat unter „Nachweis prüfen“ einfügen.')], !$whole),
            ], 'Gib den Link weiter, wenn jemand diesen Nachweis prüfen soll.');
        }
        if ($row['case_id'] !== null && $this->node->cases()->find($c->state, $row['case_id']) !== null) {
            $blocks[] = Block::buttons([new Button('Zum Vorgang', 'vorgaenge/' . $row['case_id'], [], 'folder-open')]);
        }
        $number = $isIssuer ? $this->node->portals()->numberOf($c->state, $row['id']) : null;
        if ($mayIssue && $number !== null) {
            $blocks[] = Block::notice("Diesen Nachweis führt ein eigenes Portal unter der Nummer {$number}. Dort kannst du ihn ändern und widerrufen.");
        } elseif ($mayIssue && $row['status'] !== 'revoked') {
            $blocks[] = Block::details('Widerrufen', [Block::form($route, [Field::textarea('reason', 'Begründung', $c->old('reason'), ['required' => true, 'max' => 1000, 'rows' => 3])], 'Nachweis widerrufen', ['style' => 'danger'])], $c->error !== null);
        }

        return new Page($row['title'], $blocks, 'Nummer ' . $row['id'], [], ['nachweise' => 'Nachweise'], self::badge($row['status']));
    }

    private function issue(Context $c): Page|Response
    {
        $issuers = $c->principalOptions('credential.issue', ['institution', 'state', 'company', 'organization', 'bank']);
        if ($issuers === []) {
            throw UserError::denied('Zum Ausstellen brauchst du ein Amt mit dieser Befugnis.');
        }
        $claimFields = [['name' => 'claims', 'type' => 'list', 'title' => 'Angaben', 'fields' => [['name' => 'label', 'type' => 'text', 'title' => 'Bezeichnung'], ['name' => 'value', 'type' => 'text', 'title' => 'Wert']]]];
        if ($c->isPost()) {
            if (!isset($issuers[$c->post('issuer')])) {
                throw new UserError('Bitte wähle den Aussteller.', 'issuer');
            }
            if (!isset($this->kinds($c, $issuers)[$c->post('kind')])) {
                throw new UserError('Bitte wähle die Art.', 'kind');
            }
            $claims = [];
            foreach (CaseForm::data($c, $claimFields)['claims'] ?? [] as $row) {
                if (isset($row['label'], $row['value'])) {
                    $claims[\mb_substr($row['label'], 0, 60)] = \mb_substr($row['value'], 0, 500);
                }
            }
            $id = $this->node->credentials()->issue(
                $c->state,
                $c->actor(),
                $this->node->entities()->local($c->post('issuer')),
                CaseForm::resolve($c, $c->post('subject'), 'subject'),
                $c->post('kind'),
                $c->post('title'),
                $claims,
                $c->post('until') ?: null,
                $c->post('from') ?: null
            );

            return $c->redirect('nachweise', 'Der Nachweis ist ausgestellt.', ['ansicht' => 'ausgestellt', 'neu' => $id]);
        }

        return new Page('Nachweis ausstellen', [Block::form('nachweise/ausstellen', [
            Field::select('issuer', 'Aussteller', $issuers, (string)$c->old('issuer'), ['required' => true]), Field::entity('subject', 'Inhaber', $c->old('subject', $c->query('an')), ['required' => true]),
            Field::select('kind', 'Art', $this->kinds($c, $issuers), (string)$c->old('kind', 'certificate'), ['required' => true]), Field::text('title', 'Bezeichnung', $c->old('title'), ['required' => true, 'max' => 200, 'placeholder' => 'Bescheinigung über den Militärdienst']),
            Field::make('date', 'from', 'Gültig ab', $c->old('from', \gmdate('Y-m-d', $this->node->clock->now()))), Field::make('date', 'until', 'Gültig bis', $c->old('until')), ...CaseForm::fields($c, $claimFields),
        ], 'Ausstellen', ['cancel' => 'nachweise'])], '', [], ['nachweise' => 'Nachweise']);
    }

    private static function verifyTabs(string $active): Block
    {
        return Block::tabs([['title' => 'Nachweis', 'route' => 'nachweise/pruefen', 'active' => $active === 'code'], ['title' => 'Belegdatei', 'route' => 'belege/pruefen', 'active' => $active === 'file']]);
    }

    private function verify(Context $c): Page
    {
        $blocks = [self::verifyTabs('code')];
        $code = $c->request->isPost() ? $c->post('code') : $c->query('code');
        if ($code !== '' && $c->error === null) {
            $this->limit($c);
            $result = $this->node->credentials()->verify($c->state, $code, $c->query('von') ?: null);
            $genuine = $result['authentic'];
            $valid = $genuine && $result['status'] === 'valid';
            $official = \in_array($result['credential']['kind'] ?? null, Credentials::OFFICIAL, true);
            // Die Unterschrift des Staates sagt nur, dass es den Aussteller dort gibt. Für den Staat spricht eine Firma nicht.
            $pretended = $genuine && $official && $result['official'] === false;
            $from = $result['starts'] === null ? '' : ' ab ' . \gmdate('d.m.Y', $result['starts']) . ', heute noch nicht';
            $blocks[] = Block::notice(match (true) {
                !$genuine && $result['issuer'] === null => 'Dieser Nachweis lässt sich hier nicht prüfen.',
                $pretended => 'Vorsicht: Das ist kein amtlicher Nachweis. Der Aussteller ist keine Behörde.',
                !$genuine => 'Vorsicht: Die Unterschrift stimmt nicht. Dieser Nachweis ist nicht echt.',
                $valid && $result['live'] => "Echt und gültig{$from}. Der Aussteller hat das gerade bestätigt.",
                $valid && $from !== '' => "Echt, gültig{$from}. Der aktuelle Stand ließ sich nicht abfragen.",
                $valid => 'Echt. Der aktuelle Stand ließ sich nicht abfragen.',
                default => 'Echt, aber nicht gültig: ' . self::STATUS[$result['status']][0] . '.',
            }, $valid && !$pretended ? ($result['live'] && $from === '' ? 'success' : 'warning') : 'danger');
            foreach ($result['notes'] as $note) {
                $blocks[] = Block::notice($note, 'info');
            }
            if ($genuine && !$pretended && $result['official'] === false) {
                $blocks[] = Block::notice('Diesen Nachweis hat keine Behörde ausgestellt. Der Staat bestätigt nur, dass es den Aussteller gibt.', 'info');
            } elseif ($genuine && $official && $result['official'] === null) {
                $blocks[] = Block::notice('Ob der Aussteller eine Behörde ist, ließ sich nicht klären. Frag im Zweifel beim Staat nach.', 'warning');
            }
            if ($genuine) {
                $blocks[] = $this->card($c, $result['credential'], $result['status']);
                $blocks[] = Block::facts(['Aussteller' => $this->issuer($result['credential']), 'Staat' => $result['issuer']->name . ' (' . $result['issuer']->address . ')', 'Stand vom' => $result['statusAt'] === null ? null : Inline::time($result['statusAt'])]);
            }
        }
        $blocks[] = Block::form('nachweise/pruefen', [
            Field::textarea('code', 'Link oder Prüfcode', $c->old('code'), ['required' => true, 'max' => 20000, 'rows' => 5, 'help' => 'Beides steht beim Inhaber auf der Seite des Nachweises unter „Vorzeigen“. Der Link eines anderen Staates funktioniert hier auch.']),
        ], 'Prüfen');

        return new Page('Nachweis prüfen', $blocks, 'Die Prüfung zeigt, ob Unterschrift und Angaben echt sind und ob der Aussteller den Nachweis noch anerkennt.');
    }

    private function limit(Context $c): void
    {
        if ($c->session->accountId() === null && !$this->node->limiter()->allow('verify:' . Limiter::origin($c->request->clientIp), 20, 300)) {
            throw new UserError('Zu viele Prüfungen in kurzer Zeit. Bitte warte einige Minuten.');
        }
    }

    private function evidence(Context $c): Page
    {
        $blocks = [self::verifyTabs('file')];
        if ($c->isPost()) {
            $this->limit($c);
            $file = $c->request->open('file') ?? throw new UserError('Bitte wähle eine Belegdatei aus.', 'file');
            if ($c->session->accountId() === null && (\fstat($file)['size'] ?? 0) > self::GUEST_SIZE) {
                throw new UserError('Ohne Anmeldung prüft dieser Server Belege bis 4 MB. Melde dich an, um größere zu prüfen.', 'file');
            }
            try {
                $result = $this->node->evidence()->verifyFile($file);
            } catch (ProtocolError $e) {
                throw new UserError($e->getMessage(), 'file');
            }
            $blocks[] = $result['valid'] ? Block::notice('Alle Unterschriften und die Reihenfolge der Einträge stimmen.', 'success') : Block::notice('Der Beleg ist nicht vollständig gültig.', 'danger');
            foreach ($result['problems'] as $problem) {
                $blocks[] = Block::notice($problem, 'warning');
            }
            foreach ($result['notes'] as $note) {
                $blocks[] = Block::notice($note, 'info');
            }
            $definition = $result['definition'];
            $status = $result['status'] === null || $definition === null ? null : $definition->state($result['status']);
            $signers = [];
            foreach ($result['signers'] as $id => $signer) {
                $signers[] = ['name' => $signer['name'] ?? 'Unbekannt', 'id' => Inline::code((string)$id), 'match' => !$signer['known'] ? Inline::badge('Hier nicht bekannt', 'warning') : ($signer['matches'] ? Inline::badge('Schlüssel stimmen überein', 'success') : Inline::badge('Schlüssel weichen ab', 'danger'))];
            }
            $blocks[] = Block::section($result['title'] === '' ? 'Inhalt' : $result['title'], [
                Block::facts([
                    'Art' => $definition?->title() ?? $result['type'], 'Stand am Ende des Belegs' => $status === null ? null : Inline::badge((string)($status['title'] ?? $result['status']), (string)($status['tone'] ?? 'neutral')),
                    'Einträge' => (string)$result['count'], 'Bestätigte Zustellungen' => (string)$result['receipts'],
                ]), Block::table(['name' => 'Staat', 'id' => 'Kennung', 'match' => 'Abgleich'], $signers),
            ], 'Ist ein Staat hier nicht bekannt, vergleiche seine Kennung auf einem anderen Weg.');
            if ($result['steps'] !== []) {
                $blocks[] = Block::section('Verlauf', [Block::timeline(\array_map(static fn (array $s): array => [
                    'title' => (string)($definition?->action($s['action'])['title'] ?? $s['action']), 'tone' => 'neutral',
                    'meta' => [CaseForm::actor($s['actor']), $result['signers'][$s['author']]['name'] ?? $s['author'], Inline::time((string)$s['time'])],
                    'blocks' => $definition === null ? [] : CaseForm::view($c, $definition->action($s['action'])['fields'] ?? [], $s['data']),
                ], $result['steps']))], \count($result['steps']) < $result['count'] ? 'Geprüft sind alle Einträge. Zu sehen sind nur die ersten ' . \count($result['steps']) . '.' : '');
            }
        }
        $blocks[] = Block::form('belege/pruefen', [Field::file('file', 'Belegdatei', ['required' => true, 'accept' => '.json,application/json'])], 'Prüfen');

        return new Page('Beleg prüfen', $blocks, 'Belege lassen sich auch prüfen, wenn die beteiligten Server nicht mehr erreichbar sind.');
    }
}
