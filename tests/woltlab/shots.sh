#!/usr/bin/env bash
# Macht Bildschirmfotos aller wichtigen Seiten am Telefon und bei 1280 Pixeln, hell und dunkel, nach build/bilder/woltlab.
#
# Aufruf: tests/woltlab/shots.sh [--name demo] [--out ORDNER] [--phone 360] [SEITE…]
# Der Prüfstand muss laufen und Daten haben:
#   tests/woltlab/up.sh && docker exec mulink-wsc-demo-a python3 /srv/tools/check.py && tests/woltlab/shots.sh
set -euo pipefail
# shellcheck source=lib.sh
. "$(dirname "$0")/lib.sh"

name='demo' out="$root/build/bilder/woltlab" phone=360 pages=()
while [ $# -gt 0 ]; do
	case "$1" in
		--name) name="$2"; shift 2 ;;
		--out) out="$2"; shift 2 ;;
		--phone) phone="$2"; shift 2 ;;
		--*) echo "Unbekannte Angabe: $1" >&2; exit 2 ;;
		*) pages+=("$1"); shift ;;
	esac
done
p="$(prefix "$name")" list="$work/pages-$name.json"
mkdir -p "$out"
out="$(cd "$out" && pwd)"
playwright_ready
docker exec "$p-a" python3 /srv/tools/pages.py ${pages[@]+"${pages[@]}"} > "$list"
docker run --rm --network "$p" -v "$work/pw:/pw:ro" -v "$list:/liste.json:ro" -v "$here/tools:/tools:ro" -v "$here/tools/fonts.conf:/etc/fonts/local.conf:ro" -v "$out:/out" "$playwright" node /tools/shots.mjs /liste.json /out "$phone"
