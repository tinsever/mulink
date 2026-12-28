<?php

declare(strict_types=1);

namespace MuLink\Support;

/** Zeitzonen Europas mit deutschen Namen, nach der Stadt sortiert. */
final class TimeZones
{
    private const NAMES = [
        'Europe/Amsterdam' => 'Amsterdam', 'Europe/Andorra' => 'Andorra', 'Europe/Astrakhan' => 'Astrachan', 'Europe/Athens' => 'Athen', 'Europe/Belgrade' => 'Belgrad', 'Europe/Berlin' => 'Berlin', 'Europe/Bratislava' => 'Bratislava', 'Europe/Brussels' => 'Brüssel',
        'Europe/Bucharest' => 'Bukarest', 'Europe/Budapest' => 'Budapest', 'Europe/Busingen' => 'Büsingen', 'Europe/Chisinau' => 'Chișinău', 'Europe/Copenhagen' => 'Kopenhagen', 'Europe/Dublin' => 'Dublin', 'Europe/Gibraltar' => 'Gibraltar', 'Europe/Guernsey' => 'Guernsey',
        'Europe/Helsinki' => 'Helsinki', 'Europe/Isle_of_Man' => 'Isle of Man', 'Europe/Istanbul' => 'Istanbul', 'Europe/Jersey' => 'Jersey', 'Europe/Kaliningrad' => 'Kaliningrad', 'Europe/Kiev' => 'Kiew', 'Europe/Kyiv' => 'Kiew', 'Europe/Kirov' => 'Kirow', 'Europe/Lisbon' => 'Lissabon',
        'Europe/Ljubljana' => 'Ljubljana', 'Europe/London' => 'London', 'Europe/Luxembourg' => 'Luxemburg', 'Europe/Madrid' => 'Madrid', 'Europe/Malta' => 'Malta', 'Europe/Mariehamn' => 'Mariehamn', 'Europe/Minsk' => 'Minsk', 'Europe/Monaco' => 'Monaco', 'Europe/Moscow' => 'Moskau',
        'Europe/Oslo' => 'Oslo', 'Europe/Paris' => 'Paris', 'Europe/Podgorica' => 'Podgorica', 'Europe/Prague' => 'Prag', 'Europe/Riga' => 'Riga', 'Europe/Rome' => 'Rom', 'Europe/Samara' => 'Samara', 'Europe/San_Marino' => 'San Marino', 'Europe/Sarajevo' => 'Sarajevo',
        'Europe/Saratov' => 'Saratow', 'Europe/Simferopol' => 'Simferopol', 'Europe/Skopje' => 'Skopje', 'Europe/Sofia' => 'Sofia', 'Europe/Stockholm' => 'Stockholm', 'Europe/Tallinn' => 'Tallinn', 'Europe/Tirane' => 'Tirana', 'Europe/Ulyanovsk' => 'Uljanowsk',
        'Europe/Uzhgorod' => 'Uschhorod', 'Europe/Vaduz' => 'Vaduz', 'Europe/Vatican' => 'Vatikanstadt', 'Europe/Vienna' => 'Wien', 'Europe/Vilnius' => 'Vilnius', 'Europe/Volgograd' => 'Wolgograd', 'Europe/Warsaw' => 'Warschau', 'Europe/Zagreb' => 'Zagreb',
        'Europe/Zaporozhye' => 'Saporischschja', 'Europe/Zurich' => 'Zürich', 'UTC' => 'Weltzeit (UTC)',
    ];

    /**
     * Welche Zonen es gibt, hängt vom Server ab. Die eingestellte bleibt immer wählbar.
     *
     * @return array<string, string>
     */
    public static function options(string $current): array
    {
        $names = \array_intersect_key(self::NAMES, \array_flip([...\DateTimeZone::listIdentifiers(), $current]));
        $names += [$current => \str_replace('_', ' ', $current)];
        // Umlaute gehören zu ihrem Grundbuchstaben, sonst stünde Büsingen hinter Budapest.
        \uasort($names, static fn (string $a, string $b): int => \strtr($a, ['ü' => 'u', 'ș' => 's']) <=> \strtr($b, ['ü' => 'u', 'ș' => 's']));

        return $names;
    }
}
