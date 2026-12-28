"""Abnahmefall 3, Börse: Zulassung, gedeckte und ungedeckte Aufträge aus beiden Staaten, Dividende, gleichzeitige Aufträge."""
# ---------------------------------------------------------------------------------------------------------------------
title("3. Börse")
page = brau_chef.seite("boerse/verwaltung")
page = brau_chef.sende(page, "Börse eröffnen", {"name": "Hopfenbörse"})
ok("Brauland eröffnet eine Börse", zeigt(page, "Die Börse ist eröffnet", "Alles stimmt überein"), fehler(page))


def girokonto(besucher):
    page = besucher.sende("bank/konten/neu", "Konto eröffnen")
    return re.search(r"konten/([A-Z0-9]+)", page.url).group(1)


schenke = konto_von(mia, "Hafenschenke")
otto_konto = girokonto(hopfen)
page = hopfen.sende("boerse/emittent/aktie", "Zulassung beantragen", {"name": "Brauerei Altfeld", "symbol": "ALT", "description": "Wir brauen Bier."})
ok("die Brauerei beantragt die Zulassung", zeigt(page, "Der Antrag liegt bei der Börse"), fehler(page))
papier = re.search(r"boerse/(?:emittent|wertpapier)/([^/?]+)", page.url).group(1)
page = brau_chef.sende("boerse/verwaltung", "Zulassen")
ok("die Börse lässt die Aktie zu", zeigt(page, "Zugelassen"), fehler(page))
page = hopfen.sende("boerse/depot", "Eröffnen")
page = hopfen.sende(page, "Einliefern", {"count": "60"})
ok("Otto liefert 60 Gründeranteile ein", zeigt(page, "handelbar"), fehler(page))
page = hopfen.sende("boerse/wertpapier/" + papier, "Auftrag erteilen", {"side": "sell", "quantity": "61", "price": "10"})
ok("61 von 60 Aktien verkaufen geht nicht", zeigt(page, "Nicht gedeckt: Im Depot sind 60 Stück") or "Nicht gedeckt" in page.plain(), fehler(page))
page = hopfen.sende("boerse/wertpapier/" + papier, "Auftrag erteilen", {"side": "sell", "quantity": "50", "price": "10"})
ok("50 Aktien stehen im Orderbuch", zeigt(page, "Der Auftrag steht im Orderbuch"), fehler(page))

# Clara eröffnet vom Forum aus ein Konto und ein Depot in Brauland.
bank = next(e["address"] for e in (json.loads(klartext(e).split("\n", 1)[1]) for e in brau.guest().get("index.php?x=entities&s=brauland").json()["entities"]) if e["name"].startswith("Zentralbank"))
nummern = {}
for art in ("current", "depot"):
    page = mia.sende("vorgaenge/neu/bank.account", "Absenden", {"accountKind": art, "party_bank": bank, "currency": "BRT", "purpose": "Anlage"})
    akte = "vorgaenge/" + nummer(page)
    ok(f"Konto in Brauland ({art})", warte(lambda: zeigt(mia.seite(akte), "Kontonummer")), fehler(mia.seite(akte)))
    nummern[art] = (re.search(r"Kontonummer ([A-Z]{4}(?: \d+)+)", mia.seite(akte).plain()).group(1), akte)
form = mia.seite("bank/ueberweisung")
page = mia.sende(form, "Überweisen", {
    "from": schenke, "amount[amount]": "500", "amount[unit]": wert(form, "Überweisen", "amount[unit]", "BRT"), "to": nummern["current"][0], "purpose": "Anlagegeld",
    "payee": "clara.voss@wsc-a.test", "bank": bank, "source": wert(form, "Überweisen", "source", "VAL"),
})
ok("Clara schickt 500 Brautaler nach Brauland", page.status == 200, fehler(page))


