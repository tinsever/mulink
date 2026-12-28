"""Der offene Standard: eine fremde Spielwelt nimmt teil, und ein unabhängiges Programm prüft das Forum.

Beide entstanden nur nach dem Ordner spec/ und teilen keinen Code mit der Bibliothek.
"""


def nordland(*worte):
    """Ein Befehl am Terminal der Spielwelt."""
    anfrage = urllib.request.Request("http://node:8080/", json.dumps(worte).encode(), method="POST")
    return json.loads(urllib.request.urlopen(anfrage, timeout=60).read())["text"].strip()


def akte(vorgang):
    return nordland("vorgang", "zeigen", vorgang)


def handelt(vorgang, aktion, *angaben):
    return nordland("vorgang", "aktion", vorgang, aktion, *angaben)


def geld(betrag):
    return {"amount": betrag, "currency": "BRT", "issuer": kennung[brau]}


# ---------------------------------------------------------------------------------------------------------------------
title("6. Nordland, eine Spielwelt in Node.js, tritt bei")
nordland("anlegen", "--name", "Nordland", "--adresse", "node.test", "--test")
nordland("teilnehmer", "anlegen", "freya", "Freya Nord")
nordland("teilnehmer", "anlegen", "hafenamt", "Hafenamt", "institution")
nordland("teilnehmer", "anlegen", "kontor", "Kontor Nordland", "company")
ok("Nordland läuft", "läuft unter https://node.test/" in nordland("starten"))
page = forum_chef.sende("verwaltung/partner", "Verbindung anfragen", {"address": "node.test", "note": "Guten Tag"})
ok("das Forum findet Nordland", zeigt(page, "Nordland"), fehler(page))
ok("Nordland nimmt an", warte(lambda: "connected" in nordland("partner", "annehmen", "wsc-a.test")), nordland("partner"))
ok("im Forum steht die Verbindung", warte(lambda: zeigt(forum_chef.get(verweis_mit_text(forum_chef.seite("verwaltung/partner"), "Nordland")), "Verbunden seit")), fehler(forum_chef.seite("verwaltung/partner")))
nordland("verbinden", "sta-a.test", "Guten Tag")
warte(lambda: "Nordland" in brau_chef.seite("verwaltung/partner").plain())
page = brau_chef.sende(brau_chef.get(verweis_mit_text(brau_chef.seite("verwaltung/partner"), "Nordland")), "Annehmen")
ok("Brauland nimmt Nordlands Anfrage an", zeigt(page, "Verbunden seit"), fehler(page))

page = mia.sende("post/neu", "Absenden", {"to": "freya@node.test", "subject": "Grüße nach Norden", "text": "Ist der Fjord schon zugefroren?"})
ok("Clara schreibt Freya", zeigt(page, "Die Post ist abgeschickt"), fehler(page))
ok("Freya liest den Brief", warte(lambda: "Ist der Fjord schon zugefroren?" in nordland("post")), nordland("post"))
brief = re.search(r"(\S+)  \S+  Clara Voss", nordland("post"))
nordland("post", "senden", "--von", "freya", "--an", "clara.voss@wsc-a.test", "--betreff", "Re: Grüße nach Norden", "--text", "Seit gestern.", *(["--antwort", brief.group(1)] if brief else []))
ok("Clara bekommt die Antwort", warte(lambda: zeigt(mia.seite("post"), "Freya Nord")), fehler(mia.seite("post")))

