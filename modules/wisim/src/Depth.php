<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use MuLink\Bank\Days;
use MuLink\Bank\Keeper;
use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Support\UserError;

/**
 * Wie tief ein Staat simuliert. Jeder Bereich lässt sich einzeln schalten, vorhandene Daten bleiben immer erhalten.
 *
 * Ob es Konten gibt, steht nur an einer Stelle: im Schalter des Bankmoduls, siehe `Keeper`. Der Bereich „Konten“ gilt als
 * eingeschaltet, solange µLink das Kontobuch führt.
 */
final class Depth
{
    /** Bereich → Titel, was er tut, was ohne ihn geschieht */
    public const AREAS = [
        'accounts' => ['Konten', 'Guthaben, Überweisungen und Zahlungseingänge führt das Kontobuch.', 'Zahlungen meldest und bestätigst du von Hand.'],
        'stock' => ['Lager', 'Versand und Eingang ändern die Bestände. Verkauft wird nur, was da ist.', 'Mengen stehen nur in Bestellungen und Lieferscheinen.'],
        'taxes' => ['Steuern und Zoll', 'Umsatzsteuer, Zölle und Einfuhrabgaben werden berechnet. Mit Konten bucht der Staat sie selbst ein.', 'Es fallen keine Abgaben an. Sanktionen gelten trotzdem.'],
        'production' => ['Produktion', 'Betriebe stellen nach Rezepten Waren her und verbrauchen dafür Rohstoffe und Löhne.', 'Neue Ware buchst du von Hand ein.'],
        'automation' => ['Automatik', 'Betriebe, Haushalte und Unternehmen mit eigenen Regeln arbeiten von selbst.', 'Jeder Schritt wartet auf eine Person.'],
    ];

    public const PRESETS = [
        'manual' => ['Von Hand', 'Du bestellst, lieferst und bezahlst über Vorgänge. Niemand rechnet nach. Gut für den Anfang und für Foren.', []],
        'accounts' => ['Mit Konten', 'Dazu kommen Banken, Konten und Überweisungen. Rechnungen gelten als bezahlt, sobald das Geld da ist.', ['accounts']],
        'stock' => ['Mit Lager', 'Dazu kommen Bestände, Steuern und Zoll. Waren entstehen und verschwinden nur noch mit Beleg.', ['accounts', 'stock', 'taxes']],
        'full' => ['Automatischer Kreislauf', 'Betriebe produzieren, Haushalte kaufen ein, Unternehmen handeln nach ihren Regeln. Du greifst nur ein, wenn du willst.', ['accounts', 'stock', 'taxes', 'production', 'automation']],
    ];

    /** Einstellungen, die neben den Bereichen gespeichert werden, mit Vorgabe */
    public const DEFAULTS = [
        'population' => 0,
        'populationGrowth' => '0',
        'populationRest' => '0',
        'nation' => [],
        'exportTax' => false,
        'importTax' => true,
        'publicSpending' => '10',
        'catchUpDays' => 7,
        'publishStatistics' => 'weekly',
        'invoiceDays' => 14,
        'householdAccount' => '',
        'treasuryAccount' => '',
    ];

    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    /** Eine neue Wirtschaft beginnt von Hand. Hat schon jemand gewählt oder Banken angelegt, bleibt es dabei. */
    public function begin(State $state): void
    {
        $bank = $this->wisim->bank();
        if (!$bank->keeper()->isChosen($state) && $bank->banks()->all($state) === [] && $bank->currencies()->all($state) === []) {
            $bank->keeper()->change($state, Keeper::MANUAL);
        }
    }

    /** @return array<string, mixed> */
    public function settings(State $state): array
    {
        return $this->node->modules()->settings($state, 'wisim') + self::DEFAULTS;
    }

    public function setting(State $state, string $name): mixed
    {
        return $this->settings($state)[$name] ?? null;
    }

    /** @param array<string, mixed> $set */
    public function save(State $state, array $set): void
    {
        $this->node->modules()->saveSettings($state, 'wisim', $set + $this->node->modules()->settings($state, 'wisim'));
    }

    /** @return list<string> eingeschaltete Bereiche */
    public function areas(State $state): array
    {
        $settings = $this->node->modules()->settings($state, 'wisim');
        $areas = $settings['areas'] ?? self::PRESETS[$settings['depth'] ?? 'manual'][2] ?? [];

        $areas = [...\array_diff((array)$areas, ['accounts']), ...($this->wisim->bank()->keeper()->isBuiltin($state) ? ['accounts'] : [])];

        return \array_values(\array_intersect(\array_keys(self::AREAS), $areas));
    }

    public function has(State $state, string $area): bool
    {
        return \in_array($area, $this->areas($state), true);
    }

    /** Name der Voreinstellung oder „Eigene Auswahl“. */
    public function title(State $state): string
    {
        $preset = self::presetOf($this->areas($state));

        return $preset === null ? 'Eigene Auswahl' : self::PRESETS[$preset][0];
    }

    /** @param list<string> $areas */
    public static function presetOf(array $areas): ?string
    {
        \sort($areas);
        foreach (self::PRESETS as $key => [, , $wanted]) {
            \sort($wanted);
            if ($wanted === $areas) {
                return $key;
            }
        }

        return null;
    }

    /** @param list<string> $areas */
    public function change(State $state, array $areas): void
    {
        $areas = \array_values(\array_intersect(\array_keys(self::AREAS), $areas));
        if (\in_array('production', $areas, true) && !\in_array('stock', $areas, true)) {
            throw new UserError('Die Produktion braucht das Lager. Schalte beides ein oder lass beides aus.', 'areas');
        }
        $keeper = $this->wisim->bank()->keeper();
        $accounts = \in_array('accounts', $areas, true);
        if ($accounts && $keeper->isApp($state)) {
            throw new UserError('Die Konten führt hier eine eigene Bank-App. Wähle Bereiche ohne „Konten“ oder stelle das Kontobuch in den Einstellungen der Bank auf µLink um.', 'areas');
        }
        $before = $this->areas($state);
        $this->save($state, ['areas' => $areas, 'depth' => self::presetOf($areas) ?? 'custom']);
        if (!$keeper->isApp($state) && $accounts !== $keeper->isBuiltin($state)) {
            $keeper->change($state, $accounts ? Keeper::BUILTIN : Keeper::MANUAL);
        }
        $this->node->fire('wisim.depth', ['state' => $state->id, 'before' => $before, 'after' => $areas]);
    }

    // Tage, siehe `MuLink\Bank\Days`

    public function day(int $time): string
    {
        return $this->wisim->bank()->days()->day($time);
    }

    /** Erste Sekunde eines Tages. */
    public function dayStart(string $day): int
    {
        return $this->wisim->bank()->days()->dayStart($day);
    }

    public static function addDays(string $day, int $days): string
    {
        return Days::addDays($day, $days);
    }
}
