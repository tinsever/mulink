<?php

declare(strict_types=1);

namespace MuLink\Bank;

use Brick\Math\BigDecimal;
use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Identity\Authority;
use MuLink\Events\Issuer;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Banken, ihre Regeln und der Vorgang `bank.account` für Kunden aus anderen Staaten.
 */
final class Banks
{
    /** Regeln einer Bank mit Vorgabe */
    private const CONFIG = ['autoApprove' => true, 'autoSettle' => false, 'clearingLimit' => '', 'overdraftLimit' => ''];

    /** @var array<string, array{title: string, default: bool, module: string}> */
    private array $rules = [];

    public function __construct(private readonly Node $node, private readonly Bank $bank)
    {
    }

    public function register(): void
    {
        $this->node->cases()->prepare('bank.account', $this->prepare(...));
        $this->node->cases()->guard('bank.account', $this->guard(...));
        $this->node->cases()->effect('bank.account', $this->effect(...));
    }

    /** Eine weitere Regel, die jede Bank für sich ein- oder ausschaltet. Sie erscheint, solange das Modul eingeschaltet ist. */
    public function rule(string $key, string $title, bool $default, string $module): void
    {
        $this->rules[$key] = ['title' => $title, 'default' => $default, 'module' => $module];
    }

    /** @return array<string, string> Schlüssel in `config` → Bezeichnung */
    public function rules(State $state): array
    {
        return \array_map(static fn (array $r): string => $r['title'], \array_filter($this->rules, fn (array $r): bool => $this->node->modules()->isActive($state, $r['module'])));
    }

    /** @return array<string, mixed> */
    private function config(mixed $stored): array
    {
        return Codec::stored($stored) + self::CONFIG + \array_map(static fn (array $r): bool => $r['default'], $this->rules);
    }

    /** Macht einen Teilnehmer zur Bank. */
    public function create(State $state, Entity $entity, bool $central = false): void
    {
        if ($entity->stateId !== $state->id || !\in_array($entity->kind, ['bank', 'institution', 'company'], true)) {
            throw new UserError('Bank kann eine Bank, Behörde oder Firma des eigenen Staates sein.', 'entity');
        }
        if ($central && $this->central($state) !== null) {
            throw new UserError('Es gibt schon eine Zentralbank.', 'central');
        }
        $letters = (string)\preg_replace('/[^A-Z]/', '', \strtoupper(\str_replace(['ä', 'ö', 'ü', 'ß', 'Ä', 'Ö', 'Ü'], ['a', 'o', 'u', 's', 'A', 'O', 'U'], $entity->name)));
        $this->node->db->insertIfMissing('bank_bank', [
            'state_id' => $state->id, 'entity_id' => $entity->id, 'code' => \str_pad(\substr($letters, 0, 4), 4, 'X'), 'central' => $central, 'active' => true, 'config' => '{}', 'created_at' => $this->node->clock->now(),
        ]);
    }

    /** @return list<array<string, mixed>> mit `entity` und `config` */
    public function all(State $state, bool $onlyActive = false): array
    {
        $rows = $this->node->db->all('SELECT * FROM {bank_bank} WHERE state_id = ?' . ($onlyActive ? ' AND active = 1' : '') . ' ORDER BY central DESC, created_at, entity_id', [$state->id]);
        $entities = \array_column($this->node->db->all('SELECT * FROM {entity} WHERE id IN (SELECT entity_id FROM {bank_bank} WHERE state_id = ?)', [$state->id]), null, 'id');
        foreach ($rows as &$row) {
            $row['config'] = $this->config($row['config']);
            $row['entity'] = Entity::fromRow($entities[$row['entity_id']], $state->address);
        }

        return $rows;
    }

    /** Zahl der offenen Kundenkonten je Bank. @return array<string, int> */
    public function customers(State $state): array
    {
        $kinds = "'" . \implode("', '", $this->bank->kinds()->customers()) . "'";

        return \array_map(\intval(...), \array_column($this->node->db->all("SELECT bank_id, COUNT(*) AS n FROM {bank_account} WHERE state_id = ? AND status = 'active' AND kind IN ({$kinds}) GROUP BY bank_id", [$state->id]), 'n', 'bank_id'));
    }

