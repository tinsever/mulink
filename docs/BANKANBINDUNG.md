# Eine eigene Bank-App anschließen

Du hast schon eine Bank-App und willst Überweisungen mit anderen Staaten austauschen. Deine App behält ihr Kontobuch. µLink überträgt nur, was zwischen den Banken gilt.

Diese Anleitung beginnt mit dem Empfangen von Geld. Senden, Ausgleich und Kundenkonten kommen danach. Du kannst nach jedem Schritt aufhören.

Ein vollständiges Beispiel in einer PHP-Datei liegt in [`examples/bank`](../examples/bank/README.md).

## Zwei Wege

| Weg | Was du schreibst | Was µLink dir abnimmt |
| --- | --- | --- |
| **A. Schnittstelle.** Dein Staat hat einen µLink-Server, im Forum oder eigenständig. Deine App ruft ihn über HTTP auf. | Kontobuch, Prüfungen, einige HTTP-Aufrufe | Unterschriften, Verbindungen, Zustellung, Wiederholungen, Protokoll |
| **B. Protokoll.** Deine App ist selbst der Server deines Staates. | alles, auch Schlüssel und Protokollführung | nichts |

Nimm Weg A, wenn nichts dagegen spricht. Der Rest dieser Anleitung beschreibt ihn. Zu Weg B steht ein [eigener Abschnitt](#weg-b-das-protokoll-selbst-sprechen) am Ende.

## Drei Begriffe

- **Vorgang:** Eine Überweisung ist ein Vorgang der Art `payment.transfer`. Beide Banken sehen dasselbe Protokoll.
- **Eintrag:** Jeder Schritt im Protokoll hat eine laufende Nummer, `seq`. Nur Einträge bewegen Geld. Eine Absicht oder eine Meldung tut das nicht.
- **Verrechnungskonto:** Zwischen den Banken fließt kein Geld. Du führst je Partnerbank ein Konto, das zeigt, wer wem wie viel schuldet.

## Einrichten

1. Schalte unter „Module“ das Modul „Bank“ ein.
2. Öffne „Konten“, „Banken und Währung“ und dort „Einstellungen“. Wähle unter „Wer führt die Konten?“ den Punkt „Eigene Bank-App“, trage die Adresse deiner App ein und klicke auf „Übernehmen“. µLink rechnet dann nicht mit. Es entscheidet auch nichts, was Konten betrifft. Andere Staaten sehen in deinem Profil die Fähigkeit `bank.accounts`.
3. Klicke unter „Banken und Währung“ auf „Bank anlegen“. Gründe dort eine neue Bank oder wähle eine Behörde oder Firma, die es schon gibt.
4. Lege unter „Anwendungen“ einen Zugang an, der für deine Bank handelt. Gib ihm die Befugnisse `payment.transfer.*` und `payment.settlement.*`. Wähle die Themen `case.payment.transfer`, `case.payment.settlement` und `case.rejected`.
5. Kopiere Zugangsschlüssel und Geheimnis für Meldungen. Beide erscheinen nur einmal.

Soll µLink deine Währung kennen, etwa für Wechselkurse, lege sie an, **bevor** du auf die Bank-App umstellst. Danach ist die Grundeinrichtung ausgeblendet. Für Überweisungen brauchst du sie nicht.

Die Adresse der Schnittstelle steht auf der Seite der Anwendung. Hat sie schon Parameter, hängst du `path` mit `&` an, sonst mit `?`:

```
API='https://merow.example/mulink/api?path='
SCHLUESSEL='mulink_…'
```

Alle Beispiele unten verwenden diese beiden Angaben. Ein Test führt sie mit `curl` gegen einen echten Server aus und vergleicht die Antworten. `"…": "…"` in einer Antwort heißt: Hier stehen weitere Felder. Die Kennungen sind bei dir andere.

Frage zuerst, für wen dein Zugang handelt. Die `id` der Bank brauchst du gleich.

```sh
curl "${API}me" -H "Authorization: Bearer $SCHLUESSEL"
```

Antwort mit Status 200:

```json
{
  "state": {"id": "mn_72cjm3neypgme6zj7nyqppg44z2awdqg", "name": "Merow", "address": "merow.example"},
  "app": {
    "id": "2bdd479e-4400-4476-a226-b50bbdd78b02",
    "name": "Bank",
    "scopes": ["payment.transfer.*", "payment.settlement.*"],
    "topics": ["case.payment.transfer", "case.payment.settlement", "case.rejected"],
    "readOnly": false,
    "requestsPerMinute": 600
  },
  "actsFor": [
    {
      "id": "mn_72cjm3neypgme6zj7nyqppg44z2awdqg.f3cekzfetvd3hodx",
      "name": "Hafenbank Merow",
      "address": "hafenbank.merow@merow.example",
      "kind": "institution"
    }
  ]
}
```

## Schritt 1: Geld empfangen

Das ist die kleinste sinnvolle Anbindung. Deine App braucht dafür vier Aufrufe und zwei Buchungen.

### Neues finden

`stream` liefert alle Meldungen nach einer Nummer. Merke dir die `id` der letzten Meldung, die du ganz verarbeitet hast.

```sh
curl "${API}stream&after=0" -H "Authorization: Bearer $SCHLUESSEL"
```

Antwort mit Status 200:

```json
{
  "events": [
    {
      "id": 1,
      "topic": "case.payment.transfer",
      "time": "2026-12-28T19:37:14Z",
      "entities": ["mn_72cjm3neypgme6zj7nyqppg44z2awdqg.f3cekzfetvd3hodx", "mn_72cjm3neypgme6zj7nyqppg44z2awdqg.lnh2yr6wh7w7dwro"],
      "data": {
        "case": "de0258bb-94a1-4ad2-ba1c-329052217ef8",
        "type": "payment.transfer",
        "action": "open",
        "status": "submitted",
        "seq": 1,
        "title": "Überweisung: Hafengebühr",
        "party": "mn_4kcim4verat72qbgwui7k2myqx2jnxzi.h24fhkehhf6rjxcm",
        "actor": {"name": "Hafenbank Sorben (Bank-App)", "automated": true},
        "data": {
          "amount": {"amount": "12.50", "currency": "SOK", "issuer": "mn_4kcim4verat72qbgwui7k2myqx2jnxzi"},
          "payerAccount": "SORB000001",
          "payeeAccount": "MERO000001",
          "purpose": "Hafengebühr"
        }
      }
    }
  ],
  "head": 1
}
```

Verlass dich nicht auf den Inhalt der Meldung. Sie sagt dir nur, welchen Vorgang du lesen sollst.

### Den Vorgang lesen

```sh
curl "${API}cases/de0258bb-94a1-4ad2-ba1c-329052217ef8" -H "Authorization: Bearer $SCHLUESSEL"
```

Antwort mit Status 200:

```json
{
  "id": "de0258bb-94a1-4ad2-ba1c-329052217ef8",
  "type": "payment.transfer",
  "title": "Überweisung: Hafengebühr",
  "status": "submitted",
  "statusTitle": "Beauftragt",
  "final": false,
  "seq": 1,
  "host": "mn_72cjm3neypgme6zj7nyqppg44z2awdqg",
  "parties": {
    "payerBank": [
      {
        "state": "mn_4kcim4verat72qbgwui7k2myqx2jnxzi",
        "id": "mn_4kcim4verat72qbgwui7k2myqx2jnxzi.g72jy5ozjndda4dx",
        "name": "Hafenbank Sorben",
        "address": "hafenbank.sorben@sorben.example",
        "kind": "institution"
      }
    ],
    "payeeBank": [
      {
        "state": "mn_72cjm3neypgme6zj7nyqppg44z2awdqg",
        "id": "mn_72cjm3neypgme6zj7nyqppg44z2awdqg.f3cekzfetvd3hodx",
        "name": "Hafenbank Merow",
        "address": "hafenbank.merow@merow.example",
        "kind": "institution"
      }
    ],
    "payer": [
      {
        "state": "mn_4kcim4verat72qbgwui7k2myqx2jnxzi",
        "id": "mn_4kcim4verat72qbgwui7k2myqx2jnxzi.h24fhkehhf6rjxcm",
        "name": "Milan Horn",
        "address": "milan.horn@sorben.example",
        "kind": "person"
      }
    ],
    "payee": [
      {
        "state": "mn_72cjm3neypgme6zj7nyqppg44z2awdqg",
        "id": "mn_72cjm3neypgme6zj7nyqppg44z2awdqg.lnh2yr6wh7w7dwro",
        "name": "Ina Berg",
        "address": "ina.berg@merow.example",
        "kind": "person"
      }
    ]
  },
  "data": {
    "amount": {"amount": "12.50", "currency": "SOK", "issuer": "mn_4kcim4verat72qbgwui7k2myqx2jnxzi"},
    "payerAccount": "SORB000001",
    "payeeAccount": "MERO000001",
    "purpose": "Hafengebühr"
  },
  "pending": null,
  "frozen": null,
  "related": null,
  "openedAt": "2026-12-28T19:37:14Z",
  "updatedAt": "2026-12-28T19:37:14Z",
  "actions": [
    {
      "action": "credit",
      "title": "Gutschreiben",
      "party": "mn_72cjm3neypgme6zj7nyqppg44z2awdqg.f3cekzfetvd3hodx",
      "allowed": true,
      "fields": []
    },
    {
      "action": "reject",
      "title": "Zahlung zurückweisen",
      "party": "mn_72cjm3neypgme6zj7nyqppg44z2awdqg.f3cekzfetvd3hodx",
      "allowed": true,
      "fields": [{"name": "reason", "type": "longtext", "title": "Begründung", "required": true, "max": 2000}]
    }
  ],
  "entries": [
    {
      "seq": 1,
      "action": "open",
      "party": "mn_4kcim4verat72qbgwui7k2myqx2jnxzi.h24fhkehhf6rjxcm",
      "actor": {"name": "Hafenbank Sorben (Bank-App)", "automated": true},
      "data": {
        "amount": {"amount": "12.50", "currency": "SOK", "issuer": "mn_4kcim4verat72qbgwui7k2myqx2jnxzi"},
        "payerAccount": "SORB000001",
        "payeeAccount": "MERO000001",
        "purpose": "Hafengebühr"
      },
      "status": "submitted",
      "time": "2026-12-28T19:37:14Z"
    }
  ]
}
```

### Prüfen

Prüfe in dieser Reihenfolge. Die Regeln stehen in [Kapitel 08](../spec/08-wirtschaft.md), Abschnitt 5.1.

1. `payeeBank` ist deine Bank, und `status` ist `submitted` oder `authorized`.
2. Du sperrst keinen der Beteiligten.
3. Der Betrag ist größer als 0.
4. Das Konto `payeeAccount` gibt es, und es ist offen.
5. Es gehört `payee`. Vergleiche die `id`, nie den Namen.
6. Du nimmst diese Währung an. Vergleiche `currency` **und** `issuer`. Zwei Staaten können beide einen „TAL“ haben.
7. Der Betrag hat nicht mehr Nachkommastellen als die Währung.
8. Das Limit für den Staat der anderen Bank reicht noch. Zähle dafür die Schulden aller Banken dieses Staates zusammen, dazu alles, was du gerade gutschreibst.

Sind `payer` und `payerBank` aus verschiedenen Staaten, warte auf `authorized`. Vorher hat die Bank des Zahlers nicht zugestimmt. Warte auch, wenn `payerBank` eine andere Bank in deinem eigenen Staat ist. µLink kennt deren Kontostände nicht.

### Gutschreiben

Schicke `seq` mit. Hat sich der Vorgang inzwischen geändert, lehnt µLink ab, und du liest ihn neu. `step` ist eine UUID, die du **vor** dem Aufruf speicherst.

```sh
curl "${API}cases/de0258bb-94a1-4ad2-ba1c-329052217ef8/actions" \
  -H "Authorization: Bearer $SCHLUESSEL" -H "Content-Type: application/json" \
  -d '{"action": "credit", "party": "mn_72cjm3neypgme6zj7nyqppg44z2awdqg.f3cekzfetvd3hodx", "seq": 1, "step": "2f0a5a9e-6f0e-4a86-9a3e-0f3d1f7a5b11", "data": {}}'
```

Antwort mit Status 201:

```json
{
  "id": "de0258bb-94a1-4ad2-ba1c-329052217ef8",
  "status": "completed",
  "statusTitle": "Gutgeschrieben",
  "final": true,
  "seq": 2,
  "…": "…"
}
```

Kommt keine Antwort, wiederhole den Aufruf mit derselben `step`. Er wirkt nur einmal. Mit einer neuen `step` wäre es ein neuer Auftrag.

### Buchen

Jetzt steht der Eintrag `credit` mit `seq` 2 im Protokoll. Erst jetzt buchst du:

- Verrechnung mit der anderen Bank: −12,50 SOK. Sie schuldet dir das Geld.
- Konto MERO000001: +12,50 SOK.

Buche beim **Lesen des Eintrags**, nicht nach deinem Aufruf. Dann ist es gleich, ob deine App abstürzt, ob die Antwort verloren geht oder ob ein Mensch in µLink auf „Gutschreiben“ gedrückt hat. Buchung und neuer Lesestand gehören in **eine** Datenbanktransaktion:

```sql
BEGIN IMMEDIATE;
-- schluessel ist UNIQUE. Gibt es ihn schon, ist der Eintrag gebucht.
INSERT INTO buchung (schluessel, zeit, text) VALUES ('de0258bb-94a1-4ad2-ba1c-329052217ef8:2', 1798486485, 'Hafengebühr');
INSERT INTO posten (buchung, konto, waehrung, betrag) VALUES (last_insert_rowid(), 'verrechnung:hafenbank-sorben', 'SOK', -1250);
INSERT INTO posten (buchung, konto, waehrung, betrag) SELECT MAX(nr), 'MERO000001', 'SOK', 1250 FROM buchung;
UPDATE vorgang SET seq = 2 WHERE id = 'de0258bb-94a1-4ad2-ba1c-329052217ef8';
COMMIT;
```

Beträge stehen als ganze Cent in der Datenbank. Rechne nie mit Kommazahlen.

### Ablehnen

Passt etwas nicht, lehnst du ab. Der Grund geht an den Zahler. Verrate darin nichts über Konten anderer.

```sh
curl "${API}cases/81c1a0c6-6a3c-4c39-9d4e-6d3c5d3f0a02/actions" \
  -H "Authorization: Bearer $SCHLUESSEL" -H "Content-Type: application/json" \
  -d '{"action": "reject", "party": "mn_72cjm3neypgme6zj7nyqppg44z2awdqg.f3cekzfetvd3hodx", "seq": 1, "step": "2f0a5a9e-6f0e-4a86-9a3e-0f3d1f7a5b12", "data": {"reason": "Dieses Konto gibt es hier nicht."}}'
```

Antwort mit Status 201:

```json
{
  "id": "81c1a0c6-6a3c-4c39-9d4e-6d3c5d3f0a02",
  "status": "rejected",
  "statusTitle": "Bank des Empfängers lehnt ab",
  "final": true,
  "seq": 2,
  "…": "…"
}
```

Damit ist die Zahlung beendet. Du buchst nichts.

### Den Ablauf festlegen

Starte ihn jede Minute mit einem Cronjob:

1. Schicke Aufträge noch einmal, auf die du keine Antwort hast.
2. Hole `stream` ab der letzten Nummer.
3. Lies jeden genannten Vorgang. `cases/<UUID>&after=<seq>` liefert nur neue Einträge.
4. Buche neue Einträge und speichere das neue `seq` in derselben Transaktion.
5. Entscheide, was offen ist.
6. Speichere erst jetzt die Nummer der letzten Meldung.

Sieh außerdem einmal am Tag alle offenen Vorgänge mit `cases&open=1&limit=200` durch. Nennt die Antwort `nextOffset`, geht es dort mit `&offset=` weiter. Alte Meldungen löscht der Server irgendwann.

Mit einem Webhook geht es schneller. Prüfe seine Unterschrift und starte dann denselben Ablauf. Lies nichts anderes aus ihm. Ein fertiges Stück Code steht in [ENTWICKLER.md](ENTWICKLER.md#eigenes-programm-an-der-schnittstelle), ein Prüfwert in [Kapitel 10](../spec/10-anwendungen.md), Abschnitt 7.

## Schritt 2: Geld senden

### Wer darf eine Überweisung eröffnen?

Im Protokoll eröffnet der **Zahler** die Überweisung, nicht die Bank. Deshalb steht in `party` die `id` deines Kunden. Trotzdem genügt der Zugang deiner Bank. Eine Vollmacht des Kunden brauchst du nicht.

Das gilt nur unter diesen Bedingungen:

- Die Konten führt in deinem Staat eine eigene Bank-App.
- `payerBank` ist deine Bank, und sie steht in µLink unter „Banken und Währung“.
- Der Zahler gehört zu deinem Staat.

Umgekehrt nimmt µLink solche Überweisungen nur noch von deiner App an. Versucht es ein Kunde in der Oberfläche oder mit einem eigenen Programm, verweist ihn µLink an die Adresse der App.

Der Kunde bekommt eine Mitteilung. Im Protokoll steht als Handelnde deine Bank, etwa „Hafenbank Merow (Bank-App)“. Alles andere darf dein Zugang nicht für ihn tun. Ein `cancel` zum Beispiel schickt nur der Kunde selbst. Willst du eine Zahlung anhalten, die noch auf `submitted` steht, nimmst du `decline`.

### Erst vormerken, dann senden

1. Prüfe, ob das Konto reicht. Ziehe ab, was schon vorgemerkt ist.
2. Speichere in **einer** Transaktion die Vormerkung und den Auftrag samt neuer `step`.
3. Schicke den Auftrag.

Gib jeder Zahlung einen eindeutigen Titel. Daran erkennst du deinen Vorgang wieder, wenn die Antwort verloren ging.

```sh
curl "${API}cases" \
  -H "Authorization: Bearer $SCHLUESSEL" -H "Content-Type: application/json" \
  -d '{
    "type": "payment.transfer",
    "party": "mn_72cjm3neypgme6zj7nyqppg44z2awdqg.lnh2yr6wh7w7dwro",
    "title": "Überweisung 3F2A9C01B7D4",
    "parties": {
      "payerBank": ["hafenbank.merow@merow.example"],
      "payeeBank": ["hafenbank.sorben@sorben.example"],
      "payee": ["milan.horn@sorben.example"]
    },
    "data": {
      "amount": {"amount": "20.00", "currency": "MER", "issuer": "mn_72cjm3neypgme6zj7nyqppg44z2awdqg"},
      "payerAccount": "MERO000001",
      "payeeAccount": "SORB000001",
      "purpose": "Netze"
    },
    "step": "3f2a9c01-b7d4-4e7b-8a51-90c4f1d2e633"
  }'
```

Antwort mit Status 201:

```json
{
  "id": "5b7e3f10-2c64-4f0e-9a7b-c0a1de2f7703",
  "title": "Überweisung 3F2A9C01B7D4",
  "status": "submitted",
  "final": false,
  "seq": 1,
  "host": "mn_4kcim4verat72qbgwui7k2myqx2jnxzi",
  "pending": null,
  "…": "…"
}
```

`submitted` heißt: Die Zahlung steht im Protokoll der anderen Seite, aber noch hat niemand gutgeschrieben. Gebucht ist nichts, die Vormerkung bleibt.

Antwortet der andere Server nicht sofort, steht dein Auftrag unter `pending`, und `seq` ist noch 0. Auch dann bleibt die Vormerkung.

### Die Antwort lesen

Hat die andere Bank gutgeschrieben, meldet `stream` den Vorgang. Du liest ihn und findest den Eintrag `credit`:

```sh
curl "${API}cases/5b7e3f10-2c64-4f0e-9a7b-c0a1de2f7703&after=1" -H "Authorization: Bearer $SCHLUESSEL"
```

Antwort mit Status 200:

```json
{
  "id": "5b7e3f10-2c64-4f0e-9a7b-c0a1de2f7703",
  "status": "completed",
  "final": true,
  "seq": 2,
  "pending": null,
  "entries": [
    {
      "seq": 2,
      "action": "credit",
      "party": "mn_4kcim4verat72qbgwui7k2myqx2jnxzi.g72jy5ozjndda4dx",
      "actor": {"name": "Bank-App", "automated": true},
      "data": {},
      "status": "completed",
      "time": "2026-12-28T19:37:14Z"
    }
  ],
  "…": "…"
}
```

Jetzt endet die Vormerkung, und du buchst: Konto MERO000001 −20,00 MER, Verrechnung mit der anderen Bank +20,00 MER.

Hat ihr Server den Auftrag abgelehnt, kommt die Meldung `case.rejected`. Am Vorgang steht dann `_rejected` und der Grund:

```sh
curl "${API}cases/9d0c2a55-7f1b-4d0a-8c3e-1b2f3a4c5d04" -H "Authorization: Bearer $SCHLUESSEL"
```

Antwort mit Status 200:

```json
{
  "id": "9d0c2a55-7f1b-4d0a-8c3e-1b2f3a4c5d04",
  "status": "_rejected",
  "statusTitle": "Nicht angenommen",
  "final": true,
  "seq": 0,
  "data": {
    "amount": {"amount": "0", "currency": "MER", "issuer": "mn_72cjm3neypgme6zj7nyqppg44z2awdqg"},
    "payerAccount": "MERO000001",
    "payeeAccount": "SORB000001",
    "purpose": "Netze",
    "_error": "Der Betrag muss größer als null sein."
  },
  "…": "…"
}
```

Die Vormerkung endet, gebucht wird nichts. Dasselbe gilt für `reject`, `decline` und `cancel`.

**Antwortet die andere Seite nicht, bleibt die Vormerkung.** Du weißt nicht, ob sie schon gutgeschrieben hat. µLink versucht es weiter. Will der Kunde nicht warten, rufe `POST cases/<UUID>/withdraw` auf. Auch dann endet die Vormerkung erst, wenn der Vorgang `_rejected` zeigt.

### Wenn jemand aus einem anderen Staat ein Konto bei dir hat

Dann eröffnet ein fremder Staat eine Zahlung zulasten deines Kontos. Er behauptet nur, dass der Zahler das will. Deine Bank entscheidet:

1. Gehört `payerAccount` dem `payer`? Reicht das Geld?
2. Wenn ja: vormerken, dann `authorize` schicken.
3. Wenn nein: `decline` mit `reason`.

```sh
curl "${API}cases/c3a8e1d4-0b6f-4b57-b1f9-5e6d7c8b9a05/actions" \
  -H "Authorization: Bearer $SCHLUESSEL" -H "Content-Type: application/json" \
  -d '{"action": "authorize", "party": "mn_72cjm3neypgme6zj7nyqppg44z2awdqg.f3cekzfetvd3hodx", "seq": 1, "step": "2f0a5a9e-6f0e-4a86-9a3e-0f3d1f7a5b13", "data": {}}'
```

Antwort mit Status 201:

```json
{
  "id": "c3a8e1d4-0b6f-4b57-b1f9-5e6d7c8b9a05",
  "status": "authorized",
  "statusTitle": "Freigegeben",
  "final": false,
  "seq": 2,
  "…": "…"
}
```

Belaste nie ein Konto, nur weil ein `credit` im Protokoll steht. Prüfe immer zuerst: War der Zahler aus deinem Staat, oder hat deine Bank `authorize` geschickt? Sonst buchst du nichts und fragst nach.

## Schritt 3: Schulden ausgleichen

Die Bank mit der Schuld schlägt vor, die Bank mit der Forderung stimmt zu. Prüfe einen Vorschlag zweimal gegen dein eigenes Verrechnungskonto: wenn er kommt und direkt vor `confirm`. Merke den Betrag dabei vor, sonst bestätigst du zwei Vorschläge über dieselbe Forderung.

```sh
curl "${API}cases/e7f1b2c3-4d5e-4f60-8a7b-6c5d4e3f2a06/actions" \
  -H "Authorization: Bearer $SCHLUESSEL" -H "Content-Type: application/json" \
  -d '{"action": "confirm", "party": "mn_72cjm3neypgme6zj7nyqppg44z2awdqg.f3cekzfetvd3hodx", "seq": 1, "step": "2f0a5a9e-6f0e-4a86-9a3e-0f3d1f7a5b14", "data": {}}'
```

Antwort mit Status 201:

```json
{
  "id": "e7f1b2c3-4d5e-4f60-8a7b-6c5d4e3f2a06",
  "status": "settled",
  "statusTitle": "Ausgeglichen",
  "final": true,
  "seq": 2,
  "…": "…"
}
```

| `method` | Was es heißt | Wer entscheidet |
| --- | --- | --- |
| `reserve` | Du bekommst Geld derselben Währung. | Deine App, wenn der andere Staat die Währung selbst herausgibt. Sonst ein Mensch. |
| `exchange` | Du bekommst `counterAmount` in einer anderen Währung. | Ein Mensch. Passt der Kurs? |
| `waiver` | Du verzichtest. | Ein Mensch. |

Schuldet deine Bank etwas, eröffnest du den Ausgleich selbst. `type` ist `payment.settlement`, `party` deine Bank, unter `parties` steht nur `creditorBank`. `data` enthält `amount` und `method`, bei `exchange` auch `counterAmount`.

## Schritt 4: Konten für Leute aus anderen Staaten

Dein Zugang braucht dafür zusätzlich die Befugnis `bank.account.*` und das Thema `case.bank.account`.

Jemand beantragt ein Konto mit `bank.account`. Du antwortest mit `approve` und der Kontonummer. Lege das Konto in deinem Buch an, wenn der Eintrag da ist.

```sh
curl "${API}cases/0a1b2c3d-5e6f-4a7b-8c9d-0e1f2a3b4c07/actions" \
  -H "Authorization: Bearer $SCHLUESSEL" -H "Content-Type: application/json" \
  -d '{"action": "approve", "party": "mn_72cjm3neypgme6zj7nyqppg44z2awdqg.f3cekzfetvd3hodx", "seq": 1, "step": "2f0a5a9e-6f0e-4a86-9a3e-0f3d1f7a5b15", "data": {"accountNumber": "MERO000002"}}'
```

Antwort mit Status 201:

```json
{
  "id": "0a1b2c3d-5e6f-4a7b-8c9d-0e1f2a3b4c07",
  "status": "active",
  "seq": 2,
  "data": {"accountKind": "current", "currency": "MER", "purpose": "Handel", "accountNumber": "MERO000002"},
  "…": "…"
}
```

Einen Kontoauszug fordert der Kunde mit `requestStatement` an, du antwortest mit `statement`. Der Aufbau steht in [Kapitel 08](../spec/08-wirtschaft.md), Abschnitt 7.

Schließen kann das Konto nur deine Bank, mit `close`. µLink weiß nicht, ob es leer ist. Versucht es der Kunde, lehnt µLink mit `conflict` ab und verweist ihn an dich.

## Was muss ich buchen, wann?

Plus heißt: Deine Bank schuldet das Geld. Ein Kundenkonto ist also im Plus, wenn der Kunde Geld hat. Die Verrechnung ist im Minus, wenn die andere Bank dir etwas schuldet. Jede Buchung ergibt zusammen 0.

| Was geschieht | Vormerkung | Buchung |
| --- | --- | --- |
| Du willst senden, noch vor `open` | Konto des Zahlers | – |
| `open` kommt bei dir an | – | – |
| Du willst `credit` schicken | Eingang zählt zum Limit | – |
| Eintrag `credit`, du bist `payeeBank` | endet | Verrechnung mit `payerBank` − / Konto von `payee` + |
| Eintrag `credit`, du bist `payerBank`, von dir gewollt | endet | Konto von `payer` − / Verrechnung mit `payeeBank` + |
| Eintrag `credit`, du bist `payerBank`, von dir **nicht** gewollt | – | keine. Nachfragen. |
| Eintrag `credit`, du bist beides | endet | Konto von `payer` − / Konto von `payee` + |
| Du willst `authorize` schicken | Konto des Zahlers | – |
| Eintrag `authorize` | bleibt | – |
| `reject`, `decline`, `cancel` oder `_rejected` | endet | – |
| Die andere Seite antwortet nicht | bleibt | – |
| Ausgleich vorgeschlagen, deine Bank schuldet | Verrechnung | – |
| Du willst `confirm` schicken | Verrechnung | – |
| Eintrag `confirm`, deine Bank hat die Schuld | endet | Verrechnung − / Reserve + |
| Eintrag `confirm`, deine Bank hat die Forderung | endet | Verrechnung + / Reserve − |
| `refuse`, `withdraw` | endet | – |
| `approve` für ein Konto | – | keine. Konto anlegen. |

„Reserve“ ist dein Bestand an Geld, im Minus wie eine Kasse. Bei `waiver` tritt dein Ergebniskonto an seine Stelle. Bei `exchange` buchst du zwei Währungen: die Schuld in der einen, den Gegenwert in der anderen, beide gegen ein Tauschkonto.

**Umtausch** ist deine Sache. Zahlt jemand in einer fremden Währung, tauschst du vorher in deinem Buch. Im Vorgang steht nur, was ankommt. Runde beim Tausch zugunsten der Bank. Prüfe, dass Hin- und Rücktausch nie einen Gewinn ergibt.

## Typische Fehler

- **Nach dem Aufruf buchen statt nach dem Eintrag.** Geht die Antwort verloren, fehlt die Buchung. Oder sie steht doppelt da.
- **Lesestand und Buchung getrennt speichern.** Stürzt die App dazwischen ab, bucht sie doppelt oder gar nicht.
- **Bei einem Fehler die Vormerkung lösen.** Keine Antwort, Status 5xx und Status 429 heißen: später noch einmal. Mit einer Ablehnung ist nur **dieser** Versuch gescheitert. Ein früherer kann angekommen sein. Suche den Vorgang zuerst am Titel, mit `cases&q=`.
- **Bei der Wiederholung eine neue `step` nehmen.** Dann zahlt der Kunde zweimal.
- **Eine abgelehnte Zahlung mit derselben `step` neu schicken.** Nach `_rejected` eröffnet µLink dafür einen zweiten Vorgang. Merke dir, dass der Auftrag beendet ist.
- **Nur das Kürzel der Währung vergleichen.** Der Herausgeber gehört dazu.
- **Mit Kommazahlen rechnen.** `0.1 + 0.2` ist dort nicht `0.3`.
- **Limit je Bank statt je Staat.** Ein Staat kann beliebig viele Banken anmelden.
- **Dem Webhook glauben.** Er ist nur die Klingel.
- **Zwei Läufe gleichzeitig ohne Sperre.** Bei SQLite hilft `BEGIN IMMEDIATE`. Bei MySQL sperrst du die Konten mit `SELECT … FOR UPDATE`. Der eindeutige Schlüssel aus `case` und `seq` bleibt trotzdem nötig.
- **Ein altes `seq` mitschicken.** So sieht die Antwort aus. Lies den Vorgang neu und entscheide noch einmal:

```sh
curl "${API}cases/de0258bb-94a1-4ad2-ba1c-329052217ef8/actions" \
  -H "Authorization: Bearer $SCHLUESSEL" -H "Content-Type: application/json" \
  -d '{"action": "credit", "party": "mn_72cjm3neypgme6zj7nyqppg44z2awdqg.f3cekzfetvd3hodx", "seq": 1, "step": "2f0a5a9e-6f0e-4a86-9a3e-0f3d1f7a5b16", "data": {}}'
```

Antwort mit Status 422:

```json
{
  "error": {
    "code": "invalid_data",
    "message": "Der Vorgang hat sich inzwischen geändert. Bitte prüfe den neuen Stand und wiederhole die Aktion.",
    "temporary": false
  }
}
```

## Wovor dich das Protokoll schützt und wovor nicht

**Davor schützt es:**

- Niemand kann im Namen eines anderen Staates schreiben. Jeder Schritt ist unterschrieben.
- Niemand kann einen Eintrag nachträglich ändern, ohne dass es auffällt. Beide Seiten können ihn beweisen.
- Eine doppelt zugestellte Nachricht wirkt nur einmal.
- Kein fremder Staat kann ein Konto bei dir belasten, solange deine App die Prüfung aus Schritt 2 einhält.

**Davor schützt es nicht:**

- **Ein Staat kann sein eigenes Geld vermehren.** Er gibt es heraus. Ob es etwas wert ist, entscheidest du mit deinem Kurs und deinem Limit.
- **Ein Staat kann Schulden machen und verschwinden.** Dann fehlt dir höchstens das Limit. Es verhindert den Schaden nicht, es begrenzt ihn. Setze es nur so hoch, wie du verlieren kannst, und fang klein an.
- **Ein Staat kann über seine Bürger lügen.** Kommt eine Zahlung angeblich von einer Figur dort, weißt du nur, dass ihr Staat das sagt.
- **Die andere Bank kann behaupten, sie habe gutgeschrieben, und es nicht tun.** Du hast dann den unterschriebenen Eintrag als Beweis. Das Geld holt er nicht zurück.
- **`reserve` ist ein Versprechen.** Ob die andere Bank das Geld wirklich übergibt, kann das Protokoll nicht sehen.
- **Wer deinen Zugangsschlüssel hat, handelt als deine Bank.** Lege ihn nicht in den Webordner. Widerrufe ihn unter „Anwendungen“, wenn du unsicher bist.
- **Ein zweiter Zugang deiner Bank handelt an deiner App vorbei.** Kunden kann µLink aufhalten, ein anderes Programm mit den Befugnissen deiner Bank nicht. Deine App hat dann nichts vorgemerkt, und die andere Bank schreibt vielleicht sofort gut. Buche das trotzdem, denn deine Bank schuldet das Geld. Lass dir einen Hinweis anzeigen und kläre ihn.
- **Deine App prüft erst nach dem Eintrag.** Der Server deines Staates nimmt ein `open` an, bevor deine App es sieht. Deshalb lehnst du mit `reject` oder `decline` ab und nicht mit einem Fehlerkürzel.
- **Eine alte Datensicherung kennt neue Buchungen nicht.** Sichere das Kontobuch oft. Vergleiche nach dem Einspielen die offenen und die letzten Vorgänge.

Vergleiche ab und zu die Verrechnungskonten mit der anderen Bank. Beide Stände müssen gleich groß sein, mit umgekehrtem Vorzeichen. Eine unterwegs befindliche Zahlung darf kurz fehlen.

## Weg B: Das Protokoll selbst sprechen

Dann bist du selbst der Server deines Staates. Du brauchst:

1. den Pflichtkern aus [Kapitel 01](../spec/01-grundlagen.md) bis [04](../spec/04-nachrichten.md): Schlüssel, Profil, Verbindung, Nachrichten
2. Vorgänge aus [Kapitel 05](../spec/05-vorgaenge.md)
3. aus [Kapitel 08](../spec/08-wirtschaft.md), Abschnitt 11, den Teil „Nur Zahlungsverkehr“

Alles, was hier über Buchen, Vormerken und Limits steht, gilt genauso. Dazu kommt eine Pflicht: Du führst das Protokoll, wenn deine Bank Geld empfängt. Dann prüfst du **vor** dem Eintrag und lehnst `open` mit dem passenden Fehlerkürzel ab.

Ob deine Umsetzung passt, prüft der [Kompatibilitätstest](../conformance/README.md#nur-zahlungsverkehr):

```
node conformance/pruefen.mjs server <Adresse des Staates> --stufe vorgaenge,zahlung
```

Von Handel, Rechnungen und Krediten verlangt er dabei nichts.
