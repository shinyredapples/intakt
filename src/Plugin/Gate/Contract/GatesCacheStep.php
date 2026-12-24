<?php

declare(strict_types=1);

namespace Intakt\Plugin\Gate\Contract;

// How a gate's analysers keep their results: the variable that names their folder, what a kept folder depends on, and how to tell that every static gate has ended.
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
