<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use MuLink\Apps\Paging;
use MuLink\Apps\Route;
use MuLink\Apps\Shape;
use MuLink\Bank\Input;
use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Pfade unter `wisim/…` für eigene Anwendungen. Eine Anwendung sieht und tut nur, was ihre Figur darf.
 */
final class Api
{
    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    public function register(): void
    {
        $this->node->api()->extend($this->add(...));
    }

    private function add(\MuLink\Apps\Api $api): void
    {
        $list = Paging::input(null, 1000);
        $currency = ['currency!' => Shape::text('Währungskürzel'), 'issuer!' => Shape::text('Staat, der sie ausgibt')];
        $step = Shape::uuid('Eigene Kennung. Mit derselben wirkt eine Wiederholung nicht noch einmal.');
        $money = static fn (string $text): array => Shape::object(['amount!' => Shape::decimal('Betrag als Text, etwa "12.50"')] + $currency, $text);
        $thaler = ['amount' => '12.50', 'currency' => 'SOR', 'issuer' => 'mn_izspmjwf7on7r6ngphovvs6fzua3epbq'];
        $api->schema('WisimLoan', Shape::object([
            'id!' => Shape::uuid('Zugleich die Kennung des Vorgangs'), 'status!' => Shape::text(), 'pending!' => Shape::flag(), 'customer!' => Shape::text(), 'bank!' => Shape::text(), 'purpose!' => Shape::text(), 'nextDue' => Shape::nullable(Shape::text('Nächste Fälligkeit')),
            'outstanding' => Shape::text('Restschuld'), 'due' => Shape::text('Jetzt fällig'), 'overdue' => Shape::text('Überfällig'), 'payoff' => Shape::text('Betrag zum Ablösen'), 'fees' => Shape::text('Gebühren'),
        ]));

        $this->get($api, 'wisim', fn (State $state): array => $this->overview($state), new Route(
            'Überblick',
            'Welche Bereiche der Wirtschaft eingeschaltet sind, die Hauptwährung, die Banken und die Warengruppen.',
            output: Shape::object(['areas!' => Shape::list(Shape::text(), 'Eingeschaltete Bereiche'), 'currency!' => Shape::nullable(Shape::object($currency + ['decimals!' => Shape::integer('Nachkommastellen')])), 'banks!' => Shape::list(Shape::object([]), 'Banken im Staat'), 'categories!' => ['description' => 'Warengruppen']]),
        ));
        $this->get($api, 'wisim/stock', $this->stock(...), new Route(
            'Lagerbestände',
            'Waren in den Lagern der eigenen Teilnehmer.',
            ['holder' => Shape::text('Nur dieser Teilnehmer, als Kennung')] + $list,
            Shape::page('stock', Shape::object(['holder!' => Shape::text(), 'good!' => Shape::text('Kennung der Ware'), 'name!' => Shape::text(), 'unit!' => Shape::text(), 'quantity!' => Shape::decimal(), 'reserved!' => Shape::decimal('Davon vorgemerkt'), 'available!' => Shape::decimal('Davon verfügbar')])),
            'wisim.stock',
        ));
        $this->get($api, 'wisim/goods', fn (State $state, Actor $actor, Request $request): array => Paging::from($request, null, 1000)->cut('goods', $this->wisim->goods()->all($state, ['category' => $request->query('category'), 'search' => $request->query('q')]), self::good(...)), new Route(
            'Warenkatalog',
            'Alle Waren und Dienste, die es in diesem Staat gibt.',
            ['q' => Shape::text('Teil des Namens'), 'category' => Shape::text('Nur diese Warengruppe')] + $list,
            Shape::page('goods', Shape::object(['id!' => Shape::text(), 'name!' => Shape::text(), 'unit!' => Shape::text(), 'category!' => Shape::text(), 'origin!' => Shape::nullable(Shape::text()), 'service!' => Shape::flag('Dienst statt Ware?'), 'description!' => Shape::text()])),
            example: ['q' => 'Bier'],
        ));
        $this->get($api, 'wisim/offers', $this->offers(...), new Route(
            'Marktplatz',
            'Angebote aus dem eigenen Staat und von Partnern.',
            ['q' => Shape::text('Suche in Name, Verkäufer und Beschreibung'), 'category' => Shape::text('Nur diese Warengruppe'), 'state' => Shape::text('Nur aus diesem Staat, als Kennung'), 'seller' => Shape::text('Nur dieser Verkäufer, als Kennung')] + $list,
            Shape::page('offers', Shape::object(['seller!' => Shape::text('Kennung des Verkäufers'), 'state!' => Shape::text(), 'product!' => Shape::text('Kennung der Ware'), 'name!' => Shape::text(), 'unit!' => Shape::text(), 'unitPrice!' => Shape::object([], 'Geldbetrag'), 'time!' => Shape::time()])),
            example: ['q' => 'Bier'],
        ));
        $this->get($api, 'wisim/loans', $this->loans(...), new Route('Kredite', 'Kredite, in denen die Anwendung den Kunden oder die Bank vertritt, höchstens 200.', $list, Shape::page('loans', Shape::ref('WisimLoan')), 'bank.view', 'beim Kunden oder wisim.bank bei der Bank'));
        $loan = ['id' => 'Kennung des Kredits'];
        $this->get($api, 'wisim/loans/{id}', $this->loans(...), new Route('Ein Kredit', 'Stand und Tilgungsplan eines Kredits.', output: Shape::ref('WisimLoan'), scope: 'bank.view', scopeNote: 'beim Kunden oder wisim.bank bei der Bank', params: $loan));
        $this->get($api, 'wisim/statistics', fn (State $state, Actor $actor, Request $request): array => ['days' => $this->wisim->statistics()->series($state, Input::number($request, 'days', 30, 1, 366))], new Route(
            'Statistik',
            'Tageswerte der Volkswirtschaft, der älteste Tag zuerst.',
            ['days' => Shape::integer('So viele Zeilen, ohne Angabe 30', 1, 366)],
            Shape::object(['days!' => Shape::list(Shape::object(['day!' => Shape::date(), 'asset!' => Shape::text('Währung')]), 'Ein Eintrag je Tag')]),
        ));

        $this->post($api, 'wisim/offers', fn (State $state, Actor $actor, Request $request): array => $this->setOffer($state, $actor, $request->json()), new Route(
            'Ware anbieten',
            'Legt ein Angebot an oder ändert das vorhandene für dieselbe Ware. Was fehlt, bleibt, wie es war.',
            [
                'seller!' => Shape::text('Kennung des Verkäufers'), 'good!' => Shape::text('Kennung der Ware'), 'price!' => $money('Preis je Einheit'), 'description' => Shape::text('Beschreibung'), 'minQuantity' => Shape::decimal('Mindestmenge als Text'), 'available' => Shape::decimal('Verfügbare Menge als Text'),
                'deliveryDays' => Shape::integer('Lieferzeit in Tagen', 0), 'export' => Shape::flag('Auch für andere Staaten?'), 'active' => Shape::flag('Wird angeboten?'),
            ],
            Shape::object(['offer!' => Shape::text('Kennung des Angebots')]),
            'wisim.offer',
            'beim Verkäufer',
            example: ['seller' => 'mn_izspmjwf7on7r6ngphovvs6fzua3epbq.brauerei', 'good' => 'bier', 'price' => $thaler],
        ));
        $this->post($api, 'wisim/stock', fn (State $state, Actor $actor, Request $request): array => $this->move($state, $actor, $request->json()), new Route(
            'Lagerbewegung buchen',
            'Bucht einen Zugang oder Abgang. Zugänge ohne Beleg bucht nur die Lagerführung des Staates.',
            ['holder!' => Shape::text('Kennung des Teilnehmers mit dem Lager'), 'good!' => Shape::text('Kennung der Ware'), 'quantity!' => Shape::decimal('Menge als Text, bei einem Abgang negativ'), 'text!' => Shape::text('Grund'), 'step!' => $step],
            Shape::object(['new!' => Shape::flag('false: Diese Bewegung war schon gebucht'), 'level!' => ['description' => 'Bestand danach']]),
            'wisim.stock',
            example: ['holder' => 'mn_izspmjwf7on7r6ngphovvs6fzua3epbq.brauerei', 'good' => 'bier', 'quantity' => '-3', 'text' => 'Verkostung', 'step' => '6e2a7c1d-4b8f-4e0a-8c39-5d1f7b9a0c66'],
        ));
        $this->post($api, 'wisim/goods', fn (State $state, Actor $actor, Request $request): array => $this->addGood($state, $actor, $request->json()), new Route(
            'Ware anlegen',
            'Nimmt eine neue Ware oder einen Dienst in den Katalog auf.',
            ['name!' => Shape::text('Name'), 'unit!' => Shape::text('Einheit, etwa Kiste'), 'category' => Shape::text('Warengruppe aus dem Überblick'), 'service' => Shape::flag('Dienst statt Ware?'), 'description' => Shape::text('Beschreibung')],
            Shape::object(['id!' => Shape::text()]),
            'wisim.stock',
            example: ['name' => 'Hopfentaler Pils', 'unit' => 'Kiste', 'category' => 'beverages'],
        ));
        $this->post($api, 'wisim/loans', $this->changeLoan(...), new Route(
            'Kredit beantragen',
            'Stellt bei einer Bank einen Antrag auf einen Kredit.',
            [
                'customer!' => Shape::text('Kennung des Kunden'), 'bank!' => Shape::text('Bank als Kennung oder Adresse'), 'amount!' => $money('Betrag'), 'purpose!' => Shape::text('Zweck'), 'step!' => $step, 'installments' => Shape::integer('Zahl der Raten', 1), 'interval' => Shape::text('Abstand der Raten'),
                'collateral' => Shape::text('Sicherheiten'), 'remarks' => Shape::text('Bemerkungen'),
            ],
            Shape::ref('WisimLoan'),
            'bank.view',
            'beim Kunden',
            example: ['customer' => 'mn_izspmjwf7on7r6ngphovvs6fzua3epbq.brauerei', 'bank' => 'staatsbank@sorben.example', 'amount' => $thaler, 'purpose' => 'Neue Kessel', 'installments' => 12, 'step' => '3b6d9f12-8c4e-4a75-b1d0-6e2f7a9c5b18'],
        ));
        $this->post($api, 'wisim/loans/{id}/payments', $this->changeLoan(...), new Route(
            'Rate zahlen',
            'Zahlt auf einen Kredit ein. Ohne from wird die Zahlung nur gemeldet, etwa bei Barzahlung.',
            ['amount!' => Shape::decimal('Betrag als Text'), 'step!' => $step, 'from' => Shape::text('Eigenes Konto, von dem das Geld abgeht'), 'method' => Shape::text('Zahlungsweise, wenn nur gemeldet wird'), 'note' => Shape::text('Vermerk')],
            Shape::ref('WisimLoan'),
            'bank.view',
            'beim Kunden',
            $loan,
            ['amount' => '25.00', 'from' => 'SOR 1002', 'step' => '8a5b3c2d-7e1f-4d60-9b2a-0c4e6f8a1d77'],
            final: true,
        ));
        $this->post($api, 'wisim/loans/{id}/records', $this->changeLoan(...), new Route(
            'Eingang bei der Bank verbuchen',
            'Hält fest, dass eine Zahlung bei der Bank eingegangen ist. Die Verteilung auf Zinsen, Gebühren und Tilgung ergibt sich von selbst.',
            ['received!' => $money('Eingegangener Betrag'), 'step!' => $step, 'receivedOn' => Shape::date('Tag des Eingangs'), 'note' => Shape::text('Vermerk')],
            Shape::ref('WisimLoan'),
            'bank.manage',
            'bei der Bank',
            $loan,
            ['received' => $thaler, 'receivedOn' => '2027-02-01', 'step' => 'c4e7a1b9-3f5d-4b82-a6c0-1d8e9f2b7a34'],
        ));
    }

