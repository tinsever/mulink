#!/usr/bin/env python3
"""Prüft beide Foren eines frischen Prüfstands Schritt für Schritt. Läuft im Container von Forum A."""
import base64
import xml.etree.ElementTree

from steps import *

# ---------------------------------------------------------------------------------------------------------------------
title("Einrichtung")
admin_a, admin_b = user(A, "admin"), user(B, "admin")
acp = user(A, "admin", acp=True)
page = acp.get("acp/index.php?mulink-overview/")
ok("Übersicht im ACP nennt den Staat", shows(page, "Republik Valdoria", HOST_A, "Wiederherstellungsdatei für"), page.plain()[-1500:])
recovery = submit(acp, page, "Datei herunterladen")
ok("Wiederherstellungsdatei lässt sich laden", recovery.headers.get("Content-Disposition", "").startswith("attachment") and "valdoria" in recovery.headers.get("Content-Disposition", ""), recovery.headers)
ok("danach verschwindet der Hinweis", "Wiederherstellungsdatei für" not in acp.get("acp/index.php?mulink-overview/").plain())
ok("die Einrichtung ist danach gesperrt", "mulink-overview" in acp.get("acp/index.php?mulink-setup/").url)
ok("Mitglieder kommen nicht ins ACP", Browser(A).get("acp/index.php?mulink-overview/", follow=0).status in (302, 303, 403))
sql("UPDATE wcf1_cronjob SET nextExec = ? WHERE className = ?", 1, "wcf\\system\\cronjob\\MulinkCronjob")
forum("clear")
Browser(A).get("index.php?cronjob-perform/")
ok("der Cronjob läuft", (forum("setting", "last_run") or 0) > time.time() - 60, sql("SELECT * FROM wcf1_cronjob_log ORDER BY cronjobLogID DESC LIMIT 2"))
page = acp.get("acp/index.php?mulink-self-test/")
ok("Selbsttest ohne Beanstandung", shows(page, "Alles in Ordnung"), page.plain()[-2600:])
page = user(B, "admin", acp=True).get("acp/index.php?mulink-self-test/")
ok("Selbsttest im Unterordner", shows(page, "Andere Staaten finden das Profil unter https://wsc-b.test/forum/.well-known/mulink.json"), page.plain()[-2600:])

# ---------------------------------------------------------------------------------------------------------------------
title("Gäste und Suchmaschinen")
guest = Browser(A)
page = guest.get(P)
ok("Startseite ist öffentlich", shows(page, "Republik Valdoria", "Aktuelles"), page.plain()[:600])
ok("Startseite ist für Suchmaschinen frei", "noindex" not in robots(page), robots(page))
page = guest.get(P + "nachrichten/&thema=news.article")
ok("gefilterte Listen sind es nicht", "noindex" in robots(page), robots(page))
page = guest.get(P + "post/", follow=0)
ok("Post verlangt eine Anmeldung", page.status in (302, 303) and "login" in page.location, (page.status, page.location))
page = guest.get(P + "gibt-es-nicht/")
ok("unbekannte Seiten antworten mit 404", page.status == 404, page.status)
ok("und bleiben außerhalb der Suchmaschinen", "noindex" in robots(page), robots(page))
page = guest.get(P + "verwaltung/", follow=5)
back = html.unescape(page.url)
ok("die Anmeldung kennt den Rückweg", "url=" in page.url and "mulink" in urllib.parse.unquote(page.url), back)

# ---------------------------------------------------------------------------------------------------------------------
title("Rechte")
mia, ben, lead = user(A, "Mia"), user(B, "Ben"), user(A, "Leitung")
page = mia.get(P + "verwaltung/")
ok("Mitglieder sehen die Technik nicht", page.status == 403, page.status)
ok("die Spielleitung auch nicht", lead.get(P + "verwaltung/").status == 403)
ok("Mitglieder legen keine Behörden an", mia.get(P + "behoerden/neu/").status == 403)
ok("Betreiber sehen die Technik", shows(admin_a.get(P + "verwaltung/"), "Hintergrundlauf", "Verbundene Staaten"))
page = mia.get(P + "hilfe/")
ok("Mitglieder finden ihre Anleitung", shows(page, "Hilfe für Spieler", "Niemand erfährt, welche Figuren zusammengehören."), page.plain()[-600:])
page = admin_a.get(P + "hilfe/betreiber/")
ok("Betreiber finden ihre Anleitung mit Verweisen", shows(page, "Die ersten sechs Schritte", "Für Spieler") and link(page, "verwaltung/zustellung/"), page.plain()[-600:])
form = mia.get(P + "figuren/neu/")
broken = mia.post(P + "figuren/neu/", {"name": "Ohne Schutz", "t": "falsch"}, token=False)
ok("ohne Sicherheitsschlüssel geschieht nichts", "Ohne Schutz" not in mia.get(P + "figuren/").plain(), broken.status)
page = submit(mia, form, "Anlegen", {"name": "Mia Sommer", "title": "Botschafterin", "description": "Reist gern."})
ok("Figur anlegen", shows(page, "Mia Sommer"), page.plain()[-900:])
page = submit(ben, ben.get(P + "figuren/neu/"), "Anlegen", {"name": "Ben Winter", "title": "Reisender"})
ok("Figur im zweiten Forum", shows(page, "Ben Winter"), page.plain()[-900:])
for name in ("Nora Feld", "Tilda Kern"):
    submit(mia, mia.get(P + "figuren/neu/"), "Anlegen", {"name": name})
