"""Abnahmefall 4: Talmark hat keine Wirtschaft. Kommunikation, Verwaltung und eine eigene Erweiterung laufen trotzdem."""
import shutil

# ---------------------------------------------------------------------------------------------------------------------
title("4. Talmark ohne Wirtschaft: Nachrichten, Post, Verwaltung")
page = tanne.seite("")
ok("Talmark hat kein Menü Wirtschaft", page.status == 200 and "bank/konten" not in page.text and tanne.seite("wirtschaft").status == 404, fehler(page))
page = tal_chef.sende(f"behoerden/{kennung[tal]}.state/aemter/neu", "Amt schaffen", {"title": "Pressesprecher", "scopes[]": ["events.publish"]})
page = tal_chef.sende(page, "Besetzen", {"holder": "nils.ahorn@sta-b.test"})
ok("Nils spricht für Talmark", zeigt(page, "Pressesprecher"), fehler(page))
neu = tanne.seite("nachrichten/neu")
page = tanne.sende(neu, "Veröffentlichen", {"source": wert(neu, "Veröffentlichen", "source", "Talmark"), "topic": "news.announcement", "title": "Der Pass über den Kamm ist offen", "summary": "Ab heute rollt der Verkehr wieder.", "body": "Die Schneeräumung ist fertig."})
ok("Talmark gibt etwas bekannt", zeigt(page, "Der Beitrag ist veröffentlicht."), fehler(page))
ok("das Forum zeigt die Bekanntmachung", warte(lambda: zeigt(mia.seite("nachrichten"), "Der Pass über den Kamm ist offen")), fehler(mia.seite("nachrichten")))
page = tanne.sende("post/neu", "Absenden", {"to": "clara.voss@wsc-a.test", "subject": "Besuch im Frühjahr", "text": "Der Pass ist wieder offen. Kommen Sie?"})
ok("Nils schreibt Clara", zeigt(page, "Die Post ist abgeschickt"), fehler(page))
ok("Clara liest den Brief im Forum", warte(lambda: zeigt(mia.seite("post"), "Besuch im Frühjahr")), fehler(mia.seite("post")))
page = mia.sende(mia.get(verweis_mit_text(mia.get(verweis_mit_text(mia.seite("post"), "Besuch im Frühjahr")), "Antworten")), "Absenden", {"text": "Gern, im Mai."})
ok("Clara antwortet", zeigt(page, "Die Post ist abgeschickt"), fehler(page))
ok("die Antwort ist in Talmark", warte(lambda: zeigt(tanne.seite("post"), "Clara Voss")), fehler(tanne.seite("post")))

page = tal_chef.sende("behoerden/neu", "Anlegen", {"name": "Bergamt", "description": "Vergibt Genehmigungen für Touren."})
page = tal_chef.sende(page, "Vollmacht erteilen", {"holder": "nils.ahorn@sta-b.test", "title": "Bergmeister", "scopes[]": ["*"]})
ok("Nils leitet das Bergamt", zeigt(page, "Nils Ahorn", "Bergmeister"), fehler(page))
neu = tal_chef.seite("leistungen/bearbeiten")
page = tal_chef.sende(neu, "Speichern", {"type": "application.general", "institution": wert(neu, "Speichern", "institution", "Bergamt"), "title": "Tourengenehmigung", "description": "Nennen Sie Route und Tag.", "active": "1"})
ok("das Bergamt bietet eine Leistung an", zeigt(page, "Tourengenehmigung"), fehler(page))
page = mia.seite("leistungen", staat=kennung[tal])
ok("das Forum zeigt Talmarks Leistungen", zeigt(page, "Tourengenehmigung"), fehler(page))
page = mia.sende(mia.get(verweis(page, "vorgaenge/neu/application.general")), "Absenden", {"subject": "Kammweg am 3. Mai", "text": "Eine Person, ein Tag."})
ok("Clara stellt den Antrag", zeigt(page, "Kammweg am 3. Mai", "Eingereicht"), fehler(page))
antrag = "vorgaenge/" + nummer(page)
page = tanne.sende(antrag, "Antrag bewilligen", {"decision": "Bewilligt. Nehmen Sie Steigeisen mit."})
ok("Nils bewilligt", zeigt(page, "Bewilligt"), fehler(page))
abgeglichen(antrag, mia, tanne)
ok("Clara liest den Bescheid", zeigt(mia.seite(antrag), "Nehmen Sie Steigeisen mit."), fehler(mia.seite(antrag)))

