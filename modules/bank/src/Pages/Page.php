<?php

declare(strict_types=1);

namespace MuLink\Bank\Pages;

use MuLink\Bank\Account;
use MuLink\Bank\Bank;
use MuLink\Bank\Kind;
use MuLink\Bank\Money;
use MuLink\Cases\CaseFile;
use MuLink\Http\Response;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Modules\Extent;
use MuLink\Node;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Button;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Inline;
use MuLink\Ui\Ui;

/**
 * Gemeinsame Teile der Bankseiten: Rechte, Beträge, Auswahlfelder. Auch Module, die auf der Bank aufbauen, nehmen sie als
 * Grundlage und setzen dafür `BASE` und `MODULE`.
 */
abstract class Page
{
    public const ALL = [Own::class, Accounts::class, Banks::class, Settings::class];

    /** Erster Teil der Adressen */
    protected const BASE = 'bank';

    /** Kennung des Moduls. Mit ihr beginnen auch die Schlüssel der Menüpunkte. */
    protected const MODULE = 'bank';

    /** Umfänge, in denen die Seiten im Menü stehen, siehe `Extent`. Im kleinen ersetzt „Dein Konto“ die Bankseiten. */
    protected const EXTENTS = [Extent::WHOLE];

    protected const PER_PAGE = 30;

    public function __construct(protected readonly Node $node, protected readonly Bank $bank)
    {
    }

    abstract public function register(Ui $ui): void;

    /** @param callable(Context): (\MuLink\Ui\Page|Response) $handler @param array<string, mixed> $options */
    protected function route(Ui $ui, string $pattern, callable $handler, string $nav, array $options = []): void
    {
        $ui->route(static::BASE . ($pattern === '' ? '' : '/' . $pattern), fn (Context $c): \MuLink\Ui\Page|Response => $c->isPost() ? $handler($c) : $this->bank->reading(static fn (): \MuLink\Ui\Page|Response => $handler($c)), ['module' => static::MODULE, 'nav' => static::MODULE . '-' . $nav] + $options);
    }

    /** Menüpunkt. Mit `under` steht er als Knopf auf der Seite eines anderen Punkts. @param array<string, mixed> $options */
    protected function nav(Ui $ui, string $key, string $title, string $pattern, string $icon, int $sort, array $options = []): void
    {
        $ui->nav('economy', static::MODULE . '-' . $key, $title, static::BASE . ($pattern === '' ? '' : '/' . $pattern), $options + ['icon' => $icon, 'sort' => $sort, 'module' => static::MODULE, 'in' => static::EXTENTS]);
    }

    // Rechte

    /** Darf die Person das für diesen Teilnehmer: mit Amt, als er selbst oder als Spielleitung? */
    protected function can(Context $c, string $principalId, string $scope): bool
    {
        return $c->isGameMaster() || $c->may($principalId, $scope);
    }

    protected function demand(Context $c, string $principalId, string $scope, string $why = 'Dafür fehlt dir das passende Amt.'): void
    {
        if (!$this->can($c, $principalId, $scope)) {
            throw UserError::denied($why);
        }
    }

    /** Konten der handelnden Figur zuerst, damit eine Auswahl nicht mit einem Firmenkonto beginnt. @param list<Account> $accounts @return list<Account> */
    protected function ownFirst(Context $c, array $accounts): array
    {
        $figure = $c->figure()?->id;
        \usort($accounts, static fn (Account $a, Account $b): int => ($b->holderId === $figure) <=> ($a->holderId === $figure));

        return $accounts;
    }

    /** Aufgaben des Staates, etwa Zoll: Amt beim Staat oder Spielleitung. */
    protected function canState(Context $c, string $scope): bool
    {
        return $this->can($c, $c->state->entityId(), $scope);
    }

    /** Entscheidet die Person für die Zentralbank? Für das eigene Geschäft der Zentralbank genügt mit `$bankId` ein Amt dort. */
    protected function isCentral(Context $c, string $bankId = ''): bool
    {
        $central = $this->bank->banks()->central($c->state);

        return $c->isGameMaster() || ($central !== null && ($c->may($central->id, 'bank.central') || ($central->id === $bankId && $c->may($bankId, 'bank.manage'))));
    }

    /** Teilnehmer, für die die Person etwas darf. Die Spielleitung darf es für alle Firmen und Behörden. @param list<string>|null $kinds @return array<string, string> */
    protected function holders(Context $c, string $scope, ?array $kinds = null): array
    {
        $options = $c->principalOptions($scope, $kinds);
        if ($c->isGameMaster()) {
            foreach ($this->node->entities()->listLocal($c->state, $kinds ?? ['company', 'bank', 'institution', 'state']) as $entity) {
                $options[$entity->id] ??= "{$entity->name} ({$entity->kindTitle()})";
            }
        }

        return $options;
    }

