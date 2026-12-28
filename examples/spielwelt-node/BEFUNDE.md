# Befunde zur Spezifikation und zur Referenz

Diese Liste entstand beim Bau der Spielwelt in diesem Ordner. Gelesen wurde nur `spec/`.

**Stand 28. Dezember 2026:** Spezifikation und Referenz aus Commit `6e04f52`. Die Referenz ist „µLink Standalone“ mit SQLite und dem Modul WiSim.

**Ergebnis:** Die Spezifikation reicht aus, um teilzunehmen und zu handeln. U1 bis U36 und L1 bis L30 sind geregelt. Offen ist nichts. An der Referenz ist keine Abweichung offen, alle 60 Abläufe gelingen.

## 1. Abweichungen der Referenz

### Behoben

Nachgeprüft mit `pruefung-gegenstelle.mjs`:

| Nr. | Worum es ging | Nachgeprüft mit |
| --- | --- | --- |
| R1 | Ein dritter Staat hielt einen fremden Vorgang an. | „Der dritte Staat mischt sich ein“ |
| R2 | `actor` fehlte bei Post und Ereignissen von Anwendungen. | „Handelnde“ |
| R3 | Ein leeres Objekt kam im Strom als `[]` an. | „Strom der Anwendungen“ |
| R4 | `POST mail` meldete bei falschem `replyTo` Erfolg. | „Schnittstelle: Falsche Kennungen“ |
| R5 | `body` als Liste wurde angenommen, `time` und `expires` zu spät geprüft. | „Fehlerfälle des Posteingangs“ |
| R6 | Eine Anerkennung erreichte den betroffenen Staat nur mit Abo. | „Anerkennung: Der betroffene Staat“ |
| R7 | Ein leeres `claims` kam bei `GET credentials/<Prüfcode>` als `[]` an. | „Schnittstelle: Ein Nachweis ohne Angaben behält {}“ |
| R8 | Ein gesenktes Verrechnungslimit galt nicht für bekannte Partnerbanken. | „Verrechnungslimit: Ein gesenktes Limit gilt auch für bekannte Partnerbanken“ |
| R9 | Ein zweites Mal eingetragener Eingang führte zu einem internen Fehler. | „Ein Eingang ein zweites Mal eingetragen“ |

### Von außen nicht prüfbar

- Die Adressprüfung nach einer Stunde (03 §3). Dafür müsste die Uhr der Referenz vorgehen.
- Der Schutz vor internen Adressen, `2001::/23` und Hostnamen mit Punkt am Ende (03 §7). Er ist im Testbetrieb ausgeschaltet.
- Die Grenze für nicht verbundene Staaten (04 §8). Sie ist nur empfohlen.
- Dass `scope` in fremden Beschreibungen nicht zählt (05 §13). Das betrifft die Rechte im Inneren.
- Die wachsenden Abstände, in denen ein Empfänger selbst wieder fragt (05 §7). Der Lauf ist dafür zu kurz.

### Beobachtungen, keine Fehler

- Ein Eintrag aus der Zukunft ergibt `invalid_data`. 05 §7 Nr. 1 legt das Kürzel nicht fest, und 04 §7 erlaubt beide.
- `definitions` liefert die Beschreibungen ohne `$schema`.
- Abos verschickt die Referenz erst im Hintergrundlauf und mit einer Nachricht je Muster.
- Ohne Kontobuch entscheidet die Referenz Überweisungen von Hand. Das erlaubt 08 §5.1.
- Als Herausgeber nennt sie unter `denied` nie ein Muster. Umgekehrt beachtet sie unser `denied`.
- Eine Auszahlung über dem Limit übernimmt sie und legt sie unter „Zahlungseingänge zur Freigabe“ vor. Das entspricht 08 §1.3.
- Das Thema `exchange.listing` lehnt sie mit `unsupported` ab, solange das Modul Börse aus ist. Das verlangt 06 §3 Punkt 4.

## 2. Noch unklar

Zurzeit nichts.

## 3. Kapitel 08 in dieser Spielwelt

Sie bietet `trade.order`, `trade.invoice` und `payment.transfer` an. Nur diese drei nennt sie im Profil. Konten und Kredite führt sie nur als Kunde.

Die Fähigkeit `bank.accounts` nennt sie nicht, denn sie hat kein Kontobuch. Das Verrechnungslimit (08 §6) prüft sie deshalb nicht, und 08 §5.1 verlangt es dann auch nicht. Rückbuchungen betreffen sie ebenso wenig. Limit, gemeldete Zahlungen und das Kürzel für fremde Konten sind an der Referenz geprüft.

