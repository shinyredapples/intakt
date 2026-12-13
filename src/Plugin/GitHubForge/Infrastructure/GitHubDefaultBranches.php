<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitIdMalformed;
use Intakt\Plugin\Forge\Contract\DefaultBranches;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Override;

final readonly class GitHubDefaultBranches implements DefaultBranches
{
    public function __construct(
        private WatchedRepositories $repositories,
        private GitHubBranchCalls $calls,
    ) {
    }

    #[Override]
    public function pinnedOf(string $project): ?ForgeBranch
    {
        if (null === $this->repositories->nameOf($project)) {
            return null;
        }

        $repository = $this->repositories->addressOf($project)->path();
        $name = $this->calls->text($this->calls->object($repository), 'default_branch');
        $branch = $this->calls->object($repository.'/branches/'.implode('/', array_map(rawurlencode(...), explode('/', $name))));
        // Refused, because GitHub answers a renamed branch by redirecting to its new name, and main's runs are read by the name asked for.
        if ($this->calls->text($branch, 'name') !== $name) {
            throw new ForgeReadFailed(sprintf('GitHub answered another branch than the default branch "%s".', $name));
        }

        return new ForgeBranch($name, $this->headOf($branch), true, true === ($branch['protected'] ?? null), false);
    }

    /**
     * @param array<mixed> $branch
     */
    private function headOf(array $branch): CommitId
    {
        try {
            return new CommitId($this->calls->text($branch, 'commit', 'sha'));
        } catch (CommitIdMalformed $malformed) {
            throw new ForgeReadFailed('GitHub answered a default branch head that is not a commit id.', $malformed->getCode(), $malformed);
        }
    }
}
