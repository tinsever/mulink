# 12 Vorgangsarten

Dieses Kapitel gibt einen Überblick über alle Vorgangsarten des Standards. **Maßgeblich sind die Dateien in [`types/`](types).** Eine Umsetzung liest diese Dateien und programmiert die Tabellen nicht ab.

## 1. So liest du die Übersicht

- **Rollen** nennen die erlaubten Arten von Teilnehmern. Wer eröffnet und wessen Staat das Protokoll führt, steht darüber.
- **Aktionen** nennen, wer sie ausführt, aus welchem Zustand und in welchen. Fehlt der neue Zustand, bleibt er gleich.
- **Pflichtfelder** sind fett.
- **Besonderheiten** sind die Schlüssel `when`, `pins`, `resets`, `clears`, `concurrent`, `issues` und `credentialStatus` aus [Kapitel 05](05-vorgaenge.md), Abschnitt 2.4.
- Abgeschlossene Zustände (`final`) tragen den Zusatz „(Ende)“.
- Spalten einer Liste stehen als `liste.spalte`. „(Pflicht)“ heißt: in jeder Zeile nötig. „(teils Pflicht)“ heißt: nur bei manchen Aktionen.
- Kommt ein Feld in mehreren Aktionen mit verschiedenen Grenzen oder Bezeichnungen vor, stehen alle da, getrennt durch einen Schrägstrich.

## 2. Regeln, die nicht in den Dateien stehen

Die Auswertung kennt nur Rollen, Zustände und Felder. Diese Regeln kommen für einzelne Vorgangsarten dazu.

**Anträge** (`application.general`, `visa.application`, `passport.application`, `identity.application`, `citizenship.application`, `licence.application`). Die Behörde entscheidet frei. Wird ein Nachweis widerrufen, gibt es keinen Weg zurück, nur einen neuen Antrag.

**`accreditation`.** Der entsendende Staat eröffnet und nennt den Gesandten als `envoy`. Der Gesandte SOLL im entsendenden Staat zu Hause sein. Der Nachweis entsteht erst mit `accredit`. Rückruf und Ausweisung widerrufen ihn.

**`treaty`.** Jede Partei handelt in drei Stufen: Einigung auf den Text, Unterschrift, Ratifikation. Alle drei bestätigen mit `pins` Titel und Text. Eine Änderung mit `revise` beginnt von vorn. Der Vertrag tritt in Kraft, wenn alle Parteien ratifiziert haben. Danach kann jede Partei ihn mit `terminate` beenden.

**`document`** und **`document.delivery`.** `document` ist ein gemeinsames Schriftstück mit Unterschriften, `document.delivery` die förmliche Zustellung eines fertigen. Bei der Zustellung beweist der Eintrag mit `acknowledge` den Empfang durch die genannte Person. Die Quittung zur Nachricht beweist nur die Ankunft beim Staat.

**`diplomacy.relations`** beschreibt Beziehungen, denen beide zustimmen. Die einseitige Anerkennung ist ein Ereignis (Kapitel 06, Abschnitt 6). Beide hängen technisch nicht zusammen.

**Wirtschaft** (`bank.account`, `bank.loan`, `payment.transfer`, `payment.settlement`, `trade.order`, `trade.invoice`, `securities.order`). Buchungen, Guthaben und Bestände regelt [Kapitel 08](08-wirtschaft.md). Ein Staat DARF eine dieser Arten nur anbieten, wenn er auch die Regeln dort einhält.

**`securities.order`.** Ein Teilnehmer kauft oder verkauft Wertpapiere an einer Börse, auch in einem anderen Staat. Das Protokoll führt der Staat der Börse. Die Börse und ihre Wertpapiere findet der Auftraggeber über die Kursliste (Kapitel 06, Abschnitt 7).

Vor dem ersten Auftrag braucht er im Staat der Börse ein Geldkonto und ein Depot. Beides beantragt er mit `bank.account`. Die Börse bucht nur dort. Der Staat des Auftraggebers bucht nichts und überweist nichts.

Felder von `open`:

| Feld | Regel |
| --- | --- |
| `symbol` | Kürzel aus der Kursliste. Groß- und Kleinschreibung sind egal. Die Börse SOLL auch die `id` aus der Kursliste annehmen. |
| `limit` | In der Währung der Börse, je Stück. Beim Kauf der höchste, beim Verkauf der niedrigste Preis. Fehlt es, wird sofort zum besten Preis ausgeführt. Was dabei übrig bleibt, verfällt. |
| `validUntil` | MUSS in der Zukunft liegen. Sonst lehnt der Protokollführer den Schritt mit `invalid_data` ab. Fehlt es, gilt der Auftrag bis zur Streichung. |
| `account`, `depot` | Nummern des Geldkontos und des Depots. Beide MÜSSEN dem Auftraggeber gehören. Leerzeichen, Punkte, Bindestriche und Kleinschreibung sind egal. |

So läuft ein Auftrag ab:

1. Der Eintrag zu `open` bestätigt nur den Eingang. Ob der Auftrag angenommen ist, entscheidet die Börse danach.
2. Ist etwas falsch oder reicht die Deckung nicht, folgt `refuse`. Dann ist nichts gebucht.
3. Steht der Auftrag im Orderbuch, folgt `report`. `filled` ist 0, solange nichts ausgeführt ist.
4. Nach jeder Ausführung SOLL die Börse den neuen Stand mit `report` melden. Sie KANN mehrere Ausführungen zusammenfassen.
5. Ist alles ausgeführt, folgt `complete`. `report` ist davor nicht nötig.
6. Endet der Auftrag vorher, folgt `end` mit `reason`. Gründe sind etwa eine verlangte Streichung, der Ablauf von `validUntil` oder ein fehlendes Gegenangebot.

`filled` ist immer die Gesamtzahl der bisher ausgeführten Stücke. Sie DARF nie sinken und nie größer als `quantity` sein. Maßgeblich ist der letzte Eintrag.

`executions` nennt die bisherigen Ausführungen, die älteste zuerst, auch die schon gemeldeten. Dieselbe Ausführung behält ihre `id`. Ein Empfänger erkennt Wiederholungen daran und DARF sie nicht doppelt zählen. Sind es mehr als 200, stehen nur die letzten 200 da. Die Summe in `executions` kann dann kleiner sein als `filled`. Stehen mehr als 200 neue Ausführungen aus, MUSS die Börse sie auf mehrere `report` verteilen, damit jede in mindestens einem Eintrag steht. `fee` ist die Gebühr des Auftraggebers für diese Ausführung. Beim Kauf kommt sie zum Preis dazu, beim Verkauf geht sie davon ab.

**Streichen.** `requestCancel` ist eine Bitte. Der Auftrag endet erst mit `end`. Bis dahin kann noch etwas ausgeführt werden, auch der ganze Rest. Dann kommt `complete`. `end` hat kein Feld `executions`. Gab es seit der letzten Meldung Ausführungen, MUSS die Börse sie vorher mit `report` melden. Was ausgeführt ist, bleibt ausgeführt. Kommt `requestCancel` an, bevor der Auftrag im Orderbuch steht, folgt `end` mit `filled` 0.

**Ändern** lässt sich ein Auftrag nicht. Der Auftraggeber streicht ihn und erteilt einen neuen. Er SOLL damit bis `end` warten. Sonst können beide ausgeführt werden.

[`examples/wertpapierauftrag.json`](examples/wertpapierauftrag.json) zeigt einen Kauf in zwei Teilen und die Streichung des Rests.

## 3. Nummern, Daten und Bezeichnungen

- `number` ist eine Nummer, die die Behörde vergibt, etwa eine Passnummer. Sie MUSS innerhalb der Behörde eindeutig sein.
- `validFrom` und `validUntil` sind Tage in UTC, beide eingeschlossen.
- Namen von Personen stehen, wie die Person sie schreibt. Ein Empfänger zerlegt sie nicht in Vor- und Nachname.

## 4. Übersicht

<!-- ANFANG erzeugt von scripts/build-examples.php aus spec/types. Nicht von Hand ändern. -->

| Vorgangsart | Version | Bezeichnung | Eröffnet | Protokoll |
| --- | --- | --- | --- | --- |
| [`application.general`](types/application.general.json) | 1 | Allgemeiner Antrag | `applicant` | `authority` |
| [`citizenship.application`](types/citizenship.application.json) | 1 | Staatsangehörigkeit | `applicant` | `authority` |
| [`identity.application`](types/identity.application.json) | 1 | Personalausweis | `applicant` | `authority` |
| [`information.request`](types/information.request.json) | 1 | Auskunftsersuchen | `requester` | `respondent` |
| [`licence.application`](types/licence.application.json) | 1 | Genehmigung | `applicant` | `authority` |
| [`passport.application`](types/passport.application.json) | 1 | Reisepass | `applicant` | `authority` |
| [`visa.application`](types/visa.application.json) | 1 | Visum | `applicant` | `authority` |
| [`document`](types/document.json) | 1 | Gemeinsames Dokument | `owner` | `owner` |
| [`document.delivery`](types/document.delivery.json) | 1 | Zustellung | `sender` | `sender` |
| [`accreditation`](types/accreditation.json) | 1 | Akkreditierung | `sender` | `receiver` |
| [`diplomacy.relations`](types/diplomacy.relations.json) | 1 | Diplomatische Beziehungen | `proposer` | `partner` |
| [`treaty`](types/treaty.json) | 1 | Vertrag | `party` | wer eröffnet |
| [`bank.account`](types/bank.account.json) | 1 | Bankkonto | `customer` | `bank` |
| [`bank.loan`](types/bank.loan.json) | 1 | Kredit | `customer` | `bank` |
| [`payment.settlement`](types/payment.settlement.json) | 1 | Bankenausgleich | `debtorBank` | `creditorBank` |
| [`payment.transfer`](types/payment.transfer.json) | 1 | Überweisung | `payer` | `payeeBank` |
| [`securities.order`](types/securities.order.json) | 1 | Wertpapierauftrag | `client` | `exchange` |
| [`trade.invoice`](types/trade.invoice.json) | 1 | Rechnung | `issuer` | wer eröffnet |
| [`trade.order`](types/trade.order.json) | 1 | Bestellung | `buyer` | `seller` |

