<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\AccountLogins;
use Intakt\Core\Ai\Contract\AiServices;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\NoAccountEnabled;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\AccountRanking;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Override;
use SensitiveParameter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class EnvironmentAccountLogins implements AccountLogins
{
    /** @var array<string, AccountLogin> */
    private array $logins;

    /**
     * @param array<string, string> $tokens
     */
    public function __construct(
        #[Autowire(param: AiServices::CLAUDE_CODE_TOKENS)]
        #[SensitiveParameter]
        array $tokens,
        private AccountCooldowns $cooldowns,
        private AccountRanking $ranking,
        private ClockInterface $clock,
    ) {
        $logins = [];
        // No plain tokens, because a trace prints the objects its frames were called with and everything they hold.
        foreach ($tokens as $name => $token) {
            // Trimmed, because the CLI could not sign in with a token that carries a trailing newline, nor with an emptied variable.
            $trimmed = trim($token);
            if ('' !== $trimmed) {
                $logins[$name] = new AccountLogin(new Account(Provider::ClaudeCode, $name), $trimmed);
            }
        }
        $this->logins = $logins;
    }

    #[Override]
    public function claudeCode(): AccountLogin
    {
        if ([] === $this->logins) {
            throw new NoAccountEnabled(Provider::ClaudeCode);
        }

        $this->ranking->record($this->pickOf($this->decided()));

        // Decided anew after the write and nothing of the pick is used again, because another worker's limit, reading or rejected key can land during it.
        $readings = $this->decided();
        $now = $this->clock->now();
        $first = array_first($this->openOf($readings, $now));
        if (null === $first) {
            throw new EveryAccountCoolingDown(Provider::ClaudeCode, $this->secondsToWait($readings, $now));
        }

        return $this->logins[$first->name];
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

        $left = array_column(array_map(static fn (LeftOutAccount $left): array => [$left->account->name, $left], $ranked->leftOut), 1, 0);
        $readings = [];
        foreach ($this->withRejectedReadAgain($ends, $rejected) as $name => $end) {
            $readings[$name] = new LoginReading($this->logins[$name]->account, $left[$name] ?? null, $end, in_array($name, $rejected, true));
        }

        return $readings;
    }

    // Every usable login, also one that cools down, because the order must not depend on a cooldown read before it.
    private function ranked(): RankedAccounts
    {
        return $this->ranking->rank(array_map(static fn (AccountLogin $login): Account => $login->account, array_values($this->logins)));
    }

    // In the order of the ranking, the accounts it left out last. One read of each cooldown decides whether the account can start, its login and its wait, because a cooldown that ends or starts between two reads would count as running for one and as over for the other. The stored instant and not the seconds, because the reads and checks that follow take time, which the seconds would not lose.
    /**
     * @return array<string, DateTimeImmutable|null>
     */
    private function freeInstants(RankedAccounts $ranked): array
    {
        $ends = [];
        foreach ([...$ranked->inOrder, ...array_map(static fn (LeftOutAccount $left): Account => $left->account, $ranked->leftOut)] as $account) {
            $ends[$account->name] = $this->cooldowns->freeAt($account);
        }

        return $ends;
    }

    // Over the usable logins only, because isEveryAccountRejected() also counts the accounts whose variable is empty, and one of those would hide that no login is left.
    /**
     * @return list<string>
     */
    private function rejected(): array
    {
        return array_keys(array_filter($this->logins, fn (AccountLogin $login): bool => $this->cooldowns->isRejected($login->account)));
    }

    /**
     * @param list<string> $rejected
     */
    private function refuseWhenEveryKeyIsIn(array $rejected): void
    {
        if (count($rejected) === count($this->logins)) {
            throw new EveryKeyRejected(Provider::ClaudeCode);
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
        foreach ($rejected as $name) {
            $ends[$name] = $this->cooldowns->freeAt($this->logins[$name]->account);
        }

        return $ends;
    }

    // Left out is every account the login below would not be, because an account whose hold ended before the clock read is open for both. LoginReading decides the entry, and CoolingAccounts::pickOf() only adds the end of a running cooldown, by the same later-end rule as the wait, because the in-process call records by it.
    /**
     * @param array<string, LoginReading> $readings
     */
    private function pickOf(array $readings): RankedAccounts
    {
        $now = $this->clock->now();
        $leftOut = array_map(static fn (LoginReading $reading): ?LeftOutAccount => $reading->leftOutBesideACooldown($now), array_values($readings));
        $read = new AccountWaits(
            array_map(static fn (LoginReading $reading): int => $reading->secondsCooling($now), $readings),
            array_map(static fn (LoginReading $reading): DateTimeImmutable => $reading->freeAt ?? $now, $readings),
        );

        return new CoolingAccounts(Provider::ClaudeCode, $this->ranking)->pickOf(new RankedAccounts($this->openOf($readings, $now), array_values(array_filter($leftOut))), $read);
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
