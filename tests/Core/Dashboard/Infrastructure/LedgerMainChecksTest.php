<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Infrastructure\LedgerMainChecks;
use Intakt\Core\Dashboard\Infrastructure\MeasuredCheckFields;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LedgerMainChecks::class)]
#[CoversClass(MeasuredCheckFields::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(RecordedEvent::class)]
final class LedgerMainChecksTest extends TestCase
{
    private DashboardLedger $ledger;

    public function testChecksAreOrderedByTheirEndNotByTheOrderTheyWereRecorded(): void
    {
        $this->measured(1, '2026-10-28T09:00:00+00:00', 900);
        $this->measured(3, '2026-10-28T11:00:00+00:00', 1100);
        $this->measured(2, '2026-10-28T12:00:00+02:00', 1000);

        self::assertSame([[3, '2026-10-28T11:00:00+00:00'], [2, '2026-10-28T10:00:00+00:00'], [1, '2026-10-28T09:00:00+00:00']], array_map(static fn (array $check): array => [$check['run'], $check['completed_at']], $this->checksOf('alpha')));
    }

    public function testOnlyTheTenNewestChecksOfAProjectAreKept(): void
    {
        foreach (range(1, 12) as $run) {
            $this->measured($run, sprintf('2026-10-28T%02d:00:00+00:00', $run), 600 + $run);
        }

        self::assertSame(range(12, 3), array_column($this->checksOf('alpha'), 'run'));
    }

    public function testAnAttemptRecordedTwiceIsListedOnce(): void
    {
        $this->measured(5, '2026-10-28T09:00:00+00:00', 900);
        $this->measured(5, '2026-10-28T09:00:00+00:00', 900);

        self::assertCount(1, $this->checksOf('alpha'));
    }

    public function testTwoAttemptsOfOneRunAreListedApartWithTheLaterAttemptFirstWhenTheyEndInTheSameSecond(): void
    {
        $this->measured(5, '2026-10-28T09:00:00+00:00', 900);
        $this->append(['project' => 'alpha', 'run' => 5, 'attempt' => 2, 'completed_at' => '2026-10-28T09:00:00+00:00', 'seconds' => 1300]);

        self::assertSame([[5, 2, 1300], [5, 1, 900]], array_map(static fn (array $check): array => [$check['run'], $check['attempt'], $check['seconds']], $this->checksOf('alpha')));
    }

    public function testEachProjectKeepsItsOwnChecksAndAProjectNamedByDigitsIsReported(): void
    {
        $this->measured(1, '2026-10-28T09:00:00+00:00', 900);
        $this->append(['project' => '42', 'run' => 1, 'attempt' => 1, 'completed_at' => '2026-10-28T10:00:00+00:00', 'seconds' => 1000]);

        self::assertSame([[900], [1000]], [array_column($this->checksOf('alpha'), 'seconds'), array_column($this->checksOf('42'), 'seconds')]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function linesWithoutADuration(): iterable
    {
        yield 'an attempt that ran no check job' => [['project' => 'alpha', 'run' => 1, 'attempt' => 1, 'completed_at' => null, 'seconds' => null]];
        yield 'a negative duration' => [['project' => 'alpha', 'run' => 1, 'attempt' => 1, 'completed_at' => '2026-10-28T09:00:00+00:00', 'seconds' => -1]];
        yield 'a duration written as text' => [['project' => 'alpha', 'run' => 1, 'attempt' => 1, 'completed_at' => '2026-10-28T09:00:00+00:00', 'seconds' => '900']];
        yield 'no run' => [['project' => 'alpha', 'attempt' => 1, 'completed_at' => '2026-10-28T09:00:00+00:00', 'seconds' => 900]];
        yield 'run zero' => [['project' => 'alpha', 'run' => 0, 'attempt' => 1, 'completed_at' => '2026-10-28T09:00:00+00:00', 'seconds' => 900]];
        yield 'attempt zero' => [['project' => 'alpha', 'run' => 1, 'attempt' => 0, 'completed_at' => '2026-10-28T09:00:00+00:00', 'seconds' => 900]];
        yield 'an unreadable end' => [['project' => 'alpha', 'run' => 1, 'attempt' => 1, 'completed_at' => 'yesterday', 'seconds' => 900]];
        yield 'an end on a day the calendar does not have' => [['project' => 'alpha', 'run' => 1, 'attempt' => 1, 'completed_at' => '2026-02-31T09:00:00+00:00', 'seconds' => 900]];
        yield 'an end with a null byte' => [['project' => 'alpha', 'run' => 1, 'attempt' => 1, 'completed_at' => "2026-10-28\0T09:00:00+00:00", 'seconds' => 900]];
        yield 'no project' => [['run' => 1, 'attempt' => 1, 'completed_at' => '2026-10-28T09:00:00+00:00', 'seconds' => 900]];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('linesWithoutADuration')]
    public function testALineWithoutAReadableDurationIsLeftOut(array $payload): void
    {
        $this->append($payload);
        $this->measured(2, '2026-10-28T10:00:00+00:00', 0);

        self::assertSame([[2, 0]], array_map(static fn (array $check): array => [$check['run'], $check['seconds']], $this->checksOf('alpha')));
    }

    public function testLinesOfOtherKindsAreIgnored(): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::HeadPending, (string) json_encode(['project' => 'alpha', 'run' => 1, 'attempt' => 1, 'completed_at' => '2026-10-28T09:00:00+00:00', 'seconds' => 900])))->succeeded());

        self::assertSame([], new LedgerMainChecks()->in($this->ledger->readInOrder()));
    }

    protected function setUp(): void
    {
        $this->ledger = new DashboardLedger();
    }

    private function measured(int $run, string $completedAt, int $seconds): void
    {
        $this->append(['project' => 'alpha', 'run' => $run, 'attempt' => 1, 'completed_at' => $completedAt, 'seconds' => $seconds]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function append(array $payload): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::MainCheckMeasured, (string) json_encode($payload)))->succeeded());
    }

    /**
     * @return list<array{run: int, attempt: int, completed_at: string, seconds: int}>
     */
    private function checksOf(string $project): array
    {
        return new LedgerMainChecks()->in($this->ledger->readInOrder())[$project] ?? [];
    }
}
