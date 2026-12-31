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

# PHP calendar: the PHP running the tests gets security fixes for 30 more
# days, so audit must list it under END OF SUPPORT
PHP_MINOR="$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')"
cat > "$WORK/php-calendar.json" <<JSON
{"result": {"releases": [
  {"name": "$PHP_MINOR", "eoasFrom": "2020-01-01", "eolFrom": "$(date -d '+30 days' +%F)"}
]}}
JSON

# Keep the calendar cache, the run log and the --notify-new state out of the
# real home directory
export XDG_CACHE_HOME="$WORK/cache" XDG_STATE_HOME="$WORK/state"

cat > "$WORK/config.ini" <<INI
base_dir = $WORK/projects
favorites = small
timeout = 120
jobs = 2
laravel_calendar_url = file://$WORK/calendar.json
php_calendar_url = file://$WORK/php-calendar.json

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
grep -q "END OF SUPPORT" "$WORK/audit.log" && grep -q "PHP $PHP_MINOR: security fixes end .* (in 30 days)" "$WORK/audit.log" \
    || fail "audit: PHP ending in 30 days not listed under END OF SUPPORT" "$WORK/audit.log"
"$BIN" --no-color status --brief > "$WORK/status-eol.log" 2>&1
grep -q "Ending soon  PHP $PHP_MINOR" "$WORK/status-eol.log" \
    || fail "status --brief: no 'Ending soon' line for PHP $PHP_MINOR" "$WORK/status-eol.log"
check audit-square audit --square
check update-check update-check
check outdated     outdated --square
check laravel      laravel
check php          php
check report-md    audit --report "$WORK/report.md"
check report-json  update-check --report "$WORK/report.json"
check report-csv   outdated --report "$WORK/report.csv"
check report-html  audit --report "$WORK/report.html"
grep -q '<h1>Composer Audit Report</h1>' "$WORK/report.html" && grep -q '</html>' "$WORK/report.html" \
    || fail "report.html is incomplete" "$WORK/report-html.log"
! grep -Eiq '<(script|link)[ >]|src="https?:' "$WORK/report.html" \
    || fail "report.html loads external resources" "$WORK/report-html.log"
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
    for U in composer-audit@.service composer-audit@.timer composer-audit-digest@.service composer-audit-digest@.timer; do
        [[ -f "/usr/lib/systemd/system/$U" || -f "/lib/systemd/system/$U" ]] || fail "systemd unit not installed: $U"
    done
    [[ -f /usr/share/bash-completion/completions/composer-audit ]] || fail "bash completion not installed"
    [[ -f /usr/share/zsh/vendor-completions/_composer-audit ]] || fail "zsh completion not installed"
    [[ -f /usr/share/fish/vendor_completions.d/composer-audit.fish ]] || fail "fish completion not installed"
fi

# projects --names: plain list, one name per line (used by the completion)
"$BIN" --config "$WORK/config.ini" projects --names > "$WORK/names.log" 2>&1 || fail "projects --names failed" "$WORK/names.log"
grep -qx "small" "$WORK/names.log" || fail "projects --names: 'small' not listed" "$WORK/names.log"
! grep -q "[║★]" "$WORK/names.log" || fail "projects --names: output is not a plain list" "$WORK/names.log"

"$BIN" update-check --notify-new > "$WORK/notify-new-usage.log" 2>&1
[[ $? -eq 2 ]] || fail "--notify-new outside audit did not return 2" "$WORK/notify-new-usage.log"

"$BIN" audit --brief > "$WORK/brief-usage.log" 2>&1
[[ $? -eq 2 ]] || fail "--brief outside status did not return 2" "$WORK/brief-usage.log"

"$BIN" audit --names > "$WORK/names-usage.log" 2>&1
[[ $? -eq 2 ]] || fail "--names outside projects did not return 2" "$WORK/names-usage.log"

for F in report.md report.json report.csv; do
    [[ -s "$WORK/$F" ]] || fail "report not written: $F"
done

php -r 'json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);' "$WORK/report.json" \
    > "$WORK/json.log" 2>&1 || fail "report.json is not valid JSON" "$WORK/json.log"

