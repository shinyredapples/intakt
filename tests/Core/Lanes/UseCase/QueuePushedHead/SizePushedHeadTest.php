<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\QueuePushedHead;

use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Lanes\Contract\PushedHeadScreening;
use Intakt\Core\Lanes\Contract\WholeChangeAt;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\QueuePushedHead\SizePushedHead;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ProjectSizeLimit;
use Intakt\Core\Review\Contract\ReviewSizeLimit;
use Intakt\Core\Review\Contract\ReviewSizeLimits;
use Intakt\Plugin\Forge\Contract\Change;
use Intakt\Plugin\Forge\Contract\ChangedFiles;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\Diff;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

#[Group('persistence')]
#[CoversClass(SizePushedHead::class)]
final class SizePushedHeadTest extends KernelTestCase
{
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string NEXT = '2222222222222222222222222222222222222222';
    private const string BASE = '3333333333333333333333333333333333333333';
    private const int LIMIT = 10;

    private MockClock $clock;

    public function testAHeadExactlyAtTheLimitProceedsAndStaysInTheLane(): void
    {
        $this->queue(self::HEAD);

        $screening = $this->sizing($this->answering(self::HEAD, str_repeat('a', self::LIMIT)))->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertSame([PushedHeadScreening::Within, false, [], [[self::LIMIT, self::LIMIT]]], [$screening, $this->isHandedOver(self::HEAD), $this->recorded(LedgerEventKind::HeadSplitRequested), $this->recorded(LedgerEventKind::HeadSized)]);
    }

    public function testAHeadOneCharacterPastTheLimitIsHandedOverWithItsMeasuredSizeAndTheLimit(): void
    {
        $this->queue(self::HEAD);

        $screening = $this->sizing($this->answering(self::HEAD, str_repeat('a', self::LIMIT + 1)))->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertSame([PushedHeadScreening::PastSplitTier, true, [[self::LIMIT + 1, self::LIMIT]]], [$screening, $this->isHandedOver(self::HEAD), $this->recorded(LedgerEventKind::HeadSplitRequested)]);
    }

    public function testAPushDuringTheDiffReadLeavesTheReadHeadUnreadAndTheNewHeadUntouched(): void
    {
        $this->queue(self::HEAD);
        $bus = $this->answeringAfter(function (): Change {
            $this->queue(self::NEXT);

            return $this->changeAt(self::HEAD, str_repeat('a', self::LIMIT + 1));
        });

        $screening = $this->sizing($bus)->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertSame([PushedHeadScreening::Unread, false, []], [$screening, $this->isHandedOver(self::NEXT), $this->recorded(LedgerEventKind::HeadSplitRequested)]);
    }

    public function testAPushDuringAReadWithinTheLimitLeavesTheReplacedHeadUnreadAndUnrecorded(): void
    {
        $this->queue(self::HEAD);
        $bus = $this->answeringAfter(function (): Change {
            $this->queue(self::NEXT);

            return $this->changeAt(self::HEAD, str_repeat('a', self::LIMIT));
        });

        $screening = $this->screened($bus);

        self::assertSame([PushedHeadScreening::Unread, false, []], [$screening, $this->isHandedOver(self::NEXT), $this->recorded(LedgerEventKind::HeadSized)]);
    }

    public function testAMeasuredHeadAPushReplacedSinceIsUnreadFromItsRecordedSizeToo(): void
    {
        $this->queue(self::HEAD);
        $first = $this->screened($this->answering(self::HEAD, str_repeat('a', self::LIMIT)));
        $this->queue(self::NEXT);

        self::assertSame([PushedHeadScreening::Within, PushedHeadScreening::Unread, false], [$first, $this->screened($this->unasked()), $this->isHandedOver(self::NEXT)]);
    }

    public function testAnOversizeHeadTheLaneHoldsNoEntryOfGetsOneThatIsHandedOver(): void
    {
        $first = $this->screened($this->answering(self::HEAD, str_repeat('a', self::LIMIT + 1)));
        $shown = $this->isHandedOver(self::HEAD);
        $this->queue(self::HEAD);

        self::assertSame(
            [PushedHeadScreening::PastSplitTier, true, PushedHeadScreening::PastSplitTier, true, [[self::LIMIT + 1, self::LIMIT]]],
            [$first, $shown, $this->screened($this->unasked()), $this->isHandedOver(self::HEAD), $this->recorded(LedgerEventKind::HeadSplitRequested)],
        );
    }

