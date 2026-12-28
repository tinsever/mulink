"""Gemeinsames der Prüfungen: Zähler, Zugänge und Eingriffe in Forum A."""
import json
import os
import subprocess
import sys
import time
from concurrent.futures import ThreadPoolExecutor

from wsc import *

HOST_A, HOST_B = "wsc-a.test", "wsc-b.test/forum"
A, B = f"https://{HOST_A}/", f"https://{HOST_B}/"
FOLDER = "/srv/www/portal"
P = "index.php?mulink/"
PASSWORDS = {"admin": "admin-Test-2026", "Leitung": "leitung-Test-2026", "Mia": "mia-Test-2026", "Ben": "ben-Test-2026"}
passed = failed = 0
started = time.time()


def ok(what, condition, detail=""):
    global passed, failed
    if condition:
        passed += 1
        print(f"  ok      {what}", flush=True)
    else:
        failed += 1
        print(f"  FEHLER  {what}: {str(detail)[:1500]}", flush=True)
    return condition


def title(text):
    print(f"\n{text} ({time.time() - started:.0f} s)", flush=True)


def forum(*arguments):
    """Eingriff in Forum A."""
    result = subprocess.run(["runuser", "-u", "www-data", "--", "php", "/srv/tools/forum.php", FOLDER, *map(str, arguments)], capture_output=True, text=True)
    if result.returncode != 0:
        raise SystemExit(f"forum.php {arguments[0]} gescheitert: {result.stdout[-1500:]} {result.stderr[-1500:]}")
    return json.loads(result.stdout) if result.stdout.strip() else None


def sql(statement, *values):
    return forum("sql", statement, *values)


def user(base, name, acp=False):
    return Browser(base).login(name, PASSWORDS[name], acp=acp)


def link(response, part):
    match = re.search(r'href="([^"]*' + part + r'[^"]*)"', response.text)
    if not match:
        raise SystemExit(f"Kein Verweis mit „{part}“ auf {response.url}: {response.plain()[-1200:]}")
    return html.unescape(match.group(1))


def shows(response, *texts):
    page = response.plain()
    return response.status == 200 and all(text in page for text in texts)


def robots(response):
    match = re.search(r'<meta name="robots" content="([^"]*)"', response.text)
    return match.group(1) if match else ""


def finish():
    print(f"\n{passed} Prüfungen bestanden, {failed} gescheitert.")
    sys.exit(1 if failed else 0)


def crawl(browser, limit=200):
    """Besucht alle Seiten von µLink, die ein Konto über Verweise erreicht. Liefert Anzahl und Auffälligkeiten."""
    seen, queue, problems, places = set(), [browser.base + P], [], {}
    while queue and len(seen) < limit:
        url = queue.pop(0)
        if url in seen:
            continue
        seen.add(url)
        response = browser.get(url)
        # Dateien zum Herunterladen haben keine Verweise.
        if response.status != 200:
            problems.append((response.status, url, response.plain()[:200]))
        if "text/html" not in response.headers.get("Content-Type", ""):
            continue
        if re.search(r'<form[^>]*method="get"[^>]*action="[^"]*mulink', response.text):
            problems.append(("Filter wird zu POST", url))
        for target in re.findall(r'href="([^"#]*)"', response.text):
            target = html.unescape(target)
            if not target.startswith(browser.base + P):
                continue
            # Je Art der Seite genügen wenige Beispiele.
            kind = re.sub(r"mn_[a-z0-9.]+|[0-9a-f]{8}-[0-9a-f-]{27}|(?<=/)\d+", "*", target.split("&")[0]) + "&" + ",".join(sorted(re.findall(r"&(\w+)=", target)))
            places[kind] = places.get(kind, 0) + (target not in seen and target not in queue)
            if target not in seen and target not in queue and places[kind] <= 3:
                queue.append(target)
    return len(seen), problems


def crawl_all(browsers):
    """Rundgang mehrerer Konten zur gleichen Zeit."""
    with ThreadPoolExecutor(len(browsers)) as pool:
        for label, (count, problems) in zip(browsers, pool.map(crawl, browsers.values())):
            ok(f"{label}: {count} Seiten ohne Fehler", problems == [], problems[:5])


def remove(browser, package_id):
    """Versucht eine Deinstallation. Meldet, ob das Forum sie begonnen hat."""
    try:
        uninstall_package(browser, package_id, False)
    except SystemExit:
        return False
    return True
