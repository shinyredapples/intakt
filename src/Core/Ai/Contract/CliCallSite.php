<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

final readonly class CliCallSite
{
    public function __construct(
        public string $caller,
        public CliCallLocation $location,
    ) {
    }

    public function label(): string
    {
        return $this->caller.': '.$this->location->value;
    }
}
