#!/usr/bin/env bash
# Gesamttest: ein WoltLab-Forum, zwei eigenständige Installationen und eine fremde Spielwelt spielen die Abnahmefälle durch.
#
# Aufruf: tests/gesamt/start.sh [--keep] [--reuse] [fall1 fall2 fall3 boerse fall4 fall5 fall6]
#   --keep    lässt danach alles laufen
#   --reuse   nutzt einen laufenden Prüfstand mit frischen eigenständigen Installationen weiter
#
# Eigene Container heißen mulink-gesamt-…, die Foren mulink-wsc-gesamt-…. Alle Daten sind erfunden.
set -euo pipefail
# shellcheck source=../woltlab/lib.sh
. "$(dirname "$0")/../woltlab/lib.sh"
own="$root/tests/gesamt" net='mulink-wsc-gesamt' out="$root/build/gesamt" image='mulink-wsc:php8.4' node='node:22.24.0-bookworm-slim'
keep=0 reuse=0 cases=''
for argument in "$@"; do
	case "$argument" in --keep) keep=1 ;; --reuse) reuse=1 ;; fall*|boerse) cases="$cases $argument" ;; *) echo "Unbekannte Angabe: $argument" >&2; exit 2 ;; esac
done

clean() {
	docker rm -f mulink-gesamt-ablauf mulink-gesamt-node mulink-gesamt-leitung mulink-gesamt-sta-a mulink-gesamt-sta-b mulink-gesamt-db >/dev/null 2>&1 || true
	docker volume rm mulink-gesamt-sta-a mulink-gesamt-sta-b >/dev/null 2>&1 || true
	if [ "${1:-}" = all ]; then "$root/tests/woltlab/down.sh" --name gesamt >/dev/null 2>&1 || true; fi
}
finish() { if [ "$keep" = 0 ]; then clean all; fi; }
trap finish EXIT
clean
rm -rf "$out"; mkdir -p "$out"

"$root/scripts/build-app.sh" > "$out/bau.txt"
package="$(grep -o '/.*mulink-standalone-.*\.zip' "$out/bau.txt" | tail -1)"
if [ "$reuse" = 0 ]; then
	"$root/tests/woltlab/down.sh" --name gesamt >/dev/null 2>&1 || true
	"$root/tests/woltlab/up.sh" --name gesamt --port 8463 > "$out/foren.txt"
fi

address() { docker inspect -f "{{(index .NetworkSettings.Networks \"$net\").IPAddress}}" "$1"; }
docker run -d --name mulink-gesamt-db --network "$net" --network-alias sta-db -e MARIADB_ROOT_PASSWORD=fixture -e MARIADB_DATABASE=staat mariadb:10.5 --innodb-flush-log-at-trx-commit=0 >/dev/null
for site in a b; do
	docker volume create "mulink-gesamt-sta-$site" >/dev/null
	docker run -d --name "mulink-gesamt-sta-$site" --network "$net" --network-alias "sta-$site.test" -e MULINK_ROOT=/srv/www/mulink \
		-v "$work/ca:/srv/ca:ro" -v "mulink-gesamt-sta-$site:/srv/www" -p "127.0.0.1:$([ $site = a ] && echo 8465 || echo 8466):443" "$image" >/dev/null
	docker cp -q "$package" "mulink-gesamt-sta-$site:/tmp/paket.zip"
	docker exec "mulink-gesamt-sta-$site" sh -c 'cp /srv/ca/ca.crt /usr/local/share/ca-certificates/mulink.crt && update-ca-certificates >/dev/null 2>&1
		php -r "\$z = new ZipArchive(); \$z->open(\"/tmp/paket.zip\"); \$z->extractTo(\"/srv/www\");" && chown -R www-data: /srv/www'
