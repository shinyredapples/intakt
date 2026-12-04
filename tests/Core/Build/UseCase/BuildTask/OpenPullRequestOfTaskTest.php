<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\UseCase\BuildTask\BuildRun;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskRequest;
use Intakt\Core\Build\UseCase\BuildTask\EndedStep;
use Intakt\Core\Build\UseCase\BuildTask\OpenPullRequestOfTask;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenChangeListing;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Intakt\Tests\Core\Build\ReadBackLedger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OpenPullRequestOfTask::class)]
#[UsesClass(BuildRun::class)]
#[UsesClass(BuildTaskRequest::class)]
#[UsesClass(EndedStep::class)]
#[UsesClass(ChangeId::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(OpenChange::class)]
#[UsesClass(OpenChangeListing::class)]
#[UsesClass(ReadBackLedger::class)]
final class OpenPullRequestOfTaskTest extends TestCase
{
    private ReadBackLedger $ledger;

    public function testAPullRequestTheTaskOpenedThatTheForgeStillListsIsItsOpenPullRequestInAnyLetterCase(): void
    {
        $this->recorded('alpha', 7, EndedStep::ofPullRequest(new ChangeId('https://github.com/acme/alpha/pull/1')));

        $open = $this->openOf($this->listing('https://github.com/ACME/Alpha/pull/1'));

        self::assertSame('https://github.com/acme/alpha/pull/1', $open?->value);
    }

    public function testAPullRequestTheForgeNoLongerListsLeavesTheTaskWithoutAnOpenOne(): void
    {
        $this->recorded('alpha', 7, EndedStep::ofPullRequest(new ChangeId('https://github.com/acme/alpha/pull/1')));

        self::assertNull($this->openOf($this->listing('https://github.com/acme/alpha/pull/2')));
    }

    public function testThePullRequestOfAnEarlierRunOfTheTaskCountsWhileItIsOpen(): void
    {
        $this->recorded('alpha', 7, EndedStep::ofPullRequest(new ChangeId('https://github.com/acme/alpha/pull/1')));
        $this->recorded('alpha', 7, EndedStep::ofPullRequest(new ChangeId('https://github.com/acme/alpha/pull/2')));

        self::assertSame('https://github.com/acme/alpha/pull/1', $this->openOf($this->listing('https://github.com/acme/alpha/pull/1'))?->value);
    }

