<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\UseCase\HandOverTask\HandedOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\HandOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\TaskNotHandedOver;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Tests\Core\Build\ReadBackLedger;
use Intakt\Tests\Core\Build\UseCase\SizeTask\KindRefusingLedger;
use Intakt\Tests\Core\Build\UseCase\SizeTask\PostedTaskComments;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(HandOverTask::class)]
#[CoversClass(HandedOverTask::class)]
#[CoversClass(TaskNotHandedOver::class)]
#[UsesClass(OutcomeCause::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(LedgerEventKind::class)]
#[UsesClass(AppendResult::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
#[UsesClass(KeyedComment::class)]
final class HandOverTaskTest extends TestCase
{
    private KindRefusingLedger $ledger;
    private PostedTaskLabels $labels;
    private PostedTaskComments $comments;
    private HandOverTask $handOver;

    protected function setUp(): void
    {
        $this->ledger = new KindRefusingLedger(new ReadBackLedger(new InMemoryLedger()));
        $this->labels = new PostedTaskLabels();
        $this->comments = new PostedTaskComments();
        $this->handOver = new HandOverTask($this->ledger, $this->labels, $this->comments);
    }

    public function testAHandOverLabelsTheIssueCommentsOnceAndAddsANeedsYouItem(): void
    {
        $this->handOver->handOver($this->task());

        self::assertSame([['alpha', 7, HandOverTask::LABEL]], $this->labels->added);
        self::assertCount(1, $this->comments->posted);
        self::assertSame([LedgerEventKind::TaskHandedOver, LedgerEventKind::HandOverCompleted], $this->kinds());
        self::assertStringContainsString('"cause":"review_cycles"', $this->payloadOf(LedgerEventKind::TaskHandedOver));
    }

    public function testAHandOverRepeatedForTheSameTaskPostsNoSecondCommentAndNoSecondItem(): void
    {
        $this->handOver->handOver($this->task());
        $this->handOver->handOver($this->task());

        self::assertCount(1, $this->comments->posted);
        self::assertCount(1, $this->labels->added);
        self::assertCount(1, [...$this->ledger->readOfKind(LedgerEventKind::TaskHandedOver)]);
    }

    public function testAFailedLabelWriteLeavesTheHandOverToFinishOnTheNextTry(): void
    {
        $this->labels->failing = true;

        try {
            $this->handOver->handOver($this->task());
            self::fail('The label write failed, so the hand-over must stop.');
        } catch (TaskNotHandedOver) {
            $this->labels->failing = false;
        }

        $this->handOver->handOver($this->task());

        self::assertSame([['alpha', 7, HandOverTask::LABEL]], $this->labels->added);
        self::assertCount(1, $this->comments->posted);
        self::assertSame([LedgerEventKind::TaskHandedOver, LedgerEventKind::HandOverCompleted], $this->kinds());
    }

    public function testACrashAfterTheItemOnlyCompletesTheHandOver(): void
    {
        $this->comments->failure = new ForgeWriteFailed('GitHub answered 502 to a write.');

        try {
            $this->handOver->handOver($this->task());
            self::fail('The comment failed, so the hand-over must stop.');
        } catch (TaskNotHandedOver) {
            $this->comments->failure = null;
        }

        self::assertSame([LedgerEventKind::TaskHandedOver], $this->kinds());

        $this->handOver->handOver($this->task());

        self::assertSame([LedgerEventKind::TaskHandedOver, LedgerEventKind::HandOverCompleted], $this->kinds());
        self::assertCount(1, $this->comments->posted);
    }

    public function testARefusedItemRecordStopsTheHandOverBeforeAnyForgeWrite(): void
    {
        $this->ledger->refused = LedgerEventKind::TaskHandedOver;

        $this->expectException(TaskNotHandedOver::class);

        try {
            $this->handOver->handOver($this->task());
        } finally {
            self::assertSame([], $this->labels->added);
            self::assertSame([], $this->comments->posted);
        }
    }

    public function testTwoTasksOfOneProjectKeepSeparateHandOvers(): void
    {
        $this->handOver->handOver($this->task());
        $this->handOver->handOver(new HandedOverTask('alpha', 8, OutcomeCause::Conflict));

        self::assertCount(2, $this->comments->posted);
        self::assertCount(2, [...$this->ledger->readOfKind(LedgerEventKind::TaskHandedOver)]);
    }

    private function task(): HandedOverTask
    {
        return new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles);
    }

    /**
     * @return list<LedgerEventKind>
     */
    private function kinds(): array
    {
        return array_map(static fn (RecordedEvent $recorded): LedgerEventKind => $recorded->event->kind, [...$this->ledger->readInOrder()]);
    }

    private function payloadOf(LedgerEventKind $kind): string
    {
        return array_first([...$this->ledger->readOfKind($kind)])?->event->payload ?? '';
    }
}
