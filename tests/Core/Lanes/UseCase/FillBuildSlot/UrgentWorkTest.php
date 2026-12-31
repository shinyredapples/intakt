<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Budget\Contract\Holds;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\BuildHolds;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\BuildsHeld;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\CapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\UrgentWork;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\Walk;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkQueue;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(UrgentWork::class)]
#[UsesClass(BuildHolds::class)]
#[UsesClass(BuildsHeld::class)]
#[UsesClass(SharedHold::class)]
#[UsesClass(Walk::class)]
#[UsesClass(Task::class)]
#[UsesClass(PassedOverTasks::class)]
#[UsesClass(WorkPick::class)]
#[UsesClass(WorkQueue::class)]
final class UrgentWorkTest extends TestCase
{
    public function testAWalkWithinTheReviewCapKeepsItsNormalPickWithoutAskingTheSourceAgain(): void
    {
        $source = $this->createMock(WorkSource::class);
        $source->expects($this->never())->method('nextWork');
        $source->expects($this->never())->method('queue');

        $walk = new UrgentWork($source, NoHolds::forBuilds())->pastNormalWorkIn($this->walkPicking(new Task(7, 'Task 7', 70, 'fix/seven'), CapAdmission::WithinTheCap), 'alpha');

        self::assertSame([7, false], [$walk->firstPickOf('alpha')?->number, $walk->passedOverBy('alpha')->contains(7)]);
    }

    public function testAnUrgentOnlyWalkWhosePickIsUrgentReadsNoListing(): void
    {
        $source = $this->createMock(WorkSource::class);
        $source->expects($this->never())->method('queue');

        $walk = new UrgentWork($source, NoHolds::forBuilds())->pastNormalWorkIn($this->walkPicking(new Task(8, 'Task 8', null, null, TaskPriority::Urgent), CapAdmission::UrgentOnly), 'alpha');

        self::assertSame(8, $walk->firstPickOf('alpha')?->number);
    }

    public function testACompleteListingPassesOverEveryNormalTaskWithOneMorePick(): void
    {
        $urgent = new Task(8, 'Task 8', null, null, TaskPriority::Urgent);
        $source = $this->createMock(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::listed([new Task(7, 'Task 7', 70, 'fix/seven'), new Task(6, 'Task 6', null, null), $urgent], []));
        $source->expects($this->once())->method('nextWork')
            ->with('alpha', WorkerState::Free, self::callback(static fn (PassedOverTasks $passedOver): bool => $passedOver->contains(7) && $passedOver->contains(6) && !$passedOver->contains(8)))
            ->willReturn(WorkPick::picked($urgent));

        $walk = new UrgentWork($source, NoHolds::forBuilds())->pastNormalWorkIn($this->walkPicking(new Task(7, 'Task 7', 70, 'fix/seven'), CapAdmission::UrgentOnly), 'alpha');

        self::assertSame(8, $walk->firstPickOf('alpha')?->number);
    }

    public function testAnIncompleteListingPassesOverNormalPicksInMemoryUntilAnUrgentOne(): void
    {
        $source = $this->sourceWithAnIncompleteListing();
        $source->method('nextWork')->willReturnOnConsecutiveCalls(WorkPick::picked(new Task(6, 'Task 6', null, null)), WorkPick::picked(new Task(8, 'Task 8', null, null, TaskPriority::Urgent)));

        $walk = new UrgentWork($source, NoHolds::forBuilds())->pastNormalWorkIn($this->walkPicking(new Task(7, 'Task 7', 70, 'fix/seven'), CapAdmission::UrgentOnly), 'alpha');

        self::assertSame([8, true, true], [$walk->firstPickOf('alpha')?->number, $walk->passedOverBy('alpha')->contains(7), $walk->passedOverBy('alpha')->contains(6)]);
    }

    public function testAnIncompleteListingStopsAtATaskItAlreadyPassedOver(): void
    {
        $seven = new Task(7, 'Task 7', 70, 'fix/seven');
        $source = $this->sourceWithAnIncompleteListing();
        $source->method('nextWork')->willReturn(WorkPick::picked($seven));

        $walk = new UrgentWork($source, NoHolds::forBuilds())->pastNormalWorkIn($this->walkPicking($seven, CapAdmission::UrgentOnly), 'alpha');

        self::assertSame([[], 7], [$walk->nextContender() ?? [], $walk->firstPickOf('alpha')?->number]);
    }

