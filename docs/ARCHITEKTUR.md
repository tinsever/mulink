# Architektur

Diese Seite erklärt, wie die Teile zusammenhängen und wer was liefert.

## Teile

| Ordner | Inhalt |
| --- | --- |
| `spec/` | Der offene Standard. Kapitel, JSON-Schemas (`schemas/`), Beispiele (`examples/`), Vorgangsarten (`types/`) |
| `lib/` | PHP-Bibliothek `MuLink\` (PHP ab 8.1.2). Protokoll, Fachlogik, Speicher und alle Seiten |
| `modules/` | Fachmodule: `bank`, `wisim`, `boerse`, `flughafen`, `gesetzblatt`. Sie nutzen nur die Modulschnittstelle |
| `app/` | Eigenständige PHP-Anwendung (Standalone) |
| `woltlab/` | Paket für WoltLab Suite 6.2 |
| `conformance/` | Unabhängiger Kompatibilitätstest in Node ohne Abhängigkeiten |
| `examples/` | Automatische Brauerei, eigenes Bürgerportal und Bank mit eigenem Kontobuch über die Schnittstelle, eigenes Modul als WoltLab-Paket, zweite Spielwelt in Node |
| `tests/` | Prüfungen über mehrere echte Server |
| `scripts/` | Bau der Pakete und Testumgebungen |
| `dist/` | Gebaute Pakete, nicht in Git |

`spec/types/*.json` ist die maßgebliche Fassung der Vorgangsarten. Kopien liegen in `lib/resources/types/` (Kern) und `modules/*/types/`. `scripts/sync-types.php` gleicht sie ab, `--check` prüft nur.

## Der Knoten

Eine Umgebung (Standalone oder WoltLab) erzeugt je Anfrage genau ein Objekt `MuLink\Node`:

```php
$node = new Node($connection, new Config($address, $secret, $urls, 'MuLink Standalone', $version, $moduleDirs), logger: $logger);
$node->boot();
```

Die Umgebung liefert:

1. `Storage\Connection`: Standalone nutzt `PdoConnection`, WoltLab eine Hülle um `WCF::getDB()`.
2. `Urls`: Adressen der Endpunkte und Seiten.
3. `Ui\Session`: wer angemeldet ist und was er darf.
4. Einen Renderer: Unterklasse von `Ui\Renderer`, dazu Rahmen, Menü und Gestaltung.
5. Den Aufruf `node->run()` im Hintergrund (Cron, Cronjob des Forums oder nach einer Antwort).
6. `notifications()->setTransport()` (E-Mail oder Benachrichtigung des Forums) und `setOperatorAccounts()`.
7. Optional `backup()->setHost()` für eigene Daten wie Konten und `backup()->setServer()` für den Ordner, in dem Sicherungen zum Herunterladen kurz entstehen, samt Befehl der Kommandozeile.
8. `Config::$password`: Ein `Ui\AccountPassword` prüft das Kennwort des angemeldeten Kontos und zählt Fehlversuche. Seiten fragen damit vor Sicherungen und vor dem Wiederherstellungsschlüssel noch einmal nach (`Context::passwordField()` und `requirePassword()`). Ohne diesen Haken entfällt die Nachfrage. Das ist nur richtig, wenn die Umgebung selbst eine erneute Anmeldung verlangt.

Schema: `$node->migrate()` legt Tabellen und Spalten an. WoltLab übersetzt `Schema::core() + $node->modules()->tables()` in seine deklarative Datenbankschnittstelle.

### Endpunkte

`$node->endpoint()->handle($state, $name, Request)` beantwortet alle maschinellen Anfragen: `inbox`, `entities`, `events`, `status`, `services`, `registers`, `definitions`, `token`, `jwks`, `client`, `openid`, `directory`, `api`, `mcp`, `feed`. `$node->endpoint()->wellKnown()` liefert `/.well-known/mulink.json`.

Endpunkte brauchen weder Sitzung noch CSRF-Schutz. Sie müssen auch im Wartungsmodus erreichbar sein, nehmen POST mit JSON-Körper an und setzen den Kopf `Authorization` durch.

`authorize` ist eine normale Seite der Oberfläche (Route `anmeldung/freigabe`).

### Seiten

```php
$result = $node->ui()->handle($state, Request::fromGlobals($route), $session); // Page oder Response
$menu = $node->ui()->menu($page->context);
$html = $renderer->content($page);
```

`Page` enthält Titel, Einleitung, Marke (`badge`), Aktionen (`Button`), Brotkrumen, Hinweis (`flash`), aktiven Menüpunkt (`nav`), Feeds für den Kopf der Seite (`feeds`), HTTP-Status und die Bausteine. Der Renderer stellt Bausteine dar, der Rahmen der Umgebung alles andere. Bildschirme liefern nie HTML.

Icons tragen die Namen von Font Awesome 6 (Free, Solid), etwa `house`, `bell`, `envelope`. WoltLab hat sie an Bord, Standalone bringt eigene Zeichnungen unter denselben Namen mit.

Gemeinsame Dateien für den Browser: `lib/resources/ui/mu.js` (Rückfragen, Kopieren, Tabellenzeilen ergänzen, alles auch ohne JavaScript bedienbar) und `lib/resources/ui/mu.css` (Bausteine). Die CSS-Datei nutzt nur eigene Eigenschaften mit dem Vorsatz `--mu-`:

`--mu-text`, `--mu-muted`, `--mu-background`, `--mu-surface`, `--mu-surface-2`, `--mu-border`, `--mu-accent`, `--mu-accent-text` (Text auf Akzent), `--mu-info`, `--mu-success`, `--mu-warning`, `--mu-danger`, je Ton zusätzlich `--mu-<ton>-background`, dazu `--mu-radius`, `--mu-font-heading`, `--mu-shadow`.

Standalone belegt sie in seiner Gestaltung, WoltLab mit den Variablen des Forenstils.

Wer zur Spielleitung und zu den Betreibern gehört, sagt die Umgebung mit `notifications()->setOperatorAccounts()` und `setGameMasterAccounts()`. Was ein Konto für sich festlegt, steht in `preferences()`. Löscht die Umgebung ein Konto, löscht sie auch dessen Zeilen in `preference`.

### Startseite, eigene Seiten und Menü

`$node->site()` verwaltet, was ein Betreiber selbst zusammenstellt. Die Seiten dazu liefert `Ui\Screens\SiteScreen`, sie gelten in beiden Umgebungen.

- `home`: Abschnitte der Startseite. Kern und Module melden sie mit `ui()->dashboard()` an. Gespeichert ist je Publikum (`guest`, `member`) nur Reihenfolge, Auswahl und Eigenes (Einstellung `home`).
- `pages`: eigene Seiten unter `seiten/{slug}` (Tabelle `site_page`). `footer()` nennt die Verweise für das Ende jeder Seite, der Rahmen der Umgebung zeigt sie.
- `menu`: ordnet das fertige Menü (Einstellung `menu`). Zuerst entscheiden Kern, Module und Rechte, welche Punkte es gibt und wohin sie führen. Danach ändert `arrange()` nur Platz, Namen und Sichtbarkeit. Die Gruppe `admin` bleibt unverändert. Ersetzt ein Punkt einen anderen, nennt er dessen Schlüssel in `place` und übernimmt so Platz und Sichtbarkeit.
- `files`: Bilder, Schriften und CSS eines Staates (Tabelle `site_file`), geprüft beim Hochladen. Was niemand mehr benutzt, löscht der Hintergrundlauf. Wer Dateien verwendet, meldet das mit `usedBy()`.

Eine Umgebung ergänzt mit `site()->addTab()` eigene Seiten im Bereich „Auftritt“. Zeigt sie einen Menüpunkt an anderer Stelle, sagt sie das mit `site()->menu->elsewhere()`.

### Gestaltung von Standalone

Feste Namen von Werten und Bausteinen, Dateiformat und Gestaltungsordner stehen in [GESTALTUNG.md](GESTALTUNG.md).

Das HTML des Rahmens (`Ui\Frame`) ist immer gleich. Eine Vorlage ist ein Ordner in `app/assets/vorlagen`:

- `vorlage.json`: Titel, Beschreibung, Schrift (`font`) und der Aufbau. `head` ist `band` (Farbfläche), `bar` (schmale Zeile) oder `cover` (Mittelachse). `menu` ist `top` oder `side`.
- `vorlage.css`: Werte und wenige eigene Regeln. Sie wird nach `mu.css` und `app.css` geladen.

`app.css` enthält die Grundwerte und beide Aufbauvarianten. Sie hängen an den Attributen `data-app-head` und `data-app-menu` am Seitenkörper, deshalb passt jeder Aufbau zu jeder Vorlage. Eigene Eigenschaften der Anwendung tragen den Vorsatz `--app-`. Alle Farben haben mit `light-dark()` eine helle und eine dunkle Fassung.

`Ui\Design` liest die Einstellung `design` des Staates und nimmt für alles, was fehlt, die Vorlage. `Design::clean()` ist die einzige Prüfung und gilt für Formular, Datenbank und Datei. `Design::DEFAULT` nennt die Voreinstellung. `Ui\Color` rechnet aus der Farbe des Staates alle Flächen, Knöpfe und Schriftfarben aus und hält dabei die Kontraste nach WCAG 2.2 AA ein. `Ui\Emblem` zeigt Wappen und Flaggen in ihren eigenen Proportionen und liefert sie unter `index.php?zeichen=<Kürzel>` aus. Ohne Bild steht der Name als Schriftzug (`Ui\Wordmark`).

**Fremde Bilder** lädt nie der Browser. `Ui\Context::picture()` merkt eine `https://`-Adresse bei `Services\Pictures` vor. Der Hintergrundlauf holt das Bild (PNG, JPEG, WebP oder GIF, bis 1 MB und 4096 Pixel je Seite), und `seiten/fremdbild/{id}` liefert es aus. Bis dahin stehen dort die Anfangsbuchstaben oder ein Zeichen. Die Tabelle `picture` ist ein Zwischenspeicher mit höchstens 3000 Bildern und 100 MB und fehlt in Sicherungen. Wer in einem Modul ein Bild ausgibt, nimmt `Block::image()`, dann gilt das von selbst.

