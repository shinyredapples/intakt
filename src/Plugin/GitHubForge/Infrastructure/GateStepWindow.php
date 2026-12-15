<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The failed gate step's `started_at` and `completed_at`, because GitHub stamps every log line and the code under test cannot set a stamp.
#[Exclude]
final readonly class GateStepWindow
{
    public function __construct(private LogMoment $start, private LogMoment $end)
    {
    }

    public function endSecond(): DateTimeImmutable
    {
        return $this->end->second();
    }

    public function hasEndedBefore(?LogMoment $moment): bool
    {
        return true === $moment?->isPast($this->end);
    }

    // True without a moment, because a line before the log's first stamped line cannot belong to the gate step, which GitHub stamps from its header on.
    public function hasNotStartedBy(?LogMoment $moment): bool
    {
        return !$moment instanceof LogMoment || $moment->isBeforeTheSecondOf($this->start);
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
