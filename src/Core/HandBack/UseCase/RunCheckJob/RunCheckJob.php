<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\UseCase\RunCheckJob;

use DateTimeImmutable;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\HandBack\Contract\CheckJob;
use Intakt\Core\HandBack\Contract\CheckJobNotRecorded;
use Intakt\Core\HandBack\Contract\CheckJobOutcome;
use Intakt\Core\HandBack\Contract\CheckJobs;
use Intakt\Core\HandBack\Contract\CheckVerdict;
use Intakt\Core\HandBack\Contract\HandBackBranchRefused;
use Intakt\Core\HandBack\Contract\HandBackNotChecked;
use Intakt\Core\HandBack\Contract\HeadCheckResult;
use Intakt\Core\HandBack\Contract\PassedGates;
use Intakt\Core\HandBack\Contract\RefusedHandBack;
use Intakt\Core\HandBack\Domain\CheckResultLine;
use Intakt\Core\HandBack\Infrastructure\StoredCheckResults;
use Intakt\Core\HandBack\UseCase\CheckHandBack\CheckHandBack;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobCommand;
use Intakt\Core\Job\Contract\JobEgress;
use Intakt\Core\Job\Contract\JobEventNotRecorded;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Job\Contract\JobLimits;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobOutputRefused;
use Intakt\Core\Job\Contract\JobRefused;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Plugin\Gate\Contract\Gate;
use NoDiscard;
use Override;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

