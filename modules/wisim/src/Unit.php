<?php

declare(strict_types=1);

namespace MuLink\WiSim;

use MuLink\Bank\Num;

/** Einheiten in der Mehrzahl: 1 Flasche, 20 Flaschen. */
final class Unit
{
    /** Übliche Einheiten, deren Mehrzahl anders heißt. Unbekannte bleiben, wie sie eingegeben wurden. */
    private const PLURAL = [
        'Ampulle' => 'Ampullen', 'Band' => 'Bände', 'Behandlung' => 'Behandlungen', 'Besuch' => 'Besuche', 'Bogen' => 'Bögen', 'Brief' => 'Briefe', 'Bund' => 'Bunde', 'Dose' => 'Dosen', 'Einheit' => 'Einheiten', 'Fass' => 'Fässer', 'Fahrt' => 'Fahrten', 'Flasche' => 'Flaschen', 'Fuhre' => 'Fuhren', 'Glas' => 'Gläser',
        'Heft' => 'Hefte', 'Jahr' => 'Jahre', 'Kanne' => 'Kannen', 'Karte' => 'Karten', 'Karton' => 'Kartons', 'Kasten' => 'Kästen', 'Kiste' => 'Kisten', 'Korb' => 'Körbe', 'Krug' => 'Krüge', 'Ladung' => 'Ladungen', 'Laib' => 'Laibe', 'Lieferung' => 'Lieferungen',
        'Minute' => 'Minuten', 'Monat' => 'Monate', 'Nacht' => 'Nächte', 'Paar' => 'Paare', 'Packung' => 'Packungen', 'Paket' => 'Pakete', 'Palette' => 'Paletten', 'Pflanze' => 'Pflanzen', 'Platte' => 'Platten', 'Portion' => 'Portionen', 'Rolle' => 'Rollen',
        'Sack' => 'Säcke', 'Schachtel' => 'Schachteln', 'Seite' => 'Seiten', 'Stange' => 'Stangen', 'Stunde' => 'Stunden', 'Tafel' => 'Tafeln', 'Tag' => 'Tage', 'Tonne' => 'Tonnen', 'Tube' => 'Tuben', 'Tüte' => 'Tüten', 'Unze' => 'Unzen', 'Woche' => 'Wochen',
    ];

    public static function of(string $quantity, string $unit): string
    {
        return Num::of($quantity)->abs()->isEqualTo(1) ? $unit : self::many($unit);
    }

    /** Mehrzahl ohne Zahl, etwa „Menge in Kisten“. */
    public static function many(string $unit): string
    {
        return self::PLURAL[$unit] ?? $unit;
    }
}
