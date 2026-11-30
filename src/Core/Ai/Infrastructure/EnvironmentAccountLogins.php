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
            $logins[$name] = new AccountLogin(new Account(Provider::ClaudeCode, $name), $token);
        }
        $this->logins = $logins;
    }

    #[Override]
    public function claudeCode(): AccountLogin
    {
        $read = new ModelWaits(Provider::ClaudeCode, array_keys($this->logins), $this->cooldowns, $this->pinnedCooldowns, $this->clock)->withEnds(null);
        $free = array_map(static fn (string $name): Account => new Account(Provider::ClaudeCode, $name), array_keys($read->waits, 0, true));
        $cooling = new CoolingAccounts(Provider::ClaudeCode, $this->ranking);
        $decision = $cooling->pickOf($cooling->rankedWith($this->ranking->rank($free), $read->waits), $read);

        // Typed apart and recorded as no pick, because a wait brings nothing back when every key was rejected.
        if ($this->cooldowns->isEveryAccountRejected(Provider::ClaudeCode)) {
            throw new EveryKeyRejected(Provider::ClaudeCode);
        }

        $this->ranking->record($decision);
        $account = array_first($decision->inOrder) ?? throw new EveryAccountCoolingDown(Provider::ClaudeCode, $this->secondsUntilStartable($decision));

        return $this->logins[$account->name];
    }

    // Until the first left-out account can start again, because a shorter wait would only be refused again; at least a second, and at most the longest window, which also stands for an unknown end.
    private function secondsUntilStartable(RankedAccounts $decision): int
    {
        $now = $this->clock->now()->getTimestamp();
        $waits = array_map(static fn (LeftOutAccount $left): int => $left->resetsAt instanceof DateTimeImmutable ? $left->resetsAt->getTimestamp() - $now : AccountCooldowns::LONGEST_SECONDS, $decision->leftOut);

        return max(1, min([AccountCooldowns::LONGEST_SECONDS, ...$waits]));
    }
}
