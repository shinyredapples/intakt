<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\HandBudgetHeadToLanding;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

// One record per round, because the landing queue forgets a head it refused, and a message delivered again would then hand the same head over a second time.
final readonly class BudgetHandOffs
{
    // Past this nothing more is waited for, because a head neither in landing nor with its builder would stand still unseen.
    private const string WAITED_FOR = '+1 hour';

    // Short of WAITED_FOR, so no head is queued around the moment its review starts to send it back.
    private const string HANDED_OVER_WITHIN = '+55 minutes';

    // Counted from the judging alone, because every new change of the pull request restarts WAITED_FOR.
    private const string READ_WITHIN = '+3 hours';

    public function __construct(
        private Ledger $ledger,
        private RoundLedger $rows,
        private MessageBusInterface $commands,
        private ClockInterface $clock,
    ) {
    }

    // Called in the judging transaction, which the Doctrine queue shares, so a worker killed right after the judging loses no hand-off.
    public function queue(ReviewRound $round): void
    {
        $this->commands->dispatch(new HandBudgetHeadToLanding($round->id()->toRfc4122(), $this->clock->now()));
    }

    // Read by the caller while the head's review is published but its hand-off is open, because a rework started then would replace the head that is about to land.
    public function isAwaited(ReviewRound $round): bool
    {
        $publishedAt = $round->publishedAt();

        return $publishedAt instanceof DateTimeImmutable && !$this->isOverdue($publishedAt) && !$this->isSettled($round);
    }

    public function isOverdue(DateTimeImmutable $since): bool
    {
        return $since->modify(self::WAITED_FOR) <= $this->clock->now();
    }

    // The hour counts from the newest change if that is later than the judging, because one listed a moment ago is read by one of the next passes.
    public function isUnreadTooLong(DateTimeImmutable $decidedAt, DateTimeImmutable $changedAt): bool
    {
        return $this->isOverdue(max($decidedAt, $changedAt)) || $decidedAt->modify(self::READ_WITHIN) <= $this->clock->now();
    }

    public function isPastItsDeadline(ReviewRound $round): bool
    {
        $publishedAt = $round->publishedAt();

        return $publishedAt instanceof DateTimeImmutable && $publishedAt->modify(self::HANDED_OVER_WITHIN) <= $this->clock->now();
    }

    public function isSettled(ReviewRound $round): bool
    {
        return [] !== iterator_to_array($this->ledger->readOfKindAbout(LedgerEventKind::BudgetHeadSettled, $round->id()->toRfc4122()), false);
    }

    public function settle(ReviewRound $round, BudgetHeadOutcome $outcome): void
    {
        $this->rows->budgetHeadSettled(new BudgetHeadSettled($round->id()->toRfc4122(), $round->project(), $round->change(), $round->headHash(), $outcome));
    }
}
