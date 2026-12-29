#!/usr/bin/env python3
"""Aktualisierung, Deinstallation und die drei Umfänge in Forum A, nach check.py und mit dessen Daten.

Aufruf im Container: lifecycle.py ORDNER_MIT_NEUEN_PAKETEN VERSION
"""
import glob

from steps import *

new, version = sys.argv[1], sys.argv[2]
CORE = "com.tinsever.wcf.mulink"
OURS = [CORE, "com.example.wcf.staedte"]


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
old = [
    ("wcf1_mulink_boerse_payout", "", "", "DROP TABLE wcf1_mulink_boerse_payout"),
    ("wcf1_mulink_bank_account", "credit_limit", "", "ALTER TABLE wcf1_mulink_bank_account DROP COLUMN credit_limit"),
    ("wcf1_mulink_withdrawn_step", "", "", "DROP TABLE wcf1_mulink_withdrawn_step"),
    ("wcf1_mulink_mandate", "note", "", "ALTER TABLE wcf1_mulink_mandate DROP COLUMN note"),
    ("wcf1_mulink_service", "sort", "", "ALTER TABLE wcf1_mulink_service DROP COLUMN sort"),
    ("wcf1_mulink_mail", "", "i_state_id_mail_id", "ALTER TABLE wcf1_mulink_mail DROP INDEX i_state_id_mail_id"),
]
for table, field, index, statement in old:
    sql(statement)
    if field == "" and index == "":
        sql("DELETE FROM wcf1_package_installation_sql_log WHERE sqlTable = ?", table)
    else:
        sql("DELETE FROM wcf1_package_installation_sql_log WHERE sqlTable = ? AND sqlColumn = ? AND sqlIndex = ?", table, field, index)
ok("der ältere Aufbau fehlt wirklich", len(expected - shape()) >= 5)
counted = ["entity", "controller", "case", "case_entry", "mail", "mandate", "credential", "service", "peer", "state_key", "bank_account", "bank_currency", "bank_entry", "boerse_venue"]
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
lead = user(A, "Leitung")
ok("Börse und Depot", shows(lead.get(P + "boerse/verwaltung/"), "Alles stimmt überein") and mia.get(P + "boerse/").status == 200 and mia.get(P + "boerse/depot/").status == 200)
crawl_all({"Betreiber": user(A, "admin"), "Mitglied": mia})

# ---------------------------------------------------------------------------------------------------------------------
title("Deinstallation")
ids = {p: int(now[p]["packageID"]) for p in installed}
ok("der Kern lässt sich nicht vor seinen Erweiterungen entfernen", not remove(admin, ids[CORE]) and CORE in packages()) if len(installed) > 1 else None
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

page = admin.post("acp/index.php?mulink-setup/", [("name", "Republik Valdoria"), ("handle", "valdoria")])
ok("Nach dem Namen fragt die Einrichtung nach dem Ziel", shows(page, "Was möchtest du machen?", "Einfach verbinden", "Mit Wirtschaft", "Ganzer Staat"), page.errors() or page.plain()[-700:])
submit(admin, admin.get("acp/index.php?user-group-edit/5/"), "user-group-edit", {"values[mod.mulink.canManageState]": "1"})

title("Einfach verbinden")
page = submit(admin, page, "einrichten/ziel", {"goal": "einfach"})
page = submit(admin, page, "einrichten/bausteine", {"bank_name": "Bank von Valdoria", "bank_currency": "Valdorischer Taler", "bank_code": "VAL", "bank_start": "80"})
page = submit(admin, page, "Überspringen")
ok("fertig eingerichtet", shows(page, "Republik Valdoria ist eingerichtet"), page.errors() or page.plain()[-700:])
mia, lead = user(A, "Mia"), user(A, "Leitung")
page = mia.get(P + "bank/")
ok("Mia hat ohne Antrag ein Konto mit Startgeld", shows(page, "80,00"), page.plain()[-700:])
lead.get(P + "bank/")
page = submit(mia, page, "Überweisen", {"payee": "Leitung", "amount[amount]": "5"})
ok("Mia überweist nach Name", shows(page, "75,00"), page.errors() or page.plain()[-900:])
words = r"\bWaren?\b|\bRechnung|\bKredit|\bSteuer|\bProduktion|\bDepot|Börse|\bLager\b|\bBehörde|\bÄmter|\bAmt\b|\bVorg[aä]ng|\bNachweis|\bFigur"
for label, page in (("Übersicht", mia.get(P)), ("Bank", mia.get(P + "bank/")), ("Flughafen", mia.get(P + "flughafen/"))):
    ok(f"{label}: nichts von Verwaltung und Handel", page.status == 200 and not re.search(words, page.plain()), re.findall(r".{0,60}(?:" + words + r").{0,60}", page.plain())[:3])
crawl_all({"Betreiber": user(A, "admin"), "Mitglied": mia})

title("Erst mit Wirtschaft, dann als ganzer Staat")
operator = user(A, "admin")
page = submit(operator, operator.get(P + "einrichten/ziel/"), "einrichten/ziel", {"goal": "wirtschaft"})
page = submit(operator, page, "einrichten/bausteine")
page = submit(operator, page, "einrichten/wirtschaft")
page = submit(operator, page, "Überspringen")
ok("die Wirtschaft läuft", page.status == 200 and sql("SELECT COUNT(*) AS n FROM wcf1_mulink_wisim_good")[0]["n"] is not None, page.errors() or page.plain()[-700:])
ok("Mia sieht dasselbe Geld", shows(mia.get(P + "bank/"), "75,00"), mia.get(P + "bank/").plain()[-700:])
page = submit(operator, operator.get(P + "einrichten/ziel/"), "einrichten/ziel", {"goal": "staat"})
page = submit(operator, page, "einrichten/bausteine")
while "einrichten/verwaltung" not in page.url and "einrichten/wirtschaft" in page.url:
    page = submit(operator, page, "einrichten/wirtschaft")
page = submit(operator, page, "einrichten/verwaltung")
page = submit(operator, page, "Überspringen")
ok("der ganze Staat steht", page.status == 200 and operator.get(P + "behoerden/").status == 200, page.errors() or page.plain()[-700:])
ok("Mia sieht immer noch dasselbe Geld", shows(mia.get(P + "bank/konten/"), "75,00"), mia.get(P + "bank/konten/").plain()[-700:])
crawl_all({"Betreiber": user(A, "admin"), "Mitglied": mia})
for package in installed:
    if package not in packages():
        install(package)
ok("der Aufbau ist wieder vollständig", shape() == expected, sorted(map(str, expected ^ shape()))[:12])

finish()
