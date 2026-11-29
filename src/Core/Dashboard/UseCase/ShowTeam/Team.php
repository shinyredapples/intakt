<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ShowTeam;

use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountPick;

final readonly class Team
{
    /**
     * @param list<TeamAccount>    $accounts
     * @param list<AccountPick>    $picks
     * @param list<AccountHandOff> $handOffs
     */
    public function __construct(
        public array $accounts,
        public array $picks,
        public array $handOffs,
    ) {
    }
}