`Ui\DesignStore` speichert Entwürfe je Konto (`design_drafts`), übernimmt sie, gibt eine Gestaltung als Datei aus und spielt sie ein. Einen Entwurf sieht nur, wer ihn angelegt hat und noch Betreiber ist. `Ui\Css` liest eigenes CSS in Bausteinen nach der CSS-Syntax, lehnt `@import` und fremde Adressen ab und ersetzt Dateinamen durch Adressen. `Ui\FontFile` prüft Schriften. `Ui\DesignFiles` liefert alles unter `index.php?auftritt=<Kürzel>` aus, jede Antwort mit eigener strenger Content Security Policy, und liest den Gestaltungsordner `daten/gestaltung/<Kürzel>`. Die Regeln der Seiten selbst ändern sich dadurch nicht. Auf den Seiten unter „Aussehen“ gilt eigenes CSS nie.

Was nur die Umgebung weiß, meldet sie bei `ui()` an: `setBackground()` sagt, ob der Cronjob arbeitet, und `extend('backup', …)` ergänzt die Seite „Sicherung“.

Die eingebaute Hilfe (`hilfe`, `hilfe/{name}`) liest `lib/resources/help/*.md`. Eine Zeile `<!-- route | Beschriftung -->` wird dort zu einem Knopf. Dieselben Dateien sind die Anleitungen im Projekt. Gibt es die Seite im Staat nicht, entfällt das Kapitel. Was sonst an einem Bereich oder Modul hängt, steht zwischen `[[mail:` und `]]` oder unter einer Zeile `<!-- nur mail -->`. Erlaubt sind `a|b`, `a+b` und `!a`.

