<?php

declare(strict_types=1);

namespace MuLink\Bank;

use MuLink\Apps\Paging;
use MuLink\Apps\Route;
use MuLink\Apps\Shape;
use MuLink\Federation\State;
use MuLink\Http\Request;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\ProtocolError;

/**
 * Pfade unter `bank/…` für eigene Anwendungen. Eine Anwendung sieht und tut nur, was ihre Figur darf.
 */
final class Api
{
    public function __construct(private readonly Node $node, private readonly Bank $bank)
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
        $api->schema('BankAccount', Shape::object([
            'number!' => Shape::text('Kontonummer'), 'bank!' => Shape::text(), 'holder!' => Shape::text('Kennung des Inhabers'), 'kind!' => Shape::text(), 'title!' => Shape::text(), 'status!' => Shape::text(),
            'balances!' => Shape::list(Shape::object($currency + ['amount!' => Shape::decimal('Stand'), 'held!' => Shape::decimal('Vorgemerkt'), 'available!' => Shape::nullable(Shape::decimal('Verfügbar'))]), 'Stand je Währung'),
        ]));

        $this->get($api, 'bank', fn (State $state): array => $this->overview($state), new Route(
            'Überblick',
            'Wer die Konten führt, die Hauptwährung und die Banken.',
            output: Shape::object([
                'ledger!' => Shape::choice(\array_keys(Keeper::MODES), 'builtin = µLink, app = eine eigene Bank-App, manual = niemand'), 'appUrl!' => Shape::nullable(Shape::text('Adresse der Bank-App')),
                'currency!' => Shape::nullable(Shape::object($currency + ['decimals!' => Shape::integer('Nachkommastellen')])), 'banks!' => Shape::list(Shape::object([]), 'Banken im Staat'),
            ]),
        ));
        $this->get($api, 'bank/accounts', $this->accounts(...), new Route('Konten', 'Alle Konten, die die Anwendung führen darf, mit ihren Ständen. Führt eine eigene Bank-App die Konten, ist die Liste leer.', $list, Shape::page('accounts', Shape::ref('BankAccount')), 'bank.view'));
        $number = ['number' => 'Kontonummer'];
        $this->get($api, 'bank/accounts/{number}', $this->entries(...), new Route('Ein Konto', 'Stand eines Kontos in allen Währungen.', output: Shape::ref('BankAccount'), scope: 'bank.view', params: $number));
        $this->get($api, 'bank/accounts/{number}/entries', $this->entries(...), new Route(
            'Umsätze eines Kontos',
            'Buchungen, die neuesten zuerst.',
            ['from' => Shape::date('Erster Tag'), 'to' => Shape::date('Letzter Tag')] + Paging::input(50, 200),
            Shape::page('entries', Shape::object($currency + ['id!' => Shape::integer(), 'transaction!' => Shape::text('Kennung der Buchung'), 'time!' => Shape::time(), 'kind!' => Shape::text(), 'text!' => Shape::text(), 'counterparty!' => Shape::text('Gegenseite'), 'amount!' => Shape::decimal('Abgänge sind negativ'), 'balance!' => Shape::decimal('Stand danach'), 'case!' => Shape::nullable(Shape::uuid('Vorgang dazu'))])),
            'bank.view',
            params: $number,
        ));
        $this->get($api, 'bank/rates', $this->rates(...), new Route(
            'Wechselkurse',
            'So viel der zweiten Währung bekommt man für eine Einheit der ersten.',
            $list,
            Shape::page('rates', Shape::object(['base!' => Shape::object($currency, 'Eine Einheit dieser Währung'), 'quote!' => Shape::object($currency, 'kostet so viel in dieser'), 'rate!' => Shape::text('Kurs'), 'mode!' => Shape::text('Woher der Kurs kommt')])),
        ));

