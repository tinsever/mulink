# µLink

[English summary](README.en.md)

µLink verbindet Micronationen. Eine Bürgerin aus Navaria beantragt ein Visum in Sorben. Zwei Staaten unterzeichnen einen Vertrag. Ein Forum bestellt Bier bei einer Brauerei im Ausland. Jeder Staat behält seinen eigenen Server, seine Daten und seine Regeln.

Es gibt keine Zentrale. Zwei Staaten verbinden sich direkt. Alles Wichtige ist unterschrieben und bleibt prüfbar, auch wenn einer der Server oder dieses Projekt verschwindet.

**[Website](https://tinsever.github.io/mulink/)** · **[Herunterladen](https://github.com/tinsever/mulink/releases/latest)** · Version 0.10.0 ist eine Beta.

## Du entscheidest, wie viel es wird

Die Einrichtung fragt nach deinem Ziel:

- **Einfach verbinden:** Geld schicken, Flüge anmelden, Briefe schreiben. Mehr sehen deine Mitglieder nicht.
- **Mit Wirtschaft:** dazu Firmen, Waren und ein Markt.
- **Ganzer Staat:** dazu Behörden, Ausweise und Diplomatie.

Du kannst klein anfangen und später mehr dazunehmen.

## Wo geht es weiter?

| Ziel | Einstieg |
| --- | --- |
| Meinen Staat verbinden, mit WoltLab-Forum oder ohne | [Installation](docs/INSTALLATION.md) |
| Meinen Staat verwalten | [Hilfe für Betreiber](lib/resources/help/betreiber.md), auch eingebaut unter „Hilfe“ |
| Das Aussehen mit eigenem CSS ändern | [Gestaltung](docs/GESTALTUNG.md) |
| Ein vorhandenes Bürgerportal verbinden | [Anschließen](docs/ANSCHLIESSEN.md) |
| Mitspielen | [Hilfe für Spieler](lib/resources/help/spieler.md), auch eingebaut unter „Hilfe“ |
| Ein Modul oder ein eigenes Programm schreiben | [Entwickeln](docs/ENTWICKLER.md) |
| Eine eigene Umsetzung in einer anderen Sprache bauen | [Spezifikation](spec/README.md) und [Kompatibilitätstest](conformance/README.md) |

## Was dazugehört

- **Spezifikation** (`spec/`): offener Standard mit Schemas, Beispielen und allen Vorgangsarten. Gemeinfrei.
- **Eigenständige Anwendung** (`app/`): läuft auf normalem PHP-Webspace, Einrichtung im Browser.
- **WoltLab-Paket** (`woltlab/`): alles in einem, nutzt Konten, Rechte, Benachrichtigungen und Stil des Forums.
- **Bibliothek** (`lib/`): Protokoll, Vorgänge, Identitäten, Post, Nachweise und Oberfläche in PHP. Beide Anwendungen bauen darauf auf.
- **Module** (`modules/`): Bank, Wirtschaft (WiSim), Börse, Flughafen, Gesetzblatt. Jedes lässt sich weglassen. Die Wirtschaft braucht die Bank, die Börse braucht die Wirtschaft.
- **Beispiele** (`examples/`): automatische Brauerei, eigenes Bürgerportal und Bank mit eigenem Kontobuch über die Schnittstelle, eigenes Modul als WoltLab-Paket, eine zweite Spielwelt in Node, die nur nach der Spezifikation entstand.

## Pakete bauen

```sh
composer install --working-dir=lib
scripts/build-app.sh        # eigenständige Anwendung
scripts/build-woltlab.sh    # Paket für WoltLab Suite 6.2
```

Die fertigen Dateien liegen in `dist/`. Zum Bauen brauchst du PHP ab 8.1.2, Composer und `zip`.

Willst du erst einmal nur schauen, geht das ohne Webspace: [Auf dem eigenen Rechner ausprobieren](docs/INSTALLATION.md#auf-dem-eigenen-rechner-ausprobieren).

## Website

`node scripts/website/bauen.mjs` baut sie nach `dist/website`, `node scripts/website-dev.mjs` zeigt sie lokal und lädt nach Änderungen neu. Themenseiten liegen in `website/`, Hilfe und Spezifikation kommen aus den Originaldateien. Nach jeder Änderung auf `main` erscheint sie von selbst.

## Prüfen

[docs/PRUEFEN.md](docs/PRUEFEN.md) nennt jeden Prüfbefehl, die getesteten Versionen und bekannte Grenzen.

## Mitmachen

Fehler, Ideen und Änderungen sind willkommen. Wie das geht, steht in [CONTRIBUTING.md](CONTRIBUTING.md). Sicherheitslücken meldest du bitte vertraulich, siehe [SECURITY.md](SECURITY.md).

## Lizenz

Programme: [MIT](LICENSE). Spezifikation, Schemas, Beispiele und Vorgangsarten: gemeinfrei nach [CC0 1.0](spec/LICENSE). Mitgelieferte Schriften, Zeichen und Bibliotheken behalten ihre eigenen Lizenzen, siehe [NOTICE.md](NOTICE.md).