## Rechte

- Betreiber (`isOperator`): Technik, Verbindungen, Schlüssel, Module, Sicherungen. In der Welt der Micronationen die SimOff-Seite.
- Spielleitung (`isGameMaster`): Institutionen, Ämter, Figuren aller Konten.
- Figuren handeln für sich selbst oder für Teilnehmer, bei denen sie ein Amt oder eine Vollmacht haben. Jede Aktion prüft eine Befugnis (`Authority`).
- Eine Behörde mit `acts_for_state` handelt auch für den Staat: Die Befugnisse ihrer Ämter gelten dann für den Staat als Beteiligten. Einschalten darf das nur die Spielleitung oder wer beim Staat selbst alle Befugnisse hat. `office.manage` und `app.manage` gehen nie über, Vollmachten bei der Behörde ebenso wenig. Weitergeben kann man nur Rechte, die man unmittelbar hat (`Authority::holds()`). Alles wird bei jeder Prüfung neu berechnet, deshalb endet es mit dem Amt, dem Schalter oder der Behörde.
- Spieler (`player`) treten selbst auf. Sie schreiben Post, bekommen aber keine Ämter und keine Vollmachten.
- Welches Konto welche Figur führt, steht nur in `controller` und verlässt den Server nie.

## Vorgänge

Eine Vorgangsart beschreibt Rollen, Zustände, Aktionen und Felder als JSON. Die Maschine in `Cases\Cases` prüft, unterschreibt, überträgt, protokolliert und wiederholt. Module hängen sich ein:

