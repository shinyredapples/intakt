<?php

declare(strict_types=1);

namespace Intakt\Core\Git\UseCase\ListProtectedChanges;

use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Git\Domain\ChangedPath;
use Intakt\Core\Git\Domain\ChangeNotRead;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

final readonly class ChangedPaths
{
    private const string BRANCHES = 'refs/heads/';

    // No renames, so both sides of a move count, and no ignored submodule, because the repository's own settings must not hide one.
    private const array RAW_DIFF = ['diff-tree', '-r', '-z', '--raw', '--no-renames', '--ignore-submodules=none'];

    // One record of "git ls-tree -r -z", matched whole, because a record of another shape must leave the tree unread.
    private const string TREE_RECORD = '/\A([0-7]{6} (?:blob|commit) [0-9a-f]{40,64})\t(.+)\z/s';

    // Because merge-base exits with 1 and prints nothing when two commits share no history, which is no failure.
    private const int NO_COMMON_ANCESTOR = 1;

    // A full object name of either format, because a ref name could move while the check runs, and one that starts with a dash would be an option.
    private const string COMMIT_NAME = '/\A(?:[0-9a-f]{40}|[0-9a-f]{64})\z/';

    public function __construct(
        private HardenedGit $hardened,
    ) {
    }

    /**
     * @throws CommitNameRefused
     */
    public function mustBeFullCommitName(string $head): void
    {
        if (1 !== preg_match(self::COMMIT_NAME, $head)) {
            throw CommitNameRefused::notFull($head);
        }
    }

    /**
     * @throws ChangeNotRead
     */
    public function repositoryAt(string $repository): string
    {
        // Because git runs inside the repository, where a relative --git-dir would point below the repository itself, and from a missing folder git would look upward into another one.
        $path = realpath($repository);

        if (false === $path || !is_dir($path)) {
            throw ChangeNotRead::because(sprintf('%s is no folder', $repository));
        }

        return $path;
    }

    /**
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     */
    public function mainOf(string $repository): string
    {
        $process = $this->run($repository, ['symbolic-ref', '--quiet', 'HEAD']);
        $branch = trim($process->getOutput());

        // Main is the branch the repository's HEAD names, because the mirror's HEAD follows the remote's default branch.
        if (!$process->isSuccessful() || !str_starts_with($branch, self::BRANCHES)) {
            throw ChangeNotRead::because('the repository\'s HEAD names no branch, so main is unknown');
        }

        // Resolved once to a commit id, because the branch can move while the check runs (a mirror update), and every later git call must compare against the same main.
        $process = $this->run($repository, ['rev-parse', '--verify', '--quiet', $branch.'^{commit}']);
        $main = trim($process->getOutput());

        if (!$process->isSuccessful() || '' === $main) {
            throw ChangeNotRead::because(sprintf('%s names no commit, so main is unknown', $branch));
        }

        return $main;
    }

    /**
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     */
    public function mustBeCommit(string $repository, string $head): void
    {
        if ('commit' !== trim($this->run($repository, ['cat-file', '-t', $head])->getOutput())) {
            throw ChangeNotRead::because(sprintf('%s is not a commit of the repository', $head));
        }
    }

    // False for a commit the repository lacks too, because git then exits with an error.
    /**
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     */
    public function isHeldBy(string $repository, string $main, string $commit): bool
    {
        return $this->run($repository, ['merge-base', '--is-ancestor', $commit, $main])->isSuccessful();
    }

    /**
     * @return list<ChangedPath>
     *
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     */
    public function sinceMergeBase(string $repository, string $main, string $head): array
    {
        $changed = [];
        foreach ($this->mergeBases($repository, $main, $head) as $base) {
            $changed = [...$changed, ...$this->between($repository, $base, $head)];
        }

        return $changed;
    }

    /**
     * @return list<ChangedPath>
     *
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     */
    public function ofEachCommit(string $repository, string $main, string $head): array
    {
        $changed = [];
        foreach ($this->commitsMainLacks($repository, $main, $head) as $commit) {
            $changed = [...$changed, ...$this->addedBy($repository, $main, $commit)];
        }

        return $changed;
    }

    /**
     * @return list<ChangedPath>
     *
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     */
    public function ofEachCommitSinceItsMergeBase(string $repository, string $main, string $head): array
    {
        $changed = [];
        foreach ($this->commitsMainLacks($repository, $main, $head) as $commit) {
            $added = $this->addedBy($repository, $main, $commit);

            if ([] === $added) {
                continue;
            }

            // Its own merge base too, because an older merge of main no longer equals main once others change the same path again; a revert to an even older main differs from both and stays listed.
            $changed = [...$changed, ...$this->onlyPathsOf($this->sinceMergeBase($repository, $main, $commit[0]), $added)];
        }

        return $changed;
    }

    /**
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     */
    public function mustBeComplete(string $repository): void
    {
        // Because a shallow history lacks the commits that would show a protected change undone later, so their absence would read as no change.
        if ('false' !== trim($this->mustSucceed($this->run($repository, ['rev-parse', '--is-shallow-repository']), 'rev-parse'))) {
            throw ChangeNotRead::because('the repository\'s history is shallow, so commits are missing');
        }
    }

    /**
     * @return list<string>
     *
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     */
    public function mergeBases(string $repository, string $main, string $head): array
    {
        $process = $this->run($repository, ['merge-base', '--all', $main, $head]);
        $output = trim($process->getOutput());

        // Without a common ancestor the whole head is the change; every base of a criss-cross history counts, so no choice of one hides a change.
        if (self::NO_COMMON_ANCESTOR === $process->getExitCode() && '' === $output) {
            return [$this->emptyTree($repository)];
        }

        return explode("\n", trim($this->mustSucceed($process, 'merge-base')));
    }

    /**
     * @return list<ChangedPath>
     *
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     */
    public function between(string $repository, string $from, string $to): array
    {
        return ChangedPath::listFrom($this->mustSucceed($this->run($repository, [...self::RAW_DIFF, $from, $to]), 'diff-tree'));
    }

    // Every file, symlink and submodule of the commit's tree with its mode and object. The whole tree, because a path given to git would be read as a pattern.
    /**
     * @return array<string, string>
     *
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     */
    public function entriesOf(string $repository, string $head): array
    {
        $entries = [];
        foreach (explode("\0", $this->mustSucceed($this->run($repository, ['ls-tree', '-r', '-z', '--full-tree', $head]), 'ls-tree')) as $record) {
            if ('' === $record) {
                continue;
            }

            if (1 !== preg_match(self::TREE_RECORD, $record, $fields)) {
                throw ChangeNotRead::because('git printed a tree record that is not one');
            }

            $entries[$fields[2]] = $fields[1];
        }

        return $entries;
    }

    /**
     * @return list<array{string, list<string>}>
     *
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     */
    private function commitsMainLacks(string $repository, string $main, string $head): array
    {
        // Every commit the head reaches and main does not, second parents of a merge included, so a merge of main brings nothing in as new.
        $output = trim($this->mustSucceed($this->run($repository, ['rev-list', '--parents', $head, '--not', $main]), 'rev-list'));

        if ('' === $output) {
            return [];
        }

        $commits = [];
        foreach (explode("\n", $output) as $line) {
            $parents = explode(' ', $line);
            $commit = array_shift($parents);
            // A root commit is compared with the empty tree, so everything it adds counts.
            $commits[] = [$commit, [] === $parents ? [$this->emptyTree($repository)] : $parents];
        }

        return $commits;
    }

    /**
     * @param array{string, list<string>} $commitAndParents
     *
     * @return list<ChangedPath>
     *
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     */
    private function addedBy(string $repository, string $main, array $commitAndParents): array
    {
        [$commit, $parents] = $commitAndParents;
        $ofCommit = [];
        foreach ($parents as $parent) {
            $ofCommit = [...$ofCommit, ...$this->between($repository, $parent, $commit)];
        }

        if ([] === $ofCommit) {
            return [];
        }

        // A path the commit holds exactly as the current main does adds nothing to main, so a merge of main does not list what main added; a revert to an old main still differs and stays listed.
        return $this->onlyPathsOf($this->between($repository, $main, $commit), $ofCommit);
    }

    /**
     * @param list<ChangedPath> $kept
     * @param list<ChangedPath> $changes
     *
     * @return list<ChangedPath>
     */
    private function onlyPathsOf(array $kept, array $changes): array
    {
        $paths = array_column($kept, 'path', 'path');

        return array_values(array_filter($changes, static fn (ChangedPath $change): bool => isset($paths[$change->path])));
    }

    /**
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     */
    private function emptyTree(string $repository): string
    {
        // Asked from git, because its name depends on the repository's object format.
        return trim($this->mustSucceed($this->run($repository, ['hash-object', '-t', 'tree', '--stdin']), 'hash-object'));
    }

    /**
     * @throws ChangeNotRead
     */
    private function mustSucceed(Process $process, string $command): string
    {
        if (!$process->isSuccessful()) {
            throw ChangeNotRead::because(sprintf('git %s failed: %s', $command, trim($process->getErrorOutput())));
        }

        return $process->getOutput();
    }

    /**
     * @param list<string> $arguments
     *
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     */
    private function run(string $repository, array $arguments): Process
    {
        // A git that cannot start or runs out of time is a change that cannot be read, which needs the owner, not a crash.
        try {
            $call = $this->hardened->callInBareRepository($repository, ...$arguments);

            // Empty input, because only hash-object reads it.
            $process = new Process([...$call->command], $call->directory, [...$call->environment], '');
            $process->run();
        } catch (ExceptionInterface $failed) {
            throw ChangeNotRead::because(sprintf('git %s did not run: %s', $arguments[0], $failed->getMessage()));
        }

        return $process;
    }
}
