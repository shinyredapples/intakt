<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Git\Contract\ProtectedHeads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Domain\ReviewRound;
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
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewTextHoldsSecret;

// The request at the end, once per head on the forge and in the ledger, for a head no question about its decisions covers, and only when nothing but the owner's approval is missing, because such a head of a pull request handed to Intakt merges only with that approval: docs/design/05-architecture/08-merge.md
final readonly class OwnerAsks
{
    private const string PROTECTED = 'Intakt approves this head; it touches protected paths and waits for the owner.';
    private const string BOT = 'Intakt approves this head; a dependency bot opened it, so it waits for the owner.';
    private const string DEPENDENCY = 'Intakt approves this head; its dependency change waits for the owner.';
    private const string DEFERRED = 'Intakt approves this head; the owner is asked once CI is green, no review is running and it merges with main.';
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
    ) {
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
    public function askFor(ReviewRound $round, LoopPublication $publication): ?OwnerAsk
    {
        $verdict = $publication->verdict;
        if (HeadStatus::Success !== $verdict->status || null === $verdict->comment || !$this->handed->isHandedToIntakt($round->project(), $round->change())) {
            return null;
        }

        $listed = new ListedHead($round->project(), $round->change(), $verdict->head->hash);
        // Before the request at the end, because a decision asked at first is not asked again, also when no watcher pass read the head yet.
        $this->early->askAbout($listed);
        $changes = $this->protected->of($round->project(), $verdict->head->hash);
        $cause = $this->causeOf($listed, $changes);
        if (!$cause instanceof OutcomeCause) {
            return null;
        }

        $step = $this->stepOf($round, $publication);
        $asks = OwnerAskStep::Asking === $step ? $this->requestFor($listed, $changes, $cause) : new CommentBodies();
        // Pending, never success, so Intakt's status cannot stand in for the owner's approval.
        $pending = new PublishedVerdict($verdict->head, HeadStatus::Pending, $this->descriptionOf($step, $cause), $verdict->comment, $verdict->token, $asks, $verdict->openFindings);

        // A request only while its head is current, because a push after the forge reads would leave the owner asked about a replaced head; the review comment it skips too is not missed, because the new head gets its own review.
        return new OwnerAsk($changes, $cause, $step, OwnerAskStep::Asking === $step ? $pending->onlyWhileCurrent() : $pending);
    }

    // For a head whose approval the forge shows without a request, also one the owner was asked about or answered early, because an early approval can still be given or withdrawn and nothing else would then ask about the head or correct its status.
    public function isStillOwedFor(ReviewRound $round): bool
    {
        return HeadStatus::Pending === $round->publishedStatus()
            && !$round->hasStaleVerdicts()
            && true !== $this->askAbout($round)?->isRequest()
            && !$this->later->endTheWaitOf($round);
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

    // The author asked only for a head without protected paths, because a protected head needs the owner whoever opened it, while a dependency bot's needs the owner whatever it shows. A head whose dependency change was never read counts as one the owner decides.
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

    // Not covered by its question once the owner sent back an earlier head that showed the same decision, because that answer settles the question and says nothing about this head. Impure for the static analysis, because the watcher writes the owner's answer to the ledger while the forge is read, so two calls can differ.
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
            $ask instanceof ProtectedAsk && !$this->heads->isSentBackSinceTheQuestion(new ListedHead($round->project(), $round->change(), $head->hash)) => OwnerAskStep::Questioned,
            default => null,
        };
    }

    // Without the findings for a dependency bot's head, because its one approval is asked for whatever the head shows.
    private function requestFor(ListedHead $listed, ProtectedChanges $changes, OutcomeCause $cause): CommentBodies
    {
        $dependencies = OutcomeCause::DependencyBot === $cause
            ? null
            : array_find(array_map(ShownDecision::recorded(...), $this->heads->ownerDecisionsReadAt($listed) ?? []), static fn (ShownDecision $decision): bool => OutcomeCause::DependencyChange === $decision->cause);

        return $this->text->of(new CommitId($listed->head), $changes, $cause, $dependencies);
    }

    private function askAbout(ReviewRound $round): ?ProtectedAsk
    {
        return $this->heads->protectedAskAt($round->project(), $round->change(), $round->identity()->commits->head->hash);
    }

    private function descriptionOf(OwnerAskStep $step, OutcomeCause $cause): string
    {
        return match ($step) {
            // Withdrawn beside it only to complete the match, because its status is never written.
            OwnerAskStep::Deferred, OwnerAskStep::Withdrawn => self::DEFERRED,
            OwnerAskStep::Outvoted => self::OUTVOTED,
            OwnerAskStep::Answered => self::ANSWERED,
            OwnerAskStep::Asking, OwnerAskStep::Asked, OwnerAskStep::Questioned => match ($cause) {
                OutcomeCause::DependencyBot => self::BOT,
                OutcomeCause::DependencyChange => self::DEPENDENCY,
                default => self::PROTECTED,
            },
        };
    }

    // Invalid UTF-8 substituted, because git allows any bytes in a file name and the line must still be written.
    private function payloadOf(ReviewRound $round, OwnerAsk $ask): string
    {
        return json_encode([
            'project' => $round->project(),
            'change' => $round->change(),
            'head' => $ask->verdict->head->hash,
            'round' => $round->id()->toRfc4122(),
            'paths' => [...$ask->changes->paths],
            'unreadable' => $ask->changes->unreadable,
            'cause' => $ask->cause->value,
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
    }
}
