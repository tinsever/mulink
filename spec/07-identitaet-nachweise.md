# 07 Identität und Nachweise

Abschnitte 1 bis 3 gelten für jeden Staat, der Vorgänge, Post, Ereignisse, Nachweise oder die Anmeldung anbietet. Abschnitte 4 bis 7 gehören zur Fähigkeit `credentials`, Abschnitt 8 zur Fähigkeit `login`.

## 1. Teilnehmerprofile

### 1.1 Arten

| Art | Bedeutung |
| --- | --- |
| `state` | Der Staat selbst. Genau einer je Staat, lokaler Teil `state`. |
| `person` | Figur, die ein Spieler führt |
| `institution` | Behörde, Ministerium, Botschaft, Gericht |
| `company` | Unternehmen |
| `bank` | Bank |
| `organization` | Verein, Partei, internationale Organisation |
| `player` | Der Mensch hinter den Figuren, wenn er ausdrücklich selbst auftreten will |

Ein Empfänger behandelt unbekannte Arten bei der Anzeige wie `person`. In der Auswertung von Vorgängen zählt der übermittelte Wert unverändert.

### 1.2 Inhalt

Ein Teilnehmerprofil ist ein JWS vom Typ `mulink-entity+jws`, unterschrieben vom Heimatstaat ([Schema](schemas/entity.schema.json)):

```json
{
  "mulink": "1.0",
  "id": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq.epyjwl6swbhnwakn",
  "state": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq",
  "address": "milan.horn@sorben.example",
  "kind": "person",
  "name": "Milan Horn",
  "status": "active",
  "listed": true,
  "time": "2027-01-15T12:00:00Z",
  "profile": { "title": "Botschafter a. D.", "description": "Beamter aus Neustadt." },
  "offices": [
    { "institution": { "id": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq.cmjadfgsetdd7qvp", "name": "Einwanderungsamt" }, "title": "Visabeamter", "since": "2027-01-02T09:00:00Z" }
  ]
}
```

| Feld | Regel |
| --- | --- |
| `id`, `state`, `address`, `kind`, `name` | Pflicht. `state` ist der Teil von `id` vor dem Punkt und der Unterzeichner. |
| `status` | Pflicht. `active`, `retired` (ruht) oder `moved` (umgezogen, Abschnitt 7) |
| `listed` | Pflicht. `true`, wenn der Teilnehmer im Verzeichnis des Staates steht |
| `time` | Pflicht. Zeitpunkt der Unterschrift |
| `profile` | Freiwillige Angaben: `title`, `description` (höchstens 5000 Zeichen), `image` und `website` (Webadressen), `pronouns`, `successor` (Adresse eines Nachfolgers). Alle sind Zeichenketten. |
| `offices` | Freiwillig, nur bei `person`: öffentliche Ämter, höchstens 50 |
| `movedTo`, `movedFrom` | Nach einem Umzug, Abschnitt 7 |

Fehlen Kennung, Name oder Adresse oder haben sie die falsche Form, ist das Profil ungültig: `invalid_data`. Alle übrigen Angaben prüft der Empfänger einzeln und lässt weg, was den falschen Typ hat, etwa ein Amt ohne `title`.

Nur ein aktiver Teilnehmer kann handeln, Post bekommen und Beteiligter neuer Vorgänge werden. Bestehende Unterschriften, Vorgänge und Nachweise eines ruhenden Teilnehmers behalten ihre Gültigkeit.

### 1.3 Endpunkt `entities`

Der Endpunkt beantwortet GET ohne Anmeldung.

| Aufruf | Antwort |
| --- | --- |
| `?id=<Kennung>` | `{"entity": "<JWS>"}` |
| `?name=<lokaler Name>` | `{"entity": "<JWS>"}` |
| ohne beides | `{"entities": ["<JWS>", …], "next": "<Kennung>"}` |

**Einzeln.** Gibt es den Teilnehmer nicht, ist die Antwort `not_found`. Der Endpunkt MUSS auch Teilnehmer liefern, die nicht im Verzeichnis stehen, ruhen oder umgezogen sind. Wer die Adresse kennt, darf das Profil sehen.

