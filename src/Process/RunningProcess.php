<?php

declare(strict_types=1);

namespace ComposerAudit\Process;

/**
 * A single external command running in the background; read without blocking.
 *
 *   $p = RunningProcess::start(['composer', 'audit'], $dir, 90);
 *   while (!$p->poll()) {
 *       // stream_select($p->streams(), ...) to wait
 *       $p->read();
 *   }
 *   $result = $p->result();
 *
 * On timeout SIGTERM is sent, then SIGKILL if it is still running 5s later;
 * the exit code becomes 124 (as with the timeout command).
 */
final class RunningProcess
{
    private const KILL_AFTER = 5.0;

    /** @var resource|null */
    private $proc = null;

    /** @var array<int, resource> open stdout (1) / stderr (2) */
    private array $open = [];

    private string $out = '';
    private string $err = '';
    private float $start;
    private ?float $end = null;
    private ?float $termAt = null;
    private bool $timedOut = false;
    private ?int $exitCode = null;

    private function __construct(private int $timeout)
    {
        $this->start = microtime(true);
    }

    /**
     * @param list<string> $command no shell is used; arguments are passed as is
     * @param array<string, string>|null $env variables to add to / override in the current environment
     * @param string|null $input text to write to the command's stdin (null: /dev/null)
     * @param bool $mergeStderr redirect stderr to stdout (2>&1; order is preserved)
     */
    public static function start(
        array $command,
        ?string $cwd = null,
        int $timeout = 60,
        ?array $env = null,
        ?string $input = null,
        bool $mergeStderr = false,
    ): self {
        $self = new self($timeout);

        $proc = @proc_open(
            $command,
            [
                0 => $input === null ? ['file', '/dev/null', 'r'] : ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => $mergeStderr ? ['redirect', 1] : ['pipe', 'w'],
            ],
            $pipes,
            $cwd,
            $env === null ? null : array_replace(getenv(), $env),
        );

        if (!is_resource($proc)) {
            $self->err = 'Could not start command: ' . implode(' ', $command);
            $self->exitCode = 127;
            $self->end = $self->start;
            return $self;
        }

        $self->proc = $proc;

        if ($input !== null) {
            // For small inputs (email, credentials): write and close
            fwrite($pipes[0], $input);
            fclose($pipes[0]);
        }

        foreach ([1, 2] as $i) {
            if (isset($pipes[$i])) {
                stream_set_blocking($pipes[$i], false);
                $self->open[$i] = $pipes[$i];
            }
        }

        return $self;
    }

    /** @return list<resource> open outputs for stream_select */
    public function streams(): array
    {
        return array_values($this->open);
    }

    /** Reads whatever output is ready (non-blocking). */
    public function read(): void
    {
        foreach ($this->open as $i => $pipe) {

            $chunk = fread($pipe, 65536);

            if ($chunk !== false && $chunk !== '') {
                if ($i === 1) {
                    $this->out .= $chunk;
                } else {
                    $this->err .= $chunk;
                }
            }

            // Do not select a closed pipe again (otherwise select spins)
            if (feof($pipe)) {
                fclose($pipe);
                unset($this->open[$i]);
            }
        }
    }

    /** Finished? Sends the timeout signals if needed. */
    public function poll(): bool
    {
        if ($this->exitCode !== null) {
            return true;
        }

        $status = proc_get_status($this->proc);

        if (!$status['running']) {

            $this->drain();

            $code = $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];

            $this->exitCode = $this->timedOut ? 124 : $code;
            $this->end = microtime(true);
            $this->close();

            return true;
        }

        $elapsed = microtime(true) - $this->start;

        if ($this->termAt === null && $elapsed > $this->timeout) {
            $this->timedOut = true;
            $this->termAt = $elapsed;
            proc_terminate($this->proc, 15);
        } elseif ($this->termAt !== null && $elapsed - $this->termAt > self::KILL_AFTER) {
            proc_terminate($this->proc, 9);
        }

        return false;
    }

    /** Stops the process (e.g. on Ctrl+C). */
    public function terminate(): void
    {
        if ($this->exitCode === null && is_resource($this->proc)) {
            proc_terminate($this->proc, 15);
        }
    }

    /** stdout collected so far (for live display) */
    public function output(): string
    {
        return $this->out;
    }

    public function seconds(): float
    {
        return ($this->end ?? microtime(true)) - $this->start;
    }

    public function result(): ProcessResult
    {
        return new ProcessResult(
            $this->exitCode ?? -1,
            $this->out,
            $this->err,
            $this->timedOut,
            $this->seconds(),
        );
    }

    /**
     * Reads what is left in the pipes after the process exits. Child processes
     * may keep a pipe open, so this waits at most 1s.
     */
    private function drain(): void
    {
        $deadline = microtime(true) + 1.0;

        while ($this->open !== [] && microtime(true) < $deadline) {

            $read = $this->streams();
            $write = null;
            $except = null;

            if (@stream_select($read, $write, $except, 0, 100_000) > 0) {
                $this->read();
            }
        }
    }

    private function close(): void
    {
        foreach ($this->open as $pipe) {
            fclose($pipe);
        }

        $this->open = [];

        if (is_resource($this->proc)) {
            proc_close($this->proc);
        }

        $this->proc = null;
    }
}
