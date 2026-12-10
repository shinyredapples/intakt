<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Plugin\GitHubForge\Domain\CommitNotRead;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

// GitHub names no revision a run's workflows came from: a pull request run merges the head with main as main stood when the run began, so only a main whose workflows never changed since the head's merge base pins them.
final readonly class MainWorkflowHistory
{
    private const string MAIN = 'HEAD';
    private const string MISSING = ' missing';
    // Because merge-base exits with 1 when the two commits share no history, which is an answer, not a failure.
    private const int NO_COMMON_HISTORY = 1;
    // Symfony Process's own default, named because a test shortens it to force the timeout.
    private const float SECONDS = 60.0;

    public function __construct(
        private HardenedGit $hardened,
        private float $seconds = self::SECONDS,
    ) {
    }

    // Each main state on its own, not main's diff since the base, because a workflow added and removed again leaves no diff while a run in between used it.
    // The states come back so a run can be held to them: a main the mirror has not fetched yet is none of them.
    /**
     * @return list<string> main's first-parent states since the head's merge base, the base included, or none when they do not all hold one workflows folder
     *
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    public function statesHeldStillSince(string $repository, string $head): array
    {
        $repository = $this->absolute($repository);
        $bases = $this->mergeBases($repository, $head);
        // Two bases (a criss-cross merge) leave the merged workflows to how git picks between them, so they are not pinned.
        if (1 !== count($bases)) {
            return [];
        }

        $states = [...$this->lines($this->read($repository, ['rev-list', '--first-parent', '--end-of-options', self::MAIN, '^'.$bases[0]])), $bases[0]];

        return 1 === count(array_unique($this->workflowFoldersOf($repository, $states))) ? $states : [];
    }

    /**
     * @throws CommitNotRead
     */
    private function absolute(string $repository): string
    {
        // Because git runs inside the repository, where a relative --git-dir would resolve a second time.
        $directory = getcwd();
        if (false === $directory) {
            throw CommitNotRead::because('the current directory is unknown, so the repository path does not resolve');
        }

        return Path::makeAbsolute($repository, $directory);
    }

    /**
     * @return list<string>
     *
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    private function mergeBases(string $repository, string $head): array
    {
        $process = $this->run($repository, ['merge-base', '--all', '--end-of-options', self::MAIN, $head]);
        if (self::NO_COMMON_HISTORY === $process->getExitCode() && '' === trim($process->getOutput())) {
            return [];
        }

        return $process->isSuccessful() ? $this->lines($process->getOutput()) : throw CommitNotRead::because(sprintf('git merge-base failed: %s', trim($process->getErrorOutput())));
    }

    /**
     * @param list<string> $arguments
     *
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    private function read(string $repository, array $arguments, ?string $input = null): string
    {
        $process = $this->run($repository, $arguments, $input);

        return $process->isSuccessful() ? $process->getOutput() : throw CommitNotRead::because(sprintf('git %s failed: %s', $arguments[0], trim($process->getErrorOutput())));
    }

    /**
     * @return list<string>
     */
    private function lines(string $output): array
    {
        return array_values(array_filter(explode("\n", $output), static fn (string $line): bool => '' !== $line));
    }

    /**
     * @param list<string> $states
     *
     * @return list<string>
     *
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    private function workflowFoldersOf(string $repository, array $states): array
    {
        $input = implode('', array_map(static fn (string $state): string => $state.':'.MirrorWorkflows::WORKFLOWS."\n", $states));
        $folders = $this->lines($this->read($repository, ['cat-file', '--batch-check=%(objectname) %(objecttype)'], $input));
        if (count($folders) !== count($states)) {
            throw CommitNotRead::because('git cat-file did not answer for every state of main');
        }

        // A missing folder names its commit in the answer, so it is made one value for every state that has none.
        return array_map(static fn (string $folder): string => str_ends_with($folder, self::MISSING) ? self::MISSING : $folder, $folders);
    }

    // A git that times out or does not start is a read that failed, so the send-back falls back to the count instead of aborting.
    /**
     * @param list<string> $arguments
     *
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    private function run(string $repository, array $arguments, ?string $input = null): Process
    {
        $call = $this->hardened->callInBareRepository($repository, ...$arguments);
        $process = new Process([...$call->command], $call->directory, [...$call->environment], $input, $this->seconds);
        try {
            $process->run();
        } catch (ExceptionInterface $failed) {
            throw CommitNotRead::because(sprintf('git %s did not finish: %s', $arguments[0], $failed->getMessage()));
        }

        return $process;
    }
}
