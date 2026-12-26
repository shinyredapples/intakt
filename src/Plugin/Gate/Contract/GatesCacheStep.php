<?php

declare(strict_types=1);

namespace Intakt\Plugin\Gate\Contract;

// One value that a gate has or lacks as a whole, because a cache kept without all of these could be keyed too widely or hold half the results.
final readonly class GatesCacheStep
{
    /**
     * @param non-empty-list<CachedGate> $gates
     */
    public function __construct(
        public string $variable,
        public string $lockFile,
        public string $gatesFolder,
        public string $gateStep,
        // Runs $gates over every file, because the gate step can look at changed files only, and main's own head has none.
        public string $fillStep,
        public array $gates,
    ) {
    }
}
