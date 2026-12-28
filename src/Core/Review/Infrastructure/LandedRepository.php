<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;

// Asked before every filing after a landing, because the filing writes to the repository the project names now, and one pointed elsewhere since the landing would show the findings of the first repository in the second.
final readonly class LandedRepository
{
    public function __construct(private ConfiguredRepositories $repositories)
    {
    }

    /**
     * @throws ForgeReadFailed
     */
    public function confirm(string $project, string $change): void
    {
        $named = $this->repositories->nameOf($project);

        if (null === $named || strtolower($named) !== ChangeAddress::repository($change)) {
            throw new ForgeReadFailed(sprintf('Project "%s" names %s now, not the repository %s landed in.', $project, $named ?? 'no GitHub repository', $change));
        }
    }
}
