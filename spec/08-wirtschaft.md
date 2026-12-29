# 08 Wirtschaft

Dieses Kapitel beschreibt Handel, Rechnungen, Zahlungen, Konten und Kredite zwischen Staaten. Es genügt, um eine eigene Spielwelt anzubinden, auch ohne die Software dieses Projekts.

Aufbau und Felder stehen in [`types/`](types), eine lesbare Übersicht in [Kapitel 12](12-vorgangsarten.md). Hier steht, was die Felder bedeuten, wie gerechnet wird und was jede Seite tun MUSS.

## 1. Grundsätze

**Jeder Staat führt seine eigenen Bücher.** Kein Staat bucht in einem anderen. Gemeinsam ist nur das Protokoll des Vorgangs. Aus ihm leitet jede Seite ab, was sie selbst bucht.

**Es gibt keine Mindesttiefe.** Ein Staat kann alles von Hand führen, etwa in einem Forum. Ein anderer kann Konten, Lager und Betriebe vollständig berechnen. Beide handeln über dieselben Vorgangsarten. Niemand MUSS ein Kontobuch oder ein Lager haben.

**Der Protokollführer prüft.** Vor jedem Eintrag prüft er die Regeln dieses Kapitels, so weit seine Bücher das zulassen. Führt er keine Konten, entscheidet bei ihm ein Mensch.

**Jeder prüft für seine eigenen Bücher.** Auch wer das Protokoll nicht führt, prüft selbst, bevor er etwas bucht (Abschnitt 1.3). Dass der Protokollführer einen Eintrag aufgenommen hat, genügt nie.

**Erst der Eintrag zählt.** Geld und Ware bewegen sich mit dem Eintrag im Protokoll, nicht mit dem Absenden eines Schritts.

### 1.1 Genau einmal buchen

Nachrichten können doppelt kommen, und Antworten können verloren gehen (Kapitel 04). Deshalb gilt für jede Buchung:

1. Ein Staat bucht, wenn er den Eintrag in seine Akte übernimmt, in derselben Datenbanktransaktion.
2. Er verbindet die Buchung mit `case` und `seq` des Eintrags. Derselbe Eintrag DARF NICHT zweimal buchen.
3. Braucht ein eigener Schritt Deckung, SOLL er den Betrag beim Absenden vormerken. Vorgemerktes Geld ist nicht mehr verfügbar, aber noch nicht gebucht.
4. Wird der Schritt abgelehnt oder zurückgezogen, MUSS die Vormerkung enden.
5. Ist die Gegenseite nicht erreichbar, bleibt die Vormerkung, bis eine Antwort da ist.

### 1.2 Fähigkeiten

Ein Staat nennt jede Vorgangsart, die er anbietet, als eigene Fähigkeit im Profil (Kapitel 03). Er KANN eine Auswahl anbieten, etwa nur `trade.order` und `trade.invoice`. Anbieten heißt: Er nimmt solche Vorgänge an, wenn andere sie eröffnen. Sind seine Teilnehmer nur Kunden fremder Banken, braucht er `bank.account` und `bank.loan` nicht zu nennen. Die Fähigkeit `wisim` heißt, dass das Fachmodul Wirtschaft eingeschaltet ist. Sie ist nur ein Hinweis.

**`bank.accounts`** heißt: In diesem Staat gibt es für die Teilnehmer ein Kontobuch. Ob µLink es führt oder eine eigene Bank-App, ist für Partner gleich. Wer dort zahlt, dessen Konto wird belastet. Ein Staat mit Kontobuch SOLL sie nennen. Partner erkennen daran, ob eine Meldung Geld ersetzen darf (Abschnitt 4.1). Fehlt die Angabe, gilt der Staat als Staat ohne Konten.

### 1.3 Prüfung bei den Beteiligten

Der Protokollführer kann sich irren oder betrügen. Bewegt ein Eintrag Geld, Ware oder Schulden in den eigenen Büchern, MUSS ein Beteiligter vorher selbst prüfen:

| Eintrag | Prüfung | Sonst |
| --- | --- | --- |
| `payment.transfer/credit` | Die Bank des Zahlers belastet ein Konto nur, wenn es bei ihr geführt wird und `payer` gehört. | Das Konto bleibt unberührt. |
| `payment.transfer/credit` | Nur im Staat der Bank des Zahlers: Er hat die Zahlung selbst gewollt. Er ist der Staat des Zahlers und hat `open` gesendet, oder er hat mit `authorize` freigegeben (Abschnitt 5.3). | `invalid_transition` |
| `bank.loan/disburse` | Der Plan ergibt sich aus dem Angebot (Abschnitt 8.3). Der Kunde rechnet ihn nach. | `invalid_data` |
| `bank.loan/disburse` mit `payoutPayment` | Diese Überweisung kam von der Bank, ging an den Kunden, nennt den Kredit und hat dessen Betrag. Sie ist gutgeschrieben, also nicht abgelehnt oder zurückgezogen. | `invalid_data` |
| `trade.order/ship`, `receive` | Es gelten die Regeln aus den Abschnitten 3.3 und 3.4. | wie dort |

Ist ein Eintrag unzulässig, bucht der Beteiligte nichts davon. Er lehnt ihn mit dem genannten Kürzel ab, hält den Vorgang an (Kapitel 05, Abschnitt 10) und sagt seinen Betreibern, was nicht stimmt. Eine halbe Buchung DARF es NICHT geben.

Fehlt für die Prüfung noch etwas, lautet die Antwort `unavailable`. So ist es, wenn die Überweisung zu einer Auszahlung noch läuft oder nach einer Rücksicherung fehlt. Der Eintrag kommt dann später noch einmal.

**Zulässig, aber auffällig.** Manches ist erlaubt und trotzdem ein Fall für einen Menschen, etwa ein gemeldeter Eingang über dem Verrechnungslimit. Dann SOLL die Software nicht selbst buchen, sondern den Eintrag übernehmen und den Betrag einer Person der Bank vorlegen. Ein Eingang DARF dabei NICHT verloren gehen.

**Kein Grund zum Anhalten** sind Fehler in einer Rechnung oder einem Angebot. Beides bewegt noch nichts. Der Empfänger prüft es, bevor er zahlt oder annimmt (Abschnitte 4 und 8.1).

**Eigene Daten gehen vor.** Der Käufer schreibt die Positionen einer Bestellung. Nennt er ein Angebot (`offer`), nimmt der Verkäufer Ware, Warengruppe und die Angabe, ob es ein Dienst ist, aus seinem eigenen Angebot. Dasselbe gilt für Waren, die er in seinem Katalog findet. Passen `product` oder `origin` nicht zum genannten Angebot, lehnt er mit `invalid_data` ab. Kennt er das Angebot nicht oder nicht mehr, gilt die Position wie ohne `offer`. Gebunden ist er ohnehin erst mit seiner Bestätigung. Sonst verließe eine andere Ware das Lager, oder eine Sanktion gegen eine Warengruppe ließe sich umgehen.

## 2. Zahlen

### 2.1 Beträge und Mengen

Alle Zahlen mit Nachkommastellen sind Zeichenketten (Kapitel 01, Abschnitt 7). Eine Umsetzung MUSS exakt rechnen und DARF NICHT mit Gleitkommazahlen rechnen. `"12.5"` und `"12.50"` sind gleich.

Eine Währung ist das Paar aus `currency` und `issuer`. Zwei Staaten können beide einen „TAL“ haben. Es sind trotzdem verschiedene Währungen.

### 2.2 Runden

`decimals` nennt die Nachkommastellen, auf die gerundet wurde. Es steht im Vorgang, damit beide Seiten zum selben Ergebnis kommen. Fehlt es in einem Schritt, gilt der letzte Wert aus der Akte. Steht auch dort keiner, gilt 2.

Gerundet wird kaufmännisch: Ab einer 5 an der nächsten Stelle geht es vom Nullpunkt weg. Aus `41.625` wird `41.63`.

Gerundet wird **nur** an den genannten Stellen. Zwischenergebnisse bleiben genau.

### 2.3 Summen von Bestellung und Rechnung

1. Zeile: `quantity` mal `unitPrice.amount`, auf `decimals` gerundet.
2. `netTotal`: Summe der gerundeten Zeilen.
3. Steuer, nur bei Rechnungen: Für jeden Steuersatz werden die gerundeten Zeilen mit diesem Satz addiert. Das ist `base`. `amount` ist `base` mal `rate` durch 100, auf `decimals` gerundet.
4. `taxTotal`: Summe aller `amount`.
5. `total`: `netTotal` plus `taxTotal`.

Alle Preise eines Vorgangs MÜSSEN dieselbe Währung haben.