page = mia.get(P + "figuren/neu/")
ok("nach drei Figuren ist Schluss", page.status == 403 or "Anlegen" not in [b[2] for f in forms(page) for b in f["buttons"]], page.plain()[-700:])
page = mia.get(P)
page = submit(mia, page, "figur-wechseln", {"figure": choice(page, "figur-wechseln", "figure", "Mia Sommer")})
ok("Figur wechseln", shows(page, "Mia Sommer", "jetzt als Mia Sommer"), page.plain()[-900:])
acting = re.search(r'<a class="mulinkActing".*?</a>', mia.get(P + "vorgaenge/").text, re.S)
ok("die handelnde Figur steht auch außerhalb des Menüs", acting is not None and "Mia Sommer" in acting.group(0), acting and acting.group(0))
page = submit(ben, ben.get(P + "figuren/neu/"), "Anlegen", {"kind": "player", "name": "Ben hinter den Figuren"})
ok("selbst als Spieler auftreten", shows(page, "Ben hinter den Figuren", "Spieler"), page.errors() or page.plain()[-900:])
page = ben.get(P + "vorgaenge/neu/visa.application/")
ok("Spieler stellen keine Anträge", "Absenden" not in [b[2] for f in forms(page) for b in f["buttons"]], page.plain()[-600:])
page = ben.get(P)
submit(ben, page, "figur-wechseln", {"figure": choice(page, "figur-wechseln", "figure", "Ben Winter")})

# ---------------------------------------------------------------------------------------------------------------------
title("Verbindung zwischen beiden Foren")
page = submit(admin_a, admin_a.get(P + "verwaltung/partner/"), "Verbindung anfragen", {"address": HOST_B, "note": "Guten Tag"})
ok("Anfrage abgeschickt", shows(page, "Fürstentum Esterlin", "Angefragt"), page.errors() or page.plain()[-900:])
ok("ein leeres Kürzel entsteht aus dem Namen", Browser(B).raw("GET", "index.php?mulink-api/esterlin/entities").status == 200)
page = admin_b.get(link(admin_b.get(P + "verwaltung/partner/"), "verwaltung/partner/mn_"))
ok("Anfrage im Unterordner angekommen", shows(page, "Republik Valdoria", "Annehmen"), page.plain()[-900:])
page = submit(admin_b, page, "Annehmen")
ok("Verbindung steht", shows(page, "Verbunden seit"), page.plain()[-900:])
ok("Betreiber haben eine Benachrichtigung", shows(admin_b.get("index.php?notification-list/"), "Republik Valdoria möchte sich verbinden"))
Browser(B).get("index.php?cronjob-perform/")
forum("run")

# ---------------------------------------------------------------------------------------------------------------------
title("Ämter, Leistungen und Vorgänge")
page = submit(lead, lead.get(P + "behoerden/neu/"), "Anlegen", {"name": "Außenministerium", "description": "Pflegt die Beziehungen zu anderen Staaten."})
ok("Behörde anlegen", shows(page, "Außenministerium", "Vollmacht erteilen"), page.plain()[-900:])
ministry = page.url
page = submit(lead, page, "Vollmacht erteilen", {"holder": f"mia.sommer@{HOST_A}", "title": "Leiterin der Visastelle", "scopes[]": ["*"]})
ok("Amt besetzen", shows(page, "Mia Sommer", "Leiterin der Visastelle"), page.errors() or page.plain()[-900:])
page = lead.get(link(lead.get(ministry), "aemter/neu"))
page = lead.get(link(page, "vorlage=aussenministerium"))
ok("eine Vorlage füllt das Amt aus", shows(page, "Vorlage: Außenministerium") and re.search(r'value="treaty\.\*"[^>]* checked', page.text) is not None, page.plain()[-900:])
page = submit(lead, page, "aemter/neu")
page = submit(lead, page, "Besetzen", {"holder": f"mia.sommer@{HOST_A}"})
ok("Amt schaffen und besetzen", shows(page, "Leitung des Außenministeriums"), page.errors() or page.plain()[-900:])
page = mia.get(P + "diplomatie/")
ok("ein Hinweis erklärt, was für den Staat fehlt", shows(page, "Darf für den Staat handeln") and "Vertrag vorschlagen" not in page.plain(), page.plain()[-900:])
submit(lead, lead.get(ministry), "Darf für den Staat handeln", {"acts_for_state": "1"})
page = mia.get(P + "diplomatie/")
ok("danach handelt das Ministerium für den Staat", shows(page, "Vertrag vorschlagen") and mia.get(P + "verwaltung/").status == 403, page.plain()[-900:])
page = lead.get(P + "leistungen/bearbeiten/")
page = submit(lead, page, "Speichern", {"type": "visa.application", "institution": choice(page, "Speichern", "institution", "Außenministerium"), "title": "Visum für Besucher", "description": "Für Reisen bis 90 Tage.", "active": "1"})
ok("Leistung anbieten", shows(page, "Visum für Besucher"), page.errors() or page.plain()[-900:])
page = submit(ben, ben.get(P + "vorgaenge/neu/visa.application/"), "Absenden", {"party_authority": f"aussenministerium@{HOST_A}", "purpose": "Besuch des Hafenfests", "arrival": "2027-02-01", "departure": "2027-02-14"})
ok("Visum im anderen Staat beantragen", shows(page, "Besuch des Hafenfests"), page.errors() or page.plain()[-1200:])
visa_ben = page.url
page = mia.get(P + "vorgaenge/")
ok("der Antrag liegt im Ministerium", shows(page, "Besuch des Hafenfests"), page.plain()[-900:])
page = mia.get(link(page, "vorgaenge/[0-9a-z_.-]{8,}"))
ok("Mia darf entscheiden", shows(page, "Visum erteilen"), page.plain()[-1200:])
page = submit(mia, page, "Visum erteilen", {n: v for n, v in {"validFrom": "2027-02-01", "validUntil": "2027-02-28", "from": "2027-02-01", "until": "2027-02-28"}.items() if any("Visum erteilen" in f["text"] and n in f["names"] for f in forms(page))})
ok("Visum erteilen", shows(page, "Erteilt"), page.errors() or page.plain()[-1800:])
page = ben.get(P + "nachweise/")
ok("Ben hat den Nachweis", shows(page, "Visum"), page.plain()[-900:])
ok("Ben hat eine Benachrichtigung zum Vorgang", shows(ben.get("index.php?notification-list/"), "Visum"))

