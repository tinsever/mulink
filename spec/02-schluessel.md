# 02 Schlüssel und Unterschriften

Dieses Kapitel ist Teil des Pflichtkerns.

## 1. Zwei Arten von Schlüsseln

Jeder Staat hat:

- einen **Stammschlüssel**. Aus dem ersten folgt die Kennung des Staates. Er unterschreibt nur die Schlüsselakte. Er SOLL nicht dauerhaft auf dem Server liegen.
- einen oder mehrere **Betriebsschlüssel**. Sie unterschreiben alles andere und liegen auf dem Server.

Beide sind Ed25519-Schlüssel nach RFC 8032. Ein öffentlicher Schlüssel hat 32 Byte. Im Protokoll steht er in Base64url, das ergibt 43 Zeichen.

## 2. Unterschrift

Jede Unterschrift ist ein JWS in Kompaktform nach RFC 7515 mit Ed25519 nach RFC 8037:

```
BASE64URL(Kopf) . BASE64URL(Inhalt) . BASE64URL(Unterschrift)
```

Der Kopf ist ein JSON-Objekt mit genau diesen Angaben:

```json
{ "alg": "EdDSA", "kid": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq#k1", "typ": "mulink-message+jws" }
```

| Feld | Regel |
| --- | --- |
| `alg` | MUSS `EdDSA` sein. Jeder andere Wert wird abgelehnt, auch `none`. |
| `kid` | Staatskennung, `#` und Name des Schlüssels. Der Stammschlüssel heißt `root`. |
| `typ` | Art des Objekts, siehe Tabelle. Der Vergleich ist exakt. |

Ein Empfänger MUSS ein JWS mit dem Kopffeld `crit` ablehnen. Andere unbekannte Kopffelder ignoriert er. Er DARF NICHT Schlüssel verwenden, die im Kopf stehen oder auf die der Kopf verweist (`jwk`, `jku`, `x5u`, `x5c`).

| `typ` | Inhalt | Maßgeblicher Zeitpunkt | frisch |
| --- | --- | --- | --- |
| `mulink-keys+jws` | Eintrag der Schlüsselakte | eigene Regeln, Abschnitt 4 | |
| `mulink-profile+jws` | Profil eines Staates | `time` | ja |
| `mulink-entity+jws` | Profil eines Teilnehmers | `time` | ja |
| `mulink-message+jws` | Nachricht | `time` | ja |
| `mulink-receipt+jws` | Quittung | `time` | ja |
| `mulink-status+jws` | Statusauskunft | `checkedAt` | ja |
| `JWT` | Ausweis bei der Anmeldung | `iat` | ja |
| `mulink-step+jws` | Schritt eines Vorgangs | `time` | nein |
| `mulink-entry+jws` | Eintrag eines Protokolls | `time` | nein |
| `mulink-event+jws` | Ereignis | `time` | nein |
| `mulink-credential+jws` | Nachweis | `issuedAt` | nein |

Was „frisch“ bedeutet, steht in Abschnitt 5.

**Zum Verfahren.** RFC 9864 empfiehlt für Ed25519 den neueren Namen `Ed25519` und führt `EdDSA` als veraltet. µLink 1.x bleibt bewusst bei `EdDSA`, weil fast alle Bibliotheken diesen Namen kennen. Der Schlüssel ist in beiden Fällen derselbe.

## 3. Unterschreiben und Prüfen

So entsteht eine Unterschrift:

1. Schreibe Kopf und Inhalt als JSON in UTF-8.
2. Kodiere beide in Base64url.
3. Verbinde sie mit einem Punkt.
4. Unterschreibe diese ASCII-Zeichenkette mit Ed25519. Das ergibt 64 Byte.
5. Hänge einen Punkt und die Unterschrift in Base64url an.

[`examples/jws.json`](examples/jws.json) zeigt jeden Zwischenschritt.

Die **Prüfsumme eines JWS** ist SHA-256 über die ganze Kompaktform als ASCII-Zeichenkette, einschließlich beider Punkte. Quittungen und Protokolle verweisen damit auf andere Objekte.

So wird geprüft:

1. Die Zeichenkette hat genau zwei Punkte, und alle drei Teile sind gültiges Base64url. Sonst: `invalid_request`.
2. Kopf und Inhalt sind JSON-Objekte. Sonst: `invalid_request`.
3. `alg` ist `EdDSA`, `crit` fehlt, `kid` ist eine Zeichenkette. Sonst: `invalid_signature`.
4. `typ` ist genau der Typ, der an dieser Stelle erwartet wird. Sonst: `invalid_request`.
5. Der Staat vor dem `#` in `kid` ist der Staat, dessen Schlüsselakte verwendet wird, und der Schlüssel steht in dieser Akte. Sonst: `unknown_key`.
6. Die Unterschrift passt zu den übertragenen Bytes. Sonst: `invalid_signature`.
7. Der Schlüssel durfte zu diesem Zeitpunkt unterschreiben, siehe Abschnitt 5. Sonst: `unknown_key`.

