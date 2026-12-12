<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Domain\OwnerHoldRecord;
use Intakt\Core\Budget\Domain\SharedHoldRecord;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;

#[Group('persistence')]
#[CoversClass(OwnerHolds::class)]
#[CoversClass(OwnerHoldRecord::class)]
#[CoversClass(DoctrineHolds::class)]
#[UsesClass(SharedHold::class)]
#[UsesClass(SharedHoldRecord::class)]
final class OwnerHoldsTest extends KernelTestCase
{
    private MockClock $clock;
    private EntityManagerInterface $entities;
    private OwnerHolds $owner;
    private DoctrineHolds $holds;

    public function testAnOwnerPauseIsInEffectUntilItsEnd(): void
    {
        $this->owner->place(SharedHold::Pause, $this->later('+2 hours'));

        $this->clock->sleep(2 * 3600 - 1);
        self::assertSame([SharedHold::Pause], $this->freshHolds());
        $this->clock->sleep(1);
        self::assertSame([], $this->freshHolds());
    }

    public function testTheEndOfAnOwnerDrainIsReadWhileItIsInEffectAndNotOnceItLapsed(): void
    {
        self::assertNull($this->owner->endOf(SharedHold::Drain));
        $this->owner->place(SharedHold::Drain, $this->later('+1 hour'));

        $this->clock->sleep(3600 - 1);
        self::assertEquals($this->later('+1 second'), $this->owner->endOf(SharedHold::Drain));
        $this->clock->sleep(1);
        self::assertNull($this->owner->endOf(SharedHold::Drain));
    }

    public function testLiftingTheOwnerPauseEndsItBeforeItsEnd(): void
    {
        $this->owner->place(SharedHold::Pause, $this->later('+2 hours'));

        self::assertTrue($this->owner->lift(SharedHold::Pause));
        self::assertSame([], $this->freshHolds());
    }

    public function testLiftingWhenNoOwnerPauseIsInEffectChangesNothing(): void
    {
        self::assertFalse($this->owner->lift(SharedHold::Pause));

        $this->owner->place(SharedHold::Pause, $this->later('+1 hour'));
        $this->clock->sleep(3600);

        self::assertFalse($this->owner->lift(SharedHold::Pause));
        self::assertSame([], $this->freshHolds());
    }

    public function testPausingAgainSetsTheNewEndAlsoWhenItIsSooner(): void
    {
        $this->owner->place(SharedHold::Pause, $this->later('+1 hour'));
        $this->owner->place(SharedHold::Pause, $this->later('+3 hours'));
        $this->clock->sleep(2 * 3600);
        self::assertSame([SharedHold::Pause], $this->freshHolds());

        $this->owner->place(SharedHold::Pause, $this->later('+1 minute'));
        $this->clock->sleep(60);

        self::assertSame([[], 1], [$this->freshHolds(), $this->rows()]);
    }

    public function testPausingAgainWithTheSameEndKeepsOneRow(): void
    {
        $this->owner->place(SharedHold::Pause, $this->later('+1 hour'));
        $this->owner->place(SharedHold::Pause, $this->later('+1 hour'));

        self::assertSame([[SharedHold::Pause], 1], [$this->freshHolds(), $this->rows()]);
    }

    public function testAPauseAnotherOwnerInsertsAfterThisOneFoundNoneGetsThisOnesEnd(): void
    {
        $other = sprintf(
            "INSERT INTO budget_owner_hold (hold, until, placed_at) VALUES ('pause', '%s', '%s')",
            $this->later('+1 hour')->format('Y-m-d H:i:s'),
            $this->clock->now()->format('Y-m-d H:i:s'),
        );
        $racing = DriverManager::getConnection($this->connection()->getParams(), new Configuration()->setMiddlewares([new AnotherOwnerPausesBeforeTheInsert($other)]));

        new OwnerHolds($racing, $this->clock)->place(SharedHold::Pause, $this->later('+3 hours'));
        $racing->close();
        $this->clock->sleep(2 * 3600);

        self::assertSame([[SharedHold::Pause], 1], [$this->freshHolds(), $this->rows()]);
    }

