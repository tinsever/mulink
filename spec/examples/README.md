# Beispiele

Diese Dateien zeigen echte Nachrichten mit gültigen Unterschriften. Sie sind mit der Referenzbibliothek erzeugt und bei jedem Lauf gleich.

**Nur zum Testen.** Die geheimen Schlüssel stehen offen in `schluessel.json`. Verwende sie nie für einen echten Staat. Alle Namen und Adressen sind erfunden. Die Endung `.example` ist für Beispiele reserviert.

## Dateien

| Datei | Inhalt | Kapitel |
| --- | --- | --- |
| [`schluessel.json`](schluessel.json) | Schlüssel, Kennungen, Profile und Teilnehmer der drei Staaten | 01, 02, 03 |
| [`werte.json`](werte.json) | Prüfwerte für Kennungen, Adressen, Zeiten und Felder, gültige und ungültige | 01, 05 |
| [`jws.json`](jws.json) | Eine Unterschrift Schritt für Schritt | 02 |
| [`schluesselwechsel.json`](schluesselwechsel.json) | Wechsel, Widerruf, neuer Stammschlüssel, dazu ungültige Akten | 02 |
| [`verbindung.json`](verbindung.json) | Zwei Staaten finden und verbinden sich | 03, 04 |
| [`fehler.json`](fehler.json) | Fehlerhafte Anfragen mit der erwarteten Antwort | 04, 05, 06 |
| [`visum.json`](visum.json) | Visum mit Rückfrage, Erteilung, Statusabfrage, Widerruf und Abgleich | 05, 07 |
| [`vertrag.json`](vertrag.json) | Vertrag mit Änderung, Einigung, Unterschrift und Ratifikation | 05 |
| [`wertpapierauftrag.json`](wertpapierauftrag.json) | Auftrag an eine Börse im Ausland: zwei Teilausführungen, dann Streichung des Rests | 05, 12 |
| [`post.json`](post.json) | Post mit Anhang und unbekanntem Empfänger, amtliche Antwort | 06 |
| [`ereignis.json`](ereignis.json) | Abo, Nachricht, Anerkennung, Rückzug, Emission und Kursliste einer Börse, Nachladen | 06 |
| [`anmeldung.json`](anmeldung.json) | Anmeldung bei einem fremden Dienst | 07 |
| [`beleg-visum.json`](beleg-visum.json) | Beweisdatei zum Visum | 09 |
| [`beleg-post.json`](beleg-post.json) | Beweisdatei zur Post | 09 |

## Die Staaten

- **Navaria**, `navaria.example`. Clara Degen wohnt dort.
- **Sorben**, `sorben.example`. Dort sitzen das Einwanderungsamt und die Börse Neustadt. Milan Horn arbeitet im Amt.
- **Delmara**, `delmara.example`. Dieser Staat ist mit niemandem verbunden.

## Aufbau der Abläufe

`verbindung`, `visum`, `vertrag`, `wertpapierauftrag`, `post`, `ereignis` und `anmeldung` haben eine Liste `exchanges`. Jeder Eintrag ist eine Anfrage mit ihrer Antwort:

| Schlüssel | Bedeutung |
| --- | --- |
| `note` | Was hier geschieht |
| `time` | Uhrzeit beider Server in diesem Moment |
| `request` | `method`, `url`, `headers` und `body` |
| `response` | `status`, `headers` und `body` |
| `decoded` | Alle JWS aus Anfrage und Antwort, aufgeklappt in `header` und `payload`, auch ineinander verschachtelte |

**Die Abläufe bauen aufeinander auf.** Alle spielen zwischen denselben Staaten, in der Reihenfolge ihrer Uhrzeiten. In `vertrag.json` liefert `case.list` deshalb auch den Vorgang aus `visum.json`, und Post und Ereignisse setzen die Verbindung aus `verbindung.json` voraus. Wer eine Datei einzeln nachstellt, legt vorher den Stand der früheren an.

`body` ist genau die übertragene Zeichenkette. `decoded` ist eine Lesehilfe und wird nicht übertragen.

In `fehler.json` heißt die Liste `cases`. `why` erklärt den Fall, `to` ist die Adresse des Empfängers, `time` seine Uhrzeit. `expected` nennt den HTTP-Status, das Kürzel und in `signed`, ob die Antwort eine unterschriebene Quittung ist. Der Fall `gueltig` am Anfang dient zum Vergleich. Die Fälle bauen aufeinander auf und stehen in der richtigen Reihenfolge.

## So nutzt du die Beispiele

1. Stelle die Uhr deiner Prüfung auf `time`. Sonst sind Nachrichten abgelaufen und Unterschriften nicht mehr frisch.
2. Lade die Profile aus `schluessel.json` als bekannte Staaten.
3. Lass deine Umsetzung jede Unterschrift prüfen und jeden Eintrag nachrechnen.
4. Unterschreibe dieselben Inhalte mit den Schlüsseln aus `schluessel.json`. Ed25519 ist eindeutig: Bei gleichen Bytes MUSS dieselbe Unterschrift herauskommen. Die Reihenfolge der Schlüssel im JSON ist dir überlassen, dann sind es andere Bytes.
5. Vergleiche bei Fehlern `code` und `signed`. Der Text der Meldung ist dir überlassen.

## Neu erzeugen

```sh
php scripts/build-examples.php          # schreibt geänderte Dateien
php scripts/build-examples.php --check  # prüft nur
```

Das Skript schreibt auch die Übersicht in Kapitel 12. Die Tests der Bibliothek prüfen, dass Beispiele, Schemas, Kapitel 12 und Bibliothek zueinander passen.
