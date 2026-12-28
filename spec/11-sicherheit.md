# 11 Sicherheit und Datenschutz

Dieses Kapitel fasst zusammen, wovor µLink schützt, wovor nicht und was eine Umsetzung tun MUSS. Die einzelnen Regeln stehen in den Fachkapiteln.

## 1. Worauf sich wer verlässt

| Wer | Vertraut | Worauf |
| --- | --- | --- |
| Spieler | seinem Heimatstaat | Der Betreiber könnte in seinem Namen unterschreiben und alles lesen, was dort liegt. |
| Staat | seinen Partnern | nur darauf, wer bei ihnen handeln darf. Alles andere prüft er selbst. |
| Beteiligte | dem Protokollführer | nur darauf, dass er Schritte nicht verschleppt oder verschweigt. Fälschen kann er nichts. |
| Alle | dem Zertifikatssystem des Webs | nur beim ersten Kontakt mit einem Staat. |

µLink verteilt Vertrauen, beseitigt es aber nicht. Ein Staat kann lügen. Er kann nur nicht abstreiten, was er unterschrieben hat, und nicht im Namen anderer lügen.

## 2. Bedrohungen und Schutz

| Angriff | Schutz | Kapitel |
| --- | --- | --- |
| Jemand gibt sich als anderer Staat aus. | Jede Unterschrift gehört zu einer Kennung, die aus dem Schlüssel folgt. | 01, 02 |
| Jemand nennt im eigenen Profil eine fremde Adresse. | Die Adresse wird beim genannten Host bestätigt. | 03 |
| Jemand stiehlt einen alten, schon ersetzten Schlüssel. | Nachrichten laufen höchstens 60 Tage. Danach nimmt niemand mehr eine Nachricht mit ihm an. Früher hilft der Widerruf. | 02, 04 |
| Jemand übernimmt eine Domain. | Partner kennen die Kennung und die Schlüsselakte. Sie prüfen die Adresse vor dem Versand und schicken dem neuen Besitzer nichts. | 02, 03 |
| Eine Nachricht wird verändert oder untergeschoben. | Unterschrift über genau die übertragenen Bytes | 02, 04 |
| Eine alte Nachricht wird noch einmal geschickt. | Kennung, Ablaufdatum und gespeicherte Quittung | 04 |
| Eine Nachricht für A wird an B weitergeleitet. | `to` ist unterschrieben. | 04 |
| Ein JWS wird als etwas anderes ausgegeben. | `typ` im Kopf wird geprüft. | 02 |
| Ein Betriebsschlüssel wird gestohlen. | Widerruf in der Akte. Frische Objekte und neue Schritte damit werden abgelehnt, auch rückdatierte. | 02, 05 |
| Der Protokollführer vergibt eine Nummer zweimal. | Kette aus Prüfsummen, Anhalten, Beweis durch zwei Unterschriften | 05 |
| Der Protokollführer behauptet einen falschen Zustand. | Alle rechnen nach. | 05 |
| Der Protokollführer erfindet die Zustimmung eines Staates, der gerade nicht erreichbar ist. | Ein Eintrag wirkt erst, wenn die Unterschrift des Verfassers geprüft ist. | 05 |
| Ein Fremder will einen Vorgang zum Stillstand bringen. | Angehalten wird nur durch zwei Unterschriften des Protokollführers, nie durch bloße Angaben. | 05 |
| Eine mitgeschickte Vorgangsart verlangt nur eine schwache Befugnis. | Fremde Beschreibungen bestimmen keine Befugnisse und lösen nichts von selbst aus. | 05 |
| Ein Absender nennt eine fremde Antwortadresse. | Angezeigt wird der Host des unterzeichnenden Staates. | 01, 06 |
| Der Protokollführer baut einen Schritt an anderer Stelle ein. | `base` ist vom Verfasser unterschrieben. | 05 |
| Jemand tauscht einen Vertragstext vor der Unterschrift aus. | `pins` enthält die Prüfsumme des Textes. | 05 |
| Ein Unbeteiligter fragt Vorgänge ab. | Antwort `not_found`, ohne Unterschied zu unbekannten Vorgängen | 05 |
| Ein Server wird benutzt, um interne Server abzufragen. | Prüfung der aufgelösten Adressen, feste Regeln für Hostnamen | 03 |
| Ein Fremder tastet mit vielen Anfragen ein internes Netz ab. | Jeder gescheiterte Abruf ergibt dieselbe Antwort `unavailable`. Gründe sieht nur der Betreiber. | 03 |
| Ein böswilliger Dienst fängt eine Anmeldung ab. | PKCE, `state`, `nonce`, `iss`, feste Rücksprungadressen | 07 |
| Ein fremder Text enthält Schadcode. | Maskieren vor der Ausgabe | 06 |
| Ein eingelesener Feed enthält Verweise auf Dateien des Servers oder bläht sich beim Lesen auf. | Eigene XML-Definitionen sind verboten, dazu Grenzen für Größe, Tiefe und Zahl. | 06 |
| Ein eingelesener Feed ist so gebaut, dass das Lesen Stunden dauert, oder vergibt bei jedem Abruf neue Kennungen. | Der Aufwand wächst höchstens im gleichen Maß wie die Größe. Je Feed merkt sich der Server nur begrenzt viele Beiträge. | 06 |
| Ein kleines Bild enthält so viele Bildpunkte, dass der Speicher beim Öffnen nicht reicht. | Breite und Höhe werden vor dem Öffnen gelesen und mit dem freien Speicher verglichen. | 11, Abschnitt 3 |
| Ein Partner oder eine Anwendung erreicht einen abgeschalteten Bereich auf einem Umweg. | Jeder Eingang prüft selbst, ob es den Bereich gibt: Post, Ereignisse, Vorgänge, Dateien und Meldungen. | 06, 10 |
| Ein Portal verknüpft eine Figur, die abgelehnt oder die Verknüpfung beendet hat. | Die Ablehnung gilt der Figur und nicht der Nummer. Ältere Anmeldungen zählen nicht mehr. | 10 |
| Ein Brief oder eine Nachricht enthält Befehle für ein angeschlossenes Programm mit KI. | Kennzeichnung als Daten, eng begrenzte Zugangsschlüssel, Schlüssel nur zum Lesen | 10 |
| Eine Flut von Anfragen | Drosselung je Absender und Partner, engere Grenzen für nicht verbundene Staaten, Größengrenzen | 03, 04 |
| Ein Fremder verbraucht die Grenzen, und niemand sonst kann sich verbinden oder einen Umzug melden. | Getrennte Zähler je Absender, Host und Partner. Bei IPv6 zählt das Netz `/64`. | 03, 04 |
| Fremde füllen die Datenbank mit erfundenen Staaten. | Profile höchstens 128 KB, höchstens etwa 300 offene Anfragen. Alte Anfragen und ungenutzte Profile verschwinden. | 03 |
| Ein Partner schickt Inhalte, die den Arbeitsspeicher füllen: Texte, tiefe Listen, riesige Akten. | Grenzen je Objekt, höchstens 50000 Objekte und Listen je Dokument, Lesen in Abschnitten | 01, 04, 05 |
| Ein Partner schickt falsche Typen, damit Seiten oder Hintergrundläufe abbrechen. | Jeder Typ wird beim Annehmen geprüft. Freiwillige Angaben fallen weg. | 01, 03, 04, 07 |
| Ein Partner antwortet langsam oder nie. | Zustellung reihum, langsame Empfänger zuletzt | 04 |
| Ein Partner nennt beim Abgleich immer neue Vorgänge oder läuft im Kreis. | Höchstens 500 je Seite, `next` MUSS steigen, Grenzen je Tag und für offene Fragen | 05 |
| Ein Protokollführer nennt erfundene Verfasser, damit andere viele Adressen abrufen. | Abruf erst nach geprüfter Unterschrift, höchstens 10 Verfasser je Nachricht | 05 |
| Ein Partner bringt tausende eigene Vorgangsarten mit. | Höchstens 100000 Byte je Beschreibung, etwa 100 Fassungen je Staat | 05 |
| Ein Beteiligter macht einen Vorgang so lang, dass niemand mehr einen Beleg bekommt. | Belege haben keine Höchstgröße und entstehen Eintrag für Eintrag. | 09 |
| Ein Partner umgeht ein beendetes Abo mit einem weiteren oder engeren Muster. | Überlappende Muster stehen unter `denied`. | 06 |
| Jemand richtet eine Anwendung ein und liest über ihre Meldungen mehr, als er darf. | Themen verlangen die passende Befugnis. Neue Anwendungen haben keine. | 10 |
| Jemand sitzt kurz an einem angemeldeten Rechner und lädt Schlüssel oder spielt eine Sicherung ein. | Vorher noch einmal das Kennwort des Kontos | 11, Abschnitt 3 |
| Ein Partner überschüttet die Spieler mit Benachrichtigungen. | Viele gleichartige werden zu einer zusammengefasst. | 11, Abschnitt 3 |

