<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Infrastructure\LedgerPullRequestChecks;
use Intakt\Core\Dashboard\Infrastructure\MeasuredCheckFields;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LedgerPullRequestChecks::class)]
#[CoversClass(MeasuredCheckFields::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(ChangeAddress::class)]
final class LedgerPullRequestChecksTest extends TestCase
{
    private const string SEVEN = 'https://github.com/acme/widget/pull/7';
    private const string EIGHT = 'https://github.com/acme/widget/pull/8';

    private DashboardLedger $ledger;

    public function testEachPullRequestsChecksAreOrderedByTheirEndNotByTheOrderTheyWereRecorded(): void
    {
        $this->measured(self::SEVEN, 1, '2026-10-28T09:00:00+00:00');
        $this->measured(self::SEVEN, 3, '2026-10-28T11:00:00+00:00');
        $this->measured(self::SEVEN, 2, '2026-10-28T12:00:00+02:00');

        self::assertSame([[self::SEVEN, [3, 2, 1]]], $this->runsOf('alpha'));
    }

    public function testThePullRequestWhoseCheckEndedLastComesFirst(): void
    {
        $this->measured(self::SEVEN, 1, '2026-10-28T09:00:00+00:00');
        $this->measured(self::EIGHT, 2, '2026-10-28T10:00:00+00:00');

        self::assertSame([[self::EIGHT, [2]], [self::SEVEN, [1]]], $this->runsOf('alpha'));
    }

    public function testOnlyTheFiveNewestChecksOfAPullRequestAreKept(): void
    {
        foreach (range(1, 7) as $run) {
            $this->measured(self::SEVEN, $run, sprintf('2026-10-28T%02d:00:00+00:00', $run));
        }

        self::assertSame([[self::SEVEN, range(7, 3)]], $this->runsOf('alpha'));
    }

    public function testAnAttemptRecordedTwiceIsListedOnce(): void
    {
        $this->measured(self::SEVEN, 5, '2026-10-28T09:00:00+00:00');
        $this->measured(self::SEVEN, 5, '2026-10-28T09:00:00+00:00');

        self::assertSame([[self::SEVEN, [5]]], $this->runsOf('alpha'));
    }

    public function testAClosedPullRequestIsLeftOutAndItsProjectWithIt(): void
    {
        $this->measured(self::SEVEN, 1, '2026-10-28T09:00:00+00:00');
        $this->line(LedgerEventKind::HeadForgotten, ['project' => 'alpha', 'change' => self::SEVEN, 'head' => str_repeat('a', 40)]);

        self::assertSame([], new LedgerPullRequestChecks()->in($this->ledger->readInOrder()));
    }

    public function testAPullRequestReopenedAfterItsCloseIsReportedAgain(): void
    {
        $this->measured(self::SEVEN, 1, '2026-10-28T09:00:00+00:00');
        $this->line(LedgerEventKind::HeadForgotten, ['project' => 'alpha', 'change' => self::SEVEN, 'head' => str_repeat('a', 40)]);
        $this->line(LedgerEventKind::HeadReopened, ['project' => 'alpha', 'change' => self::SEVEN, 'head' => str_repeat('a', 40), 'close' => 'x']);

        self::assertSame([[self::SEVEN, [1]]], $this->runsOf('alpha'));
    }

    public function testACloseNamesThePullRequestByItsCanonicalAddressAndInItsOwnProjectOnly(): void
    {
        $this->measured(self::SEVEN, 1, '2026-10-28T09:00:00+00:00');
        $this->append(['project' => 'beta', 'change' => self::SEVEN, 'run' => 2, 'attempt' => 1, 'completed_at' => '2026-10-28T09:00:00+00:00', 'seconds' => 600]);
        $this->line(LedgerEventKind::HeadForgotten, ['project' => 'alpha', 'change' => 'HTTPS://GitHub.com/acme/widget/pull/7/', 'head' => str_repeat('a', 40)]);

        self::assertSame([[], [[self::SEVEN, [2]]]], [$this->runsOf('alpha'), $this->runsOf('beta')]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function linesWithoutADuration(): iterable
    {
        yield 'an attempt that ran no check job' => [['project' => 'alpha', 'change' => self::SEVEN, 'run' => 1, 'attempt' => 1, 'completed_at' => null, 'seconds' => null]];
        yield 'a negative duration' => [['project' => 'alpha', 'change' => self::SEVEN, 'run' => 1, 'attempt' => 1, 'completed_at' => '2026-10-28T09:00:00+00:00', 'seconds' => -1]];
        yield 'run zero' => [['project' => 'alpha', 'change' => self::SEVEN, 'run' => 0, 'attempt' => 1, 'completed_at' => '2026-10-28T09:00:00+00:00', 'seconds' => 900]];
        yield 'attempt zero' => [['project' => 'alpha', 'change' => self::SEVEN, 'run' => 1, 'attempt' => 0, 'completed_at' => '2026-10-28T09:00:00+00:00', 'seconds' => 900]];
        yield 'an unreadable end' => [['project' => 'alpha', 'change' => self::SEVEN, 'run' => 1, 'attempt' => 1, 'completed_at' => 'yesterday', 'seconds' => 900]];
        yield 'no project' => [['change' => self::SEVEN, 'run' => 1, 'attempt' => 1, 'completed_at' => '2026-10-28T09:00:00+00:00', 'seconds' => 900]];
        yield 'no change' => [['project' => 'alpha', 'run' => 1, 'attempt' => 1, 'completed_at' => '2026-10-28T09:00:00+00:00', 'seconds' => 900]];
        yield 'a change written as a number' => [['project' => 'alpha', 'change' => 8, 'run' => 1, 'attempt' => 1, 'completed_at' => '2026-10-28T09:00:00+00:00', 'seconds' => 900]];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('linesWithoutADuration')]
    public function testALineWithoutAReadableDurationIsLeftOut(array $payload): void
    {
        $this->append($payload);
        $this->measured(self::SEVEN, 2, '2026-10-28T10:00:00+00:00');

        self::assertSame([[self::SEVEN, [2]]], $this->runsOf('alpha'));
    }

    public function testMainsLinesAreNotAPullRequestsChecks(): void
    {
        $this->line(LedgerEventKind::MainCheckMeasured, ['project' => 'alpha', 'change' => self::SEVEN, 'run' => 1, 'attempt' => 1, 'completed_at' => '2026-10-28T09:00:00+00:00', 'seconds' => 900]);

        self::assertSame([], new LedgerPullRequestChecks()->in($this->ledger->readInOrder()));
    }

    protected function setUp(): void
    {
        $this->ledger = new DashboardLedger();
    }

    private function measured(string $change, int $run, string $completedAt): void
    {
        $this->append(['project' => 'alpha', 'change' => $change, 'head' => str_repeat('a', 40), 'run' => $run, 'attempt' => 1, 'completed_at' => $completedAt, 'seconds' => 900 + $run]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function append(array $payload): void
    {
        $this->line(LedgerEventKind::PullRequestCheckMeasured, $payload);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function line(LedgerEventKind $kind, array $payload): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent($kind, (string) json_encode($payload)))->succeeded());
    }

    /**
     * @return list<array{string, list<int>}>
     */
    private function runsOf(string $project): array
    {
        return array_map(static fn (array $pull): array => [$pull['change'], array_column($pull['checks'], 'run')], new LedgerPullRequestChecks()->in($this->ledger->readInOrder())[$project] ?? []);
    }
}