**Beispiel.** 500 Kisten zu 2,40 mit 19 % und 12,5 Liter zu 3,33 mit 7 %:

| Schritt | Rechnung | Ergebnis |
| --- | --- | --- |
| Zeile 1 | 500 × 2,40 | 1200,00 |
| Zeile 2 | 12,5 × 3,33 = 41,625 | 41,63 |
| `netTotal` | 1200,00 + 41,63 | 1241,63 |
| Steuer 19 % | 1200,00 × 0,19 | 228,00 |
| Steuer 7 % | 41,63 × 0,07 = 2,9141 | 2,91 |
| `taxTotal` | 228,00 + 2,91 | 230,91 |
| `total` | 1241,63 + 230,91 | 1472,54 |

Die Beispiele in diesem Kapitel zeigen von einem Schritt nur `type`, `action` und `data`. Alles andere beschreibt [Kapitel 05](05-vorgaenge.md), Abschnitt 3.

## 3. Bestellung: `trade.order`

Der Käufer (`buyer`) eröffnet. Der Staat des Verkäufers (`seller`) führt das Protokoll.

```json
{
  "type": "trade.order",
  "action": "open",
  "data": {
    "items": [
      {
        "name": "Bier",
        "quantity": "500",
        "unit": "Kiste",
        "unitPrice": { "amount": "2.40", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
        "category": "beverages",
        "product": "bier",
        "origin": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq"
      }
    ],
    "decimals": 2,
    "netTotal": { "amount": "1200.00", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
    "requestedDelivery": "2027-02-01",
    "partialDelivery": true
  }
}
```

### 3.1 Positionen

Die Position ist die Nummer der Zeile in `items`. Die erste ist 1. Steht dieselbe Position mehrmals in `shipped`, `received` oder `claimed`, zählt die Summe.

| Spalte | Regel |
| --- | --- |
| `quantity` | Größer als 0 |
| `unitPrice` | Preis ohne Steuer. In `open` freiwillig: Fehlt er, ist die Bestellung eine Anfrage. In `quote` Pflicht. |
| `product` | Kennung der Ware beim Herkunftsstaat. `product` und `origin` zusammen SOLLEN eine Ware weltweit bezeichnen. |
| `origin` | Kennung des Herkunftsstaats. Fehlt sie, gilt der Staat des Verkäufers. |
| `category` | Warengruppe, siehe Abschnitt 9.1. Fehlt sie, gilt `other`. |
| `service` | `true` bei Diensten. Sie haben kein Lager. |
| `offer` | Kennung aus der Preisliste (Abschnitt 10.1) |

`netTotal` steht nur da, wenn jede Zeile einen Preis hat. Stimmt die Summe nicht, lehnt der Protokollführer mit `invalid_data` ab.

### 3.2 Bis zur Bestätigung

- `quote` ist ein Angebot des Verkäufers. Es ersetzt alle Positionen und Preise. Er KANN es erneuern, solange der Käufer nicht angenommen hat.
- `accept` nimmt das letzte Angebot an. Ist `validUntil` vorbei, lehnt der Protokollführer mit `invalid_transition` ab. Der genannte Tag gehört noch dazu.
- `confirm` bestätigt die Bestellung so, wie sie ist. Fehlt ein Preis, SOLL der Verkäufer stattdessen ein Angebot machen.
- `refuse` und `cancel` beenden den Vorgang. Nach dem ersten Versand gibt es keinen Storno mehr.

Ab `confirmed` ist die Bestellung verbindlich. Der Verkäufer SOLL die Ware vormerken, wenn er ein Lager führt.

### 3.3 Versand

Jeder Versand ist ein `ship` mit eigenem Lieferschein:

```json
{
  "type": "trade.order",
  "action": "ship",
  "data": {
    "deliveryNote": "LS-00017",
    "shipped": [{ "position": 1, "quantity": "300" }],
    "carrier": "Postkutsche",
    "expectedArrival": "2027-01-25"
  }
}
```

Der Protokollführer prüft:

1. `deliveryNote` gibt es in diesem Vorgang noch nicht. Sonst `conflict`.
2. Jede Position gibt es, und jede Menge ist größer als 0. Sonst `invalid_data`.
3. Keine Menge ist größer als die offene Menge. Sonst `invalid_data`.
4. Ist `partialDelivery` `false`, MUSS die erste Lieferung alle offenen Mengen enthalten. Sonst `invalid_data`. Fehlt das Feld, sind Teillieferungen erlaubt.

Führt der Verkäufer ein Lager, geht die Ware mit diesem Eintrag ab. Reicht der Bestand nicht, lehnt er seinen eigenen Schritt mit `insufficient_stock` ab.

### 3.4 Eingang

Der Käufer bestätigt jeden Lieferschein einmal mit `receive`. Er nennt, was wirklich ankam:

```json
{
  "type": "trade.order",
  "action": "receive",
  "data": {
    "deliveryNote": "LS-00017",
    "received": [{ "position": 1, "quantity": "298" }],
    "receiptNote": "Zwei Kisten zerbrochen"
  }
}
```

- Den Lieferschein MUSS es geben. Sonst `invalid_data`. Ist er schon bestätigt, folgt `conflict`.
- `received` DARF je Position NICHT größer sein als `shipped` und nicht negativ. Sonst `invalid_data`.
- 0 ist erlaubt: Von dieser Position kam nichts an. Eine Position, die fehlt, zählt ebenfalls als 0.
- `receive` ist `concurrent` (Kapitel 05). Es bleibt möglich, während der Verkäufer schon die nächste Lieferung schickt.

Führt der Käufer ein Lager, kommt die Ware mit diesem Eintrag an. Zölle entstehen ebenfalls jetzt (Abschnitt 9).

### 3.5 Offene Menge

Beide Seiten berechnen sie je Position aus den Einträgen:

```text
offen = bestellt + Ersatz + gefehlt − versandt     (nie kleiner als 0)
```

- `gefehlt` ist bei jedem bestätigten Lieferschein `shipped` minus `received`.
- `Ersatz` ist die Menge aus `claimed`, wenn der Verkäufer sie mit `replacement` zusagt.

Im Beispiel sind nach dem Eingang 500 + 0 + 2 − 300 = 202 Kisten offen.

### 3.6 Reklamation

Der Käufer meldet Mängel mit `claim`. `claimed` nennt je Position die mangelhafte Menge, höchstens so viel, wie insgesamt einging. Mehr oder eine negative Menge lehnt der Protokollführer mit `invalid_data` ab.

Es zählen nur die Angaben des letzten `claim`. Fehlt dort `claimed`, ist keine Menge genannt, auch wenn eine frühere Reklamation eine nannte. Deshalb stehen `claimed` und `claimFiles` in `clears`. Der Verkäufer antwortet mit `resolve`:

| `resolution` | Folge |
| --- | --- |
| `replacement` | Die Menge ist wieder offen und wird neu geliefert. |
| `refund` | Der Käufer schuldet diese Menge nicht. Ist sie schon berechnet oder bezahlt, gleicht der Verkäufer das aus: mit einer neuen Rechnung oder einer Überweisung zurück. |
| `rejected` | Nichts ändert sich. |

### 3.7 Abschluss

`complete` beendet die Bestellung. Beide Seiten können das. Solange ein Lieferschein aus den letzten 14 Tagen nicht bestätigt ist, lehnt der Protokollführer mit `invalid_transition` ab. Es zählt die `time` des Eintrags `ship`, verglichen mit der Zeit, zu der er `complete` einträgt. Beteiligte prüfen diese Frist nicht nach. Ein Programm SOLL erst einige Tage nach dem letzten Eingang selbst abschließen, damit Zeit für eine Reklamation bleibt.

Der Verkäufer DARF abschließen, bevor alles geliefert ist. Dann ist der Rest nicht mehr geschuldet.

Bestellung und Bezahlung sind zwei Vorgänge. Eine Bestellung kann abgeschlossen sein, obwohl die Rechnung noch offen ist.

## 4. Rechnung: `trade.invoice`

Der Aussteller (`issuer`) eröffnet, und sein Staat führt das Protokoll.

