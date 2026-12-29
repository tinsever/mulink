# Installation

Es gibt zwei Wege. Beide können dasselbe.

- **Du hast ein WoltLab-Forum:** Installiere das Paket. Deine Mitglieder nutzen ihre vorhandenen Konten.
- **Du hast kein Forum:** Nimm die eigenständige Anwendung. Sie läuft auf normalem PHP-Webspace.

Programmieren musst du in keinem Fall.

## Voraussetzungen

| | WoltLab | Eigenständig |
| --- | --- | --- |
| PHP | 8.1.2 bis 8.4 | ab 8.1.2, 64 Bit |
| Datenbank | die des Forums: MySQL ab 8.0 oder MariaDB ab 10.5 | keine nötig. MySQL ab 5.7.8 oder MariaDB ab 10.3 gehen auch |
| Software | WoltLab Suite Core ab 6.2.7 | keine |
| Adresse | HTTPS mit gültigem Zertifikat | HTTPS mit gültigem Zertifikat |

Ohne HTTPS können sich andere Staaten nicht mit dir verbinden. Welche Versionen wirklich geprüft sind, steht in [PRUEFEN.md](PRUEFEN.md).

## Was möchtest du machen?

Nach dem Namen fragt die Einrichtung nach deinem Ziel. Du kannst klein anfangen und später mehr dazunehmen.

| Ziel | Das bekommen deine Mitglieder |
| --- | --- |
| **Einfach verbinden** | Bank, Flughafen oder Post, nur was du auswählst. Jedes Mitglied hat sofort ein Konto und kann Geld an Mitglieder und in andere Länder schicken. Anträge, Behörden und Ämter gibt es nicht. |
| **Mit Wirtschaft** | Dazu Firmen, Waren und ein Markt. Du bestimmst, wie viel von selbst läuft. |
| **Ganzer Staat** | Dazu Behörden, Ausweise, Diplomatie und alles Weitere. Hier beginnt die Arbeit erst, dafür kannst du Verwaltung spielen. |

Alle Felder sind mit Vorschlägen gefüllt. Für den ersten Weg genügt es, dreimal weiterzuklicken und die Adresse deines Partners einzugeben.

**Später ändern:** Öffne „Einstellungen“, „Umfang ändern“, beim ganzen Staat „Technik“, „Module“, „Umfang“. Ein größerer Umfang behält alles, was da ist. Ein kleinerer blendet nur aus und löscht nichts.

## Weg 1: WoltLab-Forum

1. Sichere dein Forum.
2. Öffne die Administrationsoberfläche. Wähle „Konfiguration“, „Pakete“, „Paket installieren“, „Paket hochladen“.
3. Lade `com.tinsever.wcf.mulink-….tar` hoch und bestätige die Installation.
4. Öffne in der Administrationsoberfläche „Apps“, „µLink“, „Übersicht“. Gib deinem Staat einen Namen. Das Kürzel entsteht daraus. Prüfe es, denn es lässt sich später nicht ändern.
5. Danach öffnet sich das Forum. Wähle dein Ziel und folge den Schritten.
6. Lade die Wiederherstellungsdatei herunter. Der Knopf steht unter „Einstellungen“ und in der Administrationsoberfläche. Bewahre sie außerhalb des Servers auf.
7. Starte in der Administrationsoberfläche den Selbsttest. Er prüft, ob andere Server dein Forum erreichen, und erklärt, was zu tun ist.
8. Richte bei deinem Anbieter einen Cronjob ein, der jede Minute die Adresse aufruft, die der Selbsttest unter „Hintergrundlauf“ nennt. Ohne ihn stellt das Forum Nachrichten nur zu, wenn jemand eine Seite besucht. In einem gut besuchten Forum genügt das.

Soll nicht jedes Mitglied mitspielen, öffne „Benutzer“, „Benutzergruppen“. Die Rechte stehen jeweils im Abschnitt „µLink“.