    /** @return array<string, mixed>|null */
    public function find(State $state, string $entityId): ?array
    {
        $row = $this->node->db->one('SELECT * FROM {bank_bank} WHERE state_id = ? AND entity_id = ?', [$state->id, $entityId]);
        if ($row !== null) {
            $row['config'] = $this->config($row['config']);
        }

        return $row;
    }

    public function central(State $state): ?Entity
    {
        $id = $this->node->db->value('SELECT entity_id FROM {bank_bank} WHERE state_id = ? AND central = 1', [$state->id]);

        return $id === null ? null : $this->node->entities()->findLocal($id);
    }

    /** @param array<string, mixed> $config */
    public function configure(State $state, string $entityId, array $config, bool $active): void
    {
        foreach (['clearingLimit', 'overdraftLimit'] as $field) {
            if (($config[$field] ?? '') !== '' && Num::of($config[$field])->isNegative()) {
                throw new UserError('Das Limit darf nicht negativ sein.', $field);
            }
        }
        $this->node->db->update('bank_bank', ['config' => $config, 'active' => $active], ['state_id' => $state->id, 'entity_id' => $entityId]);
    }

    /** Übergibt die Aufgabe der Zentralbank. */
    public function setCentral(State $state, string $entityId): void
    {
        $this->node->db->transaction(function () use ($state, $entityId): void {
            $this->node->db->update('bank_bank', ['central' => false], ['state_id' => $state->id]);
            $this->node->db->update('bank_bank', ['central' => true, 'active' => true], ['state_id' => $state->id, 'entity_id' => $entityId]);
        });
    }

    /** Konto für einen Teilnehmer. Mit leerer Währung gilt die Hauptwährung. */
    public function openAccount(State $state, string $bankId, Entity $holder, string $kind = 'current', string $asset = '', string $title = '', ?string $caseId = null): Account
    {
        $bank = $this->find($state, $bankId);
        if ($bank === null || !$bank['active']) {
            throw new UserError('Diese Bank eröffnet derzeit keine Konten.', 'bank');
        }
        if (!isset($this->bank->requestable($state)[$kind])) {
            throw new UserError('Diese Art von Konto gibt es hier nicht.', 'kind');
        }
        $asset = $asset ?: $this->bank->currencies()->main($state);
        if ($asset === '' || $this->bank->currencies()->find($state, $asset) === null) {
            throw new UserError('Diese Währung ist hier nicht bekannt.', 'currency');
        }
        if ($holder->status !== 'active') {
            throw new UserError("{$holder->name} ist nicht aktiv.", 'holder');
        }

        return $this->bank->ledger()->open($state, $bankId, $holder->id, $kind, $asset, ['title' => \trim($title), 'case' => $caseId]);
    }

    /** Geschäftskonto einer Bank bei sich selbst. Dort liegt ihr eigenes Geld. */
    public function openTill(State $state, Entity $bank): Account
    {
        $asset = $this->bank->currencies()->main($state);
        if ($asset === '') {
            throw new UserError('Lege zuerst eine Währung an.');
        }

        return $this->node->db->transaction(function () use ($state, $bank, $asset): Account {
            $this->node->db->lock("bank:till:{$bank->id}");

            return $this->bank->ledger()->primary($state, $bank->id) ?? $this->bank->ledger()->open($state, $bank->id, $bank->id, 'current', $asset, ['title' => 'Geschäftskonto']);
        });
    }

    /**
     * Konto eines Mitglieds, solange Figuren von selbst entstehen: Es öffnet sich beim ersten Gebrauch, mit dem Startguthaben.
     *
     * @return Account|null null: Hier eröffnet jeder sein Konto selbst
     */
    public function welcome(State $state, Entity $member): ?Account
    {
        $central = $this->central($state);
        if ($central === null || $member->kind !== 'person' || $member->stateId !== $state->id || !$this->bank->keeper()->isBuiltin($state) || !$this->node->members()->isAutomatic($state)) {
            return null;
        }
        // Auch ein geschlossenes Konto zählt: Wer eines hatte, bekommt kein zweites mit neuem Startguthaben.
        $known = $this->bank->ledger()->accounts($state, ['holders' => [$member->id], 'kinds' => ['current']]);
        if ($known !== []) {
            return $this->bank->ledger()->receiving($state, $member->id);
        }

        return $this->node->db->transaction(function () use ($state, $member, $central): Account {
            $this->node->db->lock("bank:welcome:{$member->id}");
            $known = $this->bank->ledger()->receiving($state, $member->id);
            if ($known !== null) {
                return $known;
            }
            $account = $this->openAccount($state, $central->id, $member);
            $money = $this->bank->setting($state, 'startMoney');
            // Das Startguthaben gibt es je Konto im Forum nur einmal, auch wenn jemand mehrere Figuren führt.
            $owner = $this->node->entities()->accountsOf($member->id)[0] ?? '';
            $key = 'start:' . \substr(\hash('sha256', "{$state->id}:{$owner}"), 0, 32);
            if ($owner !== '' && Num::of($money)->isPositive() && $this->bank->ledger()->transaction($state, 'issue:' . $key) === null) {
                $this->bank->currencies()->issue($state, Actor::system('Bank'), $account->currency, $account->number, $money, 'Startguthaben', $key);
            }

            return $account;
        });
    }

