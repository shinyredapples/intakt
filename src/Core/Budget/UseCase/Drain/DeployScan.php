<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The result of one scan, made per round, so the container has no reason to hold it.
#[Exclude]
final readonly class DeployScan
{
    // Each outsider's start time by its pid, so a signal reaches only the process the scan found.
    /**
     * @param array<int, int> $outsiders
     */
    private function __construct(
        public array $outsiders,
        public bool $gone,
    ) {
    }

    /**
     * @param array<int, array{DeployProcessFinding, int|null}> $seen
     */
    public static function settled(array $seen): self
    {
        $alive = [DeployProcessFinding::Member, DeployProcessFinding::Outsider, DeployProcessFinding::Undetermined];

        return new self(self::outsidersIn($seen), !array_any($seen, static fn (array $process): bool => in_array($process[0], $alive, true)));
    }

    // A scan whose listing failed, or whose last listing still showed a process that newly ended, cannot show that nothing is left.
    /**
     * @param array<int, array{DeployProcessFinding, int|null}> $seen
     */
    public static function unsettled(array $seen): self
    {
        return new self(self::outsidersIn($seen), false);
    }

    /**
     * @param array<int, array{DeployProcessFinding, int|null}> $seen
     *
     * @return array<int, int>
     */
    private static function outsidersIn(array $seen): array
    {
        $outsiders = [];

        foreach ($seen as $pid => [$finding, $startedAt]) {
            if (DeployProcessFinding::Outsider === $finding && null !== $startedAt) {
                $outsiders[$pid] = $startedAt;
            }
        }

        return $outsiders;
    }
}