| Recht | Wofür |
| --- | --- |
| „Kann Figuren anlegen“ | Mitglieder, die mitspielen dürfen |
| „Gehört zur Spielleitung“ | Personen, die neben den Betreibern alles im Land leiten. Moderatoren bekommen das Recht nicht von selbst. Bis du es einer Gruppe gibst, leiten nur die Betreiber den Staat. |
| „Kann µLink betreiben“ | Betreiber, die Partner, Module, Schlüssel und Sicherungen verwalten |

**Von Version 0.9:** Bis dahin waren Bank und Wirtschaft eigene Pakete. Das neue Paket lässt sich deshalb nicht darüber installieren. Lade zuerst eine Sicherung und die Wiederherstellungsdatei herunter. Deinstalliere dann die alten Pakete, installiere das neue und spiele die Sicherung ein.

**Aktualisieren:** Installiere das neue Paket über das alte. Deine Daten bleiben erhalten.

**Entfernen:** Beim Deinstallieren löscht das Forum alle Daten des Staates. Lade vorher unter „Technik“, „Zustand“, „Sicherung“ eine Sicherung herunter. Schließe den Staat zuerst, damit deine Partner Bescheid wissen.

## Weg 2: Eigenständige Anwendung

1. Entpacke `mulink-standalone-….zip` auf deinem Rechner.
2. Lade den Inhalt des Ordners `mulink` auf deinen Webspace, auch die Datei `.htaccess`. Manche FTP-Programme blenden sie aus.
3. Öffne die Adresse im Browser. Die Seite fragt nach dem Einrichtungscode. Er steht im Namen einer Datei, die jetzt im Ordner `daten` liegt. Heißt sie `einrichtungscode-ab3d-ef5h-jk7m.txt`, ist der Code `ab3d-ef5h-jk7m`. So kann niemand deine Installation übernehmen, der die Adresse vor dir findet.
4. Folge den Schritten: Datenbank, dein Konto, dein Land, Schlüssel. Danach wählst du dein Ziel. Bei der Datenbank kannst du die Vorgabe lassen. Notiere das Kennwort der täglichen Sicherungen. Es gilt für alle Sicherungen, die auf dem Server liegen. Lädst du selbst eine Sicherung herunter, wähle dafür ein eigenes.
5. Lade die Wiederherstellungsdatei herunter. Bewahre sie außerhalb des Servers auf.
6. Richte bei deinem Anbieter den Cronjob ein. Unter „Einstellungen“ führt ein Hinweis zur passenden Seite. Er stellt Nachrichten zu und erledigt Fristen. Ohne ihn geschieht das nur, wenn jemand die Seite besucht.

**Aktualisieren:** Unter „Technik“, „Server“ lädst du die neue ZIP-Datei hoch. Die Anwendung sichert vorher deine Daten. Klappt etwas nicht, stellt sie den alten Stand wieder her. Per FTP geht es auch: Überschreibe alle Dateien und lass den Ordner `daten` unberührt.

**Unterordner:** Liegt die Anwendung unter `example.org/staat`, gehört der Unterordner zur Adresse deines Staates. Das funktioniert. Eine eigene Domain oder Subdomain ist aber schöner und lässt sich leichter umziehen.

**nginx:** Eine Beispielkonfiguration liegt bei. Der Selbsttest prüft, ob geschützte Ordner wirklich gesperrt sind.

## Auf dem eigenen Rechner ausprobieren

Dafür brauchst du nur PHP ab 8.1.2, keinen Webspace und kein HTTPS. Öffne im entpackten Ordner `mulink` eine Kommandozeile:

```sh
php bin/console einrichten --adresse=http://127.0.0.1:8000 --staat="Republik Lindholm" --kuerzel=lindholm --unsicher
php bin/console server --port=8000
```

