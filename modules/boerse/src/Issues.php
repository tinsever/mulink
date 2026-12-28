<?php

declare(strict_types=1);

namespace MuLink\Boerse;

use MuLink\Bank\Num;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;
use MuLink\WiSim\Companies;

/**
 * Emissionen: neue Aktien oder Anleihen zu einem festen Preis. Zeichnungen sind gedeckt, bei zu großer Nachfrage wird
 * anteilig zugeteilt.
 */
final class Issues
{
    public const STATUS = ['open' => ['Zeichnung läuft', 'info'], 'allotted' => ['Zugeteilt', 'success'], 'cancelled' => ['Abgesagt', 'neutral']];

    public const SUBSCRIPTION = ['open' => ['Gezeichnet', 'info'], 'allotted' => ['Zugeteilt', 'success'], 'empty' => ['Leer ausgegangen', 'neutral'], 'cancelled' => ['Zurückgezogen', 'neutral']];

    public function __construct(private readonly Node $node, private readonly Boerse $boerse)
    {
    }

    /** @return array<string, mixed> */
    public function get(State $state, string $id): array
    {
        return $this->node->db->one('SELECT * FROM {boerse_issue} WHERE state_id = ? AND id = ?', [$state->id, $id]) ?? throw UserError::notFound('Die Emission');
    }

    /** @return array<string, mixed>|null */
    public function running(State $state, string $securityId): ?array
    {
        return $this->node->db->one("SELECT * FROM {boerse_issue} WHERE state_id = ? AND security_id = ? AND status = 'open'", [$state->id, $securityId]);
    }

    /** @return list<array<string, mixed>> */
    public function ofSecurity(State $state, string $securityId): array
    {
        return $this->node->db->all('SELECT * FROM {boerse_issue} WHERE state_id = ? AND security_id = ? ORDER BY created_at DESC, id', [$state->id, $securityId]);
    }

    /** Laufende Emissionen. @return list<array<string, mixed>> */
    public function open(State $state): array
    {
        return $this->node->db->all("SELECT i.*, s.symbol, s.name, s.kind FROM {boerse_issue} i JOIN {boerse_security} s ON s.id = i.security_id WHERE i.state_id = ? AND i.status = 'open' ORDER BY i.closes_at", [$state->id]);
    }

    /** @param array{id: string, price: string, quantity: int, minimum: int, closes: int, account: string} $data */
    public function start(State $state, Actor $actor, string $securityId, array $data): string
    {
        $this->boerse->venue()->requireOpen($state);

        return $this->node->db->transaction(function () use ($state, $actor, $securityId, $data): string {
            $this->boerse->securities()->lock($securityId);
            if ($this->node->db->value('SELECT 1 FROM {boerse_issue} WHERE id = ?', [$data['id']]) !== null) {
                return $data['id'];
            }
            $security = $this->boerse->securities()->get($state, $securityId);
            $this->node->authority()->require($actor, $security['issuer_id'], 'boerse.issue');
            if ($security['status'] !== 'listed') {
                throw new UserError('Eine Emission ist erst nach der Zulassung möglich.');
            }
            if ($this->running($state, $securityId) !== null) {
                throw new UserError('Für dieses Wertpapier läuft schon eine Emission.');
            }
            $price = Num::of($data['price']);
            if (!$price->isPositive() || Num::scale($price) > $this->boerse->venue()->decimals($state)) {
                throw new UserError('Bitte gib einen Preis über null an.', 'price');
            }
            if ($data['quantity'] < 1 || $data['quantity'] > 1000000000) {
                throw new UserError('Bitte gib eine Stückzahl ab 1 an.', 'quantity');
            }
            $company = $security['kind'] === 'share' ? $this->boerse->wisim()->companies()->find($state, $security['issuer_id']) : null;
            if ($company !== null && $data['quantity'] > Companies::MOST_SHARES - (int)$company['shares']) {
                throw new UserError('Ein Unternehmen kann höchstens ' . \number_format(Companies::MOST_SHARES, 0, ',', '.') . ' Anteile haben. Ausgegeben sind schon ' . \number_format((int)$company['shares'], 0, ',', '.') . '.', 'quantity');
            }
            if ($data['minimum'] < 0 || $data['minimum'] > $data['quantity']) {
                throw new UserError('Die Mindestmenge liegt zwischen 0 und der angebotenen Menge.', 'minimum');
            }
            if ($data['closes'] <= $this->node->clock->now()) {
                throw new UserError('Die Zeichnungsfrist muss in der Zukunft enden.', 'closes');
            }
            $account = $this->boerse->depots()->checkCash($state, $data['account'], $security['issuer_id']);
            $this->node->db->insert('boerse_issue', [
                'id' => $data['id'], 'state_id' => $state->id, 'security_id' => $securityId, 'price' => Num::plain($price), 'quantity' => $data['quantity'], 'minimum' => $data['minimum'], 'allotted' => 0, 'account' => $account->number,
                'closes_at' => $data['closes'], 'status' => 'open', 'actor' => \mb_substr($actor->label, 0, 200), 'created_at' => $this->node->clock->now(), 'closed_at' => null,
            ]);
            $this->boerse->securities()->announce($state, $security, "Neue Emission: {$security['name']}", "{$data['quantity']} Stück zu " . \str_replace('.', ',', Num::fixed($price, $this->boerse->venue()->decimals($state))) . ' ' . $this->boerse->venue()->money($state, '0')['currency'] . '.', [
                'event' => 'issue', 'issue' => $data['id'], 'price' => $this->boerse->venue()->money($state, Num::plain($price)), 'quantity' => $data['quantity'], 'closesAt' => $this->node->clock->iso($data['closes']),
            ]);

            return $data['id'];
        });
    }

