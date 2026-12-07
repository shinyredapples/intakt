<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\RunProbe;

use Intakt\Core\Review\Contract\ProbeFile;
use Intakt\Core\Review\Contract\ProbeOutcome;
use Intakt\Core\Review\Contract\ProbeState;
use Intakt\Core\Review\Contract\RunProbe;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FileNotFoundAtHead;
use Intakt\Plugin\LocalGitForge\Infrastructure\CommitSnapshots;
use Intakt\Plugin\LocalGitForge\Infrastructure\InstallEnd;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\ProbeSandbox;
use Symfony\Component\Process\Process;
use Throwable;

// Runs one probe through the project's bin/probe in a throwaway snapshot of the commit, with its install and its run in a sandbox that hides the live repository and the booting install's credentials, and the run cut off the network; the snapshot is removed after the run, so nothing the probe writes reaches the branch.
final readonly class ProbeRun
{
    // Both from the harness commit, because bin/probe boots the instance through bin/instance, and a head must not change the path that judges it.
    private const array HARNESS = ['bin/instance', 'bin/probe'];

    private const array INSTALL_FILES = ['composer.json', 'composer.lock'];

    // Hidden like the booting install's home, because its folder holds its own credentials (its environment files) and its database.
    private const string INSTALL_FOLDER = __DIR__.'/../../../../..';

    // One stream in the order the probe wrote it, because a probe's output reads as one log.
    private const array OUTPUT_AND_ERRORS = ['sh', '-c', 'exec "$@" 2>&1', 'sh'];

    // The tail only, because a probe that prints without end must not fill the ledger or a prompt.
    private const int KEPT_OUTPUT_BYTES = 8192;

    public function __construct(
        private int $installSeconds = 600,
        // Above the 60 seconds bin/instance gives the probe, so its own kill with 124 comes first, and below the boot limit plus that, so a hanging boot ends too.
        private int $probeSeconds = 240,
        private CommitSnapshots $snapshots = new CommitSnapshots(),
    ) {
    }

    // Every failure of the step itself is a broken path, because a probe step that throws would stop the review it only serves.
    public function of(RunProbe $run): ProbeOutcome
    {
        // Before any snapshot, so a review that spent its budget pays no install either.
        if (!$run->budget->allowsARun()) {
            return ProbeOutcome::outOfBudget(sprintf('The review\'s probe budget is spent (%d runs and %d seconds left).', $run->budget->runs, $run->budget->seconds));
        }

        try {
            $forge = $this->snapshots->forgeFor($run->at->source);
            $harness = $this->harnessAt($forge, $run->harness);

            if (!is_array($harness)) {
                return ProbeOutcome::pathBroken($harness);
            }

            $lockFailure = $this->installsAsMain($forge, $run) ? ProbeState::MainLockFailed : ProbeState::HeadLockFailed;
            $repository = $run->at->source->repository;

            return $this->snapshots->withSnapshotOf(
                $forge,
                $run->at->commit,
                fn (string $snapshot): ProbeOutcome => $this->installFailureIn($snapshot, $lockFailure, $this->hiddenFor($repository, $snapshot)) ?? $this->placedAndRunIn($snapshot, $harness, $run, $this->hiddenFor($repository, $snapshot)),
            );
            // Boundary: turns any failure of the probe step into a broken path, so the caller records it instead of failing with it.
        } catch (Throwable $crash) {
            return ProbeOutcome::pathBroken($crash->getMessage());
        }
    }

    // The content of each harness file, or the reason it cannot be placed.
    /**
     * @return array<string, string>|string
     */
    private function harnessAt(LocalGitForge $forge, CommitId $harness): array|string
    {
        $files = [];

        foreach (self::HARNESS as $path) {
            $file = $forge->fileAt($harness, $path);

            // Because a binary file is read by its size only, so placing it would write that name instead of the harness.
            if (null !== $file->binaryBytes) {
                return sprintf('%s is a binary file of %d bytes, not a harness.', $path, $file->binaryBytes);
            }

            $files[$path] = $file->content;
        }

        return $files;
    }

    // Main's install only when the commit carries main's lock file and manifest unchanged, because a head that edits its manifest, or a pair without a lock file that Composer resolves anew, can fail an install that main's own would pass.
    private function installsAsMain(LocalGitForge $forge, RunProbe $run): bool
    {
        foreach (self::INSTALL_FILES as $path) {
            $atCommit = $this->fileAt($forge, $run->at->commit, $path);

            if (null === $atCommit || $atCommit !== $this->fileAt($forge, $run->harness, $path)) {
                return false;
            }
        }

        return true;
    }

    private function fileAt(LocalGitForge $forge, CommitId $commit, string $path): ?string
    {
        try {
            return $forge->fileAt($commit, $path)->content;
        } catch (FileNotFoundAtHead) {
            return null;
        }
    }

    // Read from the snapshot's .git file before the commit's code runs, because a repository that is itself a worktree keeps its Git metadata outside its folder.
    /**
     * @return list<string>
     */
    private function hiddenFor(string $repository, string $snapshot): array
    {
        $link = (string) file_get_contents($snapshot.'/.git');

        if (1 !== preg_match('#^gitdir: (.+)$#m', $link, $match)) {
            throw new ProbeSandboxRefused(sprintf('The snapshot at %s names no Git folder.', $snapshot));
        }

        $folders = [$repository, dirname($match[1], 2), getenv('HOME'), getenv('COMPOSER_HOME'), self::INSTALL_FOLDER];

        return array_values(array_unique(array_filter(array_map(static fn (string|false $folder): string|false => is_string($folder) && '' !== $folder ? realpath($folder) : false, $folders), is_string(...))));
    }

    // A composer that cannot run is the step's fault whatever the lock; a failed install is told apart by whose lock it used.
    /**
     * @param list<string> $hidden
     */
    private function installFailureIn(string $snapshot, ProbeState $lockFailure, array $hidden): ?ProbeOutcome
    {
        $install = $this->snapshots->install($snapshot, $this->installSeconds, new ProbeSandbox($hidden, offline: false));

        return match ($install->end) {
            InstallEnd::Installed => null,
            InstallEnd::CouldNotRun => ProbeOutcome::pathBroken('composer could not run: '.$install->errorOutput),
            InstallEnd::TimedOut => $this->lockFailed($lockFailure, sprintf('composer install passed its time limit of %d seconds.', $this->installSeconds)),
            InstallEnd::Failed => $this->lockFailed($lockFailure, 'composer install failed: '.$install->errorOutput),
        };
    }

    private function lockFailed(ProbeState $lockFailure, string $reason): ProbeOutcome
    {
        return ProbeState::MainLockFailed === $lockFailure ? ProbeOutcome::mainLockFailed($reason) : ProbeOutcome::headLockFailed($reason);
    }

    /**
     * @param array<string, string> $harness
     * @param list<string>          $hidden
     */
    private function placedAndRunIn(string $snapshot, array $harness, RunProbe $run, array $hidden): ProbeOutcome
    {
        $probe = $run->probe;

        foreach ([dirname(self::HARNESS[0]), ProbeFile::FOLDER] as $folder) {
            if (!$this->snapshots->hasPlainFolder($snapshot, $folder)) {
                return ProbeOutcome::pathBroken(sprintf('The commit has a %s that is not a plain folder, so the probe cannot be placed in it.', $folder));
            }
        }

        foreach ($harness as $path => $content) {
            $this->snapshots->place($snapshot, $path, $content);
        }

        $this->snapshots->place($snapshot, $probe->path(), $probe->content);

        return $this->ranIn($snapshot, $run, $hidden);
    }

    // A probe stopped at its limit is the probe's outcome, not a crash, so its review learns it ran out of time and is charged the time it took.
    /**
     * @param list<string> $hidden
     */
    private function ranIn(string $snapshot, RunProbe $run, array $hidden): ProbeOutcome
    {
        $limit = $run->budget->limitFor($this->probeSeconds);
        $started = hrtime(true);
        $process = $this->snapshots->run([...self::OUTPUT_AND_ERRORS, PHP_BINARY, self::HARNESS[1], $run->probe->path()], $snapshot, $limit, new ProbeSandbox($hidden, offline: true));
        $seconds = (hrtime(true) - $started) / 1e9;

        if (!$process instanceof Process) {
            return ProbeOutcome::timedOut(sprintf('%s passed its time limit of %d seconds.', self::HARNESS[1], $limit), $seconds);
        }

        if (!ProbeSandbox::started($process)) {
            return ProbeOutcome::pathBroken('The probe sandbox could not start: '.ProbeSandbox::errorOutputOf($process));
        }

        return ProbeOutcome::ran((int) $process->getExitCode(), $this->tailOf($process->getOutput()), $seconds);
    }

    private function tailOf(string $output): string
    {
        return strlen($output) > self::KEPT_OUTPUT_BYTES ? '...'.substr($output, -self::KEPT_OUTPUT_BYTES) : $output;
    }
}
