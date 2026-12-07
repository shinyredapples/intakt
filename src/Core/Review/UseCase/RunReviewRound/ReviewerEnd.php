<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

enum ReviewerEnd
{
    case Retry;
    case Failed;
    case Blocked;
}