**Liste.** Sie enthält nur aktive Teilnehmer mit `"listed": true`. `q` sucht in Namen. Eine Seite hat höchstens 50 Einträge und KANN bei langen Profilen kürzer sein. Gibt es mehr, steht in `next` der Wert für den Parameter `after`. Fehlt `next`, war es die letzte Seite.

**So wird aus einer Adresse ein Teilnehmer.** Beispiel: `einwanderungsamt@sorben.example`

1. Teile die Adresse am `@`.
2. Finde den Staat zur Adresse dahinter (Kapitel 03, Abschnitt 3), wenn er noch nicht bekannt ist.
3. Rufe `entities?name=einwanderungsamt` ab.
4. Prüfe die Unterschrift als frisches Objekt (Kapitel 02, Abschnitt 5).
5. Prüfe, dass `id` zu diesem Staat gehört und der lokale Name der gesuchte ist.
6. Ersetze den Teil hinter dem `@` durch die Adresse aus dem Staatsprofil.

Eine Adresse ohne `@` steht für den Staat selbst, also für den Teilnehmer `<Staatskennung>.state`.

Ein Empfänger KANN Profile aufheben. Er SOLL sie vor wichtigen Handlungen auffrischen, besonders Ämter.

## 2. Was nie übertragen wird

Ein Spieler kann mehrere Figuren führen, eine davon vielleicht heimlich. Ein Staat DARF folgende Angaben NICHT übertragen, in keinem Feld und auch nicht auf Nachfrage:

1. Konten, Benutzernamen, E-Mail-Adressen, IP-Adressen und Geräte,
2. welche Figuren zum selben Spieler gehören,
3. interne Vermerke, Gründe für Sperren und Anmeldezeiten.

Das gilt auch für mittelbare Hinweise. Kennungen DÜRFEN NICHT aus Kontonummern berechnet werden. Fehlermeldungen DÜRFEN keine anderen Figuren nennen.

Ein Spieler KANN sich selbst zu erkennen geben, etwa mit einem eigenen Teilnehmer der Art `player`. Das MUSS seine bewusste Entscheidung sein.

Fragt ein Staat bei Verdacht auf Missbrauch nach, klären das die Betreiber außerhalb des Protokolls.

## 3. Wer gehandelt hat

Eine Behörde handelt durch einen Menschen in einem Amt. Schritte, Post und Ereignisse nennen deshalb beide: den Teilnehmer, für den gehandelt wird, und in `actor` den Handelnden.

| Feld in `actor` | Bedeutung |
| --- | --- |
| `name` | Pflicht. Name des Handelnden |
| `id`, `address` | Kennung und Adresse der Figur |
| `office` | Bezeichnung des Amts, in dem sie handelt |
| `mandate` | Freiwillig: Kennung oder Bezeichnung der Vollmacht |
| `automated` | `true`, wenn ein Programm oder eine Frist gehandelt hat. `name` nennt dann das Programm. |

Handelt eine Figur für sich selbst, nennt `actor` dieselbe Figur.

Je Schritt, Post oder Ereignis gibt es genau einen Handelnden. Er gehört zum Staat, der unterschreibt. Nennt `id` einen Teilnehmer eines anderen Staates, lehnt der Empfänger das Objekt mit `invalid_data` ab. Handelt ein Programm von selbst, genügen `name` und `"automated": true`.

Ob jemand ein Amt hat, entscheidet nur sein Heimatstaat. Er MUSS es vor jeder Unterschrift prüfen. Andere Staaten verlassen sich darauf und sehen im Protokoll, wer gehandelt hat. Ein Staat KANN `id` und `address` weglassen, wenn die Figur nicht genannt werden soll. `name` ist dann das Amt.

## 4. Nachweise

Ein Nachweis ist ein unterschriebenes Dokument eines Staates über einen Teilnehmer: ein Visum, ein Reisepass, eine Genehmigung. Er ist ein JWS vom Typ `mulink-credential+jws` ([Schema](schemas/credential.schema.json)):

