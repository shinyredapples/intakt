<?php

declare(strict_types=1);

namespace Intakt\Plugin\WorkSource\Contract;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Its open tasks and the count of every open item in it apart, because a milestone that holds only items that are no task is not empty, so it is not one to close.
#[Exclude]
final readonly class Milestone
{
    /**
     * @param list<TaskNumber> $openTasks
     */
    public function __construct(
        public int $number,
        public string $title,
        public ?DateTimeImmutable $due,
        public array $openTasks,
        public int $openItems,
    ) {
    }
}
