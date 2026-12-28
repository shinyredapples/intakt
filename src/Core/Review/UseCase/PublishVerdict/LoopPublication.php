<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The owner findings beside the verdict and not in it, because the forge contract carries only what the forge shows, while the owner findings stay with the Review module's record of the publication.
#[Exclude]
final readonly class LoopPublication
{
    public function __construct(
        public PublishedVerdict $verdict,
        public OwnerFindings $ownerFindings,
        // Beside the verdict, because a quorum can approve over a reviewer that asked for changes, and the owner is asked only once none does.
        public bool $isOutvoted = false,
    ) {
    }
}