```json
{
  "mulink": "1.0",
  "id": "27a26d22-ce73-8313-a804-6042dc53dec8",
  "kind": "visa",
  "title": "Visum",
  "issuer": { "state": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq", "id": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq.cmjadfgsetdd7qvp", "name": "Einwanderungsamt" },
  "subject": { "id": "mn_kkvaddcmckutgw5wcq6x64vd563dljq7.y4nlzzsujbii5d4t", "name": "Clara Degen", "address": "clara.degen@navaria.example" },
  "claims": { "purpose": "Staatsbesuch", "conditions": "Keine Erwerbstätigkeit" },
  "validFrom": "2027-02-10",
  "validUntil": "2027-02-14",
  "issuedAt": "2027-01-15T13:30:00Z",
  "statusUrl": "https://sorben.example/mulink/status",
  "case": "9516014f-6aa8-870b-aa96-6a36d922e127"
}
```

| Feld | Regel |
| --- | --- |
| `id` | Pflicht. UUID, die Nummer des Nachweises |
| `kind` | Pflicht. Art, siehe unten |
| `title` | Pflicht. Bezeichnung, 1 bis 200 Zeichen |
| `issuer` | Pflicht. `state` ist der Unterzeichner, `id` die ausstellende Behörde, die zu diesem Staat gehört. `name` ist ihr Name bei der Ausstellung. `kind` SOLL ihre Art nennen (Abschnitt 1). |
| `subject` | Pflicht. Inhaber mit `id` und `name`, freiwillig `address` |
| `claims` | Pflicht. Angaben, je nach Art. Ohne Angaben `{}`. Die Werte haben die Form der Feldtypen aus Kapitel 05. |
| `validFrom` | Pflicht. Datum oder Zeitpunkt |
| `validUntil` | Freiwillig. Fehlt der Wert, gilt der Nachweis unbefristet. |
| `issuedAt` | Pflicht. Zeitpunkt der Unterschrift |
| `statusUrl` | SOLL vorhanden sein. Statusendpunkt bei der Ausstellung, siehe Abschnitt 6 |
| `case` | Vorgang, aus dem der Nachweis stammt. Pflicht, wenn es einen gibt. |

Arten des Standards: `visa`, `passport`, `identity` (Personalausweis), `citizenship`, `accreditation`, `licence`, `certificate`, `membership`. Weitere Arten brauchen einen Namensraum. Wer eine Art nicht kennt, zeigt `title` und `claims`.

**Amtliche Arten.** `visa`, `passport`, `identity`, `citizenship` und `accreditation` stellen nur der Staat und seine Behörden aus (`state`, `institution`). Eine Ausnahme ist der Vorgang `accreditation`, dort empfängt auch eine Organisation Gesandte. Eine Firma oder ein Verein stellt andere Arten aus, etwa `certificate` oder `membership`. Wer einen Nachweis zeigt oder prüft, nennt immer die ausstellende Stelle und nicht nur den Staat. Ist sie keine Behörde, SOLL das dabeistehen. Fehlt `issuer.kind`, hilft das Profil des Teilnehmers.

Ein Nachweis ändert sich nie. Eine Verlängerung ist ein neuer Nachweis.

Er hat als JWS höchstens 131072 Byte. Ein größerer wird mit `too_large` abgelehnt, auch wenn ihn jemand als Prüfcode vorlegt.

**Der Nachweis ist kein Geheimnis und kein Schlüssel.** Jeder, der ihn einmal gesehen hat, kann ihn vorzeigen. Er belegt etwas über den Inhaber. Er belegt nicht, dass der Vorzeigende der Inhaber ist. Das zeigt erst eine Anmeldung (Abschnitt 8) oder ein Schritt, den der Heimatstaat des Inhabers unterschrieben hat.

## 5. Nachweis zustellen

Es gibt zwei Wege:

1. **Aus einem Vorgang.** Der Nachweis steckt im Schritt (Kapitel 05, Abschnitt 12). Eine eigene Nachricht gibt es nicht.
2. **Ohne Vorgang.** Der Aussteller schickt `credential.issue` an den Heimatstaat des Inhabers.

