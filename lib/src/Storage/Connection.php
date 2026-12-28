<?php

declare(strict_types=1);

namespace MuLink\Storage;

/**
 * Schmale Datenbankschnittstelle. In SQL stehen Tabellen als `{name}`, die Verbindung setzt den Vorsatz ein.
 */
interface Connection
{
    /** @param list<mixed> $params */
    public function run(string $sql, array $params = []): int;

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    public function all(string $sql, array $params = []): array;

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    public function one(string $sql, array $params = []): ?array;

    /** @param list<mixed> $params */
    public function value(string $sql, array $params = []): mixed;

    /**
     * @param array<string, mixed> $row
     * @return int Vergebene laufende Nummer, sonst 0
     */
    public function insert(string $table, array $row): int;

    /**
     * Fügt eine Zeile ein, wenn es ihren Schlüssel noch nicht gibt.
     *
     * @param array<string, mixed> $row
     */
    public function insertIfMissing(string $table, array $row): bool;

    /**
     * @param array<string, mixed> $set
     * @param array<string, mixed> $where
     */
    public function update(string $table, array $set, array $where): int;

    /** @param array<string, mixed> $where */
    public function delete(string $table, array $where): int;

    /**
     * Führt die Funktion in einer Transaktion aus. Verschachtelte Aufrufe gehören zur äußeren Transaktion.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function transaction(callable $work): mixed;

    /**
     * Führt lesende Arbeit aus. Alle Abfragen darin sehen die Daten desselben Augenblicks, soweit die Datenbank das kann,
     * ohne andere Anfragen aufzuhalten.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function snapshot(callable $work): mixed;

    public function inTransaction(): bool;

    /** Sperrt einen Namen bis zum Ende der Transaktion. Parallele Anfragen warten. */
    public function lock(string $name): void;

    public function driver(): string;

    public function table(string $name): string;
}
