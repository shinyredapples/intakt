<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Contract;

// No passed gates and no test count, rather than empty ones, because a log without a result line Intakt can read says nothing about either.
final readonly class HeadCheckResult
{
    public function __construct(
        public CheckVerdict $verdict,
        public int $milliseconds,
        public ?PassedGates $passedGates,
        public ?int $testCount,
    ) {
    }
}