    /** Eigene Teilnehmer mit irgendeinem Recht, für die Spielleitung null: alle. @return list<string>|null */
    protected function visible(Context $c): ?array
    {
        return $c->isGameMaster() ? null : \array_map(static fn (Entity $e): string => $e->id, $c->principals());
    }

    /** Vorgang lesen darf, wer beteiligt ist oder vertritt, und die Spielleitung. */
    protected function readable(Context $c, string $id, string $type): CaseFile
    {
        $case = $this->node->cases()->get($c->state, $id);
        if ($case->type() !== $type) {
            throw UserError::notFound('Der Vorgang');
        }
        if (!$c->isGameMaster() && ($c->figure() === null || !$this->node->cases()->visibleTo($c->actor(), $case))) {
            throw UserError::denied('Diesen Vorgang dürfen nur die Beteiligten lesen.');
        }

        return $case;
    }

    /**
     * Aktionen, die die Figur in einem Vorgang jetzt ausführen darf.
     *
     * @return array<string, string> Aktion → Kennung des Beteiligten, für den sie handelt
     */
    protected function actions(Context $c, CaseFile $case): array
    {
        $found = [];
        foreach ($case->ownParties() as $party) {
            foreach (\array_keys($case->actionsFor($party['role'], $party['id'])) as $name) {
                if (!isset($found[$name]) && $c->may($party['id'], $case->definition->scope($name))) {
                    $found[$name] = $party['id'];
                }
            }
        }

        return $found;
    }

    /** @param array<string, mixed> $data */
    protected function act(Context $c, CaseFile $case, string $action, array $data = []): CaseFile
    {
        $party = $this->actions($c, $case)[$action] ?? throw new UserError('Diese Aktion ist gerade nicht möglich. Bitte prüfe den aktuellen Stand.');
        $seq = $c->post('seq');

        return $this->node->cases()->act($c->state, $case->id, $c->actor(), $party, $action, $data, $c->stepId(), \ctype_digit($seq) ? (int)$seq : null);
    }

    protected function done(Context $c, string $route, CaseFile $case, string $message): Response
    {
        if ($case->status === '_rejected') {
            return $c->redirect($route); // Den Grund nennt die Seite des Vorgangs.
        }

        return $case->pending === null ? $c->redirect($route, $message) : $c->redirect($route, 'Der Schritt ist gespeichert und wird übermittelt.', [], 'info');
    }

    /** Hinweis, solange ein eigener Schritt unterwegs ist oder der Vorgang stockt. */
    protected function pending(CaseFile $case): ?Block
    {
        if ($case->status === '_rejected') {
            return Block::notice('Die Gegenseite hat das nicht angenommen: ' . (string)$case->value('_error', 'ohne Begründung'), 'danger');
        }
        if ($case->frozen !== null) {
            return Block::notice("Dieser Vorgang ist angehalten: {$case->frozen} Die Betreiber beider Staaten müssen sich abstimmen.", 'danger');
        }

        return $case->pending === null ? null : Block::notice('Dein letzter Schritt wird noch übermittelt. Weitere Schritte sind erst danach möglich.', 'info');
    }

    /** Name der handelnden Person für Buchungen und Bewegungen. */
    protected function label(Context $c): string
    {
        return $c->figure()->name ?? 'Spielleitung';
    }

    /** Handelnder für Buchungen, die keine Figur brauchen. */
    protected function who(Context $c): Actor
    {
        return $c->figure() === null ? Actor::system('Spielleitung') : $c->actor();
    }

    // Darstellung

    protected function money(Context $c, string $asset, string $amount): string
    {
        if (Money::parts($asset)[1] === '') {
            $named = $this->bank->assetName($c->state, $asset);

            return CaseForm::number($amount) . ' ' . ($named === null ? $asset : \trim($named['unit'] . ' ' . $named['name']));
        }

        return CaseForm::number($amount, $this->bank->currencies()->decimals($c->state, $asset)) . ' ' . $this->code($c, $asset);
    }

    /** Kürzel einer Währung. Der Staat steht nur dabei, wenn hier noch eine andere Währung so heißt. */
    protected function code(Context $c, string $asset): string
    {
        [$code, $issuer] = Money::parts($asset);

        return $this->bank->currencies()->isAmbiguous($c->state, $asset) ? "{$code} ({$c->stateName($issuer)})" : $code;
    }

