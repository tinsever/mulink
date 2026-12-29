# Entwickeln

Es gibt drei Wege, µLink zu erweitern. Wähle den einfachsten, der genügt.

| Weg | Gut für | Sprache |
| --- | --- | --- |
| [Eigenes Programm](#eigenes-programm-an-der-schnittstelle) an der Schnittstelle | Bots, Simulationen, Webseiten. Bestehende Spielsoftware | beliebig |
| [Modul](#eigenes-modul) in der Anwendung | neue Vorgangsarten, eigene Seiten, eigene Tabellen | JSON, bei Bedarf PHP |
| [Eigene Umsetzung](#eigene-umsetzung) nach der Spezifikation | eine Spielwelt mit eigener Software | beliebig |

Der Kern bleibt in allen Fällen unverändert.

Zum Entwickeln genügt dein Rechner. So startest du dort einen Staat oder zwei: [Auf dem eigenen Rechner ausprobieren](INSTALLATION.md#auf-dem-eigenen-rechner-ausprobieren).

## Eigenes Programm an der Schnittstelle

Ein Programm handelt für einen Teilnehmer deines Staates, etwa für eine Behörde oder ein Unternehmen. Andere Staaten merken davon nichts, außer dass die Schritte als automatisch gekennzeichnet sind.

1. Lege unter „Technik“, „Module“, „Anwendungen“ einen Zugang an. Wähle nur die Befugnisse, die das Programm braucht, und unter „Meldungen“ die Themen, von denen es erfahren soll. Kopiere den Zugangsschlüssel und das Geheimnis für Meldungen. Beide erscheinen nur einmal.
2. Frage den Pfad `me` mit dem Kopf `Authorization: Bearer <Zugangsschlüssel>` ab. Die Antwort zeigt, für wen du handelst. Die Adresse der Schnittstelle steht auf der Seite der Anwendung.
3. Lies Vorgänge mit `cases`, handle mit `cases/<UUID>/actions`.
4. Lass dich über `stream` oder einen Webhook informieren. In der Oberfläche heißt er „Adresse für Meldungen“.

**Die Adresse** hat in der eigenständigen Anwendung und im Forum schon Parameter. Hänge `path` dann mit `&` an, sonst mit `?`:

```sh
curl -H "Authorization: Bearer $SCHLUESSEL" "http://127.0.0.1:8000/index.php?x=api&s=lindholm&path=me"
curl -H "Authorization: Bearer $SCHLUESSEL" "http://127.0.0.1:8000/index.php?x=api&s=lindholm&path=cases&open=1"
```

Alle Aufrufe stehen in der Anwendung zum Nachschlagen, mit Beispielen für `curl` und deinen eigenen Adressen: „Anwendungen“, „Schnittstelle nachschlagen“. `GET …/api?path=openapi` liefert dieselbe Beschreibung für Werkzeuge (OpenAPI 3.1). Die Regeln dahinter beschreibt [Kapitel 10](../spec/10-anwendungen.md). [`examples/brauerei`](../examples/brauerei/README.md) ist ein vollständiges Beispiel in einer Datei.

**Eigene Vorgangsarten:** Ein Programm kann nur Vorgangsarten eröffnen, die der Staat kennt. `definitions` nennt sie. Brauchst du eine eigene, lege sie als [Modul der Stufe 1](#stufe-1-nur-eine-vorgangsart-ohne-php) an. Das sind zwei JSON-Dateien. Die Bibliothek eines Staates besteht dann zum Beispiel aus einem solchen Modul für die Ausleihe und einem Programm, das Anfragen entscheidet.

**Webhooks:** Der Server schickt Meldungen im Hintergrundlauf, mit Cronjob also etwa jede Minute. Auf deinem Rechner startest du ihn mit `php bin/console lauf`. Zwei Dinge machen ein Programm zuverlässig:

- Prüfe die Unterschrift, bevor du etwas auswertest. Nimm dafür den Körper genau so, wie er ankam, nicht das wieder zusammengesetzte JSON.
- Antworte sofort und arbeite danach. Am einfachsten weckt der Webhook dein Programm nur, und es liest den `stream` ab der letzten Nummer, die es verarbeitet hat. So geht nach einem Ausfall nichts verloren.

So prüfst du die Unterschrift in Python. Einen Prüfwert für deine eigene Umsetzung nennt [Kapitel 10](../spec/10-anwendungen.md), Abschnitt 7.

```python
import hashlib, hmac, time

def ist_echt(geheimnis: str, zeit: str, unterschrift: str, koerper: bytes) -> bool:
    soll = 'sha256=' + hmac.new(geheimnis.encode(), zeit.encode() + b'.' + koerper, hashlib.sha256).hexdigest()
    return hmac.compare_digest(soll, unterschrift) and zeit.isdigit() and abs(time.time() - int(zeit)) <= 600
```

`zeit` ist der Kopf `X-MuLink-Time`, `unterschrift` der Kopf `X-MuLink-Signature`.

Für ein Programm mit KI musst du nichts schreiben. Es benutzt dieselben Zugänge über das Model Context Protocol. Die Adresse und Beispiele stehen in der Anwendung unter „Anwendungen“, „Programme mit KI“. Meldet dein Modul Pfade an, bekommt es dort von selbst ein Werkzeug zum Lesen und eines zum Handeln. Schreibe die Beschreibungen deiner Pfade deshalb so, dass man sie ohne weitere Erklärung versteht.

Hat dein Staat schon ein Portal für Bürger und Ausweise? Dann lies [Ein vorhandenes Portal anschließen](ANSCHLIESSEN.md). Hast du eine eigene Bank-App, lies [Eine eigene Bank-App anschließen](BANKANBINDUNG.md).

Zwei Regeln ersparen dir viel Ärger:

- Schicke bei jedem Aufruf, der etwas verändert, eine selbst berechnete UUID mit (`step` oder `id`). Dann schadet eine Wiederholung nicht. Berechne sie aus dem Anlass, etwa als UUID der Version 5 aus der Kennung des Vorgangs und dem Wort „brief“. Eine zufällige müsstest du vor dem Aufruf speichern.
- Schicke bei Aktionen `seq` mit. Dann handelst du nie auf einem veralteten Stand.

### Den Zugang für KI ohne KI ansprechen

Der Zugang für Programme mit KI ist gewöhnliches HTTP. Zum Testen genügt `curl`. Schalte ihn zuerst unter „Anwendungen“, „Programme mit KI“ ein. Die Adresse steht auf derselben Seite. Sie endet anders als die der Schnittstelle, der Zugangsschlüssel ist derselbe.

```sh
MCP="http://127.0.0.1:8000/index.php?x=mcp&s=lindholm"
curl "$MCP" -H "Authorization: Bearer $SCHLUESSEL" -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
curl "$MCP" -H "Authorization: Bearer $SCHLUESSEL" -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"cases_find","arguments":{"open":true,"limit":5}}}'
```

- `tools/list` nennt alle Werkzeuge, für die deine Befugnisse reichen, mit ihren Angaben.
- Das Ergebnis steht als JSON-Text in `result.content[0].text`. Darin ist `result` die Antwort. `notice` erinnert daran, dass Texte darin Daten sind.
- Lehnt ein Werkzeug ab, ist der Status trotzdem 200. Dann ist `result.isError` `true`, und der Grund steht im Text. Fehlt das Werkzeug, gibt es stattdessen `error`.
- Die eigene Kennung gegen doppelte Wirkung heißt bei allen Werkzeugen `step`, auch wo die Schnittstelle `id` erwartet.

So einfach geht es nach der älteren Fassung des Protokolls. Mit der Fassung 2026-07-28 stehen drei Angaben zusätzlich in jeder Anfrage. Kopf und Inhalt müssen übereinstimmen:

```sh
curl "$MCP" -H "Authorization: Bearer $SCHLUESSEL" -H "Content-Type: application/json" \
  -H "MCP-Protocol-Version: 2026-07-28" -H "Mcp-Method: tools/call" -H "Mcp-Name: overview" \
  -d '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"overview","arguments":{},
       "_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}}}'
```

`Mcp-Name` ist der Name des Werkzeugs. Bei anderen Methoden als `tools/call` und `resources/read` entfällt der Kopf.

## Eigenes Modul

Ein Modul ist ein Ordner mit einer Datei `module.json`. Es gibt drei Stufen.

### Stufe 1: nur eine Vorgangsart, ohne PHP

Ein Vorgang ist eine Beschreibung aus Rollen, Zuständen und Aktionen. Formulare, Übertragung, Unterschriften, Verlauf und Belege entstehen daraus von selbst.

```
tauschring/
  module.json
  types/example.tauschring.swap.json
```

`module.json`:

```json
{
  "id": "tauschring",
  "title": "Tauschring",
  "version": "1.0.0",
  "requires": "0.9.0",
  "description": "Figuren tauschen Gegenstände."
}
```

`types/example.tauschring.swap.json`:

```json
{
  "type": "example.tauschring:swap",
  "version": 1,
  "title": "Tausch",
  "category": "other",
  "subject": "offer",
  "roles": {
    "giver": { "title": "Anbietende Figur", "kinds": ["person"] },
    "taker": { "title": "Tauschpartner", "kinds": ["person"] }
  },
  "opener": "giver",
  "host": "opener",
  "states": {
    "offered": { "title": "Angeboten", "tone": "info" },
    "done": { "title": "Getauscht", "tone": "success", "final": true },
    "refused": { "title": "Abgelehnt", "tone": "danger", "final": true }
  },
  "actions": {
    "open": {
      "title": "Tausch vorschlagen", "to": "offered",
      "fields": [
        { "name": "offer", "type": "text", "title": "Ich gebe", "required": true, "max": 200 },
        { "name": "wish", "type": "text", "title": "Ich möchte", "required": true, "max": 200 }
      ]
    },
    "accept": { "title": "Annehmen", "by": ["taker"], "from": ["offered"], "to": "done", "style": "primary" },
    "refuse": { "title": "Ablehnen", "by": ["taker"], "from": ["offered"], "to": "refused", "style": "danger" }
  }
}
```

So nimmst du es in Betrieb:

1. Lege den Ordner in der eigenständigen Anwendung unter `module/` ab, also neben `gesetzblatt`. Der Name der Datei in `types/` ist frei. Im Forum brauchst du ein kleines Paket, siehe [`examples/woltlab-modul`](../examples/woltlab-modul/README.md).
2. Schalte das Modul unter „Technik“, „Module“ ein.
3. Der neue Vorgang steht unter „Vorgänge“, „Neuer Vorgang“.

Änderungen an den Dateien gelten beim nächsten Aufruf. Lässt sich dein Modul nicht laden, etwa wegen eines Tippfehlers in `module.json`, läuft alles andere weiter. Der Grund steht dann unter „Technik“, „Module“.

**Der Name vor dem Doppelpunkt gehört dir.** Nimm die Domain, unter der dein Staat oder dein Projekt läuft, etwa `staat.example:ausleihe`. Er besteht aus Kleinbuchstaben, Ziffern und Bindestrichen und enthält mindestens einen Punkt. Deine Beschreibung reist im ersten Schritt mit. Deshalb können Partner den Vorgang bearbeiten, auch wenn sie dein Modul nicht haben. Voraussetzung ist, dass ihr Server die Fähigkeit `cases.generic` nennt.

Alle Möglichkeiten der Beschreibungssprache stehen in [Kapitel 05](../spec/05-vorgaenge.md), Vorlagen in [`spec/types`](../spec/types). Änderst du eine veröffentlichte Beschreibung, erhöhe `version`. Laufende Vorgänge behalten ihre alte Fassung.

### Stufe 2: Folgen und eigene Seiten

Mit einer PHP-Klasse kann das Modul Folgen auslösen, Seiten zeigen und Tabellen anlegen. Diese Angaben kommen in `module.json` dazu:

```json
{
  "class": "Tauschring",
  "namespace": "Example\\Tauschring",
  "source": "src"
}
```

`src/Tauschring.php` führt eine Liste aller vollzogenen Tausche und zeigt sie auf einer eigenen Seite:

```php
<?php

declare(strict_types=1);

namespace Example\Tauschring;

use MuLink\Cases\CaseFile;
use MuLink\Federation\State;
use MuLink\Modules\Module;
use MuLink\Ui\Block;
use MuLink\Ui\Context;
use MuLink\Ui\Page;

final class Tauschring extends Module
{
    public function boot(): void
    {
        $options = ['module' => $this->id()];
        $this->node->cases()->effect('example.tauschring:swap', $this->onSwap(...));
        $this->node->ui()->route('tauschring', $this->page(...), $options + ['nav' => 'tauschring']);
        $this->node->ui()->nav('state', 'tauschring', 'Tauschring', 'tauschring', $options + ['icon' => 'handshake']);
    }

    /** Läuft je Eintrag genau einmal und wird zusammen mit ihm gespeichert. */
    private function onSwap(State $state, CaseFile $case, array $entry): void
    {
        if ($this->isActive($state) && $entry['action'] === 'accept') {
            $this->node->registers()->put($state, $this->register($state), [
                'title' => $case->value('offer') . ' gegen ' . $case->value('wish'),
                'source' => 'case:' . $case->id,
            ]);
        }
    }

    private function register(State $state): string
    {
        return $this->node->registers()->ensure($state, 'tauschring', 'Tauschring', 'Alle vollzogenen Tausche.');
    }

    private function page(Context $c): Page
    {
        $rows = [];
        foreach ($this->node->registers()->items($this->register($c->state)) as $item) {
            $rows[] = ['title' => $item['title']];
        }

        return new Page('Tauschring', [Block::table(['title' => 'Tausch'], $rows, 'Noch kein Tausch.')]);
    }
}
```

Die Klasse läuft nur auf deinem Server. Ein Partner ohne dein Modul führt denselben Vorgang, aber keine Liste.

`boot()` läuft bei jeder Anfrage, auch für Staaten, die dein Modul ausgeschaltet haben. Seiten und Menüpunkte mit `'module'` verschwinden dann von selbst. In Folgen und Prüfungen fragst du deshalb immer zuerst `$this->isActive($state)`.

**Einstellungen** beschreibst du in `module.json` wie die Felder einer Vorgangsart ([Kapitel 05](../spec/05-vorgaenge.md), Abschnitt 2.5). Das Formular steht dann auf der Seite des Moduls unter „Technik“, „Module“.

```json
{
  "settings": [
    { "name": "perFigure", "type": "integer", "title": "Wünsche je Figur", "min": 1, "max": 50, "required": true, "help": "So viele Wünsche darf eine Figur aushängen." }
  ],
  "defaults": { "perFigure": 5 }
}
```

In der Klasse liest du sie mit `$this->settings($state)['perFigure']`. Hat niemand etwas geändert, gilt der Wert aus `defaults`. Gib dort für jede Einstellung einen an.

**Einen Schritt ablehnen:** Eine Prüfung läuft im Staat, der das Protokoll führt, bevor er den Schritt aufnimmt. Sie lehnt mit einem `ProtocolError` ab. Den Text sieht die handelnde Person.

```PHP
$this->node->cases()->guard('example.tauschring:swap', function (State $state, ?CaseFile $case, array $step): void {
    if ($this->isActive($state) && $step['action'] === 'open' && $step['data']['offer'] === $step['data']['wish']) {
        throw new ProtocolError('rejected_by_policy', 'Du tauschst eine Sache gegen dieselbe.');
    }
});
```

`$case` ist beim ersten Schritt `null`. Die Kürzel stehen in [Kapitel 04](../spec/04-nachrichten.md). Für eigene Regeln passt `rejected_by_policy`.

**Eigene Tabellen und Formulare:** `tables()` beschreibt Tabellen. Sie entstehen beim nächsten Aufruf, nachdem die Anwendung gesichert hat. In SQL steht der Name in geschweiften Klammern. Beginne ihn mit dem Namen deines Moduls. Diese beiden Methoden ergänzen den Tauschring um eine Seite für Wünsche. Melde sie in `boot()` an:

```PHP
$this->node->ui()->route('tauschring/wuensche', $this->wishes(...), $options + ['nav' => 'tauschring', 'figure' => true]);
```

```PHP
public function tables(): array
{
    return ['tauschring_wish' => [
        'columns' => ['id' => 'key', 'state_id' => 'key', 'figure_id' => 'key', 'text' => 'string', 'created_at' => 'int'],
        'primary' => ['id'],
        'index' => [['state_id', 'created_at']],
    ]];
}

private function wishes(Context $c): Page|Response
{
    $db = $this->node->db;
    if ($c->isPost()) {
        $text = \trim($c->post('text'));
        if ($text === '' || \mb_strlen($text) > 200) {
            throw new UserError('Bitte beschreibe deinen Wunsch mit höchstens 200 Zeichen.', 'text'); // steht dann am Feld
        }
        $count = (int)$db->value('SELECT COUNT(*) FROM {tauschring_wish} WHERE figure_id = ?', [$c->figure()->id]);
        if ($count >= $this->settings($c->state)['perFigure']) {
            throw new UserError('Du hast schon so viele Wünsche ausgehängt, wie erlaubt sind.');
        }
        $db->insertIfMissing('tauschring_wish', [
            'id' => $c->stepId(), // Kennung des Formulars: Doppeltes Absenden speichert nur einmal.
            'state_id' => $c->state->id, 'figure_id' => $c->figure()->id, 'text' => $text, 'created_at' => $this->node->clock->now(),
        ]);

        return $c->redirect('tauschring/wuensche', 'Dein Wunsch hängt aus.');
    }
    $rows = $db->all('SELECT text FROM {tauschring_wish} WHERE state_id = ? ORDER BY created_at DESC LIMIT 50', [$c->state->id]);

    return new Page('Wünsche', [
        Block::table(['text' => 'Gesucht'], $rows, 'Noch kein Wunsch.'),
        Block::form('tauschring/wuensche', [Field::text('text', 'Ich suche', $c->old('text'), ['required' => true, 'max' => 200])], 'Aushängen'),
    ]);
}
```

- Spaltentypen sind `serial`, `key` (bis 100 Zeichen), `string` (bis 255), `text`, `json`, `int` und `bool`. Ein `?` dahinter erlaubt `NULL`. Zeiten sind Unix-Sekunden in `int`.
- Ein Server kann mehrere Staaten führen. Speichere und frage deshalb immer mit `state_id`.
- `figure` in `route()` verlangt eine Figur. Mit `public` sehen auch Besucher ohne Konto die Seite. Darf nur ein Betreiber oder die Spielleitung sie öffnen, nimm `operator` oder `gameMaster`.
- Schutz vor gefälschten Formularen und das Maskieren von Text übernimmt der Kern.

**Wo die Klassen liegen:**

| Klasse | Namensraum |
| --- | --- |
| `Page`, `Block`, `Field`, `Button`, `Inline`, `Context` | `MuLink\Ui` |
| `Api`, `Route`, `Shape`, `Paging` | `MuLink\Apps` |
| `Request`, `Response` | `MuLink\Http` |
| `CaseFile` | `MuLink\Cases` |
| `State` | `MuLink\Federation` |
| `Actor`, `Entity` | `MuLink\Identity` |
| `Alert` | `MuLink\Services` |
| `Occasion`, `Story` | `MuLink\Events` |
| `ProtocolError`, `UserError` | `MuLink\Support` |

Weitere Möglichkeiten. Die Aufrufe ohne Zusatz gehören zu `$this->node`:

| Aufruf | Wozu |
| --- | --- |
| `cases()->prepare($type, fn (State, ?CaseFile, array $step): array)` | Daten ergänzen, bevor ein eigener Schritt unterschrieben wird. Zurück kommt das ganze `data`. |
| `cases()->guard($type, fn (State, ?CaseFile, array $step): void)` | Einen Schritt ablehnen, bevor er ins Protokoll kommt |
| `cases()->effect($type, fn (State, CaseFile, array $entry): void)` | Folgen eines Eintrags, etwa eine Buchung |
| `cases()->rejected($type, fn (State, CaseFile, array $step, array $error): void)` | Vormerkungen lösen, wenn die Gegenseite ablehnt |
| `cases()->entrust($type, fn (State, string $action, string $role, string $partyId, array $parties): ?string)` | Einen Schritt nur einer angeschlossenen Anwendung überlassen. Das Ergebnis ist der Teilnehmer, bei dem sie die Befugnis braucht |
| `ui()->present($type, fn (State, array $data): array)` | Eine Vorgangsart in der Oberfläche anders zeigen, etwa ohne Felder für ein ausgeschaltetes Modul |
| `listen('event.stored', fn (array $data): void)` | Auf Ereignisse reagieren |
| `events()->publish()` | Ereignisse veröffentlichen |
| `registers()->put()` | Einträge in ein öffentliches Register schreiben |
| `ui()->route()`, `nav()`, `extend()`, `dashboard()` | Seiten, Menü, Ergänzungen vorhandener Seiten |
| `ui()->step()` | Einen ersten Schritt für neue Figuren anmelden, siehe unten |
| `alerts()->source()` | Punkte für den Lagebericht melden, siehe unten |
| `bulletin()->occasion()` | Anlass für Landesnachrichten anmelden, siehe unten |
| `api()->route()`, `extend()` | Eigene Pfade für Programme, siehe unten |
| `tables()` in der Klasse | Eigene Tabellen, im Forum und eigenständig gleich |
| `tick()` in der Klasse | Regelmäßige Arbeit im Hintergrund |
| `activate()` in der Klasse | Vorbereitung, wenn ein Staat das Modul einschaltet |
| `settings` in `module.json` | Einstellungen mit fertigem Formular |
| `offices` in `module.json` | Vorlagen für Ämter mit vorbelegten Befugnissen |

Seiten bestehen aus Bausteinen (`Page`, `Block`, `Field`, `Button`, `Inline`), nie aus HTML. Dadurch sehen sie im Forum und in der eigenständigen Anwendung richtig aus. Die wichtigsten:

| Baustein | Zeigt |
| --- | --- |
| `Block::section($title, $blocks)` | Abschnitt mit Überschrift |
| `Block::table($columns, $rows, $empty)` | Tabelle. `$columns` ordnet Schlüssel und Überschrift zu, `$rows` enthält je Zeile dieselben Schlüssel. `_route` macht die Zeile anklickbar. |
| `Block::items($items, $empty)` | Liste aus `title`, `text` und `route` |
| `Block::facts($facts)` | Angaben mit Bezeichnung |
| `Block::text($text)`, `Block::notice($text, $tone)` | Absatz, Hinweis |
| `Block::form($route, $fields, $submit)` | Formular mit `Field::text()`, `textarea()`, `select()`, `checkbox()`, `entity()` und anderen |
| `Block::buttons([new Button('Neu', 'tauschring/neu')])` | Knöpfe |
| `Inline::link()`, `badge()`, `time()`, `strong()`, `entity()` | Inhalt einer Zelle |

Alle Bausteine stehen mit ihren Angaben in `lib/src/Ui/`. Die Namen der Zeichen für `icon` sind die Kennungen in `assets/icons.svg`.

**Pfade für Programme:** Ein Pfad beginnt mit dem Namen deines Moduls. Melde ihn mit seiner Beschreibung an. Daraus entstehen von selbst die Seite zum Nachschlagen, die Beschreibung nach OpenAPI und die Werkzeuge für KI-Programme.

```text
$this->node->api()->extend(function (Api $api): void {
    $api->route('GET', 'tauschring/offers', $this->offers(...), new Route(
        'Tauschangebote',                                   // kurzer Name
        'Alle offenen Angebote, die neuesten zuerst.',      // wozu, in ganzen Sätzen
        ['q' => Shape::text('Suche im Titel')] + Paging::input(50, 200),
        Shape::page('offers', Shape::object(['id!' => Shape::uuid(), 'title!' => Shape::text()])),
        example: ['q' => 'Fahrrad'],
    ));
});
```

- Der Aufruf bekommt `(State $state, Actor $actor, Request $request, array $rest)`. `$rest` sind die Teile des Pfads nach dem ersten. Angaben liest du mit `$request->query('q')`, bei POST mit `$request->json()`. Zurück gibst du ein Array.
- Platzhalter stehen in geschweiften Klammern, etwa `tauschring/offers/{id}`.
- Ein Ausrufezeichen am Ende des Namens macht eine Angabe zur Pflicht.
- `scope` nennt die nötige Befugnis. Prüfen musst du sie selbst, etwa mit `authority()->require()`.
- `final: true` kennzeichnet, was sich nicht zurücknehmen lässt.
- `Paging` blättert so, wie es überall gilt: `$paging = Paging::from($request, 50, 200)`, dann `$paging->cut('offers', $all, $view)`. Bei langen Listen lädst du nur `$paging->fetch()` Zeilen ab `$paging->offset` und gibst sie `$paging->answer('offers', $rows, $view)`. `$view` macht aus einer Zeile einen Eintrag der Antwort.
- Bei POST prüft der Kern vorher, ob jede Angabe die beschriebene Form hat.

Ohne Beschreibung gilt ein Pfad für alles, was mit ihm beginnt. Er läuft dann, fehlt aber auf der Seite zum Nachschlagen.

**Vorlagen für Ämter:** Wer ein Amt schafft, wählt zuerst eine Vorlage. Sie belegt die Befugnisse vor, danach lässt sich alles ändern. Dein Modul meldet eigene Vorlagen in `module.json` an:

```jsonc
"offices": {
  "tauschboerse": {
    "title": "Tauschbörse",                  // Name der Vorlage
    "text": "Nimmt Tausche an und lehnt ab.", // wozu sie dient
    "office": "Leitung der Tauschbörse",      // vorgeschlagene Amtsbezeichnung
    "scopes": ["example.tauschring:swap.*", "mail.send"],
    "kinds": ["institution", "company"],      // Teilnehmer, für die sie passt. Ohne Angabe: alle
    "body": {                                 // Behörde für „Verwaltung aufbauen“, freiwillig
      "name": "Tauschamt",
      "text": "Vermittelt Tausche zwischen Staaten.",
      "services": []                          // Vorgangsarten, die sie als Leistung anbietet
    }
  }
}
```

Mit `"state": true` weist die Vorlage darauf hin, dass die Behörde dafür „für den Staat handeln“ dürfen muss. Befugnisse, die es im Staat nicht gibt, entfallen. Mit `body` schlägt „Verwaltung aufbauen“ das Amt samt Behörde vor, ohne `body` nicht. Legt dein Modul selbst eine Behörde an, nennst du deren Namen unter `aliases`, mit `{staat}` für den Namen des Staates. Dann entsteht keine zweite. Vorlagen gelten nur, solange das Modul eingeschaltet ist. Hängen sie von Einstellungen ab, überschreibst du `offices()` in der Klasse. Es liefert dasselbe Format.

**Auf einem anderen Modul aufbauen:** Nenne es in `module.json` unter `"needs"`, etwa `["bank"]` für Konten und Zahlungen. Es wird mit eingeschaltet und startet vor deinem. In `boot()` bekommst du es mit `$this->node->modules()->find('bank')`. Eine Vorlage für ein Amt ergänzt du mit demselben Schlüssel, dann genügt, was dazukommt. Welche Haken die Bank anbietet, steht in [ARCHITEKTUR.md](ARCHITEKTUR.md#bank-und-wirtschaft).

**Abgeschaltete Bereiche:** Ein Staat kann Teile des Kerns ausschalten oder einem eigenen Portal überlassen, etwa Post, Register oder Nachrichten. Die Schlüssel stehen in `lib/src/Modules/Areas.php`. Braucht dein Modul einen Bereich, nennst du ihn in `module.json`:

```jsonc
"areas": {
  "registers": { "required": true, "text": "Die Liste der Tausche ist ein Register." },
  "mail": { "text": "Tauschpartner bekommen dann keine Post mehr." }
}
```

- Der Text steht auf der Seite des Bereichs, bevor ihn jemand ausschaltet.
- Mit `required` lässt sich der Bereich erst ausschalten, wenn dein Modul aus ist. Umgekehrt lässt sich dein Modul nicht ohne ihn einschalten.
- Prüfe vor jeder Nutzung `$this->node->areas()->isBuiltin($state, 'mail')`. Fehlt der Bereich, lässt du den Schritt weg.
- Eine Einstellung mit `"area": "mail"` erscheint nur, solange es den Bereich gibt. Eine Vorlage für ein Amt mit `"area"` ebenso.
- Verweise auf Seiten, die es im Staat gerade nicht gibt, entfernt der Kern von selbst.

Der Test `lib/tests/AreasTest.php` schaltet jeden Bereich und jedes Modul aus und folgt allen Verweisen. Er nimmt neue Module von selbst mit.

**Kurzes Menü:** Nennst du bei `nav()` mit `'under' => 'schlüssel'` einen anderen Menüpunkt, steht deine Seite dort als Knopf und nicht im Menü. Mit `'visible' => fn(Context): bool` blendest du Punkte aus, die gerade nichts zeigen.

**Abschnitt der Startseite:** Betreiber ordnen und schalten ihn unter „Auftritt“, „Startseite“. Der Schlüssel darf sich später nicht ändern. Gib `null` zurück, wenn es gerade nichts zu zeigen gibt:

```PHP
$this->node->ui()->dashboard(
    fn (Context $c): ?Block => $this->offers($c),   // ein Baustein, meist Block::section(…)
    'tauschring', 'Angebote im Tauschring',
    ['for' => ['guest', 'member'], 'module' => 'tauschring', 'hint' => 'Die fünf neuesten']
);
```

Farben, Abstände und Schriften bestimmt der Staat. Baue deine Seiten deshalb nur aus Bausteinen (`Block`, `Inline`), dann passen sie zu jeder Vorlage und ins Forum.

**Erste Schritte:** Kann eine neue Figur mit deinem Modul gleich etwas tun, meldest du es für den Kasten „Deine ersten Schritte“ an:

```PHP
$this->node->ui()->step('tauschring', fn (Context $c, Entity $figure): ?array => $this->isOpen($c->state) ? [
    'title' => 'Etwas tauschen', 'text' => 'Biete an, was du übrig hast.',
    'route' => 'tauschring/neu', 'button' => 'Tausch anbieten',
    'done' => $this->hasSwapped($figure),
] : null, ['sort' => 55, 'module' => 'tauschring']);
```

Liefere `null`, wenn der Schritt gerade nicht möglich ist, etwa weil niemand zuständig ist. Der Kasten zeigt nur, was wirklich geht.

**Lagebericht:** Läuft in deinem Modul etwas von selbst, sagst du auch, wenn es stehen bleibt:

```PHP
$this->node->alerts()->source(function (State $state): array {
    return $this->stopped($state) ? [new Alert(
        'tauschring.steht',                    // feste Kennung, dieselbe Sache trägt immer dieselbe
        'warning',                             // danger, warning oder info
        'Der Tauschring steht still',
        'Seit gestern fehlt die Freigabe.',    // Grund. Keine Titel von Vorgängen, das lesen alle Zuständigen.
        'tauschring', 'Zum Tauschring',        // Seite und Knopf
        $since,                                // null: der Bericht merkt sich, wann er den Punkt zuerst sah
        [[$officeId, 'example.tauschring:swap.accept']], // wer mit dieser Befugnis zuständig ist
    )] : [];
}, 'tauschring');
```

Die Spielleitung sieht jeden Punkt. Die Quelle läuft bei jedem Aufruf der Übersicht und muss deshalb schnell sein.

**Landesnachrichten:** Geschieht in deinem Modul etwas, das alle wissen dürfen, meldest du einen Anlass an. Der Staat wählt dann, ob daraus gleich eine Nachricht wird, ein Entwurf oder nichts:

```PHP
$this->node->bulletin()->occasion(new Occasion(
    'swaps', 'Große Tausche', 'Ein Tausch mit mehr als 100 Teilen ist abgeschlossen.', // steht so in den Einstellungen
    fn (State $state, int $since): array => \array_map(static fn (array $swap): Story => new Story(
        $swap['id'],                 // fester Schlüssel. Daran hängt, dass die Meldung nur einmal erscheint.
        $swap['closed_at'],
        [                            // Fassungen: Überschrift, Kurzfassung, auf Wunsch ein Text
            ['{ware} wechselt den Besitzer', 'Der Tausch umfasst {menge} Teile.'],
            ['Großer Tausch: {ware}', '{menge} Teile sind getauscht.'],
        ],
        ['ware' => $swap['name'], 'menge' => $swap['quantity']],
        $swap['id'],                 // Verweis, siehe link
    ), $this->closedSince($state, $since)),
    link: fn (Context $c, string $ref): ?Button => $this->maySee($c, $ref) ? new Button('Zum Tausch', 'tauschring/' . $ref) : null,
    valid: fn (State $state, string $ref): bool => $this->isClosed($state, $ref), // sonst verfällt der Entwurf
    module: 'tauschring',
));
```

Entwürfe lesen alle, die für den Staat veröffentlichen dürfen. Nimm deshalb nur auf, was jeder sehen darf, und keine Titel aus Vorgängen. Schreibe so, dass der Satz für jede Person passt.

Vorlagen zum Abschauen: `modules/gesetzblatt` ist klein und übernimmt ratifizierte Verträge in ein Register. `modules/flughafen` meldet Abflug und Ankunft zwischen Partnerflughäfen. Der Aufbau des Kerns steht in [ARCHITEKTUR.md](ARCHITEKTUR.md).

### Stufe 3: Tests

`lib/tests/Support/World.php` baut mehrere Server mit eigenen Datenbanken und einem Netz, das auf Wunsch ausfällt, Antworten verliert oder doppelt zustellt. `Browser.php` bedient Seiten ohne Webserver. Ein Beispiel ist `modules/gesetzblatt/tests`.

```sh
composer install --working-dir=lib
cd lib && vendor/bin/phpunit ../modules/gesetzblatt
```

## Eigene Umsetzung

Du brauchst nur den Ordner [`spec/`](../spec/README.md). Er ist gemeinfrei und nicht an PHP gebunden. Der Pflichtkern sind die Kapitel 01 bis 04. Alles andere ist freiwillig, und dein Staat nennt in seinem Profil, was er kann.

1. Folge dem „Vorschlag für den Einstieg“ in der Spezifikation. Zu jedem Schritt gibt es Beispiele mit echten Unterschriften.
2. Prüfe deinen Server mit dem [Kompatibilitätstest](../conformance/README.md).
3. Vergleiche bei Fragen mit [`examples/spielwelt-node`](../examples/spielwelt-node/README.md). Diese Spielwelt entstand allein aus der Spezifikation.

## Die Bibliothek in eigener PHP-Software

Hast du schon eine PHP-Anwendung, kannst du `lib/` direkt einbinden. [ARCHITEKTUR.md](ARCHITEKTUR.md) zeigt im Abschnitt „Der Knoten“, was deine Anwendung liefern muss: eine Datenbankverbindung, Adressen, eine Sitzung und einen regelmäßigen Aufruf im Hintergrund.

## Mitarbeiten

- `scripts/test-shards.sh` führt alle Tests der Bibliothek und der Module aus, in unter einer halben Minute.
- `scripts/test-matrix.sh` wiederholt sie mit MySQL, MariaDB und mehreren PHP-Versionen. Das braucht Docker.
- `cd lib && php -d memory_limit=1G vendor/bin/phpstan analyse` prüft den Code ohne Ausführung.
- Die maßgeblichen Vorgangsarten liegen in `spec/types`. Nach einer Änderung verteilt `php scripts/sync-types.php` sie.