Der Empfänger von `credential.issue` prüft:

1. Der Nachweis ist nicht zu groß, sonst `too_large`. Er ist vollständig: Alle Pflichtfelder aus Abschnitt 4 sind da und haben die richtige Form. Unterzeichner, `issuer.state` und Absender der Nachricht sind derselbe Staat, und `issuer.id` gehört zu ihm. Nennt `issuer.kind` keine Behörde, ist `kind` keine amtliche Art. Sonst `invalid_data`.
2. Der Schlüssel war zum Zeitpunkt `issuedAt` gültig. Sonst `unknown_key` oder `invalid_signature`.
3. Den Inhaber gibt es hier. Sonst `unknown_recipient`.
4. Unter `id` liegt von diesem Aussteller noch kein Nachweis mit anderem Inhalt. Sonst `conflict`. Es gilt dann der erste. Eindeutig ist ein Nachweis nur durch `issuer.state` und `id` zusammen. Dieselbe Nummer von einem anderen Aussteller ist ein eigener Nachweis. Derselbe Inhalt noch einmal ist in Ordnung, auch mit neuer Unterschrift. Verglichen wird das gelesene JSON. Die Reihenfolge der Schlüssel zählt nicht. Aus einem Vorgang kann ein Nachweis stammen, dessen Unterschrift nicht stimmt oder sich nicht prüfen lässt (Kapitel 05, Abschnitt 12). Ihn ersetzt ein richtig unterschriebener, der bekannte Status bleibt.

Der Heimatstaat legt ihn in die Sammlung des Inhabers und informiert ihn. Der Inhaber entscheidet, wem er ihn zeigt.

Als **Prüfcode** zum Weitergeben dient das JWS selbst. Es ist eine Zeichenkette ohne Leerzeichen. Eine Umsetzung SOLL beim Einfügen Leerzeichen und Zeilenumbrüche entfernen.

## 6. Status und Widerruf

Ein Nachweis kann ausgesetzt oder widerrufen werden, ohne dass sich das Dokument ändert. Der Aussteller führt dazu einen Status.

**Endpunkt `status`.** GET mit `?id=<Nummer des Nachweises>`, ohne Anmeldung:

```json
{ "status": "<JWS mulink-status+jws>" }
```

Inhalt ([Schema](schemas/credential-status.schema.json)):

```json
{
  "mulink": "1.0",
  "credential": "27a26d22-ce73-8313-a804-6042dc53dec8",
  "issuer": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq",
  "status": "revoked",
  "checkedAt": "2027-01-16T13:30:00Z",
  "changedAt": "2027-01-16T13:30:00Z"
}
```

| `status` | Bedeutung |
| --- | --- |
| `valid` | Gültig |
| `suspended` | Ausgesetzt. Kann wieder gültig werden. |
| `revoked` | Widerrufen. Endgültig. |
| `expired` | `validUntil` ist vorbei. |
| `unknown` | Diesen Nachweis hat der Staat nicht ausgestellt. |

`checkedAt` ist der Zeitpunkt der Auskunft, `changedAt` der letzten Änderung. Der Endpunkt antwortet auch bei unbekannten Nummern mit Status 200 und `unknown`. Ist `id` keine UUID, ist die Antwort `invalid_request`.

Die Auskunft hat als JWS höchstens 16384 Byte. Eine größere verwirft der Empfänger mit `too_large`.

Die Auskunft nennt weder Inhaber noch Grund. Der Endpunkt SOLL nicht festhalten, wer nach welchem Nachweis fragt.

**`credential.status`.** Ändert sich der Status, schickt der Aussteller dem Heimatstaat des Inhabers dieselbe Auskunft als Nachricht. Er KANN daneben einen Grund nennen (`reason`). Den Grund zeigt der Heimatstaat nur dem Inhaber. Der Empfänger prüft:

1. Der Unterzeichner ist der Absender der Nachricht, und die Unterschrift ist frisch gültig zum Zeitpunkt `checkedAt`. Sonst `invalid_signature` oder `unknown_key`.
2. `issuer` ist derselbe Staat, `credential` und `status` haben die richtige Form. Sonst `invalid_data`.
3. Kennt er keinen Nachweis dieses Ausstellers mit dieser Nummer, antwortet er mit `{"known": false}`. Das ist kein Fehler.
4. Eine Auskunft mit älterem `checkedAt` als die zuletzt gespeicherte ändert nichts.

Ein unbrauchbarer Grund hält die Auskunft nicht auf. Ist `reason` kein Text, übergeht ihn der Empfänger. Einen zu langen kürzt oder übergeht er. Kommt derselbe Status ohne Grund noch einmal, bleibt der frühere Grund stehen.

**Ein Widerruf ist endgültig.** Der Aussteller DARF einen widerrufenen Nachweis nicht wieder für gültig erklären. Ein Empfänger, der den Widerruf kennt, MUSS spätere andere Auskünfte ignorieren.

### 6.1 Einen vorgelegten Nachweis prüfen

1. Lies das JWS. Der Unterzeichner steht in `kid`.
2. Finde das Profil dieses Staates. Ist er unbekannt, lässt sich nichts bestätigen. Glaube keiner Adresse aus dem Nachweis, ohne sie zu prüfen.
3. Prüfe Aufbau und Zugehörigkeit: `issuer.state` ist der Unterzeichner, `issuer.id` gehört zu ihm.
4. Prüfe die Unterschrift mit dem Zeitpunkt `issuedAt`, als aufgehobenes Objekt.
5. Wurde der Schlüssel später widerrufen, weise darauf hin. Allein mit ihm ist nichts bewiesen.
6. Frage den Status am Endpunkt `status` aus dem Profil des Ausstellers ab. Verwende nicht `statusUrl` aus dem Nachweis. Die Adresse kann veraltet sein und ist nur ein Hinweis für Menschen.
7. Prüfe die Auskunft: Der Unterzeichner ist der Aussteller, `credential` ist diese Nummer, und `checkedAt` weicht höchstens 600 Sekunden von deiner Uhr ab.
8. Antwortet der Aussteller nicht, gilt der letzte bekannte Stand. Zeige, von wann er ist.
9. Prüfe `validFrom` und `validUntil`.

Das Ergebnis hat drei getrennte Teile, die eine Oberfläche nicht vermischen SOLL: Ist er **echt**? Ist er **jetzt gültig**? Ist die Auskunft **aktuell**?

Ein Nachweis ist auch dann echt, wenn der Aussteller längst abgeschaltet ist. Nur ein Widerruf ist dann nicht mehr zu erfahren.

## 7. Umzug einer Figur

Eine Figur kann ihre Heimat wechseln. Sie bekommt im neuen Staat eine neue Kennung. Die alte bleibt für alte Vorgänge und Nachweise bestehen.

Ein Umzug gilt nur, wenn beide Staaten ihn bestätigen:

1. Der neue Staat legt die Figur an. Ihr Profil nennt in `movedFrom` die alte Kennung.
2. Der alte Staat setzt den Status der alten Figur auf `moved` und nennt in `movedTo` die neue Kennung.
3. Wer den Umzug anzeigen will, ruft beide Profile ab. Er zeigt ihn nur, wenn beide aufeinander zeigen.

Zeigt nur eine Seite auf die andere, ist es eine bloße Behauptung. Eine Oberfläche DARF sie NICHT als Umzug darstellen. Sonst könnte sich jeder als Fortsetzung einer bekannten Figur ausgeben.

Mit dem Umzug gehen keine Rechte über. Ämter, Nachweise, Konten und offene Vorgänge bleiben bei der alten Kennung. Was mitkommen soll, wird neu beantragt oder ausgestellt.

## 8. Anmeldung bei fremden Diensten

Eine Figur meldet sich mit ihrer Adresse bei einem fremden Dienst an: beim Forum eines anderen Staates, bei einem Wiki, bei einem Spiel. Ihr Heimatstaat bestätigt, wer sie ist. Der Dienst braucht weder ein Kennwort noch eine Registrierung.