final readonly class RunCheckJob implements CheckJobs
{
    public const string MIRROR = '/input/mirror';

    public const string BUNDLE = '/input/handback.bundle';

    public const string DEPENDENCIES = '/input/dependencies';

    public const string RESULT = 'check-result';

    public const string LOG = 'check.log';

    private const string STEP = 'check-step';

    private const string STEP_OFFSET = '/\A(?:0|[1-9]\d{0,17})\n\z/D';

    // Room for a fresh dependency install and a whole project check, which a build's limits would not leave.
    private const int MEMORY_BYTES = 4 * 1024 ** 3;

    private const float CPUS = 2.0;

    private const int SECONDS = 1800;

    // Exactly what docker/job/check.sh writes, so anything else the code under test leaves there fails the check.
    private const string WELL_FORMED = '/\A(?:passed|not-applied|conflicts-with-main|not-merged|failed ([1-9]\d{0,2}))\n\z/D';

    public function __construct(
        private CheckHandBack $handBacks,
        private LostContentCheck $lostContent,
        private CheckDependencies $dependencies,
        private JobRunner $jobs,
        private Gate $gate,
        private Filesystem $filesystem,
        // Monotonic, so a wall clock set back or forward during the job never changes its seconds.
        #[Autowire(service: MonotonicClock::class)]
        private ClockInterface $clock,
        private StoredCheckResults $results,
        #[Autowire('%kernel.project_dir%/docker/job/check.sh')]
        private string $checkScript,
    ) {
    }

    /**
     * @throws HandBackBranchRefused
     * @throws HandBackNotChecked
     * @throws RepositoryAttributesRefused
     * @throws JobRefused
     * @throws DockerEngineFailed
     * @throws JobEventNotRecorded
     * @throws CheckJobNotRecorded
     */
    #[Override]
    #[NoDiscard]
    public function run(CheckJob $job): CheckJobOutcome|RefusedHandBack
    {
        $accepted = $this->handBacks->check($job->handBack);

        if ($accepted instanceof RefusedHandBack) {
            return $accepted;
        }

        $repository = $this->absolute($job->handBack->repository);
        $lost = $this->lostContent->of($repository, $accepted->head, [...$job->namedByThePlan]);

        if ([] !== $lost) {
            return new CheckJobOutcome(CheckVerdict::LostContent, lostContent: $lost);
        }

        $dependencies = $this->dependencies->leaseFor($job, $repository, $accepted->head);

        // Held until the job is gone, because a released pin lets an eviction remove the mounted snapshot.
        try {
            $spec = new JobSpec(
                new JobId('check-'.substr($accepted->head, 0, 40)),
                $job->image,
                $this->commandOf($job, $dependencies),
                $this->inputsOf($job, $repository, $dependencies),
                new JobLimits(self::MEMORY_BYTES, self::CPUS, self::SECONDS),
                $this->egress(),
            );

            $started = $this->clock->now();
            $result = $this->ranJob($spec, $started);
            $microseconds = $this->microsecondsSince($started);
            $outcome = $this->outcomeOf($result, intdiv($microseconds, 1_000_000));
            $this->results->record($accepted->head, $this->resultOf($outcome, $this->lastStepOf($result, $outcome->log), intdiv($microseconds, 1_000)));

            return $outcome;
        } finally {
            $dependencies?->release();
        }
    }

    private function absolute(string $path): string
    {
        // The hand-back check found both, so a path that no longer resolves was removed under it.
        $absolute = realpath($path);

        if (false === $absolute) {
            throw HandBackNotChecked::in($path, 'it is gone');
        }

        return $absolute;
    }

    private function commandOf(CheckJob $job, ?CheckSnapshot $dependencies): JobCommand
    {
        $script = $this->filesystem->readFile($this->checkScript);
        $options = [];

        if ($dependencies instanceof CheckSnapshot) {
            // The script probes the platform again and swaps the install for the generate step only once it copied the snapshot, so a check that cannot use it still installs.
            $options = [
                '--dependencies',
                self::DEPENDENCIES,
                $dependencies->platform,
                $dependencies->step->platformProbe,
                $dependencies->step->checkInstall,
                $dependencies->step->generate,
                ...$dependencies->lockFileArguments(),
            ];
        }

        return new JobCommand(...['/bin/sh', '-c', $script, 'intakt-check', self::MIRROR, self::BUNDLE, $job->handBack->branch, ...$options, '--', ...$this->gate->checkSteps($job->configuredCommand)]);
    }

    /**
     * @return list<JobInput>
     */
    private function inputsOf(CheckJob $job, string $repository, ?CheckSnapshot $dependencies): array
    {
        $inputs = [new JobInput($repository, self::MIRROR), new JobInput($this->absolute($job->handBack->bundle), self::BUNDLE)];

        if ($dependencies instanceof CheckSnapshot) {
            $inputs[] = new JobInput($dependencies->lease->folder, self::DEPENDENCIES);
        }

        return $inputs;
    }

    private function egress(): JobEgress
    {
        $hosts = $this->gate->registryHosts();

        return $hosts->isEmpty() ? JobEgress::none() : JobEgress::to($hosts);
    }

    private function ranJob(JobSpec $spec, DateTimeImmutable $started): ?JobResult
    {
        try {
            return $this->jobs->run($spec);
        } catch (JobOutputRefused) {
            // No result, because the job wrote what the runner refuses to read, which says nothing for the change.
            return null;
        } catch (JobEventNotRecorded $failure) {
            if (!$failure->afterTheJobEnded()) {
                throw $failure;
            }

            throw CheckJobNotRecorded::after($this->secondsSince($started), $failure);
        }
    }

    // Both moments in whole microseconds and rounded down once, so rounding each moment to its second never adds a second the job did not run.
    private function secondsSince(DateTimeImmutable $started): int
    {
        return intdiv($this->microsecondsSince($started), 1_000_000);
    }

    private function microsecondsSince(DateTimeImmutable $started): int
    {
        return max(0, $this->microsecondsOf($this->clock->now()) - $this->microsecondsOf($started));
    }

    private function microsecondsOf(DateTimeImmutable $moment): int
    {
        return $moment->getTimestamp() * 1_000_000 + (int) $moment->format('u');
    }

    private function outcomeOf(?JobResult $result, int $seconds): CheckJobOutcome
    {
        if (!$result instanceof JobResult) {
            return new CheckJobOutcome(CheckVerdict::NoResult, jobSeconds: $seconds);
        }

        $log = $result->output->contents(self::LOG) ?? '';

        return match ($result->end->cause) {
            JobCause::MemoryKilled => new CheckJobOutcome(
                CheckVerdict::MemoryKilled,
                log: $log,
                jobSeconds: $seconds,
            ),
            JobCause::TimedOut => new CheckJobOutcome(
                CheckVerdict::TimedOut,
                log: $log,
                jobSeconds: $seconds,
            ),
            // The container's own exit code is not read, because the result leaves the job through its output directory only.
            JobCause::Exited => $this->reported($result->output, $log, $seconds),
        };
    }

    private function reported(JobOutput $output, string $log, int $seconds): CheckJobOutcome
    {
        $result = $output->contents(self::RESULT) ?? '';

        if (1 !== preg_match(self::WELL_FORMED, $result, $match)) {
            return new CheckJobOutcome(
                CheckVerdict::NoResult,
                log: $log,
                jobSeconds: $seconds,
            );
        }

        if (isset($match[1])) {
            return new CheckJobOutcome(
                CheckVerdict::Failed,
                (int) $match[1],
                log: $log,
                jobSeconds: $seconds,
            );
        }

        return new CheckJobOutcome(
            CheckVerdict::from(trim($result)),
            log: $log,
            jobSeconds: $seconds,
        );
    }

    // Only the output of the step that ran last, from the offset the check script writes before it starts the step, so a result line of an earlier step never stands for a last step that printed none.
    private function lastStepOf(?JobResult $result, string $log): ?string
    {
        $offset = $result?->output->contents(self::STEP) ?? '';

        if (1 !== preg_match(self::STEP_OFFSET, $offset) || (int) $offset > strlen($log)) {
            return null;
        }

        return substr($log, (int) $offset);
    }

    // No gates and no count for a check that left no result, because its step start may be one an unmeasured later step could not remove; a killed check keeps its last step's line.
    private function resultOf(CheckJobOutcome $outcome, ?string $lastStep, int $milliseconds): HeadCheckResult
    {
        $line = null === $lastStep || CheckVerdict::NoResult === $outcome->verdict ? null : CheckResultLine::in($lastStep);

        return new HeadCheckResult($outcome->verdict, $milliseconds, $line instanceof CheckResultLine ? new PassedGates(...$line->passedGates) : null, $line?->testCount);
    }
}
