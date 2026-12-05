<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

interface ChangeEscalations
{
    // At the latest round's head only, because a confirmation sends the next build to the strong tier; confirmed wins. A hand-over stands until a newer head is judged without its key.
    /**
     * @throws EscalationStillPending
     * @throws TaskHandedOverOnRecurringP1
     */
    public function outcomeAtLatestHead(string $project, string $change): ?EscalationOutcome;
}
