<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\QueuePushedHead;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Lanes\Contract\MergeBaseAt;
use Intakt\Core\Lanes\Contract\PushedHeadScreening;
use Intakt\Core\Lanes\Contract\WholeChange;
use Intakt\Core\Lanes\Contract\WholeChangeAt;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\QueuePushedHead\SizePushedHead;
use Intakt\Core\Lanes\UseCase\QueuePushedHead\SplitRequestNotRecorded;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Platform\Contract\QueryMessage;
use Intakt\Core\Review\Contract\ProjectSizeLimit;
use Intakt\Core\Review\Contract\PublishSizeHandOver;
use Intakt\Core\Review\Contract\ReviewSizeLimit;
use Intakt\Core\Review\Contract\ReviewSizeLimits;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishSizeHandOverHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\RecoverSizeHandOver;
use Intakt\Core\Review\UseCase\PublishVerdict\SizeHandOverAnswer;
use Intakt\Core\Review\UseCase\PublishVerdict\SizeHandOvers;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Plugin\Forge\Contract\Change;
use Intakt\Plugin\Forge\Contract\ChangedFiles;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\Diff;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Review\UseCase\PublishVerdict\SizeHandOverDelivery;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

#[Group('persistence')]
#[CoversClass(SizePushedHead::class)]
#[UsesClass(PublishSizeHandOverHandler::class)]
#[UsesClass(RecoverSizeHandOver::class)]
#[UsesClass(SizeHandOvers::class)]
#[UsesClass(SizeHandOverAnswer::class)]
final class SizePushedHeadTest extends KernelTestCase
{
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string NEXT = '2222222222222222222222222222222222222222';
    private const string BASE = '3333333333333333333333333333333333333333';
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const int LIMIT = 10;
    private const string LOCK_NOT_AVAILABLE = '55P03';

    private MockClock $clock;
    private ?Connection $second = null;
    private ?Ledger $ledger = null;
    private ?IssueOfChange $issues = null;
    private ?MessageBusInterface $commands = null;
    private QueuedSizeHandOvers $handOvers;

    public function testAHeadExactlyAtTheLimitProceedsAndStaysInTheLane(): void
    {
        $this->queue(self::HEAD);

        $screening = $this->sizing($this->answering(self::HEAD, str_repeat('a', self::LIMIT)))->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertSame([PushedHeadScreening::Within, false, [], [[self::LIMIT, self::LIMIT]]], [$screening, $this->isHandedOver(self::HEAD), $this->recorded(LedgerEventKind::HeadSplitRequested), $this->recorded(LedgerEventKind::HeadSized)]);
        self::assertSame([], $this->handOvers->queued);
    }

    public function testAHeadOneCharacterPastTheLimitIsHandedOverWithItsMeasuredSizeAndTheLimit(): void
    {
        $this->queue(self::HEAD);

        $screening = $this->sizing($this->answering(self::HEAD, str_repeat('a', self::LIMIT + 1)))->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertSame([PushedHeadScreening::PastSplitTier, true, [[self::LIMIT + 1, self::LIMIT]]], [$screening, $this->isHandedOver(self::HEAD), $this->recorded(LedgerEventKind::HeadSplitRequested)]);
    }

    public function testAScreenedHeadPastTheLimitIsHandedOverAndGetsExactlyOneErrorStatusAndOneCommentNamingItsSize(): void
    {
        $pushed = new PushedHead('alpha', new ChangeId(self::PULL), new CommitId(self::HEAD));
        $this->heads()->queue($pushed, $this->clock->now());
        $github = new ScriptedGitHub();
        $github->pullHead = self::HEAD;

        $screening = $this->sizing($this->answering(self::HEAD, str_repeat('a', 216370)), 200000)->screen('alpha', $pushed->change, $pushed->head);
        $this->deliverTo($github);

        $line = 'Change over the review size limit (216370 of 200000 characters); handed over to the Maintainer';
        self::assertSame([PushedHeadScreening::PastSplitTier, true], [$screening, $this->heads()->isHandedOver($pushed)]);
        self::assertSame(['POST https://api.github.com/repos/acme/widgets/issues/7/comments', 'POST https://api.github.com/repos/acme/widgets/statuses/'.self::HEAD], $github->stored);
        self::assertSame(['state' => 'error', 'context' => 'intakt/review', 'description' => $line], $github->writes[1][1]);
        self::assertStringStartsWith('**Review by Intakt** (head 111111111111) '.$line."\n\n<!-- ", is_string($github->writes[0][1]['body'] ?? null) ? $github->writes[0][1]['body'] : '');
    }

