# 04 Nachrichten

Dieses Kapitel ist Teil des Pflichtkerns.

## 1. Umschlag

Eine Nachricht ist ein JWS vom Typ `mulink-message+jws` ([Schema](schemas/message.schema.json)):

```json
{
  "mulink": "1.0",
  "id": "0d9f8a34-6b1c-4c55-9a10-6a7d2f8f4e21",
  "type": "link.request",
  "from": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq",
  "to": "mn_kkvaddcmckutgw5wcq6x64vd563dljq7",
  "time": "2027-01-15T10:00:00Z",
  "expires": "2027-02-14T10:00:00Z",
  "body": { "address": "navaria.example", "profile": "eyJhbGciOiJFZERTQSIs…" }
}
```

| Feld | Regel |
| --- | --- |
| `id` | UUID, die der Absender für diese Nachricht vergibt |
| `type` | Nachrichtentyp, höchstens 100 Zeichen, siehe Abschnitt 9 |
| `from`, `to` | Kennungen beider Staaten |
| `time` | Zeitpunkt der Unterschrift |
| `expires` | Bis dahin versucht der Absender die Zustellung. SOLL 30 Tage und DARF höchstens 60 Tage nach `time` liegen. |
| `body` | Inhalt, je nach Typ. Ohne Inhalt `{}`. |

Alle Felder sind Pflicht.

Verschickt wird sie mit POST an den Endpunkt `inbox` des Empfängers. Andere Methoden lehnt er ab (Abschnitt 3, Nr. 1). Ein Webserver davor DARF sie auch selbst ablehnen, mit einem HTTP-Status ab 400 und beliebigem Inhalt.

```http
POST /mulink/inbox HTTP/1.1
Host: sorben.example
Content-Type: application/json

{"message":"eyJhbGciOiJFZERTQSIs…"}
```

## 2. Antwort

Es gibt zwei Arten von Antworten.

**Unterschriebene Quittung.** Der Empfänger hat den Absender erkannt und die Nachricht angenommen oder abgelehnt.

```json
{ "receipt": "eyJhbGciOiJFZERTQSIs…" }
```

Die Quittung ist ein JWS vom Typ `mulink-receipt+jws` ([Schema](schemas/receipt.schema.json)):

```json
{
  "mulink": "1.0",
  "message": "0d9f8a34-6b1c-4c55-9a10-6a7d2f8f4e21",
  "digest": "9b0c…",
  "from": "mn_kkvaddcmckutgw5wcq6x64vd563dljq7",
  "to": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq",
  "time": "2027-01-15T10:00:02Z",
  "status": "accepted",
  "result": { "link": "pending" }
}
```

| Feld | Bedeutung |
| --- | --- |
| `message` | `id` der Nachricht |
| `digest` | Prüfsumme der Nachricht in Kompaktform (Kapitel 02, Abschnitt 3) |
| `from`, `to` | Aussteller der Quittung und Absender der Nachricht. Gegenüber der Nachricht sind sie vertauscht. |
| `status` | `accepted` oder `rejected` |
| `result` | Ergebnis, je nach Nachrichtentyp. Immer ein Objekt, auch leer. |
| `error` | Nur bei `rejected`: der Fehler |

Bei `accepted` ist der HTTP-Status 200, bei `rejected` der Status des Fehlers.

**Einfacher Fehler.** Der Empfänger konnte den Absender nicht sicher erkennen. Die Antwort ist nicht unterschrieben:

```json
{ "error": { "code": "expired", "message": "Die Nachricht ist abgelaufen.", "temporary": false } }
```

Ein Fehler hat immer `code` und `message`. `message` ist ein Satz für Menschen. `temporary` sagt, ob eine Wiederholung sinnvoll ist. `details` ist ein freiwilliges Objekt. Bei `invalid_data` SOLL `details.field` das betroffene Feld nennen. `code`, `message` und `details.field` sind Zeichenketten, `temporary` ist `true` oder `false`. `message` SOLL höchstens 500 Zeichen haben.

## 3. Eine Nachricht annehmen

Der Empfänger prüft in dieser Reihenfolge. Der erste Verstoß bestimmt die Antwort.

**Teil A: Einfache Fehler ohne Unterschrift**