# ---------------------------------------------------------------------------------------------------------------------
title("4. Eine eigene Erweiterung, abgetippt aus der Anleitung")
anleitung = open("/srv/docs/ENTWICKLER.md", encoding="utf-8").read()
manifest, art, zusatz, klasse, einstellungen = [b for _, b in re.findall(r"^```(json|php)\n(.*?)^```$", anleitung, re.S | re.M)]
ordner = "/srv/sta-b/mulink/module/tauschring"
shutil.rmtree(ordner, ignore_errors=True)
for unter in ("types", "src"):
    os.makedirs(f"{ordner}/{unter}")
open(ordner + "/module.json", "w").write(json.dumps(json.loads(manifest) | json.loads(zusatz) | json.loads(einstellungen)))
open(ordner + "/types/example.tauschring.swap.json", "w").write(art)
open(ordner + "/src/Tauschring.php", "w").write(klasse)
ok("neue Dateien allein ändern nichts", tanne.seite("tauschring").status == 404)
page = tal_chef.get(verweis(tal_chef.seite("verwaltung/module"), "verwaltung/module/tauschring"))
page = tal_chef.sende(page, "Einschalten")
ok("Talmark schaltet den Tauschring ein", zeigt(page, "Das Modul ist eingeschaltet."), fehler(page))
ok("seine Einstellung steht auf der Seite des Moduls", zeigt(tal_chef.seite("verwaltung/module/tauschring"), "Wünsche je Figur"))
page = tanne.sende("vorgaenge/neu/example.tauschring:swap", "Absenden", {"party_taker": "clara.voss@wsc-a.test", "offer": "Zwei Bergkristalle", "wish": "Ein Fischernetz"})
ok("Nils bietet einen Tausch an", zeigt(page, "Zwei Bergkristalle"), fehler(page))
tausch = "vorgaenge/" + nummer(page)
abgeglichen(tausch, mia, tanne)
page = mia.sende(tausch, "Annehmen")
ok("Clara nimmt im Forum an, das den Tauschring nicht kennt", zeigt(page, "Getauscht"), fehler(page))
ok("Talmark führt ihn in der eigenen Liste", warte(lambda: zeigt(tanne.seite("tauschring"), "Zwei Bergkristalle gegen Ein Fischernetz")), fehler(tanne.seite("tauschring")))
page = tal_chef.sende("verwaltung/module/tauschring", "Ausschalten")
ok("ausgeschaltet verschwindet die Seite, der Vorgang bleibt lesbar", tanne.seite("tauschring").status == 404 and zeigt(tanne.seite(tausch), "Getauscht"), fehler(tanne.seite(tausch)))
tal_chef.sende("verwaltung/module/tauschring", "Einschalten")
ok("wieder eingeschaltet ist die Liste noch da", zeigt(tanne.seite("tauschring"), "Zwei Bergkristalle"), fehler(tanne.seite("tauschring")))

# ---------------------------------------------------------------------------------------------------------------------
title("4. Ein Programm verkauft über die Schnittstelle, Talmark schaltet die Wirtschaft ein und aus")
page = hopfen.sende("wirtschaft/unternehmen/neu", "Gründen", {"name": "Hausbrauerei Kranz", "purpose": "Ein Programm braut."})
ok("Otto gründet eine zweite Brauerei", re.search(r"unternehmen/mn_", page.url) is not None, fehler(page))
kranz = re.search(r"unternehmen/(mn_[a-z0-9]+\.[a-z0-9]+)", page.url).group(1)
lager = brau_chef.seite("wirtschaft/lager")
brau_chef.sende(lager, "Buchen", {"holder": wert(lager, "Buchen", "holder", "Hausbrauerei Kranz"), "good": wert(lager, "Buchen", "good", "Bier"), "mode": "in", "quantity": "300", "text": "Anfangsbestand"})
page = hopfen.sende("anwendungen/neu", "Anschließen", {"name": "Brauprogramm", "entity": kranz, "scopes[]": ["trade.order.*", "trade.invoice.*"]})
ok("Otto schließt das Programm an", zeigt(page, "Die Anwendung ist angeschlossen."), fehler(page))
schluessel = re.search(r"mulink_[A-Za-z0-9_-]{20,}", page.text).group(0)
arbeit = "/tmp/brauprogramm"
shutil.rmtree(arbeit, ignore_errors=True)
os.makedirs(arbeit)
json.dump(json.load(open("/srv/examples/brauerei/einstellungen-beispiel.json")) | {
    "schnittstelle": re.search(r"https://sta-a\.test/[^\s\"<]*api", page.text).group(0), "zugangsschluessel": schluessel, "waehrung": "BRT", "steuersatz": 0,
    "konto": konto_von(hopfen, "Hausbrauerei Kranz")}, open(arbeit + "/einstellungen.json", "w"))