done
# Die Spielwelt in Node.js. Das Programm node selbst braucht auch der Ablauf, für den Kompatibilitätstest.
docker run -d --name mulink-gesamt-node --network "$net" --network-alias node -e NODE_EXTRA_CA_CERTS=/srv/ca/ca.crt -v "$work/ca:/srv/ca:ro" \
	-v "$root/examples:/srv/examples:ro" -v "$root/spec:/srv/spec:ro" -v "$own:/srv/gesamt:ro" -v "$out:/srv/ergebnis" "$node" node /srv/gesamt/fernbedienung.mjs >/dev/null
docker cp -qL mulink-gesamt-node:/usr/local/bin/node "$work/node"
docker run -d --name mulink-gesamt-leitung --network "$net" --network-alias leitung -v "$work/ca:/srv/ca:ro" -v "$own:/srv/gesamt:ro" "$image" \
	python3 /srv/gesamt/stoerung.py "wsc-a.test=$(address "$net-a")" "wsc-b.test=$(address "$net-b")" "sta-a.test=$(address mulink-gesamt-sta-a)" "sta-b.test=$(address mulink-gesamt-sta-b)" \
	node.test=node:8171 pruefung.test=ablauf:8190 >/dev/null
# Jeder Server erreicht die anderen nur über die Leitung, sich selbst direkt.
line="$(address mulink-gesamt-leitung)"
for pair in "$net-a wsc-a" "$net-b wsc-b" 'mulink-gesamt-sta-a sta-a' 'mulink-gesamt-sta-b sta-b' 'mulink-gesamt-node node'; do
	others="$(printf '%s\n' wsc-a wsc-b sta-a sta-b node pruefung | grep -v "^${pair#* }$" | sed 's/$/.test/' | tr '\n' ' ')"
	docker exec "${pair% *}" sh -c "grep -v 'mulink-leitung' /etc/hosts > /tmp/hosts; echo '$line $others # mulink-leitung' >> /tmp/hosts; cat /tmp/hosts > /etc/hosts"
done
wait_for 'Die Datenbank' docker exec mulink-gesamt-db mysqladmin -h127.0.0.1 -uroot -pfixture ping

# Der Takt der Cronjobs, schneller als die übliche Minute.
for pair in "$net-a /srv/www/portal" "$net-b /srv/www/forum"; do
	docker exec -d -u www-data "${pair% *}" sh -c "while true; do php /srv/tools/forum.php ${pair#* } run >/dev/null 2>&1; sleep 1; done"
done
for site in a b; do
	docker exec -d -u www-data -w /srv/www/mulink "mulink-gesamt-sta-$site" sh -c 'while true; do php bin/console lauf >/dev/null 2>&1; sleep 1; done'
done

result=0
docker run --name mulink-gesamt-ablauf --network "$net" --network-alias ablauf -v "$work/node:/srv/node:ro" -v "$root/conformance:/srv/conformance:ro" -v "$root/spec:/srv/spec:ro" -v "$work/ca:/srv/ca:ro" -v "$own:/srv/gesamt:ro" -v "$root/examples:/srv/examples:ro" -v "$root/docs:/srv/docs:ro" -v "$out:/srv/ergebnis" \
	-v mulink-gesamt-sta-a:/srv/sta-a -v mulink-gesamt-sta-b:/srv/sta-b "$image" \
	sh -c 'cp /srv/ca/ca.crt /usr/local/share/ca-certificates/mulink.crt && update-ca-certificates >/dev/null 2>&1; exec python3 -B /srv/gesamt/ablauf.py '"$cases" | tee "$out/ablauf.txt" || result=$?
docker logs "$net-a" > "$out/forum.log" 2>&1 || true
docker logs mulink-gesamt-sta-a > "$out/sta-a.log" 2>&1 || true
docker logs mulink-gesamt-sta-b > "$out/sta-b.log" 2>&1 || true
docker logs mulink-gesamt-node > "$out/node.log" 2>&1 || true
docker logs mulink-gesamt-leitung > "$out/leitung.log" 2>&1 || true
exit "$result"
