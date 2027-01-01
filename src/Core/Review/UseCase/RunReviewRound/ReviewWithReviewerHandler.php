<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Exception\RetryableException;
use Intakt\Core\Ai\Contract\AgentSession;
use Intakt\Core\Ai\Contract\AgentSessionNotFound;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Outage\Contract\Connectivity;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\DocsPages;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ReviewerConversation;
use Intakt\Core\Review\Contract\ReviewJobFailed;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictUnreadable;
use Intakt\Core\Review\Domain\GoalpostRule;
use Intakt\Core\Review\Domain\OwnerProposals;
use Intakt\Core\Review\Domain\OwnerRouting;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Domain\TrackedFinding;
use Intakt\Core\Review\Infrastructure\DocsPartOfDiff;
use Intakt\Core\Review\Infrastructure\OpenFindingIds;
use Intakt\Core\Review\Infrastructure\ScopedFindings;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalationsOfChange;
use Intakt\Plugin\Vendor\Contract\LockedBeforeTheCall;
use Intakt\Plugin\Vendor\Contract\NoProviderLeft;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use Intakt\Plugin\Vendor\Contract\SubstituteRequired;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorAccountBusy;
use Intakt\Plugin\Vendor\Contract\VendorAccountOut;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineReceivedStamp;
use Symfony\Component\Uid\UuidV7;
use Throwable;

