<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// A pull request's run tests its head merged into the base it lists, so the base decides as much of the tested tree as the head does (docs/design/05-architecture/08-merge.md#blockers).
final readonly class TestedBase
{
    public function __construct(
        public string $branch,
        public CommitId $commit,
    ) {
    }
}