Dazu kommt bei jedem Objekt eine Prüfung der Zuständigkeit: Der Staat aus `kid` MUSS der Staat sein, der im Inhalt als Urheber steht, etwa `from` bei einer Nachricht oder `origin` bei einem Ereignis. Sonst könnte ein Staat im Namen eines anderen sprechen.

Die Prüfung folgt RFC 8032, Abschnitt 5.1.7. Eine Umsetzung MUSS Unterschriften ablehnen, deren Teil S nicht kleiner als die Gruppenordnung ist. Verbreitete Bibliotheken tun das von sich aus.

## 4. Schlüsselakte

Die Schlüsselakte ist die vollständige Geschichte der Schlüssel eines Staates. Sie ist eine Liste von JWS vom Typ `mulink-keys+jws`, der älteste Eintrag zuerst. Sie steht im Profil unter `keyLog`.

Inhalt eines Eintrags ([Schema](schemas/key-entry.schema.json)):

```json
{
  "mulink": "1.0",
  "state": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq",
  "seq": 1,
  "time": "2027-02-01T00:00:00Z",
  "prev": "5f0c…",
  "root": "dmCn…",
  "keys": [
    { "kid": "k1", "public": "8Kx2…", "status": "retired", "since": "2027-01-01T00:00:00Z", "until": "2027-02-01T00:00:00Z" },
    { "kid": "k2", "public": "Q9sP…", "status": "active", "since": "2027-02-01T00:00:00Z" }
  ]
}
```

| Feld | Bedeutung |
| --- | --- |
| `state` | Kennung des Staates |
| `seq` | Nummer des Eintrags, beginnt bei 0 |
| `time` | Zeitpunkt des Eintrags |
| `prev` | Prüfsumme des vorigen JWS, beim ersten Eintrag `null` |
| `root` | Öffentlicher Stammschlüssel, der ab jetzt gilt |
| `keys` | Alle Betriebsschlüssel, die es je gab |

Ein Schlüssel hat einen Namen `kid` (`^[a-z0-9][a-z0-9_-]{0,31}$`, nicht `root`), den öffentlichen Schlüssel, einen Status, den Beginn `since` und bei allen Status außer `active` das Ende `until`.

| Status | Bedeutung |
| --- | --- |
| `active` | Der Schlüssel darf unterschreiben. |
| `retired` | Er unterschreibt nicht mehr. Alte Unterschriften gelten weiter. |
| `revoked` | Er war möglicherweise in fremder Hand. |

**Unterschrift der Einträge.** Eintrag 0 ist mit dem Stammschlüssel unterschrieben, den er selbst unter `root` nennt. Jeder weitere Eintrag ist mit dem `root` des vorigen Eintrags unterschrieben. Der Kopf nennt immer `kid` = `<Staatskennung>#root`.

**Prüfung.** Wer eine Akte prüft, MUSS alle Einträge der Reihe nach durchgehen und jeden dieser Punkte prüfen:

1. Die Akte hat 1 bis 500 Einträge.
2. Aus `root` von Eintrag 0 folgt die Kennung des Staates (Kapitel 01, Abschnitt 2).
3. `mulink`, `state`, `seq` und `prev` stimmen, `time` ist ein gültiger Zeitpunkt.
4. Die Unterschrift stimmt mit dem richtigen Stammschlüssel.
5. Kein `kid` kommt in einem Eintrag doppelt vor. `until` ist genau dann vorhanden, wenn der Status nicht `active` ist.
6. Jeder Schlüssel aus dem vorigen Eintrag ist noch da. `public` und `since` sind unverändert.
7. Ein Status ändert sich nur vorwärts: von `active` zu `retired` oder `revoked`, von `retired` zu `revoked`.
8. Ein einmal gesetztes `until` bleibt unverändert.

Ein neuer Schlüssel darf gleich als `retired` oder `revoked` erscheinen, etwa nach einem Umzug auf andere Software. `time` darf hinter dem vorigen Eintrag zurückliegen. Beides ist kein Fehler, denn maßgeblich ist die Reihenfolge der Einträge.

