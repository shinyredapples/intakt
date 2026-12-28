<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Domain;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\BootOutcome;
use Intakt\Core\Watcher\Domain\BootKey;
use Intakt\Core\Watcher\Domain\BootRecord;
use Intakt\Core\Watcher\Domain\FailedBoot;
use Intakt\Plugin\Forge\Contract\CommitId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BootRecord::class)]
#[UsesClass(BootKey::class)]
#[UsesClass(BootOutcome::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(FailedBoot::class)]
final class BootRecordTest extends TestCase
{
    public function testACrashedRecordAnswersUntilItsBackOffEnds(): void
    {
        $record = $this->record(BootOutcome::crashed('composer could not run'));

        self::assertTrue($record->answersAt(new DateTimeImmutable('2026-11-13T10:04:59+00:00')));
        self::assertFalse($record->answersAt(new DateTimeImmutable('2026-11-13T10:05:00+00:00')));
    }

    public function testABootedRecordAnswersAtAnyLaterMoment(): void
    {
        self::assertTrue($this->record(BootOutcome::booted())->answersAt(new DateTimeImmutable('2027-11-13T10:00:00+00:00')));
    }

    public function testAFailedRecordAnswersAtAnyLaterMoment(): void
    {
        self::assertTrue($this->record(BootOutcome::failed('No status.'))->answersAt(new DateTimeImmutable('2027-11-13T10:00:00+00:00')));
    }

    public function testARefusedDownloadAnswersUntilItsBackOffEnds(): void
    {
        $record = $this->record(BootOutcome::failedDownload('HTTP/2 429'));

        self::assertTrue($record->answersAt(new DateTimeImmutable('2026-11-13T10:04:59+00:00')));
        self::assertFalse($record->answersAt(new DateTimeImmutable('2026-11-13T10:05:00+00:00')));
    }

    public function testARefusedDownloadIsStillKnownAsOneWhenItsRecordIsRead(): void
    {
        self::assertEquals(BootOutcome::failedDownload('HTTP/2 429'), $this->record(BootOutcome::failedDownload('HTTP/2 429'))->outcome());
    }

    // As failed, because a release before the mark reads the state and knows no other word for it.
    public function testARefusedDownloadIsStoredAsFailedWithItsMark(): void
    {
        $row = $this->record(BootOutcome::failedDownload('HTTP/2 429'))->row();

        self::assertSame(['failed', true], [$row['state'], $row['download_refused']]);
    }

    public function testOnlyADefiniteFailureOwesAnAlert(): void
    {
        self::assertTrue($this->record(BootOutcome::failed('No status.'))->alertPending());
        self::assertFalse($this->record(BootOutcome::failedDownload('HTTP/2 429'))->alertPending());
    }

    public function testAFirstEmptyLogTimeoutAnswersUntilItsBackOffEndsAndOwesNoAlert(): void
    {
        $first = $this->record($this->emptyLogTimeout());

        self::assertTrue($first->answersAt(new DateTimeImmutable('2026-11-13T10:04:59+00:00')));
        self::assertFalse($first->answersAt(new DateTimeImmutable('2026-11-13T10:05:00+00:00')));
        self::assertSame([true, false], [$first->isFirstTimeout(), $first->alertPending()]);
    }

    public function testASecondEmptyLogTimeoutAnswersAtAnyLaterMomentAndOwesItsAlert(): void
    {
        $second = $this->record($this->emptyLogTimeout(), $this->record($this->emptyLogTimeout()));

        self::assertTrue($second->answersAt(new DateTimeImmutable('2027-11-13T10:00:00+00:00')));
        self::assertSame([false, true], [$second->isFirstTimeout(), $second->alertPending()]);
    }

    public function testAnEmptyLogTimeoutAfterACrashThatReplacedTheFirstOneIsTheSecond(): void
    {
        $crash = $this->record(BootOutcome::crashed('composer could not run'), $this->record($this->emptyLogTimeout()));

        self::assertFalse($crash->isFirstTimeout());
        self::assertFalse($this->record($this->emptyLogTimeout(), $crash)->isFirstTimeout());
    }

    public function testAnEmptyLogTimeoutAfterACrashWithoutOneIsStillTheFirst(): void
    {
        self::assertTrue($this->record($this->emptyLogTimeout(), $this->record(BootOutcome::crashed('composer could not run')))->isFirstTimeout());
    }

    // As failed, because a release before the mark reads the state and knows no other word for it.
    public function testAFirstEmptyLogTimeoutIsStoredAsFailedWithItsMark(): void
    {
        $row = $this->record($this->emptyLogTimeout())->row();

        self::assertSame(['failed', true, false], [$row['state'], $row['first_timeout'], $row['alert_pending']]);
    }

    public function testALastingResultAfterAFirstTimeoutCarriesNoMark(): void
    {
        $first = $this->record($this->emptyLogTimeout());

        self::assertFalse($this->record(BootOutcome::booted(), $first)->row()['first_timeout']);
        self::assertFalse($this->record(BootOutcome::failed('No status.'), $first)->row()['first_timeout']);
        self::assertFalse($this->record($this->emptyLogTimeout(), $first)->row()['first_timeout']);
    }

    private function record(BootOutcome $outcome, ?BootRecord $replaced = null): BootRecord
    {
        return new BootRecord(new BootKey('alpha', new CommitId(str_repeat('a', 40)), 'tools-1'), $outcome, new DateTimeImmutable('2026-11-13T10:00:00+00:00'), $replaced);
    }

    private function emptyLogTimeout(): BootOutcome
    {
        return BootOutcome::failed('no answer within 30 seconds: the server log is empty');
    }
}