#[AsCommandHandler]
final readonly class ReviewWithReviewerHandler
{
    public function __construct(
        private ReviewerLeases $leases,
        private Vendor $vendor,
        private ReviewRounds $rounds,
        private GoalpostRule $goalposts,
        private LiveRoundProgress $progress,
        private EscalationsOfChange $escalations,
        private Connectivity $connectivity,
        private StartGuard $guard,
        private StartGateWait $wait,
        private ReviewProxyWait $proxyWait,
        private JobReviews $jobs,
        private HeadCheckOfRound $checks,
        private ScopedReReviews $reReviews,
        private ReviewerVerdicts $verdicts,
        private ReplacedHeadReviews $replacedHeads,
        private EndedRoundCheckouts $checkouts,
        private SubstituteTurns $substitutes,
        private KeptReviews $keptReviews,
        private DocsPartOfDiff $docsPart = new DocsPartOfDiff(),
        private OwnerProposals $proposals = new OwnerProposals(),
        private OwnerRouting $ownerRouting = new OwnerRouting(),
        private DocsPages $pages = new DocsPages(),
        private OpenFindingIds $ids = new OpenFindingIds(),
        private ReviewerLimits $limits = new ReviewerLimits(),
        private ScopedFindings $scoped = new ScopedFindings(),
        private PromptCut $cut = new PromptCut(new Fence()),
    ) {
    }

    // The Doctrine stamp is passed by Messenger from the received envelope, so the hold knows the queue row a startup recovery may prove abandoned; a direct call and other transports have none. The pending verdict comes only with a message RetryVerdictStore sent back.
    public function __invoke(ReviewWithReviewer $command, ?DoctrineReceivedStamp $delivery = null, ?PendingVerdict $pending = null): void
    {
        // Before the start gate and the lease, because the reviewer already finished: storing its verdict, failure or block calls no model and starts no attempt.
        if ($pending instanceof PendingVerdict) {
            $this->verdicts->storeAgain($command->reviewerId, $pending);
            $this->checkouts->discardOnceDone($command->reviewerId);

            return;
        }

        // Before the start gate, because a refused start would queue a reviewer again that must not run any more.
        if ($this->replacedHeads->endedBeforeItsStart($command->reviewerId)) {
            return;
        }

        // Asked before the lease is taken, so a refused delivery touches only an interrupted reviewer's row and a reviewer another worker runs keeps running.
        $decision = $this->guard->decideRound();
        if (!$decision->admits()) {
            $this->wait->waitFor($command, $decision);

            return;
        }

        // Before the lease too, because a reviewer that waits for the image has started no attempt.
        if ($this->proxyWait->holdsBack($command)) {
            return;
        }

        $this->substitutes->waitForTheOthers($command->reviewerId);

        $reviewer = BriefLocked::raisedByTaking(fn (): RoundReviewer => $this->leases->take($command->reviewerId, $delivery?->getId()));
        $roundId = $reviewer->round()->id();

        // Running means this worker holds it now; a finished one still tries to complete the round, because the worker that finished it may have stopped before it did.
        if (ReviewerState::Running === $reviewer->state()) {
            $this->progress->publishStartOf($reviewer);
            $this->reviewRepublishingAFailure($reviewer);
        }

        $this->rounds->completeWhenEveryReviewerIsIn($roundId);
        $this->progress->publishLatest($roundId);
        $this->checkouts->discardOnceDone($command->reviewerId);
    }

    // Here and not in the catch-up's own use case, because a role prompt enters the system message verbatim, so conversations are started in one class, from a round reviewer's stored prompt. Without the round, because it is judged and nothing of it may count this run.
    public static function catchUpConversationOf(RoundReviewer $reviewer, UuidV7 $run): ReviewerConversation
    {
        return new ReviewerConversation(
            $reviewer->rolePrompt(),
            $run,
            lane: ReviewLane::ofRole($reviewer->roleName()),
            catchUp: $run,
        );
    }

    /**
     * @throws Throwable
     */
    private function reviewRepublishingAFailure(RoundReviewer $reviewer): void
    {
        try {
            $this->review($reviewer);
        } catch (BriefLocked $locked) {
            // Not republished here, because the read could meet the same lock, and its exception would hide the one that sends the message back with its count; the next start publishes the progress again.
            throw $locked;
            // Boundary: republishes the stored round and rethrows, because a review that throws may have handed its reviewer back and lowered the started count, or failed while storing its verdict, failure or block and left the reviewer running.
        } catch (Throwable $handedBack) {
            $this->progress->publishLatest($reviewer->round()->id());

            throw $handedBack;
        }
    }

    /**
     * @throws BriefLocked
     */
    private function review(RoundReviewer $reviewer): void
    {
        $round = $reviewer->round();
        $lane = ReviewLane::ofRole($reviewer->roleName());
        $prepared = $this->preparedUnlessEnded($reviewer, $lane);

        if (!$prepared instanceof PreparedReview) {
            return;
        }

        if ($prepared->keptWithoutAnAnswer() instanceof VendorReview) {
            $this->keep($reviewer, $prepared->keptWithoutAnAnswer());

            return;
        }

        $brief = $prepared->request->brief;

        try {
            $answered = $this->vendor->review($round->project(), $reviewer->tier(), $prepared->request);
            $review = $answered->withVerdict($this->checked($lane, $brief, $answered->verdict));
        } catch (LockedBeforeTheCall $locked) {
            // Only the vendor's own word, because a lock it throws as it is may follow a paid call.
            throw BriefLocked::afterHandingBack($reviewer, $this->leases->handBack(...), $locked);
        } catch (ProviderRateLimited|NoProviderLeft $limited) {
            if ($limited instanceof NoProviderLeft && $prepared->kept instanceof VendorReview) {
                $this->keep($reviewer, $prepared->kept);

                return;
            }

            $this->limits->end($this->leases, $reviewer, $limited);

            return;
        } catch (VendorAccountBusy|VendorAccountOut $elsewhere) {
            $this->limits->handBackFrom($this->leases, $reviewer, $elsewhere);
        } catch (VerdictUnreadable|ReviewJobFailed $failed) {
            // Not asked of the network, because the agent answered or Intakt saw the job end itself, so neither is an outage.
            $prepared->kept instanceof VendorReview ? $this->keep($reviewer, $prepared->kept) : $this->leases->recordFailure($reviewer, $failed->keySafeInWords());

            return;
        } catch (SubstituteRequired) {
            $this->substitutes->reviewOnItsTurn($reviewer, $this->review(...));

            return;
        } catch (AgentSessionNotFound) {
            $this->startOverWithoutTheSession($reviewer);

            return;
            // Boundary: records every agent that ended without a result because one left uncaught would leave the reviewer running until its hold ends, and keeps the class, with a reason only for an engine failure the review job made key-safe, because a provider's message can echo a key.
        } catch (Throwable $ended) {
            $this->recordEndedWithoutResult($reviewer, $prepared, $ended);

            return;
        }

        $this->recordAnswer($reviewer, $prepared, $review);
    }

    // The head is asked after the brief, because it can be replaced while the brief is built.
    /**
     * @throws BriefLocked
     */
    private function preparedUnlessEnded(RoundReviewer $reviewer, ReviewLane $lane): ?PreparedReview
    {
        $prepared = $this->preparedOrFailure($reviewer, $lane);

        if (!$prepared instanceof PreparedReview || $this->replacedHeads->endedInItsAttempt($reviewer)) {
            return null;
        }

        return $prepared;
    }

    // Failed without asking the network, because no agent ran yet, so nothing can have ended during an outage; only a lock starts the reviewer again, because it passes and no model was asked yet.
    /**
     * @throws BriefLocked
     */
    private function preparedOrFailure(RoundReviewer $reviewer, ReviewLane $lane): ?PreparedReview
    {
        try {
            return new PreparedReview($this->requestFor($reviewer, $lane), $this->keptReviews->reviewFor($reviewer));
        } catch (RetryableException $lock) {
            throw BriefLocked::afterHandingBack($reviewer, $this->leases->handBack(...), $lock);
            // Boundary: records a brief that could not be built because one left uncaught would leave the reviewer running until its hold ends, and keeps the class only because a stored text can echo a key.
        } catch (Throwable $unbuilt) {
            $this->leases->recordFailure($reviewer, $unbuilt::class);

            return null;
        }
    }

    private function requestFor(RoundReviewer $reviewer, ReviewLane $lane): ReviewRequest
    {
        $round = $reviewer->round();
        $recorded = $this->rounds->recordedFindingsBefore($round);
        $open = $this->onTheLane($lane, $this->rounds->openFindingsOf($round));
        $closed = $this->onTheLane($lane, $this->rounds->closedFindingsOf($round));
        // Only the verdicts of the lane's own open findings, because a lane must not be shown reasons for findings outside its brief.
        $escalations = array_intersect_key($this->escalations->ofOpenFindings($round), array_flip(array_map(static fn (Finding $finding): string => $finding->id, $open)));
        [$scoped, $backInScope] = $this->scopedOf($round, $recorded);
        $shown = $this->reReviews->scopeOf($reviewer, fn (string $diff): string => $this->diffFor($lane, $diff), [...$open, ...$closed]);
        $brief = new ReviewBrief(new ChangeUnderReview($round->project(), $round->task(), $shown->diff), $open, $round->number(), $escalations, $this->checks->of($round), $scoped, $backInScope, $shown->since, $closed, $shown->protected);

        return new ReviewRequest(new Checkout($round->checkoutRoot()), $brief, new ReviewerConversation($reviewer->rolePrompt(), $reviewer->conversationId(), $round->id(), $reviewer->id(), lane: $lane), $this->sessionOf($reviewer), $this->jobs->of($reviewer->round(), $reviewer->roleName(), $reviewer->id()), $reviewer->substitution());
    }

    // Only the findings on pages the Technical writer is given, because a reviewer that never saw the code must not be able to close or reopen a finding on it.
    /**
     * @param list<Finding> $findings
     *
     * @return list<Finding>
     */
    private function onTheLane(ReviewLane $lane, array $findings): array
    {
        return ReviewLane::Docs === $lane ? array_values(array_filter($findings, fn (Finding $finding): bool => null !== $finding->file && $this->pages->contains($finding->file))) : $findings;
    }

    // Judged on the round's whole diff on every lane, because the docs lane's part lacks the code that would add the caller; the earlier rounds' task and diff too, so whether the scope lowered a claim is read from the rounds already stored rather than stored again.
    /**
     * @param list<TrackedFinding> $recorded
     *
     * @return array{list<Finding>, list<Finding>}
     */
    private function scopedOf(ReviewRound $round, array $recorded): array
    {
        $whole = new ChangeUnderReview($round->project(), $round->task(), $round->diff());
        $earlier = $this->rounds->changesUnderReviewBefore($round);

        return [$this->scoped->outOfScope($whole, $this->underTheirIds($recorded), $this->scoped->previousOf($earlier)), $this->scoped->backInScope($whole, $recorded, $earlier)];
    }

    /**
     * @param list<TrackedFinding> $tracked
     *
     * @return list<Finding>
     */
    private function underTheirIds(array $tracked): array
    {
        return array_map(static fn (TrackedFinding $finding): Finding => $finding->latest->withId($finding->id), $tracked);
    }

    private function diffFor(ReviewLane $lane, string $diff): string
    {
        return ReviewLane::Docs === $lane ? $this->docsPart->of($diff) : $diff;
    }

    // Without a class when the reviewer was asked for one and ended without an answer, because the vote stands on the merged head whatever became of that call, while a missing class sends a protected head to the owner.
    private function keep(RoundReviewer $reviewer, VendorReview $kept): void
    {
        $this->verdicts->store($reviewer, PendingVerdict::of($reviewer, $kept));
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
    private function checked(ReviewLane $lane, ReviewBrief $brief, Verdict $verdict): Verdict
    {
        if ($verdict->isIntakts()) {
            return $verdict;
        }

        $checked = $this->ids->checkedAgainst($brief, $verdict);

        if (ReviewLane::Docs === $lane) {
            $this->refuseFindingsOffThePages($checked);
            $this->refuseRepeatedProposals($checked, $brief->earlier());
        }

        // Plain code and not the prompt's note alone, because a reviewer that classes a part it never saw would keep the owner from being asked.
        return $brief->countingOnlyAClassOfWhatItShows($checked, $this->cut);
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
    private function recordEndedWithoutResult(RoundReviewer $reviewer, PreparedReview $prepared, Throwable $ended): void
    {
        if ($this->isOffline()) {
            $this->leases->recordInterrupted($reviewer);

            return;
        }

        if ($prepared->kept instanceof VendorReview) {
            $this->keep($reviewer, $prepared->kept);

            return;
        }

        $this->leases->recordFailure($reviewer, $ended::class, $ended instanceof DockerEngineFailed ? $ended->keySafeReason : null);
    }

    // Asked only once an agent ended without a result, so a returned result is recorded whatever the probes say.
    private function isOffline(): bool
    {
        return Reachability::Offline === $this->connectivity->reachability();
    }

    // The vendor turns an agent cut before its final result into Intakt's own blocked verdict, so that verdict is a step that ended without a result too.
    private function recordAnswer(RoundReviewer $reviewer, PreparedReview $prepared, VendorReview $review): void
    {
        if ($review->verdict->isCutBeforeItsResult() && $this->isOffline()) {
            $this->leases->recordInterrupted($reviewer);

            return;
        }

        $kept = $prepared->keptWithTheClassOf($review);
        if ($kept instanceof VendorReview) {
            $this->keep($reviewer, $kept);

            return;
        }

        $brief = $prepared->request->brief;
        $lane = ReviewLane::ofRole($reviewer->roleName());
        $counted = $this->scoped->counted($brief, $this->proposalsLowered($lane, $review->verdict->asRecorded()), $this->goalposts);
        $verdict = $this->ownerRouting->keptOn($counted, $brief->earlier());
        $this->verdicts->store($reviewer, PendingVerdict::of($reviewer, $review->withVerdict($verdict)));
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

    // Refused, because the goalpost rule gives a repeat the earlier finding's severity and would undo the owner's P3 a proposal is lowered to; not for a repeat of an earlier proposal, because the writer is asked to repeat what is still there and the owner routing below keeps it a proposal.
    /**
     * @param list<Finding> $earlier
     */
    private function refuseRepeatedProposals(Verdict $verdict, array $earlier): void
    {
        $proposals = $this->proposalsIn($earlier);
        foreach ($verdict->findings as $finding) {
            if ($finding->repeat && $finding->namesProposal() && !isset($proposals[$finding->id])) {
                throw VerdictUnreadable::becauseKeySafe('the Technical writer repeated an earlier finding as a proposal.');
            }
        }
    }

    // Here too and not only in the reviewer agent, because another vendor answers without it and the recorded verdict must hold the lowered severity.
    private function proposalsLowered(ReviewLane $lane, Verdict $verdict): Verdict
    {
        return ReviewLane::Docs === $lane ? $this->proposals->applyToVerdict($verdict) : $verdict;
    }

    /**
     * @param list<Finding> $earlier
     *
     * @return array<string, Finding>
     */
    private function proposalsIn(array $earlier): array
    {
        return array_column(array_filter($earlier, static fn (Finding $finding): bool => $finding->proposesToOwner()), null, 'id');
    }
}
