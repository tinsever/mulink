# Eigenes Modul als WoltLab-Paket

Dieses Paket ergänzt µLink um Städtepartnerschaften. Es ändert nichts am Kern und dient als Vorlage.

```sh
scripts/build-woltlab.sh --example   # baut dist/com.example.wcf.staedte-1.0.0.tar
```

## Aufbau

| Datei | Aufgabe |
| --- | --- |
| `package.xml` | Verlangt `com.tinsever.wcf.mulink`. Installation und Aktualisierung enthalten dieselben zwei Schritte. |
| `files/lib/bootstrap/com.example.wcf.staedte.php` | Meldet den Ordner mit den Modulen über das Ereignis `ModuleCollecting` an. |
| `files/acp/database/install_com.example.wcf.staedte.php` | Übergibt die Tabellen der Module an das Forum. |
| `files/lib/mulink-modules/com.example.wcf.staedte/staedte/` | Das Modul selbst. |

Das Modul besteht aus `module.json`, den Vorgangsarten in `types/` und einer Klasse in `src/`. Derselbe Ordner läuft auch in der eigenständigen Anwendung.

## In fünf Schritten zum eigenen Modul

1. Ordner kopieren und den Paketnamen überall ersetzen, auch in den Dateinamen unter `bootstrap` und `acp/database`.
2. In `module.json` eine eigene `id` und einen eigenen `namespace` eintragen.
3. Die Vorgangsart in `types/` beschreiben. Eigene Arten heißen `<bereich>:<name>`, etwa `example.staedte:partnership`. Der Teil vor dem Doppelpunkt gehört dir allein.
4. In der Klasse Folgen mit `$this->node->cases()->effect(…)` und Seiten mit `$this->node->ui()->route(…)` anmelden. Braucht das Modul beides nicht, entfällt die Klasse.
5. Bauen, installieren und das Modul im Forum unter „Staat“, „Technik“, „Module“ einschalten.

## Hinweise

- `tables()` beschreibt Tabellen ohne Vorsatz. Im Forum heißen sie `wcf1_mulink_<name>`. Stelle den Namen des Moduls voran.
- Eine Aktualisierung ergänzt Tabellen, Spalten und Indizes von selbst.
- `boot()` läuft auch bei der Installation. Frage dort die Datenbank nicht ab.
- Baut dein Modul auf einem anderen auf, nenne es in `module.json` unter `needs` und dessen Paket in `package.xml`.
- Für genaues Rechnen liegt `brick/math` als `MuLink\Vendor\Brick\Math` bei. Pakete, die `scripts/build-woltlab.sh` baut, schreiben `Brick\Math` und werden beim Bauen angepasst.
- Folgen eines Vorgangs dürfen mehrfach laufen, etwa nach einer Wiederherstellung. `insertIfMissing` macht das einfach.
