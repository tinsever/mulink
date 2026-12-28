#!/usr/bin/env python3
"""Aktualisierung, Deinstallation und Bank ohne WiSim in Forum A, nach check.py und mit dessen Daten.

Aufruf im Container: lifecycle.py ORDNER_MIT_NEUEN_PAKETEN VERSION
"""
import glob

from steps import *

new, version = sys.argv[1], sys.argv[2]
CORE, BANK, WISIM = "com.tinsever.wcf.mulink", "com.tinsever.wcf.mulink.bank", "com.tinsever.wcf.wisim"
OURS = [CORE, BANK, WISIM, "com.example.wcf.staedte"]


def column(statement, *values):
    return [next(iter(row.values())) for row in sql(statement, *values)]


def tables():
    return sorted(column("SHOW TABLES LIKE 'wcf1_mulink%'"))


def shape():
    """Spalten und Indizes aller Tabellen von µLink."""
    result = set()
    for table in tables():
        result |= {(table, "Spalte", r["Field"], r["Type"], r["Null"], str(r["Default"])) for r in sql(f"SHOW COLUMNS FROM {table}")}
        result |= {(table, "Index", r["Key_name"], r["Seq_in_index"], r["Column_name"], r["Non_unique"]) for r in sql(f"SHOW INDEX FROM {table}")}
    return result


def packages():
    return {r["package"]: r for r in sql("SELECT packageID, package, packageVersion FROM wcf1_package")}


def traces(package_ids):
    """Alles, was die Pakete außerhalb ihrer eigenen Tabellen angelegt haben."""
    marks = ", ".join("?" * len(package_ids))
    found = {}
    for row in sql("SELECT DISTINCT TABLE_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'packageID' AND TABLE_NAME LIKE 'wcf1_%'"):
        count = int(sql(f"SELECT COUNT(*) AS n FROM {row['name']} WHERE packageID IN ({marks})", *package_ids)[0]["n"])
        if count:
            found[row["name"]] = count
    return found


admin = user(A, "admin", acp=True)
installed = [p for p in OURS if p in packages()]

# ---------------------------------------------------------------------------------------------------------------------
title("Aktualisierung mit älterem Aufbau und vorhandenen Daten")
expected = shape()
# So sähe eine Datenbank aus, die eine frühere Version angelegt hat: ohne eine Tabelle, zwei Spalten und einen Index.
wisim = [
    ("wcf1_mulink_boerse_payout", "", "", "DROP TABLE wcf1_mulink_boerse_payout"),
    ("wcf1_mulink_bank_account", "credit_limit", "", "ALTER TABLE wcf1_mulink_bank_account DROP COLUMN credit_limit"),
]
old = [
    ("wcf1_mulink_withdrawn_step", "", "", "DROP TABLE wcf1_mulink_withdrawn_step"),
    ("wcf1_mulink_mandate", "note", "", "ALTER TABLE wcf1_mulink_mandate DROP COLUMN note"),
    ("wcf1_mulink_service", "sort", "", "ALTER TABLE wcf1_mulink_service DROP COLUMN sort"),
    ("wcf1_mulink_mail", "", "i_state_id_mail_id", "ALTER TABLE wcf1_mulink_mail DROP INDEX i_state_id_mail_id"),
]
for table, field, index, statement in old + (wisim if WISIM in installed else []):
    sql(statement)
    if field == "" and index == "":
        sql("DELETE FROM wcf1_package_installation_sql_log WHERE sqlTable = ?", table)
    else:
        sql("DELETE FROM wcf1_package_installation_sql_log WHERE sqlTable = ? AND sqlColumn = ? AND sqlIndex = ?", table, field, index)
ok("der ältere Aufbau fehlt wirklich", len(expected - shape()) >= 5)
counted = ["entity", "controller", "case", "case_entry", "mail", "mandate", "credential", "service", "peer", "state_key"]
if WISIM in installed:
    counted += ["bank_account", "bank_currency", "bank_entry", "boerse_venue"]
before = {t: int(sql(f"SELECT COUNT(*) AS n FROM wcf1_mulink_{t}")[0]["n"]) for t in counted}
ok("es gibt Daten", all(before.values()), before)
secret = open(FOLDER + "/mulink.inc.php").read()
sql("UPDATE wcf1_option SET optionValue = ? WHERE optionName = ?", "33", "mulink_run_seconds")

for package in installed:
    install_package(admin, glob.glob(f"{new}/{package}-*.tar")[0], False)
