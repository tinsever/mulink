#!/usr/bin/env bash
# Baut die WoltLab-Pakete nach dist/. Gleiche Quellen ergeben immer dieselben Dateien.
#
# Aufruf: scripts/build-woltlab.sh [--version X.Y.Z] [--out ORDNER] [--example]
#   --version  überschreibt die Version aus package.xml, etwa für Prüfungen der Aktualisierung
#   --out      Zielordner statt dist/
#   --example  baut zusätzlich das Beispielpaket aus examples/woltlab-modul
set -euo pipefail
cd "$(dirname "$0")/.."

version='' out='dist' example=0
while [ $# -gt 0 ]; do
	case "$1" in
		--version) version="$2"; shift 2 ;;
		--out) out="$2"; shift 2 ;;
		--example) example=1; shift ;;
		*) echo "Unbekannte Angabe: $1" >&2; exit 2 ;;
	esac
done

math='lib/vendor/brick/math'
if [ ! -d "$math/src" ]; then
	echo "Es fehlt $math. Führe zuerst aus: composer install --working-dir=lib" >&2
	exit 1
fi

export COPYFILE_DISABLE=1 LC_ALL=C
stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT

# Ordner ohne Entwicklungsdateien kopieren.
copy() {
	mkdir -p "$2"
	(cd "$1" && find . \( -name .DS_Store -o -name '._*' -o -name tests \) -prune -o -type f -print0 | tar --null -T - -cf -) | tar -xf - -C "$2"
}

core="$stage/com.tinsever.wcf.mulink"
copy woltlab/mulink "$core"
copy lib/src "$core/files/lib/mulink/src"
for folder in types help administration; do copy "lib/resources/$folder" "$core/files/lib/mulink/resources/$folder"; done
copy "$math/src" "$core/files/lib/mulink/vendor/brick/math"
cp "$math/LICENSE" "$core/files/lib/mulink/vendor/brick/math/LICENSE"
for module in flughafen gesetzblatt; do
	if [ -f "modules/$module/module.json" ]; then copy "modules/$module" "$core/files/lib/mulink/modules/$module"; fi
done
mkdir -p "$core/files/style/mulink"
cp lib/resources/ui/mu.css "$core/files/style/mulink/mu.css"
cp lib/resources/ui/mu.js "$core/files/js/mulink/mu.js"
packages=("$core")

if [ -f modules/bank/module.json ]; then
	bank="$stage/com.tinsever.wcf.mulink.bank"
	copy woltlab/bank "$bank"
	copy modules/bank "$bank/files/lib/mulink-modules/com.tinsever.wcf.mulink.bank/bank"
	packages+=("$bank")
fi
if [ -f modules/wisim/module.json ]; then
	wisim="$stage/com.tinsever.wcf.wisim"
	copy woltlab/wisim "$wisim"
	# Die Börse baut auf WiSim auf und gehört deshalb in dasselbe Paket.
	for module in wisim boerse; do
		if [ -f "modules/$module/module.json" ]; then copy "modules/$module" "$wisim/files/lib/mulink-modules/com.tinsever.wcf.wisim/$module"; fi
	done
	packages+=("$wisim")
fi
if [ "$example" = 1 ]; then
	copy examples/woltlab-modul "$stage/com.example.wcf.staedte"
	packages+=("$stage/com.example.wcf.staedte")
fi

mkdir -p "$out"
python3 - "$out" "$version" "${packages[@]}" <<'PY'
import calendar, io, os, re, sys, tarfile

out, override, packages = sys.argv[1], sys.argv[2], sys.argv[3:]


def archive(entries, time):
    """Schreibt ein ustar-Archiv mit fester Reihenfolge, festen Zeiten und Rechten."""
    buffer = io.BytesIO()
    with tarfile.open(fileobj=buffer, mode="w", format=tarfile.USTAR_FORMAT) as tar:
        for name in sorted(entries):
            info = tarfile.TarInfo(name)
            info.size, info.mtime, info.mode = len(entries[name]), time, 0o644
            tar.addfile(info, io.BytesIO(entries[name]))
    return buffer.getvalue()


def tree(root):
    result = {}
    for folder, _, names in os.walk(root):
        for name in names:
            path = os.path.join(folder, name)
            with open(path, "rb") as handle:
                result[os.path.relpath(path, root).replace(os.sep, "/")] = handle.read()
    return result


# Andere Plugins dürfen brick/math in jeder Version mitbringen. Unsere Kopie bekommt deshalb einen eigenen Namensraum.
math = re.compile(rb"(?<!Vendor\\)\bBrick\\Math\b")

for package in packages:
    files = {name: math.sub(rb"MuLink\\Vendor\\Brick\\Math", data) if name.endswith(".php") else data for name, data in tree(package).items()}
    xml = files["package.xml"].decode()
    if override:
        xml = re.sub(r"<version>[^<]+</version>", f"<version>{override}</version>", xml, count=1)
        files["package.xml"] = xml.encode()
    version = re.search(r"<version>([^<]+)</version>", xml).group(1)
    date = re.search(r"<date>(\d+)-(\d+)-(\d+)</date>", xml).groups()
    time = calendar.timegm((*map(int, date), 0, 0, 0))
    entries, inner = {}, {}
    for name, data in files.items():
        folder, _, rest = name.partition("/")
        if folder in ("files", "templates", "acptemplates"):
            inner.setdefault(folder, {})[rest] = data
        elif name.endswith(".xml"):
            entries[name] = data
    for folder, content in inner.items():
        entries[folder + ".tar"] = archive(content, time)
    target = os.path.join(out, f"{os.path.basename(package)}-{version.replace(' ', '_')}.tar")
    with open(target, "wb") as handle:
        handle.write(archive(entries, time))
    print(f"Gebaut: {target}")
PY