Schlägt ein Punkt fehl, ist die ganze Akte ungültig: `invalid_signature`. [`examples/schluesselwechsel.json`](examples/schluesselwechsel.json) enthält eine gültige und mehrere ungültige Akten.

**Fortsetzung.** Kennt ein Empfänger schon eine Akte des Staates, vergleicht er beide Listen Zeichenkette für Zeichenkette:

- Die neue beginnt mit allen bekannten Einträgen: Sie gilt.
- Die neue ist ein kürzerer Anfang der bekannten: Sie ist veraltet, etwa aus einem Zwischenspeicher. Der Empfänger ignoriert sie ohne Fehler.
- Sonst widersprechen sie sich. Der Empfänger MUSS die neue mit `conflict` ablehnen, bei der bekannten bleiben und seinen Betreiber warnen.

Damit gilt beim ersten Kontakt Vertrauen auf Sicht. Ab dann kann niemand die Kennung übernehmen, der nicht den Stammschlüssel hat.

## 5. Gilt ein Schlüssel?

Eine Unterschrift nennt einen Schlüssel und einen Zeitpunkt. Der Schlüssel gilt, wenn der Zeitpunkt nicht vor `since` minus 600 Sekunden und nicht nach `until` plus 600 Sekunden liegt. Ein aktiver Schlüssel hat kein Ende.

Den Zeitpunkt schreibt der Unterzeichner selbst. Wer einen Schlüssel gestohlen hat, kann ihn zurückdatieren. Deshalb gibt es eine zusätzliche Regel:

- **Frische Objekte** (Tabelle in Abschnitt 2) werden mit einem Schlüssel im Status `revoked` immer abgelehnt: `unknown_key`. „Frisch“ meint die Art des Objekts und keine Altersgrenze.
- **Aufgehobene Objekte** wie Einträge und Nachweise behalten ihre Gültigkeit, wenn ihr Zeitpunkt vor dem Widerruf liegt. Wer sie anzeigt, MUSS auf den späteren Widerruf hinweisen. Allein mit einem solchen Schlüssel ist nichts bewiesen.
- **Schritte** sind frisch, bis sie im Protokoll stehen. Ein Protokollführer MUSS einen neuen Schritt mit einem widerrufenen Schlüssel ablehnen: `unknown_key`. Steht der Schritt schon in einem Eintrag, zählt er nur, wenn auch der Zeitpunkt des Eintrags nicht später als 600 Sekunden nach dem Widerruf liegt. Sonst: `invalid_signature`. „Widerruf“ meint hier `time` des Akteneintrags, in dem der Schlüssel zum ersten Mal `revoked` ist. War er vorher schon `retired`, liegt `until` früher. Rechtzeitig aufgenommene Schritte verlieren dadurch nichts.

Ereignisse und Nachweise kommen in einer Nachricht an, die selbst frisch sein muss. Ein Dieb mit einem widerrufenen Schlüssel kann sie also nicht mehr einliefern. Schritte reichen auch andere Staaten weiter, deshalb brauchen sie die eigene Regel.

**Was übrig bleibt.** Führt ein Komplize des Diebes das Protokoll eines gemeinsamen Vorgangs, kann er einen rückdatierten Schritt in einen rückdatierten Eintrag stecken. Die übrigen Beteiligten bemerken das nur, wenn sie schon einen anderen Eintrag mit dieser Nummer haben. Deshalb informiert ein betroffener Staat seine Partner (Abschnitt 7, Punkt 4).

**Unbekannter Schlüssel.** Führt die Prüfung eines frischen Objekts zu `unknown_key`, ist vielleicht nur das eigene Bild veraltet. Der Empfänger SOLL das Profil des Staates einmal neu laden und noch einmal prüfen. Er MUSS diese Abrufe begrenzen, zum Beispiel auf 5 je Staat in 10 Minuten.

## 6. Betriebsschlüssel wechseln

1. Erzeuge einen neuen Betriebsschlüssel mit neuem Namen.
2. Schreibe einen neuen Eintrag der Schlüsselakte. Der alte Schlüssel ist darin `retired` mit `until` = jetzt, der neue `active` mit `since` = jetzt.
3. Unterschreibe den Eintrag mit dem Stammschlüssel.
4. Veröffentliche ein neues Profil mit der verlängerten Akte. Unterschreibe es mit dem neuen Schlüssel.
5. Schicke allen Partnern `state.updated`.

Nachrichten, die noch auf ihre Zustellung warten, bleiben gültig. Ihr Zeitpunkt liegt vor dem Ende des alten Schlüssels.

