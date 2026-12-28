# 06 Post und Ereignisse

Abschnitte 1 und 2 gelten für Staaten mit der Fähigkeit `mail`, Abschnitte 3 bis 8 für Staaten mit der Fähigkeit `events`. Beide sind unabhängig voneinander. Abschnitt 7 betrifft nur Staaten, die eine Börse führen oder Kurse lesen wollen. Abschnitt 9 ist freiwillig.

## 1. Post

Post ist ein Brief von einem Teilnehmer an einen oder mehrere andere. Sie ist kein Vorgang: Sie hat keinen Zustand und verlangt keine Antwort.

Post steckt in der Nachricht `mail.send` ([Schema](schemas/message.schema.json)):

```json
{
  "mail": {
    "id": "f7a02c2b-7948-8de1-aa57-c9b332006003",
    "thread": "769e0e8c-e81d-8632-a6af-ea23dba97216",
    "from": {
      "id": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq.cmjadfgsetdd7qvp",
      "name": "Einwanderungsamt",
      "address": "einwanderungsamt@sorben.example",
      "kind": "institution",
      "actor": { "id": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq.epyjwl6swbhnwakn", "name": "Milan Horn", "address": "milan.horn@sorben.example", "office": "Visabeamter" }
    },
    "to": [{ "id": "mn_kkvaddcmckutgw5wcq6x64vd563dljq7.y4nlzzsujbii5d4t", "name": "Clara Degen", "address": "clara.degen@navaria.example", "kind": "person" }],
    "subject": "Re: Programm des Besuchs",
    "text": "Das Amt hat das Programm erhalten.",
    "official": true,
    "sentAt": "2027-01-16T16:50:00Z",
    "replyTo": "769e0e8c-e81d-8632-a6af-ea23dba97216"
  },
  "recipients": ["mn_kkvaddcmckutgw5wcq6x64vd563dljq7.y4nlzzsujbii5d4t"]
}
```

| Feld in `mail` | Regel |
| --- | --- |
| `id` | Pflicht. UUID dieser Post, bei allen Empfängerstaaten gleich |
| `thread` | SOLL vorhanden sein. UUID der Unterhaltung. Bei einer neuen Unterhaltung gleich `id`, bei einer Antwort der Wert aus der beantworteten Post. Fehlt sie oder ist sie ungültig, gilt `id`. |
| `from` | Pflicht. Absender in Kurzform. `actor` nennt, wer für eine Behörde oder ein Unternehmen geschrieben hat (Kapitel 07, Abschnitt 3). |
| `to` | Pflicht. Alle Empfänger in Kurzform, auch die in anderen Staaten. 1 bis 50. |
| `subject` | Pflicht. 1 bis 200 Zeichen |
| `text` | Pflicht. 1 bis 100000 Zeichen, siehe Abschnitt 2 |
| `official` | SOLL vorhanden sein. `true` bei amtlicher Post. Fehlt der Wert, gilt `false`. |
| `sentAt` | Pflicht. Zeitpunkt des Absendens |
| `replyTo` | Freiwillig. `id` der beantworteten Post |
| `attachments` | Freiwillig. Höchstens 20 Dateien in der Form aus Kapitel 05, Abschnitt 2.5. `content` ist hier immer Pflicht. |

**`recipients`** nennt die Kennungen der Empfänger, die beim empfangenden Staat zu Hause sind. Hat eine Post Empfänger in drei Staaten, schickt der Absender drei Nachrichten. `mail` ist in allen gleich, `recipients` ist verschieden.

Verdeckte Empfänger gibt es nicht. Wer jemanden heimlich mitlesen lassen will, schickt eine zweite Post.

**Amtlich** ist Post von einem Teilnehmer, der weder `person` noch `player` ist. Der Absenderstaat setzt `official` und hat vorher geprüft, dass der Schreibende dieses Amt hat. Eine Oberfläche SOLL amtliche Post kennzeichnen und dabei `from` und `actor` zeigen.

