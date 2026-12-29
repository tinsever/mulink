<?php

declare(strict_types=1);

namespace MuLink\Modules;

use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Support\UserError;

/**
 * Umfang eines Staates: Wie viel von µLink bekommen seine Mitglieder zu sehen?
 *
 * Bis zum Umfang „Wirtschaft“ zeigt das Menü nur die gewählten Bausteine. Figuren und Rechte ergeben sich von selbst, siehe
 * `Identity\Members`. Ein kleinerer Umfang löscht nichts: Was wegfällt, kommt mit dem größeren zurück.
 */
final class Extent
{
    public const PLAIN = 'einfach';

    public const ECONOMY = 'wirtschaft';

    public const WHOLE = 'staat';

    /** Vom kleinsten zum größten. */
    public const ALL = [
        self::PLAIN => ['Einfach verbinden', 'Nur, was ihr zusammen benutzt. Alles andere bleibt unsichtbar.'],
        self::ECONOMY => ['Mit Wirtschaft', 'Dazu Firmen, Waren und ein Markt. Auf Wunsch auch eine Börse.'],
        self::WHOLE => ['Ganzer Staat', 'Dazu Behörden, Ausweise und Diplomatie. Für alle, die Verwaltung spielen wollen.'],
    ];

    /** Menüpunkte und Bausteine, die es ohne Verwaltung gibt. */
    public const SMALL = [self::PLAIN, self::ECONOMY];

    public const EVERY = [self::PLAIN, self::ECONOMY, self::WHOLE];

    /** Bereiche, die auch im kleinen Umfang bleiben. Über „Leistungen“ finden Partner Bank und Flughafen. */
    private const KEPT = ['services', 'mail'];

    /** @var array<string, array{kit: Kit, sort: int}> */
    private array $kits = [];

    /** @var array<string, callable> Vorgangsart → Mitteilungen im kleinen Umfang */
    private array $tellers = [];

    public function __construct(private readonly Node $node)
    {
    }

    /** Staaten aus der Zeit vor der Auswahl haben alles. */
    public function of(State $state): string
    {
        $saved = $this->node->settings->get($state->id, 'extent', self::WHOLE);

        return isset(self::ALL[$saved]) ? $saved : self::WHOLE;
    }

    /** Kommt der Staat ohne Figuren, Ämter und Behörden aus? */
    public function isPlain(State $state): bool
    {
        return $this->of($state) !== self::WHOLE;
    }

    // Einrichtung

    /** Beginnt die Einrichtung eines neuen Staates mit dem kleinsten Umfang. */
    public function begin(State $state): void
    {
        $this->node->settings->set($state->id, 'setup', ['first' => true]);
        $this->change($state, self::PLAIN);
        $this->node->areas()->save($state, ['mail' => ['mode' => Areas::OFF]]);
        $this->remember($state, 'extent_areas', ['mail']);
        $this->node->members()->lead($state, $state->entityId());
    }

    /** Hat der Betreiber die erste Einrichtung noch vor sich? */
    public function isBeginning(State $state): bool
    {
        return ($this->setup($state)['first'] ?? false) === true;
    }

    /** Was sich die Einrichtung zwischen ihren Schritten merkt. @return array<string, mixed> */
    public function setup(State $state): array
    {
        return (array)$this->node->settings->get($state->id, 'setup', []);
    }

    /** @param array<string, mixed> $set */
    public function note(State $state, array $set): void
    {
        $this->node->settings->set($state->id, 'setup', $set + $this->setup($state));
    }

    public function finish(State $state): void
    {
        $this->node->settings->set($state->id, 'setup', new \stdClass());
    }

    // Umfang

    public function change(State $state, string $extent): void
    {
        if (!isset(self::ALL[$extent])) {
            throw new UserError('Bitte wähle, was du machen möchtest: ' . \implode(', ', \array_keys(self::ALL)) . '.', 'extent');
        }
        $this->node->states()->requireHere($state);
        $this->node->db->transaction(function () use ($state, $extent): void {
            $this->node->settings->set($state->id, 'extent', $extent);
            $level = self::level($extent);
            $this->withdrawModules($state, $level);
            $this->changeAreas($state, $extent === self::WHOLE);
            foreach ((array)$this->node->settings->get($state->id, 'extent_modules', []) as $id) {
                $module = $this->node->modules()->find((string)$id);
                if ($module !== null && self::levelOf($module) <= $level) {
                    $this->node->modules()->enable($state, $module->id());
                }
            }
            $this->node->settings->set($state->id, 'extent_modules', \array_values(\array_filter(
                (array)$this->node->settings->get($state->id, 'extent_modules', []),
                fn (mixed $id): bool => $this->node->modules()->find((string)$id) !== null && !$this->node->modules()->isActive($state, (string)$id)
            )));
        });
        $this->node->ui()->forget();
    }

    private static function level(string $extent): int
    {
        return (int)\array_search($extent, \array_keys(self::ALL), true);
    }

    /** Ein Modul nennt in `module.json` unter `extent`, ab welchem Umfang es mitspielt. Ohne Angabe gehört es zum ganzen Staat. */
    private static function levelOf(Module $module): int
    {
        return self::level((string)($module->manifest['extent'] ?? self::WHOLE));
    }

