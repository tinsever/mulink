# Bank mit eigenem Kontobuch

Ein Beispiel für eine Bank-App, die ihre Konten selbst führt und über µLink mit Banken in anderen Staaten rechnet. Sie gehört der erfundenen Hafenbank in Merow. Mit µLink spricht sie nur über die Schnittstelle aus [Kapitel 10](../../spec/10-anwendungen.md), mit den Pfaden `me`, `cases` und `stream`.

Du musst sie nicht übernehmen. Sie zeigt, worauf es ankommt. Wie du deine eigene App anschließt, steht in [BANKANBINDUNG.md](../../docs/BANKANBINDUNG.md), mit dem kleinsten Schritt zuerst.

| Datei | Inhalt |
| --- | --- |
| `bank.php` | die ganze Bank: Kontobuch, Prüfungen, Abgleich, Webhook, Befehle |
| `einstellungen-beispiel.json` | Währungen, Limits, Kurse, Zugang |
| `tests/BankTest.php` | Betrug, Abstürze, Ausfälle, gleichzeitige Läufe |
| `tests/AnleitungTest.php` | führt die Aufrufe aus der Anleitung mit `curl` aus |

Das Beispiel braucht PHP ab 8.1 mit SQLite, keine weiteren Pakete. Eine Oberfläche hat es nicht, nur Befehle.

## Was von selbst geschieht und was nicht

| Von selbst | Ein Mensch entscheidet |
| --- | --- |
| Eingang prüfen, gutschreiben oder ablehnen | Konto auf Antrag eröffnen |
| Belastung durch einen fremden Staat freigeben oder ablehnen | Ausgleich in anderer Währung oder Erlass |
| Ausgleich mit Geld, das der andere Staat selbst herausgibt | Ausgleich mit Geld eines dritten Staates |
| Ausgleich über mehr als die Forderung ablehnen | eigenen Ausgleich vorschlagen |
| Kontoauszug auf Anfrage | alles, was unter „Hinweise“ steht |

## Starten

1. Schalte in µLink das Modul „Bank“ ein. Wähle unter „Konten“, „Banken und Währung“, „Einstellungen“ den Punkt „Eigene Bank-App“.
2. Klicke unter „Banken und Währung“ auf „Bank anlegen“ und gründe deine Bank.
3. Lege unter „Anwendungen“ einen Zugang an, der für die Bank handelt, mit den Befugnissen `payment.transfer.*`, `payment.settlement.*` und `bank.account.*`. Wähle die Themen `case.payment.transfer`, `case.payment.settlement`, `case.bank.account` und `case.rejected`.
4. Kopiere `einstellungen-beispiel.json` nach `einstellungen.json` und trage alles ein. Lege den Ordner **außerhalb** des Webordners ab.
5. Rufe `php bank.php lauf` jede Minute mit einem Cronjob auf.

Kunden müssen in µLink nichts tun. Überweisungen für sie beauftragt die Bank mit ihrem eigenen Zugang.

Die Angaben in `einstellungen.json`:

| Feld | Bedeutung |
| --- | --- |
| `bank` | Adresse deiner Bank. Ein Kontobuch gehört für immer zu dieser Bank. |
| `kuerzel` | So beginnen deine Kontonummern. |
| `waehrungen` | `staat` ist die Kennung des Herausgebers, leer für deinen eigenen Staat. `stellen` sind die Nachkommastellen. Haben zwei Staaten dasselbe Kürzel, nennst du eine Währung hier anders und trägst das echte Kürzel unter `kuerzel` ein. |
| `limits` | So viel darf dir ein Staat höchstens schulden, mit allen seinen Banken zusammen. `*` gilt für alle, die du nicht nennst. Ohne Limit nimmt die Bank nichts an. |
| `kurse` | Für 1 `von` bekommt der Kunde `kurs` `nach`. |

### Webhook

Ohne ihn erfährt die Bank Neues beim nächsten Cronjob. Mit ihm geht es sofort. Lege in den Webordner nur diese Datei und trage ihre Adresse in µLink als „Adresse für Meldungen“ ein:

```php
<?php
require '/home/merow/bank/bank.php';
\Beispielbank\meldung(\Beispielbank\bank('/home/merow/bank/einstellungen.json'));
```

## Befehle

```sh
php bank.php konto ina.berg@merow.example
php bank.php einzahlen HAFE000001 100 MER Startgeld
php bank.php ueberweisen HAFE000001 20 MER SORB000001 Netze hafenbank@sorben.example milan.horn@sorben.example
php bank.php umtauschen HAFE000001 10 MER SOK
php bank.php lage
php bank.php entscheiden <Vorgang> approve
php bank.php auszug HAFE000001
php bank.php pruefen
```

`php bank.php` ohne Angaben nennt alle. `lage` zeigt Konten, offene Vorgänge und Hinweise. `pruefen` rechnet das Kontobuch nach.

## Was du daraus übernehmen kannst

- **Ein Eintrag, eine Buchung.** Der Schlüssel jeder Buchung ist `case` und `seq`. Er ist eindeutig. Buchung und Lesestand stehen in derselben Transaktion (`lies`).
- **Erst aufschreiben, dann senden.** Auftrag, Vormerkung und `step` stehen in der Datenbank, bevor etwas hinausgeht (`beauftrage`, `sende`).
- **Den eigenen Vorgang wiederfinden.** Jeder Auftrag hat einen eindeutigen Titel. Geht eine Antwort verloren und lehnt der Server die Wiederholung ab, sucht die Bank erst nach dem Titel. Die Vormerkung endet nur, wenn es den Vorgang wirklich nicht gibt (`suche`).
- **Das Limit gilt je Staat.** Es zählt Schulden und Vormerkungen aller Banken zusammen.
- **Belasten nur mit eigener Freigabe** (`bucheUeberweisung`).
- **Ganze Cent.** Beträge liest die Bank als Text und rechnet mit ganzen Zahlen.

## Grenzen

- Sie ist ein Beispiel. Es gibt keine Anmeldung und keine Oberfläche für Kunden.
- Sie führt nur Girokonten. Eine Überziehung erlaubt sie nicht.
- Beauftragt ein zweiter Zugang der Bank eine Überweisung an der App vorbei, kann das Konto ins Minus geraten. Die Bank bucht das und zeigt einen Hinweis. Kunden können das nicht, µLink verweist sie an die Bank.
- Kurse prüft sie nur paarweise. Ein Gewinn über drei Währungen im Kreis fällt ihr nicht auf.
- Nach dem Einspielen einer alten Sicherung meldet sie, was nicht zusammenpasst. Den Rest vergleicht ein Mensch.
- Sie verarbeitet einen Vorgang nach dem anderen. Wie viele sie schafft, ist nicht gemessen.

## Prüfen

```sh
cd lib && vendor/bin/phpunit --testsuite examples
```

`MULINK_JEDER_SCHRITT=1` davor bricht die Bank vor **jedem** Datenbankbefehl einmal ab, statt nur an den Stellen, die etwas ändern. Das dauert etwa anderthalb Minuten länger.