**Was der Empfänger prüft,** in dieser Reihenfolge:

1. Der Aufbau stimmt, und `actor` nennt niemanden aus einem anderen Staat (Kapitel 07, Abschnitt 3). Sonst `invalid_data`.
2. `from.id` gehört zum Staat, der die Nachricht unterschrieben hat. Sonst `not_allowed`.
3. Die Anhänge sind gültig. Sonst `invalid_data`.
4. Mindestens eine Kennung aus `recipients` gibt es hier, und der Teilnehmer ist aktiv. Sonst `unknown_recipient`.
5. Post desselben Absenderstaats mit derselben `id` gilt als schon zugestellt. Kennungen vergibt jeder Staat selbst. Trägt Post eines anderen Staats dieselbe `id`, ist es andere Post und wird normal zugestellt. Kommt dieselbe Post noch einmal mit anderen `recipients`, stellt er sie denen zu, die sie noch nicht haben, und nennt alle bekannten in `delivered`.

Beim Absender zeigt er als Host immer die Adresse aus dem geprüften Profil des unterzeichnenden Staates (Kapitel 01, Abschnitt 4.2). Sonst ginge eine Antwort an jemand anderen, als die Unterschrift belegt.

Dann legt er die Post allen bekannten Empfängern in den Posteingang und antwortet:

```json
{ "delivered": ["mn_izsp….epyjwl6swbhnwakn"], "unknown": ["mn_izsp….6zfvz2fbpsqilaig"] }
```

`delivered` heißt: Die Post liegt beim Heimatstaat des Empfängers. Ob jemand sie gelesen hat, erfährt der Absender nicht. Eine Oberfläche SOLL dem Absender zeigen, an wen sie nicht zugestellt werden konnte.

Die unterschriebene Nachricht zusammen mit der Quittung ist ein Beleg für Inhalt und Zustellung (Kapitel 09).

Soll ein Schriftstück förmlich zugestellt und bestätigt werden, ist die Vorgangsart `document.delivery` besser geeignet als Post.

[`examples/post.json`](examples/post.json) zeigt eine Post mit Anhang und unbekanntem Empfänger sowie die amtliche Antwort.

## 2. Textformat

`text` bei Post, `body` bei Ereignissen und Felder vom Typ `longtext` dürfen einfache Auszeichnungen enthalten. Eine Umsetzung KANN sie darstellen oder den Text unverändert zeigen. Er bleibt in beiden Fällen lesbar.

| Zeichen | Darstellung |
| --- | --- |
| Leerzeile | Neuer Absatz |
| `# `, `## `, `### ` am Zeilenanfang | Überschrift |
| `- ` am Zeilenanfang | Punkt einer Liste |
| `**Wort**` | Fett |
| `*Wort*` | Kursiv |
| `https://…` | Verweis |

Der Zeilenumbruch ist U+000A. Mehr gibt es nicht, insbesondere kein HTML und keine Bilder.

Texte kommen von fremden Servern. Eine Umsetzung MUSS alle Zeichen mit besonderer Bedeutung für ihr Ausgabeformat maskieren, bevor sie Auszeichnungen umsetzt. Text, der wie HTML aussieht, erscheint als Text. Alle anderen Felder, etwa Namen und Titel, sind reiner Text ohne Auszeichnungen.

Eine Oberfläche SOLL Verweise mit `rel="nofollow noopener"` ausgeben und das Ziel sichtbar lassen.

## 3. Ereignisse

Ein Ereignis ist eine Mitteilung an viele: eine Nachricht, eine Bekanntmachung, eine Anerkennung. Es ist ein JWS vom Typ `mulink-event+jws` ([Schema](schemas/event.schema.json)):

