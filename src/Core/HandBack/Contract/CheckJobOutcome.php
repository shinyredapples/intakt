<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Contract;

use Intakt\Core\HandBack\Domain\LostContent;

// The job's seconds only once a job ran, so a check that ended before its job started is never counted as a full check run.
final readonly class CheckJobOutcome
{
    /**
     * @param list<LostContent> $lostContent
     */
    public function __construct(
        public CheckVerdict $verdict,
        public ?int $exitCode = null,
        public array $lostContent = [],
        public string $log = '',
        public ?int $jobSeconds = null,
    ) {
    }

    public function passed(): bool
    {
        return CheckVerdict::Passed === $this->verdict;
    }
}
