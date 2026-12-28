# µLink 1.0

µLink verbindet Micronationen, die auf eigenen Servern laufen. Ein Bürger aus Navaria beantragt ein Visum in Sorben. Zwei Staaten unterzeichnen einen Vertrag. Ein Amt schreibt einer Botschaft. Jeder Staat behält seine Daten, seine Software und seine Regeln.

Diese Spezifikation beschreibt, was über die Leitung geht und wie beide Seiten es prüfen. Sie genügt, um eine eigene Umsetzung in jeder Programmiersprache zu bauen.

## Grundgedanken

1. **Keine Zentrale.** Zwei Staaten brauchen nur sich selbst. Es gibt keine Registrierung und keinen Dienst, der laufen muss.
2. **Alles Wichtige ist unterschrieben.** Jeder Staat hat eigene Schlüssel. Eine Unterschrift lässt sich noch prüfen, wenn der Server des Unterzeichners längst abgeschaltet ist.
3. **Ausfälle sind normal.** Nachrichten werden wiederholt, bis eine unterschriebene Quittung vorliegt. Doppelte Zustellung richtet keinen Schaden an.
4. **Vorgänge sind Daten.** Ein Visum oder ein Vertrag ist eine Beschreibung aus Rollen, Zuständen und Aktionen. Alle Beteiligten rechnen sie gleich aus.
5. **Konten bleiben zu Hause.** Kein Staat erfährt, welcher Mensch hinter einer Figur steht oder welche Figuren zusammengehören.

## Lesereihenfolge

| Kapitel | Inhalt |
| --- | --- |
| [01 Grundlagen](01-grundlagen.md) | Begriffe, Kennungen, Adressen, Zeiten, JSON, Versionen |
| [02 Schlüssel](02-schluessel.md) | Unterschriften, Schlüsselakte, Schlüsselwechsel, Wiederherstellung |
| [03 Verbindung](03-verbindung.md) | Hostdokument, Profil, Auffinden, Verbinden, Umzug, HTTP |
| [04 Nachrichten](04-nachrichten.md) | Umschlag, Posteingang, Quittung, Fehler, Wiederholung, alle Nachrichtentypen |
| [05 Vorgänge](05-vorgaenge.md) | Beschreibungssprache, Protokoll, Auswertung, Abgleich |
| [06 Post und Ereignisse](06-post-ereignisse.md) | Briefe, amtliche Post, Nachrichten, Abos, Anerkennung, Kurslisten |
| [07 Identität und Nachweise](07-identitaet-nachweise.md) | Teilnehmer, Ämter, Ausweise, Widerruf, Anmeldung bei fremden Diensten |
| [08 Wirtschaft](08-wirtschaft.md) | Konten, Zahlungen, Handel |
| [09 Belege](09-belege.md) | Beweisdatei und Prüfung ohne Server |
| [10 Anwendungen](10-anwendungen.md) | Schnittstelle für eigene Programme, freiwillig |
| [11 Sicherheit](11-sicherheit.md) | Bedrohungen, Pflichten, Datenschutz |
| [12 Vorgangsarten](12-vorgangsarten.md) | Alle Vorgangsarten des Standards |

Dazu gehören drei Ordner:

- [`schemas/`](schemas): JSON Schema (Fassung 2020-12) für jedes Objekt.
- [`examples/`](examples): vollständige Beispiele mit echten Unterschriften, siehe [examples/README.md](examples/README.md).
- [`types/`](types): die maßgeblichen Beschreibungen der Vorgangsarten.

## Verbindliche Wörter

**MUSS**, **DARF NICHT**, **SOLL**, **SOLL NICHT** und **KANN** sind groß geschrieben, wenn sie eine Regel ausdrücken. Sie bedeuten dasselbe wie MUST, MUST NOT, SHOULD, SHOULD NOT und MAY in RFC 2119 und RFC 8174. Wer von einem SOLL abweicht, braucht einen Grund und kennt die Folgen.

Sätze ohne ein solches Wort, die ein Verhalten im Präsens beschreiben, sind ebenso Pflicht: „Der Empfänger ignoriert sie“ bedeutet, dass er sie ignorieren MUSS. Ausgenommen sind Beispiele, Begründungen und Abschnitte, die ausdrücklich freiwillig sind.

Bei Widersprüchen gilt der Text der Kapitel vor den Schemas und die Schemas vor den Beispielen. Für Vorgangsarten gilt die Datei in `types/`.

