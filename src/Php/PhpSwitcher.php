<?php

declare(strict_types=1);

namespace ComposerAudit\Php;

use ComposerAudit\Cli\Output;
use ComposerAudit\Config\Config;
use ComposerAudit\Process\Process;
use ComposerAudit\Project\Project;

/**
 * Temporarily switches the system PHP:
 *   sudo -n update-alternatives --set php /usr/bin/php8.4
 * and then restores the previous value. If the previous value cannot be read,
 * it restores php_switch_back; if that is not set either, no switch is made
 * (so no irreversible change happens).
 *
 * The switch is reverted however the program ends (normal exit, error, Ctrl+C):
 * the constructor registers a shutdown function.
 */
final class PhpSwitcher
{
    private ?string $restoreTo = null;
    private ?string $current = null;

    public function __construct(private Config $config, private Output $out)
    {
        register_shutdown_function(function (): void {
            $this->back();
        });
    }

    public function needsSwitch(Project $project): bool
    {
        return $this->config->phpSwitch() && $project->phpBinary !== null;
    }

    /** PHP to restore after the switch; null if not switched. */
    public function restoreTo(): ?string
    {
        return $this->restoreTo;
    }

    /** PHP switched to; null if not switched. */
    public function active(): ?string
    {
        return $this->current;
    }

    /** true: switched or not needed; false: switch failed (warning shown). */
    public function switchTo(Project $project): bool
    {
        if (!$this->needsSwitch($project)) {
            return true;
        }

        $bin = (string) $project->phpBinary;

        if ($this->current === $bin) {
            return true;
        }

        $this->back();

        if (!is_executable($bin) || Process::which('update-alternatives') === null) {
            return false;
        }

        $previous = $this->currentAlternative() ?? ($this->config->phpSwitchBack() ?: null);

        if ($previous === $bin) {
            return true;
        }

        if ($previous === null) {
            $this->out->error("{$project->name}: could not read the current system PHP and php_switch_back is not set; system PHP left unchanged.");
            return false;
        }

        $r = Process::run(['sudo', '-n', 'update-alternatives', '--set', 'php', $bin], null, 30);

        if (!$r->ok()) {
            $this->out->error("{$project->name}: could not switch system PHP to {$bin} (sudo -n failed); only composer will run with this PHP.");
            return false;
        }

        $this->restoreTo = $previous;
        $this->current = $bin;

        return true;
    }

    public function back(): void
    {
        if ($this->restoreTo === null) {
            return;
        }

        $to = $this->restoreTo;
        $this->restoreTo = null;
        $this->current = null;

        $r = Process::run(['sudo', '-n', 'update-alternatives', '--set', 'php', $to], null, 30);

        if (!$r->ok()) {
            $this->out->error("Could not restore system PHP! Run manually: sudo update-alternatives --set php {$to}");
        }
    }

    /** Current php in update-alternatives; null if unreadable. */
    public function currentAlternative(): ?string
    {
        $r = Process::run(['update-alternatives', '--query', 'php'], null, 10);

        return preg_match('/^Value:\s*(\S+)/m', $r->stdout, $m) ? $m[1] : null;
    }
}
