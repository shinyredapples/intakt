<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Contract;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class OpenMilestone
{
    // Every open item, pull requests too, because a milestone that holds only pull requests is not empty and so not one to close.
    /**
     * @param list<MilestoneItem> $openItems
     */
    public function __construct(
        public int $number,
        public string $title,
        public ?DateTimeImmutable $due,
        public array $openItems,
    ) {
    }
}
