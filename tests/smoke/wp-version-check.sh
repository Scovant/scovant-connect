#!/usr/bin/env bash
# Is the plugin tested with the current WordPress?
#
# WordPress.org leaves a plugin out of directory search when its readme's "Tested up to"
# is below the current WordPress release, and a new release can change behaviour the
# plugin relies on (WordPress 7.2 did both). The weekly CI run calls this before the
# smoke test, which then runs on the newest WordPress image.
#
# Exit 1: WordPress has a newer major.minor than "Tested up to" — run the smoke test on
#         it, fix what breaks, then raise "Tested up to" and release.
# Exit 0: up to date, or the current version could not be read (our failure is not a
#         finding; it is printed as a warning).
set -uo pipefail
cd "$(dirname "$0")/../.."

URL="${WP_VERSION_URL:-https://api.wordpress.org/core/version-check/1.7/}"
README="${README:-scovant-connect/readme.txt}"

answer="$(curl -fsS --max-time 20 "$URL" 2>/dev/null || true)"
python3 - "$answer" "$README" <<'PY'
import json, re, sys

answer, readme = sys.argv[1], sys.argv[2]

def major_minor(version):
    parts = [int(p) for p in re.findall(r"\d+", version)[:2]]
    return tuple(parts + [0] * (2 - len(parts)))

try:
    offers = json.loads(answer)["offers"]
    current = offers[0]["version"]
    if not re.fullmatch(r"\d+(\.\d+){0,2}", current):
        raise ValueError(current)
except Exception:
    print("::warning::could not read the current WordPress version; nothing checked")
    sys.exit(0)

match = re.search(r"^Tested up to:\s*([0-9.]+)\s*$", open(readme, encoding="utf-8").read(), re.M)
if not match:
    print(f"::error::{readme} has no 'Tested up to' line")
    sys.exit(1)
tested = match.group(1)

if major_minor(current) > major_minor(tested):
    release = ".".join(str(p) for p in major_minor(current))
    print(f"::error::WordPress {release} is out, but {readme} says Tested up to: {tested}. "
          "The directory leaves the plugin out of search until this is raised. Run the smoke "
          f"test on WordPress {release}, fix what breaks, raise 'Tested up to' and release.")
    sys.exit(1)
print(f"WordPress {current}; Tested up to: {tested} — up to date")
PY