# ---------------------------------------------------------------------------------------------------------------------
title("Post und Benachrichtigungen")
event = sql("SELECT eventID FROM wcf1_user_notification_event WHERE eventName = ? AND objectTypeID = (SELECT objectTypeID FROM wcf1_object_type WHERE objectType = ?)", "mail", "com.tinsever.wcf.mulink.notification")[0]["eventID"]
mia_id = sql("SELECT userID FROM wcf1_user WHERE username = ?", "Mia")[0]["userID"]
page = mia.get("index.php?notification-settings/")
ok("jede Art lässt sich einzeln einstellen", shows(page, "Neue Post an eine", "oder ändert sich", "Weitere Mitteilungen"), page.plain()[-1500:])
for informal, name, post, case, state in ((1, "du", "eine deiner Figuren", "wartet auf dich", "deinen Staat"), (0, "Sie", "eine Ihrer Figuren", "wartet auf Sie", "Ihren Staat")):
    forum("option", "language_use_informal_variant", informal)
    page, overview = mia.get("index.php?notification-settings/"), acp.get("acp/index.php?mulink-overview/")
    ok(f"Anrede „{name}“ wie im Forum eingestellt", shows(page, post, case) and shows(overview, f"Verbindet {state}"), page.plain()[-1500:] + overview.plain()[:900])
    ok("die Seiten des Staates duzen immer", shows(mia.get(P + "vorgaenge/"), "Du handelst als Mia Sommer"))
sql("DELETE FROM wcf1_user_notification_event_to_user WHERE userID = ? AND eventID = ?", mia_id, event)
sql("INSERT INTO wcf1_user_notification_event_to_user (userID, eventID, mailNotificationType) VALUES (?, ?, ?)", mia_id, event, "instant")
forum("option", "mail_send_method", "debugFolder")
page = submit(ben, ben.get(P + "post/neu/"), "Absenden", {"to": f"mia.sommer@{HOST_A}", "subject": "Danke für das Visum", "text": "Liebe Mia,\n\nich freue mich auf <b>Valdoria</b>.\n\nBen"})
ok("Post über die Grenze", shows(page, "Die Post ist abgeschickt"), page.errors() or page.plain()[-900:])
page = mia.get("index.php?notification-list/")
ok("Benachrichtigung im Empfängerforum", shows(page, "Neue Post: Ben Winter", "Danke für das Visum"), page.plain()[-900:])
bell = mia.post("index.php?ajax-proxy/", {"className": "wcf\\data\\user\\notification\\UserNotificationAction", "actionName": "getNotificationData"}, headers=Browser.AJAX)
ok("die Glocke zeigt sie", "Neue Post: Ben Winter" in bell.text or "Neue Post: Ben Winter" in json.dumps(bell.json() if bell.text.startswith("{") else {}, ensure_ascii=False), bell.text[:600])
forum("queue")
mails = subprocess.run(["sh", "-c", "find /srv/www/portal/log /tmp /srv/www/portal/tmp -newermt '-5 minutes' -type f 2>/dev/null | xargs grep -l 'mia@example.test' 2>/dev/null"], capture_output=True, text=True).stdout.split()
content = "".join(open(name, encoding="utf-8", errors="replace").read() for name in mails)
ok("E-Mail zur Benachrichtigung", "Danke" in content, mails)
page = mia.get(link(mia.get(P + "post/"), "post/\\d+"))
ok("Text erscheint ohne Auszeichnung", "&lt;b&gt;Valdoria" in page.text, page.plain()[-900:])
for script in (True, False):
    how = "mit JavaScript" if script else "ohne JavaScript"
    page = submit(mia, mia.get(P + "post/"), "Suchen", {"suche": "Danke"}, script=script)
    ok(f"Suche in der Post, {how}", shows(page, "Danke für das Visum") and "suche=Danke" in page.url, (page.status, page.url, page.plain()[-600:]))
    ok(f"die Adresse der Suche taugt als Lesezeichen, {how}", shows(mia.get(page.url), "Danke für das Visum") and 'value="Danke"' in mia.get(page.url).text)
    page = submit(mia, mia.get(P + "post/"), "Suchen", {"suche": "Kommt nirgends vor"}, script=script)
    ok(f"eine Suche ohne Treffer bleibt leer, {how}", page.status == 200 and "Danke für das Visum" not in page.plain(), page.plain()[-600:])
unread = sql("SELECT COUNT(*) AS n FROM wcf1_user_notification WHERE userID = ? AND eventID = ? AND confirmTime = 0", mia_id, event)[0]["n"]
ok("gelesene Post erledigt die Benachrichtigung", int(unread) == 0, unread)

# ---------------------------------------------------------------------------------------------------------------------
title("Endpunkte")
endpoint = "index.php?mulink-api/valdoria/"
outside = Browser(A)
page = outside.raw("POST", endpoint + "inbox", b"{}", {"Content-Type": "application/json"})
ok("Posteingang ohne Sitzung und Sicherheitsschlüssel", "error" in page.json() and page.status in (400, 422), (page.status, page.text[:300]))
page = outside.raw("POST", endpoint + "inbox", b"{kaputt", {"Content-Type": "application/json"})
ok("fehlerhaftes JSON beantwortet das Protokoll", page.json()["error"]["code"] == "invalid_request", (page.status, page.text[:300]))
ok("Endpunkte setzen keine Sitzung", not any("user_session" in name for name in outside.cookies), outside.cookies)
page = outside.raw("GET", endpoint + "entities")
ok("Teilnehmerverzeichnis", page.status == 200 and page.json().get("entities"), page.text[:200])
page = outside.raw("GET", ".well-known/mulink.json")
ok("Datei für andere Staaten", page.json()["states"][0]["name"] == "Republik Valdoria", page.text[:200])
ok("dasselbe über index.php", outside.raw("GET", "index.php?.well-known/mulink.json").json() == page.json())
ok("die Schlüsseldatei gibt nichts preis", outside.raw("GET", "mulink.inc.php").body == b"")

