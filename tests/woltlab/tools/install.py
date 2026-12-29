#!/usr/bin/env python3
"""Aufruf im Container: install.py setup BASE | install.py package BASE ARCHIV... | install.py state BASE NAME KÜRZEL [MODUL...]

Bei leerem Kürzel bildet es der Server aus dem Namen."""
import sys

from wsc import Browser, install_package, setup, submit, whole_state

command, base, rest = sys.argv[1], sys.argv[2], sys.argv[3:]
if command == "setup":
    setup(base)
elif command == "package":
    admin = Browser(base).login("admin", "admin-Test-2026", acp=True)
    for archive in rest:
        print(archive.rsplit("/", 1)[-1], flush=True)
        install_package(admin, archive, False)
elif command == "state":
    admin = Browser(base).login("admin", "admin-Test-2026", acp=True)
    fields = [("name", rest[0]), ("handle", rest[1])]
    response = admin.post("acp/index.php?mulink-setup/", fields)
    if "einrichten/ziel" not in response.url:
        raise SystemExit(f"Der Staat wurde nicht angelegt: {response.errors() or response.plain()[:3000]}")
    whole_state(admin, lambda route: f"index.php?mulink/{route}/", rest[2:])
    # Moderatoren leiten den Staat nicht von selbst. Der Betreiber gibt ihrer Gruppe das Recht dazu.
    lead = Browser(base).login("Leitung", "leitung-Test-2026")
    before = lead.get("index.php?mulink/behoerden/neu/").status
    page = submit(admin, admin.get("acp/index.php?user-group-edit/5/"), "user-group-edit", {"values[mod.mulink.canManageState]": "1"})
    after = lead.get("index.php?mulink/behoerden/neu/").status
    if (before, after) != (403, 200):
        raise SystemExit(f"Das Recht „Staat leiten“ wirkt nicht: vorher {before}, nachher {after}. {page.errors()}")
    print("Angelegt:", rest[0])
