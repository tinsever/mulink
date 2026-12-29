"""Bedient eine Testinstallation über HTTP, so wie ein Browser es täte. Nur Standardbibliothek."""
import html
import html.parser
import json
import os
import re
import urllib.error
import urllib.parse
import urllib.request
import uuid


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class Response:
    def __init__(self, status, headers, body, url):
        self.status, self.headers, self.body, self.url = status, headers, body, url

    @property
    def text(self):
        return self.body.decode("utf-8", "replace")

    @property
    def location(self):
        value = self.headers.get("Location")
        return urllib.parse.urljoin(self.url, value) if value else ""

    def json(self):
        return json.loads(self.body)

    def plain(self):
        """Sichtbarer Text der Seite."""
        page = re.sub(r"<script.*?</script>|<style.*?</style>|<template.*?</template>", " ", self.text, flags=re.S)
        return re.sub(r"\s+", " ", html.unescape(re.sub(r"<[^>]+>", " ", page))).strip()

    def errors(self):
        """Meldungen an den Feldern, im Administrationsbereich und auf den eigenen Seiten."""
        return [html.unescape(re.sub(r"<[^>]+>", "", e)).strip() for e in re.findall(r'class="(?:innerError|mu-error)[^"]*"[^>]*>(.*?)</small>', self.text, re.S)]


class Browser:
    """Ein Besucher mit eigenen Cookies."""

    AJAX = {"X-Requested-With": "XMLHttpRequest", "Accept": "application/json"}

    def __init__(self, base):
        self.base = base
        self.cookies = {}
        self.opener = urllib.request.build_opener(NoRedirect)

    def url(self, path):
        return path if path.startswith("http") else self.base + path

    def raw(self, method, path, data=None, headers=None, follow=0):
        url = self.url(path)
        hdrs = {"User-Agent": "Mozilla/5.0 (Pruefung)", "Accept-Language": "de", "Accept": "text/html,*/*;q=0.8"}
        if self.cookies:
            hdrs["Cookie"] = "; ".join(f"{k}={v}" for k, v in self.cookies.items())
        hdrs.update(headers or {})
        request = urllib.request.Request(url, data=data, headers=hdrs, method=method)
        try:
            response = self.opener.open(request, timeout=600)
        except urllib.error.HTTPError as error:
            response = error
        for value in response.headers.get_all("Set-Cookie") or []:
            name, _, rest = value.partition("=")
            content = rest.split(";", 1)[0]
            if "Max-Age=0" in value or "expires=Thu, 01 Jan 1970" in value or "expires=Thu, 01-Jan-1970" in value:
                self.cookies.pop(name.strip(), None)
            else:
                self.cookies[name.strip()] = content
        result = Response(response.status, response.headers, response.read(), url)
        if follow and result.status in (301, 302, 303, 307, 308) and result.location:
            return self.raw("GET", result.location, follow=follow - 1)
        return result

    def get(self, path, follow=5, headers=None):
        return self.raw("GET", path, headers=headers, follow=follow)

    def post(self, path, fields, files=None, follow=5, headers=None, token=True):
        fields = [(k, v) for k, v in (fields.items() if isinstance(fields, dict) else fields)]
        if token and not any(k == "t" for k, _ in fields):
            fields.append(("t", self.token()))
        if files is None:
            body = urllib.parse.urlencode(fields).encode()
            kind = "application/x-www-form-urlencoded"
        else:
            boundary = uuid.uuid4().hex
            parts = [f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode() for k, v in fields]
            for name, (filename, content) in files.items():
                parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"; filename="{filename}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode() + content + b"\r\n")
            body = b"".join(parts) + f"--{boundary}--\r\n".encode()
            kind = f"multipart/form-data; boundary={boundary}"
        return self.raw("POST", path, body, {"Content-Type": kind, **(headers or {})}, follow)

    def token(self):
        if "XSRF-TOKEN" not in self.cookies:
            self.get("index.php?login/")
        return urllib.parse.unquote(self.cookies.get("XSRF-TOKEN", ""))

    def login(self, username, password, acp=False):
        path = ("acp/" if acp else "") + "index.php?login/"
        self.get(path)
        result = self.post(path, {"username": username, "password": password}, follow=0)
        if result.status not in (302, 303):
            raise SystemExit(f"Anmeldung als {username} gescheitert ({result.status}): {result.errors() or result.plain()[:400]}")
        return self


