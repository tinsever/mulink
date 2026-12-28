<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use Brick\Math\BigDecimal;
use MuLink\Bank\Num;
use MuLink\Federation\State;
use MuLink\Node;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;
use MuLink\Support\UserError;

/**
 * Rezepte, Betriebe und Läufe. Einsatz und Lohn fallen am Anfang an, die Ware entsteht am Ende.
 */
final class Production
{
    private const NO_WAGES = 'Das Geld für die Löhne reicht nicht.';

    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    // Rezepte

    /** @return list<array<string, mixed>> */
    public function recipes(State $state, bool $onlyActive = true): array
    {
        return \array_map(self::decode(...), $this->node->db->all('SELECT * FROM {wisim_recipe} WHERE state_id = ?' . ($onlyActive ? ' AND active = 1' : '') . ' ORDER BY name, id', [$state->id]));
    }

    /** @return array<string, mixed> */
    public function recipe(State $state, string $id): array
    {
        return self::decode($this->node->db->one('SELECT * FROM {wisim_recipe} WHERE state_id = ? AND id = ?', [$state->id, $id]) ?? throw UserError::notFound('Dieses Rezept'));
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function decode(array $row): array
    {
        return ['inputs' => Codec::stored($row['inputs']), 'outputs' => Codec::stored($row['outputs'])] + $row;
    }

    /**
     * @param list<array{good: string, quantity: string}> $inputs je Ansatz
     * @param list<array{good: string, quantity: string}> $outputs je Ansatz
     * @param string $wage Lohn je Ansatz in der Hauptwährung
     */
    public function saveRecipe(State $state, ?string $id, string $name, array $inputs, array $outputs, int $hours, string $wage, bool $active = true): string
    {
        $name = \trim($name);
        if ($name === '' || \mb_strlen($name) > 120) {
            throw new UserError('Bitte gib einen Namen mit höchstens 120 Zeichen an.', 'name');
        }
        if ($outputs === []) {
            throw new UserError('Bitte gib an, was dabei entsteht.', 'outputs');
        }
        foreach (['inputs' => $inputs, 'outputs' => $outputs] as $field => $rows) {
            foreach ($rows as $row) {
                $good = $this->wisim->goods()->find($state, $row['good']);
                if ($good === null || $good['service']) {
                    throw new UserError('Bitte wähle eine Ware aus dem Katalog. Dienste lassen sich nicht herstellen.', $field);
                }
                if (!Num::of($row['quantity'])->isPositive()) {
                    throw new UserError("{$good['name']}: Bitte gib eine Menge größer als null an.", $field);
                }
            }
        }
        if ($hours < 1 || $hours > 8760) {
            throw new UserError('Die Dauer liegt zwischen einer Stunde und einem Jahr.', 'hours');
        }
        if (Num::of($wage)->isNegative()) {
            throw new UserError('Der Lohn darf nicht negativ sein.', 'wage');
        }
        $row = ['name' => $name, 'inputs' => $inputs, 'outputs' => $outputs, 'hours' => $hours, 'wage' => Num::plain($wage), 'active' => $active];
        if ($id !== null) {
            $this->recipe($state, $id);
            $this->node->db->update('wisim_recipe', $row, ['state_id' => $state->id, 'id' => $id]);

            return $id;
        }
        $id = Codec::uuid();
        $this->node->db->insert('wisim_recipe', ['state_id' => $state->id, 'id' => $id, 'created_at' => $this->node->clock->now()] + $row);

        return $id;
    }

    // Betriebe

    /** @param list<string>|null $companies null: alle @return list<array<string, mixed>> */
    public function plants(State $state, ?array $companies = null): array
    {
        if ($companies === []) {
            return [];
        }

        return $this->node->db->all(
            'SELECT p.*, r.name AS recipe_name FROM {wisim_plant} p JOIN {wisim_recipe} r ON r.state_id = p.state_id AND r.id = p.recipe_id WHERE p.state_id = ?' . ($companies === null ? '' : ' AND p.company_id IN (' . \implode(',', \array_fill(0, \count($companies), '?')) . ')') . ' ORDER BY p.name, p.id',
            [$state->id, ...($companies ?? [])]
        );
    }

    /** @return array<string, mixed> */
    public function plant(State $state, string $id): array
    {
        return $this->node->db->one('SELECT p.*, r.name AS recipe_name FROM {wisim_plant} p JOIN {wisim_recipe} r ON r.state_id = p.state_id AND r.id = p.recipe_id WHERE p.state_id = ? AND p.id = ?', [$state->id, $id]) ?? throw UserError::notFound('Dieser Betrieb');
    }

    /** @param array{name: string, recipe: string, capacity: int, auto?: bool, stockLimit?: string, active?: bool} $plant */
    public function savePlant(State $state, ?string $id, string $companyId, array $plant): string
    {
        $this->recipe($state, $plant['recipe']);
        if ($this->wisim->companies()->isDissolved($state, $companyId)) {
            throw new UserError('Dieses Unternehmen ist aufgelöst.', 'company');
        }
        if (\trim($plant['name']) === '' || \mb_strlen($plant['name']) > 120) {
            throw new UserError('Bitte gib einen Namen mit höchstens 120 Zeichen an.', 'name');
        }
        if ($plant['capacity'] < 1 || $plant['capacity'] > 1000000) {
            throw new UserError('Die Kapazität liegt zwischen 1 und 1.000.000 Ansätzen je Lauf.', 'capacity');
        }
        $limit = $plant['stockLimit'] ?? '';
        if ($limit !== '' && !Num::of($limit)->isPositive()) {
            throw new UserError('Die Lagergrenze muss größer als null sein. Lass das Feld leer, wenn es keine gibt.', 'stockLimit');
        }
        $row = [
            'name' => \trim($plant['name']), 'recipe_id' => $plant['recipe'], 'capacity' => $plant['capacity'], 'auto' => $plant['auto'] ?? false, 'stock_limit' => $limit === '' ? null : Num::plain($limit), 'active' => $plant['active'] ?? true, 'note' => null,
            'next_at' => $this->node->clock->now(),
        ];
        if ($id !== null) {
            $this->node->db->update('wisim_plant', $row, ['state_id' => $state->id, 'id' => $id, 'company_id' => $companyId]);

            return $id;
        }
        $id = Codec::uuid();
        $this->node->db->insert('wisim_plant', ['state_id' => $state->id, 'id' => $id, 'company_id' => $companyId, 'created_at' => $this->node->clock->now()] + $row);

        return $id;
    }

    /** @param list<string>|null $companies @return list<array<string, mixed>> neueste zuerst, `recipe` wie beim Start */
    public function runs(State $state, ?array $companies = null, bool $onlyRunning = false, int $limit = 30, int $offset = 0): array
    {
        if ($companies === []) {
            return [];
        }
        $rows = $this->node->db->all(
            'SELECT u.*, p.name AS plant_name FROM {wisim_run} u JOIN {wisim_plant} p ON p.state_id = u.state_id AND p.id = u.plant_id WHERE u.state_id = ?' . ($companies === null ? '' : ' AND u.company_id IN (' . \implode(',', \array_fill(0, \count($companies), '?')) . ')')
                . ($onlyRunning ? " AND u.status = 'running'" : '') . " ORDER BY u.started_at DESC, u.id LIMIT {$limit} OFFSET {$offset}",
            [$state->id, ...($companies ?? [])]
        );

        return \array_map(static fn (array $r): array => ['recipe' => Codec::stored($r['recipe'])] + $r, $rows);
    }

    private function running(State $state, string $plantId): ?array
    {
        return $this->node->db->one("SELECT * FROM {wisim_run} WHERE state_id = ? AND plant_id = ? AND status = 'running'", [$state->id, $plantId]);
    }

    /**
     * Wie viele Ansätze gerade möglich sind und woran es sonst fehlt.
     *
     * @param array<string, mixed> $plant
     * @param array<string, mixed> $recipe
     * @return array{int, string} Ansätze und Hinweis
     */
    public function possible(State $state, array $plant, array $recipe): array
    {
        $batches = (int)$plant['capacity'];
        $note = '';
        foreach ($recipe['inputs'] as $row) {
            $available = Num::of($this->wisim->stock()->level($state, $plant['company_id'], $row['good'])['available']);
            $possible = Num::floor(Num::div($available, $row['quantity']))->toInt();
            if ($possible < $batches) {
                $batches = \max(0, $possible);
                $note = 'Es fehlt: ' . $this->wisim->goods()->name($state, $row['good']);
            }
        }
        if ($plant['stock_limit'] !== null) {
            $stock = Num::of($this->wisim->stock()->level($state, $plant['company_id'], $recipe['outputs'][0]['good'])['available']);
            if ($stock->isGreaterThanOrEqualTo(Num::of($plant['stock_limit']))) {
                return [0, 'Das Lager ist voll. Die Grenze liegt bei ' . \str_replace('.', ',', $plant['stock_limit']) . '.'];
            }
        }
        if ($batches > 0 && Num::of($recipe['wage'])->isPositive() && $this->paysWages($state)) {
            $account = $this->wisim->ledger()->primary($state, $plant['company_id']);
            if ($account === null) {
                return [0, 'Das Unternehmen hat kein Girokonto für die Löhne.'];
            }
            $affordable = Num::floor(Num::div(Num::max(Num::of($this->wisim->ledger()->balance($state, $account->number, $this->wisim->currencies()->main($state))['available'] ?? '0'), Num::of('0')), $recipe['wage']))->toInt();
            if ($affordable < $batches) {
                [$batches, $note] = [$affordable, self::NO_WAGES];
            }
        }

        return [$batches, $note];
    }

    private function paysWages(State $state): bool
    {
        return $this->wisim->depth()->has($state, 'accounts') && $this->wisim->currencies()->main($state) !== '' && $this->wisim->households()->account($state) !== null;
    }

    /**
     * Startet einen Lauf: verbraucht den Einsatz und zahlt den Lohn an die Haushalte.
     *
     * @param int $at Beginn, beim Nachholen in der Vergangenheit
     */
    public function start(State $state, string $plantId, int $batches, string $actor = '', ?int $at = null): string
    {
        return $this->node->db->transaction(function () use ($state, $plantId, $batches, $actor, $at): string {
            $this->node->db->lock('wisim:plant:' . $plantId);
            $plant = $this->plant($state, $plantId);
            $recipe = $this->recipe($state, $plant['recipe_id']);
            $at ??= $this->node->clock->now();
            if (!$plant['active']) {
                throw new UserError('Dieser Betrieb ist stillgelegt.');
            }
            if ($this->wisim->companies()->isDissolved($state, $plant['company_id'])) {
                throw new UserError('Dieses Unternehmen ist aufgelöst.');
            }
            if ($this->running($state, $plantId) !== null) {
                throw new UserError('In diesem Betrieb läuft schon eine Herstellung.');
            }
            if ($batches < 1 || $batches > (int)$plant['capacity']) {
                throw new UserError("Möglich sind 1 bis {$plant['capacity']} Ansätze.", 'batches');
            }
            $wages = $this->paysWages($state) ? $this->wisim->ledger()->primary($state, $plant['company_id']) : null;
            if ($wages !== null) {
                $this->wisim->ledger()->lock($state, [$wages->number, $this->wisim->households()->account($state)->number]);
            }
            $this->wisim->stock()->lock($state, \array_map(static fn (array $r): array => [$plant['company_id'], $r['good']], $recipe['inputs']));
            [$possible, $note] = $this->possible($state, $plant, $recipe);
            if ($possible < $batches) {
                throw new UserError($note === '' ? 'So viele Ansätze sind gerade nicht möglich.' : $note . ($possible > 0 ? " Möglich sind {$possible} Ansätze." : ''), 'batches');
            }
            $id = Codec::uuid();
            $wage = Num::of($recipe['wage'])->multipliedBy($batches);
            if ($wage->isPositive() && $wages !== null) {
                $main = $this->wisim->currencies()->main($state);
                $wage = Num::round($wage, $this->wisim->currencies()->decimals($state, $main));
                if ($wage->isPositive()) {
                    $this->wisim->ledger()->transfer($state, 'wage:' . $id, $wages->number, $this->wisim->households()->account($state)->number, $main, $wage, ['kind' => 'wage', 'text' => "Löhne {$plant['name']}", 'actor' => $actor]);
                }
            }
            foreach ($recipe['inputs'] as $i => $row) {
                $this->wisim->stock()->move($state, "run:{$id}:in:{$i}", $plant['company_id'], $row['good'], Num::of($row['quantity'])->multipliedBy($batches)->negated(), ['kind' => 'consumption', 'text' => $plant['name'], 'actor' => $actor, 'at' => $at]);
            }
            $this->node->db->insert('wisim_run', [
                'state_id' => $state->id, 'id' => $id, 'plant_id' => $plantId, 'company_id' => $plant['company_id'], 'recipe' => \array_intersect_key($recipe, ['name' => 1, 'inputs' => 1, 'outputs' => 1, 'hours' => 1, 'wage' => 1]), 'batches' => $batches, 'wage' => Num::plain($wage),
                'status' => 'running', 'started_at' => $at, 'due_at' => $at + (int)$recipe['hours'] * 3600,
            ]);
            $this->node->db->update('wisim_plant', ['note' => null, 'next_at' => $at + (int)$recipe['hours'] * 3600], ['state_id' => $state->id, 'id' => $plantId]);

            return $id;
        });
    }

    /** Was in einem aufgelösten Unternehmen gerade entsteht, kommt gleich ins Lager. Rohstoffe und Löhne sind schon bezahlt. */
    public function shutDown(State $state, string $companyId): void
    {
        $this->node->db->update('wisim_plant', ['active' => false, 'note' => null], ['state_id' => $state->id, 'company_id' => $companyId]);
        $now = $this->node->clock->now();
        foreach ($this->runs($state, [$companyId], true, 1000) as $run) {
            $this->finish($state, ['due_at' => \min($now, (int)$run['due_at']), 'recipe' => Codec::json($run['recipe'])] + $run);
        }
    }

    /** @param array<string, mixed> $run */
    private function finish(State $state, array $run): void
    {
        $this->node->db->transaction(function () use ($state, $run): void {
            $this->node->db->lock('wisim:plant:' . $run['plant_id']);
            if ($this->node->db->update('wisim_run', ['status' => 'done', 'done_at' => (int)$run['due_at']], ['state_id' => $state->id, 'id' => $run['id'], 'status' => 'running']) === 0) {
                return;
            }
            $recipe = Codec::stored($run['recipe']);
            $this->wisim->stock()->lock($state, \array_map(static fn (array $r): array => [$run['company_id'], $r['good']], $recipe['outputs']));
            foreach ($recipe['outputs'] as $i => $row) {
                $this->wisim->stock()->move($state, "run:{$run['id']}:out:{$i}", $run['company_id'], $row['good'], Num::of($row['quantity'])->multipliedBy((int)$run['batches']), ['kind' => 'production', 'text' => $recipe['name'], 'at' => (int)$run['due_at']]);
            }
            $this->node->db->run('UPDATE {wisim_plant} SET next_at = ? WHERE state_id = ? AND id = ? AND next_at < ?', [(int)$run['due_at'], $state->id, $run['plant_id'], (int)$run['due_at']]);
        });
    }

    /**
     * Beendet fällige Läufe und startet automatische Betriebe neu, der Reihe nach bis zum angegebenen Zeitpunkt.
     * Läufe, die schon begonnen haben, kommen auch dann zum Ende, wenn der Staat die Produktion abschaltet.
     */
    public function runUntil(State $state, int $until): void
    {
        $auto = $this->wisim->depth()->has($state, 'production') && $this->wisim->depth()->has($state, 'automation');
        for ($i = 0; $i < 5000; $i++) {
            $run = $this->node->db->one("SELECT * FROM {wisim_run} WHERE state_id = ? AND status = 'running' AND due_at <= ? ORDER BY due_at, id LIMIT 1", [$state->id, $until]);
            $plant = $auto ? $this->node->db->one(
                "SELECT p.* FROM {wisim_plant} p WHERE p.state_id = ? AND p.auto = 1 AND p.active = 1 AND p.next_at <= ? AND NOT EXISTS (SELECT 1 FROM {wisim_run} u WHERE u.state_id = p.state_id AND u.plant_id = p.id AND u.status = 'running') AND NOT EXISTS (SELECT 1 FROM {wisim_company} c WHERE c.state_id = p.state_id AND c.entity_id = p.company_id AND c.dissolved_at IS NOT NULL) ORDER BY p.next_at, p.id LIMIT 1",
                [$state->id, $until]
            ) : null;
            if ($run !== null && ($plant === null || (int)$run['due_at'] <= (int)$plant['next_at'])) {
                $this->finish($state, $run);
            } elseif ($plant !== null) {
                $this->autoStart($state, $plant);
            } else {
                return;
            }
        }
    }

    /**
     * Was eine Einheit einer Ware das Unternehmen in der Hauptwährung kostet: Löhne und Rohstoffe, beim günstigsten eigenen
     * Betrieb. Rohstoffe zählen mit dem Durchschnitt der letzten 30 Tage, sonst mit dem günstigsten Angebot.
     *
     * @return BigDecimal|null null: Das Unternehmen stellt die Ware nicht her oder ein Preis ist unbekannt
     */
    public function unitCost(State $state, string $companyId, string $goodId): ?BigDecimal
    {
        $best = null;
        foreach ($this->plants($state, [$companyId]) as $plant) {
            $recipe = $this->recipe($state, $plant['recipe_id']);
            // Entstehen mehrere Waren zugleich, lassen sich die Kosten nicht sinnvoll aufteilen.
            if (!$plant['active'] || \count($recipe['outputs']) !== 1 || $recipe['outputs'][0]['good'] !== $goodId) {
                continue;
            }
            $cost = $this->paysWages($state) ? Num::of($recipe['wage']) : BigDecimal::zero();
            foreach ($recipe['inputs'] as $input) {
                $price = $this->inputPrice($state, $companyId, $input['good']);
                $cost = $price === null ? null : $cost->plus($price->multipliedBy(Num::of($input['quantity'])));
                if ($cost === null) {
                    continue 2;
                }
            }
            $cost = Num::div($cost, $recipe['outputs'][0]['quantity'], 8);
            $best = $best === null ? $cost : Num::min($best, $cost);
        }

        return $best;
    }

    private function inputPrice(State $state, string $companyId, string $goodId): ?BigDecimal
    {
        $since = Depth::addDays($this->wisim->depth()->day($this->node->clock->now()), -30);
        $bought = $this->node->db->all('SELECT quantity, net_main FROM {wisim_sale} WHERE state_id = ? AND buyer_id = ? AND day > ? AND good_id = ? AND net_main IS NOT NULL', [$state->id, $companyId, $since, $goodId]);
        $quantity = Num::sum(\array_column($bought, 'quantity'));
        if ($quantity->isPositive()) {
            return Num::div(Num::sum(\array_column($bought, 'net_main')), $quantity, 8);
        }
        $offers = $this->wisim->upkeep()->suited($state, $this->wisim->market()->offers($state, ['active' => true]), $this->wisim->goods()->find($state, $goodId), $companyId);

        return $offers === [] ? null : Num::min(...\array_map(static fn (array $o): BigDecimal => Num::of($o['price']), $offers));
    }

    /** @param array<string, mixed> $plant */
    private function autoStart(State $state, array $plant): void
    {
        // Nach langem Stillstand beginnt der Betrieb nicht vor der Nachholgrenze.
        $earliest = $this->node->clock->now() - (int)$this->wisim->depth()->setting($state, 'catchUpDays') * 86400;
        $at = \max((int)$plant['next_at'], $earliest);
        $retry = function (string $note) use ($state, $plant, $at): void {
            // Hat ein anderer Lauf den Betrieb inzwischen gestartet, passt der alte Zeitpunkt nicht mehr und nichts ändert sich.
            $changed = $this->node->db->update('wisim_plant', ['note' => $note, 'next_at' => $at + 3600], ['state_id' => $state->id, 'id' => $plant['id'], 'next_at' => $plant['next_at']]);
            if ($changed > 0 && $note === self::NO_WAGES && $plant['note'] !== $note) {
                $this->wisim->tell($plant['company_id'], 'wisim.produce', "{$plant['name']} steht still", "Das Geld reicht nicht für die Löhne. Auf der Seite des Unternehmens siehst du, was es zuletzt eingenommen und ausgegeben hat. Oft liegt der Preis unter den Kosten der Herstellung.", 'wirtschaft/unternehmen/' . $plant['company_id']);
            }
        };
        [$batches, $note] = $this->possible($state, $plant, $this->recipe($state, $plant['recipe_id']));
        if ($batches < 1) {
            $retry($note);

            return;
        }
        try {
            $this->start($state, $plant['id'], $batches, 'Automatik', $at);
        } catch (UserError | ProtocolError $e) {
            $retry($e->getMessage());
        }
    }
}
