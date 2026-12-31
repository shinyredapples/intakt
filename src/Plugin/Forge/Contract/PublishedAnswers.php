<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Apart from ForgeWrites, because it only reads: a caller that catches up a missing publication asks it before it schedules a write, so a pass that finds the comment and the status shown writes and schedules nothing.
interface PublishedAnswers
{
    // True also when the forge publishes nothing by its configuration, because there is then nothing to catch up. Not for a question about an owner decision (askedDecision), because it sets no status and is found by its decision: headAskedAbout() answers for it.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ForgeWriteFailed
     */
    public function arePublished(ChangeId $change, PublishedVerdict $verdict): bool;

    // The head the posted question about this owner decision names, or null when none is posted, because a question whose ledger line failed may have been answered on that head since.
    /**
     * @throws ForgeRateLimited
     * @throws ForgeWriteFailed
     */
    public function headAskedAbout(ChangeId $change, string $decision): ?CommitId;

    // The posted request about this head, or null when none is posted, because a request whose ledger line failed must be recorded as what it says: for the verdict it quotes, or for none.
    /**
     * @throws ForgeRateLimited
     * @throws ForgeWriteFailed
     */
    public function requestPostedAbout(ChangeId $change, CommitId $head): ?PostedOwnerRequest;
}