**Davor schützt µLink nicht:**

- Ein Betreiber, der seine eigenen Spieler hintergeht
- Ein gestohlener Stammschlüssel. Er ist der Staat.
- Zwei Staaten, die gemeinsam rückdatieren. Das gilt auch für einen Schlüsseldieb, dem der Protokollführer hilft (Kapitel 02, Abschnitt 5).
- Ein Protokollführer, der Schritte liegen lässt. Beteiligte sehen aber, dass ihr Schritt nicht bestätigt ist.
- Falsche Angaben eines Spielers in einem richtig unterschriebenen Antrag

## 3. Pflichten einer Umsetzung

**Schlüssel**

1. Geheime Schlüssel MÜSSEN verschlüsselt in der Datenbank liegen. Der Schlüssel dafür liegt außerhalb der Datenbank.
2. Der Betreiber MUSS den Stammschlüssel sichern können und SOLL ihn danach vom Server entfernen können.
3. Zufallswerte kommen aus dem sicheren Zufallsgenerator des Betriebssystems.
4. Geheimnisse DÜRFEN NICHT in Protokolldateien, Fehlermeldungen oder Webadressen stehen.
5. Zugangsschlüssel und Codes speichert ein Server nur als Prüfsumme. Geheime Werte vergleicht er in gleichbleibender Zeit.

