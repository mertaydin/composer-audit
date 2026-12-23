#!/usr/bin/env bash
#
# Adds a .deb to a signed apt repository and regenerates the repository files.
# Run by GitHub Actions (release.yml) for the gh-pages branch; also works locally.
#
#   packaging/apt-repo.sh REPO_DIR PACKAGE.deb [PUBLIC_URL]
#
# Environment:
#   GPG_KEY_ID      signing key (empty: first secret key in the keyring)
#   GPG_PASSPHRASE  key passphrase (if any)
#
# Requires: apt-ftparchive (apt-utils), gpg.
#
# Generated layout:
#   pool/main/c/composer-audit/*.deb          all versions (old ones are kept)
#   dists/stable/main/binary-{amd64,arm64}/Packages(.gz)
#   dists/stable/{Release,InRelease,Release.gpg}
#   composer-audit.gpg / composer-audit.asc   signing key (public)
#   index.html                                install instructions

set -euo pipefail

PKG="composer-audit"
SUITE="stable"
COMPONENT="main"
# An Architecture: all package appears in every architecture list
ARCHS=(amd64 arm64)

die() { echo "ERROR: $*" >&2; exit 1; }

[[ $# -ge 2 ]] || die "usage: $0 REPO_DIR PACKAGE.deb [PUBLIC_URL]"

REPO="$1"
DEB="$(cd "$(dirname "$2")" && pwd)/$(basename "$2")"
URL="${3:-https://mertaydin.github.io/composer-audit}"

[[ -f "$DEB" ]] || die "package not found: $DEB"
command -v apt-ftparchive >/dev/null || die "apt-ftparchive not found (sudo apt install apt-utils)"
command -v gpg >/dev/null || die "gpg not found"

KEY="${GPG_KEY_ID:-$(gpg --batch --list-secret-keys --with-colons 2>/dev/null | awk -F: '/^fpr:/ { print $10; exit }')}"
[[ -n "$KEY" ]] || die "no secret GPG key found for signing"

sign() {
    local args=(--batch --yes --local-user "$KEY" --digest-algo SHA512)

    if [[ -n "${GPG_PASSPHRASE:-}" ]]; then
        # Keep the passphrase out of argv: read it from a file descriptor
        gpg "${args[@]}" --pinentry-mode loopback --passphrase-fd 3 "$@" 3<<<"$GPG_PASSPHRASE"
    else
        gpg "${args[@]}" "$@"
    fi
}

mkdir -p "$REPO"
cd "$REPO"

POOL="pool/$COMPONENT/${PKG:0:1}/$PKG"
mkdir -p "$POOL"
cp "$DEB" "$POOL/"

# ---------------- package lists ----------------

for ARCH in "${ARCHS[@]}"; do
    DIR="dists/$SUITE/$COMPONENT/binary-$ARCH"
    mkdir -p "$DIR"
    apt-ftparchive packages pool > "$DIR/Packages"
    gzip -9nkf "$DIR/Packages"
done

# ---------------- Release + signatures ----------------

# Release is not written straight into the directory it scans (it would list itself)
TMP="$(mktemp)"
trap 'rm -f "$TMP"' EXIT

apt-ftparchive \
    -o APT::FTPArchive::Release::Origin="$PKG" \
    -o APT::FTPArchive::Release::Label="$PKG" \
    -o APT::FTPArchive::Release::Suite="$SUITE" \
    -o APT::FTPArchive::Release::Codename="$SUITE" \
    -o APT::FTPArchive::Release::Components="$COMPONENT" \
    -o APT::FTPArchive::Release::Architectures="${ARCHS[*]}" \
    -o APT::FTPArchive::Release::Description="$PKG apt repository" \
    release "dists/$SUITE" > "$TMP"

mv "$TMP" "dists/$SUITE/Release"

sign --clearsign --output "dists/$SUITE/InRelease" "dists/$SUITE/Release"
sign --armor --detach-sign --output "dists/$SUITE/Release.gpg" "dists/$SUITE/Release"

# ---------------- public key and page ----------------

gpg --batch --yes --export "$KEY" > "$PKG.gpg"
gpg --batch --yes --armor --export "$KEY" > "$PKG.asc"

# GitHub Pages: serve underscore/dot files without Jekyll getting in the way
touch .nojekyll

LATEST="$(basename "$DEB")"

cat > index.html <<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>$PKG apt repository</title>
<style>
  body { font: 16px/1.5 system-ui, sans-serif; max-width: 46rem; margin: 3rem auto; padding: 0 1rem; color: #222; }
  pre  { background: #f4f4f4; padding: 1rem; overflow-x: auto; border-radius: 6px; }
  code { font-family: ui-monospace, monospace; font-size: .9em; }
</style>
</head>
<body>
<h1>$PKG</h1>
<p>composer audit, update checks, outdated packages, Laravel support status
and PHP compatibility checks across every PHP project in a directory.
Ubuntu 22.04 and later.</p>

<h2>Installation</h2>
<p>Pick <strong>one</strong> of the two package sources below. Both give the
same tool and both deliver updates through <code>sudo apt upgrade</code>.</p>

<h3>Option 1: Ubuntu PPA (Launchpad)</h3>
<p>For Ubuntu 22.04 (jammy) and 24.04 (noble). Packages are built and signed
by Launchpad.</p>
<pre><code>sudo apt install software-properties-common   # provides add-apt-repository (minimal servers)
sudo add-apt-repository ppa:mertaydin/composer-audit
sudo apt update
sudo apt install $PKG
$PKG doctor</code></pre>
<p>PPA page and build status:
<a href="https://launchpad.net/~mertaydin/+archive/ubuntu/composer-audit">launchpad.net/~mertaydin/+archive/ubuntu/composer-audit</a></p>

<h3>Option 2: this apt repository (GitHub)</h3>
<p>Works on any Ubuntu 22.04+ or Debian release with PHP 8.1+. New versions
appear here first, as soon as they are released on GitHub.</p>
<pre><code>sudo install -d -m 0755 /etc/apt/keyrings
curl -fsSL $URL/$PKG.gpg | sudo tee /etc/apt/keyrings/$PKG.gpg &gt; /dev/null
echo "deb [signed-by=/etc/apt/keyrings/$PKG.gpg] $URL $SUITE $COMPONENT" \\
  | sudo tee /etc/apt/sources.list.d/$PKG.list
sudo apt update
sudo apt install $PKG
$PKG doctor</code></pre>

<h2>One-off install without adding a repository</h2>
<pre><code>curl -fsSLO $URL/$POOL/$LATEST
sudo apt install ./$LATEST</code></pre>

<p>This does not update automatically.</p>

<h2>Signing key (option 2)</h2>
<pre><code>$(gpg --batch --fingerprint "$KEY" 2>/dev/null | sed -n '2p' | sed 's/^ *//')</code></pre>

<p>Source code, issues and release notes:
<a href="https://github.com/mertaydin/$PKG">github.com/mertaydin/$PKG</a></p>
</body>
</html>
HTML

echo "✓ repository updated: $REPO  ($LATEST)"
