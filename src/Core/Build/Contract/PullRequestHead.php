<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

// The pull request and the sent-back head a rework run was accepted for, so a question it parks belongs to exactly that head.
final readonly class PullRequestHead
{
    public function __construct(
        public ChangeId $change,
        public CommitId $head,
    ) {
    }
}
