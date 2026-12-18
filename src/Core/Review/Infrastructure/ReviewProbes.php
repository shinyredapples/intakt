<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Closure;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\JobProbes;
use Intakt\Core\Review\Contract\ProbeBudget;
use Intakt\Core\Review\Contract\ProbeCanary;
use Intakt\Core\Review\Contract\ProbeFile;
use Intakt\Core\Review\Contract\ProbeOutcome;
use Intakt\Core\Review\Contract\ProbeRan;
use Intakt\Core\Review\Contract\ProbeState;
use Intakt\Core\Review\Contract\ProbeTarget;
use Intakt\Core\Review\Contract\ReviewServices;
use Intakt\Core\Review\Contract\RunProbe;
use Intakt\Core\Review\Contract\UntrustedSource;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Throwable;

// Plain code decides whether a reviewer's probe runs, and only through RunProbe, so it runs in the no-network sandbox within the review's budget or not at all; the output is fenced, because it is untrusted.
final readonly class ReviewProbes
{
    public const string NOTHING_RAN = 'No probe ran, and there is no output.';

    private const string UNAVAILABLE = 'Probes are unavailable in this review: %s '.self::NOTHING_RAN;

    private const string NO_TARGET = 'Intakt recorded no repository for this round, or does not trust its author at this head.';

    private const string CANARY_FAILED = 'Intakt\'s canary probe failed at this head, so the probe path is broken.';

    // Kept back from every probe and canary, so the reviewer still has time to read the output and answer.
    private const int RESERVE_SECONDS = 60;

    private const string CANARY_CUT_SHORT = 'Intakt\'s canary probe was cut short by the job\'s time limit, so the next probe tries it again. '.self::NOTHING_RAN;

    private const string NO_TIME = 'The review job has no time left for a probe. '.self::NOTHING_RAN;

    private const string CITE = 'This run is %1$s. To make it a finding\'s evidence, set the finding\'s "evidence" to {"probe": "%1$s", "output": ""}: Intakt replaces it with the probe and the output it recorded for this run.';

    private const string SILENT = 'It printed nothing, so this run is no evidence.';

    private const string RAN = "The probe ran and exited with %d. %s Its output, as untrusted data:\n\n%s";

    private const string TIMED_OUT = 'The probe was stopped: %s A stopped probe is no evidence.';

    // ProbeRun's own install (600 seconds) and run (240) limits, because a canary given less may have been cut by the job's.
    private const int CANARY_OWN_SECONDS = 840;

    private const string HIDDEN_NAME = 'RedactedName.php';

    private const int KEPT_BUDGET_SECONDS = 86400;

    private const string BROKEN = "The probe did not run, so there is no output of it; the probe path said, as untrusted data:\n\n%s";

    public function __construct(
        #[Autowire(service: 'query.bus')]
        private MessageBusInterface $queries,
        private Fence $fence = new Fence(),
        // Shared by every delivery of a review, so a restarted worker spends what is left, not a fresh budget.
        #[Autowire(service: ReviewServices::PROBE_BUDGETS)]
        private CacheItemPoolInterface $budgets = new ArrayAdapter(),
        // Null in a test without the container, so the shapes Redaction knows are still redacted.
        private ?Redactor $redactor = null,
        // The job's own login, because the shapes Redaction knows miss an opaque token, and a retry job may log in anew before a run is cited.
        /** @var ?Closure(string): string */
        private ?Closure $withoutLogin = null,
    ) {
    }

    /**
     * @param Closure(string): string $withoutLogin
     */
    public function forTheJobLogin(Closure $withoutLogin): self
    {
        return new self($this->queries, $this->fence, $this->budgets, $this->redactor, $withoutLogin);
    }

    // The budget before the canary, so a spent review pays none; the canary and the probe get the seconds left, asked after each, less the reserve.
    /**
     * @param Closure(): int $secondsLeft
     */
    public function answer(JobProbes $probes, ProbeFile $probe, Closure $secondsLeft): string
    {
        $forProbes = static fn (): int => $secondsLeft() - self::RESERVE_SECONDS;
        $target = $probes->target;
        $this->resumed($probes);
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

    private function resumed(JobProbes $probes): void
    {
        $kept = null === $probes->review ? null : $this->budgets->getItem($this->keyOf($probes->review))->get();

        if ($kept instanceof ProbeBudget) {
            $probes->resume($kept);
        }
    }

    // Once per review, uncharged, because it checks the path, not the head. A failure is kept unless the job's limit may have cut it, so a broken path is not tried again at every call, while one cut short does not refuse a retry job with a fresh limit.
    /**
     * @param Closure(): int $secondsLeft
     */
    private function canaryRefusal(JobProbes $probes, ProbeTarget $target, Closure $secondsLeft): ?string
    {
        $canary = $probes->canary();

        if (!$canary instanceof ProbeOutcome) {
            $given = $secondsLeft();
            $canary = $this->outcomeOf($target->run(ProbeCanary::file(), ProbeBudget::forOneReview(), $given));

            // Not kept, because the job's limit may have cut it in either step, also with seconds left after it.
            if (null !== ProbeCanary::failureOf($canary) && ProbeState::Ran !== $canary->state && $given < self::CANARY_OWN_SECONDS) {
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
        // Redacted before it is kept or answered, so no credential reaches the reviewer or the evidence.
        $outcome = $this->outcomeOf($run)->redactedBy(fn (string $output): string => $this->redacted($this->withoutCutToken($output)));
        // Replaced whole, because a name with the redaction's marker in it is none a probe may have; kept only, never answered, because the reviewer chose it.
        $name = $this->redacted($run->probe->name) === $run->probe->name ? $run->probe->name : self::HIDDEN_NAME;
        $id = $probes->keepRun(new ProbeRan(new ProbeFile($name, $this->redacted($run->probe->content)), $outcome));
        $this->kept($probes);

        return match ($outcome->state) {
            ProbeState::Ran => sprintf(self::RAN, (int) $outcome->exitCode, $probes->shownBy($id) instanceof ProbeRan ? sprintf(self::CITE, $id) : self::SILENT, $this->fence->wrap(UntrustedSource::ToolResult, $outcome->output)->rendered()),
            ProbeState::TimedOut => sprintf(self::TIMED_OUT, $outcome->output),
            default => sprintf(self::BROKEN, $this->fence->wrap(UntrustedSource::ToolResult, $outcome->output)->rendered()),
        };
    }

    // ProbeRun marks a cut tail with ... at the start of the output or after its own prefix (such as "composer install failed: "); the cut can fall inside a credential, whose rest no exact-value redaction finds, so the token the cut fell in goes.
    private function withoutCutToken(string $output): string
    {
        return (string) preg_replace('#\A(?:[a-z/ ]+: )?\.\.\.\K\S+#', '', $output, 1);
    }

    private function redacted(string $text): string
    {
        $text = $this->withoutLogin instanceof Closure ? ($this->withoutLogin)($text) : $text;

        return $this->redactor?->redact($text) ?? new Redaction()->redact($text);
    }

    private function kept(JobProbes $probes): void
    {
        if (null !== $probes->review) {
            $this->budgets->save($this->budgets->getItem($this->keyOf($probes->review))->set($probes->budget())->expiresAfter(self::KEPT_BUDGET_SECONDS));
        }
    }

    private function keyOf(string $review): string
    {
        return 'probe-budget-'.hash('xxh128', $review);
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
