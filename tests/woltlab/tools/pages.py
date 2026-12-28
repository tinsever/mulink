#!/usr/bin/env python3
"""Stellt die Liste für shots.mjs zusammen, mit echten Adressen aus einem geprüften Prüfstand. Aufruf: pages.py [NAME…]"""
from steps import *

sessions, entries = {}, []


def session(base, name):
    if (base, name) not in sessions:
        sessions[base, name] = user(base, name)
    return sessions[base, name]


def add(name, base, account, target, acp=False, **more):
    entries.append({"name": name, "url": target if target.startswith("http") else base + target, "base": base, "acp": acp, **more, **({"user": account, "password": PASSWORDS[account]} if account else {})})


def first(base, account, page, part):
    return link(session(base, account).get(P + page), part)


def output():
    print(json.dumps([e for e in entries if len(sys.argv) == 1 or e["name"] in sys.argv[1:]]))
    sys.exit()


if int(sql("SELECT COUNT(*) AS n FROM wcf1_mulink_state")[0]["n"]) == 0:
    # Prüfstand mit --no-state: nur die Seiten vor der Einrichtung.
    add("acp-anfang", A, "admin", "acp/index.php?mulink-overview/", True)
    add("acp-einrichtung", A, "admin", "acp/index.php?mulink-setup/", True)
    add("acp-wiederherstellung", A, "admin", "acp/index.php?mulink-restore/", True)
    add("seite-vor-einrichtung", A, "admin", P, status=503)
    output()

CASE = r"vorgaenge/[0-9a-f]{8}-"
ENTITY = r"mn_[a-z0-9]+\.[a-z0-9]+"
add("start-gast", A, None, P)
add("start-mitglied", A, "Mia", P)
add("post", A, "Mia", P + "post/")
add("post-lesen", A, "Mia", first(A, "Mia", "post/", r"post/\d+"))
add("post-schreiben", A, "Mia", P + "post/neu/")
add("vorgaenge", A, "Mia", P + "vorgaenge/&ansicht=alle")
add("vorgang", A, "Mia", first(A, "Mia", "vorgaenge/&ansicht=alle", CASE))
add("antrag", B, "Ben", P + "vorgaenge/neu/visa.application/")
add("nachweis", B, "Ben", first(B, "Ben", "nachweise/", "nachweise/[0-9a-f]{8}-"))
add("figuren", A, "Mia", P + "figuren/")
add("figur-neu", B, "Ben", P + "figuren/neu/")
add("figur", A, "Mia", first(A, "Mia", "figuren/", "figuren/mn_"))
add("behoerden", A, "Leitung", P + "behoerden/")
add("behoerde", A, "Leitung", first(A, "Leitung", "behoerden/", "behoerden/" + ENTITY))
add("amt-schaffen", A, "Leitung", first(A, "Leitung", "behoerden/", "behoerden/" + ENTITY).rstrip("/") + "/aemter/neu/")
add("leistungen", A, "Mia", P + "leistungen/")
add("nachrichten", A, None, P + "nachrichten/")
add("staaten", A, "Mia", P + "diplomatie/")
add("adressbuch", A, "Mia", P + "adressbuch/")
add("hilfe", A, "Mia", P + "hilfe/")
add("hilfe-betreiber", A, "admin", P + "hilfe/betreiber/")
add("partnerstaedte", A, "Mia", P + "staedte/")
if session(A, "Leitung").get(P + "wirtschaft/").status == 200:
    add("wirtschaft", A, "Leitung", P + "wirtschaft/")
    add("wirtschaft-einstellungen", A, "Leitung", P + "wirtschaft/einstellungen/")
    add("banken", A, "Leitung", P + "bank/banken/")
    add("boerse", A, "Leitung", P + "boerse/")
    add("boerse-verwaltung", A, "Leitung", P + "boerse/verwaltung/")
add("zustand", A, "admin", P + "verwaltung/")
add("partner", A, "admin", first(A, "admin", "verwaltung/partner/", "verwaltung/partner/mn_"))
add("module", A, "admin", P + "verwaltung/module/")
add("schluessel", A, "admin", P + "verwaltung/schluessel/", click=["summary:has-text('Schlüssel tauschen')"])
add("profil", A, "admin", P + "verwaltung/staat/")
add("benachrichtigungen", B, "Ben", "index.php?notification-list/")
add("benachrichtigungen-einstellen", A, "Mia", "index.php?notification-settings/")
add("acp-uebersicht", A, "admin", "acp/index.php?mulink-overview/", True)
add("acp-selbsttest", A, "admin", "acp/index.php?mulink-self-test/", True)
output()
