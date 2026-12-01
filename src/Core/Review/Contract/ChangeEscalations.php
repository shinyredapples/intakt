<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

interface ChangeEscalations
{
    // The outcome for the rounds at the head of the change's latest round only, because a confirmation sends the next build to the strong tier, a rejection's re-review runs on the same head, and a newer head has not been escalated yet; confirmed wins when several findings were escalated. The hand-over is decided first and on the newest head with a finished judging instead, because a round only opened on a newer head has judged nothing: it stands until a judged round on a head first seen after the handed-over round no longer flags the handed-over key.
    /**
     * @throws EscalationStillPending
     * @throws TaskHandedOverOnRecurringP1
     */
    public function outcomeAtLatestHead(string $project, string $change): ?EscalationOutcome;
}
