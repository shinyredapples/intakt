<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Domain\ReworkRefusal;
use Intakt\Plugin\Forge\Contract\OpenChange;

final readonly class ReworkDecision
{
    private function __construct(
        public ?ReworkRefusal $refusal,
        public int $run,
        public ?OpenChange $change = null,
    ) {
    }

    // With the pull request it was decided on, because the input is assembled for exactly that head.
    public static function accepted(int $run, OpenChange $change): self
    {
        return new self(null, $run, $change);
    }

    public static function refused(ReworkRefusal $refusal): self
    {
        return new self($refusal, 0);
    }
}
