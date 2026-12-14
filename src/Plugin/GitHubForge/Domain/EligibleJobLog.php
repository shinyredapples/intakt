<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use SensitiveParameter;

// The exact failed job and the lines its log was checked on, so an excerpt is cut from the very lines the scan was tied to, never from a second download.
final readonly class EligibleJobLog
{
    /**
     * @param array<mixed> $job
     * @param list<string> $lines
     */
    public function __construct(
        public array $job,
        #[SensitiveParameter]
        public array $lines,
    ) {
    }
}