# Ignore list, severity threshold and --notify-new, on a project with a known
# vulnerable package (guzzlehttp/psr7 1.8.2; the advisory DB is online, so the
# number of advisories can change, but CVE-2022-24775 stays)
mkdir -p "$WORK/vuln/psr7" "$WORK/state" "$WORK/bin" "$WORK/mail"
echo '{"require":{"guzzlehttp/psr7":"1.8.2"}}' > "$WORK/vuln/psr7/composer.json"

# Composer 2.9+ refuses packages with advisories unless told otherwise (the
# variable is ignored by older versions)
if (cd "$WORK/vuln/psr7" && COMPOSER_NO_SECURITY_BLOCKING=1 composer update --no-interaction --no-progress) \
        > "$WORK/setup-vuln.log" 2>&1; then

    # Fake sendmail: the e-mail goes to a file
    printf '#!/bin/sh\ncat > "%s/mail/$(date +%%s%%N).eml"\n' "$WORK" > "$WORK/bin/sendmail"
    chmod +x "$WORK/bin/sendmail"

    vuln() {
        local name="$1" want="$2"; shift 2
        local code=0
        # (COMPOSER_NO_SECURITY_BLOCKING: the update check would fail on the pinned version)
        PATH="$WORK/bin:$PATH" XDG_STATE_HOME="$WORK/state" COMPOSER_NO_SECURITY_BLOCKING=1 \
            "$BIN" --config "$WORK/vuln.ini" --no-color --no-npm audit "$@" > "$WORK/$name.log" 2>&1 || code=$?
        [[ "$code" == "$want" ]] && echo "✓ $name: exit code $code" || fail "$name: exit code $code, expected $want" "$WORK/$name.log"
    }
    mails() { ls "$WORK/mail" | wc -l; }

    printf 'base_dir = %s/vuln\n' "$WORK" > "$WORK/vuln.ini"
    vuln vuln-found 1 --report "$WORK/vuln-found.json"

    # Every advisory ID from the report (the screen shows only a few per package)
    IDS="$(grep -o 'CVE-[0-9]*-[0-9]*\|GHSA-[a-z0-9-]*' "$WORK/vuln-found.json" | sort -u)"
    { printf 'base_dir = %s/vuln\n[ignore]\n' "$WORK"; for ID in $IDS; do echo "$ID = 2099-12-31"; done; } > "$WORK/vuln.ini"
    vuln vuln-ignored 0
    grep -q "muted" "$WORK/vuln-ignored.log" || fail "ignore list: no muted advisories" "$WORK/vuln-ignored.log"

    printf 'base_dir = %s/vuln\n[ignore]\nCVE-2022-24775 = 2000-01-01\n' "$WORK" > "$WORK/vuln.ini"
    vuln vuln-expired 1
    grep -q "counted again" "$WORK/vuln-expired.log" || fail "ignore list: expired entry not reported" "$WORK/vuln-expired.log"

    printf 'base_dir = %s/vuln\n' "$WORK" > "$WORK/vuln.ini"
    vuln vuln-threshold 0 --min-severity critical

    vuln vuln-notify-first 1 --notify-new --notify-email test@example.invalid
    (( $(mails) == 1 )) || fail "--notify-new: first run sent $(mails) e-mails, expected 1" "$WORK/vuln-notify-first.log"
    vuln vuln-notify-again 1 --notify-new --notify-email test@example.invalid
    (( $(mails) == 1 )) || fail "--notify-new: e-mail sent again for known vulnerabilities" "$WORK/vuln-notify-again.log"

    # Webhooks: a local PHP server stores what it receives; /fail answers 400
    mkdir -p "$WORK/hook" "$WORK/xdg/composer-audit"
    cat > "$WORK/hook/router.php" <<'PHP'
