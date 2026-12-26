<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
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

        try {
            $this->cooldowns->coolDownRejected($login->account);
            // Boundary: the build's outcome, with its usage and stop cause, which the caller must get whatever the cooldown store does.
        } catch (Throwable $unwritten) {
            $this->logger->error('The account {account} was not taken out after a build whose login the vendor rejected.', ['account' => $login->account->key(), 'exception' => $unwritten]);
        }
    }
}
