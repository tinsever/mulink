# 05 Vorgänge

Dieses Kapitel gilt für jeden Staat, der mindestens eine Vorgangsart oder `cases.generic` im Profil nennt.

## 1. Überblick

Ein Vorgang ist ein gemeinsames Verfahren mit festen Regeln: ein Visumsantrag, ein Vertrag, eine Bestellung. Die Regeln stehen in einer Datei, der **Vorgangsart**. Sie nennt Rollen, Zustände, Aktionen und Felder.

So läuft es ab:

1. Ein Beteiligter will handeln. Sein Staat unterschreibt einen **Schritt** und schickt ihn an den protokollführenden Staat.
2. Der protokollführende Staat prüft den Schritt. Passt er, bekommt er die nächste Nummer. Schritt, Nummer und neuer Zustand werden zusammen unterschrieben. Das ist ein **Eintrag**.
3. Der Absender bekommt den Eintrag in der Quittung. Alle anderen beteiligten Staaten bekommen ihn als `case.entry`.
4. Jeder Staat rechnet den Eintrag selbst nach und legt ihn zu seiner Kopie.

Daraus folgen drei Eigenschaften:

- **Eine Reihenfolge.** Nur ein Staat vergibt Nummern. Gleichzeitige Schritte können sich nicht widersprechen.
- **Kein blindes Vertrauen.** Der protokollführende Staat kann keine Schritte erfinden, denn jeder Schritt trägt die Unterschrift seines Verfassers. Er kann auch keinen Zustand behaupten, denn alle rechnen nach.
- **Vollständige Kopien.** Fällt ein Staat aus, haben die anderen trotzdem das ganze Protokoll.

[`examples/visum.json`](examples/visum.json) zeigt einen Vorgang mit allen Nachrichten, [`examples/vertrag.json`](examples/vertrag.json) einen mit gemeinsamer Zustimmung.

In diesem Kapitel heißt der protokollführende Staat kurz **Protokollführer**.

## 2. Beschreibung einer Vorgangsart

Eine Vorgangsart ist ein JSON-Objekt ([Schema](schemas/case-type.schema.json)). Hier ein gekürztes Beispiel:

```json
{
  "type": "visa.application",
  "version": 1,
  "title": "Visum",
  "category": "administration",
  "subject": "purpose",
  "roles": {
    "applicant": { "title": "Antragsteller", "kinds": ["person"] },
    "authority": { "title": "Visastelle", "kinds": ["institution", "state"] }
  },
  "opener": "applicant",
  "host": "authority",
  "states": {
    "submitted": { "title": "Eingereicht", "tone": "info" },
    "refused": { "title": "Abgelehnt", "tone": "danger", "final": true }
  },
  "actions": {
    "open": {
      "title": "Visum beantragen",
      "to": "submitted",
      "fields": [{ "name": "purpose", "type": "text", "title": "Zweck der Reise", "required": true, "max": 200 }]
    },
    "refuse": {
      "title": "Antrag ablehnen",
      "by": ["authority"],
      "from": ["submitted"],
      "to": "refused",
      "fields": [{ "name": "reason", "type": "longtext", "title": "Begründung", "required": true }]
    }
  }
}
```

Namen von Rollen, Zuständen und Aktionen haben die Form `^[a-z][a-zA-Z0-9_]{0,40}$`, Namen von Feldern `^[a-z][a-zA-Z0-9]{0,40}$`. Es gibt höchstens 60 Rollen, 60 Zustände, 60 Aktionen und 60 Felder je Aktion.

Ein `title` ist überall Pflicht, wo die Tabellen ihn nennen. Er hat 1 bis 200 Zeichen und ist für Menschen da.

### 2.1 Kopf

| Schlüssel | Pflicht | Bedeutung |
| --- | --- | --- |
| `type` | ja | Name der Vorgangsart, höchstens 100 Zeichen. Eigene brauchen einen Namensraum, siehe Abschnitt 13. |
| `version` | ja | Ganze Zahl ab 1 |
| `title` | ja | Bezeichnung |
| `roles`, `states`, `actions` | ja | siehe unten |
| `opener` | ja | Rolle, die den Vorgang eröffnet |
| `host` | ja | Rolle, deren Staat das Protokoll führt. Oder das Schlüsselwort `opener`: Dann führt der Staat des Eröffnenden das Protokoll, auch wenn es eine Rolle mit diesem Namen gibt. |
| `description`, `category` | nein | Erklärung und Gruppe für die Anzeige |
| `subject` | nein | Name eines Feldes, dessen Wert den vorgeschlagenen Titel eines Vorgangs ergänzt |

### 2.2 Rollen

| Schlüssel | Bedeutung |
| --- | --- |
| `title` | Bezeichnung, Pflicht |
| `kinds` | Erlaubte Arten von Teilnehmern. Fehlt die Angabe, sind alle erlaubt. |
| `optional` | `true`: Die Rolle darf leer bleiben. |
| `many` | `true`: Mehrere Teilnehmer sind erlaubt, höchstens 50. Sonst genau einer. |
| `min` | Mindestzahl der Teilnehmer |

Ein Teilnehmer darf mehrere Rollen haben. Die Beteiligten stehen mit dem ersten Schritt fest und ändern sich nie.

### 2.3 Zustände

| Schlüssel | Bedeutung |
| --- | --- |
| `title` | Bezeichnung, Pflicht |
| `final` | `true`: Der Vorgang gilt als abgeschlossen. Das ist nur ein Hinweis für die Anzeige. Welche Aktionen noch möglich sind, sagt allein `from`. |
| `tone` | Farbe der Anzeige: `info`, `success`, `warning`, `danger`, `neutral` |
| `deadline` | `{"field": …, "action": …}`: Frist, siehe Abschnitt 11 |

### 2.4 Aktionen

Die Aktion `open` eröffnet den Vorgang. Sie MUSS `to` nennen und braucht weder `by` noch `from`. Jede andere Aktion MUSS `by` und `from` nennen.

| Schlüssel | Bedeutung für die Auswertung |
| --- | --- |
| `by` | Rollen, die diese Aktion ausführen dürfen |
| `from` | Zustände, in denen sie möglich ist |
| `to` | Neuer Zustand. Fehlt er, bleibt der Zustand gleich. |
| `fields` | Felder, die der Schritt mitbringt |
| `when` | `"all"`: Alle Teilnehmer aller Rollen aus `by` müssen handeln, jeder einmal. Erst mit dem letzten tritt `to` ein. |
| `pins` | Felder, deren Wert der Handelnde ausdrücklich bestätigt. Der Schritt trägt ihre Prüfsummen. |
| `resets` | Aktionen mit `when`, deren bisherige Zustimmungen verfallen |
| `clears` | Felder, die aus der Akte verschwinden, bevor die Daten des Schritts eingetragen werden |
| `concurrent` | `true`: Der Schritt muss sich nicht auf den neuesten Stand beziehen. Gedacht für Bemerkungen und Wünsche, die niemandem in die Quere kommen. |
| `issues` | Der Schritt stellt einen Nachweis aus, siehe Abschnitt 12. |
| `credentialStatus` | Der Schritt ändert den Status der ausgestellten Nachweise, siehe Abschnitt 12. |