### Verwaltung

#### `application.general`: Allgemeiner Antrag

Ein formloser Antrag an eine Behörde, wenn keine besondere Vorgangsart passt.

Eröffnet von `applicant`. Das Protokoll führt der Staat von `authority`.

| Rolle | Bezeichnung | Arten | Anzahl |
| --- | --- | --- | --- |
| `applicant` | Antragsteller | `person`, `company`, `institution`, `organization`, `state` | 1 |
| `authority` | Behörde | `institution`, `state` | 1 |

Zustände: `submitted` Eingereicht, `question` Rückfrage, `granted` Bewilligt (Ende), `refused` Abgelehnt (Ende), `withdrawn` Zurückgezogen (Ende).

| Aktion | Wer | Von | Nach | Felder |
| --- | --- | --- | --- | --- |
| `open` Antrag stellen | `applicant` |  | `submitted` | **subject**, **text**, documents |
| `ask` Rückfrage stellen | `authority` | `submitted` | `question` | **question** |
| `answer` Rückfrage beantworten | `applicant` | `question` | `submitted` | **answer**, documents |
| `grant` Antrag bewilligen | `authority` | `submitted`, `question` | `granted` | **decision**, attachments |
| `refuse` Antrag ablehnen | `authority` | `submitted`, `question` | `refused` | **reason** |
| `withdraw` Antrag zurückziehen | `applicant` | `submitted`, `question` | `withdrawn` |  |

| Feld | Typ | Bezeichnung |
| --- | --- | --- |
| `subject` | `text`, höchstens 200 Zeichen | Betreff |
| `text` | `longtext`, höchstens 50000 Zeichen | Antrag |
| `documents` | `files` | Unterlagen |
| `question` | `longtext`, höchstens 5000 Zeichen | Frage |
| `answer` | `longtext`, höchstens 5000 Zeichen | Antwort |
| `decision` | `longtext`, höchstens 20000 Zeichen | Bescheid |
| `attachments` | `files` | Anlagen |
| `reason` | `longtext`, höchstens 5000 Zeichen | Begründung |

#### `citizenship.application`: Staatsangehörigkeit

Eine Figur beantragt die Staatsangehörigkeit eines Staates. Sie kann später entlassen werden oder verzichten.

Eröffnet von `applicant`. Das Protokoll führt der Staat von `authority`.

| Rolle | Bezeichnung | Arten | Anzahl |
| --- | --- | --- | --- |
| `applicant` | Antragsteller | `person` | 1 |
| `authority` | Einbürgerungsbehörde | `institution`, `state` | 1 |

Zustände: `submitted` Eingereicht, `question` Rückfrage, `granted` Verliehen, `refused` Abgelehnt (Ende), `withdrawn` Zurückgezogen (Ende), `revoked` Widerrufen (Ende), `renounced` Verzicht erklärt (Ende).

| Aktion | Wer | Von | Nach | Felder |
| --- | --- | --- | --- | --- |
| `open` Staatsangehörigkeit beantragen | `applicant` |  | `submitted` | **fullName**, current, residence, **reason**, documents |
| `ask` Rückfrage stellen | `authority` | `submitted` | `question` | **question** |
| `answer` Rückfrage beantworten | `applicant` | `question` | `submitted` | **answer**, documents |
| `grant` Staatsangehörigkeit verleihen | `authority` | `submitted`, `question` | `granted` | **validFrom**, number |
| `refuse` Antrag ablehnen | `authority` | `submitted`, `question` | `refused` | **reason** |
| `withdraw` Antrag zurückziehen | `applicant` | `submitted`, `question` | `withdrawn` |  |
| `revoke` Staatsangehörigkeit entziehen | `authority` | `granted` | `revoked` | **reason** |
| `renounce` Auf Staatsangehörigkeit verzichten | `applicant` | `granted` | `renounced` | **statement** |

Besonderheiten:

- `grant`: Stellt einen Nachweis `citizenship` für `applicant` aus mit `fullName`, `number`.
- `revoke`: Setzt den Nachweis auf `revoked`.
- `renounce`: Setzt den Nachweis auf `revoked`.

| Feld | Typ | Bezeichnung |
| --- | --- | --- |
| `fullName` | `text`, höchstens 120 Zeichen | Vollständiger Name |
| `current` | `text`, höchstens 250 Zeichen | Bisherige Staatsangehörigkeiten |
| `residence` | `text`, höchstens 160 Zeichen | Wohnort |
| `reason` | `longtext`, höchstens 10000 Zeichen / `longtext`, höchstens 5000 Zeichen | Begründung des Antrags / Begründung |
| `documents` | `files` | Unterlagen |
| `question` | `longtext`, höchstens 5000 Zeichen | Frage |
| `answer` | `longtext`, höchstens 5000 Zeichen | Antwort |
| `validFrom` | `date` | Wirksam ab |
| `number` | `text`, höchstens 40 Zeichen | Aktenzeichen |
| `statement` | `longtext`, höchstens 5000 Zeichen | Erklärung |

#### `identity.application`: Personalausweis

Eine Figur beantragt einen Personalausweis bei ihrer Meldebehörde.

Eröffnet von `applicant`. Das Protokoll führt der Staat von `authority`.

| Rolle | Bezeichnung | Arten | Anzahl |
| --- | --- | --- | --- |
| `applicant` | Antragsteller | `person` | 1 |
| `authority` | Meldebehörde | `institution`, `state` | 1 |

Zustände: `submitted` Eingereicht, `question` Rückfrage, `granted` Ausgestellt, `refused` Abgelehnt (Ende), `withdrawn` Zurückgezogen (Ende), `revoked` Widerrufen (Ende).

| Aktion | Wer | Von | Nach | Felder |
| --- | --- | --- | --- | --- |
| `open` Personalausweis beantragen | `applicant` |  | `submitted` | **fullName**, birthDate, birthPlace, residence, photo, remarks |
| `ask` Rückfrage stellen | `authority` | `submitted` | `question` | **question** |
| `answer` Rückfrage beantworten | `applicant` | `question` | `submitted` | **answer**, documents |
| `grant` Ausweis ausstellen | `authority` | `submitted`, `question` | `granted` | **number**, **validFrom**, **validUntil** |
| `refuse` Antrag ablehnen | `authority` | `submitted`, `question` | `refused` | **reason** |
| `withdraw` Antrag zurückziehen | `applicant` | `submitted`, `question` | `withdrawn` |  |
| `revoke` Ausweis einziehen | `authority` | `granted` | `revoked` | **reason** |

Besonderheiten:

- `grant`: Stellt einen Nachweis `identity` für `applicant` aus mit `fullName`, `number`, `birthDate`, `birthPlace`, `residence`.
- `revoke`: Setzt den Nachweis auf `revoked`.

| Feld | Typ | Bezeichnung |
| --- | --- | --- |
| `fullName` | `text`, höchstens 120 Zeichen | Vollständiger Name |
| `birthDate` | `text`, höchstens 60 Zeichen | Geburtsdatum |
| `birthPlace` | `text`, höchstens 120 Zeichen | Geburtsort |
| `residence` | `text`, höchstens 160 Zeichen | Wohnort |
| `photo` | `files` | Lichtbild |
| `remarks` | `longtext`, höchstens 5000 Zeichen | Bemerkungen |
| `question` | `longtext`, höchstens 5000 Zeichen | Frage |
| `answer` | `longtext`, höchstens 5000 Zeichen | Antwort |
| `documents` | `files` | Unterlagen |
| `number` | `text`, höchstens 40 Zeichen | Ausweisnummer |
| `validFrom` | `date` | Gültig ab |
| `validUntil` | `date` | Gültig bis |
| `reason` | `longtext`, höchstens 5000 Zeichen | Begründung |

#### `information.request`: Auskunftsersuchen

Eine Stelle bittet eine andere um Auskunft, etwa zu einem Nachweis, einer Person oder einem Vorgang.

Eröffnet von `requester`. Das Protokoll führt der Staat von `respondent`.

| Rolle | Bezeichnung | Arten | Anzahl |
| --- | --- | --- | --- |
| `requester` | Anfragende Stelle | `person`, `institution`, `state`, `organization`, `company` | 1 |
| `respondent` | Auskunft gebende Stelle | `institution`, `state`, `organization` | 1 |

