<?php

declare(strict_types=1);

namespace MuLink\WiSim;

/**
 * Musterland: Branchen, aus denen `Nation` eine ganze Wirtschaft zusammensetzt.
 *
 * Preise und Mengen stehen im Verhältnis zueinander. Der Aufbau rechnet sie auf das Einkommen des Landes um. Alle Namen
 * sind erfunden.
 */
final class Sectors
{
    /**
     * Kürzel der Ware → Branche.
     *
     * price: Preis je Einheit, need: Verbrauch je Einwohner und Tag, inputs: Vorprodukte je Einheit nach Kürzel,
     * size: Beschäftigte eines üblichen Betriebs, names: Unternehmen, wenn es mehrere je Branche gibt
     */
    public const ALL = [
        'getreide' => ['sector' => 'Landwirtschaft', 'good' => 'Getreide', 'unit' => 'Tonne', 'category' => 'raw-materials', 'price' => 220, 'need' => 0, 'inputs' => ['treibstoff' => 9, 'strom' => 20, 'maschinen' => 0.0008], 'size' => 4, 'names' => ['Kornbund', 'Nordfeld Höfe', 'Ährenhof Verband']],
        'holz' => ['sector' => 'Forstwirtschaft', 'good' => 'Holz', 'unit' => 'Kubikmeter', 'category' => 'raw-materials', 'price' => 95, 'need' => 0.002, 'inputs' => ['treibstoff' => 3], 'size' => 8, 'names' => ['Waldgemeinschaft Mitte', 'Tannheim Forst', 'Grünwald Holz']],
        'erz' => ['sector' => 'Bergbau', 'good' => 'Eisenerz', 'unit' => 'Tonne', 'category' => 'raw-materials', 'price' => 110, 'need' => 0, 'inputs' => ['strom' => 40, 'treibstoff' => 2, 'maschinen' => 0.0005], 'size' => 400, 'names' => ['Grubenwerke Süd', 'Erzberg Bergbau', 'Tiefenschacht']],
        'rohoel' => ['sector' => 'Ölförderung', 'good' => 'Rohöl', 'unit' => 'Tonne', 'category' => 'energy', 'price' => 480, 'need' => 0, 'inputs' => ['strom' => 60, 'maschinen' => 0.001], 'size' => 600, 'names' => ['Küstenöl', 'Bohrfeld Ost', 'Sandquell Förderung']],
        'strom' => ['sector' => 'Energieversorgung', 'good' => 'Strom', 'unit' => 'Kilowattstunde', 'category' => 'energy', 'price' => 0.28, 'need' => 4, 'inputs' => ['rohoel' => 0.00004], 'size' => 250, 'names' => ['Landesstrom', 'Flusskraft', 'Helle Energie']],
        'treibstoff' => ['sector' => 'Raffinerien', 'good' => 'Treibstoff', 'unit' => 'Liter', 'category' => 'energy', 'price' => 1.65, 'need' => 1.1, 'inputs' => ['rohoel' => 0.0012, 'strom' => 0.1], 'size' => 500, 'names' => ['Raffinerie Hafenstadt', 'Tankwerke West', 'Nordkraftstoff']],
        'stahl' => ['sector' => 'Stahlindustrie', 'good' => 'Stahl', 'unit' => 'Tonne', 'category' => 'industrial', 'price' => 750, 'need' => 0, 'inputs' => ['erz' => 1.5, 'strom' => 600, 'maschinen' => 0.001], 'size' => 1200, 'names' => ['Hüttenwerke Flusstal', 'Stahlhof', 'Vereinigte Walzwerke']],
        'baustoffe' => ['sector' => 'Baustoffindustrie', 'good' => 'Baustoffe', 'unit' => 'Tonne', 'category' => 'industrial', 'price' => 70, 'need' => 0.02, 'inputs' => ['strom' => 40, 'treibstoff' => 4], 'size' => 40, 'names' => ['Steinbruch Bergtal', 'Zementwerk Mitte', 'Kiesgrund']],
        'maschinen' => ['sector' => 'Maschinenbau', 'good' => 'Maschinen', 'unit' => 'Stück', 'category' => 'industrial', 'price' => 18000, 'need' => 0, 'inputs' => ['stahl' => 4, 'strom' => 1500], 'size' => 120, 'names' => ['Räderwerk', 'Maschinenfabrik Altstadt', 'Kolben und Söhne']],
        'lebensmittel' => ['sector' => 'Lebensmittelindustrie', 'good' => 'Lebensmittel', 'unit' => 'Kilogramm', 'category' => 'food', 'price' => 4.2, 'need' => 1.9, 'inputs' => ['getreide' => 0.0022, 'strom' => 0.4, 'treibstoff' => 0.03], 'size' => 45, 'names' => ['Gute Küche', 'Backhaus Verbund', 'Feld und Teller']],
        'getraenke' => ['sector' => 'Getränkehersteller', 'good' => 'Getränke', 'unit' => 'Liter', 'category' => 'beverages', 'price' => 1.9, 'need' => 1.4, 'inputs' => ['getreide' => 0.0002, 'strom' => 0.15], 'size' => 60, 'names' => ['Quellbrunn', 'Vereinigte Brauereien', 'Saftkelter Süd']],
        'kleidung' => ['sector' => 'Textilindustrie', 'good' => 'Kleidung', 'unit' => 'Stück', 'category' => 'consumer', 'price' => 32, 'need' => 0.07, 'inputs' => ['strom' => 3], 'size' => 30, 'names' => ['Webstuhl', 'Nadel und Faden', 'Leinenhaus']],
        'haushaltswaren' => ['sector' => 'Möbel und Haushaltswaren', 'good' => 'Möbel und Haushaltswaren', 'unit' => 'Stück', 'category' => 'consumer', 'price' => 45, 'need' => 0.06, 'inputs' => ['holz' => 0.06, 'stahl' => 0.004, 'strom' => 4], 'size' => 35, 'names' => ['Tischlerbund', 'Heim und Herd', 'Schrankwerk']],
        'geraete' => ['sector' => 'Elektroindustrie', 'good' => 'Elektrogeräte', 'unit' => 'Stück', 'category' => 'consumer', 'price' => 320, 'need' => 0.008, 'inputs' => ['stahl' => 0.01, 'strom' => 40], 'size' => 200, 'names' => ['Funkenwerk', 'Elektra Süd', 'Schaltkreis']],
        'fahrzeuge' => ['sector' => 'Fahrzeugbau', 'good' => 'Fahrzeuge', 'unit' => 'Stück', 'category' => 'consumer', 'price' => 26000, 'need' => 0.00012, 'inputs' => ['stahl' => 1.4, 'strom' => 2500, 'maschinen' => 0.02], 'size' => 900, 'names' => ['Wagenbau Mitte', 'Motorenwerke Ost', 'Rad und Achse']],
        'arzneimittel' => ['sector' => 'Pharmaindustrie', 'good' => 'Arzneimittel', 'unit' => 'Packung', 'category' => 'medicine', 'price' => 16, 'need' => 0.12, 'inputs' => ['strom' => 1], 'size' => 300, 'names' => ['Heilquell', 'Laborwerke Nord', 'Kräuterapotheke']],
        'wohnen' => ['sector' => 'Wohnungswirtschaft', 'good' => 'Wohnen', 'unit' => 'Tag', 'category' => 'services', 'price' => 13, 'need' => 1, 'inputs' => [], 'size' => 12, 'names' => ['Bürgerheim', 'Wohnbau Mitte', 'Dach und Fach']],
        'gesundheit' => ['sector' => 'Gesundheitswesen', 'good' => 'Ärztliche Behandlung', 'unit' => 'Behandlung', 'category' => 'services', 'price' => 55, 'need' => 0.13, 'inputs' => [], 'size' => 15, 'names' => ['Klinikverbund', 'Landärzte', 'Haus der Genesung']],
        'verkehr' => ['sector' => 'Verkehrsbetriebe', 'good' => 'Bus und Bahn', 'unit' => 'Fahrt', 'category' => 'services', 'price' => 3.2, 'need' => 1, 'inputs' => [], 'size' => 150, 'names' => ['Landesbahn', 'Stadtlinien', 'Überlandbusse']],
        'gastronomie' => ['sector' => 'Gastgewerbe und Freizeit', 'good' => 'Gaststätte und Freizeit', 'unit' => 'Besuch', 'category' => 'services', 'price' => 18, 'need' => 0.4, 'inputs' => [], 'size' => 9, 'names' => ['Wirtebund', 'Goldener Krug', 'Freizeitparks Süd']],
        'kommunikation' => ['sector' => 'Telekommunikation', 'good' => 'Telefon und Internet', 'unit' => 'Tag', 'category' => 'services', 'price' => 0.9, 'need' => 1, 'inputs' => [], 'size' => 500, 'names' => ['Drahtnetz', 'Fernruf', 'Weitwelle']],
        'handwerk' => ['sector' => 'Handwerk', 'good' => 'Handwerk und Reparatur', 'unit' => 'Stunde', 'category' => 'services', 'price' => 48, 'need' => 0.05, 'inputs' => [], 'size' => 6, 'names' => ['Meisterbund', 'Werkstatt Verbund', 'Hammer und Kelle']],
    ];

