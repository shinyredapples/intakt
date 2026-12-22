<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Build\Contract\InterruptedMerges;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Build\UseCase\ReworkPullRequest\BlockerMergeRequests;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\Infrastructure\StartingEntry;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\MergeMainAfterBlocker;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Contract\TaskComments;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(MergeMainAfterBlocker::class)]
#[CoversClass(BlockerMergeRequests::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[UsesClass(StartingEntry::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(ReviewLaneHead::class)]
final class MergeMainAfterBlockerTest extends KernelTestCase
{
    private const string HEAD = '4872dddddddddddddddddddddddddddddddddddd';
    private const string PULL_4871 = 'https://github.com/acme/widget/pull/4871';
    private const string PULL_4872 = 'https://github.com/acme/widget/pull/4872';
    private const string MERGE_COMMIT = '4871999999999999999999999999999999999999';

    private InMemoryLedger $ledger;

    /** @var list<string> */
    private array $notices = [];

    private ?Closure $duringNotice = null;

    public function testAHeldHeadThisInstallPushedIsHandedToOneMergeOfMainAndStaysQueued(): void
    {
        $held = $this->held();

        self::assertTrue($this->afterMerge()($held, $this->lookAt($held)));

        self::assertNull($this->stored()->heldBy);
        self::assertTrue($this->merges()->isOutstanding('widget', $this->open()));
        self::assertSame([], $this->notices);
    }

    public function testALaterLookOfAHandedOnHeadKeepsItQueuedAndHandsNothingOnAgain(): void
    {
        $held = $this->held();
        $afterMerge = $this->afterMerge();
        self::assertTrue($afterMerge($held, $this->lookAt($held)));
        $count = $this->ledger->count();

        self::assertTrue($afterMerge->isHandedOn($this->stored()));
        self::assertSame($count, $this->ledger->count());
    }

    public function testAnOlderLookLosesTheClaimToANewerOneAndHandsNothingOn(): void
    {
        $held = $this->held();
        $older = $this->lookAt($held);
        $this->lookAt($held);

        self::assertTrue($this->afterMerge()($held, $older), 'The newer look decides the head.');
        self::assertSame(self::PULL_4871, $this->stored()->heldBy);
        self::assertFalse($this->merges()->isRecordedFor('widget', new ChangeId(self::PULL_4872), new CommitId(self::HEAD)));
    }

    public function testARecordThatFailsRollsTheClaimBackSoTheNextLookHandsTheHeadOn(): void
    {
        $held = $this->held();
        // Room for the opening and the push record only, so the hand-over's own record is refused.
        $this->ledger = new InMemoryLedger(2);
        $this->pushedHere();

        self::assertTrue($this->afterMerge()($held, $this->lookAt($held)));
        self::assertSame(self::PULL_4871, $this->stored()->heldBy, 'The claim rolled back with its record.');
    }

    public function testAHeadThatMovedOnTheForgeWaitsForItsReplacementAndIsNotHandedOn(): void
    {
        $held = $this->held();

        self::assertTrue($this->afterMerge(stillTheHead: false)($held, $this->lookAt($held)));
        self::assertSame(self::PULL_4871, $this->stored()->heldBy);
    }

    public function testABlockerClosedWithoutMergingReturnsTheHeadToItsOrdinaryPath(): void
    {
        $held = $this->held();

        self::assertFalse($this->afterMerge(mergeCommit: null)($held, $this->lookAt($held)));
    }

    public function testAHeadOfAPullRequestThisInstallOpenedButSomeoneElsePushedGetsOneNoticeAndNoMerge(): void
    {
        $held = $this->held();
        $this->ledger = new InMemoryLedger();
        $afterMerge = $this->afterMerge();

        self::assertTrue($afterMerge($held, $this->lookAt($held)));
        self::assertTrue($afterMerge->isHandedOn($this->stored()));

        self::assertSame(['4872 blocker-merged-'.self::HEAD], $this->notices);
        self::assertTrue($this->merges()->isRecordedFor('widget', new ChangeId(self::PULL_4872), new CommitId(self::HEAD)));
        self::assertFalse($this->merges()->isOutstanding('widget', $this->open()));
    }

    #[TestWith(['feat/9', 'created'], 'pushed only to another branch')]
    #[TestWith(['feat/4872', 'updated_own'], 'on a pull request the rework refuses, because only an update of it is recorded')]
    public function testAHeadThisInstallPushedButMayNotReworkGetsTheNoticeAndNoMerge(string $branch, string $opening): void
    {
        $held = $this->held();
        $this->ledger = new InMemoryLedger();
        $this->pushedHere($branch, $opening);

        self::assertTrue($this->afterMerge()($held, $this->lookAt($held)));

        self::assertCount(1, $this->notices);
        self::assertFalse($this->merges()->isOutstanding('widget', $this->open()));
    }

