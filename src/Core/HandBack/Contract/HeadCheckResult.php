<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Contract;

final readonly class HeadCheckResult
{
    /**
     * @param ?list<string> $passedGates null when the log held no result line Intakt can read
     */
    public function __construct(
        public CheckVerdict $verdict,
        public int $milliseconds,
        public ?array $passedGates = null,
        public ?int $testCount = null,
    ) {
    }
}
