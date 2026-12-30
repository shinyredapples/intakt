<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\HandBudgetHeadToLanding;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\NewestOwnerDecision;
use Intakt\Plugin\Forge\Contract\OwnerApprovals;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;

// What the owner said on the forge so far, so a test can post a decision between two passes of the watcher.
final class ScriptedOwnerDecision implements OwnerApprovals
{
    public ?OwnerHeadDecision $decision = null;

    public function newestDecisionOn(string $project, ChangeId $change, CommitId $head): NewestOwnerDecision
    {
        return new NewestOwnerDecision($this->decision);
    }

    public function newestDecisionsOnEarlier(string $project, ChangeId $change, array $heads): array
    {
        return array_fill_keys(array_column($heads, 'hash'), new NewestOwnerDecision(null));
    }
}
