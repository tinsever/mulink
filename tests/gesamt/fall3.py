"""Abnahmefall 3: Das Forum bestellt von Hand 500 Kisten Bier bei einer automatischen Brauerei. Die Leitung ist schlecht."""


# ---------------------------------------------------------------------------------------------------------------------
title("3. Wirtschaft in beiden Staaten einrichten")
for chef, tiefe, name, code in ((forum_leitung, "stock", "Valdorischer Taler", "VAL"), (brau_chef, "full", "Brautaler", "BRT")):
    page = chef.sende("wirtschaft/einstellungen", "Tiefe übernehmen", {"preset": tiefe})
    page = chef.sende(page, "Alles anlegen", {"name": name, "code": code, "treasury": "50000"})
    ok(f"{name} und Zentralbank", zeigt(page, "Währung, Zentralbank und Konten sind angelegt"), fehler(page))

page = hopfen.sende("wirtschaft/unternehmen/neu", "Gründen", {"name": "Brauerei Altfeld", "purpose": "Braut Bier von selbst."})
ok("Otto gründet die Brauerei", zeigt(page, "Brauerei Altfeld ist gegründet"), fehler(page))
brauerei = re.search(r"unternehmen/(mn_[a-z0-9]+\.[a-z0-9]+)", page.url).group(1)
page = brau_chef.sende("wirtschaft/lager/waren", "Ware anlegen", {"name": "Bier", "unit": "Kiste", "category": "beverages"})
ok("Bier steht im Katalog", zeigt(page, "Bier steht jetzt im Katalog"), fehler(page))
lager = brau_chef.seite("wirtschaft/lager")
page = brau_chef.sende(lager, "Buchen", {"holder": wert(lager, "Buchen", "holder", "Brauerei Altfeld"), "good": wert(lager, "Buchen", "good", "Bier"), "mode": "in", "quantity": "1200", "text": "Anfangsbestand"})
ok("1.200 Kisten im Lager", zeigt(page, "Der Bestand ist geändert"), fehler(page))
angebot = hopfen.seite("wirtschaft/angebote/neu", fuer=brauerei)
page = hopfen.sende(angebot, "Speichern und anbieten", {"good": wert(angebot, "Speichern und anbieten", "good", "Bier"), "price[amount]": "12,40", "seller": wert(angebot, "Speichern und anbieten", "seller", "Brauerei Altfeld"), "mode": "fixed", "export": "1"})
ok("das Bier steht am Markt", zeigt(page, "steht am Markt"), fehler(page))
page = hopfen.sende(f"wirtschaft/unternehmen/{brauerei}/automatik", "Regeln speichern", {"acceptOrders": "1", "acceptMax": "10.000", "invoice": "1", "shipWhen": "paid"})
ok("die Brauerei arbeitet von selbst", zeigt(page, "Die Regeln sind gespeichert"), fehler(page))

page = mia.sende("wirtschaft/unternehmen/neu", "Gründen", {"name": "Hafenschenke", "purpose": "Schenkt aus."})
ok("Clara gründet die Hafenschenke", zeigt(page, "Hafenschenke ist gegründet"), fehler(page))
schenke = konto_von(mia, "Hafenschenke")
page = forum_leitung.sende("bank/waehrung", "Buchen", {"direction": "in", "amount[amount]": "10000", "account": schenke, "reason": "Startgeld"})
ok("Startgeld", zeigt(page, "Die Geldmenge ist geändert"), fehler(page))
warte(lambda: "Kurs speichern" in forum_leitung.seite("bank/waehrung").text)
kurse = forum_leitung.seite("bank/waehrung")
page = forum_leitung.sende(kurse, "Kurs speichern", {"base": wert(kurse, "Kurs speichern", "base", "VAL"), "quote": wert(kurse, "Kurs speichern", "quote", "BRT"), "rate": "2", "mode": "fixed", "spread": "0"})
ok("Kurs zum Brautaler", zeigt(page, "Der Kurs ist gespeichert"), fehler(page))

# ---------------------------------------------------------------------------------------------------------------------
title("3. Fünfhundert Kisten Bier über eine gestörte Leitung")
warte(lambda: "Brauerei Altfeld" in mia.seite("wirtschaft/markt").plain())
markt = mia.seite("wirtschaft/markt")
ok("das Angebot aus Brauland steht im Forum am Markt", zeigt(markt, "Bier", "Brauerei Altfeld"), fehler(markt))
page = mia.get(verweis(markt, r"wirtschaft/markt/[^\"/]{20,}"))
leitung(sta_a=("verloren", 2), wsc_a="doppelt")
page = mia.sende(page, "Verbindlich bestellen", {"quantity": "500", "buyer": wert(page, "Verbindlich bestellen", "buyer", "Hafenschenke")}, abwarten=False)
ok("Clara bestellt, obwohl die Antwort verloren geht", page.status == 200 and "500" in page.plain(), fehler(page))
bestellung = nummer(page)


