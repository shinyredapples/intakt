<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

// Thrown instead of an outcome, because a P1 that came back on a third head goes to the Maintainer, and a tier chosen for the change would start the next build the hand-over stops: docs/design/05-architecture/07-reviews.md
final class TaskHandedOverOnRecurringP1 extends RuntimeException implements ReportableFailure
{
    public static function of(string $change): self
    {
        return new self(sprintf('The same P1 came back on a third head of the change ("%s"), so the task is handed over to the Maintainer and no build starts.', $change));
    }
}