| Aufruf | Zeitpunkt |
| --- | --- |
| `cases()->prepare($type, fn(State, ?CaseFile, array $step): array)` | vor dem Unterschreiben eines eigenen Schritts, liefert die Daten |
| `cases()->guard($type, fn(State, ?CaseFile, array $step))` | beim protokollführenden Staat vor der Aufnahme. Ablehnen mit `ProtocolError` |
| `cases()->effect($type, fn(State, CaseFile $after, array $entry))` | bei jedem Beteiligten genau einmal, in derselben Transaktion wie der Eintrag |
| `cases()->rejected($type, fn(State, CaseFile, array $step, array $error))` | ein eigener Schritt wurde abgelehnt, Vormerkungen lösen |
| `cases()->entrust($type, fn(State, string $action, string $role, string $partyId, array $parties): ?string)` | Diesen Schritt macht nur eine angeschlossene Anwendung, niemand in der Oberfläche und auch nicht die Software. Das Ergebnis ist der Teilnehmer, bei dem sie die Befugnis braucht. Ein drittes Argument sagt allen anderen, wo es stattdessen geht |
| `ui()->present($type, fn(State, array $data): array)` | zeigt eine Vorgangsart so, wie es sie in diesem Staat gibt. Protokoll und `definitions` bleiben beim Standard |
| `ui()->extend('case:<type>', fn(Context, CaseFile): list<Block>)` | ergänzt die Seite des Vorgangs |
| `ui()->extend('new:<type>', fn(Context): list<Block>)` | Hinweise über dem Formular für einen neuen Vorgang |
| `ui()->extend('figure', fn(Context, Entity): list<Block>)` | ergänzt die Seite einer eigenen Figur |

`internal: true` an einer Aktion blendet sie aus der Oberfläche aus. Nur Code ruft sie auf.

Nach `cases()->open()` oder `act()` bei einem fremden protokollführenden Staat steht der Schritt in `pending`, bis die Quittung da ist. Buchungen gehören deshalb immer in `effect`, Vormerkungen (Geld oder Ware reservieren) in `prepare`, ihre Auflösung in `effect` oder `rejected`.

### Sicherungen

Alles läuft in Abschnitten: Zeilen aus der Datenbank, Packen, Verschlüsseln, Schreiben und zurück. Den Speicherbedarf bestimmt der größte einzelne Eintrag, nicht die Datenmenge. Wer eine Tabelle mit sehr langen Zeilen anlegt, erhöht ihn für alle. `scripts/measure-backup.php` misst Zeit und Speicher.

- **Lesen:** `Backup` blättert über den Schlüssel jeder Tabelle, höchstens 512 Zeilen oder 1 MB je Abfrage. Jede Tabelle braucht deshalb einen Schlüssel ohne NULL. `db->snapshot()` zeigt allen Abfragen denselben Augenblick, ohne Schreibende aufzuhalten.
- **Datei:** `MuLink-Sicherung 2`, Zeilenumbruch, 16 Byte Salz, dann `SealedStream`: Kopf mit 24 Byte und Abschnitte zu 64 KiB, verschlüsselt mit `secretstream` aus libsodium. Der Schlüssel kommt aus dem Kennwort (PBKDF2). Fehlende, vertauschte, doppelte und abgeschnittene Abschnitte fallen auf.
- **Inhalt:** mit gzip gepackte Zeilen in JSON. Zuerst der Kopf mit Version, Zeit und geheimen Schlüsseln, dann je Zeile `[Tabelle, Spalten]`, zuletzt die Anzahl.
- **Einspielen:** `BackupFile` prüft die ganze Datei, bevor jemand Daten ersetzen kann. `Backup::restore()` liest und prüft sie ein zweites Mal und schreibt alles in einer Transaktion.
- **Früheres Format:** `MuLink-Sicherung 1` ist am Stück verschlüsselt und bleibt lesbar. `lib/tests/Support/sicherung-1.mu` ist eine echte Datei davon, nur die Versionsangabe im Kopf ist angepasst.

### Schnittstelle für Anwendungen

`Apps\Api` kennt nur Pfade und ihre Beschreibungen. Die Pfade des Kerns stehen nach Themen in `Apps\Routes`. Alles läuft durch `Api::call()`: Suche des Pfads, Schlüssel nur zum Lesen, Prüfung der Form, dann der Pfad selbst. Lesende Aufrufe laufen in `authority()->reading()`, damit sie jede Befugnis nur einmal nachschlagen.

