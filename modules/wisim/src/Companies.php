<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use Brick\Math\BigDecimal;
use MuLink\Bank\Num;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\UserError;

/**
 * Unternehmen mit Gründung, Eigentumsanteilen, Übertragung und Eigentumsregister.
 */
final class Companies
{
    /** Regeln für die Automatik mit Vorgabe. Grenzen gelten in der Hauptwährung. */
    public const POLICY = [
        'acceptOrders' => false, 'acceptMax' => '10000', 'acceptPartners' => [], 'requireStock' => true,
        'invoice' => false, 'shipWhen' => 'manual', 'acceptReports' => false, 'acceptReportsMax' => '10000',
        'receive' => false, 'pay' => false, 'payMax' => '10000', 'payoutPercent' => '0', 'payoutReserve' => '0',
        'restock' => false, 'serviceWages' => '0', 'profitTo' => 'owners',
    ];

    private const REGISTER = 'firmenregister';

    /** So viele Anteile kann ein Unternehmen insgesamt haben. */
    public const MOST_SHARES = 1000000000;

    /** @var list<array{callable, callable}> Verwahrer und Aufteilung auf die wirklichen Eigentümer */
    private array $custodians = [];

    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    /** Entscheidungen, für die eine angestellte Geschäftsführung die Eigentümer braucht. */
    public function register(): void
    {
        $count = static fn (array $d): string => \number_format((int)$d['shares'], 0, ',', '.') . ((int)$d['shares'] === 1 ? ' Anteil' : ' Anteile');
        $name = fn (string $id): string => $this->node->entities()->name($id);
        $this->wisim->consents()->on('issue', static fn (State $s, array $d): string => \number_format((int)$d['shares'], 0, ',', '.') . ((int)$d['shares'] === 1 ? ' neuer Anteil' : ' neue Anteile') . ' für ' . $name($d['to']), function (State $s, array $row): void {
            $this->issueShares($s, $row['company_id'], $row['data']['to'], (int)$row['data']['shares'], 'consent:' . $row['id'], 'Kapitalerhöhung', $row['actor']);
        });
        $this->wisim->consents()->on('dissolve', static fn (): string => 'Auflösung des Unternehmens', fn (State $s, array $row) => $this->dissolve($s, $row['company_id']));
        // Die Firma besitzt selbst Anteile an einer anderen und gibt sie weiter.
        $this->wisim->consents()->on('transfer', static fn (State $s, array $d): string => $count($d) . ' an ' . $name($d['company']) . ' gehen an ' . $name($d['to']), function (State $s, array $row): void {
            $this->transferShares($s, $row['data']['company'], $row['company_id'], $row['data']['to'], (int)$row['data']['shares'], 'consent:' . $row['id'], $row['data']['text'], $row['actor']);
        });
    }

    /**
     * Gründet ein Unternehmen. Der Gründer leitet es und besitzt zunächst alle Anteile.
     *
     * @param array{purpose?: string, shares?: int, bank?: string, local?: string, owner?: Entity} $options
     */
    public function found(State $state, Entity $founder, Actor $actor, string $name, array $options = []): Entity
    {
        $shares = $options['shares'] ?? 100;
        if ($shares < 1 || $shares > self::MOST_SHARES) {
            throw new UserError('Möglich sind 1 bis 1.000.000.000 Anteile.', 'shares');
        }

        return $this->node->db->transaction(function () use ($state, $founder, $actor, $name, $options, $shares): Entity {
            $purpose = \mb_substr(\trim($options['purpose'] ?? ''), 0, 2000);
            $this->node->quotas()->spend($this->node->quotas()->payer($actor), ['entities' => 1]);
            $company = $this->node->entities()->create($state, 'company', $name, ($options['local'] ?? '') ?: null, ['description' => $purpose]);
            $this->adopt($state, $company, $options['owner'] ?? $founder, $actor, $shares, $purpose);
            $position = $this->node->authority()->createPosition($state, $company, 'Geschäftsführung', ['*']);
            $this->node->authority()->appoint($state, $position, $founder, $actor);
            if (($options['bank'] ?? '') !== '') {
                $this->wisim->banks()->openAccount($state, $options['bank'], $company, title: 'Geschäftskonto');
            }

            return $company;
        });
    }

