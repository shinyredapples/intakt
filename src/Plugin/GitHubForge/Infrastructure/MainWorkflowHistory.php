<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\GitHubForge\Domain\CommitNotRead;

// A CI run was made against the base it names, so its log only speaks for the scanned main when no commit between them touched the CI folder, not even one a later commit reverted.
final readonly class MainWorkflowHistory
{
    private const string GITHUB_FOLDER = '.github';

    public function __construct(
        private MirrorCommits $commits,
    ) {
    }

    /**
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    public function statesHeldStillSince(string $repository, CommitId $main, CommitId $base): bool
    {
        $repository = $this->commits->absolute($repository);
        $main = $this->commits->exact($repository, $main);
        $base = $this->commits->exact($repository, $base);

        return $this->isOnTheFirstParentLineOf($repository, $main, $base) && $this->nothingChangedAfter($repository, $main, $base);
    }

    /**
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    private function isOnTheFirstParentLineOf(string $repository, CommitId $main, CommitId $base): bool
    {
        if ($main->equals($base)) {
            return true;
        }

        // Because the walk below compares only first parents, a base on a merged side line would let a merge that kept main's workflows hide the ones the run used; the walk stops where it meets the base's history, so the base is on the line exactly when it is the first parent of the oldest commit listed.
        $process = $this->commits->run($repository, ['rev-list', '--first-parent', '--parents', $base->hash.'..'.$main->hash]);
        $commits = explode("\n", trim($process->getOutput()));

        return $process->isSuccessful() && $base->hash === (explode(' ', end($commits))[1] ?? null);
    }

    /**
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    private function nothingChangedAfter(string $repository, CommitId $main, CommitId $base): bool
    {
        // Because the walk diffs each commit main went through against its predecessor, a change and its later revert show up as two entries.
        $process = $this->commits->run($repository, [
            'log', '--first-parent', '--diff-merges=first-parent', '--no-renames', '--ignore-submodules=none',
            '--name-only', '-z', '--format=', $base->hash.'..'.$main->hash, '--', self::GITHUB_FOLDER,
        ]);

        return $process->isSuccessful() && '' === $process->getOutput();
    }
}