    /** Bank in einem Partnerland, die Geld für diesen Empfänger annimmt. */
    public function bankOf(State $state, Entity $payee): ?string
    {
        try {
            foreach ($this->node->offers()->remote($payee->stateId) as $offer) {
                if ($offer['type'] === 'bank.account') {
                    return $offer['institution']['id'];
                }
            }
        } catch (ProtocolError) {
            // Gerade nicht erreichbar. Vielleicht ist die Bank schon bekannt.
        }

        return $this->inState($state, $payee->stateId)['id'] ?? null;
    }

    /** Hat bei dieser Bank jemand ein Amt mit dieser Befugnis? */
    public function isStaffed(State $state, string $bankId, string $scope): bool
    {
        return Entity::stateOf($bankId) !== $state->id || $this->node->authority()->holdersOf($bankId, $scope) !== [];
    }

    /** Banken des Staates, bei denen jemand dieses Amt hat. @return list<string> */
    public function staffed(State $state, string $scope): array
    {
        $now = $this->node->clock->now();
        $rows = $this->node->db->all(
            'SELECT principal_id, scopes FROM {mandate} WHERE principal_id IN (SELECT entity_id FROM {bank_bank} WHERE state_id = ?) AND ended_at IS NULL AND since <= ? AND (until IS NULL OR until >= ?)',
            [$state->id, $now, $now]
        );

        return \array_values(\array_unique(\array_column(\array_filter($rows, static fn (array $r): bool => Authority::covers(Codec::stored($r['scopes']), $scope)), 'principal_id')));
    }

    /** Sagt den Betreibern, dass ein Antrag bei einer Bank liegt, für die niemand handeln kann. */
    public function reportUnstaffed(State $state, CaseFile $case, string $action): void
    {
        $bank = $case->party('bank');
        if (!$this->isStaffed($state, $bank['id'], $case->definition->scope($action))) {
            $this->node->notifications()->operators($state->id, "{$bank['name']}: Kein Amt ist besetzt", "Ein Antrag liegt dort, und niemand kann ihn bearbeiten. Antragsteller: {$case->party('customer')['name']}. Bitte besetze ein Amt bei dieser Bank.", 'behoerden/' . $bank['id']);
        }
    }

    /**
     * Eine Bank in einem anderen Staat, bei der ein Konto möglich ist: die, bei der schon eines besteht, sonst die Zentralbank,
     * die dort die Kurse veröffentlicht. null: keine bekannt
     *
     * @param list<string> $holders
     * @return array{id: string, name: string}|null
     */
    public function inState(State $state, string $stateId, array $holders = []): ?array
    {
        foreach ($holders === [] ? [] : $this->abroad($state, $holders) as $case) {
            if ($case->party('bank')['state'] === $stateId) {
                return ['id' => $case->partyId('bank'), 'name' => $case->party('bank')['name']];
            }
        }
        $source = \array_values(\array_filter($this->node->events()->list($state, ['topic' => 'economy.rate', 'origin' => $stateId], 20), Issuer::isValid(...)))[0]['source'] ?? null;

        return \is_array($source) && Entity::isId($source['id'] ?? null) && Entity::stateOf($source['id']) === $stateId ? ['id' => $source['id'], 'name' => (string)($source['name'] ?? '')] : null;
    }

