<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

final readonly class CheckTestReport
{
    /**
     * @param list<SlowTestFile> $slowest
     */
    public function __construct(
        public array $slowest,
        public GatesTestPass $gatesPass,
    ) {
    }
}