    /** Lesen: Kontostände und Befugnisse lädt der Server dabei nur einmal. */
    private function get(\MuLink\Apps\Api $api, string $path, callable $handler, Route $about): void
    {
        $api->route('GET', $path, function (State $state, Actor $actor, Request $request, array $rest) use ($handler): array {
            $this->requireActive($state);

            return $this->wisim->reading(static fn (): array => $handler($state, $actor, $request, $rest));
        }, $about);
    }

    private function post(\MuLink\Apps\Api $api, string $path, callable $handler, Route $about): void
    {
        // Diese Pfade prüfen ihre Angaben selbst und übergehen manche falsche. Dabei bleibt es, damit alte Programme weiterlaufen.
        $about->isChecked = false;
        $api->route('POST', $path, function (State $state, Actor $actor, Request $request, array $rest) use ($handler): array {
            $this->requireActive($state);

            return $handler($state, $actor, $request, $rest);
        }, $about);
    }

    private function requireActive(State $state): void
    {
        if (!$this->wisim->isEnabled($state)) {
            throw new ProtocolError('not_found', "Die Wirtschaft ist in {$state->name} nicht eingeschaltet.");
        }
    }

    /** @return array{currency: string, issuer: string} */
    private static function currency(string $asset): array
    {
        [$code, $issuer] = Money::parts($asset);

        return ['currency' => $code, 'issuer' => $issuer];
    }

