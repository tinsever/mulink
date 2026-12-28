# 09 Belege

Ein Beleg ist eine Datei, mit der jeder einen Vorgang oder eine Zustellung nachprüfen kann. Kein beteiligter Server muss dafür erreichbar sein. Belege helfen bei Streit, nach einer Stilllegung und für Archive.

Dieses Kapitel ist freiwillig. Wer Vorgänge anbietet, SOLL Belege ausgeben und prüfen können.

## 1. Was ein Beleg beweist

Ein gültiger Beleg über einen Vorgang zeigt:

- Jeder Schritt wurde vom genannten Staat unterschrieben.
- Der protokollführende Staat hat genau diese Reihenfolge und diese Zustände unterschrieben.
- Die Zustände folgen aus der Vorgangsart.

Ein gültiger Beleg über eine Zustellung zeigt:

- Der Absenderstaat hat genau diesen Inhalt unterschrieben.
- Der Empfängerstaat hat den Empfang unterschrieben.

Er zeigt nicht:

- **Welcher Mensch gehandelt hat.** Der Staat bestätigt nur, welche Figur es war.
- **Dass der Vorgang seitdem unverändert ist.** Es könnte neuere Einträge geben. Ein Beleg mit den ersten 5 von 9 Einträgen ist gültig. Er beweist den Stand nach Eintrag 5. `exportedAt` ist eine Angabe ohne Unterschrift.
- **Den genauen Zeitpunkt.** Zeitangaben stammen von den Unterzeichnern. Haben mehrere Staaten unterschrieben, stützen sich ihre Angaben gegenseitig.
- **Wie der Staat heißt.** Ein Beleg weist Kennungen nach. Name und Kennung verbindet ein geprüftes Profil oder die eigene Kenntnis des Prüfers.

## 2. Aufbau

Eine Beweisdatei ist ein JSON-Objekt ([Schema](schemas/evidence.schema.json)):

```json
{
  "mulink": "1.0",
  "kind": "evidence",
  "case": "9516014f-6aa8-870b-aa96-6a36d922e127",
  "type": "visa.application",
  "title": "Visum: Staatsbesuch",
  "exportedAt": "2027-01-16T14:00:00Z",
  "exportedBy": "mn_kkvaddcmckutgw5wcq6x64vd563dljq7",
  "entries": ["<JWS mulink-entry+jws>"],
  "keyLogs": {
    "mn_izspmjwf7on7r6ngphovvs6fzua3epbq": ["<JWS mulink-keys+jws>"],
    "mn_kkvaddcmckutgw5wcq6x64vd563dljq7": ["<JWS mulink-keys+jws>"]
  },
  "receipts": [{ "message": "<JWS mulink-message+jws>", "receipt": "<JWS mulink-receipt+jws>" }],
  "definition": { "type": "visa.application", "version": 1 }
}
```

| Feld | Regel |
| --- | --- |
| `mulink`, `kind` | Pflicht. `kind` ist `evidence`. |
| `case`, `type` | Bei Belegen über einen Vorgang Pflicht, sonst fehlen sie |
| `title` | Pflicht. Für Menschen |
| `exportedAt` | Pflicht. Zeitpunkt der Ausgabe |
| `exportedBy` | Freiwillig. Staat, der die Datei erzeugt hat |
| `entries` | Pflicht. Einträge ab Nummer 1 in der richtigen Reihenfolge, ohne Lücke. Leer bei Belegen über eine Zustellung |
| `keyLogs` | Pflicht. Schlüsselakte jedes Staates, der etwas in der Datei unterschrieben hat |
| `receipts` | Pflicht, auch leer. Nachrichten mit ihren Quittungen |
| `definition` | Ganze Beschreibung der Vorgangsart. SOLL bei Vorgangsarten des Standards dabei sein. Bei Namensraum steht sie schon im ersten Schritt. |

Die Datei selbst ist nicht unterschrieben. Alles Wichtige darin ist es.

**Reihenfolge der Felder.** Sie ist frei. `keyLogs` KANN auch nach `entries` und `receipts` stehen, denn welche Akten nötig sind, weiß der Schreibende erst am Ende. Ein Prüfer DARF sich NICHT darauf verlassen, dass die Akten zuerst kommen.

**Lange Vorgänge.** Ein Beleg hat keine Höchstgröße. Die Grenze für Objekte und Listen aus Kapitel 01, Abschnitt 6, gilt für jedes JWS darin, nicht für die ganze Datei. Wer Belege ausgibt, DARF einen Vorgang NICHT wegen seiner Länge ablehnen. Sonst könnte ein Beteiligter mit vielen langen Anmerkungen verhindern, dass jemand den Vorgang nachweist. Eine Umsetzung SOLL die Datei deshalb Eintrag für Eintrag schreiben und lesen, statt sie ganz in den Arbeitsspeicher zu laden.

Der Dateiname SOLL auf `.json` enden. Die Datei enthält alle Anhänge und persönlichen Angaben des Vorgangs. Eine Oberfläche SOLL vor der Weitergabe darauf hinweisen.

