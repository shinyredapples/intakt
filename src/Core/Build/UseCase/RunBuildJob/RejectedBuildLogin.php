<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Job\Contract\JobResult;
use Psr\Log\LoggerInterface;
use Throwable;

// The account is the one of the job's login, never a new pick, because a pick made later could take a working account out.
final readonly class RejectedBuildLogin
{
    public function __construct(
        private AccountCooldowns $cooldowns,
        private LoggerInterface $logger,
    ) {
    }

    public function takeOutAfter(JobResult $result, ?AccountLogin $login): void
    {
        if (!$result->loginRejected || !$login instanceof AccountLogin) {
            return;
        }

        // Its token may only have expired, so ContinuedBuildJob asks for a fresh one before the account counts as rejected.
        if (Provider::Codex === $login->account->provider) {
            return;
        }

        try {
            $this->cooldowns->coolDownRejected($login->account);
            // Boundary: the build's outcome, with its usage and stop cause, which the caller must get whatever the cooldown store does.
        } catch (Throwable $unwritten) {
            $this->reportKept($login->account, $unwritten);
        }
    }

    // A full disk can fail the logger as well as the cooldown store, so its failure goes to PHP's own error log, by class only, because its message can carry text the logger would have redacted.
    private function reportKept(Account $account, Throwable $unwritten): void
    {
        try {
            $this->logger->error('The account {account} was not taken out after a build whose login the vendor rejected.', ['account' => $account->key(), 'exception' => $unwritten]);
            // Boundary: the build's outcome again, which a logger that cannot write must not replace.
        } catch (Throwable $unlogged) {
            error_log(sprintf("Build's logger failed (%s) while reporting: The account %s was not taken out after a build whose login the vendor rejected.", get_debug_type($unlogged), $account->key()));
        }
    }
}