| Nr. | Prüfung | Kürzel |
| --- | --- | --- |
| 1 | Die Methode ist POST. | `invalid_request` |
| 2 | Der Körper ist nicht größer als `maxMessageBytes`. | `too_large` |
| 3 | Der Absender schickt nicht zu viele Anfragen. | `rate_limited` |
| 4 | Der Körper ist ein JSON-Objekt mit `message`. | `invalid_request` |
| 5 | `message` ist ein JWS vom richtigen Typ (Kapitel 02, Abschnitt 3, Punkte 1 bis 4). | `invalid_request` oder `invalid_signature` |
| 6 | `mulink` ist vereinbar. | `unsupported` |
| 7 | `id`, `from`, `type`, `time` und `expires` haben die richtige Form, `body` ist ein Objekt. `expires` liegt höchstens 60 Tage nach `time`. | `invalid_request` |
| 8 | `to` ist dieser Staat. | `unknown_recipient` |
| 9 | Dieser Staat ist nicht geschlossen (`closed`) und nicht umgezogen (`moved`). | `not_connected`, bei Umzug `unavailable` |
| 10 | `time` liegt höchstens 600 Sekunden in der Zukunft. | `invalid_request` |
| 11 | `expires` ist nicht vorbei. | `expired` |
| 12 | Der Absender ist bekannt, siehe unten. | `not_connected` |
| 13 | Die Unterschrift ist gültig und frisch, der Schlüssel gehört zu `from`. | `unknown_key` oder `invalid_signature` |

**Zu Punkt 4 und 5.** Enthält das JSON mehr Objekte und Listen als erlaubt (Kapitel 01, Abschnitt 6), lautet das Kürzel `too_large`.

**Zu Punkt 7.** Die Grenze schützt vor alten Schlüsseln. Wer einen längst ersetzten Schlüssel stiehlt, etwa aus einer alten Sicherung, kann `time` zurückdatieren, `expires` dann aber nicht mehr weit genug in die Zukunft legen. 60 Tage nach dem Ersetzen ist ein solcher Schlüssel für Nachrichten wertlos.

**Zu Punkt 12.** Bei `link.request`, `link.accept` und `state.updated` prüft der Empfänger zuerst `body.profile`. Fehlt es, antwortet er mit `invalid_request`.

1. Das Profil ist gültig und seine `id` ist gleich `from`. Sonst `invalid_signature` oder der Fehler der Profilprüfung.
2. Kennt der Empfänger den Staat noch nicht, ist nur `link.request` erlaubt. Sonst `not_connected`.
3. Ist der Staat neu oder nennt das Profil eine andere Adresse als die bekannte, ruft der Empfänger diese Adresse ab (Kapitel 03, Abschnitt 3). Findet er dort einen anderen Staat, antwortet er mit `invalid_signature`. Ist die Adresse nicht erreichbar, liegt dort kein lesbares Hostdokument, führt das Hostdokument unter dieser Adresse keinen Staat oder leitet sie zu oft um, antwortet er mit `unavailable`. Der Absender versucht es dann später erneut.
4. Sonst übernimmt er das Profil nach den Regeln aus Kapitel 03, Abschnitt 2. Ein veraltetes Profil ist kein Fehler. Er behält dann das bekannte und ruft nichts ab, auch wenn im veralteten eine andere Adresse steht.

Der Empfänger SOLL diese Abrufe begrenzen und darüber mit `rate_limited` antworten. Er zählt getrennt, damit ein einzelner Fremder nicht alle anderen aussperrt. Üblich sind diese Grenzen, in dieser Reihenfolge geprüft:

| Gezählt wird | Grenze |
| --- | --- |
| je Absender nach IP-Adresse (Kapitel 03, Abschnitt 7) | 10 in 10 Minuten |
| je Host aus der Adresse im Profil | 30 in 10 Minuten |
| alle Fremden zusammen | 300 in 10 Minuten, 1000 am Tag |

Verbundene Partner zählen nicht mit. Für sie führt der Empfänger je Partner einen eigenen Zähler, etwa 10 in 10 Minuten. So kann ein Partner auch dann seinen Umzug melden, wenn gerade viele Fremde anfragen.

`body.address` ist ein Hinweis für Menschen. Maßgeblich ist die Adresse im Profil.

