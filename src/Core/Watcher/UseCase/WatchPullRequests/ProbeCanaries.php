<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\ProbeBudget;
use Intakt\Core\Review\Contract\ProbeCanary;
use Intakt\Core\Review\Contract\ProbeOutcome;
use Intakt\Core\Review\Contract\ProbeState;
use Intakt\Core\Review\Contract\RunProbe;
use Intakt\Core\Watcher\Domain\BootKey;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Plugin\Forge\Contract\CommitId;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Throwable;

// Runs Intakt's own canary through the probe path after a boot that passed, so a broken path marks probes unavailable and raises an infrastructure alert instead of reading as findings against the head; nothing here throws, because the canary only serves the review.
final readonly class ProbeCanaries
{
    public function __construct(
        #[Autowire(service: 'query.bus')]
        private MessageBusInterface $queries,
        private WatcherLedger $ledger,
        private Redactor $redactor,
        private LoggerInterface $logger,
        private MainCanaryClaims $claims,
    ) {
    }

    // A budget of its own, because main's canary serves every head of the project rather than one review; claimed already, because the row of main's fresh pass this worker stored is inserted with the claim.
    public function afterMainBoot(BootKey $key, BootAt $main): void
    {
        $this->guarded(function () use ($key, $main): void {
            $this->mainCanaryFails($key, $main);
        });
    }

    // The head's review budget pays for its canary, because it runs on behalf of that review.
    public function afterHeadBoot(BootAt $head, HeadDecision $green, BootKey $main): void
    {
        $this->guarded(function () use ($head, $green, $main): void {
            $outcome = $this->canaryAt($head, $main->main, ProbeBudget::forOneReview());
            $failure = $this->failureOf($outcome);

            if (null === $failure) {
                return;
            }

            $this->ledger->probesUnavailable($head->project, $green, $failure);

            if ($this->pathBroken($head, $main, $outcome)) {
                $this->ledger->probePathBrokenAtHead($head->project, $green, $failure);
            }
        });
    }

    // Recorded either way, so a head compares with the stored result instead of running main's canary again.
    private function mainCanaryFails(BootKey $key, BootAt $main): bool
    {
        $failure = $this->failureOf($this->canaryAt($main, $key->main, ProbeBudget::forOneReview()));

        if (null === $failure) {
            $this->ledger->mainCanaryPassed($key);

            return false;
        }

        $this->ledger->probePathBrokenAtMain($key, $failure);

        return true;
    }

    private function canaryAt(BootAt $at, CommitId $harness, ProbeBudget $budget): ProbeOutcome
    {
        try {
            $answer = $this->queries->dispatch(new RunProbe($at, $harness, ProbeCanary::file(), $budget))->last(HandledStamp::class)?->getResult();
            // Boundary: a probe query that throws is a broken probe path, so the head's probes are marked unavailable rather than the review stopped.
        } catch (Throwable $failure) {
            return ProbeOutcome::pathBroken($failure::class.': '.$failure->getMessage());
        }

        return $answer instanceof ProbeOutcome ? $answer : ProbeOutcome::pathBroken('The probe query did not answer an outcome.');
    }

    // Scrubbed and redacted, because the reason carries a tool's output and is stored in the ledger and shown.
    private function failureOf(ProbeOutcome $outcome): ?string
    {
        $failure = ProbeCanary::failureOf($outcome);

        return null === $failure ? null : $this->redactor->redact(mb_scrub($failure, 'UTF-8'));
    }

    /**
     * @param Closure(): void $work
     */
    private function guarded(Closure $work): void
    {
        try {
            $work();
            // Boundary: logs a canary that could not be recorded and lets the review go on, because the canary only serves the review and must never stop it.
        } catch (Throwable $failure) {
            $this->logger->error('The probe canary could not be recorded, so the review goes on without it.', ['exception' => $failure]);
        }
    }

    // Compared with the canary main ran after its stored boot pass, because a head can break its own probe path (its test bootstrap, its own lock file), which marks its probes unavailable but is no fault of the tools. Main's canary runs here only when none is stored for that main and tool fingerprint and this worker wins its claim, as for a pass stored by a worker that stopped before its canary; while another worker's main canary runs, the head raises no alert and leaves main's to that run.
    private function pathBroken(BootAt $head, BootKey $main, ProbeOutcome $outcome): bool
    {
        return match ($outcome->state) {
            ProbeState::MainLockFailed => true,
            ProbeState::HeadLockFailed => false,
            default => $this->ledger->mainCanaryFailed($main) ?? ($this->claims->claim($main) && $this->mainCanaryFails($main, new BootAt($head->project, $head->source, $main->main, $head->image))),
        };
    }
}
