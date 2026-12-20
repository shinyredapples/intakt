<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The result of one scan, made per round, so the container has no reason to hold it.
#[Exclude]
final readonly class DeployScan
{
    /**
     * @param list<int> $outsiders
     */
    private function __construct(
        public array $outsiders,
        public bool $gone,
    ) {
    }

    /**
     * @param array<int, DeployProcessFinding> $findings
     */
    public static function settled(array $findings): self
    {
        $alive = [DeployProcessFinding::Member, DeployProcessFinding::Outsider, DeployProcessFinding::Undetermined];

        return new self(self::outsidersIn($findings), !array_any($findings, static fn (DeployProcessFinding $finding): bool => in_array($finding, $alive, true)));
    }

    // A scan whose listing failed, or whose last listing still showed a process that ended, cannot show that nothing is left.
    /**
     * @param array<int, DeployProcessFinding> $findings
     */
    public static function unsettled(array $findings): self
    {
        return new self(self::outsidersIn($findings), false);
    }

    /**
     * @param array<int, DeployProcessFinding> $findings
     *
     * @return list<int>
     */
    private static function outsidersIn(array $findings): array
    {
        return array_keys(array_filter($findings, static fn (DeployProcessFinding $finding): bool => DeployProcessFinding::Outsider === $finding));
    }
}
