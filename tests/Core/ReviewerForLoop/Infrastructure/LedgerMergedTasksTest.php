<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\ReviewerForLoop\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BuildJobTokens;
use Intakt\Core\Build\Contract\BuildRows;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\ReviewerForLoop\Domain\MergedTask;
use Intakt\Core\ReviewerForLoop\Domain\MergedTasks;
use Intakt\Core\ReviewerForLoop\Domain\TaskTokens;
use Intakt\Core\ReviewerForLoop\Domain\Week;
use Intakt\Core\ReviewerForLoop\Infrastructure\LedgerBuildTokens;
use Intakt\Core\ReviewerForLoop\Infrastructure\LedgerCallTokens;
use Intakt\Core\ReviewerForLoop\Infrastructure\LedgerMergeCycles;
use Intakt\Core\ReviewerForLoop\Infrastructure\LedgerMergedTasks;
use Intakt\Core\ReviewerForLoop\Infrastructure\OpenedPullRequest;
use Intakt\Core\ReviewerForLoop\Infrastructure\RecordedMoment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(LedgerMergedTasks::class)]
#[CoversClass(LedgerMergeCycles::class)]
#[CoversClass(LedgerBuildTokens::class)]
#[CoversClass(LedgerCallTokens::class)]
#[CoversClass(OpenedPullRequest::class)]
#[CoversClass(BuildJobTokens::class)]
#[UsesClass(BuildRows::class)]
#[UsesClass(MergedTasks::class)]
#[UsesClass(MergedTask::class)]
#[UsesClass(TaskTokens::class)]
#[UsesClass(Week::class)]
#[UsesClass(RecordedMoment::class)]
final class LedgerMergedTasksTest extends TestCase
{
    private const string CHANGE = 'https://github.com/acme/alpha/pull/7';
    private const string SECOND_CHANGE = 'https://github.com/acme/alpha/pull/8';
    private const string OPENED = '2026-12-10T10:00:00Z';
    private const string MERGED = '2026-12-16T10:00:00Z';
    private const array USAGE = ['reading' => 'read', 'input_tokens' => 10, 'output_tokens' => 20, 'cache_read_input_tokens' => 30, 'cache_creation_input_tokens' => 40];

    /** @var list<RecordedEvent> */
    private array $rows = [];

    #[TestWith(['2026-12-13T23:59:59Z', 0])]
    #[TestWith(['2026-12-14T00:00:00Z', 1])]
    #[TestWith(['2026-12-20T23:59:59Z', 1])]
    #[TestWith(['2026-12-21T00:00:00Z', 0])]
    #[TestWith([null, 0])]
    public function testATaskIsCountedInTheWeekItsPullRequestWasMergedIn(?string $mergedAt, int $tasks): void
    {
        $this->opened(self::CHANGE);

        self::assertSame($tasks, $this->merged([self::CHANGE => $mergedAt])->count());
    }

    public function testATaskWithASecondLaterMergeIsNotCountedAgain(): void
    {
        $this->opened(self::CHANGE);
        $this->opened(self::SECOND_CHANGE);

        self::assertSame(0, $this->merged([self::CHANGE => '2026-12-11T10:00:00Z', self::SECOND_CHANGE => self::MERGED])->count());
    }

    public function testReworksOfEarlierWeeksCountTowardTheCyclesAndAMergeOfMainDoesNot(): void
    {
        $this->opened(self::CHANGE);
        $this->row(LedgerEventKind::ReworkAccepted, ['change' => 'https://github.com/Acme/Alpha/pull/7/'], self::OPENED);
        $this->row(LedgerEventKind::ReworkAccepted, ['change' => self::CHANGE], self::MERGED);
        $this->row(LedgerEventKind::ReworkAccepted, ['change' => self::CHANGE, 'blocker_merge' => 'c3'], self::OPENED);
        $this->row(LedgerEventKind::ReworkAccepted, ['change' => self::CHANGE], '2026-12-17T10:00:00Z');
        $this->row(LedgerEventKind::ReworkAccepted, ['change' => self::CHANGE, 'project' => 'beta'], self::OPENED);

        self::assertSame(3, $this->merged()->of(42)?->cycles);
    }

    public function testAnEarlierPullRequestOfTheTaskCountsAsACycle(): void
    {
        $this->opened(self::SECOND_CHANGE);
        $this->opened(self::CHANGE);

        self::assertSame(2, $this->merged([self::CHANGE => self::MERGED, self::SECOND_CHANGE => null])->of(42)?->cycles);
    }

