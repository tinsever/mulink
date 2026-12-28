# 01 Grundlagen

Dieses Kapitel ist Teil des Pflichtkerns.

## 1. Begriffe

| Begriff | Bedeutung |
| --- | --- |
| Staat | Eine Micronation mit eigenen Schlüsseln, eigener Kennung und eigener Adresse. |
| Server | Eine Installation der µLink-Software. Auf einem Server können mehrere Staaten zu Hause sein. |
| Betreiber | Der Mensch, der den Server technisch verwaltet. |
| Teilnehmer | Jemand oder etwas, das handeln kann: eine Figur, eine Behörde, ein Unternehmen oder der Staat selbst. |
| Figur | Ein Teilnehmer der Art `person`, den ein Spieler führt. |
| Konto | Die Anmeldung eines Spielers auf dem Server seines Staates. Konten kommen im Protokoll nicht vor. |
| Partner | Ein anderer Staat, mit dem eine Verbindung besteht. |
| Nachricht | Ein unterschriebener Umschlag von Staat zu Staat. |
| Quittung | Die unterschriebene Antwort auf eine Nachricht. |
| Vorgang | Ein gemeinsames Verfahren mit festen Regeln, etwa ein Visum. |
| Vorgangsart | Die Beschreibung dieser Regeln. |
| Schritt | Eine unterschriebene Handlung in einem Vorgang. |
| Eintrag | Ein Schritt, den der protokollführende Staat nummeriert und unterschrieben hat. |
| Protokollführender Staat | Der Staat, der die Reihenfolge der Schritte eines Vorgangs festlegt. |
| Nachweis | Ein unterschriebenes Dokument über einen Teilnehmer, etwa ein Reisepass. |

## 2. Staatskennung

Die Kennung eines Staates folgt aus seinem ersten Stammschlüssel. Sie ändert sich nie, auch nicht bei Umzug, Umbenennung oder Schlüsselwechsel.

So entsteht sie:

1. Nimm den öffentlichen Stammschlüssel. Das sind 32 Byte (Ed25519).
2. Berechne SHA-256 über diese 32 Byte.
3. Nimm die ersten 20 Byte der Prüfsumme.
4. Kodiere sie in Base32 nach RFC 4648, Abschnitt 6, in Kleinbuchstaben und ohne Auffüllzeichen. Das ergibt 32 Zeichen aus `a` bis `z` und `2` bis `7`.
5. Stelle `mn_` voran.

Form: `^mn_[a-z2-7]{32}$`. Beispiel: `mn_izspmjwf7on7r6ngphovvs6fzua3epbq`.

Kennungen werden Byte für Byte verglichen. Ein Empfänger MUSS Großbuchstaben ablehnen.

## 3. Teilnehmerkennung

Eine Teilnehmerkennung besteht aus der Staatskennung, einem Punkt und einem lokalen Teil.

Form: `^mn_[a-z2-7]{32}\.[a-z0-9]{1,40}$`

- Der lokale Teil `state` bezeichnet den Staat selbst als Teilnehmer. Jeder Staat hat diesen Teilnehmer.
- Für alle anderen SOLL der lokale Teil zufällig sein und mindestens 80 Bit Zufall enthalten, zum Beispiel 16 Zeichen Base32.
- Ein lokaler Teil DARF NICHT verraten, zu welchem Konto ein Teilnehmer gehört. Fortlaufende Nummern sind ungeeignet.
- Eine Kennung DARF NICHT ein zweites Mal vergeben werden, auch wenn der Teilnehmer gelöscht wurde.

Der Staat vor dem Punkt ist die Heimat des Teilnehmers. Nur dieser Staat darf in seinem Namen unterschreiben.

## 4. Adressen

Adressen sind für Menschen da. Maßgeblich ist immer die Kennung. Eine Adresse kann sich ändern oder den Besitzer wechseln.

### 4.1 Staatsadresse

Eine Staatsadresse ist ein Hostname, wahlweise mit Port und Pfad: `navaria.example`, `host.example/forum`, `navaria.example:8443`.

Regeln der Normalform:

1. Der Host steht in Kleinbuchstaben. Namen mit Umlauten stehen in der ASCII-Form nach IDNA (A-Label, beginnt mit `xn--`).
2. Jeder Namensteil hat höchstens 63 Zeichen aus `a` bis `z`, `0` bis `9` und Bindestrich. Er beginnt und endet nicht mit einem Bindestrich. IPv6-Adressen stehen in eckigen Klammern.
3. Der Port entfällt, wenn er 443 ist.
4. Der Pfad besteht aus Teilen mit den Zeichen `A` bis `Z`, `a` bis `z`, `0` bis `9`, `.`, `_`, `~` und `-`. Groß- und Kleinschreibung zählt. Die Teile `.` und `..` sind nicht erlaubt.
5. Die Adresse beginnt nicht mit `https://` und endet nicht mit einem Schrägstrich.
6. Host, Port und Pfad sind zusammen höchstens 200 Zeichen lang. Der Doppelpunkt vor dem Port zählt mit, der Schrägstrich zwischen Host und Pfad nicht.

In allen Protokollobjekten MUSS eine Staatsadresse in Normalform stehen.

Menschen tippen Adressen ungenau. Eine Umsetzung SOLL Eingaben so in die Normalform bringen, in dieser Reihenfolge:

1. Leerzeichen am Rand entfernen.
2. `http://` oder `https://` am Anfang entfernen.
3. Alles ab dem ersten `?` oder `#` entfernen.
4. `/.well-known/mulink.json`, `/index.php` und Schrägstriche am Ende entfernen.
5. Den Host in Kleinbuchstaben und in die ASCII-Form bringen.
6. Gegen die Regeln oben prüfen.

### 4.2 Teilnehmeradresse

Eine Teilnehmeradresse ist ein lokaler Name, `@` und die Staatsadresse: `clara.degen@navaria.example`, `amt@host.example/forum`.

Der lokale Name hat 1 bis 64 Zeichen aus `a` bis `z`, `0` bis `9`, `.`, `_` und `-`. Er beginnt und endet mit einem Buchstaben oder einer Ziffer: `^[a-z0-9](?:[a-z0-9._-]{0,62}[a-z0-9])?$`. Bei Eingaben SOLL eine Umsetzung Leerzeichen am Rand und ein `@` am Anfang entfernen und den lokalen Namen in Kleinbuchstaben umwandeln. Getrennt wird am ersten verbleibenden `@`.

Lokaler Name, `@` und Staatsadresse haben zusammen höchstens 255 Zeichen.

Der Teilnehmer `state` SOLL den lokalen Namen `staat` tragen.

Der Teil hinter dem `@` ist eine Behauptung des Absenders. Ein Empfänger, der eine Adresse anzeigt, MUSS diesen Teil durch die Adresse aus dem geprüften Profil des Heimatstaats ersetzen, sobald er das Profil kennt.

### 4.3 Name und Kennung zusammen

Protokollobjekte nennen Teilnehmer in einer Kurzform:

```json
{ "id": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq.k3v7q2m5x8c4b9da", "name": "Clara Degen", "address": "clara.degen@navaria.example", "kind": "person" }
```

`id` und `name` MÜSSEN vorhanden sein. `address` und `kind` SOLLEN vorhanden sein. In `parties` gelten strengere Regeln (Kapitel 05, Abschnitt 3). Namen haben höchstens 120 Zeichen. Einen längeren Namen KANN ein Empfänger kürzen. Ist ein Name oder eine Adresse länger als 255 Zeichen, lehnt er das Objekt mit `invalid_data` ab. Die Arten stehen in [Kapitel 07](07-identitaet-nachweise.md).

## 5. Zeit

Zeitpunkte stehen im Format RFC 3339, mit diesen Einschränkungen:

- Das Datum und die Uhrzeit trennt ein großes `T`.
- Die Zone ist ein großes `Z` oder ein Abstand wie `+02:00`. Sie darf nicht fehlen.
- Höchstens 9 Nachkommastellen der Sekunde. Beim Vergleichen werden sie abgeschnitten.
- Sekunde 60 (Schaltsekunde) ist ungültig.
- Der Tag MUSS im Kalender existieren. `2027-02-29` ist ungültig.

Ein Sender SOLL immer UTC ohne Nachkommastellen schreiben: `2027-01-15T10:00:00Z`.