Ein Staat SOLL seinen Betriebsschlüssel mindestens einmal im Jahr wechseln. Den alten geheimen Schlüssel löscht er danach.

## 7. Betriebsschlüssel in fremder Hand

Bei Verdacht läuft der Wechsel genauso. Der alte Schlüssel bekommt aber den Status `revoked`. Ist eine alte Sicherung in fremde Hände geraten, bekommen ihn auch die früheren Schlüssel, die darin standen. Zusätzlich MUSS der Staat:

1. alle wartenden Nachrichten in einen neuen Umschlag mit neuer Kennung, neuer Zeit und neuem Schlüssel stecken,
2. enthaltene eigene Schritte (Kapitel 05), die mit dem widerrufenen Schlüssel unterschrieben sind, neu unterschreiben. Sie bekommen den jetzigen Zeitpunkt in `time`, weil der neue Schlüssel erst ab jetzt gilt. Alle anderen Felder bleiben gleich, auch die Schrittkennung,
3. enthaltene Profile und Statusauskünfte durch aktuelle ersetzen. Wartende Einträge (`case.entry`) bekommen nur den neuen Umschlag, denn sie stehen schon im Protokoll,
4. seine Partner über den Zeitraum informieren, in dem der Schlüssel missbraucht worden sein kann.

Enthaltene Ereignisse und Nachweise bleiben unverändert. Ihr Zeitpunkt liegt vor dem Widerruf.

`until` ist der Zeitpunkt des Widerrufs. War der Schlüssel schon `retired`, bleibt `until` beim alten Wert (Abschnitt 4). Ein Staat DARF den Zeitpunkt NICHT weit zurückdatieren, um alte Unterschriften loszuwerden. Technisch verhindern lässt sich das nicht. Belege (Kapitel 09) enthalten deshalb den Stand der Akte, der zu ihren Unterschriften passt.

## 8. Stammschlüssel wechseln

Ein neuer Eintrag nennt den neuen Stammschlüssel unter `root` und ist noch mit dem alten unterschrieben. Ab dem nächsten Eintrag gilt der neue. Die Kennung des Staates bleibt gleich, denn sie hängt nur an Eintrag 0.

Ist der Stammschlüssel verloren, kann der Staat seine Schlüssel nie mehr ändern. Ist er gestohlen, kann der Dieb die Kennung übernehmen. In beiden Fällen hilft nur ein neuer Staat mit neuer Kennung, siehe Kapitel 03, Abschnitt 8. Partner müssen dem Nachfolger auf anderem Weg glauben.

## 9. Wiederherstellung

Eine Umsetzung MUSS ihrem Betreiber den geheimen Stammschlüssel als Datei zum Aufheben anbieten. Damit der Staat auf andere Software umziehen kann, SOLL die Datei diese Form haben:

```json
{
  "mulink": "1.0",
  "kind": "recovery",
  "state": "mn_izspmjwf7on7r6ngphovvs6fzua3epbq",
  "name": "Navaria",
  "address": "navaria.example",
  "rootSecret": "…"
}
```

`rootSecret` ist Base64 mit Auffüllzeichen über 64 Byte: zuerst der geheime Schlüssel nach RFC 8032 (32 Byte), dann der öffentliche Stammschlüssel (32 Byte). Weitere Felder sind erlaubt.

Diese Datei geht nie über das Protokoll. Wer sie hat, ist der Staat.

Nach einem Totalausfall braucht der Betreiber außerdem die letzte Schlüsselakte. Hat er sie nicht, findet er sie in jedem Profil, das ein Partner gespeichert hat, und in jedem Beleg. Er MUSS diese Akte fortsetzen. Eine neue Akte ab Eintrag 0 lehnen alle Partner ab.

## 10. Fingerabdruck

Zwei Betreiber können sich eine kurze Zahl vorlesen, um beim ersten Kontakt sicher zu sein. Sie entsteht so:

1. SHA-256 über die ASCII-Zeichenkette `mulink-fingerprint:` und die Staatskennung.
2. Die ersten 12 Byte der Prüfsumme in 6 Paare teilen.
3. Jedes Paar als Zahl lesen (höherwertiges Byte zuerst) und den Rest bei Teilung durch 10000 nehmen.
4. Jede Zahl mit führenden Nullen auf 4 Stellen bringen und mit Leerzeichen verbinden.

Ergebnis: sechs Gruppen wie `0412 9930 …`. Ein Beispiel mit Zwischenwerten steht in [`examples/werte.json`](examples/werte.json). Eine Oberfläche SOLL den Fingerabdruck beider Staaten anzeigen, bevor ein Betreiber eine Verbindung bestätigt.