    /**
     * Grundeinrichtung in einem Schritt: Währung, Zentralbank mit Geschäftskonto, Staatskasse und Anfangsgeld.
     *
     * @param array{code: string, name: string, decimals: int, bank: string, treasury: string, step: string, account?: string} $setup
     *        bank: Name einer neuen Zentralbank oder Kennung einer vorhandenen Einrichtung, treasury: Anfangsgeld,
     *        account: Nummer der Staatskasse, wenn es sie schon gibt
     * @return Account die Staatskasse
     */
    public function setUp(State $state, Actor $actor, array $setup): Account
    {
        $treasury = $this->node->db->transaction(function () use ($state, $actor, $setup): Account {
            $this->node->db->lock("bank:setup:{$state->id}");
            $asset = $this->bank->currencies()->main($state) ?: $this->bank->currencies()->define($state, $setup['code'], $setup['name'], $setup['decimals']);
            $central = $this->central($state);
            if ($central === null) {
                $central = Entity::isId($setup['bank']) ? $this->node->entities()->local($setup['bank']) : $this->node->entities()->create($state, 'institution', $setup['bank']);
                $this->create($state, $central);
                $this->setCentral($state, $central->id);
            }
            $treasury = $this->bank->ledger()->find($state, $setup['account'] ?? '') ?? $this->bank->ledger()->primary($state, $state->entityId())
                ?? $this->openAccount($state, $central->id, $this->node->entities()->local($state->entityId()), title: 'Staatskasse');
            if ($this->bank->ledger()->primary($state, $central->id) === null) {
                $this->openTill($state, $central);
            }
            if (Num::of($setup['treasury'])->isPositive()) {
                $this->bank->currencies()->issue($state, $actor, $asset, $treasury->number, $setup['treasury'], 'Anfangsgeld', "{$setup['step']}:treasury");
            }
            $this->bank->soon($state, 'publish-rates', ['base' => $asset]);

            return $treasury;
        });
        $this->node->flush();

        return $treasury;
    }

    /** Verrechnungskonto mit einer Partnerbank. Positiv: wir schulden, negativ: wir haben zu bekommen. */
    public function clearing(State $state, string $bankId, string $partnerId): Account
    {
        $known = $this->bank->ledger()->accounts($state, ['bank' => $bankId, 'kinds' => ['clearing'], 'partner' => $partnerId])[0] ?? null;

        return $known ?? $this->bank->ledger()->internal($state, $bankId, 'clearing', $partnerId);
    }

    /**
     * So viel dürfen alle Banken eines Partnerstaates zusammen einer eigenen Bank je Währung schulden. Es gilt die höchste
     * Grenze, die für eine von ihnen eingestellt ist, ohne eine solche die Grenze der Bank.
     */
    public function partnerLimit(State $state, string $bankId, string $partnerStateId): string
    {
        $limits = [];
        foreach ($this->node->db->all("SELECT partner_id, credit_limit FROM {bank_account} WHERE state_id = ? AND bank_id = ? AND kind = 'clearing' AND credit_limit IS NOT NULL", [$state->id, $bankId]) as $row) {
            if (Entity::stateOf($row['partner_id']) === $partnerStateId) {
                $limits[] = Num::of($row['credit_limit']);
            }
        }
        if ($limits !== []) {
            return Num::plain(Num::max(...$limits));
        }
        $limit = $this->find($state, $bankId)['config']['clearingLimit'] ?? '';

        return Num::plain($limit !== '' ? $limit : (string)$this->bank->setting($state, 'clearingLimit'));
    }

    /**
     * Wie weit eine Bank ihre Kunden zusammen ins Minus lassen darf und wie viel davon vergeben ist, in der Hauptwährung.
     * Jede Überziehung schafft Geld, deshalb setzt den Rahmen die Zentralbank.
     *
     * @return array{frame: string, granted: string, used: string}
     */
    public function overdrafts(State $state, string $bankId, string $except = ''): array
    {
        $own = $this->find($state, $bankId)['config']['overdraftLimit'] ?? '';
        $accounts = \array_values(\array_filter(
            $this->bank->ledger()->accounts($state, ['bank' => $bankId, 'kinds' => $this->bank->kinds()->with(static fn (Kind $k): bool => $k->overdraft)]),
            static fn (Account $a): bool => $a->status !== 'closed' && $a->number !== $except && Num::of($a->creditLimit ?? '0')->isPositive()
        ));
        $balances = $this->bank->ledger()->many($state, $accounts);
        $granted = $used = BigDecimal::zero();
        foreach ($accounts as $account) {
            $granted = $granted->plus($this->overdraftValue($state, $account, (string)$account->creditLimit));
            $amount = Num::of($balances[$account->number]['amount']);
            $used = $amount->isNegative() ? $used->plus($this->overdraftValue($state, $account, Num::plain($amount->abs()))) : $used;
        }

        return ['frame' => Num::plain($own !== '' ? $own : (string)$this->bank->setting($state, 'overdraftLimit')), 'granted' => Num::plain($granted), 'used' => Num::plain($used)];
    }

