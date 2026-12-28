<?php

declare(strict_types=1);

namespace MuLink\Site;

use MuLink\Http\Url;
use MuLink\Support\UserError;

/** Ziel eines eigenen Verweises: eine Seite dieses Staates wie `register` oder eine vollständige Webadresse. */
final class Target
{
    public static function clean(string $value, string $field = ''): string
    {
        $value = \trim($value);
        if (\preg_match('#^https?://#i', $value) === 1) {
            return \mb_strlen($value) <= 500 && Url::isWeb($value) ? $value : throw self::problem($field);
        }
        $route = \ltrim($value, '/');

        return \strlen($route) <= 300 && \preg_match('#^[A-Za-z0-9/._~-]*(\?[A-Za-z0-9/._~%=&+-]*)?$#D', $route) === 1 && !\str_contains($route, '..') ? $route : throw self::problem($field);
    }

    private static function problem(string $field): UserError
    {
        return new UserError('Bitte gib eine Adresse an, die mit https:// beginnt, oder eine Seite dieses Staates, zum Beispiel register.', $field === '' ? null : $field);
    }
}
