# 03 Auffinden und Verbinden

Dieses Kapitel ist Teil des Pflichtkerns.

## 1. Hostdokument

Jeder Server liefert ein Dokument unter dem festen Pfad `/.well-known/mulink.json`. Es nennt alle Staaten, die dort zu Hause sind.

```json
{
  "mulink": "1.0",
  "software": { "name": "Beispiel", "version": "1.0" },
  "states": [
    {
      "id": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq",
      "address": "navaria.example",
      "handle": "navaria",
      "name": "Navaria",
      "default": true,
      "profile": "eyJhbGciOiJFZERTQSIs…"
    }
  ]
}
```

| Feld | Regel |
| --- | --- |
| `states[].id`, `address`, `profile` | Pflicht. `profile` ist das unterschriebene Profil. |
| `default` | `true` beim Staat, der direkt unter der Adresse des Hosts zu Hause ist. Höchstens ein Staat hat diesen Wert. |
| `handle`, `name` | Angaben für Menschen |
| `software` | Freiwillig |

Das Dokument selbst ist nicht unterschrieben. Verlässlich ist nur das Profil darin.

Die Antwort MUSS den Status 200 haben. Sie SOLL `Content-Type: application/json`, `Access-Control-Allow-Origin: *` und `Cache-Control: public, max-age=60` tragen. Eine längere Frist als 300 Sekunden SOLL NICHT gesetzt werden, weil sonst ein Schlüsselwechsel zu spät ankommt.

Kann eine Software den Pfad im Wurzelverzeichnis nicht belegen, legt sie das Dokument in ihrem Unterordner ab, zum Beispiel unter `https://host.example/forum/.well-known/mulink.json`.

## 2. Profil

Das Profil ist ein JWS vom Typ `mulink-profile+jws`, unterschrieben mit einem aktiven Betriebsschlüssel ([Schema](schemas/profile.schema.json)):

```json
{
  "mulink": "1.0",
  "id": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq",
  "revision": 7,
  "time": "2027-01-15T10:00:00Z",
  "status": "active",
  "address": "navaria.example",
  "name": "Navaria",
  "description": "Republik an der Küste.",
  "language": "de",
  "endpoints": {
    "inbox": "https://navaria.example/mulink/inbox",
    "entities": "https://navaria.example/mulink/entities"
  },
  "capabilities": [
    { "id": "mail", "versions": [1] },
    { "id": "visa.application", "versions": [1], "title": "Visum" }
  ],
  "limits": { "maxMessageBytes": 4194304 },
  "peers": [],
  "keyLog": ["eyJhbGciOiJFZERTQSIs…"]
}
```

| Feld | Pflicht | Bedeutung |
| --- | --- | --- |
| `id` | ja | Kennung des Staates |
| `revision` | ja | Ganze Zahl ab 1. Steigt mit jeder Änderung. |
| `time` | ja | Zeitpunkt der Unterschrift |
| `status` | ja | `active`, `closing`, `closed` oder `moved`, siehe Abschnitte 6 und 8. Unbekannte Werte gelten als `active`. |
| `address` | ja | Adresse in Normalform |
| `name` | ja | 1 bis 120 Zeichen |
| `endpoints` | ja | Adressen der Endpunkte. `inbox` ist Pflicht. |
| `capabilities` | ja | Liste der Fähigkeiten, auch leer |
| `keyLog` | ja | Vollständige Schlüsselakte |
| `limits.maxMessageBytes` | nein | Größte Anfrage an `inbox` in Byte, mindestens 65536. Fehlt die Angabe, gilt 1048576. |
| `peers` | nein | Bis zu 200 verbundene Staaten, je `id`, `address`, `name` |
| `description`, `language`, `website`, `contact`, `color` | nein | Angaben zur Anzeige. `language` nach BCP 47, `color` als `#rrggbb` in Kleinbuchstaben. |
| `flag` | nein | Bild als `https://`-Adresse oder als `data:`-Adresse mit PNG, JPEG oder WebP. Sie SOLL höchstens 50 KB groß sein, denn sie zählt zur Größe des Profils. Hinter einer Adresse SOLL ein PNG, JPEG, WebP oder GIF bis 1 MB liegen, siehe unten. |
| `successor` | nein, bei `moved` ja | Neue Adresse oder Adresse eines Nachfolgers |