```json
{
  "type": "trade.invoice",
  "action": "open",
  "data": {
    "number": "RE-2027-00042",
    "order": "1f0c2a4e-6a0b-4c1d-9f57-0d3f7a1b2c3d",
    "invoiceDate": "2027-01-16",
    "dueDate": "2027-01-30",
    "items": [
      {
        "position": 1,
        "name": "Bier",
        "quantity": "500",
        "unit": "Kiste",
        "unitPrice": { "amount": "2.40", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
        "net": { "amount": "1200.00", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
        "taxRate": "19",
        "category": "beverages"
      },
      {
        "position": 2,
        "name": "Hopfensaft",
        "quantity": "12.5",
        "unit": "Liter",
        "unitPrice": { "amount": "3.33", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
        "net": { "amount": "41.63", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
        "taxRate": "7",
        "category": "food"
      }
    ],
    "decimals": 2,
    "netTotal": { "amount": "1241.63", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
    "taxes": [
      {
        "rate": "19",
        "base": { "amount": "1200.00", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
        "amount": { "amount": "228.00", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" }
      },
      {
        "rate": "7",
        "base": { "amount": "41.63", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
        "amount": { "amount": "2.91", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" }
      }
    ],
    "taxTotal": { "amount": "230.91", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
    "total": { "amount": "1472.54", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
    "payeeBank": { "id": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq.mbyfwqkgsmrxc2lb", "name": "Bank von Sorben", "address": "bank@sorben.example" },
    "payeeAccount": "BANK 9012 3456 78",
    "paymentReference": "RE-2027-00042"
  }
}
```

| Feld | Regel |
| --- | --- |
| `number` | Vergibt der Aussteller. Sie MUSS bei ihm eindeutig sein, auch gegenüber stornierten Rechnungen. |
| `order` | Kennung der Bestellung. Der Aussteller SOLL sie zusätzlich als `related` in den Schritt setzen. |
| `items.position` | Position in der Bestellung. Bei einer Rechnung zu einer Bestellung SOLL sie dastehen. |
| `taxes` | Eine Zeile je Steuersatz. Ein Satz von 0 KANN fehlen. |
| `payeeBank`, `payeeAccount` | Konto des Ausstellers. Fehlen sie, wird auf anderem Weg bezahlt. |
| `paymentReference` | Verwendungszweck für die Zahlung |

**Der Protokollführer prüft** vor `open`:

1. Alle Preise und Summen haben dieselbe Währung und stimmen nach Abschnitt 2.3. Sonst `invalid_data`.
2. Von diesem Aussteller gibt es noch keine Rechnung mit dieser `number`. Sonst `conflict`.

**Der Empfänger SOLL nachrechnen,** bevor er zahlt:

1. Alle Summen stimmen nach Abschnitt 2.3.
2. Von diesem Aussteller hat er noch keine andere Rechnung mit dieser `number`.
3. Die Bestellung gibt es, und beide Beteiligte sind dieselben.
4. Kein Preis ist höher als bestellt.
5. Über alle nicht stornierten Rechnungen zusammen ist nicht mehr berechnet als bestellt.

Eine Rechnung ohne Bestellung ist erlaubt. Dann entscheidet der Empfänger, ob er sie anerkennt.

Stimmt etwas nicht, erhebt er mit `dispute` Einspruch. Der Aussteller weist ihn mit `answerDispute` zurück oder storniert mit `cancel` und stellt eine neue Rechnung. Ändern lässt sich eine Rechnung nicht.

### 4.1 Bezahlen

Es gibt drei Wege. Der Aussteller MUSS alle drei verstehen.

**Überweisung über Banken.** Der Empfänger beauftragt einen Vorgang `payment.transfer` und nennt darin `invoice`. Ist das Geld gutgeschrieben, SOLL der Staat des Ausstellers die Rechnung selbst abgleichen: mit `confirmPayment` oder `confirmPartial` und der Kennung der Überweisung in `payment`.

**Melden und bestätigen.** Führt eine Seite keine Konten, meldet der Empfänger mit `reportPayment`, wie viel er gezahlt hat und auf welchem Weg. Der Aussteller prüft und bestätigt. Findet er das Geld nicht, antwortet er mit `rejectPayment`.

**Eine Meldung ist kein Geld.** Das Programm des Ausstellers schreibt eine bloß gemeldete Zahlung nur dann einem Konto gut, wenn das Geld auf keinem anderen Weg kommen kann:

- Führen beide Staaten Konten, nennt die Rechnung ein Konto beim Aussteller und bietet dessen Staat `payment.transfer` an, zählt nur die Überweisung. Eine Bestätigung ohne `payment` schließt dann die Rechnung, bucht aber nichts. Eine Automatik SOLL sie nicht senden und auf eine solche Meldung hin auch nicht liefern.
- Führt nur der Staat des Ausstellers Konten, DARF er eine bestätigte Meldung mit `method` `transfer` oder `other` über die Verrechnung gutschreiben. Es gilt das Limit aus Abschnitt 6.
- Führt der Zahler Konten, der Aussteller aber keine Überweisungen an, meldet der Zahler `transfer` erst, wenn sein eigenes Konto belastet ist.

**Ohne Meldung.** Der Aussteller DARF einen Eingang auch von sich aus bestätigen, etwa bei Barzahlung.

Gleicht der Aussteller eine Überweisung nicht von selbst ab, SOLL der Empfänger sie nach einer Stunde mit `reportPayment` und `payment` melden.

### 4.2 Teilzahlungen

```text
noch offen = total − Summe aller bestätigten receivedAmount
```

- `confirmPayment` ist nur richtig, wenn `receivedAmount` den offenen Betrag erreicht. Sonst `invalid_data`.
- `confirmPartial` ist nur richtig, wenn danach etwas offen bleibt. Sonst `invalid_data`.
- Beide MÜSSEN in der Währung der Rechnung und größer als 0 sein. Sonst `invalid_data`.
- **Eine Überweisung zählt einmal.** Sie bezahlt höchstens eine Rechnung oder einen Kredit. Nennt ein Schritt in `payment` eine Überweisung, die schon gezählt ist, lehnt der Protokollführer mit `conflict` ab, `details.field` ist `payment`. Gezählt ist sie, wenn ein Eintrag in einem der Vorgänge, deren Protokoll er führt, den Eingang bestätigt hat. Protokolle anderer Staaten zählen nicht. Sonst könnte ein Partner eine fremde Überweisung vorab verbrauchen. Nennt eine Bestätigung kein `payment`, zählt die zuvor gemeldete Überweisung.
- Hat das Programm des Zahlers für eine Meldung schon ein Konto belastet und nennt die Bestätigung einen kleineren Betrag, bucht es den Rest zurück. Bei `rejectPayment` bucht es alles zurück.
- Geht mehr ein als offen, bestätigt der Aussteller mit `confirmPayment` und erstattet den Rest.

## 5. Überweisung: `payment.transfer`

Vier Rollen: Zahler (`payer`), seine Bank (`payerBank`), Empfänger (`payee`), dessen Bank (`payeeBank`). Der Zahler eröffnet. Der Staat der Empfängerbank führt das Protokoll.

```json
{
  "type": "payment.transfer",
  "action": "open",
  "data": {
    "amount": { "amount": "1472.54", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
    "payerAccount": "NAVB 1100 2233 44",
    "payeeAccount": "BANK 9012 3456 78",
    "purpose": "RE-2027-00042",
    "invoice": "7c0e8f4b-31c4-4c55-8b9e-52a1f0c7d6e4"
  }
}
```

`invoice` verweist auf eine Rechnung, `loan` auf einen Kredit. Höchstens eines von beiden SOLL dastehen, und zusätzlich als `related` im Schritt.

Eine Überweisung im selben Staat braucht keinen Vorgang. Sie ist eine Buchung im eigenen Buch.

### 5.1 Prüfung

Bevor der Staat der Empfängerbank `open` einträgt, prüft er in dieser Reihenfolge:

| Prüfung | Sonst |
| --- | --- |
| Keine Sanktion betrifft einen der vier Beteiligten (Abschnitt 9.3). | `rejected_by_policy` |
| Der Betrag ist größer als 0. | `invalid_data` |
| `payeeAccount` gibt es bei dieser Bank, es ist ein Girokonto und nicht geschlossen. | `unknown_recipient` |
| Das Konto gehört `payee`. | `unknown_recipient` |
| Die Bank nimmt diese Währung an. | `rejected_by_policy` |
| Der Betrag hat nicht mehr Nachkommastellen als die Währung. | `invalid_data` |
| Das Verrechnungslimit reicht, für die Bank des Zahlers und für ihren ganzen Staat (Abschnitt 6). | `limit_exceeded` |

`payeeAccount` DARF statt einer Kontonummer die Kennung von `payee` enthalten. Der Zahler braucht die Kontonummer dann nicht zu kennen. Die Empfängerbank SOLL in diesem Fall das Girokonto dieses Empfängers bei ihr nehmen. Hat er keines oder kennt sie diese Angabe nicht, lehnt sie mit `unknown_recipient` ab. Der Zahler kann es dann mit der Kontonummer noch einmal versuchen.

