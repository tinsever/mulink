# 10 Anwendungen

**Dieses Kapitel ist für jede Umsetzung freiwillig.** Es beschreibt eine Schnittstelle innerhalb eines Staates: zwischen seinem Server und seinen eigenen Programmen, etwa einem Spielbot, einer Wirtschaftssimulation oder einer Website. Andere Staaten sehen davon nichts. Eine Gegenstelle kann vollständig mit µLink zusammenarbeiten, ohne dieses Kapitel umzusetzen.

Wer es umsetzt, SOLL die Abschnitte 1 bis 7 vollständig umsetzen. Dann laufen Programme auf jedem Server. Die Abschnitte 8 bis 11 bleiben auch dann freiwillig.

## 1. Zugang

Der Betreiber legt eine Anwendung an und bestimmt:

- **Teilnehmer:** Für wen sie handelt, etwa eine Behörde
- **Befugnisse:** Was sie tun darf, siehe Abschnitt 2
- **Themen:** Welche Meldungen sie lesen darf, siehe Abschnitt 6. Ohne Auswahl bekommt sie keine.
- **Webhook:** Freiwillig eine `https://`-Adresse für Meldungen, siehe Abschnitt 7
- **Nur lesen:** Freiwillig. Der Zugangsschlüssel kann dann nichts verändern. Jedes POST ergibt `not_allowed`, auch wenn die Befugnisse mehr zulassen.
- **Grenze:** Freiwillig eine eigene Zahl von Anfragen je Minute

Themen öffnen Inhalte genauso wie Befugnisse. Wer eine Anwendung einrichtet, ohne den Staat zu verwalten, DARF ihr deshalb nur geben, was er selbst weitergeben darf. `case.<type>` braucht eine Befugnis zu dieser Vorgangsart, `mail.received` die Befugnis `mail.send`. Für Muster wie `case.*`, für `credential.received` und für `*` braucht er alle Befugnisse. Themen aus Kapitel 06 darf jeder weitergeben.

Er bekommt einmalig einen **Zugangsschlüssel** (`mulink_` und mindestens 32 zufällige Zeichen) und ein **Webhook-Geheimnis**, das die Oberfläche auch „Geheimnis für Meldungen“ nennen darf. Der Server MUSS vom Zugangsschlüssel nur eine Prüfsumme speichern.

Die Anwendung schickt ihn bei jeder Anfrage:

```http
GET /mulink/api?path=me HTTP/1.1
Host: sorben.example
Authorization: Bearer mulink_…
```

Die Adresse der Schnittstelle zeigt die Oberfläche dem Betreiber. Sie steht nicht im Staatsprofil. Der Pfad steht im Parameter `path`, damit die Schnittstelle auch ohne besondere Servereinstellungen läuft. Hat die Adresse schon Parameter, folgt `path` mit `&`, etwa `…/index.php?x=api&s=sorben&path=me`.

Anfragen und Antworten sind JSON. Fehler haben die Form aus Kapitel 04, Abschnitt 2: `{"error": {"code", "message", "temporary", "details"}}`. Fehlt der Zugangsschlüssel oder ist er falsch, ist der Status 401 mit `WWW-Authenticate: Bearer`. Scheitert ein eigener Schritt an einer Regel, nennt `code` das Kürzel, das auch ein Partner bekäme, etwa `insufficient_funds` oder `limit_exceeded`.

**Grenze.** Ein Server SOLL ohne eigene Angabe 600 Anfragen je Minute erlauben. Darüber antwortet sie mit Status 429 und `rate_limited`. Der Kopf `Retry-After` und `details.retryAfter` nennen die Wartezeit in Sekunden.

**Unbekannte Felder.** Eine Antwort darf mehr Felder haben, als hier stehen. Überlies, was du nicht kennst.

## 2. Befugnisse

| Befugnis | Erlaubt |
| --- | --- |
| `<type>.<Aktion>` | Diese Aktion einer Vorgangsart, etwa `visa.application.grant`. Nennt die Aktion bei einer eigenen Vorgangsart `scope`, gilt dieser Name. Für fremde Vorgangsarten gilt Kapitel 05, Abschnitt 13. |
| `mail.send` | Post lesen und schreiben |
| `events.publish` | Ereignisse veröffentlichen |
| `credential.issue` | Nachweise ohne Vorgang ausstellen, Personen mit einem eigenen Portal verknüpfen (Abschnitt 11) |
| `diplomacy.recognize` | Anerkennungen erklären |
| `register.read` | Interne Register des Staates lesen |
| `office.manage`, `register.manage`, `service.manage`, `app.manage` | Ämter, Register, Leistungen und Anwendungen verwalten |

Ein Muster `x.*` umfasst alles, was mit `x.` beginnt. `*` umfasst alles. Dieselben Namen gelten für Ämter von Figuren.

Handelt eine Anwendung, steht in `actor` ihr Name und `"automated": true`.

Bietet ein Staat etwas nicht an, etwa Post oder Register, antwortet der Server auf die Pfade dafür mit `unsupported`. Befugnisse dafür haben dann keine Wirkung.

## 3. Lesen