Bei allen anderen Typen muss der Empfänger den Staat schon kennen.

**Teil B: Unterschriebene Ablehnung**

Ab hier steht der Absender fest. Der Empfänger MUSS jedes weitere Ergebnis als Quittung unterschreiben.

| Nr. | Prüfung | Kürzel |
| --- | --- | --- |
| 14 | Dieser Staat schickt nicht zu viele Nachrichten, siehe Abschnitt 8. | `rate_limited` |
| 15 | Der Absender ist nicht gesperrt. | `blocked` |
| 16 | Der Nachrichtentyp ist bekannt. | `unsupported` |
| 17 | Es besteht eine Verbindung. Gilt nicht für `link.*` und `state.updated`. | `not_connected` |
| 18 | Die Nachrichtenkennung ist neu oder gehört zum selben Inhalt, siehe Abschnitt 4. | `conflict` |
| 19 | Fachliche Prüfung je Typ | je Typ |

Danach verarbeitet der Empfänger die Nachricht und antwortet mit `accepted`.

Von abgelehnten Nachrichten nicht verbundener Staaten braucht er nichts aufzuheben. Sonst könnte jeder Fremde seine Datenbank füllen.

**Alles oder nichts.** Verarbeitung, Speichern der Nachricht und Speichern der Quittung MÜSSEN zusammen gelingen oder zusammen scheitern. Sonst könnte eine Wirkung ohne Quittung bleiben oder doppelt eintreten. Bricht die Verarbeitung ab, antwortet der Empfänger mit dem einfachen Fehler `internal`.

[`examples/fehler.json`](examples/fehler.json) enthält zu fast jeder Prüfung einen Fall mit der erwarteten Antwort.

## 4. Genau einmal

Ein Absender wiederholt eine Nachricht, bis er eine Quittung hat. Der Empfänger MUSS Wiederholungen erkennen.

Schlüssel ist das Paar aus `from` und `id`. Kommt eine Nachricht mit bekanntem Paar an, gilt nach den Prüfungen 1 bis 17:

- **Gleiche Prüfsumme und früher angenommen:** Der Empfänger verarbeitet nichts. Er schickt dieselbe Quittung noch einmal, Byte für Byte.
- **Andere Prüfsumme und früher angenommen:** `conflict`.
- **Früher abgelehnt:** Der Empfänger KANN sie neu prüfen. Das Ergebnis darf jetzt anders ausfallen, etwa nach einem behobenen Fehler. Der Absender verschickt endgültig abgelehnte Nachrichten nicht noch einmal.

Der Empfänger MUSS angenommene Nachrichten und ihre Quittungen mindestens bis 7 Tage nach `expires` aufheben. Er SOLL sie dauerhaft aufheben, weil sie Beweise sind.

**Inhalte haben eigene Kennungen.** Nach einem Schlüsselwechsel kann derselbe Inhalt in einem neuen Umschlag ankommen. Schritte, Post, Ereignisse und Nachweise tragen deshalb eigene Kennungen. Der Empfänger MUSS auch daran erkennen, dass er sie schon hat, und dann mit `accepted` antworten.

Kennungen vergibt jeder Staat selbst. Bei Schritten, Post und Ereignissen zählen sie deshalb nur zusammen mit dem Staat, von dem der Inhalt stammt. Was bei gleicher Kennung und anderem Inhalt gilt, steht beim jeweiligen Inhalt: Schritte in Kapitel 05, Abschnitt 6, Post in Kapitel 06, Abschnitt 1, Ereignisse in Kapitel 06, Abschnitt 3, Nachweise in Kapitel 07, Abschnitt 5.

## 5. Eine Nachricht zustellen

1. Der Absender prüft, ob der Empfänger die nötige Fähigkeit nennt (Abschnitt 9) und ob die Nachricht in `maxMessageBytes` passt.
2. Er unterschreibt sie und speichert sie, bevor er sie verschickt.
3. Er schickt sie an den Endpunkt `inbox` aus dem zuletzt bekannten Profil. Bei Wiederholungen nimmt er die Adresse, die inzwischen gilt.
4. Er prüft die Antwort nach Abschnitt 6.
5. Bei einem vorübergehenden Fehler wartet er und schickt **dieselben Bytes** noch einmal.

