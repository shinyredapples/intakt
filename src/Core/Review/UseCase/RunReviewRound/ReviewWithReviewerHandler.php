<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ai\Contract\AgentSession;
use Intakt\Core\Ai\Contract\AgentSessionNotFound;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Outage\Contract\Connectivity;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\DemoProviderBusy;
use Intakt\Core\Review\Contract\DocsPages;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ReviewerConversation;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\SampleChange;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictUnreadable;
use Intakt\Core\Review\Domain\GoalpostRule;
use Intakt\Core\Review\Domain\OwnerProposals;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Infrastructure\DocsPartOfDiff;
use Intakt\Core\Review\Infrastructure\OpenFindingIds;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalationsOfChange;
use Intakt\Plugin\Vendor\Contract\NoProviderLeft;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorAccountBusy;
use Intakt\Plugin\Vendor\Contract\VendorAccountOut;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Throwable;

#[AsCommandHandler]
final readonly class ReviewWithReviewerHandler
{
    // Fixed, because an outage is a wait and not a failure: the wait never grows, and the gate is asked again on each delivery.
    public const int START_WAIT_SECONDS = 60;

    public function __construct(
        private ReviewerLeases $leases,
        private Vendor $vendor,
        private ReviewRounds $rounds,
        private GoalpostRule $goalposts,
        private LiveRoundProgress $progress,
        private EscalationsOfChange $escalations,
        private Connectivity $connectivity,
        private StartGuard $guard,
        private MessageBusInterface $commands,
        private HeadCheckOfRound $checks,
        private DocsPartOfDiff $docsPart = new DocsPartOfDiff(),
        private OwnerProposals $proposals = new OwnerProposals(),
        private DocsPages $pages = new DocsPages(),
        private OpenFindingIds $ids = new OpenFindingIds(),
    ) {
    }

    public function __invoke(ReviewWithReviewer $command): void
    {
        // Asked before the lease is taken, so a refused delivery touches no reviewer row and a reviewer another worker runs keeps running.
        if (!$this->guard->decideRound()->admits()) {
            $this->waitForTheStartGate($command);

            return;
        }

        $reviewer = $this->leases->take($command->reviewerId);
        $roundId = $reviewer->round()->id();

        // Running means this worker holds it now; a finished one still tries to complete the round, because the worker that finished it may have stopped before it did.
        if (ReviewerState::Running === $reviewer->state()) {
            $this->progress->publishStartOf($reviewer);

            try {
                $this->review($reviewer);
                // Boundary: republishes the stored round and rethrows, because a review that throws may have handed its reviewer back and lowered the started count, or failed while storing its verdict and left the reviewer running.
            } catch (Throwable $handedBack) {
                $this->progress->publishLatest($roundId);

                throw $handedBack;
            }
        }

        $this->rounds->completeWhenEveryReviewerIsIn($roundId);
        $this->progress->publishLatest($roundId);
    }

    // Queued again instead of thrown, because a thrown wait goes through Messenger's retry, whose delay grows and whose last failure blocks the reviewer.
    private function waitForTheStartGate(ReviewWithReviewer $command): void
    {
        $this->commands->dispatch($command, [new DelayStamp(self::START_WAIT_SECONDS * 1000)]);
    }

    private function review(RoundReviewer $reviewer): void
    {
        $round = $reviewer->round();
        $lane = ReviewLane::ofRole($reviewer->roleName());
        $request = $this->requestOrFailure($reviewer, $lane);

        if (!$request instanceof ReviewRequest) {
            return;
        }

        $brief = $request->brief;

        try {
            $review = $this->vendor->review($round->project(), $reviewer->tier(), $request);
            $this->refuseWhatTheWriterMayNotSay($lane, $brief, $review->verdict);
        } catch (ProviderRateLimited $limited) {
            if ($this->stopsTheDemo($reviewer, !$limited->followsATransientFailure())) {
                return;
            }

            $this->leases->handBack($reviewer);

            throw ReviewerRateLimited::after($limited->retryAfterSeconds);
        } catch (VendorAccountBusy) {
            $this->leases->handBack($reviewer);

            throw ReviewerRateLimited::after(null);
        } catch (NoProviderLeft $outage) {
            if (!$this->stopsTheDemo($reviewer, $outage->isEveryProviderCoolingDown())) {
                $this->leases->recordOutage($reviewer, $outage->getMessage());
            }

            return;
        } catch (VendorAccountOut) {
            $this->leases->handBack($reviewer);

            throw ReviewerMovesToAnotherAccount::now();
        } catch (VerdictUnreadable $unreadable) {
            $this->leases->recordFailure($reviewer, $unreadable->keySafeInWords() ?? $unreadable::class);

            return;
        } catch (AgentSessionNotFound) {
            $this->startOverWithoutTheSession($reviewer);

            return;
            // Boundary: records every agent that ended without a result because one left uncaught would leave the reviewer running until its hold ends, and keeps the class only because a provider's message can echo a key.
        } catch (Throwable $ended) {
            $this->recordEndedWithoutResult($reviewer, $ended::class);

            return;
        }

        $this->recordAnswer($reviewer, $brief, $review);
    }

    // Only the demo, because its caller waits at a terminal for the answer; a real project keeps its wait, and so does the demo for Intakt's own parallel-call limit or a transient failure, because neither is a provider's limit.
    private function stopsTheDemo(RoundReviewer $reviewer, bool $providerLimited): bool
    {
        if (!$providerLimited || SampleChange::PROJECT !== $reviewer->round()->project()) {
            return false;
        }

        $this->leases->recordFailure($reviewer, DemoProviderBusy::class);

        return true;
    }

    // Failed without asking the network, because no agent ran yet, so nothing can have ended during an outage.
    private function requestOrFailure(RoundReviewer $reviewer, ReviewLane $lane): ?ReviewRequest
    {
        try {
            return $this->requestFor($reviewer, $lane);
            // Boundary: records a brief that could not be built because one left uncaught would leave the reviewer running until its hold ends, and keeps the class only because a stored text can echo a key.
        } catch (Throwable $unbuilt) {
            $this->leases->recordFailure($reviewer, $unbuilt::class);

            return null;
        }
    }

    private function requestFor(RoundReviewer $reviewer, ReviewLane $lane): ReviewRequest
    {
        $round = $reviewer->round();
        $open = $this->openFor($lane, $round);
        // Only the verdicts of the lane's own open findings, because a lane must not be shown reasons for findings outside its brief.
        $escalations = array_intersect_key($this->escalations->ofOpenFindings($round), array_flip(array_map(static fn (Finding $finding): string => $finding->id, $open)));
        $brief = new ReviewBrief(new ChangeUnderReview($round->project(), $round->task(), $this->diffFor($lane, $round->diff())), $open, $round->number(), $escalations, $this->checks->of($round));

        return new ReviewRequest(new Checkout($round->checkoutRoot()), $brief, new ReviewerConversation($reviewer->rolePrompt(), $reviewer->conversationId(), $round->id(), $reviewer->id(), lane: $lane), $this->sessionOf($reviewer));
    }

    // Only the findings on pages it is given, because a reviewer that never saw the code must not be able to close a finding on it.
    /**
     * @return list<Finding>
     */
    private function openFor(ReviewLane $lane, ReviewRound $round): array
    {
        $open = $this->rounds->openFindingsOf($round);

        return ReviewLane::Docs === $lane ? array_values(array_filter($open, fn (Finding $finding): bool => null !== $finding->file && $this->pages->contains($finding->file))) : $open;
    }

    private function diffFor(ReviewLane $lane, string $diff): string
    {
        return ReviewLane::Docs === $lane ? $this->docsPart->of($diff) : $diff;
    }

    // Resumed when an earlier attempt stored a session, because a step an outage cut off goes on in its own conversation instead of reviewing again.
    private function sessionOf(RoundReviewer $reviewer): AgentSession
    {
        $record = fn (string $id, ?string $account) => $this->leases->recordAgentSession($reviewer, $id, $account);
        $stored = $reviewer->agentSessionId();
        $account = $reviewer->agentSessionAccount();

        return null === $stored || null === $account ? AgentSession::startedInto($record) : AgentSession::resuming($stored, $account, $record);
    }

    // Here too and not only in the reviewer agent, because the ledger closes any id a recorded verdict names, whichever vendor answered; not on Intakt's own failure verdicts, because their one finding has no file and holds the reason the review failed.
    private function refuseWhatTheWriterMayNotSay(ReviewLane $lane, ReviewBrief $brief, Verdict $verdict): void
    {
        if (ReviewLane::Docs !== $lane || $verdict->isIntakts()) {
            return;
        }

        $this->ids->checkedAgainst($brief, $verdict);
        $this->refuseFindingsOffThePages($verdict);
        $this->refuseRepeatedProposals($verdict, $brief->open);
    }

    // A new attempt that uses the one restart, never an outage, because the CLI answered that it holds no such session; the new attempt starts without one, so it cannot lose a session again.
    private function startOverWithoutTheSession(RoundReviewer $reviewer): void
    {
        $restarted = $this->leases->restartAfterLostSession($reviewer);

        if ($restarted instanceof RoundReviewer) {
            $this->review($restarted);
        }
    }

    // Interrupted only when the network is gone right after, because neither the exception nor the agent's text tells an outage from a real failure.
    private function recordEndedWithoutResult(RoundReviewer $reviewer, string $failure): void
    {
        if ($this->isOffline()) {
            $this->leases->recordInterrupted($reviewer);

            return;
        }

        $this->leases->recordFailure($reviewer, $failure);
    }

    // Asked only once an agent ended without a result, so a returned result is recorded whatever the probes say.
    private function isOffline(): bool
    {
        return Reachability::Offline === $this->connectivity->reachability();
    }

    // The vendor turns an agent cut before its final result into Intakt's own blocked verdict, so that verdict is a step that ended without a result too.
    private function recordAnswer(RoundReviewer $reviewer, ReviewBrief $brief, VendorReview $review): void
    {
        if ($review->verdict->isCutBeforeItsResult() && $this->isOffline()) {
            $this->leases->recordInterrupted($reviewer);

            return;
        }

        $lane = ReviewLane::ofRole($reviewer->roleName());
        $verdict = $this->ownerRoutingKept($this->goalposts->applyToVerdict($brief->round, $this->proposalsLowered($lane, $review->verdict->asRecorded()), $brief->open), $brief->open);
        if ($this->leases->recordVerdict($reviewer, new VendorReview($verdict, $review->substitute, $review->substituteModel))) {
            $this->progress->publishStopOf($reviewer);
        }
    }

    // Refused like a foreign id, because the writer never saw the code: a new finding there would block the head, and a repeat there would move an open finding onto code. Key-safe, because the reason names no text of the model.
    private function refuseFindingsOffThePages(Verdict $verdict): void
    {
        foreach ($verdict->findings as $finding) {
            if (null === $finding->file || !$this->pages->contains($finding->file)) {
                throw VerdictUnreadable::becauseKeySafe('the Technical writer reported a finding outside the docs pages.');
            }
        }
    }

    // Refused, because the goalpost rule gives a repeat the open finding's severity and would undo the owner's P3 a proposal is lowered to; not for a repeat of an open proposal, because the writer is asked to repeat what is still there and the owner routing below keeps it a proposal.
    /**
     * @param list<Finding> $open
     */
    private function refuseRepeatedProposals(Verdict $verdict, array $open): void
    {
        $proposals = $this->openProposals($open);
        foreach ($verdict->findings as $finding) {
            if ($finding->repeat && $finding->namesProposal() && !isset($proposals[$finding->id])) {
                throw VerdictUnreadable::becauseKeySafe('the Technical writer repeated an open finding as a proposal.');
            }
        }
    }

    // Here too and not only in the reviewer agent, because another vendor answers without it and the recorded verdict must hold the lowered severity.
    private function proposalsLowered(ReviewLane $lane, Verdict $verdict): Verdict
    {
        return ReviewLane::Docs === $lane ? $this->proposals->applyToVerdict($verdict) : $verdict;
    }

    // After the goalpost rule, because it carries over only the severity: a repeat that drops the proposal marker or names the builder must not put an owner's proposal on the act list. On every lane, because Code reviewers are shown the writer's open proposals too.
    /**
     * @param list<Finding> $open
     */
    private function ownerRoutingKept(Verdict $verdict, array $open): Verdict
    {
        $proposals = $this->openProposals($open);

        return $verdict->withFindings(array_map(
            static fn (Finding $finding): Finding => $finding->repeat && isset($proposals[$finding->id]) ? $finding->withRoutingOf($proposals[$finding->id]) : $finding,
            $verdict->findings,
        ));
    }

    /**
     * @param list<Finding> $open
     *
     * @return array<string, Finding>
     */
    private function openProposals(array $open): array
    {
        $proposals = [];
        foreach ($open as $finding) {
            if ($finding->proposesToOwner()) {
                $proposals[$finding->id] = $finding;
            }
        }

        return $proposals;
    }
}