def hidden_inputs(page):
    return {m.group(1): html.unescape(m.group(2)) for m in re.finditer(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', page)}


def run_queue(browser, url, data, verbose=True, defaults=False):
    """Arbeitet eine Warteschlange der Paketverwaltung ab. `defaults` bestätigt Rückfragen mit den Vorgaben, etwa den Ordner einer Anwendung."""
    last = None
    queue = data.get("queueID", "")
    for _ in range(5000):
        response = browser.post(url, data, headers=Browser.AJAX, follow=0, token=False)
        try:
            result = response.json()
        except json.JSONDecodeError:
            raise SystemExit(f"Keine JSON-Antwort ({response.status}): {response.plain()[:3000]}")
        action = re.sub(r"<[^>]+>", "", result.get("currentAction") or "")
        if verbose and action and action != last:
            last = action
            print("  ", html.unescape(action), flush=True)
        if result.get("step") == "success":
            return
        asked = re.findall(r'<input type="text"[^>]*name="([^"]+)"[^>]*value="([^"]*)"', result.get("innerTemplate") or "")
        if defaults and asked and not any(name in data for name, _ in asked):
            data = {"queueID": result.get("queueID", queue), "step": result["step"], "node": result.get("node", "")} | {name: html.unescape(value) for name, value in asked}
            continue
        if result.get("innerTemplate"):
            raise SystemExit("Die Installation fragt nach: " + re.sub(r"<[^>]+>", " ", result["innerTemplate"])[:1500])
        if "step" not in result:
            raise SystemExit("Unerwartete Antwort: " + response.text[:3000])
        data = {"queueID": result.get("queueID", queue), "step": result["step"], "node": result.get("node", "")}
    raise SystemExit("Die Warteschlange endet nicht.")


def setup(base):
    """Führt die Einrichtung der WoltLab Suite im Entwicklermodus aus."""
    browser = Browser(base)
    page = browser.get("install.php?dev=1").text
    for _ in range(200):
        if 'name="action" value="WCFSetup"' in page:
            break
        fields = hidden_inputs(page)
        if "step" not in fields:
            raise SystemExit("Die Einrichtung kommt nicht voran: " + Response(0, {}, page.encode(), "").plain()[:3000])
        page = browser.post("install.php", fields, token=False).text
    else:
        raise SystemExit("Die Einrichtung endet nicht.")
    match = re.search(r"WCF\.ACP\.Package\.Installation\((\d+)\)", browser.get("acp/index.php?action=WCFSetup").text)
    if not match:
        raise SystemExit("Die Warteschlange der Einrichtung fehlt.")
    run_queue(browser, "acp/index.php?install-package/&t=" + urllib.parse.quote(browser.token(), safe=""), {"queueID": match.group(1), "step": "prepare"}, False)


def install_package(browser, archive, verbose=True, defaults=False):
    """Lädt ein Paket im Administrationsbereich hoch und installiert oder aktualisiert es."""
    with open(archive, "rb") as handle:
        content = handle.read()
    response = browser.post("acp/index.php?package-start-install/&action=install", {}, {"uploadPackage": (os.path.basename(archive), content)}, follow=0)
    match = re.search(r"queueID=(\d+)", response.location)
    if not match:
        raise SystemExit(f"{os.path.basename(archive)} abgelehnt ({response.status}): {response.errors() or response.plain()[:3000]}")
    run_queue(browser, "acp/index.php?install-package/&t=" + urllib.parse.quote(browser.token(), safe=""), {"queueID": match.group(1), "step": "prepare"}, verbose, defaults)


def uninstall_package(browser, package_id, verbose=True):
    run_queue(browser, "acp/index.php?uninstall-package/&t=" + urllib.parse.quote(browser.token(), safe=""), {"packageID": str(package_id), "step": "prepare"}, verbose)


class Forms(html.parser.HTMLParser):
    """Liest die Formulare einer Seite mit ihren Vorgaben."""

    def __init__(self, page):
        super().__init__()
        self.forms, self.form, self.select, self.area, self.button, self.label = [], None, None, None, None, None
        self.feed(page)

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == "form":
            # Das Skript des Forums stellt Formulare mit ausdrücklichem GET auf POST um (Core/Bootstrap). `plain` gilt ohne JavaScript.
            plain = (a.get("method") or "get").lower()
            self.form = {"action": a.get("action", ""), "method": "post" if a.get("method", "").lower() == "get" else plain, "plain": plain, "fields": [], "names": set(), "choices": {}, "buttons": [], "text": "", "file": a.get("enctype") == "multipart/form-data"}
            self.forms.append(self.form)
        elif self.form is None:
            return
        elif tag == "input" and a.get("name"):
            kind = a.get("type", "text")
            self.form["names"].add(a["name"])
            if kind in ("checkbox", "radio"):
                self.label = [a.get("value", "on"), ""]
                self.form["choices"].setdefault(a["name"], []).append(self.label)
                if "checked" in a:
                    self.form["fields"].append((a["name"], a.get("value", "on")))
            elif kind not in ("submit", "button", "file", "image"):
                self.form["fields"].append((a["name"], a.get("value") or ""))
        elif tag == "button":
            self.button = [a.get("name"), a.get("value") or "", ""]
            self.form["buttons"].append(self.button)
        elif tag == "textarea" and a.get("name"):
            self.area = [a["name"], ""]
            self.form["names"].add(a["name"])
        elif tag == "select" and a.get("name"):
            self.select = {"name": a["name"], "value": None, "first": None, "multiple": "multiple" in a}
            self.form["names"].add(a["name"])
        elif tag == "option" and self.select is not None:
            value = a.get("value", "")
            self.form["choices"].setdefault(self.select["name"], []).append([value, ""])
            if self.select["first"] is None:
                self.select["first"] = value
            if "selected" in a:
                self.select["value"] = value

    def handle_startendtag(self, tag, attrs):
        self.handle_starttag(tag, attrs)

    def handle_endtag(self, tag):
        if self.form is None:
            return
        if tag == "form":
            self.form = None
        elif tag == "button":
            self.button = None
        elif tag == "label":
            self.label = None
        elif tag == "textarea" and self.area:
            # Der Zeilenumbruch direkt nach dem Öffnen zählt in HTML nicht.
            self.form["fields"].append((self.area[0], self.area[1][1:] if self.area[1].startswith("\n") else self.area[1]))
            self.area = None
        elif tag == "select" and self.select:
            value = self.select["value"] if self.select["value"] is not None or self.select["multiple"] else self.select["first"]
            if value is not None:
                self.form["fields"].append((self.select["name"], value))
            self.select = None

    def handle_data(self, data):
        if self.area is not None:
            self.area[1] += data
        elif self.form is not None:
            self.form["text"] += data
            if self.button is not None:
                self.button[2] += data.strip()
            if self.label is not None:
                self.label[1] += data
            if self.select is not None and self.form["choices"].get(self.select["name"]):
                self.form["choices"][self.select["name"]][-1][1] += data.strip()


def forms(response):
    return Forms(response.text).forms


def submit(browser, response, needle, values=None, files=None, follow=5, script=True):
    """Füllt das Formular aus, in dem `needle` als Text oder in der Adresse vorkommt, und sendet es ab. `script=False` gilt für Browser ohne JavaScript."""
    values = dict(values or {})
    found = [f for f in forms(response) if needle in f["text"] or needle in f["action"]]
    if not found:
        raise SystemExit(f"Kein Formular mit „{needle}“ auf {response.url}: {[(f['action'], ' '.join(f['text'].split())[:80]) for f in forms(response)]}\n{response.plain()[-1500:]}")
    form = found[0]
    for name in values:
        if name not in form["names"] and not name.startswith("+"):
            raise SystemExit(f"Kein Feld „{name}“ auf {response.url}: {sorted(form['names'])}")
    # Im Administrationsbereich trägt JavaScript den Sicherheitsschlüssel ein.
    fields = [(k, v) for k, v in form["fields"] if k not in values and v != "NOT_MODIFIED"]
    for name, value in values.items():
        for single in value if isinstance(value, list) else [value]:
            if single is not None:
                fields.append((name.lstrip("+"), single))
    # Wie im Browser zählt der gedrückte Knopf, sonst der erste.
    pressed = next((b for b in form["buttons"] if needle in b[2]), form["buttons"][0] if form["buttons"] else None)
    if pressed and pressed[0]:
        fields.append((pressed[0], pressed[1]))
    target = urllib.parse.urljoin(response.url, form["action"] or response.url)
    if form["method" if script else "plain"] == "get":
        # Die Felder ersetzen den Abfrageteil der Adresse.
        return browser.get(target.split("?")[0] + "?" + urllib.parse.urlencode(fields), follow=follow)
    return browser.post(target, fields, files if files is not None else ({} if form["file"] else None), follow=follow)


def choice(response, needle, field, label):
    """Wert der Auswahl, deren Text `label` enthält."""
    offered = []
    for form in forms(response):
        if needle in form["text"] or needle in form["action"]:
            for value, text in form["choices"].get(field, []):
                if label in text:
                    return value
                offered.append(text.strip())
    raise SystemExit(f"Keine Auswahl „{label}“ im Feld „{field}“ auf {response.url}, nur {offered}")


def whole_state(visitor, address, modules=()):
    """Wählt in der Einrichtung den ganzen Staat ohne Verwaltung, wie ihn die Prüfungen erwarten. `address` macht aus einer Route eine Adresse."""
    page = submit(visitor, visitor.get(address("einrichten/ziel")), "einrichten/ziel", {"goal": "staat"})
    page = submit(visitor, page, "einrichten/bausteine", {"kit_bank": None, "kit_flughafen": None})
    page = submit(visitor, page, "einrichten/verwaltung", {"size": "", "figures": "mehr"})
    page = submit(visitor, page, "Überspringen")
    for module in modules:
        # Was ein anderes Modul braucht, ist schon an.
        target = visitor.get(address(f"verwaltung/module/{module}"))
        if any("Einschalten" in form["text"] for form in forms(target)):
            page = submit(visitor, target, "Einschalten")
    return page
