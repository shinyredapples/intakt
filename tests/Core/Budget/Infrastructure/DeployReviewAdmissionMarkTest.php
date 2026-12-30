<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ConnectionException;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Budget\Contract\DeployReviewAdmission;
use Intakt\Core\Budget\Contract\ReviewAdmissionClosed;
use Intakt\Core\Budget\Contract\ReviewAdmissionUnknown;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Infrastructure\DeployInProgress;
use Intakt\Core\Budget\Infrastructure\DeployMark;
use Intakt\Core\Budget\Infrastructure\DeployMarkUnusable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\DeployReviewAdmissionMark;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\SecondProcess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Throwable;

#[Group('persistence')]
#[CoversClass(DeployReviewAdmissionMark::class)]
#[CoversClass(DeployMarkUnusable::class)]
#[CoversClass(ReviewAdmissionUnknown::class)]
#[CoversClass(DeployMark::class)]
#[CoversClass(ReviewAdmissionClosed::class)]
#[CoversClass(OwnerHolds::class)]
#[CoversClass(DeployInProgress::class)]
#[UsesClass(DeployOwnership::class)]
#[UsesClass(SharedHold::class)]
final class DeployReviewAdmissionMarkTest extends KernelTestCase
{
    private MockClock $clock;

    private OwnerHolds $holds;

    private string $directory;

    private LockFactory $locks;

    public function testAnOwnersDrainWithNoMarkKeepsAdmittingReviewRounds(): void
    {
        $this->mark()->placeAnOwnersDrain($this->later('+2 hours'));

        self::assertFalse($this->mark()->closedByADeploy());
    }

    public function testTheDeploysDrainAdmitsReviewRoundsUntilTheDeployFindsTheInstallIdle(): void
    {
        $this->mark()->placeTheDeploysDrain($this->later('+2 hours'));

        self::assertFalse($this->mark()->closedByADeploy());
    }

    public function testAClosedMarkHoldsReviewAdmissionClosedWhileTheDeploysDrainIsInEffect(): void
    {
        $this->mark()->close($this->mark()->placeTheDeploysDrain($this->later('+2 hours')));

        self::assertTrue($this->mark()->closedByADeploy());
    }

    public function testLiftingTheDrainReopensReviewAdmissionAndRemovesTheMark(): void
    {
        $this->mark()->close($this->mark()->placeTheDeploysDrain($this->later('+2 hours')));

        self::assertTrue($this->mark()->liftTheDrain());

        self::assertFalse($this->mark()->closedByADeploy());
        self::assertFileDoesNotExist($this->file());
    }

    public function testTheLapseOfTheDeploysDrainReopensReviewAdmissionAtItsEnd(): void
    {
        $this->mark()->close($this->mark()->placeTheDeploysDrain($this->later('+2 hours')));

        $this->clock->sleep(2 * 3600 - 1);
        self::assertTrue($this->mark()->closedByADeploy());
        $this->clock->sleep(1);
        self::assertFalse($this->mark()->closedByADeploy());
    }

    public function testAnOwnersDrainWithTheSameEndInTheSameSecondAdmitsRoundsOnceNoDeployRuns(): void
    {
        $end = $this->later('+2 hours');
        $this->mark()->close($this->mark()->placeTheDeploysDrain($end));

        $this->mark()->placeAnOwnersDrain($end);

        self::assertFalse($this->mark()->closedByADeploy());
        self::assertTrue($this->holds->inEffect(SharedHold::Drain));
    }

    public function testAnOwnersDrainPlacedBeforeTheMarkIsWrittenHoldsRoundsBackOnlyWhileTheDeployRuns(): void
    {
        $this->ownership()->claim(function (): void {
            $drain = $this->mark()->placeTheDeploysDrain($this->later('+1 hour'));
            $this->mark()->placeAnOwnersDrain($this->later('+1 hour'));

            $this->mark()->close($drain);

            self::assertTrue($this->mark()->closedByADeploy());
        });

        self::assertFalse($this->mark()->closedByADeploy());
    }