    /** Zeichnet Stücke. Das Geld wird vorgemerkt und erst bei der Zuteilung abgebucht. @param array{id: string, client: string, depot: string, account: string, quantity: int} $data */
    public function subscribe(State $state, Actor $actor, string $issueId, array $data): void
    {
        $venue = $this->boerse->venue()->requireOpen($state);
        $this->node->authority()->require($actor, $data['client'], 'boerse.trade');
        $issue = $this->get($state, $issueId);
        $depot = $this->boerse->depots()->check($state, $data['depot'], $data['client']);
        $cash = $this->boerse->depots()->checkCash($state, $data['account'], $data['client']);
        $this->node->db->transaction(function () use ($state, $actor, $venue, $issue, $data, $depot, $cash): void {
            $this->boerse->securities()->lock($issue['security_id']);
            $issue = $this->get($state, $issue['id']);
            if ($this->node->db->value('SELECT 1 FROM {boerse_subscription} WHERE id = ?', [$data['id']]) !== null) {
                return;
            }
            $security = $this->boerse->securities()->get($state, $issue['security_id']);
            if ($issue['status'] !== 'open' || (int)$issue['closes_at'] <= $this->node->clock->now()) {
                throw new UserError('Die Zeichnungsfrist ist vorbei.');
            }
            if ($security['status'] !== 'listed') {
                throw new UserError('Dieses Wertpapier ist zurzeit ausgesetzt. Zeichnen ist erst wieder möglich, wenn die Börse es freigibt.');
            }
            if ($data['client'] === $security['issuer_id']) {
                throw new UserError('Der Herausgeber kann die eigene Emission nicht zeichnen.');
            }
            if ($data['quantity'] < 1 || $data['quantity'] > (int)$issue['quantity']) {
                throw new UserError('Möglich sind 1 bis ' . \number_format((int)$issue['quantity'], 0, ',', '.') . ' Stück.', 'quantity');
            }
            $amount = Num::of($issue['price'])->multipliedBy($data['quantity']);
            $ledger = $this->boerse->wisim()->ledger();
            $ledger->lock($state, [$cash->number]);
            if (!$ledger->covers($state, $cash->number, $venue['currency'], $amount)) {
                throw new ProtocolError('insufficient_funds', 'Nicht gedeckt: Das Guthaben reicht für diese Zeichnung nicht aus.', ['field' => 'quantity']);
            }
            $ledger->hold($state, 'boerse:sub:' . $data['id'], $cash->number, $venue['currency'], $amount, ['text' => 'Zeichnung ' . $security['symbol']]);
            $this->node->db->insert('boerse_subscription', [
                'id' => $data['id'], 'state_id' => $state->id, 'issue_id' => $issue['id'], 'client_id' => $data['client'], 'depot' => $depot->number, 'account' => $cash->number, 'quantity' => $data['quantity'], 'allotted' => 0,
                'status' => 'open', 'actor' => \mb_substr($actor->label, 0, 200), 'created_at' => $this->node->clock->now(),
            ]);
        });
    }