**Größe.** Ein Profil hat als JWS höchstens 131072 Byte. Ein größeres lehnt ein Empfänger mit `too_large` ab. Server heben die Profile vieler Staaten auf, auch die von Fremden. Zum Profil gehört die ganze Schlüsselakte. Neben einer Flagge von 50 KB reicht der Platz für mehr als 20 Schlüsselwechsel. Ein Staat SOLL seine Schlüssel deshalb nur mit Anlass wechseln.

**Fremde Bilder.** Eine Flagge oder ein Profilbild (Kapitel 07, Abschnitt 1) kann auf einem Server liegen, der weder zum einen noch zum anderen Staat gehört. Lädt der Browser es dort, erfährt dieser Server die IP-Adresse jedes Lesers. Ein Server SOLL solche Bilder deshalb selbst holen, unter den Schutzregeln aus Abschnitt 7, sie aufheben und selbst ausliefern. Er SOLL dabei die Größe begrenzen und nur echte Bilder annehmen. SVG gehört nicht dazu, denn es kann Programme enthalten.

**Endpunkte.** Jede Umsetzung wählt ihre Adressen selbst. Sie beginnen mit `https://` und dürfen Parameter enthalten. Wer Parameter anhängt, MUSS vorhandene behalten.

| Name | Methode | Kapitel |
| --- | --- | --- |
| `inbox` | POST | 04 |
| `entities` | GET | 07 |
| `services`, `registers`, `definitions` | GET | 03, Abschnitt 9 |
| `events` | GET | 06 |
| `status` | GET | 07 |
| `authorize` | GET im Browser | 07 |
| `token` | POST | 07 |
| `jwks` | GET | 07 |
| `compose` | GET im Browser | 03, Abschnitt 10 |

**Fähigkeiten.** `id` ist der Name, `versions` die Liste der unterstützten Versionen. Bei Vorgangsarten mit Namensraum MUSS `definition` die Adresse nennen, unter der die Beschreibung als JSON liegt.

**Prüfung eines Profils:**

1. Das JWS ist nicht zu groß, sonst `too_large`. Es hat den richtigen Typ. `mulink` ist vereinbar, sonst `unsupported`.
2. Die Schlüsselakte ist gültig und gehört zu `id` (Kapitel 02, Abschnitt 4).
3. Die Unterschrift stammt von einem Schlüssel dieser Akte und ist frisch gültig zum Zeitpunkt `time`.
4. `name`, `address`, `revision` und `endpoints.inbox` sind vorhanden und haben die richtige Form, sonst `invalid_data`.
5. Kennt der Empfänger den Staat schon, setzt die Akte die bekannte fort (Kapitel 02, Abschnitt 4).
6. Ist `revision` kleiner als die bekannte und die Akte nicht länger, ist das Profil veraltet. Der Empfänger behält das bekannte, ohne Fehler. Haben zwei Profile dieselbe `revision` und verschiedene Inhalte, gilt das zuletzt empfangene.

**Falsche Angaben.** Alle übrigen Felder prüft der Empfänger einzeln. Hat eine Angabe den falschen Typ, fällt nur sie weg, etwa eine Fähigkeit ohne `id` oder ein Endpunkt, der keine Webadresse ist. Das Profil gilt trotzdem. Sonst verlöre ein Staat wegen eines Tippfehlers in der Beschreibung alle Partner.

**Revision.** Nach dem Einspielen einer alten Sicherung könnte `revision` zurückfallen. Dann nähmen Partner das neue Profil nicht an. Der Staat SOLL deshalb nach einer Rücksicherung mit der aktuellen Unixzeit in Sekunden weiterzählen, wenn sie größer ist.

## 3. Auffinden

