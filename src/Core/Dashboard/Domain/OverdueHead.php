<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

use Intakt\Core\Review\Contract\ChangeAddress;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Without the moment it turned green, because no card shows it.
#[Exclude]
final readonly class OverdueHead
{
    public function __construct(
        public string $change,
        public string $head,
        public GreenHeadWait $reason,
    ) {
    }

    public function name(): string
    {
        return ChangeAddress::shortName($this->change);
    }
}
