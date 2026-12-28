#!/usr/bin/env bash
# Prüft die gepackte Anwendung im echten Browser: Einrichtung, Bedienung, Aktualisierung und Rückweg, dazu jede Seite eines
# Landes mit allen Modulen auf Breite, Skriptfehler und Barrierefreiheit. Alles läuft nur auf diesem Rechner.
#
# Aufruf: app/tests/browser/start.sh [--port 8130]   Braucht PHP, Composer, zip und Node.js. Bilder: build/browser/bilder
# Beim ersten Mal lädt das Skript Playwright, axe-core und Chromium. Es nutzt den Port und die beiden folgenden.
set -euo pipefail
root="$(cd "$(dirname "$0")/../../.." && pwd)" here="$root/app/tests/browser" port=8130
[ "${1:-}" != --port ] || port="$2"
out="$root/build/browser" password='Leuchtturm-Hafen-7' pids=()
rm -rf "$out"; mkdir -p "$out/bilder"

finish() {
	for pid in ${pids[@]+"${pids[@]}"}; do
		case "$(ps -o command= -p "$pid" 2>/dev/null || true)" in *"$out"*) kill "$pid" 2>/dev/null || true ;; esac
	done
}
trap finish EXIT

if [ ! -d "$root/build/pw/node_modules/axe-core" ]; then
	mkdir -p "$root/build/pw"
	(cd "$root/build/pw" && npm install --no-audit --no-fund playwright@1.64.1 axe-core@4.14.1 >/dev/null && npx playwright install chromium >/dev/null)
fi
export PLAYWRIGHT="$root/build/pw/node_modules/playwright"

"$root/scripts/build-app.sh" --ziel="$out/alt" >/dev/null
MULINK_TESTVERSION=1.0.1 "$root/scripts/build-app.sh" --ziel="$out/neu" >/dev/null
for site in frisch land; do mkdir "$out/$site"; unzip -q "$out"/alt/*.zip -d "$out/$site"; done
app() { echo "$out/$1/mulink"; }

# Das Land: alle Module, 100.000 Einwohner, eine Figur
land="$(app land)" address="http://127.0.0.1:$((port + 1))"
php "$land/bin/console" einrichten --adresse="$address" --staat='Freistaat Lindau' --kuerzel=lindau --name=Leitung --kennwort="$password" --module=wisim,boerse,flughafen,gesetzblatt --unsicher >/dev/null
php -d memory_limit=1G -r '
	require $argv[1] . "/src/bootstrap.php";
	$app = new MuLink\Standalone\App(MuLink\Standalone\Paths::detect(null));
	$node = $app->node(); $state = $node->states()->default(); $system = MuLink\Identity\Actor::system("Aufbau"); $nation = $node->modules()->find("wisim")->nation();
	$node->entities()->create($state, "person", "Clara Voss", null, [], true, $app->accounts()->operators()[0]);
	$nation->build($state, $system, ["population" => 100000, "income" => "1800", "vat" => "19", "companies" => 1, "growth" => "1", "modes" => $nation->modes($state, "balanced")], ["code" => "LIT", "name" => "Lindauer Taler"]);
' "$land"

serve() { php "$(app "$1")/bin/console" server --port="$2" --prozesse=6 > "$out/$1.log" 2>&1 & pids+=("$!"); }
serve frisch "$port"
serve land "$((port + 1))"
for p in "$port" "$((port + 1))"; do
	for _ in $(seq 50); do curl -s -o /dev/null "http://127.0.0.1:$p/" && break; sleep 0.2; done
done

code=0
run() { # Name, Befehl …
	local name="$1"; shift
	if "$@" > "$out/$name.txt" 2>&1; then echo "ok      $name: $(tail -1 "$out/$name.txt")"; else echo "FEHLER  $name, siehe $out/$name.txt"; grep -v '^ok' "$out/$name.txt" | head -30; return 1; fi
}
frisch() {
	local base="http://127.0.0.1:$port" bad=0
	run einrichtung node "$here/einrichtung.mjs" "$base" "$out/bilder" "$(app frisch)/daten" || return 1
	run bedienung node "$here/bedienung.mjs" "$base" "$out/bilder" || bad=1
	run aktualisierung node "$here/aktualisierung.mjs" "$base" "$(ls "$out"/neu/*.zip)" "$out/bilder" || bad=1
	return $bad
}
frisch & first=$!
for part in 1 2; do
	run "rundgang-$part" env TEIL="$part" AXE="$root/build/pw/node_modules/axe-core/axe.min.js" node "$here/rundgang.mjs" "$address" Leitung "$password" & eval "part$part=$!"
done
wait "$first" || code=1
wait "$part1" || code=1
wait "$part2" || code=1
exit "$code"