Führt die Bank kein Kontobuch, prüft sie nur die ersten beiden Punkte. Danach entscheidet ein Mensch mit `credit` oder `reject`.

Lehnt sie ab, entsteht kein Eintrag. Niemand hat etwas gebucht, und die Vormerkung beim Zahler endet.

### 5.2 Ablauf und Buchungen

1. Der Staat des Zahlers merkt den Betrag auf dessen Konto vor und sendet `open`.
2. Die Empfängerbank trägt ein und SOLL gleich danach mit `credit` gutschreiben.
3. Mit dem Eintrag zu `credit` buchen beide Banken, jede in ihrem eigenen Buch:

| Buch | Soll (Abgang) | Haben (Zugang) |
| --- | --- | --- |
| Bank des Zahlers | Konto des Zahlers | Verrechnung mit der Empfängerbank |
| Bank des Empfängers | Verrechnung mit der Zahlerbank | Konto des Empfängers |

Hat der Staat des Zahlers oder seine Bank die Zahlung beauftragt oder freigegeben, steht sie mit diesem Eintrag fest. Die Bank MUSS buchen, auch wenn das Konto inzwischen gesperrt ist. Ohne eigene Freigabe DARF sie NICHT buchen (Abschnitt 1.3).

- `reject` und `cancel` beenden die Zahlung ohne Buchung. Vormerkungen enden.
- Zahlt jemand in einer anderen Währung, als sein Konto führt, tauscht seine eigene Bank vorher um. Im Vorgang steht nur der Betrag, der ankommt.

### 5.3 Bank des Zahlers in einem dritten Staat

Hat der Zahler sein Konto in einem anderen Staat, kann sein Heimatstaat die Deckung nicht prüfen. Dann gilt:

- Führt die Bank des Zahlers auch das Protokoll, weil beide Banken im selben Staat sind, prüft sie die Deckung bei `open`.
- Sonst MUSS sie die Zahlung mit `authorize` freigeben oder mit `decline` ablehnen. Dabei merkt sie den Betrag vor. Vorher ist `credit` nicht möglich: `invalid_transition`.

Gehört `payerAccount` nicht dem Zahler oder nicht zu dieser Bank, lehnt sie mit `unknown_recipient` ab, `details.field` ist `payerAccount`.

Kommt `credit` trotzdem ohne `authorize`, bucht die Bank des Zahlers nichts. Sie lehnt den Eintrag mit `invalid_transition` ab und hält den Vorgang an. Sonst könnte ein fremder Staat jedes Konto belasten, dessen Nummer er kennt.

### 5.4 Eigene Bank-App

Führt eine eigene Bank-App das Kontobuch, kann der Server des Staates die Deckung nicht prüfen. Liegt das Konto des Zahlers bei ihr und gehört der Zahler zum selben Staat, DARF der Staat `open` nur unterschreiben, wenn der Auftrag von der App dieser Bank kommt. `party` bleibt der Zahler. `actor` nennt die Bank und ihr Programm, `automated` ist `true`. Der Zahler SOLL eine Mitteilung bekommen.

## 6. Verrechnung und `payment.settlement`

Zwischen Banken fließt bei einer Überweisung kein Geld. Es entsteht eine Schuld: Die Bank des Zahlers schuldet der Bank des Empfängers den Betrag. Beide führen dafür je Partnerbank und Währung ein Verrechnungskonto.

**Spiegelgleich.** Was die eine Bank schuldet, bekommt die andere. Beide Stände sind gleich groß mit umgekehrtem Vorzeichen. Zahlungen in beide Richtungen heben sich auf.

**Limit.** Jede Bank legt fest, wie viel ihr ein Partnerstaat höchstens schulden darf, je Währung. Sie KANN für einzelne Partnerbanken ein engeres Limit setzen. Würde eine Zahlung ein Limit überschreiten, lehnt sie mit `limit_exceeded` ab. Senkt sie ein Limit, gilt das sofort, auch für Partner mit offenen Schulden.

- Es zählen alle Banken des Partnerstaats zusammen. Ein Staat meldet Banken nach Belieben an. Ein Limit nur je Bank wäre deshalb keine Grenze.
- Gezählt werden Schulden und Vormerkungen. Guthaben bei einer Bank gleicht Schulden einer anderen nicht aus.
- Dasselbe Limit gilt, wenn ein Partner eine Zahlung nur meldet und die Bank sie über die Verrechnung gutschreibt. Führt der eigene Staat das Protokoll, lehnt er die Bestätigung mit `limit_exceeded` ab. Die Meldung bleibt offen, bis die Banken ausgeglichen haben oder das Limit steigt. Steht der Eingang schon in einem fremden Protokoll, entscheidet eine Person der Bank (Abschnitt 1.3).
- Weist diese Person einen Eingang zurück, bekommt der Empfänger nichts gutgeschrieben. War es die Auszahlung eines Kredits, SOLL sein Staat keine Raten dafür abbuchen und die kreditgebende Bank benachrichtigen. Beide Seiten klären dann, ob sie den Kredit auf anderem Weg auszahlt oder beendet.

**Ausgleich.** Die Bank mit der Schuld (`debtorBank`) schlägt vor. Die Bank mit der Forderung (`creditorBank`) führt das Protokoll und stimmt zu:

```json
{
  "type": "payment.settlement",
  "action": "open",
  "data": {
    "amount": { "amount": "1472.54", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
    "method": "exchange",
    "counterAmount": { "amount": "736.27", "currency": "NVK", "issuer": "mn_kkvaddcmckutgw5wcq6x64vd563dljq7" },
    "note": "Zum Kurs von heute"
  }
}
```

| `method` | Bedeutung |
| --- | --- |
| `reserve` | Übergabe von Geld derselben Währung |
| `exchange` | Zahlung in einer anderen Währung. `counterAmount` ist Pflicht, größer als 0 und in einer anderen Währung als `amount`. |
| `waiver` | Die Forderung wird erlassen. |

- `amount` DARF NICHT größer sein als die Forderung im Buch der `creditorBank`. Sonst `conflict`. Sie prüft das bei `open` und noch einmal bei `confirm`.
- Mit dem Eintrag zu `confirm` sinkt die Schuld auf beiden Seiten um `amount`.
- Ein Programm SOLL `reserve` nur dann selbst bestätigen, wenn der Partnerstaat dieses Geld haben kann: Er gibt die Währung selbst heraus, oder er hat sie in früheren Ausgleichen bekommen. Sonst entscheidet eine Person.
- `refuse` und `withdraw` ändern nichts.

## 7. Konto: `bank.account`

Ein Teilnehmer eröffnet ein Konto bei einer Bank in einem anderen Staat. Der Kunde (`customer`) beantragt, der Staat der Bank (`bank`) führt das Protokoll.

- `accountKind`: `current` ist ein Girokonto, `depot` ein Depot für Wertpapiere.
- `currency` ist nur das Kürzel. Die Bank sucht zuerst unter den Währungen ihres eigenen Staats, dann unter denen des Kunden. Fehlt es, wählt die Bank.
- `approve` eröffnet das Konto und nennt `accountNumber`. Eine Nummer ist ein Text, den die Bank bestimmt, höchstens 60 Zeichen. Leerzeichen, Punkte, Bindestriche und Kleinschreibung sind beim Vergleich egal.
- `close` schließt es. Beide Seiten können das. Die Bank lehnt mit `conflict` ab, solange Geld, Schulden oder Vormerkungen auf dem Konto sind. Führt eine eigene Bank-App das Kontobuch, kennt der Server den Stand nicht. Dann lehnt er `close` vom Kunden immer mit `conflict` ab, und nur die Bank schließt.

**Kontoauszug.** Der Kunde fordert ihn mit `requestStatement` an. `requestedFrom` und `requestedTo` sind Tage, beide eingeschlossen. Die Bank antwortet mit `statement`:

```json
{
  "type": "bank.account",
  "action": "statement",
  "data": {
    "periodFrom": "2027-01-01",
    "periodTo": "2027-01-31",
    "balances": [{ "asset": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq", "opening": "100", "closing": "87.50" }],
    "entries": [
      { "date": "2027-01-12", "text": "Miete", "counterparty": "Milan Horn", "amount": "-12.50", "asset": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" }
    ]
  }
}
```

- Beträge gelten aus der Sicht des Kunden. Ein Zugang ist positiv, ein Abgang negativ.
- `opening` ist der Stand vor dem ersten Tag, `closing` der nach dem letzten.
- `issuer` fehlt bei Wertpapieren. `asset` ist dann die Kennung des Wertpapiers.
- `entries` nennt höchstens die 200 neuesten Umsätze, den ältesten zuerst. Sind es mehr, ergeben sie nicht den Unterschied zwischen `opening` und `closing`.

