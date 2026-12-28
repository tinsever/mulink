# Kompatibilitätstest für µLink

Mit diesem Programm prüfst du, ob deine Umsetzung zum Standard passt. Es kennt nur die Spezifikation in [`../spec`](../spec) und enthält keinen Code der Referenzbibliothek. Jede Prüfung nennt das Kapitel und den Abschnitt, aus dem sie stammt.

## Voraussetzungen

- Node.js ab Version 22
- der Ordner `spec/` neben diesem Ordner, sonst `--spec <Ordner>`

Du musst nichts installieren.

## Drei Befehle

```sh
node conformance/pruefen.mjs datei <Belegdatei>
node conformance/pruefen.mjs beispiele
node conformance/pruefen.mjs server <Adresse des Staates>
```

- `datei` prüft eine Beweisdatei nach Kapitel 09 und fragt dabei keinen Server. Mit `--vergleich <Datei>` vergleicht das Programm zwei Fassungen.
- `beispiele` rechnet alle Prüfwerte und Abläufe aus `spec/examples/` nach.
- `server` prüft einen laufenden Server. Das Programm tritt dabei selbst als Staat auf.

`--hilfe` zeigt alle Optionen.

## Einen Server auf deinem Rechner prüfen

1. Starte deinen Server mit einem Staat, zum Beispiel auf `127.0.0.1:8080`.
2. Lege eine Behörde an, die Visa bearbeitet.
3. Rufe `node conformance/pruefen.mjs server 127.0.0.1:8080 --behoerde <Adresse der Behörde>` auf.
4. Das Programm zeigt zwei Verbindungsanfragen an. Nimm beide auf deiner Seite an.
5. Warte auf die Zusammenfassung.

Bei `localhost` und `127.x.x.x` erlaubt das Programm `http://`. Dein Server muss dann ebenfalls `http://` und interne Adressen zulassen. Im Betrieb sind beide verboten (Kapitel 03, Abschnitt 7).

Nimm immer einen Testserver. Das Programm legt Vorgänge, Post und Nachweise an und räumt sie dort nicht auf.

## Einen Server im Internet prüfen

Dein Server muss die Prüfstaaten über HTTPS erreichen. Stelle dafür einen Proxy mit Zertifikat vor das Programm:

```sh
node conformance/pruefen.mjs server staat.example --adresse pruefung.example --port 8190
```

`--adresse` ist die Adresse, unter der dein Server das Programm erreicht. Der Proxy leitet alle Anfragen an diese Adresse unverändert an den Port weiter.

Lass `--lokal` hier weg. Mit `--lokal` verwenden beide Seiten `http://`, auch die Prüfstaaten unter `--adresse`. Das passt nur zu einem Test ohne Zertifikate, etwa zwischen zwei Containern. Die erste Zeile der Ausgabe zeigt, welche Adressen gelten.

## Behörde und Empfänger nennen

Mit `--behoerde` und `--empfaenger` wählst du die Teilnehmer, an die sich Visumsantrag und Post richten. Erlaubt sind eine Adresse wie `amt@staat.example`, eine Kennung oder die Adresse des Staates selbst. Das Programm schlägt beide vor der ersten Prüfung nach. Gibt es einen Teilnehmer nicht oder ist er nicht aktiv, endet es mit einer Meldung und dem Rückgabewert 2.

Mit `--bank` nennst du ebenso die Bank, an die sich Überweisungen und Ausgleich richten. Ohne Angabe nimmt das Programm eine Bank aus den Leistungen des Staates und sonst den Staat selbst. Der führt oft kein Konto. Dann sieht das Programm nur, dass dein Server die Zahlung annimmt.

## Ohne Handarbeit

Zwei Shellbefehle ersetzen den Menschen auf der geprüften Seite. Die Angaben stehen in Umgebungsvariablen.

`--annahme-befehl` nimmt eine Verbindungsanfrage an:

| Variable | Inhalt |
| --- | --- |
| `PRUEF_ZIEL` | Adresse des geprüften Staates |
| `PRUEF_KENNUNG` | Kennung des Prüfstaats |
| `PRUEF_ADRESSE`, `PRUEF_NAME`, `PRUEF_FINGERABDRUCK` | weitere Angaben zum Prüfstaat |

`--handlungs-befehl` handelt auf der geprüften Seite. `PRUEF_HANDLUNG` nennt den Auftrag:

