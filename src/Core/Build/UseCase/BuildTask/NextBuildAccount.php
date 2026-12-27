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
use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountPicks;
use Intakt\Core\Budget\Contract\HandOffCause;
use Intakt\Core\Build\UseCase\RunBuildJob\AccountLimit;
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

        $this->picks->recordHandOff(new AccountHandOff($limited->account, HandOffCause::Limit, $next->account, $this->clock->now()));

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

    // A failing logger's own failure goes to PHP's error log by class only, because its message can carry text the logger would have redacted.
    private function report(Account $limited, Throwable $failure): void
    {
        try {
            $this->logger->error('The cooldown of {account} after a build at its limit, or the pick of the next account, failed.', ['account' => $limited->key(), 'exception' => $failure]);
            // Boundary: the build's outcome again, which a logger that cannot write must not replace.
        } catch (Throwable $unlogged) {
            error_log(sprintf("Build's logger failed (%s) while reporting: The cooldown of %s after a build at its limit, or the pick of the next account, failed.", get_debug_type($unlogged), $limited->key()));
        }
    }
}
