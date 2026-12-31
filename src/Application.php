<?php

declare(strict_types=1);

namespace ComposerAudit;

use ComposerAudit\Audit\AuditState;
use ComposerAudit\Cli\Args;
use ComposerAudit\Cli\Output;
use ComposerAudit\Cli\Suggest;
use ComposerAudit\Cli\UsageException;
use ComposerAudit\Command\AuditCommand;
use ComposerAudit\Command\Command;
use ComposerAudit\Command\DigestCommand;
use ComposerAudit\Command\DoctorCommand;
use ComposerAudit\Command\FixCommand;
use ComposerAudit\Command\InitCommand;
use ComposerAudit\Command\LaravelCommand;
use ComposerAudit\Command\InteractiveCommand;
use ComposerAudit\Command\OutdatedCommand;
use ComposerAudit\Command\PhpCommand;
use ComposerAudit\Command\ProjectsCommand;
use ComposerAudit\Command\ShellHookCommand;
use ComposerAudit\Command\StatusCommand;
use ComposerAudit\Command\TestEmailCommand;
use ComposerAudit\Command\TestWebhookCommand;
use ComposerAudit\Command\UpdateCheckCommand;
use ComposerAudit\Config\Config;
use ComposerAudit\Config\ConfigException;
use ComposerAudit\Notify\MailConfig;
use ComposerAudit\Notify\Mailer;
use ComposerAudit\Notify\Notifier;
use ComposerAudit\Notify\Webhook;
use ComposerAudit\Notify\WebhookMessage;
use ComposerAudit\Report\Report;
use ComposerAudit\Report\ReportWriter;
use ComposerAudit\Report\RunLog;

final class Application
{
    public const NAME = 'composer-audit';

    /** Commands that only read or print (or, like digest, write and send their own): no report file, no e-mail */
    private const QUIET_COMMANDS = ['test-email', 'test-webhook', 'projects', 'doctor', 'status', 'shell-hook', 'init', 'digest'];

    /** Commands that support --square */
    private const SQUARE_COMMANDS = ['audit', 'update-check', 'outdated'];

    private const HELP_HINT = 'Run "composer-audit --help" for usage.';

    public function __construct(private string $root)
    {
    }

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        try {
            $args = Args::parse($argv);
            $this->validate($args);
        } catch (UsageException $e) {
            // Only the error and a pointer to --help: the full usage text would
            // push the one line that matters off the screen.
            fwrite(STDERR, $e->getMessage() . "\n" . self::HELP_HINT . "\n");
            return 2;
        }

        $out = new Output($args->has('quiet'), $args->has('no-color') ? false : null);

        if ($args->has('version') || $args->command === 'version') {
            $out->line(self::NAME . ' ' . $this->version());
            return 0;
        }

        if ($args->has('help') || $args->command === null || $args->command === 'help') {
            $out->write($this->usage());
            return 0;
        }

        try {
            $config = Config::load($args->value('config'), $args->value('dir'));
        } catch (ConfigException $e) {
            $out->error($e->getMessage());
            return 2;
        }

        // --report: the file name is validated before scanning starts
        $reportFile = null;
        $reportFormat = null;

        if ($args->value('report') !== null) {
            try {
                [$reportFile, $reportFormat] = ReportWriter::resolve($args->value('report'));
            } catch (\InvalidArgumentException $e) {
                $out->error($e->getMessage());
                return 2;
            }
        }

        $notify = $args->has('notify') || $args->value('notify-email') !== null
            || $args->has('notify-always') || $args->has('notify-new');
        $notifier = null;
        $mailConfig = null;

        if ($notify || in_array($args->command, ['test-email', 'test-webhook'], true)) {
            $mailConfig = MailConfig::load($out);
        }

        if ($notify && $mailConfig !== null) {
            $notifier = Notifier::create($mailConfig, $out, (string) $args->value('notify-email'), $this->version());

            if (!$notifier->hasChannel()) {
                $out->error('No notification channel: set NOTIFY_EMAIL or WEBHOOK_URL in ' . MailConfig::path()
                    . ', or pass --notify-email ADDRESS.');
                return 2;
            }
        }

        $command = $this->commands($mailConfig, $out, (string) $args->value('notify-email'), $notifier, $reportFile)[$args->command] ?? null;

        if ($command === null) {
            $commands = array_keys($this->commands($mailConfig, $out, ''));
            $out->error("Unknown command: {$args->command}."
                . Suggest::text(Suggest::closest($args->command, $commands)));
            fwrite(STDERR, self::HELP_HINT . "\n");
            return 2;
        }

        $report = new Report();
        $code = $command->execute($args, $config, $out, $report);

        if (in_array($args->command, self::QUIET_COMMANDS, true)) {
            return $code;
        }

        $writer = new ReportWriter($config->baseDir(), RunLog::default(), $this->version());

