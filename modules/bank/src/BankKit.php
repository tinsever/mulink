<?php

declare(strict_types=1);

namespace MuLink\Bank;

use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Federation\States;
use MuLink\Identity\Actor;
use MuLink\Identity\Entity;
use MuLink\Modules\Kit;
use MuLink\Node;
use MuLink\Support\UserError;
use MuLink\Ui\CaseForm;
use MuLink\Ui\Context;
use MuLink\Ui\Field;

/** Baustein „Bank“: Bank, Währung, Kasse und ein Konto für jedes Mitglied. */
final class BankKit implements Kit
{
    public function __construct(private readonly Node $node, private readonly Bank $bank)
    {
    }

    public function title(): string
    {
        return 'Bank';
    }

    public function text(): string
    {
        return 'Konten und Überweisungen, auch in andere Länder.';
    }

    public function route(): string
    {
        return Pages\Own::ROUTE;
    }

    public function isOn(State $state): bool
    {
        return $this->node->modules()->isActive($state, 'bank');
    }

    public function isReady(State $state): bool
    {
        return $this->bank->banks()->central($state) !== null && $this->bank->currencies()->main($state) !== '';
    }

    public function defaults(State $state): array
    {
        $letters = \strtoupper((string)\preg_replace('/[^a-z]/', '', $state->handle));
        $name = States::shortName($state->name);

        return ['bank_name' => 'Bank von ' . \mb_substr($name, 0, 100), 'bank_currency' => \mb_substr($name, 0, 40) . '-Taler', 'bank_code' => \str_pad(\substr($letters, 0, 2), 2, 'X') . 'T', 'bank_start' => '1.000'];
    }

    public function fields(Context $c): array
    {
        $values = $this->defaults($c->state);

        return [
            Field::text('bank_name', 'Name der Bank', $c->old('bank_name', $values['bank_name']), ['max' => 120, 'settled' => true]),
            Field::text('bank_currency', 'Währung', $c->old('bank_currency', $values['bank_currency']), ['max' => 60, 'settled' => true]),
            Field::text('bank_code', 'Kürzel der Währung', $c->old('bank_code', $values['bank_code']), ['max' => 8, 'settled' => true]),
            $this->startField($c, $values['bank_start']),
        ];
    }

    private function startField(Context $c, string $value): Field
    {
        return Field::text('bank_start', 'Startguthaben für jedes Mitglied', $c->old('bank_start', $value), ['inputmode' => 'decimal', 'max' => 20, 'settled' => true, 'help' => 'Jedes Mitglied bekommt sein Konto von selbst.']);
    }

    public function start(State $state, Actor $actor, array $values): void
    {
        $this->node->modules()->enable($state, 'bank');
        $keeper = $this->bank->keeper();
        if ($keeper->mode($state) === Keeper::MANUAL) {
            $keeper->change($state, Keeper::BUILTIN);
        }
        if ($this->isReady($state)) {
            return;
        }
        $this->bank->save($state, ['startMoney' => self::amount($values['bank_start'])]);
        try {
            $this->bank->banks()->setUp($state, $actor, ['code' => \strtoupper(\trim($values['bank_code'])), 'name' => $values['bank_currency'], 'decimals' => 2, 'bank' => $values['bank_name'], 'treasury' => '100000', 'step' => 'kit']);
        } catch (UserError $e) {
            throw new UserError($e->getMessage(), ['code' => 'bank_code', 'name' => 'bank_name'][$e->field ?? ''] ?? $e->field);
        }
        $central = $this->bank->banks()->central($state) ?? throw new \LogicException('Die Bank fehlt.');
        $this->node->members()->lead($state, $central->id);
        // Daran erkennen Partner, an welche Bank sie Geld für Mitglieder dieses Staates schicken.
        $this->node->offers()->save($state, null, $central, 'bank.account', 'Girokonto', 'Ein Konto für Geschäfte in diesem Land.');
    }

    /** Wer Geld bekommt, erfährt es. Wer welches schickt, nur, wenn es zurückkommt. @param array<string, mixed> $step @return list<array{0: string, 1: string, 2: string, 3: string}> */
    public function news(State $state, CaseFile $case, array $step): array
    {
        $asset = Money::asset($case->value('amount'));
        $sum = CaseForm::number($case->value('amount')['amount'], $this->bank->currencies()->decimals($state, $asset)) . ' ' . Money::parts($asset)[0];
        if ($step['action'] === 'credit') {
            return Entity::stateOf($case->partyId('payee')) !== $state->id ? [] : [[$case->partyId('payee'), "{$sum} von {$case->party('payer')['name']}", (string)$case->value('purpose', ''), $this->route()]];
        }

        return !\in_array($step['action'], ['reject', 'decline', '_rejected'], true) || Entity::stateOf($case->partyId('payer')) !== $state->id ? []
            : [[$case->partyId('payer'), "{$sum} an {$case->party('payee')['name']} kamen zurück", 'Das Geld ist wieder auf deinem Konto.', $this->route()]];
    }

    private static function amount(string $text): string
    {
        $amount = CaseForm::decimal($text === '' ? '0' : $text, 'Startguthaben', 'bank_start');
        if (\str_starts_with($amount, '-') || Num::scale($amount) > 2) {
            throw new UserError('Das Startguthaben ist null oder mehr, mit höchstens zwei Nachkommastellen.', 'bank_start');
        }

        return $amount;
    }

    public function stop(State $state): void
    {
        $this->node->modules()->setActive($state, 'bank', false);
    }

    public function controls(Context $c): array
    {
        return [$this->startField($c, \str_replace('.', ',', $this->bank->setting($c->state, 'startMoney') ?: '0'))];
    }

    public function save(Context $c): void
    {
        $this->bank->save($c->state, ['startMoney' => self::amount($c->post('bank_start'))]);
    }
}