    /** Wie `money()`, bei benannten Wertpapieren mit Verweis auf ihre Seite. */
    protected function value(Context $c, string $asset, string $amount): string|Inline
    {
        $route = Money::parts($asset)[1] === '' ? ($this->bank->assetName($c->state, $asset)['route'] ?? '') : '';

        return $route === '' ? $this->money($c, $asset, $amount) : Inline::link($this->money($c, $asset, $amount), $route);
    }

    /** @param array{amount: string, currency: string, issuer: string}|null $money */
    protected function sum(Context $c, ?array $money): string
    {
        return $money === null ? '' : $this->money($c, Money::asset($money), $money['amount']);
    }

    /** Verfügbares Guthaben vieler Konten in ihrer Hauptwährung. @param list<Account> $accounts @return array<string, string> nach Kontonummer */
    protected function funds(Context $c, array $accounts): array
    {
        $balances = $this->bank->ledger()->many($c->state, $accounts);
        $funds = [];
        foreach ($accounts as $account) {
            $funds[$account->number] = $this->money($c, $account->currency, $balances[$account->number]['available'] ?? '0');
        }

        return $funds;
    }

    protected function name(string $entityId): string
    {
        return $this->bank->name($entityId);
    }

    protected static function entityLink(string $id, string $name): Inline
    {
        return Inline::link($name, 'adressbuch/' . $id);
    }

    protected static function status(CaseFile $case): Inline
    {
        return $case->pending !== null ? Inline::badge('Wird übermittelt') : Inline::badge($case->statusTitle(), $case->tone());
    }

    /** Auswahl oder, bei nur einer Möglichkeit, ein festes Feld. @param array<string, string> $options */
    protected function pick(Context $c, string $name, string $label, array $options, string $value = '', string $form = '', string $help = ''): Field
    {
        if (\count($options) === 1) {
            return Field::hidden($name, (string)\array_key_first($options));
        }

        return Field::select($name, $label, $options, (string)$c->old($name, $value, $form), ['required' => true, 'help' => $help]);
    }

    /** Liest eine Auswahl und prüft, ob sie erlaubt war. @param array<string, string|array<string, string>> $options */
    protected static function picked(Context $c, string $name, array $options): string
    {
        $value = $c->post($name);
        foreach ($options as $key => $label) {
            if ($key === $value || (\is_array($label) && isset($label[$value]))) {
                return $value;
            }
        }
        throw new UserError('Bitte triff eine Auswahl.', $name);
    }

    /** Zahl aus einem Textfeld. */
    protected static function decimal(Context $c, string $name, string $title, bool $required = true): string
    {
        $text = $c->post($name);
        if ($text === '') {
            return $required ? throw new UserError("Bitte fülle „{$title}“ aus.", $name) : '';
        }

        return CaseForm::decimal($text, $title, $name);
    }

    /** Betrag mit Währung aus einem Geldfeld. @return array{string, string}|null Betrag und Wertkennung */
    protected static function moneyInput(Context $c, string $name, string $title, bool $required = true): ?array
    {
        $data = CaseForm::data($c, [['name' => $name, 'type' => 'money', 'title' => $title]]);
        if (!isset($data[$name])) {
            return $required ? throw new UserError("Bitte fülle „{$title}“ aus.", $name) : null;
        }

        return [$data[$name]['amount'], Money::asset($data[$name])];
    }

    /** Geldfeld, nach einem Fehler mit der bisherigen Eingabe. @param array<string, mixed> $props @param array{amount: string, currency: string, issuer: string}|null $value */
    protected static function moneyField(Context $c, string $name, string $label, ?array $value = null, array $props = [], string $form = ''): Field
    {
        $old = CaseForm::oldMoney($c->old($name, null, $form));
        if ($old !== null) {
            $value = ['issuer' => $old['issuer'] ?: $c->state->id] + $old;
        }

        return Field::make('money', $name, $label, $value, $props + ['currencies' => $c->node->ui()->currencies($c->state)]);
    }

    /** Zahlenfeld für Mengen und Prozente mit Komma. @param array<string, mixed> $props */
    protected static function numberField(Context $c, string $name, string $label, string $value = '', array $props = [], string $form = ''): Field
    {
        return Field::text($name, $label, (string)$c->old($name, \str_replace('.', ',', $value), $form), $props + ['inputmode' => 'decimal', 'max' => 30]);
    }

    protected static function pageNumber(Context $c): int
    {
        return $c->page();
    }

    /** @param array<string, string> $params @return list<Block> */
    protected static function pages(int $page, int $total, string $route, array $params = [], int $perPage = self::PER_PAGE): array
    {
        $pages = \max(1, (int)\ceil($total / $perPage));

        return $pages === 1 ? [] : [Block::pages($page, $pages, $route, \array_filter($params, static fn (string $v): bool => $v !== ''))];
    }

