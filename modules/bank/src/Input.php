<?php

declare(strict_types=1);

namespace MuLink\Bank;

use MuLink\Http\Request;
use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;

/** Liest und prüft Angaben an die Schnittstelle, auch für Module, die auf der Bank aufbauen. */
final class Input
{
    public static function number(Request $request, string $name, int $default, int $min, int $max): int
    {
        return \max($min, \min($max, (int)$request->query($name, (string)$default)));
    }

    /** @param array<string, mixed> $body */
    public static function text(array $body, string $name, bool $required = true): string
    {
        $value = $body[$name] ?? '';
        if (!\is_string($value) || ($required && \trim($value) === '')) {
            throw new ProtocolError('invalid_data', "{$name} fehlt oder ist kein Text.", ['field' => $name]);
        }

        return \trim($value);
    }

    /** @param array<string, mixed> $body */
    public static function decimal(array $body, string $name, bool $required = true, bool $signed = false): string
    {
        $value = $body[$name] ?? '';
        if ($value === '' && !$required) {
            return '';
        }
        if (!\is_string($value) || \preg_match($signed ? '/^-?\d{1,15}(\.\d{1,8})?$/D' : '/^\d{1,15}(\.\d{1,8})?$/D', $value) !== 1) {
            throw new ProtocolError('invalid_data', "{$name} muss eine Zahl als Text sein, etwa \"12.50\".", ['field' => $name]);
        }

        return $value;
    }

    /** @param array<string, mixed> $body */
    public static function flag(array $body, string $name, bool $default): bool
    {
        $value = $body[$name] ?? $default;

        return \is_bool($value) ? $value : throw new ProtocolError('invalid_data', "{$name} muss true oder false sein.", ['field' => $name]);
    }

    /** @param array<string, mixed> $body @return array{string, string} Betrag und Wertkennung */
    public static function money(array $body, string $name): array
    {
        $value = $body[$name] ?? null;
        if (!\is_array($value) || !\is_string($value['currency'] ?? null) || !\is_string($value['issuer'] ?? null) || !Money::isCurrency($value['currency'] . '@' . $value['issuer'])) {
            throw new ProtocolError('invalid_data', "{$name} muss ein Geldbetrag mit amount, currency und issuer sein.", ['field' => $name]);
        }

        return [self::decimal($value, 'amount'), Money::asset($value)];
    }

    /** Kennung gegen doppeltes Ausführen. @param array<string, mixed> $body */
    public static function step(array $body): string
    {
        if (!Codec::isUuid($body['step'] ?? null)) {
            throw new ProtocolError('invalid_data', 'step muss eine UUID sein. Mit derselben Kennung wirkt eine Wiederholung nicht noch einmal.', ['field' => 'step']);
        }

        return $body['step'];
    }
}