    public function testAMergeTheForgeDatesBeforeTheOpeningRowStillTookOneCycle(): void
    {
        $this->opened(self::CHANGE, '2026-12-16T10:00:01Z');

        self::assertSame(1, $this->merged()->of(42)?->cycles);
    }

    public function testAnOpeningRowAfterTheMergeStillCountsNextToAnEarlierPullRequest(): void
    {
        $this->opened(self::SECOND_CHANGE);
        $this->opened(self::CHANGE, '2026-12-16T10:00:01Z');

        self::assertSame(2, $this->merged([self::CHANGE => self::MERGED, self::SECOND_CHANGE => null])->of(42)?->cycles);
    }

    public function testAPullRequestOpenedAfterTheFirstMergeIsNoCycleOfIt(): void
    {
        $this->opened(self::CHANGE);
        $this->opened(self::SECOND_CHANGE, '2026-12-17T10:00:00Z');

        self::assertSame(1, $this->merged([self::CHANGE => self::MERGED, self::SECOND_CHANGE => '2026-12-18T10:00:00Z'])->of(42)?->cycles);
    }

    public function testAPullRequestTheRepositoryDoesNotHoldIsLeftOutOfEveryMeasureAndCounted(): void
    {
        $this->opened(self::CHANGE);
        $this->opened(self::SECOND_CHANGE);
        $this->row(LedgerEventKind::ReworkAccepted, ['change' => self::SECOND_CHANGE], self::OPENED);
        $this->row(LedgerEventKind::ReviewStarted, ['round' => 'round-1', 'change' => self::CHANGE]);
        $this->call('found', ['round' => 'round-1'], 200);
        $this->row(LedgerEventKind::ReviewStarted, ['round' => 'round-2', 'change' => self::SECOND_CHANGE]);
        $this->call('missing', ['round' => 'round-2'], 3000);

        self::assertEquals(new MergedTasks([new MergedTask(42, 1, TaskTokens::counted(200))], 1), $this->merged([self::CHANGE => self::MERGED]));
    }

    public function testOnlyAPassedPullRequestStepOfTheProjectOpensOne(): void
    {
        $this->step(['step' => 'pull_request', 'change' => self::CHANGE, 'outcome' => 'failed']);
        $this->step(['step' => 'pull_request', 'change' => self::CHANGE, 'project' => 'beta']);

        self::assertEquals(new MergedTasks([], 0), $this->merged());
    }

    public function testBuildSizingAndReviewTokensOfATaskAddUp(): void
    {
        $this->opened(self::CHANGE);
        $this->step(['step' => 'clone', 'run' => 'run-1']);
        $this->step(['step' => 'build_job', 'run' => 'run-1', 'usage' => self::USAGE]);
        $this->call('sizing', ['task' => '42'], 200);
        $this->row(LedgerEventKind::ReviewStarted, ['round' => 'round-1', 'change' => self::CHANGE]);
        $this->call('review', ['round' => 'round-1'], 3000);

        self::assertEquals(TaskTokens::counted(3300), $this->merged()->of(42)?->tokens);
    }

    public function testTokensOfOthersAndOfLaterWeeksAreLeftOut(): void
    {
        $this->opened(self::CHANGE);
        $this->step(['step' => 'build_job', 'project' => 'beta', 'usage' => self::USAGE]);
        $this->step(['step' => 'build_job', 'task' => '421', 'usage' => self::USAGE]);
        $this->step(['step' => 'build_job', 'usage' => self::USAGE], '2026-12-21T00:00:00Z');
        $this->call('beta', ['task' => '42', 'project' => 'beta'], 200);
        $this->call('other', ['task' => '421'], 200);

        self::assertEquals(TaskTokens::counted(0), $this->merged()->of(42)?->tokens);
    }

    public function testACallThatDidNotSettleCountsWhatWasReadAsAMinimum(): void
    {
        $this->opened(self::CHANGE);
        $this->row(LedgerEventKind::UsageRecorded, ['call' => 'sizing', 'phase' => 'started', 'task' => '42']);
        $this->row(LedgerEventKind::UsageRecorded, ['call' => 'sizing', 'phase' => 'unsettled', 'usages' => [['prompt' => 150, 'completion' => 50]]]);

        self::assertEquals(TaskTokens::atLeast(200), $this->merged()->of(42)?->tokens);
    }