<?php
$path = trim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
file_put_contents(__DIR__ . "/got-{$path}.json", file_get_contents('php://input'));
http_response_code($path === 'fail' ? 400 : 200);
PHP
    PORT=18765
    php -S "127.0.0.1:$PORT" -t "$WORK/hook" "$WORK/hook/router.php" > "$WORK/hook/server.log" 2>&1 &
    HOOK_PID=$!
    sleep 1
    printf 'WEBHOOK_URL="json:http://127.0.0.1:%s/json teams:http://127.0.0.1:%s/teams"\n' "$PORT" "$PORT" \
        > "$WORK/xdg/composer-audit/mail.conf"
    chmod 600 "$WORK/xdg/composer-audit/mail.conf"
    XDG_CONFIG_HOME="$WORK/xdg" vuln vuln-webhook 1 --notify
    php -r '$j = json_decode(file_get_contents($argv[1]), true); exit(($j["alert"] ?? false) === true && $j["items"] !== [] ? 0 : 1);' \
        "$WORK/hook/got-json.json" 2>/dev/null || fail "webhook: json payload missing or wrong" "$WORK/vuln-webhook.log"
    grep -q 'AdaptiveCard' "$WORK/hook/got-teams.json" 2>/dev/null || fail "webhook: teams payload missing" "$WORK/vuln-webhook.log"
    printf 'WEBHOOK_URL="http://127.0.0.1:%s/fail"\n' "$PORT" > "$WORK/xdg/composer-audit/mail.conf"
    code=0
    XDG_CONFIG_HOME="$WORK/xdg" "$BIN" --no-color test-webhook > "$WORK/webhook-fail.log" 2>&1 || code=$?
    [[ $code -eq 1 ]] && grep -q "HTTP 400" "$WORK/webhook-fail.log" || fail "test-webhook: HTTP 400 not reported (exit $code)" "$WORK/webhook-fail.log"
    kill "$HOOK_PID" 2>/dev/null
    echo "✓ webhooks: json, teams, error reporting"

    # fix: plan only (nothing may change), the pinned version needs a new constraint
    cp "$WORK/vuln/psr7/composer.json" "$WORK/psr7-before.json"
    code=0
    XDG_STATE_HOME="$WORK/state" "$BIN" --config "$WORK/vuln.ini" --no-color fix < /dev/null > "$WORK/fix-plan.log" 2>&1 || code=$?
    [[ $code -eq 1 ]] && grep -q "raise the constraint" "$WORK/fix-plan.log" \
        || fail "fix: expected a plan to raise the constraint (exit 1), got exit $code" "$WORK/fix-plan.log"
    cmp -s "$WORK/psr7-before.json" "$WORK/vuln/psr7/composer.json" \
        || fail "fix without --yes changed composer.json" "$WORK/fix-plan.log"
    echo "✓ fix: plan only, exit code $code"

    # Composer 2.9+: the update check of the pinned version is blocked, and
    # reported as such (not as an error)
    if composer --version 2>/dev/null | grep -Eq 'version 2\.(9|[1-9][0-9])\.|version [3-9]\.'; then
        code=0
        "$BIN" --config "$WORK/vuln.ini" --no-color update-check > "$WORK/blocked.log" 2>&1 || code=$?
        [[ $code -eq 1 ]] && grep -q "UPDATE BLOCKED BY SECURITY ADVISORIES" "$WORK/blocked.log" \
            || fail "update-check: blocked update not recognised (exit $code)" "$WORK/blocked.log"
        echo "✓ update-check: blocked by advisories"
    fi
else
    fail "composer update (vulnerable sample project)" "$WORK/setup-vuln.log"
fi

# Python and Go projects: fake pip-audit / govulncheck print saved output, so
# the parsing is tested without the real tools or network access
mkdir -p "$WORK/eco/py" "$WORK/eco/gomod" "$WORK/eco-bin" "$WORK/eco-home" "$WORK/eco-state"
echo 'requests==2.19.0' > "$WORK/eco/py/requirements.txt"
printf 'module example.com/gomod\n\ngo 1.21\n' > "$WORK/eco/gomod/go.mod"

