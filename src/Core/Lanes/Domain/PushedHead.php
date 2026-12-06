<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

final readonly class PushedHead
{
    public function __construct(
        public string $project,
        public ChangeId $change,
        public CommitId $head,
    ) {
    }
}