Das Verfahren ist OAuth 2.0 (RFC 6749) mit PKCE (RFC 7636) und dem Ausweis aus OpenID Connect Core 1.0. Der **Heimatstaat** ist der Autorisierungsserver, der **Dienst** ist der Client.

### 8.1 Beschreibung des Dienstes

Ein Dienst stellt sich mit einem JSON-Dokument vor, nach dem OAuth-Entwurf „Client ID Metadata Document“ (draft-ietf-oauth-client-id-metadata-document). Seine Kennung `client_id` ist die Adresse dieses Dokuments ([Schema](schemas/client-metadata.schema.json)):

```json
{
  "client_id": "https://sorben.example/mulink/client",
  "client_name": "Sorben",
  "client_uri": "https://sorben.example/",
  "redirect_uris": ["https://sorben.example/gast/zurueck"],
  "grant_types": ["authorization_code"],
  "response_types": ["code"],
  "token_endpoint_auth_method": "none"
}
```

Regeln für `client_id`:

- Sie beginnt mit `https://` und hat einen Pfad, der nicht nur `/` ist.
- Sie enthält keine Pfadteile `.` oder `..`, keinen Teil nach `#`, keinen Benutzernamen und kein Kennwort.
- Sie steht genauso im Dokument unter `client_id`.

Das Dokument MUSS mit Status 200 und ohne Umleitung ausgeliefert werden und höchstens 64 KB groß sein. `redirect_uris` nennt alle Rücksprungadressen vollständig. Platzhalter gibt es nicht.

### 8.2 Endpunkte des Heimatstaats

Der Dienst findet `authorize`, `token` und `jwks` im Profil des Heimatstaats. Der Heimatstaat SOLL zusätzlich ein Dokument nach OpenID Connect Discovery unter `<issuer>/.well-known/openid-configuration` ausliefern, damit Standardbibliotheken damit arbeiten können. Es enthält mindestens:

| Schlüssel | Wert |
| --- | --- |
| `issuer` | siehe unten |
| `authorization_endpoint`, `token_endpoint`, `jwks_uri` | wie im Profil |
| `response_types_supported` | `["code"]` |
| `grant_types_supported` | `["authorization_code"]` |
| `subject_types_supported` | `["public"]` |
| `id_token_signing_alg_values_supported` | `["EdDSA"]` |
| `scopes_supported` | `["openid", "profile", "offices", "credentials"]` |
| `code_challenge_methods_supported` | `["S256"]` |
| `token_endpoint_auth_methods_supported` | `["none"]` |
| `authorization_response_iss_parameter_supported` | `true` |
| `client_id_metadata_document_supported` | `true` |

**`issuer`** ist `https://` und die Adresse des Heimatstaats aus seinem Profil, etwa `https://navaria.example` oder `https://host.example/forum`.

**`jwks`** liefert ein JWK Set nach RFC 7517 und RFC 8037 mit allen Betriebsschlüsseln, die nicht widerrufen sind:

```json
{ "keys": [ { "kty": "OKP", "crv": "Ed25519", "alg": "EdDSA", "use": "sig", "kid": "mn_kkvaddcmckutgw5wcq6x64vd563dljq7#k1", "x": "8Kx2…" } ] }
```

### 8.3 Ablauf

**1. Der Dienst beginnt.** Der Benutzer gibt seine Adresse ein, etwa `clara.degen@navaria.example`. Der Dienst findet den Heimatstaat (Kapitel 03, Abschnitt 3). Er erzeugt drei zufällige Werte mit je mindestens 128 Bit Zufall und merkt sie sich in der Sitzung des Browsers:

- `state` schützt vor untergeschobenen Antworten.
- `nonce` bindet den Ausweis an diese Anmeldung.
- `code_verifier` hat 43 bis 128 Zeichen aus `A` bis `Z`, `a` bis `z`, `0` bis `9`, `-`, `.`, `_`, `~`.

Dann leitet er den Browser zum Endpunkt `authorize`:

