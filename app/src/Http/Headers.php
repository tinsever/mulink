<?php

declare(strict_types=1);

namespace MuLink\Standalone\Http;

/** Schutzköpfe aller Seiten. */
final class Headers
{
    /** @return array<string, string> */
    public static function page(string $style, bool $insecure, bool $https): array
    {
        $http = $insecure ? ' http:' : '';

        return [
            // Anmeldungen bei fremden Diensten leiten nach dem Absenden auf deren Adresse weiter.
            'Content-Security-Policy' => "default-src 'none'; script-src 'self'; style-src {$style}; img-src 'self' data:; font-src 'self'; connect-src 'self'; form-action 'self' https:{$http}; base-uri 'none'; frame-ancestors 'none'",
            'X-Frame-Options' => 'DENY', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'same-origin', 'Cross-Origin-Opener-Policy' => 'same-origin', 'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
        ] + ($https ? ['Strict-Transport-Security' => 'max-age=31536000'] : []);
    }
}
