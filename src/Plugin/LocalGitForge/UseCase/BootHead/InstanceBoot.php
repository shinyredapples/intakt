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
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser;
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
        private JobRunner $jobs,
        private Filesystem $filesystem,
        #[Autowire('%env(INTAKT_BOOT_JOB_IMAGE)%')]
        private string $image,
        #[Autowire('%kernel.project_dir%/docker/job/boot.sh')]
        private string $script,
        // Under the project folder like the jobs' output directories, because the engine mounts host paths.
        #[Autowire('%kernel.project_dir%/var/prompts')]
        private string $harnessFolder,
        private int $installSeconds = 600,
        private int $bootSeconds = 180,
    ) {
    }

    // Every failure of the step itself is a crash outcome, because a boot step that throws would stop the review it only gates.
    public function of(BootAt $target, CommitId $harness): BootOutcome
    {
        if ('' === $this->image) {
            return BootOutcome::crashed('No boot job image is set (INTAKT_BOOT_JOB_IMAGE), so the head cannot boot in a job container.');
        }

        try {
            $forge = $this->forgeFor($target->source);
            $instance = $forge->fileAt($harness, self::HARNESS);

            // Because a binary file is read by its size only, so placing it would write that name instead of the harness.
            if (null !== $instance->binaryBytes) {
                return BootOutcome::crashed(sprintf('%s is a binary file of %d bytes, not a harness.', self::HARNESS, $instance->binaryBytes));
            }

            return $forge->withSnapshotOf(
                $target->commit,
                fn (string $snapshot): BootOutcome => $this->bootIn($snapshot, $instance->content, $target->commit),
            );
            // Boundary: turns any crash of the boot into a crashed outcome, so the caller records it instead of failing with it.
        } catch (Throwable $crash) {
            return BootOutcome::crashed($crash->getMessage());
        }
    }

    private function forgeFor(ChangeSource $source): LocalGitForge
    {
        return new LocalGitForge(LocalRepository::existingAt($source->repository, $source->base), new NameStatusParser());
    }

    private function bootIn(string $snapshot, string $harness, CommitId $commit): BootOutcome
    {
        $id = new JobId(sprintf('boot-%s-%s', substr($commit->hash, 0, 12), bin2hex(random_bytes(4))));
        $file = $this->harnessFolder.'/'.$id->value.'-instance';
        $this->filesystem->dumpFile($file, $harness);

        try {
            $result = $this->jobs->run($this->specOf($id, $snapshot, $file));
        } finally {
            $this->filesystem->remove($file);
        }

        return $this->outcomeOf($result);
    }

    private function specOf(JobId $id, string $snapshot, string $harnessFile): JobSpec
    {
        $command = new JobCommand('/bin/sh', '-c', $this->filesystem->readFile($this->script), 'intakt-boot', self::SNAPSHOT, self::HARNESS_INPUT, (string) $this->installSeconds, (string) $this->bootSeconds);

        return new JobSpec(
            $id,
            $this->image,
            $command,
            [new JobInput((string) realpath($snapshot), self::SNAPSHOT), new JobInput((string) realpath($harnessFile), self::HARNESS_INPUT)],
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

        return match ($result->output->contents('boot-result')) {
            "install-timed-out\n" => BootOutcome::failed(sprintf('composer install passed its time limit of %d seconds.', $this->installSeconds)),
            "install-could-not-run\n" => BootOutcome::crashed('composer could not run: '.$log),
            "install-failed\n" => BootOutcome::failed('composer install failed: '.$log),
            "bin-not-plain\n" => BootOutcome::failed('The commit has a bin that is not a plain folder, so the harness cannot be placed in it.'),
            "boot-timed-out\n" => BootOutcome::failed(sprintf('%s passed its time limit of %d seconds.', self::HARNESS, $this->bootSeconds)),
            "booted-run\n" => $this->statusOf($result),
            default => BootOutcome::crashed('The boot job reported no result.'),
        };
    }

    private function statusOf(JobResult $result): BootOutcome
    {
        $line = trim($result->output->contents('boot-status') ?? '');
        $status = json_decode($line, true);
        $exited = "0\n" === $result->output->contents('boot-exit');

        return match (true) {
            !is_array($status) => BootOutcome::crashed('bin/instance reported no status line.'),
            in_array($line, self::READY_LINES, true) && $exited => BootOutcome::booted(),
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