now = packages()
ok("alle Pakete tragen die neue Version", all(now[p]["packageVersion"] == version for p in installed), now)
ok("der Aufbau ist vollständig", shape() == expected, sorted(map(str, expected ^ shape()))[:12])
after = {t: int(sql(f"SELECT COUNT(*) AS n FROM wcf1_mulink_{t}")[0]["n"]) for t in counted}
ok("alle Daten sind da", after == before, (before, after))
ok("die Schlüsseldatei ist unverändert", open(FOLDER + "/mulink.inc.php").read() == secret)
ok("Einstellungen bleiben", column("SELECT optionValue FROM wcf1_option WHERE optionName = ?", "mulink_run_seconds") == ["33"])
Browser(A).get("index.php?cronjob-perform/")
forum("run")
page = admin.get("acp/index.php?mulink-self-test/")
ok("der Selbsttest ist weiter in Ordnung", shows(page, "Alles in Ordnung"), page.plain()[-1500:])
mia, ben = user(A, "Mia"), user(B, "Ben")
page = submit(mia, mia.get(P + "post/neu/"), "Absenden", {"to": f"ben.winter@{HOST_B}", "subject": "Nach der Aktualisierung", "text": "Alles wie vorher."})
ok("Post an einen Partner mit älterer Version", shows(ben.get(P + "post/"), "Nach der Aktualisierung"), page.errors() or page.plain()[-600:])
profile = Browser(B).raw("GET", "index.php?mulink-api/esterlin/entities")
ok("der Partner antwortet", profile.status == 200, profile.status)
if WISIM in installed:
    lead = user(A, "Leitung")
    ok("Börse und Depot", shows(lead.get(P + "boerse/verwaltung/"), "Alles stimmt überein") and mia.get(P + "boerse/").status == 200 and mia.get(P + "boerse/depot/").status == 200)
crawl_all({"Betreiber": user(A, "admin"), "Mitglied": mia})

# ---------------------------------------------------------------------------------------------------------------------
title("Deinstallation")
ids = {p: int(now[p]["packageID"]) for p in installed}
ok("der Kern lässt sich nicht vor seinen Erweiterungen entfernen", not remove(admin, ids[CORE]) and CORE in packages()) if len(installed) > 1 else None
if WISIM in installed:
    ok("die Bank lässt sich nicht vor WiSim entfernen", not remove(admin, ids[BANK]) and BANK in packages())
for package in reversed(installed):
    uninstall_package(admin, ids[package], False)
ok("die Pakete sind weg", not any(p in packages() for p in OURS))
ok("alle Tabellen sind weg", tables() == [], tables())
ok("nichts verweist mehr auf die Pakete", traces(list(ids.values())) == {}, traces(list(ids.values())))
rest = subprocess.run(["sh", "-c", f"find {FOLDER} -ipath '*mulink*' -not -path '*/log/*' -not -path '*/tmp/*' -not -path '*/cache/*' -not -path '*/templates/compiled/*'"], capture_output=True, text=True).stdout.split()
ok("alle Dateien sind weg, auch Schlüsseldatei und .well-known", rest == [], rest)
rest = {t: int(sql(f"SELECT COUNT(*) AS n FROM {t} WHERE {c} LIKE ?", "%mulink%")[0]["n"]) for t, c in (("wcf1_language_item", "languageItem"), ("wcf1_option", "optionName"), ("wcf1_user_group_option", "optionName"), ("wcf1_page", "identifier"), ("wcf1_menu_item", "identifier"), ("wcf1_cronjob", "className"), ("wcf1_object_type", "objectType"), ("wcf1_event_listener", "listenerName"))}
ok("keine Sprachtexte, Optionen, Rechte, Seiten oder Cronjobs bleiben", not any(rest.values()), rest)
rest = int(sql("SELECT COUNT(*) AS n FROM wcf1_background_job WHERE identifier LIKE ?", "%Mulink%")[0]["n"])
ok("keine Hintergrundaufgabe bleibt", rest == 0, rest)
page = Browser(A).get("")
ok("das Forum läuft ohne die Pakete", page.status == 200 and not re.search("mulink|µlink", page.text, re.I), (page.status, re.findall(r".{60}(?:mulink|µlink).{60}", page.text, re.I)[:3]))
page = admin.get("acp/index.php")
ok("das ACP auch", page.status == 200 and not re.search("mulink|µlink", page.plain(), re.I), page.status)
page = mia.get("index.php?notification-list/")
ok("alte Benachrichtigungen stören nicht", page.status == 200, page.plain()[-600:])
# Im Entwicklermodus zeigt das Forum statt 404 seine Fehlerseite.
ok("Seiten von µLink gibt es nicht mehr", Browser(A).get(P).status in (404, 500))

# ---------------------------------------------------------------------------------------------------------------------
title("Neuinstallation")


def install(package):
    install_package(admin, glob.glob(f"{new}/{package}-*.tar")[0], False)


install(CORE)
page = admin.get("acp/index.php?mulink-overview/")
ok("das ACP bietet die Einrichtung wieder an", shows(page, "Staat einrichten"), page.plain()[-700:])

