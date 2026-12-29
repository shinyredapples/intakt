<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Recorded on the task, because a later reader must tell which models did its work: docs/design/05-architecture/06-budget-and-model-planner.md#a-limit-never-loses-work
#[Exclude]
final readonly class BuildModelChange
{
    public function __construct(
        public SessionModel $from,
        public SessionModel $to,
    ) {
    }

    /**
     * @return array{from: array{provider: string, model: string, tier: string}, to: array{provider: string, model: string, tier: string}}
     */
    public function payload(): array
    {
        return ['from' => $this->from->payload(), 'to' => $this->to->payload()];
    }
}
