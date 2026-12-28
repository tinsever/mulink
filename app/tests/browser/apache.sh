#!/usr/bin/env bash
# Prüft Adressen, Schutz und Köpfe einer laufenden Instanz unter Apache. Aufruf: apache.sh http://localhost:8111 [umschreiben|ohne]
set -u
base="$1"; mode="${2:-umschreiben}"; bad=0
check() { local want="$1" path="$2" text="${3:-}" got body; body="$(curl -s -o /tmp/mulink-antwort -w '%{http_code}' "$base$path")"; got="$body"
  if [[ "$got" =~ ^($want)$ ]] && { [[ -z "$text" ]] || grep -q -- "$text" /tmp/mulink-antwort; }; then echo "ok     $got $path"; else echo "FEHLER $got $path (erwartet $want ${text:+mit $text})"; bad=1; fi; }
for path in /daten/ /daten/config.php /daten/index.php /daten/.htaccess /lib/src/Version.php /lib/resources/types/treaty.json /lib/vendor/autoload.php /src/bootstrap.php /src/Http/Kernel.php /bin/console /bin/router.php /vendor/composer/installed.json /module/wisim/module.json /module/LIESMICH.txt /.htaccess /paket.json /pruefsummen.txt /nginx-beispiel.conf; do check '403|404' "$path"; done
check 200 /assets/app.css 'Sofia Sans'
check 200 /assets/mu.js
check 200 /assets/icons.svg 'symbol'
check 403 /cron.php 'falsch'
check 200 '/' 'Staat im µLink-Netz'
check 200 '/index.php?x=mulink' '"mulink"'
[[ "$mode" == umschreiben ]] && check 200 /.well-known/mulink.json '"mulink"'
host="$(sed -E 's#^(https?://[^/]+).*#\1#' <<<"$base")"
state="$(curl -s "$base/index.php?x=mulink" | grep -o '"id":"mn_[^"]*"' | head -1)"
if [[ -n "$state" ]] && { curl -s "$host/.well-known/mulink.json"; curl -s "$base/.well-known/mulink.json"; } | grep -qF -- "$state"; then echo "ok     Der Staat ist auffindbar"; else echo "FEHLER Der Staat ist nicht auffindbar"; bad=1; fi
check 404 '/index.php?x=pruefung' 'not_found'
if [[ "$mode" == umschreiben ]]; then check 200 /anmelden 'Anmelden'; check 404 /gibt-es-nicht 'Nicht gefunden'; else check 404 /anmelden; check 200 '/index.php?r=anmelden' 'Anmelden'; fi
exit $bad
