<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\BootHead;

use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\BootOutcome;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FileContent;
use Intakt\Plugin\LocalGitForge\Infrastructure\CommitSnapshots;
use Intakt\Plugin\LocalGitForge\Infrastructure\InstallEnd;
use Symfony\Component\Process\Process;
use Throwable;

// Boots a commit once in a snapshot of it, with bin/instance taken from the harness commit, so the harness that judges a head is never the head's own.
final readonly class InstanceBoot
{
    private const string HARNESS = 'bin/instance';

    // bin/instance writes its status on descriptor 3 only; moved to stdout and its log to stderr, so no log line can pass for the status.
    private const array STATUS_ON_STDOUT = ['sh', '-c', 'exec "$@" 3>&1 1>&2', 'sh'];

    // Exact lines, as bin/probe accepts them, because a ready line with any other key or mode is outside the contract of bin/instance.
    private const array READY_LINES = ['{"status":"ready"}', '{"status":"ready","mode":"worker"}'];

    public function __construct(
        private int $installSeconds = 600,
        private int $bootSeconds = 180,
        private CommitSnapshots $snapshots = new CommitSnapshots(),
    ) {
    }

    // Every failure of the step itself is a crash outcome, because a boot step that throws would stop the review it only gates.
    public function of(BootAt $target, CommitId $harness): BootOutcome
    {
        try {
            $forge = $this->snapshots->forgeFor($target->source);
            $instance = $forge->fileAt($harness, self::HARNESS);

            // Because a binary file is read by its size only, so placing it would write that name instead of the harness.
            if (null !== $instance->binaryBytes) {
                return BootOutcome::crashed(sprintf('%s is a binary file of %d bytes, not a harness.', self::HARNESS, $instance->binaryBytes));
            }

            return $this->snapshots->withSnapshotOf($forge, $target->commit, fn (string $snapshot): BootOutcome => $this->bootIn($snapshot, $instance));
            // Boundary: turns any crash of the boot into a crashed outcome, so the caller records it instead of failing with it.
        } catch (Throwable $crash) {
            return BootOutcome::crashed($crash->getMessage());
        }
    }

    // The harness is placed after the install, so nothing the install writes into bin can replace it.
    private function bootIn(string $snapshot, FileContent $harness): BootOutcome
    {
        $install = $this->snapshots->install($snapshot, $this->installSeconds);

        $failed = match ($install->end) {
            InstallEnd::TimedOut => BootOutcome::failed(sprintf('composer install passed its time limit of %d seconds.', $this->installSeconds)),
            InstallEnd::CouldNotRun => BootOutcome::crashed('composer could not run: '.$install->errorOutput),
            InstallEnd::Failed => BootOutcome::failed('composer install failed: '.$install->errorOutput),
            InstallEnd::Installed => null,
        };

        if ($failed instanceof BootOutcome) {
            return $failed;
        }

        if (!$this->snapshots->hasPlainFolder($snapshot, dirname(self::HARNESS))) {
            return BootOutcome::failed('The commit has a bin that is not a plain folder, so the harness cannot be placed in it.');
        }

        $this->snapshots->place($snapshot, self::HARNESS, $harness->content);

        $boot = $this->snapshots->run([...self::STATUS_ON_STDOUT, PHP_BINARY, self::HARNESS], $snapshot, $this->bootSeconds);

        if (!$boot instanceof Process) {
            return BootOutcome::failed(sprintf('%s passed its time limit of %d seconds.', self::HARNESS, $this->bootSeconds));
        }

        return $this->outcomeOf($boot);
    }

    private function outcomeOf(Process $boot): BootOutcome
    {
        $line = trim($boot->getOutput());
        $status = json_decode($line, true);

        return match (true) {
            !is_array($status) => BootOutcome::crashed('bin/instance reported no status line.'),
            in_array($line, self::READY_LINES, true) && $boot->isSuccessful() => BootOutcome::booted(),
            null !== ($reason = $this->failureReasonOf($status)) => BootOutcome::failed($reason),
            default => BootOutcome::crashed('bin/instance reported a status line it does not define: '.$line),
        };
    }

    /**
     * @param array<mixed> $status
     */
    private function failureReasonOf(array $status): ?string
    {
        $reason = $status['reason'] ?? null;
        // Strict array comparison, so a failed line with any other key, key order or mode is outside the contract.
        $defined = [['status' => 'failed', 'reason' => $reason], ['status' => 'failed', 'mode' => 'worker', 'reason' => $reason]];

        return in_array($status, $defined, true) && is_string($reason) && '' !== trim($reason) ? $reason : null;
    }
}