title("Feeds")
page = guest.get(P + "nachrichten/")
feeds = {kind: html.unescape(url) for kind, url in re.findall(r'<link rel="alternate" type="application/(rss|atom)\+xml"[^>]*href="([^"]*mulink-api[^"]*)"', page.text)}
ok("die Seite nennt ihre Feeds im Kopf", set(feeds) == {"rss", "atom"}, feeds)
for kind, url in feeds.items():
    page = outside.raw("GET", url)
    ok(f"Feed als {kind}", page.status == 200 and kind in page.headers.get("Content-Type", "") and xml.etree.ElementTree.fromstring(page.body).tag.endswith("feed" if kind == "atom" else "rss"), (page.status, page.headers, page.text[:300]))
    ok("unverändert genügt 304", outside.raw("GET", url, headers={"If-None-Match": page.headers.get("ETag", "")}).status == 304, page.headers)

title("Wartungsmodus und erzwungene Anmeldung")
forum("option", "offline", "1")
ok("Gäste sehen den Wartungshinweis", Browser(A).get(P).status == 503)
ok("der Posteingang bleibt offen", outside.raw("POST", endpoint + "inbox", b"{}", {"Content-Type": "application/json"}).status in (400, 422))
ok("das Verzeichnis auch", outside.raw("GET", endpoint + "entities").status == 200)
page = submit(ben, ben.get(P + "post/neu/"), "Absenden", {"to": f"mia.sommer@{HOST_A}", "subject": "Post während der Wartung", "text": "Kommt das an?"})
ok("Post kommt während der Wartung an", int(sql("SELECT COUNT(*) AS n FROM wcf1_mulink_mail WHERE subject = ?", "Post während der Wartung")[0]["n"]) == 1, page.errors())
forum("option", "offline", "0")
forum("option", "force_login", "1")
page = Browser(A).get(P, follow=3)
ok("Gäste müssen sich anmelden", "Anmeldung" in page.plain() and "Aktuelles" not in page.plain(), (page.status, page.url, page.plain()[:300]))
ok("Endpunkte bleiben offen", outside.raw("GET", endpoint + "entities").status == 200 and outside.raw("POST", endpoint + "inbox", b"{}", {"Content-Type": "application/json"}).status in (400, 422))
forum("option", "force_login", "0")

# ---------------------------------------------------------------------------------------------------------------------
title("Freundliche Adressen")
with open(FOLDER + "/.htaccess", "w") as handle:
    handle.write("RewriteEngine On\nRewriteCond %{SCRIPT_FILENAME} !-d\nRewriteCond %{SCRIPT_FILENAME} !-f\nRewriteRule ^(.*)$ index.php?$1 [L,QSA]\n")
forum("option", "url_omit_index_php", "1")
page = guest.get("mulink/nachrichten/")
ok("Seiten ohne index.php", shows(page, "Nachrichten") and "index.php" not in page.url, (page.status, page.url))
ok("Verweise ohne index.php", 'href="https://wsc-a.test/mulink/register/"' in page.text, re.findall(r'href="([^"]*register[^"]*)"', page.text)[:3])
page = guest.get("mulink/nachrichten/?thema=news.article&ansicht=alle")
ok("Parameter kommen an", page.status == 200 and 'value="news.article" selected' in page.text, page.status)
ok("Vorgaben aus der Adresse füllen Formulare", 'value="Hafenfest"' in mia.get("mulink/vorgaenge/neu/visa.application/?purpose=Hafenfest").text)
page = submit(mia, mia.get("mulink/post/neu/"), "Absenden", {"to": f"ben.winter@{HOST_B}", "subject": "Willkommen", "text": "Bis bald."})
ok("Formulare senden an die neue Adresse", shows(page, "Die Post ist abgeschickt"), page.errors() or page.plain()[-600:])
page = Browser(A).get("mulink/verwaltung/", follow=2)
ok("Rückweg zur freundlichen Adresse", "https://wsc-a.test/mulink/verwaltung/" in urllib.parse.unquote(page.url), page.url)
ok("Endpunkte bleiben unter alter Adresse erreichbar", outside.raw("GET", endpoint + "entities").status == 200)
page = guest.get(P + "nachrichten/", follow=0)
ok("alte Adressen gelten weiter", page.status in (200, 301), page.status)
forum("option", "url_omit_index_php", "0")
os.unlink(FOLDER + "/.htaccess")

# ---------------------------------------------------------------------------------------------------------------------
title("Staatsübergreifende Anmeldung")
visitor = Browser(B)
page = submit(visitor, visitor.get(P + "gast/"), "Weiter zum Heimatstaat", {"address": f"mia.sommer@{HOST_A}"}, follow=0)
request = page.location
ok("Gast wird zu seinem Heimatstaat geleitet", request.startswith(A), (page.status, request, page.errors()))
stranger = Browser(A)
page = stranger.get(request, follow=3)
login = html.unescape(page.url)
page = stranger.post(page.url, {"username": "Mia", "password": PASSWORDS["Mia"]}, follow=3)
ok("wer dort nicht angemeldet ist, kommt nach der Anmeldung zurück", shows(page, "Freigeben und anmelden", "Mia Sommer"), (login, page.url, page.plain()[-900:]))
page = submit(stranger, page, "Freigeben und anmelden", {"figure": choice(page, "Freigeben und anmelden", "figure", "Mia Sommer")}, follow=0)
ok("die Freigabe führt zurück zum Gastgeber", page.location.startswith(B) and "code=" in page.location, (page.status, page.location, page.errors(), page.plain()[-600:]))
page = visitor.get(page.location)
ok("Mia ist zu Gast", shows(page, "Willkommen, Mia Sommer", "Zu Gast", "Republik Valdoria"), page.plain()[-900:])
page = submit(visitor, visitor.get(P + "gast/"), "Weiter zum Heimatstaat", {"address": HOST_A}, follow=0)
page = submit(stranger, stranger.get(page.location), "Abbrechen", follow=0)
ok("Abbrechen gibt nichts frei", page.location.startswith(B) and "code=" not in page.location, (page.status, page.location))