Aus einer Adresse wird so ein Staat. Beispiel: `host.example/micro/navaria`.

**Schritt 1: Kandidaten bilden.** Teile die Adresse in Host und Pfad. Die Kandidaten sind, in dieser Reihenfolge:

1. `https://<Host>/.well-known/mulink.json`
2. Wenn es einen Pfad gibt: `https://<Host>/<Pfad>/.well-known/mulink.json`
3. Wenn der Pfad mehrere Teile hat: `https://<Host>/<Pfad ohne letzten Teil>/.well-known/mulink.json`

**Schritt 2: Kandidaten der Reihe nach abrufen.** Antwortet ein Kandidat nicht mit Status 200 und einem lesbaren Hostdokument, folgt der nächste. In einem gefundenen Dokument gilt:

1. Ein Eintrag, dessen `address` genau der gesuchten Adresse entspricht, ist der Treffer.
2. Sonst: Zeigt die gesuchte Adresse auf den Ort des Dokuments, ist der Eintrag mit `default: true` der Treffer. Gibt es nur einen Eintrag, gilt er als Standard. Der Ort eines Dokuments ist seine Adresse ohne `https://` und ohne `/.well-known/mulink.json`. Bei einer Umleitung zählt die Adresse, mit der der Abruf begann.
3. Sonst folgt der nächste Kandidat.

**Schritt 3: Profil prüfen,** wie in Abschnitt 2. Schlägt die Prüfung mit `conflict` fehl, endet die Suche. Sonst folgt der nächste Kandidat.

**Schritt 4: Adresse bestätigen.** Das Profil nennt unter `address` vielleicht eine andere Adresse als die gesuchte, etwa nach einem Umzug. Dann MUSS der Suchende diese Adresse ebenfalls nach Schritt 1 und 2 auflösen. Dort muss sich derselbe Staat mit genau dieser Adresse melden. Meldet sich ein anderer Staat, wird das Profil mit `conflict` abgelehnt. Antwortet dort niemand oder liegt dort kein lesbares Hostdokument, lautet der Fehler `unavailable`. Ohne diese Regel könnte sich jeder mit einer fremden Adresse schmücken.

**Schritt 5: Umzug verfolgen.** Nennt das Profil die gesuchte Adresse, aber den Status `moved` und einen `successor`, löst der Suchende auch diese Adresse nach Schritt 1 und 2 auf.

- Meldet sich dort derselbe Staat mit genau dieser Adresse und gültiger, fortgesetzter Schlüsselakte, gilt das Profil von dort samt der neuen Adresse.
- Meldet sich dort ein anderer Staat oder niemand, bleibt es beim gefundenen Profil. Das ist kein Fehler.

Ein Umweg nach Schritt 4 oder 5 ist einmal erlaubt. Führt er zu einem Profil, das wieder woandershin zeigt, wird es wie jedes andere Profil behandelt und nicht weiter verfolgt.

**Ergebnis merken.** Der Suchende speichert das Profil unter der Kennung des Staates. Danach arbeitet er nur noch mit der Kennung. Hat er mit diesem Staat nichts zu tun, KANN er das Profil nach einigen Tagen wieder löschen. Dazu DARF es dort weder eine Verbindung oder Anfrage noch Teilnehmer, Vorgänge, Post, Ereignisse oder Nachweise dieses Staates geben. So füllt niemand mit erfundenen Staaten seine Datenbank.

**Auffrischen.** Ein Server SOLL die Profile seiner Partner täglich neu laden. Er MUSS es tun, wenn ein Partner `state.updated` schickt und dabei eine neue Adresse nennt. Schlägt ein Abruf fehl, bleibt der alte Stand gültig.

**Fremder unter der alten Adresse.** Eine Domain kann den Besitzer wechseln. Liegt die letzte erfolgreiche Prüfung länger als eine Stunde zurück, MUSS ein Absender die Adresse prüfen, bevor er etwas dorthin schickt. Meldet sich dort ein anderer Staat, schickt er nichts und warnt seinen Betreiber. Wartende Nachrichten bleiben liegen, bis der Partner wieder gefunden ist. Antwortet dort niemand, bleiben sie ebenfalls liegen, wie bei `unavailable`. Eine gültige Quittung von dieser Adresse KANN als erfolgreiche Prüfung zählen. So gelangt keine Post an den neuen Besitzer. Ein kurzer Ausfall ist kein Hinweis auf einen Wechsel.

