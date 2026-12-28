#!/usr/bin/env bash
# Startet zwei Foren mit WoltLab Suite 6.2 und µLink in Docker. Alle Daten sind erfunden.
#
# Aufruf: tests/woltlab/up.sh [--name demo] [--php 8.4] [--db mysql:8.4|mariadb:11.4] [--port 8443] [--packages ORDNER] [--bare] [--no-state] [--no-wisim] [--bank]
#   --bare      nur das Forum, ohne Pakete
#   --no-state  Pakete installieren, aber keinen Staat einrichten
#   --no-wisim  ohne die Pakete Bank und WiSim mit Wirtschaft und Börse
#   --bank      das Paket Bank, aber nicht WiSim
#
# Adressen im Dockernetz: https://wsc-a.test/ und https://wsc-b.test/forum/, Betreiber: admin / admin-Test-2026
set -euo pipefail
# shellcheck source=lib.sh
. "$(dirname "$0")/lib.sh"

name='demo' php='8.4' db='mysql:8.4' port=8443 packages='' bare=0 state=1 wisim=1 bank=1
while [ $# -gt 0 ]; do
	case "$1" in
		--name) name="$2"; shift 2 ;;
		--php) php="$2"; shift 2 ;;
		--db) db="$2"; shift 2 ;;
		--port) port="$2"; shift 2 ;;
		--packages) packages="$2"; shift 2 ;;
		--bare) bare=1; state=0; shift ;;
		--no-state) state=0; shift ;;
		--no-wisim) wisim=0 bank=0; shift ;;
		--bank) wisim=0 bank=1; shift ;;
		*) echo "Unbekannte Angabe: $1" >&2; exit 2 ;;
	esac
done
for file in WCFSetup.tar.gz install.php test.php; do
	if [ ! -f "$setup_dir/$file" ]; then
		echo "Es fehlt $setup_dir/$file. WSC_SETUP_DIR muss auf den Ordner mit den Einrichtungsdateien der WoltLab Suite 6.2 zeigen." >&2
		exit 1
	fi
done
p="$(prefix "$name")"
if docker ps -a --format '{{.Names}}' | grep -q "^$p-"; then
	echo "Der Prüfstand $name läuft schon. Beenden: tests/woltlab/down.sh --name $name" >&2
	exit 1
fi

if [ "$bare" = 0 ] && [ -z "$packages" ]; then
	packages="$work/packages"
	rm -rf "$packages"
	"$root/scripts/build-woltlab.sh" --out "$packages" --example >/dev/null
fi

image="mulink-wsc:php$php"
docker build -q --build-arg "PHP_VERSION=$php" -t "$image" "$here" >/dev/null
certificates "$image"

docker network create "$p" >/dev/null
case "$db" in
	mysql:*) options=(--innodb-flush-log-at-trx-commit=0 --skip-log-bin) check=(mysqladmin -h127.0.0.1 -uroot -pfixture ping) dump=mysqldump client=mysql ;;
	mariadb:*) options=(--innodb-flush-log-at-trx-commit=0) check=(healthcheck.sh --connect --innodb_initialized) dump=mariadb-dump client=mariadb ;;
	*) echo "Unbekannte Datenbank: $db" >&2; exit 2 ;;
esac
docker run -d --name "$p-db" --network "$p" --network-alias db -e MYSQL_ROOT_PASSWORD=fixture "$db" "${options[@]}" >/dev/null

cat > "$work/wsc-dev-config-55.json" <<'JSON'
{
	"setup": {
		"database": { "auto": true, "host": "db", "username": "root", "password": "fixture" },
		"useDefaultInstallPath": true,
		"forceStaticCookiePrefix": true
	},
	"configuration": { "option": { "exception_privacy": "public" } },
	"user": []
}
JSON

for site in a b; do
	domain="domain_$site" folder="folder_$site" published="$port"
	if [ "$site" = b ]; then published=$((port + 1)); fi
	docker run -d --name "$p-$site" --network "$p" --network-alias "${!domain}" -e MULINK_ROOT=/srv/www \
		-v "$work/ca:/srv/ca:ro" -p "127.0.0.1:$published:443" "$image" >/dev/null
	docker exec "$p-$site" sh -c "cp /srv/ca/ca.crt /usr/local/share/ca-certificates/mulink.crt && update-ca-certificates >/dev/null 2>&1; mkdir -p /srv/www/${!folder}"
done
wait_for 'Die Datenbank' docker exec "$p-db" "${check[@]}"

# Die Einrichtung dauert am längsten. Ihr Ergebnis bleibt für weitere Läufe mit derselben Datenbank in build/ liegen.
key="$(cat "$setup_dir/WCFSetup.tar.gz" "$setup_dir/install.php" "$here/tools/seed.php" "$here/tools/wsc.py" "$work/wsc-dev-config-55.json" | shasum | cut -c1-12)-${db//[:.]/-}"
cache="$work/cache/$key"