Zustände: `submitted` Angefragt, `question` Rückfrage, `answered` Beantwortet (Ende), `refused` Verweigert (Ende), `withdrawn` Zurückgezogen (Ende).

| Aktion | Wer | Von | Nach | Felder |
| --- | --- | --- | --- | --- |
| `open` Auskunft erbitten | `requester` |  | `submitted` | **subject**, **question**, **purpose**, person, reference, documents |
| `ask` Rückfrage stellen | `respondent` | `submitted` | `question` | **query** |
| `clarify` Rückfrage beantworten | `requester` | `question` | `submitted` | **clarification**, documents |
| `answer` Auskunft geben | `respondent` | `submitted`, `question` | `answered` | **answer**, attachments |
| `refuse` Auskunft verweigern | `respondent` | `submitted`, `question` | `refused` | **reason** |
| `withdraw` Ersuchen zurückziehen | `requester` | `submitted`, `question` | `withdrawn` |  |

| Feld | Typ | Bezeichnung |
| --- | --- | --- |
| `subject` | `text`, höchstens 200 Zeichen | Betreff |
| `question` | `longtext`, höchstens 20000 Zeichen | Frage |
| `purpose` | `text`, höchstens 250 Zeichen | Zweck |
| `person` | `entity` | Betroffene Person oder Stelle |
| `reference` | `text`, höchstens 100 Zeichen | Nummer des Nachweises oder Aktenzeichen |
| `documents` | `files` | Unterlagen |
| `query` | `longtext`, höchstens 5000 Zeichen | Rückfrage |
| `clarification` | `longtext`, höchstens 5000 Zeichen | Antwort |
| `answer` | `longtext`, höchstens 50000 Zeichen | Auskunft |
| `attachments` | `files` | Anlagen |
| `reason` | `longtext`, höchstens 5000 Zeichen | Begründung |

#### `licence.application`: Genehmigung

Eine Figur, ein Unternehmen oder eine Einrichtung beantragt eine Erlaubnis, etwa ein Gewerbe oder eine Landeerlaubnis.

Eröffnet von `applicant`. Das Protokoll führt der Staat von `authority`.

| Rolle | Bezeichnung | Arten | Anzahl |
| --- | --- | --- | --- |
| `applicant` | Antragsteller | `person`, `company`, `institution`, `organization`, `state` | 1 |
| `authority` | Genehmigungsbehörde | `institution`, `state` | 1 |

Zustände: `submitted` Eingereicht, `question` Rückfrage, `granted` Genehmigt, `refused` Abgelehnt (Ende), `withdrawn` Zurückgezogen (Ende), `revoked` Widerrufen (Ende).

| Aktion | Wer | Von | Nach | Felder |
| --- | --- | --- | --- | --- |
| `open` Genehmigung beantragen | `applicant` |  | `submitted` | **subject**, **details**, from, documents |
| `ask` Rückfrage stellen | `authority` | `submitted` | `question` | **question** |
| `answer` Rückfrage beantworten | `applicant` | `question` | `submitted` | **answer**, documents |
| `grant` Genehmigung erteilen | `authority` | `submitted`, `question` | `granted` | number, **validFrom**, validUntil, conditions |
| `refuse` Antrag ablehnen | `authority` | `submitted`, `question` | `refused` | **reason** |
| `withdraw` Antrag zurückziehen | `applicant` | `submitted`, `question` | `withdrawn` |  |
| `revoke` Genehmigung widerrufen | `authority` | `granted` | `revoked` | **reason** |

Besonderheiten:

- `grant`: Stellt einen Nachweis `licence` für `applicant` aus mit `subject`, `number`, `conditions`.
- `revoke`: Setzt den Nachweis auf `revoked`.

| Feld | Typ | Bezeichnung |
| --- | --- | --- |
| `subject` | `text`, höchstens 200 Zeichen | Gegenstand |
| `details` | `longtext`, höchstens 20000 Zeichen | Beschreibung |
| `from` | `date` | Gewünschter Beginn |
| `documents` | `files` | Unterlagen |
| `question` | `longtext`, höchstens 5000 Zeichen | Frage |
| `answer` | `longtext`, höchstens 5000 Zeichen | Antwort |
| `number` | `text`, höchstens 40 Zeichen | Aktenzeichen |
| `validFrom` | `date` | Gültig ab |
| `validUntil` | `date` | Gültig bis |
| `conditions` | `longtext`, höchstens 5000 Zeichen | Auflagen |
| `reason` | `longtext`, höchstens 5000 Zeichen | Begründung |

#### `passport.application`: Reisepass

Eine Figur beantragt einen Reisepass. Andere Staaten können ihn jederzeit prüfen.

Eröffnet von `applicant`. Das Protokoll führt der Staat von `authority`.

| Rolle | Bezeichnung | Arten | Anzahl |
| --- | --- | --- | --- |
| `applicant` | Antragsteller | `person` | 1 |
| `authority` | Passbehörde | `institution`, `state` | 1 |

Zustände: `submitted` Eingereicht, `question` Rückfrage, `granted` Ausgestellt, `refused` Abgelehnt (Ende), `withdrawn` Zurückgezogen (Ende), `revoked` Widerrufen (Ende).

| Aktion | Wer | Von | Nach | Felder |
| --- | --- | --- | --- | --- |
| `open` Reisepass beantragen | `applicant` |  | `submitted` | **fullName**, **nationality**, birthDate, birthPlace, residence, photo, remarks |
| `ask` Rückfrage stellen | `authority` | `submitted` | `question` | **question** |
| `answer` Rückfrage beantworten | `applicant` | `question` | `submitted` | **answer**, documents |
| `grant` Pass ausstellen | `authority` | `submitted`, `question` | `granted` | **number**, **validFrom**, **validUntil** |
| `refuse` Antrag ablehnen | `authority` | `submitted`, `question` | `refused` | **reason** |
| `withdraw` Antrag zurückziehen | `applicant` | `submitted`, `question` | `withdrawn` |  |
| `revoke` Pass einziehen | `authority` | `granted` | `revoked` | **reason** |

Besonderheiten:

- `grant`: Stellt einen Nachweis `passport` für `applicant` aus mit `fullName`, `number`, `nationality`, `birthDate`, `birthPlace`.
- `revoke`: Setzt den Nachweis auf `revoked`.

| Feld | Typ | Bezeichnung |
| --- | --- | --- |
| `fullName` | `text`, höchstens 120 Zeichen | Vollständiger Name |
| `nationality` | `text`, höchstens 120 Zeichen | Staatsangehörigkeit |
| `birthDate` | `text`, höchstens 60 Zeichen | Geburtsdatum |
| `birthPlace` | `text`, höchstens 120 Zeichen | Geburtsort |
| `residence` | `text`, höchstens 160 Zeichen | Wohnort |
| `photo` | `files` | Lichtbild |
| `remarks` | `longtext`, höchstens 5000 Zeichen | Bemerkungen |
| `question` | `longtext`, höchstens 5000 Zeichen | Frage |
| `answer` | `longtext`, höchstens 5000 Zeichen | Antwort |
| `documents` | `files` | Unterlagen |
| `number` | `text`, höchstens 40 Zeichen | Passnummer |
| `validFrom` | `date` | Gültig ab |
| `validUntil` | `date` | Gültig bis |
| `reason` | `longtext`, höchstens 5000 Zeichen | Begründung |

#### `visa.application`: Visum

Eine Figur beantragt die Einreise in einen anderen Staat. Die Visastelle entscheidet, kann nachfragen und ein erteiltes Visum widerrufen.

Eröffnet von `applicant`. Das Protokoll führt der Staat von `authority`.

| Rolle | Bezeichnung | Arten | Anzahl |
| --- | --- | --- | --- |
| `applicant` | Antragsteller | `person` | 1 |
| `authority` | Visastelle | `institution`, `state` | 1 |

Zustände: `submitted` Eingereicht, `question` Rückfrage, `granted` Erteilt, `refused` Abgelehnt (Ende), `withdrawn` Zurückgezogen (Ende), `revoked` Widerrufen (Ende).

| Aktion | Wer | Von | Nach | Felder |
| --- | --- | --- | --- | --- |
| `open` Visum beantragen | `applicant` |  | `submitted` | **purpose**, **arrival**, departure, remarks, documents |
| `ask` Rückfrage stellen | `authority` | `submitted` | `question` | **question** |
| `answer` Rückfrage beantworten | `applicant` | `question` | `submitted` | **answer**, documents |
| `grant` Visum erteilen | `authority` | `submitted`, `question` | `granted` | **validFrom**, **validUntil**, conditions |
| `refuse` Antrag ablehnen | `authority` | `submitted`, `question` | `refused` | **reason** |
| `withdraw` Antrag zurückziehen | `applicant` | `submitted`, `question` | `withdrawn` |  |
| `revoke` Visum widerrufen | `authority` | `granted` | `revoked` | **reason** |

Besonderheiten:

- `grant`: Stellt einen Nachweis `visa` für `applicant` aus mit `purpose`, `conditions`.
- `revoke`: Setzt den Nachweis auf `revoked`.

