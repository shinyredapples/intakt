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
            // An emptied variable is no login, because the CLI could not sign in with it.
            if ('' !== trim($token)) {
                $logins[$name] = new AccountLogin(new Account(Provider::ClaudeCode, $name), $token);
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
        $decision = $this->decision($waits);
        // Typed apart and recorded as no pick, because a wait brings nothing back when every key was rejected.
        $this->refuseRejectedKeys();
        $this->ranking->record($decision);
        // Each account is read again right before its login is given, because another worker's limit can have cooled it since the decision read it.
        $account = array_find($decision->inOrder, static fn (Account $ranked): bool => 0 === $waits->ofAccount($ranked, null));

        if (!$account instanceof Account) {
            // Decided anew when accounts were free before, because the decision that found them free holds no wait for them.
            $left = [] === $decision->inOrder ? $decision : $this->decision($waits);
            // Asked again after the last read of the cooldowns, because a call in flight can reject the last key while the pick is recorded.
            $this->refuseRejectedKeys();

            throw new EveryAccountCoolingDown(Provider::ClaudeCode, $this->secondsUntilStartable($left));
        }

        return $this->logins[$account->name];
    }

    private function decision(ModelWaits $waits): RankedAccounts
    {
        $read = $waits->withEnds(null);
        $free = array_map(static fn (string $name): Account => new Account(Provider::ClaudeCode, $name), array_keys($read->waits, 0, true));
        $cooling = new CoolingAccounts(Provider::ClaudeCode, $this->ranking);

        return $cooling->pickOf($cooling->rankedWith($this->ranking->rank($free), $read->waits), $read);
    }

    // Over the usable logins only, because isEveryAccountRejected() also counts the accounts whose variable is empty, and one of those would hide that no login is left.
    private function refuseRejectedKeys(): void
    {
        if (array_all($this->logins, fn (AccountLogin $login): bool => $this->cooldowns->isRejected($login->account))) {
            throw new EveryKeyRejected(Provider::ClaudeCode);
        }
    }

    // Until the first left-out account can start again, however far its reset is, because a shorter wait would only be refused again; an unknown end stands for the longest cooldown, and an account free again by now for a second.
    private function secondsUntilStartable(RankedAccounts $decision): int
    {
        if ([] !== $decision->inOrder) {
            return 1;
        }

        $waits = array_map($this->secondsUntilReset(...), $decision->leftOut);

        return [] === $waits ? AccountCooldowns::LONGEST_SECONDS : min($waits);
    }

    // Rounded up, because a wait that ends a fraction of a second before the reset is refused once more.
    private function secondsUntilReset(LeftOutAccount $left): int
    {
        if (!$left->resetsAt instanceof DateTimeImmutable) {
            return AccountCooldowns::LONGEST_SECONDS;
        }

        $now = $this->clock->now();

        return max(1, $left->resetsAt->getTimestamp() - $now->getTimestamp() + ($left->resetsAt->format('u') > $now->format('u') ? 1 : 0));
    }
}