    public function testAnOversizeHeadPutBackUnchangedIsHandedOverAgainWithoutAnotherRead(): void
    {
        $this->queue(self::HEAD);
        $this->screened($this->answering(self::HEAD, str_repeat('a', self::LIMIT + 1)));
        $this->putBack();

        self::assertSame([PushedHeadScreening::PastSplitTier, true, 2], [$this->screened($this->unasked()), $this->isHandedOver(self::HEAD), count($this->recorded(LedgerEventKind::HeadSplitRequested))]);
    }

    public function testAMeasuredHeadIsHandedOverOnceTheLimitDropsBelowItsSize(): void
    {
        $this->queue(self::HEAD);
        $first = $this->screened($this->answering(self::HEAD, str_repeat('a', self::LIMIT)));

        self::assertSame(
            [PushedHeadScreening::Within, PushedHeadScreening::PastSplitTier, true, [[self::LIMIT, self::LIMIT - 1]]],
            [$first, $this->screened($this->unasked(), self::LIMIT - 1), $this->isHandedOver(self::HEAD), $this->recorded(LedgerEventKind::HeadSplitRequested)],
        );
    }

    public function testAHandedOverHeadWaitsForItsReturnBeforeARaisedLimitLetsItProceed(): void
    {
        $this->queue(self::HEAD);
        $this->screened($this->answering(self::HEAD, str_repeat('a', self::LIMIT + 1)));
        $waiting = $this->screened($this->unasked(), self::LIMIT + 1);
        $this->putBack();

        self::assertSame(
            [PushedHeadScreening::PastSplitTier, PushedHeadScreening::Within, false],
            [$waiting, $this->screened($this->unasked(), self::LIMIT + 1), $this->isHandedOver(self::HEAD)],
        );
    }

    public function testTwoScreeningsOfOneOversizeHeadAtOnceRecordOneSplitRequest(): void
    {
        $this->queue(self::HEAD);
        $other = null;
        $bus = $this->answeringAfter(function () use (&$other): Change {
            $other = $this->screened($this->answering(self::HEAD, str_repeat('a', self::LIMIT + 1)));

            return $this->changeAt(self::HEAD, str_repeat('a', self::LIMIT + 1));
        });

        $screening = $this->screened($bus);

        self::assertSame([PushedHeadScreening::PastSplitTier, PushedHeadScreening::PastSplitTier, [[self::LIMIT + 1, self::LIMIT]]], [$screening, $other, $this->recorded(LedgerEventKind::HeadSplitRequested)]);
    }

    public function testAReadThatAnswersAnotherCommitLeavesTheHeadUnread(): void
    {
        $this->queue(self::HEAD);

        $screening = $this->sizing($this->answering(self::NEXT, str_repeat('a', self::LIMIT + 1)))->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertSame([PushedHeadScreening::Unread, false, [], []], [$screening, $this->isHandedOver(self::HEAD), $this->recorded(LedgerEventKind::HeadSplitRequested), $this->recorded(LedgerEventKind::HeadSized)]);
    }