Ein reines Datum hat die Form `JJJJ-MM-TT`. Wo ein Datum einen Zeitraum begrenzt, gilt UTC. Als Beginn bedeutet es 00:00:00, als Ende 23:59:59 dieses Tages.

**Uhrtoleranz.** Uhren verschiedener Server gehen nie ganz gleich. Die Toleranz beträgt überall 600 Sekunden. Nur bei `expires` einer Nachricht ist sie freiwillig, weil dieser Zeitpunkt ohnehin Reserve hat. Ein Server MUSS seine Uhr mit einem Zeitdienst abgleichen.

## 6. JSON

Alle Protokollobjekte sind JSON nach RFC 8259 in UTF-8.

1. Ein Sender DARF NICHT denselben Schlüssel in einem Objekt zweimal verwenden. Ein Empfänger MUSS solche Objekte entweder ablehnen oder den letzten Wert verwenden. Diese Wahl erlaubt auch RFC 7515, Abschnitt 4.
2. Objekte und Listen sind höchstens 64 Ebenen tief. Tiefere Inhalte MUSS ein Empfänger mit `invalid_request` ablehnen.
3. Ganze Zahlen haben weder Komma noch Exponent und liegen zwischen −9007199254740991 und 9007199254740991.
4. Kommazahlen kommen im Protokoll nur als Zeichenkette vor, etwa `"12.50"`. Ein Sender DARF NICHT Gleitkommazahlen senden.
5. Ein Feld mit dem Wert `null` gilt als nicht vorhanden. Ein Sender SOLL es weglassen. Ausnahmen sind `base` im ersten Schritt eines Vorgangs und `prev` im ersten Eintrag eines Protokolls oder einer Schlüsselakte. Dort MUSS der Sender `null` schreiben.
6. Ein leeres Objekt ist `{}` und nicht `[]`. Das gilt auch tief im Inneren und auch dann, wenn eine Umsetzung den Inhalt an eigene Anwendungen weitergibt.
7. Die Reihenfolge der Schlüssel hat keine Bedeutung.
8. Längen von Texten zählen in Unicode-Codepunkten, wenn nichts anderes dasteht. `ä` und `🙂` zählen je 1, wenn sie aus einem Codepunkt bestehen.
9. Ein Dokument enthält höchstens 50000 Objekte und Listen, über alle Ebenen zusammengezählt. Enthält es mehr, lehnt ein Empfänger es mit `too_large` ab. Der Inhalt eines JWS zählt als eigenes Dokument.

**Warum eine Zahl und nicht nur Byte?** Eine kurze Datei aus lauter leeren Listen braucht nach dem Lesen ein Vielfaches ihrer Länge an Arbeitsspeicher. Eine Grenze in Byte allein hielte sie nicht auf.

**Längen in Byte.** Nennt ein Kapitel eine Länge in Byte für ein Objekt, das nicht als JWS vorliegt, zählt sein JSON in UTF-8 ohne Leerzeichen zwischen den Teilen. `ä` und `/` stehen darin als Zeichen und nicht als `\u00e4` oder `\/`.

**Falsche Typen.** Ein Empfänger MUSS bei jedem Feld, das er verwendet, den Typ prüfen. Steht in einem Pflichtfeld der falsche Typ, lehnt er das Objekt mit `invalid_data` ab, wenn das Kapitel nichts anderes sagt. Bei freiwilligen Angaben für die Anzeige SOLL er nur die Angabe weglassen und das Objekt annehmen.

**Unbekannte Felder.** Ein Empfänger MUSS Felder ignorieren, die er nicht kennt. Er DARF ein Objekt NICHT deswegen ablehnen. Er MUSS unterschriebene Objekte unverändert aufheben und weitergeben, auch mit unbekannten Feldern.

**Keine Umformung.** Unterschrieben werden immer genau die übertragenen Bytes. Niemand muss JSON sortieren oder neu schreiben. Wer ein unterschriebenes Objekt weitergibt, MUSS die ursprüngliche Zeichenkette weitergeben.

## 7. Weitere Werte