| Schlüssel | Hinweis für Oberflächen, ohne Bedeutung für die Auswertung |
| --- | --- |
| `title` | Bezeichnung, Pflicht |
| `style` | `primary` oder `danger` |
| `internal` | `true`: Die Oberfläche bietet die Aktion nicht an. Sie ist für Fristen und Programme gedacht. |
| `scope` | Name der Befugnis, die ein Amt dafür braucht. Ohne Angabe `<type>.<Aktion>`. In einer fremden Beschreibung zählt die Angabe nicht, siehe Abschnitt 13. |

Ein Vertrag zeigt das Zusammenspiel. `agree` hat `"when": "all"` und `"pins": ["name", "text"]`. Jede Partei stimmt genau der Fassung zu, die sie gesehen hat. Ändert jemand mit `revise` den Text, verfallen durch `"resets": ["agree", "sign"]` alle bisherigen Zustimmungen.

### 2.5 Felder

| Schlüssel | Bedeutung |
| --- | --- |
| `name`, `type`, `title` | Pflicht |
| `required` | `true`: Der Wert MUSS vorhanden sein. |
| `min`, `max` | Grenzen, je nach Typ |
| `options` | Nur bei `choice`: Liste aus `{"value", "title"}`, Pflicht |
| `fields` | Nur bei `list`: Spalten, Pflicht |
| `help`, `default`, `kinds` | Hinweise für Formulare, ohne Bedeutung für die Auswertung |

| Typ | Wert | Grenzen |
| --- | --- | --- |
| `text` | Zeichenkette, einzeilig gedacht | `max` in Zeichen, sonst 250 |
| `longtext` | Zeichenkette mit einfachen Auszeichnungen (Kapitel 06, Abschnitt 2) | `max` in Zeichen, sonst 200000 |
| `integer` | Ganze Zahl | `min`, `max` als Zahl, immer im Bereich aus Kapitel 01, Abschnitt 6 |
| `decimal` | Dezimalzahl als Zeichenkette | `min`, `max` als Zeichenkette (`"0.5"`) oder als ganze Zahl (`0`), nie als JSON-Zahl mit Nachkommastellen. Der Vergleich ist exakt, ohne Gleitkommazahlen. |
| `boolean` | `true` oder `false` | |
| `date` | `JJJJ-MM-TT`, gültiger Kalendertag | |
| `datetime` | Zeitpunkt nach Kapitel 01, Abschnitt 5 | |
| `choice` | Einer der Werte aus `options` | |
| `money` | Geldbetrag, siehe unten | |
| `entity` | Teilnehmer in Kurzform: `id` und `name`, freiwillig `address`. Geprüft werden nur `id` und `name`. Eine unbrauchbare `address` ist kein Verstoß und wird nicht verwendet. | |
| `reference` | UUID eines anderen Vorgangs | |
| `files` | Liste von höchstens 20 Dateien, siehe unten | |
| `list` | Liste von Objekten mit den Spalten aus `fields` | `max` als Zahl der Zeilen, sonst 200. Eine Liste enthält keine Listen. |

**Geldbetrag:**

```json
{ "amount": "12.50", "currency": "NVK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" }
```

`amount` hat die Form `^(0|[1-9][0-9]{0,14})(\.[0-9]{1,4})?$` und ist nie negativ. `currency` hat die Form `^[A-Z][A-Z0-9]{1,7}$`. `issuer` ist die Kennung des Staates, der die Währung ausgibt. Zwei Beträge haben nur dann dieselbe Währung, wenn `currency` und `issuer` gleich sind.

**Datei:**

```json
{ "name": "einladung.txt", "mediaType": "text/plain", "size": 26, "digest": "7b13b560…", "content": "RWlubGFkdW5n…" }
```