    public function testAnUnreadHeadStartsNothingAndTheNextScreeningReadsItAgain(): void
    {
        $this->queue(self::HEAD);
        $reads = 0;
        $sizing = $this->sizing($this->answeringAfter(function () use (&$reads): Change {
            return 1 === ++$reads ? throw new ForgeReadFailed('the clone could not be read') : $this->changeAt(self::HEAD, str_repeat('a', self::LIMIT + 1));
        }));

        $first = $sizing->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));
        $unstarted = [$this->isHandedOver(self::HEAD), $this->recorded(LedgerEventKind::HeadSplitRequested), $this->recorded(LedgerEventKind::HeadSized)];
        $second = $sizing->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertSame([PushedHeadScreening::Unread, [false, [], []], PushedHeadScreening::PastSplitTier, 2], [$first, $unstarted, $second, $reads]);
    }

    public function testTheSameOversizeHeadSeenAgainIsHandedOverExactlyOnceWithoutAnotherRead(): void
    {
        $this->queue(self::HEAD);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())->method('dispatch')->willReturnCallback(fn (WholeChangeAt $query): Envelope => new Envelope($query, [new HandledStamp($this->changeAt(self::HEAD, str_repeat('a', self::LIMIT + 1)), 'handler')]));
        $sizing = $this->sizing($bus);

        $first = $sizing->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));
        $second = $sizing->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertSame([PushedHeadScreening::PastSplitTier, PushedHeadScreening::PastSplitTier, [[self::LIMIT + 1, self::LIMIT]]], [$first, $second, $this->recorded(LedgerEventKind::HeadSplitRequested)]);
    }

    public function testAHeadOfAProjectThatIsNotWatchedIsUnreadWithoutARead(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');

        self::assertSame(PushedHeadScreening::Unread, $this->sizing($bus)->screen('beta', new ChangeId('7'), new CommitId(self::HEAD)));
    }

    #[TestWith([self::LIMIT])]
    #[TestWith([self::LIMIT - 1])]
    public function testAMeasuredHeadOfAProjectNoLongerWatchedIsUnreadAndNotHandedOver(int $limit): void
    {
        $this->queue(self::HEAD);
        $first = $this->screened($this->answering(self::HEAD, str_repeat('a', self::LIMIT)));

        $screening = $this->sizing($this->unasked(), $limit, [])->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertSame([PushedHeadScreening::Within, PushedHeadScreening::Unread, false, []], [$first, $screening, $this->isHandedOver(self::HEAD), $this->recorded(LedgerEventKind::HeadSplitRequested)]);
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $this->clock = new MockClock('2026-12-21 10:00:00 UTC');
    }

    private function screened(MessageBusInterface $bus, int $limit = self::LIMIT): PushedHeadScreening
    {
        return $this->sizing($bus, $limit)->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));
    }

    // Fails the test on any read, because the recorded size must answer.
    private function unasked(): MessageBusInterface
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');

        return $bus;
    }

    private function putBack(): void
    {
        self::assertTrue($this->heads()->returnHandedOver('alpha', new ChangeId('7'), $this->clock->now()));
    }

    private function queue(string $head): void
    {
        $this->heads()->queue(new PushedHead('alpha', new ChangeId('7'), new CommitId($head)), $this->clock->now());
    }

    private function answering(string $head, string $addedLine): MessageBusInterface
    {
        return $this->answeringAfter(fn (): Change => $this->changeAt($head, $addedLine));
    }

    /**
     * @param array<string, array{repository: string, base: string, task: string}> $watched
     */
    private function sizing(MessageBusInterface $bus, int $limit = self::LIMIT, array $watched = ['alpha' => ['repository' => '/nonexistent/alpha', 'base' => 'main', 'task' => 'Review it.']]): SizePushedHead
    {
        $limits = new ReviewSizeLimits([new ProjectSizeLimit('alpha', new ReviewSizeLimit($limit))]);

        return new SizePushedHead($bus, $watched, $limits, $this->heads(), self::getContainer()->get(Ledger::class), self::createStub(IssueOfChange::class), $this->clock, new NullLogger());
    }

    private function changeAt(string $head, string $addedLine): Change
    {
        $patch = sprintf("diff --git a/src/Thing.php b/src/Thing.php\nindex 1111111..2222222 100644\n--- a/src/Thing.php\n+++ b/src/Thing.php\n@@ -0,0 +1,1 @@\n+%s\n", $addedLine);

        return new Change(new ChangeId('7'), new CommitRange(new CommitId(self::BASE), new CommitId($head)), new Diff($patch, new ChangedFiles()));
    }

    /**
     * @param Closure(): Change $read
     */
    private function answeringAfter(Closure $read): MessageBusInterface
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (WholeChangeAt $query): Envelope => new Envelope($query, [new HandledStamp($read(), 'handler')]));

        return $bus;
    }

    private function isHandedOver(string $head): bool
    {
        return $this->heads()->isHandedOver(new PushedHead('alpha', new ChangeId('7'), new CommitId($head)));
    }

    /**
     * @return list<array{mixed, mixed}>
     */
    private function recorded(LedgerEventKind $kind): array
    {
        return array_map(static function (RecordedEvent $row): array {
            $payload = json_decode($row->event->payload, true, flags: JSON_THROW_ON_ERROR);

            return is_array($payload) ? [$payload['characters'] ?? null, $payload['limit'] ?? null] : [null, null];
        }, [...self::getContainer()->get(Ledger::class)->readOfKind($kind)]);
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads(self::getContainer()->get(EntityManagerInterface::class));
    }
}
