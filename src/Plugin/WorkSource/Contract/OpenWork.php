<?php

declare(strict_types=1);

namespace Intakt\Plugin\WorkSource\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Every open task of one listing and every open milestone, because a report over part of the listing would count the wrong tasks behind a hand-over.
#[Exclude]
final readonly class OpenWork
{
    /**
     * @param list<OpenTask>  $tasks
     * @param list<Milestone> $milestones
     */
    public function __construct(
        public array $tasks,
        public array $milestones,
    ) {
    }
}