# ---------------------------------------------------------------------------------------------------------------------
title("Anwendungen")
page = submit(mia, mia.get(P + "anwendungen/neu/"), "Anschließen", {"name": "Reisebüro", "topics[]": ["case.*"], "scopes[]": []})
key = re.search(r"<textarea[^>]*>([^<]{30,})</textarea>", page.text)
ok("Zugangsschlüssel erzeugen", key is not None and shows(page, "die Schlüssel jetzt"), page.errors() or page.plain()[-900:])
bearer = {"Authorization": "Bearer " + html.unescape(key.group(1)).strip()} if key else {}
page = outside.raw("GET", endpoint + "api&path=me", headers=bearer)
ok("die Anwendung handelt für Mia", page.status == 200 and page.json()["actsFor"][0]["name"] == "Mia Sommer", (page.status, page.text[:400]))
ok("ohne Schlüssel bleibt der Zugang zu", outside.raw("GET", endpoint + "api&path=me").status == 401)
page = outside.raw("GET", endpoint + "api&path=openapi")
ok("die Schnittstelle beschreibt sich selbst", page.status == 200 and page.json()["openapi"].startswith("3.1") and "/cases/{id}" in page.json()["paths"], page.text[:300])
ok("OpenAPI-Programme hängen Angaben mit einem zweiten Fragezeichen an", outside.raw("GET", endpoint + "api&path=/cases?limit=1", headers=bearer).json().get("cases") is not None)
ok("Seite zum Nachschlagen", shows(mia.get(P + "anwendungen/schnittstelle/vorgaenge/"), "curl", "Befugnis"))

title("Programme mit KI")


def mcp(method, params=None, headers=None, version="2026-07-28"):
    """Eine Anfrage nach dem Model Context Protocol, jede für sich."""
    params = {**(params or {}), "_meta": {"io.modelcontextprotocol/protocolVersion": version, "io.modelcontextprotocol/clientCapabilities": {}}}
    named = {"Mcp-Name": params["name"]} if "name" in params else {}
    body = json.dumps({"jsonrpc": "2.0", "id": 1, "method": method, "params": params}).encode()
    return Browser(A).raw("POST", endpoint + "mcp", body, {"Content-Type": "application/json", "Accept": "application/json, text/event-stream", "MCP-Protocol-Version": version, "Mcp-Method": method, **named, **bearer, **(headers or {})})


