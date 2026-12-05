<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

interface ChangeEscalations
{
    // At the latest round's head only, because a confirmation sends the next build to the strong tier and a newer head is not escalated yet; confirmed wins. A hand-over is decided first and stands until a judged round on a newer head no longer flags its key.
    /**
     * @throws EscalationStillPending
     * @throws TaskHandedOverOnRecurringP1
     */
    public function outcomeAtLatestHead(string $project, string $change): ?EscalationOutcome;
}