        if ($reportFile !== null) {
            $writer->write($report, $reportFile, $reportFormat)
                ? $out->colored('green', "✓ Report saved: {$reportFile}")
                : $out->error("Could not write report: {$reportFile}");
        }

        if ($notifier !== null && $args->has('notify-new')) {
            $this->notifyNew($config, $report, $writer, $notifier, $out, $args->has('notify-always'));
        } elseif ($notifier !== null) {
            $host = gethostname() ?: 'localhost';

            if ($report->alertCount > 0) {
                $title = $report->alertText;
            } elseif ($args->has('notify-always')) {
                $title = "{$report->mode}: no issues";
            } else {
                $notifier->skipped('no issues found');
                return $code;
            }

            $notifier->send("[Composer Audit] {$title} – {$host}", $writer->markdown($report),
                WebhookMessage::fromReport($report, "Composer Audit: {$title}"));
        }

        return $code;
    }

    /**
     * --notify-new: notify only when a vulnerability appears that the previous
     * run did not have. The state is saved after every channel accepted the
     * notification (or when none was needed), so a failure is retried on the
     * next run.
     */
    private function notifyNew(Config $config, Report $report, ReportWriter $writer, Notifier $notifier, Output $out, bool $always): void
    {
        if (!$report->tracksVulnerabilities) {
            return;     // the scan did not run (e.g. no projects)
        }

        $host = gethostname() ?: 'localhost';
        $base = $config->baseDir();
        $state = AuditState::load();
        $diff = $state->diff($base, $report->vulnerabilities);
        $new = count($diff['new']);
        $sent = true;

        if ($new > 0 || $always) {
            $title = $new > 0
                ? "{$new} new " . ($new === 1 ? 'vulnerability' : 'vulnerabilities')
                : "{$report->mode}: no new vulnerabilities";
            $sent = $notifier->send("[Composer Audit] {$title} – {$host}",
                $writer->changes($diff) . "\n" . $writer->markdown($report),
                WebhookMessage::fromReport($report, "Composer Audit: {$title}", $diff));
        } else {
            $known = $diff['known'] > 0 ? " ({$diff['known']} known)" : '';
            $notifier->skipped("no new vulnerabilities{$known}");
        }

        if (!$sent) {
            $out->colored('yellow', '! State not saved: the new vulnerabilities will be reported again on the next run.');
            return;
        }

        $state->update($base, $report->vulnerabilities);

        if (!$state->save()) {
            $out->error('Could not save the state file: ' . AuditState::file());
        }
    }

    /**
     * @param Notifier|null $notifier and $reportFile: for digest, which sends and writes its own
     * @return array<string, Command>
     */
    private function commands(?MailConfig $mail, Output $out, string $recipients, ?Notifier $notifier = null,
                              ?string $reportFile = null): array
    {
        $commands = [
            'audit'        => new AuditCommand(),
            'update-check' => new UpdateCheckCommand(),
            'fix'          => new FixCommand(),
            'init'         => new InitCommand(),
            'outdated'     => new OutdatedCommand(),
            'laravel'      => new LaravelCommand(),
            'php'          => new PhpCommand(),
            'projects'     => new ProjectsCommand(),
            'run'          => new InteractiveCommand(),
            'doctor'       => new DoctorCommand($this->version()),
            'status'       => new StatusCommand(RunLog::default()),
            'shell-hook'   => new ShellHookCommand(RunLog::default()),
            'digest'       => new DigestCommand(RunLog::default(), $this->version(), $notifier, $reportFile),
        ];

        if ($mail !== null) {
            $commands['test-email'] = new TestEmailCommand(new Mailer($mail, $out, $recipients));
            $commands['test-webhook'] = new TestWebhookCommand(new Webhook($mail, $out, $this->version()));
        }

        return $commands;
    }

    private function validate(Args $args): void
    {
        $jobs = $args->value('jobs');

        if ($jobs !== null && !preg_match('/^[1-9][0-9]*$/', $jobs)) {
            throw new UsageException('--jobs must be a positive integer.');
        }

        if ($args->only() !== [] && $args->has('favorites')) {
            throw new UsageException('--only and --favorites cannot be used together.');
        }

        if ($args->has('square') && !in_array($args->command, self::SQUARE_COMMANDS, true)) {
            throw new UsageException('--square can only be used with ' . implode(', ', self::SQUARE_COMMANDS) . '.');
        }

        if ($args->has('notify-new') && $args->command !== 'audit') {
            throw new UsageException('--notify-new can only be used with audit.');
        }

        if ($args->has('min-severity') && !in_array($args->command, ['audit', 'fix'], true)) {
            throw new UsageException('--min-severity can only be used with audit and fix.');
        }

        $min = $args->value('min-severity');

        if ($min !== null && !in_array(strtolower($min), Config::SEVERITIES, true)) {
            throw new UsageException('--min-severity must be one of: ' . implode(', ', Config::SEVERITIES) . '.');
        }

        foreach (['brief', 'history', 'watch'] as $option) {
            if ($args->has($option) && $args->command !== 'status') {
                throw new UsageException("--{$option} can only be used with status.");
            }
        }

        if ($args->has('watch') && $args->has('history')) {
            throw new UsageException('--watch cannot be used with --history.');
        }

        $days = $args->value('days');

        if ($args->has('days') && $args->command !== 'digest') {
            throw new UsageException('--days can only be used with digest.');
        }

        if ($days !== null && (!preg_match('/^[1-9][0-9]*$/', $days) || (int) $days > 90)) {
            throw new UsageException('--days must be a whole number from 1 to 90.');
        }

        if ($args->command === 'digest' && $args->value('report') !== null
            && !preg_match('/\.html?$/i', $args->value('report'))) {
            throw new UsageException('digest --report writes an HTML page: the file name must end in .html.');
        }

        foreach (['no-pip', 'no-go'] as $option) {
            if ($args->has($option) && $args->command !== 'audit') {
                throw new UsageException("--{$option} can only be used with audit.");
            }
        }

        if ($args->has('names') && $args->command !== 'projects') {
            throw new UsageException('--names can only be used with projects.');
        }
    }

    public function version(): string
    {
        $file = $this->root . '/VERSION';

        return is_file($file) ? trim((string) file_get_contents($file)) : 'dev';
    }

    private function usage(): string
    {
        $n = self::NAME;

        return <<<TXT
        Usage: {$n} COMMAND [OPTIONS]

        Commands:
          audit            composer audit + npm audit + update check; pip-audit
                           (requirements.txt) and govulncheck (go.mod) if installed
          update-check     Are updates available? (patch/minor/major; does not
                           modify files)
          fix              How to fix the composer advisories of each project;
                           --yes applies updates within the same major version
          outdated         Outdated direct dependencies (major/minor/patch)
          laravel          Laravel versions and official support status
          php              PHP constraint, installed PHP and platform compatibility
          run              Interactive mode (audit, update, commit, push)
          test-email       Send a test email using the email settings
          test-webhook     Send a test message to WEBHOOK_URL (Slack, Teams, ...)
          projects         List discovered projects
          doctor           Check the installation and settings
          init             First-time setup: folder, favorites, e-mail, timer,
                           shell hook (asks step by step)
          status           Result of the last audit run (--brief, --history);
                           --watch keeps it open and redraws after each run
          digest           Summary of the audit runs of the last 7 days (--days N);
                           --notify sends it (e-mail with the HTML page, webhook)
          shell-hook       Bash code that shows it in the terminal:
                           eval "\$(composer-audit shell-hook)" in ~/.bashrc
          version          Show the version

          (Legacy flags also work: --fast-audit, --fast-update, --outdated,
           --laravel-version, --php-version, --test-email)

        Options:
          -d, --dir DIR        Directory containing the projects (default: the
                               base_dir setting, or the current directory)
          --only NAME[,NAME]   Only these project(s)
          --favorites          Only favorite projects
          -j, --jobs N         Number of parallel scans
          --square             Show results as side-by-side tiles
          --report FILE        Save a report (.md / .csv / .json / .html; {date} supported)
          --notify             Notify (e-mail and/or webhook) if issues are found
          --notify-email ADDR  Send an email to these address(es) if issues are found
          --notify-always      Notify even if there are no issues
          --notify-new         audit: notify only for vulnerabilities that are new
                               since the previous run
          --min-severity LVL   audit, fix: count only advisories of this severity
                               or higher (low, moderate, high, critical)
          --no-npm             Skip npm audit
          --no-pip             audit: skip pip-audit (Python, requirements.txt)
          --no-go              audit: skip govulncheck (Go, go.mod)
          --names              projects: print only the names, one per line
          --days N             digest: length of the period in days (default 7)
          -y, --yes            Answer "Y" in interactive mode (except commit/push);
                               fix: apply the changes
          -q, --quiet          No output, no prompts (for cron)
          --config FILE        Use this config file
          --no-color           Disable colors (NO_COLOR=1 also works)
          -h, --help           Show this help
          -V, --version        Show the version

        Config files (read in order, later ones override earlier ones):
          /etc/composer-audit/config.ini
          ~/.config/composer-audit/config.ini

        Notification settings (chmod 600):
          ~/.config/composer-audit/mail.conf
          NOTIFY_EMAIL, MAIL_FROM, SMTP_URL, SMTP_USER, SMTP_PASS, SMTP_STARTTLS
          (without SMTP_URL the system sendmail is used)
          WEBHOOK_URL: Slack, Teams, Discord or any JSON endpoint; several URLs
          separated by spaces; force a format with slack:, teams:, discord:, json:

        Exit codes: 0 no issues, 1 issues found, 2 could not check / usage error

        TXT;
    }
}
