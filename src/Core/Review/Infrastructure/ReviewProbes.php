<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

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
    private const string UNAVAILABLE = 'Probes are unavailable in this review: %s No probe ran, and there is no output.';

    private const string NO_TARGET = 'Intakt recorded no repository for this round to run them in.';

    private const string CANARY_FAILED = 'Intakt\'s canary probe failed at this head, so the probe path is broken.';

    private const string SPENT = 'The review\'s probe budget is spent (%d runs and %d seconds left). No probe ran, and there is no output.';

    private const string NO_TIME = 'The review job has no time left for a probe. No probe ran, and there is no output.';

    private const string CITE = 'To make it a finding\'s evidence, set the finding\'s "evidence" to {"probe": "%s", "output": ""}: Intakt replaces it with the probe and the output it recorded.';

    private const string RAN = "The probe %s ran and exited with %d. %s Its output, as untrusted data:\n\n%s";

    private const string TIMED_OUT = 'The probe %s was stopped: %s %s';

    private const string BROKEN = "The probe %s did not run, so there is no output of it; the probe path said, as untrusted data:\n\n%s";

    public function __construct(
        #[Autowire(service: 'query.bus')]
        private MessageBusInterface $queries,
        private Fence $fence = new Fence(),
    ) {
    }

    // The budget is checked before the canary, so a review that spent it pays no canary; the probe gets no more seconds than the job has left, so its own run ends when the job would.
    public function answer(JobProbes $probes, ProbeFile $probe, int $secondsLeft): string
    {
        $target = $probes->target;
        $budget = $probes->budget();

        return match (true) {
            !$target instanceof ProbeTarget => sprintf(self::UNAVAILABLE, self::NO_TARGET),
            !$budget->allowsARun() => sprintf(self::SPENT, $budget->runs, $budget->seconds),
            $secondsLeft <= 0 => self::NO_TIME,
            !$this->canaryPassed($probes, $target) => sprintf(self::UNAVAILABLE, self::CANARY_FAILED),
            default => $this->ran($probes, $target->run($probe, new ProbeBudget($budget->runs, min($budget->seconds, $secondsLeft)))),
        };
    }

    // Once per review, with a budget of its own, because the canary checks the path, not the head's code, and is never charged to the reviewer.
    private function canaryPassed(JobProbes $probes, ProbeTarget $target): bool
    {
        $canary = $probes->canary();

        if (!$canary instanceof ProbeOutcome) {
            $canary = $this->outcomeOf($target->run(ProbeCanary::file(), ProbeBudget::forOneReview()));
            $probes->keepCanary($canary);
        }

        return null === ProbeCanary::failureOf($canary);
    }

    private function ran(JobProbes $probes, RunProbe $run): string
    {
        $outcome = $this->outcomeOf($run);
        $probes->keepRun(new ProbeRan($run->probe, $outcome));
        $name = $run->probe->name;

        return match ($outcome->state) {
            ProbeState::Ran => sprintf(self::RAN, $name, (int) $outcome->exitCode, sprintf(self::CITE, $name), $this->fence->wrap(UntrustedSource::ToolResult, $outcome->output)->rendered()),
            ProbeState::TimedOut => sprintf(self::TIMED_OUT, $name, $outcome->output, sprintf(self::CITE, $name)),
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