**Welcher Stand der Schlüsselakte?** Ein Staat könnte später einen Schlüssel widerrufen und dabei das Ende weit zurückdatieren, um alte Unterschriften loszuwerden. Wer einen Beleg ausgibt, SOLL deshalb den neuesten Stand der Akte nehmen, zu dem alle Unterschriften in der Datei passen. Meist ist das der heutige.

## 3. Prüfung

Die Prüfung braucht keine Verbindung. Sammle Probleme, statt beim ersten abzubrechen. Nach etwa 100 darfst du aufhören. Unterscheide zwischen **Problemen**, die den Beleg entkräften, und **Hinweisen**, die ein Mensch lesen soll.

**Schritt 1: Form.** `kind` ist `evidence`, `mulink` ist vereinbar, `entries` ist eine Liste, `keyLogs` ein Objekt.

**Schritt 2: Schlüsselakten.** Für jeden Staat in `keyLogs`:

1. Prüfe die Akte nach Kapitel 02, Abschnitt 4. Daraus folgt, dass sie zur Kennung gehört.
2. Kennst du den Staat schon, vergleichst du beide Akten. Eine der beiden MUSS die andere fortsetzen. Sonst ist es ein Problem.
3. Kennst du ihn nicht, gibst du einen Hinweis: Die Kennung ist geprüft, der Name nicht.

**Schritt 3: Jede Unterschrift.** Für jeden Eintrag, jeden Schritt, jede Nachricht und jede Quittung:

1. Der Typ des JWS ist richtig.
2. Der Staat, der im Inhalt steht, ist der Unterzeichner. Das ist `host` beim Eintrag, `author` beim Schritt, `from` bei Nachricht und Quittung.
3. Die Unterschrift passt zu einem Schlüssel der Akte aus der Datei. Der Schlüssel war zum Zeitpunkt `time` gültig (Kapitel 02, Abschnitt 5, aufgehobenes Objekt). Ist der Schlüssel eines Schritts nach der Akte aus der Datei oder nach deiner eigenen widerrufen, entstand der Eintrag außerdem spätestens 600 Sekunden nach dem Widerruf.
4. Ist der Schlüssel nach der Akte aus der Datei oder nach deiner eigenen widerrufen, gibst du einen Hinweis: Allein mit ihm ist nichts bewiesen.

**Schritt 4: Kette.** Für jeden Eintrag der Reihe nach:

1. `seq` ist 1, 2, 3 und so weiter ohne Lücke.
2. `prev` ist die Prüfsumme des vorigen Eintrags, beim ersten `null`.
3. `case` ist in Datei, Eintrag und Schritt gleich. `type` und `version` sind in Eintrag und Schritt gleich.
4. Der erste Schritt ist `open`. Sein Protokollführer nach Kapitel 05, Abschnitt 4, ist `host`. Alle weiteren Einträge haben denselben `host`.

**Schritt 5: Nachrechnen.** Werte alle Schritte nach Kapitel 05, Abschnitt 5, aus. In jedem Eintrag MUSS `status` das Ergebnis sein. Diese Fassung der Vorgangsart gilt:

- Bei Vorgangsarten des Standards die eigene Fassung. Weicht `definition` in der Datei davon ab, zählt trotzdem die eigene.
- Ist sie nicht bekannt, etwa weil sie neuer ist, die aus `definition`. Gib dann einen Hinweis.
- Bei Vorgangsarten mit Namensraum die aus dem ersten Schritt. Sie ist unterschrieben.

**Schritt 6: Quittungen.** Für jedes Paar:

1. `digest` der Quittung ist die Prüfsumme der Nachricht, `message` ist ihre `id`.
2. `from` der Quittung ist `to` der Nachricht und umgekehrt.
3. Nur eine Quittung mit `accepted` belegt die Zustellung. Eine mit `rejected` belegt, dass der Empfänger abgelehnt hat.

**Ergebnis.** Der Beleg ist gültig, wenn es kein Problem gibt und er mindestens einen Eintrag oder eine Quittung mit `accepted` enthält.

Zeige dann den Inhalt der Einträge und Nachrichten aus den geprüften JWS an, nicht Angaben aus der Hülle. `title` und `type` der Datei sind unbestätigt.

## 4. Zwei Belege widersprechen sich

Legen zwei Seiten gültige Belege zum selben Vorgang vor, vergleichst du die Einträge Nummer für Nummer.

- Ist der eine ein Anfang des anderen, gilt der längere. Der kürzere ist nur älter.
- Unterscheiden sie sich bei einer Nummer, hat der protokollführende Staat zwei Fassungen unterschrieben. Beide Dateien zusammen beweisen das. Welche gilt, müssen Menschen entscheiden.

## 5. Beispiele

- [`examples/beleg-visum.json`](examples/beleg-visum.json): ganzer Vorgang mit Rückfrage, Erteilung und Widerruf
- [`examples/beleg-post.json`](examples/beleg-post.json): zugestellte Post mit Quittung

Beide sind gültig. Änderst du ein Zeichen in einem JWS, muss deine Prüfung ein Problem melden.