if BANK in installed:
    title("Bank allein, dann WiSim dazu und wieder weg")
    if WISIM in installed:
        try:
            install(WISIM)
            refused = False
        except SystemExit:
            refused = True
        ok("WiSim verlangt das Paket Bank", refused and WISIM not in packages())
    install(BANK)
    page = admin.post("acp/index.php?mulink-setup/", [("name", "Republik Valdoria"), ("handle", "valdoria"), ("description", ""), ("extent", "bank")])
    ok("Staat nur mit Bank", "new=1" in page.url, page.errors() or page.plain()[-700:])
    page = submit(admin, admin.get("acp/index.php?user-group-edit/5/"), "user-group-edit", {"values[mod.mulink.canManageState]": "1"})
    lead, mia = user(A, "Leitung"), user(A, "Mia")
    page = submit(lead, lead.get(P + "bank/einstellungen/"), "Alles anlegen", {"name": "Valdorischer Taler", "code": "VAL", "treasury": "500"})
    ok("Währung, Zentralbank und Staatskasse", shows(page, "Währung, Zentralbank und Staatskasse sind angelegt"), page.errors() or page.plain()[-900:])
    submit(mia, mia.get(P + "figuren/neu/"), "Anlegen", {"name": "Mia Sommer"})
    page = submit(mia, mia.get(P + "bank/konten/neu/"), "Konto eröffnen")
    ok("Mia eröffnet ein Konto", int(sql("SELECT COUNT(*) AS n FROM wcf1_mulink_bank_account WHERE kind = ?", "current")[0]["n"]) >= 2, page.errors() or page.plain()[-700:])
    account = sql("SELECT number FROM wcf1_mulink_bank_account a WHERE kind = ? AND EXISTS (SELECT 1 FROM wcf1_mulink_entity e WHERE e.id = a.holder_id AND e.name = ?)", "current", "Mia Sommer")[0]["number"]
    page = submit(lead, lead.get(P + "bank/waehrung/"), "Buchen", {"direction": "in", "amount[amount]": "80", "account": account, "reason": "Startgeld"})
    ok("die Zentralbank zahlt Startgeld", shows(page, "Die Geldmenge ist geändert"), page.errors() or page.plain()[-700:])
    ok("Mia sieht ihr Geld", shows(mia.get(P + "bank/konten/"), "80,00 VAL"), mia.get(P + "bank/konten/").plain()[-700:])
    words = r"\bWaren?\b|\bRechnung|\bKredit|\bSteuer|\bProduktion|\bDepot|Börse|\bLager\b"
    for label, page in (("Menü und Übersicht", lead.get(P)), ("Konten", mia.get(P + "bank/konten/")), ("Hilfe", mia.get(P + "hilfe/")), ("Neuer Vorgang", mia.get(P + "vorgaenge/neu/"))):
        ok(f"{label}: nichts von Handel und Industrie", page.status == 200 and not re.search(words, page.plain()), re.findall(r".{0,60}(?:" + words + r").{0,60}", page.plain())[:3])

    def books():
        """Konten und Buchungen der Bank. Konten, die WiSim eröffnet hat, zählen nicht mit."""
        return sql("SELECT number, status FROM wcf1_mulink_bank_account WHERE kind <> ? ORDER BY number", "household"), sql("SELECT account, asset, amount FROM wcf1_mulink_bank_entry ORDER BY id")

    before = books()
    if WISIM in installed:
        install(WISIM)
        operator = user(A, "admin")
        submit(operator, operator.get(P + "verwaltung/module/wisim/"), "Einschalten")
        page = lead.get(P + "wirtschaft/einstellungen/")
        ok("WiSim übernimmt die vorhandenen Konten", shows(page, "Mit Konten") and books() == before, page.plain()[-700:])
        ok("Mia sieht dasselbe Geld", shows(mia.get(P + "bank/konten/"), "80,00 VAL") and mia.get(P + "wirtschaft/rechnungen/").status == 200)
        uninstall_package(admin, int(packages()[WISIM]["packageID"]), False)
        ok("WiSim ist weg, die Bank bleibt", WISIM not in packages() and BANK in packages() and not column("SHOW TABLES LIKE 'wcf1_mulink_wisim%'") and column("SHOW TABLES LIKE 'wcf1_mulink_bank_account'") != [], tables())
        ok("alle Konten und Buchungen sind noch da", books() == before, (before, books()))
        ok("Mia sieht ihr Geld weiter", shows(mia.get(P + "bank/konten/"), "80,00 VAL"), mia.get(P + "bank/konten/").plain()[-700:])
        ok("Seiten von WiSim gibt es nicht mehr", mia.get(P + "wirtschaft/rechnungen/").status == 404)
        crawl_all({"Betreiber": user(A, "admin"), "Mitglied": mia})
for package in installed:
    if package not in packages():
        install(package)
ok("der Aufbau ist wieder vollständig", shape() == expected, sorted(map(str, expected ^ shape()))[:12])

finish()
