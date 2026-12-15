<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

interface LatestRoundStatus
{
    // Null for a change no round reviewed, because such a change was never under review and has no status to show.
    public function of(string $project, string $change): ?ReviewStatus;

    // Null unless the round is the change's latest stored round, because a view built from an older ledger snapshot must not show the status of a round it does not hold yet.
    public function ofRound(string $project, string $change, string $round): ?ReviewStatus;

    // Apart from the status, because a board read that does not show the latest round judged yet must tell a rework's question on the listed head, which holds whatever that round decides, from an owner ask the round published after the read.
    public function heldUpByAQuestion(string $project, string $change): bool;
}
