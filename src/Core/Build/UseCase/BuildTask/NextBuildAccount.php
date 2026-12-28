<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\AccountLogins;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\NoAccountEnabled;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountPicks;
use Intakt\Core\Budget\Contract\HandOffCause;
use Intakt\Core\Build\UseCase\RunBuildJob\AccountLimit;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildErrorLog;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Throwable;

// The pick of a build start again, because the limited account cools down first and the ranking then leaves it out by itself.
final readonly class NextBuildAccount
{
    public function __construct(
        private AccountLogins $logins,
        private AccountCooldowns $cooldowns,
        private AccountPicks $picks,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    // Also after a job that finished its work, because the account stands at its limit all the same and the next job must not start on it.
    public function coolDown(BuildJobOutcome $ended): void
    {
        if (!$ended->login instanceof AccountLogin || !$ended->limit instanceof AccountLimit) {
            return;
        }

        try {
            $this->coolDownUntilReset($ended->login->account, $ended->limit);
            // Boundary: the session's commits and usage, which must be pushed and recorded whatever the cooldown store does.
        } catch (Throwable $unwritten) {
            $this->report($ended->login->account, $unwritten);
        }
    }

    // Null when no other account can take the build, because its commits are pushed by then and a later run of the task continues it.
    public function after(AccountLogin $limited): ?AccountLogin
    {
        // A build moves between Claude Code accounts only, because no other vendor's session hands back its conversation yet.
        if (Provider::ClaudeCode !== $limited->account->provider) {
            return null;
        }

        try {
            $next = $this->logins->claudeCode();
        } catch (EveryAccountCoolingDown|EveryKeyRejected|NoAccountEnabled) {
            return null;
            // Boundary: the stopped sessions' usage, which must be recorded also when the store the pick reads is down.
        } catch (Throwable $unread) {
            $this->report($limited->account, $unread);

            return null;
        }

        if ($next->account->key() === $limited->account->key()) {
            return null;
        }

        $this->recordHandOff(new AccountHandOff($limited->account, HandOffCause::Limit, $next->account, $this->clock->now()));

        return $next;
    }

    private function coolDownUntilReset(Account $account, AccountLimit $limit): void
    {
        $seconds = ($limit->resetsAt?->getTimestamp() ?? 0) - $this->clock->now()->getTimestamp();

        if (0 < $seconds) {
            $this->cooldowns->coolDownLimited($account, $seconds);

            return;
        }

        // Also for a reset that has passed, because the vendor refused the account and no wait at all would hand it back at once.
        $this->cooldowns->coolDownUntilPlanResets($account);
    }

    private function report(Account $limited, Throwable $failure): void
    {
        new BuildErrorLog($this->logger)->report('Cooling {account} down at its limit, or picking the next account, failed.', ['account' => $limited->key()], $failure);
    }

    private function recordHandOff(AccountHandOff $handOff): void
    {
        try {
            $this->picks->recordHandOff($handOff);
            // Boundary: the next session and the stopped sessions' usage, which must not be lost because a row the team page shows is missing.
        } catch (Throwable $unrecorded) {
            new BuildErrorLog($this->logger)->report('Recording that a build moved from {account} to {next} failed, and the build goes on.', ['account' => $handOff->left->key(), 'next' => $handOff->took->key()], $unrecorded);
        }
    }
}
