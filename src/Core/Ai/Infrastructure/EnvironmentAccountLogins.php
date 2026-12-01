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
use Intakt\Core\Budget\Contract\LeftOutCause;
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

        $ranked = $this->ranked();
        $ends = $this->freeInstants($ranked);
        $rejected = $this->rejected();
        // Typed apart and recorded as no pick, because a wait brings nothing back when every key was rejected.
        $this->refuseWhenEveryKeyIsIn($rejected);
        $ends = $this->withRejectedReadAgain($ends, $rejected);
        $this->ranking->record($this->pickOf($ranked, $ends, $rejected));

        // Decided anew after the write and nothing of the pick is used again, because another worker's limit, reading or rejected key can land during it.
        $ranked = $this->ranked();
        $ends = $this->freeInstants($ranked);
        $rejected = $this->rejected();
        $this->refuseWhenEveryKeyIsIn($rejected);
        $ends = $this->withRejectedReadAgain($ends, $rejected);

        $seconds = $this->secondsUntilStart($ends, $ranked, $this->clock->now());
        $first = array_first($this->openOf($seconds, $ranked, $rejected));
        if (null === $first) {
            throw new EveryAccountCoolingDown(Provider::ClaudeCode, $this->secondsToWait($seconds, $rejected));
        }

        return $this->logins[$first];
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

    // An account whose hold ended before the clock read is open and no longer left out, because the login is given by the same count. A key seen rejected waits as one that cools down, so the pick never names it and lists it as left out.
    /**
     * @param array<string, DateTimeImmutable|null> $ends
     * @param list<string>                          $rejected
     */
    private function pickOf(RankedAccounts $ranked, array $ends, array $rejected): RankedAccounts
    {
        $now = $this->clock->now();
        $open = $this->openOf($this->secondsUntilStart($ends, $ranked, $now), $ranked, $rejected);
        $leftOut = array_values(array_filter($ranked->leftOut, static fn (LeftOutAccount $left): bool => !in_array($left->account->name, $open, true)));

        $cooling = $this->secondsCooling($ends, $now);
        foreach ($rejected as $name) {
            $cooling[$name] = max(1, $cooling[$name]);
        }

        $read = new AccountWaits($cooling, array_map(static fn (?DateTimeImmutable $end): DateTimeImmutable => $end ?? $now, $ends));

        return new CoolingAccounts(Provider::ClaudeCode, $this->ranking)->pickOf(new RankedAccounts(array_map(fn (string $name): Account => $this->logins[$name]->account, $open), $leftOut), $read);
    }

    // Zero once nothing holds the account any more, also one whose cooldown ended meanwhile. All from one clock read after every other read, because a wait read earlier is too long by what the later reads took. However far a reset is, because a shorter wait would only be refused again.
    /**
     * @param array<string, DateTimeImmutable|null> $ends
     *
     * @return array<string, int>
     */
    private function secondsUntilStart(array $ends, RankedAccounts $ranked, DateTimeImmutable $now): array
    {
        $seconds = $this->secondsCooling($ends, $now);
        foreach ($ranked->leftOut as $left) {
            // The longest cooldown for an unknown end, because no shorter one is known to be enough. A Budget hold's end too, because the cooldown read does not know it.
            $held = $left->resetsAt instanceof DateTimeImmutable ? $this->secondsTo($left->resetsAt, $now) : AccountCooldowns::LONGEST_SECONDS;
            $seconds[$left->account->name] = max($seconds[$left->account->name], $held);
        }

        return $seconds;
    }

    /**
     * @param array<string, DateTimeImmutable|null> $ends
     *
     * @return array<string, int>
     */
    private function secondsCooling(array $ends, DateTimeImmutable $now): array
    {
        return array_map(fn (?DateTimeImmutable $end): int => $this->secondsTo($end ?? $now, $now), $ends);
    }

    // For the recorded pick and the login alike, because two ways to choose would let them name different accounts. Never a key seen rejected, and never an account at a ceiling, because only a ranking can say that one is free again; an ended cooldown frees the account, because its end is all that held it.
    /**
     * @param array<string, int> $seconds
     * @param list<string>       $rejected
     *
     * @return list<string>
     */
    private function openOf(array $seconds, RankedAccounts $ranked, array $rejected): array
    {
        $ceilings = array_filter($ranked->leftOut, static fn (LeftOutAccount $left): bool => LeftOutCause::CoolingDown !== $left->cause);
        $atCeiling = array_map(static fn (LeftOutAccount $left): string => $left->account->name, $ceilings);

        return array_values(array_diff(array_keys($seconds, 0, true), $rejected, $atCeiling));
    }

    // Without a rejected key that nothing holds, because no wait brings that one back; at least a second, because a ceiling that has ended still needs a new ranking; the longest cooldown when the ranking names no account, because no end is known then.
    /**
     * @param array<string, int> $seconds
     * @param list<string>       $rejected
     */
    private function secondsToWait(array $seconds, array $rejected): int
    {
        $waits = array_diff_key($seconds, array_flip(array_intersect(array_keys($seconds, 0, true), $rejected)));

        return [] === $waits ? AccountCooldowns::LONGEST_SECONDS : max(1, min($waits));
    }

    // Rounded up, because a wait that ends a fraction of a second before the end is refused once more.
    private function secondsTo(DateTimeImmutable $end, DateTimeImmutable $now): int
    {
        return max(0, $end->getTimestamp() - $now->getTimestamp() + ($end->format('u') > $now->format('u') ? 1 : 0));
    }
}
