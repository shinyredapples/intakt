<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\PublishSizeHandOver;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\LoopReviewComment;
use Intakt\Core\Review\UseCase\PublishVerdict\PublicationBusy;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishSizeHandOverHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\SizeHandOverAnswer;
use Intakt\Core\Review\UseCase\PublishVerdict\SizeHandOverClaim;
use Intakt\Core\Review\UseCase\PublishVerdict\SizeHandOvers;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForge;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(PublishSizeHandOverHandler::class)]
#[CoversClass(PublishSizeHandOver::class)]
#[CoversClass(SizeHandOvers::class)]
#[CoversClass(SizeHandOverAnswer::class)]
#[CoversClass(SizeHandOverClaim::class)]
#[UsesClass(LoopReviewComment::class)]
#[UsesClass(ChangePublications::class)]
#[UsesClass(PublicationBusy::class)]
#[UsesClass(PublishedReviews::class)]
#[UsesClass(HandedOverChanges::class)]
#[UsesClass(ConfiguredProjectModes::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(ChangeAddress::class)]
#[UsesClass(ReviewRounds::class)]
final class PublishSizeHandOverTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string API = 'https://api.github.com/repos/acme/widgets';
    private const string HEAD = 'abcdef0123456789abcdef0123456789abcdef01';
    private const string OTHER_HEAD = '0123456789abcdef0123456789abcdef01234567';
    private const string LINE = 'Change over the review size limit (216370 of 200000 characters); handed over to the Maintainer';
    private const string STATUS = 'POST '.self::API.'/statuses/'.self::HEAD;
    private const string COMMENT = 'POST '.self::API.'/issues/7/comments';

    private ScriptedGitHub $github;
    private LockFactory $locks;
    private InMemoryLedger $rows;
    private Ledger $ledger;
    private BufferingLogger $log;
    private RoundFixture $rounds;

    public function testTheCommentAndThenTheErrorStatusStateTheRecordedSizeAndLimit(): void
    {
        $this->splitRequested(216370, 200000);

        $this->deliver();

        self::assertSame([
            [self::COMMENT, ['body' => '**Review by Intakt** (head abcdef012345) '.self::LINE."\n\n".$this->marker()]],
            [self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => self::LINE]],
        ], $this->github->writes);
    }

    public function testAChangeTooLargeToReadSaysSoInPlaceOfTheNumbers(): void
    {
        $this->splitRequested(null, 200000);

        $this->deliver();

        $line = 'Change over the review size limit (too large to read); handed over to the Maintainer';
        self::assertSame([
            [self::COMMENT, ['body' => '**Review by Intakt** (head abcdef012345) '.$line."\n\n".$this->marker()]],
            [self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => $line]],
        ], $this->github->writes);
    }

    public function testARedeliveredSizeHandOverPostsNoSecondCommentAndNoSecondStatus(): void
    {
        $this->splitRequested(216370, 200000);

        $this->deliver();
        $this->deliver();

        self::assertSame([self::COMMENT, self::STATUS], array_column($this->github->writes, 0));
    }

    public function testARedeliveryAfterARefusedStatusPostsOnlyTheMissingStatus(): void
    {
        $this->splitRequested(216370, 200000);
        $this->github->refuseOnce('/statuses/'.self::HEAD, 502);
        try {
            $this->deliver();
            self::fail('A refused status must fail the publication for Messenger to retry.');
        } catch (ForgeWriteFailed) {
        }

        $this->deliver();

        self::assertSame([[self::COMMENT, self::STATUS, self::STATUS], [self::COMMENT, self::STATUS]], [array_column($this->github->writes, 0), $this->github->stored]);
    }

    public function testASecondHandOverUnderAnotherLimitIsPublishedWithItsOwnNumbers(): void
    {
        $this->splitRequested(216370, 200000);
        $this->deliver();
        $this->splitRequested(216370, 210000);

        $this->deliver();

        self::assertSame([[self::COMMENT, self::STATUS, self::COMMENT, self::STATUS], 'Change over the review size limit (216370 of 210000 characters); handed over to the Maintainer'], [$this->github->stored, $this->github->writes[3][1]['description'] ?? null]);
    }

    public function testAProjectOutsideReviewerForLoopModeGetsNoWrite(): void
    {
        $this->splitRequested(216370, 200000);

        $this->deliver(modes: []);

        self::assertSame([], $this->github->writes);
    }

    public function testAVerdictPublishedAfterTheSizeHandOverStopsItsPublication(): void
    {
        $this->splitRequested(216370, 200000);
        // Two months on, because the in-memory ledger dates every row 2026-11-28 and the fixture's clock starts a month before.
        $this->rounds->clock->modify('+60 days');
        $this->rounds->publishedAtHead(self::PULL, self::HEAD);

        $this->deliver();

        self::assertSame([[], ['info']], [$this->github->writes, $this->loggedLevels()]);
    }

    public function testAVerdictPublishedBeforeTheSizeHandOverLeavesItsPublication(): void
    {
        $this->rounds->publishedAtHead(self::PULL, self::HEAD);
        $this->splitRequested(216370, 200000);

        $this->deliver();

        self::assertSame([self::COMMENT, self::STATUS], $this->github->stored);
    }

    // A head measured within the limit since is back in the lane, and each other hand-over is the later answer.
    #[TestWith([LedgerEventKind::ReviewCyclesHandedOver])]
    #[TestWith([LedgerEventKind::CiStartHandedOver])]
    #[TestWith([LedgerEventKind::HeadSized])]
    public function testANewerDecisionOnTheHeadSuppressesTheQueuedSizeAnswer(LedgerEventKind $newer): void
    {
        $this->splitRequested(216370, 200000);
        $this->record($newer, ['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD]);

        $this->deliver();

        self::assertSame([[], ['info']], [$this->github->writes, $this->loggedLevels()]);
    }

    public function testADecisionOnAnotherHeadProjectOrChangeLeavesTheSizeAnswer(): void
    {
        $this->splitRequested(216370, 200000);
        $this->record(LedgerEventKind::ReviewCyclesHandedOver, ['project' => 'alpha', 'change' => self::PULL, 'head' => self::OTHER_HEAD, 'was' => self::HEAD]);
        $this->record(LedgerEventKind::ReviewCyclesHandedOver, ['project' => 'beta', 'change' => self::PULL, 'head' => self::HEAD]);
        $this->record(LedgerEventKind::ReviewCyclesHandedOver, ['project' => 'alpha', 'change' => 'https://github.com/acme/widgets/pull/8', 'head' => self::HEAD]);

        $this->deliver();

        self::assertSame([self::COMMENT, self::STATUS], $this->github->stored);
    }

    public function testASizeHandOverRecordedAfterACycleOneIsPublished(): void
    {
        $this->record(LedgerEventKind::ReviewCyclesHandedOver, ['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD, 'limit' => 4]);
        $this->splitRequested(216370, 200000);

        $this->deliver();

        self::assertSame(self::LINE, $this->github->writes[1][1]['description'] ?? null);
    }

    public function testAHeadWithNoRecordedSizeHandOverGetsNoWrite(): void
    {
        $this->deliver();

        self::assertSame([[], ['info']], [$this->github->writes, $this->loggedLevels()]);
    }

    /**
     * @param array<string, int|string> $numbers
     */
    #[TestWith([['limit' => 200000]])]
    #[TestWith([['characters' => 'many', 'limit' => 200000]])]
    #[TestWith([['characters' => 216370]])]
    #[TestWith([['characters' => 216370, 'limit' => 0]])]
    #[TestWith([['characters' => 100, 'limit' => 200000]])]
    #[TestWith([['characters' => 200000, 'limit' => 200000]])]
    public function testARowWithoutAReadableSizePastItsLimitWritesNothingAndIsLogged(array $numbers): void
    {
        $this->record(LedgerEventKind::HeadSplitRequested, ['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD, ...$numbers]);

        $this->deliver();

        self::assertSame([[], ['warning']], [$this->github->writes, $this->loggedLevels()]);
    }

    public function testASizeOneCharacterPastItsLimitIsPublished(): void
    {
        $this->splitRequested(200001, 200000);

        $this->deliver();

        self::assertSame('Change over the review size limit (200001 of 200000 characters); handed over to the Maintainer', $this->github->writes[1][1]['description'] ?? null);
    }

    public function testAHeadThePullRequestMovedFromGetsNeitherCommentNorStatus(): void
    {
        $this->splitRequested(216370, 200000);
        $this->github->pullHead = self::OTHER_HEAD;

        $this->deliver();

        self::assertSame([], $this->github->writes);
    }

    public function testAHeadOfALocalBranchIsLoggedAndPublishesNothing(): void
    {
        $this->record(LedgerEventKind::HeadSplitRequested, ['project' => 'alpha', 'change' => 'feature/widgets', 'head' => self::HEAD, 'characters' => 216370, 'limit' => 200000]);

        $this->deliver('feature/widgets');

        self::assertSame([[], ['warning']], [$this->github->writes, $this->loggedLevels()]);
    }

    public function testTheRowIsReadWhileTheChangesPublicationLockIsHeld(): void
    {
        $lockFreeDuringRead = null;
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKindsMentioning')->willReturnCallback(function () use (&$lockFreeDuringRead): RecordedEvents {
            $lockFreeDuringRead = new ChangePublications($this->locks)->tryToHold('alpha', self::PULL) instanceof LockInterface;

            return new RecordedEvents([]);
        });
        $this->ledger = $ledger;

        $this->deliver();

        self::assertFalse($lockFreeDuringRead);
    }

    public function testASizeHandOverWhileAVerdictOfTheChangeIsBeingPublishedIsRefusedForMessengerToBringBack(): void
    {
        $this->splitRequested(216370, 200000);

        $this->expectException(PublicationBusy::class);
        try {
            new ChangePublications($this->locks)->whileHeld('alpha', self::PULL, fn () => $this->deliver());
        } finally {
            self::assertSame([], $this->github->writes);
        }
    }

    protected function setUp(): void
    {
        $this->github = new ScriptedGitHub();
        $this->github->pullHead = self::HEAD;
        $this->locks = new LockFactory(new InMemoryStore());
        $this->rows = new InMemoryLedger();
        $this->ledger = $this->rows;
        $this->log = new BufferingLogger();
        $this->rounds = new RoundFixture(self::getContainer());
    }

    private function splitRequested(?int $characters, int $limit): void
    {
        $this->record(LedgerEventKind::HeadSplitRequested, ['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD, 'characters' => $characters, 'limit' => $limit]);
    }

    /**
     * @param array<string, string> $modes
     */
    private function deliver(string $change = self::PULL, array $modes = ['alpha' => 'reviewer-for-loop']): void
    {
        new SizeHandOverDelivery($this->github, $this->ledger, $this->rounds->transactions(), $this->locks, $this->log)->deliver(new PublishSizeHandOver('alpha', $change, self::HEAD), $modes);
    }

    /**
     * @param array<string, int|string|null> $payload
     */
    private function record(LedgerEventKind $kind, array $payload): void
    {
        self::assertTrue($this->rows->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR), 'alpha'))->succeeded());
    }

    /**
     * @return list<mixed>
     */
    private function loggedLevels(): array
    {
        return array_column($this->log->cleanLogs(), 0);
    }

    private function marker(): string
    {
        return sprintf(GitHubForge::VERDICT_MARKER, 'size-hand-over-'.hash('sha256', json_encode(['alpha', self::PULL, self::HEAD], JSON_THROW_ON_ERROR)));
    }
}