1. Der erste Befehl richtet einen ganzen Staat ein, mit `--umfang=einfach` nur Bank und Flughafen. Er nennt das Kennwort des Kontos „Betreiber“ und das der Sicherungen. Notiere beide.
2. Der zweite startet einen Testserver. Öffne `http://127.0.0.1:8000` und melde dich an. Strg+C beendet ihn.
3. Der Testserver hat keinen Cronjob. Post, Meldungen an Programme und Fristen erledigst du in einem zweiten Fenster mit `php bin/console lauf`.

Benutze im Browser genau die Adresse aus dem ersten Befehl, also nicht `localhost`.

`--unsicher` erlaubt Adressen mit `http://` und Adressen auf deinem Rechner. Ohne die Angabe kann sich dein Staat hier nicht mit anderen verbinden, und Programme bekommen keine Meldungen an `http://127.0.0.1`. Du kannst die Anwendung auch im Browser einrichten, wie oben beschrieben. Setze dann in `daten/config.php` den Eintrag `allow_insecure` auf `true`. Auf einem Server im Internet muss er immer `false` sein.

**Zwei Staaten zum Verbinden:** Richte einen zweiten ein. Hänge an beide Befehle einen eigenen Datenordner an, etwa `--daten=../staat2`, und nimm einen anderen Port. Gib dann unter „Technik“, „Partner“ die Adresse ohne `http://` ein, zum Beispiel `127.0.0.1:8001`.

## Hinter einem Vorschaltserver

Dieser Abschnitt gilt, wenn Besucher deinen Server über einen anderen erreichen, etwa Traefik, Pangolin, Cloudflare, einen Tunnel oder einen eigenen nginx. Sonst überspringe ihn.

Ohne die folgende Einstellung haben für deinen Server alle Besucher dieselbe Adresse. Dann bremst ein einzelner mit vielen Anfragen oder falschen Kennwörtern alle anderen. Der Selbsttest der eigenständigen Anwendung warnt dich davor.

**Eigenständige Anwendung:**

1. Öffne „Technik“, „Server“ und dort den Abschnitt „Vorschaltserver“.
2. Trage die Adresse oder das Netz deines Vorschaltservers ein, eine Angabe je Zeile. Kommt die Anfrage von einer unbekannten Adresse, nennt die Seite sie dir. Laufen beide in Docker, ist es meist ein Netz wie `172.18.0.0/16`.
3. Speichere. Danach steht unter „Deine Adresse aus Sicht dieses Servers“ deine eigene Adresse. Steht dort weiter eine andere, trage auch diesen Vorschaltserver ein.

Trage nur Server ein, die dir gehören oder denen du vertraust. Wer dort steht, bestimmt, welche Adresse ein Besucher hat. Der Vorschaltserver muss die Köpfe `X-Forwarded-For` und `X-Forwarded-Proto` selbst setzen. Traefik und Pangolin tun das von sich aus. Bei Cloudflare trägst du die Netze ein, die Cloudflare veröffentlicht.

Hast du dich dabei ausgesperrt, ändere in `daten/config.php` den Eintrag `trusted_proxies`. Eine leere Liste schaltet die Einstellung ab.

**WoltLab-Forum:** µLink übernimmt die Adresse des Besuchers so, wie das Forum sie kennt. WoltLab wertet `X-Forwarded-For` nicht aus. Die richtige Adresse muss deshalb der Webserver des Forums einsetzen. Das hilft auch dem Forum selbst, etwa bei Sperren nach IP-Adresse. Ersetze `172.18.0.0/16` durch das Netz deines Vorschaltservers.

Für Apache mit dem Modul `remoteip`:

```apache
RemoteIPHeader X-Forwarded-For
RemoteIPInternalProxy 172.18.0.0/16
```

Für nginx:

```nginx
set_real_ip_from 172.18.0.0/16;
real_ip_header X-Forwarded-For;
real_ip_recursive on;
```

HTTPS erkennt WoltLab am Kopf `X-Forwarded-Proto`. Ob die Adressen stimmen, siehst du in der Administrationsoberfläche an den Sitzungen und im Protokoll des Webservers: Dort muss deine eigene Adresse stehen.