## 4. Verbinden

Zwei Staaten sind verbunden, wenn beide zugestimmt haben. Ohne Verbindung nimmt ein Staat nur die fünf Nachrichten dieses Abschnitts und des nächsten an. Eine Verbindung ist keine diplomatische Anerkennung. Die regelt Kapitel 06.

Jede Seite führt für jeden bekannten Staat einen Stand:

| Stand | Bedeutung |
| --- | --- |
| `requested` | Wir haben gefragt und warten. |
| `invited` | Wir wurden gefragt und müssen entscheiden. |
| `connected` | Beide haben zugestimmt. |
| `declined` | Eine Seite hat abgelehnt. |
| `ended` | Die Verbindung wurde beendet. |
| `blocked` | Wir nehmen nichts von diesem Staat an. |

Diese Namen gehen nie über die Leitung. Eine Umsetzung kann sie anders nennen.

**Ablauf:**

1. Der Betreiber von Navaria gibt die Adresse von Sorben ein. Navaria findet Sorben wie in Abschnitt 3 und zeigt Name, Adresse und Fingerabdruck.
2. Navaria schickt `link.request` mit der eigenen Adresse, dem eigenen Profil und einer freiwilligen Notiz.
3. Sorben prüft das Profil und ruft es an der genannten Adresse selbst ab. Dann antwortet Sorben mit der Quittung `{"link": "pending"}` und fragt seinen Betreiber.
4. Stimmt er zu, schickt Sorben `link.accept` mit eigenem Profil. Ab dem Zeitpunkt der Zustimmung ist Navaria für Sorben verbunden.
5. Navaria nimmt `link.accept` an und ist ebenfalls verbunden.

Eine Nachricht `link.*` MUSS zugestellt oder endgültig gescheitert sein, bevor der Absender andere Nachrichten an denselben Staat schickt. Sonst überholt der erste Schritt eines Vorgangs die Zustimmung, und der Empfänger lehnt ihn endgültig mit `not_connected` ab.

[`examples/verbindung.json`](examples/verbindung.json) zeigt den ganzen Ablauf.

**Was ein Empfänger tut:**

| Nachricht | Eigener Stand | Neuer Stand | Ergebnis |
| --- | --- | --- | --- |
| `link.request` | `connected` | unverändert | `{"link":"connected"}` |
| `link.request` | `requested` | `connected`, schickt `link.accept` | `{"link":"connected"}` |
| `link.request` | anderer oder keiner | `invited` | `{"link":"pending"}` |
| `link.accept` | `requested` oder `connected` | `connected` | `{"link":"connected"}` |
| `link.accept` | anderer oder keiner | unverändert | Fehler `invalid_transition` |
| `link.decline` | `requested` | `declined` | `{}` |
| `link.decline` | anderer | unverändert | `{}` |
| `link.end` | `connected`, `requested`, `invited` | `ended` | `{}` |
| `link.end` | anderer | unverändert | `{}` |
| alle | `blocked` | unverändert | Fehler `blocked` |

Ein Staat KANN Anfragen ohne Rückfrage annehmen. Er antwortet dann sofort mit `{"link":"connected"}` und schickt zusätzlich `link.accept`. Der Absender von `link.request` MUSS für den Wechsel zu `connected` auf `link.accept` warten, auch wenn die Quittung schon `connected` meldet. Eine Ausnahme gilt, wenn er selbst schon verbunden ist.

Nach dem Ende, einer Ablehnung oder dem Aufheben einer Sperre beginnt eine neue Verbindung wieder mit `link.request`.