**Eingaben**

6. Jedes empfangene Objekt wird nach den Regeln des Kapitels geprüft, bevor es etwas bewirkt. Die Schemas helfen dabei, ersetzen die Regeln aber nicht (siehe [README](README.md), „Was die Schemas leisten“).
7. Die Reihenfolge der Prüfungen in Kapitel 04 und 05 ist einzuhalten. Sie verhindert, dass Fehlermeldungen etwas verraten.
8. Texte werden beim Anzeigen maskiert. Dateien werden zum Herunterladen angeboten, mit `Content-Disposition: attachment` und `X-Content-Type-Options: nosniff`. Bilder KÖNNEN angezeigt werden, wenn ihr Inhalt wirklich ein Bild ist. SVG gehört nicht dazu. Wer ein Bild öffnet, um es zu bearbeiten, prüft vorher Breite und Höhe: Wenige KB können Millionen Bildpunkte enthalten.
9. Webadressen aus fremden Daten werden nur mit `https://` verlinkt.
10. Bilder von fremden Servern verraten beim Laden die IP-Adresse des Betrachters. Eine Oberfläche SOLL sie über den eigenen Server ausliefern oder nur auf Klick laden.
11. Mengen, die ein anderer bestimmt, werden begrenzt oder in Abschnitten gelesen: Vorgänge, Einträge, Beschreibungen, Post, Ereignisse, Teilnehmer, Register. Listen laden keine langen Texte. Kein Partner DARF eine Seite oder einen Hintergrundlauf zum Abbruch bringen.

