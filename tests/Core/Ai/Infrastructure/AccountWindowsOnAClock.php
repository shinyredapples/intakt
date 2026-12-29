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
     * @var array<string, DateTimeImmutable>
     */
    private array $limitedSince = [];

    /**
     * @param array<string, list<string>> $accounts
     */
    public function __construct(private readonly ClockInterface $clock, private readonly array $accounts)
    {
    }

    #[Override]
    public function coolDown(Account $account, ?int $resetInSeconds): void
    {
        $this->startWindow($account, $resetInSeconds);
        unset($this->limitedUntil[$account->key()]);
    }

    #[Override]
    public function coolDownLimited(Account $account, ?int $resetInSeconds): void
    {
        if ($this->startWindow($account, $resetInSeconds)) {
            $this->limitedUntil[$account->key()] = $this->ends[$account->key()];
            $this->limitedSince[$account->key()] = $this->clock->now();
        }
    }

    #[Override]
    public function coolDownUntilPlanResets(Account $account, ?string $cliMessage = null, ?DateTimeImmutable $jobStartedAt = null): void
    {
        $this->coolDownLimited($account, null);
    }

    #[Override]
    public function coolDownRejected(Account $account): void
    {
        $this->startWindow($account, null);
        $this->rejectedUntil[$account->key()] = $this->ends[$account->key()];
        unset($this->limitedUntil[$account->key()]);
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
    public function isLimited(Account $account, DateTimeImmutable $readAt): bool
    {
        $until = $this->limitedUntil[$account->key()] ?? null;
        $since = $this->limitedSince[$account->key()] ?? null;

        return null !== $until && $until > $this->clock->now() && null !== $since && $since <= $readAt && !$this->isRejected($account);
    }

    #[Override]
    public function isEveryAccountLimited(Provider $provider, DateTimeImmutable $readAt): bool
    {
        $names = $this->accounts[$provider->value] ?? [];

        return [] !== $names && array_all($names, fn (string $name): bool => $this->isLimited(new Account($provider, $name), $readAt));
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

    // Like the real store, a window beside a running one is refused, so only the window this call started carries its limit mark.
    private function startWindow(Account $account, ?int $resetInSeconds): bool
    {
        if ($this->isCoolingDown($account)) {
            return false;
        }

        $this->ends[$account->key()] = $this->clock->now()->modify(sprintf('+%d seconds', $resetInSeconds ?? self::SECONDS_WITHOUT_RESET));

        return true;
    }
}