    /**
     * @param array<string, ?int> $usage
     */
    #[TestWith([['prompt' => 150, 'completion' => null], 150])]
    #[TestWith([['prompt' => null, 'completion' => 50], 50])]
    #[TestWith([['prompt' => null, 'completion' => null], 0])]
    public function testASettledCallWhoseVendorLeftACountOutIsAMinimum(array $usage, int $atLeast): void
    {
        $this->opened(self::CHANGE);
        $this->row(LedgerEventKind::UsageRecorded, ['call' => 'sizing', 'phase' => 'started', 'task' => '42']);
        $this->row(LedgerEventKind::UsageRecorded, ['call' => 'sizing', 'phase' => 'settled', 'usages' => [$usage]]);

        self::assertEquals(TaskTokens::atLeast($atLeast), $this->merged()->of(42)?->tokens);
    }

    /**
     * @param array<string, int|string> $usage
     */
    #[TestWith([['prompt' => PHP_INT_MAX, 'completion' => 1]])]
    #[TestWith([['account' => 'anthropic.main', 'prompt' => PHP_INT_MAX, 'completion' => 0, 'cache_read' => 1]])]
    #[TestWith([['account' => 'anthropic.main', 'prompt' => PHP_INT_MAX - 1, 'completion' => 0, 'cache_read' => 2]])]
    #[TestWith([['account' => 'anthropic.main', 'prompt' => PHP_INT_MAX - 1, 'completion' => 0, 'cache_creation' => 2]])]
    #[TestWith([['account' => 'claude_code.main', 'prompt' => PHP_INT_MAX - 1, 'completion' => 0, 'cached' => 2]])]
    #[TestWith([['account' => 'anthropic.main', 'prompt' => 0, 'completion' => 0, 'cache_read' => PHP_INT_MAX, 'cache_creation' => PHP_INT_MAX]])]
    public function testCountsWhoseSumNoIntegerHoldsAreAMinimum(array $usage): void
    {
        $this->opened(self::CHANGE);
        $this->row(LedgerEventKind::UsageRecorded, ['call' => 'sizing', 'phase' => 'started', 'task' => '42']);
        $this->row(LedgerEventKind::UsageRecorded, ['call' => 'sizing', 'phase' => 'settled', 'usages' => [$usage]]);

        self::assertEquals(TaskTokens::atLeast(PHP_INT_MAX), $this->merged()->of(42)?->tokens);
    }

    /**
     * @param array<string, int|string> $usage
     */
    #[TestWith([['account' => 'anthropic.main', 'prompt' => 4, 'completion' => 700, 'cached' => 39500, 'cache_read' => 38000, 'cache_creation' => 1500], 40204])]
    #[TestWith([['account' => 'openai.main', 'prompt' => 40000, 'completion' => 700, 'cached' => 38000], 40700])]
    #[TestWith([['account' => 'anthropic.main', 'prompt' => PHP_INT_MAX - 2, 'completion' => 0, 'cache_read' => 2], PHP_INT_MAX])]
    #[TestWith([['account' => 'openai.main', 'prompt' => PHP_INT_MAX - 1, 'completion' => 0, 'cached' => 2], PHP_INT_MAX - 1])]
    public function testCachedTokensAreAddedOnlyWhereThePromptLeavesThemOut(array $usage, int $tokens): void
    {
        $this->opened(self::CHANGE);
        $this->row(LedgerEventKind::UsageRecorded, ['call' => 'sizing', 'phase' => 'started', 'task' => '42']);
        $this->row(LedgerEventKind::UsageRecorded, ['call' => 'sizing', 'phase' => 'settled', 'usages' => [$usage]]);

        self::assertEquals(TaskTokens::counted($tokens), $this->merged()->of(42)?->tokens);
    }

    public function testACallWithoutAnEndingRowMakesTheCountAMinimum(): void
    {
        $this->opened(self::CHANGE);
        $this->row(LedgerEventKind::UsageRecorded, ['call' => 'cut', 'phase' => 'started', 'task' => '42']);

        self::assertEquals(TaskTokens::atLeast(0), $this->merged()->of(42)?->tokens);
    }

    public function testASettledCallWithAnEmptyUsageListMakesTheCountAMinimum(): void
    {
        $this->opened(self::CHANGE);
        $this->row(LedgerEventKind::UsageRecorded, ['call' => 'sizing', 'phase' => 'started', 'task' => '42']);
        $this->row(LedgerEventKind::UsageRecorded, ['call' => 'sizing', 'phase' => 'settled', 'usages' => []]);

        self::assertEquals(TaskTokens::atLeast(0), $this->merged()->of(42)?->tokens);
    }

