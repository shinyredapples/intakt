<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogins;
use Intakt\Core\Budget\Contract\WeeklyBuildShares;
use Intakt\Core\Budget\Contract\WeeklyUseMeter;
use Intakt\Core\Build\UseCase\BuildTask\BuildChangeSize;
use Intakt\Core\Build\UseCase\BuildTask\ContinuedBuildJob;
use Intakt\Core\Build\UseCase\BuildTask\HandBackCheck;
use Intakt\Core\Build\UseCase\BuildTask\HandBackFile;
use Intakt\Core\Build\UseCase\BuildTask\KeptHandOffs;
use Intakt\Core\Build\UseCase\BuildTask\NextBuildAccount;
use Intakt\Core\Build\UseCase\BuildTask\PushStep;
use Intakt\Core\Build\UseCase\BuildTask\StoppedWork;
use Intakt\Core\Build\UseCase\BuildTask\WeeklyShareOfBuild;
use Intakt\Core\Build\UseCase\RunBuildJob\CloneHead;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Git\Contract\BranchPush;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\HandBack\Contract\HandBackChecks;
use Intakt\Core\Memory\Contract\HandOffNotes;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\Component\Clock\MockClock;

// The build job step of a test whose vendor limits no account, because the hand-off has its own tests on the container's parts (BuildLoginOnSqliteTest).
trait NeverLimitedBuilds
{
    private ?WeeklyShareOfBuild $weeklyShares = null;

    private ?AccountCooldowns $cooldowns = null;

    // The hand-off's and the stop rule's in one, so a test can say how long a session took.
    private ?MockClock $buildClock = null;

    private function neverLimited(RunBuildJob $builds, BuildCheckout $checkout, HandBackFile $files): ContinuedBuildJob
    {
        $work = new StoppedWork(new HandBackCheck($checkout, self::createStub(HandBackChecks::class), $files, new BuildChangeSize(new HardenedGit(), '')), new PushStep(self::createStub(BranchPush::class), $checkout), $checkout);

        return $this->continuedWith($builds, $work, new OneLogin());
    }

    private function continuedWith(RunBuildJob $builds, StoppedWork $work, AccountLogins $logins): ContinuedBuildJob
    {
        $accounts = new NextBuildAccount($logins, $this->cooldowns ?? self::createStub(AccountCooldowns::class), new PicksInMemory(), new MockClock(), new NullLogger());
        $shares = $this->weeklyShares ?? new WeeklyShareOfBuild(self::createStub(WeeklyUseMeter::class), self::createStub(WeeklyBuildShares::class), self::createStub(ManagerRegistry::class), new NullLogger());
        $redactor = self::createStub(Redactor::class);
        $redactor->method('redact')->willReturnArgument(0);

        return new ContinuedBuildJob($builds, $work, new KeptHandOffs(self::createStub(HandOffNotes::class), new InMemoryMessageStore(), $redactor, new InMemoryLedger(), new NullLogger()), $accounts, $shares, $this->buildClock ?? new MockClock(), new CloneHead(new HardenedGit()));
    }
}