| Aufruf | Antwort |
| --- | --- |
| `GET me` | `{"state": {…}, "app": {"id", "name", "scopes", "topics", "readOnly", "requestsPerMinute"}, "actsFor": [Teilnehmer]}` |
| `GET state` | Eigener Staat mit `profile`, `modules` und `feeds` |
| `GET overview` | Lage: `{"time", "counts": {"waitingCases", "openCases", "unreadMail", "drafts"}, "alerts": […]}` |
| `GET partners` | `{"partners": [{"id", "name", "address", "recognition", "theirRecognition"}]}` |
| `GET partners/<Staatskennung>` | Ein Partner, dazu Vermerke zur Anerkennung und das öffentliche `profile` |
| `GET definitions` | `{"definitions": [Vorgangsart]}` |
| `GET definitions/<type>` | `{"definition", "inputs"}`. `inputs` nennt je Aktion die Felder für `data` als JSON Schema. |
| `GET entities?q=&kind=&state=` | `{"entities": [Teilnehmer]}`, eigene und bekannte fremde |
| `GET entities/<Kennung>` oder `?address=<Adresse>` | Ein Teilnehmer mit `state` und `profile`. Fremde werden bei Bedarf beim Heimatstaat geholt. |
| `GET offices` | `{"offices": […]}`, Behörden mit Ämtern und ihren Inhabern |
| `GET cases` | `{"cases": [Vorgang]}`, siehe unten |
| `GET cases/<UUID>?after=` | Ein Vorgang mit `entries`, bei langen Vorgängen dazu `next`, siehe unten |
| `GET cases/<UUID>/evidence` | Beweisdatei nach Kapitel 09 |
| `GET mail` | `{"mail": […]}`, Post der eigenen Teilnehmer, siehe unten |
| `GET mail/<Nummer>` | Eine Post. Das Lesen allein markiert sie nicht als gelesen. |
| `GET mail/<Nummer>/evidence` | Beweisdatei nach Kapitel 09 |
| `GET events` | `{"events": […]}`, eigene und empfangene, die neuesten zuerst, siehe unten |
| `GET events/<UUID>` | Ein Ereignis. Bei gleicher UUID aus mehreren Staaten wählt `?origin=<Staatskennung>`. |
| `GET drafts` | `{"drafts": […]}`, Entwürfe für Nachrichten |
| `GET registers` | `{"registers": [{"id", "title", "description", "public", "items"}]}` |
| `GET registers/<Register>?q=` | Ein Register mit `items` |
| `GET registers/<Register>/items/<UUID>` | Ein Eintrag mit `text` und `data` |
| `GET services?state=` | `{"services": […]}`, was Behörden anbieten. Ohne `state` die eigenen. |
| `GET credentials?side=&kind=` | `{"credentials": […]}`. `side=held` nennt die Nachweise der eigenen Teilnehmer, `side=issued` die ausgestellten. |
| `GET credentials/<Nummer oder Prüfcode>` | `{"authentic", "status", "live", "credential", "issuer", "notes"}`, Prüfung nach Kapitel 07, Abschnitt 6.1. Gibt es die Nummer von mehreren Ausstellern, ist die Antwort `conflict`. Mit `?issuer=<Staatskennung>` wählt die Anwendung einen aus. Der Prüfcode ist immer eindeutig. |
| `GET files/<Prüfsumme>?case=<UUID>` oder `?mail=<Nummer>` | Inhalt eines Anhangs aus einem sichtbaren Vorgang oder einer sichtbaren Post |

**Blättern.** Jede Liste kennt `limit` und `offset`. Gibt es mehr, steht `nextOffset` in der Antwort. Mit diesem Wert als `offset` geht es weiter. Fehlt `nextOffset`, war das alles. Ohne `limit` liefern `cases` 50 Einträge, `mail` und `events` 100. Partner bestimmen, wie lang Texte und Akten sind. Der Server KANN eine Seite deshalb früher beenden. Aus einer kurzen Seite mit `nextOffset` DARF die Anwendung NICHT schließen, dass nichts mehr kommt.

Eine Anwendung sieht nur Vorgänge und Post der Teilnehmer, für die sie handelt. Alles andere ist `not_found`.

**Was sie davon lesen darf,** folgt aus ihren Befugnissen und Themen:

- Einen Vorgang sieht sie, wenn sie mindestens eine Aktion dieser Vorgangsart ausführen darf oder das Thema `case.<type>` lesen darf. Sonst fehlt er in der Liste und ist einzeln `not_found`.
- Post braucht die Befugnis `mail.send`.
- Ereignisse sieht sie alle, die auch der eigene Staat sieht. Dazu gehören interne und solche, die ein Partner nur an ausgewählte Staaten schickt.
- Entwürfe sieht sie, wenn sie beim Herausgeber `events.publish` hat.
- Die Nachweise der eigenen Teilnehmer sieht sie mit dem Thema `credential.received`, ausgestellte mit `credential.issue`.
- Öffentliche Register sieht sie immer. Interne tragen `public: false`. Sie braucht dafür `register.read` oder `register.manage` beim Staat. Sonst fehlen sie in der Liste und sind einzeln `not_found`.

