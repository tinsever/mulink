"""Abnahmefall 2: Vertrag, Ausfall der Gegenseite, Amtswechsel."""
# ---------------------------------------------------------------------------------------------------------------------
title("2. Vertrag verhandeln und ratifizieren, Ausfall, Amtswechsel")
for chef, site, figur in ((forum_leitung, forum, "clara.voss"), (brau_chef, brau, "otto.brink")):
    staat = f"behoerden/{kennung[site]}.state"
    page = chef.sende(staat + "/aemter/neu", "Amt schaffen", {"title": "Außenministerium", "scopes[]": ["*"]})
    page = chef.sende(page, "Besetzen", {"holder": f"{figur}@{site.host}"})
    ok(f"{figur} führt das Außenministerium", zeigt(page, "Außenministerium"), fehler(page))
erste = "Artikel 1\n\nBeide Seiten lassen Bier zollfrei über die Grenze."
zweite = "Artikel 1\n\nBeide Seiten lassen Bier und Brot zollfrei über die Grenze.\n\nArtikel 2\n\nDer Vertrag gilt fünf Jahre."
page = mia.sende("vorgaenge/neu/treaty", "Absenden", {"as": kennung[forum] + ".state", "party_party": "sta-a.test", "name": "Vertrag über Bier und Brot", "text": erste})
ok("Valdoria schlägt einen Vertrag vor", zeigt(page, "Vertrag über Bier und Brot", "Verhandlung"), fehler(page))
vertrag = "vorgaenge/" + nummer(page)
abgeglichen(vertrag, mia, hopfen)
page = hopfen.sende(vertrag, "Neue Fassung vorschlagen", {"name": "Vertrag über Bier und Brot", "text": zweite, "note": "Brot gehört dazu."})
ok("Brauland ändert den Text", zeigt(page, "Brot gehört dazu."), fehler(page))
page = mia.seite(vertrag)
ok("das Forum zeigt die neue Fassung", zeigt(page, "Der Vertrag gilt fünf Jahre."), fehler(page))
for knopf in ("Fassung zustimmen", "Unterzeichnen", "Ratifikation erklären"):
    mia.sende(vertrag, knopf)
    # Otto unterschreibt den Stand mit Claras Eintrag. Deshalb muss der erst da sein.
    abgeglichen(vertrag, mia, hopfen)
    page = hopfen.sende(vertrag, knopf)
ok("beide haben ratifiziert", zeigt(page, "In Kraft"), fehler(page))
ok("auch im Forum ist er in Kraft", zeigt(mia.seite(vertrag), "In Kraft"), fehler(mia.seite(vertrag)))
belege = [person.seite(vertrag + "/beleg").json() for person in (mia, hopfen)]
ok("beide Seiten haben dieselbe Akte", belege[0]["entries"] == belege[1]["entries"] and len(belege[0]["entries"]) == 8, [len(b.get("entries", [])) for b in belege])
page = forum.guest().get(forum.route("gesetzblatt"))
ok("der Vertrag steht von selbst im Gesetzblatt", zeigt(page, "Vertrag über Bier und Brot", "In Kraft"), fehler(page))

leitung(sta_a="weg")
beleg = mia.seite(vertrag + "/beleg").body
open("/srv/ergebnis/vertrag.json", "wb").write(beleg)
page = tanne.sende("belege/pruefen", "Prüfen", files={"file": ("vertrag.json", beleg)})
ok("Brauland ist ausgefallen, Talmark prüft den Beleg", zeigt(page, "Alle Unterschriften und die Reihenfolge der Einträge stimmen.", "Freistaat Brauland", "In Kraft"), fehler(page))
falsch = json.loads(beleg)
falsch["entries"][1] = falsch["entries"][2]
page = tanne.sende("belege/pruefen", "Prüfen", files={"file": ("vertrag.json", json.dumps(falsch).encode())})
ok("ein veränderter Beleg fällt auf", "Alle Unterschriften und die Reihenfolge" not in page.plain(), fehler(page))
page = mia.sende(vertrag, "Anmerkung schreiben", {"comment": "Wir erreichen Sie gerade nicht."})
ok("das Forum arbeitet während des Ausfalls weiter", zeigt(page, "Wir erreichen Sie gerade nicht."), fehler(page))
page = forum_chef.seite("verwaltung/zustellung")
ok("der Betreiber sieht die liegende Nachricht", zeigt(page, "Freistaat Brauland") and "Alles zugestellt." not in page.plain(), fehler(page))
leitung()
ok("nach dem Ausfall kommt alles an", nachsenden(forum_chef) and zeigt(hopfen.seite(vertrag), "Wir erreichen Sie gerade nicht."), fehler(hopfen.seite(vertrag)))

staat = f"behoerden/{kennung[brau]}.state"
page = brau_chef.sende(staat, "Besetzen", {"holder": "greta.mohn@sta-a.test", "replace": "1"})
ok("Greta löst Otto ab", zeigt(page, "Greta Mohn"), fehler(page))
page = hopfen.seite(vertrag)
ok("Otto sieht keine Aktionen mehr", "Vertrag kündigen" not in page.text, fehler(page))
page = hopfen.post(brau.route(vertrag), {"_form": "terminate", "_schluessel": hidden_inputs(hopfen.seite("post/neu").text)["_schluessel"], "reason": "Ich war einmal Minister.", "as": kennung[brau] + ".state"})
ok("auch von Hand gebaute Anfragen scheitern", "In Kraft" in mia.seite(vertrag).plain() and "Ich war einmal Minister." not in hopfen.seite(vertrag).plain(), (page.status, fehler(page)))
hopfen.handelt_als("Greta Mohn")
page = hopfen.sende(vertrag, "Vertrag kündigen", {"reason": "Neue Regierung, neuer Kurs."})
ok("Greta darf kündigen", zeigt(page, "Beendet", "Neue Regierung, neuer Kurs."), fehler(page))
page = mia.seite(vertrag)
ok("das Forum sieht Greta als Ministerin", zeigt(page, "Beendet", "Greta Mohn", "Neue Regierung, neuer Kurs."), fehler(page))
ok("das Gesetzblatt vermerkt das Ende", zeigt(forum.guest().get(forum.route("gesetzblatt")), "Aufgehoben"))
hopfen.handelt_als("Otto Brink")