# ---------------------------------------------------------------------------------------------------------------------
title("6. Visa in beide Richtungen, ein Vertrag über eine gestörte Leitung")
page = mia.sende("vorgaenge/neu/visa.application", "Absenden", {"party_authority": "hafenamt@node.test", "purpose": "Nordlichter ansehen", "arrival": "2027-02-01", "departure": "2027-02-09"})
ok("Clara beantragt ein Visum in Nordland", zeigt(page, "Nordlichter ansehen", "Eingereicht"), fehler(page))
visum = nummer(page)
handelt(visum, "grant", "--als", "hafenamt", "--feld", "validFrom=2020-01-01", "--feld", "validUntil=2099-12-31")
ok("Nordland erteilt es", warte(lambda: zeigt(mia.seite("vorgaenge/" + visum), "Erteilt")), (akte(visum), fehler(mia.seite("vorgaenge/" + visum))))
nachweis = next(n for n in re.findall(r"nachweise/[0-9a-zA-Z_.-]{16,}", mia.seite("nachweise").text) if "Nordlichter ansehen" in mia.seite(n).plain())
page = mia.seite(nachweis)
code = html.unescape(re.search(r"<textarea[^>]*>\s*([^<]{100,})</textarea>", mia.get(verweis_mit_text(page, "Vorzeigen")).text if "<textarea" not in page.text else page.text).group(1)).strip()
page = hopfen.sende("nachweise/pruefen", "Prüfen", {"code": code})
ok("Brauland prüft Nordlands Visum", zeigt(page, "Echt und gültig"), fehler(page))
page = tanne.sende("nachweise/pruefen", "Prüfen", {"code": code})
ok("Talmark kennt Nordland nicht und sagt das", "Der ausstellende Staat ist hier nicht bekannt." in page.plain(), fehler(page))
handelt(visum, "revoke", "--als", "hafenamt", "--feld", "reason=Der Sturm ist zu stark.")
ok("Nordland widerruft, Clara sieht es", warte(lambda: zeigt(mia.seite("vorgaenge/" + visum), "Widerrufen", "Der Sturm ist zu stark.")), fehler(mia.seite("vorgaenge/" + visum)))

visum = nordland("vorgang", "eroeffnen", "visa.application", "--als", "freya", "--rolle", "authority=fremdenamt@sta-a.test", "--feld", "purpose=Braumesse", "--feld", "arrival=2027-03-01")
page = warte(lambda: (lambda p: p if zeigt(p, "Braumesse", "Eingereicht") else None)(hopfen.seite("vorgaenge/" + visum)))
ok("Freyas Antrag liegt in Brauland", bool(page), visum)
page = hopfen.sende("vorgaenge/" + visum, "Visum erteilen", {"validFrom": "2020-01-01", "validUntil": "2099-12-31"})
ok("Freya hat ein gültiges Visum", warte(lambda: re.search(r"valid .*Freya Nord", nordland("nachweis"))), nordland("nachweis"))
hopfen.sende("vorgaenge/" + visum, "Visum widerrufen", {"reason": "Die Messe fällt aus."})
ok("und erfährt vom Widerruf", warte(lambda: re.search(r"revoked .*Freya Nord", nordland("nachweis"))), nordland("nachweis"))

page = mia.sende("vorgaenge/neu/treaty", "Absenden", {"as": kennung[forum] + ".state", "party_party": "node.test", "name": "Fischereiabkommen", "text": "Alle dürfen fischen."})
ok("Valdoria schlägt ein Abkommen vor", zeigt(page, "Fischereiabkommen", "Verhandlung"), fehler(page))
vertrag = nummer(page)
leitung(node="doppelt", wsc_a="doppelt")
warte(lambda: "Fischereiabkommen" in akte(vertrag))
handelt(vertrag, "revise", "--als", "staat", "--feld", "name=Fischereiabkommen", "--feld", "text=Alle dürfen maßvoll fischen.")
ok("Nordland ändert den Text", warte(lambda: zeigt(mia.seite("vorgaenge/" + vertrag), "Alle dürfen maßvoll fischen.")), (akte(vertrag), fehler(mia.seite("vorgaenge/" + vertrag))))


def eintraege():
    return len(mia.seite(f"vorgaenge/{vertrag}/beleg").json().get("entries", []))


for knopf, aktion in (("Fassung zustimmen", "agree"), ("Unterzeichnen", "sign"), ("Ratifikation erklären", "ratify")):
    vorher = eintraege()
    mia.sende("vorgaenge/" + vertrag, knopf)
    warte(lambda: f"Eintrag {vorher + 1}" in akte(vertrag))
    handelt(vertrag, aktion, "--als", "staat")
    warte(lambda: eintraege() == vorher + 2)
