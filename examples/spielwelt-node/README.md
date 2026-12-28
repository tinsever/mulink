# Spielwelt in Node.js

Eine kleine, eigenständige Umsetzung von µLink. Sie zeigt: Eine selbst entwickelte Spielwelt kann allein anhand der [Spezifikation](../../spec/README.md) teilnehmen.

Der Code entstand nur nach dem Ordner `spec/`. Er teilt keine Zeile mit der Referenz. Was dabei unklar blieb, steht in [BEFUNDE.md](BEFUNDE.md).

Du brauchst Node.js ab Version 22. Pakete sind nicht nötig. Der Ordner `spec/` muss an seinem Platz liegen, denn die Spielwelt lädt Schemas und Vorgangsarten von dort.

## Start in drei Schritten

```sh
node spielwelt.mjs anlegen --name Nordland --adresse 127.0.0.1:8170 --test
node spielwelt.mjs teilnehmer anlegen clara "Clara Nord"
node spielwelt.mjs starten
```

Die Daten liegen danach im Ordner `daten`. Einen anderen Ort wählst du mit `--daten <Ordner>`.

Die Übersicht siehst du unter <http://127.0.0.1:8170/>. `--test` erlaubt `http://` auf dem eigenen Rechner. Verwende es nie auf einem Server, der aus dem Internet erreichbar ist. Für einen echten Staat lässt du es weg und stellst einen Webserver mit HTTPS davor.

## Mit einem anderen Staat verbinden

Der Server läuft weiter. In einem zweiten Terminal:

```sh
node spielwelt.mjs verbinden 127.0.0.1:8165 "Guten Tag"
node spielwelt.mjs post senden --von clara --an amt@127.0.0.1:8165 --betreff Frage --text "Haben Sie offen?"
node spielwelt.mjs vorgang eroeffnen visa.application --als clara --rolle authority=amt@127.0.0.1:8165 --feld purpose=Besuch --feld arrival=2027-02-01
node spielwelt.mjs vorgang
```

Alle Befehle zeigt `node spielwelt.mjs hilfe`.

## Was sie kann

- **Kern (01 bis 04):** Schlüssel und Schlüsselakte, Hostdokument, Auffinden, Verbinden, Umzug, Posteingang mit genau einer Wirkung, unterschriebene Quittungen, Versand mit Wiederholung, auch nach einem Neustart
- **Vorgänge (05):** Eine allgemeine Auswertung für alle Dateien aus `spec/types/`, als Beteiligter und als Protokollführer. Dazu Abgleich, Rückzug, Anhalten, Fristen und eigene Vorgangsarten.
- **Post und Ereignisse (06):** Beide Richtungen, Anhänge, Abos, Rückzug, Nachladen. Themen abgeschalteter Bereiche lehnt sie ab. Dafür gibt es noch keinen Befehl, nur die Einstellung `abgeschaltet` in der Datenbank.
- **Nachweise (07):** Ausstellen, empfangen, Status, Widerruf, prüfen
- **Handel (08):** Bestellung, Rechnung und Überweisung, als Protokollführer und als Beteiligter. Was Ware, Geld oder Schulden bewegt, prüft sie selbst, auch wenn der Partner das Protokoll führt.
- **Kredit als Kunde (08 §8):** Sie rechnet den Tilgungsplan nach. Einen falschen Plan bei der Auszahlung lehnt sie ab. Verteilt die Bank eine Zahlung falsch, warnt sie.
- **Belege (09):** Exportieren und ohne Netz prüfen

## Was sie nicht kann

- Kein Kontobuch und kein Lager. Die Fähigkeit `bank.accounts` nennt sie deshalb nicht. Die Bank entscheidet Überweisungen von Hand. Guthaben und Verrechnungslimit (08 §6) prüft sie nicht.
- Eigene Rechnungen gleicht sie nach einer Überweisung nicht selbst ab. Bestätige den Eingang mit `confirmPayment`.
- Hat sie selbst eine Rechnung überwiesen, meldet sie das dem Aussteller nicht von selbst (08 §4.1). Verwende `reportPayment`.
- Keine Sanktionen, keine Steuern und Zölle auf Bestellungen (08 §9), keine Kurse und Statistiken (08 §10)
- Den neuen Plan nach einer Sondertilgung (08 §8.5) rechnet sie nicht nach, nur Aufteilung und Restschuld.
- Konten, Kredite, Abrechnung zwischen Banken und Wertpapiere bietet sie nicht an. Als Kunde kann sie solche Vorgänge bei anderen Staaten führen.
- Keine Anmeldung bei fremden Diensten (07 §8), keine Dienste und Register (03 §9), keine Anwendungsschnittstelle (10)
- Keine Bedienung im Browser, nur eine Übersicht
- Sie ist ein Vorbild zum Lesen, kein gehärteter Dauerbetrieb. Die geheimen Schlüssel liegen verschlüsselt in der Datenbank. Der Schlüssel dazu steht aber in `tresor.schluessel` im selben Ordner.
- Keine Befugnisse je Benutzer. Wer die Kommandozeile bedienen darf, darf alles. `scope` aus den Beschreibungen spielt deshalb keine Rolle.