ok("der Zugang ist zuerst aus", mcp("tools/list").status == 404)
ok("Mitglieder schalten ihn nicht ein", not re.search(r">\s*Einschalten\s*<", mia.get(P + "anwendungen/ki/").text))
page = submit(lead, lead.get(P + "anwendungen/ki/"), "Einschalten")
ok("die Spielleitung schaltet ihn ein", shows(page, "In drei Schritten verbinden") and "mulink-api/valdoria/mcp" in page.text, page.errors() or page.plain()[-900:])
page = mcp("tools/list")
tools = {t["name"]: t for t in page.json().get("result", {}).get("tools", [])}
ok("Werkzeuge nach Befugnissen", "overview" in tools and "mail_send" not in tools and all(t["annotations"]["readOnlyHint"] for t in tools.values()), (page.status, page.text[:300]))
page = mcp("tools/call", {"name": "overview", "arguments": {}})
ok("ein Werkzeug antwortet", "Republik Valdoria" in page.json()["result"]["content"][0]["text"] and page.json()["result"]["isError"] is False, page.text[:400])
ok("Kopf und Inhalt müssen passen", mcp("tools/list", headers={"Mcp-Method": "tools/call"}).json()["error"]["code"] == -32020)
ok("fremde Websites kommen nicht hinein", mcp("tools/list", headers={"Origin": "https://boese.example"}).status == 403)
ok("die eigene schon", mcp("tools/list", headers={"Origin": "https://wsc-a.test"}).status == 200)
page = mcp("tools/list", headers={"Authorization": "Bearer mulink_falsch"})
ok("ohne Schlüssel nicht", page.status == 401 and page.headers.get("WWW-Authenticate") == "Bearer", (page.status, page.headers))
page = outside.raw("GET", endpoint + "mcp", headers=bearer)
ok("es gibt keine offene Verbindung", page.status == 405 and page.headers.get("Allow") == "POST", page.status)
page = outside.raw("POST", endpoint + "mcp", json.dumps({"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {"protocolVersion": "2025-11-25", "capabilities": {}, "clientInfo": {"name": "x", "version": "1"}}}).encode(), {"Content-Type": "application/json", **bearer})
ok("ältere Programme melden sich an", page.json()["result"]["protocolVersion"] == "2025-11-25", page.text[:300])
ok("die Anleitung ist da", shows(mia.get(P + "hilfe/ki/"), "Vorsicht bei fremden Texten"))

# ---------------------------------------------------------------------------------------------------------------------
title("Beispielmodul aus einem eigenen Paket")
town = submit(lead, lead.get(P + "behoerden/neu/"), "Anlegen", {"name": "Stadt Hafenau", "description": "Eine Stadt am Meer."})
council = user(B, "Leitung")
page = submit(council, council.get(P + "behoerden/neu/"), "Anlegen", {"name": "Gemeinde Talheim", "description": "Ein Ort in den Bergen."})
submit(council, page, "Vollmacht erteilen", {"holder": f"ben.winter@{HOST_B}", "title": "Bürgermeister", "scopes[]": ["*"]})
submit(lead, town, "Vollmacht erteilen", {"holder": f"mia.sommer@{HOST_A}", "title": "Bürgermeisterin", "scopes[]": ["*"]})
page = mia.get(P + "vorgaenge/neu/example.staedte:partnership/")
ok("das Modul bringt seine Vorgangsart mit", shows(page, "Partnerschaft vorschlagen", "Anlass"), page.plain()[-900:])
page = submit(mia, page, "Absenden", {"as": choice(page, "Absenden", "as", "Hafenau"), "party_partner": f"gemeinde.talheim@{HOST_B}", "occasion": "Gemeinsame Regatta"})
ok("Partnerschaft vorschlagen", shows(page, "Gemeinsame Regatta", "Vorgeschlagen"), page.errors() or page.plain()[-900:])
page = ben.get(P + "vorgaenge/")
page = submit(ben, ben.get(next(html.unescape(u) for u, n in re.findall(r'href="([^"]*vorgaenge/[0-9a-f][^"]*)"[^>]*>(.*?)</a>', page.text, re.S) if "Regatta" in n)), "Annehmen")
ok("Annehmen im anderen Forum", shows(page, "Besteht"), page.errors() or page.plain()[-900:])
ok("die eigene Seite des Moduls zeigt beide Orte", shows(guest.get(P + "staedte/"), "Stadt Hafenau", "Gemeinde Talheim", "Gemeinsame Regatta"), guest.get(P + "staedte/").plain()[-900:])
ok("auch im anderen Forum", shows(Browser(B).get(P + "staedte/"), "Stadt Hafenau", "Gemeinde Talheim"))

# ---------------------------------------------------------------------------------------------------------------------
title("Eigener Auftritt")
PNG = base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAoAAAAECAIAAAA4WjmaAAAAEUlEQVR4nGMQiVqABzHQUhoAItIqMSxEzgkAAAAASUVORK5CYII=")
ok("Mitglieder ändern den Auftritt nicht", all(mia.get(P + route).status == 403 for route in ("verwaltung/startseite/", "verwaltung/seiten/neu/", "verwaltung/menue/")))
page = submit(admin_a, admin_a.get(P + "verwaltung/seiten/neu/"), "Speichern", {"title": "Geschichte", "body": "# Anfang\n\nAm Anfang war der **Hafen**. <script>alert(1)</script>", "menu": "world", "footer": "1"})
ok("eigene Seite anlegen", shows(page, "Am Anfang war der Hafen", "<script>alert(1)</script>"), page.errors() or page.plain()[-900:])
page = guest.get(P)
ok("sie steht im Menü und am Ende der Seite", page.text.count("seiten/geschichte") == 2 and 'class="mulinkFooter"' in page.text, page.text.count("seiten/geschichte"))
ok("und ist für Besucher lesbar", shows(guest.get(P + "seiten/geschichte/"), "Am Anfang war der Hafen"))
page = submit(admin_a, admin_a.get(P + "verwaltung/startseite/abschnitt/&fuer=guest"), "Speichern", {"title": "Unser Hafen", "text": "Komm vorbei.", "alt": "Blick auf den Hafen", "links[0][title]": "Mehr", "links[0][route]": "seiten/geschichte"}, {"image": ("hafen.png", PNG)})
ok("eigener Abschnitt mit Bild", shows(page, "Unser Hafen"), page.errors() or page.plain()[-900:])
page = guest.get(P)
image = re.search(r'<img[^>]+src="([^"]+)"[^>]*alt="Blick auf den Hafen"', page.text)
ok("Besucher sehen ihn", shows(page, "Unser Hafen", "Komm vorbei.", "Mehr") and image is not None, page.plain()[:900])
picture = guest.get(html.unescape(image.group(1))) if image else page
ok("das Bild kommt als Bild", picture.headers.get("Content-Type") == "image/png" and picture.headers.get("X-Content-Type-Options") == "nosniff", picture.headers)
ok("Angemeldete behalten ihre Übersicht", "Unser Hafen" not in mia.get(P).plain())
page = submit(admin_a, admin_a.get(P + "verwaltung/menue/verweis/"), "Speichern", {"title": "Lexikon", "route": "https://lexikon.example/", "group": "world"})
page = submit(admin_a, admin_a.get(P + "verwaltung/menue/"), "Speichern", {"titel[register]": "Gesetze und Akten"})
page = guest.get(P)
ok("eigener Verweis und eigener Name im Menü", shows(page, "Lexikon", "Gesetze und Akten") and 'href="https://lexikon.example/"' in page.text, page.plain()[:900])

# ---------------------------------------------------------------------------------------------------------------------
title("Wirtschaft und Börse")
if "com.tinsever.wcf.wisim" in {r["package"] for r in sql("SELECT package FROM wcf1_package")}:
    settings = P + "wirtschaft/einstellungen/"
    for label, master, money, code in (("im ersten Forum", lead, "Valdorischer Taler", "VAL"), ("im zweiten Forum", council, "Esterliner Krone", "EST")):
        page = submit(master, master.get(settings), "Tiefe übernehmen", {"preset": "stock"})
        page = submit(master, page, "Alles anlegen", {"name": money, "code": code})
        ok(f"Währung, Zentralbank und Konten {label}", shows(page, "Währung, Zentralbank und Konten sind angelegt"), page.errors() or page.plain()[-900:])
    page = submit(lead, lead.get(P + "boerse/verwaltung/"), "Börse eröffnen")
    ok("Börse eröffnen", shows(page, "Die Börse ist eröffnet", "Alles stimmt überein"), page.errors() or page.plain()[-900:])
    ok("Seite der Börse", shows(guest.get(P + "boerse/"), "Noch wird nichts gehandelt"), guest.get(P + "boerse/").plain()[-600:])
    ok("Verwaltung der Börse", shows(lead.get(P + "boerse/verwaltung/"), "Prüfung der Bestände"))
    ok("Mitglieder verwalten die Börse nicht", mia.get(P + "boerse/verwaltung/").status == 403)
    ok("Depot", mia.get(P + "boerse/depot/").status == 200, mia.get(P + "boerse/depot/").status)
    ok("Auftrag mit Vorgabe aus der Adresse", 'value="BRAU"' in mia.get(P + "vorgaenge/neu/securities.order/&symbol=BRAU").text)
else:
    print("  ohne das Paket WiSim nicht geprüft")

# ---------------------------------------------------------------------------------------------------------------------
title("Konten")
page = acp.get(f"acp/index.php?user-export-gdpr/{mia_id}/", follow=0)
data = page.json() if page.status == 200 else {}
found = json.dumps(data, ensure_ascii=False)
ok("Datenauskunft nennt Figuren und Mitteilungen", "Mia Sommer" in found and "Neue Post: Ben Winter" in found and "Reist gern" not in found, (page.status, found[:600]))
forum("rename", "Mia", "Mia Neu")
ok("nach dem Umbenennen bleibt die Figur zugeordnet", shows(mia.get(P + "figuren/"), "Mia Sommer"))
forum("rename", "Mia Neu", "Mia")
figures = int(sql("SELECT COUNT(*) AS n FROM wcf1_mulink_entity WHERE kind IN (?, ?)", "person", "player")[0]["n"])
forum("create", "Kurzzeit")
short = Browser(A).login("Kurzzeit", "kurz-Test-2026")
submit(short, short.get(P + "figuren/neu/"), "Anlegen", {"name": "Karl Kurz"})
short_id = sql("SELECT userID FROM wcf1_user WHERE username = ?", "Kurzzeit")[0]["userID"]
ok("Figur des neuen Kontos", int(sql("SELECT COUNT(*) AS n FROM wcf1_mulink_controller WHERE account_id = ?", short_id)[0]["n"]) == 1)
forum("delete", "Kurzzeit")
ok("nach dem Löschen ist die Zuordnung weg", int(sql("SELECT COUNT(*) AS n FROM wcf1_mulink_controller WHERE account_id = ?", short_id)[0]["n"]) == 0)
ok("die Figur bleibt", int(sql("SELECT COUNT(*) AS n FROM wcf1_mulink_entity WHERE kind IN (?, ?)", "person", "player")[0]["n"]) == figures + 1)

forum("create", "Zweitkonto")
second = Browser(A).login("Zweitkonto", "kurz-Test-2026")
submit(second, second.get(P + "figuren/neu/"), "Anlegen", {"name": "Zoe Zweig"})
second_id, lead_id, admin_id = (sql("SELECT userID FROM wcf1_user WHERE username = ?", n)[0]["userID"] for n in ("Zweitkonto", "Leitung", "admin"))
kind = sql("SELECT objectTypeID FROM wcf1_object_type WHERE objectType = ? AND definitionID = (SELECT definitionID FROM wcf1_object_type_definition WHERE definitionName = ?)", "com.woltlab.wcf.user", "com.woltlab.wcf.clipboardItem")[0]["objectTypeID"]
for marked in (second_id, lead_id):
    sql("INSERT INTO wcf1_clipboard_item (objectTypeID, userID, objectID) VALUES (?, ?, ?)", kind, admin_id, marked)
page = submit(acp, acp.get("acp/index.php?user-merge/"), "user-merge", {"destinationUserID": str(lead_id)})
everyone = lead.get(P + "figuren/alle/").plain()
ok("die Spielleitung sieht das Konto zu jeder Figur", re.search(r"Nora Feld.{0,80}\bMia\b", everyone) and re.search(r"Zoe Zweig.{0,80}\bLeitung\b", everyone) and re.search(r"Karl Kurz.{0,80}Kein Konto", everyone), everyone[-900:])
ok("Zusammenführen übernimmt die Figuren", shows(lead.get(P + "figuren/"), "Zoe Zweig") and int(sql("SELECT COUNT(*) AS n FROM wcf1_user WHERE userID = ?", second_id)[0]["n"]) == 0, page.errors() or page.plain()[-600:])

# ---------------------------------------------------------------------------------------------------------------------
title("Alle Seiten")
ok("Verweise der Module behalten ihre Parameter", forum("url", "bank/waehrung/kurs?von=VAL@x&in=EST") == A + P + "bank/waehrung/kurs/&von=VAL%40x&in=EST", forum("url", "bank/waehrung/kurs?von=VAL@x&in=EST"))
crawl_all({"Betreiber": admin_a, "Mitglied": mia, "Gast": Browser(A), "Betreiber im Unterordner": admin_b})

# ---------------------------------------------------------------------------------------------------------------------
title("Gleichzeitige Buchungen")
with ThreadPoolExecutor(8) as pool:
    list(pool.map(lambda _: forum("count", 25), range(8)))
total = sql("SELECT value FROM wcf1_mulink_setting WHERE state_id = ? AND name = ?", "", "probe")[0]["value"]
ok("acht Prozesse verlieren keine Buchung", int(total) == 200, total)
sql("DELETE FROM wcf1_mulink_setting WHERE name = ?", "probe")
sql("DELETE FROM wcf1_mulink_lock WHERE name IN (?, ?)", "probe:a", "probe:b")

# ---------------------------------------------------------------------------------------------------------------------
title("Normale Seiten bleiben schnell")
loaded = forum("loaded")
ok("die Bibliothek wird außerhalb der eigenen Seiten nicht geladen", loaded == [], loaded)

# ---------------------------------------------------------------------------------------------------------------------
title("Umzug, Schlüsseldatei und Sicherung")
password = "Hafen-Leuchtturm-42"
page = submit(admin_a, admin_a.get(P + "verwaltung/sicherung/"), "Sicherung laden", {"password": password, "repeat": password, "current": "falsch-falsch"})
ok("ohne das Kennwort des Kontos gibt es keine Sicherung", any("Kennwort deines Kontos" in e for e in page.errors()), page.errors() or page.plain()[-600:])
backup = submit(admin_a, admin_a.get(P + "verwaltung/sicherung/"), "Sicherung laden", {"password": password, "repeat": password, "current": "admin-Test-2026"})
ok("Sicherung laden", backup.body.startswith(b"MuLink-Sicherung"), backup.errors() or backup.plain()[-600:])
forum("setting", "woltlab_address", json.dumps("alt.example"))
page = guest.get(P)
ok("eine Kopie unter anderer Adresse ist angehalten", page.status == 503, page.status)
ok("auch die Endpunkte", outside.raw("GET", endpoint + "entities").status == 503)
page = acp.get("acp/index.php?mulink-overview/")
ok("das ACP erklärt beide Fälle", shows(page, "Umzug oder Kopie?", "alt.example", HOST_A), page.plain()[-900:])
page = submit(acp, page, "Umzug bestätigen")
ok("Umzug bestätigen", shows(page, "Der Umzug ist bestätigt"), page.plain()[-900:])
ok("danach läuft alles weiter", guest.get(P).status == 200)
key = open(FOLDER + "/mulink.inc.php").read()
os.rename(FOLDER + "/mulink.inc.php", "/tmp/schluessel.php")
page = acp.get("acp/index.php?mulink-overview/")
ok("fehlende Schlüsseldatei wird erkannt", shows(page, "Die Schlüsseldatei fehlt"), page.plain()[-900:])
page = submit(acp, acp.get("acp/index.php?mulink-restore/"), "Schlüsseldatei hochladen", {}, {"secretFile": ("mulink.inc.php", b"<?php return '" + b"0" * 64 + b"';")})
ok("eine fremde Datei wird abgelehnt", any("passt nicht" in e for e in page.errors()), page.errors() or page.plain()[-600:])
page = submit(acp, acp.get("acp/index.php?mulink-restore/"), "Schlüsseldatei hochladen", {}, {"secretFile": ("mulink.inc.php", key.encode())})
ok("die richtige stellt alles her", shows(page, "Staat ist zurück") and guest.get(P).status == 200, page.errors() or page.plain()[-600:])
os.unlink(FOLDER + "/mulink.inc.php")
page = submit(acp, acp.get("acp/index.php?mulink-restore/"), "Kennwort der Sicherung", {"password": "falsch-falsch"}, {"backupFile": ("s.mu", backup.body)})
ok("falsches Kennwort", any("Kennwort" in e for e in page.errors()), page.errors())
page = submit(acp, acp.get("acp/index.php?mulink-restore/"), "Kennwort der Sicherung", {"password": password, "sure": "1"}, {"backupFile": ("s.mu", backup.body[:-1])})
ok("eine beschädigte Datei ändert nichts", any("beschädigt" in e for e in page.errors()) and not os.path.exists(FOLDER + "/mulink.inc.php"), page.errors())
page = submit(acp, acp.get("acp/index.php?mulink-restore/"), "Kennwort der Sicherung", {"password": password}, {"backupFile": ("s.mu", backup.body)})
ok("ohne Bestätigung geschieht nichts", any("Bitte bestätig" in e for e in page.errors()), page.errors())
page = submit(acp, acp.get("acp/index.php?mulink-restore/"), "Kennwort der Sicherung", {"password": password, "sure": "1"}, {"backupFile": ("s.mu", backup.body)})
ok("Sicherung mit neuem Schlüssel einspielen", shows(page, "Staat ist zurück"), page.errors() or page.plain()[-900:])
ok("Figuren sind wieder zugeordnet", shows(mia.get(P + "figuren/"), "Mia Sommer"))
page = submit(mia, mia.get(P + "post/neu/"), "Absenden", {"to": f"ben.winter@{HOST_B}", "subject": "Nach der Sicherung", "text": "Alles wieder da."})
ben.get(P + "post/")
ok("der Partner nimmt weiter Post an", shows(ben.get(P + "post/"), "Nach der Sicherung"), page.plain()[-600:])


def console(*lines):
    """Kommandozeile des Forums, angemeldet als Betreiber."""
    command = ["runuser", "-u", "www-data", "--", "php", "cli.php", "--exitOnFail"]
    return subprocess.run(command, input="\n".join(["admin", PASSWORDS["admin"], *lines, ""]), capture_output=True, text=True, cwd=FOLDER)


run = console("mulink sichern /tmp/pruefung.mu", password, "exit")
ok("Sicherung auf der Kommandozeile", run.returncode == 0 and open("/tmp/pruefung.mu", "rb").read(16) == b"MuLink-Sicherung", run.stdout[-600:])
submit(mia, mia.get(P + "post/neu/"), "Absenden", {"to": f"ben.winter@{HOST_B}", "subject": "Nach der zweiten Sicherung", "text": "Das geht verloren."})
run = console("mulink einspielen /tmp/pruefung.mu", "falsch-falsch")
ok("falsches Kennwort auf der Kommandozeile", run.returncode == 1 and "Kennwort passt nicht" in run.stdout, run.stdout[-600:])
run = console("mulink einspielen /tmp/pruefung.mu", password, "nein", "exit")
count = lambda: sql("SELECT COUNT(*) AS n FROM wcf1_mulink_mail WHERE subject = ?", "Nach der zweiten Sicherung")[0]["n"]
ok("ohne Zustimmung geschieht auch dort nichts", run.returncode == 0 and "Es wurde nichts geändert" in run.stdout and int(count()) > 0, run.stdout[-600:])
run = console("mulink einspielen /tmp/pruefung.mu", password, "ja", "exit")
ok("Einspielen auf der Kommandozeile", run.returncode == 0 and "Staat ist zurück" in run.stdout and int(count()) == 0, run.stdout[-600:])
page = mia.get(P + "figuren/")
ok("danach läuft das Forum weiter", shows(page, "Mia Sommer") and int(sql("SELECT COUNT(*) AS n FROM wcf1_mulink_mail WHERE subject = ?", "Nach der Sicherung")[0]["n"]) > 0, page.plain()[-600:])

finish()
