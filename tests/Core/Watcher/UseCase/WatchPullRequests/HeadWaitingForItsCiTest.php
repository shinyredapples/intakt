<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Watcher\Contract\WatcherLineSubject;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(WatcherLedger::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(WatcherLineSubject::class)]
final class HeadWaitingForItsCiTest extends TestCase
{
    private MockClock $clock;
    private InMemoryLedger $lines;

    public function testAPendingHeadWaitsUntilItsReadAgainTimeAndIsDueExactlyAtIt(): void
    {
        $this->pendingLine('2026-11-02T10:01:00+00:00');

        $this->clock->modify('+59 seconds');
        self::assertFalse($this->waits($this->head('a')));

        $this->clock->modify('+1 second');
        self::assertTrue($this->waits($this->head('a')));
    }

    #[DataProvider('timesNobodyCanRead')]
    public function testAPendingLineWithoutAReadableTimeIsDueSoItIsNeverStuck(?string $readAgainAt): void
    {
        $this->pendingLine($readAgainAt);

        self::assertTrue($this->waits($this->head('a')));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function timesNobodyCanRead(): iterable
    {
        yield 'no time' => [null];
        yield 'not a time' => ['soon'];
    }

    public function testAPullRequestThatMovedToAnotherCommitIsNotHeldByThePendingLineOfItsOldHead(): void
    {
        $this->pendingLine('2026-11-02T10:01:00+00:00');
        $this->clock->modify('+61 seconds');

        self::assertFalse($this->waits($this->head('b')));
    }

    public function testAPullRequestWithoutAPendingLineDoesNotWaitForItsCi(): void
    {
        self::assertFalse($this->waits($this->head('a')));
    }

    #[DataProvider('settlingLines')]
    public function testALaterStateLineSettlesTheWait(LedgerEventKind $settling): void
    {
        $this->pendingLine('2026-11-02T10:01:00+00:00');
        $this->clock->modify('+61 seconds');
        $this->line($settling);

        self::assertFalse($this->waits($this->head('a')));
    }

    #[DataProvider('settlingLines')]
    public function testAStateLineRecordedAtTheSameMomentSettlesTheWait(LedgerEventKind $settling): void
    {
        $this->pendingLine('2026-11-02T10:01:00+00:00');
        $this->line($settling);
        $this->clock->modify('+61 seconds');

        self::assertFalse($this->waits($this->head('a')));
    }

    #[DataProvider('settlingLines')]
    public function testAnEarlierStateLineDoesNotSettleALaterWait(LedgerEventKind $earlier): void
    {
        $this->line($earlier);
        $this->clock->modify('+1 second');
        $this->pendingLine('2026-11-02T10:01:00+00:00');
        $this->clock->modify('+61 seconds');

        self::assertTrue($this->waits($this->head('a')));
    }

    /**
     * @return iterable<string, array{LedgerEventKind}>
     */
    public static function settlingLines(): iterable
    {
        yield 'red' => [LedgerEventKind::HeadRed];
        yield 'failed' => [LedgerEventKind::HeadFailed];
        yield 'handed over' => [LedgerEventKind::HeadHandedOver];
        yield 'round queued' => [LedgerEventKind::RoundQueued];
        yield 'forgotten' => [LedgerEventKind::HeadForgotten];
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-02T10:00:00+00:00');
        $this->lines = new InMemoryLedger(clock: $this->clock);
    }

    private function pendingLine(?string $readAgainAt): void
    {
        $this->line(LedgerEventKind::HeadPending, ['read_again_at' => $readAgainAt]);
    }

    /**
     * @param array<string, string|null> $fields
     */
    private function line(LedgerEventKind $kind, array $fields = []): void
    {
        $head = $this->head('a');
        $payload = ['project' => 'alpha', 'change' => $head->id->value, 'head' => $head->head->hash] + $fields;
        $this->lines->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR), WatcherLineSubject::of('alpha', $head->id->value)));
    }

    private function waits(OpenChange $head): bool
    {
        return new WatcherLedger($this->lines)->waitsForItsCi('alpha', $head, $this->clock->now());
    }

    private function head(string $commit): OpenChange
    {
        return RecordedForge::change('1', $commit, '2026-11-02T09:00:00Z');
    }
}
