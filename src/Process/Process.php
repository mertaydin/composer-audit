<?php

declare(strict_types=1);

namespace ComposerAudit\Process;

/** External command helpers (no shell involved). */
final class Process
{
    /**
     * Runs the command and waits for it to finish.
     *
     * @param list<string> $command ["composer", "audit", "--format=json"]
     * @param array<string, string>|null $env variables to add to the current environment
     * @param string|null $input text to write to stdin
     */
    public static function run(
        array $command,
        ?string $cwd = null,
        int $timeout = 60,
        ?array $env = null,
        ?string $input = null,
    ): ProcessResult {
        $p = RunningProcess::start($command, $cwd, $timeout, $env, $input);

        while (true) {

            $read = $p->streams();

            if ($read !== []) {
                $write = null;
                $except = null;

                if (@stream_select($read, $write, $except, 0, 200_000) > 0) {
                    $p->read();
                }
            } else {
                usleep(100_000);
            }

            if ($p->poll()) {
                return $p->result();
            }
        }
    }

    /**
     * Runs the command attached to this terminal (input/output go straight to the
     * user); for interactive tasks. Returns the exit code.
     *
     * @param list<string> $command
     */
    public static function passthru(array $command, ?string $cwd = null): int
    {
        $proc = @proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $cwd);

        if (!is_resource($proc)) {
            return 127;
        }

        return proc_close($proc);
    }

    /** Looks the command up in PATH; null if not found. */
    public static function which(string $name): ?string
    {
        if (str_contains($name, '/')) {
            return is_file($name) && is_executable($name) ? $name : null;
        }

        foreach (explode(':', getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin') as $dir) {
            $path = rtrim($dir, '/') . '/' . $name;
            if ($dir !== '' && is_file($path) && is_executable($path)) {
                return $path;
            }
        }

        return null;
    }
}
