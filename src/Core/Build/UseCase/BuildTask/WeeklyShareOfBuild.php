<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Closure;
use Doctrine\DBAL\Exception;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\EntityManagerClosed;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Budget\Contract\WeeklyBuildShares;
use Intakt\Core\Budget\Contract\WeeklyUseMeter;
use Intakt\Core\Budget\Contract\WeeklyUseStart;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildErrorLog;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJob;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildVerdict;
use Intakt\Core\Platform\Contract\RefusedCommit;
use Psr\Log\LoggerInterface;

// The account is the one of the job's login, never a new pick, because a pick made later could name an account the build never used.
final readonly class WeeklyShareOfBuild
{
    public function __construct(
        private WeeklyUseMeter $meter,
        private WeeklyBuildShares $shares,
        private ManagerRegistry $doctrine,
        private LoggerInterface $logger,
    ) {
    }

    public function startOf(BuildJob $job): ?WeeklyUseStart
    {
        $account = $job->login instanceof AccountLogin ? $job->login->account : null;

        return $account instanceof Account ? $this->unlessTheDatabaseFails($account, fn (): ?WeeklyUseStart => $this->meter->startOf($account)) : null;
    }

    // Whatever else the verdict, because a build that failed, was stopped or asked spent its account's week too; only a job without a gateway pass never ran the CLI.
    public function record(?WeeklyUseStart $start, BuildJobOutcome $outcome): void
    {
        if (!$start instanceof WeeklyUseStart || BuildVerdict::NoGatewayPass === $outcome->verdict) {
            return;
        }

        $this->unlessTheDatabaseFails($start->account, function () use ($start): void {
            $this->recordMeasured($start);
        });
    }

    // Logged and not thrown, because the median can miss a sample while a build that already ran must not be lost for one.
    /**
     * @template T
     *
     * @param Closure(): T $step
     *
     * @return T|null
     */
    private function unlessTheDatabaseFails(Account $account, Closure $step): mixed
    {
        try {
            return $step();
        } catch (Exception|OptimisticLockException|EntityManagerClosed $failure) {
            $this->reopenEntityManager();
            new BuildErrorLog($this->logger)->report('The weekly share of a build on {account} was not recorded.', ['account' => $account->key()], $failure);

            return null;
        }
    }

    // A failed flush closes the entity manager for every holder, so without a reset the build's next steps would fail on it too.
    private function reopenEntityManager(): void
    {
        $manager = $this->doctrine->getManager();

        if ($manager instanceof EntityManagerInterface) {
            RefusedCommit::rollBackWhatItLeftOpen($manager->getConnection(), $manager->getConnection()->getTransactionNestingLevel());
        }

        $this->doctrine->resetManager();
    }

    private function recordMeasured(WeeklyUseStart $start): void
    {
        $share = $this->meter->shareSince($start);

        if (null !== $share) {
            $this->shares->record($start->account, $share);
        }
    }
}
