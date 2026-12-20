<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\PublishReviewCyclesHandOver;

// Apart from the rounds' store, because the hand-over's tests answer it without a database and the store answers it for every spelling of the change.
interface LaterVerdicts
{
    public function publishedSince(PublishReviewCyclesHandOver $handOver, DateTimeImmutable $since): bool;
}
