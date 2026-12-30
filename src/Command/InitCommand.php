<?php

declare(strict_types=1);

namespace ComposerAudit\Command;

use ComposerAudit\Cli\Args;
use ComposerAudit\Cli\Frame;
use ComposerAudit\Cli\Output;
use ComposerAudit\Cli\Prompt;
use ComposerAudit\Config\Config;
use ComposerAudit\Config\ConfigException;
use ComposerAudit\Notify\MailConfig;
use ComposerAudit\Notify\Webhook;
use ComposerAudit\Process\Process;
use ComposerAudit\Project\ProjectFinder;
use ComposerAudit\Report\Report;

/**
 * init: first-time setup, asked step by step in the terminal.
 *
 *   1. projects folder (base_dir)        → ~/.config/composer-audit/config.ini
 *   2. favorites                         → same file
 *   3. e-mail address and webhook (Slack, Teams, ...) for new advisories
 *                                        → ~/.config/composer-audit/mail.conf (600)
 *   4. systemd timer for this user (every 3 hours), with a drop-in that sets
 *      "audit --favorites [--notify-new]"; uses sudo when not root
 *   5. shell hook in ~/.bashrc
 *
 * Every step shows what it will change and asks first; existing settings are
 * offered as the default answers, other lines of the files are kept.
 */
final class InitCommand implements Command
{
    private const UNIT = '/lib/systemd/system/composer-audit@.service';
    private const HOOK_LINE = 'eval "$(composer-audit shell-hook)"';

    private Output $out;
    private Prompt $prompt;
    private Frame $f;

    /** @var list<string> what was done, for the closing summary */
    private array $done = [];

    public function execute(Args $args, Config $config, Output $out, Report $report): int
    {
        if (!stream_isatty(STDIN) || !$out->isTty()) {
            $out->error('init asks questions: run it in a terminal.');
            return 2;
        }

        $this->out = $out;
        $this->prompt = new Prompt($out, false);
        $this->f = new Frame($out);

        $this->f->header('COMPOSER-AUDIT SETUP', 'Enter keeps the suggested answer; nothing changes without a yes');

        [$base, $names] = $this->stepBaseDir($args, $config);
        $favorites = $this->stepFavorites($config, $names);
        $this->writeConfig($base, $favorites);

        $notify = $this->stepNotify();
        $user = self::user();
        $this->stepTimer($user, $favorites !== [], $notify);
        $this->stepHook();

        $f = $this->f;
        $f->middle();
        $f->line('Done', 'white');
        foreach ($this->done === [] ? ['nothing was changed'] : $this->done as $line) {
            $f->wrap("• {$line}", 'light', 2);
        }
        $f->thin();
        $f->line('First scan now:  sudo systemctl start composer-audit@' . $user . '.service', 'gray');
        $f->line('                 (or: composer-audit audit' . ($favorites !== [] ? ' --favorites' : '') . ')', 'gray');
        $f->line('Check the setup: composer-audit doctor', 'gray');
        $f->bottom();

        return 0;
    }

    // ============================================================
    // STEPS
    // ============================================================