```json
{
  "mulink": "1.0",
  "id": "0ed8d8c6-e6c8-8081-aeff-6a0388c1c78c",
  "topic": "news.article",
  "origin": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq",
  "source": { "id": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq.state", "name": "Sorben", "address": "staat@sorben.example", "kind": "state" },
  "time": "2027-01-16T17:50:00Z",
  "title": "Besuch aus Navaria",
  "summary": "Clara Degen kommt im Februar.",
  "body": "Das Königreich bereitet einen **Staatsbesuch** vor.",
  "visibility": "public",
  "data": {}
}
```

| Feld | Regel |
| --- | --- |
| `id` | Pflicht. UUID |
| `topic` | Pflicht. Thema, siehe unten |
| `origin` | Pflicht. Staat, der unterschreibt |
| `source` | Pflicht. Teilnehmer, der spricht. Er MUSS zu `origin` gehören. `actor` nennt freiwillig, wer für ihn gehandelt hat. Er MUSS aus demselben Staat sein. |
| `time` | Pflicht. Zeitpunkt der Veröffentlichung |
| `title` | Pflicht. 1 bis 200 Zeichen |
| `summary` | Freiwillig. Höchstens 2000 Zeichen |
| `body` | Freiwillig. Ausführlicher Text, siehe Abschnitt 2. Höchstens 200000 Zeichen |
| `visibility` | Pflicht. `public`, `partners` oder `selected` |
| `data` | Pflicht. Angaben für Programme, je nach Thema. Ohne Angaben `{}`. |
| `replaces` | Freiwillig. `id` eines früheren Ereignisses, siehe Abschnitt 5 |
| `expires` | Freiwillig. Datum oder Zeitpunkt, ab dem das Ereignis nicht mehr aktuell ist. Es bleibt gültig und auffindbar. |

**Größe.** Ein Ereignis hat als JWS höchstens 1048576 Byte. Ein größeres lehnt der Empfänger mit `too_large` ab.

**Thema.** Ein Thema hat mindestens zwei Teile, getrennt durch Punkte, höchstens 100 Zeichen: `^[a-z][a-z0-9-]*(\.[a-z0-9-]+)+$`. Eigene Themen tragen einen Namensraum davor, etwa `fischerei.example:quota.changed`.

Themen des Standards:

| Thema | Bedeutung | `data` |
| --- | --- | --- |
| `news.article` | Nachricht, Zeitungsartikel | frei. Freiwillig sind `link`, die Adresse des Originals mit `https://`, und `publishedAt`, der Zeitpunkt, zu dem es dort erschien. |
| `news.announcement` | Amtliche Bekanntmachung | frei |
| `news.event` | Termin, Veranstaltung | frei. SOLL `startsAt` als Zeitpunkt nennen, wenn er feststeht. Freiwillig sind `endsAt` als Zeitpunkt und `place` als Text. |
| `diplomacy.recognition` | Anerkennung eines Staates | siehe Abschnitt 6 |
| `diplomacy.treaty` | Mitteilung über einen Vertrag | SOLL `case` mit der Kennung des Vorgangs nennen. |
| `state.office` | Amtswechsel | frei |
| `exchange.prices` | Kursliste einer Börse | siehe Abschnitt 7 |
| `exchange.listing` | Zulassung, Emission, Dividende, Ende des Handels | siehe Abschnitt 7 |

Weitere Themen der Wirtschaft beschreibt [Kapitel 08](08-wirtschaft.md).

**Wer spricht.** Leser halten sich an `source`. Deshalb gilt:

1. `news.announcement`, `diplomacy.treaty`, `state.office`, `economy.statistics` und `trade.sanction` sind amtlich. `source` MUSS hier der Staat oder eine Behörde sein, `kind` also `state` oder `institution`. Eine Figur, eine Firma oder ein Verein schreibt eine `news.article`.
2. `data` weist nie einen anderen als den Herausgeber aus. Nennt `data` den Herausgeber noch einmal, etwa als `seller` oder `exchange`, MUSS die Kennung die von `source` sein. Ein Empfänger wertet `data` sonst nicht aus.

