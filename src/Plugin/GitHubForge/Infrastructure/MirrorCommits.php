<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\GitHubForge\Domain\CommitNotRead;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Exception\RuntimeException;
use Symfony\Component\Process\Process;

// A pinned revision must stay the one object it names: in a SHA-256 repository forty digits are an abbreviation or a ref name, either of which can move between two git calls.
final readonly class MirrorCommits
{
    private const array WIDTHS = ['sha1' => 40, 'sha256' => 64];

    public function __construct(
        private HardenedGit $hardened,
    ) {
    }

    /**
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    public function exact(string $repository, CommitId $commit): CommitId
    {
        $repository = $this->absolute($repository);
        $format = $this->run($repository, ['rev-parse', '--show-object-format']);
        if (!$format->isSuccessful() || (self::WIDTHS[trim($format->getOutput())] ?? null) !== strlen($commit->hash)) {
            throw CommitNotRead::because(sprintf('%s is not a full commit id in the repository\'s object format', $commit->hash));
        }

        $resolved = $this->run($repository, ['rev-parse', '--verify', '--quiet', '--end-of-options', $commit->hash.'^{commit}']);
        if (!$resolved->isSuccessful() || trim($resolved->getOutput()) !== $commit->hash) {
            throw CommitNotRead::because(sprintf('%s names no commit of the repository', $commit->hash));
        }

        return $commit;
    }

    // The committer's moment in whole seconds since the epoch, because that is what git keeps.
    /**
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    public function committedAt(string $repository, CommitId $commit): int
    {
        $commit = $this->exact($repository, $commit);
        $shown = $this->run($this->absolute($repository), ['show', '--no-patch', '--format=%ct', '--end-of-options', $commit->hash]);
        $seconds = trim($shown->getOutput());
        if (!$shown->isSuccessful() || 1 !== preg_match('/^\d+\z/', $seconds)) {
            throw CommitNotRead::because(sprintf('the commit time of %s cannot be read', $commit->hash));
        }

        return (int) $seconds;
    }

    // All of them, because a criss-cross history merges from a base git builds out of each one.
    /**
     * @return non-empty-list<string>
     *
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    public function mergeBasesOf(string $repository, CommitId $one, CommitId $other): array
    {
        $one = $this->exact($repository, $one);
        $other = $this->exact($repository, $other);
        $listed = $this->run($this->absolute($repository), ['merge-base', '--all', '--end-of-options', $one->hash, $other->hash]);
        $bases = array_values(array_filter(explode("\n", trim($listed->getOutput())), static fn (string $base): bool => '' !== $base));
        if (!$listed->isSuccessful() || [] === $bases) {
            throw CommitNotRead::because(sprintf('%s and %s share no merge base', $one->hash, $other->hash));
        }

        return $bases;
    }

    /**
     * @throws CommitNotRead
     */
    public function absolute(string $repository): string
    {
        // Because git runs inside the repository, where a relative --git-dir would resolve a second time.
        $directory = getcwd();
        if (false === $directory) {
            throw CommitNotRead::because('the current directory is unknown, so the repository path does not resolve');
        }

        return Path::makeAbsolute($repository, $directory);
    }

    /**
     * @param list<string> $arguments
     *
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    public function run(string $repository, array $arguments): Process
    {
        // Because a git that cannot start or runs out of time is a read that failed, which callers answer, not a crash.
        try {
            $call = $this->hardened->callInBareRepository($repository, ...$arguments);
            $process = new Process([...$call->command], $call->directory, [...$call->environment]);
            $process->run();
        } catch (RuntimeException $failure) {
            throw CommitNotRead::because(sprintf('git %s did not run: %s', $arguments[0] ?? '', $failure->getMessage()));
        }

        return $process;
    }
}