    /** Ohne Kurs zählt der Betrag, wie er ist. */
    private function overdraftValue(State $state, Account $account, string $amount): BigDecimal
    {
        return Num::of($this->bank->currencies()->inMain($state, $amount, $account->currency) ?? $amount);
    }

    /**
     * Erlaubt einem Girokonto ein Minus. Damit entsteht neues Geld. Der Bank selbst erlaubt es nur die Zentralbank, ihren
     * Kunden darf die Bank es bis zu ihrem Rahmen erlauben. Senken geht immer.
     *
     * @param bool $central ob die Zentralbank entscheidet
     */
    public function grantOverdraft(State $state, string $number, string $limit, bool $central): void
    {
        $this->node->db->transaction(function () use ($state, $number, $limit, $central): void {
            $account = $this->bank->ledger()->get($state, $number);
            $this->node->db->lock("bank:overdraft:{$account->bankId}");
            $account = $this->bank->ledger()->get($state, $number);
            if (!$central && Num::of($limit)->isGreaterThan(Num::of($account->creditLimit ?? '0'))) {
                if ($this->find($state, $account->holderId) !== null) {
                    throw new UserError('Dieses Konto gehört einer Bank. Ins Minus lassen darf es nur die Zentralbank.', 'limit');
                }
                $now = $this->overdrafts($state, $account->bankId, $account->number);
                if (Num::of($now['granted'])->plus($this->overdraftValue($state, $account, $limit))->isGreaterThan(Num::of($now['frame']))) {
                    $free = Num::max(Num::of($now['frame'])->minus(Num::of($now['granted'])), BigDecimal::zero());
                    throw new UserError('Damit vergibt die Bank mehr Überziehungen, als die Zentralbank erlaubt. Für dieses Konto sind höchstens ' . \str_replace('.', ',', Num::plain($free)) . ' möglich.', 'limit');
                }
            }
            $this->bank->ledger()->setLimit($state, $number, $limit);
        });
    }

    /**
     * Mehr als die Vorgabe des Staates darf eine Bank ihren Partnern nur mit der Zentralbank zutrauen: Zahlt ein Partner nie,
     * ist das gutgeschriebene Geld trotzdem im Umlauf.
     *
     * @param string $limit gewünschte Grenze, @param string $before bisherige
     */
    public function assertTrust(State $state, string $limit, string $before, bool $central, string $field): void
    {
        $default = (string)$this->bank->setting($state, 'clearingLimit');
        if (!$central && $limit !== '' && Num::of($limit)->isGreaterThan(Num::max(Num::of($default), Num::of($before === '' ? '0' : $before)))) {
            throw new UserError('Mehr als die Vorgabe des Staates (' . \str_replace('.', ',', $default) . ') erlaubt nur die Zentralbank.', $field);
        }
    }

    /** @return list<Account> Verrechnungskonten mit allen Banken eines Staates */
    private function partnerAccounts(State $state, string $bankId, string $partnerStateId): array
    {
        return \array_values(\array_filter($this->bank->ledger()->accounts($state, ['bank' => $bankId, 'kinds' => ['clearing']]), static fn (Account $a): bool => Entity::stateOf($a->partnerId) === $partnerStateId));
    }