Mit einem solchen Konto kann auch ein Staat ohne eigene Konten zahlen. Der Kunde beauftragt `payment.transfer` mit dieser Bank als `payerBank`.

## 8. Kredit: `bank.loan`

Der Kunde (`customer`) beantragt, die Bank (`bank`) führt das Protokoll. Der Vorgang bleibt offen, bis der Kredit getilgt, erlassen oder abgelehnt ist. **Der Stand ergibt sich allein aus den Einträgen.** Beide Seiten können ihn jederzeit nachrechnen.

| Zustand | Bedeutung |
| --- | --- |
| `applied`, `offered`, `accepted` | Beantragt, Angebot liegt vor, angenommen und noch nicht ausgezahlt |
| `active` | Ausgezahlt, nichts angemahnt |
| `overdue` | Die Bank hat eine versäumte Rate angemahnt. |
| `called` | Gekündigt, alles ist sofort fällig |
| `repaid`, `waived` | Getilgt, Restschuld erlassen |

### 8.1 Angebot

```json
{
  "type": "bank.loan",
  "action": "offer",
  "data": {
    "principal": { "amount": "1200.00", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
    "decimals": 2,
    "annualRate": "6",
    "installments": 6,
    "interval": "month",
    "repayment": "annuity",
    "firstDue": "2027-01-31",
    "extraEffect": "shorter",
    "lateFee": "5",
    "validUntil": "2027-01-10",
    "schedule": [
      { "number": 1, "due": "2027-01-31", "payment": "203.51", "interest": "6.00", "principal": "197.51", "balance": "1002.49" },
      { "number": 2, "due": "2027-02-28", "payment": "203.51", "interest": "5.01", "principal": "198.50", "balance": "803.99" },
      { "number": 3, "due": "2027-03-31", "payment": "203.51", "interest": "4.02", "principal": "199.49", "balance": "604.50" },
      { "number": 4, "due": "2027-04-30", "payment": "203.51", "interest": "3.02", "principal": "200.49", "balance": "404.01" },
      { "number": 5, "due": "2027-05-31", "payment": "203.51", "interest": "2.02", "principal": "201.49", "balance": "202.52" },
      { "number": 6, "due": "2027-06-30", "payment": "203.53", "interest": "1.01", "principal": "202.52", "balance": "0.00" }
    ],
    "totalInterest": { "amount": "21.08", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
    "payeeBank": { "id": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq.mbyfwqkgsmrxc2lb", "name": "Bank von Sorben", "address": "bank@sorben.example" },
    "payeeAccount": "BANK 9012 3456 78"
  }
}
```

`schedule` ist verbindlich. Der Kunde SOLL prüfen, dass die Summe von `principal` den Kreditbetrag ergibt, die Summe von `interest` den Wert in `totalInterest`, und dass der Plan zum Zinssatz passt. Die Bank KANN das Angebot erneuern, solange der Kunde nicht angenommen hat.

### 8.2 So entsteht der Plan

**Fälligkeit.** Die erste Rate ist am Tag `firstDue` fällig, jede weitere einen Abstand (`interval`) später. Gerechnet wird immer von `firstDue` aus. Gibt es den Tag in einem Monat nicht, gilt der letzte Tag des Monats. Auf den 31. Januar folgen der 28. Februar und der 31. März.

**Zinsen einer Rate.** Restschuld mal `annualRate` durch 100 mal Anteil am Jahr, auf `decimals` gerundet. Der Anteil hängt nur vom Abstand ab:

| `interval` | Anteil am Jahr |
| --- | --- |
| `day` | 1/365 |
| `week` | 7/365 |
| `month` | 1/12 |
| `quarter` | 1/4 |
| `year` | 1 |

Jede Rate trägt Zinsen für genau einen Abstand, auch die erste. Der Tag der Auszahlung spielt keine Rolle.

**Tilgung einer Rate:**

| `repayment` | Tilgung |
| --- | --- |
| `annuity` | Feste Rate minus Zinsen, siehe Formel |
| `linear` | Kreditbetrag durch Zahl der Raten, gerundet |
| `bullet` | 0 |

In jedem Fall gilt: Die Tilgung ist nie negativ und nie größer als die Restschuld. Die letzte Rate tilgt den ganzen Rest. So gehen Rundungen nicht verloren. Ist die Schuld durch das Runden schon früher getilgt, endet der Plan mit dieser Rate. Zeilen mit lauter Nullen DARF es danach NICHT geben.

**Formel für die feste Rate.** `S` ist die Schuld, `n` die Zahl der Raten, `i` der Zinssatz für einen Abstand (`annualRate` durch 100 mal Anteil am Jahr):

```text
Rate = S × i × (1 + i)^n ÷ ((1 + i)^n − 1)         auf decimals gerundet
Rate = S ÷ n                                        bei einem Zinssatz von 0
```

Zwischenergebnisse MÜSSEN mindestens 30 Nachkommastellen haben.

### 8.3 Annahme und Auszahlung

`accept` nennt, wohin das Geld soll: `payoutBank` und `payoutAccount`. Fehlen sie, zahlt die Bank auf anderem Weg aus. Mit `directDebit` erlaubt der Kunde, fällige Raten von diesem Konto zu nehmen. Ist `validUntil` vorbei, lehnt die Bank mit `invalid_transition` ab.

Die Bank hält die Auszahlung mit `disburse` fest. `payoutMethod` sagt, wie das Geld geflossen ist:

| `payoutMethod` | Weg |
| --- | --- |
| `account` | Das Konto liegt im Staat der Bank. Sie bucht mit diesem Eintrag in ihrem eigenen Buch. |
| `transfer` | Überweisung. Lief sie als `payment.transfer`, steht deren Kennung in `payoutPayment`. Diese Überweisung trägt `loan`. |
| `cash`, `other` | Außerhalb der Bücher |

Ausgezahlt wird immer der ganze Kreditbetrag. Mit `disburse` entsteht die Schuld. Eine Bank mit Konten SOLL deshalb `cash` und `other` nur festhalten, wenn ein Mensch das ausdrücklich bestätigt.

**Rechtzeitig.** Ist der Tag der Auszahlung (`disbursedOn`) vor `firstDue`, gilt der Plan aus dem Angebot. `schedule` und eine andere `firstDue` DÜRFEN dann NICHT dastehen: `invalid_data`.

**Verspätet.** Ist er nicht vor `firstDue`, MUSS die Bank `firstDue` und `schedule` neu angeben. Die neue erste Rate ist einen Abstand nach der Auszahlung fällig. Sonst ändert sich nichts: Zinssatz, Zahl der Raten, Tilgungsart und `decimals` bleiben wie angeboten. Der Plan entsteht nach Abschnitt 8.2. Weicht er in einer Zahl ab: `invalid_data`.

`disbursedOn` DARF höchstens einen Tag nach dem Datum von `time` des Schritts liegen, gerechnet in UTC. Der eine Tag lässt Platz für Zeitzonen. Sonst `invalid_data`. Ohne diese Grenze könnte eine Bank den ganzen Plan verschieben.

Der Kunde MUSS das alles nachrechnen, bevor er die Schuld übernimmt (Abschnitt 1.3).

### 8.4 Zahlungen des Kunden

Es gibt wieder drei Wege:

1. **Überweisung.** Der Kunde beauftragt `payment.transfer` an `payeeAccount` und nennt `loan`. Nach der Gutschrift SOLL die Bank die Zahlung selbst festhalten, mit der Kennung in `payment`. Tut sie das nicht, SOLL der Kunde sie nach einer Stunde melden.
2. **Konto im Staat der Bank.** Der Kunde sendet `reportPayment` mit `method` `account` und nennt das Konto in `debitAccount`. Reicht das Guthaben nicht, lehnt die Bank mit `insufficient_funds` ab. Sonst bucht sie ab und hält die Zahlung fest. Mit `directDebit` SOLL die Bank fällige Raten ohne Meldung abbuchen.
3. **Außerhalb der Bücher.** Der Kunde meldet mit `reportPayment`, die Bank bestätigt oder weist mit `rejectReport` zurück. Für Buchungen gilt dasselbe wie bei Rechnungen: Könnte der Kunde überweisen, bucht eine bloße Meldung kein Geld (Abschnitt 4.1). Bestätigt die Bank weniger, als sein Konto belastet wurde, bekommt er den Rest zurück.

Je Kredit kann nur eine Meldung offen sein. Eine zweite lehnt die Bank mit `conflict` ab.

### 8.5 Zahlungen festhalten

Eine Zahlung wird der Reihe nach verteilt:

