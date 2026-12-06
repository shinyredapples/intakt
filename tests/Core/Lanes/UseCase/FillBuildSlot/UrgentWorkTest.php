<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Lanes\UseCase\FillBuildSlot\CapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\UrgentWork;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkQueue;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(UrgentWork::class)]
#[UsesClass(Task::class)]
#[UsesClass(PassedOverTasks::class)]
#[UsesClass(WorkPick::class)]
#[UsesClass(WorkQueue::class)]
#[UsesClass(CapAdmission::class)]
final class UrgentWorkTest extends TestCase
{
    public function testACompleteListingPassesOverEveryNormalTaskWithoutAPick(): void
    {
        $source = $this->createMock(WorkSource::class);
        $source->expects(self::once())->method('queue')->willReturn(WorkQueue::listed([$this->normal(7), $this->urgent(8), $this->normal(9)], []));
        $source->expects(self::never())->method('nextWork');

        $passedOver = new UrgentWork($source)->passingOverNormalWorkOf('alpha', new PassedOverTasks(3));

        self::assertSame([true, true, false, true], [$passedOver->contains(3), $passedOver->contains(7), $passedOver->contains(8), $passedOver->contains(9)]);
    }

    public function testWithinTheCapNothingIsPassedOverAndNothingIsListed(): void
    {
        $source = $this->createMock(WorkSource::class);
        $source->expects(self::never())->method('queue');

        $passedOver = new PassedOverTasks(3);

        self::assertSame($passedOver, new UrgentWork($source)->passingOverNormalWorkAt(CapAdmission::WithinTheCap, 'alpha', $passedOver));
    }

    public function testPastTheCapTheNormalWorkIsPassedOver(): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::listed([$this->normal(7), $this->urgent(8)], []));

        $passedOver = new UrgentWork($source)->passingOverNormalWorkAt(CapAdmission::PastTheCap, 'alpha', new PassedOverTasks());

        self::assertSame([true, false], [$passedOver->contains(7), $passedOver->contains(8)]);
    }

    public function testAnIncompleteListingPassesOverEachNormalPickUntilAnUrgentOne(): void
    {
        $passedOver = new UrgentWork($this->picking($this->normal(7), $this->normal(9), $this->urgent(8)))->passingOverNormalWorkOf('alpha', new PassedOverTasks());

        self::assertSame([true, true, false], [$passedOver->contains(7), $passedOver->contains(9), $passedOver->contains(8)]);
    }

    public function testAnIncompleteListingStopsWhenThePickOffersATaskAlreadyPassedOver(): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::incomplete());
        $source->method('nextWork')->willReturn(WorkPick::picked($this->normal(7)));

        $passedOver = new UrgentWork($source)->passingOverNormalWorkOf('alpha', new PassedOverTasks());

        self::assertSame([true, false], [$passedOver->contains(7), $passedOver->contains(8)]);
    }

    public function testAnIncompleteListingStopsWhenThePickOffersNothing(): void
    {
        $passedOver = new UrgentWork($this->picking($this->normal(7)))->passingOverNormalWorkOf('alpha', new PassedOverTasks());

        self::assertTrue($passedOver->contains(7));
    }

    public function testTheNextUrgentTaskIsOffered(): void
    {
        self::assertSame(8, new UrgentWork($this->picking($this->urgent(8)))->nextOf('alpha', new PassedOverTasks())?->number);
    }

    public function testANormalPickOffersNoUrgentTask(): void
    {
        self::assertNull(new UrgentWork($this->picking($this->normal(7)))->nextOf('alpha', new PassedOverTasks()));
    }

    public function testAnUrgentTaskAlreadyPassedOverIsNotOfferedAgain(): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturn(WorkPick::picked($this->urgent(8)));

        self::assertNull(new UrgentWork($source)->nextOf('alpha', new PassedOverTasks(8)));
    }

    // The listing is incomplete, so that every normal task is passed over through a pick of its own.
    private function picking(Task ...$tasks): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::incomplete());
        $source->method('nextWork')->willReturnCallback(static function (string $project, mixed $worker, PassedOverTasks $passedOver) use ($tasks): WorkPick {
            $left = array_values(array_filter($tasks, static fn (Task $task): bool => !$passedOver->contains($task->number)));

            return [] === $left ? WorkPick::nothing(NothingPicked::NoTaskReady) : WorkPick::picked($left[0]);
        });

        return $source;
    }

    private function normal(int $number): Task
    {
        return new Task($number, 'Task '.$number, null, null);
    }

    private function urgent(int $number): Task
    {
        return new Task($number, 'Task '.$number, null, null, TaskPriority::Urgent);
    }
}