    /**
     * Prüft, ob ein Partnerstaat noch so viel mehr schulden darf. Sein Staat meldet Banken nach Belieben an, deshalb zählen
     * alle zusammen. Die Sperre gilt bis zum Ende der Transaktion, in der danach vorgemerkt oder gebucht wird.
     */
    public function assertPartnerLimit(State $state, string $bankId, string $partnerId, string $asset, string|BigDecimal $amount): void
    {
        $partnerState = Entity::stateOf($partnerId);
        if ($partnerState === $state->id) {
            return;
        }
        $this->node->db->lock("bank:partner:{$state->id}:{$partnerState}");
        $claim = Num::of($amount);
        $accounts = $this->partnerAccounts($state, $bankId, $partnerState);
        foreach ($accounts as $account) {
            if ($account->partnerId === $partnerId && !$this->bank->ledger()->covers($state, $account->number, $asset, $claim)) {
                throw new ProtocolError('limit_exceeded', 'Das Verrechnungslimit für diese Partnerbank ist ausgeschöpft. Die Banken müssen erst ihre offenen Beträge ausgleichen.');
            }
        }
        $limit = $this->partnerLimit($state, $bankId, $partnerState);
        foreach ($accounts as $account) {
            $balance = $this->bank->ledger()->balance($state, $account->number, $asset);
            $owed = Num::of($balance['held'])->minus(Num::of($balance['amount']));
            $claim = $owed->isPositive() ? $claim->plus($owed) : $claim;
        }
        if ($claim->isGreaterThan(Num::of($limit))) {
            throw new ProtocolError('limit_exceeded', 'Das Verrechnungslimit für diesen Staat ist ausgeschöpft. Die Banken müssen erst ihre offenen Beträge ausgleichen.');
        }
    }

    /**
     * Konten, die eigene Teilnehmer bei fremden Banken haben.
     *
     * @param list<string> $entityIds
     * @return list<CaseFile>
     */
    public function abroad(State $state, array $entityIds): array
    {
        return \array_values(\array_filter(
            $this->node->cases()->list($state, ['type' => 'bank.account', 'status' => 'active', 'entities' => $entityIds], 200),
            static fn (CaseFile $c): bool => $c->party('customer')['state'] === $state->id && $c->party('bank')['state'] !== $state->id && \in_array($c->partyId('customer'), $entityIds, true)
        ));
    }

    // Vorgang bank.account

    private function runs(State $state, string $bankId): bool
    {
        return $this->bank->keepsBooks($state) && $this->find($state, $bankId) !== null;
    }

    /** @param array<string, mixed> $step @return array<string, mixed> */
    private function prepare(State $state, ?CaseFile $case, array $step): array
    {
        $data = $step['data'];
        if ($step['action'] === 'open') {
            $this->bank->assertAllowed($state, [$step['parties']['customer'][0], $step['parties']['bank'][0]]);
            $data['currency'] = \strtoupper(\trim((string)($data['currency'] ?? '')));
        } elseif ($step['action'] === 'approve' && ($data['accountNumber'] ?? '') === '' && $case !== null && $this->runs($state, $case->partyId('bank'))) {
            $holder = $this->node->entities()->find($case->partyId('customer')) ?? $this->node->entities()->resolve($case->partyId('customer'));
            $data['accountNumber'] = $this->openAccount($state, $case->partyId('bank'), $holder, (string)$case->value('accountKind', 'current'), $this->requestedCurrency($state, $case), (string)$case->value('purpose', ''), $case->id)->formatted();
        } elseif ($step['action'] === 'statement' && $case !== null) {
            $account = $this->ledgerAccount($state, $case);
            if ($account !== null && !isset($data['balances'])) {
                $data = $this->statement($state, $account, (string)($data['periodFrom'] ?? $case->value('requestedFrom', '')), (string)($data['periodTo'] ?? $case->value('requestedTo', '')));
            }
        }

        return $data;
    }

    private function requestedCurrency(State $state, CaseFile $case): string
    {
        $code = (string)$case->value('currency', '');
        if ($code === '') {
            return $this->bank->currencies()->main($state);
        }
        $all = $this->bank->currencies()->all($state);
        foreach ([$state->id, $case->party('customer')['state']] as $issuer) {
            if (isset($all[$code . '@' . $issuer])) {
                return $code . '@' . $issuer;
            }
        }

        return $code . '@unbekannt';
    }

    private function ledgerAccount(State $state, CaseFile $case): ?Account
    {
        $account = $this->bank->keeper()->isApp($state) ? null : $this->bank->ledger()->find($state, (string)$case->value('accountNumber', ''));

        return $account !== null && $account->caseId === $case->id ? $account : null;
    }