Ein Empfänger zeigt unbekannte Themen mit Titel und Zusammenfassung an. `data` ist nie nötig, um ein Ereignis zu verstehen.

**Sichtbarkeit:**

| Wert | Wer es bekommt |
| --- | --- |
| `public` | Alle Abonnenten. Außerdem jeder über den Endpunkt `events` (Abschnitt 4). |
| `partners` | Verbundene Staaten mit Abo. Sie DÜRFEN es NICHT öffentlich zeigen oder weitergeben. |
| `selected` | Nur die Staaten, die der Herausgeber auswählt, auch ohne Abo. Sie DÜRFEN es NICHT weitergeben. |

Mitteilungen, die einen Staat nicht verlassen sollen, sind kein Teil des Protokolls.

**`event.publish` prüfen,** in dieser Reihenfolge:

1. Das Ereignis ist nicht zu groß, sonst `too_large`. Es ist vollständig, `origin` ist der Unterzeichner und der Absender der Nachricht, `source` gehört zu `origin`. Nennt `source` eine Art (`kind`), darf sie das Thema herausgeben. Sonst `invalid_data`. Ausgenommen ist ein Rückzug mit `replaces`, wenn der Empfänger das frühere Ereignis mit demselben Thema vom selben `source` schon hat.
2. Der Schlüssel war zum Zeitpunkt `time` gültig. Sonst `unknown_key` oder `invalid_signature`.
3. Das Thema ist abonniert. Ausnahmen: `visibility` ist `selected`, oder es ist eine Anerkennung nach Abschnitt 6, Regel 1, die den eigenen Staat betrifft. Sonst `rejected_by_policy`.
4. Der eigene Staat verwendet das Thema. Hat er den Bereich oder das Modul dazu abgeschaltet, etwa Anerkennungen oder die Wirtschaft, ist es `unsupported`, auch bei `selected`. Passt ein eigenes weites Abo wie `*`, nimmt er die Nachricht an und übergeht das Ereignis.
5. Unter `id` liegt nicht schon ein anderes Ereignis desselben Herausgebers. Sonst `conflict`. Dasselbe Ereignis noch einmal ist in Ordnung. Eindeutig ist ein Ereignis nur durch `origin` und `id` zusammen.

Ob `data` zum Thema passt, ist kein Grund zur Ablehnung. Hat `data` bei einem Thema des Standards nicht die beschriebene Form, zeigt der Empfänger nur Titel und Zusammenfassung. Wer `data` auswertet, MUSS deshalb jeden Typ selbst prüfen, auch noch beim späteren Anzeigen.

Ereignisse werden nicht weitergereicht. Jeder Staat bekommt sie nur vom Herausgeber.

## 4. Abos und Nachladen

Ein Staat bekommt nur, was er abonniert hat. Ein Abo ist ein Muster:

| Muster | Passt auf |
| --- | --- |
| `*` | jedes Thema |
| `news.*` | jedes Thema, das mit `news.` beginnt |
| `news.article` | genau dieses Thema |

Form: `^(\*|[a-z0-9:._-]{1,95}(\.\*)?)$`

**Abonnieren.** Der Interessent schickt `event.subscribe` mit 1 bis 50 Mustern. Der Herausgeber merkt sie sich und nennt im Ergebnis unter `denied` alle Muster, die er diesem Staat nicht erlaubt. Ein Muster aus `denied` gilt auf beiden Seiten nicht als abonniert. Ein Abo gilt, bis es jemand beendet. Noch einmal abonnieren schadet nicht.

**Ein Abo sperren.** Der Herausgeber KANN ein Abo von sich aus beenden. Das Muster steht dann bei jedem neuen Versuch unter `denied`, bis er es wieder erlaubt. Gesperrt ist auch jedes Muster, das sich mit dem beendeten überschneidet. Nach dem Ende von `news.article` sind das `news.article`, `news.*` und `*`, nach dem Ende von `news.*` auch `news.article`. Sonst käme der Partner mit einem weiteren oder engeren Muster an dieselben Ereignisse.

