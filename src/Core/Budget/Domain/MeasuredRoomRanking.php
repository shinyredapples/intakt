<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\AccountPick;
use Intakt\Core\Budget\Contract\AccountPicks;
use Intakt\Core\Budget\Contract\AccountRanking;
use Intakt\Core\Budget\Contract\Holds;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\LeftOutCause;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Intakt\Core\Budget\Contract\UsageWindow;
use Override;
use Symfony\Component\Clock\ClockInterface;

// No tier step of its own, because the caller lists the accounts by their tier and then in the owner's order, so the place in the list is the tie-break after the reset.
final readonly class MeasuredRoomRanking implements AccountRanking
{
    public function __construct(
        private Holds $holds,
        private CeilingStartGuard $ceilings,
        private AccountPicks $picks,
        private ClockInterface $clock,
    ) {
    }

    #[Override]
    public function rank(array $accounts): RankedAccounts
    {
        $cooling = array_map($this->holds->coolingDownUntil(...), $accounts);
        $rooms = array_map($this->ceilings->roomOf(...), $accounts, $cooling);
        $verdicts = array_map($this->leftOutOf(...), $accounts, $rooms, $cooling);
        $open = array_keys(array_filter($verdicts, static fn (?LeftOutAccount $left): bool => !$left instanceof LeftOutAccount));
        usort($open, static fn (int $one, int $other): int => self::sortKey($accounts[$one], $rooms[$one], $one) <=> self::sortKey($accounts[$other], $rooms[$other], $other));

        return new RankedAccounts(array_map(static fn (int $position): Account => $accounts[$position], $open), array_values(array_filter($verdicts)));
    }

    // The best account is the one a call starts on; a ranking of no account names no provider, so there is nothing to record.
    #[Override]
    public function record(RankedAccounts $ranked): void
    {
        $provider = (array_first($ranked->inOrder) ?? array_first($ranked->leftOut)?->account)?->provider;
        if (!$provider instanceof Provider) {
            return;
        }

        $this->picks->record(new AccountPick($provider, array_first($ranked->inOrder), $ranked->leftOut, $this->clock->now()));
    }

    private function leftOutOf(Account $account, AccountRoom $room, ?DateTimeImmutable $coolingUntil): ?LeftOutAccount
    {
        $ceiling = match ($room->atCeiling) {
            UsageWindow::Weekly => LeftOutCause::AtWeeklyCeiling,
            UsageWindow::FiveHour => LeftOutCause::AtShortWindowCeiling,
            null => null,
        };

        if ($coolingUntil instanceof DateTimeImmutable && $this->holdEndsLast($coolingUntil, $ceiling, $room)) {
            return new LeftOutAccount($account, LeftOutCause::CoolingDown, $coolingUntil);
        }

        return $ceiling instanceof LeftOutCause ? new LeftOutAccount($account, $ceiling, $room->resetsAt) : null;
    }

    // The hold or a fresh ceiling, whichever ends last, names the cause and the reset, because the account starts again only once both have ended; the ceiling's release was searched from the hold's end on, so a ceiling free at that end names the hold; a ceiling with no named reset counts as last, since the hold's end alone would promise a start the ceiling still refuses.
    private function holdEndsLast(DateTimeImmutable $coolingUntil, ?LeftOutCause $ceiling, AccountRoom $room): bool
    {
        return !$ceiling instanceof LeftOutCause || ($room->resetsAt instanceof DateTimeImmutable && $room->resetsAt <= $coolingUntil);
    }

    // Subscription before paid, because a paid account is never spent while a subscription has room; trusted before unknown, because an old reading may hide a spent window; soonest reset next, because room left at a reset is lost.
    /**
     * @return list<int>
     */
    private static function sortKey(Account $account, AccountRoom $room, int $position): array
    {
        return [$account->provider->spendsAPlan() ? 0 : 1, $room->trusted ? 0 : 1, $room->resetsAt instanceof DateTimeImmutable ? $room->resetsAt->getTimestamp() : PHP_INT_MAX, $position];
    }
}
