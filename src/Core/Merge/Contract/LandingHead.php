<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Contract;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class LandingHead
{
    public function __construct(
        public ChangeId $change,
        public CommitId $head,
        public DateTimeImmutable $readyAt,
        public ?DateTimeImmutable $holdsSlotSince = null,
        // The clean merge of main its current turn recorded, because the forge then shows that commit in place of the approved head.
        public ?CommitId $merge = null,
    ) {
    }
}
