<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Infrastructure\StoredRoundStalls;
use Intakt\Core\Review\UseCase\ReviewChange\UpperWait;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\Infrastructure\ReviewSlots;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Watcher\Infrastructure\DeployAdmission;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Uid\UuidV7;

// A real round of two reviewers, because its wait ceiling then falls three hours after its start (two review ceilings and the judge's).
#[CoversClass(StoredRoundStalls::class)]
#[UsesClass(UpperWait::class)]
#[UsesClass(ReviewSlots::class)]
#[UsesClass(StartedRound::class)]
final class StoredRoundStallsTest extends KernelTestCase
{
    private RoundFixture $fixture;

    public function testARoundOneSecondBeforeItsWaitCeilingHasNotStalled(): void
    {
        $roundId = $this->fixture->startOn($this->fixture->bus, 2);
        $this->fixture->clock->modify('+10799 seconds');

        self::assertFalse($this->stalls()->pastItsWaitCeiling($roundId));
    }

    public function testARoundAtItsWaitCeilingHasStalled(): void
    {
        $roundId = $this->fixture->startOn($this->fixture->bus, 2);
        $this->fixture->clock->modify('+10800 seconds');

        self::assertTrue($this->stalls()->pastItsWaitCeiling($roundId));
    }

    public function testAnIdThatIsNoUuidOrNamesNoStoredRoundHasNotStalled(): void
    {
        $unknown = new UuidV7(UuidV7::generate($this->fixture->clock->now()))->toRfc4122();
        $this->fixture->clock->modify('+1 year');

        self::assertSame([false, false], [$this->stalls()->pastItsWaitCeiling('round-1'), $this->stalls()->pastItsWaitCeiling($unknown)]);
    }

    public function testTheWatchersRoundThatStallsAtItsWaitCeilingFreesItsReviewSlotAtTheNextCount(): void
    {
        $roundId = $this->fixture->startOn($this->fixture->bus, 2);
        $this->fixture->entities->persist(new StartedRound('alpha', RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z'), $roundId));
        $this->fixture->entities->flush();
        $this->fixture->entities->clear();
        $slots = new ReviewSlots($this->fixture->entities, new LockFactory(new InMemoryStore()), 1, $this->stalls(), new DeployAdmission());
        $inTime = $slots->free();
        $this->fixture->clock->modify('+10800 seconds');

        self::assertSame([0, 1], [$inTime, $slots->free()]);
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private function stalls(): StoredRoundStalls
    {
        return new StoredRoundStalls($this->fixture->entities, $this->fixture->clock, new UpperWait());
    }
}