Sorge in beiden Fällen dafür, dass dein Server nur über den Vorschaltserver erreichbar ist.

## Grenzen gegen Überlastung

Jedes Konto darf nur begrenzt viel anlegen und verschicken. So kann kein einzelnes Konto deinen Server füllen oder deine Partner mit Post überhäufen. Du änderst alles unter „Technik“, „Grundeinstellungen“, „Grenzen“. Ein leeres Feld heißt: keine Grenze.

| Vorgabe | Für alle | Für neue Konten |
| --- | --- | --- |
| Post je Stunde | 60 | 20 |
| Empfänger je Tag | 500 | 100 |
| Beiträge je Tag | 20 | 5 |
| Vorgänge und Schritte je Tag | 500, in der Wirtschaft 5.000 | 100, in der Wirtschaft 1.000 |
| Aktive Figuren | 10 | 3 |
| Neue Figuren und Firmen je Tag | 10 | 6 |
| Anwendungen | 10 | 3 |
| Anhänge je Tag | 100 | 20 |
| Speicherplatz je Tag | 50 MB | 10 MB |
| Speicherplatz in 30 Tagen | 300 MB | 40 MB |
| Neue Waren je Tag, mit dem Modul Wirtschaft | 50 | 10 |

Ein Konto gilt sieben Tage lang als neu. Alle Figuren und Anwendungen eines Kontos zählen zusammen. Behörden, der Staat und die Automatik haben keine Grenze. Wer an eine Grenze stößt, erfährt, wann es weitergeht.

Auf derselben Seite steht, wie viele Abrufe bei anderen Servern gleichzeitig laufen dürfen. Vorgabe sind sechs. Jeder davon belegt einen PHP-Prozess, bis der andere Server antwortet. Erlaube höchstens die Hälfte der PHP-Prozesse deines Servers.

## Der erste Partner

1. Frage den anderen Betreiber nach der Adresse seines Staates.
2. Öffne „Einstellungen“, beim ganzen Staat „Technik“, „Partner“, und gib die Adresse ein. Prüfe sie genau, die Anfrage geht sofort ab.
3. Der andere Betreiber nimmt die Anfrage an.

Beide Seiten dürfen verschiedene Software benutzen. Ein Forum und eine eigenständige Anwendung verbinden sich genauso wie zwei Foren.

## Was dein Staat schon hat

Du musst nicht alles nutzen. Beim ganzen Staat schaltest du unter „Technik“, „Module“, „Bereiche“ einzelne Teile aus. Hat dein Staat schon ein Bürgerportal, bleibt es führend und lässt sich verbinden: [Ein vorhandenes Portal anschließen](ANSCHLIESSEN.md).

## Von einem Weg zum anderen wechseln

Ein Staat kann vom Forum in die eigenständige Anwendung umziehen und umgekehrt.

1. Lade am alten Ort eine Sicherung herunter: „Technik“, „Zustand“, „Sicherung“.
2. Installiere am neuen Ort und wähle dort, eine Sicherung einzuspielen.
3. Öffne am alten Ort „Technik“, „Zustand“, „Umzug und Ende“. Wähle „Umgezogen“ und nenne die neue Adresse.

Ist die Datei zu groß zum Hochladen, hilft der nächste Abschnitt.

Der Staat behält Kennung, Partner, Vorgänge und Nachweise. In der eigenständigen Anwendung kommen auch die Konten mit. Im Forum finden Figuren ihre Konten über die E-Mail-Adresse, aber nur, wenn das Forum sich Adressen bei der Registrierung bestätigen lässt. Sonst könnte sich jemand vor dem Umzug mit einer fremden Adresse anmelden und deren Figuren bekommen. Den Rest ordnet die Spielleitung zu.

## Große Sicherungen

