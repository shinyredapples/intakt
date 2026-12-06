<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Read from what the builder can write (its output, its usage log, its commits), so they may only decide whether the build looks idle, never a ceiling: the builder can truncate or replace its logs (docs/design/05-architecture/06-budget-and-model-planner.md).
#[Exclude]
final readonly class UntrustedBuildFigures
{
    /**
     * @param array<string, string> $failingTests
     */
    public function __construct(
        public SessionUsage $usage,
        public string $contentFingerprint,
        public array $failingTests,
        public bool $checkRunning,
        public RecentToolSteps $steps = new RecentToolSteps(),
    ) {
    }
}