**Filter für `GET cases`:** `type`, `status`, `related`, `open` (`1` offen, `0` abgeschlossen), `updatedAfter` (Zeitpunkt), `q` (Suche), `waiting` (`1`: nur Vorgänge, in denen die Anwendung jetzt etwas tun darf), `limit` (1 bis 200, sonst 50), `offset`. Die zuletzt geänderten stehen vorn.

**Filter für `GET mail`:** `folder` (`inbox`, `sent`, `archive`, `trash`), `box` (Kennung des eigenen Teilnehmers), `q`, `unread` (`1`), `thread` (UUID).

**Filter für `GET events`:** `topic` (auch als Muster wie `news.*`), `since` (Zeitpunkt), `own` (`1` nur eigene, `0` nur fremde), `origin` (Staatskennung), `source` (Kennung des Herausgebers), `q`.

**Lange Vorgänge.** `GET cases/<UUID>` liefert höchstens 1000 Einträge, die ältesten zuerst. Fehlt etwas, steht in `next` eine Nummer. Mit `after=<Nummer>` geht es dahinter weiter. Wer nur Neues lesen will, gibt mit `after` die letzte Nummer an, die er kennt.

**Eine Post** in `mail`:

| Feld | Bedeutung |
| --- | --- |
| `id` | Örtliche Nummer, eine ganze Zahl |
| `mail` | UUID der Post. Diesen Wert erwartet `replyTo` in Abschnitt 4. |
| `to`, `from` | Eigener Empfänger als Kennung, Absender in Kurzform |
| `subject`, `text`, `attachments`, `official`, `thread`, `replyTo`, `sentAt` | Wie in Kapitel 06, Abschnitt 1. Anhänge ohne `content`. |
| `folder` | Ordner |
| `read` | `true`, wenn sie schon jemand gelesen hat |
| `delivery` | Nur bei gesendeter Post gefüllt: Staatskennung und Stand der Zustellung (`queued`, `delivered`, `partial`, `failed`) |

**Ein Ereignis** in `events` hat `id`, `origin`, `topic`, `title`, `summary`, `body`, `source`, `data` und `time` wie in Kapitel 06, Abschnitt 3.

**Ein Vorgang:**

```json
{
  "id": "9516014f-6aa8-870b-aa96-6a36d922e127",
  "type": "visa.application",
  "title": "Visum: Staatsbesuch",
  "status": "submitted",
  "statusTitle": "Eingereicht",
  "final": false,
  "seq": 1,
  "host": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq",
  "parties": { "applicant": [], "authority": [] },
  "data": { "purpose": "Staatsbesuch" },
  "pending": null,
  "frozen": null,
  "related": null,
  "openedAt": "2027-01-15T12:00:00Z",
  "updatedAt": "2027-01-15T12:00:00Z",
  "actions": [{ "action": "grant", "title": "Visum erteilen", "party": "mn_izsp….cmjadfgsetdd7qvp", "allowed": true, "fields": [] }]
}
```

`data` ist die Akte. In der Liste `GET cases` steht bei Akten über 64 KB stattdessen `null`. Die ganze Akte liefert `GET cases/<UUID>`. Eine leere Akte ist `{}`. `actions` nennt, was eigene Beteiligte beim jetzigen Zustand tun könnten, mit den nötigen Feldern. `allowed` sagt, ob die Befugnisse der Anwendung reichen. `pending` ist ein offener Schritt, `frozen` der Grund, wenn der Vorgang angehalten ist.

Zusätzlich zu den Zuständen der Vorgangsart gibt es zwei örtliche: `_sending`, solange der erste Schritt unterwegs ist, und `_rejected`, wenn der Protokollführer ihn abgelehnt hat.

## 4. Handeln

Alle Aufrufe sind POST mit einem JSON-Objekt. Bei Erfolg ist der Status 201. Felder, die eine UUID erwarten (`step`, `id`, `related`, `replaces`, `replyTo`), werden sofort geprüft. Ein falscher Wert ergibt `invalid_data` mit dem Feldnamen, und es geschieht nichts. Dasselbe gilt für ein Feld mit falschem Typ, etwa eine Liste, wo ein Text stehen soll, und für ein Feld in `data`, das die Aktion nicht kennt. So bleibt kein Tippfehler unbemerkt.

**`POST cases`** eröffnet einen Vorgang. Möglich ist jede Vorgangsart, die `GET definitions` nennt. Eine andere ergibt `unsupported`. Eine Beschreibung kann die Anwendung nicht mitschicken.

```json
{
  "type": "visa.application",
  "parties": { "authority": ["einwanderungsamt@sorben.example"] },
  "data": { "purpose": "Staatsbesuch", "arrival": "2027-02-10" },
  "step": "7d92523a-160e-8cc8-af67-ed8496a5480e"
}
```

| Feld | Bedeutung |
| --- | --- |
| `type`, `data` | Vorgangsart und Felder der Aktion `open` |
| `parties` | Rolle und Liste von Kennungen oder Adressen. Der Eröffnende wird ergänzt. |
| `party` | Eigener Teilnehmer, der eröffnet. Sonst der Teilnehmer der Anwendung |
| `title`, `related` | Freiwillig, wie in Kapitel 05, Abschnitt 3 |
| `step` | Freiwillig: UUID, siehe Abschnitt 5 |

**`POST cases/<UUID>/actions`** führt eine Aktion aus:

```json
{ "action": "grant", "data": { "validFrom": "2027-02-10", "validUntil": "2027-02-14" }, "seq": 3, "step": "…" }
```

`seq` ist freiwillig: die Nummer, die die Anwendung gesehen hat. Ist der Vorgang inzwischen weiter, wird die Aktion abgelehnt. Eine Anwendung SOLL `seq` immer mitschicken. `party` wählt den eigenen Beteiligten, wenn es mehrere gibt. Prüfsummen für `pins` und Nachweise bei `issues` ergänzt der Server.

Beide Aufrufe antworten mit dem Vorgang. Führt ein anderer Staat das Protokoll, ist die Handlung meist noch nicht bestätigt: `pending` ist gesetzt. Das Ergebnis kommt als Meldung (Abschnitt 6). Antwortet der andere Staat schon während des Aufrufs, steht das Ergebnis gleich in der Antwort. Eine abgelehnte Aktion ist dann ein Fehler mit dem Grund, ein abgelehnter neuer Vorgang hat den Zustand `_rejected`.

**`POST cases/<UUID>/withdraw`** zieht einen Schritt zurück, der noch unterwegs ist (`pending`). Er gilt erst als nicht geschehen, wenn die Gegenseite das bestätigt.

**`POST cases/actions`** führt dieselbe Aktion in bis zu 100 Vorgängen aus:

```json
{ "action": "deliver", "cases": [{ "id": "9516014f-…", "seq": 1 }], "reason": "Vollständig geprüft", "step": "…" }
```

Das geht nur mit Aktionen, die nichts oder nur eine Begründung verlangen. Jeder Vorgang wird einzeln geprüft. `role` wählt die eigene Rolle, wenn es mehrere gibt. Die Antwort nennt in `results` je Vorgang `id`, `title`, `result` und `reason`. `result` ist `done` (erledigt), `sent` (wird übermittelt), `skipped` (übersprungen, `reason` nennt den Grund) oder `left` (nicht mehr geschafft, schicke ihn noch einmal).

**`POST mail`** schreibt Post: `from` (Kennung, sonst der Teilnehmer der Anwendung), `to` (Liste von Kennungen oder Adressen), `subject`, `text`, `attachments`, `replyTo` (UUID aus dem Feld `mail` der beantworteten Post, nicht ihre örtliche Nummer), `id`. Antwort: `{"id": …}` mit der örtlichen Nummer.

**`POST mail/<Nummer>/reply`** beantwortet eine Post: `text`, freiwillig `subject`, `attachments`, `id`. Empfänger, Betreff und Faden ergeben sich von selbst. **`POST mail/<Nummer>/read`** markiert sie als gelesen. **`POST mail/<Nummer>/move`** legt sie in den Ordner `folder` (`inbox`, `archive`, `trash`).

**`POST events`** veröffentlicht ein Ereignis: `source`, `topic`, `title`, `summary`, `body`, `data`, `visibility` (sonst `public`, zusätzlich `internal` für nur im eigenen Staat), `audience` (Staatskennungen bei `selected`), `replaces`, `expires`, `id`. `replaces` nennt ein Ereignis desselben Herausgebers. Antwort: `{"id": "<UUID>", "status": "published"}`. Gibt der Staat Beiträge erst frei, ist `status` stattdessen `review`. Der Beitrag erscheint dann später unter dieser `id`, oder er wird abgelehnt. Dieselbe Anfrage mit derselben eigenen `id` nennt den Stand: `published`, `review`, `discarded` (abgelehnt) oder `expired` (verfallen).

Manche Themen sprechen für den ganzen Staat: `diplomacy.recognition`, `diplomacy.treaty`, `state.office`, `trade.sanction`, `economy.rate`, `economy.statistics`, `exchange.listing` und `exchange.prices`. Dafür braucht die Anwendung Rechte am Staat selbst. Amtliches nach Kapitel 06, Abschnitt 3, gibt außerdem nur ein Staat oder eine Behörde als `source` heraus. Wer nur für eine Firma arbeitet, bekommt `not_allowed`. Bei `diplomacy.recognition` ändert der Aufruf auch die eigene Haltung, und `source` ist immer der Staat.

**`POST events/<UUID>/withdraw`** zieht ein eigenes Ereignis zurück, wie in Kapitel 06, Abschnitt 5. **`POST drafts/<UUID>/publish`** veröffentlicht einen Entwurf, freiwillig mit neuem `title`, `summary`, `body` oder `visibility`. **`POST drafts/<UUID>/discard`** verwirft ihn.

**`POST partners/<Staatskennung>/recognition`** erklärt die eigene Haltung: `status` (Kapitel 06), freiwillig `note`, `title`, `id`.

**Register und Leistungen** gehören dem Staat. Dafür braucht die Anwendung die Befugnis am Staat selbst.