    /** Reihenfolge, in der Haushalte einkaufen, wenn das Geld knapp wird */
    public const PRIORITY = [
        'lebensmittel', 'wohnen', 'strom', 'getraenke', 'gesundheit', 'arzneimittel', 'verkehr', 'treibstoff', 'kommunikation', 'kleidung', 'handwerk', 'baustoffe', 'holz', 'haushaltswaren', 'geraete', 'gastronomie', 'fahrzeuge',
    ];

    /** Art des Landes → Titel, Erklärung, Branchen mit Überschuss, Branchen, die fehlen */
    public const PROFILES = [
        'balanced' => ['Ausgewogen', 'Alle Branchen decken den eigenen Bedarf.', [], []],
        'industrial' => ['Industrieland', 'Maschinen, Fahrzeuge, Geräte und Arzneimittel für die Welt. Rohöl kommt aus dem Ausland.', ['maschinen', 'fahrzeuge', 'geraete', 'arzneimittel', 'stahl'], ['rohoel']],
        'agrarian' => ['Agrarland', 'Getreide, Lebensmittel, Getränke und Holz für die Welt. Fahrzeuge und Maschinen kommen aus dem Ausland.', ['getreide', 'lebensmittel', 'getraenke', 'holz'], ['fahrzeuge', 'maschinen']],
        'resources' => ['Rohstoffland', 'Rohöl, Erz, Treibstoff und Holz für die Welt. Geräte und Fahrzeuge kommen aus dem Ausland.', ['rohoel', 'erz', 'treibstoff', 'holz'], ['geraete', 'fahrzeuge']],
    ];
}
