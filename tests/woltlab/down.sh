#!/usr/bin/env bash
# Entfernt einen Prüfstand mit allen Daten. Aufruf: tests/woltlab/down.sh [--name demo] [--cache]
#   --cache  löscht auch die zwischengespeicherten Grundinstallationen in build/woltlab/cache
set -euo pipefail
# shellcheck source=lib.sh
. "$(dirname "$0")/lib.sh"

name='demo' cache=0
while [ $# -gt 0 ]; do
	case "$1" in
		--name) name="$2"; shift 2 ;;
		--cache) cache=1; shift ;;
		*) echo "Unbekannte Angabe: $1" >&2; exit 2 ;;
	esac
done
p="$(prefix "$name")"
for container in "$p-a" "$p-b" "$p-db"; do
	if docker container inspect "$container" >/dev/null 2>&1; then docker rm -fv "$container" >/dev/null; fi
done
if docker network inspect "$p" >/dev/null 2>&1; then docker network rm "$p" >/dev/null; fi
if [ "$cache" = 1 ]; then rm -rf "$work/cache"; fi
echo "Der Prüfstand $name ist entfernt."
