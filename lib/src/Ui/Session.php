<?php

declare(strict_types=1);

namespace MuLink\Ui;

/**
 * Wer gerade vor dem Bildschirm sitzt. Die Umgebung liefert die Umsetzung, etwa aus dem Forenkonto.
 */
interface Session
{
    /** Kennung des Kontos oder null für Gäste. */
    public function accountId(): ?string;

    public function accountName(): string;

    /** Darf die Technik verwalten: Verbindungen, Schlüssel, Module, Anwendungen (SimOff). */
    public function isOperator(): bool;

    /** Darf Institutionen, Ämter und alle Teilnehmer eines Staates verwalten (Spielleitung). */
    public function isGameMaster(string $stateId): bool;

    public function mayCreateFigures(): bool;

    public function csrfToken(): string;

    public function checkCsrf(string $token): bool;

    /** Werte für die Dauer der Sitzung. */
    public function get(string $key): mixed;

    public function set(string $key, mixed $value): void;

    /** Hidden-Feld mit dem Sicherheitsschlüssel: Name des Felds. */
    public function csrfField(): string;

    /** Adresse der Anmeldeseite, danach geht es zu `$returnUrl` zurück. */
    public function loginUrl(string $returnUrl): string;

    /**
     * Anzeigenamen von Konten, möglichst mit einer Abfrage. Gelöschte und unbekannte Konten fehlen.
     *
     * @param list<string> $accountIds
     * @return array<string, string>
     */
    public function namesOfAccounts(array $accountIds): array;

    /** Findet ein Konto über seinen Namen. */
    public function findAccount(string $name): ?string;
}
