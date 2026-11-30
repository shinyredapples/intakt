<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use DateTimeImmutable;
use NoDiscard;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The caller keeps this between observations, because the rule is a shared service that holds no state of one build.
#[Exclude]
final readonly class BuildWatch
{
    public function __construct(
        public BuildLimits $limits,
        public BuildProgress $latest,
        public DateTimeImmutable $lastProgressAt,
        public DateTimeImmutable $startedAt,
        public TaskSoFar $earlier,
    ) {
    }

    // A check counts as progress until it is seen ended, so a long test run is never idle time; it ran some time since the last look, so that look still counts.
    #[NoDiscard]
    public function seeing(BuildProgress $progress, DateTimeImmutable $now): self
    {
        if ($progress->checkRunning || $this->latest->checkRunning || $progress->differsFrom($this->latest)) {
            return clone($this, ['latest' => $progress, 'lastProgressAt' => $now]);
        }

        return clone($this, ['latest' => $progress]);
    }

    // A look that showed nothing never moves the last progress, because the builder can make its output unreadable; the check it reported running before is no longer taken as running, because that report can no longer be confirmed.
    #[NoDiscard]
    public function seeingNothing(): self
    {
        $latest = $this->latest;

        return clone($this, ['latest' => new BuildProgress($latest->tokensUsed, $latest->taskTokensUsed, $latest->contentFingerprint, $latest->failingTests, false)]);
    }
}
