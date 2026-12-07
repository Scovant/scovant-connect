#!/usr/bin/env bash
# Builds build/scovant-connect-<version>.zip: exactly the scovant-connect/
# folder, which is what WordPress installs. Tests and tooling are not in it.
set -euo pipefail
cd "$(dirname "$0")/.."
VERSION="$(sed -n "s/^define('SCOVANT_CONNECT_VERSION', '\([^']*\)');$/\1/p" scovant-connect/scovant-connect.php)"
[ -n "$VERSION" ] || { echo "could not read the version" >&2; exit 1; }
STABLE="$(sed -n 's/^Stable tag:[[:space:]]*//p' scovant-connect/readme.txt)"
[ "$VERSION" = "$STABLE" ] || { echo "version $VERSION but Stable tag $STABLE" >&2; exit 1; }
mkdir -p build
OUT="build/scovant-connect-$VERSION.zip"
rm -f "$OUT"
python3 - "$OUT" <<'PY'
import os, sys, zipfile
out = sys.argv[1]
with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as z:
    for root, dirs, files in os.walk("scovant-connect"):
        dirs.sort()
        for name in sorted(files):
            path = os.path.join(root, name)
            info = zipfile.ZipInfo(path, date_time=(2026, 1, 1, 0, 0, 0))
            info.external_attr = 0o644 << 16
            info.compress_type = zipfile.ZIP_DEFLATED
            with open(path, "rb") as f:
                z.writestr(info, f.read())
    names = z.namelist()
assert names and all(n.startswith("scovant-connect/") for n in names), names
print(f"{out}: {len(names)} files")
PY
