<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\EnabledAccounts;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\WeeklyBuildShares;
use Intakt\Core\Lanes\Contract\ExpiringRoom;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

// Read on every call, because the lane asks again under its admission lock and must see the readings stored since its walk.
#[AsAlias(ExpiringRoom::class)]
final readonly class MeasuredExpiringRoom implements ExpiringRoom
{
    public function __construct(
        private EnabledAccounts $accounts,
        private DoctrineMeasuredUse $measured,
        private WeeklyBuildShares $shares,
    ) {
    }

    // Null and not zero without a usable account, because no reading is not a free pass and not a measured end of the room either.
    #[Override]
    public function typicalBuilds(): ?float
    {
        $rooms = array_filter(array_map($this->typicalBuildsLeftOn(...), $this->buildAccounts()), is_float(...));

        return [] === $rooms ? null : array_sum($rooms);
    }

    private function typicalBuildsLeftOn(Account $account): ?float
    {
        $room = $this->measured->weeklyRoomOf($account);
        $typicalBuild = $this->shares->medianShareOf($account);

        // A median of zero is no usable unit, because any room counted in builds that cost nothing would be endless.
        if (null === $room || null === $typicalBuild || $typicalBuild <= 0.0) {
            return null;
        }

        return $room / $typicalBuild;
    }

    // Claude Code only, because room on another vendor's account takes no build of a Claude Code tier, and this figure does not tell the tiers apart.
    /**
     * @return list<Account>
     */
    private function buildAccounts(): array
    {
        return $this->accounts->of(Provider::ClaudeCode);
    }
}