    /** Konten mit Inhaber und verfügbarem Guthaben. @param list<Account> $accounts */
    protected function accountTable(Context $c, array $accounts): Block
    {
        $funds = $this->funds($c, $accounts);
        $names = $this->bank->names(\array_map(static fn (Account $a): string => $a->holderId, $accounts));

        return Block::table(['account' => 'Konto', 'holder:clear' => 'Inhaber', 'balance:num' => 'Verfügbar'], \array_map(static fn (Account $a): array => [
            '_route' => 'bank/konten/' . $a->number, 'account' => Inline::stack($a->title ?: $a->kindTitle(), $a->formatted()), 'holder' => $names[$a->holderId],
            'balance' => $a->type->money ? $funds[$a->number] : Inline::link('Bestand ansehen', 'bank/konten/' . $a->number),
        ], $accounts));
    }

    /** Aktive Konten, die die Person einsehen darf, die der eigenen Figur zuerst. @return list<Account> */
    protected function ownAccounts(Context $c): array
    {
        return $this->bank->keeper()->isApp($c->state) ? [] : $this->ownFirst($c, $this->bank->ledger()->accounts($c->state, ['holders' => \array_keys($c->principalOptions('bank.view')), 'kinds' => $this->bank->kinds()->with(static fn (Kind $k): bool => $k->requestable), 'status' => 'active']));
    }

    /** Hinweis, wenn µLink die Konten nicht führt, null: Es führt sie. */
    protected function keeperNotice(Context $c): ?Block
    {
        $keeper = $this->bank->keeper();
        if ($keeper->isApp($c->state)) {
            return Block::notice('Die Konten führt hier eine eigene Bank-App. Kontostände, Überweisungen und Anträge findest du dort.', 'info', new Button('Bank-App öffnen', $keeper->address($c->state), [], '', true));
        }

        return $keeper->isBuiltin($c->state) ? null : Block::notice('Konten sind hier ausgeschaltet. Zahlungen meldest und bestätigst du von Hand.', 'info', $c->isGameMaster() ? new Button('Einstellungen öffnen', 'bank/einstellungen') : null);
    }

    /** Felder der Grundeinrichtung, soweit noch etwas fehlt. @return list<Field> */
    protected function setupFields(Context $c): array
    {
        $institutions = [];
        foreach ($this->node->entities()->listLocal($c->state, ['institution', 'bank']) as $entity) {
            $institutions[$entity->id] = $entity->name;
        }

        return [
            ...($this->bank->currencies()->main($c->state) !== '' ? [] : [
                Field::text('name', 'Name der Währung', $c->old('name', '', 'setup'), ['required' => true, 'max' => 60, 'placeholder' => 'Taler']), Field::text('code', 'Kürzel', $c->old('code', '', 'setup'), ['required' => true, 'max' => 8, 'placeholder' => 'TAL', 'help' => '2 bis 8 Großbuchstaben. Das Kürzel lässt sich später nicht mehr ändern.']),
                Field::make('number', 'decimals', 'Nachkommastellen', $c->old('decimals', '2', 'setup'), ['required' => true, 'min' => 0, 'max' => 4]),
            ]),
            ...($this->bank->banks()->central($c->state) !== null ? [] : [
                ...($institutions === [] ? [] : [Field::select('bank', 'Zentralbank', ['' => 'Neu gründen'] + $institutions, $c->old('bank', '', 'setup'))]), Field::text('bankName', $institutions === [] ? 'Name der Zentralbank' : 'Name, falls neu', $c->old('bankName', "Zentralbank {$c->state->name}", 'setup'), ['max' => 120]),
            ]),
        ];
    }

    /** @return array{code: string, name: string, decimals: int, bank: string, treasury: string, step: string} */
    protected static function setupInput(Context $c): array
    {
        return [
            'code' => $c->post('code'), 'name' => $c->post('name'), 'decimals' => (int)$c->post('decimals', '2'), 'bank' => $c->post('bank') === '' ? $c->post('bankName') : $c->post('bank'),
            'treasury' => self::decimal($c, 'treasury', 'Staatskasse', false) ?: '0', 'step' => $c->stepId(),
        ];
    }

    /** Wer bei einem Teilnehmer ein Amt mit dieser Befugnis hat. */
    protected function officials(string $principal, string $scope): string|Inline
    {
        $names = \array_map($this->name(...), $this->node->authority()->holdersOf($principal, $scope));

        return $names === [] ? Inline::badge('Noch niemand', 'warning') : \implode(', ', \array_slice($names, 0, 5));
    }
}
