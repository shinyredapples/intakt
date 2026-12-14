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

    // Objects only, never a ref or a tag's target, because a ref named like an abbreviation would let a log name one commit while the check reads another.
    /**
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    public function onlyCommitNamed(string $repository, string $id): ?string
    {
        $repository = $this->absolute($repository);
        $objects = $this->run($repository, ['rev-parse', '--disambiguate='.$id]);
        $found = array_values(array_filter(explode("\n", $objects->getOutput()), static fn (string $line): bool => '' !== $line));
        if (!$objects->isSuccessful() || 1 !== count($found)) {
            return null;
        }

        $commit = $this->run($repository, ['rev-parse', '--verify', '--quiet', '--end-of-options', $found[0].'^{commit}']);

        return $commit->isSuccessful() && trim($commit->getOutput()) === $found[0] ? $found[0] : null;
    }

    /**
     * @return list<string>
     *
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    public function parentsOf(string $repository, string $commit): array
    {
        $process = $this->run($this->absolute($repository), ['rev-list', '--parents', '--max-count=1', '--end-of-options', $commit]);
        $listed = explode(' ', trim($process->getOutput()));
        if (!$process->isSuccessful() || array_shift($listed) !== $commit) {
            throw CommitNotRead::because(sprintf('git rev-list did not list the parents of %s', $commit));
        }

        return $listed;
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