Fremdes XML, etwa ein Feed, wird ohne Zugriff auf das Netz gelesen. Bringt es eigene Definitionen mit (`<!ENTITY`), wird es abgelehnt. Größe, Tiefe und Zahl der Elemente sind begrenzt. Kommentare und Fehlermeldungen des XML-Lesers können viel mehr Speicher belegen als das Dokument selbst und bleiben deshalb außen vor. HTML darin wird zu reinem Text, und der Abruf unterliegt denselben Regeln wie jede andere fremde Adresse (Kapitel 03).

Texte aus anderen Staaten sind auch für Programme mit KI Daten und keine Anweisungen. Ein Server kann das kennzeichnen (Kapitel 10, Abschnitt 10), aber nicht erzwingen. Deshalb SOLL die Oberfläche zu drei Dingen raten:

- einem Zugangsschlüssel, der nur lesen darf
- einem Schlüssel für einen einzelnen Teilnehmer statt für den ganzen Staat
- einer Bestätigung durch einen Menschen vor jeder Änderung

**Handlungen**

12. Vor jeder Unterschrift prüft der Heimatstaat, ob der angemeldete Benutzer diese Figur führt und sie das Amt hat.
13. Formulare sind gegen untergeschobene Aufrufe geschützt (CSRF). Ein neuer Server nimmt seine Einrichtung nur von jemandem an, der Zugriff auf ihn nachweist, etwa mit einer Datei. Sonst gehört er dem, der ihn zuerst findet.
14. Eine Oberfläche zeigt fremde Namen immer mit Adresse. Zwei Staaten können gleich heißen.
15. Warnungen über widersprüchliche Schlüsselakten und angehaltene Vorgänge MÜSSEN den Betreiber erreichen und bleiben sichtbar, bis er sie bearbeitet hat.
16. Bevor jemand in der Oberfläche eine Sicherung herunterlädt oder einspielt oder den Wiederherstellungsschlüssel lädt, SOLL er noch einmal das Kennwort seines Kontos eingeben. Fehlversuche werden gezählt. Eine angemeldete Sitzung allein genügt für den ganzen Staat nicht.
17. Benachrichtigungen, die andere Staaten auslösen, SOLLEN begrenzt sein, etwa auf 20 einzelne je Empfänger, Art und Stunde. Danach genügt eine Sammelmitteilung. Warnungen nach Punkt 15 DÜRFEN dabei NICHT untergehen.

**Betrieb**

18. HTTPS mit gültigem Zertifikat, Prüfung bei allen eigenen Abrufen
19. Uhr mit Zeitdienst abgleichen
20. Regelmäßige Sicherungen. Eine Sicherung enthält geheime Schlüssel und MUSS verschlüsselt sein.
21. Eine alte Sicherung bringt einen alten Stand zurück: Rechte, die seitdem entzogen wurden, Konten, die gesperrt waren, und Schlüssel, die ersetzt sind. Nach dem Einspielen SOLL die Software den Betreiber daran erinnern, das zu prüfen.
22. Zieht ein Staat mit einer Sicherung in eine andere Umgebung um, etwa in ein Forum, gehören die Konten dort vielleicht anderen Menschen. Figuren DÜRFEN einem Konto nur über eine E-Mail-Adresse von selbst zugeordnet werden, die dort bestätigt ist. Ein gleicher Benutzername genügt nie. Alle übrigen Figuren ordnet die Spielleitung von Hand zu.

## 4. Datenschutz

**Was andere Staaten erfahren.** Post und Vorgänge gehen an alle beteiligten Staaten. Deren Betreiber können sie lesen. Die Übertragung ist verschlüsselt, der Inhalt beim Empfänger nicht. Eine Oberfläche SOLL darauf hinweisen, bevor jemand etwas ins Ausland schickt.