cat > "$WORK/eco-pip.json" <<'JSON'
{"dependencies": [
  {"name": "requests", "version": "2.19.0", "vulns": [
    {"id": "PYSEC-2018-28", "fix_versions": ["2.20.0"], "aliases": ["CVE-2018-18074"],
     "description": "The Requests package before 2.20.0 for Python sends an HTTP Authorization header to an http URI upon receiving a same-hostname https-to-http redirect."},
    {"id": "PYSEC-2018-28", "fix_versions": ["2.20.0"], "aliases": ["CVE-2018-18074"], "description": ""}
  ]}
], "fixes": []}
JSON
cat > "$WORK/eco-go.json" <<'JSON'
{"config": {"protocol_version": "v1.0.0", "scanner_name": "govulncheck", "scan_level": "symbol"}}
{"osv": {"id": "GO-2021-0113", "aliases": ["CVE-2020-28851"], "summary": "Out-of-bounds read in golang.org/x/text/language"}}
{"finding": {"osv": "GO-2021-0113", "fixed_version": "v0.3.7",
  "trace": [{"module": "golang.org/x/text", "version": "v0.3.5", "package": "golang.org/x/text/language", "function": "Parse"}]}}
{"finding": {"osv": "GO-2022-1059", "fixed_version": "v0.3.8", "trace": [{"module": "golang.org/x/text", "version": "v0.3.5"}]}}
JSON

# pip-audit: a fully pinned requirements.txt must be checked with --no-deps
printf '#!/bin/sh\ncase " $* " in *" --no-deps "*) ;; *) echo "pinned file without --no-deps: $*" >&2; exit 2 ;; esac\ncat "%s/eco-pip.json"\nexit 1\n' \
    "$WORK" > "$WORK/eco-bin/pip-audit"
printf '#!/bin/sh\ncat "%s/eco-go.json"\n' "$WORK" > "$WORK/eco-bin/govulncheck"
chmod +x "$WORK/eco-bin/pip-audit" "$WORK/eco-bin/govulncheck"

# PATH without any real pip-audit / govulncheck (for the "not installed" case)
BARE_PATH=""
IFS=: read -ra DIRS <<< "$PATH"
for D in "${DIRS[@]}"; do
    [[ -x "$D/pip-audit" || -x "$D/govulncheck" ]] || BARE_PATH="${BARE_PATH:+$BARE_PATH:}$D"
done

eco() {
    local name="$1" want="$2" path="$3"; shift 3
    local code=0
    PATH="$path" HOME="$WORK/eco-home" GOPATH="$WORK/eco-home/go" XDG_STATE_HOME="$WORK/eco-state" \
        "$BIN" --config "$WORK/eco.ini" --no-color audit "$@" > "$WORK/$name.log" 2>&1 || code=$?
    [[ "$code" == "$want" ]] && echo "✓ $name: exit code $code" || fail "$name: exit code $code, expected $want" "$WORK/$name.log"
}

printf 'base_dir = %s/eco\n' "$WORK" > "$WORK/eco.ini"
eco eco-found 1 "$WORK/eco-bin:$BARE_PATH" --report "$WORK/eco.json"
grep -q "pip: vulnerable" "$WORK/eco-found.log" && grep -q "go: vulnerable" "$WORK/eco-found.log" \
    || fail "pip/go: no summary line" "$WORK/eco-found.log"
for ID in PYSEC-2018-28 GO-2021-0113 GO-2022-1059; do
    grep -q "$ID" "$WORK/eco.json" || fail "pip/go: $ID missing from the report" "$WORK/eco-found.log"
