<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use MuLink\Crypto\KeyLog;
use MuLink\Federation\Address;
use MuLink\Federation\State;
use MuLink\Identity\Actor;
use MuLink\Node;
use MuLink\Storage\Like;
use MuLink\Support\UserError;

/**
 * Warenkatalog. Eine Ware heißt weltweit `code@herkunftsstaat`, damit dieselbe Ware überall dieselbe bleibt.
 */
final class Goods
{
    /** Vorgeschlagene Warengruppen des Standards. Staaten können eigene ergänzen. */
    public const CATEGORIES = [
        'food' => 'Lebensmittel',
        'beverages' => 'Getränke',
        'raw-materials' => 'Rohstoffe',
        'energy' => 'Energie',
        'industrial' => 'Industriegüter',
        'consumer' => 'Konsumgüter',
        'luxury' => 'Luxusgüter',
        'medicine' => 'Medizin',
        'weapons' => 'Rüstungsgüter',
        'services' => 'Dienstleistungen',
        'other' => 'Sonstiges',
    ];

    /** So viele unbekannte Waren je Tag kommen aus einem Staat durch Bestellungen in den Katalog. */
    private const PER_ORIGIN = 500;

    public function __construct(private readonly Node $node, private readonly WiSim $wisim)
    {
    }

    public function ensureCategories(State $state): void
    {
        $sort = 0;
        foreach (self::CATEGORIES as $code => $title) {
            $this->node->db->insertIfMissing('wisim_category', ['state_id' => $state->id, 'code' => $code, 'title' => $title, 'sort' => ++$sort]);
        }
    }

    /** @return array<string, string> */
    public function categories(State $state): array
    {
        return $this->wisim->once('categories:' . $state->id, fn (): array => \array_column($this->node->db->all('SELECT code, title FROM {wisim_category} WHERE state_id = ? ORDER BY sort, title', [$state->id]), 'title', 'code') ?: self::CATEGORIES);
    }

    public function categoryTitle(State $state, string $code): string
    {
        return $this->categories($state)[$code] ?? self::CATEGORIES[$code] ?? ($code === '' || $code === '*' ? 'Alle Warengruppen' : $code);
    }

    /** Legt eine Warengruppe an, falls sie fehlt. Unbekannte Kürzel fremder Staaten bleiben als Bezeichnung stehen. */
    public function category(State $state, string $code, string $title = ''): string
    {
        $code = \substr(\trim((string)\preg_replace('/[^a-z0-9-]+/', '-', \mb_strtolower(\trim($code))), '-'), 0, 60);
        if ($code === '') {
            return 'other';
        }
        $this->node->db->insertIfMissing('wisim_category', ['state_id' => $state->id, 'code' => $code, 'title' => $title ?: (self::CATEGORIES[$code] ?? \mb_convert_case(\str_replace('-', ' ', $code), \MB_CASE_TITLE)), 'sort' => 100]);

        return $code;
    }

    /** @param array{category?: string, search?: string, services?: bool} $filter @return list<array<string, mixed>> */
    public function all(State $state, array $filter = []): array
    {
        $where = ['state_id = ?', 'active = 1'];
        $params = [$state->id];
        if (($filter['category'] ?? '') !== '') {
            $where[] = 'category = ?';
            $params[] = $filter['category'];
        }
        if (isset($filter['services'])) {
            $where[] = 'service = ' . ($filter['services'] ? 1 : 0);
        }
        if (($filter['search'] ?? '') !== '') {
            $where[] = "LOWER(name) LIKE ? ESCAPE '!'";
            $params[] = Like::contains($filter['search']);
        }

        return $this->node->db->all('SELECT * FROM {wisim_good} WHERE ' . \implode(' AND ', $where) . ' ORDER BY name, id', $params);
    }

    /** @return array<string, mixed>|null */
    public function find(State $state, string $id): ?array
    {
        return $this->wisim->once("good:{$state->id}:{$id}", fn (): ?array => $this->node->db->one('SELECT * FROM {wisim_good} WHERE state_id = ? AND id = ?', [$state->id, $id]));
    }

