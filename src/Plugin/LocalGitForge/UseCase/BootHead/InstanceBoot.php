<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\BootHead;

use Intakt\Core\Job\Contract\EgressHosts;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobCommand;
use Intakt\Core\Job\Contract\JobEgress;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Job\Contract\JobLimits;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\BootOutcome;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadNotFetched;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser;
use Intakt\Plugin\LocalGitForge\Infrastructure\PullRequestHeadFetch;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

// Boots a commit once in a job container from a snapshot of it, with bin/instance taken from the harness commit, so the harness that judges a head is never the head's own, and the commit's code never runs beside the install's home, keys and database.
final readonly class InstanceBoot
{
    private const string HARNESS = 'bin/instance';
    private const string SNAPSHOT = '/input/snapshot';
    private const string HARNESS_INPUT = '/input/instance';

    // The registries Composer reads and downloads from, because the commit's install needs nothing else.
    private const array REGISTRY_HOSTS = ['repo.packagist.org', 'packagist.org', 'api.github.com', 'codeload.github.com', 'github.com'];

    private const int MEMORY_BYTES = 4 * 1024 ** 3;
    private const float CPUS = 2.0;
    // Past both step limits, so the steps' own limits name the step that ran over and this one only ends a job whose script hangs.
    private const int GRACE_SECONDS = 60;

    // Exact lines, as bin/probe accepts them, because a ready line with any other key or mode is outside the contract of bin/instance.
    private const array READY_LINES = ['{"status":"ready"}', '{"status":"ready","mode":"worker"}'];

    public function __construct(
        // Not gated on INTAKT_CONTAINER_ENGINE, because that only moves reviews into jobs, while a project that names a review job image has chosen jobs for its heads and a boot has nowhere else to run.
        private JobRunner $jobs,
        private Filesystem $filesystem,
        #[Autowire('%kernel.project_dir%/docker/job/boot.sh')]
        private string $script,
        // Under the project folder like the jobs' output directories and review clones, because the engine resolves a mount's source on its own host, where the install's temporary directory may not exist.
        #[Autowire('%kernel.project_dir%/var/boot-inputs')]
        private string $inputs,
        private int $installSeconds = 600,
        private int $bootSeconds = 180,
        // Optional, because only the pull request of a GitHub watch is fetched; main and a local branch are read as they are.
        private ?PullRequestHeadFetch $fetch = null,
    ) {
    }

    // Every failure of the step itself is a crash outcome, because a boot step that throws would stop the review it only gates; only a head the clone cannot fetch yet is thrown, as the wait for it.
    /**
     * @throws ForgeReadFailed
     */
    public function of(BootAt $target, CommitId $harness): BootOutcome
    {
        try {
            $image = $target->image;
            $forge = $this->forgeFor($target->source);
            $instance = $forge->fileAt($harness, self::HARNESS);

            // Before the snapshot, so a trusted head the clone does not hold yet boots after the fetch.
            if ($target->change instanceof ChangeId) {
                $forge->bringHeadIn($target->change, $target->commit);
            }

            // Because a binary file is read by its size only, so placing it would write that name instead of the harness.
            if (null !== $instance->binaryBytes) {
                return BootOutcome::crashed(sprintf('%s is a binary file of %d bytes, not a harness.', self::HARNESS, $instance->binaryBytes));
            }

            return $forge->withSnapshotOf(
                $target->commit,
                fn (string $snapshot): BootOutcome => $this->bootIn($image, $snapshot, $instance->content),
            );
            // Boundary: turns any crash of the boot into a crashed outcome, so the caller records it instead of failing with it; a head still missing goes up as the wait for it, because a crash lets the gate start the round, and a later fetch would then review a trusted head unbooted.
        } catch (Throwable $crash) {
            if ($crash instanceof ForgeReadFailed && $crash->getPrevious() instanceof HeadNotFetched) {
                throw $crash;
            }

            return BootOutcome::crashed($crash->getMessage());
        }
    }

    private function forgeFor(ChangeSource $source): LocalGitForge
    {
        return new LocalGitForge(LocalRepository::existingAt($source->repository, $source->base), new NameStatusParser(), fetch: $this->fetch);
    }

    // The forge's snapshot lives in the temporary directory, so it is copied with the harness into a folder of its own under the project folder, removed after the job whatever its outcome.
    private function bootIn(string $image, string $snapshot, string $harness): BootOutcome
    {
        $id = new JobId('boot-'.bin2hex(random_bytes(8)));
        $folder = $this->inputs.'/'.$id->value;

        try {
            $this->filesystem->mkdir($folder, 0o700);
            $this->filesystem->mirror($snapshot, $folder.'/snapshot');
            $this->filesystem->dumpFile($folder.'/instance', $harness);
            $result = $this->jobs->run($this->specOf($id, $image, $folder));
        } finally {
            $this->filesystem->remove($folder);
        }

        return $this->outcomeOf($result);
    }

    private function specOf(JobId $id, string $image, string $folder): JobSpec
    {
        $command = new JobCommand('/bin/sh', '-c', $this->filesystem->readFile($this->script), 'intakt-boot', self::SNAPSHOT, self::HARNESS_INPUT, (string) $this->installSeconds, (string) $this->bootSeconds);

        return new JobSpec(
            $id,
            $image,
            $command,
            [new JobInput((string) realpath($folder.'/snapshot'), self::SNAPSHOT), new JobInput((string) realpath($folder.'/instance'), self::HARNESS_INPUT)],
            new JobLimits(self::MEMORY_BYTES, self::CPUS, $this->installSeconds + $this->bootSeconds + self::GRACE_SECONDS),
            JobEgress::to(new EgressHosts(...self::REGISTRY_HOSTS)),
        );
    }

    private function outcomeOf(JobResult $result): BootOutcome
    {
        // A job past its limit or killed for memory is the head's failure, so a head that hangs or exhausts memory cannot switch the gate off with a crash.
        if (JobCause::Exited !== $result->end->cause) {
            return BootOutcome::failed(sprintf('The boot job ended with %s.', $result->end->cause->value));
        }

        $log = trim($result->output->contents('install.log') ?? '');

        return match ($step = BootStep::tryFrom($result->end->exitCode)) {
            BootStep::InstallTimedOut => BootOutcome::failed(sprintf('composer install passed its time limit of %d seconds.', $this->installSeconds)),
            BootStep::InstallCouldNotRun => BootOutcome::crashed('composer could not run: '.$log),
            BootStep::InstallFailed => $this->failedInstall($log),
            BootStep::BinNotPlain => BootOutcome::failed('The commit has a bin that is not a plain folder, so the harness cannot be placed in it.'),
            BootStep::BootTimedOut => BootOutcome::failed(sprintf('%s passed its time limit of %d seconds.', self::HARNESS, $this->bootSeconds)),
            BootStep::HarnessExitedZero, BootStep::HarnessExitedNonZero => $this->statusOf($result, $step),
            BootStep::NotPrepared => BootOutcome::crashed('The boot job could not place the snapshot or the harness in its work area.'),
            BootStep::OutputNotCleared => BootOutcome::crashed('The boot job could not clear its output directory of what the commit wrote there.'),
            BootStep::StartCheckFailed => BootOutcome::crashed('The boot job\'s start check failed, so the commit was not installed.'),
            null => BootOutcome::crashed(sprintf('The boot job exited with %d, which is no step of its script.', $result->end->exitCode)),
        };
    }

    // Failed either way, because the commit's code can write the log, so its text may mark the failure for a retry but never make it a crash, which lets the review start.
    private function failedInstall(string $log): BootOutcome
    {
        $reason = 'composer install failed: '.$log;

        return RefusedDownload::endedInstall($log, self::REGISTRY_HOSTS) ? BootOutcome::failedDownload($reason) : BootOutcome::failed($reason);
    }

    private function statusOf(JobResult $result, BootStep $step): BootOutcome
    {
        $line = trim($result->output->contents('boot-status') ?? '');
        $status = json_decode($line, true);
        $reason = is_array($status) ? $this->failureReasonOf($status) : null;

        // The step alone decides a harness that exited with an error, because the commit's code can write the status file and so must never turn a failure into a crash, which lets the review start; the line only names the reason.
        if (BootStep::HarnessExitedNonZero === $step) {
            return BootOutcome::failed($reason ?? ('' === $line ? 'bin/instance exited with an error and reported no status line.' : 'bin/instance exited with an error; its status line: '.$line));
        }

        return match (true) {
            !is_array($status) => BootOutcome::crashed('bin/instance reported no status line.'),
            in_array($line, self::READY_LINES, true) => BootOutcome::booted(),
            null !== $reason => BootOutcome::failed($reason),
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