**Beenden.** Der Interessent schickt `event.unsubscribe`. Muster, die es nicht gibt, werden übergangen. Endet die Verbindung, verschickt der Herausgeber nichts mehr. Nach einer neuen Verbindung SOLL der Interessent seine Abos noch einmal schicken.

Nach einer neuen Verbindung SOLL ein Staat `news.*`, `diplomacy.*` und `state.*` abonnieren, wenn der Partner `events` anbietet und der eigene Betreiber nichts anderes eingestellt hat.

**Nachladen.** Ein Herausgeber SOLL den Endpunkt `events` anbieten. Er liefert auf GET frühere eigene Ereignisse mit der Sichtbarkeit `public`, die nicht zurückgezogen sind, das neueste zuerst. Eine Anmeldung ist nicht nötig.

| Parameter | Bedeutung |
| --- | --- |
| `topic` | Muster wie beim Abo. Ohne Angabe `*`. |
| `limit` | 1 bis 100, ohne Angabe 30 |
| `before` | Wert aus `next` der vorigen Seite |

```json
{ "events": ["<JWS mulink-event+jws>"], "next": "4711" }
```

`next` ist eine Zeichenkette ohne feste Form. Sie kann auch auf der letzten Seite stehen. Das Ende ist erreicht, wenn `next` fehlt oder `events` leer ist. Eine Seite KANN weniger Ereignisse enthalten als `limit`, etwa bei langen Texten. Das ist kein Zeichen für das Ende.

Nach einem angenommenen Abo SOLL der Interessent einmal nachladen. Er prüft jedes Ereignis wie in Abschnitt 3, Punkte 1, 2, 4 und 5. Er übernimmt nur Ereignisse, die zum gefragten Thema passen, und höchstens so viele, wie er mit `limit` verlangt hat.

## 5. Zurückziehen und Berichtigen

Ein veröffentlichtes Ereignis ändert sich nie. Der Herausgeber veröffentlicht stattdessen ein neues mit demselben Thema und nennt das frühere unter `replaces`. Damit gilt das frühere als zurückgezogen. Das neue erklärt den Grund oder enthält die berichtigte Fassung.

1. `replaces` wirkt nur, wenn beide Ereignisse denselben `origin` haben. Sonst wird es ignoriert. Trägt das neue ein anderes Thema, wirkt `replaces` trotzdem.
2. Das neue Ereignis SOLL dieselbe Sichtbarkeit haben und an dieselben Staaten gehen.
3. Die Reihenfolge der Ankunft ist egal. Ein Empfänger MUSS auch ein Ereignis als zurückgezogen behandeln, das erst nach seinem Ersatz ankommt.
4. Ein Empfänger DARF ein zurückgezogenes Ereignis nicht mehr als aktuell zeigen. Er KANN es als zurückgezogen im Archiv behalten.

[`examples/ereignis.json`](examples/ereignis.json) zeigt Abo, Veröffentlichung, Anerkennung, Rückzug, zwei Meldungen einer Börse und Nachladen.

## 6. Anerkennung

Mit `diplomacy.recognition` erklärt ein Staat öffentlich, wie er zu einem anderen steht. Die Erklärung ist einseitig. Sie braucht keine Zustimmung.

```json
{
  "topic": "diplomacy.recognition",
  "title": "Sorben erkennt Navaria an",
  "summary": "Grundlage ist der Besuch vom Februar.",
  "visibility": "public",
  "data": { "state": "mn_kkvaddcmckutgw5wcq6x64vd563dljq7", "status": "recognized" }
}
```

| `status` | Bedeutung |
| --- | --- |
| `recognized` | Anerkannt |
| `suspended` | Anerkennung ausgesetzt |
| `none` | Nicht anerkannt, oder eine Anerkennung ist zurückgenommen |