**Wartezeiten.** SOLL: 30 Sekunden, 2 Minuten, 10 Minuten, 30 Minuten, 1 Stunde, 3 Stunden, 6 Stunden, 12 Stunden, danach alle 12 Stunden. Nennt die Antwort `Retry-After` in Sekunden, wartet der Absender mindestens so lange, höchstens aber einen Tag. Nach `expires` gibt er auf und meldet das seinem Benutzer.

**Bald wieder da.** Meldet sich ein Partner, der vorher nicht erreichbar war, KANN der Absender wartende Nachrichten an ihn sofort versuchen. Das gilt nicht für Nachrichten, die der Partner zuletzt mit `rate_limited` abgelehnt hat.

**Reihum.** Warten Nachrichten an mehrere Empfänger, SOLL der Absender reihum zustellen: eine je Empfänger, dann von vorn. Empfänger, die nicht oder nur langsam antworten, kommen nach den anderen. Das gilt auch über mehrere Durchgänge hinweg. Sonst verbraucht ein einziger träger Partner in jedem Durchgang die ganze Zeit, und alle anderen warten.

**Reihenfolge.** Nachrichten können sich überholen. Kein Empfänger darf sich auf ihre Reihenfolge verlassen. Wo sie zählt, regelt das der Inhalt, etwa die Nummer eines Eintrags.

**Zustellungen auf demselben Server.** Sind beide Staaten auf einem Server zu Hause, KANN die Übertragung intern laufen. Unterschriften, Prüfungen und Quittungen bleiben gleich.

## 6. Die Antwort prüfen

Enthält die Antwort `receipt`, prüft der Absender:

1. Es ist ein gültiges JWS vom Typ `mulink-receipt+jws`.
2. `message` ist die Kennung und `digest` die Prüfsumme der eigenen Nachricht.
3. `from` ist der Empfänger, `to` der eigene Staat.
4. Die Unterschrift gehört zu `from` und ist frisch gültig zum Zeitpunkt `time`.

Stimmt etwas nicht, zählt die Quittung nicht. Der Fehler ist der aus der Prüfung, bei Punkt 2 und 3 `invalid_signature`. Ist dieser Fehler endgültig, endet die Zustellung. Bewiesen ist damit nichts: Ein Schritt bleibt dann offen und gilt nicht als abgelehnt (Kapitel 05, Abschnitt 9).

**Form der Quittung.** Auch eine gültige Unterschrift sagt nichts über die Form des Inhalts. Bevor der Absender damit arbeitet, gilt:

- `status` ist weder `accepted` noch `rejected`: Die Quittung nennt kein Ergebnis. Das gilt als `unavailable`.
- `result` fehlt oder ist kein Objekt: Es gilt als leer. Felder darin prüft er wie bei jeder Nachricht.
- `error` fehlt bei `rejected`, oder `code` ist kein Text: Die Ablehnung gilt als `invalid_request` und ist endgültig.
- `message` oder `details` haben den falschen Typ: Er lässt sie weg. `temporary` zählt nur, wenn es genau `true` ist.

**Ergebnis:**

- `accepted`: Die Nachricht ist zugestellt. Der Absender hebt die Quittung auf und wertet `result` aus.
- `rejected`: Der Code entscheidet, ob er es noch einmal versucht.

Enthält die Antwort `error`, entscheidet ebenfalls der Code.

Enthält die Antwort weder noch, hat nicht µLink geantwortet, sondern vielleicht eine Wartungsseite. Das gilt als `unavailable` und ist vorübergehend, bei jedem HTTP-Status. Einzige Ausnahme ist Status 413: Er gilt als `too_large`.

**Der Unterschied zwischen beiden Arten ist wichtig.** Eine unterschriebene Ablehnung beweist, dass der Empfänger die Nachricht nicht verarbeitet hat. Ein einfacher Fehler oder eine ausbleibende Antwort beweist nichts. Der Empfänger könnte sie verarbeitet haben, und nur die Antwort ging verloren. Ein Absender DARF seinem Benutzer dann NICHT sagen, die Handlung sei nicht geschehen. Bei Schritten eines Vorgangs hilft der Rückzug aus Kapitel 05, Abschnitt 9.

## 7. Fehlerkürzel

