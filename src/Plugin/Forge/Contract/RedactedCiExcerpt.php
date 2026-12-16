<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use SensitiveParameter;

// Already redacted when it is made, so nothing past the forge boundary sees the log's own text.
final readonly class RedactedCiExcerpt
{
    public function __construct(
        public string $step,
        #[SensitiveParameter]
        public string $text,
    ) {
    }
}