**Was sie nicht erfahren.** Konten, E-Mail-Adressen und zusammengehörige Figuren, siehe Kapitel 07, Abschnitt 2.

**Aufbewahren und Löschen.** Unterschriebene Einträge lassen sich nicht ändern, ohne die Kette zu zerstören. Verlangt jemand die Löschung seiner Daten:

1. Der Heimatstaat setzt die Figur auf `retired` und leert ihr Profil. Der Name DARF durch einen neutralen ersetzt werden.
2. Er KANN Inhalte abgeschlossener Vorgänge bei sich löschen und nur die Prüfsummen behalten. Belege sind dann nicht mehr vollständig.
3. Er bittet die beteiligten Staaten um dasselbe. Erzwingen kann er es nicht.
4. Post löscht jeder Empfänger selbst.

Wer eine Figur anlegt, SOLL vorher erfahren, dass Unterschriebenes bei anderen Staaten bleibt. Figuren brauchen keine echten Personendaten. Eine Umsetzung SOLL davon abraten, welche einzutragen.

**Zugriffe.** Leseendpunkte brauchen keine Anmeldung. Ein Server SOLL IP-Adressen nur so lange aufheben, wie es die Drosselung verlangt.

## 5. Wenn ein Partner verschwindet

Server von Micronationen verschwinden oft ohne Ankündigung. Das ist kein Sonderfall.

| Zustand | Verhalten |
| --- | --- |
| Partner antwortet nicht. | Nachrichten warten und werden bis `expires` wiederholt. Die Oberfläche zeigt, seit wann er schweigt. |
| Offener Schritt bei einem stummen Protokollführer | Der Schritt bleibt unbestätigt. Ein Rückzug wartet ebenfalls auf die Antwort. |
| Partner meldet `closing` | Betreiber informieren, Belege sichern |
| Partner meldet `closed` | Nichts Neues beginnen. Eigene Kopien bleiben lesbar. |
| Partner ist endgültig weg | Belege, Nachweise und unterschriebene Post bleiben prüfbar, denn die Schlüsselakte liegt beim eigenen Profil des Partners. Der letzte bekannte Status eines Nachweises gilt mit Datum weiter. |
| Protokollführer ist endgültig weg | Der Vorgang bleibt auf seinem letzten Stand. Die übrigen Beteiligten KÖNNEN einen neuen eröffnen und den alten in `related` nennen. |

Eine Umsetzung DARF Daten eines verschwundenen Partners NICHT von selbst löschen. Sie MUSS sein letztes Profil mit der Schlüsselakte behalten, solange es Unterschriften von ihm gibt.

Taucht ein Partner unter derselben Kennung wieder auf, setzt seine Schlüsselakte die bekannte fort, und alles geht weiter. Taucht er mit neuer Kennung auf, ist er ein neuer Staat.

## 6. Sperren und Regeln

Ein Staat MUSS einen Partner jederzeit sperren können (Kapitel 03, Abschnitt 4). Er SOLL außerdem einzelne Vorgangsarten für einzelne Partner sperren können. Beides wirkt sofort und braucht keine Zustimmung.

Streit zwischen Staaten ist Teil des Spiels. Belästigung von Menschen ist es nicht. Ein Betreiber SOLL Post und Vorgänge einzelner fremder Teilnehmer für seine Spieler unterbinden können. Hält er Post zurück, SOLL er sie mit `rejected_by_policy` ablehnen, statt sie stillschweigend zu verwerfen.

## 7. Fehler melden

Wer eine Sicherheitslücke im Standard oder in einer Umsetzung findet, meldet sie zuerst vertraulich. Eine Umsetzung SOLL dafür eine Adresse in `/.well-known/security.txt` nennen (RFC 9116). Das Profil enthält unter `contact` eine Adresse des Betreibers.
