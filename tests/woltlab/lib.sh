# Gemeinsame Teile der Skripte in diesem Ordner. Wird nur eingebunden.
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
here="$root/tests/woltlab"
work="$root/build/woltlab"
# Einrichtungsdateien der WoltLab Suite 6.2. Sie gehören nicht zu diesem Projekt und werden nur gelesen.
setup_dir="${WSC_SETUP_DIR:-$root/build/wsc-setup}"

# Adresse, Ordner und Pfad der beiden Foren. A liegt im Hauptverzeichnis, B in einem Unterordner.
domain_a='wsc-a.test' folder_a='portal' path_a='/' root_a='/srv/www/portal'
domain_b='wsc-b.test' folder_b='forum' path_b='/forum/' root_b='/srv/www'

prefix() { echo "mulink-wsc-$1"; }

# Chrome im Container, dazu passend die Bibliothek in build/.
playwright='mcr.microsoft.com/playwright:v1.64.1-noble'
playwright_ready() {
	[ -d "$work/pw/node_modules/playwright" ] && return
	mkdir -p "$work/pw"
	docker run --rm -v "$work/pw:/pw" -w /pw "$playwright" npm install --no-save --no-audit --no-fund playwright@1.64.1 >/dev/null
}

# Führt etwas als Webserver aus, damit neue Dateien den richtigen Besitzer haben.
as_web() { docker exec -u www-data "$@"; }

wait_for() {
	local what="$1" limit=$((SECONDS + 90)); shift
	until "$@" >/dev/null 2>&1; do
		if ((SECONDS >= limit)); then echo "$what antwortet nicht." >&2; return 1; fi
		sleep 0.5
	done
}

# Prüfstelle und Zertifikate für die erfundenen Domains. Sie bleiben in build/ liegen.
certificates() {
	local ca="$work/ca" names='wsc-a.test wsc-b.test sta-a.test sta-b.test node.test pruefung.test'
	[ "$(cat "$ca/namen" 2>/dev/null)" = "$names" ] && return
	mkdir -p "$ca"
	docker run --rm -v "$ca:/ca" -w /ca "$1" sh -c '
		[ -f ca.key ] || openssl req -x509 -newkey rsa:2048 -nodes -keyout ca.key -out ca.crt -days 3650 -subj "/CN=MuLink Pruefstand" \
			-addext "basicConstraints=critical,CA:TRUE" -addext "keyUsage=critical,keyCertSign,cRLSign" 2>/dev/null
		printf "subjectAltName=%s\nextendedKeyUsage=serverAuth\n" "$(echo "DNS:$1" | sed "s/ /,DNS:/g")" > ext
		openssl req -newkey rsa:2048 -nodes -keyout site.key -out site.csr -subj "/CN=wsc-a.test" 2>/dev/null
		openssl x509 -req -in site.csr -CA ca.crt -CAkey ca.key -CAcreateserial -out site.crt -days 3650 -extfile ext 2>/dev/null
		rm -f site.csr ext ca.srl; echo "$1" > namen; chmod 644 *' -- "$names"
}