    public function testAPauseStillLandsWhenAResumeLiftsTheOtherOwnersPauseBeforeThisOneMovesItsEnd(): void
    {
        $other = sprintf(
            "INSERT INTO budget_owner_hold (hold, until, placed_at) VALUES ('pause', '%s', '%s')",
            $this->later('+1 hour')->format('Y-m-d H:i:s'),
            $this->clock->now()->format('Y-m-d H:i:s'),
        );
        $racing = DriverManager::getConnection(
            $this->connection()->getParams(),
            new Configuration()->setMiddlewares([new AnotherOwnerPausesBeforeTheInsert($other, "DELETE FROM budget_owner_hold WHERE hold = 'pause'")]),
        );

        new OwnerHolds($racing, $this->clock)->place(SharedHold::Pause, $this->later('+3 hours'));
        $racing->close();
        $this->clock->sleep(2 * 3600);

        self::assertSame([[SharedHold::Pause], 1], [$this->freshHolds(), $this->rows()]);
    }

    public function testLiftingTheOwnerPauseKeepsAPauseIntaktPlacedUntilItsEnd(): void
    {
        $this->holds->hold(SharedHold::Pause, $this->later('+1 hour'));
        $this->owner->place(SharedHold::Pause, $this->later('+3 hours'));

        self::assertTrue($this->owner->lift(SharedHold::Pause));
        self::assertSame([SharedHold::Pause], $this->freshHolds());
        $this->clock->sleep(3600);
        self::assertSame([], $this->freshHolds());
    }

    public function testLiftingTheOwnerDrainKeepsADrainIntaktPlacedUntilItsEnd(): void
    {
        $this->holds->hold(SharedHold::Drain, $this->later('+1 hour'));
        $this->owner->place(SharedHold::Drain, $this->later('+3 hours'));

        self::assertTrue($this->owner->lift(SharedHold::Drain));
        self::assertSame([SharedHold::Drain], $this->freshHolds());
        $this->clock->sleep(3600);
        self::assertSame([], $this->freshHolds());
    }

    public function testLiftingOneOwnerHoldLeavesTheOtherInEffect(): void
    {
        $this->owner->place(SharedHold::Pause, $this->later('+2 hours'));
        $this->owner->place(SharedHold::Drain, $this->later('+2 hours'));

        self::assertTrue($this->owner->lift(SharedHold::Pause));
        self::assertSame([SharedHold::Drain], $this->freshHolds());
        self::assertTrue($this->owner->lift(SharedHold::Drain));
        self::assertSame([], $this->freshHolds());
    }

    public function testTheOwnerPauseTakesItsPlaceAmongThePlacedHoldsInTheOrderTheyWin(): void
    {
        $this->holds->hold(SharedHold::BudgetBackOff, $this->later('+1 hour'));
        $this->holds->hold(SharedHold::Drain, $this->later('+1 hour'));
        $this->holds->hold(SharedHold::Pause, $this->later('+1 hour'));
        $this->owner->place(SharedHold::Pause, $this->later('+1 hour'));

        self::assertSame([SharedHold::Drain, SharedHold::Pause, SharedHold::BudgetBackOff], $this->freshHolds());
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        EmptyDatabase::rowsIn(self::getContainer());
        $this->entities = $entities;
        $this->clock = new MockClock('2026-11-02 08:00:00 UTC');
        $this->owner = new OwnerHolds($this->connection(), $this->clock);
        $this->holds = new DoctrineHolds($entities, $this->clock);
    }

    private function later(string $modifier): DateTimeImmutable
    {
        return $this->clock->now()->modify($modifier);
    }

    /**
     * @return list<SharedHold>
     */
    private function freshHolds(): array
    {
        $this->entities->clear();

        return $this->holds->sharedInEffect();
    }

    private function rows(): int
    {
        $count = $this->connection()->fetchOne('SELECT COUNT(*) FROM budget_owner_hold');
        self::assertIsInt($count);

        return $count;
    }

    private function connection(): Connection
    {
        return $this->entities->getConnection();
    }
}
