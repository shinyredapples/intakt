<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

interface ChangeEscalations
{
    // At the latest round's head only, because a confirmation sends the next build to the strong tier; confirmed wins. A hand-over on a recurring P1 stands until a newer head is judged without its key; one at the round budget stands while its head is the latest.
    /**
     * @throws EscalationStillPending
     * @throws TaskHandedOverOnRecurringP1
     * @throws TaskHandedOverAtReviewBudget
     */
    public function outcomeAtLatestHead(string $project, string $change): ?EscalationOutcome;

    // For the rework decision, which must hand the task over instead of building the head it checked, and must not fail on an escalation it does not wait for; pending when the latest round's head or a verdict step row on it cannot be read, because that could be the hand-over.
    /**
     * @throws EscalationStillPending
     */
    public function handedOverAtReviewBudget(string $project, string $change, string $head): bool;
}