**Viele offene Anfragen.** Jeder Fremde kann eine Anfrage schicken. Ein Staat SOLL deshalb begrenzen, wie viele auf eine Entscheidung warten, etwa auf 300. Weitere lehnt er mit `rate_limited` ab. Hat er über eine Anfrage 30 Tage lang nicht entschieden, KANN er sie verwerfen. Der Fragende darf danach neu fragen.

**Ablehnen** schickt `link.decline`, **trennen** schickt `link.end`. Beide KÖNNEN eine Notiz enthalten. Ist eine Notiz kein Text oder länger als 1000 Zeichen, ist das `invalid_data`, und der Stand bleibt unverändert. **Sperren** schickt nichts. Die Gegenseite erfährt davon nur durch den Fehler `blocked`.

**Nach dem Ende** bleiben Vorgänge, Post, Nachweise und Belege bei beiden Seiten erhalten. Neue Nachrichten lehnt der Empfänger mit `not_connected` ab. Der Statusendpunkt für Nachweise antwortet weiter.

## 5. Neues Profil bekannt geben

Ändert sich das Profil, SOLL der Staat allen Partnern `state.updated` schicken. Das gilt besonders für Schlüssel, Adresse, Endpunkte, Fähigkeiten und Status. Der Körper enthält wie bei der Anfrage `address` und `profile`. Das Ergebnis der Quittung nennt die Revision, die der Empfänger jetzt kennt.

Für `link.request`, `link.accept` und `state.updated` gilt: Der Empfänger prüft das mitgeschickte Profil und behandelt es wie ein abgerufenes. Er MUSS es an der genannten Adresse selbst abrufen, wenn er den Staat noch nicht kennt oder wenn sich die Adresse geändert hat. Erst nach dieser Bestätigung gilt die Adresse. Einzelheiten stehen in Kapitel 04, Abschnitt 3.

## 6. Umzug auf eine neue Adresse

Ein Staat behält beim Umzug seine Kennung, seine Schlüssel und alle Partner.

1. Der Staat richtet sich mit denselben Daten und derselben Schlüsselakte unter der neuen Adresse ein. Dort liefert er sein Hostdokument mit der neuen `address` und neuen Endpunkten. Der Status ist `active`. `revision` MUSS höher sein als alles, was der alte Server ausgeliefert hat.
2. Der neue Server schickt allen Partnern `state.updated` und gleicht die Vorgänge ab (Kapitel 05, Abschnitt 8).
3. Jeder Partner ruft die neue Adresse ab und findet dort denselben Staat. Er ersetzt die alte Adresse.
4. Gibt es den alten Server noch, stellt der Betreiber ihn auf den Status `moved`, mit der neuen Adresse in `successor`. Er SOLL dieses Profil noch mindestens 90 Tage ausliefern. So finden auch Partner den Weg, die `state.updated` verpasst haben (Abschnitt 3, Schritt 5).

**Der alte Server DARF nicht weiterhandeln.** Beide Server haben dieselben Schlüssel. Führten beide das Protokoll eines Vorgangs, vergäben sie dieselbe Nummer zweimal. Ein Server mit dem Status `moved` MUSS deshalb:

- im Posteingang jede Nachricht mit dem einfachen Fehler `unavailable` beantworten. Absender versuchen es dann später erneut und erreichen den neuen Server, sobald sie das neue Profil haben,
- keine Schritte, Post, Ereignisse und Nachweise mehr verschicken und keine Fristen auslösen.

Lehnt ein Empfänger mit `unavailable` ab oder antwortet er mehrmals nicht, SOLL der Absender das Profil des Empfängers neu laden und es an der neuen Adresse versuchen.

Zieht ein Staat auf demselben Server um, etwa auf eine andere Domain, entfällt Punkt 4. Unter der alten Adresse SOLL dann eine Umleitung oder das neue Profil liegen.

Bezieht später ein anderer Staat die alte Adresse, hat er eine andere Kennung. Partner merken den Unterschied. Eine Umsetzung DARF NICHT Daten eines Staates einem anderen zuordnen, nur weil die Adresse gleich ist.

## 7. HTTP