| Feld | Typ | Bezeichnung |
| --- | --- | --- |
| `purpose` | `text`, höchstens 200 Zeichen | Zweck der Reise |
| `arrival` | `date` | Geplante Einreise |
| `departure` | `date` | Geplante Ausreise |
| `remarks` | `longtext`, höchstens 5000 Zeichen | Bemerkungen |
| `documents` | `files` | Unterlagen |
| `question` | `longtext`, höchstens 5000 Zeichen | Frage |
| `answer` | `longtext`, höchstens 5000 Zeichen | Antwort |
| `validFrom` | `date` | Gültig ab |
| `validUntil` | `date` | Gültig bis |
| `conditions` | `longtext`, höchstens 5000 Zeichen | Auflagen |
| `reason` | `longtext`, höchstens 5000 Zeichen | Begründung |

### Schriftstücke

#### `document`: Gemeinsames Dokument

Mehrere Beteiligte schreiben an einem Dokument, unterschreiben dieselbe Fassung und können es später widerrufen oder befristen. Jede neue Fassung löscht frühere Unterschriften.

Eröffnet von `owner`. Das Protokoll führt der Staat von `owner`.

| Rolle | Bezeichnung | Arten | Anzahl |
| --- | --- | --- | --- |
| `owner` | Herausgeber | `person`, `institution`, `company`, `organization`, `state` | 1 |
| `participant` | Beteiligte | `person`, `institution`, `company`, `organization`, `state` | 1 bis 50 |

Zustände: `draft` In Bearbeitung, `signature` Zur Unterschrift (Frist `signUntil`, dann `lapse`), `effective` Wirksam (Frist `validUntil`, dann `expire`), `rejected` Abgelehnt (Ende), `lapsed` Frist verstrichen (Ende), `expired` Abgelaufen (Ende), `revoked` Widerrufen (Ende), `discarded` Verworfen (Ende).

| Aktion | Wer | Von | Nach | Felder |
| --- | --- | --- | --- | --- |
| `open` Dokument anlegen | `owner` |  | `draft` | **name**, **text**, note, annexes |
| `revise` Neue Fassung speichern | `owner`, `participant` | `draft` |  | **name**, **text**, note |
| `comment` Anmerkung schreiben | `owner`, `participant` | `draft`, `signature`, `effective` |  | **comment** |
| `submit` Zur Unterschrift vorlegen | `owner` | `draft` | `signature` | signUntil, validUntil |
| `reopen` Noch einmal bearbeiten | `owner` | `signature` | `draft` |  |
| `sign` Unterschreiben | `owner`, `participant` | `signature` | `effective` |  |
| `reject` Unterschrift ablehnen | `participant` | `draft`, `signature` | `rejected` | **reason** |
| `acknowledge` Empfang bestätigen | `participant` | `effective` |  |  |
| `revoke` Dokument widerrufen | `owner` | `effective` | `revoked` | **reason** |
| `discard` Entwurf verwerfen | `owner` | `draft`, `signature` | `discarded` |  |
| `lapse` Frist zur Unterschrift ist verstrichen | `owner` | `signature` | `lapsed` |  |
| `expire` Befristung ist abgelaufen | `owner` | `effective` | `expired` |  |

Besonderheiten:

- `revise`: Zustimmungen verfallen: `sign`. Leert `note`.
- `comment`: Auch bei veraltetem Stand möglich.
- `submit`: Bestätigt `name`, `text`. Zustimmungen verfallen: `sign`. Leert `signUntil`, `validUntil`.
- `reopen`: Zustimmungen verfallen: `sign`.
- `sign`: Alle Beteiligten dieser Rollen müssen handeln. Bestätigt `name`, `text`.
- `acknowledge`: Alle Beteiligten dieser Rollen müssen handeln. Auch bei veraltetem Stand möglich.
- `lapse`: Nur für Fristen und Programme.
- `expire`: Nur für Fristen und Programme.

| Feld | Typ | Bezeichnung |
| --- | --- | --- |
| `name` | `text`, höchstens 200 Zeichen | Titel |
| `text` | `longtext` | Text |
| `note` | `longtext`, höchstens 5000 Zeichen | Anmerkung zur Fassung |
| `annexes` | `files` | Anlagen |
| `comment` | `longtext`, höchstens 10000 Zeichen | Anmerkung |
| `signUntil` | `date` | Unterschrift bis |
| `validUntil` | `date` | Befristet bis |
| `reason` | `longtext`, höchstens 5000 Zeichen | Begründung |

#### `document.delivery`: Zustellung

Ein fertiges Schriftstück wird förmlich zugestellt. Empfänger bestätigen den Erhalt oder verweigern die Annahme. Der Absender kann es widerrufen.

Eröffnet von `sender`. Das Protokoll führt der Staat von `sender`.

| Rolle | Bezeichnung | Arten | Anzahl |
| --- | --- | --- | --- |
| `sender` | Absender | `person`, `institution`, `company`, `organization`, `state` | 1 |
| `recipient` | Empfänger | `person`, `institution`, `company`, `organization`, `state` | 1 bis 50 |

Zustände: `served` Zugestellt (Frist `replyUntil`, dann `lapse`), `acknowledged` Empfang bestätigt (Frist `validUntil`, dann `expire`), `refused` Annahme verweigert (Ende), `lapsed` Frist verstrichen (Ende), `revoked` Widerrufen (Ende), `expired` Abgelaufen (Ende).

| Aktion | Wer | Von | Nach | Felder |
| --- | --- | --- | --- | --- |
| `open` Schriftstück zustellen | `sender` |  | `served` | **kind**, **name**, **text**, annexes, replyUntil, validUntil |
| `acknowledge` Empfang bestätigen | `recipient` | `served` | `acknowledged` | remark |
| `refuse` Annahme verweigern | `recipient` | `served` | `refused` | **reason** |
| `reply` Stellung nehmen | `sender`, `recipient` | `served`, `acknowledged` |  | **reply**, attachments |
| `revoke` Schriftstück widerrufen | `sender` | `served`, `acknowledged` | `revoked` | **reason** |
| `lapse` Frist zur Bestätigung ist verstrichen | `sender` | `served` | `lapsed` |  |
| `expire` Befristung ist abgelaufen | `sender` | `acknowledged` | `expired` |  |

Besonderheiten:

- `acknowledge`: Alle Beteiligten dieser Rollen müssen handeln. Bestätigt `name`, `text`.
- `reply`: Auch bei veraltetem Stand möglich.
- `lapse`: Nur für Fristen und Programme.
- `expire`: Nur für Fristen und Programme.

| Feld | Typ | Bezeichnung |
| --- | --- | --- |
| `kind` | `choice`, `note`, `decision`, `judgment`, `summons`, `certificate`, `other` | Art |
| `name` | `text`, höchstens 200 Zeichen | Titel |
| `text` | `longtext` | Text |
| `annexes` | `files` | Anlagen |
| `replyUntil` | `date` | Bestätigung erbeten bis |
| `validUntil` | `date` | Befristet bis |
| `remark` | `longtext`, höchstens 5000 Zeichen | Bemerkung |
| `reason` | `longtext`, höchstens 5000 Zeichen | Begründung |
| `reply` | `longtext`, höchstens 50000 Zeichen | Stellungnahme |
| `attachments` | `files` | Anlagen |

### Diplomatie

#### `accreditation`: Akkreditierung

Ein Staat entsendet eine Vertretung. Der Gaststaat erteilt sein Einverständnis und akkreditiert die Person nach Vorlage des Beglaubigungsschreibens.

Eröffnet von `sender`. Das Protokoll führt der Staat von `receiver`.

| Rolle | Bezeichnung | Arten | Anzahl |
| --- | --- | --- | --- |
| `sender` | Entsendender Staat | `state`, `organization`, `institution` | 1 |
| `envoy` | Vertreter | `person` | 1 |
| `receiver` | Gaststaat | `state`, `organization`, `institution` | 1 |

Zustände: `requested` Einverständnis erbeten, `agreed` Einverständnis erteilt, `accredited` Akkreditiert, `refused` Abgelehnt (Ende), `withdrawn` Zurückgezogen (Ende), `recalled` Abberufen (Ende), `expelled` Unerwünschte Person (Ende).

| Aktion | Wer | Von | Nach | Felder |
| --- | --- | --- | --- | --- |
| `open` Einverständnis erbitten | `sender` |  | `requested` | **rank**, **mission**, curriculum |
| `agree` Einverständnis erteilen | `receiver` | `requested` | `agreed` |  |
| `refuse` Einverständnis verweigern | `receiver` | `requested`, `agreed` | `refused` | reason |
| `present` Beglaubigungsschreiben überreichen | `envoy`, `sender` | `agreed` |  | **letter** |
| `accredit` Akkreditieren | `receiver` | `agreed` | `accredited` | **validFrom**, validUntil |
| `withdraw` Gesuch zurückziehen | `sender` | `requested`, `agreed` | `withdrawn` |  |
| `recall` Vertreter abberufen | `sender` | `accredited` | `recalled` | reason |
| `expel` Zur unerwünschten Person erklären | `receiver` | `accredited` | `expelled` | **reason** |

Besonderheiten:

- `accredit`: Stellt einen Nachweis `accreditation` für `envoy` aus mit `rank`, `mission`.
- `recall`: Setzt den Nachweis auf `revoked`.
- `expel`: Setzt den Nachweis auf `revoked`.

| Feld | Typ | Bezeichnung |
| --- | --- | --- |
| `rank` | `choice`, `ambassador`, `charge`, `consul`, `attache`, `special` | Rang |
| `mission` | `text`, höchstens 200 Zeichen | Vertretung |
| `curriculum` | `longtext`, höchstens 20000 Zeichen | Angaben zur Person |
| `reason` | `longtext`, höchstens 5000 Zeichen | Begründung |
| `letter` | `longtext`, höchstens 20000 Zeichen | Beglaubigungsschreiben |
| `validFrom` | `date` | Wirksam ab |
| `validUntil` | `date` | Befristet bis |

#### `diplomacy.relations`: Diplomatische Beziehungen

Zwei Staaten nehmen diplomatische Beziehungen auf, passen sie an, setzen sie aus oder brechen sie ab.

Eröffnet von `proposer`. Das Protokoll führt der Staat von `partner`.

| Rolle | Bezeichnung | Arten | Anzahl |
| --- | --- | --- | --- |
| `proposer` | Vorschlagender Staat | `state`, `organization` | 1 |
| `partner` | Partnerstaat | `state`, `organization` | 1 |

Zustände: `proposed` Vorgeschlagen, `established` Aufgenommen, `suspended` Ausgesetzt, `declined` Abgelehnt (Ende), `withdrawn` Zurückgezogen (Ende), `ended` Abgebrochen (Ende).

| Aktion | Wer | Von | Nach | Felder |
| --- | --- | --- | --- | --- |
| `open` Beziehungen vorschlagen | `proposer` |  | `proposed` | **level**, note |
| `accept` Beziehungen aufnehmen | `partner` | `proposed` | `established` | reply |
| `decline` Vorschlag ablehnen | `partner` | `proposed` | `declined` | **reason** |
| `withdraw` Vorschlag zurückziehen | `proposer` | `proposed` | `withdrawn` |  |
| `note` Note übermitteln | `proposer`, `partner` | `established`, `suspended` |  | **message**, attachments |
| `suspend` Beziehungen aussetzen | `proposer`, `partner` | `established` | `suspended` | **reason** |
| `resume` Wiederaufnahme zustimmen | `proposer`, `partner` | `suspended` | `established` |  |
| `end` Beziehungen abbrechen | `proposer`, `partner` | `established`, `suspended` | `ended` | **reason** |

Besonderheiten:

- `note`: Auch bei veraltetem Stand möglich.
- `suspend`: Zustimmungen verfallen: `resume`.
- `resume`: Alle Beteiligten dieser Rollen müssen handeln.

| Feld | Typ | Bezeichnung |
| --- | --- | --- |
| `level` | `choice`, `embassy`, `legation`, `consulate`, `contact` | Vertretung durch |
| `note` | `longtext`, höchstens 20000 Zeichen | Note an die Regierung |
| `reply` | `longtext`, höchstens 20000 Zeichen | Antwortnote |
| `reason` | `longtext`, höchstens 5000 Zeichen | Begründung |
| `message` | `longtext`, höchstens 20000 Zeichen | Note |
| `attachments` | `files` | Anlagen |

#### `treaty`: Vertrag

Zwei oder mehr Staaten verhandeln einen Text, unterzeichnen und ratifizieren dieselbe Fassung. Jede Änderung des Textes löscht frühere Zustimmungen.

Eröffnet von `party`. Das Protokoll führt der Staat des Eröffnenden.

| Rolle | Bezeichnung | Arten | Anzahl |
| --- | --- | --- | --- |
| `party` | Vertragspartei | `state`, `organization` | 2 bis 50 |

Zustände: `negotiation` In Verhandlung, `signature` Zur Unterzeichnung, `ratification` Zur Ratifikation, `in_force` In Kraft, `rejected` Gescheitert (Ende), `terminated` Beendet (Ende).

| Aktion | Wer | Von | Nach | Felder |
| --- | --- | --- | --- | --- |
| `open` Vertrag vorschlagen | `party` |  | `negotiation` | **name**, **text**, note, annexes |
| `revise` Neue Fassung vorschlagen | `party` | `negotiation`, `signature` | `negotiation` | **name**, **text**, note |
| `comment` Anmerkung schreiben | `party` | `negotiation`, `signature`, `ratification`, `in_force` |  | **comment** |
| `agree` Fassung zustimmen | `party` | `negotiation` | `signature` |  |
| `sign` Unterzeichnen | `party` | `signature` | `ratification` | place |
| `ratify` Ratifikation erklären | `party` | `ratification` | `in_force` | basis |
| `reject` Vertrag ablehnen | `party` | `negotiation`, `signature`, `ratification` | `rejected` | **reason** |
| `terminate` Vertrag kündigen | `party` | `in_force` | `terminated` | **reason** |

Besonderheiten:

- `revise`: Zustimmungen verfallen: `agree`, `sign`. Leert `note`.
- `comment`: Auch bei veraltetem Stand möglich.
- `agree`: Alle Beteiligten dieser Rollen müssen handeln. Bestätigt `name`, `text`.
- `sign`: Alle Beteiligten dieser Rollen müssen handeln. Bestätigt `name`, `text`.
- `ratify`: Alle Beteiligten dieser Rollen müssen handeln. Bestätigt `name`, `text`.

| Feld | Typ | Bezeichnung |
| --- | --- | --- |
| `name` | `text`, höchstens 200 Zeichen | Name des Vertrags |
| `text` | `longtext` | Vertragstext |
| `note` | `longtext`, höchstens 5000 Zeichen | Anmerkung zur Fassung |
| `annexes` | `files` | Anlagen |
| `comment` | `longtext`, höchstens 10000 Zeichen | Anmerkung |
| `place` | `text`, höchstens 120 Zeichen | Ort der Unterzeichnung |
| `basis` | `text`, höchstens 250 Zeichen | Grundlage der Ratifikation |
| `reason` | `longtext`, höchstens 5000 Zeichen | Begründung |

### Wirtschaft

#### `bank.account`: Bankkonto

Ein Teilnehmer eröffnet ein Konto oder Depot bei einer Bank, auch in einem anderen Staat. Der Vorgang bleibt für die Dauer des Kontos offen und liefert Kontoauszüge.

Eröffnet von `customer`. Das Protokoll führt der Staat von `bank`.

| Rolle | Bezeichnung | Arten | Anzahl |
| --- | --- | --- | --- |
| `customer` | Kunde | alle | 1 |
| `bank` | Bank | `bank`, `institution`, `company`, `state` | 1 |

Zustände: `applied` Beantragt, `active` Eröffnet, `refused` Abgelehnt (Ende), `withdrawn` Zurückgezogen (Ende), `closed` Geschlossen (Ende).

| Aktion | Wer | Von | Nach | Felder |
| --- | --- | --- | --- | --- |
| `open` Konto beantragen | `customer` |  | `applied` | **accountKind**, currency, purpose, remarks |
| `approve` Konto eröffnen | `bank` | `applied` | `active` | **accountNumber**, conditions |
| `refuse` Antrag ablehnen | `bank` | `applied` | `refused` | **reason** |
| `withdraw` Antrag zurückziehen | `customer` | `applied` | `withdrawn` |  |
| `requestStatement` Kontoauszug anfordern | `customer` | `active` |  | requestedFrom, requestedTo |
| `statement` Kontoauszug senden | `bank` | `active` |  | **periodFrom**, **periodTo**, balances, entries |
| `close` Konto schließen | `customer`, `bank` | `active` | `closed` | reason |

Besonderheiten:

- `requestStatement`: Leert `requestedFrom`, `requestedTo`. Auch bei veraltetem Stand möglich.
- `statement`: Leert `balances`, `entries`. Auch bei veraltetem Stand möglich.

| Feld | Typ | Bezeichnung |
| --- | --- | --- |
| `accountKind` | `choice`, `current`, `depot` | Art des Kontos |
| `currency` | `text`, höchstens 8 Zeichen | Währung |
| `purpose` | `text`, höchstens 200 Zeichen | Verwendung |
| `remarks` | `longtext`, höchstens 5000 Zeichen | Bemerkungen |
| `accountNumber` | `text`, höchstens 60 Zeichen | Kontonummer |
| `conditions` | `longtext`, höchstens 5000 Zeichen | Bedingungen |
| `reason` | `longtext`, höchstens 5000 Zeichen | Begründung |
| `requestedFrom` | `date` | Von |
| `requestedTo` | `date` | Bis |
| `periodFrom` | `date` | Auszug von |
| `periodTo` | `date` | Auszug bis |
| `balances` | `list`, höchstens 100 Zeilen | Bestand am Ende |
| `balances.asset` | `text`, höchstens 100 Zeichen | Währung oder Wertpapier (Pflicht) |
| `balances.issuer` | `text`, höchstens 100 Zeichen | Herausgeber |
| `balances.opening` | `decimal` | Anfangsbestand (Pflicht) |
| `balances.closing` | `decimal` | Endbestand (Pflicht) |
| `entries` | `list`, höchstens 200 Zeilen | Umsätze |
| `entries.date` | `date` | Datum (Pflicht) |
| `entries.text` | `text`, höchstens 200 Zeichen | Text |
| `entries.counterparty` | `text`, höchstens 120 Zeichen | Gegenseite |
| `entries.amount` | `decimal` | Betrag (Pflicht) |
| `entries.asset` | `text`, höchstens 100 Zeichen | Währung oder Wertpapier (Pflicht) |
| `entries.issuer` | `text`, höchstens 100 Zeichen | Herausgeber |