| `PRUEF_HANDLUNG` | Auftrag |
| --- | --- |
| `rueckfrage`, `erteilen`, `widerrufen` | Die Behörde bearbeitet den Visumsantrag `PRUEF_VORGANG` mit den Aktionen `ask`, `grant` und `revoke`. |
| `ereignis` | Der Staat veröffentlicht ein Ereignis `news.article` mit der Sichtbarkeit `PRUEF_SICHTBARKEIT`. |
| `anerkennung` | Freiwillig. Der Staat erkennt den Staat mit der Kennung `PRUEF_KENNUNG` öffentlich an. |
| `abosperre` | Freiwillig. Der Staat beendet das Abo des Partners `PRUEF_KENNUNG` auf das Muster `PRUEF_MUSTER`. Er erlaubt es danach nicht wieder. |
| `post` | Ein Teilnehmer schreibt an `PRUEF_AN`. |
| `anfrage` | Der Staat fragt eine Verbindung zur Adresse `PRUEF_AN` an. |
| `abgleich` | Freiwillig. Der Staat gleicht die Vorgänge mit dem Partner `PRUEF_AN` ab (`case.list`). `PRUEF_KENNUNG` ist dessen Kennung. Der Auftrag kommt für beide verbundenen Prüfstaaten je einmal. |

Ein Befehl meldet Erfolg mit dem Rückgabewert 0. Kennt er einen freiwilligen Auftrag nicht oder scheitert er daran, überspringt das Programm die Prüfung. Bei allen anderen Aufträgen gilt sie dann als nicht bestanden. Ein Beispiel steht in [`standalone/bedienung.mjs`](standalone/bedienung.mjs). Ohne `--handlungs-befehl` überspringt das Programm diese Prüfungen und sagt das.

## Schnittstelle für eigene Programme

Eine Quittung zeigt nur, dass dein Server eine Nachricht annimmt. Was er daraus macht, sieht das Programm über die Schnittstelle aus Kapitel 10. Sie ist freiwillig. Bietet dein Server sie an, lege dort eine Anwendung an. Nenne dem Programm die Adresse der Schnittstelle und den Zugangsschlüssel der Anwendung:

```sh
PRUEF_ZUGANGSSCHLUESSEL=mulink_… node conformance/pruefen.mjs server staat.example --adresse pruefung.example --schnittstelle 'https://staat.example/mulink/api'
```

Die Anwendung handelt für mindestens einen Teilnehmer, am besten für eine Behörde. Er bekommt die Nachweise der Prüfung und handelt in der Stufe `wirtschaft` als Verkäufer, Käufer, Aussteller und Kunde.

Am einfachsten gibst du der Anwendung die Befugnis `*`. Sonst braucht sie `pruefung.example:bescheinigung.ausstellen`, `credential.issue` und für die Wirtschaft `trade.order.*`, `trade.invoice.*` und `bank.loan.*`. Fehlt eine Befugnis, überspringt das Programm die Prüfung und sagt das. Lösche die Anwendung nach dem Test.

Der Zugangsschlüssel steht nur in der Umgebungsvariable `PRUEF_ZUGANGSSCHLUESSEL`, nie im Aufruf.

Ohne `--schnittstelle` überspringt das Programm diese Prüfungen und sagt das.

## Ergebnis lesen

- `✓` bestanden, `✗` nicht bestanden, `–` übersprungen, immer mit Grund
- **MUSS**: Die Regel ist Pflicht. Aussagen der Spezifikation ohne MUSS, SOLL oder KANN zählen ebenfalls als Pflicht.
- **SOLL**: Empfehlung. Ein Verstoß steht in der Ausgabe, ändert aber den Rückgabewert nur mit `--streng`.

Übersprungen heißt offen und nicht bestanden.

| Rückgabewert | Bedeutung |
| --- | --- |
| 0 | Keine MUSS-Regel ist verletzt. |
| 1 | Mindestens eine MUSS-Regel ist verletzt. |
| 2 | Der Aufruf ist falsch, es gibt die genannte Behörde oder den Empfänger nicht, oder eine Datei oder ein Port ist nicht verfügbar. |

`--json <Datei>` schreibt dasselbe Ergebnis für Maschinen. Jede Prüfung hat dort eine feste `id`.

Eine volle Prüfung dauert etwa eine Minute. Der größte Teil davon ist eine echte Wartezeit: Zwei Prüfstaaten lassen eine Zustellung scheitern und schweigen, bis dein Server sie wiederholt. Wiederholt er später als nach 60 Sekunden, hilft `--lang`. Dann wartet das Programm bis zu 15 Minuten.