    /** Nimmt eine vorhandene Firma in das Eigentumsregister auf. */
    public function adopt(State $state, Entity $company, Entity $owner, Actor $actor, int $shares = 100, string $purpose = ''): void
    {
        if ($company->stateId !== $state->id || !\in_array($company->kind, ['company', 'bank'], true)) {
            throw new UserError('Eingetragen werden nur Firmen und Banken des eigenen Staates.', 'company');
        }
        $this->node->db->transaction(function () use ($state, $company, $owner, $actor, $shares, $purpose): void {
            $now = $this->node->clock->now();
            $new = $this->node->db->insertIfMissing('wisim_company', [
                'state_id' => $state->id, 'entity_id' => $company->id, 'number' => 'HR ' . \str_pad((string)$this->wisim->counter($state, 'company'), 4, '0', \STR_PAD_LEFT), 'purpose' => $purpose ?: $company->text('description'), 'shares' => 0,
                'policy' => '{}', 'founded_at' => $now,
            ]);
            if ($new) {
                $this->issueShares($state, $company->id, $owner->id, $shares, 'found:' . $company->id, 'Gründung', $actor->label);
            }
        });
    }

    /** @return list<array<string, mixed>> mit `entity` */
    public function all(State $state, bool $withDissolved = false): array
    {
        $rows = $this->node->db->all('SELECT c.*, e.name FROM {wisim_company} c JOIN {entity} e ON e.id = c.entity_id WHERE c.state_id = ?' . ($withDissolved ? '' : ' AND c.dissolved_at IS NULL') . ' ORDER BY e.name', [$state->id]);

        return \array_map(self::row(...), $rows);
    }