    /** @return array{0: string, 1: list<string>} [base dir, project names in it] */
    private function stepBaseDir(Args $args, Config $config): array
    {
        $f = $this->f;
        $f->section('1/5  Projects folder');
        $f->wrap('The folder that holds your projects (one composer.json per subfolder).', 'gray');

        while (true) {
            $answer = $this->prompt->line($f, 'Folder: ', $config->baseDir(), 'cyan');
            $dir = $answer === '~' || str_starts_with($answer, '~/') ? (getenv('HOME') ?: '/root') . substr($answer, 1) : $answer;

            try {
                $c = Config::load($args->value('config'), $dir);
            } catch (ConfigException $e) {
                $f->line('! ' . $e->getMessage(), 'red');
                continue;
            }

            $names = array_map(static fn ($p) => basename($p->dir), (new ProjectFinder($c))->find()->projects);

            if ($names === []) {
                $f->line("! No project with a composer.json in {$c->baseDir()}", 'yellow');
                if ($this->ask('Use it anyway? [y/N] ', false)) {
                    return [$c->baseDir(), []];
                }
                continue;
            }

            $f->line('✓ ' . count($names) . " projects in {$c->baseDir()}", 'green');

            return [$c->baseDir(), $names];
        }
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private function stepFavorites(Config $config, array $names): array
    {
        $f = $this->f;
        $f->section('2/5  Favorites');
        $f->wrap('The scheduled scan checks these projects (audit + update check). Comma-separated.', 'gray');

        if ($names !== []) {
            $f->wrap('Projects: ' . implode(', ', array_slice($names, 0, 40)) . (count($names) > 40 ? ' …' : ''), 'light');
        }

        $byLower = [];
        foreach ($names as $n) {
            $byLower[strtolower($n)] = $n;
        }

        if ($config->favorites() !== []) {
            $f->wrap('Edit the list; delete it all (or type -) for no favorites.', 'gray');
        }

        while (true) {
            $answer = $this->prompt->line($f, 'Favorites: ', implode(', ', $config->favorites()), 'cyan', true);
            $chosen = [];
            $unknown = [];

            if (in_array(strtolower(trim($answer)), ['-', 'none'], true)) {
                $answer = '';
            }

            foreach (preg_split('/[\s,]+/', $answer, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $name) {
                if ($names === [] || isset($byLower[strtolower($name)])) {
                    $chosen[] = $byLower[strtolower($name)] ?? $name;
                } else {
                    $unknown[] = $name;
                }
            }

            if ($unknown !== []) {
                $f->line('! Not found: ' . implode(', ', $unknown), 'yellow');
                continue;
            }

            $chosen = array_values(array_unique($chosen));

            if ($chosen === []) {
                $f->line('No favorites: the scheduled scan will check every project.', 'gray');
            }

            return $chosen;
        }
    }

    /** @param list<string> $favorites */
    private function writeConfig(string $base, array $favorites): void
    {
        $f = $this->f;
        $file = Config::userFile();
        $old = is_file($file) ? (string) file_get_contents($file) : '';
        $new = self::setIniKeys($old, ['base_dir' => $base, 'favorites' => implode(', ', $favorites)]);

        if ($new === $old) {
            $f->line("✓ {$file} already has these settings", 'green');
            return;
        }

        $f->wrap("Will write {$file}:", 'gray');
        $f->line("   base_dir  = {$base}", 'light');
        $f->line('   favorites = ' . implode(', ', $favorites), 'light');

        if (!$this->ask('Save? [Y/n] ', true)) {
            return;
        }

        if ((!is_dir(dirname($file)) && !@mkdir(dirname($file), 0755, true)) || @file_put_contents($file, $new) === false) {
            $f->line("✗ Could not write {$file}", 'red');
            return;
        }

        $f->wrap("✓ Saved {$file}", 'green');
        $this->done[] = "settings saved to {$file}";
    }

    /** @return bool whether an e-mail address or a webhook is set */
    private function stepNotify(): bool
    {
        $this->f->section('3/5  Notifications');

        $email = $this->askEmail();
        $hook = $this->askWebhook();

        return $email || $hook;
    }

    /** @return bool whether a webhook is set */
    private function askWebhook(): bool
    {
        $f = $this->f;
        $f->thin();
        $f->wrap('Slack, Teams or Discord webhook URL (or any JSON endpoint). Empty: none.', 'gray');

        $file = MailConfig::path();
        $current = (new Webhook(MailConfig::load(null), $this->out))->targets();

        if ($current !== []) {
            $f->wrap('Now: ' . implode(', ', array_map(static fn ($t) => $t['format'] . ' → ' . Webhook::mask($t['url']), $current))
                . '. Enter keeps it, "-" removes it.', 'gray');
        }

        while (true) {
            $url = trim($this->prompt->line($f, 'Webhook: ', '', 'cyan'));

            if ($url === '' || $url === '-' || preg_match('#^(?:(?:' . implode('|', Webhook::FORMATS) . '):)?https?://\S+$#i', $url)) {
                break;
            }

            $f->line('! Not an http(s) URL', 'yellow');
        }

        if ($url === '') {
            $current === [] && $f->line('No webhook.', 'gray');
            return $current !== [];
        }

        $old = is_file($file) ? (string) file_get_contents($file) : '';
        $new = self::setShellKey($old, 'WEBHOOK_URL', $url === '-' ? '' : $url);

        if ((!is_dir(dirname($file)) && !@mkdir(dirname($file), 0700, true)) || @file_put_contents($file, $new) === false) {
            $f->line("✗ Could not write {$file}", 'red');
            return $current !== [];
        }

        @chmod($file, 0600);

        if ($url === '-') {
            $f->line('✓ Webhook removed', 'green');
            $this->done[] = 'webhook removed';
            return false;
        }

        $format = preg_match('/^([a-z]+):https?:/i', $url, $m) ? strtolower($m[1]) : Webhook::detect($url);
        $f->wrap("✓ Saved to {$file} (permissions 600; format: {$format})", 'green');
        $f->wrap('Try it: composer-audit test-webhook', 'gray');
        $this->done[] = "{$format} webhook saved to {$file}";

        return true;
    }

    /** @return bool whether an e-mail address is set */
    private function askEmail(): bool
    {
        $f = $this->f;
        $f->wrap('Address for the "new vulnerability" e-mail of the scheduled scan. Empty: no e-mail.', 'gray');

        $mail = MailConfig::load(null);
        $current = $mail->get('NOTIFY_EMAIL');

        while (true) {
            $address = $this->prompt->line($f, 'Address: ', $current, 'cyan');

            if ($address === '' || filter_var($address, FILTER_VALIDATE_EMAIL) !== false) {
                break;
            }

            $f->line("! Not an e-mail address: {$address}", 'yellow');
        }

        if ($address === '') {
            $f->line('No e-mail.', 'gray');
            return false;
        }

        if ($address !== $current) {
            $file = MailConfig::path();
            $old = is_file($file) ? (string) file_get_contents($file) : '';
            $new = self::setShellKey($old, 'NOTIFY_EMAIL', $address);

            if ((!is_dir(dirname($file)) && !@mkdir(dirname($file), 0700, true)) || @file_put_contents($file, $new) === false) {
                $f->line("✗ Could not write {$file}", 'red');
                return false;
            }

            @chmod($file, 0600);
            $f->wrap("✓ Saved to {$file} (permissions 600)", 'green');
            $this->done[] = "e-mail address saved to {$file}";
        }

        $f->wrap(Process::which('sendmail') !== null
            ? 'Sent with the local sendmail. Try it: composer-audit test-email'
            : 'No sendmail found: add SMTP_URL, SMTP_USER and SMTP_PASS to ' . MailConfig::path()
              . ' (see man composer-audit), then: composer-audit test-email', 'gray');

        return true;
    }

    private function stepTimer(string $user, bool $favorites, bool $notify): void
    {
        $f = $this->f;
        $f->section('4/5  Scheduled scan (every 3 hours)');

        if (Process::which('systemctl') === null || !is_file(self::UNIT)) {
            $f->line('systemd or the composer-audit timer unit is not installed here: skipped.', 'gray');
            return;
        }

        $scan = 'audit' . ($favorites ? ' --favorites' : '') . ($notify ? ' --notify-new' : '');
        $dropIn = "/etc/systemd/system/composer-audit@{$user}.service.d/override.conf";
        $sudo = self::isRoot() ? [] : ['sudo'];

        $f->wrap("Runs \"composer-audit {$scan}\" as {$user}. Commands" . ($sudo !== [] ? ' (sudo asks for your password)' : '') . ':', 'gray');
        $f->wrap("write {$dropIn}", 'light', 3);
        $f->line('   systemctl daemon-reload', 'light');
        $f->line("   systemctl enable --now composer-audit@{$user}.timer", 'light');

        if (!$this->ask('Set it up? [Y/n] ', true)) {
            return;
        }

        $tmp = tempnam(sys_get_temp_dir(), 'composer-audit-unit');
        file_put_contents((string) $tmp, "# Written by composer-audit init\n[Service]\nEnvironment=\"COMPOSER_AUDIT_ARGS={$scan}\"\n");

        $ok = Process::passthru([...$sudo, 'mkdir', '-p', dirname($dropIn)]) === 0
            && Process::passthru([...$sudo, 'install', '-m', '644', (string) $tmp, $dropIn]) === 0
            && Process::passthru([...$sudo, 'systemctl', 'daemon-reload']) === 0
            && Process::passthru([...$sudo, 'systemctl', 'enable', '--now', "composer-audit@{$user}.timer"]) === 0;

        @unlink((string) $tmp);

        if (!$ok) {
            $f->line('✗ The timer could not be set up (see the messages above).', 'red');
            return;
        }

        $f->line("✓ Timer enabled: composer-audit@{$user}.timer", 'green');
        $this->done[] = "timer enabled for {$user}: {$scan}";
    }

    private function stepHook(): void
    {
        $f = $this->f;
        $f->section('5/5  Summary in the terminal');

        $rc = (getenv('HOME') ?: '/root') . '/.bashrc';
        $shell = basename((string) getenv('SHELL'));

        if ($shell !== '' && $shell !== 'bash') {
            $f->wrap("Your shell is {$shell}; the hook is for bash only for now.", 'gray');
        }

        if (is_file($rc) && str_contains((string) file_get_contents($rc), 'composer-audit shell-hook')) {
            $f->line("✓ Already in {$rc}", 'green');
            return;
        }

        $f->wrap("Adds one line to {$rc}: the summary of the last scan appears when a terminal opens and after each new scan.", 'gray');

        if (!$this->ask('Add it? [Y/n] ', true)) {
            return;
        }

        if (@file_put_contents($rc, "\n# composer-audit: summary of the last scheduled scan\n" . self::HOOK_LINE . "\n", FILE_APPEND) === false) {
            $f->line("✗ Could not write {$rc}", 'red');
            return;
        }

        $f->line("✓ Added; open a new terminal or run: exec bash", 'green');
        $this->done[] = "shell hook added to {$rc}";
    }

    // ============================================================
    // HELPERS
    // ============================================================

    private function ask(string $question, bool $default): bool
    {
        $key = $this->prompt->key($this->f, $question, $default ? 'Y' : 'N');

        return $key === '' ? $default : $key === 'Y';
    }

    private static function isRoot(): bool
    {
        return function_exists('posix_geteuid') ? posix_geteuid() === 0 : trim((string) shell_exec('id -u')) === '0';
    }

    private static function user(): string
    {
        if (self::isRoot()) {
            return 'root';
        }

        $name = function_exists('posix_getpwuid') && function_exists('posix_geteuid')
            ? (posix_getpwuid(posix_geteuid())['name'] ?? '')
            : '';

        return $name !== '' ? $name : (getenv('USER') ?: trim((string) shell_exec('id -un')));
    }

    /**
     * Sets top-level keys (before the first [section]) of an INI text; other
     * lines are kept. Missing keys are added before the first section.
     *
     * @param array<string, string> $values
     */
    public static function setIniKeys(string $ini, array $values): string
    {
        if ($ini === '') {
            $ini = "; composer-audit settings for this user (written by composer-audit init).\n"
                . "; They override /etc/composer-audit/config.ini; see man composer-audit.\n\n";
        }

        $lines = explode("\n", rtrim($ini, "\n"));
        $sectionAt = count($lines);

        foreach ($lines as $i => $line) {
            if (preg_match('/^\s*\[/', $line)) {
                $sectionAt = $i;
                break;
            }
        }

        foreach ($values as $key => $value) {
            $found = false;

            for ($i = 0; $i < $sectionAt; $i++) {
                if (preg_match('/^\s*' . preg_quote($key, '/') . '\s*=/', $lines[$i])) {
                    $lines[$i] = "{$key} = {$value}";
                    $found = true;
                    break;
                }
            }

            if (!$found) {
                array_splice($lines, $sectionAt, 0, ["{$key} = {$value}"]);
                $sectionAt++;
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /** Sets KEY="value" in a mail.conf text (other lines are kept). */
    public static function setShellKey(string $text, string $key, string $value): string
    {
        $line = $key . '="' . addcslashes($value, '"\\$`') . '"';
        $lines = $text === '' ? [] : explode("\n", rtrim($text, "\n"));

        foreach ($lines as $i => $l) {
            if (preg_match('/^\s*(?:export\s+)?' . preg_quote($key, '/') . '\s*=/', $l)) {
                $lines[$i] = $line;
                return implode("\n", $lines) . "\n";
            }
        }

        $lines[] = $line;

        return implode("\n", $lines) . "\n";
    }
}