    public function testACallRecordedAfterTheEndOfTheWeekIsNotCounted(): void
    {
        $this->opened(self::CHANGE);
        $this->call('inside', ['task' => '42'], 200);
        $this->row(LedgerEventKind::UsageRecorded, ['call' => 'late', 'phase' => 'started', 'task' => '42'], '2026-12-21T00:00:00Z');
        $this->row(LedgerEventKind::UsageRecorded, ['call' => 'late', 'phase' => 'settled', 'usages' => [['prompt' => 150, 'completion' => 50]]], '2026-12-21T00:00:00Z');

        self::assertEquals(TaskTokens::counted(200), $this->merged()->of(42)?->tokens);
    }

    public function testAReviewRoundOfAnotherProjectIsNotCounted(): void
    {
        $this->opened(self::CHANGE);
        $this->row(LedgerEventKind::ReviewStarted, ['round' => 'round-1', 'change' => self::CHANGE, 'project' => 'beta']);
        $this->call('review', ['round' => 'round-1'], 3000);

        self::assertEquals(TaskTokens::counted(0), $this->merged()->of(42)?->tokens);
    }

    /**
     * @param array<string, mixed> $job
     */
    #[TestWith([['usage' => ['reading' => 'malformed']], false])]
    #[TestWith([['usage' => ['reading' => 'read', 'input_tokens' => -1]], false])]
    #[TestWith([['outcome' => 'failed', 'usage' => null], false])]
    #[TestWith([['outcome' => 'asked', 'usage' => null], true])]
    #[TestWith([['step' => 'push'], false])]
    public function testABuildWhoseUsageIsUnknownIsMarkedUnlessNoJobRan(array $job, bool $complete): void
    {
        $this->opened(self::CHANGE);
        $this->step(['step' => 'clone', 'run' => 'run-1']);
        $this->step(['step' => 'build_job', 'run' => 'run-1', ...$job]);

        self::assertSame($complete, $this->merged()->of(42)?->tokens->complete);
    }

    private function opened(string $change, string $at = self::OPENED): void
    {
        $this->step(['step' => 'pull_request', 'change' => $change], $at);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function step(array $fields, string $at = self::OPENED): void
    {
        $this->row(LedgerEventKind::BuildStepEnded, ['task' => '42', 'outcome' => 'passed', ...$fields], $at);
    }

    /**
     * @param array<string, mixed> $about
     */
    private function call(string $call, array $about, int $tokens): void
    {
        $this->row(LedgerEventKind::UsageRecorded, ['call' => $call, 'phase' => 'started', ...$about]);
        $this->row(LedgerEventKind::UsageRecorded, ['call' => $call, 'phase' => 'settled', 'usages' => [['prompt' => $tokens - 1, 'completion' => 1]]]);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function row(LedgerEventKind $kind, array $fields, string $at = self::OPENED): void
    {
        $recordedAt = RecordedMoment::parse($at);
        self::assertNotNull($recordedAt);
        $this->rows[] = new RecordedEvent(Uuid::v4(), new LedgerEvent($kind, json_encode(['project' => 'alpha', ...$fields], JSON_THROW_ON_ERROR)), $recordedAt);
    }

    /**
     * @param array<string, ?string> $merges
     */
    private function merged(array $merges = [self::CHANGE => self::MERGED]): MergedTasks
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKind')->willReturnCallback(fn (LedgerEventKind $kind): RecordedEvents => $this->rowsWhere(static fn (RecordedEvent $row): bool => $kind === $row->event->kind));
        $ledger->method('readOfKindsMentioning')->willReturnCallback(fn (Mentions $texts, LedgerEventKind $kind): RecordedEvents => $this->rowsWhere(static fn (RecordedEvent $row): bool => $kind === $row->event->kind && array_any([...$texts], static fn (string $text): bool => str_contains($row->event->payload, $text))));

        return new RecordedMerges($merges)->over($ledger)->of('alpha', Week::endingAt(new DateTimeImmutable('2026-12-21T00:00:00Z')));
    }

    /**
     * @param callable(RecordedEvent): bool $matches
     */
    private function rowsWhere(callable $matches): RecordedEvents
    {
        return new RecordedEvents(array_values(array_filter($this->rows, $matches)));
    }
}
