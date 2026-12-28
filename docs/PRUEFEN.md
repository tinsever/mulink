# Prüfen

Nötig sind PHP ab 8.1.2, Composer, Node.js ab 22 und für einen Teil Docker. Alle Daten sind erfunden, alle Server laufen lokal.

## Ohne Docker

```sh
composer install --working-dir=lib
composer install --working-dir=app

scripts/test-shards.sh                                   # Bibliothek und Module, SQLite
scripts/test-shards.sh app                               # eigenständige Anwendung
(cd lib && php -d memory_limit=2G vendor/bin/phpstan analyse --no-progress)
php scripts/sync-types.php --check                       # Vorgangsarten überall gleich
php scripts/build-examples.php --check                   # Beispiele der Spezifikation gültig

node --test 'examples/spielwelt-node/tests/*.test.mjs'   # zweite Spielwelt
node --test 'conformance/tests/*.test.mjs'               # der Kompatibilitätstest erkennt Fehler
conformance/gegen-standalone.sh                          # Kompatibilitätstest gegen die Anwendung
app/tests/browser/start.sh                               # Anwendung im echten Browser
```

Diese Prüfungen, außer den letzten beiden, laufen auch bei jedem Vorschlag auf GitHub.

## Mit Docker

```sh
scripts/test-matrix.sh                                   # alle Datenbanken und PHP-Fassungen
tests/woltlab/check.sh --all                             # WoltLab-Pakete
tests/gesamt/start.sh                                    # Forum, Anwendung und fremde Spielwelt zusammen
```

Die letzten zwei brauchen die Einrichtungsdateien der WoltLab Suite 6.2. Sie sind kostenpflichtig und gehören nicht zu diesem Projekt. Wie du sie einbindest, steht in [tests/woltlab/README.md](../tests/woltlab/README.md). Hast du keine Lizenz, prüfen wir deinen Vorschlag für dich.

## Geprüfte Versionen

| Bestandteil | Versionen, unter denen es lief |
| --- | --- |
| PHP | 8.1, 8.4 und 8.5 |
| Datenbanken | SQLite, MySQL 8.4, MariaDB 10.5 und 11.4 |
| WoltLab Suite | 6.2.8. Laut Paket genügt 6.2.7, das ist nicht geprüft. |
| Node.js | 22 |
| Browser | Chromium, Rechner- und Handygröße, helles und dunkles Aussehen |

## Bekannte Grenzen

- Mit PHP 8.1 und eingeschaltetem JIT (`opcache.jit`) stürzt PHP ab. Ab Werk ist JIT aus. Lass es bei PHP 8.1 so.
- Niemand außerhalb des Projekts hat die Sicherheit geprüft. Die eigenen Angriffstests stehen in `lib/tests/Attacks`.
- Echte Handys und Vorleseprogramme sind nicht geprüft.
- Aktualisierungen tragen keine Unterschrift eines Herausgebers. Das ist Absicht: Die Software soll ohne ihn auskommen. Geprüft wird die Prüfsumme.
- Der Gestaltungsordner gehört nicht zur eingebauten Sicherung.
- Jeder Staat kann sein eigenes Geld beliebig vermehren. Das Verrechnungslimit begrenzt nur den Schaden für andere.
- Partner, die `bank.accounts` nicht nennen, gelten als Staaten ohne Konten. Mit ihnen läuft Geld nur als Meldung.
- Die Beispiel-Bank hat keine Oberfläche für Kunden und ist nur mit PHP 8.5 geprüft.
