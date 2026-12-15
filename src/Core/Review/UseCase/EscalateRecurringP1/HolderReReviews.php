<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\EscalateRecurringP1;

use Intakt\Core\Budget\Contract\DeployReviewAdmission;
use Intakt\Core\Budget\Contract\ReviewAdmissionClosed;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\EscalationOutcome;
use Intakt\Core\Review\Contract\EscalationVerdictKept;
use Intakt\Core\Review\Contract\EscalationVerdictReused;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\MarkVerdictsStale;
use Intakt\Core\Review\Contract\RecordedIdentityMalformed;
use Intakt\Core\Review\Contract\RequestedRound;
use Intakt\Core\Review\Contract\ReviewStarted;
use Intakt\Core\Review\Contract\RoundNotNext;
use Intakt\Core\Review\Contract\StartReview;
use Intakt\Core\Review\Contract\StartReviewAtHead;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\PullRequestClosed;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

// The next round of the change on the rejected round's head, because its reviewers get the rejection's reasons in their brief, so the holder can resolve the finding before a build is asked to fix it.
final readonly class HolderReReviews
{
    private const array KEPT = [
        LedgerEventKind::EscalationReviewed->value => EscalationVerdictKept::class,
        LedgerEventKind::EscalationVerdictReused->value => EscalationVerdictReused::class,
    ];

    public function __construct(
        private ReviewRounds $rounds,
        private Ledger $ledger,
        private LedgerPayloads $payloads,
        private MessageBusInterface $commands,
        private DeployReviewAdmission $admission,
    ) {
    }

    public function startAfterRejectionIn(string $roundId): void
    {
        $round = $this->rounds->stored($roundId);

        try {
            $this->startNextRoundAfter($round);
        } catch (RoundNotNext) {
            // Nothing more, because a newer round of the change, opened by another rejection or a new head, reviews it with the reasons in its brief.
        } catch (PullRequestClosed) {
            // Nothing more, because the start logged that the pull request was merged or closed, and a closed one needs no re-review.
        }

        // Also when nothing was started, because an earlier delivery may have started the round and stopped before it saw a withdrawal that came meanwhile.
        $this->withdrawWhenMarked($roundId);
    }

    private function startNextRoundAfter(ReviewRound $round): void
    {
        $next = $this->nextRoundAfter($round);

        if (!$next instanceof StartReviewAtHead) {
            return;
        }

        // Under the deploy's admission, because a round that ends in a rejection while a deploy holds rounds back must not start its re-review then; the message comes back and starts it once the drain is lifted.
        try {
            $this->admission->startWhileOpen(fn (): Envelope => $this->commands->dispatch($next));
        } catch (ReviewAdmissionClosed $closed) {
            throw ReReviewHeldBack::because($closed);
        }
    }

    // Null without a head or a source, because the round is then read from no repository; on a head whose verdicts were withdrawn, because the new round's approval would stand in for the withdrawn one; and after a rejection the escalation handler settled in an earlier round on this head, because that rejection started this head's re-review already and holding the finding again is its answer (a rejection the judging reused started nothing).
    private function nextRoundAfter(ReviewRound $round): ?StartReviewAtHead
    {
        $head = $this->headOf($round);
        $started = $this->startOf($round->id()->toRfc4122());

        if (!$head instanceof CommitId || !$started instanceof ReviewStarted || $round->hasStaleVerdicts() || $this->reReviewed($round)) {
            return null;
        }

        return new StartReviewAtHead($this->commandAfter($round, $started), $head);
    }

    private function headOf(ReviewRound $round): ?CommitId
    {
        try {
            return $round->identity()->commits->head;
        } catch (RecordedIdentityMalformed) {
            return null;
        }
    }

    // Read from the round's review_started, because the stored round keeps no repository and no labels and the dashboard starts a next round from the same record.
    private function startOf(string $roundId): ?ReviewStarted
    {
        foreach ($this->ledger->readMentioning(new Mentions($roundId)) as $recorded) {
            $started = LedgerEventKind::ReviewStarted === $recorded->event->kind ? $this->payloads->of($recorded, ReviewStarted::class) : null;

            if ($started instanceof ReviewStarted && $roundId === $started->round && null !== $started->repository && null !== $started->base) {
                return $started;
            }
        }

        return null;
    }

    // At most once per head, counted from rejections the escalation handler settled, not from rounds, because an ordinary earlier round, such as one started again from the dashboard, and a rejection the judging reused never started a re-review.
    private function reReviewed(ReviewRound $round): bool
    {
        $earlier = array_values(array_map(static fn (ReviewRound $other): string => $other->id()->toRfc4122(), array_filter($this->rounds->ofChange($round), static fn (ReviewRound $other): bool => $other->number() < $round->number() && $other->sharesHeadWith($round))));

        return [] !== $earlier && $this->rejectionKeptIn($earlier);
    }

    /**
     * @param non-empty-list<string> $rounds
     */
    private function rejectionKeptIn(array $rounds): bool
    {
        foreach ($this->ledger->readMentioning(new Mentions(...$rounds)) as $recorded) {
            $class = self::KEPT[$recorded->event->kind->value] ?? null;
            $kept = null === $class ? null : $this->payloads->of($recorded, $class);

            if ($this->settledByTheHandler($kept) && EscalationOutcome::Rejected === $kept->outcome && in_array($kept->round, $rounds, true)) {
                return true;
            }
        }

        return false;
    }

    // A reuse only when the escalation handler recorded it, because a rejection the judging reused queues nothing and starts no round, so it used up no re-review.
    /**
     * @phpstan-assert-if-true EscalationVerdictKept|EscalationVerdictReused $kept
     */
    private function settledByTheHandler(?object $kept): bool
    {
        return $kept instanceof EscalationVerdictKept || ($kept instanceof EscalationVerdictReused && true === $kept->settledQueued);
    }

    // With the labels of the rejected round, because they steer its panel and a re-review must not get a weaker one.
    private function commandAfter(ReviewRound $round, ReviewStarted $start): StartReview
    {
        $source = new ChangeSource((string) $start->repository, (string) $start->base);

        return new StartReview($round->project(), $round->task(), new RequestedRound($round->change(), $round->number() + 1, $source), $start->labels ?? new Labels());
    }

    // Marked again, because a withdrawal that came between the check and the start did not see the new round.
    private function withdrawWhenMarked(string $roundId): void
    {
        if ($this->rounds->stored($roundId)->hasStaleVerdicts()) {
            $this->commands->dispatch(new MarkVerdictsStale($roundId));
        }
    }
}
