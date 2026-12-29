<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Modules\Kit;
use MuLink\Node;
use MuLink\Support\UserError;
use MuLink\Ui\Context;
use MuLink\Ui\Field;

/** Baustein „Wirtschaft“: Firmen, Waren und Markt, so tief wie gewünscht, auf Wunsch mit Börse. */
final class EconomyKit implements Kit
{
    /** Ohne „Von Hand“, denn die Bank führt hier immer Konten. */
    private const DEPTHS = ['accounts', 'stock', 'full'];

    private const EXCHANGE = 'boerse';

    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    public function title(): string
    {
        return 'Wirtschaft';
    }

    public function text(): string
    {
        return 'Firmen, Waren und ein Markt, auch mit anderen Ländern.';
    }

    public function route(): string
    {
        return 'wirtschaft';
    }

    public function isOn(State $state): bool
    {
        return $this->node->modules()->isActive($state, 'wisim');
    }

    public function isReady(State $state): bool
    {
        return $this->isOn($state) && $this->wisim->depth()->areas($state) !== [];
    }

    public function defaults(State $state): array
    {
        $depth = $this->isOn($state) ? Depth::presetOf($this->wisim->depth()->areas($state)) : null;
        $population = $this->isOn($state) ? (int)$this->wisim->depth()->setting($state, 'population') : 0;

        return [
            'wirtschaft_depth' => \in_array($depth, self::DEPTHS, true) ? $depth : self::DEPTHS[0], 'wirtschaft_population' => \number_format($population ?: 100000, 0, ',', '.'), 'wirtschaft_profile' => 'balanced', 'wirtschaft_exchange' => '',
        ];
    }

    public function fields(Context $c): array
    {
        $values = $this->defaults($c->state);

        return [
            Field::radio('wirtschaft_depth', 'Wie viel läuft von selbst?', [self::DEPTHS[0] => ['Nur Konten', 'Firmen bieten Waren an und schreiben Rechnungen, bezahlt wird vom Konto. Bestände zählt niemand.']] + \array_map(static fn (string $key): array => [Depth::PRESETS[$key][0], Depth::PRESETS[$key][1]], \array_combine(self::DEPTHS, self::DEPTHS)), (string)$c->old('wirtschaft_depth', $values['wirtschaft_depth']), ['required' => true]),
            Field::text('wirtschaft_population', 'Einwohner', $c->old('wirtschaft_population', $values['wirtschaft_population']), ['max' => 30, 'settled' => true, 'help' => 'Auch „80 Mio.“ geht.']),
            Field::select('wirtschaft_profile', 'Art des Landes', \array_map(static fn (array $p): string => "{$p[0]}: {$p[1]}", Sectors::PROFILES), (string)$c->old('wirtschaft_profile', $values['wirtschaft_profile']), ['help' => 'Zählt nur beim automatischen Kreislauf.']),
            ...($this->node->modules()->find(self::EXCHANGE) === null ? [] : [Field::checkbox('wirtschaft_exchange', 'Dazu eine Börse', (bool)$c->old('wirtschaft_exchange', $this->node->modules()->isActive($c->state, self::EXCHANGE)), ['help' => 'Firmen geben Aktien und Anleihen aus.'])]),
        ];
    }

    public function start(State $state, Actor $actor, array $values): void
    {
        $preset = $values['wirtschaft_depth'];
        if (!\in_array($preset, self::DEPTHS, true) || !isset(Sectors::PROFILES[$values['wirtschaft_profile']])) {
            throw new UserError('Bitte triff eine Auswahl.', \in_array($preset, self::DEPTHS, true) ? 'wirtschaft_profile' : 'wirtschaft_depth');
        }
        $population = Pages\Nation::people($values['wirtschaft_population'], 'wirtschaft_population');
        $this->node->modules()->enable($state, 'wisim');
        $depth = $this->wisim->depth();
        $depth->change($state, Depth::PRESETS[$preset][2]);
        $depth->save($state, ['population' => $population]);
        $this->wisim->goods()->ensureCategories($state);
        // Die Bank steht schon. Dazu kommen die Kassen von Staat und Haushalten.
        $this->wisim->setUp($state, $actor, ['code' => '', 'name' => '', 'decimals' => 2, 'bank' => 'Zentralbank ' . $state->name, 'treasury' => '0', 'households' => '0', 'step' => 'kit']);
        if ($preset === 'full' && !$this->wisim->nation()->isBuilt($state)) {
            $this->wisim->nation()->build($state, $actor, ['population' => $population, 'income' => '2000', 'vat' => '19', 'companies' => 1, 'growth' => '0', 'modes' => $this->wisim->nation()->modes($state, $values['wirtschaft_profile'])]);
        }
        if ($values['wirtschaft_exchange'] === '1') {
            $this->node->modules()->enable($state, self::EXCHANGE);
        }
    }

    public function stop(State $state): void
    {
        if ($this->node->modules()->isActive($state, self::EXCHANGE)) {
            $this->node->modules()->setActive($state, self::EXCHANGE, false);
        }
        $this->node->modules()->setActive($state, 'wisim', false);
    }

    public function controls(Context $c): array
    {
        return [];
    }

    public function save(Context $c): void
    {
    }
}