#### `bank.loan`: Kredit

Ein Teilnehmer leiht sich Geld bei einer Bank, auch in einem anderen Staat. Die Bank führt das Protokoll und hält jede Zahlung fest. Der Vorgang bleibt offen, bis der Kredit getilgt ist.

Eröffnet von `customer`. Das Protokoll führt der Staat von `bank`.

| Rolle | Bezeichnung | Arten | Anzahl |
| --- | --- | --- | --- |
| `customer` | Kunde | alle | 1 |
| `bank` | Bank | `bank`, `institution`, `company`, `state` | 1 |

Zustände: `applied` Beantragt, `offered` Angebot liegt vor, `accepted` Angenommen, Auszahlung steht aus, `active` Läuft, `overdue` Im Verzug, `called` Gekündigt, `repaid` Getilgt (Ende), `refused` Abgelehnt (Ende), `declined` Angebot ausgeschlagen (Ende), `withdrawn` Zurückgezogen (Ende), `waived` Restschuld erlassen (Ende).

| Aktion | Wer | Von | Nach | Felder |
| --- | --- | --- | --- | --- |
| `open` Kredit beantragen | `customer` |  | `applied` | **amount**, **purpose**, installmentsWanted, intervalWanted, collateralOffered, remarks |
| `offer` Angebot machen | `bank` | `applied`, `offered` | `offered` | **principal**, **decimals**, **annualRate**, **installments**, **interval**, **repayment**, **firstDue**, **extraEffect**, lateFee, collateral, terms, validUntil, **schedule**, **totalInterest**, payeeBank, payeeAccount |
| `accept` Angebot annehmen | `customer` | `offered` | `accepted` | payoutBank, payoutAccount, directDebit |
| `decline` Angebot ausschlagen | `customer` | `offered` | `declined` | reason |
| `withdraw` Antrag zurückziehen | `customer` | `applied` | `withdrawn` |  |
| `refuse` Kredit ablehnen | `bank` | `applied`, `offered`, `accepted` | `refused` | **reason** |
| `disburse` Kredit auszahlen | `bank` | `accepted` | `active` | **disbursedOn**, **payoutMethod**, payoutPayment, payoutNote, firstDue, schedule |
| `reportPayment` Zahlung melden | `customer` | `active`, `overdue`, `called` |  | **reportedAmount**, **paidOn**, **method**, debitAccount, payment, paymentNote |
| `rejectReport` Zahlung nicht gefunden | `bank` | `active`, `overdue`, `called` |  | **reason** |
| `recordPayment` Zahlung festhalten, nichts mehr überfällig | `bank` | `active`, `overdue` | `active` | **received**, **receivedOn**, **feePart**, **interestPart**, **principalPart**, **outstanding**, payment, recordNote, schedule |
| `recordPartial` Teilzahlung festhalten, es bleibt etwas fällig | `bank` | `active`, `overdue`, `called` |  | **received**, **receivedOn**, **feePart**, **interestPart**, **principalPart**, **outstanding**, payment, recordNote, schedule |
| `recordFinal` Letzte Zahlung festhalten, Kredit getilgt | `bank` | `active`, `overdue`, `called` | `repaid` | **received**, **receivedOn**, **feePart**, **interestPart**, **principalPart**, **outstanding**, payment, recordNote |
| `remind` Mahnen | `bank` | `active`, `overdue` | `overdue` | **overdueAmount**, **overdueUpTo**, reminderFee, payUntil, reminderNote |
| `call` Kredit kündigen | `bank` | `overdue` | `called` | **dueAmount**, payUntil, **callReason** |
| `waive` Restschuld erlassen | `bank` | `active`, `overdue`, `called` | `waived` | **waivedAmount**, waiveNote |

Besonderheiten:

- `offer`: Leert `lateFee`, `collateral`, `terms`, `validUntil`, `payeeBank`, `payeeAccount`.
- `reportPayment`: Leert `debitAccount`, `payment`, `paymentNote`, `reason`.
- `recordPayment`: Leert `payment`, `recordNote`, `reason`.
- `recordPartial`: Leert `payment`, `recordNote`, `reason`.
- `recordFinal`: Leert `payment`, `recordNote`, `reason`.
- `remind`: Leert `reminderNote`, `payUntil`.
- `call`: Leert `payUntil`.

| Feld | Typ | Bezeichnung |
| --- | --- | --- |
| `amount` | `money` | Gewünschter Betrag |
| `purpose` | `text`, höchstens 200 Zeichen | Wofür |
| `installmentsWanted` | `integer`, ab 1, höchstens 120 | Gewünschte Zahl der Raten |
| `intervalWanted` | `choice`, `day`, `week`, `month`, `quarter`, `year` | Gewünschter Abstand der Raten |
| `collateralOffered` | `longtext`, höchstens 5000 Zeichen | Angebotene Sicherheiten |
| `remarks` | `longtext`, höchstens 5000 Zeichen | Bemerkungen |
| `principal` | `money` | Kreditbetrag |
| `decimals` | `integer`, ab 0, höchstens 4 | Nachkommastellen der Währung |
| `annualRate` | `decimal`, ab 0 | Zins im Jahr in Prozent |
| `installments` | `integer`, ab 1, höchstens 120 | Zahl der Raten |
| `interval` | `choice`, `day`, `week`, `month`, `quarter`, `year` | Abstand der Raten |
| `repayment` | `choice`, `annuity`, `linear`, `bullet` | Art der Tilgung |
| `firstDue` | `date` | Erste Rate am / Neue erste Rate am |
| `extraEffect` | `choice`, `shorter`, `lower` | Eine Sondertilgung |
| `lateFee` | `decimal`, ab 0 | Gebühr je Mahnung |
| `collateral` | `longtext`, höchstens 5000 Zeichen | Sicherheiten |
| `terms` | `longtext`, höchstens 10000 Zeichen | Weitere Bedingungen |
| `validUntil` | `date` | Angebot gilt bis |
| `schedule` | `list`, höchstens 120 Zeilen | Tilgungsplan / Neuer Tilgungsplan / Neuer Tilgungsplan ab der nächsten offenen Rate |
| `schedule.number` | `integer`, ab 1 | Rate (Pflicht) |
| `schedule.due` | `date` | Fällig am (Pflicht) |
| `schedule.payment` | `decimal` | Betrag (Pflicht) |
| `schedule.interest` | `decimal` | Zinsen (Pflicht) |
| `schedule.principal` | `decimal` | Tilgung (Pflicht) |
| `schedule.balance` | `decimal` | Restschuld danach (Pflicht) |
| `totalInterest` | `money` | Zinsen insgesamt |
| `payeeBank` | `entity` | Raten an die Bank |
| `payeeAccount` | `text`, höchstens 60 Zeichen | Raten auf das Konto |
| `payoutBank` | `entity` | Auszahlung an die Bank |
| `payoutAccount` | `text`, höchstens 60 Zeichen | Auszahlung auf das Konto |
| `directDebit` | `boolean` | Raten automatisch von diesem Konto zahlen |
| `reason` | `longtext`, höchstens 5000 Zeichen / `longtext`, höchstens 2000 Zeichen | Begründung |
| `disbursedOn` | `date` | Ausgezahlt am |
| `payoutMethod` | `choice`, `account`, `transfer`, `cash`, `other` | Zahlungsweg |
| `payoutPayment` | `reference` | Überweisung der Auszahlung |
| `payoutNote` | `text`, höchstens 250 Zeichen | Hinweis zur Auszahlung |
| `reportedAmount` | `money` | Gezahlter Betrag |
| `paidOn` | `date` | Gezahlt am |
| `method` | `choice`, `account`, `transfer`, `cash`, `other` | Zahlungsweg |
| `debitAccount` | `text`, höchstens 60 Zeichen | Abzubuchen vom Konto |
| `payment` | `reference` | Überweisung |
| `paymentNote` | `text`, höchstens 250 Zeichen | Hinweis zur Zahlung |
| `received` | `money` | Eingegangener Betrag |
| `receivedOn` | `date` | Eingegangen am |
| `feePart` | `decimal`, ab 0 | Davon Gebühren |
| `interestPart` | `decimal`, ab 0 | Davon Zinsen |
| `principalPart` | `decimal`, ab 0 | Davon Tilgung |
| `outstanding` | `money` | Restschuld danach |
| `recordNote` | `text`, höchstens 250 Zeichen | Hinweis der Bank |
| `overdueAmount` | `money` | Überfälliger Betrag |
| `overdueUpTo` | `integer`, ab 1 | Überfällig bis Rate |
| `reminderFee` | `decimal`, ab 0 | Gebühr dieser Mahnung |
| `payUntil` | `date` | Zahlbar bis |
| `reminderNote` | `longtext`, höchstens 5000 Zeichen | Text der Mahnung |
| `dueAmount` | `money` | Sofort fälliger Betrag |
| `callReason` | `longtext`, höchstens 5000 Zeichen | Begründung |
| `waivedAmount` | `money` | Erlassener Betrag |
| `waiveNote` | `longtext`, höchstens 5000 Zeichen | Begründung |

