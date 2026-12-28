<?php

declare(strict_types=1);

namespace MuLink\Boerse\Pages;

use MuLink\Bank\Account;
use MuLink\Bank\Money;
use MuLink\Bank\Num;
use MuLink\Boerse\Boerse;
use MuLink\Http\Response;
use MuLink\Identity\Entity;
use MuLink\Node;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Inline;
use MuLink\Ui\Page as View;
use MuLink\Ui\Ui;

/** Gemeinsame Teile der Börsenseiten. */
abstract class Page
{
    public const ALL = [Market::class, Portfolio::class, Issuer::class, Partners::class, Admin::class];

    public function __construct(protected readonly Node $node, protected readonly Boerse $boerse)
    {
    }

    abstract public function register(Ui $ui): void;

    /** @param callable(Context): (View|Response) $handler @param array<string, mixed> $options */
    protected function route(Ui $ui, string $pattern, callable $handler, array $options = []): void
    {
        if (!\in_array($pattern, ['boerse', 'boerse/ausland', 'boerse/verwaltung'], true)) {
            // Solange es keine Börse gibt, führt jeder Weg zur Übersicht. Sie erklärt das und nennt den nächsten Schritt.
            $inner = $handler;
            $handler = fn (Context $c): View|Response => !$c->isPost() && $this->boerse->venue()->find($c->state) === null ? $c->redirect('boerse') : $inner($c);
        }
        $ui->route($pattern, fn (Context $c): View|Response => $c->isPost() ? $handler($c) : $this->boerse->wisim()->reading(static fn (): View|Response => $handler($c)), ['module' => 'boerse', 'nav' => 'boerse'] + $options);
    }

    /** Karteikarten, die alle Börsenseiten verbinden. */
    protected function tabs(Context $c, string $active): Block
    {
        $tabs = ['boerse' => 'Kurse'];
        $venue = $this->boerse->venue()->find($c->state) !== null;
        if ($venue && $c->figure() !== null) {
            $tabs += ['boerse/depot' => 'Depot', 'boerse/auftraege' => 'Aufträge'];
        }
        if ($venue && $this->issuers($c) !== []) {
            $tabs['boerse/emittent'] = 'Eigene Wertpapiere';
        }
        if ($this->boerse->abroad()->markets($c->state) !== []) {
            $tabs['boerse/ausland'] = 'Börsen im Ausland';
        }
        if ($this->manages($c)) {
            $tabs['boerse/verwaltung'] = 'Verwaltung';
        }

        return Block::tabs(\array_map(static fn (string $route, string $title): array => ['title' => $title, 'route' => $route, 'active' => $route === $active], \array_keys($tabs), $tabs));
    }

    protected function manages(Context $c): bool
    {
        $entity = $this->boerse->venue()->entityId($c->state);

        return $c->isGameMaster() || ($entity !== '' && $c->may($entity, 'boerse.manage'));
    }

    protected function requireManager(Context $c): void
    {
        if (!$this->manages($c)) {
            throw UserError::denied('Die Börse verwalten dürfen nur ihre Leitung und die Spielleitung.');
        }
    }

    /** Herausgeber, für die die Figur handeln darf. @return array<string, string> */
    protected function issuers(Context $c): array
    {
        $options = $c->principalOptions('boerse.issue', ['company', 'bank', 'institution', 'state']);
        \asort($options);

        return $options;
    }

    protected function requireVenue(Context $c): array
    {
        return $this->boerse->venue()->get($c->state);
    }

    protected function currency(Context $c): string
    {
        return Money::parts($this->requireVenue($c)['currency'])[0];
    }

    protected function money(Context $c, string $amount): string
    {
        return $this->price($c, $amount) . ' ' . $this->currency($c);
    }

    /** Ein Preis ohne Währung, mindestens mit den Nachkommastellen der Handelswährung. */
    protected function price(Context $c, string $amount): string
    {
        $decimals = $this->boerse->venue()->decimals($c->state);

        return CaseForm::number(Num::fixed($amount, \max($decimals, Num::scale($amount))), $decimals);
    }

    protected static function count(int $number): string
    {
        return \number_format($number, 0, ',', '.');
    }

    protected static function change(?string $percent): Inline|string
    {
        if ($percent === null) {
            return '';
        }
        $value = Num::of($percent);

        return Inline::badge(($value->isPositive() ? '+' : '') . CaseForm::number(Num::fixed($percent, 2), 2) . ' %', $value->isZero() ? 'neutral' : ($value->isPositive() ? 'success' : 'danger'));
    }

    protected function name(string $entityId): string
    {
        return $this->boerse->wisim()->name($entityId);
    }

    /**
     * Girokonten in allen Händen, für die die Figur handeln darf. Die eigenen Konten der Figur stehen zuerst und sind damit vorausgewählt.
     *
     * @return array<string, string> Nummer → Inhaber und Guthaben
     */
    protected function cashOptions(Context $c, string $scope = 'boerse.trade', ?string $holder = null): array
    {
        $holders = $holder === null ? \array_map(static fn (Entity $e): string => $e->id, $c->principals($scope)) : [$holder];
        $accounts = $this->boerse->wisim()->ledger()->accounts($c->state, ['holders' => $holders, 'kinds' => ['current'], 'status' => 'active']);
        $figure = $c->figure()?->id;
        \usort($accounts, static fn (Account $a, Account $b): int => ($b->holderId === $figure) <=> ($a->holderId === $figure));
        $options = [];
        $balances = $this->boerse->wisim()->ledger()->many($c->state, $accounts, $this->requireVenue($c)['currency']);
        foreach ($accounts as $account) {
            $available = $balances[$account->number]['available'];
            $options[$account->number] = $this->name($account->holderId) . ', ' . $account->formatted() . ' (' . ($available === null ? 'unbegrenzt' : $this->money($c, $available) . ' frei') . ')';
        }

        return $options;
    }

    /** Liest das gewählte Konto und prüft, ob es angeboten wurde. @param array<string, string> $options */
    protected function pickedAccount(Context $c, array $options, string $name = 'account'): Account
    {
        $number = $c->post($name);
        if (!isset($options[$number])) {
            throw new UserError('Bitte wähle ein Konto.', $name);
        }

        return $this->boerse->wisim()->ledger()->get($c->state, $number);
    }

    protected function noAccount(): Block
    {
        return Block::notice('Zum Handeln brauchst du ein Girokonto bei einer Bank dieses Staates.', 'info', new Button('Konto eröffnen', 'bank/konten/neu'));
    }

    protected static function whole(Context $c, string $name, string $title): int
    {
        $text = (string)\preg_replace('/[\s.]+/', '', $c->post($name));
        if (\preg_match('/^\d{1,10}$/D', $text) !== 1) {
            throw new UserError("Bitte gib bei „{$title}“ eine ganze Zahl an.", $name);
        }

        return (int)$text;
    }

    /** Letzte Sekunde eines Tages, leer: null. */
    protected function endOfDay(Context $c, string $name): ?int
    {
        $day = $c->post($name);
        if ($day === '') {
            return null;
        }
        if (\preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) !== 1) {
            throw new UserError('Bitte gib ein Datum an.', $name);
        }
        $depth = $this->boerse->wisim()->depth();

        return $depth->dayStart($depth->addDays($day, 1)) - 1;
    }

    protected static function day(?string $day): string
    {
        return $day === null || $day === '' ? '' : \implode('.', \array_reverse(\explode('-', $day)));
    }
}