install_site() {
	local site="$1" domain="domain_$1" folder="folder_$1" path="path_$1" container="$p-$1"
	if [ -f "$cache/$site.sql" ]; then
		docker cp -q "$cache/$site.tar" "$container:/tmp/site.tar"
		docker exec "$container" sh -c 'tar -xf /tmp/site.tar -C /srv/www && rm /tmp/site.tar'
		docker exec -i "$p-db" "$client" -uroot -pfixture 2>/dev/null < "$cache/$site.sql"
	else
		docker cp -q "$work/wsc-dev-config-55.json" "$container:/srv/www/"
		for file in WCFSetup.tar.gz install.php test.php; do docker cp -q "$setup_dir/$file" "$container:/srv/www/${!folder}/"; done
		docker exec "$container" chown -R www-data: /srv/www
		docker exec "$container" python3 /srv/tools/install.py setup "https://${!domain}/${!folder}/"
		as_web "$container" php /srv/tools/seed.php "/srv/www/${!folder}" "${!domain}" "${!path}" >/dev/null
		mkdir -p "$cache"
		docker exec "$container" tar -cf - -C /srv/www "${!folder}" > "$cache/$site.tar"
		docker exec "$p-db" "$dump" -uroot -pfixture --databases "${!folder}" --default-character-set=utf8mb4 2>/dev/null > "$cache/$site.sql.neu"
		mv "$cache/$site.sql.neu" "$cache/$site.sql"
	fi
}
install_site a & first=$!
install_site b & second=$!
wait "$first"
wait "$second"

# Forum A zieht ins Hauptverzeichnis seiner Domain. Die Einrichtung selbst lässt das nicht zu.
docker exec "$p-a" sh -c "sed -i 's#\${MULINK_ROOT}#$root_a#' /etc/apache2/sites-enabled/mulink-wsc.conf && apache2ctl graceful"
# Unter Last gilt der neue Pfad erst nach einem Augenblick.
wait_for 'Forum A' docker exec "$p-a" curl -fsS -o /dev/null "https://$domain_a$path_a"

modules=(flughafen gesetzblatt staedte)
list='/srv/packages/com.tinsever.wcf.mulink-*.tar'
if [ "$bank" = 1 ]; then list="$list /srv/packages/com.tinsever.wcf.mulink.bank-*.tar"; modules+=(bank); fi
if [ "$wisim" = 1 ]; then list="$list /srv/packages/com.tinsever.wcf.wisim-*.tar"; modules+=(wisim boerse); fi
list="$list /srv/packages/com.example.*.tar"

if [ "$bare" = 0 ]; then
	docker cp -q "$packages" "$p-a:/srv/packages"
	docker cp -q "$packages" "$p-b:/srv/packages"
	docker exec "$p-a" sh -c "python3 /srv/tools/install.py package https://$domain_a$path_a $list" & first=$!
	docker exec "$p-b" sh -c "python3 /srv/tools/install.py package https://$domain_b$path_b $list" & second=$!
	wait "$first"
	wait "$second"
fi
if [ "$state" = 1 ]; then
	# Der zweite Staat bekommt sein Kürzel aus dem Namen.
	docker exec "$p-a" python3 /srv/tools/install.py state "https://$domain_a$path_a" 'Republik Valdoria' valdoria "${modules[@]}"
	docker exec "$p-b" python3 /srv/tools/install.py state "https://$domain_b$path_b" 'Fürstentum Esterlin' '' "${modules[@]}"
fi

cat <<TXT

Der Prüfstand $name läuft (PHP $php, $db).

  Forum A: https://$domain_a$path_a
  Forum B: https://$domain_b$path_b
  Konten:  admin / admin-Test-2026 (Betreiber), Leitung / leitung-Test-2026 (Spielleitung), Mia / mia-Test-2026, Ben / ben-Test-2026

Andere Container erreichen die Foren im Netz „${p}“. Prüfstelle für HTTPS: $work/ca/ca.crt
Zertifikate für sta-a.test und sta-b.test liegen als site.crt und site.key daneben.

Im Browser auf diesem Rechner:
  Chrome mit eigenem Profil starten:
  "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome" --user-data-dir="\$(mktemp -d)" --ignore-certificate-errors \\
    --host-resolver-rules="MAP $domain_a:443 127.0.0.1:$port, MAP $domain_b:443 127.0.0.1:$((port + 1))" https://$domain_a$path_a
  Mit curl:
  curl --cacert "$work/ca/ca.crt" --connect-to $domain_a:443:127.0.0.1:$port https://$domain_a$path_a

Beenden: tests/woltlab/down.sh --name $name
TXT
