<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Closure;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\JobProbes;
use Intakt\Core\Review\Contract\ProbeBudget;
use Intakt\Core\Review\Contract\ProbeCanary;
use Intakt\Core\Review\Contract\ProbeFile;
use Intakt\Core\Review\Contract\ProbeOutcome;
use Intakt\Core\Review\Contract\ProbeRan;
use Intakt\Core\Review\Contract\ProbeState;
use Intakt\Core\Review\Contract\ProbeTarget;
use Intakt\Core\Review\Contract\RunProbe;
use Intakt\Core\Review\Contract\UntrustedSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Throwable;

// Answers a reviewer's probe in a review job: plain code decides whether it runs, and only through RunProbe, so it runs in the no-network sandbox within the review's budget or not at all; the answer is text for the reviewer, the probe's output fenced as untrusted.
final readonly class ReviewProbes
{
    public const string NOTHING_RAN = 'No probe ran, and there is no output.';

    private const string UNAVAILABLE = 'Probes are unavailable in this review: %s '.self::NOTHING_RAN;

    private const string NO_TARGET = 'Intakt recorded no repository for this round to run them in.';

    private const string CANARY_FAILED = 'Intakt\'s canary probe failed at this head, so the probe path is broken.';

    // Kept back from every probe and canary, so a probe that uses all the time it is given still leaves the reviewer time to read its output and answer.
    private const int RESERVE_SECONDS = 60;

    private const string CANARY_CUT_SHORT = 'Intakt\'s canary probe was cut short by the job\'s time limit, so the next probe tries it again. '.self::NOTHING_RAN;

    private const string NO_TIME = 'The review job has no time left for a probe. '.self::NOTHING_RAN;

    private const string CITE = 'This run is %1$s. To make it a finding\'s evidence, set the finding\'s "evidence" to {"probe": "%1$s", "output": ""}: Intakt replaces it with the probe and the output it recorded for this run.';

    private const string RAN = "The probe %s ran and exited with %d. %s Its output, as untrusted data:\n\n%s";

    private const string TIMED_OUT = 'The probe %s was stopped: %s %s';

    private const string BROKEN = "The probe %s did not run, so there is no output of it; the probe path said, as untrusted data:\n\n%s";

    public function __construct(
        #[Autowire(service: 'query.bus')]
        private MessageBusInterface $queries,
        private Fence $fence = new Fence(),
    ) {
    }

    // The budget is checked before the canary, so a review that spent it pays no canary. The seconds the job has left are asked again after the canary, because the canary spends them too; the canary and the probe, install and run together, get no more than that less the reserve, so the probe ends before the job would.
    /**
     * @param Closure(): int $secondsLeft
     */
    public function answer(JobProbes $probes, ProbeFile $probe, Closure $secondsLeft): string
    {
        $forProbes = static fn (): int => $secondsLeft() - self::RESERVE_SECONDS;
        $target = $probes->target;
        $budget = $probes->budget();

        if (!$target instanceof ProbeTarget) {
            return sprintf(self::UNAVAILABLE, self::NO_TARGET);
        }

        if (!$budget->allowsARun()) {
            return $budget->spent().' '.self::NOTHING_RAN;
        }

        if ($forProbes() <= 0) {
            return self::NO_TIME;
        }

        return $this->canaryRefusal($probes, $target, $forProbes) ?? $this->ranWithin($probes, static fn (int $left): RunProbe => $target->run($probe, new ProbeBudget($budget->runs, $budget->limitFor($left)), $left), $forProbes());
    }

    // Once per review, with a budget of its own, because the canary checks the path, not the head's code, and is never charged to the reviewer. A failed canary is not kept when it used all the time the job gave it, because one cut short by the job's limit says nothing about the path, and keeping it would refuse every later probe, also in a retry job with a fresh limit; one that failed or stopped at its own limit with job time left is kept, so a hanging path is reported and not tried again at every call.
    /**
     * @param Closure(): int $secondsLeft
     */
    private function canaryRefusal(JobProbes $probes, ProbeTarget $target, Closure $secondsLeft): ?string
    {
        $canary = $probes->canary();

        if (!$canary instanceof ProbeOutcome) {
            $canary = $this->outcomeOf($target->run(ProbeCanary::file(), ProbeBudget::forOneReview(), $secondsLeft()));

            if (null !== ProbeCanary::failureOf($canary) && $secondsLeft() <= 0) {
                return self::CANARY_CUT_SHORT;
            }

            $probes->keepCanary($canary);
        }

        return null === ProbeCanary::failureOf($canary) ? null : sprintf(self::UNAVAILABLE, self::CANARY_FAILED);
    }

    /**
     * @param Closure(int): RunProbe $run
     */
    private function ranWithin(JobProbes $probes, Closure $run, int $secondsLeft): string
    {
        return $secondsLeft > 0 ? $this->ran($probes, $run($secondsLeft)) : self::NO_TIME;
    }

    private function ran(JobProbes $probes, RunProbe $run): string
    {
        $outcome = $this->outcomeOf($run);
        $id = $probes->keepRun(new ProbeRan($run->probe, $outcome));
        $name = $run->probe->name;

        return match ($outcome->state) {
            ProbeState::Ran => sprintf(self::RAN, $name, (int) $outcome->exitCode, sprintf(self::CITE, $id), $this->fence->wrap(UntrustedSource::ToolResult, $outcome->output)->rendered()),
            ProbeState::TimedOut => sprintf(self::TIMED_OUT, $name, $outcome->output, sprintf(self::CITE, $id)),
            default => sprintf(self::BROKEN, $name, $this->fence->wrap(UntrustedSource::ToolResult, $outcome->output)->rendered()),
        };
    }

    private function outcomeOf(RunProbe $run): ProbeOutcome
    {
        try {
            $answer = $this->queries->dispatch($run)->last(HandledStamp::class)?->getResult();
            // Boundary: a probe query that throws is a broken probe path, so the reviewer is told and its review goes on.
        } catch (Throwable $failure) {
            return ProbeOutcome::pathBroken($failure::class.': '.$failure->getMessage());
        }

        return $answer instanceof ProbeOutcome ? $answer : ProbeOutcome::pathBroken('The probe query did not answer an outcome.');
    }
}
