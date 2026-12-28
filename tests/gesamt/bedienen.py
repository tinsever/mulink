#!/usr/bin/env python3
"""Handelt im Forum für den Kompatibilitätstest, über dieselben Formulare wie ein Mensch.

Aufruf: bedienen.py annehmen | handeln. Die Angaben stehen in Umgebungsvariablen, siehe conformance/README.md.
"""
from seiten import *

umgebung = os.environ
forum = Site("https://wsc-a.test/", True)
chef = forum.login("admin", "admin-Test-2026") if sys.argv[1] == "annehmen" or umgebung.get("PRUEF_HANDLUNG") in ("anfrage", "abgleich") else forum.login("Leitung", "leitung-Test-2026")


def erwarte(page, *texts):
    if not zeigt(page, *texts):
        raise SystemExit(f"Erwartet war {texts}: {fehler(page)}")


def im_vorgang(knopf, werte, danach):
    erwarte(chef.sende("vorgaenge/" + umgebung["PRUEF_VORGANG"], knopf, werte), danach)


def ereignis():
    page = chef.seite("nachrichten/neu")
    page = chef.sende(page, "Veröffentlichen", {"source": choice(page, "Veröffentlichen", "source", "Prüfstelle Valdoria"), "topic": "news.article", "title": "Meldung für die Prüfung", "summary": "Ein Ereignis für die Prüfung", "visibility": umgebung["PRUEF_SICHTBARKEIT"]})
    erwarte(page, "Der Beitrag ist veröffentlicht.")


def post():
    erwarte(chef.sende("post/neu", "Absenden", {"to": umgebung["PRUEF_AN"], "subject": "Guten Tag", "text": "Post aus dem Forum an den Prüfstaat."}), "Die Post ist abgeschickt")


handlungen = {
    "rueckfrage": lambda: im_vorgang("Rückfrage stellen", {"question": "Bitte nennen Sie den Zweck genauer."}, "Bitte nennen Sie den Zweck genauer."),
    "erteilen": lambda: im_vorgang("Visum erteilen", {"validFrom": "2099-02-10", "validUntil": "2099-02-20", "conditions": "Keine Erwerbstätigkeit"}, "Erteilt"),
    "widerrufen": lambda: im_vorgang("Visum widerrufen", {"reason": "Die Einladung wurde zurückgezogen."}, "Widerrufen"),
    "ereignis": ereignis,
    "post": post,
    "anfrage": lambda: chef.sende("verwaltung/partner", "Verbindung anfragen", {"address": umgebung["PRUEF_AN"], "note": "Anfrage aus dem Forum"}),
    "abgleich": lambda: erwarte(chef.sende("verwaltung/partner/" + umgebung["PRUEF_KENNUNG"], "Jetzt prüfen und abgleichen"), "Verbunden seit"),
}
if sys.argv[1] == "annehmen":
    erwarte(chef.sende("verwaltung/partner/" + umgebung["PRUEF_KENNUNG"], "Annehmen"), "Verbunden seit")
else:
    handlungen[umgebung["PRUEF_HANDLUNG"]]()
