<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountPick;
use Intakt\Core\Budget\Contract\AccountPicks;
use Override;

// Keeps every pick as given, so a ranking test sees what was recorded without a ledger.
final class PicksInMemory implements AccountPicks
{
    /** @var list<AccountPick> */
    public private(set) array $recorded = [];

    /** @var list<AccountHandOff> */
    public private(set) array $handOffs = [];

    #[Override]
    public function record(AccountPick $pick): void
    {
        $this->recorded[] = $pick;
    }

    #[Override]
    public function latestOf(Provider $provider): ?AccountPick
    {
        return array_last(array_values(array_filter($this->recorded, static fn (AccountPick $pick): bool => $provider === $pick->provider)));
    }

    #[Override]
    public function recordHandOff(AccountHandOff $handOff): void
    {
        $this->handOffs[] = $handOff;
    }

    #[Override]
    public function latestHandOffOf(Provider $provider): ?AccountHandOff
    {
        return array_last(array_values(array_filter($this->handOffs, static fn (AccountHandOff $handOff): bool => $provider === $handOff->left->provider)));
    }
}
