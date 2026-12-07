<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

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
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[CoversClass(UrgentWork::class)]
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

        $walk = new UrgentWork($source)->pastNormalWorkIn($this->walkPicking(new Task(7, 'Task 7', 70, 'fix/seven'), CapAdmission::WithinTheCap), 'alpha');

        self::assertSame([7, false], [$walk->firstPickOf('alpha')?->number, $walk->passedOverBy('alpha')->contains(7)]);
    }

    public function testAnUrgentOnlyWalkWhosePickIsUrgentReadsNoListing(): void
    {
        $source = $this->createMock(WorkSource::class);
        $source->expects($this->never())->method('queue');

        $walk = new UrgentWork($source)->pastNormalWorkIn($this->walkPicking(new Task(8, 'Task 8', null, null, TaskPriority::Urgent), CapAdmission::UrgentOnly), 'alpha');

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

        $walk = new UrgentWork($source)->pastNormalWorkIn($this->walkPicking(new Task(7, 'Task 7', 70, 'fix/seven'), CapAdmission::UrgentOnly), 'alpha');

        self::assertSame(8, $walk->firstPickOf('alpha')?->number);
    }

    public function testAnIncompleteListingPassesOverNormalPicksInMemoryUntilAnUrgentOne(): void
    {
        $source = $this->sourceWithAnIncompleteListing();
        $source->method('nextWork')->willReturnOnConsecutiveCalls(WorkPick::picked(new Task(6, 'Task 6', null, null)), WorkPick::picked(new Task(8, 'Task 8', null, null, TaskPriority::Urgent)));

        $walk = new UrgentWork($source)->pastNormalWorkIn($this->walkPicking(new Task(7, 'Task 7', 70, 'fix/seven'), CapAdmission::UrgentOnly), 'alpha');

        self::assertSame([8, true, true], [$walk->firstPickOf('alpha')?->number, $walk->passedOverBy('alpha')->contains(7), $walk->passedOverBy('alpha')->contains(6)]);
    }

    public function testAnIncompleteListingStopsAtATaskItAlreadyPassedOver(): void
    {
        $seven = new Task(7, 'Task 7', 70, 'fix/seven');
        $source = $this->sourceWithAnIncompleteListing();
        $source->method('nextWork')->willReturn(WorkPick::picked($seven));

        $walk = new UrgentWork($source)->pastNormalWorkIn($this->walkPicking($seven, CapAdmission::UrgentOnly), 'alpha');

        self::assertSame([[], 7], [$walk->nextContender() ?? [], $walk->firstPickOf('alpha')?->number]);
    }

    public function testAnIncompleteListingStopsWhenTheSourceOffersNothing(): void
    {
        $source = $this->sourceWithAnIncompleteListing();
        $source->method('nextWork')->willReturn(WorkPick::nothing(NothingPicked::NoTaskReady));

        $walk = new UrgentWork($source)->pastNormalWorkIn($this->walkPicking(new Task(7, 'Task 7', 70, 'fix/seven'), CapAdmission::UrgentOnly), 'alpha');

        self::assertNull($walk->firstPickOf('alpha'));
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
