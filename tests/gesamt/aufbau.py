"""Aufbau: drei Staaten auf drei Servern. Läuft der Prüfstand schon, melden sich nur alle wieder an."""
import base64
import pathlib
import subprocess
from concurrent.futures import ThreadPoolExecutor

from seiten import *

forum = Site("https://wsc-a.test/", True)
brau = Site("https://sta-a.test/", False)
tal = Site("https://sta-b.test/", False)
KENNWORT = "Leuchtturm-Hafen-7"


def konfiguration(site, name):
    """Liest einen Wert aus der Konfigurationsdatei, so wie ein Betreiber mit FTP-Zugang."""
    return subprocess.run(["php", "-r", f"define('MULINK', 1); echo (require '{datenordner(site)}/config.php')['{name}'];"], capture_output=True, text=True).stdout


def datenordner(site):
    return "/srv/sta-a/mulink/daten" if site is brau else "/srv/sta-b/mulink/daten"


def einrichten(site, name, handle, driver, modules):
    """Die Schritte der Einrichtung im Browser."""
    v = Visitor(site)
    # Der Einrichtungscode steht im Namen einer Datei, die erst beim ersten Aufruf entsteht.
    page = v.seite("")
    ok(f"{name}: ohne Code beginnt niemand", "stimmt nicht mit dem Namen der Datei überein" in v.sende(page, "Beginnen", {"code": "ab3d-ef5h-jk7m"}).plain())
    code = next(pathlib.Path(datenordner(site)).glob("einrichtungscode-*.txt")).stem.removeprefix("einrichtungscode-")
    page = v.sende(page, "Beginnen", {"code": code})
    fields = {"driver": driver}
    if driver == "mysql":
        fields |= {"host": "sta-db", "dbname": "staat", "user": "root", "dbpassword": "fixture"}
    page = v.sende(page, "Prüfen und weiter", fields)
    page = v.sende(page, "Weiter", {"name": "Leitung", "email": "leitung@example.org", "password": KENNWORT, "repeat": KENNWORT})
    page = v.sende(page, "Staat gründen", {"name": name, "handle": handle, "description": f"{name} ist erfunden.", "modules[]": modules})
    ok(f"{name}: Schlüssel und Kennwort zum Aufbewahren", zeigt(page, "Zwei Dinge für "), fehler(page))
    recovery = v.get(verweis_mit_text(page, "Datei herunterladen"))
    ok(f"{name}: Wiederherstellungsdatei", recovery.json().get("kind") == "recovery", recovery.text[:200])
    page = v.sende(page, "Einrichtung abschließen", {"sure": "1"})
    ok(f"{name} ist eingerichtet", zeigt(page, "Staat ist eingerichtet"), fehler(page))
    return v


def konto(site, chef, name, figures):
    """Betreiber legt ein Konto an, die Person setzt ihr Kennwort und legt Figuren an."""
    page = chef.sende("verwaltung/konten/neu", "Anlegen", {"name": name, "email": f"{name.lower()}@example.org"})
    link = re.search(r"https://[^\s\"<]*kennwort/neu/[^\s\"<]+", page.text)
    person = Visitor(site)
    page = person.sende(person.get(html.unescape(link.group(0))), "Kennwort speichern", {"password": KENNWORT, "repeat": KENNWORT})
    person = site.login(name, KENNWORT)
    for figure in figures:
        page = person.sende("figuren/neu", "Anlegen", {"name": figure})
        ok(f"{figure} spielt mit", zeigt(page, figure), fehler(page))
    person.handelt_als(figures[0])
    return person


def klartext(value):
    """Löst alle unterschriebenen Umschläge in einem Mitschnitt auf, auch verschachtelte."""
    parts = [value]
    for match in re.findall(r"[A-Za-z0-9_-]{20,}\.([A-Za-z0-9_-]{20,})\.[A-Za-z0-9_-]{20,}", value):
        try:
            parts.append(klartext(base64.urlsafe_b64decode(match + "=" * (-len(match) % 4)).decode("utf-8")))
        except (ValueError, UnicodeDecodeError):
            pass
    return "\n".join(parts)


def verbinden(von, nach, name, eigener):
    page = von.sende("verwaltung/partner", "Verbindung anfragen", {"address": nach.site.host, "note": "Guten Tag"})
    page = nach.sende(nach.get(verweis_mit_text(nach.seite("verwaltung/partner"), eigener)), "Annehmen")
    ok(f"{eigener} und {name} sind verbunden", zeigt(page, "Verbunden seit"), fehler(page))


