#!/usr/bin/env bash
#
# Builds the composer-audit .deb package.
#
#   packaging/build-deb.sh
#   MAINTAINER="Full Name <you@example.com>" packaging/build-deb.sh
#
# Output: dist/composer-audit_VERSION_all.deb
# Requires: dpkg-deb (preinstalled on Ubuntu/Debian). If php is available,
# a syntax check runs first.
#
# The package tree is assembled in a temporary directory: Vagrant shared
# folders (vboxsf) do not always support symlinks and permissions.

set -euo pipefail

PKG="composer-audit"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
VERSION="$(tr -d '[:space:]' < "$ROOT/VERSION")"
MAINTAINER="${MAINTAINER:-composer-audit maintainers <root@localhost>}"
DIST="$ROOT/dist"
DEB="$DIST/${PKG}_${VERSION}_all.deb"

command -v dpkg-deb >/dev/null || { echo "dpkg-deb not found (build on Ubuntu/Debian)." >&2; exit 1; }

[[ "$VERSION" =~ ^[0-9][0-9A-Za-z.+~-]*$ ]] || { echo "Invalid version: $VERSION" >&2; exit 1; }

# ---------------- syntax check ----------------

if command -v php >/dev/null; then
    echo "→ PHP syntax check ($(php -r 'echo PHP_VERSION;'))"
    while IFS= read -r -d '' FILE; do
        php -l "$FILE" >/dev/null || { echo "Syntax error: $FILE" >&2; exit 1; }
    done < <(find "$ROOT/src" -name '*.php' -print0; printf '%s\0' "$ROOT/bin/$PKG")
    php -r 'exit(parse_ini_file($argv[1], true, INI_SCANNER_RAW) === false ? 1 : 0);' "$ROOT/packaging/config.ini" \
        || { echo "INI error: packaging/config.ini" >&2; exit 1; }
    bash -n "$ROOT/packaging/completion/$PKG" || { echo "Syntax error: packaging/completion/$PKG" >&2; exit 1; }
    if command -v zsh >/dev/null; then
        zsh -n "$ROOT/packaging/completion/_$PKG" || { echo "Syntax error: packaging/completion/_$PKG" >&2; exit 1; }
    fi
    if command -v fish >/dev/null; then
        fish -n "$ROOT/packaging/completion/$PKG.fish" || { echo "Syntax error: packaging/completion/$PKG.fish" >&2; exit 1; }
    fi
else
    echo "! php not found, syntax check skipped" >&2
fi

# ---------------- package tree ----------------

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

TREE="$WORK/${PKG}_${VERSION}_all"
APP="$TREE/usr/share/$PKG"

install -d -m 755 \
    "$TREE/DEBIAN" \
    "$APP" \
    "$TREE/usr/bin" \
    "$TREE/etc/$PKG" \
    "$TREE/usr/share/doc/$PKG" \
    "$TREE/usr/share/man/man1" \
    "$TREE/usr/lib/systemd/system" \
    "$TREE/usr/share/bash-completion/completions" \
    "$TREE/usr/share/zsh/vendor-completions" \
    "$TREE/usr/share/fish/vendor_completions.d"

cp -R "$ROOT/bin" "$ROOT/src" "$APP/"
install -m 644 "$ROOT/VERSION" "$APP/VERSION"

# Permissions: directories 755, files 644, executable 755
find "$APP" -type d -exec chmod 755 {} +
find "$APP" -type f -exec chmod 644 {} +
chmod 755 "$APP/bin/$PKG"

ln -s "../share/$PKG/bin/$PKG" "$TREE/usr/bin/$PKG"

install -m 644 "$ROOT/packaging/config.ini" "$TREE/etc/$PKG/config.ini"
install -m 644 "$ROOT/README.md" "$TREE/usr/share/doc/$PKG/README.md"
install -m 644 "$ROOT/debian/copyright" "$TREE/usr/share/doc/$PKG/copyright"

# Manual page (compressed, as Debian policy requires)
gzip -9n < "$ROOT/packaging/$PKG.1" > "$TREE/usr/share/man/man1/$PKG.1.gz"
chmod 644 "$TREE/usr/share/man/man1/$PKG.1.gz"

# systemd timer templates: scan and weekly digest (not enabled; see composer-audit(1),
# SCHEDULED RUNS and WEEKLY DIGEST)
install -m 644 "$ROOT/packaging/systemd/$PKG@.service" "$ROOT/packaging/systemd/$PKG@.timer" \
    "$ROOT/packaging/systemd/$PKG-digest@.service" "$ROOT/packaging/systemd/$PKG-digest@.timer" \
    "$TREE/usr/lib/systemd/system/"

# bash completion (loaded on demand by the bash-completion package)
install -m 644 "$ROOT/packaging/completion/$PKG" "$TREE/usr/share/bash-completion/completions/$PKG"

# zsh and fish completion (in their default search paths on Debian/Ubuntu)
install -m 644 "$ROOT/packaging/completion/_$PKG" "$TREE/usr/share/zsh/vendor-completions/_$PKG"
install -m 644 "$ROOT/packaging/completion/$PKG.fish" "$TREE/usr/share/fish/vendor_completions.d/$PKG.fish"

# ---------------- DEBIAN/ ----------------

SIZE="$(du -sk --exclude=DEBIAN "$TREE" | cut -f1)"

sed -e "s|@VERSION@|$VERSION|" \
    -e "s|@MAINTAINER@|$MAINTAINER|" \
    -e "s|@SIZE@|$SIZE|" \
    "$ROOT/packaging/control" > "$TREE/DEBIAN/control"

# Config file under /etc: user changes are preserved on upgrade
echo "/etc/$PKG/config.ini" > "$TREE/DEBIAN/conffiles"

chmod 644 "$TREE/DEBIAN/control" "$TREE/DEBIAN/conffiles"

# Make systemd see new or changed unit files (no unit is enabled or started)
for SCRIPT in postinst postrm; do
    cat > "$TREE/DEBIAN/$SCRIPT" <<'SH'
#!/bin/sh
set -e
if [ -d /run/systemd/system ]; then
    systemctl --system daemon-reload >/dev/null 2>&1 || true
fi
exit 0
SH
    chmod 755 "$TREE/DEBIAN/$SCRIPT"
done

# ---------------- build ----------------

mkdir -p "$DIST"

# xz: readable by dpkg on 22.04 / 24.04 and older releases
dpkg-deb --root-owner-group -Zxz --build "$TREE" "$DEB" >/dev/null

echo "✓ $DEB"
dpkg-deb --info "$DEB" | sed -n '/Package:/,/Depends:/p'
