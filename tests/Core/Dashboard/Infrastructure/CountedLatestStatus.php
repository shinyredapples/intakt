<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReviewStatus;

final class CountedLatestStatus implements LatestRoundStatus
{
    /** @var list<string> */
    private array $asked = [];

    public function __construct(private readonly ReviewStatus $status)
    {
    }

    public function forBoard(RecordedEvents $events): self
    {
        return $this;
    }

    public function of(string $project, string $change): ReviewStatus
    {
        $this->asked[] = $change;

        return $this->status;
    }

    public function ofRound(string $project, string $change, string $round): ReviewStatus
    {
        $this->asked[] = $round;

        return $this->status;
    }

    /**
     * @return list<string>
     */
    public function takeAsked(): array
    {
        [$asked, $this->asked] = [$this->asked, []];

        return $asked;
    }
}
