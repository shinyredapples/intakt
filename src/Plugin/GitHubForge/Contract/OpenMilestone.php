<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Contract;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class OpenMilestone
{
    // The open issues and pull requests in it, by number.
    /**
     * @param list<int> $openItems
     */
    public function __construct(
        public int $number,
        public string $title,
        public ?DateTimeImmutable $due,
        public array $openItems,
    ) {
    }
}
