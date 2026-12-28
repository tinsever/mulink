# Ein vorhandenes Portal anschließen

Dein Staat hat schon ein Bürgerportal, ein Meldeamt oder ein eigenes Forum mit Ausweisen? Das bleibt, wie es ist. µLink ersetzt es nicht. Es trägt nur nach außen, was andere Staaten wissen müssen.

**Dein Portal führt.** Dort stehen Bürger, Ausweise und Entscheidungen. µLink bekommt eine unterschriebene Fassung der Ausweise und beantwortet damit die Fragen anderer Staaten.

| | Dein Portal | µLink |
| --- | --- | --- |
| Bürgerdaten | alle | nur was auf dem Ausweis steht |
| Ausweise | ausstellen, aussetzen, erneuern, widerrufen | unterschreiben, zeigen, prüfen lassen |
| Anträge aus anderen Staaten | entscheiden | empfangen und die Antwort zustellen |
| Anmeldung | wie bisher, auf Wunsch zusätzlich mit der Figur | bestätigt, wer jemand ist |

Ein fertiges Beispiel mit eigener Datenbank liegt in [`examples/buergerportal`](../examples/buergerportal/README.md). Die genauen Regeln der Schnittstelle stehen in [Kapitel 10](../spec/10-anwendungen.md), Abschnitt 11. Alle Aufrufe mit Beispielen zeigt µLink selbst unter „Anwendungen“, „Schnittstelle“.

## Für Betreiber: in fünf Schritten

