#!/usr/bin/env bash
# Baut dist/mulink-standalone-<Version>.zip. Gleicher Quelltext ergibt dieselbe Datei.
#
# Aufruf: scripts/build-app.sh [--ziel=ORDNER]
# Für Tests der Aktualisierung: MULINK_TESTVERSION=1.0.1 scripts/build-app.sh --ziel=build/test
set -euo pipefail
export LC_ALL=C TZ=UTC
umask 022

root="$(cd "$(dirname "$0")/.." && pwd)"
target="$root/dist"
for argument in "$@"; do
  case "$argument" in
    --ziel=*) target="${argument#--ziel=}" ;;
    *) echo "Unbekannte Angabe: $argument" >&2; exit 1 ;;
  esac
done
mkdir -p "$target"
target="$(cd "$target" && pwd)"

for tool in php composer zip shasum; do
  command -v "$tool" >/dev/null || { echo "Es fehlt das Programm $tool." >&2; exit 1; }
done

work="$(mktemp -d)"
trap 'rm -rf "${work:?}"' EXIT
package="$work/mulink"
mkdir -p "$package/bin" "$package/daten" "$package/module" "$package/lib"

# Anwendung
cp "$root"/app/{index.php,cron.php,.htaccess,nginx-beispiel.conf,LIESMICH.txt,LICENSE} "$package/"
cp -R "$root/app/src" "$root/app/assets" "$package/"
cp "$root"/app/bin/{console,router.php,.htaccess} "$package/bin/"
cp "$root"/app/daten/{index.php,.htaccess} "$package/daten/"
cp "$root"/app/module/{LIESMICH.txt,.htaccess} "$package/module/"
cp "$root"/lib/resources/ui/{mu.css,mu.js} "$package/assets/"

# Bibliothek
cp -R "$root/lib/src" "$root/lib/resources" "$package/lib/"
if [[ -n "${MULINK_TESTVERSION:-}" ]]; then
  php -r '$f = $argv[1]; file_put_contents($f, preg_replace("/NUMBER = \x27[^\x27]*\x27/", "NUMBER = \x27" . $argv[2] . "\x27", file_get_contents($f)));' "$package/lib/src/Version.php" "$MULINK_TESTVERSION"
fi
version="$(sed -n "s/.*NUMBER = '\([^']*\)'.*/\1/p" "$package/lib/src/Version.php")"
[[ -n "$version" ]] || { echo "Die Version fehlt in lib/src/Version.php." >&2; exit 1; }

# Fremde Bibliotheken ohne Entwicklungspakete, passend zur ältesten unterstützten PHP-Fassung
install_vendor() {
  local source="$1" destination="$2" folder="$work/composer-$3"
  mkdir -p "$folder"
  cp "$source/composer.json" "$folder/"
  if [[ -f "$source/composer.lock" ]]; then cp "$source/composer.lock" "$folder/"; fi
  # Der Klassenlader der Bibliothek sucht src neben vendor.
  if [[ "$3" == bibliothek ]]; then cp -R "$source/src" "$folder/src"; fi
  composer install --working-dir="$folder" --no-dev --no-interaction --no-progress --no-scripts --no-plugins --prefer-dist --optimize-autoloader --quiet
  # Tests und Dokumentation der Pakete braucht niemand auf dem Webspace.
  (cd "$folder/vendor" && find . -type f -path './*/*/*' \
    | grep -vE '^\./[^/]+/[^/]+/(tests?|Tests|docs|examples|benchmark|\.github|\.phan|public)/' \
    | grep -vE '/(\.[^/]+|(README|CHANGELOG|CONTRIBUTING|SECURITY|UPGRADE|CODE_OF_CONDUCT|SMTPUTF8)[^/]*\.md|phpunit[^/]*|phpstan[^/]*|psalm[^/]*|phpcs[^/]*|phpmd[^/]*|phpdoc[^/]*|appveyor[^/]*)$' > "$work/liste-$3" || true
   find . -type f -path './composer/*' >> "$work/liste-$3"
   echo ./autoload.php >> "$work/liste-$3"
   mkdir -p "$destination/vendor"
   sort -u "$work/liste-$3" | tar -cf - -T - | tar -xf - -C "$destination/vendor")
}
install_vendor "$root/lib" "$package/lib" bibliothek
install_vendor "$root/app" "$package" anwendung
cp "$root/app/src/.htaccess" "$package/lib/.htaccess"
cp "$root/app/src/.htaccess" "$package/vendor/.htaccess"

# Module ohne Tests
for manifest in "$root"/modules/*/module.json; do
  [[ -f "$manifest" ]] || continue
  folder="$(dirname "$manifest")"
  mkdir -p "$package/module/$(basename "$folder")"
  (cd "$folder" && find . -type f ! -path './tests/*' | tar -cf - -T -) | tar -xf - -C "$package/module/$(basename "$folder")"
done

printf '{"name":"mulink-standalone","version":"%s","php":"8.1.2"}\n' "$version" > "$package/paket.json"

# Jede PHP-Datei muss sich lesen lassen.
find "$package" -name '*.php' -not -path '*/vendor/*' -print0 | xargs -0 -n 40 -P 4 php -l > "$work/lint" 2>&1 || { grep -v '^No syntax' "$work/lint" >&2; exit 1; }

find "$package" -name .DS_Store -delete
find "$package" -type d -exec chmod 755 {} +
find "$package" -type f -exec chmod 644 {} +
chmod 755 "$package/bin/console"
(cd "$package" && find . -type f ! -name pruefsummen.txt | sed 's|^\./||' | sort | tr '\n' '\0' | xargs -0 shasum -a 256 > "$work/pruefsummen.txt")
install -m 644 "$work/pruefsummen.txt" "$package/pruefsummen.txt"

# Alle Dateien tragen den Zeitpunkt des letzten Commits, dazu eine feste Reihenfolge. Ein fester Zeitstempel für alle
# Fassungen wäre falsch: OPcache erkennt geänderte Dateien daran, wenn jemand eine neue Fassung von Hand einspielt.
epoch="${SOURCE_DATE_EPOCH:-$(git -C "$root" log -1 --format=%ct 2>/dev/null || true)}"
find "$package" -exec touch -t "$(php -r 'echo gmdate("YmdHi.s", (int)$argv[1]);' "${epoch:-1767225600}")" {} +
name="mulink-standalone-$version.zip"
(cd "$work" && find mulink -type f | sort | zip -X -q -9 "$work/paket.zip" -@)
mv -f "$work/paket.zip" "$target/$name"
(cd "$target" && shasum -a 256 "$name" > "$name.sha256")
echo "$target/$name"
echo "$(find "$package" -type f | wc -l | tr -d ' ') Dateien, $(du -h "$target/$name" | cut -f1 | tr -d ' ')"
