<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use NoDiscard;

// An interface, because the lanes hand a held head on, the work source ranks its merge of main, and other modules may use only this module's contract (docs/design/05-architecture/08-merge.md#blockers).
interface BlockerMerges
{
    // Once per head: a head already recorded appends nothing and counts as recorded, so a look that repeats the hand-over adds no second merge. False when the record could not be written.
    #[NoDiscard('a hand-over that was not recorded must keep the head held')]
    public function record(BlockerMerge $merge, BlockerMergeRoute $route): bool;

    // Either route, because a head handed on or noticed must never go back for the red runs that tested a main without the fix.
    public function isRecordedFor(string $project, ChangeId $change, CommitId $head): bool;

    // Only a merge of main no accepted rework spent yet, so the pick ranks it first exactly while a build still owes it.
    public function isOutstanding(string $project, OpenChange $change): bool;
}