    /** Schaltet Module aus, die nicht zum Umfang gehören, zuerst die, auf denen kein anderes aufbaut. */
    private function withdrawModules(State $state, int $level): void
    {
        $modules = $this->node->modules();
        $leaving = \array_keys(\array_filter($modules->active($state), static fn (Module $m): bool => self::levelOf($m) > $level));
        $this->remember($state, 'extent_modules', $leaving);
        while ($leaving !== []) {
            $free = \array_filter($leaving, static fn (string $id): bool => \array_filter($leaving, static fn (string $other): bool => $other !== $id && \array_key_exists($id, $modules->needs($other))) === []);
            foreach ($free ?: $leaving as $id) {
                $modules->setActive($state, $id, false);
            }
            $leaving = $free === [] ? [] : \array_diff($leaving, $free);
        }
    }

    private function changeAreas(State $state, bool $whole): void
    {
        $areas = $this->node->areas();
        if ($whole) {
            $areas->save($state, \array_fill_keys(\array_filter((array)$this->node->settings->get($state->id, 'extent_areas', []), fn (mixed $key): bool => $areas->isOff($state, (string)$key)), ['mode' => Areas::BUILTIN]));
            $this->node->settings->set($state->id, 'extent_areas', []);

            return;
        }
        $keep = \array_fill_keys(self::KEPT, true);
        foreach ($this->node->modules()->active($state) as $module) {
            $keep += \array_filter((array)($module->manifest['areas'] ?? []), static fn (mixed $use): bool => ($use['required'] ?? false) === true);
        }
        // Ein eigenes Portal bleibt angeschlossen. Darüber entscheidet nur der Betreiber selbst.
        $off = \array_values(\array_filter(\array_keys(\array_diff_key($areas->all(), $keep)), static fn (string $key): bool => $areas->isBuiltin($state, $key)));
        $this->remember($state, 'extent_areas', $off);
        $areas->save($state, \array_fill_keys($off, ['mode' => Areas::OFF]));
    }

    /** @param list<string> $added */
    private function remember(State $state, string $setting, array $added): void
    {
        $this->node->settings->set($state->id, $setting, \array_values(\array_unique([...(array)$this->node->settings->get($state->id, $setting, []), ...$added])));
    }

    // Bausteine

    /** Meldet einen Baustein an, meist aus einem Modul. */
    public function offer(string $id, Kit $kit, int $sort = 50): void
    {
        $this->kits[$id] = ['kit' => $kit, 'sort' => $sort];
        \uasort($this->kits, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);
    }

    /**
     * Mitteilungen zu einer Vorgangsart, solange der Staat keine Verwaltung hat. Ohne sie bekäme die Leitung zu jeder Überweisung Post,
     * und jede Mitteilung führte in eine Akte.
     *
     * @param callable(State, CaseFile, array<string, mixed>): list<array{0: string, 1: string, 2: string, 3: string}> $teller Schritt → Empfänger,
     *        Titel, Text und Ziel. Nimmt das andere Land den Schritt nicht an, heißt die Aktion `_rejected`.
     */
    public function tell(string $type, callable $teller): void
    {
        $this->tellers[$type] = $teller;
    }

    /** @param array<string, mixed> $step @return list<array{0: string, 1: string, 2: string, 3: string}>|null null: Es gelten die üblichen Mitteilungen */
    public function news(State $state, CaseFile $case, array $step): ?array
    {
        $teller = $this->tellers[$case->type()] ?? null;

        return $teller === null || !$this->isPlain($state) ? null : $teller($state, $case, $step);
    }

    /** Bausteine für die Auswahl. Die Wirtschaft hat einen eigenen Schritt und steht hier nicht. @return array<string, Kit> */
    public function kits(): array
    {
        return \array_diff_key(\array_map(static fn (array $k): Kit => $k['kit'], $this->kits), [self::ECONOMY => 1]);
    }

    /** Der Baustein für die Wirtschaft, falls das Modul installiert ist. */
    public function economy(): ?Kit
    {
        return $this->kits[self::ECONOMY]['kit'] ?? null;
    }

    /** Umfänge, die es mit den installierten Modulen gibt. @return array<string, array{0: string, 1: string}> */
    public function choices(): array
    {
        $choices = \array_filter(self::ALL, fn (string $extent): bool => $extent !== self::ECONOMY || $this->economy() !== null, \ARRAY_FILTER_USE_KEY);
        $titles = \array_values(\array_map(static fn (Kit $kit): string => $kit->title(), $this->kits()));
        $last = \array_pop($titles);
        $choices[self::PLAIN][1] = ($titles === [] ? $last : \implode(', ', $titles) . ' oder ' . $last) . '. ' . (\count($titles) > 0 ? 'Du suchst dir aus, was du davon brauchst.' : 'Mehr sehen deine Mitglieder nicht.');

        return $choices;
    }

    /** Wohin es nach der Anmeldung geht: zum ersten Baustein. */
    public function home(State $state): ?string
    {
        foreach ($this->kits() as $kit) {
            if ($kit->isOn($state)) {
                return $kit->route();
            }
        }

        return null;
    }
}