## Was `server` prüft

Mit `--stufe` wählst du Teile aus, etwa `--stufe post,vorgaenge`. `kern` läuft immer mit. Fähigkeiten, die dein Profil nicht nennt, überspringt das Programm.

| Stufe | Inhalt |
| --- | --- |
| `kern` | Hostdokument, Profil, Schlüsselakte, Kopfzeilen, Leseendpunkte, Vorstellung und Schutz der Adresse, Verbinden, Umschlag und Fehlerkürzel, Laufzeit bis 60 Tage, genau einmal, gleichzeitige Zustellungen, Größe, Schlüsselwechsel und Widerruf, Umzug, Ende der Verbindung |
| `post` | Aufbau, Anhänge, Empfänger, doppelte Kennungen |
| `ereignisse` | Abos und ihre Sperre, Aufbau, Größe, Herkunft, Amtliches und sein Rückzug, Anerkennungen mit und ohne Abo, Ersatz, doppelte Kennungen |
| `nachweise` | Ausstellung, Größe, Herkunft, amtliche Arten, Inhaber, leere Angaben, gleiche Nummern desselben und anderer Aussteller, Status, Widerruf und Grund. Mit `--schnittstelle` auch, was danach gespeichert ist: mehrdeutige Nummern, Widerruf mit unbrauchbarem Grund, Ersatz eines ungeprüften Nachweises, leere Angaben in eigenen und fremden Nachweisen |
| `vorgaenge` | Visumsantrag bei deiner Behörde, eigene Vorgangsarten, Auswertung, alle Feldtypen, veralteter Stand, doppelte Schritte, Abgleich, Rückzug, Übernahme fremder Einträge, Unterschriften und Adressen dritter Staaten, Nachweise in Schritten und Einträgen, falscher Protokollführer, Listen Unbeteiligter, zu große Beschreibungen, Anhalten, Zustellung nach `unknown_key`. Fristen fremder Vorgangsarten dürfen nichts von selbst auslösen. |
| `wirtschaft` | Regeln aus Kapitel 08, die ohne Blick in Konten und Lager zu sehen sind, siehe unten |
| `zahlung` | Aus `wirtschaft` nur `payment.transfer` und `payment.settlement`, siehe unten |

Zum Datenschutz prüft das Programm in allen Stufen, dass Unbefugte nichts über verborgene Teilnehmer, fremde Vorgänge und Nachweise erfahren und dass Fehlermeldungen keine Interna nennen.

### Wirtschaft

Ein Prüfstaat ist hier der schlampige oder betrügerische Partner. Nennt dein Profil eine Vorgangsart nicht, überspringt das Programm deren Prüfungen und sagt das.

| Vorgangsart | Ohne Schnittstelle | Zusätzlich mit `--schnittstelle` |
| --- | --- | --- |
| `trade.order` | Menge 0, gerundete Summen, eine Währung | Frist des Angebots, Versand, Teillieferung, Lieferscheine, Eingang, mehrfach genannte Positionen, offene Mengen, Reklamation, Abschluss, unzulässiger Versand im Protokoll des Partners |
| `trade.invoice` | Falsche Rechnung des Partners hält nichts an | Summen, Steuer, Währung, Rechnungsnummer, Teilzahlungen, jede Überweisung zählt einmal, Meldungen und fremde Protokolle zählen nicht |
| `payment.transfer` | Betrag 0, unbekanntes Konto, Gutschrift ohne Freigabe | |
| `payment.settlement` | Ausgleich über mehr als die Forderung | |
| `bank.loan` | | Plan und Tag der Auszahlung, falsche Aufteilung einer Zahlung, jeweils aus der Sicht des Kunden |

Mit `--schnittstelle` prüft das Programm außerdem, dass dein Server eine Preisliste mit fremdem `seller` übergeht. Dafür liest es `GET wisim/offers`.

Überweisung und Ausgleich gehen an die Bank, die dein Staat in seinen Leistungen (`services`) mit `bank.account`, `bank.loan` oder `payment.transfer` nennt. Nennt er keine, ist der Staat selbst die Bank.

#### Nur Zahlungsverkehr

Bietest du nur Überweisungen und Ausgleiche an, wähle:

```sh
node conformance/pruefen.mjs server <Adresse des Staates> --stufe zahlung
```