    public function withdraw(State $state, Actor $actor, string $id): void
    {
        $row = $this->node->db->one('SELECT s.*, i.security_id FROM {boerse_subscription} s JOIN {boerse_issue} i ON i.id = s.issue_id WHERE s.state_id = ? AND s.id = ?', [$state->id, $id]) ?? throw UserError::notFound('Die Zeichnung');
        $this->node->authority()->require($actor, $row['client_id'], 'boerse.trade');
        $this->node->db->transaction(function () use ($state, $id, $row): void {
            $this->boerse->securities()->lock($row['security_id']);
            if ($this->node->db->update('boerse_subscription', ['status' => 'cancelled'], ['id' => $id, 'status' => 'open']) !== 1) {
                throw new UserError('Diese Zeichnung ist schon erledigt.');
            }
            $this->boerse->wisim()->ledger()->release($state, 'boerse:sub:' . $id);
        });
    }

    /** @return list<array<string, mixed>> */
    public function subscriptions(string $issueId): array
    {
        return $this->node->db->all('SELECT * FROM {boerse_subscription} WHERE issue_id = ? ORDER BY sort', [$issueId]);
    }

    /** Zeichnungen eines Teilnehmers. @param list<string> $clients @return list<array<string, mixed>> */
    public function ofClients(State $state, array $clients, int $limit = 50): array
    {
        return $clients === [] ? [] : $this->node->db->all(
            'SELECT u.*, i.price, i.closes_at, i.security_id, s.symbol, s.name AS security_name FROM {boerse_subscription} u JOIN {boerse_issue} i ON i.id = u.issue_id JOIN {boerse_security} s ON s.id = i.security_id'
            . ' WHERE u.state_id = ? AND u.client_id IN (' . \implode(',', \array_fill(0, \count($clients), '?')) . ") ORDER BY u.sort DESC LIMIT {$limit}",
            [$state->id, ...$clients]
        );
    }

    /**
     * Verteilt eine Menge auf Zeichnungen. Bei zu großer Nachfrage bekommt jeder den gleichen Anteil seiner Zeichnung,
     * abgerundet. Übrige Stücke gehen der Reihe nach an die frühesten Zeichnungen.
     *
     * @param list<int> $demand
     * @return list<int>
     */
    public static function allot(array $demand, int $supply): array
    {
        $total = \array_sum($demand);
        if ($total <= $supply) {
            return $demand;
        }
        $result = \array_map(static fn (int $d): int => Num::of($d)->multipliedBy($supply)->quotient($total)->toInt(), $demand);
        $rest = $supply - \array_sum($result);
        foreach ($demand as $i => $wanted) {
            if ($rest === 0) {
                break;
            }
            if ($result[$i] < $wanted) {
                $result[$i]++;
                $rest--;
            }
        }

        return $result;
    }

