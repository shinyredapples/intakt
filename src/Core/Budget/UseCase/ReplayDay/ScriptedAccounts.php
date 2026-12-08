<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\ReplayDay;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\EnabledAccounts;
use Intakt\Core\Ai\Contract\Provider;
use Override;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The pool of a replay is the accounts its script reads, because the install's own accounts say nothing about a scripted day.
#[Exclude]
final readonly class ScriptedAccounts implements EnabledAccounts
{
    /**
     * @param list<Account> $accounts
     */
    private function __construct(
        private array $accounts,
    ) {
    }

    /**
     * @param non-empty-list<ScriptedStep> $steps
     */
    public static function readBy(array $steps): self
    {
        $accounts = [];
        foreach ($steps as $step) {
            $account = 'read' === ($step->words[0] ?? null) ? self::accountOf($step->words[1] ?? '') : null;
            if ($account instanceof Account) {
                $accounts[$account->key()] = $account;
            }
        }

        return new self(array_values($accounts));
    }

    #[Override]
    public function of(Provider $provider): array
    {
        return array_values(array_filter($this->accounts, static fn (Account $account): bool => $account->provider === $provider));
    }

    // A malformed key is left out here because DayReplay refuses it with its line when the step runs.
    private static function accountOf(string $key): ?Account
    {
        $provider = Account::providerOfKey($key);
        $name = explode('.', $key, 2)[1] ?? '';

        return $provider instanceof Provider && 1 === preg_match(Account::NAME_PATTERN, $name) ? new Account($provider, $name) : null;
    }
}
