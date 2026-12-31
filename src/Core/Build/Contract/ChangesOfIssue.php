<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;

// The other way round from IssueOfChange, because a caller that starts at the task would otherwise look up the issue of every pull request of the install.
interface ChangesOfIssue
{
    // Every pull request a build of this install opened for the issue, closed ones too, from Intakt's own records alone, because a pull request's text is untrusted.
    /**
     * @return list<ChangeId>
     */
    public function changesOf(string $project, int $issue): array;
}
