<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Closure;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Git\Contract\ProtectedHeads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\AskAboutVerdict;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\OwnerPlaceNotDecided;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\OwnerPlaces;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\ProtectedAsk;
use Intakt\Core\Watcher\Contract\ProtectedAskState;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommentBodies;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\ForgeWrites;
use Intakt\Plugin\Forge\Contract\HeadCondition;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewTextHoldsSecret;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Plugin\Forge\Contract\StatusPublication;
use Throwable;

// The requests about a whole head, once per head on the forge and in the ledger: one as soon as a verdict shows a need, else one at the end, for a head no question about its decisions covers and only when nothing but the owner's approval is missing, because such a head of a pull request handed to Intakt merges only with that approval: docs/design/05-architecture/08-merge.md
final readonly class OwnerAsks
{
    private const string PROTECTED = 'Intakt approves this head; it touches protected paths and waits for the owner.';
    private const string BOT = 'Intakt approves this head; a dependency bot opened it, so it waits for the owner.';
    private const string DEPENDENCY = 'Intakt approves this head; its dependency change waits for the owner.';
    private const string DEFERRED = 'Intakt approves this head; the owner is asked once CI is green, no review is running and it merges with main.';
    private const string QUEUED = 'Intakt approves this head; the owner is asked about it once fewer heads wait for an answer.';
    private const string OUTVOTED = 'Intakt approves this head, but a reviewer asks for changes, so the owner is not asked about it.';
    private const string ANSWERED = 'Intakt approves this head; it needs the owner, who has already answered.';

    public function __construct(
        private HandedOverChanges $handed,
        private ProtectedHeads $protected,
        private ChangeAuthorship $authorship,
        private WatchedHeads $heads,
        private FinalAskReadiness $readiness,
        private LaterRounds $later,
        private OwnerAskText $text,
        private Ledger $ledger,
        private EarlyOwnerAsks $early,
        private ForgeWrites $forge,
        private VerdictsBehindRequests $behind,
        private ReviewRounds $rounds,
        private OwnerPlaces $places,
    ) {
    }

    // The place in the owner's queue last, because everything read before it can still say that the head is not ready. A head that needs none any longer leaves the queue; one with its request keeps its wait.
    /**
     * @throws ChangeNotFound
     * @throws OwnerPlaceNotDecided
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ForgeWriteFailed
     * @throws ReviewTextHoldsSecret
     * @throws OwnerAskNotRecorded
     */
    public function askFor(ReviewRound $round, LoopPublication $publication): ?OwnerAsk
    {
        $listed = new ListedHead($round->project(), $round->change(), $publication->verdict->head->hash);
        $ask = $this->askOnceReady($listed, $round, $publication);

        if (OwnerAskStep::Asking === $ask?->step) {
            return $this->places->take($listed) ? $ask : $this->queued($ask);
        }

        if (OwnerAskStep::Asked !== $ask?->step) {
            $this->places->leave($listed);
        }

        return $ask;
    }

    // The request's place goes back when the forge took no request, because the owner then has nothing to answer.
    /**
     * @param Closure(): bool $publish
     *
     * @throws OwnerPlaceNotDecided
     */
    public function whilePlaceIsHeld(ReviewRound $round, ?OwnerAsk $ask, Closure $publish): bool
    {
        if (OwnerAskStep::Asking !== $ask?->step) {
            return $publish();
        }

        $listed = new ListedHead($round->project(), $round->change(), $ask->verdict->head->hash);

        try {
            $published = $publish();
        }
        // Boundary: the place reserved for this request, because whatever stopped it, no other head may wait for a request nobody posted.
        catch (Throwable $failure) {
            $this->giveBackUnlessPosted($listed);

            throw $failure;
        }

        if (!$published) {
            $this->places->giveBack($listed);
        }

        return $published;
    }

    // As the verdict arrives, about the head it judged and no other, because a class belongs to that head alone. Under the change's publication lock, which the caller holds.
    /**
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ForgeWriteFailed
     * @throws ReviewTextHoldsSecret
     * @throws OwnerAskNotRecorded
     */
    public function askAboutVerdict(ReviewRound $round, AskAboutVerdict $verdict): void
    {
        $listed = new ListedHead($round->project(), $round->change(), $verdict->head->hash);
        $changes = $this->protectedChangesToAskAbout($round, $listed);
        if (!$changes instanceof ProtectedChanges) {
            return;
        }

        // Before the request, because a decision the head shows keeps its own question, whose answer carries to later heads.
        $this->early->askAbout($listed);
        // One answer to a head is enough, so none after the owner decided on it or has a request about it. An answer carried from an earlier head does not count, because it never saw this verdict.
        if ($this->heads->isOwnerInvolvedAt($listed)) {
            return;
        }

        $ask = $this->postedAbout($listed, $changes, $this->behind->requestAbout($listed, $verdict));
        if ($ask instanceof OwnerAsk) {
            $this->record($round, $ask);
            $this->rounds->lookAtOnce($this->rounds->latestJudgedAt($listed->project, $listed->change, $listed->head) ?? $round);
        }
    }

    // For a head whose approval the forge shows without a request, also one the owner answered early, because an early approval can still be withdrawn and nothing else would then ask about the head or correct its status. Until a look ended the looks and not until the request's line, because a verdict's request is recorded without a word on the status an approval published before it.
    public function isStillOwedFor(ReviewRound $round): bool
    {
        return $this->later->leaveAnotherLookAt($round);
    }

    // Whether the head's request stands although this later round ended unjudged, because such a round says nothing of the head unless one of its reviewers asked for changes. Not by the request's line alone, because it outlives the withdrawal of the review it asked about. Read under the change's publication lock, where the request is recorded too.
    public function outlastFailureOf(ReviewRound $round): bool
    {
        return $this->askAbout($round) instanceof ProtectedAsk && $this->later->leavesTheWaitStanding($round);
    }

    /**
     * @throws OwnerAskNotRecorded
     */
    public function record(ReviewRound $round, OwnerAsk $ask): void
    {
        $result = $this->ledger->append(new LedgerEvent(LedgerEventKind::OwnerAsked, $this->payloadOf($round, $ask)));
        if (!$result->succeeded()) {
            throw OwnerAskNotRecorded::of($ask->verdict->head->hash, (string) $result->failure);
        }
    }

    // Only an approval, because a head sent back goes to its builder before anyone asks the owner, and only a handed-over head, because the loop asks the owner for its own.
    /**
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ForgeWriteFailed
     * @throws ReviewTextHoldsSecret
     * @throws OwnerAskNotRecorded
     */
    private function askOnceReady(ListedHead $listed, ReviewRound $round, LoopPublication $publication): ?OwnerAsk
    {
        $verdict = $publication->verdict;
        if (HeadStatus::Success !== $verdict->status || null === $verdict->comment || !$this->handed->isHandedToIntakt($round->project(), $round->change())) {
            return null;
        }

        // Before the request at the end, because a decision asked at first is not asked again, also when no watcher pass read the head yet.
        $this->early->askAbout($listed);
        $changes = $this->protected->of($round->project(), $verdict->head->hash);
        $cause = $this->causeOf($listed, $changes);
        if (!$cause instanceof OutcomeCause) {
            return null;
        }

        $step = $this->stepOf($round, $publication);
        // Pending, never success, so Intakt's status cannot stand in for the owner's approval.
        $pending = new PublishedVerdict($verdict->head, HeadStatus::Pending, $this->descriptionOf($step, $cause), $verdict->comment, $verdict->token, openFindings: $verdict->openFindings);
        if (OwnerAskStep::Asking !== $step) {
            return new OwnerAsk($changes, $cause, $step, $pending);
        }

        // A request a verdict raised and no line records is this head's one request, so it is finished and recorded as what it is.
        $request = $this->behind->requestAbout($listed);
        $asks = null === $request->raisedBy ? $this->requestFor($listed, $changes, $cause) : $this->text->ofVerdict($request, $changes, $this->shownAt($listed));

        // A request only while its head is current, because a push after the forge reads would leave the owner asked about a replaced head; the review comment it skips too is not missed, because the new head gets its own review.
        return new OwnerAsk($changes, $cause, $step, $pending->asking($asks, $request->raisedBy)->onlyWhileCurrent(), $request->verdict);
    }

    private function queued(OwnerAsk $ask): OwnerAsk
    {
        $ready = $ask->verdict;

        return new OwnerAsk($ask->changes, $ask->cause, OwnerAskStep::Queued, new PublishedVerdict($ready->head, HeadStatus::Pending, $this->descriptionOf(OwnerAskStep::Queued, $ask->cause), $ready->comment, $ready->token, openFindings: $ready->openFindings));
    }

    // Kept while the forge cannot say, because GitHub can store a request and lose its answer, and the owner then reads it; the head's own next try asks again and settles it.
    /**
     * @throws OwnerPlaceNotDecided
     */
    private function giveBackUnlessPosted(ListedHead $listed): void
    {
        try {
            $posted = $this->behind->isPostedAbout($listed);
        } catch (ForgeReadFailed|ForgeWriteFailed|ForgeRateLimited) {
            return;
        }

        if (!$posted) {
            $this->places->giveBack($listed);
        }
    }

    // Null when no verdict may raise a request, because the head is refused, unprotected or asked about elsewhere (the loop's own, or a dependency bot's at the end).
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function protectedChangesToAskAbout(ReviewRound $round, ListedHead $listed): ?ProtectedChanges
    {
        if (ReplayMark::Replay === $round->replayMark() || $round->hasStaleVerdicts() || !$this->handed->isHandedToIntakt($listed->project, $listed->change)) {
            return null;
        }

        $changes = $this->protected->of($listed->project, $listed->head);

        return $changes->touchesProtectedPaths() && !$this->authorship->isCreatedByDependencyBot(new ChangeId($listed->change)) ? $changes : null;
    }

    // Null when the forge wrote nothing. Again without the reason when the scan refuses the text, because the scan knows more secrets than the redaction, and a class whose reason quotes one must still reach the owner.
    /**
     * @throws ForgeRateLimited
     * @throws ForgeWriteFailed
     * @throws ReviewTextHoldsSecret
     */
    private function postedAbout(ListedHead $listed, ProtectedChanges $changes, HeadRequest $request): ?OwnerAsk
    {
        $ask = $this->requestAbout($listed, $changes, $request);
        $change = new ChangeId($listed->change);

        try {
            return $this->forge->publishVerdict($listed->project, $change, $ask->verdict) ? $ask : null;
        } catch (ReviewTextHoldsSecret) {
            $bare = $this->requestAbout($listed, $changes, $request->withoutReason());

            return $this->forge->publishVerdict($listed->project, $change, $bare->verdict) ? $bare : null;
        }
    }

    // No status, because it judges nothing, and only while the head is current, because it names that head as the one to approve. In the words of the request at the end when no verdict raised it, because the posted one is that request and its missing parts must go on where its first one stopped.
    private function requestAbout(ListedHead $listed, ProtectedChanges $changes, HeadRequest $request): OwnerAsk
    {
        // Encoded as a list, so no project or change name can end where another begins.
        $token = new ReviewToken('verdict-ask-'.hash('sha256', json_encode([$listed->project, strtolower(ChangeAddress::canonical($listed->change)), $listed->head], JSON_THROW_ON_ERROR)));
        $published = new PublishedVerdict(
            $request->head,
            HeadStatus::Pending,
            'Waiting for the owner.',
            null,
            $token,
            null === $request->raisedBy ? $this->requestFor($listed, $changes, OutcomeCause::ProtectedPaths) : $this->text->ofVerdict($request, $changes, $this->shownAt($listed)),
            statusPublication: StatusPublication::Never,
            headCondition: HeadCondition::MustBeCurrent,
            raisedBy: $request->raisedBy,
        );

        return new OwnerAsk($changes, OutcomeCause::ProtectedPaths, OwnerAskStep::Asking, $published, $request->verdict);
    }

    // The author asked only for a head without protected paths, because a protected head needs the owner whoever opened it, while a dependency bot's needs the owner whatever it shows.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function causeOf(ListedHead $listed, ProtectedChanges $changes): ?OutcomeCause
    {
        if ($changes->touchesProtectedPaths()) {
            return OutcomeCause::ProtectedPaths;
        }

        if ($this->authorship->isCreatedByDependencyBot(new ChangeId($listed->change))) {
            return OutcomeCause::DependencyBot;
        }

        // Also for a head that was never read, because nobody knows what it changes.
        return $this->heads->showsNoDependencyDecision($listed) ? null : OutcomeCause::DependencyChange;
    }

    // Before every other step, because the head of a withdrawn later round was refused whatever the reviewers, the ledger or the forge say of it; after them again, because the mark can be set during the forge's reads.
    /**
     * @throws ChangeNotFound
     */
    private function stepOf(ReviewRound $round, LoopPublication $publication): OwnerAskStep
    {
        $step = $this->later->endTheWaitOf($round) ? OwnerAskStep::Withdrawn : $this->stepOfStandingApproval($round, $publication);

        return $this->later->endTheWaitOf($round) ? OwnerAskStep::Withdrawn : $step;
    }

    // The ledger before the forge, because a head already asked about or answered needs no read, and an approval withdrawn after the request must not ask a second time. The ledger again after the forge's answers, because the owner can answer during those reads. A reviewer that gave no verdict holds nothing, because the decision then stays the owner's.
    /**
     * @throws ChangeNotFound
     */
    private function stepOfStandingApproval(ReviewRound $round, LoopPublication $publication): OwnerAskStep
    {
        $head = $publication->verdict->head;
        $step = $this->recordedStepOf($round, $head)
            ?? ($publication->isOutvoted ? OwnerAskStep::Outvoted : $this->readiness->stepOf($round, $head));

        return OwnerAskStep::Asking === $step ? $this->recordedStepOf($round, $head) ?? $step : $step;
    }

    // Impure for the static analysis, because the watcher writes the owner's answer to the ledger while the forge is read, so two calls can differ.
    /**
     * @phpstan-impure
     */
    private function recordedStepOf(ReviewRound $round, CommitId $head): ?OwnerAskStep
    {
        $ask = $this->heads->protectedAskAt($round->project(), $round->change(), $head->hash);
        $state = $this->heads->protectedAskStateAt($round->project(), $round->change(), $head->hash);

        return match (true) {
            true === $ask?->isRequest() => OwnerAskStep::Asked,
            ProtectedAskState::Approved === $state, ProtectedAskState::SentBack === $state => OwnerAskStep::Answered,
            // Not after a send-back of an earlier head, because that answer settles the question and says nothing about this head.
            $ask instanceof ProtectedAsk && !$this->heads->isSentBackSinceTheQuestion(new ListedHead($round->project(), $round->change(), $head->hash)) => OwnerAskStep::Questioned,
            default => null,
        };
    }

    private function descriptionOf(OwnerAskStep $step, OutcomeCause $cause): string
    {
        return match ($step) {
            // Withdrawn beside it only to complete the match, because its status is never written.
            OwnerAskStep::Deferred, OwnerAskStep::Withdrawn => self::DEFERRED,
            OwnerAskStep::Queued => self::QUEUED,
            OwnerAskStep::Outvoted => self::OUTVOTED,
            OwnerAskStep::Answered => self::ANSWERED,
            OwnerAskStep::Asking, OwnerAskStep::Asked, OwnerAskStep::Questioned => match ($cause) {
                OutcomeCause::DependencyBot => self::BOT,
                OutcomeCause::DependencyChange => self::DEPENDENCY,
                default => self::PROTECTED,
            },
        };
    }

    private function requestFor(ListedHead $listed, ProtectedChanges $changes, OutcomeCause $cause): CommentBodies
    {
        $head = new CommitId($listed->head);
        if (OutcomeCause::DependencyBot === $cause) {
            return $this->text->ofDependencyBot($head);
        }

        return $this->text->of($head, $changes, $this->shownAt($listed));
    }

    // Null for a head whose decisions were never read, because that differs from one that shows none.
    /**
     * @return ?list<ShownDecision>
     */
    private function shownAt(ListedHead $listed): ?array
    {
        $read = $this->heads->ownerDecisionsReadAt($listed);

        return null === $read ? null : array_map(ShownDecision::recorded(...), $read);
    }

    private function askAbout(ReviewRound $round): ?ProtectedAsk
    {
        return $this->heads->protectedAskAt($round->project(), $round->change(), $round->identity()->commits->head->hash);
    }

    // Invalid UTF-8 substituted, because git allows any bytes in a file name and the line must still be written. The paths redacted, because a verdict's request is posted for a key-shaped name too and no ledger line is ever removed.
    private function payloadOf(ReviewRound $round, OwnerAsk $ask): string
    {
        return json_encode([
            'project' => $round->project(),
            'change' => $round->change(),
            'head' => $ask->verdict->head->hash,
            // The raising verdict's, because a request found on the forge can be from an earlier round than the one that records it.
            'round' => $ask->raisedBy->roundId ?? $round->id()->toRfc4122(),
            'paths' => [...$this->text->redacted($ask->changes)->paths],
            'unreadable' => $ask->changes->unreadable,
            'cause' => $ask->cause->value,
            // Without the judge's words, because no ledger line is ever removed and the stored round holds them.
            ...$ask->raisedBy instanceof AskAboutVerdict ? ['need' => $ask->raisedBy->need->value, 'reviewer' => $ask->raisedBy->role] : [],
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
    }
}
