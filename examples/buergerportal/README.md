# Bürgerportal

Ein Beispiel dafür, wie sich ein vorhandenes Portal anschließt. Es gehört dem erfundenen Staat Merow und hat eine eigene Datenbank. Mit µLink spricht es nur über die Schnittstelle aus [Kapitel 10](../../spec/10-anwendungen.md).

Das Portal führt:

1. **Bürger** mit eigener Bürgernummer, Geburtstag, Wohnort und Kennwort
2. **Ausweise**, die das Amt ausstellt, aussetzt, verlängert und widerruft
3. **Entscheidungen** über Visumsanträge aus anderen Staaten

µLink trägt davon nach außen, was andere Staaten wissen müssen: Name, Nummer, Gültigkeit und Stand eines Ausweises. Geburtstag und Wohnort bleiben im Portal.

Das Beispiel braucht PHP ab 8.1 mit SQLite und Sodium, keine weiteren Pakete. Ein ähnliches Portal lässt sich in jeder Sprache schreiben. Wie du dein eigenes anschließt, steht in [ANSCHLIESSEN.md](../../docs/ANSCHLIESSEN.md).

| Datei | Inhalt |
| --- | --- |
| `buergerportal.php` | Datenbank, Abgleich, Webhook, Anmeldung |
| `web/index.php` | Seiten für Bürger und Amt |
| `tests/BuergerportalTest.php` | Der ganze Ablauf mit zwei Staaten |

## Starten

1. Stelle unter „Module“, „Bereiche“ die Bereiche Bürgerangelegenheiten und Visa auf „Eigenes Portal“. Trage die Adresse des Portals ein.
2. Wähle dort „Portal anschließen“. Unter „Handelt für“ nimmst du dein Bürgeramt. Lass „Eigenes Portal des Staates“ angekreuzt, sonst darf das Programm keine Figuren verknüpfen. Befugnisse und Themen sind vorgeschlagen. Dieses Portal braucht davon nur `credential.issue`, `visa.application.*`, `person.*` und `case.visa.application`.
3. Kopiere `einstellungen-beispiel.json` nach `einstellungen.json`. Trage Adressen, Zugangsschlüssel und Webhook-Geheimnis ein. Mit `startseite` führt ein Verweis im Menü zurück zu deinem Staat, das ist freiwillig.
4. Erzeuge das Kennwort für das Amt mit `php -r 'echo password_hash(readline("Kennwort: "), PASSWORD_DEFAULT), "\n";'` und trage das Ergebnis unter `kennwortAmt` ein.
5. Richte den Webserver so ein, dass nur der Ordner `web` abrufbar ist. Einstellungen und Datenbank liegen darüber.
6. Rufe `php buergerportal.php` alle fünf Minuten auf, etwa mit einem Cronjob.
7. Trage in µLink bei der Anwendung als „Adresse für Meldungen“ `https://portal.merow.example/index.php/meldung` ein. Das ist freiwillig. Ohne sie erfährt das Portal Neues beim nächsten Cronjob.

Zum Ansehen genügt `php -S localhost:8090 -t web`. Setze dann `adresse` auf `http://localhost:8090/index.php`. Die Anmeldung mit einer Figur und der Webhook brauchen `https`.

## Was du daraus übernehmen kannst

- **Erst speichern, dann melden.** Jede Änderung gilt sofort im Portal und erhöht `fassung`. Der Abgleich schickt, was drüben noch fehlt. Ist µLink nicht erreichbar, arbeitet das Amt weiter.
- **Die eigene Nummer mitschicken.** Unter ihr findet µLink den Ausweis wieder. Derselbe Aufruf noch einmal ändert nichts. `version` verhindert, dass ein verspäteter Aufruf einen neueren Stand überschreibt.
- **Der Webhook ist nur die Klingel.** Das Portal prüft die Unterschrift und holt dann alles Neue selbst ab. So ist es gleich, ob eine Meldung doppelt, verspätet oder gar nicht ankommt.
- **Den Stand am Vorgang lesen.** Die Meldung sagt nur, dass sich etwas getan hat.
- **`seq` und `step` mitschicken.** Zieht jemand seinen Antrag zurück, während das Amt entscheidet, scheitert die Entscheidung und das Amt sieht den neuen Stand.
- **Formulare aus der Antwort bauen.** `actions` nennt die möglichen Entscheidungen mit ihren Feldern. Deshalb kann das Portal auch andere Vorgangsarten bearbeiten.

## Zwei Wege zur Figur

**Das Amt trägt die Adresse ein.** Die Person bekommt in µLink eine Anfrage und stimmt auf der Seite ihrer Figur zu. Dafür braucht ein Portal keine Anmeldung.

**Die Person macht es selbst.** Sie meldet sich im Portal mit Bürgernummer und Kennwort an und wählt „Figur verknüpfen“. µLink fragt sie, ob sie sich beim Portal anmelden will. Der Ausweis aus dieser Anmeldung beweist die Zustimmung. Danach kann sie sich auch gleich mit ihrer Figur anmelden.

## Prüfen

```sh
cd lib && vendor/bin/phpunit --testsuite examples
```
