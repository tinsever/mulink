#!/bin/sh
# Verteilt die Tests auf vier Prozesse, die zugleich laufen. Die Tests hängen nicht voneinander ab.
# Aufruf: scripts/test-shards.sh [app]   (nutzt MULINK_TEST_MYSQL, wenn gesetzt)
#   ohne Angabe  Bibliothek und Module
#   app          eigenständige Anwendung
cd "$(dirname "$0")/../lib" || exit 1
config="phpunit.xml"; [ "${1:-}" = app ] && config="../app/phpunit.xml"
work=$(mktemp -d)
vendor/bin/phpunit -c "$config" --list-tests | sed -n 's/^ - .*\\\([A-Za-z]*::[A-Za-z0-9]*\).*/\1/p' | sort -u >"$work/tests"
[ -s "$work/tests" ] || { vendor/bin/phpunit -c "$config" --list-tests; exit 1; }
part=0; jobs=""
while [ $part -lt 4 ]; do
    filter=$(awk -v p=$part 'NR % 4 == p' "$work/tests" | paste -sd '|' -)
    if [ -n "$filter" ]; then
        vendor/bin/phpunit -c "$config" --do-not-cache-result --filter "/($filter)( |\$)/" >"$work/$part" 2>&1 & jobs="$jobs $!:$part"
    fi
    part=$((part + 1))
done
failed=0
for job in $jobs; do
    wait "${job%%:*}" || failed=1
    cat "$work/${job##*:}"
done
echo "Testfälle: $(wc -l <"$work/tests" | tr -d ' ')"
rm -r "$work"
exit $failed
