#!/usr/bin/env python3
"""Die vier Abnahmefälle über echtes HTTP zwischen getrennten Servern mit getrennten Datenbanken.

  Valdoria   WoltLab-Forum, MySQL        Mitglieder klicken alles von Hand
  Brauland   eigenständig, SQLite        Wirtschaft, Börse, eine automatische Brauerei
  Talmark    eigenständig, MariaDB       ohne Wirtschaft, mit einem eigenen kleinen Modul
  Nordland   fremde Spielwelt, Node.js   nur nach der Spezifikation gebaut, tritt in Fall 6 bei

Aufruf: ablauf.py [fall1 fall2 …], ohne Angabe alle der Reihe nach.
"""
from aufbau import *

for name in sys.argv[1:] or ["fall1", "fall2", "fall3", "boerse", "fall4", "fall5", "fall6"]:
    file = f"/srv/gesamt/{name}.py"
    exec(compile(open(file, encoding="utf-8").read(), file, "exec"))
finish()
