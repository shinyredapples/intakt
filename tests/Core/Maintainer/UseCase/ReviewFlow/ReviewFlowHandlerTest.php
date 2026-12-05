<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer\UseCase\ReviewFlow;

use Intakt\Core\Build\Contract\ParkedQuestions;
use Intakt\Core\Build\Contract\ParkedTask;
use Intakt\Core\Maintainer\Contract\FlowFinding;
use Intakt\Core\Maintainer\Contract\FlowReviewAnswer;
use Intakt\Core\Maintainer\Contract\FlowReviewRequest;
use Intakt\Core\Maintainer\Contract\HandOver;
use Intakt\Core\Maintainer\Contract\Holder;
use Intakt\Core\Maintainer\Contract\PriorityShare;
use Intakt\Core\Maintainer\Domain\FlowReport;
use Intakt\Core\Maintainer\Domain\FlowReportText;
use Intakt\Core\Maintainer\Infrastructure\FlowReports;
use Intakt\Core\Maintainer\UseCase\ReviewFlow\ReviewFlow;
use Intakt\Core\Maintainer\UseCase\ReviewFlow\ReviewFlowHandler;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Plugin\Vendor\Contract\FlowReviewVendor;
use Intakt\Plugin\WorkSource\Contract\OpenTask;
use Intakt\Plugin\WorkSource\Contract\OpenWork;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\Log\LogRecords;
use Intakt\Tests\Support\Log\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;

#[CoversClass(ReviewFlowHandler::class)]
#[UsesClass(ReviewFlow::class)]
#[UsesClass(FlowReports::class)]
#[UsesClass(FlowReport::class)]
#[UsesClass(FlowReportText::class)]
#[UsesClass(FlowReviewRequest::class)]
#[UsesClass(FlowReviewAnswer::class)]
#[UsesClass(FlowFinding::class)]
#[UsesClass(HandOver::class)]
#[UsesClass(Holder::class)]
#[UsesClass(PriorityShare::class)]
#[UsesClass(OpenWork::class)]
#[UsesClass(OpenTask::class)]
#[UsesClass(ParkedTask::class)]
final class ReviewFlowHandlerTest extends KernelTestCase
{
    /**
     * @var list<FlowReviewRequest>
     */
    private array $sessions = [];

    private ?FlowReviewAnswer $answer;

    public function testTheWeeklyRunHandsTheProjectsFlowReportToOneSession(): void
    {
        $this->answer = new FlowReviewAnswer([new FlowFinding('Task 1 holds 1 open task.', 'Answer its question first.', 'Hand-overs next week.')]);

        $this->handler($this->work(new OpenTask(1, 'Task 1', TaskPriority::Normal, []), new OpenTask(2, 'Task 2', TaskPriority::Normal, [])))(new ReviewFlow('alpha'));

        self::assertCount(1, $this->sessions);
        self::assertSame('alpha', $this->sessions[0]->project);
        self::assertStringStartsWith("Flow report of project alpha:\nHand-overs by what they hold:\n  #1 Task 1: parked on a question for a session, holds 0 open tasks\n", $this->sessions[0]->report);
        self::assertLoggedError('info', 'The weekly flow review of project alpha returned 1 findings.');
    }

    public function testEachReviewFlowStartsExactlyOneSessionForItsOwnProject(): void
    {
        $this->answer = new FlowReviewAnswer([]);
        $handler = $this->handler($this->work(new OpenTask(1, 'Task 1', TaskPriority::Normal, [])));

        $handler(new ReviewFlow('alpha'));
        $handler(new ReviewFlow('beta'));

        self::assertSame(['alpha', 'beta'], array_map(static fn (FlowReviewRequest $session): string => $session->project, $this->sessions));
        self::assertStringStartsWith('Flow report of project beta:', $this->sessions[1]->report);
        self::assertLoggedError('info', 'The weekly flow review of project alpha returned 0 findings.');
        self::assertLoggedError('info', 'The weekly flow review of project beta returned 0 findings.');
    }

    public function testAProjectWhoseOpenWorkCannotBeReadStartsNoSessionAndSaysWhy(): void
    {
        $this->handler(null)(new ReviewFlow('alpha'));

        self::assertSame([], $this->sessions);
        self::assertLoggedError('warning', 'The open work of project alpha could not be read in full, so no weekly flow review ran.');
    }

    public function testAnAnswerThatIsNoValidOneIsLoggedAsAFailedSession(): void
    {
        $this->handler($this->work(new OpenTask(1, 'Task 1', TaskPriority::Normal, [])))(new ReviewFlow('alpha'));

        self::assertCount(1, $this->sessions);
        self::assertLoggedError('error', 'The weekly flow review of project alpha returned no valid answer, so the session failed.');
    }

    public function testMoreUrgentTasksThanTheThresholdReachTheSessionAsAFindingAndChangeNoTask(): void
    {
        $this->answer = new FlowReviewAnswer([]);
        $urgent = new OpenTask(1, 'Task 1', TaskPriority::Urgent, []);
        $work = $this->work($urgent, new OpenTask(2, 'Task 2', TaskPriority::Normal, []));

        $this->handler($work, 0.2)(new ReviewFlow('alpha'));

        self::assertStringContainsString("  urgent: 1 (50%)\n  high: 0 (0%)\n  normal: 1 (50%)\n  low: 0 (0%)\n  finding for the session: more than 20% of the open tasks are urgent (maintainer.urgent_share)", $this->sessions[0]->report);
        self::assertSame(TaskPriority::Urgent, $urgent->priority);
        self::assertLoggedError('info', 'The weekly flow review of project alpha returned 0 findings.');
    }

    protected function setUp(): void
    {
        $this->sessions = [];
        $this->answer = null;
    }

    private function work(OpenTask ...$tasks): OpenWork
    {
        return new OpenWork(array_values($tasks), []);
    }

    private function handler(?OpenWork $work, float $urgentShare = 1 / 3): ReviewFlowHandler
    {
        $source = self::createStub(WorkSource::class);
        $source->method('openWork')->willReturn($work);
        $parked = self::createStub(ParkedQuestions::class);
        $parked->method('tasksOf')->willReturn([new ParkedTask(1)]);
        $vendor = self::createStub(FlowReviewVendor::class);
        $vendor->method('review')->willReturnCallback(function (FlowReviewRequest $request): ?FlowReviewAnswer {
            $this->sessions[] = $request;

            return $this->answer;
        });
        $reports = new FlowReports($source, $parked, self::createStub(LatestRoundStatus::class), new MockClock('2026-11-30 06:00:00 UTC'));

        return new ReviewFlowHandler($reports, new FlowReportText(), $vendor, new RecordingLogger(LogRecords::ofThisRun() ?? self::fail('No test log records.')), $urgentShare);
    }
}
