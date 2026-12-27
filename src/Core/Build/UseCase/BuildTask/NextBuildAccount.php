<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\AccountLogins;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\NoAccountEnabled;
use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountPicks;
use Intakt\Core\Budget\Contract\HandOffCause;
use Intakt\Core\Build\UseCase\RunBuildJob\AccountLimit;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Symfony\Component\Clock\ClockInterface;

// The pick of a build start again, because the limited account cools down first and the ranking then leaves it out by itself.
final readonly class NextBuildAccount
{
    public function __construct(
        private AccountLogins $logins,
        private AccountCooldowns $cooldowns,
        private AccountPicks $picks,
        private ClockInterface $clock,
    ) {
    }

    // Also after a job that finished its work, because the account stands at its limit all the same and the next job must not start on it.
    public function coolDown(BuildJobOutcome $ended): void
    {
        if (!$ended->login instanceof AccountLogin || !$ended->limit instanceof AccountLimit) {
            return;
        }

        $seconds = ($ended->limit->resetsAt?->getTimestamp() ?? 0) - $this->clock->now()->getTimestamp();

        if (0 < $seconds) {
            $this->cooldowns->coolDownLimited($ended->login->account, $seconds);

            return;
        }

        // Also for a reset that has passed, because the vendor refused the account and no wait at all would hand it back at once.
        $this->cooldowns->coolDownUntilPlanResets($ended->login->account);
    }

    // Null when no other account can take the build, because its commits are pushed by then and a later run of the task continues it.
    public function after(AccountLogin $limited): ?AccountLogin
    {
        try {
            $next = $this->logins->claudeCode();
        } catch (EveryAccountCoolingDown|EveryKeyRejected|NoAccountEnabled) {
            return null;
        }

        if ($next->account->key() === $limited->account->key()) {
            return null;
        }

        $this->picks->recordHandOff(new AccountHandOff($limited->account, HandOffCause::Limit, $next->account, $this->clock->now()));

        return $next;
    }
}
