<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The result of one scan, made per round, so the container has no reason to hold it.
#[Exclude]
final readonly class DeployScan
{
    private function __construct(
        public bool $gone,
    ) {
    }

    // An outsider counts as alive too: it is never signaled, so only its own end lets the cleanup succeed.
    /**
     * @param array<int, array{DeployProcessFinding, int|null}> $seen
     */
    public static function settled(array $seen): self
    {
        $alive = [DeployProcessFinding::Member, DeployProcessFinding::Outsider, DeployProcessFinding::Undetermined];

        return new self(!array_any($seen, static fn (array $process): bool => in_array($process[0], $alive, true)));
    }

    // A scan whose listing failed, or whose last listing still showed a process that newly ended, cannot show that nothing is left.
    public static function unsettled(): self
    {
        return new self(false);
    }
}
