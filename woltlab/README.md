# WoltLab-Pakete

| Ordner | Paket | Inhalt |
| --- | --- | --- |
| `woltlab/mulink` | `com.tinsever.wcf.mulink` | Bibliothek, Seiten des Kerns, Module Flughafen und Gesetzblatt |
| `woltlab/bank` | `com.tinsever.wcf.mulink.bank` | Modul Bank: Konten, Währungen, Überweisungen |
| `woltlab/wisim` | `com.tinsever.wcf.wisim` | Module Wirtschaft (WiSim) und Börse, verlangt das Paket Bank |
| `examples/woltlab-modul` | `com.example.wcf.staedte` | Beispiel für ein eigenes Modul |

Voraussetzungen: WoltLab Suite Core 6.2 ab 6.2.7, PHP 8.1.2 bis 8.4, MySQL 8 oder MariaDB 10.5, HTTPS auf dem üblichen Port.

## Bauen und prüfen

```sh
composer install --working-dir=lib
scripts/build-woltlab.sh            # nach dist/, gleiche Quellen ergeben dieselben Dateien
scripts/build-woltlab.sh --example  # zusätzlich das Beispielpaket
tests/woltlab/check.sh --all        # siehe tests/woltlab/README.md
```

In den Ordnern liegt nur, was zum Forum gehört. Bibliothek, Module, `mu.css` und `mu.js` kommen beim Bauen dazu.

## Einrichten

1. Paket im ACP installieren.
2. Unter „Apps“, „µLink“, „Übersicht“ den Staat einrichten. „Nur Bank“ lässt alles außer Konten, Überweisungen und Post weg.
3. Wiederherstellungsdatei herunterladen und außerhalb des Servers aufbewahren.
4. Selbsttest ausführen.
5. In den Benutzergruppen festlegen, wer Figuren anlegt, wer zur Spielleitung gehört und wer Betreiber ist.

Schlüssel, Partner, Zustellung, Module, Anwendungen und Sicherung liegen im Forum unter „Staat“, „Technik“. Das ACP verlinkt sie.

## Wie die Teile zusammenspielen

- **Laden:** Normale Forenseiten laden die Bibliothek nicht. Das geschieht erst auf eigenen Seiten, an den Endpunkten, im Cronjob und im ACP-Bereich von µLink.
- **Endpunkte** laufen über `index.php?mulink-api/<Kürzel>/<Name>`. Sie brauchen keine Sitzung und bleiben im Wartungsmodus und bei erzwungener Anmeldung offen. Die Adresse bleibt gleich, wenn jemand freundliche Adressen ein- oder ausschaltet.
- **`.well-known/mulink.json`** schreibt das Paket selbst in den Hauptordner und hält sie aktuell. Fehlen die Schreibrechte, zeigt der Selbsttest den Inhalt und passende Regeln für Apache und nginx.
- **Hintergrundlauf:** Der Cronjob läuft jede Minute und höchstens so lange wie in den Optionen eingestellt. Nach einer Aktion stößt das Forum zusätzlich einen kurzen Lauf an.
- **Tabellen** heißen `wcf1_mulink_…`. Installation und Aktualisierung nutzen dieselbe Beschreibung aus der Bibliothek. Das Forum ergänzt fehlende Tabellen, Spalten und Indizes und entfernt bei der Deinstallation alles.
- **Anrede:** Texte in der Verwaltung und in den Einstellungen für Benachrichtigungen folgen dem Forum. `LANGUAGE_USE_INFORMAL_VARIANT` wechselt wie in der Suite zwischen „du“ und „Sie“. Solche Texte gibt der Code mit `getDynamicVariable()` aus, denn `get()` wertet die Bedingung nicht aus. Die Seiten des Staates kommen aus der Bibliothek und duzen immer, auch die Texte des Pakets darauf.
- **Konten:** Wird ein Konto gelöscht, bleiben seine Figuren Teil der Spielwelt und die Spielleitung kann sie neu zuordnen. Beim Zusammenführen gehen sie an das Zielkonto. Die Datenauskunft des Forums nennt Figuren und Mitteilungen.

## Schlüsseldatei

Die privaten Schlüssel des Staates liegen verschlüsselt in der Datenbank. Das Geheimnis dazu steht in `mulink.inc.php` im Hauptordner des Forums, neben `config.inc.php`.

Warum dort:

- Ein Abzug der Datenbank allein genügt nicht, um im Namen des Staates zu unterschreiben. In der Datenbank steht nur ein Prüfwert.
- Ein Ordner außerhalb des Webordners ist auf vielen Webspaces nicht vorhanden oder nicht beschreibbar. Die Datei ist deshalb eine PHP-Datei. Ein Aufruf über das Web liefert eine leere Seite, und der Selbsttest prüft das.
- Sie bekommt dieselben Rechte wie `config.inc.php`. Wer diese lesen kann, hat ohnehin vollen Zugriff auf das Forum.

Was das nicht leistet: Wer Dateien und Datenbank zugleich hat, hat auch die Schlüssel. Dann hilft der Tausch des Betriebsschlüssels mit der Wiederherstellungsdatei.

## Umzug

- **Mit Dateien und Datenbank:** Unter einer neuen Adresse hält das Paket sich an und antwortet mit 503. So treten Original und Kopie nie gleichzeitig als derselbe Staat auf. Ein Betreiber bestätigt den Umzug im ACP, danach erfahren die Partner die neue Adresse.
- **Ohne die Schlüsseldatei:** Das ACP erkennt das und bietet zwei Wege an: die Datei hochladen oder eine Sicherung einspielen.
- **In ein anderes Forum oder in die eigenständige Anwendung:** Die Sicherung unter „Technik“ enthält alles und ist mit einem Kennwort verschlüsselt. Beim Einspielen entsteht ein neues Geheimnis. Aus demselben Forum bleibt jede Figur bei ihrem Konto. Sonst zählt die E-Mail-Adresse, aber nur, wenn das Forum sich Adressen bestätigen lässt. Den Rest ordnet die Spielleitung zu.
- **Große Sicherungen:** `php cli.php` im Hauptordner des Forums kennt `mulink sichern DATEI` und `mulink einspielen DATEI`. Dort gelten weder Zeitgrenze noch Obergrenze für Uploads. Das Konto braucht das Recht „Kann µLink betreiben“.

## Fremde Bibliotheken

WoltLab bringt `paragonie/sodium_compat` und `paragonie/constant_time_encoding` mit, sie werden nicht noch einmal ausgeliefert. `brick/math` steckt in der Suite nur als Abhängigkeit einer anderen Bibliothek. Es kann dort wegfallen oder in einem Plugin in einer anderen Version vorkommen. Der Bau verschiebt die eigene Kopie deshalb nach `MuLink\Vendor\Brick\Math`. Ein eigener Klassenlader kennt nur `MuLink\`.

## Für Entwickler

Eigene Module brauchen keine Änderung am Kern. `examples/woltlab-modul/README.md` zeigt den Weg.

Nur für Prüfstände: `define('MULINK_ALLOW_INSECURE', true);` in `config.inc.php` erlaubt Verbindungen zu privaten Adressen. In einem echten Forum hat das nichts zu suchen.
