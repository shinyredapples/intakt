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
use Intakt\Core\Ai\Contract\PinnedProviderCooldowns;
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
        private PinnedProviderCooldowns $pinnedCooldowns,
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

        $waits = new ModelWaits(Provider::ClaudeCode, array_keys($this->logins), $this->cooldowns, $this->pinnedCooldowns, $this->clock);
        $pick = $this->decision($waits);
        // Typed apart and recorded as no pick, because a wait brings nothing back when every key was rejected.
        $this->refuseWhenEveryKeyIsIn($this->rejected());
        $this->ranking->record($pick);

        // Decided anew after the write and nothing of the pick is used again, because another worker's limit, reading or rejected key can land during it.
        $decision = $this->decision($waits);
        $ends = $this->cooldownEnds($decision);
        $rejected = $this->rejected();
        $this->refuseWhenEveryKeyIsIn($rejected);
        // Read again, because the cooldown of a key seen rejected here was read before the rejection landed.
        foreach ($rejected as $name) {
            $ends[$name] = $this->cooldownEnd($this->logins[$name]->account);
        }

        $seconds = $this->secondsUntilStart($ends, $decision, $rejected);
        $first = array_search(0, $seconds, true);
        if (false === $first) {
            // The longest cooldown when the ranking names no account, because no end is known then.
            throw new EveryAccountCoolingDown(Provider::ClaudeCode, min([] === $seconds ? [AccountCooldowns::LONGEST_SECONDS] : $seconds));
        }

        return $this->logins[$first];
    }

    private function decision(ModelWaits $waits): RankedAccounts
    {
        // With the stored ends, because an end counted from whole seconds would be the ranking's recorded end, up to a second late.
        $read = new AccountWaits($waits->withEnds(null)->waits, array_map(fn (AccountLogin $login): DateTimeImmutable => $this->cooldownEnd($login->account), $this->logins));
        $free = array_map(static fn (string $name): Account => new Account(Provider::ClaudeCode, $name), array_keys($read->waits, 0, true));
        $cooling = new CoolingAccounts(Provider::ClaudeCode, $this->ranking);

        return $cooling->pickOf($cooling->rankedWith($this->ranking->rank($free), $read->waits), $read);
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

    // The ranked accounts first. Each cooldown is read once more as the last read, because the ranking reads the store after the cooldowns; the same read is the wait, so no account counts as free for one and as cooling for the other.
    /**
     * @return array<string, DateTimeImmutable>
     */
    private function cooldownEnds(RankedAccounts $decision): array
    {
        $ends = [];
        foreach ([...$decision->inOrder, ...array_map(static fn (LeftOutAccount $left): Account => $left->account, $decision->leftOut)] as $account) {
            $ends[$account->name] = $this->cooldownEnd($account);
        }

        return $ends;
    }

    // The stored instant and not the seconds, because the reads and checks that follow take time, which the seconds would not lose.
    private function cooldownEnd(Account $account): DateTimeImmutable
    {
        return $this->cooldowns->freeAt($account) ?? $this->clock->now();
    }

    // Zero for an account that can start, also one whose cooldown ended meanwhile. All from one clock read after every other read, because a wait read earlier is too long by what the later reads took. However far a reset is, because a shorter wait would only be refused again.
    /**
     * @param array<string, DateTimeImmutable> $ends
     * @param list<string>                     $rejected
     *
     * @return array<string, int>
     */
    private function secondsUntilStart(array $ends, RankedAccounts $decision, array $rejected): array
    {
        $now = $this->clock->now();
        $seconds = [];
        foreach ($ends as $name => $end) {
            // At least a second for a rejected key, because its cooldown alone does not bring it back.
            $seconds[$name] = max(in_array($name, $rejected, true) ? 1 : 0, $this->secondsTo($end, $now));
        }

        foreach ($decision->leftOut as $left) {
            $seconds[$left->account->name] = max($seconds[$left->account->name], $this->secondsLeftOut($left, $now));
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