1. offene Mahngebühren,
2. fällige Raten, die älteste zuerst, bei jeder erst Zinsen, dann Tilgung,
3. die Rate des laufenden Abstands, also die erste mit einer Fälligkeit nach dem Tag des Eingangs, wieder erst Zinsen, dann Tilgung,
4. der Rest senkt die Restschuld. Das ist eine **Sondertilgung**.

`feePart` ist der Teil aus 1, `interestPart` sind alle Zinsen, `principalPart` ist die ganze Tilgung mit der Sondertilgung. Zusammen ergeben sie `received`. `outstanding` ist die Restschuld danach, ohne Zinsen und Gebühren.

Der Kunde SOLL Aufteilung und Restschuld nachrechnen. Stimmen sie nicht, übernimmt er den Eintrag trotzdem und warnt seine Benutzer. Er bucht dabei nichts, und über den Fehler sprechen Menschen.

**Neuer Plan nach einer Sondertilgung.** Er steht in `schedule`, beginnt mit der ersten Rate nach dem laufenden Abstand und behält Nummern und Fälligkeiten:

- `extraEffect` `shorter`: Rate (`annuity`) oder Tilgung (`linear`) bleiben gleich hoch, der Kredit endet früher.
- `extraEffect` `lower`: Die Zahl der Raten bleibt, der Plan wird für die neue Restschuld neu berechnet.
- Bei `bullet` bleibt die Zahl der Raten immer gleich.

Ohne Sondertilgung fehlt `schedule`, und der alte Plan gilt weiter.

**Ablösung.** So viel beendet den Kredit an einem Tag:

```text
Ablösung = offene Gebühren + alles Fällige + offene Zinsen des laufenden Abstands + übrige Restschuld
```

Mehr DARF die Bank NICHT festhalten. Überweist der Kunde zu viel, hält sie den Betrag der Ablösung fest und erstattet den Rest.

**Welche Aktion?**

| Aktion | Wann | Neuer Zustand |
| --- | --- | --- |
| `recordFinal` | Die Zahlung erreicht die Ablösung. | `repaid` |
| `recordPartial` | Danach ist noch etwas überfällig, oder der Kredit ist gekündigt. | bleibt |
| `recordPayment` | sonst | `active` |

Überfällig heißt: fällig vor dem heutigen Tag. Eine Überweisung in `payment` zählt nur einmal (Abschnitt 4.2). Passt die Aktion nicht zum Betrag, lehnt der Protokollführer mit `invalid_transition` ab.

**Beispiel.** Der Kredit aus 8.1 läuft seit dem 5. Januar. Am 20. Januar überweist der Kunde 500:

```json
{
  "type": "bank.loan",
  "action": "recordPayment",
  "data": {
    "received": { "amount": "500.00", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
    "receivedOn": "2027-01-20",
    "feePart": "0.00",
    "interestPart": "6.00",
    "principalPart": "494.00",
    "outstanding": { "amount": "706.00", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
    "payment": "3b7d2c9a-0e41-4f0a-9a7c-6d5e4f3a2b1c",
    "schedule": [
      { "number": 2, "due": "2027-02-28", "payment": "203.51", "interest": "3.53", "principal": "199.98", "balance": "506.02" },
      { "number": 3, "due": "2027-03-31", "payment": "203.51", "interest": "2.53", "principal": "200.98", "balance": "305.04" },
      { "number": 4, "due": "2027-04-30", "payment": "203.51", "interest": "1.53", "principal": "201.98", "balance": "103.06" },
      { "number": 5, "due": "2027-05-31", "payment": "103.58", "interest": "0.52", "principal": "103.06", "balance": "0.00" }
    ]
  }
}
```

Davon decken 203,51 die erste Rate. 296,49 sind Sondertilgung. Die Rate bleibt gleich, und der Kredit endet einen Monat früher.

### 8.6 Verzug, Mahnung, Kündigung

- Ist eine Rate überfällig, KANN die Bank mit `remind` mahnen. `overdueUpTo` ist die Nummer der jüngsten überfälligen Rate. Ein Programm SOLL jede versäumte Rate nur einmal anmahnen.
- `reminderFee` ist die Gebühr dieser Mahnung. Sie DARF NICHT höher sein als `lateFee` aus dem Angebot. Sonst `invalid_data`. Fehlt `lateFee`, ist keine Gebühr vereinbart. `overdueAmount` ist alles Überfällige einschließlich aller offenen Gebühren, auch der neuen.
- Verzugszinsen gibt es nicht.
- Aus `overdue` KANN die Bank mit `call` kündigen. Dann ist die ganze Ablösung sofort fällig. `dueAmount` nennt sie für diesen Tag. Der Plan läuft rechnerisch weiter, daher steigt die Ablösung mit jedem neuen Abstand um dessen Zinsen.
- `waive` erlässt alles, was offen ist. `waivedAmount` ist die Ablösung an diesem Tag.
- Sicherheiten sind Text. Kein Schritt überträgt sie von selbst.

## 9. Steuern, Zoll und Sanktionen

Steuern und Zölle legt jeder Staat selbst fest und erhebt sie bei seinen eigenen Teilnehmern. Der andere Staat muss davon nichts wissen.

### 9.1 Warengruppen

Der Standard kennt diese Kürzel für `category`:

| Kürzel | Warengruppe |
| --- | --- |
| `food` | Lebensmittel |
| `beverages` | Getränke |
| `raw-materials` | Rohstoffe |
| `energy` | Energie |
| `industrial` | Industriegüter |
| `consumer` | Konsumgüter |
| `luxury` | Luxusgüter |
| `medicine` | Medizin |
| `weapons` | Rüstungsgüter |
| `services` | Dienstleistungen |
| `other` | Sonstiges |

Ein Staat KANN eigene verwenden, aus Kleinbuchstaben, Ziffern und Bindestrichen. Wer ein Kürzel nicht kennt, zeigt es unverändert an und behandelt die Ware wie eine eigene Gruppe.

### 9.2 Umsatzsteuer und Zoll

- **Umsatzsteuer** steht in der Rechnung. Der Aussteller schuldet sie seinem eigenen Staat. Lieferungen in andere Staaten SOLLEN steuerfrei sein, damit nicht zwei Staaten dieselbe Ware besteuern.
- **Ausfuhrzoll** entsteht beim Versand und trifft den Verkäufer.
- **Einfuhrzoll** entsteht beim Eingang und trifft den Käufer. Grundlage ist der Nettowert der eingegangenen Menge.
- **Einfuhrumsatzsteuer** KANN der Staat des Käufers zusätzlich erheben. Grundlage ist Nettowert plus Zoll.
- **Ohne Preis kein Freibrief.** Nennt eine Bestellung für eine Position keinen Preis, gilt der Preis aus der Rechnung dazu. Kommt die Rechnung erst nach der Ware, SOLL der Staat die Abgaben dann nachholen.

Zölle stehen nicht in Bestellung oder Rechnung. Der Käufer SOLL sie vor der Bestellung sehen.

### 9.3 Sanktionen

Eine Sanktion trifft einen Staat, einen Teilnehmer oder eine Warengruppe. Solange sie gilt, sperrt der Staat, der sie verhängt hat, neue Geschäfte in beide Richtungen:

1. Er sendet selbst kein `open` für `trade.order`, `payment.transfer`, `bank.account` oder `bank.loan`.
2. Als Protokollführer lehnt er sie mit `rejected_by_policy` ab. Bei `bank.loan` gilt das auch für `accept`.

Laufende Vorgänge gehen weiter. Schon bestätigte Bestellungen werden geliefert, offene Rechnungen bleiben gültig. Eine neue Überweisung dafür ist aber gesperrt.

Eine Sanktion gegen eine Warengruppe betrifft nur Bestellungen mit einer solchen Position. Der andere Staat MUSS sich einer Sanktion nicht anschließen.

## 10. Ereignisse

Vier Themen gehören zur Wirtschaft. Es gelten die Regeln aus [Kapitel 06](06-post-ereignisse.md). Wer sie lesen will, abonniert das Thema. Gezeigt ist jeweils `data`.

Kurse, Statistik und Sanktionen sprechen für den ganzen Staat. Eine Anwendung braucht dafür Rechte am Staat selbst, auch wenn `source` die Zentralbank ist ([Kapitel 10](10-anwendungen.md)).

Kurslisten und Neuigkeiten einer Börse (`exchange.prices`, `exchange.listing`) beschreibt Kapitel 06, Abschnitt 7. Wertpapieraufträge (`securities.order`) beschreibt Kapitel 12, Abschnitt 2.

### 10.1 Preisliste: `trade.offer`

