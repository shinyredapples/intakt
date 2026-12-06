<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\UseCase\HandOverTask\HandedOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\HandOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\TaskNotHandedOver;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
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
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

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
    private const string PULL = 'https://github.com/acme/widgets/pull/9';

    private KindRefusingLedger $ledger;
    private PostedTaskLabels $labels;
    private PostedTaskComments $comments;
    private LockFactory $locks;
    private HandOverTask $handOver;

    public function testAHandOverLabelsTheIssueCommentsOnceAndAddsANeedsYouItem(): void
    {
        $this->handOver->handOver($this->task());

        self::assertSame([['alpha', 7, HandOverTask::LABEL]], $this->labels->added);
        self::assertCount(1, $this->comments->posted);
        self::assertSame([LedgerEventKind::TaskHandedOver, LedgerEventKind::HandOverCompleted], $this->kinds());
        self::assertStringContainsString('"cause":"review_cycles","change":"'.self::PULL.'","head":"a1"', $this->payloadOf(LedgerEventKind::TaskHandedOver));
    }

    public function testAHandOverRepeatedForTheSameTaskPostsNoSecondCommentAndNoSecondItem(): void
    {
        $this->handOver->handOver($this->task());
        $this->handOver->handOver($this->task());

        self::assertCount(1, $this->comments->posted);
        self::assertCount(1, $this->labels->added);
        self::assertCount(1, [...$this->ledger->readOfKind(LedgerEventKind::TaskHandedOver)]);
    }

    public function testATaskBuiltAgainAndHandedOverOnANewHeadGetsANewCommentAndItem(): void
    {
        $this->handOver->handOver($this->task());
        $this->handOver->handOver(new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, self::PULL, 'b2'));

        self::assertCount(2, $this->comments->posted);
        self::assertCount(2, [...$this->ledger->readOfKind(LedgerEventKind::TaskHandedOver)]);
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
        $this->handOver->handOver(new HandedOverTask('alpha', 8, OutcomeCause::Conflict, self::PULL, 'a1'));

        self::assertCount(2, $this->comments->posted);
        self::assertCount(2, [...$this->ledger->readOfKind(LedgerEventKind::TaskHandedOver)]);
    }

    public function testAnIssueNumberBelowOneLeavesNoNeedsYouItemAndNoForgeWrite(): void
    {
        $this->expectExceptionObject(TaskNotHandedOver::notAnIssue('alpha', 0));

        try {
            $this->handOver->handOver(new HandedOverTask('alpha', 0, OutcomeCause::ReviewCycles, self::PULL, 'a1'));
        } finally {
            self::assertSame([], $this->kinds());
            self::assertSame([], $this->labels->added);
        }
    }

    public function testIssueOneIsHandedOver(): void
    {
        $this->handOver->handOver(new HandedOverTask('alpha', 1, OutcomeCause::ReviewCycles, self::PULL, 'a1'));

        self::assertSame([['alpha', 1, HandOverTask::LABEL]], $this->labels->added);
    }

    // The second hand-over starts while the first has read that no item exists and has not appended it yet, the order that wrote two items before the lock.
    public function testAHandOverThatOverlapsARunningOneIsRefusedAsBusyAndLeavesOneItem(): void
    {
        $refusals = [];
        $second = new HandOverTask($this->ledger, $this->labels, $this->comments, $this->locks);
        $interleaving = self::createStub(Ledger::class);
        $interleaving->method('append')->willReturnCallback($this->ledger->append(...));
        $interleaving->method('newestOfKindAbout')->willReturnCallback(function (LedgerEventKind $kind, string $key) use ($second, &$refusals): ?RecordedEvent {
            $observed = $this->ledger->newestOfKindAbout($kind, $key);

            if (LedgerEventKind::TaskHandedOver === $kind) {
                try {
                    $second->handOver($this->task());
                } catch (TaskNotHandedOver $refused) {
                    $refusals[] = $refused->getMessage();
                }
            }

            return $observed;
        });

        new HandOverTask($interleaving, $this->labels, $this->comments, $this->locks)->handOver($this->task());

        self::assertSame([TaskNotHandedOver::busy('alpha', 7)->getMessage()], $refusals);
        self::assertCount(1, [...$this->ledger->readOfKind(LedgerEventKind::TaskHandedOver)]);
        self::assertCount(1, $this->comments->posted);
    }

    public function testTheKeyOfAHandOverDoesNotCollideWithAShiftedSplit(): void
    {
        self::assertNotSame(
            new HandedOverTask('alpha1', 7, OutcomeCause::ReviewCycles, self::PULL, 'a1')->key(),
            new HandedOverTask('alpha', 17, OutcomeCause::ReviewCycles, self::PULL, 'a1')->key(),
        );
    }

    protected function setUp(): void
    {
        $this->ledger = new KindRefusingLedger(new ReadBackLedger(new InMemoryLedger()));
        $this->labels = new PostedTaskLabels();
        $this->comments = new PostedTaskComments();
        $this->locks = new LockFactory(new InMemoryStore());
        $this->handOver = new HandOverTask($this->ledger, $this->labels, $this->comments, $this->locks);
    }

    private function task(): HandedOverTask
    {
        return new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, self::PULL, 'a1');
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
