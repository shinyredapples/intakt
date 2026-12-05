<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Domain\ReworkRefusal;

final readonly class ReworkDecision
{
    private function __construct(
        public ?ReworkRefusal $refusal,
        public int $run,
    ) {
    }

    public static function accepted(int $run): self
    {
        return new self(null, $run);
    }

    public static function refused(ReworkRefusal $refusal): self
    {
        return new self($refusal, 0);
    }
}
