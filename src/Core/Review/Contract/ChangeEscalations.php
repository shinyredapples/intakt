<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

interface ChangeEscalations
{
    // The outcome at the head of the change's latest round only, because a confirmation sends the next build to the strong tier, a rejection's re-review runs on that head, and a newer head is not escalated yet; confirmed wins. The hand-over is decided first, on the newest head with a finished judging, and stands until a judged round on a head first seen after the handed-over round no longer flags its key.
    /**
     * @throws EscalationStillPending
     * @throws TaskHandedOverOnRecurringP1
     */
    public function outcomeAtLatestHead(string $project, string $change): ?EscalationOutcome;
}
