#!/bin/sh
# Richtet eine Kopie der Standalone-Anwendung in einem temporären Ordner ein, prüft sie und räumt wieder auf.
# Aufruf: conformance/gegen-standalone.sh [--port 8180] [--pruefport 8190] [--stand Commit] [--nur-bank] [--behalten] [-- Optionen für pruefen.mjs]
# Beendet nur Prozesse, die dieses Skript gestartet hat, und löscht nur den eigenen Ordner.
set -eu

HIER=$(cd "$(dirname "$0")" && pwd)
WURZEL=$(dirname "$HIER")
PORT=8180
PRUEFPORT=8190
BEHALTEN=0
WIRTSCHAFT=wisim
STAND=""
while [ $# -gt 0 ]; do
  case "$1" in
    --port) PORT=$2; shift 2 ;;
    --pruefport) PRUEFPORT=$2; shift 2 ;;
    --stand) STAND=$2; shift 2 ;;
    --behalten) BEHALTEN=1; shift ;;
    --nur-bank) WIRTSCHAFT=bank; shift ;;
    --) shift; break ;;
    *) echo "Unbekannte Option $1" >&2; exit 2 ;;
  esac
done

for BEFEHL in php node; do
  command -v "$BEFEHL" >/dev/null || { echo "$BEFEHL fehlt." >&2; exit 2; }
done
for P in "$PORT" "$PRUEFPORT"; do
  if node -e 'const s=require("net").connect(+process.argv[1],"127.0.0.1");s.on("connect",()=>process.exit(0));s.on("error",()=>process.exit(1))' "$P"; then
    echo "Der Port $P ist schon belegt. Wähle mit --port und --pruefport andere." >&2
    exit 2
  fi
done

ORDNER=$(mktemp -d "${TMPDIR:-/tmp}/mulink-konformitaet.XXXXXX")
ORDNER=$(cd "$ORDNER" && pwd -P)
SERVER=""
LAUF=""

# Beendet einen eigenen Prozess, wenn unter seiner PID noch der erwartete Befehl läuft.
beende() {
  [ -n "$1" ] || return 0
  case "$(ps -o command= -p "$1" 2>/dev/null || true)" in
    *"$2"*) kill "$1" 2>/dev/null || true; wait "$1" 2>/dev/null || true ;;
  esac
}
raeume_auf() {
  touch "$ORDNER/ende" 2>/dev/null || true
  beende "$LAUF" "$ORDNER/lauf.sh"
  beende "$SERVER" "$ORDNER/anwendung/app"
  if [ "$BEHALTEN" = 1 ]; then echo "Der Ordner bleibt: $ORDNER"; else rm -rf "$ORDNER"; fi
}
trap raeume_auf EXIT
trap 'exit 130' INT TERM

echo "Richte einen Testserver ein."
mkdir "$ORDNER/anwendung"
if [ -n "$STAND" ]; then
  # Ein fester Stand aus Git. Der Arbeitsordner bleibt unberührt.
  git -C "$WURZEL" archive -o "$ORDNER/stand.tar" "$STAND" app lib modules
  tar -xf "$ORDNER/stand.tar" -C "$ORDNER/anwendung"
  # Fremde Pakete liegen nicht in Git.
  for TEIL in app lib; do
    [ ! -d "$WURZEL/$TEIL/vendor" ] || cp -R "$WURZEL/$TEIL/vendor" "$ORDNER/anwendung/$TEIL/vendor"
  done
  echo "Geprüft wird der Stand $(git -C "$WURZEL" rev-parse --short "$STAND")."
else
  for TEIL in app lib modules; do
    [ ! -d "$WURZEL/$TEIL" ] || cp -R "$WURZEL/$TEIL" "$ORDNER/anwendung/$TEIL"
  done
fi
CONSOLE="$ORDNER/anwendung/app/bin/console"
DATEN="$ORDNER/daten"
# Die Wirtschaft ist ein Modul und schaltet die Bank mit ein. Ältere Stände kennen die Option nicht.
MODULE=""
! grep -q -- '--module=' "$ORDNER/anwendung/app/src/Console.php" || MODULE="--module=$WIRTSCHAFT"
# Der Flughafen bringt eine Vorgangsart mit Namensraum mit. Damit ist auch ihre Beschreibung geprüft.
[ -z "$MODULE" ] || [ ! -d "$ORDNER/anwendung/modules/flughafen" ] || MODULE="$MODULE,flughafen"
KENNWORT=$(node -e 'console.log(require("crypto").randomBytes(18).toString("base64url"))')
php "$CONSOLE" einrichten --daten="$DATEN" --adresse="http://127.0.0.1:$PORT" --staat=Referenzland --kuerzel=referenz --name=Betreiber --kennwort="$KENNWORT" --unsicher $MODULE >"$ORDNER/einrichten.txt" 2>&1 || {
  cat "$ORDNER/einrichten.txt" >&2
  exit 1
}

# exec: Der Server behält die PID dieses Hintergrundprozesses.
php "$CONSOLE" server --daten="$DATEN" --port="$PORT" --prozesse=8 >"$ORDNER/server.txt" 2>&1 &
SERVER=$!
# Der Hintergrundlauf ersetzt den Cronjob: Zustellung, Wiederholungen und Fristen.
cat >"$ORDNER/lauf.sh" <<'LAUF'
while [ ! -e "$1/ende" ]; do php "$2" lauf --daten="$3" --sekunden=5 || sleep 1; done
LAUF
sh "$ORDNER/lauf.sh" "$ORDNER" "$CONSOLE" "$DATEN" >"$ORDNER/lauf.txt" 2>&1 &
LAUF=$!

N=0
until curl -fs "http://127.0.0.1:$PORT/.well-known/mulink.json" >/dev/null 2>&1; do
  N=$((N + 1))
  [ "$N" -lt 50 ] || { echo "Der Testserver antwortet nicht." >&2; cat "$ORDNER/server.txt" >&2; exit 1; }
  sleep 0.2
done

export BEDIENUNG_DATEI="$ORDNER/bedienung.json"
printf '{"adresse":"http://127.0.0.1:%s/","kekse":{}}' "$PORT" >"$BEDIENUNG_DATEI"
node "$HIER/standalone/bedienung.mjs" einrichten Betreiber "$KENNWORT"
if [ "$WIRTSCHAFT" = bank ]; then
  node "$HIER/standalone/bedienung.mjs" bank
  set -- --bank "zentralbank@127.0.0.1:$PORT" "$@"
fi
merk() { node -p 'JSON.parse(require("fs").readFileSync(process.argv[1], "utf8"))[process.argv[2]]' "$BEDIENUNG_DATEI" "$1"; }
# Der Zugangsschlüssel steht in der Umgebung und nicht im Aufruf, den andere Prozesse sehen.
PRUEF_ZUGANGSSCHLUESSEL=$(merk schluessel)
export PRUEF_ZUGANGSSCHLUESSEL

node "$HIER/pruefen.mjs" server "127.0.0.1:$PORT" --port "$PRUEFPORT" --behoerde "einwanderungsamt@127.0.0.1:$PORT" --schnittstelle "$(merk api)" \
  --annahme-befehl "node '$HIER/standalone/bedienung.mjs' annehmen" --handlungs-befehl "node '$HIER/standalone/bedienung.mjs' handeln" "$@"
