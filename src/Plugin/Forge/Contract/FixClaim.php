<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// A task's own statement of the gate it fixes, read only from an account with write access, so main's CI can confirm it without a hand label for the blocker itself (docs/design/05-architecture/08-merge.md#blockers).
#[Exclude]
final readonly class FixClaim
{
    public function __construct(
        public int $task,
        public string $gate,
        public bool $marked,
    ) {
    }
}
