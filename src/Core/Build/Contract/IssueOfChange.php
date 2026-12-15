<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;

// An interface, because the lanes mark a blocker's issue with its pull request and other modules may use only this module's contract.
interface IssueOfChange
{
    // Null for a pull request no build of this install opened, because only Intakt's own record of that build names its issue; a pull request's text is untrusted.
    public function issueOf(string $project, ChangeId $change): ?int;
}
