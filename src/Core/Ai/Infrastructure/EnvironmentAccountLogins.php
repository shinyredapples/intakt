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
        $this->ranking->record($this->pickOf($ranked, $this->readOf($ends, $rejected, $this->clock->now())));

        // Decided anew after the write and nothing of the pick is used again, because another worker's limit, reading or rejected key can land during it.
        $ranked = $this->ranked();
        $ends = $this->freeInstants($ranked);
        $rejected = $this->rejected();
        $this->refuseWhenEveryKeyIsIn($rejected);
        $ends = $this->withRejectedReadAgain($ends, $rejected);

        $seconds = $this->secondsUntilStart($ends, $ranked, $rejected);
        $first = array_search(0, $seconds, true);
        if (false === $first) {
            // The longest cooldown when the ranking names no account, because no end is known then.
            throw new EveryAccountCoolingDown(Provider::ClaudeCode, min([] === $seconds ? [AccountCooldowns::LONGEST_SECONDS] : $seconds));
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

    // A key seen rejected waits as one that cools down, so the recorded pick never names it and lists it as left out.
    /**
     * @param array<string, DateTimeImmutable|null> $ends
     * @param list<string>                          $rejected
     */
    private function readOf(array $ends, array $rejected, DateTimeImmutable $now): AccountWaits
    {
        return new AccountWaits(
            $this->waitsOf($ends, $rejected, $now),
            array_map(static fn (?DateTimeImmutable $end): DateTimeImmutable => $end ?? $now, $ends),
        );
    }

    private function pickOf(RankedAccounts $ranked, AccountWaits $read): RankedAccounts
    {
        $open = array_values(array_filter($ranked->inOrder, static fn (Account $account): bool => 0 === $read->waits[$account->name]));

        return new CoolingAccounts(Provider::ClaudeCode, $this->ranking)->pickOf(new RankedAccounts($open, $ranked->leftOut), $read);
    }

    // Zero for an account that can start, also one whose cooldown ended meanwhile. All from one clock read after every other read, because a wait read earlier is too long by what the later reads took. However far a reset is, because a shorter wait would only be refused again.
    /**
     * @param array<string, DateTimeImmutable|null> $ends
     * @param list<string>                          $rejected
     *
     * @return array<string, int>
     */
    private function secondsUntilStart(array $ends, RankedAccounts $ranked, array $rejected): array
    {
        $now = $this->clock->now();
        $seconds = $this->waitsOf($ends, $rejected, $now);
        foreach ($ranked->leftOut as $left) {
            $seconds[$left->account->name] = max($seconds[$left->account->name], $this->secondsLeftOut($left, $now));
        }

        return $seconds;
    }

    // One helper for the recorded pick and the login, because two ways to count a wait would let them name different accounts.
    /**
     * @param array<string, DateTimeImmutable|null> $ends
     * @param list<string>                          $rejected
     *
     * @return array<string, int>
     */
    private function waitsOf(array $ends, array $rejected, DateTimeImmutable $now): array
    {
        $seconds = [];
        foreach ($ends as $name => $end) {
            // At least a second for a rejected key, because its cooldown alone does not bring it back.
            $seconds[$name] = max(in_array($name, $rejected, true) ? 1 : 0, $this->secondsTo($end ?? $now, $now));
        }

        return $seconds;
    }

    // Rounded up, because a wait that ends a fraction of a second before the end is refused once more.
    private function secondsTo(DateTimeImmutable $end, DateTimeImmutable $now): int
    {
        return max(0, $end->getTimestamp() - $now->getTimestamp() + ($end->format('u') > $now->format('u') ? 1 : 0));
    }

    // At least a second at a ceiling, because only a ranking can say it is free again; none once a cooldown has ended, because its end is all that held the account, a Budget hold's end too, which the cooldown read does not know. An unknown end stands for the longest cooldown.
    private function secondsLeftOut(LeftOutAccount $left, DateTimeImmutable $now): int
    {
        $seconds = $left->resetsAt instanceof DateTimeImmutable ? $this->secondsTo($left->resetsAt, $now) : AccountCooldowns::LONGEST_SECONDS;

        return LeftOutCause::CoolingDown === $left->cause ? $seconds : max(1, $seconds);
    }
}
