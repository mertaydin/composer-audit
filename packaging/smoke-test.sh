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

# Reports a failure. On GitHub Actions it is also written as an error
# annotation (with the last lines of output), which can be read through the
# public API without downloading the job log.
fail() {
    local title="$1" log="${2:-}"
    echo "✗ $title" >&2
    FAILED=1

    if [[ -n "${GITHUB_ACTIONS:-}" ]]; then
        local body=""
        # Annotation escaping: % → %25, newline → %0A (carriage returns dropped)
        [[ -n "$log" && -f "$log" ]] && body="$(tail -n 40 "$log" | tr -d '\r' \
            | sed 's/%/%25/g' | awk '{ printf "%s%s", (NR > 1 ? "%0A" : ""), $0 }')"
        echo "::error title=smoke test: ${title//[:,]/ }::${body:-$title}"
    fi
}

# Two projects: one without dependencies, one with a single small dependency
mkdir -p "$WORK/projects/empty" "$WORK/projects/small"
echo '{"name":"example/empty","require":{}}' > "$WORK/projects/empty/composer.json"
echo '{"name":"example/small","require":{"psr/log":"^1.0"}}' > "$WORK/projects/small/composer.json"

for P in empty small; do
    if ! (cd "$WORK/projects/$P" && composer update --no-interaction --no-progress) > "$WORK/setup.log" 2>&1; then
        cat "$WORK/setup.log"
        fail "composer update ($P)" "$WORK/setup.log"
        exit 1
    fi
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

    local log="$WORK/$name.log"

    echo
    echo "▶ composer-audit $*"
    "$BIN" --config "$WORK/config.ini" --no-color "$@" > "$log" 2>&1 || code=$?
    cat "$log"

    if (( code > 1 )); then
        fail "$name: exit code $code" "$log"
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
    [[ -s "$WORK/$F" ]] || fail "report not written: $F"
done

php -r 'json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);' "$WORK/report.json" \
    > "$WORK/json.log" 2>&1 || fail "report.json is not valid JSON" "$WORK/json.log"

# Invalid usage must return 2
"$BIN" audit --only x --favorites > "$WORK/usage.log" 2>&1
[[ $? -eq 2 ]] || fail "--only + --favorites did not return 2" "$WORK/usage.log"

echo
(( FAILED == 0 )) && echo "✓ smoke test passed" || echo "✗ smoke test failed" >&2
exit "$FAILED"
