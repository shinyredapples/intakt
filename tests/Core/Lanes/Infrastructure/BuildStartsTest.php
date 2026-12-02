<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\BuildStart;
use Intakt\Core\Lanes\Domain\ShareStanding;
use Intakt\Core\Lanes\Domain\WeeklyStarts;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;

#[Group('persistence')]
#[CoversClass(BuildStarts::class)]
#[UsesClass(BuildStart::class)]
#[UsesClass(WeeklyStarts::class)]
#[UsesClass(ShareStanding::class)]
final class BuildStartsTest extends KernelTestCase
{
    public function testStartsAreCountedPerProjectWithinTheWeek(): void
    {
        $at = new DateTimeImmutable('2026-12-02 10:00:00 UTC');
        $this->starts()->record('alpha', $at);
        $this->starts()->record('alpha', $at->modify('+1 hour'));
        $this->starts()->record('beta', $at);

        $week = $this->starts()->thisWeek($at);

        self::assertSame([2, 1, 0], [$week->of('alpha'), $week->of('beta'), $week->of('gamma')]);
    }

    public function testStartsAreCountedByTheExactName(): void
    {
        $at = new DateTimeImmutable('2026-12-02 10:00:00 UTC');
        $this->starts()->record('Alpha', $at);
        $this->starts()->record('alpha', $at);
        $this->starts()->record('alpha', $at);

        $week = $this->starts()->thisWeek($at);

        self::assertSame([1, 2, 0], [$week->of('Alpha'), $week->of('alpha'), $week->of('ALPHA')]);
    }

    public function testAProjectNamedWithDigitsIsCountedByItsName(): void
    {
        $at = new DateTimeImmutable('2026-12-02 10:00:00 UTC');
        $this->starts()->record('7', $at);

        $week = $this->starts()->thisWeek($at);

        self::assertSame([1, 0], [$week->of('7'), $week->of('07')]);
    }

    public function testAStartOfTheWeekBeforeIsNotCountedThisWeek(): void
    {
        $this->starts()->record('alpha', new DateTimeImmutable('2026-11-29 23:59:59 UTC'));
        $this->starts()->record('alpha', new DateTimeImmutable('2026-11-30 00:00:00 UTC'));

        self::assertSame(1, $this->starts()->thisWeek(new DateTimeImmutable('2026-12-06 23:59:59 UTC'))->of('alpha'));
    }

    public function testAStartOfTheNextWeekIsNotCountedThisWeek(): void
    {
        $this->starts()->record('alpha', new DateTimeImmutable('2026-12-07 00:00:00 UTC'));

        self::assertSame(0, $this->starts()->thisWeek(new DateTimeImmutable('2026-12-06 23:59:59 UTC'))->of('alpha'));
    }

    public function testTheWeekIsBoundedInUtcWhateverTheZoneOfTheInstant(): void
    {
        $this->starts()->record('alpha', new DateTimeImmutable('2026-11-30 00:30:00', new DateTimeZone('Europe/Berlin')));

        self::assertSame([1, 0], [
            $this->starts()->thisWeek(new DateTimeImmutable('2026-11-29 23:45:00 UTC'))->of('alpha'),
            $this->starts()->thisWeek(new DateTimeImmutable('2026-11-30 00:15:00 UTC'))->of('alpha'),
        ]);
    }

    // Forced order: the clock is read for the claim, crosses midnight into the next week, and only then is the start recorded with the first reading.
    public function testAStartIsChargedToTheWeekOfTheInstantPassedInWhenTheClockCrossesMidnight(): void
    {
        $clock = new MockClock('2026-12-06 23:59:59 UTC');
        $claimedAt = $clock->now();
        $clock->sleep(2);

        $this->starts()->record('alpha', $claimedAt);

        self::assertSame([1, 0], [
            $this->starts()->thisWeek($claimedAt)->of('alpha'),
            $this->starts()->thisWeek($clock->now())->of('alpha'),
        ]);
    }

    // Forced order with the ledger: each recorded start moves the other project of an equal share to the front.
    public function testEachRecordedStartHandsTheFirstPlaceToTheOtherProject(): void
    {
        $at = new DateTimeImmutable('2026-12-02 10:00:00 UTC');
        $shares = ['alpha' => 50, 'beta' => 50];

        $before = ShareStanding::of($shares, $this->starts()->thisWeek($at), ['alpha', 'beta'])->order();
        $this->starts()->record('alpha', $at);
        $afterAlpha = ShareStanding::of($shares, $this->starts()->thisWeek($at), ['alpha', 'beta'])->order();
        $this->starts()->record('beta', $at);
        $afterBeta = ShareStanding::of($shares, $this->starts()->thisWeek($at), ['alpha', 'beta'])->order();

        self::assertSame([['alpha', 'beta'], ['beta', 'alpha'], ['alpha', 'beta']], [$before, $afterAlpha, $afterBeta]);
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
    }

    private function starts(): BuildStarts
    {
        return new BuildStarts($this->manager());
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