1. Öffne „Technik“, „Module“, „Bereiche“. Wähle einen Bereich, den dein Portal führt, etwa „Bürgerangelegenheiten“.
2. Stelle ihn auf „Eigenes Portal“. Trage den Namen für das Menü und die Adresse ein. Führt dein Portal noch andere Bereiche, kreuze sie gleich mit an.
3. Wähle auf derselben Seite „Portal anschließen“. Name, Befugnisse und Themen sind schon ausgefüllt. Auch „Eigenes Portal des Staates“ ist angekreuzt. Unter „Handelt für“ wählst du die Behörde, die auf den Ausweisen als Aussteller stehen soll, meist dein Bürgeramt.
4. Gib den Zugangsschlüssel an die Person weiter, die das Portal betreut. Er erscheint nur einmal. Hat das Portal eine Adresse für Meldungen, trage sie ein und gib auch das „Geheimnis für Meldungen“ weiter.
5. Verknüpfe Bürger und Figuren, siehe [Personen](#personen).

Ab jetzt führt der Menüpunkt zu deinem Portal. Die eingebauten Formulare für diesen Bereich sind weg. Andere Staaten merken keinen Unterschied.

**Nur ein gekennzeichnetes Portal führt Bereiche.** Das Häkchen „Eigenes Portal des Staates“ setzt ein Betreiber. Nur mit ihm entscheidet eine Anwendung die Vorgänge eines Bereichs, fragt Figuren nach einer Verknüpfung und erscheint bei der Anmeldung als Portal deines Staates. Alle anderen Anwendungen der Behörde helfen den Menschen im Amt, etwa ein Programm mit KI. Die Knöpfe zum Entscheiden bleiben dann da. Die Adresse für Meldungen ändert bei einem Portal nur ein Betreiber.

**Nach einer Aktualisierung** bleibt ein angeschlossenes Portal gekennzeichnet, wenn ein Bereich darauf zeigt. µLink erkennt es an der Adresse, am Namen oder daran, dass nur eine Anwendung in Frage kommt. Ist es nicht eindeutig, bekommst du eine Mitteilung. Öffne dann die Anwendung und setze das Häkchen.

Bis Schritt 3 erledigt ist, bearbeiten deine Behörden neue Anträge weiter in µLink. Es bleibt also nichts liegen. Vorgänge, die schon vor der Umstellung liefen, machen sie dort zu Ende.

## Du willst nur Post, Diplomatie und Nachweise

Viele Staaten haben alles Übrige schon. Dann stellst du die Bereiche so ein:

| Bereich | Einstellung |
| --- | --- |
| Post, Diplomatie | Eingebaut |
| Bürgerangelegenheiten | Eigenes Portal |
| Visa | Eigenes Portal, oder Aus, wenn dein Staat keine Visa kennt |
| Leistungen | Eingebaut, solange andere Staaten bei dir Anträge stellen sollen. Sonst Aus |
| Anmeldung für andere Staaten | Eingebaut, wenn sich deine Bürger mit ihrer Figur anmelden sollen. Sonst Aus |
| Genehmigungen, Dokumente, Nachrichten, Register, besondere Vorgänge | Aus |

Lass alle Module ausgeschaltet. In Menü, Hilfe und auf der Startseite steht dann nur, was es bei dir gibt.

Zwei Dinge sind gut zu wissen:

- Nachweise haben keinen eigenen Schalter. Jeder Staat muss sie prüfen können.
- Ist „Bürgerangelegenheiten“ ganz aus, kann auch dein Portal keine Ausweise eintragen. Stelle den Bereich auf „Eigenes Portal“.

## Für Entwickler: der Zugang

Dein Portal schickt JSON über HTTPS. Die Adresse der Schnittstelle steht in µLink unter „Technik“, „Module“, „Anwendungen“ bei der Anwendung. Je nach Server hat sie schon Parameter. Dann folgt `path` mit `&`, etwa `…/index.php?x=api&s=navaria&path=portal`.

```sh
curl -H "Authorization: Bearer mulink_…" "https://navaria.example/mulink/api?path=portal"
```

Die Antwort nennt deine Behörde, alle Bereiche mit ihrer Einstellung und die Zahl der verknüpften Personen. In den Beispielen unten steht nur noch der Teil hinter `path=`.

Dein Portal braucht dafür wenig:

- eine feste Nummer für jeden Bürger und jeden Ausweis
- eine Zahl, die bei jeder Änderung eines Ausweises steigt. Ein Zeitstempel genügt.
- einen regelmäßigen Aufruf, etwa per Cronjob
- freiwillig eine Adresse, die Meldungen annimmt

Die Datenbank von µLink fasst dein Portal nie an.

## Personen

Ein Ausweis gehört in µLink einer Figur. Deshalb muss µLink wissen, welche Figur zu welcher Bürgernummer gehört. Das legt nie das Portal allein fest. Es gibt drei Wege:

**1. Die Person stimmt zu.** Das Portal kennt die Adresse der Figur und fragt an.

```http
POST portal/persons

{ "persons": [{ "number": "B-104", "figure": "clara.degen@navaria.example" }] }
```

Die Antwort nennt `"link": "asked"`. Clara bekommt eine Mitteilung und entscheidet auf der Seite ihrer Figur. Lehnt sie ab, kann das Portal erst nach 30 Tagen wieder fragen.

**2. Die Person meldet sich mit der Figur im Portal an.** Das Portal schickt den Ausweis aus dieser Anmeldung mit. Er beweist die Zustimmung, und die Verknüpfung gilt sofort. Wie das geht, steht unter [Anmeldung](#anmeldung).

**3. Die Spielleitung trägt ein.** Unter „Anwendungen“ gibt es bei deinem Portal „Verknüpfte Personen“. Dort lassen sich bis zu 500 Zeilen aus Nummer und Adresse auf einmal einfügen. Jede Person bekommt eine Mitteilung und kann die Verknüpfung beenden.

Was dein Portal erfährt, ist wenig: Name, Adresse und Kennung der Figur, dazu ob sie aktiv ist. Konto, E-Mail-Adresse und weitere Figuren derselben Person bleiben verborgen. Führt jemand zwei Figuren, sind das für dein Portal zwei Bürger mit zwei Nummern.

Danach meldet µLink jede Änderung:

| Meldung | Das kann dein Portal tun |
| --- | --- |
| `person.linked` | Ausweise dieser Person übertragen |
| `person.declined` | Nicht weiter fragen |
| `person.changed` | Name, Adresse oder Stand hat sich geändert. Soll der neue Name auf den Ausweis, übertrage ihn neu. |
| `person.ended` | Nichts Neues mehr ausstellen. Vorhandene Ausweise gelten weiter, bis du sie widerrufst. |

`figureStatus` nennt den Stand der Figur. Ist er nicht `active`, ruht sie, ist gelöscht oder in einen anderen Staat umgezogen. Neue Ausweise nimmt sie dann nicht an. Widerrufen kannst du die alten weiterhin.

## Nachweise

```http
POST portal/credentials

{
  "credentials": [
    {
      "number": "PA-2027-0104", "version": 1, "status": "valid",
      "person": "B-104", "kind": "identity", "title": "Personalausweis",
      "claims": { "fullName": "Clara Degen", "number": "PA-2027-0104" },
      "validFrom": "2027-01-15", "validUntil": "2032-01-14"
    }
  ]
}
```

`number` ist die Nummer deines Portals. Unter ihr findet µLink den Ausweis wieder. Schick deshalb immer den ganzen gewünschten Stand. µLink vergleicht und tut nur, was fehlt:

| Du schickst | Es geschieht |
| --- | --- |
| eine neue Nummer | Der Nachweis wird ausgestellt. |
| dasselbe noch einmal | nichts |
| andere Angaben oder ein neues Datum | Ein neuer Nachweis entsteht, der alte wird widerrufen. |
| `"status": "suspended"` | Er ist ausgesetzt und kann wieder gültig werden. |
| `"status": "revoked"` | Er ist widerrufen. Das ist endgültig. |
| eine kleinere `version` als zuletzt | nichts, `change` ist `outdated` |

Zum Aussetzen und Widerrufen genügen Nummer, Version, Stand und Grund:

```http
POST portal/credentials

{ "credentials": [{ "number": "PA-2027-0104", "version": 2, "status": "revoked", "reason": "Verloren gemeldet" }] }
```

**Schick nur, was auf dem Ausweis stehen soll.** `claims` kann jeder lesen, dem die Person den Nachweis zeigt. Geburtstag, Wohnort und Aktenzeichen lässt du am besten im Portal.

Stellst du nach einem Widerruf unter derselben Nummer neu aus, nimm eine höhere `version`. Ohne sie lehnt µLink ab. So hebt ein verspäteter alter Aufruf keinen Widerruf auf.

Führt dein Portal Genehmigungen für Menschen aus anderen Staaten, nimm `subject` mit der Adresse statt `person`.

## Der erste Abgleich

1. Verknüpfe zuerst die Personen. Bei vielen geht das am schnellsten über die Liste der Spielleitung.
2. Lies `GET portal/persons`. Es kommen bis zu 200 Personen. Steht `nextOffset` in der Antwort, hol mit `portal/persons?offset=<nextOffset>` die nächsten.
3. Übertrage die Ausweise in Paketen von höchstens 200.
4. Sieh dir `results` an. Zu jedem Eintrag steht dort das Ergebnis oder ein `error`. Ein Fehler betrifft nur seinen Eintrag, die übrigen gelten.

Bricht etwas ab, schick alles noch einmal. Es entsteht nichts doppelt. Widerrufene Ausweise darfst du mitschicken. War ein Ausweis nie draußen, muss auch niemand vom Widerruf erfahren.

Hat dein Amt vorher schon in µLink Ausweise ausgestellt, gelten sie weiter. Widerrufe sie unter „Nachweise“, sobald die neuen da sind.

## Anträge aus anderen Staaten

Milan aus Sorben beantragt bei dir ein Visum. Er tut das in seinem eigenen Staat. Dein Portal erfährt es auf einem von zwei Wegen:

- **Meldung:** µLink schickt `case.visa.application` an deine Adresse für Meldungen. Prüfe die Unterschrift nach Kapitel 10, Abschnitt 7.
- **Abruf:** Dein Portal fragt regelmäßig `GET stream?after=<letzte Nummer>` oder `GET cases?type=visa.application&open=1`.

Lies dann den Vorgang mit `GET cases/<UUID>`. `data` enthält den Antrag, `actions` die möglichen Entscheidungen mit ihren Feldern. Daraus kannst du dein Formular bauen. Entschieden wird so:

```json
{ "action": "grant", "data": { "validFrom": "2027-02-10", "validUntil": "2027-02-24" }, "seq": 1, "step": "8f0c…" }
```

Schick das mit POST an `cases/<UUID>/actions`.

- `seq` ist der Stand, den dein Amt gesehen hat. Hat Milan den Antrag inzwischen zurückgezogen, scheitert die Entscheidung, statt ins Leere zu gehen.
- `step` ist eine UUID, die du aus der Entscheidung berechnest. Dann schadet eine Wiederholung nach einem Abbruch nicht.

Das Visum stellt µLink mit der Entscheidung selbst aus. Milan bekommt es wie von jedem anderen Staat. In µLink steht bei solchen Vorgängen, dass dein Portal sie bearbeitet. Deine Beamten sehen dort keine Knöpfe zum Entscheiden.

Andere Vorgangsarten laufen genauso, etwa Genehmigungen oder allgemeine Anträge.

## Anmeldung

**Dein Portal hat eine eigene Anmeldung.** Dann ändert sich nichts. Trage die Adresse der Figur beim Bürger ein und nimm Weg 1. Mehr brauchst du nicht.

**Deine Bürger sollen sich mit ihrer Figur anmelden.** Das Verfahren ist OAuth mit OpenID Connect. [Kapitel 07](../spec/07-identitaet-nachweise.md), Abschnitt 8, beschreibt es Schritt für Schritt. Kurz:

1. Dein Portal legt eine kleine JSON-Datei mit Name und Rücksprungadresse ab. Ihre Adresse ist die `client_id`. Eine Registrierung gibt es nicht.
2. Es leitet den Browser zu `authorize` deines Staates. Alle Adressen stehen unter `https://<Adresse deines Staates>/.well-known/openid-configuration`. Enthält die Adresse schon ein `?`, hängt dein Portal seine Angaben mit `&` an.
3. Die Person wählt in µLink ihre Figur und gibt die Anmeldung frei. Bei einem eigenen Portal steht das dabei.
4. Dein Portal tauscht den Code gegen den Ausweis (`id_token`), prüft die Unterschrift und liest die Kennung der Figur aus `sub`.

Viele Bibliotheken für OpenID Connect können das. Sie müssen `EdDSA` und PKCE unterstützen.

Ist die Person im Portal schon mit ihren alten Zugangsdaten angemeldet, verknüpfst du beides in einem Zug:

```json
{ "persons": [{ "number": "B-104", "login": "<id_token>" }] }
```

Der Ausweis muss frisch sein, höchstens zehn Minuten alt. Er muss für dein Portal ausgestellt sein. µLink erkennt das am Hostnamen, den du beim Bereich oder beim Portal als Adresse für Meldungen eingetragen hast.

## Wenn etwas ausfällt

**Das Portal ist weg.** In µLink bleibt der letzte Stand. Ausweise lassen sich weiter prüfen, neue Anträge kommen an und warten. Meldungen gehen nicht verloren, µLink versucht es immer wieder. Betreiber sehen die Störung im Lagebericht und auf der Seite des Bereichs. Kommt das Portal zurück und fragt selbst nach, folgen die Meldungen sofort.

**Es dauert länger.** Stelle den Bereich auf „Eingebaut“. Dann entscheiden deine Behörden in µLink. Später stellst du zurück. Die Nummern und Verknüpfungen bleiben erhalten.

**µLink ist weg.** Dein Portal arbeitet weiter. Es merkt sich, was es noch nicht melden konnte, und schickt es später. Das Beispiel zeigt, wie.

**Der Zugangsschlüssel ist verloren.** Erzeuge bei der Anwendung einen neuen. Auch eine ganz neue Anwendung findet alles wieder, solange sie für dieselbe Behörde handelt.

## Leistungen und Register

Zwei Aufrufe ersparen dir doppelte Pflege. `POST portal/services` ersetzt die Liste der Leistungen deiner Behörde. Andere Staaten sehen dann, was sie bei dir beantragen können.

```http
POST portal/services

{ "services": [{ "type": "visa.application", "title": "Touristenvisum", "description": "Bis 90 Tage" }] }
```

`POST portal/register` überträgt Einträge eines Registers, etwa Vereine. Dafür muss die Anwendung für den Staat selbst handeln und die Befugnis `register.manage` haben.

## Nachrichten

Hat dein Staat schon eine Zeitung oder Nachrichtenseite? Bietet sie einen Feed an (RSS oder Atom), musst du nichts programmieren.

1. Stelle den Bereich „Nachrichten“ auf „Eigenes Portal“ und trage die Adresse der Seite ein.
2. Öffne „Feeds“ und wähle „Fremden Feed einlesen“.
3. Trage den Feed ein und wähle, wer die Beiträge herausgibt.

Neue Beiträge gehen dann von selbst an andere Staaten, mit Link zu deiner Seite. Ohne Feed veröffentlicht dein Portal über die Schnittstelle mit `POST events`.

## Grenzen

- **Anträge deiner Bürger bei anderen Staaten** bleiben in µLink. Ein Visum für Sorben beantragt Clara dort, nicht in deinem Portal. Dein Portal handelt nur für seine Behörde, nicht im Namen der Bürger.
- **Eine Behörde, ein Nummernkreis.** Zwei Portale für dieselbe Behörde teilen sich die Nummern. Willst du sie trennen, nimm zwei Behörden.
- **Alte Ausweise verschwinden nicht.** Ein Widerruf ist für jeden sichtbar, der den Ausweis prüft. Löschen lässt er sich nicht.
- **Dateien in Anträgen** holt dein Portal mit `GET files/<Prüfsumme>?case=<UUID>`.
