<?php

declare(strict_types=1);

namespace MuLink\Bank;

/**
 * Ein Konto im Kontobuch. Konten von Kunden haben Inhaber, die übrigen Arten führt die Bank für sich selbst.
 */
final class Account
{
    public readonly string $kind;

    public function __construct(
        public readonly string $stateId,
        public readonly string $number,
        public readonly string $bankId,
        public readonly string $holderId,
        public readonly Kind $type,
        public readonly string $title,
        /** Hauptwährung, etwa `TAL@mn_…`. Andere Währungen und Werte kann das Konto ebenfalls halten. */
        public readonly string $currency,
        /** Wie weit das Konto ins Minus darf. null: unbegrenzt. Verrechnungskonten ohne eigene Grenze folgen der Vorgabe der Bank. */
        public readonly ?string $creditLimit,
        public readonly string $status,
        public readonly string $partnerId,
        public readonly ?string $caseId,
        public readonly int $openedAt,
    ) {
        $this->kind = $type->key;
    }

    /** @param array<string, mixed> $row @param string|null $limit Grenze, wenn das Konto keine eigene hat */
    public static function fromRow(array $row, Kind $type, ?string $limit = null): self
    {
        return new self(
            $row['state_id'],
            $row['number'],
            $row['bank_id'],
            $row['holder_id'],
            $type,
            $row['title'],
            $row['currency'],
            $row['credit_limit'] ?? $limit,
            $row['status'],
            $row['partner_id'],
            $row['case_id'],
            (int)$row['opened_at']
        );
    }

    public function isCustomer(): bool
    {
        return $this->type->customer;
    }

    public function kindTitle(): string
    {
        return $this->type->title;
    }

    /** Lesbare Nummer in Vierergruppen: `NABA 4200 0123 45`. */
    public function formatted(): string
    {
        return Ledger::format($this->number);
    }

    /**
     * Grenze für einen Wert. Kundenkonten dürfen nur in der Hauptwährung überziehen, Konten der Bank in jeder.
     */
    public function limitFor(string $asset): ?string
    {
        if (!$this->isCustomer()) {
            return $this->creditLimit;
        }

        return $asset === $this->currency ? ($this->creditLimit ?? '0') : '0';
    }
}