Sichern und Einspielen brauchen immer gleich viel Arbeitsspeicher, egal wie groß deine Datenbank ist. 128 MB genügen. Dateien im früheren Format bleiben lesbar. Nur sie müssen beim Einspielen einmal ganz in den Arbeitsspeicher. Dafür braucht PHP zusätzlich etwa das Doppelte der Dateigröße.

Es bleiben zwei Grenzen des Servers: die Größe hochgeladener Dateien (`upload_max_filesize`, `post_max_size`) und die Laufzeit einer Anfrage. Auf der Kommandozeile gelten beide nicht. Kopiere die Datei dafür auf den Server, am besten außerhalb des Webordners. Arbeite als der Benutzer, dem die Dateien der Anwendung gehören.

**Eigenständige Anwendung**, im Ordner der Anwendung:

```sh
php bin/console sicherung --ziel=/pfad/zur/sicherung.mu --kennwort=…
php bin/console einspielen --datei=/pfad/zur/sicherung.mu --kennwort=…
```

**Forum**, im Hauptordner des Forums:

1. Starte `php cli.php`.
2. Melde dich mit einem Konto an, das µLink betreiben darf.
3. Gib `mulink sichern /pfad/zur/sicherung.mu` oder `mulink einspielen /pfad/zur/sicherung.mu` ein. Das Forum fragt nach dem Kennwort der Sicherung. Vor dem Einspielen fragt es noch einmal nach.
4. Beende die Kommandozeile mit `exit`.

Lösche die Datei danach vom Server.

**Ohne Kommandozeile:** In der eigenständigen Anwendung legst du die Datei per FTP in den Ordner `daten/sicherungen`. Spiele sie dann unter „Technik“, „Server“, „Sicherungsplan“ ein. Dabei entfällt die Grenze für die Größe. Im Forum bittest du deinen Anbieter, beide Grenzen zu erhöhen.

Bricht der Webserver ab, arbeitet PHP meist weiter. Warte einige Minuten und sieh unter „Technik“, „Zustand“ nach. Dort steht, ob die Sicherung eingespielt ist. Wenn nicht, sind deine bisherigen Daten unverändert.

Ältere Fassungen der Anwendung können neue Sicherungen nicht lesen. Aktualisiere am neuen Ort zuerst die Anwendung.

## Wenn etwas nicht geht

| Problem | Lösung |
| --- | --- |
| Andere finden deinen Staat nicht | Starte den Selbsttest. Meist ist `/.well-known/mulink.json` gesperrt oder HTTPS fehlt. |
| Post bleibt liegen | Der Cronjob läuft nicht oder der Partner ist nicht erreichbar. „Technik“, „Zustand“ zeigt, ob der Hintergrundlauf arbeitet. „Technik“, „Partner“, „Zustellung“ nennt den Grund für jede Nachricht. |
| „Der Schlüssel ist unbekannt“ | Die andere Seite hat ein altes Profil. Öffne unter „Technik“, „Partner“ den Staat und wähle „Jetzt prüfen und abgleichen“. |
| Die Sicherung ist zu groß oder das Einspielen bricht ab | Nutze die Kommandozeile, siehe „Große Sicherungen“. |
| „Zu viele Versuche“ bei der Anmeldung | In der eigenständigen Anwendung bremsen falsche Kennwörter zuerst die Adresse, von der sie kommen. Bei sehr vielen Fehlversuchen aus dem ganzen Netz hilft ein Browser, in dem du dich schon einmal angemeldet hast, oder ein neues Kennwort über „Kennwort vergessen“. Betrifft es viele zugleich, lies „Hinter einem Vorschaltserver“. |
| Ein Programm bekommt keine Meldungen mehr | Antwortet es zehnmal hintereinander zu langsam, ruht die Zustellung. Öffne die Anwendung unter „Technik“, „Module“, „Anwendungen“ und wähle „Zustellung wieder aufnehmen“. |
| Alle Daten sind weg | Spiele eine Sicherung ein. Ohne Sicherung holst du mit der Wiederherstellungsdatei wenigstens Kennung und Schlüssel zurück. |