```json
{
  "topic": "trade.offer",
  "data": {
    "seller": { "id": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq.6gc2226apinftkr7", "name": "Brauerei Neustadt" },
    "offers": [
      {
        "offer": "0b9a1f7e-52c8-4d36-8f1e-3a2b4c5d6e7f",
        "product": "bier",
        "origin": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq",
        "name": "Bier",
        "description": "Hell und süffig",
        "category": "beverages",
        "service": false,
        "unit": "Kiste",
        "unitPrice": { "amount": "2.4", "currency": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
        "decimals": 2,
        "minQuantity": "10",
        "available": "1200",
        "deliveryDays": 3
      }
    ]
  }
}
```

- `source` ist der Verkäufer. `seller.id` MUSS dieselbe Kennung sein. Weicht sie ab, übergeht der Empfänger die Liste. Als Namen zeigt er den aus `source`.
- **Eine Liste ersetzt die vorige desselben Verkäufers ganz.** Was fehlt, wird nicht mehr angeboten. Eine leere Liste nimmt alles vom Markt. `replaces` SOLL das vorige Ereignis nennen.
- Pflicht je Angebot: `offer`, `name`, `unit`, `unitPrice`. `offer` besteht aus Buchstaben, Ziffern, `.`, `_` und `-`, höchstens 80 Zeichen. Unvollständige Zeilen überspringt der Empfänger. Er liest höchstens 500 Angebote je Liste. Er KANN außerdem begrenzen, wie viele er je Staat zeigt, etwa auf 300.
- `available` ist eine Auskunft und keine Zusage. Fehlt es, ist die Menge nicht begrenzt oder nicht bekannt.
- `unitPrice` ist ohne Steuer.

Wer aus der Liste bestellt, übernimmt `offer`, `product`, `origin`, `name`, `unit`, `category` und `unitPrice` in die Position. Der Verkäufer ist an die Liste nicht gebunden, bis er bestätigt.

### 10.2 Wechselkurse: `economy.rate`

```json
{
  "topic": "economy.rate",
  "data": {
    "currency": { "code": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq", "name": "Sorbenkrone", "decimals": 2 },
    "rates": [
      { "currency": "NVK", "issuer": "mn_kkvaddcmckutgw5wcq6x64vd563dljq7", "rate": "0.5", "mode": "central_bank" }
    ]
  }
}
```

- `source` ist die Zentralbank, also eine Bank, eine Behörde oder der Staat. Kurse von anderen übergeht der Empfänger. `currency.issuer` MUSS der Staat sein, der unterschreibt. Niemand setzt Kurse für fremdes Geld.
- `rate` sagt, wie viele Einheiten der genannten Währung eine Einheit von `currency` kostet. Im Beispiel ist 1 SOK = 0,5 NVK. Er hat höchstens 10 Nachkommastellen.
- `mode` ist `central_bank` (gesetzt) oder `market` (am Markt entstanden).
- `decimals` (0 bis 4) ist maßgeblich für die Nachkommastellen dieser Währung. Eine Währung ohne Kurse hat eine leere Liste `rates`.

Kurse sind eine Auskunft. Zu welchem Kurs eine Bank tauscht, entscheidet sie selbst.

Übernimmt ein Programm den Kurs eines Partners von selbst, SOLL es eine Grenze haben. Weicht der neue Kurs innerhalb von 24 Stunden stark ab, etwa um mehr als 20 Prozent, SOLL der alte gelten, bis eine Person den neuen bestätigt. Sonst könnte ein Partner mit einem einzigen Ereignis Guthaben entwerten.

### 10.3 Statistik: `economy.statistics`

```json
{
  "topic": "economy.statistics",
  "data": {
    "period": { "from": "2027-01-11", "to": "2027-01-17" },
    "currency": { "code": "SOK", "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq" },
    "values": {
      "turnover": "5400", "valueAdded": "3100", "retail": "1900", "exports": "1200",
      "imports": "800", "moneySupply": "25000", "taxes": "612.40", "priceIndex": "102.5"
    },
    "population": 1500
  }
}
```

| Wert | Bedeutung |
| --- | --- |
| `turnover` | Verkäufe eigener Verkäufer, ohne Steuer |
| `valueAdded` | Umsatz minus Einkäufe eigener Unternehmen |
| `retail` | Käufe der Haushalte |
| `exports`, `imports` | Verkäufe an und Käufe aus anderen Staaten, gezählt beim Eingang der Ware |
| `moneySupply` | Geschaffenes Geld am letzten Tag |
| `taxes` | Gezahlte Steuern und Zölle |
| `priceIndex` | Preise am letzten Tag, erster Tag mit Preisen = 100 |

`source` ist der Staat. Beide Tage in `period` gehören dazu. Alle Werte sind freiwillig. Ein Staat, der von Hand zählt, veröffentlicht, was er weiß.

### 10.4 Sanktion: `trade.sanction`

```json
{
  "topic": "trade.sanction",
  "data": {
    "sanction": "5d3c1b2a-7f6e-4d5c-8b4a-392817060504",
    "status": "active",
    "target": { "kind": "state", "id": "mn_kkvaddcmckutgw5wcq6x64vd563dljq7", "name": "Navaria" },
    "category": "weapons",
    "reason": "Verstoß gegen den Handelsvertrag",
    "since": "2027-01-16T12:00:00Z",
    "until": "2027-06-30T22:00:00Z"
  }
}
```

- `target.kind` ist `state`, `entity` oder `category`. Bei `category` fehlen `id` und `name`, und die Sanktion trifft alle.
- `category` schränkt sie auf eine Warengruppe ein. Fehlt es, gilt sie für alles.
- `status` ist `active` oder `ended`. Die Aufhebung ist ein neues Ereignis mit derselben `sanction` und `replaces`.
- Der Betroffene SOLL auch ohne Abo davon erfahren. Dafür eignet sich amtliche Post oder ein zusätzliches Ereignis mit `visibility` `selected`.

## 11. Mindestumfang

So wenig genügt, um mitzuhandeln:

**Als Käufer von Hand**

1. `trade.order` und `trade.invoice` als Fähigkeit nennen.
2. Bestellung senden, Antwort des Verkäufers anzeigen.
3. Rechnung nach Abschnitt 4 prüfen, bezahlen und die Zahlung mit `reportPayment` melden.
4. Jeden Lieferschein mit `receive` bestätigen.

**Als Verkäufer von Hand**

1. Das Protokoll führen (Kapitel 05) und die Prüfungen aus Abschnitt 3 anwenden.
2. Mit `confirm`, `quote` oder `refuse` antworten.
3. Eine Rechnung mit richtigen Summen stellen.
4. Mit `ship` liefern und den Eingang der Zahlung bestätigen.

**Mit Konten** kommt dazu:

1. `payment.transfer` anbieten, als Empfängerbank das Protokoll führen und nach Abschnitt 5.1 prüfen.
2. Buchungen nach Abschnitt 1.1 genau einmal ausführen und vorher nach Abschnitt 1.3 selbst prüfen.
3. Verrechnungskonten je Partnerbank führen und `payment.settlement` beantworten.

Eine Seite mit Konten und eine ohne passen zusammen. Die Seite mit Konten bucht gegen ein Verrechnungskonto mit dem anderen Staat, sobald die Zahlung bestätigt ist (Abschnitt 4.1). Dafür gilt das Limit aus Abschnitt 6.

### Nur Zahlungsverkehr

Ein Staat kann auch nur Überweisungen und Ausgleiche anbieten, ohne Handel, Rechnungen und Kredite. Dieser Teil fasst zusammen, was er dafür umsetzt. Neue Regeln enthält er nicht. Es gelten die genannten Abschnitte.

**Vorausgesetzt** sind der Pflichtkern (Kapitel 01 bis 04) und Vorgänge (Kapitel 05).

**Profil und Zahlen**

1. `payment.transfer` und `payment.settlement` als Fähigkeit nennen. Führt der Staat ein Kontobuch, SOLL er auch die Fähigkeit dafür nennen (Abschnitt 1.2). `bank.account` braucht nur, wer Kunden aus anderen Staaten annimmt. `trade.order`, `trade.invoice` und `bank.loan` nennt er nicht.
2. Exakt rechnen, nie mit Gleitkommazahlen. Eine Währung ist immer das Paar aus Kürzel und Herausgeber (Abschnitt 2.1).

**Geld empfangen**

3. Als Staat der Empfängerbank das Protokoll führen und `open` in der Reihenfolge aus Abschnitt 5.1 prüfen. Dazu gehört das Limit für die Bank des Zahlers und für ihren ganzen Staat.
4. Mit `credit` gutschreiben oder mit `reject` ablehnen.
5. Ohne `authorize` nicht gutschreiben, wenn die Bank des Zahlers weder in dessen Staat noch im Staat der Empfängerbank liegt (Abschnitt 5.3).

