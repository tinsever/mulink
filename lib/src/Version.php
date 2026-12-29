<?php

declare(strict_types=1);

namespace MuLink;

final class Version
{
    /** Version der Software */
    public const NUMBER = '0.10.0';

    /** Version des Protokolls */
    public const PROTOCOL = '1.0';

    /** Prüft, ob eine fremde Protokollversion verständlich ist. Nebenversionen sind abwärtskompatibel. */
    public static function supports(mixed $version): bool
    {
        return \is_string($version) && \preg_match('/^1\.\d+$/D', $version) === 1;
    }
}
