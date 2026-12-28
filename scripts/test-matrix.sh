#!/bin/sh
# Führt die Tests der Bibliothek und der Module gegen mehrere Datenbanken und PHP-Versionen aus, je zwei zugleich.
#
# Aufruf: scripts/test-matrix.sh [sqlite] [mysql] [mariadb] [mariadb-alt] [php81] [php84]   ohne Angabe: alle
# Braucht Docker. Startet nur eigene Container mit dem Namen mulink-test-… und entfernt sie danach wieder.
set -u
root=$(cd "$(dirname "$0")/.." && pwd)
logs=$(mktemp -d)

database() { # Name, Abbild, Port
    container="mulink-test-$1-$$"
    # Testdaten liegen im Arbeitsspeicher und dürfen bei einem Absturz verloren gehen. Das spart viel Zeit.
    docker run -d --rm --name "$container" --tmpfs /var/lib/mysql -e MYSQL_ROOT_PASSWORD=geheim -e MARIADB_ROOT_PASSWORD=geheim -p "127.0.0.1:$3:3306" \
        "$2" --skip-log-bin --innodb-flush-log-at-trx-commit=0 --innodb-doublewrite=0 >/dev/null || return 1
    tries=0
    until php -r 'try { new PDO("mysql:host=127.0.0.1;port='"$3"'", "root", "geheim"); } catch (Throwable) { exit(1); }' 2>/dev/null; do
        tries=$((tries + 1))
        if [ $tries -gt 60 ]; then docker logs --tail 20 "$container"; docker stop "$container" >/dev/null; return 1; fi
        sleep 1
    done
    MULINK_TEST_MYSQL="mysql://root:geheim@127.0.0.1:$3" "$root/scripts/test-shards.sh"
    result=$?
    docker stop "$container" >/dev/null
    return $result
}

php_version() { # Abbild
    docker run --rm -v "$root:/projekt:ro" "$1" sh /projekt/scripts/test-shards.sh
}

run() {
    case $1 in
        sqlite) "$root/scripts/test-shards.sh" ;;
        mysql) database mysql mysql:8.4 33306 ;;
        mariadb) database mariadb mariadb:11.4 33307 ;;
        mariadb-alt) database mariadb-alt mariadb:10.5 33308 ;;
        php81) php_version php:8.1-cli ;;
        php84) php_version php:8.4-cli ;;
        *) echo "Unbekannt: $1"; return 1 ;;
    esac
}

wait_for() { # Prozess, Name
    if wait "$1"; then echo "ok      $2  $(grep -E '^(OK|Tests:|Testfälle)' "$logs/$2" | tr '\n' ' ')"; else failed=1; echo "FEHLER  $2"; cat "$logs/$2"; fi
}

failed=0
[ $# -gt 0 ] || set -- mysql php81 mariadb php84 mariadb-alt sqlite
while [ $# -gt 0 ]; do
    first=$1; shift
    run "$first" >"$logs/$first" 2>&1 & one=$!
    if [ $# -gt 0 ]; then
        second=$1; shift
        run "$second" >"$logs/$second" 2>&1 & two=$!
        wait_for $one "$first"; wait_for $two "$second"
    else
        wait_for $one "$first"
    fi
done
rm -r "$logs"
exit $failed