    /** @return array<string, mixed>|null */
    public function find(State $state, string $entityId): ?array
    {
        $row = $this->node->db->one('SELECT c.*, e.name FROM {wisim_company} c JOIN {entity} e ON e.id = c.entity_id WHERE c.state_id = ? AND c.entity_id = ?', [$state->id, $entityId]);

        return $row === null ? null : self::row($row);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function row(array $row): array
    {
        $row['policy'] = Codec::stored($row['policy']) + self::POLICY;

        return $row;
    }

    /** @return array<string, mixed> Regeln, wenn die Automatik eingeschaltet ist, sonst null */
    public function activePolicy(State $state, string $entityId): ?array
    {
        if (!$this->wisim->depth()->has($state, 'automation')) {
            return null;
        }
        $company = $this->find($state, $entityId);

        return $company === null || $company['dissolved_at'] !== null ? null : $company['policy'];
    }

    /** @param array<string, mixed> $policy */
    public function setPolicy(State $state, string $entityId, array $policy): void
    {
        foreach (['acceptMax', 'acceptReportsMax', 'payMax', 'payoutReserve', 'payoutPercent', 'serviceWages'] as $field) {
            if (Num::of($policy[$field] ?? '0')->isNegative() || (\in_array($field, ['payoutPercent', 'serviceWages'], true) && Num::of($policy[$field] ?? '0')->isGreaterThan(100))) {
                throw new UserError('Dieser Wert ist nicht möglich.', $field);
            }
        }
        $this->node->db->update('wisim_company', ['policy' => $policy], ['state_id' => $state->id, 'entity_id' => $entityId]);
        $this->wisim->soon($state, 'company-sweep', ['company' => $entityId]);
    }

    public function setAccount(State $state, string $entityId, string $number): void
    {
        $account = $this->wisim->ledger()->find($state, $number);
        if ($account === null || $account->holderId !== $entityId || $account->kind !== 'current' || $account->status !== 'active') {
            throw new UserError('Bitte wähle ein aktives Girokonto des Unternehmens.', 'account');
        }
        $this->node->db->update('wisim_company', ['account' => $account->number], ['state_id' => $state->id, 'entity_id' => $entityId]);
    }

    /** Löst ein Unternehmen auf. Betriebe, Angebote und Nachbestellungen enden. */
    public function dissolve(State $state, string $entityId): void
    {
        $this->node->db->transaction(function () use ($state, $entityId): void {
            $this->node->db->update('wisim_company', ['dissolved_at' => $this->node->clock->now()], ['state_id' => $state->id, 'entity_id' => $entityId, 'dissolved_at' => null]);
            $this->wisim->production()->shutDown($state, $entityId);
            $this->node->db->delete('wisim_reorder', ['state_id' => $state->id, 'company_id' => $entityId]);
            foreach ($this->wisim->market()->offers($state, ['sellers' => [$entityId], 'active' => true]) as $offer) {
                $this->wisim->market()->setActive($state, $offer['id'], false);
            }
            $this->writeRegister($state, $entityId);
        });
    }

    public function isDissolved(State $state, string $entityId): bool
    {
        return $this->node->db->value('SELECT 1 FROM {wisim_company} WHERE state_id = ? AND entity_id = ? AND dissolved_at IS NOT NULL', [$state->id, $entityId]) !== null;
    }

    /** Nummer des Hauptkontos, das ein Unternehmen gewählt hat, sonst null. */
    public function chosenAccount(State $state, string $entityId): ?string
    {
        $chosen = $this->node->db->value('SELECT account FROM {wisim_company} WHERE state_id = ? AND entity_id = ?', [$state->id, $entityId]);

        return \is_string($chosen) && $chosen !== '' ? $chosen : null;
    }

    /**
     * Einnahmen und Ausgaben der letzten Tage in der Hauptwährung, ohne Umsatzsteuer. Verkäufe und Einkäufe zählen mit der
     * Lieferung, Löhne mit der Zahlung. Gewinnausschüttungen, Kredite und Einlagen sind weder Einnahme noch Ausgabe.
     *
     * @return array{sales: string, purchases: string, wages: string, duties: string, result: string}
     */
    public function result(State $state, string $companyId, int $days = 30): array
    {
        $since = Depth::addDays($this->wisim->depth()->day($this->node->clock->now()), -$days);
        $sum = fn (string $sql, array $params): BigDecimal => Num::sum(\array_column($this->node->db->all($sql, $params), 'v'));
        $sales = $sum('SELECT net_main AS v FROM {wisim_sale} WHERE state_id = ? AND seller_id = ? AND day > ? AND net_main IS NOT NULL', [$state->id, $companyId, $since]);
        $purchases = $sum('SELECT net_main AS v FROM {wisim_sale} WHERE state_id = ? AND buyer_id = ? AND day > ? AND net_main IS NOT NULL', [$state->id, $companyId, $since]);
        $wages = $sum("SELECT e.amount AS v FROM {bank_entry} e JOIN {bank_account} a ON a.state_id = e.state_id AND a.number = e.account JOIN {bank_transaction} t ON t.state_id = e.state_id AND t.id = e.transaction_id WHERE e.state_id = ? AND a.holder_id = ? AND a.kind = 'current' AND t.kind = 'wage' AND e.asset = ? AND e.at >= ?", [
            $state->id, $companyId, $this->wisim->currencies()->main($state), $this->wisim->depth()->dayStart(Depth::addDays($since, 1)),
        ])->negated();
        $duties = $sum("SELECT amount_main AS v FROM {wisim_levy} WHERE state_id = ? AND payer_id = ? AND kind IN ('import', 'export') AND status <> 'waived' AND at >= ? AND amount_main IS NOT NULL", [$state->id, $companyId, $this->wisim->depth()->dayStart(Depth::addDays($since, 1))]);

        return \array_map(Num::plain(...), ['sales' => $sales, 'purchases' => $purchases, 'wages' => $wages, 'duties' => $duties, 'result' => $sales->minus($purchases)->minus($wages)->minus($duties)]);
    }

    // Anteile

    /** Eigentümer eines Unternehmens, größter zuerst. @return list<array{owner_id: string, shares: int, percent: string}> */
    public function owners(State $state, string $companyId): array
    {
        $rows = $this->node->db->all('SELECT owner_id, shares FROM {wisim_share} WHERE state_id = ? AND company_id = ? AND shares > 0', [$state->id, $companyId]);

        return self::shareList(\array_map(\intval(...), \array_column($rows, 'shares', 'owner_id')));
    }

    /** Der größte Eigentümer jedes Unternehmens. @return array<string, array{owner_id: string, shares: int, percent: string}> nach Unternehmen */
    public function largestOwners(State $state): array
    {
        $shares = [];
        foreach ($this->node->db->all('SELECT company_id, owner_id, shares FROM {wisim_share} WHERE state_id = ? AND shares > 0', [$state->id]) as $row) {
            $shares[$row['company_id']][$row['owner_id']] = (int)$row['shares'];
        }

        return \array_map(static fn (array $owners): array => self::shareList($owners)[0], $shares);
    }

    /** @param array<string, int> $shares @return list<array{owner_id: string, shares: int, percent: string}> */
    private static function shareList(array $shares): array
    {
        $total = \max(1, \array_sum($shares));
        $list = [];
        foreach ($shares as $owner => $count) {
            $list[] = ['owner_id' => (string)$owner, 'shares' => $count, 'percent' => Num::fixed(Num::div((string)($count * 100), (string)$total), 2)];
        }
        \usort($list, static fn (array $a, array $b): int => [$b['shares'], $a['owner_id']] <=> [$a['shares'], $b['owner_id']]);

        return $list;
    }

    /**
     * Meldet einen Verwahrer an, etwa eine Börse. Im Eigentumsregister stehen eingelieferte Anteile auf seinen Namen,
     * `beneficiaries()` rechnet sie den wirklichen Eigentümern zu.
     *
     * @param callable(State): string $custodian Kennung des Verwahrers in diesem Staat, leer: keiner
     * @param callable(State, string): array<string, int> $split liefert zu einem Unternehmen Eigentümer → Stückzahl.
     *        Fehlt etwas zum Bestand des Verwahrers, zählt der Rest zu ihm. Nennt die Aufteilung mehr Stücke, als er hält, gilt sie nicht.
     */
    public function custody(callable $custodian, callable $split): void
    {
        $this->custodians[] = [$custodian, $split];
    }

    /**
     * Verwahrt dieser Teilnehmer fremde Anteile? Dann bewegt sie nur die Verwahrstelle selbst, sonst stimmten ihre
     * Depots nicht mehr mit dem Eigentumsregister überein.
     */
    public function isCustodian(State $state, string $entityId): bool
    {
        foreach ($this->custodians as [$custodian]) {
            if ($custodian($state) === $entityId) {
                return true;
            }
        }

        return false;
    }

    /** Wie `owners()`, aber mit den wirklichen Eigentümern verwahrter Anteile. @return list<array{owner_id: string, shares: int, percent: string}> */
    public function beneficiaries(State $state, string $companyId): array
    {
        $splits = [];
        foreach ($this->custodians as [$custodian, $split]) {
            $splits[$custodian($state)] = $split;
        }
        $shares = [];
        foreach ($this->owners($state, $companyId) as $owner) {
            $parts = isset($splits[$owner['owner_id']]) ? \array_filter($splits[$owner['owner_id']]($state, $companyId), static fn (int $count): bool => $count > 0) : [];
            $rest = $owner['shares'] - \array_sum($parts);
            if ($rest < 0) {
                [$parts, $rest] = [[], $owner['shares']];
            }
            foreach ($parts + ($rest > 0 ? [$owner['owner_id'] => 0] : []) as $id => $count) {
                $shares[$id] = ($shares[$id] ?? 0) + $count + ($id === $owner['owner_id'] ? $rest : 0);
            }
        }

        return self::shareList($shares);
    }

    public function sharesOf(State $state, string $companyId, string $ownerId): int
    {
        return (int)$this->node->db->value('SELECT shares FROM {wisim_share} WHERE state_id = ? AND company_id = ? AND owner_id = ?', [$state->id, $companyId, $ownerId]);
    }

    /** Beteiligungen eines oder mehrerer Teilnehmer. @return list<array<string, mixed>> */
    public function holdings(State $state, string ...$ownerIds): array
    {
        return $ownerIds === [] ? [] : $this->node->db->all('SELECT s.owner_id, s.company_id, s.shares, c.shares AS total, e.name FROM {wisim_share} s JOIN {wisim_company} c ON c.state_id = s.state_id AND c.entity_id = s.company_id JOIN {entity} e ON e.id = s.company_id WHERE s.state_id = ? AND s.owner_id IN (' . \implode(',', \array_fill(0, \count($ownerIds), '?')) . ') AND s.shares > 0 ORDER BY e.name', [$state->id, ...\array_values($ownerIds)]);
    }

    /**
     * Überträgt Anteile. Die Börse nutzt denselben Weg, etwa zu einer Verwahrstelle.
     *
     * @param string $key eindeutiger Schlüssel mit höchstens 100 Zeichen, Wiederholungen ändern nichts
     * @param string $toId auch Teilnehmer anderer Staaten
     */
    public function transferShares(State $state, string $companyId, string $fromId, string $toId, int $shares, string $key, string $text = '', string $actor = ''): bool
    {
        if ($shares < 1) {
            throw new UserError('Bitte gib mindestens einen Anteil an.', 'shares');
        }
        if ($fromId === $toId) {
            throw new UserError('Käufer und Verkäufer sind gleich.', 'to');
        }

        return $this->node->db->transaction(function () use ($state, $companyId, $fromId, $toId, $shares, $key, $text, $actor): bool {
            $this->node->db->lock('wisim:shares:' . $companyId);
            if ($this->node->db->value('SELECT 1 FROM {wisim_share_move} WHERE state_id = ? AND move_key = ?', [$state->id, $key]) !== null) {
                return false;
            }
            $have = $this->sharesOf($state, $companyId, $fromId);
            if ($have < $shares) {
                throw new UserError($this->node->entities()->name($fromId) . ' besitzt nur ' . \number_format($have, 0, ',', '.') . ' Anteile.', 'shares');
            }
            $this->setShares($state, $companyId, $fromId, $have - $shares);
            $this->setShares($state, $companyId, $toId, $this->sharesOf($state, $companyId, $toId) + $shares);
            $this->logShares($state, $companyId, $fromId, $toId, $shares, $key, $text, $actor);

            return true;
        });
    }

    /** Gibt neue Anteile aus, etwa bei einer Kapitalerhöhung. */
    public function issueShares(State $state, string $companyId, string $ownerId, int $shares, string $key, string $text = 'Kapitalerhöhung', string $actor = ''): bool
    {
        if ($shares < 1) {
            throw new UserError('Bitte gib mindestens einen Anteil an.', 'shares');
        }

        return $this->node->db->transaction(function () use ($state, $companyId, $ownerId, $shares, $key, $text, $actor): bool {
            $this->node->db->lock('wisim:shares:' . $companyId);
            if ($this->node->db->value('SELECT 1 FROM {wisim_share_move} WHERE state_id = ? AND move_key = ?', [$state->id, $key]) !== null) {
                return false;
            }
            $total = (int)$this->node->db->value('SELECT shares FROM {wisim_company} WHERE state_id = ? AND entity_id = ?', [$state->id, $companyId]);
            if ($shares > self::MOST_SHARES - $total) {
                throw new UserError('Ein Unternehmen kann höchstens ' . \number_format(self::MOST_SHARES, 0, ',', '.') . ' Anteile haben. Ausgegeben sind schon ' . \number_format($total, 0, ',', '.') . '.', 'shares');
            }
            $this->setShares($state, $companyId, $ownerId, $this->sharesOf($state, $companyId, $ownerId) + $shares);
            $this->node->db->run('UPDATE {wisim_company} SET shares = shares + ? WHERE state_id = ? AND entity_id = ?', [$shares, $state->id, $companyId]);
            $this->logShares($state, $companyId, null, $ownerId, $shares, $key, $text, $actor);

            return true;
        });
    }

    private function setShares(State $state, string $companyId, string $ownerId, int $shares): void
    {
        $key = ['state_id' => $state->id, 'company_id' => $companyId, 'owner_id' => $ownerId];
        $row = ['shares' => $shares, 'updated_at' => $this->node->clock->now()];
        if (!$this->node->db->insertIfMissing('wisim_share', $key + $row)) {
            $this->node->db->update('wisim_share', $row, $key);
        }
    }

    private function logShares(State $state, string $companyId, ?string $fromId, ?string $toId, int $shares, string $key, string $text, string $actor): void
    {
        $this->node->db->insert('wisim_share_move', [
            'state_id' => $state->id, 'move_key' => $key, 'company_id' => $companyId, 'from_id' => $fromId, 'to_id' => $toId, 'shares' => $shares, 'text' => \mb_substr($text, 0, 250), 'actor' => \mb_substr($actor, 0, 200), 'at' => $this->node->clock->now(),
        ]);
        $this->writeRegister($state, $companyId);
    }

    /** @return list<array<string, mixed>> */
    public function shareHistory(State $state, string $companyId, int $limit = 50): array
    {
        return $this->node->db->all("SELECT * FROM {wisim_share_move} WHERE state_id = ? AND company_id = ? ORDER BY id DESC LIMIT {$limit}", [$state->id, $companyId]);
    }

    /** Öffentlicher Auszug im Firmenregister. */
    private function writeRegister(State $state, string $companyId): void
    {
        $company = $this->find($state, $companyId);
        if ($company === null) {
            return;
        }
        $register = $this->node->registers()->ensure($state, self::REGISTER, 'Firmenregister', 'Unternehmen mit Zweck und Eigentümern.');
        $owners = \array_map(fn (array $o): string => '- ' . $this->node->entities()->name($o['owner_id']) . ': ' . \number_format($o['shares'], 0, ',', '.') . ' Anteile (' . \str_replace('.', ',', $o['percent']) . ' %)', $this->owners($state, $companyId));
        $this->node->registers()->put($state, $register, [
            'number' => $company['number'], 'title' => $company['name'], 'status' => $company['dissolved_at'] === null ? 'active' : 'ended', 'body' => \trim($company['purpose'] . "\n\n**Eigentümer**\n\n" . \implode("\n", $owners)),
            'data' => ['company' => $companyId, 'shares' => (int)$company['shares'], 'owners' => \array_map(static fn (array $o): array => ['id' => $o['owner_id'], 'shares' => $o['shares']], $this->owners($state, $companyId))],
            'source' => 'wisim:' . $companyId, 'effective_at' => (int)$company['founded_at'],
        ]);
    }
}
