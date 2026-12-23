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

    // The number alone for a GitHub pull request, because GitHub's watcher records the whole address as the change and the card already names the project.
    public function changeName(): string
    {
        $number = ChangeAddress::pullRequestNumber($this->change);

        return null === $number ? $this->change : '#'.$number;
    }
}
