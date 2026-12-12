<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Survivors are the deploy's processes still running after the cleanup; any of them keeps the drain.
#[Exclude]
final readonly class DeployRun
{
    /**
     * @param list<int> $survivors
     */
    public function __construct(
        public DeployEnd $end,
        public ?int $exitCode = null,
        public string $failure = '',
        public array $survivors = [],
    ) {
    }
}