| Schlüssel | Regel |
| --- | --- |
| `name` | Pflicht. 1 bis 200 Zeichen, ohne `/`, `\` und Steuerzeichen (U+0000 bis U+001F) |
| `digest` | Pflicht. SHA-256 über den Dateiinhalt |
| `mediaType` | SOLL vorhanden sein. Ein fehlender oder unlesbarer Wert gilt als `application/octet-stream`. |
| `size` | SOLL vorhanden sein. Maßgeblich ist die Länge des Inhalts in Byte. |
| `content` | Inhalt in Base64. Der Sender MUSS ihn mitschicken. Er KANN ihn weglassen, wenn dieselbe Datei schon in einem früheren Eintrag desselben Vorgangs steht. |

Passt der Inhalt nicht zu `digest`, sind die Daten ungültig. Fehlt der Inhalt, MUSS dieselbe Datei mit Inhalt in einem früheren Eintrag stehen. Eine zweite Stelle im selben Schritt genügt nicht. Sonst wäre ein Dokument unterschrieben, das niemand lesen kann.

### 2.6 Gültige Beschreibungen

Eine Umsetzung MUSS eine fremde Beschreibung prüfen, bevor sie damit arbeitet. Zusätzlich zu den Tabellen gilt:

1. `opener`, `host`, `by`, `from`, `to`, `resets`, `issues.subject` und `deadline.action` nennen nur Namen, die es gibt.
2. Kommt derselbe Feldname in mehreren Aktionen vor, hat er überall denselben Typ.
3. `subject`, `pins`, `clears` und `deadline.field` nennen Felder, die in irgendeiner Aktion vorkommen.
4. `pins` nennt nur Felder vom Typ `text`, `longtext`, `decimal`, `date`, `datetime`, `choice` oder `reference`. Nur diese Werte sind Zeichenketten und haben eine eindeutige Prüfsumme.
5. `deadline.field` ist vom Typ `date` oder `datetime`, `issues.validFrom` und `issues.validUntil` sind vom Typ `date`.
6. `issues.claims` nennt Felder, die in irgendeiner Aktion vorkommen.
7. Jeder Feldtyp ist bekannt. `min` und `max` passen zum Typ. Eine Liste enthält keine Listen.
8. Jeder vorhandene Schlüssel aus den Tabellen hat die richtige Form. Wahrheitswerte sind `true` oder `false`. `tone` und `style` haben einen der genannten Werte. `description` hat höchstens 3000 Zeichen, `help` 500, `scope` 100, `category` 60. `kinds` ist eine Liste von Namen mit mindestens einem Eintrag. `default` ist ein Text, eine Zahl oder ein Wahrheitswert.
9. Die ganze Beschreibung hat höchstens 100000 Byte (Kapitel 01, Abschnitt 6). `$schema` zählt nicht mit.

Ist sie größer, lautet der Fehler `too_large`. Bei jedem anderen Verstoß ist die Beschreibung ungültig: `invalid_data`. Ein Schlüssel mit dem Wert `null` gilt als nicht vorhanden.

**Unbekannte Schlüssel** in einer Beschreibung ändern die Auswertung nie. Ein Empfänger ignoriert sie. Neue Schlüssel mit Bedeutung für die Auswertung kann es in Version 1.x nicht geben.

### 2.7 Versionen

Eine veröffentlichte Version ändert sich nie, auch nicht in einem Titel. Jede Änderung ist eine neue Version. Ein laufender Vorgang behält die Version, mit der er eröffnet wurde.

Für Vorgangsarten des Standards gilt immer die eigene Fassung der Datei aus [`types/`](types). Eine Umsetzung DARF eine Beschreibung aus einer Nachricht NICHT an ihre Stelle setzen.

## 3. Schritt

Ein Schritt ist ein JWS vom Typ `mulink-step+jws` ([Schema](schemas/step.schema.json)), unterschrieben vom Heimatstaat des Handelnden:

```json
{
  "mulink": "1.0",
  "case": "9516014f-6aa8-870b-aa96-6a36d922e127",
  "step": "02b5e1a5-3433-84ca-a4da-832d6c933f65",
  "type": "visa.application",
  "version": 1,
  "action": "revoke",
  "author": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq",
  "role": "authority",
  "party": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq.cmjadfgsetdd7qvp",
  "actor": { "id": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq.epyjwl6swbhnwakn", "name": "Milan Horn", "address": "milan.horn@sorben.example", "office": "Visabeamter" },
  "time": "2027-01-16T13:30:00Z",
  "base": { "seq": 4, "digest": "9b3cd27b…" },
  "data": { "reason": "Die Einladung wurde zurückgezogen." }
}
```

| Feld | Regel |
| --- | --- |
| `case` | UUID des Vorgangs. Der Eröffnende vergibt sie. |
| `step` | UUID des Schritts, vergibt der Verfasser. Sie macht Wiederholungen erkennbar und kommt in einem Vorgang nur einmal vor. |
| `type`, `version` | Vorgangsart. In jedem Schritt eines Vorgangs gleich. |
| `action` | Name der Aktion |
| `author` | Staat, der unterschreibt |
| `role` | Rolle, in der gehandelt wird |
| `party` | Teilnehmer, für den gehandelt wird, etwa die Behörde |
| `actor` | Wer tatsächlich gehandelt hat, siehe Kapitel 07, Abschnitt 3 |
| `time` | Zeitpunkt der Unterschrift |
| `base` | Letzter Eintrag, den der Verfasser kennt: Nummer und Prüfsumme. Beim ersten Schritt `null`. |
| `data` | Felder der Aktion. Ohne Felder `{}`. |
| `pins` | Pflicht, wenn die Aktion `pins` nennt: Objekt aus Feldname und Prüfsumme |

Der erste Schritt (`open`) enthält zusätzlich:

| Feld | Regel |
| --- | --- |
| `title` | Titel des Vorgangs, 1 bis 200 Zeichen |
| `parties` | Alle Beteiligten, siehe unten |
| `related` | Freiwillig: UUID eines anderen Vorgangs, auf den sich dieser bezieht |
| `definition` | Nur bei Vorgangsarten mit Namensraum, dort Pflicht: die ganze Beschreibung |

`parties` ist ein Objekt aus Rolle und Liste von Beteiligten. Auch der Eröffnende steht darin. Leere Rollen fehlen. Alle Rollen zusammen nennen höchstens 100 Beteiligte. Wer zwei Rollen hat, zählt doppelt. Mehr sind `invalid_data`, ebenso ein Name oder eine Adresse mit mehr als 255 Zeichen.

```json
{
  "applicant": [{ "state": "mn_kkva…", "id": "mn_kkva….y4nlzzsujbii5d4t", "name": "Clara Degen", "address": "clara.degen@navaria.example", "kind": "person" }],
  "authority": [{ "state": "mn_izsp…", "id": "mn_izsp….cmjadfgsetdd7qvp", "name": "Einwanderungsamt", "address": "einwanderungsamt@sorben.example", "kind": "institution" }]
}
```

`state`, `id`, `name` und `kind` sind Pflicht. `state` ist der Teil von `id` vor dem Punkt. `address` SOLL vorhanden sein. Bei Beteiligten aus einem dritten Staat, also weder dem des Verfassers noch dem des Protokollführers, MUSS sie vorhanden sein. Nur so finden die übrigen einen Staat, den sie noch nicht kennen. Fehlt sie dort oder ist sie keine Adresse, lehnt der Protokollführer den ersten Schritt mit `invalid_data` ab. Ein Beteiligter, der den Eintrag bekommt, nimmt ihn trotzdem an.

**Prüfsummen in `pins`.** Für jedes Feld aus `pins` der Aktion berechnet der Verfasser SHA-256 über den jetzigen Wert in der Akte als UTF-8. Fehlt das Feld in der Akte, ist es die Prüfsumme der leeren Zeichenkette (`e3b0c442…`). Der Text wird nicht umgeformt, auch Zeilenumbrüche nicht.

**Vor dem Unterschreiben** MUSS der Verfasser prüfen:

1. Der Handelnde darf für `party` handeln. Das weiß nur sein eigener Staat. Andere Staaten verlassen sich auf die Unterschrift.
2. Alle beteiligten Staaten sind verbunden und nennen die Vorgangsart in der richtigen Version. Bei Namensraum genügt `cases.generic`. Das gilt für den ersten Schritt.
3. Die Auswertung aus Abschnitt 5 gelingt mit dem eigenen Stand.

## 4. Eintrag und Kette

Ein Eintrag ist ein JWS vom Typ `mulink-entry+jws` ([Schema](schemas/entry.schema.json)), unterschrieben vom Protokollführer:

```json
{
  "mulink": "1.0",
  "case": "9516014f-6aa8-870b-aa96-6a36d922e127",
  "type": "visa.application",
  "version": 1,
  "host": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq",
  "seq": 2,
  "prev": "10a78e5a…",
  "time": "2027-01-15T12:30:00Z",
  "status": "question",
  "step": "eyJhbGciOiJFZERTQSIs…"
}
```

| Feld | Regel |
| --- | --- |
| `case`, `type`, `version` | Gleich wie im Schritt |
| `host` | Der Protokollführer, also der Unterzeichner |
| `seq` | Nummer, beginnt bei 1 und steigt immer um 1 |
| `prev` | Prüfsumme des vorigen Eintrags (Kapitel 02, Abschnitt 3). Beim ersten `null`. |
| `time` | Zeitpunkt der Aufnahme |
| `status` | Zustand nach diesem Schritt |
| `step` | Der Schritt als JWS, Byte für Byte wie empfangen |

Weil jeder Eintrag die Prüfsumme des vorigen enthält, lässt sich kein Eintrag nachträglich ändern oder entfernen, ohne dass alle späteren ungültig werden.

**Wer führt das Protokoll?** Nennt `host` in der Beschreibung `opener`, ist es der `author` des ersten Schritts. Sonst ist es der Staat des ersten Beteiligten der genannten Rolle. Das bleibt für die ganze Dauer des Vorgangs so.

Sind alle Beteiligten im selben Staat zu Hause, bleibt der Vorgang dort. Es entstehen dieselben Einträge, aber keine Nachrichten.

## 5. Auswertung

Die Auswertung sagt, ob ein Schritt erlaubt ist und was daraus folgt. Alle Beteiligten MÜSSEN zum selben Ergebnis kommen. Sie hängt deshalb nur von der Beschreibung, den bisherigen Einträgen und dem Schritt ab. Uhrzeit, örtliche Regeln und Guthaben spielen hier keine Rolle.

Zu jedem Vorgang gehört dieser Stand:

| Teil | Inhalt | Am Anfang |
| --- | --- | --- |
| Zustand | Name aus `states` | keiner |
| Beteiligte | `parties` aus dem ersten Schritt | keine |
| Kopf | Nummer und Prüfsumme des letzten Eintrags | keiner |
| Akte | Zu jedem Feldnamen der zuletzt eingetragene Wert | leer |
| Zustimmungen | Zu jeder Aktion mit `when` die Kennungen derer, die gehandelt haben | leer |

Führe diese Punkte der Reihe nach aus. Der erste Verstoß beendet die Auswertung mit dem genannten Fehler. Der Stand bleibt dann unverändert.

1. **Aktion.** Gibt es `action` in der Beschreibung? Sonst `invalid_transition`.
2. **Beteiligte.** Nur bei `open`, sonst weiter mit Punkt 3. Verstöße ergeben `invalid_data`:
   - Jede Rolle in `parties` gibt es in der Beschreibung.
   - Eine Rolle ist nur leer, wenn sie `optional` ist.
   - Mehrere Beteiligte hat sie nur, wenn sie `many` ist.
   - Sie hat mindestens `min` Beteiligte. Das gilt auch zusammen mit `optional`.
   - Nennt sie `kinds`, kommt `kind` jedes Beteiligten darin vor.
   - Innerhalb einer Rolle kommt keine Kennung zweimal vor.
3. **Rolle.** Bei `open` ist `role` gleich `opener`. Sonst steht `role` in `by`. Sonst `not_allowed`.
4. **Zugehörigkeit.** In der Rolle `role` gibt es einen Beteiligten mit `id` gleich `party` und `state` gleich `author`. Sonst `not_allowed`.
5. **Bezug.** Nicht bei `open` und nicht bei `concurrent`: `base.seq` und `base.digest` sind Nummer und Prüfsumme des Kopfes. Sonst `conflict`.
6. **Zustand.** Nicht bei `open`: Der jetzige Zustand steht in `from`. Sonst `invalid_transition`.
7. **Felder.** Jedes Feld der Aktion wird geprüft wie unten beschrieben. Sonst `invalid_data`.
8. **Bestätigte Fassung.** Für jedes Feld aus `pins` stimmt die Prüfsumme im Schritt mit dem jetzigen Wert der Akte überein. Sonst `conflict`.
9. **Zustimmungen verfallen.** Entferne die Zustimmungen zu allen Aktionen aus `resets`.
10. **Neuer Zustand mit `when`.** Nur bei `"when": "all"`:
    - Hat `party` dieser Aktion schon zugestimmt, ist das `invalid_transition`.
    - Merk dir die Zustimmung von `party`.
    - Haben jetzt alle Beteiligten aller Rollen aus `by` zugestimmt, tritt `to` ein. Wer mehrere dieser Rollen hat, zählt einmal. Sonst bleibt der Zustand gleich.
11. **Neuer Zustand ohne `when`.** `to` tritt ein. Fehlt `to`, bleibt der Zustand gleich.
12. **Akte.** Entferne alle Felder aus `clears`. Trage dann die geprüften Felder des Schritts ein. Vorhandene Werte werden ersetzt. Felder, die der Schritt nicht nennt, bleiben stehen.

**Größe der Akte.** Nach Punkt 12 hat die Akte höchstens 4194304 Byte (Kapitel 01, Abschnitt 6) und höchstens 50000 Objekte und Listen. Der Inhalt von Dateien zählt nicht mit, alles andere schon. Würde sie größer, lehnt der Protokollführer den Schritt mit `too_large` ab. Diese Grenze hält nur er genau ein. Alle anderen SOLLEN Einträge auch dann annehmen, wenn die Akte nach ihrer Zählung bis zum Anderthalbfachen reicht. Umsetzungen zählen nicht auf das Byte gleich, und ein aufgenommener Schritt soll daran nicht scheitern.

Der Verlauf hat dagegen keine Grenze. Ein Vorgang kann beliebig viele Einträge haben.

**Prüfung der Felder** (Punkt 7):

- Ein Feld gilt als fehlend, wenn der Schlüssel fehlt oder der Wert `null`, `""` oder eine leere Liste ist. Fehlt ein Feld mit `required`, ist das ein Verstoß. Fehlt ein anderes, wird es übergangen und nicht in die Akte eingetragen.
- Ein vorhandener Wert MUSS zu Typ und Grenzen passen.
- Bei `list` gilt dasselbe für jede Spalte jeder Zeile.
- Fehlt bei einer Datei `content`, steht dieselbe Datei mit Inhalt in einem früheren Eintrag dieses Vorgangs. Sonst ist das ein Verstoß.
- Felder in `data`, die nicht in der Beschreibung stehen, werden ignoriert. Ausnahme ist `credential` bei Aktionen mit `issues`.
- `details.field` nennt das betroffene Feld, in Listen mit Zeilennummer ab 0, etwa `items.0.price`.

**Prüfe deine Umsetzung** mit [`examples/beleg-visum.json`](examples/beleg-visum.json) und [`examples/vertrag.json`](examples/vertrag.json). Wer alle Einträge nachrechnet, MUSS in jedem Eintrag auf den angegebenen `status` kommen.

## 6. Einen Schritt aufnehmen

Der Protokollführer bekommt den Schritt als `case.step`. Er prüft in dieser Reihenfolge:

| Nr. | Prüfung | Kürzel |
| --- | --- | --- |
| 1 | Der Schritt ist ein JWS vom richtigen Typ, unterschrieben vom Absender der Nachricht. | `invalid_request`, `invalid_signature` |
| 2 | Der Schlüssel ist zum Zeitpunkt `time` gültig und nicht widerrufen (Kapitel 02, Abschnitt 5, frisches Objekt). | `unknown_key`, `invalid_signature` |
| 3 | Der Aufbau stimmt, `author` ist der Unterzeichner. | `invalid_data`, `unsupported` |
| 4 | Ist der Vorgang bekannt und die Aktion nicht `open`: Der Absender ist beteiligt. | `not_found` |
| 5 | Der Schritt ist neu, siehe unten. | `conflict` |
| 6 | Der Schritt wurde nicht zurückgezogen (Abschnitt 9). | `withdrawn` |
| 7 | `time` liegt höchstens 600 Sekunden in der Zukunft. | `invalid_request` |
| 8 | Unbekannter Vorgang: Die Aktion ist `open`. | `not_found` |
| 9 | Bekannter Vorgang: `type` und `version` sind die des Vorgangs. | `conflict` |
| 10 | Neuer Vorgang: Die Vorgangsart ist in dieser Version bekannt oder bringt ihre Beschreibung mit (Abschnitt 13). | `unsupported`, `invalid_data`, `too_large`, `conflict` |
| 11 | Bekannter Vorgang: Die Aktion ist nicht `open`. | `conflict` |
| 12 | Neuer Vorgang: Dieser Staat bietet die Vorgangsart an oder bearbeitet sie von Hand (Abschnitt 13). | `unsupported` |
| 13 | Neuer Vorgang: Keine örtliche Regel sperrt sie für diesen Partner. | `rejected_by_policy` |
| 14 | Dieser Staat führt das Protokoll. | `invalid_request` |
| 15 | Neuer Vorgang: Alle anderen beteiligten Staaten sind mit diesem Staat verbunden. | `not_connected` |
| 16 | Neuer Vorgang: Alle eigenen Beteiligten gibt es, und sie sind aktiv. Beteiligte aus einem dritten Staat haben eine Adresse (Abschnitt 3). | `unknown_recipient`, `invalid_data` |
| 17 | Die Aktion gibt es. | `invalid_transition` |
| 18 | Der Vorgang ist nicht angehalten (Abschnitt 10). | `conflict` |
| 19 | `base` ist der Kopf. Gilt nicht bei `open` und `concurrent`. | `conflict` mit `result` |
| 20 | Die Auswertung gelingt, und die Akte bleibt in ihren Grenzen (Abschnitt 5). | je nach Punkt, `too_large` |
| 21 | Fachliche Regeln, etwa der beigefügte Nachweis (Abschnitt 12) oder das Guthaben (Kapitel 08) | je nach Regel |

Danach bildet er den Eintrag, unterschreibt und speichert ihn. In der Quittung schickt er `{"entry": "<JWS>"}`. Allen übrigen beteiligten Staaten schickt er `case.entry`. Speichern des Eintrags und Vormerken dieser Nachrichten MÜSSEN zusammen gelingen.

**Schon bekannte Schritte** (Punkt 5). Hat der Vorgang schon einen Schritt desselben Verfassers mit derselben Kennung, vergleicht der Protokollführer die Inhalte. Sind alle Felder außer `time` gleich, antwortet er mit `accepted` und dem vorhandenen Eintrag. Sonst mit `conflict`, auch wenn die Kennung zu einem Schritt eines anderen Verfassers gehört. `time` und die Unterschrift dürfen abweichen, weil ein Schritt nach einem Schlüsselwechsel neu unterschrieben sein kann. Diese Prüfung steht mit Absicht vor allen Regeln, die sich ändern können. Ein aufgenommener Schritt DARF nie als abgelehnt gemeldet werden.

**Aufbau** (Punkt 3). Fehlt bei einem ersten Schritt die Rolle, deren Staat das Protokoll führt, ist das `invalid_data`. Fehlt bei einer Vorgangsart mit Namensraum die `definition`, ist es `unsupported`. Nennt die `definition` ein anderes `type` oder `version` als der Schritt, ist es `invalid_data` oder `unsupported`. Fehlt `pins`, obwohl die Aktion es verlangt, ist es `conflict` wie bei einer falschen Prüfsumme.

**Fremde erfahren nichts** (Punkt 4). `not_found` unterscheidet nicht, ob es den Vorgang gibt. Eine Ausnahme ist `open` mit einer schon vergebenen Kennung (Punkt 11). Weil Kennungen zufällig sind, kann niemand sie erraten.

**Nach einer Rücksicherung** nimmt der Protokollführer in gemeinsamen Vorgängen zunächst keine Schritte auf (Abschnitt 8). Er prüft das direkt nach Punkt 7 und antwortet mit `unavailable`. Ein Schritt zu einem verlorenen Vorgang bekommt so kein `not_found`, das endgültig wäre. Neue Vorgänge mit `open` DARF er annehmen.

**Veralteter Stand** (Punkt 19). War ein anderer Schritt schneller, enthält `result` der Quittung die Einträge nach `base.seq` und den Kopf. Es gelten die Grenzen aus Abschnitt 8. Hat der Protokollführer zu `base.seq` eine andere Prüfsumme als `base.digest`, beginnt er schon mit diesem Eintrag. Dann sieht der Absender beide Fassungen.

```json
{ "entries": ["<JWS>"], "head": { "seq": 4, "digest": "…" } }
```

Der Absender übernimmt sie wie in Abschnitt 7. Der Schritt ist damit endgültig abgelehnt. Er DARF NICHT von selbst mit neuem `base` wiederholt werden. Der Handelnde hat den neuen Stand noch nicht gesehen und muss neu entscheiden.

Bei Aktionen mit `concurrent` gibt es keinen veralteten Stand. [`examples/wertpapierauftrag.json`](examples/wertpapierauftrag.json) zeigt einen solchen Schritt, der sich auf Eintrag 2 bezieht und Eintrag 4 wird.

**Eigene Schritte** des Protokollführers durchlaufen die Punkte 5 bis 21 ebenso.

## 7. Einen Eintrag übernehmen

Einträge kommen auf drei Wegen: in der Quittung zum eigenen Schritt, als `case.entry` oder als Antwort auf `case.sync`. Die Prüfung ist immer dieselbe:

| Nr. | Prüfung | Kürzel |
| --- | --- | --- |
| 1 | Der Eintrag ist ein JWS vom richtigen Typ, der Aufbau stimmt, `host` ist der Unterzeichner. `time` liegt höchstens 600 Sekunden in der Zukunft. | `invalid_request`, `invalid_data`, `unsupported` |
| 2 | Bei `case.entry`: Der Unterzeichner ist der Absender der Nachricht. | `invalid_signature` |
| 3 | Der Schlüssel war zum Zeitpunkt `time` gültig. | `unknown_key`, `invalid_signature` |
| 4 | Der enthaltene Schritt hat den richtigen Aufbau. `case`, `type` und `version` sind gleich wie im Eintrag. | `invalid_data` |
| 5 | Der Schlüssel des Verfassers ist hier bekannt, siehe unten. | `unavailable` |
| 6 | Die Unterschrift des Verfassers stimmt. Der Schlüssel war zum Zeitpunkt `time` des Schritts gültig. | `invalid_signature`, `unknown_key` |
| 7 | Bekannter Vorgang: Der Unterzeichner ist sein Protokollführer, siehe unten. | `conflict`, `gap` |
| 8 | Ist ein Eintrag mit dieser Nummer schon da: Die Prüfsummen sind gleich. Dann ist nichts zu tun, Ergebnis `accepted`. | `conflict`, anhalten |
| 9 | Der Vorgang ist nicht angehalten (Abschnitt 10). | `conflict` |
| 10 | `seq` ist genau die nächste Nummer. | `gap` |
| 11 | Ist der Schlüssel des Verfassers widerrufen: Der Eintrag entstand spätestens 600 Sekunden nach dem Widerruf und höchstens 600 Sekunden vor dem vorigen Eintrag. | `invalid_signature` |
| 12 | `prev` ist die Prüfsumme des Kopfes, beim ersten Eintrag `null`. | `conflict`, anhalten |
| 13 | Die Vorgangsart ist dieselbe wie bisher. Beim ersten Eintrag ist sie bekannt oder bringt ihre Beschreibung mit. | `conflict`, `unsupported`, `too_large` |
| 14 | Erster Eintrag: Die Aktion ist `open`, der Protokollführer ist der richtige. | `invalid_data` |
| 15 | Erster Eintrag: Der eigene Staat ist beteiligt. | `not_allowed` |
| 16 | Erster Eintrag eines fremden Verfassers: Der eigene Staat bietet die Vorgangsart an, keine örtliche Regel sperrt sie, die eigenen Beteiligten gibt es, und sie sind aktiv. | `unsupported`, `rejected_by_policy`, `unknown_recipient` |
| 17 | Die Auswertung gelingt und ergibt genau `status`. | je nach Punkt oder `conflict`, anhalten |
| 18 | Ein ausgestellter Nachweis passt zum Vorgang (Abschnitt 12). | `invalid_data`, `conflict`, anhalten |
| 19 | Die Kennung des Schritts steht in keinem früheren Eintrag dieses Vorgangs. | `conflict`, anhalten |
| 20 | Fachliche Regeln, die auch Beteiligte prüfen (Kapitel 08, Abschnitt 1.3) | je nach Regel, anhalten |
| 21 | Die Akte bleibt in den Grenzen für Beteiligte (Abschnitt 5). | `too_large`, nicht anhalten (Abschnitt 10) |

Danach speichert der Staat den Eintrag und führt seine Folgen aus, etwa Benachrichtigungen, Buchungen oder das Ablegen eines Nachweises. Speichern und Folgen MÜSSEN zusammen gelingen, damit jede Folge genau einmal eintritt.

„Anhalten“ bedeutet: Der Staat hält den Vorgang zusätzlich an, wie in Abschnitt 10. Das gilt nur, wenn er den Vorgang schon kennt.

**Derselbe Schritt zweimal** (Punkt 19). Ein Protokollführer könnte einen echten Schritt noch einmal eintragen. Unterschrift und Inhalt wären richtig, und bei Aktionen mit `concurrent` fiele auch die Auswertung nicht auf. Ohne diese Prüfung ginge dieselbe Lieferung zweimal ein.

**Unterschrift des Verfassers** (Punkte 5 und 6). Der Verfasser kann ein dritter Staat sein, den der Empfänger nicht kennt oder dessen Schlüsselakte er in einem alten Stand hat. Dann sucht er den Staat über `address` aus `parties` oder lädt sein Profil neu, bevor er den Eintrag aufnimmt. Für diese Abrufe gelten die Grenzen aus Kapitel 02, Abschnitt 5, und zwei weitere Regeln. Erst MUSS die Unterschrift des Protokollführers am Eintrag geprüft sein. Und je Nachricht SOLL er höchstens 10 solche Verfasser nachladen, die übrigen erst beim nächsten Mal. Sonst könnte jemand mit erfundenen Verfassern beliebig viele Abrufe bei anderen auslösen. Fehlt der Schlüssel danach immer noch in der Akte, antwortet er mit `unavailable`. Der Absender versucht es dann später erneut. Kam der Eintrag in einer Quittung oder als Antwort auf `case.sync`, gibt es keinen solchen Absender. Dann MUSS der Empfänger selbst wieder fragen, mit derselben Nachricht oder mit `case.sync`, in wachsenden Abständen und mindestens einmal am Tag. Steht der Schlüssel in der Akte, galt aber zum Zeitpunkt `time` nicht, hilft Warten nicht: `unknown_key`. Der Empfänger DARF den Eintrag bis dahin NICHT aufnehmen. Sonst könnte der Protokollführer die Zustimmung eines Staates erfinden, der gerade nicht erreichbar ist. Angehalten wird der Vorgang deswegen nicht.

**Falscher Protokollführer** (Punkt 7). Schickt ein Staat, der an dem Vorgang nicht beteiligt ist, einen Eintrag mit einer Nummer größer als 1, lautet die Antwort `gap` mit `details.have` = 0. So antwortet auch, wer den Vorgang nicht kennt. In beiden Fällen bleibt der Vorgang, wie er ist. Ein Fremder DARF ihn nicht anhalten können. Der Empfänger SOLL auch hier `case.sync` schicken, mit `after` = 0 wie bei einem unbekannten Vorgang. Sonst könnte der Fremde am Ausbleiben erkennen, dass es den Vorgang gibt. Einträge aus der Antwort eines Unbeteiligten übergeht er.

**Lücke** (Punkt 10). Der Empfänger antwortet mit `gap`, `details.have` nennt seine letzte Nummer. Er MUSS dann selbst `case.sync` an den Protokollführer schicken. Der Absender des Eintrags versucht es später noch einmal, weil `gap` vorübergehend ist.

**Ablehnung des ersten Eintrags** (Punkt 16). Führt der Staat des Eröffnenden das Protokoll, erfahren die anderen erst durch den ersten Eintrag von dem Vorgang. Sie dürfen ihn ablehnen. Der Vorgang bleibt dann beim Protokollführer bestehen, der ablehnende Staat nimmt nicht teil. Der Protokollführer MUSS das seinem Benutzer mitteilen. Laufende Vorgänge DARF ein Staat nicht nachträglich so ablehnen.

**Offener Schritt.** Ein Staat, der einen Schritt verschickt hat, wartet auf die Antwort des Protokollführers. Bis dahin ist der Schritt offen:

- Er ändert den eigenen Stand noch nicht. Die Oberfläche MUSS ihn als unbestätigt zeigen.
- Der Staat DARF in diesem Vorgang keinen weiteren Schritt verschicken, bis der offene entschieden ist.
- Entschieden ist er durch einen Eintrag, der ihn enthält, durch eine unterschriebene Ablehnung oder durch einen bestätigten Rückzug.

## 8. Abgleich

Mit `case.sync` holt ein Staat fehlende Einträge. Mit `case.list` vergleichen zwei Staaten alle gemeinsamen Vorgänge.

**`case.sync` beantworten:**

1. Ist der Vorgang unbekannt oder der Absender nicht beteiligt: `{"known": false, "entries": []}`. Der Staat verrät nicht, welcher Fall vorliegt.
2. Sonst schickt er alle Einträge mit einer Nummer größer als `after`, in der richtigen Reihenfolge, dazu `head` mit Nummer und Prüfsumme seines letzten Eintrags.
3. Eine Antwort enthält höchstens 100 Einträge. Sie SOLL nicht größer als 700000 Byte werden, enthält aber mindestens einen Eintrag, wenn es einen gibt.
4. Ist `head.seq` größer als die letzte erhaltene Nummer, fragt der andere Staat noch einmal. Er tut es nur, wenn ihn die Antwort weitergebracht hat, also mindestens ein neuer Eintrag dazukam. Sonst ließe ihn eine falsche Angabe endlos fragen.

Jeder Beteiligte MUSS auf `case.sync` antworten, nicht nur der Protokollführer. So kann auch der Protokollführer nach einem Datenverlust seine eigenen Einträge zurückholen. Er MUSS sie annehmen, wenn sie seine Unterschrift tragen und die Prüfung aus Abschnitt 7 bestehen. Der Partner übergibt sie nur, unterschrieben hat sie er selbst.

**`case.list` auswerten.** Für jeden Vorgang der Antwort vergleicht der Fragende mit seinem Stand. Nennt ein Partner einen Vorgang, den der Fragende kennt und an dem der Partner nicht beteiligt ist, SOLL er trotzdem `case.sync` mit `after` 0 schicken und die Antwort übergehen. Sonst verriete das Schweigen, dass es den Vorgang gibt. Für alle anderen gilt:

| Vergleich | Folge |
| --- | --- |
| Der Partner hat eine höhere Nummer, oder der Vorgang fehlt hier. | `case.sync` an den Partner |
| Gleiche oder kleinere Nummer, und die eigene Prüfsumme bei dieser Nummer ist eine andere | `case.sync` an den Partner, mit `after` = Nummer minus 1. Eine Behauptung genügt nicht zum Anhalten. Das tut erst die zweite unterschriebene Fassung (Abschnitt 7, Punkt 8). |
| Der Partner hat eine kleinere Nummer, und der eigene Staat führt das Protokoll. | Fehlende Einträge als `case.entry` schicken |
| Der Vorgang fehlt in der Liste des Partners. | nichts. Vielleicht hat er ihn abgelehnt. |
| Alles gleich | nichts |

**Der Partner bestimmt nicht, wie viel Arbeit entsteht.** Für den Fragenden gilt:

- Eine Antwort nennt höchstens 500 Vorgänge. Nennt sie mehr, verwirft er sie ganz: `invalid_data`.
- `next` MUSS in der Sortierung hinter dem `after` seiner Frage liegen. Sonst fragt er nicht weiter. Die Liste liefe sonst im Kreis.
- Er SOLL je Partner höchstens 200 Seiten am Tag abfragen.
- Er SOLL nicht mehr als 1000 unbeantwortete `case.sync` und `case.entry` an einen Partner anhäufen. Ist die Zahl erreicht, macht er eine Pause und setzt später an derselben Stelle fort. So geht nichts verloren, auch wenn zwei Staaten sehr viele Vorgänge teilen.

Ein Staat SOLL `case.list` einmal am Tag an jeden Partner schicken, der Vorgänge bearbeitet. So fallen verlorene Einträge auch ohne Fehlermeldung auf.

**Nach einer Rücksicherung oder einem Umzug** fehlen Einträge, die nach der Sicherung entstanden sind. Der Staat MUSS sofort `case.list` an alle Partner schicken und die Lücken schließen. Kann die Software nicht selbst erkennen, dass eine Sicherung eingespielt wurde, MUSS sie dem Betreiber dafür einen Knopf oder Befehl geben und ihn in der Anleitung nennen.

Für den Protokollführer ist das besonders wichtig. Nimmt er nach der Rücksicherung einen neuen Schritt auf, bevor er seine verlorenen Einträge zurückhat, vergibt er eine Nummer zum zweiten Mal. Die Partner halten den Vorgang dann an. Er SOLL deshalb Schritte in Vorgängen mit anderen Staaten mit `unavailable` ablehnen, bis der Abgleich mit allen beteiligten Staaten gelungen ist. Das gilt auch für Schritte zu Vorgängen, die er nach der Rücksicherung nicht kennt. Bleibt ein Staat länger als einen Tag stumm, DARF der Protokollführer ohne ihn weitermachen.

## 9. Rückzug

Ein Schritt hängt, weil der Protokollführer nicht antwortet. Der Handelnde will ihn nicht mehr. Löschen genügt nicht, denn der Schritt könnte schon angekommen sein. So wird es eindeutig:

1. Der Absender stellt die Zustellung des Schritts ein.
2. Er schickt `case.sync` mit `withdraw` = Kennung des Schritts.
3. Der Protokollführer sieht nach, ob ein Schritt dieses Absenders mit dieser Kennung im Protokoll steht:
   - **Nein:** Er merkt sich die Kennung dauerhaft als zurückgezogen und antwortet mit `"withdrawn": true`. Kommt der Schritt später doch noch an, lehnt er ihn mit `withdrawn` ab.
   - **Ja:** Er antwortet mit `"withdrawn": false` und schickt die Einträge wie immer.
4. Erst nach dieser Antwort gilt der Schritt als nicht geschehen oder als geschehen. Es zählt nur die unterschriebene Antwort des Protokollführers. Was andere Beteiligte wissen, entscheidet nichts.

Kennt der Empfänger den Vorgang, führt aber ein anderer Staat das Protokoll, lehnt er `withdraw` eines Beteiligten mit `invalid_request` ab und sperrt nichts. Ein Unbeteiligter bekommt dieselbe Antwort wie bei einem unbekannten Vorgang.

Der Protokollführer MUSS die Kennung auch dann sperren, wenn er den Vorgang nicht kennt. Dann war der Schritt ein `open`, das nie ankam. Er antwortet mit `{"known": false, "entries": [], "withdrawn": true}`.

Die Sperre gilt nur für Schritte des Staates, der den Rückzug geschickt hat.

Geht die Antwort auf `case.sync` verloren, wiederholt der Absender die Nachricht. Das Ergebnis bleibt gleich.

Ein aufgenommener Schritt lässt sich nicht zurückziehen. Dafür braucht es eine Aktion der Vorgangsart, etwa `withdraw` beim Visum.

## 10. Abweichung und Anhalten

Zwei Fassungen desselben Eintrags beweisen, dass etwas nicht stimmt: ein Fehler, eine schlecht eingespielte Sicherung oder ein Betrug. Kein Programm kann das von selbst entscheiden.

Ein Staat MUSS einen Vorgang anhalten, wenn

- der Protokollführer zu einer Nummer zwei verschiedene Einträge unterschrieben hat,
- ein Eintrag nicht an die eigene Kopie anschließt,
- ein Eintrag nach der Auswertung nicht erlaubt ist oder einen falschen Zustand nennt.

Grund ist immer ein Eintrag mit gültiger Unterschrift des Protokollführers. Bloße Angaben anderer Staaten genügen nicht.

Der Protokollführer MUSS ihn anhalten, wenn ein Beteiligter einen Eintrag mit einer unterschriebenen Quittung ablehnt und der Fehler `conflict`, `invalid_transition`, `invalid_data`, `invalid_request`, `invalid_signature`, `unknown_key` oder `not_allowed` ist.

Lautet der Fehler `too_large`, hält der Protokollführer nicht an. Er SOLL aber seine Beteiligten informieren, denn der Partner kann dem Vorgang von da an nicht mehr folgen.

Auch ein Beteiligter, der einen Eintrag mit `too_large` ablehnt, hält nicht an. Er SOLL seine Beteiligten warnen. Sein Protokoll endet vor diesem Eintrag. Auf spätere Einträge antwortet er deshalb wie sonst mit `gap`.

Anhalten heißt:

1. Der Staat verschickt keine Schritte mehr in diesem Vorgang und nimmt keine auf. Eingehende Schritte und neue Einträge lehnt er mit `conflict` ab.
2. Er behält beide Fassungen als Beweis.
3. Er informiert seinen Betreiber und die Beteiligten.
4. `case.sync` und `case.list` beantwortet er weiter.

Die Betreiber klären die Ursache miteinander. Danach hebt jeder das Anhalten auf und schickt `case.sync`. Lässt sich die Kette nicht retten, eröffnen die Beteiligten einen neuen Vorgang und nennen den alten in `related`. Die Einträge bleiben als Belege erhalten.

Ein Staat DARF vorhandene Einträge NICHT von selbst durch andere ersetzen.

## 11. Fristen

Ein Zustand kann eine Frist haben:

```json
"signature": { "title": "Zur Unterschrift", "deadline": { "field": "signUntil", "action": "lapse" } }
```

Sie läuft ab, wenn der Zeitpunkt aus dem Feld `field` der Akte vorbei ist. Ein Datum läuft mit dem Ende des Tages ab, 23:59:59 UTC. Fehlt das Feld in der Akte, gibt es keine Frist.

Nur der Protokollführer löst Fristen aus. Nach dem Ablauf SOLL er bald einen gewöhnlichen Schritt mit der Aktion `action` aufnehmen. Er handelt dabei für einen eigenen Beteiligten aus einer Rolle in `by`, mit `"actor": {"name": "Fristablauf", "automated": true}`.

Eine Vorgangsart MUSS deshalb so gebaut sein, dass die Rolle in `by` beim Protokollführer zu Hause ist und die Aktion keine Pflichtfelder hat.

Bei fremden Vorgangsarten (Abschnitt 13) löst er Fristen nicht von selbst aus. Er weist die eigenen Beteiligten nur darauf hin.

Bis der Eintrag da ist, bleibt der Zustand unverändert, auch wenn die Frist vorbei ist. Ein Schritt, der den Protokollführer vorher erreicht, gilt noch. Partner können den Ablauf nicht erzwingen. Sie sehen aber, dass die Frist vorbei ist, und SOLLEN das anzeigen.

Bleibt `internal` bei einer solchen Aktion unbeachtet, schadet das nicht: Ein Schritt vor Ablauf der Frist ist nach der Auswertung gültig. Der Protokollführer SOLL eigenen Benutzern Aktionen mit `internal` nicht anbieten.

## 12. Nachweise aus Vorgängen

Eine Aktion mit `issues` stellt einen Nachweis aus, etwa ein Visum:

```json
"issues": { "kind": "visa", "title": "Visum", "subject": "applicant", "validFrom": "validFrom", "validUntil": "validUntil", "claims": ["purpose", "conditions"] }
```

| Schlüssel | Bedeutung |
| --- | --- |
| `kind` | Art des Nachweises, Pflicht |
| `subject` | Rolle, deren erster Beteiligter der Inhaber ist, Pflicht |
| `title` | Bezeichnung. Ohne Angabe der Titel der Vorgangsart |
| `validFrom`, `validUntil` | Namen von Datumsfeldern. Fehlt der Beginn, gilt der heutige Tag. Fehlt das Ende, ist der Nachweis unbefristet. |
| `claims` | Felder, die als Angaben in den Nachweis kommen. Werte aus dem Schritt gehen vor Werten aus der Akte. Fehlende Felder werden weggelassen. |

Der Verfasser des Schritts unterschreibt den Nachweis (Kapitel 07, Abschnitt 4) und legt das JWS in `data` unter dem festen Namen `credential` ab. Dieses Feld steht nicht in `fields`.

**Prüfung.** Der Protokollführer vor der Aufnahme und jeder Beteiligte nach der Auswertung prüfen:

1. `credential` ist ein vollständiger Nachweis, und sein Unterzeichner ist der Verfasser des Schritts.
2. `issuer.state` ist der Verfasser, `issuer.id` ist `party`.
3. `kind` ist der Wert aus `issues`.
4. `subject.id` ist der erste Beteiligte der Rolle aus `issues.subject`.
5. `case` ist dieser Vorgang.
6. Die Unterschrift stimmt. Ist nur der Schlüssel des Nachweises noch unbekannt, hält das den Eintrag nicht auf. Der Nachweis gilt aber erst als echt, wenn seine Unterschrift geprüft ist (Kapitel 07, Abschnitt 6.1). Erweist sie sich später als falsch, ist er nicht echt. Der Staat KANN den Vorgang dann anhalten.
7. Nennt `issuer.kind` keine Behörde, ist `kind` keine amtliche Art (Kapitel 07, Abschnitt 4). Ausgenommen ist die Vorgangsart `accreditation`. Eigene Vorgangsarten sind nicht ausgenommen.

Sonst `invalid_data`. Liegt unter der `id` schon ein anderer Nachweis desselben Ausstellers, ist es `conflict`. Ein Beteiligter hält den Vorgang in beiden Fällen an (Abschnitt 7, Punkt 18). Ein Nachweis eines anderen Ausstellers mit derselben `id` stört dagegen nicht.

Gültigkeit und Angaben im Nachweis vergleicht niemand mit den Feldern des Schritts. Weichen sie ab, gilt der Nachweis. Ihn hat der Aussteller unterschrieben, und nur ihn sieht, wer ihn später prüft.

Der Heimatstaat des Inhabers legt den Nachweis in dessen Sammlung. Eine zusätzliche Nachricht `credential.issue` gibt es dafür nicht.

**`credentialStatus`** nennt `valid`, `suspended` oder `revoked`. Der Schritt setzt damit den Status aller Nachweise, die dieser Vorgang ausgestellt hat. Die Beteiligten übernehmen ihn aus dem Eintrag. Der Aussteller MUSS auch seinen Statusendpunkt ändern. Er schickt dem Heimatstaat des Inhabers zusätzlich `credential.status`, damit dieser eine unterschriebene Auskunft hat. Ein Widerruf ist endgültig. Spätere Schritte ändern daran nichts.

## 13. Eigene Vorgangsarten

Jeder kann Vorgangsarten erfinden, ohne jemanden zu fragen.

1. Der Name beginnt mit einem Namensraum, etwa `fischerei.example:quota.request` (Kapitel 01, Abschnitt 8).
2. Der erste Schritt enthält die ganze Beschreibung unter `definition`. `type` und `version` darin sind gleich wie im Schritt.
3. Wer sie bearbeitet, nennt sie im Profil unter `capabilities` mit einer Adresse in `definition`.

**`cases.generic`.** Ein Staat mit dieser Fähigkeit nimmt auch eigene Vorgangsarten an, die er nicht kennt. Er prüft die mitgebrachte Beschreibung (Abschnitt 2.6) und wertet damit aus. Seine Oberfläche baut Formulare und Ansicht aus der Beschreibung. Ein Mensch entscheidet. Die Umsetzung DARF aus einer fremden Beschreibung nichts ableiten, was über den Vorgang hinausgeht, etwa Buchungen.

Fremd ist jede Beschreibung, die weder zum Standard noch zur eigenen Software oder ihren Modulen gehört. Sie beschreibt nur den Ablauf. Was jemand im eigenen Staat darf, bestimmt sie nicht:

- `scope` zählt nicht. Die nötige Befugnis heißt immer `<type>.<Aktion>`.
- Eine Aktion mit `issues` braucht die Befugnis zum Ausstellen von Nachweisen, in dieser Spezifikation `credential.issue`.
- Fristen lösen nichts von selbst aus (Abschnitt 11).

Ohne diese Fähigkeit lehnt ein Staat jede Vorgangsart mit `unsupported` ab, die er nicht selbst anbietet. Das gilt nur für neue Vorgänge. Bietet er eine Vorgangsart später nicht mehr an, nimmt er Schritte und Einträge laufender Vorgänge weiter an.

**Viele Beschreibungen.** Jede mitgebrachte Fassung bleibt liegen, solange es Vorgänge dazu gibt. Ein Staat SOLL deshalb begrenzen, wie viele verschiedene Fassungen er von einem anderen Staat annimmt, etwa auf 100. Einen neuen Vorgang mit einer weiteren lehnt er mit `unsupported` ab. Vorgänge mit schon bekannten Fassungen bleiben möglich.

Ein Name ohne Namensraum mit einer mitgeschickten Beschreibung ist nicht erlaubt. Der Empfänger ignoriert `definition` dann und antwortet mit `unsupported`, wenn er die Vorgangsart nicht kennt.

**Welche Fassung gilt?** Bei Vorgangsarten mit Namensraum gilt für jeden Vorgang die Fassung aus seinem ersten Schritt. Sie ist unterschrieben. Für den Standard gilt Abschnitt 2.7. Zwei Vorgänge mit demselben Namen können also verschiedene Regeln haben, solange der Staat sie nur von Hand bearbeitet.

Bietet ein Staat die Vorgangsart selbst an, MUSS er die mitgebrachte Fassung mit seiner vergleichen:

- Ist die Version eine andere, antwortet er mit `unsupported`.
- Ist der Inhalt ein anderer, antwortet er mit `conflict`. Die Reihenfolge der Schlüssel in Objekten ist egal, `$schema` zählt nicht mit.

Sonst könnte jemand mit einer eigenen Fassung die Prüfungen und Buchungen umgehen, die dieser Staat an den Namen geknüpft hat.

**Eine gute Beschreibung:**

- hat aus jedem Zustand, der nicht `final` ist, einen Ausweg für jede Seite,
- gibt der Rolle das Protokoll, die am meisten zu entscheiden hat,
- verwendet `concurrent` nur für Aktionen ohne `to`,
- verwendet `pins` bei jeder Zustimmung zu einem Text,
- hat sprechende Titel, weil fremde Oberflächen nichts anderes zeigen können.