**Geld senden**

6. Den Betrag vormerken, dann `open` senden. Die Vormerkung endet mit `reject`, `decline`, `cancel` oder der Ablehnung von `open`. Bei einem Ausfall der Gegenseite bleibt sie (Abschnitt 1.1).
7. Mit dem Eintrag zu `credit` das Konto belasten, aber nur nach der Prüfung aus Abschnitt 1.3: Das Konto gehört `payer`, und der eigene Staat hat die Zahlung selbst beauftragt oder freigegeben.
8. Führt eine eigene Bank ein Konto für einen Zahler aus einem anderen Staat, `authorize` oder `decline` senden (Abschnitt 5.3).

**Buchen und ausgleichen**

9. Jede Buchung genau einmal ausführen, verbunden mit `case` und `seq` (Abschnitt 1.1).
10. Je Partnerbank und Währung ein Verrechnungskonto führen (Abschnitt 6).
11. Als `creditorBank` das Protokoll zu `payment.settlement` führen, `amount` bei `open` und bei `confirm` gegen die eigene Forderung prüfen und mit `confirm` oder `refuse` antworten.
12. Mit dem Eintrag zu `confirm` die Schuld auf der eigenen Seite senken.

Wer nur empfangen will, lässt 6 bis 8 vorerst weg. Er sendet dann weder `open` noch `authorize` und belastet kein Konto. `credit` in einem Vorgang, in dem eine eigene Bank `payerBank` ist, lehnt er mit `invalid_transition` ab (Abschnitt 1.3).

Wer kein Kontobuch führt, prüft in Schritt 3 nur Sanktionen und den Betrag. Dann entscheidet ein Mensch (Abschnitt 5.1).

## 12. Fehler

| Kürzel | Anlass in diesem Kapitel |
| --- | --- |
| `insufficient_funds` | Das Guthaben samt erlaubter Überziehung reicht nicht. |
| `insufficient_stock` | Der verfügbare Bestand reicht nicht. |
| `limit_exceeded` | Das Verrechnungslimit für eine Partnerbank oder ihren Staat ist erreicht. |
| `unknown_recipient` | Das Konto gibt es nicht, oder es gehört jemand anderem. |
| `rejected_by_policy` | Sanktion, Währung nicht angenommen, Konto gesperrt, Bank nimmt keine Kunden an |
| `invalid_data` | Summen, Mengen oder Beträge stimmen nicht. |
| `conflict` | Lieferschein, Eingang, Rechnungsnummer oder Zahlung gibt es schon. |
| `invalid_transition` | Angebot abgelaufen, Freigabe fehlt, Aktion passt nicht zum Betrag |
| `unavailable` | Nur bei Beteiligten: Für die Prüfung fehlt noch ein anderer Vorgang (Abschnitt 1.3). |

Bis auf `unavailable` sind alle endgültig. `message` SOLL sagen, was zu tun ist, und `details.field` SOLL das Feld nennen. Genaue Guthaben anderer DARF eine Fehlermeldung NICHT verraten.

## 13. Pfade für eigene Anwendungen

Die Fachmodule ergänzen die Schnittstelle aus [Kapitel 10](10-anwendungen.md) um diese Pfade. Sie sind freiwillig. Eine Anwendung sieht und tut nur, was ihre Befugnisse erlauben. Bestellungen, Rechnungen und alle anderen Aktionen laufen über `cases`. Listen lassen sich mit `limit` und `offset` blättern, wie in Kapitel 10, Abschnitt 3.

Das Fachmodul Bank ergänzt diese Pfade:

| Aufruf | Antwort oder Felder |
| --- | --- |
| `GET bank` | `ledger` (`builtin`: µLink führt die Konten, `app`: eine eigene Bank-App, `manual`: niemand), `appUrl`, `currency`, `banks` |
| `GET bank/accounts` | `{"accounts": [{"number", "bank", "holder", "kind", "title", "status", "balances"}]}`. Leer, wenn eine Bank-App die Konten führt. |
| `GET bank/accounts/<Nummer>` | Ein Konto. `balances` nennt je Währung `amount`, `held` und `available`. |
| `GET bank/accounts/<Nummer>/entries?from=&to=&limit=&offset=` | `{"entries": […]}`, neueste zuerst. `from` und `to` sind Tage. |
| `GET bank/rates` | `{"rates": [{"base", "quote", "rate", "mode"}]}` |
| `POST bank/transfers` | `from`, `to`, `amount` (Geldbetrag), `purpose`, `step`, bei einem Konto im Ausland `bank` und `payee`. Mit dem Fachmodul Wirtschaft freiwillig `invoice` oder `loan`. |

Das Fachmodul Wirtschaft baut darauf auf und ergänzt diese Pfade:

| Aufruf | Antwort |
| --- | --- |
| `GET wisim` | Eingeschaltete Bereiche, Hauptwährung, Banken, Warengruppen |
| `GET wisim/stock?holder=` | `{"stock": [{"holder", "good", "name", "unit", "quantity", "reserved", "available"}]}` |
| `GET wisim/goods?q=&category=` | `{"goods": […]}`, der Warenkatalog |
| `GET wisim/offers?q=&category=&state=&seller=` | `{"offers": […]}`, eigene und fremde Angebote in der Form aus 10.1 |
| `GET wisim/statistics?days=` | `{"days": […]}`, Tageswerte in der Form aus 10.3 |
| `GET wisim/loans` | `{"loans": […]}`, Kredite als Kunde oder als Bank |
| `GET wisim/loans/<UUID>` | Ein Kredit mit `due`, `overdue`, `payoff`, `outstanding`, `fees`, `nextDue` und `schedule` |

| Aufruf | Felder |
| --- | --- |
| `POST wisim/offers` | `seller`, `good`, `price` (Geldbetrag), freiwillig `description`, `minQuantity`, `available`, `deliveryDays`, `export`, `active` |
| `POST wisim/stock` | `holder`, `good`, `quantity` (negativ: Abgang), `text`, `step` |
| `POST wisim/goods` | `name`, `unit`, freiwillig `category`, `service`, `description` |
| `POST wisim/loans` | `customer`, `bank`, `amount` (Geldbetrag), `purpose`, `step`, freiwillig `installments`, `interval`, `collateral`, `remarks` |
| `POST wisim/loans/<UUID>/payments` | Zahlung des Kunden: `amount` (Zahl), `from` (Kontonummer), `step`. Ohne `from` wird die Zahlung nur gemeldet, dann mit `method` und `note`. |
| `POST wisim/loans/<UUID>/records` | Eingang bei der Bank: `received` (Geldbetrag), `step`, freiwillig `receivedOn`, `note`. Verteilung und Aktion ergeben sich von selbst. |

`step` ist eine UUID der Anwendung. Wo sie in der Tabelle steht, ist sie Pflicht. Derselbe Aufruf mit derselben `step` wirkt nur einmal.

Das Fachmodul Börse ergänzt diese Pfade:

| Aufruf | Antwort oder Felder |
| --- | --- |
| `GET boerse` | `{"exchange", "open", "fee", "securities"}`, die Börse und alle Kurse |
| `GET boerse/securities/<Kennung oder Kürzel>` | Ein Wertpapier mit Orderbuch (`bids`, `asks`), den letzten 50 Abschlüssen (`trades`) und den Tageswerten eines Jahres (`days`) |
| `GET boerse/orders?open=` | `{"orders": […]}`, eigene Aufträge, höchstens 200. `open` ist `1` für laufende, `0` für beendete. |
| `GET boerse/orders/<UUID>` | Ein Auftrag mit `executions`, höchstens 1000 |
| `GET boerse/depots` | `{"depots": [{"number", "holder", "positions"}]}` |
| `POST boerse/orders` | `security`, `side` (`buy` oder `sell`), `quantity` (ganze Zahl), freiwillig `price` (Text wie `"12.50"` oder Geldbetrag, ohne Angabe zum besten Preis), `client`, `depot`, `account`, `validUntil`, `id` |
| `POST boerse/orders/<UUID>/cancel` | keine. Streicht den Auftrag. |

`id` ist die Kennung des neuen Auftrags und MUSS eine UUID sein. Derselbe Aufruf mit derselben `id` erteilt keinen zweiten Auftrag.

**Falsche Angaben.** Hat ein Feld den falschen Typ oder liegt es außerhalb seiner Grenzen, lautet die Antwort `invalid_data` mit `details.field`, und es geschieht nichts. Wahrheitswerte sind `true` oder `false`, `deliveryDays` ist eine ganze Zahl von 0 bis 3650.
