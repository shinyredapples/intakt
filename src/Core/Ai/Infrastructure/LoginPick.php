<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\NoAccountEnabled;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\AccountRanking;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\LeftOutCause;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One pick among the usable accounts of one provider, or of several for a build that goes on after a limit, built for each login, so the Claude Code tokens and the kept Codex logins are picked by the same rules. Every account goes by its key, because two providers can each have an account of one name. An account a call may not use is read with the others and never picked, because its reset can be the earliest one the owner is told.
#[Exclude]
final readonly class LoginPick
{
    /** @var array<string, Account> */
    private array $accounts;

    // One provider also for a pick among several, because a refusal names one.
    /**
     * @param list<Account> $accounts
     * @param list<string>  $except
     */
    public function __construct(
        private Provider $provider,
        array $accounts,
        private array $except,
        private AccountCooldowns $cooldowns,
        private AccountRanking $ranking,
        private ClockInterface $clock,
    ) {
        $this->accounts = array_column(array_map(static fn (Account $account): array => [$account->key(), $account], $accounts), 1, 0);
    }

    /**
     * @throws EveryAccountCoolingDown
     * @throws EveryKeyRejected
     * @throws NoAccountEnabled
     */
    public function account(): Account
    {
        if ([] === $this->accounts) {
            throw new NoAccountEnabled($this->provider);
        }

        $this->ranking->record($this->pickOf($this->decided()));

        // Decided anew after the write and nothing of the pick is used again, because another worker's limit, reading or rejected key can land during it.
        $readings = $this->decided();
        $now = $this->clock->now();

        return array_first($this->openOf($readings, $now)) ?? throw new EveryAccountCoolingDown($this->provider, $this->secondsToWait($readings, $now));
    }

    // The rejections last, and the cooldown of a key seen rejected again after them, because nothing read before a rejection may decide it.
    /**
     * @return array<string, LoginReading>
     */
    private function decided(): array
    {
        $ranked = $this->ranked();
        $ends = $this->freeInstants($ranked);
        $rejected = $this->rejected();
        // Typed apart and recorded as no pick, because a wait brings nothing back when every key was rejected.
        $this->refuseWhenEveryKeyIsIn($rejected);

        $left = array_column(array_map(static fn (LeftOutAccount $left): array => [$left->account->key(), $left], $ranked->leftOut), 1, 0);
        $readings = [];
        foreach ($this->withRejectedReadAgain($ends, $rejected) as $key => $end) {
            $readings[$key] = new LoginReading($this->accounts[$key], $left[$key] ?? null, $end, in_array($key, $rejected, true), in_array($key, $this->except, true));
        }

        return $readings;
    }

    // Every usable login, also one that cools down, because the order must not depend on a cooldown read before it.
    private function ranked(): RankedAccounts
    {
        return $this->ranking->rank(array_values($this->accounts));
    }

    // In the order of the ranking, the accounts it left out last. One read of each cooldown decides whether the account can start, its login and its wait, because a cooldown that ends or starts between two reads would count as running for one and as over for the other. The stored instant and not the seconds, because the reads and checks that follow take time, which the seconds would not lose.
    /**
     * @return array<string, DateTimeImmutable|null>
     */
    private function freeInstants(RankedAccounts $ranked): array
    {
        $ends = [];
        foreach ([...$ranked->inOrder, ...array_map(static fn (LeftOutAccount $left): Account => $left->account, $ranked->leftOut)] as $account) {
            $ends[$account->key()] = $this->cooldowns->freeAt($account);
        }

        return $ends;
    }

    // Over the usable logins only, because isEveryAccountRejected() also counts the accounts whose variable is empty, and one of those would hide that no login is left.
    /**
     * @return list<string>
     */
    private function rejected(): array
    {
        return array_keys(array_filter($this->accounts, $this->cooldowns->isRejected(...)));
    }

    // Over the accounts the call may use, and never when there is none, because such a call waits for another login instead (EnvironmentAccountLogins).
    /**
     * @param list<string> $rejected
     */
    private function refuseWhenEveryKeyIsIn(array $rejected): void
    {
        $allowed = array_filter($this->accounts, fn (string $key): bool => !in_array($key, $this->except, true), ARRAY_FILTER_USE_KEY);

        if ([] !== $allowed && [] === array_diff(array_keys($allowed), $rejected)) {
            throw new EveryKeyRejected($this->provider);
        }
    }

    // Read again, because the cooldown of a key seen rejected was read before the rejection landed.
    /**
     * @param array<string, DateTimeImmutable|null> $ends
     * @param list<string>                          $rejected
     *
     * @return array<string, DateTimeImmutable|null>
     */
    private function withRejectedReadAgain(array $ends, array $rejected): array
    {
        foreach ($rejected as $key) {
            $ends[$key] = $this->cooldowns->freeAt($this->accounts[$key]);
        }

        return $ends;
    }

    // Left out is every account the login below would not be, except one the call may not use that nothing holds, because an account whose hold ended before the clock read is open for both. LoginReading decides the entry, and CoolingAccounts::withCooldowns() only adds the end of a running cooldown, by the same later-end rule as the wait, because the in-process call records by it.
    /**
     * @param array<string, LoginReading> $readings
     */
    private function pickOf(array $readings): RankedAccounts
    {
        $now = $this->clock->now();
        $leftOut = array_map(static fn (LoginReading $reading): ?LeftOutAccount => $reading->leftOutBesideACooldown($now), array_values($readings));
        $cooling = array_map(static fn (LoginReading $reading): ?LeftOutAccount => 0 < $reading->secondsCooling($now) ? new LeftOutAccount($reading->account, LeftOutCause::CoolingDown, $reading->freeAt) : null, array_values($readings));

        return CoolingAccounts::withCooldowns(new RankedAccounts($this->openOf($readings, $now), array_values(array_filter($leftOut))), array_values(array_filter($cooling)));
    }

    // For the recorded pick and the login alike, because two ways to choose would let them name different accounts.
    /**
     * @param array<string, LoginReading> $readings
     *
     * @return list<Account>
     */
    private function openOf(array $readings, DateTimeImmutable $now): array
    {
        $open = array_filter($readings, static fn (LoginReading $reading): bool => $reading->isOpen($now));

        return array_values(array_map(static fn (LoginReading $reading): Account => $reading->account, $open));
    }

    // At least a second, because a ceiling that has ended still needs a new ranking; the longest cooldown when no account has a wait, because no end is known then.
    /**
     * @param array<string, LoginReading> $readings
     */
    private function secondsToWait(array $readings, DateTimeImmutable $now): int
    {
        $waits = array_filter(array_map(static fn (LoginReading $reading): ?int => $reading->secondsToWait($now), $readings), is_int(...));

        return [] === $waits ? AccountCooldowns::LONGEST_SECONDS : max(1, min($waits));
    }
}
