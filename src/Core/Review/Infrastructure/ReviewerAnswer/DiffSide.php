<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure\ReviewerAnswer;

// The side of the diff a cited line number counts in, because the old file and the changed file number their lines apart and one number can name a removed line in one and an unchanged line in the other.
enum DiffSide: string
{
    case Added = 'added';
    case Removed = 'removed';
}
