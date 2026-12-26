<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Build\Contract\AutomatedBuilds;
use Intakt\Core\Build\UseCase\BuildTask\BuildChangeSize;
use Intakt\Core\Build\UseCase\BuildTask\BuildLogin;
use Intakt\Core\Build\UseCase\BuildTask\ContinuedBuildJob;
use Intakt\Core\Build\UseCase\BuildTask\HandBackCheck;
use Intakt\Core\Build\UseCase\BuildTask\HandBackFile;
use Intakt\Core\Build\UseCase\BuildTask\KeptHandOffs;
use Intakt\Core\Build\UseCase\BuildTask\NextBuildAccount;
use Intakt\Core\Build\UseCase\BuildTask\PushStep;
use Intakt\Core\Build\UseCase\BuildTask\StoppedWork;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Git\Contract\BranchPush;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\HandBack\Contract\HandBackChecks;
use Intakt\Core\Memory\Contract\HandOffNotes;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\Component\Clock\MockClock;

// The build job step of a test whose vendor limits no account, because the hand-off has its own test on the container's parts (BuildHandOffOnSqliteTest).
trait NeverLimitedBuilds
{
    private function neverLimited(RunBuildJob $builds, BuildCheckout $checkout, HandBackFile $files): ContinuedBuildJob
    {
        $work = new StoppedWork(new HandBackCheck($checkout, self::createStub(HandBackChecks::class), $files, new BuildChangeSize(new HardenedGit(), '')), new PushStep(self::createStub(BranchPush::class), $checkout), $checkout);

        return $this->continuedWith($builds, $work, new BuildLogin(new OneLogin(), AutomatedBuilds::Refused));
    }

    private function continuedWith(RunBuildJob $builds, StoppedWork $work, BuildLogin $logins): ContinuedBuildJob
    {
        $accounts = new NextBuildAccount($logins, self::createStub(AccountCooldowns::class), new PicksInMemory(), new MockClock());

        return new ContinuedBuildJob($builds, $work, new KeptHandOffs(self::createStub(HandOffNotes::class), new InMemoryMessageStore(), self::createStub(Redactor::class)), $accounts, new MockClock());
    }
}