| Wert | Form |
| --- | --- |
| UUID | Kleinbuchstaben nach RFC 9562, Varianten `8`, `9`, `a`, `b`, Versionen 1 bis 8: `^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$`. Neue Kennungen SOLLEN zufällig sein (Version 4). |
| Prüfsumme | SHA-256, 64 Hexadezimalzeichen in Kleinbuchstaben |
| Base64url | RFC 4648, Abschnitt 5, ohne `=`. Andere Zeichen, Zeilenumbrüche und überzählige Bits MUSS ein Empfänger ablehnen. |
| Dateiinhalt | Base64 nach RFC 4648, Abschnitt 4, mit `=` am Ende. Überzählige Bits KANN ein Empfänger ablehnen. |
| Dezimalzahl | `^-?(0\|[1-9][0-9]{0,14})(\.[0-9]{1,8})?$` |
| Geldbetrag | Objekt mit `amount`, `currency` und `issuer`, siehe [Kapitel 05](05-vorgaenge.md) |
| Webadresse | Beginnt mit `https://`, ohne Benutzername und Kennwort |

Wer auf dem eigenen Rechner testet, braucht oft `http://`. Ein solcher Testbetrieb ist eine Einstellung der Umsetzung und nicht Teil des Standards. Er DARF NICHT eingeschaltet sein, wenn der Server aus dem Internet erreichbar ist.

Muster gelten immer für die ganze Zeichenkette. In manchen Programmiersprachen passt `$` auch vor einem Zeilenumbruch am Ende. Eine Umsetzung MUSS solche Werte ablehnen.

## 8. Namensräume

Namen ohne Doppelpunkt gehören dem Standard. Das gilt für Vorgangsarten, Ereignisthemen, Nachrichtentypen und Fähigkeiten.

Eigene Namen MÜSSEN mit einem Namensraum beginnen: einem Domainnamen, der dir gehört, und einem Doppelpunkt. Beispiel: `fischerei.example:quota.request`. So können sich zwei Erweiterungen nie in die Quere kommen.

Eine Ausnahme sind Fähigkeiten von Fachmodulen, die der Standard in einem Kapitel nennt, etwa `wisim` und `bank.accounts` in Kapitel 08 und `exchange` in Kapitel 06.

## 9. Versionen und Verträglichkeit

Jedes unterschriebene Objekt und das Hostdokument tragen das Feld `mulink`. In dieser Fassung hat es den Wert `"1.0"`. Eine Ausnahme ist der Ausweis bei der Anmeldung, der dem Format von OpenID Connect folgt.

Ein Empfänger MUSS jeden Wert der Form `^1\.[0-9]+$` annehmen. Alle Versionen 1.x sind miteinander vereinbar. Andere Werte MUSS er mit `unsupported` ablehnen.

**Was sich in 1.x nie ändert:**

- Kennungen, Unterschriften und die Regeln der Schlüsselakte
- Umschlag, Quittung und die Bedeutung vorhandener Fehlerkürzel
- die Auswertung von Vorgängen: Dieselben Einträge ergeben immer denselben Zustand
- eine veröffentlichte Version einer Vorgangsart
- die Bedeutung vorhandener Felder

**Was hinzukommen kann:**

- neue freiwillige Felder. Ein Empfänger ignoriert sie, bis er sie kennt.
- neue Nachrichtentypen, Endpunkte und Fähigkeiten. Ein Sender verwendet sie nur, wenn der Empfänger die Fähigkeit im Profil nennt.
- neue Vorgangsarten und neue Versionen vorhandener Vorgangsarten
- neue Fehlerkürzel. Unbekannte Kürzel behandelt der Absender nach ihrem Feld `temporary`.
- neue Ereignisthemen und neue Arten von Nachweisen

**Versionen von Fähigkeiten.** Jede Fähigkeit nennt eine Liste ganzer Zahlen, etwa `"versions": [1, 2]`. Beide Seiten verwenden die höchste Version, die beide nennen. Gibt es keine gemeinsame, ist die Fähigkeit zwischen ihnen nicht verfügbar. Mit einer neuen Version SOLL eine Umsetzung die vorige noch mindestens ein Jahr anbieten.

Eine unvereinbare Änderung bekommt die Version 2.0. Ein Staat KANN dann beide Fassungen unter verschiedenen Endpunkten anbieten.
