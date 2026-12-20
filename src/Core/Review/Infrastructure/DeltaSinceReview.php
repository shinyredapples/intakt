<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Review\Domain\FullReviewPaths;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

// Null for each fallback, because the whole diff is always a valid review and a delta mixed with a rewrite, a conflict or a generated file is not (docs/design/05-architecture/07-reviews.md).
final readonly class DeltaSinceReview
{
    private const int GIT_SECONDS = 60;

    // As LocalGitForge writes the whole diff, so the delta reads like the diff it stands in for.
    private const array DIFF_OPTIONS = ['--no-color', '--no-ext-diff', '--no-textconv', '--text', '--no-renames', '--ignore-submodules=none'];

    private const array QUOTED_NAMES = ['-c', 'core.quotePath=true'];

    public function __construct(
        private HardenedGit $hardened = new HardenedGit(),
        private FullReviewPaths $paths = new FullReviewPaths(),
    ) {
    }

    // Read in the round's checkout, because it is a worktree of the repository that holds both heads; any git failure, a commit the repository lost included, falls back, because the whole diff is always a valid review.
    public function of(string $checkout, CommitId $reviewed, CommitRange $current): ?string
    {
        try {
            return $this->deltaOf($checkout, $reviewed, $current);
        } catch (ExceptionInterface|RepositoryAttributesRefused) {
            return null;
        }
    }

    /**
     * @throws ExceptionInterface
     * @throws RepositoryAttributesRefused
     */
    private function deltaOf(string $checkout, CommitId $reviewed, CommitRange $current): ?string
    {
        if (!$this->isAncestor($checkout, $reviewed, $current->head)) {
            return null;
        }

        $base = $this->baseInTheHead($checkout, $current);
        $tree = $base instanceof CommitId ? $this->reviewedOnTheCurrentBase($checkout, $reviewed, $base) : null;
        if (null === $tree || $this->paths->anyIn($this->changedPaths($checkout, $tree, $current->head))) {
            return null;
        }

        return $this->run($this->hardened->call($checkout, ...self::QUOTED_NAMES, ...['diff', '--full-index', '--src-prefix=a/', '--dst-prefix=b/', ...self::DIFF_OPTIONS, $tree, $current->head->hash]))->getOutput();
    }

    // A rebased or rewritten branch leaves the reviewed head out of the new history, so its delta would mix the rewrite into the work.
    private function isAncestor(string $checkout, CommitId $reviewed, CommitId $head): bool
    {
        return $this->run($this->hardened->call($checkout, 'merge-base', '--is-ancestor', $reviewed->hash, $head->hash), [0, 1])->isSuccessful();
    }

    // The part of the base the head holds, because main can move on without a merge into the branch, and what only main gained is no change the head made; null when they share no history.
    private function baseInTheHead(string $checkout, CommitRange $current): ?CommitId
    {
        $found = $this->run($this->hardened->call($checkout, 'merge-base', $current->base->hash, $current->head->hash), [0, 1]);
        $hash = $found->isSuccessful() ? trim($found->getOutput()) : '';

        return '' === $hash ? null : new CommitId($hash);
    }

    // The reviewed head merged with the base the head under review stands on, so what a merge of main brought in is in both sides of the delta and drops out; null when that merge conflicts, because the delta then holds the conflict's resolution mixed with the work.
    private function reviewedOnTheCurrentBase(string $checkout, CommitId $reviewed, CommitId $base): ?string
    {
        $merge = $this->run($this->hardened->call($checkout, 'merge-tree', '--write-tree', '--no-messages', $reviewed->hash, $base->hash), [0, 1]);

        $tree = $merge->isSuccessful() ? trim(explode("\n", $merge->getOutput())[0]) : '';

        return '' === $tree ? null : $tree;
    }

    /**
     * @return list<string>
     */
    private function changedPaths(string $checkout, string $tree, CommitId $head): array
    {
        $names = $this->run($this->hardened->call($checkout, 'diff', '--name-only', '-z', ...[...self::DIFF_OPTIONS, $tree, $head->hash]))->getOutput();

        return array_values(array_filter(explode("\0", $names), static fn (string $path): bool => '' !== $path));
    }

    /**
     * @param list<int> $expected
     *
     * @throws ExceptionInterface
     */
    private function run(GitCall $call, array $expected = [0]): Process
    {
        $process = new Process([...$call->command], $call->directory, [...$call->environment], null, self::GIT_SECONDS);
        $process->run();

        return in_array($process->getExitCode(), $expected, true) ? $process : throw new ProcessFailedException($process);
    }
}