- `Route` beschreibt einen Pfad, `Shape` die Form von Angaben und Antworten als JSON Schema.
- `OpenApi` macht daraus die Beschreibung nach OpenAPI 3.1, `ApiScreen` die Seite zum Nachschlagen.
- `Paging` ist das Blättern für alle Listen.
- `InterfaceTest` verlangt für jeden Pfad eine vollständige Beschreibung und vergleicht echte Antworten damit.

### Zugang für Programme mit KI

`Mcp\Server` ist ein Server für das Model Context Protocol. Er kennt nur das Protokoll. Jede Anfrage steht für sich, ohne Sitzung und ohne offene Verbindung.

- `Tools` enthält die Werkzeuge des Kerns. Sie erreichen Daten nur über `Api::call()` mit den Angaben des Schlüssels. Deshalb kann keines mehr als die Schnittstelle.
- `ModuleTools` macht aus den Pfaden eines Moduls zwei Werkzeuge, `<Modul>_read` und `<Modul>_write`. Ein Modul muss dafür nichts tun.
- `Answer` kennzeichnet fremde Texte und kürzt, was zu lang ist.
- `Resources` liefert Staatsprofil, öffentliche Register und Hilfe.
- `McpTest` prüft Protokoll, Befugnisse und Grenzen.

### Nach einer Rücksicherung

`Backup::restore()` merkt sich den Zeitpunkt in `restored_at`. Danach fragt der Server alle Partner nach Schritten, die der Sicherung fehlen. Solange eine Nachfrage offen ist, lehnt er Schritte in gemeinsamen Vorgängen vorübergehend ab (`unavailable`), höchstens einen Tag lang. Sonst vergäbe er Nummern im Protokoll ein zweites Mal.

### Mengen, die andere bestimmen

Partner entscheiden, wie viele Vorgänge, Beschreibungen, Briefe und Ereignisse sie schicken und wie lang sie sind. Bei 128 MB Arbeitsspeicher darf davon keine Seite und kein Hintergrundlauf abbrechen.

- **Lange Zeilen:** `Storage\Portions::read()` liest erst die Längen und dann die Inhalte in Portionen zu 2 MB. `cases()->each()` und `eachEntry()`, `events()->each()`, `mailbox()->each()`, `registers()->each()`, `credentials()->each()` und `bulletin()->eachDraft()` arbeiten so. Listen laden keine langen Texte. In der Schnittstelle beendet `Apps\Paging::answer()` eine Seite, sobald sie zu umfangreich wird, und nennt `nextOffset`.
- **JSON:** `Codec::value()` und `object()` lehnen mehr als 50.000 Listen und Objekte ab. `Codec::weight()` schätzt den Speicherbedarf vor dem Lesen, `Codec::text()` liest einen Text aus fremden Daten, ohne den Typ vorauszusetzen.
- **Dateien:** Belege schreibt `cases()->evidenceFile()` Eintrag für Eintrag. `Support\JsonFile` liest sie ebenso. `Http\Response::file()` gibt eine offene Datei aus.
- **Zählen:** `limiter()->allow()` begrenzt Anfragen. `Limiter::origin()` macht aus einer IP-Adresse den Absender, bei IPv6 das ganze Netz `/64`. `allowFrom()` zählt zusätzlich größere Netze mit, damit viele IPv6-Netze eines Anschlusses nichts nützen.
- **Mengen je Konto:** `quotas()->spend()` verbucht, was ein Konto anlegt oder verschickt. Welches Konto das ist, sagt `payer()`. Arten, Vorgaben und Texte stehen in `Quotas`, Module ergänzen eigene mit `define()`. Neue Stellen, an denen Spieler etwas dauerhaft speichern, brauchen einen Aufruf davon.
- **Abrufe auf Wunsch von Besuchern:** `Http\Outbound` begrenzt Dauer, Anzahl und gleichzeitige Abrufe je Seite, Konto und Zielserver. Der Hintergrundlauf hat ein eigenes Zeitbudget.
- **Zeit:** `Node::run()` stellt reihum zu. `Messenger` merkt sich in der Einstellung `slow_peers`, wer zuletzt viel Zeit gekostet hat, und beginnt beim nächsten Lauf mit den anderen. Alles, was je Partner Abrufe braucht, läuft als eigene Aufgabe (`jobs()`).

Die Grenzen stehen in Kapitel 04, Abschnitt 8, der Spezifikation. `lib/tests/Attacks` prüft sie in eigenen Prozessen, denen 40 MB genügen müssen.

### Sperren

