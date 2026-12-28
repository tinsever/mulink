<?php

declare(strict_types=1);

namespace MuLink\Bank;

use Brick\Math\BigDecimal;
use MuLink\Support\ProtocolError;

/**
 * Geld in Vorgängen ist `{amount, currency, issuer}`. Im Kontobuch steht dieselbe Währung als Wertkennung `TAL@mn_…`.
 */
final class Money
{
    /** @param array<string, mixed> $money */
    public static function asset(array $money): string
    {
        return $money['currency'] . '@' . $money['issuer'];
    }

    /** @return array{amount: string, currency: string, issuer: string} */
    public static function of(string $asset, string|BigDecimal $amount, ?int $decimals = null): array
    {
        [$code, $issuer] = self::parts($asset);
        $value = $decimals === null ? Num::plain($amount) : Num::fixed($amount, $decimals);
        if (\str_starts_with($value, '-')) {
            throw new ProtocolError('invalid_data', 'Ein Geldbetrag darf nicht negativ sein.');
        }

        return ['amount' => $value, 'currency' => $code, 'issuer' => $issuer];
    }

    /** @return array{string, string} Kürzel und Staat, bei Wertpapieren ist der Staat leer */
    public static function parts(string $asset): array
    {
        $at = \strrpos($asset, '@');

        return $at === false ? [$asset, ''] : [\substr($asset, 0, $at), \substr($asset, $at + 1)];
    }

    public static function isCurrency(string $asset): bool
    {
        return \preg_match('/^[A-Z][A-Z0-9]{1,7}@mn_[a-z2-7]{32}$/', $asset) === 1;
    }
}
