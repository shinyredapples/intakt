<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Lanes\UseCase\FillBuildSlot\CapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FirstPick;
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
#[CoversClass(FirstPick::class)]
#[UsesClass(Task::class)]
#[UsesClass(PassedOverTasks::class)]
#[UsesClass(WorkPick::class)]
#[UsesClass(WorkQueue::class)]
#[UsesClass(CapAdmission::class)]
final class UrgentWorkTest extends TestCase
{
    public function testACompleteListingPassesOverEveryNormalTaskAndPicksOnce(): void
    {
        $source = $this->createMock(WorkSource::class);
        $source->expects(self::once())->method('queue')->willReturn(WorkQueue::listed([$this->normal(7), $this->urgent(8), $this->normal(9)], []));
        $source->expects(self::once())->method('nextWork')->willReturn(WorkPick::picked($this->urgent(8)));

        $first = new UrgentWork($source)->firstUrgentPickOf('alpha', new PassedOverTasks(3));

        self::assertSame([true, true, false, true, 8], [$first->passedOver->contains(3), $first->passedOver->contains(7), $first->passedOver->contains(8), $first->passedOver->contains(9), $first->task?->number]);
    }

    public function testWithinTheCapNothingIsPassedOverAndTheSourcesOwnPickStands(): void
    {
        $source = $this->createMock(WorkSource::class);
        $source->expects(self::never())->method('queue');
        $source->method('nextWork')->willReturn(WorkPick::picked($this->normal(7)));
        $passedOver = new PassedOverTasks(3);

        $first = new UrgentWork($source)->firstPickAt(CapAdmission::WithinTheCap, 'alpha', $passedOver);

        self::assertSame([$passedOver, 7], [$first->passedOver, $first->task?->number]);
    }

    public function testPastTheCapTheNormalWorkIsPassedOverAndTheUrgentTaskPicked(): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::listed([$this->normal(7), $this->urgent(8)], []));
        $source->method('nextWork')->willReturn(WorkPick::picked($this->urgent(8)));

        $first = new UrgentWork($source)->firstPickAt(CapAdmission::PastTheCap, 'alpha', new PassedOverTasks());

        self::assertSame([true, false, 8], [$first->passedOver->contains(7), $first->passedOver->contains(8), $first->task?->number]);
    }

    public function testAnIncompleteListingPassesOverEachNormalPickUntilAnUrgentOne(): void
    {
        $first = new UrgentWork($this->picking($this->normal(7), $this->normal(9), $this->urgent(8)))->firstUrgentPickOf('alpha', new PassedOverTasks());

        self::assertSame([true, true, false, 8], [$first->passedOver->contains(7), $first->passedOver->contains(9), $first->passedOver->contains(8), $first->task?->number]);
    }

    // The urgent pick that ends the search is kept, because asking the source again could fail on a read and leave the slot free beside urgent work.
    public function testTheUrgentPickThatEndsAnIncompleteListingsSearchSurvivesALaterReadFailure(): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::incomplete());
        $source->method('nextWork')->willReturnOnConsecutiveCalls(
            WorkPick::picked(new Task(7, 'Normal rework', 70, 'fix/seven')),
            WorkPick::picked($this->urgent(9)),
            WorkPick::nothing(NothingPicked::ListingIncomplete),
        );

        $first = new UrgentWork($source)->firstUrgentPickOf('alpha', new PassedOverTasks());

        self::assertSame([true, 9], [$first->passedOver->contains(7), $first->task?->number]);
    }

    public function testAnIncompleteListingStopsWithoutAPickWhenThePickOffersATaskAlreadyPassedOver(): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::incomplete());
        $source->method('nextWork')->willReturn(WorkPick::picked($this->normal(7)));

        $first = new UrgentWork($source)->firstUrgentPickOf('alpha', new PassedOverTasks());

        self::assertSame([true, false, null], [$first->passedOver->contains(7), $first->passedOver->contains(8), $first->task]);
    }

    public function testAnIncompleteListingStopsWithoutAPickWhenThePickOffersNothing(): void
    {
        $first = new UrgentWork($this->picking($this->normal(7)))->firstUrgentPickOf('alpha', new PassedOverTasks());

        self::assertSame([true, null], [$first->passedOver->contains(7), $first->task]);
    }

    public function testTheNextUrgentTaskIsOffered(): void
    {
        self::assertSame(8, new UrgentWork($this->picking($this->urgent(8)))->nextOf('alpha', new PassedOverTasks())?->number);
    }

    public function testANormalPickWithNothingBehindItOffersNoUrgentTask(): void
    {
        self::assertNull(new UrgentWork($this->picking($this->normal(7)))->nextOf('alpha', new PassedOverTasks()));
    }

    // Decision 2 of 2026-12-07 on #4498: the urgent rework's claim was lost, and the normal rework picked next must not hide the urgent new task behind it.
    public function testTheNextUrgentTaskIsOfferedPastANormalPickAfterALostUrgentClaim(): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::incomplete());
        $source->method('nextWork')->willReturnOnConsecutiveCalls(
            WorkPick::picked(new Task(7, 'Urgent rework', 70, 'fix/seven', TaskPriority::Urgent)),
            WorkPick::picked(new Task(8, 'Normal rework', 80, 'fix/eight')),
            WorkPick::picked($this->urgent(9)),
        );
        $search = new UrgentWork($source);

        $first = $search->firstUrgentPickOf('alpha', new PassedOverTasks());

        self::assertSame([7, 9], [$first->task?->number, $search->nextOf('alpha', $first->passedOver->with(7))?->number]);
    }

    public function testTheNextPickStopsAtANormalTaskOfferedAgain(): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturn(WorkPick::picked($this->normal(8)));

        self::assertNull(new UrgentWork($source)->nextOf('alpha', new PassedOverTasks(7)));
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
