<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\BudgetServices;
use Intakt\Core\Budget\Contract\CeilingOverride;
use Intakt\Core\Budget\Contract\CeilingOverrideRefused;
use Intakt\Core\Budget\Contract\DeployDrain;
use Intakt\Core\Budget\Contract\OwnerControls;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Domain\OwnerHoldRecord;
use Intakt\Core\Budget\Domain\SharedHoldRecord;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Core\Budget\Infrastructure\DoctrineOwnerControls;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\BlockingStoreInterface;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[Group('persistence')]
#[CoversClass(DoctrineOwnerControls::class)]
#[CoversClass(OwnerHoldRecord::class)]
#[CoversClass(CeilingOverrideRecord::class)]
#[CoversClass(CeilingOverrideRefused::class)]
#[CoversClass(DoctrineHolds::class)]
#[UsesClass(CeilingOverride::class)]
#[UsesClass(DeployDrain::class)]
#[UsesClass(SharedHoldRecord::class)]
#[UsesClass(SharedHold::class)]
#[UsesClass(UsageWindow::class)]
#[UsesClass(Account::class)]
final class DoctrineOwnerControlsTest extends KernelTestCase
{
    private EntityManagerInterface $entities;
    private MockClock $clock;
    private DoctrineOwnerControls $controls;
    private DoctrineHolds $holds;
    private LockFactory $deployLocks;

    public function testAPauseStandsUntilResume(): void
    {
        $this->controls->pause(null);
        $this->clock->sleep(30 * 86400);
        self::assertSame([SharedHold::Pause], $this->holds->sharedInEffect());

        $this->controls->resume();
        self::assertSame([], $this->holds->sharedInEffect());
    }

    public function testAPauseWithAnExpiryEndsByItself(): void
    {
        $this->controls->pause($this->later('+1 hour'));
        $this->clock->sleep(3600);

        self::assertSame([], $this->holds->sharedInEffect());
    }

    public function testADrainStandsUntilUndrainAndTellsSinceWhen(): void
    {
        self::assertTrue($this->controls->drain());
        $since = $this->clock->now();
        $this->clock->sleep(3 * 3600);

        self::assertSame([SharedHold::Drain], $this->holds->sharedInEffect());
        self::assertEquals($since, $this->controls->drainedSince());
        self::assertFalse($this->controls->undrain());
        self::assertSame([], $this->holds->sharedInEffect());
        self::assertNull($this->controls->drainedSince());
    }

    public function testASecondDrainSaysItStartedNothing(): void
    {
        self::assertTrue($this->controls->drain());
        self::assertFalse($this->controls->drain());
    }

    public function testResumeLeavesADrainStanding(): void
    {
        $this->controls->pause(null);
        self::assertTrue($this->controls->drain());
        $this->controls->resume();

        self::assertSame([SharedHold::Drain], $this->holds->sharedInEffect());
    }

