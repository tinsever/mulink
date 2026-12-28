# Gesamttest

Drei Server mit getrennten Datenbanken spielen die vier Abnahmefälle durch. Danach tritt eine fremde Spielwelt bei, und ein unabhängiges Programm prüft das Forum. Alles läuft über echtes HTTPS und über die Oberfläche: Der Test füllt Formulare aus, klickt Knöpfe und liest Seiten, wie ein Mensch es täte.

| Staat | Software | Datenbank | Rolle |
| --- | --- | --- | --- |
| Republik Valdoria | WoltLab-Forum mit unseren Paketen | MySQL 8.4 | bedient alles von Hand |
| Freistaat Brauland | eigenständige Anwendung aus dem ZIP | SQLite | Wirtschaft, Börse, automatische Brauerei |
| Talmark | eigenständige Anwendung aus dem ZIP | MariaDB 10.5 | ohne Wirtschaft, mit eigener Erweiterung |
| Nordland | [Spielwelt in Node.js](../../examples/spielwelt-node/README.md), nur nach der Spezifikation gebaut | SQLite | tritt in Fall 6 bei |

Die Staaten erreichen sich nur über eine störbare Leitung (`stoerung.py`). Sie kann Antworten verlieren, Nachrichten doppelt zustellen oder einen Server ganz abschneiden.

## Starten

Voraussetzung sind Docker, das Abbild `node:22.24.0-bookworm-slim` und die Prüfstände aus [`tests/woltlab`](../woltlab/README.md).

```sh
tests/gesamt/start.sh                    # alles, etwa vier Minuten
tests/gesamt/start.sh fall1 fall3        # nur einzelne Fälle
tests/gesamt/start.sh --keep             # danach zum Ansehen laufen lassen
```

Die Fälle bauen aufeinander auf. Fall 1 verbindet die Staaten, Fall 3 richtet die Wirtschaft ein. `boerse`, `fall4` und `fall5` brauchen beide. `fall6` braucht die Fälle 1 bis 3.

Ergebnisse und Protokolle liegen in `build/gesamt/`. Dort liegt auch `vertrag.json`, der Beleg aus Fall 2. Ihn prüft jedes fremde Programm ohne Verbindung zu den Staaten.

## Was geprüft wird

| Datei | Inhalt |
| --- | --- |
| `aufbau.py` | Einrichtung im Browser, Konten, Figuren |
| `fall1.py` | Verbindung ohne Zentrale, Visum mit Rückfrage, Entscheidung, Widerruf. Der Mitschnitt aller Nachrichten verrät keine Nebenidentität |
| `fall2.py` | Vertrag in zwei Fassungen, Ratifikation, Beleg bei ausgefallener Gegenseite, Amtswechsel |
| `fall3.py` | 500 Kisten Bier mit verlorenen und doppelten Nachrichten, danach Wiederholung des gesamten Verkehrs |
| `boerse.py` | Gedeckte und ungedeckte Aufträge aus beiden Staaten, Dividende, acht Aufträge zugleich |
| `fall4.py` | Nachrichten, Post und Verwaltung ohne Wirtschaft, das Modul aus der Anleitung, ein Kauf bei der [automatischen Brauerei](../../examples/brauerei/README.md), Rückkehr zu einer alten Sicherung, Schlüsselwechsel |
| `fall5.py` | Flug vom Forum nach Brauland, Anmeldung als Gast mit der eigenen Figur, Umzug von Talmark aus der eigenständigen Anwendung in ein zweites Forum |
| `fall6.py` | Nordland verbindet sich, tauscht Post, Visa und einen Vertrag aus und kauft bei der automatischen Brauerei. Der [Kompatibilitätstest](../../conformance/README.md) prüft die Belege und das Forum, auch über dessen Schnittstelle für eigene Programme |

## Einen Fall ergänzen

Nachrichten verschickt entweder die Seite selbst oder der Cronjob, je nachdem, wer schneller ist. Warte deshalb auf einen Zustand und nie auf eine feste Zeit:

- `sende()` wartet nach einem Klick, bis der Protokollführer den Schritt bestätigt hat. Bei gestörter Leitung gibst du `abwarten=False` an.
- `abgeglichen(vorgang, *personen)` wartet, bis alle Genannten dieselben Einträge haben. Das brauchst du, bevor die andere Seite auf einen Schritt antwortet.
- `warte(bedingung)` wartet auf alles andere.

Das Ergebnis des Kompatibilitätstests steht in `kompatibilitaet-forum.txt` und als JSON daneben.