    /** @return array<string, mixed> */
    private function overview(State $state): array
    {
        $main = $this->wisim->currencies()->main($state);

        return [
            'areas' => $this->wisim->depth()->areas($state), 'currency' => $main === '' ? null : self::currency($main) + ['decimals' => $this->wisim->currencies()->decimals($state, $main)],
            'banks' => \array_map(static fn (array $b): array => $b['entity']->reference() + ['central' => (bool)$b['central']], $this->wisim->banks()->all($state, true)), 'categories' => $this->wisim->goods()->categories($state),
        ];
    }

    /** @return list<string> Teilnehmer, für die die Anwendung eine Befugnis hat */
    private function holders(Actor $actor, string $scope): array
    {
        return \array_map(static fn (Entity $e): string => $e->id, $this->node->authority()->principals($actor, $scope));
    }





    /** @return array<string, mixed> */
    private function stock(State $state, Actor $actor, Request $request): array
    {
        $holders = $this->holders($actor, 'wisim.stock');
        if ($request->query('holder') !== '') {
            $holders = \array_values(\array_intersect($holders, [$request->query('holder')]));
        }

        return Paging::from($request, null, 1000)->cut('stock', $this->wisim->stock()->list($state, $holders), static fn (array $r): array => [
            'holder' => $r['holder_id'], 'good' => $r['good_id'], 'name' => $r['name'], 'unit' => $r['unit'], 'quantity' => $r['quantity'], 'reserved' => $r['reserved'], 'available' => Num::plain(Num::of($r['quantity'])->minus(Num::of($r['reserved']))),
        ]);
    }