`data.state` ist die Kennung des betroffenen Staates. Eine Begründung steht in `summary`. `data.note` ist freiwillig für eine kurze Anmerkung, höchstens 2000 Zeichen.

1. `source` MUSS der Staat selbst sein, also der Teilnehmer `state`. Eine Erklärung mit einem anderen `source` ist nur eine Nachricht und ändert den Stand nicht.
2. Der Herausgeber MUSS die Erklärung auch dem betroffenen Staat schicken, wenn dieser verbunden ist und `events` anbietet. Ein Abo ist dafür nicht nötig.
3. Maßgeblich ist die Erklärung mit dem spätesten `time`. Kommt eine ältere später an, ändert sie nichts.
4. Eine Änderung ist eine neue Erklärung mit neuem `status`. `replaces` ändert den Stand der Anerkennung nicht.
5. Ohne Erklärung gilt `none`.

**Anerkennung und Verbindung sind getrennt.** Auch Staaten, die sich nicht anerkennen, können verbunden sein, Vorgänge bearbeiten und Post austauschen. Eine Verbindung bedeutet umgekehrt keine Anerkennung. Eine Umsetzung DARF aus dem einen nicht das andere ableiten.

Förmliche diplomatische Beziehungen, denen beide Seiten zustimmen, sind ein Vorgang der Art `diplomacy.relations`.

## 7. Meldungen einer Börse

Eine Börse gibt Kurse und Neuigkeiten als Ereignisse bekannt. Aufträge laufen dagegen als Vorgang der Art `securities.order` (Kapitel 12, Abschnitt 2).

Für beide Themen gilt:

1. `source` ist der Teilnehmer, der die Börse führt. An ihn richten sich auch Aufträge.
2. `visibility` SOLL `partners` sein. Über den Endpunkt `events` sind die Meldungen dann nicht zu bekommen. Wer neu abonniert, wartet auf die nächste.
3. Wer Kurse lesen will, abonniert `exchange.*` oder einzelne Themen. Die Fähigkeit `events` des Partners genügt dafür. Nennt er zusätzlich die Fähigkeit `exchange`, hat er das Fachmodul Börse eingeschaltet. Das ist nur ein Hinweis. Ob es dort schon eine Börse gibt, zeigt erst eine Meldung.
4. Ein Rückzug (Abschnitt 5) trägt dasselbe Thema. `data` darf dann leer sein.

### 7.1 Kursliste: `exchange.prices`

Eine Börse SOLL nach jedem Handelstag eine Liste veröffentlichen, höchstens eine am Tag.

```json
{
  "day": "2027-01-16",
  "exchange": { "id": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq.jhppjsm4hbd3ogq2", "name": "Börse Neustadt", "address": "boerse@sorben.example", "kind": "institution" },
  "currency": { "code": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
  "securities": [
    {
      "id": "f118da37-b8f6-881f-af8c-78998dabdf81",
      "symbol": "BRAU",
      "name": "Brauerei Neustadt",
      "kind": "share",
      "issuer": { "id": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq.6gc2226apinftkr7", "name": "Brauerei Neustadt", "address": "brauerei@sorben.example", "kind": "company" },
      "status": "listed",
      "price": { "amount": "9.00", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
      "priceDay": "2027-01-16",
      "change": "-10",
      "volume": 12,
      "issuePrice": { "amount": "9.50", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" }
    }
  ]
}
```

| Feld | Regel |
| --- | --- |
| `day` | Pflicht. Der beendete Handelstag. Tage richten sich nach der Zeitzone der Börse. |
| `exchange` | Pflicht. Die Börse in Kurzform, gleich wie `source`. Weicht die Kennung ab, gilt `source`. |
| `currency` | SOLL vorhanden sein. Handelswährung: Kürzel und Staat, der sie herausgibt. Aufträge in anderer Währung lehnt die Börse ab. |
| `securities` | Pflicht. Alle Wertpapiere, die dort zugelassen sind |