## Aufbau

| Datei | Kapitel | Inhalt |
| --- | --- | --- |
| `lib/werte.mjs`, `schema.mjs`, `fehler.mjs` | 01, 04 | Kennungen, Adressen, Zeiten, JSON, Schemaprüfung, Kürzel |
| `lib/jws.mjs` | 02 | Unterschriften und Schlüsselakte |
| `lib/netz.mjs`, `server.mjs` | 03 | Abrufe mit Schutz vor internen Adressen, Endpunkte |
| `lib/staat.mjs` | 02, 03, 07 | Profil, Partner, Teilnehmer, Schlüsselwechsel |
| `lib/posteingang.mjs`, `versand.mjs` | 04 | Annehmen und Zustellen |
| `lib/auswertung.mjs`, `vorgaenge.mjs` | 05 | Rechnen und Protokoll |
| `lib/post.mjs`, `ereignisse.mjs` | 06 | Post, Ereignisse, Abos |
| `lib/nachweise.mjs` | 07 | Nachweise und Status |
| `lib/handel.mjs` | 08 | Regeln für Bestellung, Rechnung, Überweisung |
| `lib/kredit.mjs` | 08 | Tilgungsplan und Prüfungen des Kunden |
| `lib/beleg.mjs` | 09 | Belege prüfen |
| `lib/speicher.mjs` | | SQLite |

Zum Einlesen eignet sich diese Reihenfolge: `werte`, `jws`, `posteingang`, `versand`, `auswertung`, `vorgaenge`.

## Tests

```sh
node --test tests/*.test.mjs
```

Die Tests spielen die Beispiele aus `spec/examples/` nach und lassen mehrere eigene Server über HTTP miteinander arbeiten. `tests/regeln.test.mjs` prüft einzelne Regeln, an denen Umsetzungen leicht scheitern. `tests/betrug.test.mjs` spielt Partner nach, die falsche Einträge schicken. Es sind 99 Tests, sie dauern etwa 15 Sekunden.

Mit der Umgebungsvariable `SPIELWELT_SPEC` nehmen Tests und Spielwelt einen anderen Ordner `spec`, zum Beispiel einen festen Stand.

Nicht nachgespielt werden `anmeldung.json` und alles aus Abschnitt „Was sie nicht kann“. Die Unterschriften aus `anmeldung.json` werden aber geprüft.

## Prüfung gegen die Referenz

`pruefung-gegenstelle.mjs` prüft das Zusammenspiel mit µLink Standalone über HTTP. Es bedient die Gegenstelle über ihre Formulare und über die Schnittstelle aus Kapitel 10.

**Nur mit einem Server, den du danach löschst.** Das Skript legt dort Teilnehmer, Konten und Vorgänge an und ändert die Einstellungen der Wirtschaft.

1. Kopiere `app`, `lib`, `modules` und `spec` samt den Ordnern `vendor` in einen temporären Ordner, zum Beispiel `/tmp/gegenstelle`. Setze `SPIELWELT_SPEC=/tmp/gegenstelle/spec`, damit beide Seiten dieselbe Spezifikation nutzen.
2. Richte die Gegenstelle ein:

   ```sh
   php /tmp/gegenstelle/app/bin/console einrichten --daten=/tmp/gegenstelle/daten --adresse=http://127.0.0.1:8165 --staat="Republik Referenz" --kuerzel=referenz --module=wisim --name=Betreiber --kennwort=nur-zum-pruefen-1 --unsicher
   ```

3. Starte die Prüfung. Sie startet und beendet die Gegenstelle selbst:

   ```sh
   node pruefung-gegenstelle.mjs --adresse 127.0.0.1:8165 --name Betreiber --kennwort nur-zum-pruefen-1 --server 'exec php /tmp/gegenstelle/app/bin/console server --daten=/tmp/gegenstelle/daten --port=8165 --prozesse=6'
   ```

Der Lauf dauert etwa 45 Sekunden. 30 davon wartet er auf eine Wiederholung der Gegenstelle. `--schnell` lässt diese Probe weg. Läuft die Gegenstelle schon, lass `--server` weg. Dann entfällt die Prüfung ihres Ausfalls. Die eigenen Server nutzen die Ports 8168 und 8169, der erste lässt sich mit `--port` ändern.

**Stand 28. Dezember 2026:** Gegen die Referenz aus Commit `6e04f52` gelingen alle 60 Abläufe. Frühere Abweichungen und die offenen Fragen zur Spezifikation stehen in [BEFUNDE.md](BEFUNDE.md).
