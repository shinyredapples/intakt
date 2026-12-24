<?php

declare(strict_types=1);

namespace Intakt\Plugin\Gate\Contract;

// One value that a gate has or lacks as a whole, because a cache kept without all of these could be keyed too widely or hold half the results.
final readonly class GatesCacheStep
{
    public function __construct(
        public string $variable,
        public string $lockFile,
        public string $gatesFolder,
        public string $gateStep,
        // Prints the static gates as bin/check --static-gates does, because the checked tree alone knows its gates.
        public string $staticGatesCommand,
    ) {
    }
}
