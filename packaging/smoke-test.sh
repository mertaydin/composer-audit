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

# Laravel calendar from a local file (endoflife.date v1 format): no network needed
cat > "$WORK/calendar.json" <<'JSON'
{"result": {"releases": [
  {"name": "13", "eoasFrom": "2027-09-30", "eolFrom": "2028-03-17", "custom": {"supportedPhpVersions": "8.3 - 8.6"}},
  {"name": "12", "eoasFrom": "2026-08-13", "eolFrom": "2027-02-24", "custom": {"supportedPhpVersions": "8.2 - 8.5"}}
]}}
JSON

# Keep the calendar cache out of the real home directory
export XDG_CACHE_HOME="$WORK/cache"

cat > "$WORK/config.ini" <<INI
base_dir = $WORK/projects
favorites = small
timeout = 120
jobs = 2
laravel_calendar_url = file://$WORK/calendar.json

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

# Laravel calendar: read from the file, cached, and the fallback when the
# source cannot be reached
grep -q "local file, updated" "$WORK/laravel.log" || fail "laravel: calendar not read from laravel_calendar_url" "$WORK/laravel.log"
[[ -s "$WORK/cache/composer-audit/laravel-calendar.json" ]] || fail "laravel: calendar cache not written"

rm -f "$WORK/cache/composer-audit/laravel-calendar.json"
sed -i "s|^laravel_calendar_url = .*|laravel_calendar_url = https://127.0.0.1:9/unreachable.json|" "$WORK/config.ini"
check laravel-offline laravel
grep -q "built-in list" "$WORK/laravel-offline.log" || fail "laravel: no fallback to the built-in list" "$WORK/laravel-offline.log"

# Installed by the package: manual page and systemd units (skipped for a source checkout)
if [[ "$BIN" == "composer-audit" ]]; then
    [[ -f /usr/share/man/man1/composer-audit.1.gz ]] || fail "manual page not installed"
    for U in composer-audit@.service composer-audit@.timer; do
        [[ -f "/usr/lib/systemd/system/$U" || -f "/lib/systemd/system/$U" ]] || fail "systemd unit not installed: $U"
    done
    [[ -f /usr/share/bash-completion/completions/composer-audit ]] || fail "bash completion not installed"
fi

# projects --names: plain list, one name per line (used by the completion)
"$BIN" --config "$WORK/config.ini" projects --names > "$WORK/names.log" 2>&1 || fail "projects --names failed" "$WORK/names.log"
grep -qx "small" "$WORK/names.log" || fail "projects --names: 'small' not listed" "$WORK/names.log"
! grep -q "[║★]" "$WORK/names.log" || fail "projects --names: output is not a plain list" "$WORK/names.log"

"$BIN" audit --names > "$WORK/names-usage.log" 2>&1
[[ $? -eq 2 ]] || fail "--names outside projects did not return 2" "$WORK/names-usage.log"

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
