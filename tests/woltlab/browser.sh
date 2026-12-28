#!/usr/bin/env bash
# Prüft in einem echten Browser: Filter mit und ohne JavaScript, handelnde Figur am Telefon, Kontrast, Kürzel bei der Einrichtung.
#
# Aufruf: tests/woltlab/browser.sh [--name demo]
# Der Prüfstand muss laufen und Daten haben (check.py). Mit `up.sh --no-state` prüft das Skript die Einrichtung.
set -euo pipefail
# shellcheck source=lib.sh
. "$(dirname "$0")/lib.sh"

name='demo'
while [ $# -gt 0 ]; do
	case "$1" in
		--name) name="$2"; shift 2 ;;
		*) echo "Unbekannte Angabe: $1" >&2; exit 2 ;;
	esac
done
playwright_ready
docker run --rm --network "$(prefix "$name")" -v "$work/pw:/pw:ro" -v "$here/tools:/tools:ro" "$playwright" node /tools/browser.mjs