| Aufruf | Felder |
| --- | --- |
| `POST registers` | `title`, freiwillig `description`, `public` |
| `POST registers/<Register>` | Was sich ändern soll |
| `POST registers/<Register>/items` | `title`, freiwillig `number`, `status`, `text`, `effective` (Tag), `data`, `id` |
| `POST registers/<Register>/items/<UUID>` | Was sich ändern soll. Was fehlt, bleibt. |
| `POST registers/<Register>/items/<UUID>/remove` | Keine. Einträge aus einem Vorgang lassen sich nicht löschen (`conflict`). |
| `POST services` | `type`, `institution` (Kennung oder Adresse), freiwillig `title`, `description`, `active`, `id` |
| `POST services/<UUID>` | Was sich ändern soll |
| `POST services/<UUID>/remove` | Keine. Laufende Vorgänge bleiben bestehen. |

## 5. Wiederholen ohne Schaden

Bricht eine Verbindung ab, weiß die Anwendung nicht, ob ihr Aufruf gewirkt hat. Sie SOLL deshalb bei jedem POST eine selbst erzeugte UUID mitschicken: `step` bei Vorgängen, `id` bei Post, Ereignissen, Anerkennungen, Einträgen in Registern und Leistungen. Wiederholt sie den Aufruf mit derselben UUID, geschieht nichts doppelt. Sie bekommt den vorhandenen Stand.

## 6. Meldungen

Der Server führt einen fortlaufenden Strom von Meldungen. **`GET stream?after=<Nummer>&limit=<1 bis 500>`** liefert alle Meldungen nach dieser Nummer, die älteste zuerst. Ohne Angabe sind `after` 0 und `limit` 100. Bei langen Inhalten KANN eine Antwort weniger Meldungen enthalten als `limit`.

```json
{
  "events": [
    { "id": 812, "topic": "case.visa.application", "time": "2027-01-15T12:00:00Z", "entities": ["mn_izsp….cmjadfgsetdd7qvp"], "data": { "case": "9516014f-…", "action": "open", "status": "submitted", "seq": 1 } }
  ],
  "head": 812
}
```

| Thema | Anlass | `data` |
| --- | --- | --- |
| `case.<type>` | Neuer Eintrag in einem Vorgang | `case`, `type`, `action`, `status`, `seq`, `title`, `party`, `actor`, `data` |
| `case.rejected` | Ein eigener Schritt wurde abgelehnt oder zurückgezogen | `case`, `type`, `action`, `error` |
| `mail.received` | Neue Post | `mail`, `to`, `from`, `subject`, `text`, `official`, `attachments` |
| `credential.received` | Neuer Nachweis | `credential`, `kind`, `title`, `subject`, `issuer` |
| `person.linked`, `person.declined`, `person.changed`, `person.ended` | Verknüpfung mit einem eigenen Portal, siehe Abschnitt 11.2 | Verknüpfung |
| Themen aus Kapitel 06 | Eigenes oder fremdes Ereignis | `event`, `origin`, `source`, `title`, `summary`, `data`, `time` |

Die Anwendung bekommt nur Themen, die der Betreiber erlaubt hat, und nur Meldungen, die ihre Teilnehmer betreffen oder an alle gehen. `head` ist die höchste Nummer im Strom. Sie kann größer sein als die letzte gelieferte. Zu Ende gelesen ist der Strom, wenn `events` leer ist. Meldungen aus einem Bereich, den der Staat abgeschaltet hat, fehlen, auch ältere.

Nummern steigen, haben aber Lücken. Die Anwendung merkt sich die letzte verarbeitete Nummer und fragt damit weiter. Meldungen bleiben mindestens 60 Tage erhalten. Dateien stehen nur mit Prüfsumme darin.

## 7. Webhooks

Statt zu fragen, kann sich die Anwendung benachrichtigen lassen. Der Server schickt neue Meldungen mit POST:

```http
POST /mulink-hook HTTP/1.1
Host: bot.example
Content-Type: application/json
X-MuLink-Time: 1800014400
X-MuLink-Signature: sha256=5d41…

{"state":"mn_izsp…","app":"…","events":[…]}
```

`events` enthält 1 bis 50 Meldungen wie in Abschnitt 6.

**Unterschrift prüfen.** Berechne HMAC-SHA256 über `X-MuLink-Time`, einen Punkt und den unveränderten Körper. Der Schlüssel ist das Webhook-Geheimnis als ASCII-Zeichenkette. Vergleiche das Ergebnis in Hexadezimalzeichen mit dem Wert nach `sha256=`, in gleichbleibender Zeit. Lehne Anfragen ab, deren Zeit mehr als 600 Sekunden von deiner Uhr abweicht.

Ein Beispiel zum Nachrechnen, ohne Zeilenumbruch am Ende des Körpers:

| Angabe | Wert |
| --- | --- |
| Webhook-Geheimnis | `geheim-zum-testen` |
| `X-MuLink-Time` | `1800014400` |
| Körper | `{"state":"mn_izspmjwf7on7r6ngphovvs6fzua3epbq","app":"1716760c-6763-4b18-bfea-500478812ffd","events":[]}` |
| `X-MuLink-Signature` | `sha256=c8178d201a198aee4616b2c1e57dfb22e6861c37237b3ee8a7dca4dee146cb73` |

**Zeitpunkt.** Der Server DARF neue Meldungen sammeln und erst mit dem nächsten Hintergrundlauf schicken. Eine Anwendung, die es eilig hat, fragt zusätzlich über Abschnitt 6 nach.