done
[[ "$(grep -c '"detail": "PYSEC-2018-28 ' "$WORK/eco.json")" == 1 ]] || fail "pip: duplicate advisory not merged" "$WORK/eco-found.log"

{ printf 'base_dir = %s/eco\n[ignore]\nPYSEC-2018-28 = 2099-12-31\nGO-2021-0113 = 2099-12-31\n' "$WORK"; } > "$WORK/eco.ini"
eco eco-ignored 0 "$WORK/eco-bin:$BARE_PATH"
grep -q "muted" "$WORK/eco-ignored.log" || fail "pip/go: ignored advisories not muted" "$WORK/eco-ignored.log"

eco eco-missing 0 "$BARE_PATH"
grep -q "no pip-audit" "$WORK/eco-missing.log" && grep -q "no govulncheck" "$WORK/eco-missing.log" \
    || fail "pip/go: missing tools not reported" "$WORK/eco-missing.log"

# --no-pip --no-go: Python and Go only directories are not projects any more
eco eco-skipped 2 "$WORK/eco-bin:$BARE_PATH" --no-pip --no-go
grep -q "No project with a composer.json found" "$WORK/eco-skipped.log" || fail "--no-pip --no-go: unexpected output" "$WORK/eco-skipped.log"
"$BIN" update-check --no-pip > "$WORK/nopip-usage.log" 2>&1
[[ $? -eq 2 ]] || fail "--no-pip outside audit did not return 2" "$WORK/nopip-usage.log"

# Run log, status and the shell hook (the audit runs above wrote the log)
"$BIN" --no-color status --brief > "$WORK/status.log" 2>&1
grep -q "╭─ composer-audit " "$WORK/status.log" || fail "status --brief: no summary of the last run" "$WORK/status.log"
check status         status

# --favorites with an empty favorites list: exit 2 and say how to fix it
printf 'base_dir = %s\nfavorites =\n' "$WORK" > "$WORK/nofav.ini"
"$BIN" --config "$WORK/nofav.ini" --no-color audit --favorites > "$WORK/nofav.log" 2>&1
[[ $? -eq 2 ]] && grep -q "no favorite projects are set" "$WORK/nofav.log" \
    || fail "--favorites with no favorites: unclear error" "$WORK/nofav.log"
check status-history status --history

# status --watch: needs a terminal; in one (script) it draws the box and quits on Ctrl+C
"$BIN" status --watch < /dev/null > "$WORK/watch-notty.log" 2>&1
[[ $? -eq 2 ]] && grep -q "needs a terminal" "$WORK/watch-notty.log" \
    || fail "status --watch without a terminal did not return 2" "$WORK/watch-notty.log"
"$BIN" status --watch --history > "$WORK/watch-usage.log" 2>&1
[[ $? -eq 2 ]] || fail "--watch with --history did not return 2" "$WORK/watch-usage.log"
if command -v script >/dev/null; then
    timeout -s INT 4 script -qec "$(printf '%q ' "$BIN" --no-color status --watch --brief)" /dev/null > "$WORK/watch.log" 2>&1
    grep -q "Watching · updated" "$WORK/watch.log" && grep -q "╭─ composer-audit " "$WORK/watch.log" \
        || fail "status --watch: no box or no watch line" "$WORK/watch.log"
fi

# Weekly digest from the same log, also as a self-contained page
check digest         digest --report "$WORK/digest.html"
grep -q "WEEKLY DIGEST" "$WORK/digest.log" || fail "digest: no summary" "$WORK/digest.log"
grep -q "Per day" "$WORK/digest.html" && ! grep -qiE '<script|src="http' "$WORK/digest.html" \
    || fail "digest.html is incomplete or loads external resources" "$WORK/digest.log"
"$BIN" audit --days 3 > "$WORK/days-usage.log" 2>&1
[[ $? -eq 2 ]] || fail "--days outside digest did not return 2" "$WORK/days-usage.log"
"$BIN" shell-hook > "$WORK/hook.sh" 2>&1 && bash -n "$WORK/hook.sh" \
    || fail "shell-hook: not valid bash" "$WORK/hook.sh"

# init asks questions: without a terminal it must refuse
"$BIN" init < /dev/null > "$WORK/init.log" 2>&1
[[ $? -eq 2 ]] || fail "init without a terminal did not return 2" "$WORK/init.log"

# Invalid usage must return 2
"$BIN" audit --only x --favorites > "$WORK/usage.log" 2>&1
[[ $? -eq 2 ]] || fail "--only + --favorites did not return 2" "$WORK/usage.log"

# A mistyped option: one line with a suggestion, not the whole usage text
"$BIN" run --favroites > "$WORK/typo.log" 2>&1
[[ $? -eq 2 ]] || fail "unknown option did not return 2" "$WORK/typo.log"
grep -q 'Did you mean --favorites?' "$WORK/typo.log" || fail "no suggestion for --favroites" "$WORK/typo.log"
(( $(wc -l < "$WORK/typo.log") <= 3 )) || fail "unknown option printed the whole usage text" "$WORK/typo.log"

echo
(( FAILED == 0 )) && echo "✓ smoke test passed" || echo "✗ smoke test failed" >&2
exit "$FAILED"