    public function testAnOverrideHoldsForItsAccountAndWindowUntilItExpires(): void
    {
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::FiveHour, 95.0, $this->later('+2 hours')));

        self::assertSame(95.0, $this->controls->of($this->claude('main'), UsageWindow::FiveHour));
        self::assertNull($this->controls->of($this->claude('main'), UsageWindow::Weekly));
        self::assertNull($this->controls->of($this->claude('team'), UsageWindow::FiveHour));
        $this->clock->sleep(2 * 3600);
        self::assertNull($this->controls->of($this->claude('main'), UsageWindow::FiveHour));
    }

    public function testTheNewestOverrideOfAWindowWins(): void
    {
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::Weekly, 95.0, $this->later('+2 hours')));
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::Weekly, 80.0, $this->later('+1 hour')));

        self::assertSame(80.0, $this->controls->of($this->claude('main'), UsageWindow::Weekly));
    }

    public function testAnOverrideEndsTheBudgetBackOffPlacedBeforeItForGood(): void
    {
        $this->holds->hold(SharedHold::BudgetBackOff, $this->later('+10 hours'));
        $this->clock->sleep(60);
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::FiveHour, 95.0, $this->later('+1 hour')));
        self::assertSame([], $this->holds->sharedInEffect());

        $this->clock->sleep(2 * 3600);
        self::assertNotContains(SharedHold::BudgetBackOff, $this->holds->sharedInEffect());
    }

    public function testAnOverrideKeepsAFailureBackOff(): void
    {
        $this->holds->hold(SharedHold::FailureBackOff, $this->later('+10 hours'));
        $this->holds->hold(SharedHold::BudgetBackOff, $this->later('+10 hours'));
        $this->clock->sleep(60);
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::FiveHour, 95.0, $this->later('+1 hour')));

        self::assertSame([SharedHold::FailureBackOff], $this->holds->sharedInEffect());
    }

    public function testABudgetBackOffPlacedAfterTheOverrideHolds(): void
    {
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::FiveHour, 95.0, $this->later('+1 hour')));
        $this->clock->sleep(60);
        $this->holds->hold(SharedHold::BudgetBackOff, $this->later('+1 hour'));

        self::assertSame([SharedHold::BudgetBackOff], $this->holds->sharedInEffect());
    }

    public function testABudgetBackOffPlacedLaterInTheSameSecondAsTheOverrideHolds(): void
    {
        $this->clock = new MockClock('2026-12-08T10:00:00.100000Z');
        $this->setUpOn($this->clock);
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::Weekly, 95.0, $this->later('+1 hour')));
        $this->clock->sleep(0.5);
        $this->holds->hold(SharedHold::BudgetBackOff, $this->later('+1 hour'));
        $this->entities->clear();

        self::assertSame([SharedHold::BudgetBackOff], $this->holds->sharedInEffect());
    }

    public function testTheConfiguredCeilingReturnsOnceTheReplacingOverrideExpires(): void
    {
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::Weekly, 95.0, $this->later('+2 hours')));
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::Weekly, 80.0, $this->later('+1 hour')));
        $this->clock->sleep(3600);

        self::assertNull($this->controls->of($this->claude('main'), UsageWindow::Weekly));
    }

    public function testAnOverrideCommittedLastWithAnOlderCutoffKeepsTheLiftedBackOffEnded(): void
    {
        $this->holds->hold(SharedHold::BudgetBackOff, $this->later('+10 hours'));
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::FiveHour, 95.0, $this->later('+1 hour')));
        $this->entities->persist(new CeilingOverrideRecord($this->claude('main'), UsageWindow::Weekly, 90.0, $this->later('+1 hour'), $this->clock->now()));
        $this->entities->flush();

        self::assertSame([], $this->holds->sharedInEffect());
    }

    public function testAReplayOfAnEarlierMomentNeverMeetsAnOverridePlacedAfterIt(): void
    {
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::FiveHour, 95.0, $this->later('+2 hours')));
        $this->setUpOn(new MockClock('2026-12-08 07:00:00 UTC'));

        self::assertNull($this->controls->of($this->claude('main'), UsageWindow::FiveHour));
    }

    public function testAReplayOfAnEarlierMomentKeepsTheBudgetBackOffAnOverridePlacedAfterItLifted(): void
    {
        $this->holds->hold(SharedHold::BudgetBackOff, $this->later('+4 hours'));
        $this->clock->sleep(3600);
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::FiveHour, 95.0, $this->later('+1 hour')));
        $this->setUpOn(new MockClock('2026-12-08 08:00:00 UTC'));

        self::assertSame([SharedHold::BudgetBackOff], $this->holds->sharedInEffect());
    }

    public function testAReplayMeetsTheOverrideItsMomentFollowsWhileANewerOneWaitsAhead(): void
    {
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::FiveHour, 95.0, $this->later('+3 hours')));
        $this->clock->sleep(3600);
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::FiveHour, 80.0, $this->later('+1 hour')));
        $this->setUpOn(new MockClock('2026-12-08 08:30:00 UTC'));

        self::assertSame(95.0, $this->controls->of($this->claude('main'), UsageWindow::FiveHour));
    }

    public function testADeploysDrainClosesRoundsAndEndsByItselfAtItsExpiry(): void
    {
        self::assertInstanceOf(DeployDrain::class, $this->controls->drainForDeploy(7200));

        self::assertSame([SharedHold::Drain], $this->holds->sharedInEffect());
        self::assertTrue($this->holds->closesRounds());
        $this->clock->sleep(2 * 3600);
        self::assertSame([], $this->holds->sharedInEffect());
        self::assertFalse($this->holds->closesRounds());
    }

    public function testAnOwnersDrainLeavesRoundsOpen(): void
    {
        self::assertTrue($this->controls->drain());

        self::assertFalse($this->holds->closesRounds());
    }

    public function testEndingADeployKeepsTheOwnersDrainThatReplacedOneWhileItWaited(): void
    {
        self::assertTrue($this->controls->drain());
        $deploy = $this->controls->drainForDeploy(7200);
        self::assertInstanceOf(DeployDrain::class, $deploy);
        self::assertTrue($this->controls->undrain());
        self::assertTrue($this->controls->drain());
        $this->controls->endDeploy($deploy);

        self::assertSame([SharedHold::Drain], $this->holds->sharedInEffect());
        self::assertFalse($this->holds->closesRounds());
    }

    public function testASecondDeployIsRefusedWhileTheFirstDeploysDrainStands(): void
    {
        $first = $this->controls->drainForDeploy(7200);
        self::assertInstanceOf(DeployDrain::class, $first);

        self::assertNull($this->controls->drainForDeploy(7200));
        self::assertSame(1, $this->drainRows());
    }

    public function testADeployIsAdmittedAgainOnceTheFirstDeploysDrainEnded(): void
    {
        $first = $this->controls->drainForDeploy(7200);
        self::assertInstanceOf(DeployDrain::class, $first);
        $this->controls->endDeploy($first);

        self::assertInstanceOf(DeployDrain::class, $this->controls->drainForDeploy(7200));
    }

    public function testUndrainEndsTheDrainOfADeployWhoseProcessWasReplaced(): void
    {
        $this->replacedDeploy();

        self::assertFalse($this->controls->undrain());
        self::assertFalse($this->holds->closesRounds());
        self::assertSame([], $this->holds->sharedInEffect());
        self::assertInstanceOf(DeployDrain::class, $this->controls->drainForDeploy(7200));
    }

    public function testUndrainKeepsTheDrainOfADeployStillRunning(): void
    {
        self::assertTrue($this->controls->drain());
        $deploy = $this->controls->drainForDeploy(7200);
        self::assertInstanceOf(DeployDrain::class, $deploy);

        self::assertTrue($this->controls->undrain());
        self::assertTrue($this->holds->closesRounds());
        self::assertNull($this->controls->drainForDeploy(7200));
        self::assertTrue($this->controls->drain());
    }

    public function testANewDeployReplacesTheDrainOfADeployWhoseProcessWasReplaced(): void
    {
        $this->replacedDeploy();
        $deploy = $this->controls->drainForDeploy(7200);
        self::assertInstanceOf(DeployDrain::class, $deploy);
        $this->controls->endDeploy($deploy);

        self::assertFalse($this->holds->closesRounds());
        self::assertSame([], $this->holds->sharedInEffect());
    }

    public function testTheNewImageCannotEndTheDrainOfADeployTheOldImageStillRuns(): void
    {
        $deploy = $this->controls->drainForDeploy(7200);
        self::assertInstanceOf(DeployDrain::class, $deploy);
        $newImage = $this->imageOn($this->clock);

        self::assertTrue($newImage->undrain());
        self::assertTrue($this->holds->closesRounds());
        self::assertNull($newImage->drainForDeploy(7200));
    }

    public function testTheContainersControlsTakeTheDeployLockInTheDeployLockFolder(): void
    {
        $folder = self::getContainer()->getParameter(BudgetServices::DEPLOY_LOCKS_DIRECTORY);
        self::assertIsString($folder);
        $controls = self::getContainer()->get(OwnerControls::class);
        self::assertInstanceOf(OwnerControls::class, $controls);

        $deploy = $controls->drainForDeploy(7200);
        self::assertInstanceOf(DeployDrain::class, $deploy);
        $controls->endDeploy($deploy);

        self::assertNotSame([], glob($folder.'/*.lock'));
    }

    public function testReplacingADeploysStaleDrainNeverShowsAnotherConnectionTheInstallUndrained(): void
    {
        $this->replacedDeploy();
        $reader = DriverManager::getConnection($this->entities->getConnection()->getParams());
        $seen = new class($reader) {
            /** @var list<int> */
            public array $counts = [];

            public function __construct(private readonly Connection $reader)
            {
            }

            public function postFlush(): void
            {
                $standing = $this->reader->fetchOne('SELECT COUNT(*) FROM budget_owner_hold WHERE ended_at IS NULL');
                $this->counts[] = is_numeric($standing) ? (int) $standing : -1;
            }
        };
        $this->entities->getEventManager()->addEventListener([Events::postFlush], $seen);

        self::assertInstanceOf(DeployDrain::class, $this->controls->drainForDeploy(7200));

        $this->entities->getEventManager()->removeEventListener([Events::postFlush], $seen);
        $reader->close();
        self::assertNotSame([], $seen->counts);
        self::assertNotContains(0, $seen->counts);
        self::assertSame([SharedHold::Drain], $this->holds->sharedInEffect());
    }

    public function testEndingADeployReleasesItsLock(): void
    {
        $deploy = $this->controls->drainForDeploy(7200);
        self::assertInstanceOf(DeployDrain::class, $deploy);
        $this->controls->endDeploy($deploy);

        self::assertFalse($deploy->running->isAcquired());
    }

    public function testADeploysDrainIsNotTheOwnersSoTheirDrainStillStarts(): void
    {
        self::assertInstanceOf(DeployDrain::class, $this->controls->drainForDeploy(7200));

        self::assertTrue($this->controls->drain());
    }

    public function testADeploysDrainLifetimeCountsFromInsideTheAdmissionLock(): void
    {
        $clock = $this->clock;
        $store = self::createStub(BlockingStoreInterface::class);
        $store->method('waitAndSave')->willReturnCallback(static function () use ($clock): void {
            $clock->sleep(3600);
        });
        $this->controls = new DoctrineOwnerControls($this->entities, $this->clock, new LockFactory($store), $this->deployLocks);

        $deploy = $this->controls->drainForDeploy(7200);

        self::assertInstanceOf(DeployDrain::class, $deploy);
        self::assertEquals(new DateTimeImmutable('2026-12-08T11:00:00Z'), $deploy->until);
        $this->clock->sleep(7199);
        self::assertTrue($this->holds->closesRounds());
    }

    public function testADeploysDrainIsWrittenWhileItHoldsTheAdmissionLock(): void
    {
        $seen = [];
        $store = self::createStub(BlockingStoreInterface::class);
        $store->method('waitAndSave')->willReturnCallback(function (Key $key) use (&$seen): void {
            $seen[] = [(string) $key, $this->drainRows()];
        });
        $store->method('delete')->willReturnCallback(function (Key $key) use (&$seen): void {
            $seen[] = [(string) $key, $this->drainRows()];
        });
        $this->controls = new DoctrineOwnerControls($this->entities, $this->clock, new LockFactory($store), $this->deployLocks);

        self::assertInstanceOf(DeployDrain::class, $this->controls->drainForDeploy(7200));

        self::assertSame([[BudgetServices::ADMISSION_LOCK, 0], [BudgetServices::ADMISSION_LOCK, 1]], $seen);
    }

    public function testAPercentOutsideTheScaleIsRefused(): void
    {
        $this->expectException(CeilingOverrideRefused::class);

        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::FiveHour, 100.5, $this->later('+1 hour')));
    }

    public function testAZeroPercentIsRefused(): void
    {
        $this->expectException(CeilingOverrideRefused::class);

        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::FiveHour, 0.0, $this->later('+1 hour')));
    }

    public function testAnExpiryThatHasPassedIsRefused(): void
    {
        $this->expectException(CeilingOverrideRefused::class);

        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::FiveHour, 95.0, $this->clock->now()));
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
        $this->clock = new MockClock('2026-12-08 08:00:00 UTC');
        $this->deployLocks = new LockFactory(new InMemoryStore());
        $this->setUpOn($this->clock);
    }

    private function setUpOn(MockClock $clock): void
    {
        $this->controls = $this->imageOn($clock);
        $this->holds = new DoctrineHolds($this->entities, $clock);
    }

    // One image's controls: its own lock folder, and the deploy lock and the database on the data volume every image of the install shares.
    private function imageOn(MockClock $clock): DoctrineOwnerControls
    {
        return new DoctrineOwnerControls($this->entities, $clock, new LockFactory(new InMemoryStore()), $this->deployLocks);
    }

    // Releases the lock and keeps the row, because that is what a deploy whose command replaced the process that placed the drain leaves behind.
    private function replacedDeploy(): void
    {
        $deploy = $this->controls->drainForDeploy(7200);
        self::assertInstanceOf(DeployDrain::class, $deploy);
        $deploy->running->release();
        self::assertTrue($this->holds->closesRounds());
    }

    private function drainRows(): int
    {
        $rows = $this->entities->getConnection()->fetchOne('SELECT COUNT(*) FROM budget_owner_hold');

        return is_numeric($rows) ? (int) $rows : -1;
    }

    private function claude(string $name): Account
    {
        return new Account(Provider::ClaudeCode, $name);
    }

    private function later(string $modifier): DateTimeImmutable
    {
        return $this->clock->now()->modify($modifier);
    }
}