    public function testAnOwnersDrainPlacedWhileTheDeployRunsKeepsAdmissionClosedUntilTheDeployEnds(): void
    {
        $this->ownership()->claim(function (): void {
            $this->mark()->close($this->mark()->placeTheDeploysDrain($this->later('+1 hour')));

            $this->mark()->placeAnOwnersDrain($this->later('+3 hours'));

            self::assertTrue($this->mark()->closedByADeploy());
        });

        self::assertFalse($this->mark()->closedByADeploy());
        self::assertFileDoesNotExist($this->file());
    }

    public function testAMarkHoldsAdmissionClosedAfterItsDrainLapsesWhileTheDeployStillOwnsTheInstall(): void
    {
        $this->ownership()->claim(function (): void {
            $this->mark()->close($this->mark()->placeTheDeploysDrain($this->later('+5 seconds')));

            $this->clock->sleep(6);

            self::assertTrue($this->mark()->closedByADeploy());
        });
    }

    public function testADeployIsRefusedOverTheDrainOfOneWhoseCommandMayStillRunAndChangesNothing(): void
    {
        $this->mark()->close($this->mark()->placeTheDeploysDrain($this->later('+1 hour')));
        $before = (string) file_get_contents($this->file());

        try {
            $this->mark()->placeTheDeploysDrain($this->later('+2 hours'));
            self::fail('A deploy took over the drain of an earlier one.');
        } catch (DeployInProgress $refused) {
            self::assertStringContainsString('its command may still run', $refused->getMessage());
            self::assertStringContainsString('intakt:undrain', $refused->getMessage());
        }

        self::assertStringEqualsFile($this->file(), $before);
        self::assertTrue($this->locks->createLock(DeployReviewAdmission::ROUND_START_LOCK)->acquire(false));
        $this->clock->sleep(3600);
        self::assertFalse($this->holds->inEffect(SharedHold::Drain));
    }

    public function testADeployReplacesTheOpenMarkOfOneThatWasKilledWhileItStillWaited(): void
    {
        $killed = $this->mark()->placeTheDeploysDrain($this->later('+1 hour'));

        $this->assertReplacedBy($this->mark()->placeTheDeploysDrain($this->later('+2 hours')));

        self::assertFalse($this->mark()->liftTheDeploysDrain($killed));
        self::assertTrue($this->holds->inEffect(SharedHold::Drain));
    }

    public function testADeploysLiftWithTheTokenOfADrainALaterDeployReplacedChangesNothing(): void
    {
        $stale = $this->mark()->placeTheDeploysDrain($this->later('+1 hour'));
        $this->mark()->close($this->mark()->placeTheDeploysDrain($this->later('+2 hours')));

        $this->assertALiftChangesNothing($stale);
    }

    public function testADeploysLiftWithTheTokenOfADrainTheOwnerReplacedChangesNothing(): void
    {
        $stale = $this->mark()->placeTheDeploysDrain($this->later('+1 hour'));
        $this->mark()->close($stale);
        $this->mark()->placeAnOwnersDrain($this->later('+2 hours'));

        $this->assertALiftChangesNothing($stale);
    }

    public function testADeployReplacesAClosedMarkWhoseDrainIsNoLongerInEffect(): void
    {
        $this->mark()->close($this->mark()->placeTheDeploysDrain($this->later('+1 hour')));
        $this->clock->sleep(3600);

        $this->assertReplacedBy($this->mark()->placeTheDeploysDrain($this->later('+2 hours')));
    }

    public function testADeployReplacesTheDrainAnOwnerPlacedOverAnEarlierDeploysClosedMark(): void
    {
        $this->mark()->close($this->mark()->placeTheDeploysDrain($this->later('+1 hour')));
        $this->mark()->placeAnOwnersDrain($this->later('+3 hours'));

        $this->assertReplacedBy($this->mark()->placeTheDeploysDrain($this->later('+2 hours')));

        $this->clock->sleep(2 * 3600);
        self::assertFalse($this->holds->inEffect(SharedHold::Drain));
    }

