<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;

// An interface, because the lanes mark a blocker's issue with its pull request and other modules may use only this module's contract.
interface IssueOfChange
{
    // Null for a pull request no build of this install opened, because only the build that opened it names its issue.
    public function issueOf(string $project, ChangeId $change): ?int;
}
