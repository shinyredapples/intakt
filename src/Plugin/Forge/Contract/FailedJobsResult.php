<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// The excerpt is null whenever the forge cannot prove the log safe to show, and the count then goes back alone.
final readonly class FailedJobsResult
{
    /**
     * @param list<FailedCiRun> $runs
     */
    public function __construct(
        public int $count,
        public ?RedactedCiExcerpt $excerpt,
        // The runs the counted jobs belong to, each once, so a rerun asks for exactly those.
        public array $runs = [],
    ) {
    }
}
