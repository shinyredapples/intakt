<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

final readonly class BranchTip
{
    public function __construct(
        public string $name,
        public CommitId $head,
    ) {
    }
}