def betrag(page, vor, nach=""):
    """Geldbetrag auf einer Seite als Zahl, zum Beispiel betrag(page, "Kontostand")."""
    match = re.search(re.escape(vor) + r"\s*([−-]?[\d.]+(?:,\d+)?)" + nach, page.plain())
    return None if match is None else float(match.group(1).replace("−", "-").replace(".", "").replace(",", "."))


def wert(page, form, feld, text):
    return choice(page, form, feld, text)


def konto_von(besucher, inhaber):
    """Nummer des Kontos aus der Kontenliste."""
    text = besucher.seite("bank/konten").text
    match = re.search(r"bank/konten/([A-Z0-9]+)/?\"[^>]*>(?:(?!</tr>|</li>).)*?" + inhaber, text, re.S)
    if not match:
        raise SystemExit(f"Kein Konto von {inhaber}: {Response(200, {}, text.encode(), '').plain()[-900:]}")
    return match.group(1)


def warte(fertig, sekunden=20):
    """Gibt den Cronjobs aller Staaten Zeit, bis eine Bedingung gilt."""
    ende = time.time() + sekunden
    while not (result := fertig()) and time.time() < ende:
        time.sleep(0.5)
    return result


def abgeglichen(vorgang, *personen):
    """Wartet, bis alle Beteiligten dieselben Einträge haben. Der Protokollführer stellt sie den anderen vielleicht erst mit dem Cronjob zu."""
    def gleich():
        belege = [person.seite(f"vorgaenge/{vorgang.split('/')[-1]}/beleg") for person in personen]
        return all(b.status == 200 for b in belege) and len({json.dumps(b.json()["entries"]) for b in belege}) == 1

    return warte(gleich)


def nachsenden(chef):
    """Der Betreiber sieht liegengebliebene Nachrichten und schickt sie sofort neu, statt zu warten."""
    for _ in range(12):
        page = chef.seite("verwaltung/zustellung")
        if "Alles zugestellt." in page.plain():
            return True
        chef.sende(chef.get(verweis(page, r"verwaltung/zustellung/\d+")), "Neu versenden")
    return False


def nummer(page):
    """Kennung eines Vorgangs aus der Adresse seiner Seite. Sie ist in allen Staaten gleich."""
    return re.search(r"(?:vorgaenge|bestellungen|rechnungen)/([0-9a-zA-Z_.-]{20,})", page.url).group(1)


# ---------------------------------------------------------------------------------------------------------------------
title("Aufbau")
if konfiguration(brau, "installed_at") == "":
    with ThreadPoolExecutor(2) as pool:
        first = pool.submit(einrichten, brau, "Freistaat Brauland", "brauland", "sqlite", ["wisim", "boerse"])
        second = pool.submit(einrichten, tal, "Talmark", "talmark", "mysql", [])
        brau_chef, tal_chef = first.result(), second.result()
    # Der Prüfstand liegt in einem privaten Netz. Echte Installationen lassen solche Adressen nicht zu.
    for folder in ("sta-a", "sta-b"):
        file = f"/srv/{folder}/mulink/daten/config.php"
        content = open(file).read()
        assert "'allow_insecure' => false" in content
        open(file, "w").write(content.replace("'allow_insecure' => false", "'allow_insecure' => true"))
    hopfen = konto(brau, brau_chef, "Hopfen", ["Otto Brink", "Greta Mohn"])
    tanne = konto(tal, tal_chef, "Tanne", ["Nils Ahorn"])
    mia = forum.login("Mia", "mia-Test-2026")
    for figure in ("Clara Voss", "Nora Feld"):
        page = mia.sende("figuren/neu", "Anlegen", {"name": figure})
        ok(f"{figure} spielt mit", zeigt(page, figure), fehler(page))
else:
    brau_chef, tal_chef = brau.login("Leitung", KENNWORT), tal.login("Leitung", KENNWORT)
    hopfen, tanne, mia = brau.login("Hopfen", KENNWORT), tal.login("Tanne", KENNWORT), forum.login("Mia", "mia-Test-2026")
    hopfen.handelt_als("Otto Brink")
forum_chef, forum_leitung = forum.login("admin", "admin-Test-2026"), forum.login("Leitung", "leitung-Test-2026")
mia.handelt_als("Clara Voss")
leitung()
kennung = {}
for site in (forum, brau, tal):
    kennung[site] = site.guest().get(".well-known/mulink.json").json()["states"][0]["id"]