def auszug():
    """Kontostand laut Auszug der fremden Bank."""
    mia.sende(nummern["current"][1], "Kontoauszug anfordern")
    warte(lambda: "Endstand" in mia.seite(nummern["current"][1]).plain() or "BRT" in mia.seite(nummern["current"][1]).plain(), 5)
    time.sleep(2)
    belege = mia.seite(nummern["current"][1] + "/beleg").json()
    staende = re.findall(r'"closing"\s*:\s*"([\d.-]+)"', klartext(json.dumps(belege["entries"][-1])))
    return float(staende[-1]) if staende else None


ok("das Geld ist da", warte(lambda: auszug() == 500.0, 20), auszug())


def auftrag(seite, stueck):
    # Der Verweis auf der Kursseite füllt Börse, Kürzel, Währung, Konto und Depot schon aus.
    form = mia.get(verweis(mia.seite("boerse/ausland"), "symbol=ALT"))
    page = mia.sende(form, "Absenden", {"side": seite, "quantity": str(stueck), "limit[amount]": "10"})
    akte = "vorgaenge/" + nummer(page)
    warte(lambda: any(t in mia.seite(akte).plain() for t in ("Ausgeführt", "Abgelehnt", "Teilweise")))
    return mia.seite(akte)


warte(lambda: "ALT" in mia.seite("boerse/ausland").plain())
leitung(sta_a=("verloren", 1), wsc_a="doppelt")
page = auftrag("buy", 20)
nachsenden(forum_chef)
ok("Clara kauft 20 Aktien, gedeckt, trotz verlorener Antwort", warte(lambda: "Ausgeführt" in mia.seite(re.search(r"vorgaenge/[0-9a-f-]{36}", page.url).group(0)).plain()), fehler(page))
leitung()
page = auftrag("buy", 100)
ok("100 Aktien sind nicht gedeckt", zeigt(page, "Abgelehnt", "Nicht gedeckt"), fehler(page))
page = auftrag("sell", 21)
ok("21 von 20 Aktien verkaufen geht nicht", zeigt(page, "Abgelehnt", "Nicht gedeckt"), fehler(page))
ok("genau 200 Brautaler sind abgebucht", auszug() == 300.0, auszug())
page = hopfen.sende("boerse/emittent/" + papier, "Dividende beschließen", {"per": "0,50"})
ok("die Brauerei zahlt Dividende", zeigt(page, "Die Dividende ist gezahlt"), fehler(page))
ok("Clara bekommt 10 Brautaler Dividende", auszug() == 310.0, auszug())

# Greta schickt acht Aufträge im selben Augenblick. Ihr Geld reicht für drei.
hopfen.handelt_als("Greta Mohn")
greta_konto = girokonto(hopfen)
page = brau_chef.sende("bank/waehrung", "Buchen", {"direction": "in", "amount[amount]": "250", "account": greta_konto, "reason": "Erspartes"})
page = hopfen.sende("boerse/depot", "Eröffnen")
seite = hopfen.seite("boerse/wertpapier/" + papier)
formulare = [hopfen.seite("boerse/wertpapier/" + papier) for _ in range(8)]
with ThreadPoolExecutor(8) as pool:
    antworten = list(pool.map(lambda form: hopfen.sende(form, "Auftrag erteilen", {"side": "buy", "quantity": "8", "price": "10"}), formulare))
ok("acht gleichzeitige Aufträge, keiner scheitert technisch", max(a.status for a in antworten) < 500, [a.status for a in antworten])
gekauft = sum("Nicht gedeckt" not in a.plain() for a in antworten)
page = hopfen.seite("bank/konten/" + greta_konto)
ok("nur drei waren gedeckt", gekauft == 3 and betrag(page, "Kontostand") == 10.0, ([a.plain()[-200:] for a in antworten[:2]], gekauft, betrag(page, "Kontostand")))
hopfen.handelt_als("Otto Brink")
page = brau_chef.seite("boerse/verwaltung")
ok("Depots, Orderbuch und Geld stimmen überein", zeigt(page, "Alles stimmt überein"), fehler(page))