#### `payment.settlement`: Bankenausgleich

Zwei Banken gleichen offene Verrechnungspositionen aus. Die Bank mit der Schuld schlägt vor, die Bank mit der Forderung führt das Protokoll und bestätigt.

Eröffnet von `debtorBank`. Das Protokoll führt der Staat von `creditorBank`.

| Rolle | Bezeichnung | Arten | Anzahl |
| --- | --- | --- | --- |
| `debtorBank` | Bank mit der Schuld | `bank`, `institution`, `company`, `state` | 1 |
| `creditorBank` | Bank mit der Forderung | `bank`, `institution`, `company`, `state` | 1 |

Zustände: `proposed` Vorgeschlagen, `settled` Ausgeglichen (Ende), `refused` Abgelehnt (Ende), `withdrawn` Zurückgezogen (Ende).

| Aktion | Wer | Von | Nach | Felder |
| --- | --- | --- | --- | --- |
| `open` Ausgleich vorschlagen | `debtorBank` |  | `proposed` | **amount**, **method**, counterAmount, note |
| `confirm` Ausgleich bestätigen | `creditorBank` | `proposed` | `settled` |  |
| `refuse` Ausgleich ablehnen | `creditorBank` | `proposed` | `refused` | **reason** |
| `withdraw` Vorschlag zurückziehen | `debtorBank` | `proposed` | `withdrawn` |  |

| Feld | Typ | Bezeichnung |
| --- | --- | --- |
| `amount` | `money` | Auszugleichender Betrag |
| `method` | `choice`, `reserve`, `exchange`, `waiver` | Art des Ausgleichs |
| `counterAmount` | `money` | Gegenwert |
| `note` | `longtext`, höchstens 2000 Zeichen | Bemerkung |
| `reason` | `longtext`, höchstens 2000 Zeichen | Begründung |

#### `payment.transfer`: Überweisung

Geld fließt von einem Konto zu einem Konto bei einer Bank in einem anderen Staat. Die Bank des Empfängers führt das Protokoll und schreibt gut. Erst mit der Gutschrift buchen beide Seiten.

Eröffnet von `payer`. Das Protokoll führt der Staat von `payeeBank`.

| Rolle | Bezeichnung | Arten | Anzahl |
| --- | --- | --- | --- |
| `payerBank` | Bank des Zahlers | `bank`, `institution`, `company`, `state` | 1 |
| `payeeBank` | Bank des Empfängers | `bank`, `institution`, `company`, `state` | 1 |
| `payer` | Zahler | alle | 1 |
| `payee` | Empfänger | alle | 1 |

Zustände: `submitted` Beauftragt, `authorized` Freigegeben, `completed` Gutgeschrieben (Ende), `declined` Bank des Zahlers lehnt ab (Ende), `rejected` Bank des Empfängers lehnt ab (Ende), `cancelled` Zurückgezogen (Ende).

| Aktion | Wer | Von | Nach | Felder |
| --- | --- | --- | --- | --- |
| `open` Geld überweisen | `payer` |  | `submitted` | **amount**, payerAccount, **payeeAccount**, **purpose**, invoice, loan |
| `authorize` Zahlung freigeben | `payerBank` | `submitted` | `authorized` |  |
| `decline` Freigabe verweigern | `payerBank` | `submitted` | `declined` | **reason** |
| `credit` Gutschreiben | `payeeBank` | `submitted`, `authorized` | `completed` |  |
| `reject` Zahlung zurückweisen | `payeeBank` | `submitted`, `authorized` | `rejected` | **reason** |
| `cancel` Überweisung zurückziehen | `payer` | `submitted`, `authorized` | `cancelled` |  |

| Feld | Typ | Bezeichnung |
| --- | --- | --- |
| `amount` | `money` | Betrag |
| `payerAccount` | `text`, höchstens 60 Zeichen | Konto des Zahlers |
| `payeeAccount` | `text`, höchstens 60 Zeichen | Konto des Empfängers |
| `purpose` | `text`, höchstens 200 Zeichen | Verwendungszweck |
| `invoice` | `reference` | Rechnung |
| `loan` | `reference` | Kredit |
| `reason` | `longtext`, höchstens 2000 Zeichen | Begründung |

#### `securities.order`: Wertpapierauftrag

Ein Teilnehmer beauftragt eine Börse, auch in einem anderen Staat, Wertpapiere zu kaufen oder zu verkaufen. Geldkonto und Depot führt er dort, etwa über den Vorgang „Bankkonto“. Die Börse prüft die Deckung und meldet jede Ausführung.

Eröffnet von `client`. Das Protokoll führt der Staat von `exchange`.

| Rolle | Bezeichnung | Arten | Anzahl |
| --- | --- | --- | --- |
| `client` | Auftraggeber | alle | 1 |
| `exchange` | Börse | `institution`, `company`, `bank`, `state` | 1 |

Zustände: `submitted` Erteilt, `working` Im Orderbuch, `filled` Ausgeführt (Ende), `cancelled` Gestrichen (Ende), `refused` Abgelehnt (Ende).

| Aktion | Wer | Von | Nach | Felder |
| --- | --- | --- | --- | --- |
| `open` Auftrag erteilen | `client` |  | `submitted` | **symbol**, **side**, **quantity**, limit, validUntil, **account**, **depot** |
| `report` Stand melden | `exchange` | `submitted`, `working` | `working` | **filled**, executions |
| `complete` Ausführung melden | `exchange` | `submitted`, `working` | `filled` | **filled**, executions |
| `refuse` Auftrag ablehnen | `exchange` | `submitted` | `refused` | **reason** |
| `requestCancel` Streichung verlangen | `client` | `submitted`, `working` |  | cancelNote |
| `end` Auftrag streichen | `exchange` | `submitted`, `working` | `cancelled` | **filled**, reason |

Besonderheiten:

- `requestCancel`: Auch bei veraltetem Stand möglich.

| Feld | Typ | Bezeichnung |
| --- | --- | --- |
| `symbol` | `text`, höchstens 40 Zeichen | Wertpapier |
| `side` | `choice`, `buy`, `sell` | Richtung |
| `quantity` | `integer`, ab 1, höchstens 1000000000 | Stückzahl |
| `limit` | `money` | Preisgrenze je Stück |
| `validUntil` | `datetime` | Gültig bis |
| `account` | `text`, höchstens 60 Zeichen | Geldkonto bei einer Bank im Staat der Börse |
| `depot` | `text`, höchstens 60 Zeichen | Depot im Staat der Börse |
| `filled` | `integer`, ab 0 / `integer`, ab 1 | Bisher ausgeführt / Ausgeführt / Vorher ausgeführt |
| `executions` | `list`, höchstens 200 Zeilen | Ausführungen |
| `executions.id` | `text`, höchstens 100 Zeichen | Kennung (Pflicht) |
| `executions.quantity` | `integer`, ab 1 | Stück (Pflicht) |
| `executions.price` | `money` | Preis je Stück (Pflicht) |
| `executions.fee` | `money` | Gebühr |
| `executions.time` | `datetime` | Zeit (Pflicht) |
| `reason` | `longtext`, höchstens 5000 Zeichen | Begründung |
| `cancelNote` | `text`, höchstens 250 Zeichen | Anmerkung |

#### `trade.invoice`: Rechnung

Eine Forderung mit Positionen, Steuer und Fälligkeit. Der Aussteller führt das Protokoll und bestätigt den Zahlungseingang. Der Empfänger meldet die Zahlung oder erhebt Einspruch.

Eröffnet von `issuer`. Das Protokoll führt der Staat des Eröffnenden.

| Rolle | Bezeichnung | Arten | Anzahl |
| --- | --- | --- | --- |
| `issuer` | Aussteller | alle | 1 |
| `recipient` | Empfänger | alle | 1 |

Zustände: `issued` Offen, `reported` Zahlung gemeldet, `disputed` Einspruch erhoben, `paid` Bezahlt (Ende), `cancelled` Storniert (Ende).

| Aktion | Wer | Von | Nach | Felder |
| --- | --- | --- | --- | --- |
| `open` Rechnung stellen | `issuer` |  | `issued` | **number**, order, **invoiceDate**, dueDate, **items**, **netTotal**, taxes, taxTotal, **total**, decimals, payeeBank, payeeAccount, paymentReference, remarks |
| `reportPayment` Zahlung melden | `recipient` | `issued` | `reported` | **paidAmount**, paidOn, **method**, payment, paymentNote |
| `confirmPayment` Zahlung vollständig erhalten | `issuer` | `issued`, `reported` | `paid` | **receivedAmount**, receivedOn, payment |
| `confirmPartial` Teilzahlung erhalten | `issuer` | `issued`, `reported` | `issued` | **receivedAmount**, receivedOn, payment |
| `rejectPayment` Zahlung nicht gefunden | `issuer` | `reported` | `issued` | **reason** |
| `dispute` Einspruch erheben | `recipient` | `issued`, `reported` | `disputed` | **reason** |
| `answerDispute` Einspruch zurückweisen | `issuer` | `disputed` | `issued` | **answer** |
| `cancel` Rechnung stornieren | `issuer` | `issued`, `reported`, `disputed` | `cancelled` | **reason** |