| Kürzel | HTTP | Vorübergehend | Bedeutung |
| --- | --- | --- | --- |
| `invalid_request` | 400 | nein | Form der Anfrage, der Zeitangabe oder des JWS ist falsch. |
| `invalid_signature` | 401 | nein | Unterschrift, Schlüsselakte oder Urheber stimmt nicht. |
| `unknown_key` | 401 | siehe unten | Der Schlüssel ist unbekannt, widerrufen oder war nicht gültig. |
| `not_connected` | 403 | nein | Es besteht keine Verbindung, oder der Staat ist geschlossen. |
| `blocked` | 403 | nein | Der Absender ist gesperrt. |
| `not_allowed` | 403 | nein | Diese Seite darf das nicht. |
| `unknown_recipient` | 404 | nein | Staat oder Teilnehmer ist hier nicht bekannt. |
| `not_found` | 404 | nein | Das Gesuchte gibt es hier nicht. |
| `conflict` | 409 | nein | Der Inhalt widerspricht dem bekannten Stand. |
| `gap` | 409 | ja | Es fehlen frühere Einträge. |
| `invalid_transition` | 409 | nein | Beim jetzigen Zustand nicht möglich. |
| `withdrawn` | 409 | nein | Der Schritt wurde zurückgezogen. |
| `expired` | 410 | nein | Die Nachricht ist abgelaufen. |
| `too_large` | 413 | nein | Die Anfrage oder ein Objekt darin ist zu groß. |
| `invalid_data` | 422 | nein | Inhaltliche Angaben fehlen oder sind falsch. |
| `unsupported` | 422 | nein | Version, Nachrichtentyp oder Vorgangsart wird nicht unterstützt. |
| `rejected_by_policy` | 422 | nein | Eine örtliche Regel lässt das nicht zu. |
| `insufficient_funds` | 422 | nein | Guthaben reicht nicht (Kapitel 08). |
| `insufficient_stock` | 422 | nein | Bestand reicht nicht (Kapitel 08). |
| `limit_exceeded` | 422 | nein | Eine Obergrenze ist überschritten (Kapitel 08). |
| `rate_limited` | 429 | ja | Zu viele Anfragen. |
| `internal` | 500 | ja | Fehler beim Empfänger. |
| `unavailable` | 503 | ja | Zurzeit nicht erreichbar. |

Maßgeblich ist das Kürzel und nicht der HTTP-Status. Bei der falschen Methode KANN der Status auch 405 sein. Bei vorübergehenden Fehlern ohne Quittung SOLL die Antwort `Retry-After` enthalten.

**`invalid_request` und `invalid_data`** liegen nah beieinander: Das erste meint die Form, das zweite den Inhalt. Nennt ein Kapitel für eine falsche Angabe das eine Kürzel, ist auch das andere erlaubt. Beide sind endgültig. Ein Absender DARF aus dem Unterschied nichts ableiten.

**`unknown_key`** kann daran liegen, dass der Empfänger ein veraltetes Profil hat. Der Absender SOLL insgesamt bis zu 5 Versuche machen. Danach ist der Fehler endgültig. Das gilt nur für die einfache Antwort ohne Unterschrift. Steht `unknown_key` in einer Quittung, kennt der Empfänger die Akte schon. Der Fehler ist dann sofort endgültig.

**Unbekannte Kürzel.** Ein späterer Standard oder ein Fachmodul kann weitere Kürzel verwenden. Dann gilt `temporary`. Fehlt das Feld, ist der Fehler endgültig.

## 8. Größe und Drosselung

Eine Nachricht mit Anhängen kann groß werden. Dateien stecken in Base64 im Inhalt, der Inhalt noch einmal in Base64url im JWS. In einem Schritt oder Eintrag kommen weitere Ebenen dazu. Jede Ebene macht den Inhalt um ein Drittel größer.

Ein Staat MUSS Anfragen bis 65536 Byte annehmen. Er SOLL 4 MiB annehmen. `maxMessageBytes` zählt den ganzen Körper der Anfrage.

Ein Protokolleintrag ist größer als der Schritt, den er enthält. Der protokollführende Staat muss ihn an alle Beteiligten weitergeben können. Ein Absender SOLL deshalb mit Anhängen höchstens etwa ein Drittel der kleinsten Grenze aller Beteiligten nutzen.

