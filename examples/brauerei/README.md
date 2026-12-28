# Automatische Brauerei

Ein Beispiel für die Anwendungsschnittstelle aus [Kapitel 10](../../spec/10-anwendungen.md). Das Programm verkauft Bier an andere Staaten, ohne dass jemand klickt:

1. Es beantwortet Bestellungen. Stimmt der Preis, bestätigt es. Fehlt der Preis oder weicht er ab, macht es ein Angebot.
2. Es braut jeden Tag eine feste Menge und führt ein kleines Lager.
3. Es stellt die Rechnung und wartet auf die Zahlung.
4. Es versendet und schließt die Bestellung ab, sobald der Käufer den Eingang bestätigt.

Der Käufer braucht davon nichts zu wissen. Er kann ein Forum betreiben, in dem alles von Hand geschieht.

Es ist eine einzige PHP-Datei ohne weitere Pakete. Ein ähnliches Programm lässt sich in jeder Sprache schreiben.

## Starten

1. Schalte auf deinem Server das Modul Wirtschaft ein. Die Stufe „Von Hand“ genügt.
2. Lege unter „Anwendungen“ einen Zugang für das Unternehmen an. Befugnisse: `trade.order.*` und `trade.invoice.*`.
3. Kopiere `einstellungen-beispiel.json` nach `einstellungen.json`. Trage die Adresse der Schnittstelle und den Zugangsschlüssel ein.
4. Rufe `php brauerei.php` jede Minute auf, etwa mit einem Cronjob.

Beide Dateien, `einstellungen.json` und `lager.json`, dürfen nicht über das Web abrufbar sein. Lege das Programm deshalb außerhalb des Webordners ab.

## Zahlungen

Das Programm kennt dein Bankkonto nicht. Meldet ein Käufer eine Zahlung, wartet es, bis jemand den Eingang in der Oberfläche bestätigt. Mit `"zahlungsmeldungenGlauben": true` vertraut es der Meldung und versendet sofort.

Führst du im Modul Wirtschaft Konten, bestätigt das Modul eingegangene Überweisungen selbst. Dann brauchst du die Einstellung nicht. Trage unter `konto` die Nummer des Geschäftskontos ein oder lass die Zeile weg. Ohne Angabe nimmt das Modul das Hauptkonto des Unternehmens.

## Was du daraus übernehmen kannst

- **Nach dem Stand handeln, nicht nach der Nachricht.** Das Programm liest bei jedem Lauf die offenen Bestellungen und entscheidet neu. Es muss sich nicht merken, was es zuletzt getan hat.
- **`step` und `seq` mitschicken.** `step` ist aus Aktion, Vorgang und Stand berechnet. Bricht die Verbindung ab, schadet die Wiederholung nicht. `seq` verhindert Antworten auf einen veralteten Stand.
- **Geld als ganze Cent rechnen,** nie als Kommazahl.
- **Bei Unklarem einen Menschen lassen.** Reklamationen rührt das Programm nicht an.

Wer nicht jede Minute fragen will, trägt im Zugang einen Webhook ein (Kapitel 10, Abschnitt 7) und startet den Lauf bei jeder Meldung. Den Cronjob behältst du als Sicherheit in größerem Abstand.

## Prüfen

```sh
cd lib && vendor/bin/phpunit --testsuite examples
```
