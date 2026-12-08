<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\UseCase\BuildTask\BuildTaskOutcome;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskRequest;
use Intakt\Core\Build\UseCase\HandOverTask\HandedOverTask;

final readonly class ReworkRunEnd
{
    private function __construct(
        public ReworkRunEndKind $kind,
        public ?BuildTaskOutcome $outcome = null,
        public ?BuildTaskRequest $request = null,
        public ?HandedOverTask $handOver = null,
    ) {
    }

    // The hand-over a refusal at the run limit asks for, so the caller reports it after the refusal.
    public static function stopped(?HandedOverTask $handOver = null): self
    {
        return new self(ReworkRunEndKind::Stopped, handOver: $handOver);
    }

    public static function nothingToAssemble(): self
    {
        return new self(ReworkRunEndKind::NothingToAssemble);
    }

    public static function built(BuildTaskRequest $request, BuildTaskOutcome $outcome): self
    {
        return new self(ReworkRunEndKind::Built, $outcome, $request);
    }

    public function failed(): bool
    {
        return match ($this->kind) {
            ReworkRunEndKind::Stopped => true,
            ReworkRunEndKind::NothingToAssemble => false,
            ReworkRunEndKind::Built => $this->outcome?->failed() ?? true,
        };
    }
}