    // The queued publication is dropped, because an upgrade finds only the row and the hand-over of such a head in the install's database.
    public function testAHandedOverHeadWhosePublicationNeverRanIsCaughtUpOnceByThePassOverTheOpenChanges(): void
    {
        $pushed = new PushedHead('alpha', new ChangeId(self::PULL), new CommitId(self::HEAD));
        $this->heads()->queue($pushed, $this->clock->now());
        $this->sizing($this->answering(self::HEAD, str_repeat('a', 216370)), 200000)->screen('alpha', $pushed->change, $pushed->head);
        $this->handOvers = new QueuedSizeHandOvers();
        $github = new ScriptedGitHub();
        $github->pullHead = self::HEAD;
        $recovery = new RecoverSizeHandOver(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']), new SizeHandOvers(self::getContainer()->get(Ledger::class), self::getContainer()->get(ReviewRounds::class), new NullLogger()), new SizeHandOverAnswer(), $github->publishedAnswers(), $this->handOvers);
        $open = new OpenChange($pushed->change, $pushed->head, $this->clock->now());

        $recovery->recoverFor('alpha', $open);
        $this->deliverTo($github);
        $recovery->recoverFor('alpha', $open);

        self::assertCount(1, $this->handOvers->queued);
        self::assertSame(['POST https://api.github.com/repos/acme/widgets/issues/7/comments', 'POST https://api.github.com/repos/acme/widgets/statuses/'.self::HEAD], $github->stored);
        self::assertSame(['state' => 'error', 'context' => 'intakt/review', 'description' => 'Change over the review size limit (216370 of 200000 characters); handed over to the Maintainer'], $github->writes[1][1]);
    }

    public function testTheInstallsCommandBusQueuesThePublicationForAWorker(): void
    {
        $this->queue(self::HEAD);
        $commands = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $commands);
        $this->commands = $commands;

        $this->screened($this->answering(self::HEAD, str_repeat('a', self::LIMIT + 1)));

        $queue = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $queue);
        self::assertEquals([new PublishSizeHandOver('alpha', '7', self::HEAD)], array_map(static fn (Envelope $sent): object => $sent->getMessage(), $queue->getSent()));
    }

    public function testAPublicationTheQueueRefusesLeavesTheHeadInTheLaneWithoutASplitRequest(): void
    {
        $this->queue(self::HEAD);
        $refusing = self::createStub(MessageBusInterface::class);
        $refusing->method('dispatch')->willThrowException(new TransportException('the queue is down'));
        $this->commands = $refusing;

        try {
            $this->screened($this->answering(self::HEAD, str_repeat('a', self::LIMIT + 1)));
            self::fail('A hand-over nobody will hear of was answered.');
        } catch (TransportException) {
        }

        self::assertSame([false, []], [$this->isHandedOver(self::HEAD), $this->recorded(LedgerEventKind::HeadSplitRequested)]);
    }

    public function testAPushDuringTheDiffReadLeavesTheReadHeadUnreadAndTheNewHeadUntouched(): void
    {
        $this->queue(self::HEAD);
        $bus = $this->answeringAfter(function (): WholeChange {
            $this->queue(self::NEXT);

            return $this->changeAt(self::HEAD, str_repeat('a', self::LIMIT + 1));
        });

        $screening = $this->sizing($bus)->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertSame([PushedHeadScreening::Unread, false, []], [$screening, $this->isHandedOver(self::NEXT), $this->recorded(LedgerEventKind::HeadSplitRequested)]);
        self::assertSame([], $this->handOvers->queued);
    }

    public function testAPushDuringAReadWithinTheLimitLeavesTheReplacedHeadUnreadAndUnrecorded(): void
    {
        $this->queue(self::HEAD);
        $bus = $this->answeringAfter(function (): WholeChange {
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

        self::assertSame([PushedHeadScreening::PastSplitTier, true, 2], [$this->screened($this->answeringOnlyTheMergeBase()), $this->isHandedOver(self::HEAD), count($this->recorded(LedgerEventKind::HeadSplitRequested))]);
    }

    public function testAMeasuredHeadIsHandedOverOnceTheLimitDropsBelowItsSize(): void
    {
        $this->queue(self::HEAD);
        $first = $this->screened($this->answering(self::HEAD, str_repeat('a', self::LIMIT)));

        self::assertSame(
            [PushedHeadScreening::Within, PushedHeadScreening::PastSplitTier, true, [[self::LIMIT, self::LIMIT - 1]]],
            [$first, $this->screened($this->answeringOnlyTheMergeBase(), self::LIMIT - 1), $this->isHandedOver(self::HEAD), $this->recorded(LedgerEventKind::HeadSplitRequested)],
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
            [$waiting, $this->screened($this->answeringOnlyTheMergeBase(), self::LIMIT + 1), $this->isHandedOver(self::HEAD)],
        );
    }

    public function testTwoScreeningsOfOneOversizeHeadAtOnceRecordOneSplitRequest(): void
    {
        $this->queue(self::HEAD);
        $other = null;
        $bus = $this->answeringAfter(function () use (&$other): WholeChange {
            $other = $this->screened($this->answering(self::HEAD, str_repeat('a', self::LIMIT + 1)));

            return $this->changeAt(self::HEAD, str_repeat('a', self::LIMIT + 1));
        });

        $screening = $this->screened($bus);

        self::assertSame([PushedHeadScreening::PastSplitTier, PushedHeadScreening::PastSplitTier, [[self::LIMIT + 1, self::LIMIT]]], [$screening, $other, $this->recorded(LedgerEventKind::HeadSplitRequested)]);
        self::assertCount(1, $this->handOvers->queued);
    }

    public function testAMeasuredHeadIsMeasuredAgainOnceItsMergeBaseMovedAndItsChangeGrew(): void
    {
        $repository = new TemporaryRepository();
        $repository->commitFile('x.php', "a\n");
        $repository->checkoutNewBranch('feature');
        $between = $repository->commitFile('x.php', str_repeat('b', self::LIMIT + 1)."\n");
        $head = new CommitId($repository->commitFile('x.php', "c\n"));
        $change = new ChangeId('feature');
        $this->heads()->queue(new PushedHead('alpha', $change, $head), $this->clock->now());
        $bus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $sizing = $this->sizing($bus, watched: ['alpha' => ['repository' => $repository->path, 'base' => 'main', 'task' => 'Review it.']]);

        $first = $sizing->screen('alpha', $change, $head);
        $repository->checkout('main');
        $repository->resetTo($between);
        $second = $sizing->screen('alpha', $change, $head);

        self::assertSame([PushedHeadScreening::Within, PushedHeadScreening::PastSplitTier, [[2, self::LIMIT]], [[self::LIMIT + 2, self::LIMIT]]], [$first, $second, $this->recorded(LedgerEventKind::HeadSized), $this->recorded(LedgerEventKind::HeadSplitRequested)]);
    }

    public function testAMeasuredHeadWithTheSameMergeBaseProceedsWithoutAnotherDiffOrRecord(): void
    {
        $this->queue(self::HEAD);
        $this->screened($this->answering(self::HEAD, str_repeat('a', self::LIMIT)));

        self::assertSame([PushedHeadScreening::Within, [[self::LIMIT, self::LIMIT]]], [$this->screened($this->answeringOnlyTheMergeBase()), $this->recorded(LedgerEventKind::HeadSized)]);
    }

    public function testAHeadWhoseMergeBaseMovedAndStillFitsIsRecordedOnceForTheNewOne(): void
    {
        $this->queue(self::HEAD);
        $this->screened($this->answeringBoth(self::BASE, 4));
        $second = $this->screened($this->answeringBoth(self::NEXT, 5));

        self::assertSame(
            [PushedHeadScreening::Within, PushedHeadScreening::Within, [[4, self::LIMIT], [5, self::LIMIT]]],
            [$second, $this->screened($this->answeringOnlyTheMergeBase(self::NEXT)), $this->recorded(LedgerEventKind::HeadSized)],
        );
    }

    public function testAMeasuredHeadWhoseMergeBaseCannotBeReadFailsWithTheReadsOwnFailure(): void
    {
        $this->queue(self::HEAD);
        $this->screened($this->answering(self::HEAD, str_repeat('a', self::LIMIT)));

        $this->expectExceptionObject(new ForgeReadFailed('the base could not be fetched'));

        $this->screened($this->answeringAfter(static fn (): WholeChange => throw new ForgeReadFailed('the base could not be fetched')));
    }

    public function testAChangeTooLargeToReadIsHandedOverWhateverTheLimitIsAndAgainWhenItIsReturnedUnchanged(): void
    {
        $repository = new TemporaryRepository();
        $repository->commitFile('x.php', "a\n");
        $repository->checkoutNewBranch('7');
        $head = new CommitId($repository->commitFile('x.php', str_repeat("a longer change\n", 50)));
        $this->heads()->queue(new PushedHead('alpha', new ChangeId('7'), $head), $this->clock->now());
        $forge = new LocalGitForge(LocalRepository::existingAt($repository->path, 'main'), new NameStatusParser(), mostBytesRead: 100);
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (QueryMessage $query) use ($forge, $head): Envelope {
            try {
                return new Envelope($query, [new HandledStamp($query instanceof MergeBaseAt ? $forge->mergeBaseAt($query->change, $head) : $forge->changeWithWholeDocsAt(new ChangeId('7'), $head), 'handler')]);
            } catch (ForgeReadFailed $failed) {
                throw new HandlerFailedException(new Envelope($query), [$failed]);
            }
        });
        $sizing = $this->sizing($bus, PHP_INT_MAX);

        $first = $sizing->screen('alpha', new ChangeId('7'), $head);
        $requested = $this->recorded(LedgerEventKind::HeadSplitRequested);
        $waiting = $sizing->screen('alpha', new ChangeId('7'), $head);
        $this->putBack();
        $second = $sizing->screen('alpha', new ChangeId('7'), $head);

        self::assertSame([array_fill(0, 3, PushedHeadScreening::PastSplitTier), [[null, PHP_INT_MAX]]], [[$first, $waiting, $second], $requested]);
        self::assertSame([$head->hash, true, 2], [$this->heads()->queued('alpha', new ChangeId('7'))?->head, $this->heads()->isHandedOver(new PushedHead('alpha', new ChangeId('7'), $head)), count($this->recorded(LedgerEventKind::HeadSplitRequested))]);
    }

    public function testAReadThatFailsInsideTheBusLeavesWithoutTheBussWrapper(): void
    {
        $repository = new TemporaryRepository();
        $repository->commitFile('x.php', "a\n");
        $bus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $sizing = $this->sizing($bus, watched: ['alpha' => ['repository' => $repository->path, 'base' => 'main', 'task' => 'Review it.']]);

        $this->expectException(ForgeReadFailed::class);

        $sizing->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));
    }

    public function testASplitRequestTheLedgerRefusesFailsAndLeavesTheHeadInTheLane(): void
    {
        $this->queue(self::HEAD);
        $this->ledger = self::createStub(Ledger::class);
        $this->ledger->method('readOfKindsMentioning')->willReturn(self::getContainer()->get(Ledger::class)->readOfKindsMentioning(new Mentions('none'), LedgerEventKind::HeadSized));
        $this->ledger->method('append')->willReturn(AppendResult::failed('the disk is full'));

        try {
            $this->screened($this->answering(self::HEAD, str_repeat('a', self::LIMIT + 1)));
            self::fail('A head without its split request was answered.');
        } catch (SplitRequestNotRecorded $refused) {
            self::assertStringContainsString('the disk is full', $refused->getMessage());
        }

        self::assertSame([false, []], [$this->isHandedOver(self::HEAD), $this->handOvers->queued]);
    }

    #[TestWith([self::LIMIT])]
    #[TestWith([self::LIMIT + 1])]
    public function testAPushWhileTheRecordIsPutTogetherLeavesTheReplacedHeadUnreadAndUnrecorded(int $size): void
    {
        $this->queue(self::HEAD);
        $issues = self::createStub(IssueOfChange::class);
        $issues->method('issueOf')->willReturnCallback(function (): null {
            $this->queue(self::NEXT);

            return null;
        });
        $this->issues = $issues;

        $screening = $this->sizing($this->answering(self::HEAD, str_repeat('a', $size)))->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertSame(
            [PushedHeadScreening::Unread, self::NEXT, false, [], []],
            [$screening, $this->heads()->queued('alpha', new ChangeId('7'))?->head, $this->isHandedOver(self::NEXT), $this->recorded(LedgerEventKind::HeadSized), $this->recorded(LedgerEventKind::HeadSplitRequested)],
        );
    }

    // Two connections, because one connection never waits for its own lock; the second gives up at once instead of hanging the test.
    public function testAPushWaitsWhileAHeadWithinTheLimitIsCheckedAndRecorded(): void
    {
        $this->queue(self::HEAD);
        $waited = false;
        $this->ledger = $this->ledgerAppendingAfter(function () use (&$waited): void {
            $waited = $this->isRefusedTheLock(fn () => $this->queueOnTheSecondConnection(self::NEXT));
        });

        $screening = $this->sizing($this->answering(self::HEAD, str_repeat('a', self::LIMIT)))->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertSame([true, PushedHeadScreening::Within, self::HEAD], [$waited, $screening, $this->heads()->queued('alpha', new ChangeId('7'))?->head]);
    }

    // Without an entry there is no row to hold, so the entry a push adds meanwhile is seen only by the check after the record.
    public function testAPushThatAddsTheFirstEntryWhileTheSizeIsRecordedLeavesTheHeadUnread(): void
    {
        $this->ledger = $this->ledgerAppendingAfter(fn () => $this->queue(self::NEXT));

        $screening = $this->sizing($this->answering(self::HEAD, str_repeat('a', self::LIMIT)))->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertSame(PushedHeadScreening::Unread, $screening);
    }

    public function testAReadThatAnswersAnotherCommitLeavesTheHeadUnread(): void
    {
        $this->queue(self::HEAD);

        $screening = $this->sizing($this->answering(self::NEXT, str_repeat('a', self::LIMIT + 1)))->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertSame([PushedHeadScreening::Unread, false, [], []], [$screening, $this->isHandedOver(self::HEAD), $this->recorded(LedgerEventKind::HeadSplitRequested), $this->recorded(LedgerEventKind::HeadSized)]);
    }

    public function testAHeadWhoseReadFailedRecordsNothingAndTheNextScreeningReadsItAgain(): void
    {
        $this->queue(self::HEAD);
        $reads = 0;
        $sizing = $this->sizing($this->answeringAfter(function () use (&$reads): WholeChange {
            return 1 === ++$reads ? throw new ForgeReadFailed('the clone could not be read') : $this->changeAt(self::HEAD, str_repeat('a', self::LIMIT + 1));
        }));

        $failure = null;
        try {
            $sizing->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));
        } catch (ForgeReadFailed $unread) {
            $failure = $unread->getMessage();
        }

        $unstarted = [$this->isHandedOver(self::HEAD), $this->recorded(LedgerEventKind::HeadSplitRequested), $this->recorded(LedgerEventKind::HeadSized)];
        $second = $sizing->screen('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertSame(['the clone could not be read', [false, [], []], PushedHeadScreening::PastSplitTier, 2], [$failure, $unstarted, $second, $reads]);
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
        self::assertEquals([new PublishSizeHandOver('alpha', '7', self::HEAD)], $this->handOvers->queued);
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

    public function testAnEditOfMainCarriedByACommitAfterTheMergeIsCounted(): void
    {
        $repository = $this->movedTo('docs/new.md', 'Rule one.');
        $this->editedOnMain($repository, 'Rule one, as main edited it.');
        $repository->mergeChanging('main', 'docs/old.md', $this->pageWith(''));
        $head = $repository->commitFile('docs/new.md', "Rule one, as main edited it.\n");

        self::assertSame([PushedHeadScreening::PastSplitTier, 2 * strlen('Ruleone,asmaineditedit.')], $this->measuredIn($repository, $head));
    }

    public function testAnEditOfMainThatGitCarriesInsideTheMergeCommitIsCounted(): void
    {
        $repository = $this->repositoryWith('Rule one.');
        $repository->commitFile('docs/new.md', $this->pageWith('Rule one.'));
        $repository->removeFile('docs/old.md');
        $this->editedOnMain($repository, 'Rule one, as main edited it.');
        $head = $repository->merge('main');

        self::assertSame($this->pageWith('Rule one, as main edited it.'), file_get_contents($repository->path.'/docs/new.md'));
        self::assertSame([PushedHeadScreening::PastSplitTier, 2 * strlen('Ruleone,asmaineditedit.')], $this->measuredIn($repository, $head));
    }

    public function testAnEditCarriedByAnOlderMergeOfMainIsCountedAfterANewerMerge(): void
    {
        $repository = $this->movedTo('docs/new.md', 'Rule one.');
        $this->editedOnMain($repository, 'Rule one, as main edited it.');
        $repository->mergeChanging('main', 'docs/old.md', $this->pageWith(''));
        $repository->commitFile('docs/new.md', "Rule one, as main edited it.\n");
        $repository->checkout('main');
        $repository->commitFile('README.md', "Main goes on.\n");
        $repository->checkout('feature');
        $head = $repository->merge('main');

        self::assertSame([PushedHeadScreening::PastSplitTier, 2 * strlen('Ruleone,asmaineditedit.')], $this->measuredIn($repository, $head));
    }

    public function testAnEditCarriedByAMergeWithMainAsItsFirstParentIsCounted(): void
    {
        $repository = $this->movedTo('docs/new.md', 'Rule one.');
        $this->editedOnMain($repository, 'Rule one, as main edited it.');
        $repository->checkoutDetached('main');
        $repository->mergeChanging('feature', 'docs/old.md', $this->pageWith(''));
        $head = $repository->commitFile('docs/new.md', "Rule one, as main edited it.\n");

        self::assertSame([PushedHeadScreening::PastSplitTier, 2 * strlen('Ruleone,asmaineditedit.')], $this->measuredIn($repository, $head));
    }

    public function testACarriedLineWhoseLinkTargetTheMoveRewroteIsCounted(): void
    {
        $repository = $this->movedTo('docs/new/page.md', 'See [the guide](guide.md) first.');
        $this->editedOnMain($repository, 'See [the guide](guide.md) last.');
        $repository->mergeChanging('main', 'docs/old.md', $this->pageWith(''));
        $head = $repository->commitFile('docs/new/page.md', "See [the guide](../guide.md) last.\n");

        self::assertSame([PushedHeadScreening::PastSplitTier, strlen('See[theguide](guide.md)last.') + strlen('See[theguide](../guide.md)last.')], $this->measuredIn($repository, $head));
    }

    public function testAMoveWithoutAMergeOfMainMeasuresNothing(): void
    {
        $repository = $this->movedTo('docs/new.md', 'Rule one.');
        $head = $repository->objectAt('feature');
        $this->editedOnMain($repository, 'Rule one, as main edited it.');

        self::assertSame([PushedHeadScreening::Within, 0], $this->measuredIn($repository, $head));
    }

    public function testAMoveAfterAMergeOfMainThatTouchedNoneOfItsLinesMeasuresNothing(): void
    {
        $repository = $this->movedTo('docs/new.md', 'Rule one.');
        $repository->checkout('main');
        $repository->commitFile('docs/other.md', "Another page.\n");
        $repository->commitFile('docs/old.md', str_replace('Last line', 'Last line, edited', $this->pageWith('Rule one.')));
        $repository->checkout('feature');
        $head = $repository->merge('main');

        self::assertSame([PushedHeadScreening::Within, 0], $this->measuredIn($repository, $head));
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $this->clock = new MockClock('2026-12-21 10:00:00 UTC');
        $this->handOvers = new QueuedSizeHandOvers();
    }

    protected function tearDown(): void
    {
        $this->second?->close();

        parent::tearDown();
    }

    private function movedTo(string $page, string $line): TemporaryRepository
    {
        $repository = $this->repositoryWith($line);
        $repository->commitFile('docs/old.md', $this->pageWith(''));
        $repository->commitFile($page, $line."\n");

        return $repository;
    }

    private function repositoryWith(string $line): TemporaryRepository
    {
        $repository = new TemporaryRepository();
        $repository->commitFile('docs/old.md', $this->pageWith($line));
        $repository->checkoutNewBranch('feature');

        return $repository;
    }

    private function editedOnMain(TemporaryRepository $repository, string $line): void
    {
        $repository->checkout('main');
        $repository->commitFile('docs/old.md', $this->pageWith($line));
        $repository->checkout('feature');
    }

    // Without a heading, because one would enclose the moved line and count; with enough around it for git to follow a renamed page and to merge an edit of the last line cleanly.
    private function pageWith(string $line): string
    {
        return "First line of the page.\n\nSecond line of the page.\n\n".$line."\n\nThird line of the page.\n\nFourth line of the page.\n\nLast line of the page.\n";
    }

    /**
     * @return array{PushedHeadScreening, mixed}
     */
    private function measuredIn(TemporaryRepository $repository, string $head): array
    {
        $bus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $screening = $this->sizing($bus, watched: ['alpha' => ['repository' => $repository->path, 'base' => 'main', 'task' => 'Review it.']])->screen('alpha', new ChangeId('feature'), new CommitId($head));

        return [$screening, [...$this->recorded(LedgerEventKind::HeadSized), ...$this->recorded(LedgerEventKind::HeadSplitRequested)][0][0] ?? null];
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

    // Answers only the merge base, because the recorded size must spare the diff.
    private function answeringOnlyTheMergeBase(string $base = self::BASE): MessageBusInterface
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (QueryMessage $query): Envelope => $query instanceof MergeBaseAt ? new Envelope($query, [new HandledStamp(new CommitId($base), 'handler')]) : self::fail('The whole change was read again.'));

        return $bus;
    }

    private function answeringBoth(string $base, int $size): MessageBusInterface
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(fn (QueryMessage $query): Envelope => new Envelope($query, [new HandledStamp($query instanceof MergeBaseAt ? new CommitId($base) : $this->changeAt(self::HEAD, str_repeat('a', $size), $base), 'handler')]));

        return $bus;
    }

    private function queue(string $head): void
    {
        $this->heads()->queue(new PushedHead('alpha', new ChangeId('7'), new CommitId($head)), $this->clock->now());
    }

    private function answering(string $head, string $addedLine): MessageBusInterface
    {
        return $this->answeringAfter(fn (): WholeChange => $this->changeAt($head, $addedLine));
    }

    /**
     * @param array<string, array{repository: string, base: string, task: string}> $watched
     */
    private function sizing(MessageBusInterface $bus, int $limit = self::LIMIT, array $watched = ['alpha' => ['repository' => '/nonexistent/alpha', 'base' => 'main', 'task' => 'Review it.']]): SizePushedHead
    {
        $limits = new ReviewSizeLimits([new ProjectSizeLimit('alpha', new ReviewSizeLimit($limit))]);

        return new SizePushedHead($bus, $watched, $limits, $this->heads(), $this->ledger ?? self::getContainer()->get(Ledger::class), $this->issues ?? self::createStub(IssueOfChange::class), $this->commands ?? $this->handOvers, $this->clock, new NullLogger());
    }

    private function changeAt(string $head, string $addedLine, string $base = self::BASE): WholeChange
    {
        $patch = sprintf("diff --git a/src/Thing.php b/src/Thing.php\nindex 1111111..2222222 100644\n--- a/src/Thing.php\n+++ b/src/Thing.php\n@@ -0,0 +1,1 @@\n+%s\n", $addedLine);

        return new WholeChange(new Change(new ChangeId('7'), new CommitRange(new CommitId($base), new CommitId($head)), new Diff($patch, new ChangedFiles())), '');
    }

    /**
     * @param Closure(): WholeChange $read
     */
    private function answeringAfter(Closure $read): MessageBusInterface
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (QueryMessage $query): Envelope => new Envelope($query, [new HandledStamp($read(), 'handler')]));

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

    private function queueOnTheSecondConnection(string $head): void
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->second = DriverManager::getConnection($manager->getConnection()->getParams());
        $platform = $this->second->getDatabasePlatform();
        $this->second->executeStatement(match (true) {
            $platform instanceof SQLitePlatform => 'PRAGMA busy_timeout = 0',
            $platform instanceof PostgreSQLPlatform => "SET lock_timeout = '200ms'",
            default => 'SET SESSION innodb_lock_wait_timeout = 1',
        });
        new ReviewLaneHeads(new EntityManager($this->second, $manager->getConfiguration()))->queue(new PushedHead('alpha', new ChangeId('7'), new CommitId($head)), $this->clock->now());
    }

    // By its SQL state on PostgreSQL, because DBAL has no exception of its own for a lock_timeout there.
    /**
     * @param Closure(): void $push
     */
    private function isRefusedTheLock(Closure $push): bool
    {
        try {
            $push();
        } catch (LockWaitTimeoutException) {
            return true;
        } catch (DriverException $failure) {
            self::assertSame(self::LOCK_NOT_AVAILABLE, $failure->getSQLState(), $failure->getMessage());

            return true;
        }

        return false;
    }

    /**
     * @param Closure(): void $step
     */
    private function ledgerAppendingAfter(Closure $step): Ledger
    {
        $stored = self::getContainer()->get(Ledger::class);
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKindsMentioning')->willReturnCallback($stored->readOfKindsMentioning(...));
        $ledger->method('append')->willReturnCallback(static function (LedgerEvent $event) use ($step, $stored): AppendResult {
            $step();

            return $stored->append($event);
        });

        return $ledger;
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads(self::getContainer()->get(EntityManagerInterface::class));
    }

    // As a worker takes them from the queue, over the install's ledger and rounds, because the publication reads the recorded size there.
    private function deliverTo(ScriptedGitHub $github): void
    {
        $delivery = new SizeHandOverDelivery($github, self::getContainer()->get(Ledger::class), self::getContainer()->get(ReviewRounds::class));
        foreach ($this->handOvers->queued as $handOver) {
            $delivery->deliver($handOver);
        }
    }
}
