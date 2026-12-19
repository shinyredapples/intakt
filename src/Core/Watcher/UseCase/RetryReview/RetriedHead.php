<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\RetryReview;

use Intakt\Plugin\Forge\Contract\OpenChange;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The round the retry replaces is kept, so the answer tells a fresh round from the one the head already had; the fresh round is null while the head waits for a later tick.
#[Exclude]
final readonly class RetriedHead
{
    public function __construct(
        public string $project,
        public OpenChange $head,
        public ?string $replaced,
        public ?string $fresh = null,
    ) {
    }

    public function startedAs(?string $fresh): self
    {
        return new self($this->project, $this->head, $this->replaced, $fresh);
    }
}
