<?php

declare(strict_types=1);

namespace ComposerAudit\Audit;

use ComposerAudit\Config\Config;

/**
 * Decides which advisories count (exit code, email) and which are muted:
 *
 *   ignored  the ID is in the [ignore] list and the date has not passed
 *            (an expired entry is reported and the advisory counts again)
 *   below    the severity is below min_severity / --min-severity
 *            (an unknown severity always counts)
 *
 * npm packages that are only vulnerable through other packages ("via") are
 * muted when none of those packages still counts.
 */
final class AdvisoryFilter
{
    /** @var array<string, string> ID => date of ignore entries that have expired and were matched */
    private array $expired = [];

    /** @param array<string, string> $ignores ID (upper case) => until ('' = no end) */
    public function __construct(
        private array $ignores,
        private string $minSeverity,
        private string $today,
    ) {
    }

    public static function fromConfig(Config $config, ?string $minSeverity): self
    {
        return new self($config->ignores(), strtolower($minSeverity ?? $config->minSeverity()), date('Y-m-d'));
    }

    /** Normalized threshold label ('' = none) */
    public function minSeverity(): string
    {
        return $this->minSeverity === '' ? '' : Severity::label($this->minSeverity);
    }

    /**
     * @param list<Advisory> $advisories advisories of one project and one source
     * @return array{counted: list<Advisory>, ignored: list<array{0: Advisory, 1: string}>, below: list<Advisory>}
     *         ignored: [advisory, reason]
     */
    public function split(array $advisories): array
    {
        $minRank = Severity::rank($this->minSeverity);
        $state = [];     // index => counted | ignored | below
        $reason = [];

        foreach ($advisories as $i => $a) {

            if ($a->via !== []) {
                continue;   // decided below, from the packages it comes through
            }

            $until = $this->ignores[strtoupper($a->id)] ?? null;

            if ($until !== null) {
                if ($until === '' || $until >= $this->today) {
                    $state[$i] = 'ignored';
                    $reason[$i] = $until === '' ? 'ignored' : "ignored until {$until}";
                    continue;
                }
                $this->expired[strtoupper($a->id)] = $until;
            }

            $rank = Severity::rank($a->severity);
            $state[$i] = $rank > 0 && $rank < $minRank ? 'below' : 'counted';
        }

        // "via" entries: counted while a package they come through still counts
        // (repeated, because such packages can be "via" entries themselves)
        $via = array_filter($advisories, static fn (Advisory $a) => $a->via !== []);

        do {
            $counting = [];
            foreach ($state as $i => $s) {
                if ($s === 'counted') {
                    $counting[$advisories[$i]->package] = true;
                }
            }

            $changed = false;

            foreach ($via as $i => $a) {
                $hit = array_filter($a->via, static fn (string $p) => isset($counting[$p])) !== [];
                $new = $hit ? 'counted' : 'muted';

                if (($state[$i] ?? null) !== $new) {
                    $state[$i] = $new;
                    $changed = true;
                }
            }
        } while ($changed);

        $out = ['counted' => [], 'ignored' => [], 'below' => []];

        foreach ($advisories as $i => $a) {

            $s = $state[$i];

            if ($s === 'muted') {
                // Not counted because its sources are not: below the threshold
                // if its own severity is, otherwise through ignored packages
                $rank = Severity::rank($a->severity);
                $s = $rank > 0 && $rank < $minRank ? 'below' : 'ignored';
                $reason[$i] = 'only via ignored packages';
            }

            match ($s) {
                'counted' => $out['counted'][] = $a,
                'ignored' => $out['ignored'][] = [$a, $reason[$i]],
                'below'   => $out['below'][] = $a,
            };
        }

        return $out;
    }

    /** @return array<string, string> ignore entries that have expired (ID => date), as matched so far */
    public function expired(): array
    {
        ksort($this->expired);

        return $this->expired;
    }
}