    /** @return array<string, mixed> Felder der Aktion `statement` */
    public function statement(State $state, Account $account, string $from = '', string $to = ''): array
    {
        $days = $this->bank->days();
        $today = $days->day($this->node->clock->now());
        $to = $to === '' || $to > $today ? $today : $to;
        $from = $from === '' || $from > $to ? Days::addDays($to, -30) : $from;
        $start = $days->dayStart($from);
        $end = $days->dayStart(Days::addDays($to, 1));
        $ledger = $this->bank->ledger();
        $balances = [];
        foreach (\array_keys($ledger->balances($state, $account->number)) as $asset) {
            [$code, $issuer] = Money::parts($asset);
            $balances[] = ['asset' => $code] + ($issuer === '' ? [] : ['issuer' => $issuer]) + ['opening' => $ledger->balanceAt($state, $account->number, $asset, $start), 'closing' => $ledger->balanceAt($state, $account->number, $asset, $end)];
        }
        $entries = [];
        $rows = $ledger->statement($state, $account->number, ['from' => $start, 'to' => $end - 1], 200);
        $others = $this->bank->payments()->counterparties($state, $rows);
        foreach ($rows as $i => $row) {
            [$code, $issuer] = Money::parts($row['asset']);
            $entries[] = ['date' => $days->day((int)$row['at']), 'text' => \mb_substr($row['text'], 0, 200), 'counterparty' => \mb_substr($others[$i], 0, 120), 'amount' => $row['amount'], 'asset' => $code] + ($issuer === '' ? [] : ['issuer' => $issuer]);
        }

        return \array_filter(['periodFrom' => $from, 'periodTo' => $to, 'balances' => $balances, 'entries' => \array_reverse($entries)]);
    }

    /** @param array<string, mixed> $step */
    private function guard(State $state, ?CaseFile $case, array $step): void
    {
        if ($step['action'] === 'open') {
            $bank = $step['parties']['bank'][0];
            $this->bank->assertAllowed($state, [$step['parties']['customer'][0], $bank], true);
            if ($this->bank->keepsBooks($state) && ($this->find($state, $bank['id'])['active'] ?? 1) == 0) {
                throw new ProtocolError('rejected_by_policy', "{$bank['name']} eröffnet derzeit keine Konten.");
            }
        } elseif ($step['action'] === 'close' && $step['role'] === 'customer' && $this->bank->keeper()->isApp($state)) {
            // Ob das Konto leer ist, weiß nur die App.
            throw new ProtocolError('conflict', "Die Konten von {$case?->party('bank')['name']} führt eine eigene Bank-App. Nur die Bank kann das Konto schließen. Bitte wende dich an sie: {$this->bank->keeper()->address($state)}");
        } elseif ($step['action'] === 'close') {
            $account = $this->ledgerAccount($state, $case);
            if ($account !== null && $account->status !== 'closed') {
                $this->bank->ledger()->setStatus($state, $account->number, 'closed');
            }
        }
    }

    /** @param array<string, mixed> $entry */
    private function effect(State $state, CaseFile $case, array $entry): void
    {
        $bankId = $case->partyId('bank');
        if ($case->party('bank')['state'] !== $state->id || !$this->runs($state, $bankId)) {
            return;
        }
        if ($entry['action'] === 'open' && $this->find($state, $bankId)['config']['autoApprove']) {
            $this->bank->soon($state, 'account-approve', ['case' => $case->id]);
        } elseif ($entry['action'] === 'open') {
            $this->reportUnstaffed($state, $case, 'approve');
        } elseif ($entry['action'] === 'requestStatement') {
            $this->bank->soon($state, 'account-statement', ['case' => $case->id, 'seq' => $entry['seq']]);
        }
    }

    /** @param array<string, mixed> $p */
    public function approveSoon(State $state, array $p): void
    {
        $case = $this->node->cases()->find($state, $p['case']);
        if ($case !== null && $case->status === 'applied') {
            try {
                $this->node->cases()->act($state, $case->id, Actor::system('Kontoeröffnung'), $case->partyId('bank'), 'approve');
            } catch (UserError $e) {
                $this->node->cases()->act($state, $case->id, Actor::system('Kontoeröffnung'), $case->partyId('bank'), 'refuse', ['reason' => $e->getMessage()]);
            }
        }
    }

    /** @param array<string, mixed> $p */
    public function statementSoon(State $state, array $p): void
    {
        $case = $this->node->cases()->find($state, $p['case']);
        if ($case !== null && $case->status === 'active' && $this->ledgerAccount($state, $case) !== null) {
            $this->node->cases()->act($state, $case->id, Actor::system('Kontoführung'), $case->partyId('bank'), 'statement', [], Bank::stepId("statement:{$case->id}:{$p['seq']}"));
        }
    }
}