leitung()
ok("beide haben ratifiziert", warte(lambda: zeigt(mia.seite("vorgaenge/" + vertrag), "In Kraft")) and "In Kraft" in akte(vertrag), (akte(vertrag), fehler(mia.seite("vorgaenge/" + vertrag))))
nordland("vorgang", "beleg", vertrag, "/srv/ergebnis/abkommen-nordland.json")
belege = [mia.seite(f"vorgaenge/{vertrag}/beleg").json(), json.load(open("/srv/ergebnis/abkommen-nordland.json"))]
json.dump(belege[0], open("/srv/ergebnis/abkommen-forum.json", "w"))
ok("Forum und Nordland haben dieselbe Akte", belege[0]["entries"] == belege[1]["entries"] and len(belege[0]["entries"]) == 8, [len(b["entries"]) for b in belege])

# ---------------------------------------------------------------------------------------------------------------------
title("6. Das Kontor in Nordland kauft bei der automatischen Brauerei")


def vorrat():
    return float(re.search(r"Brauerei Altfeld ([\d.]+) Kisten?\b", hopfen.seite("wirtschaft/lager").plain()).group(1).replace(".", ""))


vorher = vorrat()
brauer, zentralbank = "brauerei.altfeld@sta-a.test", "zentralbank.freistaat.brauland@sta-a.test"
konto = nordland("vorgang", "eroeffnen", "bank.account", "--als", "kontor", "--rolle", "bank=" + zentralbank, "--feld", "accountKind=current", "--feld", "currency=BRT")
ok("Kontor Nordland hat ein Konto in Brauland", warte(lambda: "accountNumber" in akte(konto)), akte(konto) if "-" in konto else konto)
kontonummer = re.search(r"accountNumber: (\S.*)", akte(konto)).group(1).strip()
page = brau_chef.sende("bank/waehrung", "Buchen", {"direction": "in", "amount[amount]": "1000", "account": kontonummer, "reason": "Eröffnung"})
ok("es bekommt Startgeld", zeigt(page, "Die Geldmenge ist geändert"), fehler(page))
bestellung = nordland("vorgang", "eroeffnen", "trade.order", "--als", "kontor", "--rolle", "seller=" + brauer, "--json", json.dumps({"items": [{"name": "Bier", "quantity": "20", "unit": "Kiste", "unitPrice": geld("12.40"), "category": "beverages"}], "decimals": 2, "netTotal": geld("248.00")}))
ok("die Brauerei bestätigt von selbst", warte(lambda: "Bestätigt" in akte(bestellung), 30), akte(bestellung) if "-" in bestellung else bestellung)
rechnung = warte(lambda: (re.findall(r"(\S+)  issued ", nordland("vorgang")) or [None])[0])
ok("die Rechnung ist da, Nordland rechnet sie nach", bool(rechnung) and "Die Rechnung stimmt." in nordland("vorgang", "nachrechnen", rechnung), nordland("vorgang"))
ziel = {name: json.loads(wert) if wert.startswith("{") else wert for name, wert in re.findall(r"^  (payeeBank|payeeAccount): (.*)$", akte(rechnung), re.M)}
zahlung = nordland("vorgang", "eroeffnen", "payment.transfer", "--als", "kontor", "--rolle", "payerBank=" + zentralbank, "--rolle", "payeeBank=" + ziel["payeeBank"]["id"], "--rolle", "payee=" + brauer, "--related", rechnung,
    "--json", json.dumps({"amount": geld("248.00"), "payerAccount": kontonummer, "payeeAccount": ziel["payeeAccount"], "purpose": "Bier", "invoice": rechnung}))