Dann laufen der Kern und die vier Prüfungen zu `payment.transfer` und `payment.settlement` aus der Tabelle oben. Handel, Rechnungen und Kredite kommen nicht vor. Eine Schnittstelle brauchst du nicht. Was ein Staat dafür mindestens umsetzt, steht in Kapitel 08, Abschnitt 11.

- Hast du das Protokoll für Vorgänge selbst geschrieben, nimm `--stufe vorgaenge,zahlung`.
- Ob deine Buchungen stimmen, sieht das Programm nicht. Deckung, Vormerkung, Limit, Kontoauszug und doppelte Buchungen musst du selbst testen. Wie das aussehen kann, zeigen die [Tests der Beispiel-Bank](../examples/bank/tests/BankTest.php).

Berichtigt dein Server falsche Rechnungen still, statt sie abzulehnen, ist das ein Hinweis. Im Protokoll steht dann keine falsche Rechnung.

## Was es nicht prüft

- Zustimmung und Ausweis bei der Anmeldung (Kapitel 07, Abschnitt 8). Dafür braucht es einen Menschen im Browser. Geprüft sind nur die Schlüssel und ungültige Anfragen.
- die Größe der ganzen Akte (Kapitel 05, Abschnitt 5). Dafür müsste ein Vorgang über 4 MB groß werden.
- ob gemeldete Zahlungen Konten bewegen (Kapitel 08, Abschnitt 4.1). Das prüft [die Spielwelt](../examples/spielwelt-node/README.md) an der Referenz.
- Zertifikate und den Schutz vor Zugriffen auf interne Adressen
- Sperren, Umzug und Schließung auf deiner Seite (`blocked`, `moved`, `closed`)
- Drosselung (`rate_limited`). Begrenzt dein Server Anfragen unbekannter Staaten, überspringt das Programm die betroffenen Prüfungen. Setze die Grenze für den Test auf mindestens 90 Anfragen. Verbundene Prüfstaaten schicken höchstens 580 Nachrichten in einer Minute und bleiben damit unter den 600, die dein Server annehmen SOLL (Kapitel 04, Abschnitt 8).
- den Besitzerwechsel einer Adresse beim Absender (Kapitel 03, Abschnitt 3). Diese Pflicht beginnt erst eine Stunde nach der letzten Prüfung. Geprüft ist nur, dass ein neuer Besitzer weder Verbindung noch Kennung des alten erbt.
- ob dein Server selbst wieder fragt, wenn der Schlüssel eines Verfassers fehlte und der Eintrag aus einer Quittung oder aus `case.sync` kam (Kapitel 05, Abschnitt 7). Dafür ist ein Tag Zeit.
- ob eine Anerkennung mit falschem `source` den Stand unverändert lässt (Kapitel 06, Abschnitt 6). Geprüft ist nur, dass dein Server sie mit `selected` annimmt und ohne Abo ablehnt und dass seine eigenen Anerkennungen den Staat selbst nennen. Das geht nur, wenn er schon welche veröffentlicht hat.
- Fristen, die ein Eintrag von selbst auslösen muss. Sie gibt es nur in Vorgangsarten des Standards, und von außen lässt sich dort keine auf deiner Seite ablaufen.
- ob dein Server einen Nachweis verwirft, dessen Schlüssel er erst später bekommt und dessen Unterschrift dann nicht stimmt (Kapitel 05, Abschnitt 12)
- ob ein früherer Grund stehen bleibt, wenn derselbe Status ohne Grund noch einmal kommt (Kapitel 07, Abschnitt 6)
- ob dein Server nach mehr als einer halben Minute eine Nachricht wiederholt, die in einer Quittung mit `unknown_key` abgelehnt ist (Kapitel 04, Abschnitt 7). So lange sieht das Programm zu.
- Rücksicherung nach einem Datenverlust
- Regeln der Wirtschaft, die nur mit Konten, Lager oder Zeit zu sehen sind (Kapitel 08):
  Deckung, Vormerkungen und Buchungen, Verrechnungslimits, Umtausch, Lagerbestände, Steuern und Zoll, Sanktionen, Kontoauszüge, Wertpapiere, die Zuordnung eines Kontos zu Zahler und Bank (`payerAccount`, `payeeAccount`) und der Abschluss 14 Tage nach dem letzten Versand
