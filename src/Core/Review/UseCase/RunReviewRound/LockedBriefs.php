<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Symfony\Component\Messenger\Stamp\StampInterface;

// Apart from the RedeliveryStamp, because that one also counts the forced retries of a held or rate-limited reviewer, which must not use up the retries of a locked brief.
final readonly class LockedBriefs implements StampInterface
{
    public function __construct(public int $count)
    {
    }
}
