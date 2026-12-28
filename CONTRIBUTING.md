# Mitmachen

Danke, dass du helfen willst. Deutsch und Englisch sind beide in Ordnung.

## Fehler und Ideen

Öffne ein Issue. Bei Fehlern helfen: was du getan hast, was passiert ist, was du erwartet hast, dazu die Version und ob du das Forum oder die eigenständige Anwendung nutzt. Veröffentliche keine Schlüssel, Kennwörter oder Sicherungen.

Sicherheitslücken meldest du bitte nicht im Issue, sondern wie in [SECURITY.md](SECURITY.md) beschrieben.

## Änderungen am Programm

1. Beschreibe größere Vorhaben zuerst in einem Issue. So baust du nichts, was am Ende nicht passt.
2. Lies [ARCHITEKTUR.md](docs/ARCHITEKTUR.md) oder für Module [ENTWICKLER.md](docs/ENTWICKLER.md).
3. Schreibe einen Test, der ohne deine Änderung scheitert.
4. Führe die Prüfungen ohne Docker aus [PRUEFEN.md](docs/PRUEFEN.md) aus.
5. Öffne einen Pull Request und erkläre kurz, was sich für Spieler, Betreiber oder andere Staaten ändert.

Texte in der Oberfläche sind deutsch, kurz und duzen. Bezeichner im Code sind englisch, Kommentare deutsch.

Vieles braucht keine Änderung am Kern: Module und angeschlossene Programme kannst du im eigenen Repository pflegen.

## Änderungen am Protokoll

Der Ordner `spec/` ist der Vertrag zwischen allen Staaten, auch solchen mit eigener Software. Darum gilt hier mehr Vorsicht:

- Jede Änderung beginnt mit einem Issue.
- Alte Fassungen müssen weiter funktionieren. Neues ist freiwillig, und das Profil nennt es als Fähigkeit.
- Zu jeder Änderung gehören Schema, Beispiele und eine Prüfung im Kompatibilitätstest.

## Lizenz deines Beitrags

Mit deinem Beitrag stellst du Programme unter die [MIT-Lizenz](LICENSE) und Inhalte in `spec/` unter [CC0 1.0](spec/LICENSE). Trage nur bei, was du weitergeben darfst.