Jedes Wertpapier hat diese Felder. Fehlt ein Wert, fehlt das Feld.

| Feld | Regel |
| --- | --- |
| `id` | Pflicht. Kennung bei dieser Börse, höchstens 100 Zeichen. Sie bleibt gleich, auch wenn sich Name oder Kürzel ändern. |
| `symbol` | Pflicht. Kürzel, höchstens 40 Zeichen. Es steht im Auftrag und ist nur an dieser Börse eindeutig. |
| `name` | Pflicht. Bezeichnung |
| `kind` | Pflicht. `share` (Aktie) oder `bond` (Anleihe) |
| `status` | Pflicht. `listed` (wird gehandelt) oder `suspended` (Handel ausgesetzt) |
| `issuer` | SOLL vorhanden sein. Herausgeber in Kurzform |
| `price` | Letzter Kurs je Stück, als Geldbetrag (Kapitel 05, Abschnitt 2.5) |
| `priceDay` | Handelstag, von dem `price` stammt |
| `change` | Veränderung in Prozent gegenüber dem Schlusskurs des vorigen Tages mit Handel. Dezimalzahl als Zeichenkette, `"-1.25"` heißt 1,25 Prozent weniger. |
| `volume` | Gehandelte Stücke am `priceDay`, ganze Zahl |
| `issuePrice` | Nur während einer laufenden Emission: Preis je Stück beim Zeichnen |

So liest ein Empfänger die Liste:

- Maßgeblich ist je Börse die Liste mit dem spätesten `time`. Sie ersetzt alle früheren.
- Was in der neuesten Liste fehlt, wird dort nicht mehr gehandelt. Hat eine Börse gar kein Wertpapier mehr, veröffentlicht sie keine Liste. Das Ende zeigt dann `exchange.listing`.
- Eine jüngere Neuigkeit (Abschnitt 7.2) ergänzt die Liste: Nach `admitted` und `issue` DARF er das Wertpapier sofort anbieten, nach `ended` nicht mehr. So muss niemand bis zur nächsten Liste warten.
- Fehlt `price`, gibt es noch keinen Kurs. Ist `price` ohne `priceDay` da, wurde noch nicht gehandelt. `price` ist dann der Preis der Emission.
- `priceDay` kann älter als `day` sein. Dann gab es seitdem keinen Handel. Er kann auch einen Tag jünger sein, wenn vor der Veröffentlichung schon wieder gehandelt wurde.
- Unbekannte Werte in `kind` und `status` zeigt er an, wie sie sind. Aufträge bietet er nur bei `listed` an.
- Zeilen, die er nicht lesen kann, überspringt er. Er MUSS mindestens 500 Wertpapiere je Liste lesen und KANN weitere übergehen.

Kurse sind eine Auskunft und kein Angebot. Zu welchem Preis ein Auftrag ausgeführt wird, entscheidet das Orderbuch.

### 7.2 Neuigkeiten: `exchange.listing`

Jede Neuigkeit betrifft ein Wertpapier. `event` sagt, was geschehen ist:

```json
{
  "event": "issue",
  "issue": "a919e4f1-6e8b-8ccf-a0a6-009398d29f67",
  "price": { "amount": "9.50", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
  "quantity": 500,
  "closesAt": "2027-01-31T12:00:00Z",
  "security": "f118da37-b8f6-881f-af8c-78998dabdf81",
  "symbol": "BRAU",
  "name": "Brauerei Neustadt",
  "kind": "share",
  "currency": { "code": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" }
}
```

`event`, `security`, `symbol`, `name` und `kind` sind immer Pflicht. `security` ist die `id` aus der Kursliste. `currency` SOLL wie dort die Handelswährung nennen. Dazu kommen je nach `event`:

| `event` | Bedeutung | Weitere Felder |
| --- | --- | --- |
| `admitted` | Zum Handel zugelassen | keine |
| `issue` | Neue Stücke können gezeichnet werden. | `issue` Kennung der Emission, `price` Preis je Stück, `quantity` angebotene Stücke, `closesAt` Ende der Zeichnungsfrist. Alle Pflicht. |
| `allotted` | Emission abgeschlossen | `issue` und `allotted` (zugeteilte Stücke), beide Pflicht. `demand` (gezeichnete Stücke) ist freiwillig. |
| `dividend` | Dividende angekündigt | `perUnit` Geldbetrag je Stück und `payAt` Zeitpunkt der Zahlung, beide Pflicht. |
| `failed` | Emission abgesagt oder nicht zustande gekommen. Alle Zeichnungen sind aufgehoben. | `issue`, Pflicht. Der Grund steht in `summary`. |
| `ended` | Handel beendet | keine. Der Grund steht in `summary`. |

Ein `event`, das der Empfänger nicht kennt, zeigt er mit Titel und Zusammenfassung an.

[`examples/ereignis.json`](examples/ereignis.json) enthält eine Emission und eine Kursliste. Das [Schema](schemas/event.schema.json) prüft beide Formen.

## 8. Verhalten bei Last

Ein Herausgeber mit vielen Partnern verschickt ein Ereignis als einzelne Nachricht an jeden. Er SOLL sie im Hintergrund zustellen und Partner, die nicht antworten, nicht auf andere warten lassen.

Ein Empfänger bestimmt nicht, wie viele Ereignisse kommen und wie lang sie sind. Er SOLL Listen seitenweise lesen und darin nur Titel und Zusammenfassung laden.

Ereignisse sind Mitteilungen und keine Daten, auf die jemand angewiesen ist. Ein Staat DARF alte fremde Ereignisse löschen. Eigene Anerkennungen und die der Partner SOLL er behalten.

## 9. Feeds

Feeds sind freiwillig. Sie verbinden Staaten mit allem, was kein µLink spricht: Leseprogramme, Webseiten, Chatbots. Zwischen Staaten bleiben Abos der richtige Weg, denn ein Feed trägt keine Unterschrift.

**Anbieten.** Ein Staat KANN seine öffentlichen Ereignisse als RSS 2.0 oder Atom 1.0 veröffentlichen. Dann gilt:

1. Hinein gehört nur, was `visibility: public` hat und nicht zurückgezogen ist.
2. Die Kennung eines Eintrags (`guid`, `id`) bleibt für immer gleich. Sie MUSS aus `origin` und `id` zusammen folgen, denn Kennungen vergibt jeder Staat selbst. Sonst könnte ein Staat den Beitrag eines anderen verdrängen.
3. Themen mit laufenden Zahlen wie `exchange.prices` SOLLEN nur auf Nachfrage erscheinen.
4. Texte werden maskiert, bevor Auszeichnungen aus Abschnitt 2 zu HTML werden.
5. Die Seiten des Staates SOLLEN den Feed mit `<link rel="alternate">` nennen.

**Einlesen.** Ein Staat KANN fremde Feeds lesen und ihre Beiträge als `news.article` eines eigenen Teilnehmers veröffentlichen, etwa der Zeitung, der die Webseite gehört. Dann gilt:

1. Das Ereignis nennt das Original in `data.link`. Der Text SOLL die Adresse ebenfalls enthalten, damit sie auch ohne Auswertung von `data` lesbar ist.
2. `source.actor` trägt `automated: true`.
3. Jeder Beitrag erscheint nur einmal, auch nach einer Änderung oder einem zweiten Abruf. Beiträge, deren Original auf den eigenen Staat zeigt, fallen weg. Sonst schicken sich zwei Staaten dieselbe Nachricht im Kreis.
4. Für fremdes XML gelten die Regeln aus Kapitel 11, Abschnitt 3.
