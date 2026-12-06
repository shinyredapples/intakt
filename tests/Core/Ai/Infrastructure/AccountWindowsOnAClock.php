<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\Provider;
use Override;
use Symfony\Component\Clock\ClockInterface;

// Account windows judged against a mocked clock, because the real store's rate limiter reads the system time; like the real store it keeps a running window and refuses a new one beside it, and keeps a rejected key's rejection until the window that runs ends, so a later cooldown never revives it.
final class AccountWindowsOnAClock implements AccountCooldowns
{
    /**
     * @var array<string, DateTimeImmutable>
     */
    private array $ends = [];

    /**
     * @var array<string, DateTimeImmutable>
     */
    private array $rejectedUntil = [];

    /**
     * @var array<string, DateTimeImmutable>
     */
    private array $limitedUntil = [];

    /**
     * @param array<string, list<string>> $accounts
     */
    public function __construct(private readonly ClockInterface $clock, private readonly array $accounts)
    {
    }

    #[Override]
    public function coolDown(Account $account, ?int $resetInSeconds): void
    {
        if ($this->start($account, $resetInSeconds ?? self::SECONDS_WITHOUT_RESET)) {
            $this->limitedUntil[$account->key()] = $this->ends[$account->key()];
        }
    }

    #[Override]
    public function coolDownUntilPlanResets(Account $account): void
    {
        $this->coolDown($account, null);
    }

    #[Override]
    public function coolDownAfterAFailure(Account $account): void
    {
        $this->start($account, self::SECONDS_WITHOUT_RESET);
    }

    // Like the real store, only a limit's own window counts as limited, so a marker never outlives the window it was set for.
    #[Override]
    public function isEveryCoolingAccountLimited(Provider $provider): bool
    {
        $cooling = array_values(array_filter(
            array_map(static fn (string $name): Account => new Account($provider, $name), $this->accounts[$provider->value] ?? []),
            fn (Account $account): bool => $this->isCoolingDown($account) && !$this->isRejected($account),
        ));

        return [] !== $cooling && array_all($cooling, fn (Account $account): bool => ($this->limitedUntil[$account->key()] ?? null)?->getTimestamp() === $this->ends[$account->key()]->getTimestamp());
    }

    #[Override]
    public function coolDownRejected(Account $account): void
    {
        $this->start($account, self::SECONDS_WITHOUT_RESET);
        $this->rejectedUntil[$account->key()] = $this->ends[$account->key()];
    }

    #[Override]
    public function answered(Account $account, DateTimeImmutable $sentAt): void
    {
    }

    #[Override]
    public function isCoolingDown(Account $account): bool
    {
        return 0 < $this->secondsUntilFree($account);
    }

    #[Override]
    public function isRejected(Account $account): bool
    {
        $until = $this->rejectedUntil[$account->key()] ?? null;

        return null !== $until && $until > $this->clock->now();
    }

    #[Override]
    public function isEveryAccountRejected(Provider $provider): bool
    {
        $names = $this->accounts[$provider->value] ?? [];

        return [] !== $names && array_all($names, fn (string $name): bool => $this->isRejected(new Account($provider, $name)));
    }

    #[Override]
    public function secondsUntilFree(Account $account): int
    {
        $end = $this->ends[$account->key()] ?? null;
        $left = null === $end ? 0 : $end->getTimestamp() - $this->clock->now()->getTimestamp();

        return max(0, $left);
    }

    #[Override]
    public function freeAt(Account $account): ?DateTimeImmutable
    {
        return $this->isCoolingDown($account) ? $this->ends[$account->key()] : null;
    }

    #[Override]
    public function secondsUntilAnAccountIsFree(Provider $provider): int
    {
        $waits = array_map(fn (string $name): int => $this->secondsUntilFree(new Account($provider, $name)), $this->accounts[$provider->value] ?? []);

        return [] === $waits ? 0 : min($waits);
    }

    private function start(Account $account, int $seconds): bool
    {
        if ($this->isCoolingDown($account)) {
            return false;
        }

        $this->ends[$account->key()] = $this->clock->now()->modify(sprintf('+%d seconds', $seconds));

        return true;
    }
}
