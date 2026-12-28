"""Bedient Forum und eigenständige Anwendung mit denselben Befehlen, so wie ein Browser es täte."""
import json
import os
import re
import sys
import time
import urllib.request

sys.path.insert(0, "/srv/tools")
from wsc import *  # noqa: E402,F403  Browser und Formulare aus tests/woltlab/tools

passed = failed = 0
started = time.time()


def ok(what, condition, detail=""):
    global passed, failed
    if condition:
        passed += 1
        print(f"  ok      {what}", flush=True)
    else:
        failed += 1
        print(f"  FEHLER  {what}: {str(detail)[:1800]}", flush=True)
    return condition


def title(text):
    print(f"\n{text} ({time.time() - started:.0f} s)", flush=True)


def finish():
    print(f"\n{passed} Prüfungen bestanden, {failed} gescheitert, {time.time() - started:.0f} Sekunden.")
    sys.exit(1 if failed else 0)


# So zeigen die Seiten, dass die Antwort des Protokollführers noch fehlt.
OFFEN = re.compile(r"“ wird an .{1,80}? übermittelt\.|\bWird übermittelt\b|wird noch übermittelt")


class Visitor(Browser):
    """Ein angemeldeter Besucher eines Staates. `seite()` nimmt überall dieselben Routen."""

    def __init__(self, site):
        super().__init__(site.base)
        self.site = site

    def post(self, path, fields, files=None, follow=5, headers=None, token=None):
        return super().post(path, fields, files, follow, headers, self.site.forum if token is None else token)

    def seite(self, route="", **query):
        return self.get(self.site.route(route, query))

    def sende(self, route, knopf, values=None, files=None, abwarten=True, **query):
        """Klickt einen Knopf und wartet, bis der Protokollführer den Schritt bestätigt hat.

        Zustellen kann ihn auch der Cronjob. Dann antwortet die Seite schon, bevor die Bestätigung da ist
        (Spezifikation, Kapitel 10, Abschnitt 4). Bei gestörter Leitung hilft `abwarten=False`.
        """
        page = route if isinstance(route, Response) else self.seite(route, **query)
        page = submit(self, page, knopf, values, files)
        ende = time.time() + 20
        while abwarten and OFFEN.search(page.plain()) and time.time() < ende:
            time.sleep(0.2)
            page = self.get(page.url)
        return page

    def handelt_als(self, name):
        page = self.seite("")
        for form in forms(page):
            if "figur-wechseln" in form["action"] and name in form["text"]:
                # Das Forum hat eine Auswahlliste, die eigenständige Anwendung ein Formular je Figur.
                values = {"figure": choice(page, "figur-wechseln", "figure", name)} if form["choices"] else {}
                return submit(self, page, "figur-wechseln" if values else name, values)
        return page


class Site:
    def __init__(self, base, forum):
        self.base, self.forum = base, forum
        self.host = base.removeprefix("https://").strip("/")

    def route(self, route, query=None):
        query = urllib.parse.urlencode(query or {}, doseq=True)
        if self.forum:
            return "index.php?mulink/" + (route.strip("/") + "/" if route else "") + ("&" + query if query else "")
        return route + ("?" + query if query else "")

    def login(self, name, password):
        visitor = Visitor(self)
        if self.forum:
            Browser.login(visitor, name, password)
        else:
            page = visitor.sende("anmelden", "Anmelden", {"login": name, "password": password})
            if "Abmelden" not in page.plain():
                raise SystemExit(f"Anmeldung als {name} gescheitert: {page.plain()[-600:]}")
        return visitor

    def guest(self):
        return Visitor(self)


def zeigt(response, *texts):
    page = response.plain()
    return response.status == 200 and all(text in page for text in texts)


def fehler(response):
    """Kurzer Auszug für die Meldung einer gescheiterten Prüfung."""
    found = re.findall(r'class="(?:innerError|mu-error)[^"]*"[^>]*>(.*?)</', response.text, re.S) + re.findall(r'role="alert"[^>]*>(.*?)</p>', response.text, re.S)
    return (response.status, response.url, [html.unescape(re.sub(r"<[^>]+>", "", e)).strip() for e in found], response.plain()[-1300:])


def verweis(response, part, index=0):
    """Adresse eines Verweises, der `part` als Muster enthält."""
    found = re.findall(r'href="([^"]*' + part + r'[^"]*)"', response.text)
    if len(found) <= index:
        raise SystemExit(f"Kein Verweis mit „{part}“ auf {response.url}: {response.plain()[-1200:]}")
    return urllib.parse.urljoin(response.url, html.unescape(found[index]))


def verweis_mit_text(response, text):
    for target, name in re.findall(r'<a[^>]*href="([^"]*)"[^>]*>(.*?)</a>', response.text, re.S):
        if text in html.unescape(re.sub(r"<[^>]+>", " ", name)):
            return urllib.parse.urljoin(response.url, html.unescape(target))
    raise SystemExit(f"Kein Verweis „{text}“ auf {response.url}: {response.plain()[-1200:]}")


def leitung(**modes):
    """Störung einstellen, zum Beispiel leitung(sta_a=("verloren", 3))."""
    names = {"wsc_a": "wsc-a.test", "wsc_b": "wsc-b.test", "sta_a": "sta-a.test", "sta_b": "sta-b.test", "node": "node.test"}
    wanted = {names[k]: {"mode": v, "count": None} if isinstance(v, str) else {"mode": v[0], "count": v[1]} for k, v in modes.items()}
    urllib.request.urlopen(urllib.request.Request("http://leitung:8080/", json.dumps(wanted).encode(), method="POST"), timeout=10).read()


def mitschnitt():
    return json.loads(urllib.request.urlopen("http://leitung:8080/mitschnitt", timeout=30).read())