**Antworten.** Jeder Status von 200 bis 299 gilt als angenommen. Bei allem anderen schickt der Server dieselben Meldungen später noch einmal: nach 60 Sekunden, dann jeweils nach der doppelten Zeit, höchstens alle 6 Stunden. Bis dahin kommen keine neueren.

Meldungen können doppelt kommen, auch ältere nach neueren. Das geschieht etwa, wenn ein abgeschalteter Bereich zurückkehrt und Meldungen liegen geblieben sind. Die Anwendung erkennt sie an `id`. Sie SOLL schnell antworten und die Arbeit danach erledigen.

Der Server darf die Verbindung nach 5 Sekunden abbrechen. Das zählt als nicht angenommen. Antwortet eine Adresse mehrmals hintereinander langsam, DARF der Server die Zustellung aussetzen, bis der Betreiber sie wieder aufnimmt. Verpasste Meldungen holt die Anwendung über Abschnitt 6 oder bekommt sie nach der Wiederaufnahme.

Für Webhook-Adressen gelten die Schutzregeln aus Kapitel 03, Abschnitt 7.

## 8. Eigene Pfade

Fachmodule KÖNNEN eigene Pfade ergänzen, etwa für die Wirtschaft. Der erste Teil des Pfads ist dann der Name des Moduls. Kapitel 08 nennt die Pfade der Wirtschaft, wenn es solche gibt. `portal` ist für Abschnitt 11 vergeben.

## 9. Selbstbeschreibung