`db->lock('name')` holt sofort eine ausschließliche Sperre. Kommt es trotzdem zu einer Verklemmung, wiederholt `transaction()` den Ablauf bis zu achtmal mit zufälliger Pause. Eine Umgebung mit eigener Verbindung nutzt dafür `SqlConnection::again($attempt)`.

## Module

Ein Modul ist ein Ordner mit `module.json`:

```json
{
  "id": "wisim", "title": "Wirtschaft", "version": "0.10.0", "requires": "0.10.0", "description": "…",
  "class": "WiSim", "namespace": "MuLink\\WiSim", "source": "src",
  "scopes": { "wisim.produce": "Produktion steuern" }, "topics": { "trade.offer": "Angebote und Preislisten" },
  "capabilities": ["wisim"], "needs": ["bank"], "defaults": { "depth": "manual" }
}
```

Die Klasse erweitert `Modules\Module`: `boot()` meldet Hooks, Routen und Menüpunkte an, `tables()` beschreibt Tabellen, `activate(State)` und `tick(State)` laufen beim Einschalten und im Hintergrund. `types/*.json` lädt der Kern selbst. `offices` in `module.json` oder die Methode `offices()` liefern Vorlagen für Ämter, siehe [ENTWICKLER.md](ENTWICKLER.md). Seiten: `$this->node->ui()->route('wirtschaft/…', $handler, ['module' => $this->id(), 'nav' => '…'])`, Menü mit `nav()` (mit `under` als Unterpunkt), Übersicht mit `dashboard()`, erste Schritte neuer Figuren mit `step()`, Punkte für den Lagebericht mit `$this->node->alerts()->source()`, das neue Amt aus „Verwaltung aufbauen“ mit `$this->node->listen('administration.office', …)`, Anlässe für Landesnachrichten mit `$this->node->bulletin()->occasion()`, API-Pfade mit `$this->node->api()->route()`, jeder mit seiner Beschreibung (`Apps\Route`).

Einstellungen stehen als `settings` in `module.json`, im selben Format wie Felder einer Vorgangsart. Die Verwaltung zeigt daraus ein Formular, `defaults` liefert die Vorgaben. Setzt ein Modul andere voraus (`needs`), schaltet `modules()->enable()` sie mit ein. Braucht ein Modul eine eigene Seite dafür, nennt `settingsRoute` ihren Pfad. Einträge in Registern findet ein Modul über `registers()->bySource($registerId, $quelle)` wieder und kann sie so gefahrlos mehrfach schreiben.

### Umfang und Bausteine

`$node->extent()` kennt den Umfang eines Staates: `einfach`, `wirtschaft` oder `staat`. Staaten ohne Eintrag haben alles.

- `extent` in `module.json` nennt, ab welchem Umfang ein Modul mitspielt. Ohne Angabe gehört es zum ganzen Staat. Ein kleinerer Umfang schaltet das Modul aus und merkt es sich. Der größere schaltet es wieder ein.
- `nav(…, ['in' => Extent::EVERY])` zeigt einen Menüpunkt auch im kleinen Umfang. Dort hat das Menü keine Gruppen. `small` gibt dem Punkt dort einen anderen Namen, `smallUnder` einen anderen Platz.
- Ein Baustein (`Modules\Kit`) ist das, was jemand in der Einrichtung ankreuzt. `$node->extent()->offer('bank', new BankKit(…), 10)` meldet ihn an. Er nennt seine Felder mit Vorschlägen und richtet mit `start()` alles ein, ohne dass jemand Behörden oder Ämter sieht.
- `$node->members()` legt im kleinen Umfang für jedes Mitglied beim ersten Besuch eine Figur an, die wie das Konto heißt. Betreiber dürfen für die Teilnehmer handeln, die ein Baustein mit `lead()` angelegt hat.
- `Authority::share()` erlaubt allen Figuren einzelne Handlungen für einen Teilnehmer, etwa Flüge beim Flughafen anzumelden.

Technisch ist auch ein kleiner Staat vollständig: Partner merken keinen Unterschied, das Protokoll ist dasselbe.

### Module, die aufeinander aufbauen

`needs` gilt in beide Richtungen: `enable()` schaltet die Grundlage mit ein, und ausschalten lässt sie sich erst, wenn niemand sie mehr braucht. Der Kern startet Module in dieser Reihenfolge, egal aus welchem Ordner sie kommen. In `boot()` ist die Grundlage deshalb schon da.

Die Grundlage kennt die Module darüber nicht. Sie bietet Haken an, und wer aufbaut, meldet sich dort an. Jeder Haken prüft selbst, ob sein Modul im Staat eingeschaltet ist. Dafür gibt es im Kern:

- **Ämter:** Nennt ein Modul in `offices` den Schlüssel einer Vorlage aus seiner Grundlage, ergänzt es diese Vorlage. Es genügt, was dazukommt.
- **Schnittstelle:** `Route::$fieldModules` ordnet Angaben eines Pfads einem Modul zu. Fehlt es, fehlen sie in Beschreibung und Werkzeugen.
- **Texte:** `[[bank:…]]` und `[[wisim:…]]` gelten wie die Kürzel der Bereiche.

### Bank und Wirtschaft

`modules/bank` enthält Kontobuch, Banken, Währungen und Kurse, Zahlungen und Verrechnung. `modules/wisim` baut darauf auf, `modules/boerse` auf beidem. Kein Code in `modules/bank` nennt Handel, Rechnungen oder Kredite, `BankAloneTest` prüft das.

`Keeper` weiß, wer das Kontobuch führt (Einstellung `ledger`): `builtin`, `app` oder `manual`. Vor jeder Buchung und jeder Entscheidung steht `keepsBooks()`. Bei `app` übergibt `cases()->entrust()` alle Schritte der Bank an die Anwendung, dazu `payment.transfer/open` für ihre Kunden. Für den Kunden genügt dabei die Befugnis bei der Bank. Der Name in `actor` nennt sie.

Haken der Bank für Module darüber:

| Aufruf | Wozu |
| --- | --- |
| `kinds()->add(new Kind(…))` | Weitere Arten von Konten, etwa das Depot |
| `payments()->serve($feld, $purpose, $modul, $text)` | Ein Feld der Überweisung bedienen, etwa `invoice`. `Purpose` prüft vorher und handelt nach der Buchung |
| `ledger()->prefer($callable)` | Welches Konto ein Teilnehmer für Eingänge gewählt hat |
| `banks()->rule($name, $titel, $vorgabe, $modul)` | Weitere Schalter in den Regeln einer Bank |
| `screen($callable)` | Geschäfte ablehnen, etwa wegen Sanktionen |
| `offer($callable)` | Weitere Knöpfe auf der Seite einer Bank |
| `nameAssets($callable)` | Namen für Werte im Kontobuch, die keine Währung sind |
| `currencies()->leaveDaysTo($callable)` | Das andere Modul schließt den Tag ab und schreibt dabei die Kurse fort |
| `ui()->extend('bank:incoming', …)`, `'bank:business'` | Ergänzungen auf den Seiten der Bank |

## Bereiche

Der Kern ist in Bereiche geteilt, etwa Bürgerangelegenheiten, Post oder Diplomatie. `Modules\Areas` (`$node->areas()`) kennt zu jedem die Vorgangsarten, Befugnisse, Themen, Fähigkeiten und Endpunkte. Je Staat gilt eine von drei Einstellungen:

| Einstellung | Wirkung |
| --- | --- |
| `builtin` | Alles ist da. Das ist die Voreinstellung. |
| `off` | Der Bereich fehlt in Menü, Seiten, Vorlagen, Hilfe und Profil. Partner bekommen `unsupported`. Laufende Vorgänge gehen weiter, Daten bleiben. |
| `portal` | Ein eigenes Portal des Staates führt den Bereich. Der Menüpunkt führt dorthin, die eingebauten Formulare fehlen. Profil und Vorgangsarten bleiben, Partner merken nichts. |

- **Seiten:** `route()` und `nav()` nehmen `area` an, so wie `module`. `abroad` lässt eine Seite auch neben einem Portal stehen, etwa weil sie Angaben anderer Staaten zeigt. `when` entscheidet anhand der Platzhalter.
- **Verweise:** `Ui\Pruner` nimmt aus jeder Seite Verweise, Knöpfe und Formulare zu Seiten heraus, die es im Staat gerade nicht gibt. Deshalb muss nicht jede Seite alle anderen kennen.
- **Eigene Vorgänge:** `mayOpen()` sagt, was Figuren hier beginnen dürfen. `handler()` nennt das Portal, das einen Vorgang bearbeitet. Dafür braucht es eine angeschlossene Anwendung mit passender Befugnis, die ein Betreiber als Portal gekennzeichnet hat (`app.portal`), und der Vorgang muss nach dem Umstellen begonnen haben. Sonst entscheiden weiter Menschen in der Oberfläche.
- **Abonnements:** Ist ein Thema aus, bestellt der Kern es bei Partnern ab und merkt es sich. Nach dem Einschalten bestellt er es neu und holt Verpasstes nach.
- **Schnittstelle:** `paths` in `Areas` ordnet Pfade einem Bereich zu. Ist er aus, antwortet der Aufruf mit `unsupported`, und der Pfad fehlt in der Beschreibung. Werkzeuge für Programme mit KI nennen ihren Bereich in `area`.
- **Fest eingebaut:** Verbindungen, Figuren, Behörden, Vorgänge und Nachweise. `Areas::FIXED` nennt die Gründe.

