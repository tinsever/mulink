"""Darüber hinaus: ein Flug, die Anmeldung beim Partner und der Umzug eines Staates in ein anderes Programm."""
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo

# ---------------------------------------------------------------------------------------------------------------------
title("5. Ein Flug vom Forum nach Brauland")
modul = brau_chef.seite("verwaltung/module/flughafen")
if "Eingeschaltet" not in modul.plain():
    brau_chef.sende(modul, "Einschalten")
for chef, stadt, kuerzel, figur in ((forum_leitung, "Nordhafen", "NOR", "clara.voss@wsc-a.test"), (brau_chef, "Altfeld", "ALF", "otto.brink@sta-a.test")):
    page = chef.sende("behoerden/neu", "Anlegen", {"name": "Flughafen " + stadt})
    page = chef.sende(page, "Vollmacht erteilen", {"holder": figur, "title": "Lotse", "scopes[]": ["*"]})
    ok(f"{stadt} hat einen Lotsen", zeigt(page, "Lotse"), fehler(page))
    form = chef.seite("flughafen/verwaltung")
    page = chef.sende(form, "Eröffnen", {"entity": wert(form, "Eröffnen", "entity", "Flughafen " + stadt), "city": stadt, "code": kuerzel})
    ok(f"{stadt} hat einen Flughafen", zeigt(page, "Der Flughafen ist eröffnet"), fehler(page))
jetzt = datetime.now(ZoneInfo("Europe/Berlin"))
ziele = warte(lambda: (lambda p: p if "vorgaenge/neu/mulink.flughafen" in p.text else None)(mia.seite("flughafen/ziele", staat=kennung[brau])))
ok("das Forum kennt den Flughafen Altfeld", bool(ziele) and zeigt(ziele, "Altfeld"), fehler(mia.seite("flughafen/ziele", staat=kennung[brau])))
page = mia.sende(mia.get(verweis(ziele, "vorgaenge/neu/mulink.flughafen")), "Absenden", {
    "number": "VA 101", "departure": (jetzt + timedelta(hours=1)).strftime("%Y-%m-%dT%H:%M"), "arrival": (jetzt + timedelta(hours=2)).strftime("%Y-%m-%dT%H:%M"),
    "passengers[0][name]": "Olga Reise", "passengers[0][document]": "P-1"})
ok("Clara meldet den Flug an", zeigt(page, "VA 101", "Olga Reise"), fehler(page))
flug = "vorgaenge/" + nummer(page)
abgeglichen(flug, mia, hopfen)
tafel = brau.guest().get("https://sta-a.test/flughafen")
ok("die Anzeigetafel in Brauland zeigt den Flug, aber keine Reisenden", zeigt(tafel, "VA 101") and "Olga Reise" not in tafel.text, fehler(tafel))
hopfen.sende(flug, "Landung genehmigen", {"gate": "B 4"})
mia.sende(flug, "Abflug melden")
abgeglichen(flug, mia, hopfen)
page = hopfen.sende(flug, "Ankunft melden", {"gate": "B 4"})
ok("in Brauland gelandet", zeigt(page, "Gelandet"), fehler(page))
ok("im Forum auch", zeigt(mia.seite(flug), "Gelandet"), fehler(mia.seite(flug)))

# ---------------------------------------------------------------------------------------------------------------------
title("5. Clara meldet sich mit ihrer Figur aus dem Forum in Brauland an")
gast = brau.guest()
seite = gast.get("https://sta-a.test/gast")
antwort = submit(gast, seite, "Weiter zum Heimatstaat", {"address": "clara.voss@wsc-a.test"}, follow=0)
freigabe = mia.get(antwort.location)
ok("das Forum fragt nach der Freigabe", zeigt(freigabe, "sta-a.test", "anderen Figuren bleiben verborgen"), fehler(freigabe))
antwort = submit(mia, freigabe, "Freigeben und anmelden", follow=0)
page = gast.get(antwort.location)
ok("Brauland begrüßt Clara", zeigt(page, "Willkommen, Clara Voss"), fehler(page))
ok("Brauland erfährt weder Konto noch Zweitfigur", "Mia" not in page.plain() and "Nora Feld" not in page.plain())
nochmal = brau.guest().get(antwort.location)
ok("die Rückkehradresse gilt nur in Claras Browser", "Willkommen, Clara Voss" not in nochmal.plain(), fehler(nochmal))