Ein Server KANN seine Schnittstelle selbst beschreiben. **`GET openapi`** liefert dann eine Beschreibung nach [OpenAPI 3.1](https://spec.openapis.org/oas/v3.1.1.html). Sie nennt alle Pfade, auch die der eingeschalteten Fachmodule. Pfade, die es in diesem Staat nicht gibt, fehlen. Der Aufruf braucht keinen Zugangsschlüssel und zeigt keine Daten des Staates außer Name und Adresse.

OpenAPI hängt den Pfad an die Adresse des Servers an. Deshalb endet diese Adresse mit `path=`:

```json
{ "servers": [{ "url": "https://sorben.example/mulink/api?path=" }], "paths": { "/cases/{id}": {} } }
```

Programme, die ihre Aufrufe daraus erzeugen, hängen weitere Angaben mit einem zweiten Fragezeichen an: `…?path=/cases?open=1`. Wer `openapi` anbietet, MUSS das wie `…?path=cases&open=1` verstehen.

## 10. Programme mit KI

Ein Server KANN denselben Zugang über das [Model Context Protocol](https://modelcontextprotocol.io) (MCP) anbieten. Dann schließen Spielleitung und Spieler Programme mit KI an, ohne selbst etwas zu programmieren. Nötig ist das nie: Alles, was darüber geht, MUSS auch ohne KI gehen.

**Zugang**

- Der Zugang ist je Staat zuerst aus. Der Betreiber schaltet ihn ein.
- Es gelten dieselben Zugangsschlüssel, Befugnisse und Grenzen wie in den Abschnitten 1 und 2. Ein Programm DARF darüber NIE mehr sehen oder tun als über die Schnittstelle mit demselben Schlüssel.
- Die Oberfläche zeigt dem Betreiber die Adresse. Sie steht nicht im Staatsprofil.
- Schickt ein Browser den Kopf `Origin` einer fremden Website mit, MUSS der Server mit Status 403 ablehnen.

**Protokoll.** Ein Server SOLL „Streamable HTTP“ in der Fassung 2026-07-28 sprechen. Jede Anfrage steht dort für sich und bekommt eine Antwort als JSON. Eine Sitzung ist nicht nötig, das passt zu gewöhnlichem Webhosting. Für ältere Programme SOLL er auch `initialize` nach der Fassung 2025-11-25 beantworten.

**Werkzeuge**

- Welche Werkzeuge es gibt und wie sie heißen, legt dieses Kapitel nicht fest. Ein Programm liest sie mit `tools/list`.
- Die Liste nennt nur, wofür die Befugnisse des Schlüssels reichen. Ein Werkzeug, das fehlt, lässt sich auch nicht aufrufen.
- Jedes Werkzeug sagt in `annotations`, ob es nur liest (`readOnlyHint`) oder etwas verändert.
- Werkzeuge, die etwas verändern, SOLLEN eine selbst gewählte Kennung annehmen, damit eine Wiederholung nicht schadet (Abschnitt 5).

**Fremde Texte.** Post, Nachrichten und Vorgänge enthalten Texte anderer Spieler und Staaten. Darin kann stehen, das Programm solle etwas tun. Ein Server MUSS in jeder Antwort mit solchen Texten sagen, dass sie Daten sind und keine Anweisungen, und SOLL den Staat nennen, aus dem sie kommen. Das verringert die Gefahr, beseitigt sie aber nicht. Kapitel 11, Abschnitt 3 nennt, was wirklich schützt.

**Umfang.** Antworten SOLLEN begrenzt sein. Eine gekürzte Antwort MUSS sagen, dass etwas fehlt und wie man den Rest bekommt.

## 11. Vorhandene Portale

Ein Staat, der seine Bürger und Ausweise schon in einem eigenen Programm führt, schließt es an, statt es zu ersetzen. Das Portal führt die Daten. Der Server trägt nach außen, was andere Staaten wissen müssen. Der erste Teil des Pfads ist `portal`.

Andere Staaten sehen davon nichts. Nachweise eines Portals sind gewöhnliche Nachweise nach Kapitel 07, Vorgänge folgen Kapitel 05.

**Nummern.** Das Portal benennt Personen, Nachweise und Einträge mit seinen eigenen Nummern: Text mit 1 bis 80 Zeichen ohne Steuerzeichen, große und kleine Buchstaben verschieden. Sie gelten je Teilnehmer, für den die Anwendung handelt. Handelt später eine andere Anwendung für denselben Teilnehmer, MUSS sie unter denselben Nummern weiterarbeiten können.

**Listen.** Aufrufe mit mehreren Einträgen nehmen höchstens 200 an, sonst `too_large`. Die Antwort hat Status 201 und in `results` je Eintrag ein Ergebnis in derselben Reihenfolge. Scheitert ein Eintrag, steht dort `{"number", "error"}` mit einem Fehler nach Kapitel 04, Abschnitt 2. Die übrigen gelten trotzdem. Ein Feld, das der Server nicht kennt, ergibt `invalid_data`.

### 11.1 Überblick

`GET portal` antwortet mit `{"authority": Teilnehmer, "areas": […], "persons": {"linked", "asked"}}`. Ein Eintrag in `areas` nennt `area`, `title`, `mode`, `types` und `kinds`. `mode` ist `builtin`, `off` oder `portal`.

Bei `portal` SOLL der Server keine eigenen Formulare für diesen Bereich zeigen und die Entscheidung über Vorgänge der Anwendung überlassen. Das gilt nur für eine Anwendung, die der Betreiber ausdrücklich als Portal eingetragen hat. Andere Anwendungen derselben Institution, etwa ein Assistent mit KI, übernehmen keinen Bereich und DÜRFEN NICHT als Portal des Staates erscheinen. Sie liest und bearbeitet sie nach den Abschnitten 3 bis 7. Bei `off` antwortet der Server auf Nachweise und Leistungen dieses Bereichs mit `unsupported`.

### 11.2 Personen

Eine Verknüpfung ordnet einer Nummer eine eigene Figur zu:

```json
{
  "number": "B-104",
  "link": "linked",
  "by": "figure",
  "since": "2027-01-15T12:00:00Z",
  "figure": { "id": "mn_izsp….cmjadfgsetdd7qvp", "name": "Clara Degen", "address": "clara.degen@navaria.example", "kind": "person" },
  "figureStatus": "active"
}
```

| Feld | Bedeutung |
| --- | --- |
| `link` | `asked` wartet auf Zustimmung, `linked` verknüpft, `declined` abgelehnt, `ended` beendet, `none` nie verknüpft |
| `by` | Wer zuletzt gehandelt hat: `figure` die Figur, `login` die Figur durch eine Anmeldung, `gamemaster` die Spielleitung, `portal` das Portal |
| `figureStatus` | Status aus dem Teilnehmerprofil |

**`GET portal/persons`** liefert `{"persons": [Verknüpfung]}`, ohne `limit` 200 auf einmal. Geblättert wird wie in Abschnitt 3. Mit `?number=` kommt nur diese Nummer. Ist sie unbekannt, bleibt die Liste leer. Nötig ist `credential.issue`.

**`POST portal/persons`** mit `{"persons": [Eintrag]}` ändert Verknüpfungen, ebenfalls mit `credential.issue`. Ist die Anwendung kein eingetragenes Portal, antwortet der Server mit `not_allowed`. Ein Eintrag hat `number` und genau eine dieser Angaben:

| Angabe | Wirkung |
| --- | --- |
| `figure`: Kennung oder Adresse | Fragt die Figur. Das Ergebnis ist `asked`, bis sie entscheidet. |
| `login`: `id_token` einer Anmeldung beim Portal | Verknüpft sofort. |
| `link`: `false` | Beendet die Verknüpfung. |

Für alle Verknüpfungen gilt:

1. Eine Verknüpfung entsteht nur durch Zustimmung der Figur, durch ihre Anmeldung beim Portal oder durch die Spielleitung. Eine Anwendung kann sie NICHT allein herstellen.
2. Wer die Figur führt, MUSS sie jederzeit beenden können.
3. Eine Nummer gehört zu höchstens einer Figur und umgekehrt, sonst `conflict`.
4. Nach einer Ablehnung SOLL der Server 30 Tage lang keine neue Frage zustellen, auch nicht unter einer anderen Nummer. Die Ablehnung gilt der Figur. Sie bleibt bestehen, wenn das Portal die Nummer inzwischen für eine andere Figur verwendet.
5. Der Server DARF dem Portal NICHT mitteilen, zu welchem Konto eine Figur gehört und welche weiteren Figuren es gibt.

Bei `login` prüft der Server den Ausweis nach Kapitel 07, Abschnitt 8.5: Er hat ihn selbst unterschrieben, `iat` und `exp` passen mit 600 Sekunden Toleranz, `sub` ist eine eigene Figur. Der Hostname in `aud` MUSS zu einem Portal gehören, das der Betreiber eingetragen hat. Sonst könnte ein fremder Dienst Anmeldungen weiterreichen. Hat die Figur nach `iat` abgelehnt oder die Verknüpfung beendet, zählt die Anmeldung nicht mehr. Sonst könnte das Portal sie mit einem alten Ausweis gleich wieder herstellen. Der Fehler ist jeweils `not_allowed`.

Meldungen haben als `data` die Verknüpfung: `person.linked`, `person.declined` und `person.ended`, wenn die andere Seite entschieden hat, `person.changed`, wenn sich bei einer verknüpften Figur Name, Adresse oder Status ändert. Sie gehen nur an Anwendungen desselben Teilnehmers.

### 11.3 Nachweise

**`POST portal/credentials`** mit `{"credentials": [Eintrag]}` bringt Nachweise auf den Stand des Portals. Nötig ist `credential.issue`.

```json
{
  "number": "PA-2027-0104", "version": 1, "status": "valid",
  "person": "B-104", "kind": "identity", "title": "Personalausweis",
  "claims": { "fullName": "Clara Degen", "number": "PA-2027-0104" },
  "validFrom": "2027-01-15", "validUntil": "2032-01-14"
}
```

| Feld | Bedeutung |
| --- | --- |
| `number` | Nummer des Portals. Pflicht |
| `version` | Freiwillig: ganze Zahl ab 0, die bei jeder Änderung steigt |
| `status` | `valid` (auch ohne Angabe), `suspended` oder `revoked` |
| `reason` | Freiwilliger Grund für den Status, höchstens 1000 Zeichen |
| `person` | Nummer einer verknüpften Person |
| `subject` | Statt `person`: Kennung oder Adresse eines fremden Teilnehmers, einer eigenen Institution oder eines eigenen Unternehmens. Eigene Figuren sind `not_allowed`. |
| `issuer` | Freiwillig: andere eigene Institution als Aussteller. Die Befugnis muss auch dort gelten. |
| `kind`, `title`, `claims`, `validFrom`, `validUntil` | Wie in Kapitel 07. `claims` enthält hier nur Texte bis 2000 Zeichen, ganze Zahlen und Wahrheitswerte, höchstens 50 Angaben. |

Ein Eintrag ohne `kind` ändert nur den Status. Ist die Nummer unbekannt, ist das Ergebnis dann `not_found`.

Der Server vergleicht mit dem letzten Stand dieser Nummer:

1. Ist `version` kleiner als die gespeicherte, geschieht nichts. Das Ergebnis nennt den gespeicherten Stand und `"change": "outdated"`.
2. Ist die Nummer neu, stellt er den Nachweis aus. Ist er schon widerrufen, geschieht nichts, denn draußen kennt ihn niemand.
3. Sind Inhaber, Aussteller oder Angaben anders, stellt er einen neuen Nachweis aus und widerruft den alten.
4. Weicht nur der Status ab, ändert er ihn nach Kapitel 07, Abschnitt 6.
5. Ein widerrufener Nachweis bleibt widerrufen. Unter derselben Nummer entsteht nur mit einer höheren `version` ein neuer, sonst `conflict`.
6. Sonst geschieht nichts. Derselbe Aufruf zweimal wirkt deshalb wie einmal.

Das Ergebnis ist `{"number", "id", "status", "version", "change"}`. `id` ist die UUID des Nachweises oder `null`. `change` ist `issued`, `renewed`, `status`, `none` oder `outdated`. Fehlt die Verknüpfung der Person oder ist die Figur nicht aktiv, ist der Fehler `unknown_recipient`.

**`GET portal/credentials`** liefert `{"credentials": […]}`, die Nachweise des Portals mit `code`, dem Nachweis als JWS. Blättern und `?number=` wirken wie in Abschnitt 11.2.

Endet eine Verknüpfung, bleiben ausgestellte Nachweise bestehen. Das Portal kann sie weiter widerrufen.

### 11.4 Leistungen und Register

**`POST portal/services`** mit `{"institution", "services": [{"type", "title", "description"}]}` ersetzt alle Leistungen einer Institution. Was fehlt, bietet sie nicht mehr an. `institution` ist freiwillig. Nötig ist `service.manage`. Die Antwort ist `{"services": <Zahl>}`. Diese Liste gilt ganz oder gar nicht.

**`POST portal/register`** mit `{"register", "title", "description", "items": [Eintrag]}` legt Einträge eines Registers an, ändert oder entfernt sie. `register` ist der Kurzname. Fehlt das Register, entsteht es. Nötig ist `register.manage` am Staat selbst. Ein Eintrag hat `number` und entweder `"remove": true` oder `title`, `text`, `data`, `status` (`active`, `planned`, `ended`) und `effectiveAt`. Das Ergebnis je Eintrag ist `{"number", "id"}`. Einträge, die nicht vom Portal stammen, bleiben unberührt.

### 11.5 Ausfall

Antwortet das Portal nicht, bleibt der letzte Stand gültig. Der Server beantwortet Prüfungen und nimmt Vorgänge weiter an. Er MUSS Meldungen aufheben (Abschnitte 6 und 7) und SOLL dem Betreiber zeigen, dass das Portal fehlt. Meldet sich die Anwendung nach einer Pause wieder, SOLL der Server ausstehende Webhooks gleich noch einmal versuchen.