    // Forced order, because the newer look may have found another failure before the older one posts.
    public function testAnOlderLookPostsNoNoticeOnceANewerOneStarted(): void
    {
        $held = $this->held();
        $this->ledger = new InMemoryLedger();
        $older = $this->lookAt($held);
        $this->lookAt($held);

        self::assertTrue($this->afterMerge()($held, $older));
        self::assertSame([[], self::PULL_4871], [$this->notices, $this->stored()->heldBy]);
    }

    // Forced order, because both looks could find the comment absent before either one posts it.
    public function testALookThatStartsWhileAnotherPostsTheNoticePostsNoSecondOne(): void
    {
        $held = $this->held();
        $this->ledger = new InMemoryLedger();
        $afterMerge = $this->afterMerge();
        $this->duringNotice = function () use ($afterMerge, $held): void {
            $this->duringNotice = null;
            self::assertTrue($afterMerge($held, $this->lookAt($held)));
        };

        self::assertTrue($afterMerge($held, $this->lookAt($held)));
        self::assertTrue($afterMerge($held, $this->lookAt($held)), 'The next look records what the outrun one posted.');

        self::assertCount(1, $this->notices);
        self::assertTrue($afterMerge->isHandedOn($this->stored()));
    }

    public function testAHeadThatWasNeverHandedOnIsNotTakenForOne(): void
    {
        self::assertFalse($this->afterMerge()->isHandedOn($this->held()));
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->notices = [];
        $this->ledger = new InMemoryLedger();
        $this->pushedHere();
    }

    private function pushedHere(string $branch = 'feat/4872', string $opening = 'created'): void
    {
        $this->ledger->append(new LedgerEvent(LedgerEventKind::ChangeOpened, json_encode(['project' => 'widget', 'branch' => 'feat/4872', 'head' => self::HEAD, 'change' => self::PULL_4872, 'opening' => $opening], JSON_THROW_ON_ERROR)));
        $this->ledger->append(new LedgerEvent(LedgerEventKind::BranchPushed, json_encode(['project' => 'widget', 'branch' => $branch, 'head' => self::HEAD], JSON_THROW_ON_ERROR)));
    }

    // Queued, looked at once and held by the blocker #4871, as a look recorded it while the blocker was open, because only a held head is handed on.
    private function held(): ReviewLaneHead
    {
        $this->heads()->queue(new PushedHead('widget', new ChangeId(self::PULL_4872), new CommitId(self::HEAD)), new DateTimeImmutable('2026-12-11T09:10:00Z'));
        $look = $this->lookAt($this->stored());
        $this->heads()->recordHold($this->stored(), $look, new ChangeId(self::PULL_4871));

        return $this->stored();
    }

    private function afterMerge(?string $mergeCommit = self::MERGE_COMMIT, bool $stillTheHead = true): MergeMainAfterBlocker
    {
        $marks = self::createStub(BlockerMarks::class);
        $marks->method('mergeCommitOf')->willReturn(null === $mergeCommit ? null : new CommitId($mergeCommit));
        $changes = self::createStub(ChangeHeads::class);
        $changes->method('isHeadOf')->willReturn($stillTheHead);
        $issues = self::createStub(IssueOfChange::class);
        $issues->method('issueOf')->willReturn(4872);
        $comments = self::createStub(TaskComments::class);
        $comments->method('postOnce')->willReturnCallback(function (string $project, int $number, KeyedComment $comment): void {
            if (!in_array($number.' '.$comment->key, $this->notices, true)) {
                $this->duringNotice?->__invoke();
                $this->notices[] = $number.' '.$comment->key;
            }
        });

        return new MergeMainAfterBlocker($marks, $changes, $issues, $this->merges(), self::createStub(InterruptedMerges::class), $comments, $this->heads(), new NullLogger(), $this->ledger, new LockFactory(new InMemoryStore()));
    }

    private function lookAt(ReviewLaneHead $queued): int
    {
        return $this->heads()->startLook($queued) ?? throw new LogicException('The head was not queued.');
    }

    private function stored(): ReviewLaneHead
    {
        return $this->heads()->queued('widget', new ChangeId(self::PULL_4872)) ?? throw new LogicException('The head was not queued.');
    }

    private function merges(): BlockerMergeRequests
    {
        return new BlockerMergeRequests($this->ledger);
    }

    private function open(): OpenChange
    {
        return new OpenChange(new ChangeId(self::PULL_4872), new CommitId(self::HEAD), new DateTimeImmutable('2026-12-11T09:00:00Z'));
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads($this->manager());
    }

    private function manager(): EntityManagerInterface
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        return $manager;
    }
}