def programm():
    """Ein Lauf, wie ihn der Cronjob des Betreibers startet."""
    lauf = subprocess.run(["php", "/srv/examples/brauerei/brauerei.php", arbeit + "/einstellungen.json"], capture_output=True, text=True)
    return " | ".join(re.sub(r"^[\d-]+ [\d:]+ [0-9a-f-]{36} ", "", zeile) for zeile in (lauf.stdout + lauf.stderr).strip().split("\n"))


text = programm()
ok("das Programm meldet sich an und hat nichts zu tun", text == "", text)
adresse = re.search(r"[a-z0-9.-]+@sta-a\.test", hopfen.seite("adressbuch/" + kranz).plain().split("Hausbrauerei Kranz")[-1]).group(0)
page = mia.sende("vorgaenge/neu/trade.order", "Absenden", {"as": wert(mia.seite("vorgaenge/neu/trade.order"), "Absenden", "as", "Hafenschenke"), "party_seller": adresse, "items[0][name]": "Bier", "items[0][quantity]": "40", "items[0][unit]": "Kiste", "remarks": "Für das Hafenfest."})
ok("Clara bestellt 40 Kisten ohne Preis", zeigt(page, "Für das Hafenfest."), fehler(page))
kauf = "vorgaenge/" + nummer(page)
text = programm()
ok("das Programm macht ein Angebot über 500 Brautaler", text == "quote" and warte(lambda: zeigt(mia.seite(kauf), "500,00 BRT")), (text, fehler(mia.seite(kauf))))
page = mia.sende(kauf, "Angebot annehmen")
text = programm()
seite = mia.seite(kauf)
ok("das Programm stellt die Rechnung", "Rechnung gestellt über 500.00 BRT" in text, (text, fehler(seite)))
bestellt = "wirtschaft/bestellungen/" + nummer(seite)
warte(lambda: re.search(r"wirtschaft/rechnungen/[0-9a-f-]{36}", mia.seite(bestellt).text))
page = mia.get(verweis(mia.seite(bestellt), r"wirtschaft/rechnungen/[0-9a-f-]{36}"))
page = mia.sende(page, next(b[2] for f in forms(page) for b in f["buttons"] if b[2].endswith("überweisen")))
ok("Clara überweist", page.status == 200, fehler(page))
laeufe = []
ok("nach dem Geldeingang versendet das Programm von selbst", warte(lambda: laeufe.append(programm()) or "ship" in laeufe[-1]), laeufe)
warte(lambda: "Eingang bestätigen" in mia.seite(bestellt).text)
page = mia.sende(bestellt, "Eingang bestätigen")
text = programm()
ok("nach dem Eingang schließt es ab", text == "complete" and warte(lambda: zeigt(mia.seite(kauf), "Abgeschlossen")), (text, fehler(mia.seite(kauf))))
text = programm()
ok("ein weiterer Lauf ändert nichts", text == "", text)



def rechnung_an_nils():
    form = hopfen.seite("wirtschaft/rechnungen/neu")
    return hopfen.sende(form, "Rechnung stellen", {
        "issuer": wert(form, "Rechnung stellen", "issuer", "Hausbrauerei Kranz"), "recipient": "nils.ahorn@sta-b.test",
        "items[0][name]": "Fassanstich", "items[0][quantity]": "1", "items[0][unit]": "Stück", "items[0][unitPrice][amount]": "30"})