Texte mit Teilen, die von Bereichen abhängen, setzt `areas()->text()` oder `sentence()` zusammen.

### Eigene Portale

`Apps\Portals` (`$node->portals()`) verbindet ein vorhandenes Portal mit diesem Staat, `Apps\Routes\PortalRoutes` nimmt seine Aufrufe an. Die Regeln stehen in `spec/10-anwendungen.md`, Abschnitt 11, die Anleitung in [ANSCHLIESSEN.md](ANSCHLIESSEN.md).

- **Nummern gehören der Behörde,** nicht der Anwendung. `portal_person` und `portal_credential` haben deshalb `owner_id` und `ref`, die Prüfsumme der Nummer. Über die Nummer selbst ginge es nicht: MySQL unterscheidet große und kleine Buchstaben nicht.
- **Kennzeichnung:** Nur Anwendungen mit `app.portal` führen Bereiche, gelten als eigenes Portal und fragen Figuren. NULL steht bei Anwendungen aus älteren Fassungen. `adopt()` ordnet sie beim ersten Lesen zu, auch nach dem Einspielen einer alten Sicherung.
- **Personen:** `ask()`, `prove()` und `assign()` sind die drei Wege zu einer Verknüpfung. Ändert sich eine Figur, meldet `Entities` das intern als `entity.changed`, und das Portal bekommt `person.changed`.
- **Nachweise:** `credential()` vergleicht den gewünschten Stand mit dem vorhandenen und tut nur, was fehlt.
- **Oberfläche:** `Ui\Screens\PortalScreen` zeigt der Figur Anfragen und der Spielleitung die Liste. `AreaScreen` zeigt, ob das Portal antwortet. Fehlt es länger, steht es im Lagebericht.

## Regeln für den Code

- `declare(strict_types=1)`, PHP 8.1 als Untergrenze (keine `readonly`-Klassen, keine typisierten Klassenkonstanten, kein `json_validate`, keine `true`-Typen). WoltLab 6.2 läuft auf PHP 8.1.2 bis 8.4.
- SQL muss auf SQLite, MySQL 8 und MariaDB 10.5 laufen. Tabellen als `{name}`. Keine datenbankeigenen Funktionen.
- Geld und Mengen als Zeichenketten mit `brick/math`, nie als Fließkommazahl.
- Schreibende Abläufe laufen in `db->transaction()` und sperren mit `db->lock('name')`. Sperren werden immer in sortierter Reihenfolge geholt.
- Texte der Oberfläche: klares, kurzes Deutsch, Anrede „du“, klein geschrieben. Schreiben, die im Spiel eine Behörde oder Bank an eine Figur richtet, dürfen siezen. `lib/tests/FormOfAddressTest.php` prüft das. Keine Gedankenstriche als Satzzeichen, keine Werbesprache. Fehlermeldungen sagen, was zu tun ist.
- Kommentare nur dort, wo der Grund nicht aus dem Code hervorgeht. Auf Deutsch.
- Fehler für Menschen: `Support\UserError($text, $feld)`. Fehler im Protokoll: `Support\ProtocolError($code, $text, $details)`.
- Tests mit PHPUnit. `lib/tests/Support/World.php` baut mehrere Server mit eigenen Datenbanken, `Browser.php` bedient Seiten ohne Webserver.

## Regeln für die Zusammenarbeit

- Alles bleibt lokal. Keine Veröffentlichung, keine Pushes, keine Nachrichten nach außen. Pakete aus Composer und npm herunterladen ist erlaubt.
- Keine Hinweise auf KI, Assistenten oder Werkzeuge in Code, Texten, Branches oder Commits.
- Nur eigene Prozesse und Container beenden, nie nach Namen oder Muster. Eigene Container heißen `mulink-…`. Vor schwerer Arbeit `uptime` prüfen, höchstens zwei schwere Aufgaben zugleich.
- Testdaten sind erfunden. Keine Daten oder Zugänge aus anderen Projekten.
- Jeder arbeitet im eigenen Ordner. Änderungen an `lib/` nur, wenn dort ein Fehler liegt: klein halten und im Abschlussbericht nennen.
