<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\RunProbe;

use Intakt\Core\Review\Contract\ProbeFile;
use Intakt\Core\Review\Contract\ProbeOutcome;
use Intakt\Core\Review\Contract\RunProbe;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FileNotFoundAtHead;
use Intakt\Plugin\LocalGitForge\Infrastructure\CommitSnapshots;
use Intakt\Plugin\LocalGitForge\Infrastructure\ComposerInstall;
use Intakt\Plugin\LocalGitForge\Infrastructure\InstallEnd;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Symfony\Component\Process\Process;
use Throwable;

// Runs one probe through the project's bin/probe in a throwaway snapshot of the commit, which bin/probe cuts off the network itself; the snapshot is removed after the run, so nothing the probe writes reaches the branch.
final readonly class ProbeRun
{
    // Both from the harness commit, because bin/probe boots the instance through bin/instance, and a head must not change the path that judges it.
    private const array HARNESS = ['bin/instance', 'bin/probe'];

    private const string LOCK = 'composer.lock';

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
        try {
            $forge = $this->snapshots->forgeFor($run->at->source);
            $harness = $this->harnessAt($forge, $run->harness);

            if (!is_array($harness)) {
                return ProbeOutcome::pathBroken($harness);
            }

            $mainsLock = $this->lockAt($forge, $run->at->commit) === $this->lockAt($forge, $run->harness);

            return $this->snapshots->withSnapshotOf($forge, $run->at->commit, fn (string $snapshot): ProbeOutcome => $this->probeIn($snapshot, $harness, $run->probe, $mainsLock));
            // Boundary: turns any failure of the probe step into a broken path, so the caller records it instead of failing with it.
        } catch (Throwable $crash) {
            return ProbeOutcome::pathBroken($crash->getMessage());
        }
    }

    /**
     * @return array<string, string>|string the content of each harness file, or why it cannot be placed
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

    // Null for a commit without a lock file, so two commits without one count as the same lock.
    private function lockAt(LocalGitForge $forge, CommitId $commit): ?string
    {
        try {
            return $forge->fileAt($commit, self::LOCK)->content;
        } catch (FileNotFoundAtHead) {
            return null;
        }
    }

    /**
     * @param array<string, string> $harness
     */
    private function probeIn(string $snapshot, array $harness, ProbeFile $probe, bool $mainsLock): ProbeOutcome
    {
        $install = $this->snapshots->install($snapshot, $this->installSeconds);

        if (InstallEnd::Installed !== $install->end) {
            return $this->installFailed($install, $mainsLock);
        }

        foreach ([dirname(self::HARNESS[0]), ProbeFile::FOLDER] as $folder) {
            if (!$this->snapshots->hasPlainFolder($snapshot, $folder)) {
                return ProbeOutcome::pathBroken(sprintf('The commit has a %s that is not a plain folder, so the probe cannot be placed in it.', $folder));
            }
        }

        foreach ($harness as $path => $content) {
            $this->snapshots->place($snapshot, $path, $content);
        }

        $this->snapshots->place($snapshot, $probe->path(), $probe->content);

        return $this->ranIn($snapshot, $probe);
    }

    // A composer that cannot run is the step's fault whatever the lock; a failed install is told apart by whose lock it used.
    private function installFailed(ComposerInstall $install, bool $mainsLock): ProbeOutcome
    {
        $reason = match ($install->end) {
            InstallEnd::TimedOut => sprintf('composer install passed its time limit of %d seconds.', $this->installSeconds),
            InstallEnd::CouldNotRun => 'composer could not run: '.$install->errorOutput,
            default => 'composer install failed: '.$install->errorOutput,
        };

        return match (true) {
            InstallEnd::CouldNotRun === $install->end => ProbeOutcome::pathBroken($reason),
            $mainsLock => ProbeOutcome::mainLockFailed($reason),
            default => ProbeOutcome::headLockFailed($reason),
        };
    }

    private function ranIn(string $snapshot, ProbeFile $probe): ProbeOutcome
    {
        $run = $this->snapshots->run([...self::OUTPUT_AND_ERRORS, PHP_BINARY, self::HARNESS[1], $probe->path()], $snapshot, $this->probeSeconds);

        if (!$run instanceof Process) {
            return ProbeOutcome::pathBroken(sprintf('%s passed its time limit of %d seconds.', self::HARNESS[1], $this->probeSeconds));
        }

        return ProbeOutcome::ran((int) $run->getExitCode(), $this->tailOf($run->getOutput()));
    }

    private function tailOf(string $output): string
    {
        return strlen($output) > self::KEPT_OUTPUT_BYTES ? '...'.substr($output, -self::KEPT_OUTPUT_BYTES) : $output;
    }
}
