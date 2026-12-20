<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The result of one scan, made per round, so the container has no reason to hold it.
#[Exclude]
final readonly class DeployScan
{
    /**
     * @param array<int, int> $outsiders the start time of each outsider by its pid, so a signal reaches only the process the scan found
     */
    private function __construct(
        public array $outsiders,
        public bool $gone,
    ) {
    }

    /**
     * @param array<int, DeployProcessFinding> $findings
     * @param array<int, int|null>             $startTimes
     */
    public static function settled(array $findings, array $startTimes): self
    {
        $alive = [DeployProcessFinding::Member, DeployProcessFinding::Outsider, DeployProcessFinding::Undetermined];

        return new self(self::outsidersIn($findings, $startTimes), !array_any($findings, static fn (DeployProcessFinding $finding): bool => in_array($finding, $alive, true)));
    }

    // A scan whose listing failed, or whose last listing still showed a process that newly ended, cannot show that nothing is left.
    /**
     * @param array<int, DeployProcessFinding> $findings
     * @param array<int, int|null>             $startTimes
     */
    public static function unsettled(array $findings, array $startTimes): self
    {
        return new self(self::outsidersIn($findings, $startTimes), false);
    }

    /**
     * @param array<int, DeployProcessFinding> $findings
     * @param array<int, int|null>             $startTimes
     *
     * @return array<int, int>
     */
    private static function outsidersIn(array $findings, array $startTimes): array
    {
        $outsiders = [];

        foreach ($findings as $pid => $finding) {
            if (DeployProcessFinding::Outsider === $finding && null !== ($startTimes[$pid] ?? null)) {
                $outsiders[$pid] = $startTimes[$pid];
            }
        }

        return $outsiders;
    }
}
