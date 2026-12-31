# composer-audit

A command-line tool that runs `composer audit`, `npm audit`, update checks,
outdated-package checks, Laravel support status and PHP compatibility checks
across every PHP project in a directory; `audit` also checks Python
(`pip-audit`) and Go (`govulncheck`) projects. Written in plain PHP (only `php-cli`
is required) and installed with apt as a `.deb` package.

## Installation

Pick **one** of the two package sources. Both install the same tool and both
deliver updates through `sudo apt upgrade`.

### Option 1: Ubuntu PPA (Launchpad)

For Ubuntu 22.04 (jammy) and 24.04 (noble). Packages are built and signed by
Launchpad.

```bash
sudo apt install software-properties-common   # provides add-apt-repository (minimal servers)
sudo add-apt-repository ppa:mertaydin/composer-audit
sudo apt update
sudo apt install composer-audit
composer-audit doctor
```

PPA page and build status:
[launchpad.net/~mertaydin/+archive/ubuntu/composer-audit](https://launchpad.net/~mertaydin/+archive/ubuntu/composer-audit)

### Option 2: apt repository on GitHub Pages

Works on any Ubuntu 22.04+ or Debian release with PHP 8.1+. New versions
appear here first, as soon as they are released on GitHub.

```bash
sudo install -d -m 0755 /etc/apt/keyrings
curl -fsSL https://mertaydin.github.io/composer-audit/composer-audit.gpg \
  | sudo tee /etc/apt/keyrings/composer-audit.gpg > /dev/null
echo "deb [signed-by=/etc/apt/keyrings/composer-audit.gpg] https://mertaydin.github.io/composer-audit stable main" \
  | sudo tee /etc/apt/sources.list.d/composer-audit.list
sudo apt update
sudo apt install composer-audit
composer-audit doctor
```

Updates arrive with `sudo apt upgrade`. To try it without adding a repository,
download the `.deb` from the [Releases](https://github.com/mertaydin/composer-audit/releases)
page and install it with `sudo apt install ./FILE.deb`.

## Requirements

- Ubuntu 22.04 / 24.04 or later
- PHP 8.1+ (`php-cli`; no extra extensions needed)
- composer 2.4+ on PATH (the composer in the Ubuntu 22.04 archive is 2.2 and
  lacks `composer audit`, so it is not a package dependency)
- Optional: `npm` (npm audit), `pip-audit` (Python projects), `govulncheck`
  and Go (Go projects), `git` (commit/push), `curl` (e-mail via SMTP) or
  `sendmail`, passwordless `sudo` (per-project PHP switching)

## Usage

```bash
cd ~/Code && composer-audit audit       # projects in the current directory
composer-audit audit --dir ~/Code      # or pass the directory
composer-audit init                    # first-time setup: folder, favorites, e-mail, timer, hook
composer-audit doctor                  # check installation and configuration
composer-audit projects --favorites    # list discovered projects
composer-audit audit --square          # composer + npm audit + updates, tile view
composer-audit --fast-update --only api,web   # short flags work too
composer-audit laravel                 # Laravel version and support status
composer-audit php                     # PHP constraint and platform compatibility
composer-audit update-check            # updates as patch / minor / major
composer-audit fix --favorites         # how to fix each advisory (plan only)
composer-audit fix --only api --yes    # apply updates within the same major version
composer-audit run                     # interactive: audit → update → commit → push
composer-audit digest                  # summary of the last 7 days of audit runs (no scan)
composer-audit --yes --only api        # no command + options = run
composer-audit help
```

Reports and notifications (all scan commands and `run`):

```bash
composer-audit audit --report ~/reports/audit-{date}.md      # .md / .csv / .json
composer-audit audit --report ~/composer-audit.html          # HTML page with history
composer-audit audit --quiet --notify                        # e-mail / webhook if issues are found
composer-audit audit --quiet --notify-new                    # only for new vulnerabilities
composer-audit audit --min-severity high                     # count only high and critical
composer-audit outdated --notify-email a@x.com,b@x.com --notify-always
composer-audit test-email                                    # test the e-mail setup
composer-audit test-webhook                                  # test WEBHOOK_URL
```

### Python and Go projects (audit)

`audit` also finds directories with a `requirements.txt` (Python) or a
`go.mod` (Go), with or without a `composer.json`, and checks them with
[pip-audit](https://github.com/pypa/pip-audit) and
[govulncheck](https://go.dev/doc/security/vuln/). The other commands
(`update-check`, `fix`, `laravel`, ...) stay composer-only.

```bash
pipx install pip-audit              # or: pip install --user pip-audit
go install golang.org/x/vuln/cmd/govulncheck@latest   # needs Go
composer-audit doctor               # shows whether both were found
composer-audit audit --no-pip --no-go   # skip them (PHP projects only)
```

- The tools are looked up on PATH and also in `~/.local/bin` (pip-audit) and
  `$GOPATH/bin` / `~/go/bin` (govulncheck), so a systemd timer finds them too.
  A missing tool shows as "no pip-audit" / "no govulncheck"; it does not
  fail the run.
- pip-audit: when every line of `requirements.txt` pins an exact version
  (`name==1.2.3`), it is checked as is (`--no-deps --disable-pip`, fast, no
  install). Otherwise pip-audit resolves the dependencies in a temporary
  environment, which takes longer and needs network access.
- govulncheck: only vulnerabilities in code the project actually calls count.
  Those in imported code that is not called are listed in the detail line only.
- These advisories have no severity, so `min_severity` does not hide them
  (they always count). `[ignore]` works with their IDs (`PYSEC-...`,
  `GHSA-...`, `GO-...`).
- In the table, the npm column shows npm, pip and go together
  (`✗ 3 pkg (pip+go)`); the summary has a line for each.

### End of support (Laravel and PHP)

`audit` also checks each project's Laravel version (from `composer.lock`) and
the PHP that runs composer for it (`[project_php]`, or `php`). Versions whose
security fixes have ended, or end within 90 days, are listed after the
summary:

```
╔══════════════════════════════════════════════════════════════════════════╗
║                              END OF SUPPORT                              ║
║                no more security fixes for these versions                 ║
╠══════════════════════════════════════════════════════════════════════════╣
║ ✗ Laravel 10: security fixes ended 04.02.2025                            ║
║    shop, panel                                                           ║
║ ! PHP 8.2: security fixes end 31.12.2026 (in 3 days)                     ║
║    all 6 projects                                                        ║
╚══════════════════════════════════════════════════════════════════════════╝
```

They go into the run log too, so `status`, the shell hook and `digest` show
them, and every project's support state is in the `--report` file. The exit
code does not change, and `--notify-new` does not send an e-mail for them.
The dates come from the Laravel and PHP calendars (see
[Laravel and PHP support calendars](#laravel-and-php-support-calendars)).

### HTML report

`--report FILE.html` writes one self-contained page: no JavaScript and nothing
loaded from the network, so it can be opened offline, attached to an e-mail or
served as a static file. It follows the light/dark setting of the browser and
prints cleanly. It shows:

- the alert (red) or "no issues" (green), and the summary as figures;
- one row per project with a badge per check (vulnerable, blocked, updates…);
- every result per project, with links to the advisories;
- the history: the last 30 `audit` runs of this user from `audit.log`, as two
  small bar charts (projects with vulnerabilities, projects with updates) and
  as a table.

To refresh it on every scheduled run, add `--report` to the timer command
(`~/` is expanded, `{date}` keeps one file per day):

```ini
[Service]
Environment="COMPOSER_AUDIT_ARGS=audit --favorites --notify-new --report ~/composer-audit.html"
```

Notification settings live in `~/.config/composer-audit/mail.conf` (permissions must be `600`):

```bash
NOTIFY_EMAIL="team@example.com"
MAIL_FROM="Composer Audit <audit@example.com>"
SMTP_URL="smtps://smtp.example.com:465"   # if unset, the system sendmail is used
SMTP_USER="audit@example.com"
SMTP_PASS="..."
# SMTP_STARTTLS=0                         # with smtp://, do not require TLS
WEBHOOK_URL="https://hooks.slack.com/services/T000/B000/XXXX"
```

`--notify`, `--notify-always` and `--notify-new` use every channel that is set:
e-mail when there is a recipient (`NOTIFY_EMAIL` or `--notify-email`), and each
URL in `WEBHOOK_URL`. Either one alone is enough.

### Slack, Teams and other webhooks

`WEBHOOK_URL` takes one or more URLs, separated by spaces. The message is a short
summary: the counts, the projects that need attention, blocked updates, and with
`--notify-new` the new and resolved advisories; the full table stays in the
e-mail. The format follows the host name:

| Host | Format |
|---|---|
| `hooks.slack.com`, `chat.googleapis.com` | `slack`: `{"text": ...}` |
| `*.webhook.office.com`, `*.logic.azure.com`, `*.powerplatform.com` | `teams`: Adaptive Card (Teams "Workflows") |
| `discord.com/api/webhooks/...` | `discord`: `{"content": ...}` |
| anything else | `json`: `source`, `host`, `event`, `alert`, `title`, `facts`, `items`, `text` |

Put the format before the URL to choose it yourself, e.g. for Mattermost or
Rocket.Chat (which accept the Slack format):

```bash
WEBHOOK_URL="slack:https://chat.example.com/hooks/abc json:https://ci.example.com/audit"
```

The URL is a secret: it is passed to curl on stdin (never on the command line),
and messages and `doctor` show only its host. With `--notify-new`, the state is
saved only when every channel accepted the message, so a failed webhook is
retried on the next run.

Prompts in interactive mode: `--yes` answers "Y" to audit and update;
with `--quiet` or without a terminal, no update is performed. Commit and push
always require manual confirmation.

Exit codes: `0` no issues, `1` issues found, `2` some projects could not be
checked, or a usage error.

### Muting advisories and new-only notifications (audit)

- **Ignore list:** known advisories go into an `[ignore]` section, each until a
  date. They are shown as "muted" and do not count; after the date they count
  again and `audit` says so (`doctor` lists expired entries too).
- **Severity threshold:** `--min-severity high` (or `min_severity = high` in the
  config) mutes low and moderate advisories. Advisories without a severity
  always count.
- **New vulnerabilities only:** with `--notify-new` a notification is sent only when
  a vulnerability appears that the previous run did not have; it lists the new
  and the resolved ones. The previous run is remembered in
  `~/.local/state/composer-audit/audit-state.json`, per project: `--only` runs
  do not reset the others, and a failed notification is retried on the next run.

Muted advisories are listed in the `--report` file as `IGNORED` or
`BELOW MIN SEVERITY`. The screen output and the exit code are never affected
by `--notify-new`.

Full reference: `man composer-audit`.

### Fixing advisories (fix)

`composer-audit fix` looks at every composer advisory (after `[ignore]` and
`min_severity`) and says how to get rid of it:

```
guzzlehttp/psr7 2.4.0  (6 advisories, moderate)
   ✓ fixed by update → 2.13.9
guzzlehttp/psr7 1.8.2  (7 advisories, moderate)
   ↑ raise the constraint → ^2.13.4
     (composer.json allows ^1.8; every allowed version is affected)
     ⚠ new major version: read the upgrade notes; not applied by --yes
```

- **update:** `composer update PKG --with-all-dependencies` reaches a version
  outside every affected range (checked with a dry run).
- **raise the constraint:** no fixed version fits `composer.json`; the first
  fixed release is suggested as `composer require PKG:^X.Y.Z`.
- **held back:** an indirect dependency that another package keeps on an
  affected version (named from `composer depends`).
- **no fixed release yet:** consider an `[ignore]` entry with a date.

Without `--yes` nothing is changed (in a terminal it asks per project).
`--yes` applies updates and constraint changes **within the same major
version**, runs `composer audit` again and the project's `test` script if
`composer.json` has one. Major version changes are always left to you.
npm advisories are not handled; use `npm audit fix`.

### Updates: patch, minor, major and "blocked"

`update-check` and `audit` split updates into patch, minor and major (below
1.0 a change of the second number counts as major). Major updates are listed
in a separate box: they may contain breaking changes.

Composer 2.9+ refuses to install versions with security advisories. When
every version a constraint allows is affected, `composer update` cannot
resolve at all; such projects are shown as **blocked** with the package and
its constraint, instead of a generic error, and `fix` shows the way out.

### Tab completion

The package ships completion for bash, zsh and fish: commands, options,
directories for `--dir`, files for `--config` / `--report`, and project names
for `--only` (also after a comma: `--only shop,ap<Tab>`). Open a new shell
after installing. `composer-audit projects --names` prints the plain project
list it uses.

- **bash**: loaded by the `bash-completion` package (installed on Ubuntu by
  default).
- **zsh**: `/usr/share/zsh/vendor-completions` is in zsh's `fpath` on
  Debian and Ubuntu; `~/.zshrc` needs `autoload -Uz compinit && compinit`
  (most setups, including Oh My Zsh, already have it). If Tab still shows
  nothing, run `rm -f ~/.zcompdump*` and open a new shell.
- **fish**: loaded on demand, nothing to set up.

On Ubuntu, root's `~/.bashrc` does not load `bash-completion`, so Tab does
nothing in a root shell (`sudo -i`) for any command. Load it for the current
shell, or uncomment the "programmable completion" lines in `/root/.bashrc` to
keep it:

```bash
source /usr/share/bash-completion/bash_completion
```

composer-audit does not need root; running it as your own user is preferred.

## First-time setup

```bash
composer-audit init
```

asks step by step and shows each change before making it: the projects folder
and favorites (`~/.config/composer-audit/config.ini`), the e-mail address and
webhook URL for new advisories (`mail.conf`, permissions 600), the systemd timer for the
current user (with `sudo` when not root) and the shell hook in `~/.bashrc`.
The sections below describe the same steps done by hand.

## Scheduled runs

The package ships a systemd timer template; it is not enabled by default.
To scan every 3 hours as user `deploy` and send an e-mail when
a new vulnerability appears (using that user's `config.ini` and `mail.conf`):

```bash
sudo systemctl enable --now composer-audit@deploy.timer
systemctl list-timers 'composer-audit@*'
journalctl -u composer-audit@deploy.service        # output of the runs
```

The default run is `composer-audit audit --notify-new`. To change it, e.g.
for an e-mail on every run that finds something (`--notify`) or only for high
and critical advisories:

```bash
sudo systemctl edit composer-audit@deploy.service
# [Service]
# Environment="COMPOSER_AUDIT_ARGS=audit --favorites --notify-new --min-severity high"
```

To change the time, `sudo systemctl edit composer-audit@deploy.timer` and set
`OnCalendar=` (an empty line first, then the new value). Exit code `1`
(issues found) counts as success for the unit; `2` marks it as failed.

### In the terminal

Every `audit` run adds a line to `~/.local/state/composer-audit/audit.log`.
`composer-audit status` shows the last result without scanning
(`--history`: the last 20 runs). To see it in the terminal, add the shell
hook to `~/.bashrc`:

```bash
echo 'eval "$(composer-audit shell-hook)"' >> ~/.bashrc
```

It prints a short summary when a terminal opens, and again after a new run
has finished, at the next prompt (any command, `cd` or an empty Enter):

```
╭─ composer-audit ─────────────────── 27.12 09:00 (2 h ago) · favorites ─╮
│ ✗ Vulnerable   shop (3), api (1)                                       │
│ ↑ Updates      panel (2), web (5), blog (1)                            │
│ ✗ Unsupported  Laravel 10: shop, panel                                 │
│ ! Ending soon  PHP 8.2 on 31.12: all 6 projects                        │
├────────────────────────────────────────────────────────────────────────┤
│ Details: composer-audit status                                         │
╰────────────────────────────────────────────────────────────────────────╯
```

The border is red when the last run found vulnerabilities, yellow for updates
or projects that could not be checked, green when everything is clean.

To keep it on screen, for example in a spare terminal tab or a tmux pane:

```bash
composer-audit status --watch            # the full status
composer-audit status --watch --brief    # the small box
```

It redraws when a run finishes, shows `● Scan running` while the scheduled
scan is running, and keeps the "x minutes ago" up to date. Ctrl+C quits and
gives the terminal back as it was.

For example, favorites every 3 hours, shown in the terminal, with an e-mail
for new vulnerabilities:

```bash
sudo systemctl enable --now composer-audit@$USER.timer
sudo systemctl edit composer-audit@$USER.service
# [Service]
# Environment="COMPOSER_AUDIT_ARGS=audit --favorites --notify-new"
```

The log is per user, so enable the timer for the user you log in as.

### Weekly digest

`composer-audit digest` sums up the audit runs of the last 7 days from the
run log (`--days N` for another period; nothing is scanned): the latest
state, projects that became vulnerable or were resolved, projects vulnerable
in some runs only, checks that failed, days without a run, and the numbers
per day.

```bash
composer-audit digest                          # in the terminal
composer-audit digest --report ~/digest.html   # also as a page with charts
composer-audit digest --notify                 # e-mail (page attached) and/or webhook
```

A second timer sends it every Monday at 08:00, also when everything is clean,
so the e-mail doubles as a sign that the scans still run (a digest that says
"no audit run" means the scan timer stopped). Enable it for the same user as
the scan timer:

```bash
sudo systemctl enable --now composer-audit-digest@deploy.timer
sudo systemctl start composer-audit-digest@deploy.service    # send one now
```

To change the day, `sudo systemctl edit composer-audit-digest@deploy.timer`
(`OnCalendar=`, then e.g. `OnCalendar=Fri *-*-* 17:00:00`); to change the
command, set `COMPOSER_AUDIT_DIGEST_ARGS` in
`sudo systemctl edit composer-audit-digest@deploy.service`.

## Configuration

No configuration file is required: by default, projects are discovered in the
subdirectories of the current directory. For persistent settings, INI files
are read in order, each overriding the previous one:

1. `/etc/composer-audit/config.ini` (ships with the package; preserved on upgrade)
2. `~/.config/composer-audit/config.ini` (per user)

With `--config FILE` only that file is read; `--dir` always overrides
`base_dir`. All keys with descriptions: [`packaging/config.ini`](packaging/config.ini).

```ini
; ~/.config/composer-audit/config.ini
base_dir  = ~/Code
favorites = api, panel, web
jobs      = 8

; audit: low and moderate advisories do not count
min_severity = high

; composer runs with this PHP for these projects
[project_php]
legacy-project = 8.1
new-project    = 8.4

; audit: known advisories, ignored until the given day
[ignore]
CVE-2024-12345 = 2027-03-31
```

With `php_switch = true`, the system PHP is also switched temporarily
(`sudo -n update-alternatives`) while `[project_php]` projects are processed;
off by default.

### Laravel and PHP support calendars

`laravel`, `php` and the end-of-support check of `audit` need the support
dates of each Laravel and PHP version. They are downloaded from the
[endoflife.date](https://endoflife.date/laravel) API and cached for 7 days in
`~/.cache/composer-audit/laravel-calendar.json` and `php-calendar.json`.
If the download fails, the cache or a list built into the package is used, and
the screen says so. `laravel_calendar_url` and `php_calendar_url` change the
source (a `file://` URL works for offline machines); an empty value disables
downloads.

## Short flags

| Command | Short flag |
|---|---|
| `audit` | `--fast-audit` |
| `update-check` | `--fast-update` |
| `outdated` | `--outdated` |
| `laravel` | `--laravel-version` |
| `php` | `--php-version` |
| `test-email` | `--test-email` |
| `run` | (no flag) |

## Code layout

```
bin/composer-audit          entry point, PHP version check, autoloader
src/Application.php         command dispatch, option validation, help
src/Cli/                    Args (options), Output (colors), Frame (boxes), Text (widths),
                            Tiles (--square), Prompt (questions), LiveOutput (live command output)
src/Config/                 reading and validating INI configuration files
src/Project/                project discovery (--only, --favorites, favorites first)
src/Process/                external command execution (timeout, SIGTERM → SIGKILL)
src/Command/                commands; ScanCommand is the shared flow of scan commands,
                            InteractiveCommand is the interactive mode (run)
src/Audit/                  composer / npm / pip-audit / govulncheck / dry-run / outdated output parsers,
                            AdvisoryFilter ([ignore], min_severity), AuditState (--notify-new),
                            Version (semver kinds, affected ranges), BlockedUpdate (composer 2.9+)
src/Runner/                 parallel runner (spinner, Ctrl+C, PHP switch ordering)
src/Tools/                  composer and scanner lookup (pip-audit, govulncheck, go), error summaries
src/Php/                    system PHP switching via update-alternatives, PHP version of a binary
src/Laravel/                Laravel and PHP support calendars (endoflife.date) and support status
src/Support/                EndOfSupport (audit's end-of-support check, also read by status / digest)
src/Report/                 --report (md / csv / json / html), RunLog (audit.log for status),
                            Digest + DigestHtml (digest)
src/Notify/                 mail.conf, e-mail (curl SMTP or sendmail), webhooks (Slack, Teams, ...)
packaging/                  .deb definition, /etc config file, build, apt repository, smoke test
debian/                     source package for the Launchpad PPA
.github/workflows/          CI and release publishing
```

Conventions: PHP 8.1 compatible (no readonly classes, typed constants or
`json_validate`), no external libraries, `mbstring` not required (PCRE `\X`
is used for widths).

## Development

```bash
make lint
make run ARGS="doctor"
make run ARGS="projects --favorites"
```

## Packaging

```bash
MAINTAINER="Full Name <you@example.com>" make deb   # dist/composer-audit_0.12.0_all.deb
sudo apt install ./dist/composer-audit_0.12.0_all.deb
composer-audit doctor
sudo apt remove composer-audit                       # /etc config is kept (purge removes it)
```

Installed files:

```
/usr/bin/composer-audit -> /usr/share/composer-audit/bin/composer-audit
/usr/share/composer-audit/{bin,src,VERSION}
/etc/composer-audit/config.ini           (conffile)
/usr/share/doc/composer-audit/README.md
/usr/share/doc/composer-audit/copyright
/usr/share/man/man1/composer-audit.1.gz
/usr/lib/systemd/system/composer-audit@.{service,timer}          (not enabled)
/usr/lib/systemd/system/composer-audit-digest@.{service,timer}   (not enabled)
/usr/share/bash-completion/completions/composer-audit
/usr/share/zsh/vendor-completions/_composer-audit
/usr/share/fish/vendor_completions.d/composer-audit.fish
```

The manual page is [`packaging/composer-audit.1`](packaging/composer-audit.1);
its `.TH` line carries the version, and `make lint` checks that it matches
`VERSION`.

## Publishing (GitHub)

There are two workflows:

- **CI** (`.github/workflows/ci.yml`): on every push, on Ubuntu 22.04 (PHP 8.1)
  and 24.04 (PHP 8.3): syntax check, `.deb` build, install, and running every
  command against sample projects with
  [`packaging/smoke-test.sh`](packaging/smoke-test.sh). It also builds the
  source package from `debian/` and a `.deb` from it.
- **Release** (`.github/workflows/release.yml`): on a `vX.Y.Z` tag, builds and
  tests the `.deb`, attaches it to a GitHub Release, and updates the signed apt
  repository on the `gh-pages` branch ([`packaging/apt-repo.sh`](packaging/apt-repo.sh)).

### One-time setup

1. Signing key (no passphrase; the secret part lives only in the GitHub secret
   and in an offline backup):

   ```bash
   export GNUPGHOME="$(mktemp -d)"
   gpg --batch --passphrase '' --quick-gen-key \
       "composer-audit apt <EMAIL>" rsa4096 sign 5y
   gpg --armor --export-secret-keys > composer-audit-apt-private.asc   # back this up
   gpg --fingerprint
   ```

2. In the GitHub repository:
   - *Settings → Secrets and variables → Actions → Secrets*:
     `APT_GPG_PRIVATE_KEY` = contents of `composer-audit-apt-private.asc`
     (plus `APT_GPG_PASSPHRASE` if you set a passphrase)
   - *Variables* on the same page: `DEB_MAINTAINER` = `Full Name <email>`
   - *Settings → Actions → General → Workflow permissions*: Read and write
   - After the first release, *Settings → Pages*: Deploy from a branch →
     `gh-pages` / `(root)`

3. Delete the `.asc` file from your computer (keep the backup somewhere safe).

### Every release

```bash
echo 0.12.0 > VERSION      # also the .TH line of packaging/composer-audit.1 (make lint checks it)
git commit -am "Release 0.12.0"
git tag v0.12.0
git push && git push --tags
```

Before the key expires, extend it with `gpg --quick-set-expire`, then update
the secret and the published public key; users re-download `composer-audit.gpg`.

## Publishing (Launchpad PPA)

The source package definition is in [`debian/`](debian/) (native format,
debhelper 13). CI builds the source package on every push, builds a `.deb`
from it and tests it.

One-time setup:

1. Create a launchpad.net account; upload your personal GPG key to
   `keyserver.ubuntu.com` and add it to your Launchpad profile (decrypt the
   encrypted confirmation e-mail and confirm).
2. On Launchpad, *Create a new PPA* named `composer-audit`.
3. Install the tools: `sudo apt install devscripts debhelper dput`

Every release (update `VERSION` and `debian/changelog` first):

```bash
dch -v 0.12.0 "Description of changes"      # new changelog entry
dch -r ''                                   # mark the entry as released
DEBFULLNAME="Full Name" DEBEMAIL="you@example.com" make source
dput ppa:mertaydin/composer-audit dist/source/*_source.changes
```

`make source` builds a separate package for each Ubuntu series (`SERIES`,
default `jammy noble`; e.g. `0.12.0~jammy1`). `DEBFULLNAME`/`DEBEMAIL` must
match the identity of the GPG key registered on Launchpad. When a new Ubuntu
release comes out, add it, e.g. `SERIES="jammy noble questing"`.

## Roadmap

- container images (e.g. trivy)

## License

MIT, see [`LICENSE`](LICENSE).