    /** @param array<string, mixed> $g @return array<string, mixed> */
    private static function good(array $g): array
    {
        return ['id' => $g['id'], 'name' => $g['name'], 'unit' => $g['unit'], 'category' => $g['category'], 'origin' => $g['origin'], 'service' => (bool)$g['service'], 'description' => (string)$g['description']];
    }

    /** @return array<string, mixed> */
    private function offers(State $state, Actor $actor, Request $request): array
    {
        return Paging::from($request, null, 1000)->cut('offers', $this->wisim->market()->listing($state, [
            'search' => $request->query('q'), 'category' => $request->query('category'), 'origin' => $request->query('state'), 'seller' => $request->query('seller'),
        ]), fn (array $r): array => ['time' => $this->node->clock->iso($r['at'])] + \array_diff_key($r, ['at' => 1, 'key' => 1]));
    }

    /** Kredite, in denen die Anwendung den Kunden (`bank.view`) oder die Bank (`bank.manage`) vertritt. @param list<string> $path @return array<string, mixed> */
    private function loans(State $state, Actor $actor, Request $request, array $path): array
    {
        $customers = $this->holders($actor, 'bank.view');
        $banks = $this->holders($actor, 'bank.manage');
        $sees = static fn (CaseFile $case): bool => \in_array($case->partyId('customer'), $customers, true) || \in_array($case->partyId('bank'), $banks, true);
        if (!isset($path[1])) {
            $mine = \array_values(\array_unique([...$customers, ...$banks]));

            $cases = $mine === [] ? [] : \array_values(\array_filter($this->node->cases()->list($state, ['type' => 'bank.loan', 'entities' => $mine], 200), $sees));
            $plans = $this->wisim->loans()->plans($state, $cases);

            return Paging::from($request, null, 200)->cut('loans', $cases, fn (CaseFile $case): array => $this->loanData($case, $plans[$case->id] ?? null));
        }
        $case = $this->node->cases()->find($state, $path[1]);
        if ($case === null || $case->type() !== 'bank.loan' || !$sees($case)) {
            throw new ProtocolError('not_found', 'Dieser Kredit ist für die Anwendung nicht sichtbar.');
        }

        return $this->loan($state, $case, true);
    }