    /**
     * Schließt die Zeichnung und teilt zu. Unter der Mindestmenge fällt die Emission aus. Zeichnungen, deren Konto oder
     * Depot die Bank gesperrt hat, fallen weg und halten die anderen nicht auf.
     */
    public function close(State $state, string $issueId, string $actor, bool $cancel = false): string
    {
        return $this->node->db->transaction(function () use ($state, $issueId, $actor, $cancel): string {
            $issue = $this->get($state, $issueId);
            $this->boerse->securities()->lock($issue['security_id']);
            $issue = $this->get($state, $issueId);
            if ($issue['status'] !== 'open') {
                return $issue['status'];
            }
            $security = $this->boerse->securities()->get($state, $issue['security_id']);
            $venue = $this->boerse->venue()->get($state);
            $rows = \array_values(\array_filter($this->subscriptions($issueId), static fn (array $s): bool => $s['status'] === 'open'));
            if ($cancel) {
                return $this->fail($state, $issue, $security, $rows, 'Der Herausgeber hat die Emission abgesagt.');
            }
            if ($security['status'] !== 'listed') {
                throw new UserError('Dieses Wertpapier ist zurzeit ausgesetzt. Zugeteilt wird erst, wenn die Börse es wieder freigibt.');
            }
            $ledger = $this->boerse->wisim()->ledger();
            $custody = $this->boerse->venue()->custody($state)->number;
            $proceeds = $ledger->find($state, $issue['account'])?->status === 'closed' ? $ledger->primary($state, $security['issuer_id'])?->number : $issue['account'];
            $ledger->lock($state, \array_values(\array_filter([$custody, $proceeds, ...\array_column($rows, 'depot'), ...\array_column($rows, 'account')])));
            if ($proceeds === null || $ledger->get($state, $proceeds)->status === 'closed') {
                return $this->fail($state, $issue, $security, $rows, 'Der Herausgeber hat kein Girokonto mehr, auf das das Geld fließen kann.');
            }
            $rows = $this->bookable($state, $security, $rows);
            $demand = \array_map(static fn (array $s): int => (int)$s['quantity'], $rows);
            if ($rows === [] || \array_sum($demand) < (int)$issue['minimum']) {
                return $this->fail($state, $issue, $security, $rows, 'Die Nachfrage hat die Mindestmenge nicht erreicht.');
            }
            $asset = Securities::asset($security['id']);
            $lines = [];
            $units = self::allot($demand, (int)$issue['quantity']);
            $total = \array_sum($units);
            foreach ($rows as $i => $row) {
                $ledger->release($state, 'boerse:sub:' . $row['id']);
                $this->node->db->update('boerse_subscription', ['allotted' => $units[$i], 'status' => $units[$i] > 0 ? 'allotted' : 'empty'], ['id' => $row['id']]);
                if ($units[$i] > 0) {
                    $lines[] = ['account' => $row['account'], 'asset' => $venue['currency'], 'amount' => Num::of($issue['price'])->multipliedBy($units[$i])->negated()];
                    $lines[] = ['account' => $row['depot'], 'asset' => $asset, 'amount' => (string)$units[$i]];
                }
            }
            $lines[] = ['account' => $proceeds, 'asset' => $venue['currency'], 'amount' => Num::of($issue['price'])->multipliedBy($total)];
            $lines[] = ['account' => $custody, 'asset' => $asset, 'amount' => (string)(-$total)];
            // Alle Konten sind geprüft, das Geld der Zeichner war vorgemerkt.
            $ledger->post($state, 'boerse:issue:' . $issueId, $lines, ['kind' => 'securities', 'text' => "Emission {$security['symbol']}: {$total} Stück", 'actor' => $actor, 'force' => true]);
            if ($security['kind'] === 'share') {
                $this->boerse->wisim()->companies()->issueShares($state, $security['issuer_id'], $venue['entity_id'], $total, 'boerse:issue:' . $issueId, 'Kapitalerhöhung über die Börse', $actor);
            }
            $this->node->db->update('boerse_issue', ['status' => 'allotted', 'allotted' => $total, 'account' => $proceeds, 'closed_at' => $this->node->clock->now()], ['id' => $issueId]);
            $change = ['last_price' => $security['last_price'] ?? $issue['price'], 'last_at' => $security['last_at'] ?? $this->node->clock->now()];
            if ($security['kind'] === 'bond' && $security['next_coupon'] === null && Num::of($security['coupon'])->isPositive()) {
                $change += $this->boerse->distributions()->nextCoupon($security, $this->boerse->wisim()->depth()->day($this->node->clock->now()));
            }
            $this->node->db->update('boerse_security', $change, ['id' => $security['id']]);
            foreach ($rows as $i => $row) {
                $this->boerse->wisim()->tell($row['client_id'], 'boerse.trade', $units[$i] > 0 ? "Zugeteilt: {$units[$i]} {$security['symbol']}" : "Keine Zuteilung: {$security['symbol']}", $units[$i] < (int)$row['quantity'] ? "Gezeichnet waren {$row['quantity']} Stück. Die Nachfrage war größer als das Angebot." : 'Die Stücke liegen in deinem Depot.', 'boerse/depot', 'boerse');
            }
            $this->boerse->securities()->announce($state, $security, "Emission abgeschlossen: {$security['name']}", "Zugeteilt wurden {$total} Stück.", ['event' => 'allotted', 'issue' => $issueId, 'allotted' => $total, 'demand' => \array_sum($demand)]);

            return 'allotted';
        });
    }