page = rechnung_an_nils()
ok("Talmark ohne Wirtschaft nimmt keine Rechnungen an, Otto erfährt den Grund", "Talmark bietet „Rechnung“ nicht an." in page.plain(), fehler(page))
page = tal_chef.sende("verwaltung/module/wisim", "Einschalten")
ok("Talmark schaltet die Wirtschaft später ein, zuerst ganz von Hand", zeigt(page, "Das Modul ist eingeschaltet."), fehler(page))
page = warte(lambda: (lambda p: p if "Talmark bietet" not in p.plain() else None)(rechnung_an_nils()))
ok("jetzt kommt die Rechnung an", bool(page) and zeigt(page, "Fassanstich"), page and fehler(page))
handrechnung = "wirtschaft/rechnungen/" + nummer(page)
abgeglichen(handrechnung, hopfen, tanne)
page = tanne.sende(handrechnung, "Zahlung melden", {"method": "cash"})
ok("Nils zahlt bar und meldet es", zeigt(page, "Zahlung gemeldet"), fehler(page))
page = hopfen.sende(handrechnung, "Eingang bestätigen")
ok("Otto bestätigt den Eingang", zeigt(page, "Bezahlt") and warte(lambda: zeigt(tanne.seite(handrechnung), "Bezahlt")), fehler(page))
tal_chef.sende("verwaltung/module/wisim", "Ausschalten")
ok("die Bank bleibt, bis Talmark auch sie ausschaltet", tanne.seite("bank/konten").status == 200)
tal_chef.sende("verwaltung/module/bank", "Ausschalten")
ok("wieder ohne Wirtschaft bleibt die Akte lesbar", zeigt(tanne.seite("vorgaenge/" + nummer(page)), "Fassanstich", "Bezahlt"), fehler(tanne.seite("vorgaenge/" + nummer(page))))

# ---------------------------------------------------------------------------------------------------------------------
title("4. Rücksprung auf eine alte Sicherung, neuer Schlüssel")
page = mia.sende("vorgaenge/neu/application.general", "Absenden", {"party_authority": "bergamt@sta-b.test", "subject": "Zweite Tour", "text": "Diesmal zu zweit."})
offen = "vorgaenge/" + nummer(page)
tanne.sende(offen, "Rückfrage stellen", {"question": "Wer kommt mit?"})
abgeglichen(offen, mia, tanne)
sicherung = tal_chef.sende("verwaltung/sicherung", "Sicherung laden", {"password": "Bergfest-Bergfest", "repeat": "Bergfest-Bergfest", "current": KENNWORT})
ok("Talmark sichert mitten im Vorgang", sicherung.status == 200 and len(sicherung.body) > 5000, fehler(sicherung))
mia.sende(offen, "Rückfrage beantworten", {"answer": "Nora Feld."})
page = tanne.sende(offen, "Antrag bewilligen", {"decision": "Bewilligt für zwei."})
ok("danach geht der Vorgang weiter", zeigt(page, "Bewilligt für zwei."), fehler(page))
abgeglichen(offen, mia, tanne)
vorher = mia.seite(offen + "/beleg").json()["entries"]
page = tal_chef.sende("verwaltung/sicherung", "Einspielen", {"password": "Bergfest-Bergfest", "current": KENNWORT, "sure": "1"}, files={"file": ("alt.mu", sicherung.body)})
ok("Talmark spielt die alte Sicherung ein", page.status == 200, fehler(page))
tal_chef, tanne = tal.login("Leitung", KENNWORT), tal.login("Tanne", KENNWORT)
ok("die fehlenden Schritte kommen vom Partner zurück", warte(lambda: zeigt(tanne.seite(offen), "Bewilligt für zwei.", "Nora Feld."), 40), fehler(tanne.seite(offen)))
nachher = [p.seite(offen + "/beleg").json()["entries"] for p in (mia, tanne)]
ok("beide Akten sind wieder gleich, nichts ist umgeschrieben", nachher[0] == nachher[1] == vorher, [len(n) for n in nachher] + [len(vorher)])
page = tal_chef.sende("verwaltung/schluessel", "Schlüssel tauschen", {"reason": "compromised", "current": KENNWORT})
ok("Talmark tauscht seinen Schlüssel", zeigt(page, "Widerrufen"), fehler(page))
page = tanne.sende("post/neu", "Absenden", {"to": "clara.voss@wsc-a.test", "subject": "Neues Siegel", "text": "Mit neuem Schlüssel unterschrieben."})
ok("Post mit dem neuen Schlüssel kommt an", warte(lambda: zeigt(mia.seite("post"), "Neues Siegel")), fehler(mia.seite("post")))
page = mia.sende("vorgaenge/neu/application.general", "Absenden", {"party_authority": "bergamt@sta-b.test", "subject": "Dritte Tour", "text": "Wieder allein."})
ok("auch neue Anträge laufen weiter", zeigt(page, "Dritte Tour", "Eingereicht"), fehler(page))
