<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Intakt\Core\Budget\Contract\DeployReviewAdmission;
use Intakt\Core\Budget\Contract\ReviewAdmissionUnknown;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Infrastructure\DeployMark;
use Intakt\Core\Budget\Infrastructure\DeployMarkUnusable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\DeployReviewAdmissionMark;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

#[Group('persistence')]
#[CoversClass(DeployReviewAdmissionMark::class)]
#[CoversClass(DeployMarkUnusable::class)]
#[CoversClass(ReviewAdmissionUnknown::class)]
#[CoversClass(DeployMark::class)]
#[CoversClass(OwnerHolds::class)]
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

    public function testAMarkAnEarlierDeployLeftIsReplacedWhenTheNextDeployPlacesItsDrain(): void
    {
        $this->mark()->close($this->mark()->placeTheDeploysDrain($this->later('+1 hour')));

        $this->mark()->placeTheDeploysDrain($this->later('+2 hours'));

        self::assertFalse($this->mark()->closedByADeploy());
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
            self::assertStringContainsString('cannot be removed (it is not a regular file)', $unusable->getMessage());
        }

        self::assertStringEqualsFile($this->file().'/inside', 'the owner\'s file');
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
            self::assertFalse(is_executable($this->directory), 'The folder stayed searchable, so this run proves nothing.');
            $this->mark()->closedByADeploy();
            self::fail('A mark behind a folder this user cannot search was read as open.');
        } catch (ReviewAdmissionUnknown $unknown) {
            self::assertStringContainsString('its folder cannot be searched', $unknown->getMessage());
        } finally {
            chmod($this->directory, $mode);
        }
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

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
