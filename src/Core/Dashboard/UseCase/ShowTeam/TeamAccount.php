<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ShowTeam;

use Intakt\Core\Ai\Contract\Account;

final readonly class TeamAccount
{
    /**
     * @param list<TeamRole>      $roles
     * @param list<AccountWindow> $windows
     */
    // No paid spend for a subscription, because it bills no use.
    public function __construct(
        public Account $account,
        public AccountState $state,
        public array $roles,
        public array $windows,
        public ?PaidSpend $spend,
    ) {
    }
}
