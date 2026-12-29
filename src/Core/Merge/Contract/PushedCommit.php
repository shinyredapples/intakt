<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The commit the forge shows as a change's head, which landing must tell apart from its own prepared merge before anyone reviews it.
#[Exclude]
final readonly class PushedCommit
{
    public function __construct(
        public string $project,
        public ChangeId $change,
        public CommitId $head,
    ) {
    }
}
