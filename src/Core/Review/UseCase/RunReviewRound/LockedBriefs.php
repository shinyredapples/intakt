<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Symfony\Component\Messenger\Stamp\StampInterface;

// Counts every lock before the model was asked, while the reviewer is taken, in the brief or in the vendor's review; apart from the RedeliveryStamp, because that one also counts the forced retries of a held, rate-limited or waiting reviewer, which must not use up these retries.
final readonly class LockedBriefs implements StampInterface
{
    public function __construct(public int $count)
    {
    }
}
