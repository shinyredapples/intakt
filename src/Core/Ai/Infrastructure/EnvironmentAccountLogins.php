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
        $seconds = $this->secondsUntilStart($this->decision($waits), $waits);
        $rejected = $this->rejected();
        $this->refuseWhenEveryKeyIsIn($rejected);
        // Never zero for a key seen rejected here, because its cooldown was read as over before the rejection landed.
        foreach ($rejected as $name) {
            $seconds[$name] = max(1, $seconds[$name] ?? 0, $waits->ofAccount($this->logins[$name]->account, null));
        }

        $first = array_search(0, $seconds, true);
        if (false === $first) {
            // The longest cooldown when the ranking names no account, because no end is known then.
            throw new EveryAccountCoolingDown(Provider::ClaudeCode, min([] === $seconds ? [AccountCooldowns::LONGEST_SECONDS] : $seconds));
        }

        return $this->logins[$first];
    }

    private function decision(ModelWaits $waits): RankedAccounts
    {
        $read = $waits->withEnds(null);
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

    // Zero for an account that can start, the ranked ones first, then one whose cooldown ended while the ranking ran. Each cooldown is read once more as the last read, because the ranking reads the store after the cooldowns; the same read is the wait, so no account counts as free for one and as cooling for the other. However far a reset is, because a shorter wait would only be refused again.
    /**
     * @return array<string, int>
     */
    private function secondsUntilStart(RankedAccounts $decision, ModelWaits $waits): array
    {
        $seconds = [];
        foreach ($decision->inOrder as $account) {
            $seconds[$account->name] = $waits->ofAccount($account, null);
        }

        foreach ($decision->leftOut as $left) {
            $seconds[$left->account->name] = max($waits->ofAccount($left->account, null), $this->secondsLeftOut($left));
        }

        return $seconds;
    }

    // At least a second at a ceiling, because only a ranking can say it is free again; none once a cooldown has ended, because its end is all that held the account, a Budget hold's end too, which the cooldown read does not know.
    private function secondsLeftOut(LeftOutAccount $left): int
    {
        return LeftOutCause::CoolingDown === $left->cause ? $this->secondsUntilReset($left) : max(1, $this->secondsUntilReset($left));
    }

    // An unknown end stands for the longest cooldown. Rounded up, because a wait that ends a fraction of a second before the reset is refused once more.
    private function secondsUntilReset(LeftOutAccount $left): int
    {
        if (!$left->resetsAt instanceof DateTimeImmutable) {
            return AccountCooldowns::LONGEST_SECONDS;
        }

        $now = $this->clock->now();

        return max(0, $left->resetsAt->getTimestamp() - $now->getTimestamp() + ($left->resetsAt->format('u') > $now->format('u') ? 1 : 0));
    }
}