**Verschlüsselung.** Alle Verbindungen laufen über HTTPS mit gültigem Zertifikat, TLS 1.2 oder neuer. Eine Umsetzung DARF Prüfungen des Zertifikats NICHT abschalten. Für Tests auf dem eigenen Rechner KANN es eine deutlich gekennzeichnete Einstellung geben, die `http://` und interne Adressen erlaubt.

**Schutz vor internen Adressen.** Ein Server ruft Adressen ab, die andere ihm nennen. Damit niemand ihn auf sein eigenes Netz ansetzen kann, MUSS er vor jeder Verbindung:

1. nur Hostnamen annehmen, die aus `a` bis `z`, `0` bis `9`, `-`, `_` und einzelnen Punkten dazwischen bestehen. Großbuchstaben wandelt er vorher um. Prozentzeichen, Umlaute und ein Punkt am Ende sind damit ausgeschlossen, denn Zertifikat und Sperrlisten passen dann nicht mehr zum Namen,
2. Namen ablehnen, deren letzter Teil eine Zahl ist oder mit `0x` beginnt und nur Hexadezimalziffern enthält. Ausgenommen sind IP-Adressen in der üblichen Form mit vier Zahlen oder nach IPv6. `127.1`, `2130706433` und `0x7f000001` meinen für viele Bibliotheken den eigenen Rechner,
3. den Namen auflösen und alle Ergebnisse prüfen,
4. abbrechen, wenn eines nicht öffentlich ist,
5. sich genau mit einer der geprüften Adressen verbinden, damit eine zweite Auflösung nichts anderes liefert.

Nicht öffentlich sind mindestens: `0.0.0.0/8`, `10.0.0.0/8`, `100.64.0.0/10`, `127.0.0.0/8`, `169.254.0.0/16`, `172.16.0.0/12`, `192.0.0.0/24`, `192.168.0.0/16`, `198.18.0.0/15`, alles ab `224.0.0.0`, dazu `::/96`, `::ffff:0:0/96`, `64:ff9b::/96`, `2001::/23`, `2002::/16`, `fc00::/7`, `fe80::/10` und `ff00::/8`. Diese Regel gilt auch für Umleitungen, Webhooks und Dienstbeschreibungen.

**Was Fremde über einen Abruf erfahren.** Auch jemand ohne Verbindung kann einen Abruf auslösen: mit `link.request`, mit einer Eintragung ins Verzeichnis oder mit einer Anmeldung. Scheitert der Abruf, lautet die Antwort immer `unavailable` mit demselben Satz. Sie DARF NICHT zeigen, ob es den Namen gibt, ob die Adresse intern ist, ob ein Anschluss offen war oder was dort stand. Das gilt auch für `message` und `details`. Sonst ließe sich mit vielen Anfragen das eigene Netz abtasten. Erlaubt bleiben `conflict`, `invalid_signature`, `unknown_key` und `rate_limited`, denn sie beschreiben einen Staat, der wirklich geantwortet hat, oder die eigene Grenze. Den genauen Grund zeigt der Server nur seinem Betreiber.

**Umleitungen.** Bei GET folgt ein Server höchstens 3 Umleitungen (301, 302, 307, 308). Bei POST folgt er keiner. Beim Abruf einer Dienstbeschreibung folgt er ebenfalls keiner, siehe Kapitel 07.

**Grenzen.** Eine Anfrage SOLL nach spätestens 30 Sekunden abbrechen. Ein Server MUSS die Größe jeder Antwort begrenzen. Folgende Größen MUSS er mindestens annehmen: Hostdokument 2 MiB, Quittung 1 MiB, Listen von Teilnehmern und Ereignissen 4 MiB.

**Köpfe.** Anfragen mit Körper tragen `Content-Type: application/json`, der Tokenendpunkt `application/x-www-form-urlencoded`. Antworten tragen `Content-Type: application/json`, auch mit `charset=utf-8`. Ein Empfänger SOLL sich nicht auf den Kopf verlassen, sondern den Inhalt lesen. Endpunkte brauchen keine Cookies und DÜRFEN keine verlangen.

