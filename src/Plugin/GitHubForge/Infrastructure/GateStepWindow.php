<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The failed gate step's `started_at` and `completed_at`, because GitHub stamps every log line and the code under test cannot set a stamp.
#[Exclude]
final readonly class GateStepWindow
{
    public function __construct(private LogMoment $start, private LogMoment $end)
    {
    }

    public function hasEndedBefore(?LogMoment $moment): bool
    {
        return true === $moment?->isPast($this->end);
    }

    public function hasNotStartedBy(?LogMoment $moment): bool
    {
        return true === $moment?->isBeforeTheSecondOf($this->start);
    }

    public function isNotPastTheStartSecond(?LogMoment $moment): bool
    {
        return $moment instanceof LogMoment && !$this->start->isBeforeTheSecondOf($moment);
    }

    public function isInTheEndSecond(?LogMoment $moment): bool
    {
        return false === $moment?->isBeforeTheSecondOf($this->end);
    }
}