Ein Staat SOLL mindestens 600 Nachrichten je verbundenem Partner und Minute annehmen und darf darüber mit `rate_limited` antworten. Von nicht verbundenen Staaten braucht er deutlich weniger anzunehmen, etwa 30 in 10 Minuten. Beide Zähler SOLLEN getrennt sein, damit ein Partner nach dem Ende der Verbindung nicht sofort an der kleinen Grenze hängt.

**Grenzen für einzelne Objekte.** Ein Objekt darüber lehnt der Empfänger ab, auch wenn die Nachricht selbst klein genug ist:

| Objekt | Grenze | Kürzel | Kapitel |
| --- | --- | --- | --- |
| Jedes JSON-Dokument | 50000 Objekte und Listen | `too_large` | 01, Abschnitt 6 |
| Profil | 131072 Byte als JWS | `too_large` | 03, Abschnitt 2 |
| Beschreibung einer Vorgangsart | 100000 Byte | `too_large` | 05, Abschnitt 2.6 |
| Akte eines Vorgangs | 4194304 Byte | `too_large` | 05, Abschnitt 5 |
| Beteiligte eines Vorgangs | 100, je Rolle 50 | `invalid_data` | 05, Abschnitt 3 |
| Name oder Adresse eines Teilnehmers | 255 Zeichen | `invalid_data` | 01, Abschnitt 4 |
| Ereignis | 1048576 Byte als JWS, `body` 200000 Zeichen | `too_large`, `invalid_data` | 06, Abschnitt 3 |
| Nachweis | 131072 Byte als JWS | `too_large` | 07, Abschnitt 4 |
| Statusauskunft | 16384 Byte als JWS | `too_large` | 07, Abschnitt 6 |

## 9. Alle Nachrichtentypen

Die Spalte Fähigkeit sagt, was der Empfänger im Profil nennen muss, damit ein Absender den Typ verwenden darf.

| Typ | Fähigkeit | Zweck |
| --- | --- | --- |
| `link.request` | Kern | Verbindung anfragen |
| `link.accept` | Kern | Anfrage annehmen |
| `link.decline` | Kern | Anfrage ablehnen |
| `link.end` | Kern | Verbindung beenden |
| `state.updated` | Kern | Neues Profil bekannt geben |
| `case.step` | die Vorgangsart | Schritt an den protokollführenden Staat |
| `case.entry` | die Vorgangsart | Eintrag an einen Beteiligten |
| `case.sync` | eine Vorgangsart | Fehlende Einträge holen, Schritt zurückziehen |
| `case.list` | eine Vorgangsart | Gemeinsame Vorgänge vergleichen |
| `mail.send` | `mail` | Post zustellen |
| `event.publish` | `events` | Ereignis mitteilen |
| `event.subscribe` | `events` | Themen abonnieren |
| `event.unsubscribe` | `events` | Abo beenden |
| `credential.issue` | `credentials` | Nachweis an den Heimatstaat des Inhabers |
| `credential.status` | `credentials` | Neuer Status eines Nachweises |

Bei Vorgangsarten mit Namensraum genügt auch `cases.generic`.

### `link.request`

```json
{ "address": "navaria.example", "profile": "<JWS mulink-profile+jws>", "note": "Guten Tag aus Navaria." }
```

`note` ist freiwillig, höchstens 1000 Zeichen. Ergebnis: `{"link": "pending"}` oder `{"link": "connected"}`. Regeln: Kapitel 03, Abschnitt 4.

### `link.accept`

```json
{ "address": "sorben.example", "profile": "<JWS mulink-profile+jws>" }
```

Ergebnis: `{"link": "connected"}`. Ohne offene Anfrage: `invalid_transition`.

### `link.decline` und `link.end`

```json
{ "note": "Zurzeit nehmen wir keine neuen Partner auf." }
```

`note` ist freiwillig. Ergebnis: `{}`.

### `state.updated`

```json
{ "address": "navaria.example", "profile": "<JWS mulink-profile+jws>" }
```

Ergebnis: `{"revision": 8}`. Das ist die Revision, die der Empfänger jetzt gespeichert hat.

### `case.step`

```json
{ "step": "<JWS mulink-step+jws>" }
```

