# Prüfstand für die WoltLab-Pakete

Zwei echte Foren mit WoltLab Suite 6.2 in Docker, HTTPS mit eigener Prüfstelle, zwei verbundene Staaten. Alle Daten sind erfunden.

## Voraussetzungen

- Docker, Python 3 und `composer install --working-dir=lib`
- Die Einrichtungsdateien der WoltLab Suite 6.2 (`WCFSetup.tar.gz`, `install.php`, `test.php`). `WSC_SETUP_DIR` zeigt auf ihren Ordner, voreingestellt ist `build/wsc-setup`. Sie werden nur gelesen.

## Befehle

| Befehl | Zweck |
| --- | --- |
| `tests/woltlab/up.sh` | Startet den Prüfstand `demo` mit zwei eingerichteten Staaten. |
| `tests/woltlab/down.sh` | Entfernt ihn mit allen Daten. |
| `tests/woltlab/check.sh` | Prüft alles auf einem frischen Prüfstand und räumt danach auf. |
| `tests/woltlab/check.sh --all` | Dasselbe gleichzeitig mit PHP 8.4 und MySQL 8.4 sowie PHP 8.1 und MariaDB 11.4. |
| `tests/woltlab/browser.sh` | Blick mit einem echten Browser auf einen laufenden Prüfstand mit Daten. Teil von `check.sh`. |
| `tests/woltlab/shots.sh` | Bildschirmfotos nach `build/bilder/woltlab`. |

Alle Angaben stehen am Anfang der Skripte. Die Grundinstallation dauert beim ersten Mal einige Minuten. Danach liegt sie in `build/woltlab/cache`, und ein Prüfstand steht in unter einer Minute.

## Adressen und Zugänge

| | Forum A | Forum B |
| --- | --- | --- |
| Adresse im Dockernetz | `https://wsc-a.test/` | `https://wsc-b.test/forum/` |
| Auf diesem Rechner | Port 8443 | Port 8444 |
| Staat | Republik Valdoria | Fürstentum Esterlin |
| Container | `mulink-wsc-<Name>-a` | `mulink-wsc-<Name>-b` |

| Konto | Kennwort | Rolle |
| --- | --- | --- |
| `admin` | `admin-Test-2026` | Betreiber |
| `Leitung` | `leitung-Test-2026` | Spielleitung |
| `Mia` | `mia-Test-2026` | Mitglied |
| `Ben` | `ben-Test-2026` | Mitglied |

Forum A liegt im Hauptverzeichnis, Forum B in einem Unterordner. So sind beide Fälle geprüft. `up.sh` nennt am Ende den Aufruf für Chrome und `curl`.

## Mit einer eigenständigen Installation verbinden

1. `tests/woltlab/up.sh --name gesamt`
2. Den anderen Container im Netz `mulink-wsc-gesamt` starten, mit dem Netznamen `sta-a.test` oder `sta-b.test` und HTTPS auf Port 443.
3. Zertifikat: `build/woltlab/ca/site.crt` und `site.key`. Es gilt für alle vier Namen.
4. Prüfstelle: `build/woltlab/ca/ca.crt` in die Prüfstellen des Containers aufnehmen.

Die Foren erlauben Verbindungen zu privaten Adressen nur, weil der Prüfstand in `config.inc.php` die Konstante `MULINK_ALLOW_INSECURE` setzt.

## Was geprüft wird

`tools/check.py` bedient beide Foren wie ein Browser: Einrichtung, Selbsttest, Rollen, Verbindung, Vorgänge, Post, Benachrichtigungen mit E-Mail, Endpunkte im Wartungsmodus und bei erzwungener Anmeldung, freundliche Adressen, Anmeldung über Staatsgrenzen, Feeds, Anwendungen und Schnittstelle, Zugang für Programme mit KI, Beispielmodul, Wirtschaft und Börse, Umbenennen, Löschen und Zusammenführen von Konten, Datenauskunft, Umzug, Schlüsseldatei und Sicherung, auch auf der Kommandozeile des Forums. Acht Prozesse buchen gleichzeitig und prüfen so die Sperren. Danach besucht es alle erreichbaren Seiten mit vier Rollen.

Formulare schickt es ab wie das Forum: Dessen Skript stellt jedes Formular mit `method="get"` auf POST um. `submit(…, script=False)` prüft den Weg ohne JavaScript.

`tools/browser.mjs` prüft, was ohne echten Browser niemand sieht: Filter mit und ohne JavaScript, die handelnde Figur am Telefon und den Kontrast aller Texte in heller und dunkler Ansicht. Auf einem Prüfstand mit `--no-state` prüft es den Vorschlag für das Kürzel.

`tools/lifecycle.py` entfernt Tabellen, Spalten und einen Index, wie es eine ältere Version hinterlassen hätte. Dann aktualisiert es über die Paketverwaltung und vergleicht Aufbau und Daten. Zum Schluss deinstalliert es alles, sucht nach Resten und installiert neu: zuerst einfach verbunden, dann mit Wirtschaft und als ganzer Staat. Die Konten müssen dabei bleiben.
