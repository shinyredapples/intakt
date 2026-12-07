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
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(UrgentWork::class)]
#[UsesClass(Walk::class)]
#[UsesClass(Task::class)]
#[UsesClass(PassedOverTasks::class)]
#[UsesClass(WorkPick::class)]
final class UrgentWorkTest extends TestCase
{
    public function testAWalkWithinTheReviewCapKeepsItsNormalPickWithoutAskingTheSourceAgain(): void
    {
        $source = $this->createMock(WorkSource::class);
        $source->expects($this->never())->method('nextWork');

        $walk = new UrgentWork($source)->pastNormalWorkIn($this->walkPicking(new Task(7, 'Task 7', 70, 'fix/seven'), CapAdmission::WithinTheCap), 'alpha');

        self::assertSame([7, false], [$walk->firstPickOf('alpha')?->number, $walk->passedOverBy('alpha')->contains(7)]);
    }

    public function testAnUrgentOnlyWalkPassesOverNormalPicksInMemoryUntilAnUrgentOne(): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnOnConsecutiveCalls(WorkPick::picked(new Task(6, 'Task 6', null, null)), WorkPick::picked(new Task(8, 'Task 8', null, null, TaskPriority::Urgent)));

        $walk = new UrgentWork($source)->pastNormalWorkIn($this->walkPicking(new Task(7, 'Task 7', 70, 'fix/seven'), CapAdmission::UrgentOnly), 'alpha');

        self::assertSame([8, true, true], [$walk->firstPickOf('alpha')?->number, $walk->passedOverBy('alpha')->contains(7), $walk->passedOverBy('alpha')->contains(6)]);
    }

    public function testAnUrgentOnlyWalkStopsAtATaskItAlreadyPassedOver(): void
    {
        $seven = new Task(7, 'Task 7', 70, 'fix/seven');
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturn(WorkPick::picked($seven));

        $walk = new UrgentWork($source)->pastNormalWorkIn($this->walkPicking($seven, CapAdmission::UrgentOnly), 'alpha');

        self::assertSame([[], 7], [$walk->nextContender() ?? [], $walk->firstPickOf('alpha')?->number]);
    }

    public function testAnUrgentOnlyWalkStopsWhenTheSourceOffersNothing(): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturn(WorkPick::nothing(NothingPicked::NoTaskReady));

        $walk = new UrgentWork($source)->pastNormalWorkIn($this->walkPicking(new Task(7, 'Task 7', 70, 'fix/seven'), CapAdmission::UrgentOnly), 'alpha');

        self::assertNull($walk->firstPickOf('alpha'));
    }

    private function walkPicking(Task $task, CapAdmission $admission): Walk
    {
        return new Walk(1, ['alpha'], ['alpha' => $task], ['alpha' => new PassedOverTasks()], [], $admission);
    }
}