Ergebnis: `{"entry": "<JWS mulink-entry+jws>"}`. Bei Ablehnung mit `conflict` wegen eines veralteten Stands enthält `result` die fehlenden Einträge: `{"entries": […], "head": {"seq": 4, "digest": "…"}}`. Regeln: Kapitel 05, Abschnitt 6.

### `case.entry`

```json
{ "entry": "<JWS mulink-entry+jws>" }
```

Ergebnis: `{"seq": 4}`. Fehlen frühere Einträge: `gap`. Regeln: Kapitel 05, Abschnitt 7.

### `case.sync`

```json
{ "case": "7c0e1a52-…", "after": 3, "withdraw": "b3f1c9d0-…" }
```

`after` ist die Nummer des letzten Eintrags, den der Absender hat, sonst 0. `withdraw` ist freiwillig. Ergebnis:

```json
{ "known": true, "entries": ["<JWS>", "<JWS>"], "head": { "seq": 5, "digest": "…" }, "withdrawn": true }
```

Ist `case` oder `withdraw` keine UUID oder `after` keine ganze Zahl ab 0: `invalid_data`. Kennt der Empfänger den Vorgang nicht oder ist der Absender nicht beteiligt: `{"known": false, "entries": []}`. `withdrawn` steht nur da, wenn `withdraw` gesetzt war. Regeln: Kapitel 05, Abschnitte 8 und 9.

### `case.list`

```json
{ "after": "7c0e1a52-…" }
```

`after` ist freiwillig und dient zum Blättern. Ergebnis:

```json
{ "cases": [ { "case": "7c0e1a52-…", "seq": 5, "digest": "…", "host": "mn_kkvaddcmckutgw5wcq6x64vd563dljq7" } ], "next": "7c0e1a52-…" }
```

Die Liste enthält alle Vorgänge mit mindestens einem Eintrag, an denen der Absender beteiligt ist, sortiert nach Kennung. Höchstens 500 je Seite. `next` steht nur da, wenn es weitere gibt. Es ist die letzte Kennung dieser Seite und liegt in der Sortierung immer hinter `after`. Regeln für den Fragenden: Kapitel 05, Abschnitt 8.

### `mail.send`

```json
{ "mail": { "id": "…", "thread": "…", "from": { }, "to": [ ], "subject": "…", "text": "…", "official": false, "sentAt": "2027-01-15T10:00:00Z" }, "recipients": ["mn_kkva….k3v7q2m5x8c4b9da"] }
```

Ergebnis: `{"delivered": ["…"], "unknown": ["…"]}`. `unknown` fehlt, wenn alle bekannt sind. Regeln: Kapitel 06, Abschnitt 1.

### `event.publish`

```json
{ "event": "<JWS mulink-event+jws>" }
```

Ergebnis: `{}`. Regeln: Kapitel 06, Abschnitt 3.

### `event.subscribe` und `event.unsubscribe`

```json
{ "topics": ["news.*", "diplomacy.*"] }
```

1 bis 50 Themenmuster. Ergebnis beim Abonnieren: `{"denied": ["…"]}` mit den abgelehnten Mustern, sonst mit leerer Liste. Ergebnis beim Beenden: `{}`. Regeln: Kapitel 06, Abschnitt 4.

### `credential.issue`

```json
{ "credential": "<JWS mulink-credential+jws>" }
```

Ergebnis: `{}`. Regeln: Kapitel 07, Abschnitt 5.

### `credential.status`

```json
{ "status": "<JWS mulink-status+jws>", "reason": "Falsche Angaben im Antrag" }
```

`reason` ist freiwillig und hat höchstens 1000 Zeichen. Er ist für den Inhaber bestimmt.

Ergebnis: `{"known": true}`. `false`, wenn der Empfänger diesen Nachweis nicht hat. Regeln: Kapitel 07, Abschnitt 6.

### Eigene Nachrichtentypen

Eigene Typen tragen einen Namensraum, etwa `fischerei.example:quota.ask`. Die Form ist `^([a-z0-9-]+(\.[a-z0-9-]+)+:)?[a-z][a-z0-9_.-]*$`. Der Empfänger nennt dazu eine Fähigkeit mit demselben Namensraum. In den meisten Fällen ist eine eigene Vorgangsart oder ein eigenes Ereignisthema der einfachere Weg.
