<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Checkout;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Uid\UuidV7;

#[Exclude]
final readonly class LandedChange
{
    public function __construct(
        public UuidV7 $run,
        public CommitRange $commits,
        public Checkout $checkout,
        public string $diff,
    ) {
    }
}
