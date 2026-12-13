<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\MarkMainCiBlockers;

use Intakt\Core\Lanes\Domain\MainCiFailures;
use Intakt\Core\Lanes\UseCase\MarkMainCiBlockers\MarkMainCiBlockers;
use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\DefaultBranches;
use Intakt\Plugin\Forge\Contract\FailedCiGate;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeBudget;
use Intakt\Plugin\Forge\Contract\ForgeBudgets;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\WorkSource\Contract\OpenTask;
use Intakt\Plugin\WorkSource\Contract\OpenWork;
use Intakt\Plugin\WorkSource\Contract\TaskChange;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

#[CoversClass(MarkMainCiBlockers::class)]
#[CoversClass(MainCiFailures::class)]
#[UsesClass(FailedCiGate::class)]
#[UsesClass(CiRunOrigin::class)]
#[UsesClass(ForgeBudget::class)]
final class MarkMainCiBlockersTest extends TestCase
{
    private const string MAIN_HEAD = '4870aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testAGreenMainReadsNoOpenWork(): void
    {
        $work = $this->createMock(WorkSource::class);
        $work->expects($this->never())->method('openWork');

        new MarkMainCiBlockers($this->main(), $this->evidence([]), $work, self::createStub(BlockerMarks::class), $this->budgets(false), new NullLogger())->markIn('widget');
    }

    public function testAGateFailingOnlyInAPullRequestRunOnMainsHeadReadsNoOpenWork(): void
    {
        $work = $this->createMock(WorkSource::class);
        $work->expects($this->never())->method('openWork');
        $failed = new FailedCiGate('audit', new CommitId(self::MAIN_HEAD), new CiRunOrigin('10', 'pull_request', null));

        new MarkMainCiBlockers($this->main(), $this->evidence([$failed]), $work, self::createStub(BlockerMarks::class), $this->budgets(false), new NullLogger())->markIn('widget');
    }

    public function testAForgeReadThatFailsIsLoggedAndEndsNoTick(): void
    {
        $branches = self::createStub(DefaultBranches::class);
        $branches->method('pinnedOf')->willThrowException(new ForgeReadFailed('GitHub answered 502 to a read.'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('Blockers of project {project} were not marked: {reason}', self::callback(static fn (array $context): bool => 'widget' === $context['project'] && 'GitHub answered 502 to a read.' === $context['reason']));

        new MarkMainCiBlockers($branches, self::createStub(CiGateEvidence::class), self::createStub(WorkSource::class), self::createStub(BlockerMarks::class), $this->budgets(false), $logger)->markIn('widget');
    }

    public function testAForgeBudgetDownToItsReserveReadsNothingOfMain(): void
    {
        $branches = $this->createMock(DefaultBranches::class);
        $branches->expects($this->never())->method('pinnedOf');

        new MarkMainCiBlockers($branches, self::createStub(CiGateEvidence::class), self::createStub(WorkSource::class), self::createStub(BlockerMarks::class), $this->budgets(true), new NullLogger())->markIn('widget');
    }

    public function testAForgeBudgetAboveItsReserveReadsMain(): void
    {
        $branches = $this->createMock(DefaultBranches::class);
        $branches->expects($this->once())->method('pinnedOf')->with('widget')->willReturn(null);

        new MarkMainCiBlockers($branches, self::createStub(CiGateEvidence::class), self::createStub(WorkSource::class), self::createStub(BlockerMarks::class), $this->budgets(false), new NullLogger())->markIn('widget');
    }

    public function testARefusedMarkOfOneTaskStillMarksTheNextTask(): void
    {
        $marks = new RecordedBlockerMarks(refusedTask: 4870);

        new MarkMainCiBlockers($this->main(), $this->mainFailingAudit(), $this->twoFixes(), $marks, $this->budgets(false), new NullLogger())->markIn('widget');

        self::assertSame([4872], $marks->marked);
    }

    public function testAClaimThatCannotBeReadStillMarksTheNextTask(): void
    {
        $marks = new RecordedBlockerMarks(unreadTask: 4870);

        new MarkMainCiBlockers($this->main(), $this->mainFailingAudit(), $this->twoFixes(), $marks, $this->budgets(false), new NullLogger())->markIn('widget');

        self::assertSame([4872], $marks->marked);
    }

    public function testARateLimitOnOneTaskEndsTheScan(): void
    {
        $marks = new RecordedBlockerMarks(rateLimitedTask: 4870);

        new MarkMainCiBlockers($this->main(), $this->mainFailingAudit(), $this->twoFixes(), $marks, $this->budgets(false), new NullLogger())->markIn('widget');

        self::assertSame([], $marks->marked);
    }

    public function testOwedIssueMarksAreFinishedWhileMainIsGreen(): void
    {
        $marks = $this->createMock(BlockerMarks::class);
        $marks->expects($this->once())->method('finishOwed')->with('widget');

        new MarkMainCiBlockers($this->main(), $this->evidence([]), self::createStub(WorkSource::class), $marks, $this->budgets(false), new NullLogger())->markIn('widget');
    }

    public function testAnOwedMarkThatFailsStillMarksNewBlockers(): void
    {
        $marks = new RecordedBlockerMarks(owedRefused: true);

        new MarkMainCiBlockers($this->main(), $this->mainFailingAudit(), $this->twoFixes(), $marks, $this->budgets(false), new NullLogger())->markIn('widget');

        self::assertSame([4870, 4872], $marks->marked);
    }

    public function testNoOwedMarkIsWrittenWhileTheForgeBudgetIsDownToItsReserve(): void
    {
        $marks = $this->createMock(BlockerMarks::class);
        $marks->expects($this->never())->method('finishOwed');

        new MarkMainCiBlockers($this->main(), $this->evidence([]), self::createStub(WorkSource::class), $marks, $this->budgets(true), new NullLogger())->markIn('widget');
    }

    private function mainFailingAudit(): CiGateEvidence
    {
        return $this->evidence([new FailedCiGate('audit', new CommitId(self::MAIN_HEAD), new CiRunOrigin('921', 'push', null))]);
    }

    private function twoFixes(): WorkSource
    {
        $work = self::createStub(WorkSource::class);
        $work->method('openWork')->willReturn(new OpenWork([
            new OpenTask(4870, 'Update the advised package', TaskPriority::Normal, [], [new TaskChange('https://github.com/acme/widget/pull/4871')]),
            new OpenTask(4872, 'Another fix of the audit gate', TaskPriority::Normal, [], [new TaskChange('https://github.com/acme/widget/pull/4873')]),
        ], []));

        return $work;
    }

    private function main(): DefaultBranches
    {
        $branches = self::createStub(DefaultBranches::class);
        $branches->method('pinnedOf')->willReturn(new ForgeBranch('main', new CommitId(self::MAIN_HEAD), true, true, false));

        return $branches;
    }

    /**
     * @param list<FailedCiGate> $failed
     */
    private function evidence(array $failed): CiGateEvidence
    {
        $evidence = self::createStub(CiGateEvidence::class);
        $evidence->method('failedGatesOnBranch')->willReturn($failed);

        return $evidence;
    }

    private function budgets(bool $reserveInForce): ForgeBudgets
    {
        $budgets = self::createStub(ForgeBudgets::class);
        $budgets->method('thisHour')->willReturn([new ForgeBudget('678', 4100, $reserveInForce ? 900 : 4000, $reserveInForce)]);

        return $budgets;
    }
}