    /** Liest viele Waren auf einmal, bevor eine Seite sie einzeln nennt. @param list<string> $ids */
    public function load(State $state, array $ids): void
    {
        foreach (\array_chunk(\array_values(\array_unique($ids)), 500) as $part) {
            foreach ($this->node->db->all('SELECT * FROM {wisim_good} WHERE state_id = ? AND id IN (' . \implode(',', \array_fill(0, \count($part), '?')) . ')', [$state->id, ...$part]) as $row) {
                $this->wisim->once("good:{$state->id}:{$row['id']}", static fn (): array => $row);
            }
        }
    }

    /** @return array<string, mixed> */
    public function get(State $state, string $id): array
    {
        return $this->find($state, $id) ?? throw new UserError('Diese Ware steht nicht im Katalog.', 'good');
    }

    public function name(State $state, string $id): string
    {
        return (string)($this->find($state, $id)['name'] ?? \explode('@', $id)[0]);
    }

    /** Auswahl nach Warengruppen. @return array<string, array<string, string>> */
    public function options(State $state, ?bool $services = null): array
    {
        $options = [];
        foreach ($this->all($state, $services === null ? [] : ['services' => $services]) as $good) {
            $foreign = $good['origin'] === $state->id ? '' : ', ' . $this->node->discovery()->name($good['origin']);
            $options[$this->categoryTitle($state, $good['category'])][$good['id']] = "{$good['name']} ({$good['unit']}{$foreign})";
        }

        return $options;
    }

    /** Neue eigene Ware. `$actor` ist, wer sie anlegt. Der Katalog gehört allen, deshalb gilt eine Grenze je Konto. */
    public function create(State $state, string $name, string $unit, string $category, bool $service = false, string $code = '', string $description = '', ?Actor $actor = null): string
    {
        $name = \trim($name);
        $unit = \trim($unit);
        if ($name === '' || \mb_strlen($name) > 120) {
            throw new UserError('Bitte gib eine Bezeichnung mit höchstens 120 Zeichen an.', 'name');
        }
        if ($unit === '' || \mb_strlen($unit) > 30) {
            throw new UserError('Bitte gib eine Einheit mit höchstens 30 Zeichen an, etwa Kiste oder Tonne.', 'unit');
        }
        $code = \substr(\str_replace('.', '-', Address::slug($code === '' ? $name : $code)), 0, 50);
        $base = $code;
        for ($i = 2; $this->find($state, "{$code}@{$state->id}") !== null; $i++) {
            $code = "{$base}-{$i}";
        }
        $id = "{$code}@{$state->id}";
        if ($actor !== null) {
            $this->node->quotas()->spend($this->node->quotas()->payer($actor), ['goods' => 1]);
        }
        $this->node->db->insert('wisim_good', [
            'state_id' => $state->id, 'id' => $id, 'code' => $code, 'origin' => $state->id, 'name' => $name, 'unit' => $unit, 'category' => $this->category($state, $category), 'service' => $service,
            'description' => \mb_substr($description, 0, 3000), 'active' => true, 'created_at' => $this->node->clock->now(),
        ]);

        return $id;
    }

    public function update(State $state, string $id, string $name, string $unit, string $category, string $description, bool $active = true): void
    {
        $this->get($state, $id);
        if (\trim($name) === '' || \trim($unit) === '') {
            throw new UserError('Bezeichnung und Einheit dürfen nicht leer sein.', 'name');
        }
        $this->node->db->update('wisim_good', [
            'name' => \mb_substr(\trim($name), 0, 120), 'unit' => \mb_substr(\trim($unit), 0, 30), 'category' => $this->category($state, $category), 'description' => \mb_substr($description, 0, 3000), 'active' => $active,
        ], ['state_id' => $state->id, 'id' => $id]);
    }

