<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\UseCase\BuildTask\BuildTaskOutcome;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskRequest;
use Intakt\Core\Build\UseCase\HandOverTask\HandedOverTask;

// How a rework run ended: built (with the request it built and its outcome), or stopped before the build, then with the hand-over a refusal at the run limit asks for.
final readonly class ReworkRunEnd
{
    private function __construct(
        public bool $failed,
        public ?BuildTaskOutcome $outcome = null,
        public ?BuildTaskRequest $request = null,
        public ?HandedOverTask $handOver = null,
    ) {
    }

    public static function stopped(?HandedOverTask $handOver = null): self
    {
        return new self(true, handOver: $handOver);
    }

    // An accepted decision without its pull request, which has nothing to assemble.
    public static function nothingToAssemble(): self
    {
        return new self(false);
    }

    public static function built(BuildTaskRequest $request, BuildTaskOutcome $outcome): self
    {
        return new self($outcome->failed(), $outcome, $request);
    }
}
