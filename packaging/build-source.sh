#!/usr/bin/env bash
#
# Builds signed source packages for a Launchpad PPA (one per Ubuntu series).
#
#   DEBFULLNAME="Full Name" DEBEMAIL="you@example.com" packaging/build-source.sh
#
# Environment:
#   DEBFULLNAME, DEBEMAIL   packager; must match the identity of the GPG key
#                           registered on Launchpad (otherwise the upload is
#                           rejected). If set, replaces the placeholder in
#                           debian/control and debian/changelog.
#   SERIES                  Ubuntu series (default: "jammy noble")
#   GPG_KEY_ID              signing key (default: the key for DEBEMAIL)
#   UNSIGNED=1              unsigned (for CI/dry runs; Launchpad rejects it)
#
# Version: VERSION file + "~SERIES1" (e.g. 0.2.0~jammy1, 0.2.0~noble1).
# Thanks to "~", 0.2.0 from the GitHub repository sorts as newer than these.
# The top entry of debian/changelog must match VERSION.
#
# Output: dist/source/*.dsc, *.tar.xz, *_source.changes
# Upload: dput ppa:mertaydin/composer-audit dist/source/*_source.changes
#
# Requires: sudo apt install devscripts debhelper dput

set -euo pipefail

PKG="composer-audit"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
VERSION="$(tr -d '[:space:]' < "$ROOT/VERSION")"
SERIES="${SERIES:-jammy noble}"
OUT="$ROOT/dist/source"

die() { echo "ERROR: $*" >&2; exit 1; }

for TOOL in dpkg-buildpackage dpkg-parsechangelog dh; do
    command -v "$TOOL" >/dev/null || die "$TOOL not found (sudo apt install devscripts debhelper)"
done

TOP="$(dpkg-parsechangelog -l "$ROOT/debian/changelog" -S Version)"
[[ "$TOP" == "$VERSION" ]] \
    || die "debian/changelog top version is $TOP but VERSION is $VERSION. First run: dch -v $VERSION \"...\" && dch -r ''"

if [[ -z "${UNSIGNED:-}" ]]; then
    [[ -n "${DEBFULLNAME:-}" && -n "${DEBEMAIL:-}" ]] \
        || die "set DEBFULLNAME and DEBEMAIL for a signed package (or UNSIGNED=1 for a dry run)"
fi

MAINT=""
[[ -n "${DEBFULLNAME:-}" && -n "${DEBEMAIL:-}" ]] && MAINT="$DEBFULLNAME <$DEBEMAIL>"

# Copy the tree to a temp directory: repository files stay untouched and vboxsf causes no trouble
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

mkdir -p "$OUT"

for S in $SERIES; do

    V="${VERSION}~${S}1"
    TREE="$WORK/$PKG-$V"

    mkdir -p "$TREE"
    tar -C "$ROOT" \
        --exclude=./.git --exclude=./dist --exclude=./build \
        --exclude=./config.local.ini --exclude=.DS_Store \
        -cf - . | tar -C "$TREE" -xf -

    if [[ -n "$MAINT" ]]; then
        sed -i "s|^Maintainer: .*|Maintainer: $MAINT|" "$TREE/debian/control"
    fi

    # Rewrite the top changelog entry for this version: header "(V) SERIES",
    # trailer line = packager + current time. (Adding a new entry on top would
    # leave 0.2.0 below it, which sorts higher than 0.2.0~jammy1 and breaks the order.)
    awk -v head="$PKG ($V) $S; urgency=medium" \
        -v maint="$MAINT" -v date="$(date -R)" '
        NR == 1 { print head; next }
        !done && /^ -- / {
            if (maint != "") {
                print " -- " maint "  " date
            } else {
                line = $0
                sub(/>  .*$/, ">  " date, line)
                print line
            }
            done = 1
            next
        }
        { print }
    ' "$ROOT/debian/changelog" > "$TREE/debian/changelog"

    SIGN=(-us -uc)

    if [[ -z "${UNSIGNED:-}" ]]; then
        SIGN=("-k${GPG_KEY_ID:-$DEBEMAIL}")
    fi

    echo "→ $PKG $V ($S)"

    # -S: source only, -d: skip build-dependency check (dh is enough for clean)
    (cd "$TREE" && dpkg-buildpackage -S -d "${SIGN[@]}")

    mv "$WORK/${PKG}_${V}"* "$OUT/"
done

echo
echo "✓ $OUT"
ls -1 "$OUT" | sed 's/^/  /'

if [[ -z "${UNSIGNED:-}" ]]; then
    echo
    echo "Upload:"
    echo "  dput ppa:mertaydin/$PKG $OUT/*_source.changes"
fi
