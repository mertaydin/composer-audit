<?php

declare(strict_types=1);

namespace ComposerAudit\Laravel;

final class SupportStatus
{
    public const OK = 'OK';               // bug fixes ongoing
    public const SECURITY = 'SECURITY';   // security fixes only
    public const EOL = 'EOL';             // end of life
    public const UNKNOWN = 'UNKNOWN';     // not in calendar / version unknown

    public function __construct(
        public readonly string $state,
        public readonly string $text,
        public readonly string $color,
        public readonly ?string $phpMin = null,   // officially supported PHP range
        public readonly ?string $phpMax = null,
        public readonly ?string $until = null,     // security fixes end (YYYY-MM-DD)
    ) {
    }
}