    public function testAnIncompleteListingStopsWhenTheSourceOffersNothing(): void
    {
        $source = $this->sourceWithAnIncompleteListing();
        $source->method('nextWork')->willReturn(WorkPick::nothing(NothingPicked::NoTaskReady));

        $walk = new UrgentWork($source, NoHolds::forBuilds())->pastNormalWorkIn($this->walkPicking(new Task(7, 'Task 7', 70, 'fix/seven'), CapAdmission::UrgentOnly), 'alpha');

        self::assertNull($walk->firstPickOf('alpha'));
    }

    #[TestWith([SharedHold::Pause])]
    #[TestWith([SharedHold::Drain])]
    public function testAHoldPlacedDuringTheFirstPickStopsTheSearchBeforeTheListingIsRead(SharedHold $hold): void
    {
        $source = $this->createMock(WorkSource::class);
        $source->expects($this->never())->method('queue');
        $source->expects($this->never())->method('nextWork');

        $this->expectExceptionObject(new BuildsHeld($hold));

        new UrgentWork($source, $this->holdsPlacing($hold, static fn (): bool => true))->pastNormalWorkIn($this->walkPicking(new Task(7, 'Task 7', 70, 'fix/seven'), CapAdmission::UrgentOnly), 'alpha');
    }

    #[TestWith([SharedHold::Pause])]
    #[TestWith([SharedHold::Drain])]
    public function testAHoldPlacedWhileACompleteListingIsReadStopsThePickPastIt(SharedHold $hold): void
    {
        $read = false;
        $source = $this->createMock(WorkSource::class);
        $source->expects($this->once())->method('queue')->willReturnCallback(static function () use (&$read): WorkQueue {
            $read = true;

            return WorkQueue::listed([new Task(7, 'Task 7', 70, 'fix/seven'), new Task(8, 'Task 8', null, null, TaskPriority::Urgent)], []);
        });
        $source->expects($this->never())->method('nextWork');

        $this->expectExceptionObject(new BuildsHeld($hold));

        new UrgentWork($source, $this->holdsPlacing($hold, static function () use (&$read): bool {
            return $read;
        }))->pastNormalWorkIn($this->walkPicking(new Task(7, 'Task 7', 70, 'fix/seven'), CapAdmission::UrgentOnly), 'alpha');
    }

    #[TestWith([SharedHold::Pause])]
    #[TestWith([SharedHold::Drain])]
    public function testAHoldPlacedDuringAPickPastAnIncompleteListingStopsTheNextPick(SharedHold $hold): void
    {
        $picks = 0;
        $source = $this->sourceWithAnIncompleteListing();
        $source->method('nextWork')->willReturnCallback(static function () use (&$picks): WorkPick {
            ++$picks;

            return WorkPick::picked(new Task(5 + $picks, 'Another normal task', null, null));
        });

        try {
            new UrgentWork($source, $this->holdsPlacing($hold, static function () use (&$picks): bool {
                return $picks > 0;
            }))->pastNormalWorkIn($this->walkPicking(new Task(7, 'Task 7', 70, 'fix/seven'), CapAdmission::UrgentOnly), 'alpha');
            self::fail('The search went on past the hold.');
        } catch (BuildsHeld $held) {
            self::assertSame([$hold, 1], [$held->hold, $picks]);
        }
    }

    /**
     * @param callable(): bool $placed
     */
    private function holdsPlacing(SharedHold $hold, callable $placed): BuildHolds
    {
        $holds = self::createStub(Holds::class);
        $holds->method('sharedInEffect')->willReturnCallback(static fn (): array => $placed() ? [$hold] : []);

        return new BuildHolds($holds, new NullLogger(), NoHolds::ownerWithPlaces(), NoHolds::noNotices());
    }

    private function sourceWithAnIncompleteListing(): WorkSource&Stub
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::incomplete());

        return $source;
    }

    private function walkPicking(Task $task, CapAdmission $admission): Walk
    {
        return new Walk(1, ['alpha'], ['alpha' => $task], ['alpha' => new PassedOverTasks()], [], $admission);
    }
}