| Parameter | Wert |
| --- | --- |
| `response_type` | `code` |
| `client_id` | Adresse der Beschreibung |
| `redirect_uri` | Eine der Adressen aus der Beschreibung, Zeichen für Zeichen gleich, ohne Teil nach `#` |
| `scope` | Gewünschte Daten, mit Leerzeichen getrennt, siehe Abschnitt 8.4 |
| `state` | höchstens 1000 Zeichen |
| `nonce` | höchstens 250 Zeichen |
| `code_challenge` | `BASE64URL(SHA-256(code_verifier))`, 43 Zeichen |
| `code_challenge_method` | `S256` |

Alle Parameter sind Pflicht.

**2. Der Heimatstaat prüft.** Er lädt die Beschreibung des Dienstes. Dabei gelten die Schutzregeln aus Kapitel 03, Abschnitt 7. Lässt sie sich nicht laden, sagt er nur das und nennt keinen Grund. Er MUSS prüfen, dass `client_id` im Dokument gleich ist und `redirect_uri` darin steht. Stimmt an der Anfrage etwas nicht, zeigt er dem Benutzer eine Fehlerseite und leitet NICHT zum Dienst zurück.

**3. Der Benutzer entscheidet.** Der Heimatstaat meldet ihn bei Bedarf an. Der Benutzer sieht den Hostnamen aus `client_id` und jede verlangte Angabe. Er wählt eine seiner Figuren und gibt einzeln frei, was der Dienst erfährt. Der Heimatstaat DARF NICHT verraten, dass es weitere Figuren gibt. `client_name` stammt vom Dienst selbst und DARF NICHT ohne den Hostnamen gezeigt werden.

**4. Zurück zum Dienst.** Der Heimatstaat leitet den Browser zur `redirect_uri` und hängt an:

- bei Zustimmung `code`, `state` und `iss`,
- bei Ablehnung `error=access_denied`, `state` und `iss`.

`iss` ist der `issuer` (RFC 9207). Der Code ist zufällig mit mindestens 128 Bit, gilt höchstens 120 Sekunden und nur ein einziges Mal.

**5. Der Dienst prüft die Antwort.** `state` ist der gemerkte Wert, und `iss` ist der `issuer` des angefragten Heimatstaats. Sonst bricht er ab. Ohne die Prüfung von `iss` könnte ein böswilliger Staat eine Anmeldung bei einem anderen abfangen.

**6. Code gegen Ausweis tauschen.** Der Dienst schickt POST an `token` mit `Content-Type: application/x-www-form-urlencoded`:

| Feld | Wert |
| --- | --- |
| `grant_type` | `authorization_code` |
| `code` | der erhaltene Code |
| `client_id`, `redirect_uri` | wie in Schritt 1 |
| `code_verifier` | der gemerkte Wert |

Der Heimatstaat prüft, dass der Code gültig und unbenutzt ist, zu `client_id` und `redirect_uri` gehört und dass `BASE64URL(SHA-256(code_verifier))` die `code_challenge` ergibt. Ein Code gilt nach dem ersten Versuch als verbraucht, auch wenn dieser scheitert. Die Antwort:

```json
{ "access_token": "…", "token_type": "Bearer", "expires_in": 300, "scope": "openid profile", "id_token": "eyJhbGciOiJFZERTQSIs…" }
```

`scope` nennt, was der Benutzer wirklich freigegeben hat. `access_token` steht nur da, weil OAuth es verlangt. Es öffnet nichts. Fehler haben Status 400 und die Form `{"error": "invalid_grant", "error_description": "…"}` mit den Kürzeln aus RFC 6749, Abschnitt 5.2.

**7. Der Dienst prüft den Ausweis,** siehe Abschnitt 8.5. Danach ist die Figur angemeldet.

[`examples/anmeldung.json`](examples/anmeldung.json) zeigt alle Schritte mit echten Werten.

### 8.4 Ausweis

Der Ausweis ist ein JWS mit `typ` = `JWT`, unterschrieben mit einem aktiven Betriebsschlüssel ([Schema](schemas/id-token.schema.json)):

