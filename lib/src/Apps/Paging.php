<?php

declare(strict_types=1);

namespace MuLink\Apps;

use MuLink\Http\Request;
use MuLink\Support\Codec;

/**
 * Blättern, überall gleich: `limit` und `offset` hinein, `nextOffset` heraus, solange es mehr gibt.
 */
final class Paging
{
    /** Umfang einer Antwort nach `Codec::weight()`. Wie lang Texte sind, bestimmen oft andere. Der Rest folgt auf der nächsten Seite. */
    private const MAX_WEIGHT = 8388608;

    /** @param int|null $limit null: alles */
    private function __construct(public readonly ?int $limit, public readonly int $offset)
    {
    }

    /** @param int|null $default Anzahl ohne Angabe, null: alles */
    public static function from(Request $request, ?int $default, int $max): self
    {
        $limit = $request->query('limit');

        return new self($limit === '' ? $default : \max(1, \min($max, (int)$limit)), \max(0, \min(1000000000, (int)$request->query('offset', '0'))));
    }

    /** Beschreibung der beiden Angaben. @return array<string, array<string, mixed>> */
    public static function input(?int $default, int $max): array
    {
        return [
            'limit' => Shape::integer('Höchstens so viele' . ($default === null ? '. Ohne Angabe kommen alle.' : ", ohne Angabe {$default}"), 1, $max),
            'offset' => Shape::integer('So viele überspringen, sonst 0', 0),
        ];
    }

    /** So viele Zeilen braucht `answer()`: eine mehr, als die Antwort zeigt. */
    public function fetch(): int
    {
        return ($this->limit ?? 0) + 1;
    }

    /**
     * Antwort aus Zeilen ab `offset`, höchstens `fetch()`. Lange Texte lädt am besten ein Generator nach und nach.
     *
     * @template T
     * @param iterable<T> $rows
     * @param (callable(T): mixed)|null $view
     * @return array<string, mixed>
     */
    public function answer(string $name, iterable $rows, ?callable $view = null): array
    {
        $shown = [];
        $weight = 0;
        foreach ($rows as $row) {
            $item = $view === null ? $row : $view($row);
            $weight += Codec::weight(Codec::json($item));
            if (\count($shown) === $this->limit || ($shown !== [] && $weight > self::MAX_WEIGHT)) {
                return [$name => $shown, 'nextOffset' => $this->offset + \count($shown)];
            }
            $shown[] = $item;
        }

        return [$name => $shown];
    }

    /**
     * Antwort aus der ganzen Liste.
     *
     * @template T
     * @param list<T> $all
     * @param (callable(T): mixed)|null $view
     * @return array<string, mixed>
     */
    public function cut(string $name, array $all, ?callable $view = null): array
    {
        return $this->answer($name, \array_slice($all, $this->offset, $this->limit === null ? null : $this->fetch()), $view);
    }
}
