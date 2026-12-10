<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

// A CI run was made against the base it names, so its log only speaks for the scanned main when no commit between them touched the CI folder, not even one a later commit reverted.
final readonly class MainWorkflowHistory
{
    private const string COMMIT_ID = '/\A([0-9a-f]{40}|[0-9a-f]{64})\z/';
    private const string GITHUB_FOLDER = '.github';

    public function __construct(
        private HardenedGit $hardened,
    ) {
    }

    /**
     * @throws RepositoryAttributesRefused
     */
    public function statesHeldStillSince(string $repository, string $main, string $base): bool
    {
        if (1 !== preg_match(self::COMMIT_ID, $main) || 1 !== preg_match(self::COMMIT_ID, $base)) {
            return false;
        }

        $repository = Path::makeAbsolute($repository, (string) getcwd());

        return $this->isOnTheHistoryOf($repository, $main, $base) && $this->nothingChangedAfter($repository, $main, $base);
    }

    /**
     * @throws RepositoryAttributesRefused
     */
    private function isOnTheHistoryOf(string $repository, string $main, string $base): bool
    {
        // Because exit 1 means not an ancestor and any other code is a failed read, only exit 0 proves it.
        return 0 === $this->run($repository, ['merge-base', '--is-ancestor', $base, $main])->getExitCode();
    }

    /**
     * @throws RepositoryAttributesRefused
     */
    private function nothingChangedAfter(string $repository, string $main, string $base): bool
    {
        // Because the walk diffs each commit main went through against its predecessor, a change and its later revert show up as two entries.
        $process = $this->run($repository, [
            'log', '--first-parent', '--diff-merges=first-parent', '--no-renames', '--ignore-submodules=none',
            '--name-only', '-z', '--format=', $base.'..'.$main, '--', self::GITHUB_FOLDER,
        ]);

        return $process->isSuccessful() && '' === $process->getOutput();
    }

    /**
     * @param list<string> $arguments
     *
     * @throws RepositoryAttributesRefused
     */
    private function run(string $repository, array $arguments): Process
    {
        $call = $this->hardened->callInBareRepository($repository, ...$arguments);
        $process = new Process([...$call->command], $call->directory, [...$call->environment]);
        $process->run();

        return $process;
    }
}