| Angabe | Freigabe | Wert |
| --- | --- | --- |
| `iss` | immer | `issuer` |
| `sub` | immer | Kennung der Figur |
| `aud` | immer | `client_id` des Dienstes als Zeichenkette |
| `iat`, `exp` | immer | Unixzeit in Sekunden. `exp` ist `iat` + 300. |
| `nonce` | immer | Wert aus der Anfrage |
| `name` | immer | Name der Figur |
| `preferred_username` | immer | Teilnehmeradresse |
| `mulink_state`, `mulink_state_name` | immer | Kennung und Name des Heimatstaats |
| `mulink_kind` | immer | Art des Teilnehmers |
| `description`, `picture` | `profile` | Aus dem Teilnehmerprofil, wenn vorhanden |
| `mulink_offices` | `offices` | Liste aus `{"institution", "institution_name", "title"}` |
| `mulink_credentials` | `credentials` | Liste von höchstens 20 Nachweisen als JWS, die der Benutzer einzeln ausgewählt hat |

`openid` gehört immer dazu, auch wenn es in `scope` fehlt. Unbekannte Werte in `scope` ignoriert der Heimatstaat.

Der Dienst merkt sich die Figur unter `sub`. Name und Adresse können sich ändern.

### 8.5 Was der Dienst prüfen MUSS

1. Der Ausweis ist ein JWS mit `typ` = `JWT` und `alg` = `EdDSA`.
2. Der Unterzeichner aus `kid` ist der angefragte Heimatstaat. Die Unterschrift ist frisch gültig zum Zeitpunkt `iat`, nach der Schlüsselakte aus dem Profil. Wer nur Standardbibliotheken nutzt, prüft mit `jwks`.
3. `iss` ist gleich `iss` aus dem Rücksprung.
4. `aud` ist die eigene `client_id`.
5. `nonce` ist der gemerkte Wert.
6. `exp` ist nicht vorbei, und `iat` liegt nicht in der Zukunft, jeweils mit 600 Sekunden Toleranz.
7. `sub` ist eine Teilnehmerkennung und gehört zum Heimatstaat.
8. Der Heimatstaat ist nicht gesperrt.

Nachweise in `mulink_credentials` prüft er einzeln nach Abschnitt 6.1. `subject.id` MUSS gleich `sub` sein. Mehr als 20 übergeht er, denn jeder löst eine Abfrage beim Aussteller aus.

Danach löscht er `state`, `nonce` und `code_verifier`.

Eine Verbindung zwischen beiden Staaten ist für die Anmeldung nicht nötig. Der Ausweis sagt nur, wer jemand ist. Was er beim Dienst darf, entscheidet der Dienst.

### 8.6 Abweichungen von den Standards

Diese Punkte sind Absicht:

- **EdDSA statt RS256.** OpenID Connect Core, Abschnitt 15.1, verlangt RS256 von jedem Server. µLink verwendet überall nur Ed25519. Standardbibliotheken unterstützen das, müssen aber manchmal darauf eingestellt werden.
- **Kein UserInfo-Endpunkt.** Alle Angaben stehen im Ausweis.
- **Keine Registrierung.** Die Beschreibung aus Abschnitt 8.1 ersetzt sie.
- **Keine Fehler im Rücksprung bei ungültigen Anfragen.** RFC 6749, Abschnitt 4.1.2.1, erlaubt etwa `invalid_scope` als Antwort an den Dienst. Hier sieht der Benutzer eine Fehlerseite. Das verhindert, dass ein Heimatstaat als offene Umleitung missbraucht wird (RFC 9700, Abschnitt 4.11.2).
- **`prompt`, `max_age` und andere Parameter** werden ignoriert. Der Heimatstaat fragt bei jeder Anmeldung.
- **PKCE und `nonce` sind beide Pflicht.**

Der Heimatstaat bestätigt genau eine Anmeldung. Danach erfährt er nicht, was die Figur beim Dienst tut. Eine gemeinsame Abmeldung gibt es nicht.