    /**
     * Streicht Zeichnungen, die sich nicht mehr buchen lassen. Von einem gesperrten Konto geht kein Geld ab, ein
     * gesperrtes Depot nimmt noch Stücke an.
     *
     * @param array<string, mixed> $security
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>> die übrigen
     */
    private function bookable(State $state, array $security, array $rows): array
    {
        $ledger = $this->boerse->wisim()->ledger();
        $result = [];
        foreach ($rows as $row) {
            if ($ledger->get($state, $row['account'])->status === 'active' && $ledger->get($state, $row['depot'])->status !== 'closed') {
                $result[] = $row;
                continue;
            }
            $ledger->release($state, 'boerse:sub:' . $row['id']);
            $this->node->db->update('boerse_subscription', ['status' => 'empty'], ['id' => $row['id']]);
            $this->boerse->wisim()->tell($row['client_id'], 'boerse.trade', "Keine Zuteilung: {$security['symbol']}", 'Dein Konto oder Depot ist gesperrt oder geschlossen. Die Zeichnung ist gestrichen.', 'boerse/auftraege', 'boerse');
        }

        return $result;
    }

    /** @param array<string, mixed> $issue @param array<string, mixed> $security @param list<array<string, mixed>> $rows */
    private function fail(State $state, array $issue, array $security, array $rows, string $reason): string
    {
        foreach ($rows as $row) {
            $this->boerse->wisim()->ledger()->release($state, 'boerse:sub:' . $row['id']);
            $this->node->db->update('boerse_subscription', ['status' => 'empty'], ['id' => $row['id']]);
            $this->boerse->wisim()->tell($row['client_id'], 'boerse.trade', "Emission abgesagt: {$security['symbol']}", $reason . ' Dein Geld ist wieder frei.', 'boerse/auftraege', 'boerse');
        }
        $this->node->db->update('boerse_issue', ['status' => 'cancelled', 'closed_at' => $this->node->clock->now()], ['id' => $issue['id']]);
        $this->boerse->wisim()->tell($security['issuer_id'], 'boerse.issue', "Emission abgesagt: {$security['symbol']}", $reason, 'boerse/emittent', 'boerse');
        $this->boerse->securities()->announce($state, $security, "Emission abgesagt: {$security['name']}", $reason, ['event' => 'failed', 'issue' => $issue['id']]);

        return 'cancelled';
    }

    /** Beendet eine Emission vorzeitig, mit Zuteilung oder Absage. */
    public function finish(State $state, Actor $actor, string $issueId, bool $cancel): string
    {
        $security = $this->boerse->securities()->get($state, $this->get($state, $issueId)['security_id']);
        $this->node->authority()->require($actor, $security['issuer_id'], 'boerse.issue');

        return $this->close($state, $issueId, $actor->label, $cancel);
    }

    public function closeDue(State $state): void
    {
        // Ist das Wertpapier ausgesetzt, wartet die Zuteilung. Wer nicht warten will, zieht seine Zeichnung zurück.
        $due = $this->node->db->all("SELECT i.id FROM {boerse_issue} i JOIN {boerse_security} s ON s.id = i.security_id WHERE i.state_id = ? AND i.status = 'open' AND i.closes_at <= ? AND s.status = 'listed' ORDER BY i.closes_at", [$state->id, $this->node->clock->now()]);
        $this->boerse->each($due, fn (array $row): string => $this->close($state, $row['id'], 'Börse'));
    }

    public static function newId(): string
    {
        return Codec::uuid();
    }
}