# ---------------------------------------------------------------------------------------------------------------------
title("5. Talmark zieht aus der eigenständigen Anwendung in ein anderes Forum um")
neu = Site("https://wsc-b.test/forum/", True)
neu_chef = neu.login("admin", "admin-Test-2026")
alt = verweis(tanne.seite("vorgaenge", ansicht="alle", stand="alle"), r"vorgaenge/[0-9a-f-]{36}").rstrip("/").split("/")[-1]
beleg = tanne.seite(f"vorgaenge/{alt}/beleg").json()["entries"]
sicherung = tal_chef.sende("verwaltung/sicherung", "Sicherung laden", {"password": "Umzug-ins-Forum", "repeat": "Umzug-ins-Forum", "current": KENNWORT})
page = neu_chef.sende("verwaltung/sicherung", "Einspielen", {"password": "Umzug-ins-Forum", "current": "admin-Test-2026", "sure": "1"}, files={"file": ("talmark.mu", sicherung.body)})
ok("das Forum übernimmt die Sicherung", page.status == 200, fehler(page))
page = tal_chef.sende("verwaltung/umzug", "Speichern", {"status": "moved", "successor": "https://wsc-b.test/forum/"})
ok("die alte Anwendung verweist auf das Forum", zeigt(page, "Partner bekommen Bescheid"), fehler(page))
profil = neu.guest().get(".well-known/mulink.json")
ok("Talmark behält seine Kennung", profil.status == 200 and kennung[tal] in [s["id"] for s in profil.json()["states"]], (profil.status, profil.text[:500]))
ok("Valdoria kennt die neue Adresse", warte(lambda: "wsc-b.test/forum" in forum_chef.seite("verwaltung/partner/" + kennung[tal]).plain()), fehler(forum_chef.seite("verwaltung/partner/" + kennung[tal])))
page = mia.sende("post/neu", "Absenden", {"to": "nils.ahorn@wsc-b.test/forum", "subject": "Willkommen im Forum", "text": "Hat alles geklappt?"})
ok("Clara schreibt an die neue Adresse", zeigt(page, "Die Post ist abgeschickt"), fehler(page))
figur = verweis_mit_text(neu_chef.seite("figuren/alle"), "Nils Ahorn")
page = neu_chef.sende(neu_chef.get(figur), "Konto hinzufügen", {"account": "Ben"})
ok("die Spielleitung gibt Nils sein Konto im Forum", zeigt(page, "Ben"), fehler(page))
ben = neu.login("Ben", "ben-Test-2026")
ok("Nils liest Claras Brief im neuen Forum", warte(lambda: zeigt(ben.seite("post"), "Willkommen im Forum")), fehler(ben.seite("post")))
ok("alte Vorgänge sind mit allen Unterschriften da", ben.seite(f"vorgaenge/{alt}/beleg").json()["entries"] == beleg)
page = ben.sende("post/neu", "Absenden", {"to": "clara.voss@wsc-a.test", "subject": "Alles da", "text": "Sogar die alten Akten."})
ok("Clara bekommt die Antwort", warte(lambda: zeigt(mia.seite("post"), "Alles da")), fehler(mia.seite("post")))
page = tal.guest().get("https://sta-b.test/")
ok("Besucher der alten Adresse finden den Weg", zeigt(page, "Talmark ist umgezogen", "Zur neuen Adresse") and "https://wsc-b.test/forum" in page.text, fehler(page))
page = tanne.sende("post/neu", "Absenden", {"to": "clara.voss@wsc-a.test", "subject": "Von gestern", "text": "Vom alten Server."})
ok("der alte Server verschickt nichts mehr", re.search(r"Talmark ist umgezogen\. [^.]*neue Adresse", page.plain()) is not None and not zeigt(mia.seite("post"), "Von gestern"), fehler(page))
