<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Dashboard\Infrastructure\FinalBuildStep;
use Intakt\Core\Dashboard\Infrastructure\LatestBuildRun;
use Intakt\Core\Dashboard\Infrastructure\LedgerBuildSteps;
use Intakt\Core\Dashboard\Infrastructure\LedgerCurrentBuildStep;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(LedgerCurrentBuildStep::class)]
#[UsesClass(LedgerBuildSteps::class)]
#[UsesClass(LatestBuildRun::class)]
#[UsesClass(FinalBuildStep::class)]
#[UsesClass(PayloadFields::class)]
final class LedgerCurrentBuildStepTest extends TestCase
{
    private const string OLDER = 'f1d0e2c4-5b6a-4c8d-9e0f-000000000002';

    private const string NEWER = 'f1d0e2c4-5b6a-4c8d-9e0f-000000000001';

    // The row the ledger keeps for the board, so the board's one row per task tells what the whole run history would.
    public function testTheKeptRowIsTheLastStepOfTheLatestRunWhateverAnOlderRunWritesAfterwards(): void
    {
        $rows = array_map($this->row(...), [
            ['run' => self::OLDER, 'step' => 'task'],
            ['run' => self::NEWER, 'step' => 'task'],
            ['run' => self::NEWER, 'step' => 'mirror'],
            ['run' => self::OLDER, 'step' => 'mirror'],
        ]);

        $kept = new LedgerCurrentBuildStep()->currentOf(new RecordedEvents($rows), 'sample', '42');

        self::assertSame($rows[2], $kept);
    }

    public function testNoRowIsKeptForATaskWhoseRowsAreNoneTheBuildWrites(): void
    {
        $rows = array_map($this->row(...), [['run' => self::OLDER, 'step' => 'task', 'outcome' => 'malformed']]);

        self::assertNull(new LedgerCurrentBuildStep()->currentOf(new RecordedEvents($rows), 'sample', '42'));
    }

    /**
     * @param array<string, string> $data
     */
    private function row(array $data): RecordedEvent
    {
        $payload = json_encode($data + ['project' => 'sample', 'task' => '42', 'outcome' => 'passed'], JSON_THROW_ON_ERROR);

        return new RecordedEvent(Uuid::v7(), new LedgerEvent(LedgerEventKind::BuildStepEnded, $payload), new DateTimeImmutable('2026-11-22T00:00:00+00:00'));
    }
}