- Deinen Staat als Bank eines Kredits: Angebot und Plan, Aufteilung von Zahlungen, Ablösung, Mahnung und Kündigung
- ob ein Beteiligter wirklich keine Bücher führt. Übernimmt dein Server jeden unzulässigen Versand oder Kreditplan des Partners, ist das ohne eigene Bücher erlaubt (Kapitel 08, Abschnitt 1.3). Das Programm überspringt die Prüfung dann und sagt das. Dasselbe gilt für Überweisungen an erfundene Konten und für Ausgleiche ohne Forderung. Dort gibt es einen Hinweis.
- was der Empfänger einer Rechnung nur nachrechnen SOLL (Kapitel 08, Abschnitt 4). Ob dein Server vor einer falschen Rechnung oder Aufteilung warnt, zeigt nur seine Oberfläche.
- die Schnittstelle für eigene Programme aus Kapitel 10, außer den Nachweisen, den Vorgängen der Wirtschaft und den dafür nötigen Aufrufen
- Oberfläche, Anzeige von Texten und Dateien, Speicherung auf dem Server
- alles, was von außen nicht zu sehen ist, etwa ob Post nur einmal im Posteingang liegt. Das Programm gibt dann einen Hinweis, wo du selbst nachsehen kannst.

Ein bestandener Lauf ist kein Beweis für Sicherheit und kein Siegel.

Der Befehl `datei` kennt nur die Schlüsselakten aus der Datei. Einen Widerruf, der erst in deiner eigenen Akte steht (Kapitel 09, Abschnitt 3), kann er deshalb nicht sehen. Wer das Programm in eigenem Code verwendet, übergibt die eigenen Akten an `pruefeBeleg` in `src/beleg.mjs` als `bekannt`.

## Wo die Spezifikation etwas offenlässt

Bei einer falschen Angabe gelten `invalid_request` und `invalid_data` immer beide (Kapitel 04, Abschnitt 7). Andere Methoden als POST darf auch ein Webserver vor deinem Programm ablehnen, mit beliebigem Inhalt und einem Status ab 400 (Kapitel 04, Abschnitt 1).

Nennt der Text kein Kürzel oder widersprechen sich zwei Stellen, lässt das Programm alle vertretbaren Antworten zu und schreibt meist einen Hinweis. Widersprechen sich Text und Schema, gilt der Text.

## Gegen die Standalone-Anwendung

```sh
conformance/gegen-standalone.sh
```

Das Skript kopiert `app/`, `lib/` und `modules/` in einen temporären Ordner, richtet dort einen Testserver ein, prüft ihn und räumt wieder auf. Es braucht PHP und `curl`. Es beendet nur Prozesse, die es selbst gestartet hat.

| Option | Bedeutung |
| --- | --- |
| `--nur-bank` | Schaltet nur das Modul Bank ein, ohne die Wirtschaft, und richtet Währung und Zentralbank ein. Passt zu `-- --stufe vorgaenge,zahlung`. |
| `--port <Nummer>` | Port des Testservers, Vorgabe 8180 |
| `--pruefport <Nummer>` | Port der Prüfstaaten, Vorgabe 8190 |
| `--stand <Commit>` | Prüft einen Stand aus Git, etwa `HEAD`, statt des Arbeitsordners |
| `--behalten` | Löscht den temporären Ordner nicht |
| `-- <Optionen>` | Weitere Optionen für `pruefen.mjs`, etwa `-- --json ergebnis.json` |

## Tests des Programms

```sh
node --test 'conformance/tests/*.test.mjs'
```

Die Tests prüfen das Programm gegen bekannte Werte und gegen einen kleinen Testserver. Die Gegenproben schalten am Testserver je eine Regel ab oder verfälschen seine Antworten. Das Programm muss den Fehler jedes Mal an der richtigen Stelle melden.

Wenn du eine Prüfung ergänzt, ergänze auch eine Gegenprobe.

## Aufbau

| Ort | Inhalt |
| --- | --- |
| `pruefen.mjs` | Aufruf und Optionen |
| `src/` | JSON, Unterschriften, Schlüsselakten, Schemas, Auswertung von Vorgängen, Belege |
| `src/staat.mjs`, `src/umgebung.mjs` | die Prüfstaaten und ihr HTTP-Server |
| `src/genannte.mjs` | schlägt `--behoerde`, `--empfaenger` und `--bank` nach |
| `src/rechnen.mjs` | exaktes Rechnen mit Dezimalzahlen, Summen einer Rechnung, Kreditplan |
| `src/pruefungen/` | die Prüfungen eines Servers |
| `standalone/` | bedient die Standalone-Anwendung für `gegen-standalone.sh` |
| `tests/` | Tests und Testserver |