Besonderheiten:

- `reportPayment`: Leert `paidOn`, `payment`, `paymentNote`, `reason`.
- `confirmPartial`: Leert `reason`.
- `dispute`: Leert `answer`.

| Feld | Typ | Bezeichnung |
| --- | --- | --- |
| `number` | `text`, höchstens 60 Zeichen | Rechnungsnummer |
| `order` | `reference` | Bestellung |
| `invoiceDate` | `date` | Rechnungsdatum |
| `dueDate` | `date` | Zahlbar bis |
| `items` | `list`, höchstens 100 Zeilen | Positionen |
| `items.position` | `integer`, ab 1 | Position der Bestellung |
| `items.name` | `text`, höchstens 120 Zeichen | Bezeichnung (Pflicht) |
| `items.quantity` | `decimal`, ab 0 | Menge (Pflicht) |
| `items.unit` | `text`, höchstens 30 Zeichen | Einheit |
| `items.unitPrice` | `money` | Preis je Einheit, netto (Pflicht) |
| `items.net` | `money` | Betrag netto (Pflicht) |
| `items.taxRate` | `decimal`, ab 0, höchstens 100 | Steuersatz in Prozent |
| `items.category` | `text`, höchstens 60 Zeichen | Warengruppe |
| `items.product` | `text`, höchstens 60 Zeichen | Artikelkennung |
| `netTotal` | `money` | Summe netto |
| `taxes` | `list`, höchstens 20 Zeilen | Steuer |
| `taxes.rate` | `decimal`, ab 0, höchstens 100 | Satz in Prozent (Pflicht) |
| `taxes.base` | `money` | Bemessungsgrundlage (Pflicht) |
| `taxes.amount` | `money` | Steuerbetrag (Pflicht) |
| `taxTotal` | `money` | Steuer gesamt |
| `total` | `money` | Rechnungsbetrag |
| `decimals` | `integer`, ab 0, höchstens 4 | Nachkommastellen der Währung |
| `payeeBank` | `entity` | Bank des Ausstellers |
| `payeeAccount` | `text`, höchstens 60 Zeichen | Konto des Ausstellers |
| `paymentReference` | `text`, höchstens 120 Zeichen | Verwendungszweck |
| `remarks` | `longtext`, höchstens 5000 Zeichen | Bemerkungen |
| `paidAmount` | `money` | Gezahlter Betrag |
| `paidOn` | `date` | Gezahlt am |
| `method` | `choice`, `transfer`, `cash`, `offset`, `other` | Zahlungsweg |
| `payment` | `reference` | Überweisung als Vorgang |
| `paymentNote` | `text`, höchstens 250 Zeichen | Hinweis zur Zahlung |
| `receivedAmount` | `money` | Eingegangener Betrag |
| `receivedOn` | `date` | Eingegangen am |
| `reason` | `longtext`, höchstens 5000 Zeichen | Begründung |
| `answer` | `longtext`, höchstens 5000 Zeichen | Antwort |

#### `trade.order`: Bestellung

Ein Käufer bestellt Waren oder Dienste. Der Verkäufer führt das Protokoll, bestätigt oder macht ein Angebot, liefert ganz oder in Teilen. Der Käufer bestätigt den Eingang. Rechnung und Zahlung laufen als eigene Vorgänge und verweisen auf die Bestellung.

Eröffnet von `buyer`. Das Protokoll führt der Staat von `seller`.

| Rolle | Bezeichnung | Arten | Anzahl |
| --- | --- | --- | --- |
| `buyer` | Käufer | alle | 1 |
| `seller` | Verkäufer | alle | 1 |

Zustände: `submitted` Bestellt, `quoted` Angebot liegt vor, `confirmed` Bestätigt, `in_delivery` In Lieferung, `claimed` Reklamiert, `completed` Abgeschlossen (Ende), `refused` Abgelehnt (Ende), `cancelled` Storniert (Ende).

| Aktion | Wer | Von | Nach | Felder |
| --- | --- | --- | --- | --- |
| `open` Bestellen | `buyer` |  | `submitted` | **items**, netTotal, decimals, requestedDelivery, partialDelivery, deliverTo, remarks |
| `quote` Angebot machen | `seller` | `submitted`, `quoted` | `quoted` | **items**, **netTotal**, decimals, validUntil, deliveryDate, terms |
| `accept` Angebot annehmen | `buyer` | `quoted` | `confirmed` |  |
| `confirm` Bestellung bestätigen | `seller` | `submitted` | `confirmed` | deliveryDate, terms |
| `refuse` Bestellung ablehnen | `seller` | `submitted`, `quoted` | `refused` | **reason** |
| `ship` Ware versenden | `seller` | `confirmed`, `in_delivery` | `in_delivery` | **deliveryNote**, **shipped**, carrier, expectedArrival, shippingNote |
| `receive` Eingang bestätigen | `buyer` | `in_delivery`, `claimed` |  | **deliveryNote**, **received**, receiptNote |
| `claim` Reklamieren | `buyer` | `in_delivery` | `claimed` | **claimReason**, claimed, claimFiles |
| `resolve` Reklamation beantworten | `seller` | `claimed` | `in_delivery` | **resolution**, resolutionNote |
| `complete` Bestellung abschließen | `buyer`, `seller` | `in_delivery` | `completed` |  |
| `cancel` Stornieren | `buyer`, `seller` | `submitted`, `quoted`, `confirmed` | `cancelled` | **reason** |

Besonderheiten:

- `quote`: Leert `validUntil`, `deliveryDate`, `terms`.
- `ship`: Leert `carrier`, `expectedArrival`, `shippingNote`.
- `receive`: Leert `receiptNote`. Auch bei veraltetem Stand möglich.
- `claim`: Leert `claimed`, `claimFiles`, `resolution`, `resolutionNote`.

| Feld | Typ | Bezeichnung |
| --- | --- | --- |
| `items` | `list`, höchstens 100 Zeilen | Positionen |
| `items.name` | `text`, höchstens 120 Zeichen | Bezeichnung (Pflicht) |
| `items.quantity` | `decimal`, ab 0 | Menge (Pflicht) |
| `items.unit` | `text`, höchstens 30 Zeichen | Einheit (Pflicht) |
| `items.unitPrice` | `money` | Preis je Einheit, netto (teils Pflicht) |
| `items.category` | `text`, höchstens 60 Zeichen | Warengruppe |
| `items.product` | `text`, höchstens 60 Zeichen | Artikelkennung |
| `items.origin` | `text`, höchstens 100 Zeichen | Herkunftsstaat |
| `items.service` | `boolean` | Dienstleistung |
| `items.offer` | `text`, höchstens 80 Zeichen | Angebotskennung |
| `netTotal` | `money` | Summe netto |
| `decimals` | `integer`, ab 0, höchstens 4 | Nachkommastellen der Währung |
| `requestedDelivery` | `date` | Gewünschte Lieferung |
| `partialDelivery` | `boolean` | Teillieferungen sind in Ordnung |
| `deliverTo` | `text`, höchstens 200 Zeichen | Lieferort |
| `remarks` | `longtext`, höchstens 5000 Zeichen | Bemerkungen |
| `validUntil` | `date` | Angebot gültig bis |
| `deliveryDate` | `date` | Voraussichtliche Lieferung |
| `terms` | `longtext`, höchstens 5000 Zeichen | Bedingungen |
| `reason` | `longtext`, höchstens 5000 Zeichen | Begründung |
| `deliveryNote` | `text`, höchstens 60 Zeichen | Nummer des Lieferscheins |
| `shipped` | `list`, höchstens 100 Zeilen | Gelieferte Mengen |
| `shipped.position` | `integer`, ab 1 | Position (Pflicht) |
| `shipped.quantity` | `decimal`, ab 0 | Menge (Pflicht) |
| `carrier` | `text`, höchstens 120 Zeichen | Transport |
| `expectedArrival` | `date` | Voraussichtliche Ankunft |
| `shippingNote` | `longtext`, höchstens 5000 Zeichen | Hinweise zur Lieferung |
| `received` | `list`, höchstens 100 Zeilen | Eingegangene Mengen |
| `received.position` | `integer`, ab 1 | Position (Pflicht) |
| `received.quantity` | `decimal`, ab 0 | Menge (Pflicht) |
| `receiptNote` | `longtext`, höchstens 5000 Zeichen | Abweichungen |
| `claimReason` | `longtext`, höchstens 5000 Zeichen | Was ist nicht in Ordnung? |
| `claimed` | `list`, höchstens 100 Zeilen | Mangelhafte Mengen |
| `claimed.position` | `integer`, ab 1 | Position (Pflicht) |
| `claimed.quantity` | `decimal`, ab 0 | Menge (Pflicht) |
| `claimFiles` | `files` | Belege |
| `resolution` | `choice`, `replacement`, `refund`, `rejected` | Entscheidung |
| `resolutionNote` | `longtext`, höchstens 5000 Zeichen | Erläuterung |

<!-- ENDE -->
