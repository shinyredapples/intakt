<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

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
        public bool $unconfirmed = false,
    ) {
    }

    public function processesMayRemain(): bool
    {
        return [] !== $this->survivors || $this->unconfirmed;
    }
}
