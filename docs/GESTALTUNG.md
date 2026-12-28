# Gestaltung

Für alle, die eigenes CSS oder eine eigene Vorlage schreiben. Wer nur Farben, Schriften und Bilder auswählt, findet alles in der Hilfe für Betreiber unter „Auftritt und Aussehen“.

Diese Datei beschreibt die eigenständige Anwendung. Im Forum bestimmt der Stil des Forums das Aussehen, siehe [Im Forum](#im-forum).

## Was fest ist

Werte, Bausteine und Attribute aus dieser Datei sind eine feste Schnittstelle. Eine Aktualisierung benennt sie nicht um und ändert ihre Bedeutung nicht. Fällt später etwas weg, steht es vorher in den Hinweisen zur neuen Fassung.

Alles andere kann sich jederzeit ändern: Klassen, die hier fehlen, der Aufbau innerhalb eines Bausteins und die Reihenfolge der Elemente.

## Wo Regeln stehen

Der Browser liest in dieser Reihenfolge. Bei gleichem Gewicht gewinnt, was später kommt.

1. `assets/mu.css`: die Bausteine, gemeinsam mit dem Forum
2. `assets/app.css`: Grundwerte und Rahmen der Anwendung
3. `assets/vorlagen/<Name>/vorlage.css`: die Vorlage
4. im Kopf der Seite: Farben des Staates und die Auswahl von der Seite „Aussehen“
5. `daten/gestaltung/<Kürzel>/stil.css`: der Gestaltungsordner
6. das CSS von der Seite „Eigenes CSS“

Die Dateien 1 bis 3 ersetzt jede Aktualisierung. Ändere sie deshalb nicht. Was dir gehört, steht in 5 und 6.

## Werte

Setze sie auf `:root`. Farben brauchen eine helle und eine dunkle Fassung:

```css
:root {
  --mu-radius: 12px;
  --app-page: light-dark(#fffdf6, #14130f);
}
```

### Farben des Staates

Diese Farben rechnet das Programm aus der Farbe des Staates aus und hält dabei Kontraste von mindestens 4,5 zu 1 ein. Setzt du sie selbst, prüft das niemand. Ändere Fläche und Schrift dann immer zusammen.

| Wert | Bedeutung |
| --- | --- |
| `--mu-accent`, `--mu-accent-text` | Verweise und Hervorhebungen, Schrift auf dieser Farbe |
| `--app-accent-soft` | blasse Fläche in der Farbe des Staates, etwa der aktuelle Menüpunkt |
| `--app-field`, `--app-field-text`, `--app-field-muted` | farbige Fläche (Kopf, Ausweis), Schrift und leisere Schrift darauf |
| `--app-field-line`, `--app-field-edge`, `--app-field-hover` | Linien auf der Fläche, ihre Kante, Fläche unter dem Zeiger |
| `--app-deep`, `--app-deep-text`, `--app-deep-muted` | dunklere Fläche für Menüzeile und Fußzeile mit ihren Schriftfarben |
| `--app-deep-line`, `--app-deep-hover` | Linien darauf, Fläche unter dem Zeiger |
| `--app-button`, `--app-button-text`, `--app-button-hover` | wichtigster Knopf einer Seite |

### Flächen, Schriftfarben und Linien

| Wert | Bedeutung |
| --- | --- |
| `--app-page` | Hintergrund der Seite |
| `--mu-surface`, `--mu-surface-2` | Hintergrund von Feldern und Auswahllisten, abgesetzte Fläche |
| `--mu-text`, `--mu-muted` | Schrift, leisere Schrift |
| `--mu-border`, `--app-input` | Linien, Rand von Eingabefeldern (mindestens 3 zu 1 zum Hintergrund) |
| `--app-hover`, `--app-shade` | Fläche unter dem Zeiger, Schatten aufgeklappter Listen |
| `--mu-info`, `--mu-success`, `--mu-warning`, `--mu-danger` | Schrift von Hinweis, Erfolg, Warnung und Fehler |
| `--mu-info-background`, `--mu-success-background`, `--mu-warning-background`, `--mu-danger-background` | Flächen dazu |

### Schrift

| Wert | Bedeutung |
| --- | --- |
| `--app-font`, `--mu-font-heading` | Schriftart für Texte und für Überschriften |
| `--app-scale`, `--app-leading` | Grundgröße (100 % sind 16 Pixel), Zeilenhöhe der Texte |
| `--mu-small` | kleine Schrift |
| `--app-h1`, `--app-h2` | Größe der Seitenüberschrift und der Abschnitte |
| `--app-heading-weight`, `--app-heading-stretch`, `--app-heading-tracking`, `--app-heading-leading` | Strichstärke, Breite, Laufweite und Zeilenhöhe der Überschriften |
| `--app-name-max`, `--app-name-ratio` | größte Schrift für den Namen auf der Startseite, mittlere Breite eines Buchstabens im Verhältnis zur Schriftgröße. Daraus rechnet die Seite, wie groß der Name werden darf |

### Form und Abstände

| Wert | Bedeutung |
| --- | --- |
| `--mu-radius`, `--mu-shadow` | Rundung der Ecken, Schatten von Flächen |
| `--app-control` | Höhe von Knöpfen und Eingabefeldern. Unter 2,25rem werden sie am Telefon schwer zu treffen |
| `--app-cell`, `--app-gap` | Abstand in Tabellenzeilen, Abstand zwischen Abschnitten |
| `--app-width`, `--app-pad` | größte Breite der Seite, Rand links und rechts |
| `--app-side`, `--app-side-ground` | Breite und Hintergrund des Menüs an der Seite |
| `--app-emblem`, `--app-emblem-front` | größte Höhe des Wappens im Kopf und auf der Startseite |

## Attribute

Am Element `body` steht, welcher Aufbau gerade gilt:

| Attribut | Inhalt |
| --- | --- |
| `data-app-template` | Name der Vorlage: `banner`, `kanzlei` oder `residenz` |
| `data-app-head` | Kopf: `band` (Farbfläche), `bar` (schmale Zeile) oder `cover` (Name in der Mitte) |
| `data-app-menu` | Menü auf breiten Bildschirmen: `top` oder `side` |

Dazu kommen Klassen: `.app-front` auf der Startseite für Besucher, `.app-home` auf der Startseite für Angemeldete und `.app-narrow` auf schmalen Seiten wie der Anmeldung.

Beispiel: ein anderer Kopf nur auf der Startseite für Besucher.

```css
.app-front .app-head { background: none; }
```

## Bausteine des Rahmens

| Klasse | Baustein |
| --- | --- |
| `.app-head` | Kopf jeder Seite |
| `.app-brand`, `.app-emblem`, `.app-name`, `.app-logo` | Verweis zur Startseite, darin Wappen und Name oder das Logo |
| `.app-tools` | Mitteilungen, Konto und Anmeldung im Kopf |
| `.app-acting` | die handelnde Figur |
| `.app-nav` | Menü |
| `.app-hero`, `.app-motto` | Name und Wahlspruch auf der Startseite für Besucher |
| `.app-banner` | Kopfbild |
| `.app-main`, `.app-content` | Inhalt mit und ohne Kopfbild |
| `.app-title`, `.app-intro` | Überschrift der Seite und Einleitung |
| `.app-flash` | Meldung nach einer Aktion |
| `.app-foot`, `.app-foot-links` | Fußzeile, ihre Verweise |

## Bausteine des Inhalts

Diese Klassen gibt es auch im Forum.

| Klasse | Baustein |
| --- | --- |
| `.mu-section`, `.mu-section-head`, `.mu-section-actions` | Abschnitt, sein Kopf, Knöpfe darin |
| `.mu-text`, `.mu-article` | Fließtext, Text einer eigenen Seite |
| `.mu-image` | Bild |
| `.mu-split`, `.mu-split-main`, `.mu-split-side` | Text und Bild nebeneinander |
| `.mu-buttons`, `.mu-button`, `.mu-primary` | Knopfreihe, Knopf, wichtigster Knopf (im Forum gelten dessen Knöpfe) |
| `.mu-tiles`, `.mu-tile`, `.mu-tile-value`, `.mu-tile-label` | Kacheln, Kachel, Zahl, Beschriftung |
| `.mu-items`, `.mu-item`, `.mu-item-title`, `.mu-item-meta` | Liste, Eintrag, Titel, Angaben darunter |
| `.mu-table-wrap`, `.mu-table` | Tabelle |
| `.mu-facts` | Angaben mit Bezeichnung und Wert |
| `.mu-notice`, `.mu-badge` | Hinweis, kleine Kennzeichnung |
| `.mu-empty` | Satz, wenn es nichts zu zeigen gibt |
| `.mu-form`, `.mu-field`, `.mu-help`, `.mu-error` | Formular, Feld, Erklärung, Fehler |
| `.mu-fieldset`, `.mu-details` | Gruppe von Feldern, aufklappbarer Teil |
| `.mu-tabs`, `.mu-pages` | Reiter, Blättern |
| `.mu-entity`, `.mu-avatar`, `.mu-emblem` | Figur, Behörde oder Staat mit Namen, Bild, Wappen |
| `.mu-document-text`, `.mu-credential` | Text einer Urkunde, Ausweis |
| `.mu-timeline`, `.mu-chart` | Verlauf eines Vorgangs, Diagramm |

Abschnitte der Startseite haben feste Kennungen, zum Beispiel `#aktuelles`, `#partner` und `#leistungen`.

## Was eigenes CSS darf

Das Programm prüft eigenes CSS beim Speichern und liest es dafür Zeichen für Zeichen.

- Erlaubt sind alle üblichen Regeln: `@media`, `@supports`, `@container`, `@keyframes`, `@font-face`, `@layer` und eigene Werte.
- `url(…)` nennt nur Dateien, die du hochgeladen hast oder die im Gestaltungsordner liegen, dazu Verweise innerhalb der Seite (`url(#maske)`) und eingebettete Bilder (`data:image/png;base64,…`).
- Nicht erlaubt sind `@import`, Adressen von anderen Servern, `image-set()` und alte Tricks, mit denen CSS Programme startete.
- Höchstens 64 KB. Offene Klammern und Anführungszeichen gelten als Fehler.

Die Regeln der Browser für diese Seiten (Content Security Policy) bleiben davon unberührt. Skripte lassen sich nicht einbauen.

## Der Gestaltungsordner

`daten/gestaltung/<Kürzel>/` gehört genau einem Staat. Lege den Ordner auf der Seite „Eigenes CSS“ an oder selbst.

- `stil.css` gilt sofort für alle, ohne Entwurf.
- Daneben dürfen Dateien mit den Endungen `png`, `jpg`, `jpeg`, `webp`, `gif`, `svg` und `woff2` liegen, höchstens 5 MB groß. Der Name besteht aus Buchstaben, Ziffern, Punkt, Bindestrich und Unterstrich. Unterordner gehen nicht.
- Dieselben Regeln wie oben gelten auch hier. Hat `stil.css` einen Fehler, gilt sie nicht, und die Seite „Eigenes CSS“ nennt die Zeile.
- Aktualisierungen und das Zurücksetzen der Gestaltung lassen den Ordner in Ruhe. In Sicherungen fehlt er.

## Eine Schrift einbinden

Eine Schrift für alle Texte oder Überschriften lädst du auf der Seite „Aussehen“ hoch. Für besondere Stellen geht es mit CSS:

```css
@font-face { font-family: Zierschrift; src: url(zier.woff2) format("woff2"); font-display: swap; }
.app-hero .app-name { font-family: Zierschrift, serif; }
```

## Notausgang

1. `?gestaltung=aus` an der Adresse einer Seite schaltet eigenes CSS und Gestaltungsordner in diesem Browser ab, `?gestaltung=an` wieder ein. Das hilft auch ohne Anmeldung.
2. Auf den Seiten unter „Aussehen“ gilt eigenes CSS nie.
3. `php bin/console gestaltung --kuerzel=<Kürzel>` schaltet es für alle ab und benennt `stil.css` in `stil.aus.css` um. `--alles` setzt zusätzlich Vorlage, Farben, Schriften und Bilder zurück.

## Gestaltung als Datei

„Als Datei“ gibt JSON aus. Bilder und Schriften stecken darin. Beim Einspielen prüft das Programm jede Angabe und jede Datei neu, Unbekanntes fällt weg. Die Gestaltung wird zuerst ein Entwurf.

```json
{
  "format": "mulink-gestaltung",
  "version": 1,
  "name": "Republik Navaria",
  "design": {
    "css": { "css": ".mu-tile { background: url(muster.png) }", "files": { "muster.png": "<Kennung>" } },
    "template": "kanzlei",
    "color": "#7a1f2b",
    "radius": "large"
  },
  "files": { "<Kennung>": { "name": "muster.png", "data": "<Base64>" } }
}
```

| Angabe | Inhalt |
| --- | --- |
| `template`, `head`, `menu` | Vorlage und Aufbau wie bei den Attributen |
| `color`, `field`, `link` | Farbe des Staates, der Flächen und der Verweise als `#rrggbb` |
| `text`, `heading` | `archivo`, `sofia`, `ysabeau`, `sans`, `serif` oder `own` mit `textFile` und `headingFile` |
| `radius`, `density`, `scheme` | Ecken, Abstände, helle oder dunkle Ansicht |
| `logo`, `banner` | Bilder mit ihren Einstellungen |

Fehlt eine Angabe, gilt die Vorlage.

## Eine eigene Vorlage

Eine Vorlage ist ein Ordner in `app/assets/vorlagen` mit drei Dateien:

- `vorlage.json`: Titel, Beschreibung, Schrift (`font`), Kopf (`head`) und Menü (`menu`). `caps` sagt, dass der Name in Großbuchstaben steht.
- `vorlage.css`: Werte und wenige eigene Regeln
- `bild.webp`: kleines Bild für die Auswahl

Welche Vorlage ohne eigene Auswahl gilt, steht an einer Stelle: `Design::DEFAULT` in `app/src/Ui/Design.php`.

Eine Aktualisierung ersetzt den Ordner `assets`. Eigene Vorlagen gehören deshalb in das Projekt. Für einen einzelnen Staat ist der Gestaltungsordner der richtige Platz.

## Im Forum

Die Werte mit `--mu-` belegt `woltlab/mulink/files/style/mulink.scss` mit den Farben und Schriften des Forumsstils. Eigenes CSS trägst du im Stil des Forums ein. Die Bausteine des Inhalts liegen dort in `.mulink`:

```css
.mulink .mu-tile { border-width: 2px; }
```

Startseite, eigene Seiten und Menü stellst du auch im Forum unter „Auftritt“ zusammen. Sie stehen im Bereich deines Staates. Impressum und Datenschutzerklärung des Forums bleiben, wo sie sind.