    public function testAMarkTakenBackAfterAStopAdmitsRoundsAgain(): void
    {
        $this->mark()->close($this->mark()->placeTheDeploysDrain($this->later('+1 hour')));

        $this->mark()->reopen();

        self::assertFalse($this->mark()->closedByADeploy());
    }

    public function testARoundAskedToStartDuringTheLiftFindsTheRoundStartLockTaken(): void
    {
        $this->mark()->close($this->mark()->placeTheDeploysDrain($this->later('+1 hour')));
        $roundStartFree = null;
        $connection = self::createStub(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(function () use (&$roundStartFree): int {
            $roundStartFree = $this->locks->createLock(DeployReviewAdmission::ROUND_START_LOCK)->acquire(false);

            return 1;
        });

        self::assertTrue($this->markOver(new OwnerHolds($connection, $this->clock))->liftTheDrain());

        self::assertFalse($roundStartFree);
    }

    public function testALiftThatFailsKeepsReviewAdmissionClosed(): void
    {
        $this->mark()->close($this->mark()->placeTheDeploysDrain($this->later('+1 hour')));
        $connection = self::createStub(Connection::class);
        $failure = new RuntimeException('the database refused the delete');
        $connection->method('executeStatement')->willThrowException($failure);

        try {
            $this->markOver(new OwnerHolds($connection, $this->clock))->liftTheDrain();
            self::fail('A failed lift was reported as done.');
        } catch (RuntimeException $failed) {
            self::assertSame($failure, $failed);
        }

        self::assertTrue($this->mark()->closedByADeploy());
        self::assertTrue($this->locks->createLock(DeployReviewAdmission::ROUND_START_LOCK)->acquire(false));
    }

    public function testAFolderAtTheMarkPathIsReportedAndKeptWithWhatItHolds(): void
    {
        $this->mark()->placeAnOwnersDrain($this->later('+1 hour'));
        new Filesystem()->dumpFile($this->file().'/inside', 'the owner\'s file');

        try {
            $this->mark()->liftTheDrain();
            self::fail('A folder at the mark path was removed or ignored.');
        } catch (DeployMarkUnusable $unusable) {
            self::assertStringContainsString('cannot be read (it is not a regular file)', $unusable->getMessage());
        }

        self::assertStringEqualsFile($this->file().'/inside', 'the owner\'s file');
        self::assertTrue($this->holds->inEffect(SharedHold::Drain));
    }

    public function testAnUnrelatedFileAtTheMarkPathSurvivesTheLiftAndKeepsTheDrain(): void
    {
        $this->mark()->placeAnOwnersDrain($this->later('+1 hour'));
        new Filesystem()->dumpFile($this->file(), 'the owner\'s notes');

        $this->expectRefusal(fn (): bool => $this->mark()->liftTheDrain(), 'it is not a mark Intakt wrote');

        self::assertStringEqualsFile($this->file(), 'the owner\'s notes');
        self::assertTrue($this->holds->inEffect(SharedHold::Drain));
    }

    public function testAnUnrelatedFileAtTheMarkPathSurvivesTheDeploysDrainAndNoDrainIsPlaced(): void
    {
        new Filesystem()->dumpFile($this->file(), 'the owner\'s notes');

        $this->expectRefusal(fn (): string => $this->mark()->placeTheDeploysDrain($this->later('+1 hour')), 'it is not a mark Intakt wrote');

        self::assertStringEqualsFile($this->file(), 'the owner\'s notes');
        self::assertFalse($this->holds->inEffect(SharedHold::Drain));
    }

    public function testALinkAtTheMarkPathIsRefusedAndTheFileItPointsToSurvives(): void
    {
        $target = $this->directory.'/install-data';
        new Filesystem()->dumpFile($target, '{"drain":null,"closed":false}');
        symlink($target, $this->file());

        $this->expectRefusal(fn (): string => $this->mark()->placeTheDeploysDrain($this->later('+1 hour')), 'it is a symbolic link');
        $this->expectRefusal(fn (): bool => $this->mark()->liftTheDrain(), 'it is a symbolic link');

        self::assertStringContainsString('it is a symbolic link', $this->unknownReason());
        self::assertStringEqualsFile($target, '{"drain":null,"closed":false}');
        self::assertTrue(is_link($this->file()));
        self::assertFalse($this->holds->inEffect(SharedHold::Drain));
    }

    public function testAnOwnersDrainWhoseMarkCannotBeWrittenKeepsTheDeploysDrainAndItsMark(): void
    {
        $this->mark()->close($this->mark()->placeTheDeploysDrain($this->later('+1 hour')));
        $before = (string) file_get_contents($this->file());
        $mode = fileperms($this->directory) & 0o777;
        chmod($this->directory, 0o500);

        try {
            $this->skipUnlessTheRestrictionHolds(!is_writable($this->directory));
            $this->expectRefusal(fn () => $this->mark()->placeAnOwnersDrain($this->later('+3 hours')), 'cannot be written');
        } finally {
            chmod($this->directory, $mode);
        }

        self::assertStringEqualsFile($this->file(), $before);
        self::assertTrue($this->mark()->closedByADeploy());
        $this->clock->sleep(3600);
        self::assertFalse($this->holds->inEffect(SharedHold::Drain));
    }

    public function testAnOwnersDrainWhoseProcessDiesBetweenTheDrainAndTheMarkKeepsAdmissionClosed(): void
    {
        $this->mark()->close($this->mark()->placeTheDeploysDrain($this->later('+1 hour')));
        $params = $this->connection()->getParams();
        $configuration = $this->connection()->getConfiguration();
        $this->connection()->close();

        $owner = SecondProcess::forked(function () use ($params, $configuration): string {
            $database = DriverManager::getConnection($params, $configuration);
            $until = $this->later('+3 hours');
            $clock = $this->clock;
            $dying = self::createStub(Connection::class);
            // The drain lands and then the process is killed, as a stop between the drain and the mark would leave it.
            $dying->method('update')->willReturnCallback(static function () use ($database, $clock, $until): int {
                new OwnerHolds($database, $clock)->place(SharedHold::Drain, $until);
                posix_kill(posix_getpid(), SIGKILL);

                return 1;
            });
            $this->markOver(new OwnerHolds($dying, $this->clock))->placeAnOwnersDrain($until);

            return 'the owner\'s drain finished';
        });
        $owner->waitForItsEndAtMost(10.0);
        $owner->abandon();

        $this->clock->sleep(2 * 3600);
        self::assertTrue($this->holds->inEffect(SharedHold::Drain));
        self::assertTrue($this->mark()->closedByADeploy());
    }

    public function testAnOwnersDrainThatCannotBePlacedLeavesTheDeploysMarkAsItWas(): void
    {
        $this->mark()->close($this->mark()->placeTheDeploysDrain($this->later('+1 hour')));
        $before = (string) file_get_contents($this->file());
        $connection = self::createStub(Connection::class);
        $failure = new RuntimeException('the database refused the update');
        $connection->method('update')->willThrowException($failure);

        try {
            $this->markOver(new OwnerHolds($connection, $this->clock))->placeAnOwnersDrain($this->later('+3 hours'));
            self::fail('A failed placement was reported as done.');
        } catch (RuntimeException $failed) {
            self::assertSame($failure, $failed);
        }

        self::assertStringEqualsFile($this->file(), $before);
        self::assertTrue($this->mark()->closedByADeploy());
        $this->clock->sleep(3600);
        self::assertFalse($this->holds->inEffect(SharedHold::Drain));
    }

    public function testADeploysDrainThatCannotBePlacedLeavesNoMark(): void
    {
        $connection = self::createStub(Connection::class);
        $connection->method('update')->willThrowException(new RuntimeException('the database refused the update'));

        try {
            $this->markOver(new OwnerHolds($connection, $this->clock))->placeTheDeploysDrain($this->later('+1 hour'));
            self::fail('A failed placement was reported as done.');
        } catch (RuntimeException $failed) {
            self::assertSame('the database refused the update', $failed->getMessage());
        }

        self::assertFileDoesNotExist($this->file());
    }

    public function testAFailedDrainLookupBehindAClosedMarkIsReportedToTheRoundStart(): void
    {
        $this->mark()->close($this->mark()->placeTheDeploysDrain($this->later('+1 hour')));
        $connection = self::createStub(Connection::class);
        $connection->method('fetchOne')->willThrowException(new ConnectionException('the database went away'));

        try {
            $this->markOver(new OwnerHolds($connection, $this->clock))->closedByADeploy();
            self::fail('A failed drain lookup escaped as a fault of the head.');
        } catch (ReviewAdmissionUnknown $unknown) {
            self::assertStringContainsString('the database went away', $unknown->getMessage());
        }

        self::assertFileExists($this->file());
    }

    public function testAMarkBehindAParentFolderThisUserCannotSearchIsReportedInsteadOfReadAsOpen(): void
    {
        $deploy = $this->directory.'/state/deploy';
        $mark = new DeployReviewAdmissionMark($deploy, $this->holds, $this->ownership(), $this->locks);
        $mark->close($mark->placeTheDeploysDrain($this->later('+1 hour')));
        chmod($this->directory.'/state', 0o600);

        try {
            $this->skipUnlessTheRestrictionHolds(!is_dir($deploy));
            $mark->closedByADeploy();
            self::fail('A mark behind a parent folder this user cannot search was read as open.');
        } catch (ReviewAdmissionUnknown $unknown) {
            self::assertStringContainsString('/state cannot be searched by this user', $unknown->getMessage());
        } finally {
            chmod($this->directory.'/state', 0o700);
        }
    }

    public function testAMissingMarkFolderBelowASearchableOneIsReadAsNoMark(): void
    {
        $mark = new DeployReviewAdmissionMark($this->directory.'/state/deploy', $this->holds, $this->ownership(), $this->locks);

        self::assertFalse($mark->closedByADeploy());
    }

    public function testAFolderAtTheMarkPathIsReportedToTheRoundStartInsteadOfReadAsOpen(): void
    {
        new Filesystem()->mkdir($this->file());

        self::assertStringContainsString('it is not a regular file', $this->unknownReason());
    }

    public function testAMarkIntaktDidNotWriteIsReportedToTheRoundStart(): void
    {
        new Filesystem()->dumpFile($this->file(), 'the drain a deploy found idle under');

        self::assertStringContainsString('it is not a mark Intakt wrote', $this->unknownReason());
    }

    public function testAMarkFolderThisUserCannotSearchIsReportedInsteadOfReadAsOpen(): void
    {
        $this->mark()->close($this->mark()->placeTheDeploysDrain($this->later('+1 hour')));
        $mode = fileperms($this->directory) & 0o777;
        chmod($this->directory, 0o600);

        try {
            $this->skipUnlessTheRestrictionHolds(!is_executable($this->directory));
            $this->mark()->closedByADeploy();
            self::fail('A mark behind a folder this user cannot search was read as open.');
        } catch (ReviewAdmissionUnknown $unknown) {
            self::assertStringContainsString('cannot be searched by this user', $unknown->getMessage());
        } finally {
            chmod($this->directory, $mode);
        }
    }

    public function testAStartWhileAdmissionIsOpenRunsUnderTheRoundStartLockAndAnswersItsResult(): void
    {
        $this->mark()->placeAnOwnersDrain($this->later('+1 hour'));

        $answer = $this->mark()->startWhileOpen(fn (): bool => $this->locks->createLock(DeployReviewAdmission::ROUND_START_LOCK)->acquire(false));

        self::assertFalse($answer);
    }

    public function testADeploysIdleCheckAskingForTheRoundStartLockDuringAStartsTransactionGetsItOnlyAfterTheCommit(): void
    {
        $params = $this->connection()->getParams();
        $configuration = $this->connection()->getConfiguration();
        $this->connection()->close();
        $deploy = SecondProcess::forked(function (SecondProcess $self) use ($params, $configuration): string {
            $lock = new LockFactory(new FlockStore($this->directory.'/locks'))->createLock(DeployReviewAdmission::ROUND_START_LOCK);
            $self->waitFor('transaction open');
            $during = $lock->acquire(false) ? 'taken' : 'busy';
            $self->mark('asked during the transaction');
            $self->waitFor('start returned');
            $after = $lock->acquire(false) ? 'taken' : 'busy';
            $holds = new OwnerHolds(DriverManager::getConnection($params, $configuration), $this->clock);

            return sprintf('%s during the transaction / %s after it, the start\'s write %s', $during, $after, $holds->inEffect(SharedHold::Drain) ? 'committed' : 'missing');
        });

        try {
            $this->mark()->startWhileOpen(function () use ($deploy): void {
                $this->connection()->transactional(function () use ($deploy): void {
                    $this->holds->place(SharedHold::Drain, $this->later('+1 hour'));
                    $deploy->mark('transaction open');
                    $deploy->waitFor('asked during the transaction');
                });
            });
            $deploy->mark('start returned');
        } catch (Throwable $failure) {
            $deploy->abandon();

            throw $failure;
        }

        self::assertSame('busy during the transaction / taken after it, the start\'s write committed', $deploy->outcome());
    }

    public function testAStartNestedInAnotherStartRunsUnderItsHoldAndTheLockIsFreedAfterTheOuterOne(): void
    {
        $mark = $this->mark();
        $answer = $mark->startWhileOpen(static fn (): string => $mark->startWhileOpen(static fn (): string => 'the local review opened its round'));

        self::assertSame('the local review opened its round', $answer);
        self::assertTrue($this->locks->createLock(DeployReviewAdmission::ROUND_START_LOCK)->acquire(false));
    }

    public function testAStartNestedInTheWatchersHeldSlotCountRunsWithoutTryingTheLockAgain(): void
    {
        $held = $this->locks->createLock(DeployReviewAdmission::ROUND_START_LOCK);
        self::assertTrue($held->acquire(false));

        try {
            $mark = $this->mark();
            $answer = $mark->startUnderAHeldRoundStartLock(static fn (): string => $mark->startWhileOpen(static fn (): string => 'the local review opened its round'));
        } finally {
            $held->release();
        }

        self::assertSame('the local review opened its round', $answer);
    }

    public function testAStartAfterANestedStartEndedTriesTheLockAgain(): void
    {
        $mark = $this->mark();
        $mark->startUnderAHeldRoundStartLock(static fn (): null => null);
        $held = $this->locks->createLock(DeployReviewAdmission::ROUND_START_LOCK);
        self::assertTrue($held->acquire(false));

        try {
            $mark->startWhileOpen(static fn (): null => null);
            self::fail('A start ran while another process held the round-start lock.');
        } catch (ReviewAdmissionClosed $closed) {
            self::assertSame(ReviewAdmissionClosed::WHILE_ANOTHER_START_COUNTS, $closed->getMessage());
        } finally {
            $held->release();
        }
    }

    public function testAStartWhileADeployHoldsRoundsBackIsRefusedAndNeverRuns(): void
    {
        $this->mark()->close($this->mark()->placeTheDeploysDrain($this->later('+1 hour')));

        self::assertSame([ReviewAdmissionClosed::BY_A_DEPLOY, false], $this->refusedStart());
    }

    public function testAStartWhileAnotherStartHoldsTheRoundStartLockIsRefusedWithoutWaiting(): void
    {
        $held = $this->locks->createLock(DeployReviewAdmission::ROUND_START_LOCK);
        $held->acquire(false);

        try {
            self::assertSame([ReviewAdmissionClosed::WHILE_ANOTHER_START_COUNTS, false], $this->refusedStart());
        } finally {
            $held->release();
        }
    }

    public function testAStartWhoseMarkCannotBeReadIsRefusedWithTheReason(): void
    {
        new Filesystem()->dumpFile($this->file(), 'the drain a deploy found idle under');

        [$message, $ran] = $this->refusedStart();

        self::assertStringContainsString('cannot be read, so no round starts now', $message);
        self::assertStringContainsString('it is not a mark Intakt wrote', $message);
        self::assertFalse($ran);
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $this->clock = new MockClock('2026-12-15 10:00:00 UTC');
        $this->holds = new OwnerHolds($this->connection(), $this->clock);
        $this->directory = sys_get_temp_dir().'/intakt-review-admission-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory.'/locks');
        $this->locks = new LockFactory(new FlockStore($this->directory.'/locks'));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    private function mark(): DeployReviewAdmissionMark
    {
        return $this->markOver($this->holds);
    }

    private function markOver(OwnerHolds $holds): DeployReviewAdmissionMark
    {
        return new DeployReviewAdmissionMark($this->directory, $holds, $this->ownership(), $this->locks);
    }

    // The replacing drain ends at two hours, so a drain still held one second before that end is the later one with its own end.
    private function assertALiftChangesNothing(string $stale): void
    {
        $before = (string) file_get_contents($this->file());

        self::assertFalse($this->mark()->liftTheDeploysDrain($stale));

        self::assertStringEqualsFile($this->file(), $before);
        $this->clock->sleep(2 * 3600 - 1);
        self::assertTrue($this->holds->inEffect(SharedHold::Drain));
        $this->clock->sleep(1);
        self::assertFalse($this->holds->inEffect(SharedHold::Drain));
    }

    private function assertReplacedBy(string $drain): void
    {
        self::assertStringEqualsFile($this->file(), sprintf('{"drain":"%s","closed":false}', $drain));
        self::assertTrue($this->holds->inEffect(SharedHold::Drain));
    }

    /**
     * @return array{string, bool}
     */
    private function refusedStart(): array
    {
        $ran = false;

        try {
            $this->mark()->startWhileOpen(static function () use (&$ran): void {
                $ran = true;
            });
            self::fail('The start was admitted.');
        } catch (ReviewAdmissionClosed $closed) {
            return [$closed->getMessage(), $ran];
        }
    }

    private function ownership(): DeployOwnership
    {
        return new DeployOwnership($this->directory, new MockClock('2026-12-15 10:00:00 UTC'));
    }

    private function later(string $modifier): DateTimeImmutable
    {
        return $this->clock->now()->modify($modifier);
    }

    private function file(): string
    {
        return $this->directory.'/review-admission-closed';
    }

    private function unknownReason(): string
    {
        try {
            $this->mark()->closedByADeploy();
        } catch (ReviewAdmissionUnknown $unknown) {
            return $unknown->getMessage();
        }

        self::fail('A mark path Intakt cannot use was read as a state.');
    }

    /**
     * @param Closure(): mixed $change
     */
    private function expectRefusal(Closure $change, string $reason): void
    {
        try {
            $change();
        } catch (DeployMarkUnusable $unusable) {
            self::assertStringContainsString($reason, $unusable->getMessage());

            return;
        }

        self::fail('A mark path Intakt cannot use was changed instead of reported.');
    }

    // A privileged user reads and writes past file modes, so the run that cannot set up the restriction is skipped instead of failing before the code is exercised.
    private function skipUnlessTheRestrictionHolds(bool $holds): void
    {
        if (!$holds) {
            self::markTestSkipped('This user is not bound by file modes.');
        }
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