        $fields = $this->bank->payments()->fields();
        $route = new Route(
            'Überweisen',
            'Überweist Geld von einem eigenen Konto. Ins Ausland braucht es zusätzlich die Bank und den Empfänger.',
            [
                'from!' => Shape::text('Eigenes Konto, von dem das Geld abgeht'), 'to!' => Shape::text('Konto des Empfängers'), 'amount!' => $money('Betrag'), 'purpose!' => Shape::text('Verwendungszweck'), 'step!' => $step,
                'bank' => Shape::text('Bank des Empfängers als Kennung oder Adresse, nur bei einem Konto im Ausland'), 'payee' => Shape::text('Empfänger als Kennung oder Adresse, nur bei einem Konto im Ausland'),
            ] + \array_map(static fn (array $f): array => Shape::text($f['text']), $fields),
            Shape::object(['status!' => Shape::choice(['booked', 'sent'], 'booked = gebucht, sent = unterwegs'), 'step!' => Shape::uuid(), 'case' => Shape::uuid('Vorgang der Zahlung ins Ausland')]),
            'bank.view',
            'beim Inhaber des Kontos',
            example: ['from' => 'SOR 1002', 'to' => 'SOR 1007', 'amount' => $thaler, 'purpose' => 'Miete Januar', 'step' => '1c0b8f7a-2d5e-4a53-9f0b-7a4d1e2c3b55'],
            final: true,
        );
        $route->fieldModules = \array_map(static fn (array $f): string => $f['module'], $fields);
        // Dieser Pfad prüft seine Angaben selbst und übergeht manche falsche. Dabei bleibt es, damit alte Programme weiterlaufen.
        $route->isChecked = false;
        $api->route('POST', 'bank/transfers', function (State $state, Actor $actor, Request $request): array {
            $this->requireActive($state);

            return $this->transfer($state, $actor, $request->json());
        }, $route);
    }

    /** Lesen: Kontostände und Befugnisse lädt der Server dabei nur einmal. */
    private function get(\MuLink\Apps\Api $api, string $path, callable $handler, Route $about): void
    {
        $api->route('GET', $path, function (State $state, Actor $actor, Request $request, array $rest) use ($handler): array {
            $this->requireActive($state);

            return $this->bank->reading(static fn (): array => $handler($state, $actor, $request, $rest));
        }, $about);
    }

    private function requireActive(State $state): void
    {
        if (!$this->bank->isEnabled($state)) {
            throw new ProtocolError('not_found', "Das Modul Bank ist in {$state->name} nicht eingeschaltet.");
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
        $main = $this->bank->currencies()->main($state);
        $keeper = $this->bank->keeper();

        return [
            'ledger' => $keeper->mode($state), 'appUrl' => $keeper->isApp($state) ? $keeper->address($state) : null, 'currency' => $main === '' ? null : self::currency($main) + ['decimals' => $this->bank->currencies()->decimals($state, $main)],
            'banks' => \array_map(static fn (array $b): array => $b['entity']->reference() + ['central' => (bool)$b['central']], $this->bank->banks()->all($state, true)),
        ];
    }

    /** @return array<string, mixed> */
    private function accounts(State $state, Actor $actor, Request $request): array
    {
        $holders = \array_map(static fn (Entity $e): string => $e->id, $this->node->authority()->principals($actor, 'bank.view'));
        $accounts = $this->bank->keeper()->isApp($state) ? [] : $this->bank->ledger()->accounts($state, ['holders' => $holders, 'kinds' => $this->bank->kinds()->customers()]);
        $balances = $this->bank->ledger()->balancesOf($state, $accounts);

        return Paging::from($request, null, 1000)->cut('accounts', $accounts, fn (Account $a): array => $this->account($state, $a, $balances[$a->number]));
    }

    /** @return array<string, mixed> */
    private function rates(State $state, Actor $actor, Request $request): array
    {
        return Paging::from($request, null, 1000)->cut('rates', $this->bank->currencies()->pairs($state), static fn (array $p): array => ['base' => self::currency($p['base']), 'quote' => self::currency($p['quote']), 'rate' => $p['rate'], 'mode' => $p['mode']]);
    }

    /** @param array<string, array{amount: string, held: string, available: string|null}> $values @return array<string, mixed> */
    private function account(State $state, Account $a, array $values): array
    {
        $balances = [];
        foreach ($values as $asset => $b) {
            $named = Money::isCurrency((string)$asset) ? null : $this->bank->assetName($state, (string)$asset);
            $balances[] = self::currency((string)$asset) + $b + ($named === null ? [] : ['name' => $named['name'], 'unit' => $named['unit']]);
        }

        return ['number' => $a->number, 'bank' => $a->bankId, 'holder' => $a->holderId, 'kind' => $a->kind, 'title' => $a->title, 'status' => $a->status, 'balances' => $balances];
    }

    /** @param list<string> $path @return array<string, mixed> */
    private function entries(State $state, Actor $actor, Request $request, array $path): array
    {
        $account = $this->bank->keeper()->isApp($state) ? null : $this->bank->ledger()->find($state, $path[1]);
        if ($account === null || !$account->isCustomer() || !$this->node->authority()->may($actor, $account->holderId, 'bank.view')) {
            throw new ProtocolError('not_found', 'Dieses Konto ist für die Anwendung nicht sichtbar.');
        }
        if (!isset($path[2])) {
            return $this->account($state, $account, $this->bank->ledger()->balances($state, $account->number));
        }
        $filter = [];
        foreach (['from' => 0, 'to' => 1] as $key => $days) {
            $day = $request->query($key);
            if ($day !== '') {
                if (\preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) !== 1) {
                    throw new ProtocolError('invalid_data', "{$key} muss ein Datum wie 2026-01-31 sein.", ['field' => $key]);
                }
                $filter[$key] = $this->bank->days()->dayStart(Days::addDays($day, $days)) - $days;
            }
        }
        $page = Paging::from($request, 50, 200);
        $rows = $this->bank->ledger()->statement($state, $account->number, $filter, $page->fetch(), $page->offset);

        return $page->answer('entries', \array_map(fn (array $r, string $other): array => [
            'id' => (int)$r['id'], 'transaction' => $r['transaction_id'], 'time' => $this->node->clock->iso((int)$r['at']), 'kind' => $r['kind'], 'text' => $r['text'], 'counterparty' => $other, 'amount' => $r['amount'],
            'balance' => $r['balance_after'], 'case' => $r['case_id'],
        ] + self::currency($r['asset']), $rows, $this->bank->payments()->counterparties($state, $rows)));
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    private function transfer(State $state, Actor $actor, array $body): array
    {
        [$amount, $asset] = Input::money($body, 'amount');
        $step = Input::step($body);
        $payee = Input::text($body, 'payee', false);
        $bank = Input::text($body, 'bank', false);
        $case = $this->bank->payments()->transfer($state, $actor, [
            'from' => Input::text($body, 'from'), 'to' => Input::text($body, 'to'), 'amount' => $amount, 'asset' => $asset, 'purpose' => Input::text($body, 'purpose'), 'bank' => $bank === '' ? '' : $this->node->entities()->resolve($bank)->id,
            'payee' => $payee === '' ? '' : $this->node->entities()->resolve($payee)->id, 'source' => '', 'step' => $step,
        ] + \array_map(static fn (string $field): string => Input::text($body, $field, false), \array_combine($names = \array_keys($this->bank->payments()->fields()), $names)));

        return $case === null ? ['status' => 'booked', 'step' => $step] : ['status' => $case->status === 'completed' ? 'booked' : 'sent', 'step' => $step, 'case' => $case->id];
    }
}
