#!/usr/bin/env bash
# Prüft die WoltLab-Pakete auf einem frischen Prüfstand und räumt danach auf.
#
# Aufruf: tests/woltlab/check.sh [--php 8.4] [--db mysql:8.4|mariadb:11.4] [--port 8543] [--no-wisim] [--keep] [--all]
#   --keep  lässt den Prüfstand für die Fehlersuche stehen
#   --all   prüft PHP 8.4 mit MySQL 8.4 und PHP 8.1 mit MariaDB 11.4 gleichzeitig
#
# Ablauf: Bauen, Installation, alle Rollen und Endpunkte in zwei verbundenen Foren (check.py), Blick mit einem echten Browser
# (browser.sh), danach Aktualisierung mit älterem Datenbankaufbau, Deinstallation und Neuinstallation, zuerst nur die Bank, dann
# WiSim dazu und wieder weg (lifecycle.py).
set -euo pipefail
# shellcheck source=lib.sh
. "$(dirname "$0")/lib.sh"

php='8.4' db='mysql:8.4' port=8543 keep=0 all=0 extra=()
while [ $# -gt 0 ]; do
	case "$1" in
		--php) php="$2"; shift 2 ;;
		--db) db="$2"; shift 2 ;;
		--port) port="$2"; shift 2 ;;
		--no-wisim) extra+=(--no-wisim); shift ;;
		--keep) keep=1; shift ;;
		--all) all=1; shift ;;
		*) echo "Unbekannte Angabe: $1" >&2; exit 2 ;;
	esac
done

mkdir -p "$work"
playwright_ready
if [ "$all" = 1 ]; then
	"$here/check.sh" --php 8.4 --db mysql:8.4 --port 8543 ${extra[@]+"${extra[@]}"} > "$work/check-8.4.log" 2>&1 & first=$!
	"$here/check.sh" --php 8.1 --db mariadb:11.4 --port 8553 ${extra[@]+"${extra[@]}"} > "$work/check-8.1.log" 2>&1 & second=$!
	code=0
	wait "$first" || code=1
	wait "$second" || code=1
	for version in 8.4 8.1; do
		echo "== PHP $version"
		grep -E 'FEHLER|Prüfungen bestanden|Traceback|Error|gescheitert|Zeit:' "$work/check-$version.log" || tail -5 "$work/check-$version.log"
	done
	exit "$code"
fi

name="check-${php//./}" p="$(prefix "check-${php//./}")"
packages="$work/$name"
rm -rf "$packages"
"$root/scripts/build-woltlab.sh" --example --out "$packages/alt" >/dev/null
"$root/scripts/build-woltlab.sh" --example --version 1.0.1 --out "$packages/neu" >/dev/null

"$here/down.sh" --name "$name" >/dev/null
cleanup() { if [ "$keep" = 0 ]; then "$here/down.sh" --name "$name" >/dev/null; fi; rm -rf "$packages"; }
trap cleanup EXIT
"$here/up.sh" --name "$name" --php "$php" --db "$db" --port "$port" --packages "$packages/alt" ${extra[@]+"${extra[@]}"} | grep läuft

code=0
docker exec "$p-a" python3 /srv/tools/check.py || code=1
"$here/browser.sh" --name "$name" || code=1
docker cp -q "$packages/neu" "$p-a:/srv/neu"
docker exec "$p-a" python3 /srv/tools/lifecycle.py /srv/neu 1.0.1 || code=1

# Ausnahmen, die keine Seite gezeigt hat, stehen im Protokoll des Forums. Die letzte Zeile der Prüfungen fragt absichtlich
# nach einer Seite des entfernten Pakets, und lifecycle.py installiert WiSim einmal absichtlich ohne die Bank.
refused="^Message: Package 'com.tinsever.wcf.mulink.bank' is required by 'µLink: Wirtschaft (WiSim)', but is neither installed nor shipped"
for site in a b; do
	folder="folder_$site"
	found="$(docker exec "$p-$site" sh -c "cat /srv/www/${!folder}/log/*.txt 2>/dev/null" | grep '^Message: ' | grep -v "Unknown controller 'Mulink'" | grep -v "$refused" | sort | uniq -c || true)"
	if [ -n "$found" ]; then echo "  FEHLER  Ausnahmen in Forum $site:"; echo "$found"; code=1; fi
done
echo "Zeit: $SECONDS Sekunden, PHP $php, $db"
exit "$code"
