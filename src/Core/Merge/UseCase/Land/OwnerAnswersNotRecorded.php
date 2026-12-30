<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use RuntimeException;

final class OwnerAnswersNotRecorded extends RuntimeException
{
    public static function of(string $project): self
    {
        return new self(sprintf('The owner\'s answers for the landing head of project %s could not be recorded, because a publication of its pull request holds the lock.', $project));
    }
}
