<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Infrastructure\DeployMarkUnusable;
use Intakt\Core\Budget\Infrastructure\DeployReviewAdmissionMark;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

#[Group('persistence')]
#[CoversClass(DeployReviewAdmissionMark::class)]
#[CoversClass(DeployMarkUnusable::class)]
#[CoversClass(OwnerHolds::class)]
#[UsesClass(SharedHold::class)]
final class DeployReviewAdmissionMarkTest extends KernelTestCase
{
    private MockClock $clock;

    private OwnerHolds $holds;

    private string $directory;

    public function testADrainWithNoMarkKeepsAdmittingReviewRounds(): void
    {
        $this->holds->place(SharedHold::Drain, $this->later('+2 hours'));

        self::assertFalse($this->mark()->closedByADeploy());
    }

    public function testAMarkHoldsReviewAdmissionClosedWhileTheDrainItNamesIsInEffect(): void
    {
        $this->holds->place(SharedHold::Drain, $this->later('+2 hours'));

        $this->mark()->close();

        self::assertTrue($this->mark()->closedByADeploy());
    }

    public function testLiftingTheDrainReopensReviewAdmission(): void
    {
        $this->holds->place(SharedHold::Drain, $this->later('+2 hours'));
        $this->mark()->close();

        self::assertTrue($this->holds->lift(SharedHold::Drain));

        self::assertFalse($this->mark()->closedByADeploy());
    }

    public function testTheLapseOfTheDrainReopensReviewAdmissionAtItsEnd(): void
    {
        $this->holds->place(SharedHold::Drain, $this->later('+2 hours'));
        $this->mark()->close();

        $this->clock->sleep(2 * 3600 - 1);
        self::assertTrue($this->mark()->closedByADeploy());
        $this->clock->sleep(1);
        self::assertFalse($this->mark()->closedByADeploy());
    }

    public function testALaterManualDrainKeepsAdmittingReviewRoundsAlthoughTheOldMarkStays(): void
    {
        $this->holds->place(SharedHold::Drain, $this->later('+2 hours'));
        $this->mark()->close();
        self::assertTrue($this->holds->lift(SharedHold::Drain));

        $this->clock->sleep(60);
        $this->holds->place(SharedHold::Drain, $this->later('+2 hours'));

        self::assertFileExists($this->directory.'/review-admission-closed');
        self::assertFalse($this->mark()->closedByADeploy());
    }

    public function testADrainPlacedAgainWithTheSameEndIsANewPlacementThatAdmitsRounds(): void
    {
        $end = $this->later('+2 hours');
        $this->holds->place(SharedHold::Drain, $end);
        $this->mark()->close();

        $this->clock->sleep(60);
        $this->holds->place(SharedHold::Drain, $end);

        self::assertFalse($this->mark()->closedByADeploy());
    }

    public function testClosingWithNoDrainInEffectIsRefusedAndWritesNoMark(): void
    {
        try {
            $this->mark()->close();
            self::fail('A mark was written with no drain in effect.');
        } catch (DeployMarkUnusable $refused) {
            self::assertStringContainsString('No owner drain is in effect', $refused->getMessage());
        }

        self::assertFileDoesNotExist($this->directory.'/review-admission-closed');
    }

    public function testAMarkPathThatIsNotAFileIsReportedInsteadOfReadAsOpen(): void
    {
        $this->holds->place(SharedHold::Drain, $this->later('+2 hours'));
        new Filesystem()->mkdir($this->directory.'/review-admission-closed');

        try {
            $this->mark()->closedByADeploy();
            self::fail('A mark path that is not a file was read as open.');
        } catch (DeployMarkUnusable $unusable) {
            self::assertStringContainsString('it is not a regular file', $unusable->getMessage());
        }
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->clock = new MockClock('2026-12-15 10:00:00 UTC');
        $this->holds = new OwnerHolds($connection, $this->clock);
        $this->directory = sys_get_temp_dir().'/intakt-review-admission-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    private function later(string $modifier): DateTimeImmutable
    {
        return $this->clock->now()->modify($modifier);
    }

    private function mark(): DeployReviewAdmissionMark
    {
        return new DeployReviewAdmissionMark($this->directory, $this->holds);
    }
}