**Zwischenspeicher.** Antworten der Endpunkte tragen `Cache-Control: no-store`, wenn nichts anderes dasteht. Ein Zwischenspeicher vor `/.well-known/mulink.json` ist erlaubt. Ein Empfänger erkennt alte Stände an `revision` und der Länge der Schlüsselakte.

**Wartung.** Endpunkte SOLLEN auch erreichbar sein, wenn die Oberfläche für Besucher gesperrt ist. Muss ein Server ganz pausieren, antwortet er mit Status 503. Absender versuchen es dann später erneut.

**Status 401.** HTTP verlangt dabei den Kopf `WWW-Authenticate` (RFC 9110, Abschnitt 15.5.2). Endpunkte des Protokolls senden `WWW-Authenticate: MuLink`. Absender werten ihn nicht aus.

**Fehler der Leseendpunkte** haben dieselbe Form wie beim Posteingang: `{"error": {"code": …, "message": …}}` mit passendem Status. Ein unbekannter Parameter wird ignoriert.

**Drosselung.** Ein Leseendpunkt SOLL Anfragen je Absender begrenzen, etwa auf 300 in der Minute. Darüber antwortet er mit `rate_limited` und dem Kopf `Retry-After`.

**Wer ist ein Absender?** Wo eine Grenze nach IP-Adresse zählt, SOLL bei IPv6 das ganze Netz `/64` als ein Absender gelten. Ein einzelner Anschluss hat dort so viele Adressen, dass eine Zählung je Adresse nichts begrenzt. Eine IPv4-Adresse in der Form `::ffff:192.0.2.1` zählt wie `192.0.2.1`.

## 8. Stilllegung und Nachfolger

Ein Staat, der aufhört, geht in zwei Schritten:

1. **`closing`**: Das ist nur eine Ankündigung. Alles läuft weiter. Partner SOLLEN ihre Betreiber informieren, damit sie Belege sichern und Vorgänge abschließen.
2. **`closed`**: Der Staat nimmt keine Nachrichten mehr an. Der Posteingang antwortet mit `not_connected`. Partner DÜRFEN mit ihm nichts Neues mehr beginnen.

Offene Vorgänge bleiben auf ihrem letzten Stand stehen, wenn der geschlossene Staat das Protokoll führt. Öffnet er wieder, ist sein Status `active`, und alles geht weiter.

Jeder Wechsel ist ein neues Profil und wird mit `state.updated` bekannt gegeben. Hostdokument, Teilnehmerprofile und Statusendpunkt SOLLEN nach der Schließung so lange wie möglich erreichbar bleiben. Belege bleiben auch ohne Server prüfbar.

**`successor`** kann bei `closing` und `closed` die Adresse eines anderen Staates nennen, der die Nachfolge antritt. Ob es derselbe Staat an einem neuen Ort ist oder ein anderer, entscheidet allein die Kennung, die sich dort meldet.

Ein Nachfolger ist ein eigener Staat mit eigener Kennung. Partner KÖNNEN ihn anzeigen und eine Verbindung vorschlagen. Sie DÜRFEN Rechte, Verbindungen, Guthaben oder Vorgänge NICHT von selbst übertragen. Die Angabe stammt nur vom alten Staat.

## 9. Was ein Staat öffentlich anbietet

Diese drei Leseendpunkte sind freiwillig. Die Antworten sind nicht unterschrieben. Verbindlich wird etwas erst durch einen Vorgang.

**`services`**: Leistungen, die Behörden und Unternehmen anbieten.

```json
{ "services": [ { "type": "visa.application", "title": "Visum für Besucher", "description": "Bearbeitung in drei Tagen.", "institution": { "id": "mn_….k3v7q2m5x8c4b9da", "name": "Einwanderungsamt", "address": "einwanderungsamt@sorben.example", "kind": "institution" } } ] }
```

Wer die Leistung nutzt, eröffnet einen Vorgang der Art `type` mit `institution` als Gegenüber.