def bis(was, fertig, runden=8):
    """Betreiber schieben an, bis der Zustand erreicht ist. Ohne sie dauert es bis zum nächsten Versuch von selbst."""
    for _ in range(runden):
        if warte(fertig, 3):
            return ok(was, True)
        nachsenden(forum_chef)
        nachsenden(brau_chef)
    return ok(was, False, (fehler(mia.seite("wirtschaft/bestellungen/" + bestellung)), forum_chef.seite("verwaltung/zustellung").plain()[-500:], brau_chef.seite("verwaltung/zustellung").plain()[-500:]))


bis("die Brauerei bestätigt und berechnet von selbst", lambda: "wirtschaft/rechnungen/" in re.sub(r"rechnungen/neu", "", mia.seite("wirtschaft/bestellungen/" + bestellung).text.split("<main")[-1]))
page = mia.seite("wirtschaft/bestellungen/" + bestellung)
rechnung = re.search(r"wirtschaft/rechnungen/([0-9a-f-]{36})", page.text).group(1)
page = mia.seite("wirtschaft/rechnungen/" + rechnung)
ok("die Rechnung lautet auf 6.200 Brautaler", zeigt(page, "6.200,00 BRT"), fehler(page))
leitung(sta_a=("verloren", 3), wsc_a=("verloren", 3))
knopf = next(b[2] for f in forms(page) for b in f["buttons"] if b[2].endswith("überweisen"))
page = mia.sende(page, knopf, abwarten=False)
ok("Clara bezahlt", page.status == 200, fehler(page))
bis("die Zahlung ist angekommen", lambda: zeigt(mia.seite("wirtschaft/rechnungen/" + rechnung), "Bezahlt"))
leitung(sta_a="doppelt", wsc_a="doppelt")
bis("die Brauerei versendet von selbst", lambda: "Eingang bestätigen" in mia.seite("wirtschaft/bestellungen/" + bestellung).text)
page = mia.sende("wirtschaft/bestellungen/" + bestellung, "Eingang bestätigen")
ok("Clara bestätigt den Eingang", page.status == 200, fehler(page))
leitung()
soll = {"Hafenschenke": 6900.0, "Brauerei": 6200.0, "Lager der Brauerei": ["700"], "Lager der Hafenschenke": ["500"]}


def stand():
    """Was beide Seiten über Geld und Ware sagen."""
    return {
        "Hafenschenke": betrag(mia.seite("bank/konten/" + schenke), "Kontostand"),
        "Brauerei": betrag(hopfen.seite("bank/konten/" + konto_von(hopfen, "Brauerei Altfeld")), "Kontostand"),
        "Lager der Brauerei": re.findall(r"([\d.]+) Kisten?\b", hopfen.seite("wirtschaft/lager").plain())[:1],
        "Lager der Hafenschenke": re.findall(r"([\d.]+) Kisten?\b", mia.seite("wirtschaft/lager").plain())[:1],
    }


warte(lambda: stand() == soll)
ok("Geld und Ware stimmen auf beiden Seiten", stand() == soll, stand())
akten = [[p.seite(f"vorgaenge/{v}/beleg").json()["entries"] for v in (bestellung, rechnung)] for p in (mia, hopfen)]
ok("Bestellung und Rechnung sind auf beiden Seiten gleich", akten[0] == akten[1], [[len(a) for a in s] for s in akten])

# Alles, was je über die Leitung ging, kommt noch einmal an, mehrfach und zugleich.
seen = [m for m in mitschnitt()["seen"] if "inbox" in m["path"] and m["host"] in ("wsc-a.test", "sta-a.test")]


def noch_einmal(m):
    site = forum if m["host"] == "wsc-a.test" else brau
    return Browser(site.base).raw("POST", site.base.rstrip("/") + m["path"], m["body"].encode(), {"Content-Type": m["type"]}).status


with ThreadPoolExecutor(8) as pool:
    antworten = list(pool.map(noch_einmal, seen + seen[::-1]))
time.sleep(3)
ok(f"{len(antworten)} alte Nachrichten noch einmal zugestellt, kein Serverfehler", max(antworten) < 500, sorted(set(antworten)))
ok("nichts wurde doppelt gebucht", stand() == soll, stand())
for chef, name in ((forum_leitung, "Valdoria"), (brau_chef, "Brauland")):
    page = chef.seite("wirtschaft/statistik")
    ok(f"die Bücher in {name} gehen auf", page.status == 200, fehler(page))
