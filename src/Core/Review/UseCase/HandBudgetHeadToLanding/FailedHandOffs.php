<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\HandBudgetHeadToLanding;

use Symfony\Component\Messenger\Stamp\StampInterface;

// Counted apart from the RedeliveryStamp, because that one also counts the minutes the hand-off waited (HandOffNotDue), which must not use up its retries.
final readonly class FailedHandOffs implements StampInterface
{
    public function __construct(public int $count)
    {
    }
}