## 4. Erledigt

Die Spielwelt verhält sich überall wie die neue Fassung, soweit sie den Teil anbietet.

| Nr. | Worum es ging | Geregelt in |
| --- | --- | --- |
| S1 | Wer darf einen Vorgang anhalten? | 05 §7 Punkt 7, §8, §10 |
| S2 | Eine Nachricht überholt `link.accept`. | 03 §4 |
| S3 | Ausfall beim Bestätigen der Adresse | 03 §3, Schritt 4 |
| S4 | Veraltetes Profil mit alter Adresse | 04 §3, zu Punkt 12, Nr. 4 |
| S5 | Ungültige Quittung | 04 §6 |
| S6 | Schlüsselwort `opener` | 05 §2.1, Kapitel 12 |
| L1 | Länge der Adresse | 01 §4.1, Regel 6 |
| L2 | Neuer Schlüssel gleich `retired`, `time` der Akte | 02 §4 |
| L3 | Wartende Einträge nach einem Widerruf | 02 §7, Punkt 3 |
| L4 | Gleiche `revision`, anderer Inhalt | 03 §2, Punkt 6 |
| L5 | `http://` im Testbetrieb | 01 §7: Sache der Umsetzung |
| L6 | Form von `time`, `expires`, `body` | 04 §3, Punkt 7 |
| L7 | Fehlendes `body.profile` | 04 §3, zu Punkt 12 |
| L8 | Datei ohne Inhalt | 05 §2.5 und §5 |
| L9 | Unbekannter Vorgang ohne `open` | 05 §6, Punkt 8 |
| L10 | `open` mit vergebener Kennung | 05 §6, „Fremde erfahren nichts“ |
| L11 | Umfang von `result.entries` | 05 §6, „Veralteter Stand“ |
| L12 | Vorgang fehlt beim Partner | 05 §8 |
| L13 | Rücksicherung erkennen | 05 §8 |
| L15 | Nachweis und Daten des Schritts | 05 §12 |
| L16 | Dieselbe Post mit anderen Empfängern | 06 §1, Punkt 5 |
| L17 | `replaces` mit anderem Thema | 06 §5, Regel 1 |
| L18 | Gleiche Nummer, anderer Nachweis | 07 §5, Punkt 4 |
| L19 | Kürzel bei `credential.status` | 07 §6 |
| L20 | Prüfen auch Beteiligte die Regeln aus Kapitel 08? | 08 §1.3 |
| L21 | `quote` ohne `decimals` | 08 §2.2 |
| L22 | Dieselbe Position zweimal in einer Liste | 08 §3.1: Die Summe zählt. |
| L23 | Menge 0 in `received` | 08 §3.4: erlaubt |
| L24 | Zweite Reklamation ohne `claimed` | 08 §3.6 und `clears` |
| L25 | „Aus den letzten 14 Tagen“ | 08 §3.7: `time` des Eintrags `ship` |
| L26 | Summen und doppelte `number` einer Rechnung | 08 §4: `invalid_data` und `conflict` |
| L27 | `confirmPartial` mit Betrag 0 | 08 §4.2: `invalid_data` |
| L28 | Dieselbe Überweisung in zwei Rechnungen | 08 §4.2: `conflict`. Rest: U28. |
| L29 | Aufbau von `GET mail` und `GET events` | 10 §3 |
| L30 | Kennung in `replyTo` | 10 §3 und §4 |
| T1 bis T6 | Text und Schema sagen Verschiedenes. | `spec/README.md`, „Was die Schemas leisten“ |
| U1, L14 | `withdraw` bei einem anderen Protokollführer | 05 §9 |
| U2 | „Frisch“ ist keine Altersgrenze. | 02 §5 |
| U3 | „Sonst“ ohne Bezug | 05 §12, umgestellt |
| U4 | Nachweis mit unbekanntem Schlüssel | 05 §12, Punkt 6. Rest siehe U17. |
| U5 | Eintrag ohne Absender, der es erneut versucht | 05 §7, „Unterschrift des Verfassers“ |
| U6 | `invalid_request` oder `invalid_data` | 05 §10. Beide halten an. |
| U7 | Schlüssel bekannt, aber zum Zeitpunkt ungültig | 05 §7, Punkt 6, und §10. Siehe U15. |
| U8 | Adresse prüfen vor dem Versand | 03 §3 |
| U9 | Gleiche Nummer bei Nachweisen aus Vorgängen | 05 §12: `conflict` und anhalten. Siehe U14. |
| U10 | Zeitpunkt des Widerrufs | 02 §5 und §7 |
| U11 | Belege mit widerrufenem Schlüssel | 09 §3, Schritt 3, Punkt 3. Siehe U18. |
| U12 | Dieselbe Datei zweimal in einem Schritt | 05 §2.5 |
| U13 | Ein Fremder erkennt, ob es einen Vorgang gibt. | 05 §7, „Falscher Protokollführer“ |
| U14 | Ein Fremder belegt die Nummer eines Nachweises. | 07 §5, Punkt 4, und 05 §12. Folge siehe U20. |
| U15 | Unterschriebene Ablehnung mit `unknown_key` | 04 §7 |
| U16 | Ein Dritter ohne `address` | 05 §3 und §6, Punkt 16 |
| U17 | Falsche Unterschrift erst später erkannt | 05 §12, Punkt 6: Anhalten ist freigestellt. Die Spielwelt hält an. |
| U18 | Widerruf nur in der eigenen Akte bekannt | 09 §3, Schritt 3, Punkt 3 |
| U19 | Anerkennung mit falschem `source` ohne Abo | 06 §3, Punkt 3 |
| U20 | Nachweis nur über seine Nummer abrufen | 10 §3: `conflict`, Auswahl mit `issuer` |
| U21 | Unbrauchbarer oder fehlender `reason` | 07 §6 |
| U22 | Erst falsch, dann richtig unterschrieben | 07 §5, Punkt 4 |
| U23 | Derselbe Schritt steht in zwei Einträgen. | 05 §3 (`step`), §6 „Schon bekannte Schritte“, §7 Punkt 19: `conflict`, anhalten. Der Verfasser zählt nicht mit. |
| U24 | Für wen gilt „selbst gewollt“? | 08 §1.3, Zeile `credit`: nur für den Staat der Bank des Zahlers |
| U25 | Ist die Überweisung in `payoutPayment` gutgeschrieben? | 08 §1.3: Läuft sie noch oder fehlt sie, `unavailable`. Abgelehnt oder zurückgezogen: `invalid_data` |
| U26 | Die Bank verteilt eine Zahlung falsch. | 08 §8.5: Der Kunde rechnet nach, übernimmt den Eintrag und warnt. |
| U27 | `disbursedOn` in der Zukunft | 08 §8.3: höchstens ein Tag nach dem Tag von `time` in UTC, sonst `invalid_data` |
| U28 | Welche Überweisungen sind gezählt? | 08 §4.2: nur die aus selbst geführten Protokollen. Nennt die Bestätigung kein `payment`, zählt das gemeldete. |
| U29 | Fähigkeiten reiner Kunden | 08 §1.2: Sie brauchen `bank.loan` und `bank.account` nicht zu nennen. |
| U30 | Das Konto des Zahlers gehört jemand anderem. | 08 §5.3: `unknown_recipient`, `details.field` ist `payerAccount` |
| U31 | Unbekanntes oder zurückgezogenes Angebot | 08 §1.3: wie ohne `offer` |
| U32 | Die Schuld ist vor der letzten Rate getilgt. | 08 §8.2: Der Plan endet mit dieser Rate. Zeilen mit 0 sind falsch. |
| U33 | Der Aussteller bestätigt einen Eingang über dem Limit. | 08 §6: `limit_exceeded`, die Meldung bleibt offen. |
| U34 | Kürzel für eigene Schritte einer Anwendung | 10 §1: dasselbe, das auch ein Partner bekäme |
| U35 | Hält ein Beteiligter an, wenn ihm die Akte zu groß wird? | 05 §7 Punkt 21 und §10: `too_large`, nicht anhalten, die eigenen Beteiligten warnen |
| U36 | Eine eigene Vorgangsart lässt eine Firma Amtliches ausstellen. | 05 §12, Punkt 7: `invalid_data`, außer bei der Vorgangsart `accreditation` |
| | Muster aus `denied` | 06 §4: gilt auf beiden Seiten nicht als abonniert |
| | `case.list` eines Unbeteiligten | 05 §8 |
| | Hostdokument ohne Staat unter der Adresse | 04 §3, zu Punkt 12, Nr. 3 |
| | `vertrag.json` setzt `visum.json` voraus. | `spec/examples/README.md` |

L29 und L30 betreffen die Schnittstelle für Anwendungen. Die hat diese Spielwelt nicht. Geprüft sind sie an der Referenz.

Eine gültige Quittung als Adressprüfung (03 §3) nutzt die Spielwelt nicht. Der Posteingang kann unter einem anderen Host liegen als die Adresse. Dann beweist die Quittung nichts über die Adresse.
