<?php

declare(strict_types=1);

namespace ComposerAudit;

use ComposerAudit\Cli\Args;
use ComposerAudit\Cli\Output;
use ComposerAudit\Cli\UsageException;
use ComposerAudit\Command\AuditCommand;
use ComposerAudit\Command\Command;
use ComposerAudit\Command\DoctorCommand;
use ComposerAudit\Command\LaravelCommand;
use ComposerAudit\Command\InteractiveCommand;
use ComposerAudit\Command\OutdatedCommand;
use ComposerAudit\Command\PhpCommand;
use ComposerAudit\Command\ProjectsCommand;
use ComposerAudit\Command\TestEmailCommand;
use ComposerAudit\Command\UpdateCheckCommand;
use ComposerAudit\Config\Config;
use ComposerAudit\Config\ConfigException;
use ComposerAudit\Notify\MailConfig;
use ComposerAudit\Notify\Mailer;
use ComposerAudit\Report\Report;
use ComposerAudit\Report\ReportWriter;

final class Application
{
    public const NAME = 'composer-audit';

    /** Commands that support --square */
    private const SQUARE_COMMANDS = ['audit', 'update-check', 'outdated'];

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
            fwrite(STDERR, $e->getMessage() . "\n\n");
            fwrite(STDERR, $this->usage());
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

        $notify = $args->has('notify') || $args->value('notify-email') !== null || $args->has('notify-always');
        $mailer = null;

        if ($notify || $args->command === 'test-email') {
            $mailer = new Mailer(MailConfig::load($out), $out, (string) $args->value('notify-email'));

            if ($notify && $mailer->recipients() === '') {
                $out->error('No notification recipient: pass --notify-email ADDRESS or set NOTIFY_EMAIL in ' . MailConfig::path() . '.');
                return 2;
            }
        }

        $command = $this->commands($mailer)[$args->command] ?? null;

        if ($command === null) {
            $out->error("Unknown command: {$args->command}");
            fwrite(STDERR, "\n" . $this->usage());
            return 2;
        }

        $report = new Report();
        $code = $command->execute($args, $config, $out, $report);

        if ($args->command === 'test-email' || $args->command === 'projects' || $args->command === 'doctor') {
            return $code;
        }

        $writer = new ReportWriter($config->baseDir());

        if ($reportFile !== null) {
            $writer->write($report, $reportFile, $reportFormat)
                ? $out->colored('green', "✓ Report saved: {$reportFile}")
                : $out->error("Could not write report: {$reportFile}");
        }

        if ($notify && $mailer !== null) {
            $host = gethostname() ?: 'localhost';

            if ($report->alertCount > 0) {
                $mailer->send("[Composer Audit] {$report->alertText} – {$host}", $writer->markdown($report));
            } elseif ($args->has('notify-always')) {
                $mailer->send("[Composer Audit] {$report->mode}: no issues – {$host}", $writer->markdown($report));
            } else {
                $out->colored('gray', '- Notification: no issues found, no email sent.');
            }
        }

        return $code;
    }

    /** @return array<string, Command> */
    private function commands(?Mailer $mailer): array
    {
        $commands = [
            'audit'        => new AuditCommand(),
            'update-check' => new UpdateCheckCommand(),
            'outdated'     => new OutdatedCommand(),
            'laravel'      => new LaravelCommand(),
            'php'          => new PhpCommand(),
            'projects'     => new ProjectsCommand(),
            'run'          => new InteractiveCommand(),
            'doctor'       => new DoctorCommand($this->version()),
        ];

        if ($mailer !== null) {
            $commands['test-email'] = new TestEmailCommand($mailer);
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
          audit            composer audit + npm audit + update check
          update-check     Are updates available? (does not modify files)
          outdated         Outdated direct dependencies (major/minor/patch)
          laravel          Laravel versions and official support status
          php              PHP constraint, installed PHP and platform compatibility
          run              Interactive mode (audit, update, commit, push)
          test-email       Send a test email using the email settings
          projects         List discovered projects
          doctor           Check the installation and settings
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
          --report FILE        Save a report (.md / .csv / .json; {date} supported)
          --notify             Send an email if issues are found
          --notify-email ADDR  Send an email to these address(es) if issues are found
          --notify-always      Send an email even if there are no issues
          --no-npm             Skip npm audit
          --names              projects: print only the names, one per line
          -y, --yes            Answer "Y" in interactive mode (except commit/push)
          -q, --quiet          No output, no prompts (for cron)
          --config FILE        Use this config file
          --no-color           Disable colors (NO_COLOR=1 also works)
          -h, --help           Show this help
          -V, --version        Show the version

        Config files (read in order, later ones override earlier ones):
          /etc/composer-audit/config.ini
          ~/.config/composer-audit/config.ini

        Email settings (chmod 600):
          ~/.config/composer-audit/mail.conf
          NOTIFY_EMAIL, MAIL_FROM, SMTP_URL, SMTP_USER, SMTP_PASS, SMTP_STARTTLS
          (without SMTP_URL the system sendmail is used)

        Exit codes: 0 no issues, 1 issues found, 2 could not check / usage error

        TXT;
    }
}
