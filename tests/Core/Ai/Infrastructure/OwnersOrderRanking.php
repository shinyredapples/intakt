<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountRanking;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Override;

// Stands in because a test about something else than measured room needs every account ranked in the owner's order.
final readonly class OwnersOrderRanking implements AccountRanking
{
    #[Override]
    public function rank(array $accounts): RankedAccounts
    {
        return new RankedAccounts($accounts, []);
    }

    // Records nothing, because the tests that use it are about the call and not the pick.
    #[Override]
    public function record(RankedAccounts $ranked): void
    {
    }

    #[Override]
    public function recordHandOff(AccountHandOff $handOff): void
    {
    }
}