**`registers`**: öffentliche Register, etwa Gesetze oder Unternehmen.

- Ohne Parameter: `{"registers": [{"id", "title", "description", "items"}]}`. `items` ist die Anzahl.
- Mit `register=<id>`: `{"register", "title", "items": […], "nextOffset"}`. Weitere Parameter: `q` sucht, `offset` blättert. Eine Seite hat höchstens 100 Einträge. Bei langen Texten KANN sie kürzer sein. Fehlt `nextOffset`, war es die letzte.
- Ein Eintrag hat `id` und `title`, dazu freiwillig `number`, `status`, `text`, `data`, `effectiveAt` und `updatedAt`.
- Unbekanntes oder nicht öffentliches Register: `not_found`.

**`definitions`**: Beschreibungen der Vorgangsarten, die der Staat bearbeitet.

- Ohne Parameter: `{"definitions": […]}`.
- Mit `type=<Name>`: genau diese Beschreibung als Objekt, sonst `not_found`.

Die Formen stehen in [`schemas/responses.schema.json`](schemas/responses.schema.json).

## 10. Verweise zwischen Oberflächen

Ein Bürger aus Navaria liest auf der Website von Sorben und möchte dort ein Visum beantragen. Handeln kann er nur über seinen eigenen Staat. Dafür ist der freiwillige Endpunkt `compose` da. Er wird im Browser geöffnet:

`<compose>?an=<Kennung oder Adresse des Empfängers>&art=<mail oder Name einer Vorgangsart>`

1. Sorben fragt den Besucher nach seiner Heimatadresse und findet das Profil von Navaria.
2. Sorben leitet den Browser zu `compose` von Navaria weiter, mit `an` und `art`.
3. Navaria meldet den Besucher bei Bedarf an und öffnet ein vorausgefülltes Formular.

Navaria MUSS die Werte wie jede fremde Eingabe behandeln. Es DARF nichts abschicken, bevor der Besucher es bestätigt. Fehlt `art`, gilt `mail`.

## 11. Empfehlungen und Verzeichnisse

Neue Partner finden sich über Adressen, die jemand kennt. Drei freiwillige Hilfen kommen ohne Zentrale aus:

1. **Partner von Partnern.** Das Profil nennt unter `peers` verbundene Staaten. Eine Oberfläche KANN sie vorschlagen. Ein Staat MUSS einzelne Partner oder die ganze Liste weglassen können.
2. **Empfehlungsliste.** Eine Software KANN eine Liste bekannter Adressen mitliefern. Sie ist nur ein Vorschlag.
3. **Verzeichnis.** Jeder Server KANN ein Verzeichnis betreiben. Der Betreiber eines anderen Servers trägt dessen Adresse von Hand ein.

Ein Verzeichnis antwortet auf GET:

```json
{ "mulink": "1.0", "kind": "directory", "title": "Verzeichnis der Küstenstaaten", "states": [ { "id": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq", "address": "navaria.example", "name": "Navaria", "description": "Republik an der Küste.", "checkedAt": "2027-01-15T10:00:00Z" } ] }
```

Eintragen kann man sich mit POST und `{"address": "navaria.example"}`. Das Verzeichnis ruft das Profil selbst ab und glaubt keinen anderen Angaben. Es antwortet mit `{"status": "listed"}` (Status 200) oder `{"status": "waiting"}` (Status 202). Ist die Adresse keine Staatsadresse, lautet der Fehler `invalid_data`. Findet das Verzeichnis dort keinen Staat, gilt Abschnitt 7: `unavailable` ohne nähere Angaben.

Jede Eintragung löst einen Abruf aus und bleibt liegen. Ein Verzeichnis SOLL sie deshalb begrenzen, etwa auf 10 je Stunde und Absender und auf 500 am Tag. Darüber antwortet es mit `rate_limited`.

Ein Eintrag ist nur ein Hinweis auf eine Adresse. Wer sich verbinden will, MUSS den Staat selbst auffinden und prüfen. Das Netz MUSS ohne jedes Verzeichnis funktionieren.