**Was die Schemas leisten.** Sie beschreiben, was ein Sender schreibt. Ein Empfänger prüft nach dem Text der Kapitel. Lässt der Text etwas zu, das ein Schema nicht vorsieht, nimmt er es an. Verlangt der Text eine Prüfung, die kein Schema ausdrücken kann, führt er sie zusätzlich durch.

## Pflichtkern

Jede Umsetzung MUSS die Kapitel 01 bis 04 erfüllen. Sie MUSS können:

1. ein Hostdokument mit unterschriebenem Profil und Schlüsselakte ausliefern,
2. fremde Staaten auffinden und ihre Profile, Schlüsselakten und Unterschriften prüfen,
3. Nachrichten im Posteingang annehmen, genau einmal verarbeiten und mit unterschriebenen Quittungen beantworten,
4. eigene Nachrichten unterschreiben, zustellen, wiederholen und Quittungen prüfen,
5. die Nachrichten `link.request`, `link.accept`, `link.decline`, `link.end` und `state.updated` verarbeiten.

Ein Staat, der nur das kann, ist ein vollwertiges Mitglied des Netzes. Seine Liste der Fähigkeiten ist leer.

## Erweiterungsstufen

Alles Weitere ist freiwillig. Ein Staat nennt im Profil unter `capabilities`, was er kann.

| Fähigkeit | Bedeutung | Kapitel |
| --- | --- | --- |
| `mail` | Post empfangen und verschicken | 06 |
| `events` | Ereignisse empfangen, abonnieren und veröffentlichen | 06 |
| `credentials` | Nachweise empfangen, Status mitteilen | 07 |
| `login` | Eigene Figuren melden sich bei fremden Diensten an | 07 |
| Name einer Vorgangsart, etwa `visa.application` | Diese Vorgangsart bearbeiten | 05, 12 |
| `cases.generic` | Fremde Vorgangsarten mit mitgeschickter Beschreibung bearbeiten | 05 |
| `wisim` | Fachmodul Wirtschaft ist eingeschaltet, nur ein Hinweis | 08 |
| `bank.accounts` | Der Staat führt ein Kontobuch. Bloß gemeldete Zahlungen ersetzen dort keine Überweisung | 08, Abschnitt 4.1 |
| `exchange` | Fachmodul Börse ist eingeschaltet, nur ein Hinweis | 06, Abschnitt 7 |

Wer eine Fähigkeit nennt, MUSS alle Regeln des genannten Kapitels dazu erfüllen. Eine Vorgangsart setzt Teilnehmerprofile (Kapitel 07, Abschnitt 1) voraus. Eine Vorgangsart, die Nachweise ausstellt, setzt `credentials` voraus.

**Fähigkeiten zurücknehmen.** Ein Staat DARF jede Fähigkeit wieder aus seinem Profil nehmen. Neues dazu lehnt er dann mit `unsupported` ab. Laufende Vorgänge MUSS er weiter annehmen und zu Ende führen, auch wenn er die Vorgangsart nicht mehr nennt. Sein Statusendpunkt für ausgestellte Nachweise antwortet weiter. Wer einen Partner anschreibt, SOLL vorher in dessen neuestem Profil nachsehen.

Kapitel 10 beschreibt eine Schnittstelle innerhalb eines Staates. Andere Staaten merken davon nichts. Sie ist für jede Umsetzung freiwillig.

## Vorschlag für den Einstieg

1. Kennungen und Adressen umsetzen und mit [`examples/werte.json`](examples/werte.json) prüfen.
2. Ein JWS unterschreiben und mit [`examples/jws.json`](examples/jws.json) vergleichen. Ed25519 liefert bei gleichen Bytes immer dieselbe Unterschrift.
3. Schlüsselakten prüfen, auch die fehlerhaften aus [`examples/schluesselwechsel.json`](examples/schluesselwechsel.json).
4. Das eigene Hostdokument ausliefern.
5. Den Posteingang bauen und alle Fälle aus [`examples/fehler.json`](examples/fehler.json) nachstellen.
6. Den Versand mit Wiederholung bauen und sich mit einem zweiten Staat verbinden, wie in [`examples/verbindung.json`](examples/verbindung.json).
7. Post und Ereignisse ergänzen. Sie sind einfacher als Vorgänge.
8. Die Auswertung von Vorgängen bauen und [`examples/beleg-visum.json`](examples/beleg-visum.json) nachrechnen.

## Lizenz

Diese Spezifikation, die Schemas, die Beispiele und die Beschreibungen der Vorgangsarten sind gemeinfrei nach [CC0 1.0](https://creativecommons.org/publicdomain/zero/1.0/deed.de). Jeder darf sie ohne Nachfrage verwenden, verändern und weitergeben.
