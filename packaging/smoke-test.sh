#!/usr/bin/env bash
#
# Runs the installed composer-audit against two temporary sample projects.
# Runs in CI after the .deb is installed; checks that the commands start and
# finish without errors (exit code 0 or 1), not that the results are correct.
#
#   packaging/smoke-test.sh [path to composer-audit]

set -uo pipefail

BIN="${1:-composer-audit}"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

FAILED=0

# Two projects: one without dependencies, one with a single small dependency
mkdir -p "$WORK/projects/empty" "$WORK/projects/small"
echo '{"name":"example/empty","require":{}}' > "$WORK/projects/empty/composer.json"
echo '{"name":"example/small","require":{"psr/log":"^1.0"}}' > "$WORK/projects/small/composer.json"

for P in empty small; do
    (cd "$WORK/projects/$P" && composer update --no-interaction --no-progress --quiet) \
        || { echo "ERROR: composer update ($P)" >&2; exit 1; }
done

cat > "$WORK/config.ini" <<INI
base_dir = $WORK/projects
favorites = small
timeout = 120
jobs = 2

[project_php]
empty = $(command -v php)
INI

check() {
    local name="$1"; shift
    local code=0

    echo
    echo "▶ composer-audit $*"
    "$BIN" --config "$WORK/config.ini" --no-color "$@" || code=$?

    if (( code > 1 )); then
        echo "✗ $name: exit code $code" >&2
        FAILED=1
    else
        echo "✓ $name: exit code $code"
    fi
}

check version      --version
check help         help
check doctor       doctor
check projects     projects
check audit        audit
check audit-square audit --square
check update-check update-check
check outdated     outdated --square
check laravel      laravel
check php          php
check report-md    audit --report "$WORK/report.md"
check report-json  update-check --report "$WORK/report.json"
check report-csv   outdated --report "$WORK/report.csv"
check run          run                     # no terminal → automatic, no update
check run-legacy   --only small            # no command + option = run
check legacy-flag  --fast-audit --favorites

for F in report.md report.json report.csv; do
    [[ -s "$WORK/$F" ]] || { echo "✗ report not written: $F" >&2; FAILED=1; }
done

php -r 'json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);' "$WORK/report.json" \
    || { echo "✗ report.json is not valid JSON" >&2; FAILED=1; }

# Invalid usage must return 2
"$BIN" audit --only x --favorites >/dev/null 2>&1
[[ $? -eq 2 ]] || { echo "✗ --only + --favorites did not return 2" >&2; FAILED=1; }

echo
(( FAILED == 0 )) && echo "✓ smoke test passed" || echo "✗ smoke test failed" >&2
exit "$FAILED"
