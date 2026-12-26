<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\MeasuredUse;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WeeklyUseMeter;
use Intakt\Core\Budget\Contract\WeeklyUseStart;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\WeeklyRoomForecast;
use Override;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(WeeklyUseMeter::class)]
final readonly class MeasuredWeeklyUseMeter implements WeeklyUseMeter
{
    public function __construct(
        private MeasuredUse $measured,
        private ClockInterface $clock,
    ) {
    }

    #[Override]
    public function startOf(Account $account): ?WeeklyUseStart
    {
        $at = $this->clock->now();
        $use = $this->trustedUseOf($account, $at);

        return $use instanceof WindowUse ? new WeeklyUseStart($account, $at, $use) : null;
    }

    #[Override]
    public function shareSince(WeeklyUseStart $start): ?float
    {
        $at = $this->clock->now();
        $end = $this->trustedUseOf($start->account, $at);

        if (!$end instanceof WindowUse || !$this->isTakenAfter($start, $end) || !$this->isOneWeekStillRunning($start->use, $end, $at)) {
            return null;
        }

        $usedPercent = $end->usage->usedPercent - $start->use->usage->usedPercent;

        // Use only grows within a week, so a fall means the vendor reset it early and the difference measures nothing.
        return $usedPercent < 0 ? null : $usedPercent / 100;
    }

    private function trustedUseOf(Account $account, DateTimeImmutable $at): ?WindowUse
    {
        $use = $this->measured->of($account, UsageWindow::Weekly, $at);

        return $use instanceof WindowUse && $use->trustedAt($at, CeilingStartGuard::TRUSTED_FOR_SECONDS) ? $use : null;
    }

    // By whole seconds, as readings are stored, because the start's own reading would otherwise come back as the end and measure a zero nobody read.
    private function isTakenAfter(WeeklyUseStart $start, WindowUse $end): bool
    {
        return $end->takenAt->getTimestamp() > $start->at->getTimestamp();
    }

    // Both resets still ahead, because a start whose reset has passed belongs to an earlier week even when the two resets lie within the drift of one.
    private function isOneWeekStillRunning(WindowUse $start, WindowUse $end, DateTimeImmutable $at): bool
    {
        $first = $start->usage->resetsAt;
        $last = $end->usage->resetsAt;

        return $first instanceof DateTimeImmutable
            && $last instanceof DateTimeImmutable
            && min($first, $last) > $at
            && abs($last->getTimestamp() - $first->getTimestamp()) <= WeeklyRoomForecast::SAME_RESET_WITHIN_SECONDS;
    }
}
