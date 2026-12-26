<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

enum SubstituteTurn
{
    case Now;
    case Later;
    case Skipped;
}