ok("das Kontor bezahlt per Überweisung", warte(lambda: "Gutgeschrieben" in akte(zahlung)), akte(zahlung) if "-" in zahlung else zahlung)
ok("die Rechnung ist bezahlt", warte(lambda: "Bezahlt" in akte(rechnung)), akte(rechnung))
ok("die Brauerei versendet", warte(lambda: "In Lieferung" in akte(bestellung), 30), akte(bestellung))
lieferung = re.search(r"\"deliveryNote\":\"([^\"]+)\"|deliveryNote: (\S+)", akte(bestellung))
handelt(bestellung, "receive", "--als", "kontor", "--json", json.dumps({"deliveryNote": next(g for g in lieferung.groups() if g), "received": [{"position": 1, "quantity": "20"}]}) if lieferung else "{}")
handelt(bestellung, "complete", "--als", "kontor")
ok("20 Kisten sind angekommen und in Brauland abgebucht", warte(lambda: vorrat() == vorher - 20 and "Abgeschlossen" in akte(bestellung)), (vorher, vorrat(), akte(bestellung)))
ok("in Nordland ist kein Vorgang angehalten", "ANGEHALTEN" not in nordland("vorgang"), nordland("vorgang"))

# ---------------------------------------------------------------------------------------------------------------------
title("6. Das unabhängige Prüfprogramm prüft Belege und das Forum")


def pruefprogramm(*angaben, schluessel=""):
    # Der Zugangsschlüssel steht nur in der Umgebung, nie im Aufruf.
    lauf = subprocess.run(["/srv/node", "/srv/conformance/pruefen.mjs", *angaben], capture_output=True, text=True, env=os.environ | {"NODE_EXTRA_CA_CERTS": "/srv/ca/ca.crt", "PRUEF_ZUGANGSSCHLUESSEL": schluessel})
    return lauf.returncode, lauf.stdout + lauf.stderr


code, text = pruefprogramm("datei", "/srv/ergebnis/abkommen-forum.json", "--vergleich", "/srv/ergebnis/abkommen-nordland.json")
ok("das Abkommen ist gültig, beide Fassungen stimmen überein", code == 0, text[-1500:])
if os.path.exists("/srv/ergebnis/vertrag.json"):
    code, text = pruefprogramm("datei", "/srv/ergebnis/vertrag.json")
    ok("der Vertrag aus Fall 2 ist gültig", code == 0, text[-1500:])
page = forum_leitung.sende("behoerden/neu", "Anlegen", {"name": "Prüfstelle Valdoria", "description": "Bearbeitet Anträge des Prüfprogramms."})
figur = forum_leitung.sende("figuren/neu", "Anlegen", {"name": "Lena Prüf"})
page = forum_leitung.sende(page, "Vollmacht erteilen", {"holder": "lena.pruef@wsc-a.test", "title": "Prüferin", "scopes[]": ["*"]})
ok("Valdoria hat eine Prüfstelle", zeigt(page, "Lena Prüf"), fehler(page))
page = forum_leitung.sende("anwendungen/neu", "Anschließen", {"name": "Kompatibilitätstest", "entity": wert(forum_leitung.seite("anwendungen/neu"), "Anschließen", "entity", "Prüfstelle Valdoria"), "scopes[]": ["*"]})
zugang = (re.findall(r"mulink_[A-Za-z0-9_-]{20,}", page.text) or [""])[0]
schnittstelle = (re.findall(r"https://wsc-a\.test/[^\s\"<]*mulink-api/[a-z0-9.-]+/api", html.unescape(page.text)) or [""])[0]
ok("die Prüfstelle hat eine Anwendung mit Zugangsschlüssel", zugang != "" and schnittstelle != "", fehler(page))
code, text = pruefprogramm("server", "wsc-a.test", "--schnittstelle", schnittstelle, "--adresse", "pruefung.test", "--port", "8190", "--lauschen", "0.0.0.0", "--behoerde", "pruefstelle.valdoria@wsc-a.test", "--empfaenger", "clara.voss@wsc-a.test",
    "--annahme-befehl", "python3 -B /srv/gesamt/bedienen.py annehmen", "--handlungs-befehl", "python3 -B /srv/gesamt/bedienen.py handeln", "--json", "/srv/ergebnis/kompatibilitaet-forum.json", schluessel=zugang)
open("/srv/ergebnis/kompatibilitaet-forum.txt", "w").write(text)
ok("das Forum besteht den Kompatibilitätstest", code == 0, "\n".join(z for z in text.splitlines() if "✗" in z or "MUSS" in z)[-1700:])
print("         " + " ".join(text.strip().splitlines()[-3:]))
