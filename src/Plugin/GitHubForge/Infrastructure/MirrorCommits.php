<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Generator;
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
        if ($this->widthOf($repository) !== strlen($commit->hash)) {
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

    // Every stored commit, unreachable ones too, because a merge no ref names any longer could still be the one a run checked out.
    /**
     * @return list<string>
     *
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    public function mergesOf(string $repository, CommitId $base, CommitId $head): array
    {
        $repository = $this->absolute($repository);
        $this->refuseShallow($repository);
        // Because a mirror can hold millions of objects, the listing goes through a stream that spills to disk and only a digest of the commit IDs stays in memory.
        $stored = fopen('php://temp/maxmemory:1048576', 'w+b');
        if (false === $stored) {
            throw CommitNotRead::because('no buffer for the stored commit ids could be opened');
        }

        try {
            $listed = $this->storeCommitsInto($stored, $repository);
            rewind($stored);
            $merges = [];
            foreach ($this->parentsListedFor($stored, $listed, $repository) as $commit => $parents) {
                if (in_array($base->hash, $parents, true) && in_array($head->hash, $parents, true)) {
                    $merges[] = $commit;
                }
            }

            return $merges;
        } finally {
            fclose($stored);
        }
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
            $process = $this->processOf($repository, $arguments, null);
            $process->run();
        } catch (RuntimeException $failure) {
            throw CommitNotRead::because(sprintf('git %s did not run: %s', $arguments[0] ?? '', $failure->getMessage()));
        }

        return $process;
    }

    /**
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    private function refuseShallow(string $repository): void
    {
        // Because a shallow boundary commit lists no parents, which would hide a merge sitting on it.
        $shallow = $this->run($repository, ['rev-parse', '--is-shallow-repository']);
        if (!$shallow->isSuccessful() || 'false' !== trim($shallow->getOutput())) {
            throw CommitNotRead::because('the repository is shallow or its depth is unknown, so not every commit lists its parents');
        }
    }

    /**
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    private function widthOf(string $repository): int
    {
        $format = $this->run($repository, ['rev-parse', '--show-object-format']);
        $width = self::WIDTHS[trim($format->getOutput())] ?? null;
        if (!$format->isSuccessful() || null === $width) {
            throw CommitNotRead::because('the repository\'s object format is unknown');
        }

        return $width;
    }

    /**
     * @param resource $stored
     *
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    private function storeCommitsInto(mixed $stored, string $repository): string
    {
        $id = $this->idPatternOf($repository);
        $digest = hash_init('sha256');
        $commits = 0;
        foreach ($this->linesOf($repository, ['cat-file', '--batch-all-objects', '--batch-check=%(objecttype) %(objectname)']) as $line) {
            // Because git reports an object it cannot read as "<id> missing" and still succeeds, so any other record would drop a commit from the check.
            if (1 !== preg_match('/^(commit|tree|blob|tag) ('.$id.')$/D', $line, $record)) {
                throw CommitNotRead::because('git cat-file listed an object it could not read');
            }

            if ('commit' === $record[1]) {
                fwrite($stored, $record[2]."\n");
                hash_update($digest, $record[2]."\n");
                ++$commits;
            }
        }

        return $commits.' '.hash_final($digest);
    }

    /**
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    private function idPatternOf(string $repository): string
    {
        return sprintf('[0-9a-f]{%d}', $this->widthOf($repository));
    }

    // Because the parents count only once every stored commit is listed, the last step of the walk throws when the listing missed one.
    /**
     * @param resource $stored
     *
     * @return Generator<string, list<string>>
     *
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    private function parentsListedFor(mixed $stored, string $listed, string $repository): Generator
    {
        $id = $this->idPatternOf($repository);
        $digest = hash_init('sha256');
        $commits = 0;
        foreach ($this->linesOf($repository, ['rev-list', '--no-walk=unsorted', '--parents', '--stdin'], $stored) as $line) {
            $parents = $this->parentsLine($line, $id);
            $commit = array_shift($parents);
            hash_update($digest, $commit."\n");
            ++$commits;
            yield $commit => $parents;
        }

        if (!hash_equals($listed, $commits.' '.hash_final($digest))) {
            throw CommitNotRead::because('git rev-list did not list the parents of every stored commit');
        }
    }

    /**
     * @param list<string>  $arguments
     * @param resource|null $input
     *
     * @return Generator<int, string>
     *
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    private function linesOf(string $repository, array $arguments, mixed $input = null): Generator
    {
        $process = $this->processOf($repository, $arguments, $input);
        $pending = '';
        try {
            $process->start();
            foreach ($process->getIterator(Process::ITER_SKIP_ERR) as $chunk) {
                $lines = explode("\n", $pending.$chunk);
                $pending = array_pop($lines);
                yield from $lines;
            }

            $process->wait();
        } catch (RuntimeException $failure) {
            throw CommitNotRead::because(sprintf('git %s did not run: %s', $arguments[0], $failure->getMessage()));
        }

        if (!$process->isSuccessful() || '' !== $pending) {
            throw CommitNotRead::because(sprintf('git %s did not finish its listing', $arguments[0]));
        }
    }

    /**
     * @return non-empty-list<string>
     *
     * @throws CommitNotRead
     */
    private function parentsLine(string $line, string $id): array
    {
        if (1 !== preg_match('/^'.$id.'( '.$id.')*$/D', $line)) {
            throw CommitNotRead::because('git rev-list listed a malformed line');
        }

        return explode(' ', $line);
    }

    /**
     * @param list<string>  $arguments
     * @param resource|null $input
     *
     * @throws RepositoryAttributesRefused
     */
    private function processOf(string $repository, array $arguments, mixed $input): Process
    {
        $call = $this->hardened->callInBareRepository($repository, ...$arguments);

        return new Process([...$call->command], $call->directory, [...$call->environment], $input);
    }
}
