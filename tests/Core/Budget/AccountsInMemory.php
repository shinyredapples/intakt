<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\EnabledAccounts;
use Intakt\Core\Ai\Contract\Provider;
use Override;

final readonly class AccountsInMemory implements EnabledAccounts
{
    /** @var list<Account> */
    private array $accounts;

    public function __construct(Account ...$accounts)
    {
        $this->accounts = array_values($accounts);
    }

    #[Override]
    public function of(Provider $provider): array
    {
        return array_values(array_filter($this->accounts, static fn (Account $account): bool => $account->provider === $provider));
    }
}