    public function testATaskWithoutAPullRequestOfItsOwnAsksTheForgeNothing(): void
    {
        $this->recorded('alpha', 70, EndedStep::ofPullRequest(new ChangeId('https://github.com/acme/alpha/pull/1')));
        $this->recorded('beta', 7, EndedStep::ofPullRequest(new ChangeId('https://github.com/acme/beta/pull/1')));
        $this->recorded('alpha', 7, EndedStep::of(BuildStep::PullRequest, 'the forge refused the pull request'));
        $this->recorded('alpha', 7, EndedStep::of(BuildStep::Push, null));
        // Without a change, because a row written before the step recorded its pull request names none.
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, '{"project":"alpha","task":"7","run":"r","step":"pull_request","outcome":"passed","failure":null}'))->succeeded());
        $forge = $this->createMock(OpenChanges::class);
        $forge->expects(self::never())->method('listOpen');

        self::assertNull($this->openOf($forge));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAPullRequestOpenedOnTheRequestedBranchCountsWhileItIsOpenEvenWhenNoStepRowNamesIt(bool $finalStepRecorded): void
    {
        $this->recorded('alpha', 7, EndedStep::of(BuildStep::Push, null));
        $this->opened('alpha', 'feat/task', 'https://github.com/acme/alpha/pull/1');

        // Both shapes, because a build recorded before the step named its pull request wrote a final row without a change, and a run cut off after change_opened wrote none.
        if ($finalStepRecorded) {
            self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, '{"project":"alpha","task":"7","run":"run","step":"pull_request","outcome":"passed","failure":null}'))->succeeded());
        }

        self::assertSame('https://github.com/acme/alpha/pull/1', $this->openOf($this->listing('https://github.com/Acme/Alpha/pull/1'))?->value);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testARetryOnAnotherBranchFindsThePullRequestOfTheBranchAnEarlierPushRowWithoutABranchPushed(bool $finalStepRecorded): void
    {
        $this->pushed('alpha', 'feat/task-70');
        $this->pushed('alpha', 'feat/task-7');
        // Without a branch, because a push row written before the row named its branch is tied to the branch_pushed rows since its run's previous step row.
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, '{"project":"alpha","task":"7","run":"run","step":"push","outcome":"passed","failure":null,"next":"pull_request"}'))->succeeded());
        $this->opened('alpha', 'feat/task-7', 'https://github.com/acme/alpha/pull/1');

        if ($finalStepRecorded) {
            self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, '{"project":"alpha","task":"7","run":"run","step":"pull_request","outcome":"passed","failure":null}'))->succeeded());
        }

        self::assertSame('https://github.com/acme/alpha/pull/1', $this->openOf($this->listing('https://github.com/acme/alpha/pull/1'), 'feat/retry-7')?->value);
    }

    // Each shape of the push row, because rows written before the row named its branch, or before it named its head, are still in the ledger when another task's push came between the push and its row.
    #[TestWith(['{"project":"alpha","task":"7","run":"run","step":"push","outcome":"passed","failure":null,"next":"pull_request"}'])]
    #[TestWith(['{"project":"alpha","task":"7","run":"run","step":"push","outcome":"passed","failure":null,"next":"pull_request","branch":"feat/task-7"}'])]
    #[TestWith(['{"project":"alpha","task":"7","run":"run","step":"push","outcome":"passed","failure":null,"next":"pull_request","branch":"feat/task-7","head":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"}'])]
    public function testARetryOnAnotherBranchFindsThePullRequestOfItsPushWhenAnotherTasksPushCameBeforeItsPushRow(string $pushRow): void
    {
        $this->pushed('alpha', 'feat/task-7');
        $this->pushed('alpha', 'feat/task-8', str_repeat('b', 40));
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, $pushRow))->succeeded());
        $this->opened('alpha', 'feat/task-7', 'https://github.com/acme/alpha/pull/1');

        self::assertSame('https://github.com/acme/alpha/pull/1', $this->openOf($this->listing('https://github.com/acme/alpha/pull/1'), 'feat/retry-7')?->value);
    }

    public function testARetryOnAFreshBranchIgnoresThePullRequestAnotherTaskLaterOpenedOnTheBranchTheTaskPushed(): void
    {
        $this->pushed('alpha', 'feat/shared');
        $this->recorded('alpha', 7, EndedStep::ofPush('feat/shared', str_repeat('a', 40)));
        $this->recorded('alpha', 7, EndedStep::of(BuildStep::PullRequest, 'the forge refused the pull request'));
        $this->pushed('alpha', 'feat/shared', str_repeat('b', 40));
        $this->recorded('alpha', 8, EndedStep::ofPush('feat/shared', str_repeat('b', 40)));
        $this->openedOnHead('feat/shared', str_repeat('b', 40), 'https://github.com/acme/alpha/pull/2');
        $this->recorded('alpha', 8, EndedStep::ofPullRequest(new ChangeId('https://github.com/acme/alpha/pull/2')));

        self::assertNull($this->openOf($this->listing('https://github.com/acme/alpha/pull/2'), 'feat/retry-7'));
    }

    public function testAnOlderPushRowIsNotTiedToAPushBeforeThePreviousStepRowOfItsRun(): void
    {
        $this->pushed('alpha', 'feat/task-70');
        $this->recorded('alpha', 7, EndedStep::of(BuildStep::PrePushCheck, null));
        // Without a branch and with no push of its own recorded, so only the window since the run's previous row could tie it to a push.
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, '{"project":"alpha","task":"7","run":"run","step":"push","outcome":"passed","failure":null,"next":"pull_request"}'))->succeeded());
        $this->opened('alpha', 'feat/task-70', 'https://github.com/acme/alpha/pull/1');
        $forge = $this->createMock(OpenChanges::class);
        $forge->expects(self::never())->method('listOpen');

        self::assertNull($this->openOf($forge, 'feat/retry-7'));
    }

    // Both orders of the two push rows, and the task's own push in the same window, because the other task's row may be written before or after the older row and must take only its own push away.
    #[TestWith(['feat/task-8', 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', false, null])]
    #[TestWith(['feat/task-8', 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', true, null])]
    #[TestWith(['feat/task-7', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', false, 'https://github.com/acme/alpha/pull/1'])]
    #[TestWith(['feat/task-7', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', true, 'https://github.com/acme/alpha/pull/1'])]
    public function testAnOlderPushRowLeavesThePushAnotherTasksRowNamesToThatTask(string $openedBranch, string $openedHead, bool $otherRowFirst, ?string $expected): void
    {
        $this->recorded('alpha', 7, EndedStep::of(BuildStep::PrePushCheck, null));
        $this->pushed('alpha', 'feat/task-7');
        $this->pushed('alpha', 'feat/task-8', str_repeat('b', 40));

        if ($otherRowFirst) {
            $this->recorded('alpha', 8, EndedStep::ofPush('feat/task-8', str_repeat('b', 40)));
        }

        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, '{"project":"alpha","task":"7","run":"run","step":"push","outcome":"passed","failure":null,"next":"pull_request"}'))->succeeded());

        if (!$otherRowFirst) {
            $this->recorded('alpha', 8, EndedStep::ofPush('feat/task-8', str_repeat('b', 40)));
        }

        $this->openedOnHead($openedBranch, $openedHead, 'https://github.com/acme/alpha/pull/1');

        self::assertSame($expected, $this->openOf($this->listing('https://github.com/acme/alpha/pull/1'), 'feat/retry-7')?->value);
    }

    public function testARetryOnAnotherBranchFindsThePullRequestOfTheBranchThePushRowNamesEvenAfterAnotherPush(): void
    {
        $this->recorded('alpha', 7, EndedStep::ofPush('feat/task-7', str_repeat('a', 40)));
        $this->pushed('alpha', 'feat/task-70');
        $this->opened('alpha', 'feat/task-70', 'https://github.com/acme/alpha/pull/2');
        $this->opened('alpha', 'feat/task-7', 'https://github.com/acme/alpha/pull/1');

        self::assertSame('https://github.com/acme/alpha/pull/1', $this->openOf($this->listing('https://github.com/acme/alpha/pull/2', 'https://github.com/acme/alpha/pull/1'), 'feat/retry-7')?->value);
    }

    public function testTheBranchesOtherTasksOrProjectsPushedAskTheForgeNothing(): void
    {
        $this->pushed('alpha', 'feat/task-70');
        $this->recorded('alpha', 70, EndedStep::ofPush('feat/task-70', str_repeat('a', 40)));
        $this->recorded('beta', 7, EndedStep::ofPush('feat/task-7', str_repeat('a', 40)));
        $this->recorded('alpha', 7, EndedStep::of(BuildStep::Push, 'the remote refused the push'));
        $this->opened('alpha', 'feat/task-70', 'https://github.com/acme/alpha/pull/1');
        $this->opened('alpha', 'feat/task-7', 'https://github.com/acme/alpha/pull/2');
        $forge = $this->createMock(OpenChanges::class);
        $forge->expects(self::never())->method('listOpen');

        self::assertNull($this->openOf($forge, 'feat/retry-7'));
    }

    public function testABranchArgumentThatIsNotUtf8StillFindsThePullRequestTheTaskRecorded(): void
    {
        $this->recorded('alpha', 7, EndedStep::ofPullRequest(new ChangeId('https://github.com/acme/alpha/pull/1')));

        self::assertSame('https://github.com/acme/alpha/pull/1', $this->openOf($this->listing('https://github.com/acme/alpha/pull/1'), "feat/\xff")?->value);
    }

    public function testAForgeRateLimitOnAPullRequestOfTheBranchReachesTheCaller(): void
    {
        $this->opened('alpha', 'feat/task', 'https://github.com/acme/alpha/pull/1');
        $forge = self::createStub(OpenChanges::class);
        $forge->method('listOpen')->willThrowException(new ForgeRateLimited(new DateTimeImmutable('2026-12-02T11:00:00Z')));

        $this->expectException(ForgeRateLimited::class);

        $this->openOf($forge);
    }

    public function testAPullRequestOpenedOnAnotherBranchOrProjectAsksTheForgeNothing(): void
    {
        $this->opened('alpha', 'feat/task-70', 'https://github.com/acme/alpha/pull/1');
        $this->opened('beta', 'feat/task', 'https://github.com/acme/beta/pull/1');
        $this->opened('alpha', 'feat/task', '');
        $forge = $this->createMock(OpenChanges::class);
        $forge->expects(self::never())->method('listOpen');

        self::assertNull($this->openOf($forge));
    }

    public function testAForgeListingThatFailsReachesTheCaller(): void
    {
        $this->recorded('alpha', 7, EndedStep::ofPullRequest(new ChangeId('https://github.com/acme/alpha/pull/1')));
        $forge = self::createStub(OpenChanges::class);
        $forge->method('listOpen')->willThrowException(new ForgeReadFailed('GitHub answered 502.'));

        $this->expectExceptionObject(new ForgeReadFailed('GitHub answered 502.'));

        $this->openOf($forge);
    }

    protected function setUp(): void
    {
        $this->ledger = new ReadBackLedger(new InMemoryLedger());
    }

    private function recorded(string $project, int $task, EndedStep $ended): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, new BuildRun($project, $task, 'run')->stepPayload($ended)))->succeeded());
    }

    private function opened(string $project, string $branch, string $change): void
    {
        $this->changeOpened(['project' => $project, 'branch' => $branch, 'head' => str_repeat('a', 40), 'change' => $change]);
    }

    private function openedOnHead(string $branch, string $head, string $change): void
    {
        $this->changeOpened(['project' => 'alpha', 'branch' => $branch, 'head' => $head, 'change' => $change]);
    }

    /**
     * @param array<string, string> $payload
     */
    private function changeOpened(array $payload): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::ChangeOpened, json_encode($payload + ['opening' => 'created'], JSON_THROW_ON_ERROR)))->succeeded());
    }

    private function pushed(string $project, string $branch, string $head = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::BranchPushed, json_encode(['project' => $project, 'branch' => $branch, 'head' => $head], JSON_THROW_ON_ERROR)))->succeeded());
    }

    private function listing(string ...$changes): OpenChanges
    {
        $forge = self::createStub(OpenChanges::class);
        $forge->method('listOpen')->willReturn(OpenChangeListing::listed(array_map(static fn (string $change): OpenChange => new OpenChange(new ChangeId($change), new CommitId(str_repeat('a', 40)), new DateTimeImmutable('2026-12-01T10:00:00Z')), array_values($changes)), null));

        return $forge;
    }

    private function openOf(OpenChanges $forge, string $branch = 'feat/task'): ?ChangeId
    {
        return new OpenPullRequestOfTask($this->ledger, $forge)->of(new BuildTaskRequest('alpha', 7, 'remote', $branch, 'clone', 'image'));
    }
}