    /** @return array<string, mixed> */
    private function loan(State $state, CaseFile $case, bool $schedule = false): array
    {
        return $this->loanData($case, $this->wisim->loans()->plan($state, $case), $schedule);
    }

    /** @return array<string, mixed> */
    private function loanData(CaseFile $case, ?LoanPlan $plan, bool $schedule = false): array
    {
        $data = [
            'id' => $case->id, 'status' => $case->status, 'pending' => $case->pending !== null, 'customer' => $case->partyId('customer'), 'bank' => $case->partyId('bank'), 'purpose' => (string)$case->value('purpose'), 'principal' => $case->value('principal') ?? $case->value('amount'),
            'annualRate' => $case->value('annualRate'), 'installments' => $case->value('installments'), 'interval' => $case->value('interval'),
        ];
        if ($plan === null) {
            return $data;
        }
        $data += ['nextDue' => \in_array($case->status, Loans::RUNNING, true) ? $plan->nextDue() : null] + (\in_array($case->status, Loans::RUNNING, true) ? $this->wisim->loans()->amounts($case, $plan) : []);

        return $data + ($schedule ? ['schedule' => $plan->rows($this->wisim->depth()->day($this->node->clock->now()))] : []);
    }

    // Ändern

    /** Antrag, Zahlung des Kunden oder Eingang bei der Bank. Alles Weitere läuft über `cases`. @param list<string> $path @return array<string, mixed> */
    private function changeLoan(State $state, Actor $actor, Request $request, array $path): array
    {
        $body = $request->json();
        $step = Input::step($body);
        if (!isset($path[1])) {
            [$amount, $asset] = Input::money($body, 'amount');
            $installments = $body['installments'] ?? null;
            if ($installments !== null && !\is_int($installments)) {
                throw new ProtocolError('invalid_data', 'installments muss eine ganze Zahl sein.', ['field' => 'installments']);
            }

            return $this->loan($state, $this->wisim->loans()->apply($state, $actor, Input::text($body, 'customer'), $this->node->entities()->resolve(Input::text($body, 'bank'))->id, $asset, $amount, Input::text($body, 'purpose'), [
                'collateral' => Input::text($body, 'collateral', false), 'remarks' => Input::text($body, 'remarks', false), 'step' => $step,
            ] + ($installments === null ? [] : ['installments' => $installments]) + (isset($body['interval']) ? ['interval' => Input::text($body, 'interval')] : [])));
        }
        $id = $this->loans($state, $actor, $request, $path)['id'];
        if ($path[2] === 'payments') {
            return $this->loan($state, $this->wisim->loans()->pay($state, $actor, $id, Input::text($body, 'from', false), Input::decimal($body, 'amount'), ['method' => Input::text($body, 'method', false) ?: 'other', 'note' => Input::text($body, 'note', false), 'step' => $step]));
        }
        [$amount, $asset] = Input::money($body, 'received');

        return $this->loan($state, $this->wisim->loans()->record($state, $actor, $id, Money::of($asset, $amount), ['note' => Input::text($body, 'note', false), 'step' => $step] + (isset($body['receivedOn']) ? ['receivedOn' => Input::text($body, 'receivedOn')] : [])));
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    private function setOffer(State $state, Actor $actor, array $body): array
    {
        $seller = Input::text($body, 'seller');
        $this->node->authority()->require($actor, $seller, 'wisim.offer');
        $good = Input::text($body, 'good');
        [$price, $asset] = Input::money($body, 'price');
        $days = $body['deliveryDays'] ?? null;
        if ($days !== null && (!\is_int($days) || $days < 0 || $days > 3650)) {
            throw new ProtocolError('invalid_data', 'deliveryDays muss eine ganze Zahl von 0 bis 3650 sein.', ['field' => 'deliveryDays']);
        }
        $known = $this->wisim->market()->offers($state, ['sellers' => [$seller], 'good' => $good])[0] ?? null;
        $id = $this->wisim->market()->save($state, $seller, $good, [
            'price' => $price, 'asset' => $asset, 'description' => \array_key_exists('description', $body) ? Input::text($body, 'description', false) : (string)($known['description'] ?? ''), 'minQuantity' => Input::decimal($body, 'minQuantity', false) ?: ($known['min_quantity'] ?? '0'),
            'available' => \array_key_exists('available', $body) ? Input::decimal(\array_filter($body, static fn (mixed $v): bool => $v !== null), 'available', false) : (string)($known['available'] ?? ''), 'deliveryDays' => $days ?? ($known['delivery_days'] ?? null),
            'mode' => $known['mode'] ?? 'fixed', 'priceMin' => (string)($known['price_min'] ?? ''), 'priceMax' => (string)($known['price_max'] ?? ''), 'priceBase' => (string)($known['price_base'] ?? ''), 'targetDays' => (int)($known['target_days'] ?? 14),
            'export' => Input::flag($body, 'export', (bool)($known['export'] ?? true)), 'active' => Input::flag($body, 'active', true),
        ]);

        return ['offer' => $id];
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    private function move(State $state, Actor $actor, array $body): array
    {
        $holder = Input::text($body, 'holder');
        $this->node->authority()->require($actor, $holder, 'wisim.stock');
        if (!$this->wisim->depth()->has($state, 'stock')) {
            throw new UserError('Dieser Staat führt kein Lager.');
        }
        $good = $this->wisim->goods()->get($state, Input::text($body, 'good'));
        if ($good['service']) {
            throw new UserError('Dienste haben keinen Bestand.', 'good');
        }
        $quantity = Input::decimal($body, 'quantity', true, true);
        if (!\str_starts_with($quantity, '-') && !$this->node->authority()->may($actor, $this->wisim->stock()->keeper($state, $holder), 'wisim.stock')) {
            throw new ProtocolError('not_allowed', 'In diesem Staat entsteht Ware nur in Betrieben oder durch Lieferungen. Zugänge ohne Beleg bucht die Lagerführung des Staates.');
        }
        $new = $this->wisim->stock()->move($state, 'api:' . Input::step($body), $holder, $good['id'], $quantity, ['kind' => 'adjust', 'text' => Input::text($body, 'text'), 'actor' => $actor->label]);

        return ['new' => $new, 'level' => $this->wisim->stock()->level($state, $holder, $good['id'])];
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    private function addGood(State $state, Actor $actor, array $body): array
    {
        $this->node->authority()->require($actor, $actor->entity->id ?? '', 'wisim.stock');

        return ['id' => $this->wisim->goods()->create($state, Input::text($body, 'name'), Input::text($body, 'unit'), Input::text($body, 'category', false) ?: 'other', Input::flag($body, 'service', false), '', Input::text($body, 'description', false), $actor)];
    }
}