    /**
     * Ware im Katalog, die zu einer Position einer Bestellung gehört. Ohne Kennung zählen Name und Einheit.
     *
     * @param array<string, mixed> $item Position nach `trade.order`
     * @return array<string, mixed>|null
     */
    public function lookup(State $state, array $item, string $sellerStateId): ?array
    {
        $origin = KeyLog::isStateId($item['origin'] ?? null) ? $item['origin'] : $sellerStateId;
        $code = self::code($item);
        if ($code !== '') {
            return $this->find($state, "{$code}@{$origin}");
        }

        return $this->node->db->one('SELECT * FROM {wisim_good} WHERE state_id = ? AND origin = ? AND LOWER(name) = ? AND unit = ? ORDER BY created_at LIMIT 1', [$state->id, $origin, \mb_strtolower($item['name']), $item['unit']]);
    }

    /** Wie `lookup()` für eine Ware aus diesem Staat. Fehlen Name oder Einheit, ist sie unbekannt. @param array<string, mixed> $item @return array<string, mixed>|null */
    public function known(State $state, array $item): ?array
    {
        return self::code($item) !== '' || isset($item['name'], $item['unit']) ? $this->lookup($state, $item, $state->id) : null;
    }

    /** Nennt eine Position ein Angebot und dazu eine andere Ware? @param array<string, mixed> $item @param array<string, mixed> $offer Zeile aus `Market::find()` */
    public static function contradicts(array $item, array $offer): bool
    {
        $code = self::code($item);

        return ($code !== '' && $code !== $offer['code']) || (KeyLog::isStateId($item['origin'] ?? null) && $item['origin'] !== $offer['origin']);
    }

    /**
     * Zählt ein Angebot als diese Ware? Kürzel und Einheit müssen stimmen, die Herkunft nicht: Weizen aus dem Nachbarland
     * macht genauso satt.
     *
     * @param array<string, mixed> $offer Zeile aus `Market::offers()`
     * @param array<string, mixed>|null $good gesuchte Ware aus dem Katalog
     */
    public static function isSame(array $offer, ?array $good): bool
    {
        return $good !== null && ($offer['good_id'] === $good['id'] || ($offer['code'] === $good['code'] && $offer['unit'] === $good['unit'] && (bool)$offer['service'] === (bool)$good['service']));
    }

    /** Artikelkennung einer Position in der Schreibweise des Katalogs. @param array<string, mixed> $item */
    private static function code(array $item): string
    {
        return \substr(\trim((string)\preg_replace('/[^a-z0-9-]+/', '-', \strtolower((string)($item['product'] ?? ''))), '-'), 0, 50);
    }

    /**
     * Ware zu einer Position aus einer Bestellung. Unbekannte Waren kommen mit ihrer Herkunft in den Katalog.
     *
     * @param array<string, mixed> $item Position nach `trade.order`
     */
    public function fromItem(State $state, array $item, string $sellerStateId): string
    {
        $known = $this->lookup($state, $item, $sellerStateId);
        if ($known !== null) {
            return $known['id'];
        }
        $origin = KeyLog::isStateId($item['origin'] ?? null) ? $item['origin'] : $sellerStateId;
        $code = self::code($item);
        if ($code === '') {
            $code = \substr(\str_replace('.', '-', Address::slug($item['name'])), 0, 40);
            if ($this->find($state, "{$code}@{$origin}") !== null) {
                $code .= '-' . \substr(\hash('sha256', $item['name'] . $item['unit']), 0, 6);
            }
        }
        $id = "{$code}@{$origin}";
        if (!$this->node->limiter()->take("goods:{$state->id}:{$origin}", 1, self::PER_ORIGIN, 86400)) {
            throw new UserError('Aus diesem Staat kamen heute schon ' . self::PER_ORIGIN . ' neue Waren in den Katalog. Bitte versuche es morgen noch einmal.', null, 429, 'rate_limited');
        }
        $this->node->db->insertIfMissing('wisim_good', [
            'state_id' => $state->id, 'id' => $id, 'code' => $code, 'origin' => $origin, 'name' => \mb_substr($item['name'], 0, 120), 'unit' => \mb_substr($item['unit'], 0, 30),
            'category' => $this->category($state, (string)($item['category'] ?? 'other')), 'service' => ($item['service'] ?? false) === true, 'description' => '', 'active' => true, 'created_at' => $this->node->clock->now(),
        ]);

        return $id;
    }
}
