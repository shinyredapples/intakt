<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\UseCase\RunCheckJob;

use DateTimeImmutable;
use Intakt\Core\HandBack\Contract\CheckJobNotRecorded;
use Intakt\Core\HandBack\Contract\CheckJobOutcome;
use Intakt\Core\HandBack\Contract\CheckVerdict;
use Intakt\Core\HandBack\Contract\HandBackNotChecked;
use Intakt\Core\HandBack\Contract\HeadCheckResult;
use Intakt\Core\HandBack\Contract\PassedGates;
use Intakt\Core\HandBack\Domain\CheckResultLine;
use Intakt\Core\HandBack\Infrastructure\GatesCacheLease;
use Intakt\Core\HandBack\Infrastructure\StoredCheckResults;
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
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

// The check job itself, shared by the check of a hand-back and the check of main, so both have the same limits, network and result reading.
final readonly class CheckHeadInJob
{
    public const string MIRROR = '/input/mirror';

    public const string DEPENDENCIES = '/input/dependencies';

    public const string GATES_CACHE = '/input/gates-cache';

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
        private CheckDependencies $dependencies,
        private CheckGatesCache $gatesCache,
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
     * @throws HandBackNotChecked
     * @throws JobRefused
     * @throws DockerEngineFailed
     * @throws JobEventNotRecorded
     * @throws CheckJobNotRecorded
     */
    #[NoDiscard]
    public function run(CheckedHead $head): CheckJobOutcome
    {
        $dependencies = $this->dependencies->leaseFor($head);

        // Held until the job is gone, because a released pin lets an eviction remove the mounted snapshot.
        try {
            return $this->checked($head, $dependencies);
        } finally {
            $dependencies?->release();
        }
    }

    /**
     * @throws JobRefused
     * @throws DockerEngineFailed
     * @throws JobEventNotRecorded
     * @throws CheckJobNotRecorded
     */
    private function checked(CheckedHead $head, ?CheckSnapshot $dependencies): CheckJobOutcome
    {
        $cache = $this->gatesCache->runFor($head, $dependencies);

        if (!$cache instanceof GatesCacheRun) {
            return $this->checkedWith($head, $dependencies, null);
        }

        try {
            return $this->checkedWith($head, $dependencies, $cache);
        } catch (DockerEngineFailed $failure) {
            if (!$failure->refusedTheContainer()) {
                throw $failure;
            }

            $this->gatesCache->warnRefused($cache, $failure);
        } finally {
            // Only once the job is gone, because it mounts the leased entry and fills the folder.
            $this->gatesCache->discard($cache);
        }

        // Once more without the cache's folders, because an engine that cannot see them on its own host must cost the warm start and not the check.
        return $this->checkedWith($head, $dependencies, null);
    }

    /**
     * @throws JobRefused
     * @throws DockerEngineFailed
     * @throws JobEventNotRecorded
     * @throws CheckJobNotRecorded
     */
    private function checkedWith(CheckedHead $head, ?CheckSnapshot $dependencies, ?GatesCacheRun $cache): CheckJobOutcome
    {
        $spec = new JobSpec(
            new JobId('check-'.substr($head->commit, 0, 40)),
            $head->image,
            $this->commandOf($head, $dependencies, $cache),
            $this->inputsOf($head, $dependencies, $cache),
            new JobLimits(self::MEMORY_BYTES, self::CPUS, self::SECONDS),
            $this->egress(),
            $cache?->folder,
        );

        $started = $this->clock->now();
        $result = $this->ranJob($spec, $started);
        $microseconds = $this->microsecondsSince($started);
        $outcome = $this->outcomeOf($result, intdiv($microseconds, 1_000_000));
        $lastStep = $this->lastStepOf($result, $outcome->log);

        // No result of a check that only fills the cache, because a "passed" there would claim the whole check for main's commit.
        if (!$this->gatesCache->isOnlyFilledBy($head)) {
            $this->results->record($head->commit, $this->resultOf($outcome, $lastStep, intdiv($microseconds, 1_000)));
        }

        // Main's own head only, because later checks run what the store holds and nobody approved a pull request's yet.
        if ($cache instanceof GatesCacheRun && $head->isMain()) {
            $this->gatesCache->save($cache, $result, $lastStep);
        }

        return $outcome;
    }

    private function commandOf(CheckedHead $head, ?CheckSnapshot $dependencies, ?GatesCacheRun $cache): JobCommand
    {
        $script = $this->filesystem->readFile($this->checkScript);
        $options = $this->gatesCache->scriptArguments($head, $cache);

        if ($dependencies instanceof CheckSnapshot) {
            // The script probes the platform again and swaps the install for the generate step only once it copied the snapshot, so a check that cannot use it still installs.
            $options = [
                ...$options,
                '--dependencies',
                self::DEPENDENCIES,
                $dependencies->platform,
                $dependencies->step->platformProbe,
                $dependencies->step->checkInstall,
                $dependencies->step->generate,
                ...$dependencies->lockFileArguments(),
            ];
        }

        return new JobCommand(...['/bin/sh', '-c', $script, 'intakt-check', self::MIRROR, ...$head->source, ...$options, '--', ...$this->gatesCache->stepsOf($head)]);
    }

    /**
     * @return list<JobInput>
     */
    private function inputsOf(CheckedHead $head, ?CheckSnapshot $dependencies, ?GatesCacheRun $cache): array
    {
        $inputs = [new JobInput($head->repository, self::MIRROR), ...$head->inputs];

        if ($cache?->lease instanceof GatesCacheLease) {
            $inputs[] = new JobInput($cache->lease->folder, self::GATES_CACHE);
        }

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
