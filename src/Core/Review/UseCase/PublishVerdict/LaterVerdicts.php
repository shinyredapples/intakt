<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use DateTimeImmutable;

// Apart from the rounds' store, because the hand-over's tests answer it without a database and the store answers it for every spelling of the change.
interface LaterVerdicts
{
    public function publishedSince(string $project, string $change, string $head, DateTimeImmutable $since): bool;
}
