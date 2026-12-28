<?php

declare(strict_types=1);

namespace MuLink\Ui\Screens;

use MuLink\Http\Response;
use MuLink\Support\UserError;
use MuLink\Ui\Block;
use MuLink\Ui\Context;
use MuLink\Ui\Field;
use MuLink\Ui\Page;
use MuLink\Ui\Ui;

/** Mengengrenzen für Konten und für Abrufe bei anderen Servern. */
final class LimitScreen extends Screen
{
    private const ROUTE = 'verwaltung/grenzen';

    public function register(Ui $ui): void
    {
        $ui->route(self::ROUTE, $this->limits(...), ['operator' => true, 'nav' => 'grenzen']);
        $ui->nav('admin', 'grenzen', 'Grenzen', self::ROUTE, ['icon' => 'gauge-high', 'under' => 'einstellungen', 'visible' => static fn (Context $c): bool => $c->isOperator()]);
    }

    private function limits(Context $c): Page|Response
    {
        $quotas = $this->node->quotas();
        $kinds = $quotas->kinds($c->state);
        if ($c->isPost()) {
            $limits = [];
            foreach (\array_keys($kinds) as $kind) {
                $limits[$kind] = [self::number($c, $kind, 0, 1000000), self::number($c, $kind . '_new', 0, 1000000)];
            }
            $quotas->save($limits, self::number($c, 'new_days', 0, 365) ?? 0);
            $this->node->settings->set('', 'parallel_fetches', self::number($c, 'parallel', 3, 100) ?? $this->node->http->parallel());
            $this->node->audit()->add($c->state->id, $c->accountId(), 'limits.save', []);

            return $c->redirect(self::ROUTE, 'Die Grenzen gelten ab sofort.');
        }
        $limits = $quotas->limits();
        $sets = [];
        foreach ($kinds as $kind => $k) {
            $field = static fn (string $name, string $label, ?int $value, int $default): Field => Field::make('number', $name, $label, $c->old($name, $value === null ? '' : (string)$value), ['min' => 0, 'max' => 1000000, 'help' => "Vorgabe: {$default}"]);
            $sets[] = Block::fieldset($k['title'], [$field($kind, 'Für alle', $limits[$kind][0], $k['limit']), $field($kind . '_new', 'Für neue Konten', $limits[$kind][1], $k['new'])], $k['help'] . '.');
        }

        return new Page('Grenzen', [
            Block::notice('Ein leeres Feld heißt: keine Grenze. Behörden, der Staat und die Automatik haben nie eine.', 'info'),
            Block::form(self::ROUTE, [
                Field::make('number', 'new_days', 'So viele Tage gilt ein Konto als neu', $c->old('new_days', (string)$quotas->newDays()), ['min' => 0, 'max' => 365, 'help' => 'Mit 0 gelten für alle dieselben Werte.']),
                ...$sets,
                Block::fieldset('Abrufe bei anderen Servern', [Field::make('number', 'parallel', 'Gleichzeitige Abrufe höchstens', $c->old('parallel', (string)$this->node->http->parallel()), ['min' => 3, 'max' => 100, 'required' => true])], 'Jeder Abruf belegt so lange einen Prozess, bis der andere Server antwortet. Erlaube höchstens die Hälfte der PHP-Prozesse dieses Servers.'),
            ]),
        ], 'So viel darf ein einzelnes Konto. Die Grenzen schützen deinen Server und deine Partner vor Überlastung und Werbung.');
    }

    private static function number(Context $c, string $name, int $min, int $max): ?int
    {
        $value = $c->post($name);
        if ($value === '') {
            return null;
        }
        if (\preg_match('/^\d{1,7}$/D', $value) !== 1 || (int)$value < $min || (int)$value > $max) {
            throw new UserError("Bitte gib eine ganze Zahl von {$min} bis " . \number_format($max, 0, ',', '.') . ' ein.', $name);
        }

        return (int)$value;
    }
}
