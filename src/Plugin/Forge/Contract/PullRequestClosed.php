<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use RuntimeException;

// An expected stop, not a failure: the pull request was merged or closed before its review started, so there is nothing to review and nobody to tell.
final class PullRequestClosed extends RuntimeException
{
    public static function before(ChangeId $change, BranchChangeState $state): self
    {
        return new self(sprintf('The pull request "%s" is %s, so its review does not start.', $change->value, $state->value));
    }
}
