<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Git\Contract\ProtectedHeads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\DecidedFinding;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\FlagProjectAsReplay;
use Intakt\Core\Review\Contract\Mark;
use Intakt\Core\Review\Contract\MarkVerdictsStale;
use Intakt\Core\Review\Contract\PublishHandedOverChange;
use Intakt\Core\Review\Contract\PublishSizeHandOver;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Contract\SearchTarget;
use Intakt\Core\Review\Contract\SearchTargetKind;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictPublished;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\WithdrawalCause;
use Intakt\Core\Review\Domain\CountedVote;
use Intakt\Core\Review\Domain\CountedVotes;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\ReplayProject;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Infrastructure\StoredLatestRoundStatus;
use Intakt\Core\Review\UseCase\MarkReplay\FlagProjectAsReplayHandler;
use Intakt\Core\Review\UseCase\MarkVerdictsStale\MarkVerdictsStaleHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\FinalAskReadiness;
use Intakt\Core\Review\UseCase\PublishVerdict\LoopPublication;
use Intakt\Core\Review\UseCase\PublishVerdict\LoopReviewComment;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAsk;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAskNotRecorded;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAsks;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAskStep;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAskText;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnVerdict;
use Intakt\Core\Review\UseCase\PublishVerdict\PublicationBusy;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishHandedOverChangeHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishSizeHandOverHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdict;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdictHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\QueuePublicationOfDecidedRound;
use Intakt\Core\Review\UseCase\PublishVerdict\SizeHandOverAnswer;
use Intakt\Core\Review\UseCase\PublishVerdict\SizeHandOvers;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\RecoverOwnerFindings\OwnerFindingsRecovery;
use Intakt\Core\Review\UseCase\RecoverOwnerFindings\RecoverOwnerFindingsCommand;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\ReviewerForLoop\Contract\LoopVerdict;
use Intakt\Core\ReviewerForLoop\Contract\PullRequestComment;
use Intakt\Core\ReviewerForLoop\Domain\LoopReviewReader;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\ChangesHandedToIntakt;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\ForgeWrites;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Plugin\Forge\Contract\RoundStatusLabel;
use Intakt\Plugin\Forge\Contract\RoundStatusMirror;
use Intakt\Plugin\GitHubForge\Infrastructure\PostedComments;
use Intakt\Plugin\GitHubForge\Infrastructure\VerdictLocks;
use Intakt\Tests\Core\Dashboard\UseCase\AppendRefusingLedger;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\DecideRound\ScriptedDecision;
use Intakt\Tests\Core\Review\UseCase\ReviewChange\DeferringVerdictStep;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Plugin\Forge\RecordingStatusLabels;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Intakt\Tests\Support\ConsoleDisplay;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

// A real round on SQLite, judged by the application's workflow, published through the GitHub forge over a scripted GitHub, so the test sees the very requests the loop would read.
#[Group('persistence')]
#[CoversClass(PublishVerdictHandler::class)]
#[CoversClass(PublishVerdict::class)]
#[CoversClass(ChangePublications::class)]
#[CoversClass(PublicationBusy::class)]
#[CoversClass(QueuePublicationOfDecidedRound::class)]
#[CoversClass(VerdictForTheLoop::class)]
#[CoversClass(OwnerFindingsRecovery::class)]
#[CoversClass(RecoverOwnerFindingsCommand::class)]
#[CoversClass(LoopPublication::class)]
#[CoversClass(OwnVerdict::class)]
#[CoversClass(LoopReviewComment::class)]
#[CoversClass(OwnerAsks::class)]
#[CoversClass(OwnerAsk::class)]
#[CoversClass(OwnerAskNotRecorded::class)]
#[CoversClass(OwnerAskStep::class)]
#[CoversClass(OwnerAskText::class)]
#[CoversClass(FinalAskReadiness::class)]
#[UsesClass(WatchedHeads::class)]
#[CoversClass(PublishHandedOverChangeHandler::class)]
#[UsesClass(PublishSizeHandOverHandler::class)]
#[UsesClass(SizeHandOvers::class)]
#[UsesClass(SizeHandOverAnswer::class)]
#[UsesClass(PublishHandedOverChange::class)]
#[UsesClass(ChangesHandedToIntakt::class)]
#[UsesClass(WatcherLedger::class)]
#[UsesClass(HandedOverChanges::class)]
#[UsesClass(PublishedReviews::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(ProtectedChanges::class)]
#[CoversClass(RoundLedgerReading::class)]
#[CoversClass(ReviewRound::class)]
#[CoversClass(ReviewRounds::class)]
#[UsesClass(PublishedVerdict::class)]
#[UsesClass(HeadStatus::class)]
#[UsesClass(LoopReviewReader::class)]
#[UsesClass(PostedComments::class)]
#[UsesClass(VerdictLocks::class)]
#[UsesClass(ReviewToken::class)]
#[UsesClass(MarkVerdictsStaleHandler::class)]
#[UsesClass(MarkVerdictsStale::class)]
#[UsesClass(FlagProjectAsReplayHandler::class)]
#[UsesClass(FlagProjectAsReplay::class)]
#[UsesClass(ReplayProject::class)]
#[UsesClass(ReplayMark::class)]
#[UsesClass(CountedVote::class)]
#[UsesClass(CountedVotes::class)]
#[UsesClass(StoredLatestRoundStatus::class)]
#[UsesClass(RoundStatusMirror::class)]
#[UsesClass(RoundStatusLabel::class)]
#[UsesClass(VerdictPublished::class)]
#[UsesClass(OwnerFindings::class)]
#[UsesClass(ListedHeads::class)]
final class PublishVerdictTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string API = 'https://api.github.com/repos/acme/widgets';
    private const string STATUS = 'POST '.self::API.'/statuses/'.SampleIdentity::HEAD;
    private const string COMMENT = 'POST '.self::API.'/issues/7/comments';
    private const string HEADING = '**Review by Intakt** (head aaaaaaaaaaaa)';
    private const string ALL_DROPPED = 'Intakt dropped every finding the reviewers reported on this head, so this round has no verdict. The dropped findings, each with its reason:';
    private const array WITHDRAWN = ['state' => 'failure', 'context' => 'intakt/review', 'description' => 'Intakt withdrew its review: this head failed a check after its round started (boot or CI).'];

    private RoundFixture $fixture;
    private ScriptedGitHub $github;
    private ReadinessWorld $readiness;
    private LockFactory $locks;

    private ProtectedChanges $protectedChanges;

    private RecordingStatusLabels $labels;

    private EventDispatcher $events;

    private ?TemporaryRepository $checkout = null;

    public function testAPullRequestHandedToIntaktInALiveProjectGetsTheReviewPostedWithTheRoundsToken(): void
    {
        $this->handOver('alpha', self::PULL);

        $roundId = $this->publishRoundJudgedOn([], new ConfiguredProjectModes([]));

        self::assertSame([
            [self::COMMENT, ['body' => self::HEADING."\n\n```json\n".'{"verdict":"approve","head":"'.SampleIdentity::HEAD.'","summary":"2 of 2 Code reviewers approve; findings to act on: 0.","findings":[],"reviewers":[{"lane":"code","tier":"standard","verdict":"approve","highest":null},{"lane":"code","tier":"standard","verdict":"approve","highest":null}]}'."\n```\n\n".$this->marker($roundId)]],
            [self::STATUS, ['state' => 'success', 'context' => 'intakt/review', 'description' => 'Intakt approves this head.']],
        ], $this->github->writes);
        self::assertSame([], $this->ownerAsks());
    }

    public function testAPullRequestHandedToIntaktInAnotherLetterCaseIsPublishedToo(): void
    {
        $this->handOver('alpha', 'https://github.com/Acme/Widgets/pull/7');

        $this->publishRoundJudgedOn([], new ConfiguredProjectModes([]));

        self::assertSame(['success'], array_column(array_column($this->github->writes, 1), 'state'));
    }

    public function testAPullRequestHandedToIntaktInAnotherProjectPublishesNothingInALiveProject(): void
    {
        $this->handOver('beta', self::PULL);

        $this->publishRoundJudgedOn([], new ConfiguredProjectModes([]));

        self::assertSame([], $this->github->writes);
    }

    public function testAHandedOverHeadThatTouchesProtectedPathsGetsTheReviewWithTheOwnerAskAndAPendingStatus(): void
    {
        $this->handOver('alpha', self::PULL);
        $this->protectedChanges = ProtectedChanges::touching(new Paths('.github/workflows/ci.yaml', 'bin/check'));

        $roundId = $this->publishRoundJudgedOn([], new ConfiguredProjectModes([]));

        $ask = $this->ask('Protected paths:', '- <code>.github/workflows/ci.yaml</code>', '- <code>bin/check</code>');
        self::assertSame([
            [self::COMMENT, ['body' => $this->approvedComment($roundId)]],
            [self::COMMENT, ['body' => $ask."\n\n".$this->askMarker(1)]],
            [self::STATUS, ['state' => 'pending', 'context' => 'intakt/review', 'description' => 'Intakt approves this head; it touches protected paths and waits for the owner.']],
        ], $this->github->writes);
        self::assertSame([['project' => 'alpha', 'change' => self::PULL, 'head' => SampleIdentity::HEAD, 'round' => $roundId, 'paths' => ['.github/workflows/ci.yaml', 'bin/check'], 'unreadable' => null, 'cause' => 'protected_paths']], $this->ownerAsks());
    }

    public function testAHandedOverHeadWhoseProtectedPathsCannotBeReadAsksTheOwnerWithoutPostingGitsReason(): void
    {
        $this->handOver('alpha', self::PULL);
        $this->protectedChanges = ProtectedChanges::unreadable('/var/lib/intakt/mirrors/alpha.git is no folder');

        $this->publishRoundJudgedOn([], new ConfiguredProjectModes([]));

        $ask = $this->ask('Intakt could not read which paths this head changes, so it counts as protected.');
        self::assertSame([$ask."\n\n".$this->askMarker(1)], $this->askBodies());
        self::assertSame(['pending'], array_column(array_column($this->github->writes, 1), 'state'));
        self::assertSame(['/var/lib/intakt/mirrors/alpha.git is no folder'], array_column($this->ownerAsks(), 'unreadable'));
    }

    public function testAProtectedPathThatCouldForgeTheAskIsPostedEscaped(): void
    {
        $this->handOver('alpha', self::PULL);
        $this->protectedChanges = ProtectedChanges::touching(new Paths("bin/a\n- <code>b</code> `c` <!-- d **e** #12 [f](g)\\h"));

        $this->publishRoundJudgedOn([], new ConfiguredProjectModes([]));

        self::assertStringContainsString("Protected paths:\n- <code>bin/a&#92;n- &#60;code&#62;b&#60;/code&#62; &#96;c&#96; &#60;&#33;-- d &#42;&#42;e&#42;&#42; &#35;12 &#91;f&#93;&#40;g&#41;&#92;&#92;h</code>\n\n<!-- intakt-owner-ask: ", $this->askBodies()[0]);
    }

    public function testAProtectedPathThatIsNotUtf8IsPostedWithItsInvalidBytesReplaced(): void
    {
        $this->handOver('alpha', self::PULL);
        $this->protectedChanges = ProtectedChanges::touching(new Paths("bin/\xff"));

        $this->publishRoundJudgedOn([], new ConfiguredProjectModes([]));

        self::assertStringContainsString("- <code>bin/?</code>\n", $this->askBodies()[0]);
    }

    public function testAnAskListsEveryProtectedPath(): void
    {
        $this->handOver('alpha', self::PULL);
        $paths = array_map(static fn (int $n): string => sprintf('bin/%02d', $n), range(1, 51));
        $this->protectedChanges = ProtectedChanges::touching(new Paths(...$paths));

        $this->publishRoundJudgedOn([], new ConfiguredProjectModes([]));

        self::assertSame($paths, $this->listedPaths());
        self::assertCount(1, $this->askBodies());
        self::assertSame([$paths], array_column($this->ownerAsks(), 'paths'));
    }

    public function testAnAskTooLongForOneCommentIsPostedInPartsThatTogetherListEveryProtectedPath(): void
    {
        $this->handOver('alpha', self::PULL);
        $paths = array_map(static fn (int $n): string => sprintf('protected/%s/%04d', str_repeat('x', 60), $n), range(1, 2000));
        $this->protectedChanges = ProtectedChanges::touching(new Paths(...$paths));

        $this->publishRoundJudgedOn([], new ConfiguredProjectModes([]));

        $parts = $this->askBodies();
        self::assertCount(4, $parts);
        self::assertSame($paths, $this->listedPaths());
        self::assertSame([], array_filter($parts, static fn (string $part): bool => mb_strlen($part) > 65536));
        self::assertStringStartsWith('**Waiting for the owner** (head '.SampleIdentity::HEAD."), continued\n\n- <code>", $parts[3]);
        self::assertStringEndsWith($this->askMarker(4), $parts[3]);
    }

    public function testAProtectedFileNameThatHoldsASecretPublishesOnlyAnErrorStatus(): void
    {
        $this->handOver('alpha', self::PULL);
        $this->protectedChanges = ProtectedChanges::touching(new Paths('bin/sk_live_'.str_repeat('4eC39HqLyjWDarjtT1zdp7dc', 2)));

        $this->publishRoundJudgedOn([], new ConfiguredProjectModes([]));

        self::assertSame([[self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => 'Intakt could not publish its review of this head.']]], $this->github->writes);
        self::assertSame([], $this->ownerAsks());
    }

    public function testARetryWhoseProtectedPathsChangedAsksNoSecondTime(): void
    {
        $this->handOver('alpha', self::PULL);
        $this->protectedChanges = ProtectedChanges::touching(new Paths('bin/old'));
        $roundId = $this->judgedRound(self::PULL, []);
        $this->github->refuseOnce('/statuses/'.SampleIdentity::HEAD, 502);
        $handler = $this->handler(new ConfiguredProjectModes([]));
        try {
            $handler(new PublishVerdict($roundId));
            self::fail('A refused status must fail the publication.');
        } catch (ForgeWriteFailed) {
        }
        $this->protectedChanges = ProtectedChanges::touching(new Paths('bin/new'));

        $handler(new PublishVerdict($roundId));

        self::assertCount(1, $this->askBodies());
        self::assertSame(['bin/old'], $this->listedPathsIn($this->askBodies()[0]));
        self::assertSame([['bin/new']], array_column($this->ownerAsks(), 'paths'));
    }

    public function testAnAskWhosePathsFillAPartToItsLastByteNeedsNoSecondPart(): void
    {
        $this->handOver('alpha', self::PULL);
        $this->protectedChanges = ProtectedChanges::touching(new Paths('bin/a', $this->pathFillingThePartWith(0)));

        $this->publishRoundJudgedOn([], new ConfiguredProjectModes([]));

        self::assertCount(1, $this->askBodies());
        self::assertSame(60000, strlen(substr($this->askBodies()[0], 0, (int) strrpos($this->askBodies()[0], "\n\n"))));
    }

    public function testAnAskWhosePathsPassAPartByOneByteGetsASecondPartWithTheLastPath(): void
    {
        $this->handOver('alpha', self::PULL);
        $this->protectedChanges = ProtectedChanges::touching(new Paths('bin/a', $this->pathFillingThePartWith(1)));

        $this->publishRoundJudgedOn([], new ConfiguredProjectModes([]));

        self::assertCount(2, $this->askBodies());
        self::assertSame(['bin/a'], $this->listedPathsIn($this->askBodies()[0]));
    }

    public function testARetriedPublicationOfAProtectedHeadPostsTheAskOnceAndRecordsOneAsk(): void
    {
        $this->handOver('alpha', self::PULL);
        $this->protectedChanges = ProtectedChanges::touching(new Paths('bin/check'));
        $this->listTheHead();
        $roundId = $this->judgedRound(self::PULL, []);
        $this->github->refuseOnce('/statuses/'.SampleIdentity::HEAD, 502);
        $handler = $this->handler(new ConfiguredProjectModes([]));
        try {
            $handler(new PublishVerdict($roundId));
            self::fail('A refused status must fail the publication.');
        } catch (ForgeWriteFailed) {
        }

        $handler(new PublishVerdict($roundId));
        $handler(new PublishVerdict($roundId));

        self::assertSame([self::COMMENT, self::COMMENT, self::STATUS, self::STATUS, self::STATUS], array_column($this->github->writes, 0));
        self::assertCount(1, $this->ownerAsks());
    }

    public function testARetryThatFindsTheHeadProtectedAfterTheReviewCommentWasPostedStillPostsTheAsk(): void
    {
        $this->handOver('alpha', self::PULL);
        $roundId = $this->judgedRound(self::PULL, []);
        $this->github->refuseOnce('/statuses/'.SampleIdentity::HEAD, 502);
        $handler = $this->handler(new ConfiguredProjectModes([]));
        try {
            $handler(new PublishVerdict($roundId));
            self::fail('A refused status must fail the publication.');
        } catch (ForgeWriteFailed) {
        }
        $this->protectedChanges = ProtectedChanges::touching(new Paths('bin/check'));

        $handler(new PublishVerdict($roundId));

        self::assertSame([$this->approvedComment($roundId)], array_slice(array_column(array_column($this->github->writes, 1), 'body'), 0, 1));
        $ask = $this->ask('Protected paths:', '- <code>bin/check</code>');
        self::assertSame([$ask."\n\n".$this->askMarker(1)], $this->askBodies());
        self::assertSame(['pending'], array_slice(array_column(array_column($this->github->writes, 1), 'state'), -1));
        self::assertCount(1, $this->ownerAsks());
    }

    public function testAVerdictTheForgePublishedIsRecordedOnTheRoundAtThePublicationTime(): void
    {
        $this->handOver('alpha', self::PULL);

        $roundId = $this->publishRoundJudgedOn([], new ConfiguredProjectModes([]));

        self::assertEquals(new DateTimeImmutable('2026-10-30 12:00:00', new DateTimeZone('UTC')), $this->fixture->transactions()->stored($roundId)->publishedAt());
    }

    public function testAVerdictTheForgePublishedIsRecordedOnTheRoundWithTheStatusTheForgeTook(): void
    {
        $this->handOver('alpha', self::PULL);

        $this->publishRoundJudgedOn([], new ConfiguredProjectModes([]));

        self::assertSame(HeadStatus::Success, $this->fixture->transactions()->latestPublicationOf('alpha', self::PULL)['published'] ?? null);
    }

    public function testAVerdictTheForgeDidNotPublishLeavesTheRoundUnpublished(): void
    {
        $this->handOver('alpha', self::PULL);
        $roundId = $this->judgedRound(self::PULL, []);
        $forge = self::createStub(ForgeWrites::class);
        $forge->method('publishVerdict')->willReturn(false);

        $this->handlerOver($forge, new ConfiguredProjectModes([]))(new PublishVerdict($roundId));

        self::assertNull($this->fixture->transactions()->stored($roundId)->publishedAt());
    }

    public function testAnErrorStatusPublishedInPlaceOfAVerdictThatHoldsASecretLeavesTheRoundUnpublished(): void
    {
        $roundId = $this->publishRoundJudgedOn(['Look at part 1.' => $this->changes($this->placed('F1', Severity::P1, 'The fixture holds a key: sk_live_'.str_repeat('4eC39HqLyjWDarjtT1zdp7dc', 2)))]);

        self::assertNull($this->fixture->transactions()->stored($roundId)->publishedAt());
    }

    public function testAnErrorStatusWithoutAVerdictLeavesABlockedRoundInReview(): void
    {
        $blocked = new Verdict(Decision::Blocked, [], [], []);

        $roundId = $this->publishRoundJudgedOn(['Look at part 1.' => $blocked, 'Look at part 2.' => $blocked]);

        $this->assertStaysInReviewAfterItsErrorStatus($roundId);
    }

    public function testAReplayErrorWithoutAVerdictLeavesTheRoundInReview(): void
    {
        new FlagProjectAsReplayHandler($this->fixture->entities)(new FlagProjectAsReplay('alpha'));

        $roundId = $this->publishedRoundAt(SampleIdentity::HEAD);

        $this->assertStaysInReviewAfterItsErrorStatus($roundId);
    }

    public function testAJudgedRoundWhosePublicationIsSkippedStaysUnpublished(): void
    {
        $roundId = $this->publishRoundJudgedOn([], new ConfiguredProjectModes([]));

        self::assertNull($this->fixture->transactions()->stored($roundId)->publishedAt());
    }

    public function testARoundOfALocalBranchStaysUnpublished(): void
    {
        $roundId = $this->judgedRound(RoundFixture::CHANGE, []);

        $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))(new PublishVerdict($roundId));

        self::assertNull($this->fixture->transactions()->stored($roundId)->publishedAt());
        self::assertSame(['warning'], array_column($this->fixture->log->cleanLogs(), 0));
    }

    public function testAPublicationTheForgeRefusedForMessengerToRetryLeavesTheRoundUnpublished(): void
    {
        $roundId = $this->judgedRound(self::PULL, []);
        $this->github->refuseOnce('/statuses/'.SampleIdentity::HEAD, 422);

        try {
            $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))(new PublishVerdict($roundId));
            self::fail('The refused write was not reported.');
        } catch (ForgeWriteFailed) {
            self::assertNull($this->fixture->transactions()->stored($roundId)->publishedAt());
        }
    }

    public function testAPublishedApprovalKeepsTheStatusLabelInReview(): void
    {
        $this->publishRoundJudgedOn([]);

        self::assertSame([['status:in-review'], ['[status:in-review] -> [status:in-review]']], [$this->labels->labels, $this->labels->passes]);
    }

    public function testAPublishedRequestForChangesKeepsTheStatusLabelInReview(): void
    {
        $this->publishRoundJudgedOn(['Look at part 1.' => $this->changes($this->placed('F1', Severity::P1, 'The thing breaks.'))]);

        self::assertSame([['failure'], ['status:in-review']], [array_column(array_column($this->github->writes, 1), 'state'), $this->labels->labels]);
    }

    public function testAnOwnerAskOnAProtectedHeadReconcilesTheStatusLabelToWaitingOnYou(): void
    {
        $this->publishOwnerAsk();

        self::assertSame(['status:waiting-on-you'], $this->labels->labels);
    }

    public function testAPublicationTheForgeRefusedDoesNotReconcileTheStatusLabel(): void
    {
        $roundId = $this->judgedRound(self::PULL, []);
        $this->github->refuseOnce('/statuses/'.SampleIdentity::HEAD, 422);

        try {
            $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))(new PublishVerdict($roundId));
            self::fail('The refused write was not reported.');
        } catch (ForgeWriteFailed) {
            self::assertSame([], $this->labels->passes);
        }
    }

    // The order is forced from inside the queue writer's reads: the publication commits while the writer holds the lock, so its own reconcile is skipped and the writer puts back the round state it read before. On an owner ask, because only a publication that waits on the owner changes the label.
    public function testAPublicationWhileTheQueueWriterHoldsTheLockLeavesOnlyTheStoredRoundsStatusAfterTheNextReconcile(): void
    {
        $this->handOver('alpha', self::PULL);
        $this->protectedChanges = ProtectedChanges::touching(new Paths('bin/check'));
        $this->listTheHead();
        $roundId = $this->judgedRound(self::PULL, []);
        $handler = $this->handler(new ConfiguredProjectModes([]));
        $this->labels->whileReading(static function () use ($handler, $roundId): void {
            $handler(new PublishVerdict($roundId));
        });
        $change = new ChangeId(self::PULL);

        $this->mirror()->reconcile('alpha', $change);
        $afterTheQueueWriter = $this->labels->labels;
        $this->mirror()->reconcile('alpha', $change);

        self::assertSame([['status:in-review'], ['status:waiting-on-you']], [$afterTheQueueWriter, $this->labels->labels]);
        self::assertLessThanOrEqual(1, $this->labels->comments);
    }

    public function testAPublicationThatCommitsBeforeTheQueueWritersReconcileLeavesTheStoredRoundsStatus(): void
    {
        $this->publishOwnerAsk();

        $this->mirror()->reconcile('alpha', new ChangeId(self::PULL));

        self::assertSame(['status:waiting-on-you'], $this->labels->labels);
        self::assertLessThanOrEqual(1, $this->labels->comments);
    }

    public function testAnOwnerAskTheForgeDidNotPublishIsNotRecorded(): void
    {
        $this->handOver('alpha', self::PULL);
        $this->protectedChanges = ProtectedChanges::touching(new Paths('bin/check'));
        $this->listTheHead();
        $roundId = $this->judgedRound(self::PULL, []);
        $forge = self::createStub(ForgeWrites::class);
        $forge->method('publishVerdict')->willReturn(false);

        $this->handlerOver($forge, new ConfiguredProjectModes([]))(new PublishVerdict($roundId));

        self::assertSame([], $this->ownerAsks());
    }

    public function testASecondRoundOfTheSameProtectedHeadRecordsNoSecondAsk(): void
    {
        $this->handOver('alpha', self::PULL);
        $this->protectedChanges = ProtectedChanges::touching(new Paths('bin/check'));

        $first = $this->judgedRoundAt(SampleIdentity::HEAD);
        $this->handler(new ConfiguredProjectModes([]))(new PublishVerdict($first));
        $second = $this->judgedRoundAt(SampleIdentity::HEAD);
        $this->handler(new ConfiguredProjectModes([]))(new PublishVerdict($second));

        self::assertSame([$first], array_column($this->ownerAsks(), 'round'));
    }

    public function testARoundThatNamesTheSamePullRequestInAnotherLetterCaseRecordsNoSecondAsk(): void
    {
        $this->handOver('alpha', self::PULL);
        $this->protectedChanges = ProtectedChanges::touching(new Paths('bin/check'));

        $first = $this->judgedRoundAt(SampleIdentity::HEAD);
        $this->handler(new ConfiguredProjectModes([]))(new PublishVerdict($first));
        $second = $this->judgedRoundAt(SampleIdentity::HEAD, 'https://github.com/Acme/Widgets/pull/7');
        $this->handler(new ConfiguredProjectModes([]))(new PublishVerdict($second));

        self::assertSame([$first], array_column($this->ownerAsks(), 'round'));
    }

    public function testAPublicationIsRefusedWhileTheSamePullRequestInAnotherLetterCaseIsBeingPublished(): void
    {
        $roundId = $this->judgedRound(self::PULL, []);

        $this->expectException(PublicationBusy::class);

        new ChangePublications($this->locks)->whileHeld('alpha', 'https://github.com/Acme/Widgets/pull/7', fn () => $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))(new PublishVerdict($roundId)));
    }

    public function testAHeadJudgedBeforeItsPullRequestWasHandedToIntaktIsPublishedOnceTheWatcherRecognizesIt(): void
    {
        $roundId = $this->publishRoundJudgedOn([], new ConfiguredProjectModes([]));
        self::assertSame([], $this->github->writes);

        $this->recognize(self::PULL, SampleIdentity::HEAD);

        $publications = $this->publicationsOf($roundId);
        self::assertCount(2, $publications);
        $this->handler(new ConfiguredProjectModes([]))($publications[1]);
        self::assertSame(['success'], array_column(array_column($this->github->writes, 1), 'state'));
    }

    public function testAnUnchangedHeadJudgedWhileItsPullRequestWasHandedOverBeforePublicationsWereQueuedIsPublishedOnTheNextTick(): void
    {
        $roundId = $this->publishRoundJudgedOn([], new ConfiguredProjectModes([]));
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::ChangeHandedToIntakt, json_encode(['project' => 'alpha', 'change' => self::PULL, 'head' => SampleIdentity::HEAD], JSON_THROW_ON_ERROR)))->succeeded());

        $this->recognize(self::PULL, SampleIdentity::HEAD);

        $publications = $this->publicationsOf($roundId);
        self::assertCount(2, $publications);
        $this->handler(new ConfiguredProjectModes([]))($publications[1]);
        self::assertSame(['success'], array_column(array_column($this->github->writes, 1), 'state'));
    }

    public function testRecognizingAPullRequestLeavesTheLookupOfItsJudgedRoundToAWorkerAfterTheTickCommits(): void
    {
        $roundId = $this->judgedRound(self::PULL, []);
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::ChangeOpened, json_encode(['project' => 'alpha', 'change' => self::PULL, 'opening' => 'created'], JSON_THROW_ON_ERROR)))->succeeded());

        $this->recognizer()->recognizeAmong('alpha', [new OpenChange(new ChangeId(self::PULL), new CommitId(SampleIdentity::HEAD), $this->fixture->clock->now())]);

        self::assertCount(1, $this->publicationsOf($roundId));
        self::assertEquals([new PublishHandedOverChange('alpha', self::PULL, SampleIdentity::HEAD)], $this->queuedHandOvers());
    }

    public function testRecognizingAPullRequestWithoutAJudgedRoundQueuesNoPublication(): void
    {
        $roundId = $this->reviewedRound(self::PULL, []);

        $this->recognize(self::PULL, SampleIdentity::HEAD);

        self::assertSame([], $this->publicationsOf($roundId));
    }

    public function testRecognizingAPullRequestQueuesOnlyTheRoundOfTheHeadItIsListedAt(): void
    {
        $first = $this->judgedRoundAt(SampleIdentity::HEAD);
        $second = $this->judgedRoundAt(SampleIdentity::NEW_HEAD);

        // Listed in another letter case, because the forge may spell the repository other than it was configured.
        $this->recognize('https://github.com/Acme/Widgets/pull/7', SampleIdentity::NEW_HEAD);

        self::assertSame([1, 2], [count($this->publicationsOf($first)), count($this->publicationsOf($second))]);
    }

    public function testRecognizingAPullRequestQueuesTheRoundOfItsListedHeadThoughAnotherSpellingNumbersItsRoundsHigher(): void
    {
        $this->judgedRoundAt(SampleIdentity::HEAD);
        $older = $this->judgedRoundAt(str_repeat('b', 40));
        $current = $this->judgedRoundAt(SampleIdentity::NEW_HEAD, 'https://github.com/Acme/Widgets/pull/7');

        $this->recognize(self::PULL, SampleIdentity::NEW_HEAD);

        self::assertSame([1, 2], [count($this->publicationsOf($older)), count($this->publicationsOf($current))]);
    }

    public function testRecognizingAPullRequestAtAHeadNotYetJudgedQueuesNoPublication(): void
    {
        $roundId = $this->judgedRoundAt(SampleIdentity::HEAD);

        $this->recognize(self::PULL, SampleIdentity::NEW_HEAD);

        self::assertCount(1, $this->publicationsOf($roundId));
    }

    public function testAHandedOverProtectedHeadWithChangesAsksNoOwner(): void
    {
        $this->handOver('alpha', self::PULL);
        $this->protectedChanges = ProtectedChanges::touching(new Paths('bin/check'));

        $this->publishRoundJudgedOn(['Look at part 1.' => $this->changes($this->placed('A', Severity::P2, 'Fix the guard.'))], new ConfiguredProjectModes([]));

        self::assertSame(['failure'], array_column(array_column(array_slice($this->github->writes, 1), 1), 'state'));
        self::assertStringNotContainsString('Waiting for the owner', $this->commentBody());
        self::assertSame([], $this->ownerAsks());
    }

    public function testAProtectedHeadThatIsNotHandedToIntaktIsPublishedForTheLoopWithoutAnAsk(): void
    {
        $this->protectedChanges = ProtectedChanges::touching(new Paths('bin/check'));

        $this->publishRoundJudgedOn([]);

        self::assertSame(['success'], array_column(array_column(array_slice($this->github->writes, 1), 1), 'state'));
        self::assertSame([], $this->ownerAsks());
    }

    public function testAnAskTheLedgerRefusesFailsThePublicationAfterTheForgeShowsIt(): void
    {
        $this->handOver('alpha', self::PULL);
        $this->protectedChanges = ProtectedChanges::touching(new Paths('bin/check'));
        $this->listTheHead();
        $roundId = $this->judgedRound(self::PULL, []);

        try {
            $this->handler(new ConfiguredProjectModes([]), new AppendRefusingLedger($this->fixture->ledger()))(new PublishVerdict($roundId));
            self::fail('A refused ask must fail the publication.');
        } catch (OwnerAskNotRecorded $refused) {
            self::assertSame('The owner ask for head '.SampleIdentity::HEAD.' could not be recorded: disk full', $refused->getMessage());
        }

        self::assertSame(['pending'], array_column(array_column(array_slice($this->github->writes, 1), 1), 'state'));
    }

    public function testAnApprovedHeadGetsTheCommentThenASuccessStatus(): void
    {
        $roundId = $this->publishRoundJudgedOn([]);

        self::assertSame([
            [self::COMMENT, ['body' => self::HEADING."\n\n```json\n".'{"verdict":"approve","head":"'.SampleIdentity::HEAD.'","summary":"2 of 2 Code reviewers approve; findings to act on: 0.","findings":[],"reviewers":[{"lane":"code","tier":"standard","verdict":"approve","highest":null},{"lane":"code","tier":"standard","verdict":"approve","highest":null}]}'."\n```\n\n".$this->marker($roundId)]],
            [self::STATUS, ['state' => 'success', 'context' => 'intakt/review', 'description' => 'Intakt approves this head.']],
        ], $this->github->writes);
    }

    public function testAReviewerWhoseOnlyFindingIsADeferredP3IsPublishedAsApprovingWithTheSameEmptyActListAsTheReviewCommand(): void
    {
        $roundId = $this->publishRoundDeferringEveryP3On(['Look at part 1.' => $this->changes($this->unplaced('A', Severity::P3, 'Name the helper.'))]);

        self::assertSame([
            [self::COMMENT, ['body' => self::HEADING."\n\n```json\n".'{"verdict":"approve","head":"'.SampleIdentity::HEAD.'","summary":"2 of 2 Code reviewers approve; findings to act on: 0.","findings":[],"reviewers":[{"lane":"code","tier":"standard","verdict":"approve","highest":"P3"},{"lane":"code","tier":"standard","verdict":"approve","highest":null}]}'."\n```\n\n".$this->marker($roundId)]],
            [self::STATUS, ['state' => 'success', 'context' => 'intakt/review', 'description' => 'Intakt approves this head.']],
        ], $this->github->writes);
    }

    public function testAReviewerWhoseP2SitsBesideADeferredP3IsPublishedAsChangesNamingTheP2(): void
    {
        $this->publishRoundDeferringEveryP3On(['Look at part 1.' => $this->changes($this->placed('A', Severity::P2, 'Fix the guard.'), $this->unplaced('B', Severity::P3, 'Name the helper.'))]);

        self::assertStringContainsString("[P2] src/Thing.php:3: Fix the guard.\n", $this->commentBody());
        self::assertStringNotContainsString('Name the helper.', $this->commentBody());
        self::assertStringContainsString('"summary":"1 of 2 Code reviewers approve; findings to act on: 1."', $this->commentBody());
    }

    /**
     * @return iterable<string, array{Decision, list<string>}>
     */
    public static function secondVerdictsOfTheRegression(): iterable
    {
        yield 'beside an approval' => [Decision::Approve, ['F1']];
        yield 'both asking for changes' => [Decision::Changes, ['F1', 'F2']];
    }

    // A replay of pull request 6267, because both its rounds dropped a P2 quoting line 253 of an untouched page the change made false.
    /**
     * @param list<string> $ids
     */
    #[DataProvider('secondVerdictsOfTheRegression')]
    public function testAP2QuotingAnUnchangedLineTheChangeMakesFalseIsPublishedAsChanges(Decision $second, array $ids): void
    {
        $this->publishRoundAboutThePinnedVersions($second, array_map(static fn (string $id): DecidedFinding => new DecidedFinding($id, Mark::Act), $ids));

        self::assertStringContainsString('[P2] docs/architecture/review-job.md:253: `Both versions are pinned` is false now', $this->commentBody());
        self::assertStringContainsString('"verdict":"changes"', $this->commentBody());
        self::assertStringContainsString('findings to act on: 1."', $this->commentBody());
    }

    /**
     * @param list<string> $ids
     */
    #[DataProvider('secondVerdictsOfTheRegression')]
    public function testAP2QuotingAnUnchangedLineTheChangeDoesNotAffectIsPublishedAsAnApproval(Decision $second, array $ids): void
    {
        $this->publishRoundAboutThePinnedVersions($second, array_map(static fn (string $id): DecidedFinding => new DecidedFinding($id, Mark::Defer), $ids));

        self::assertStringContainsString('"verdict":"approve"', $this->commentBody());
        self::assertStringContainsString('findings to act on: 0."', $this->commentBody());
        self::assertSame(['success'], array_column($this->statusesOn(SampleIdentity::HEAD), 'state'));
    }

    public function testAnApprovalWhoseActListHoldsAP2FilesItAsAFollowUpSoTheLoopReadsAnApprovalToo(): void
    {
        $roundId = $this->publishRoundJudgedOn(['Look at part 1.' => $this->approval($this->placed('F1', Severity::P2, 'Fix the guard.'))]);

        self::assertSame([
            [self::COMMENT, ['body' => implode("\n", [
                self::HEADING,
                '',
                'Follow-ups:',
                '[P2] src/Thing.php:3: Fix the guard.',
                '',
                '```json',
                '{"verdict":"approve","head":"'.SampleIdentity::HEAD.'","summary":"2 of 2 Code reviewers approve; findings to act on: 1.","findings":[{"id":"F1","severity":"P2","fixable_by":"developer"}],"reviewers":[{"lane":"code","tier":"standard","verdict":"approve","highest":"P2"},{"lane":"code","tier":"standard","verdict":"approve","highest":null}]}',
                '```',
                '',
                $this->marker($roundId),
            ])]],
            [self::STATUS, ['state' => 'success', 'context' => 'intakt/review', 'description' => 'Intakt approves this head.']],
        ], $this->github->writes);
        self::assertSame(LoopVerdict::Approve, $this->loopReadingOfTheComment());
    }

    public function testAnApprovalWhoseActListHoldsAP1IsPublishedAsChangesInTheStatusAndTheComment(): void
    {
        $this->publishRoundJudgedOn(['Look at part 1.' => $this->approval($this->placed('F1', Severity::P1, 'The minority reviewer found a bug.'))]);

        self::assertSame(['state' => 'failure', 'context' => 'intakt/review', 'description' => 'Intakt asks for changes on this head.'], $this->github->writes[1][1]);
        self::assertStringContainsString('{"verdict":"changes","head":"'.SampleIdentity::HEAD.'","summary":"2 of 2 Code reviewers approve; findings to act on: 1.","findings":[{"id":"F1","severity":"P1","fixable_by":"developer"}],"reviewers":[{"lane":"code","tier":"standard","verdict":"approve","highest":"P1"},{"lane":"code","tier":"standard","verdict":"approve","highest":null}]}', $this->commentBody());
        self::assertSame(LoopVerdict::Changes, $this->loopReadingOfTheComment());
    }

    public function testAHeadWhoseOnlyFindingIsAnOwnerP1IsStillPublishedAsChangesNamingTheOwnerInTheVerdictBlock(): void
    {
        $this->publishRoundJudgedOn(['Look at part 1.' => $this->changes(new Finding('F1', Severity::P1, null, null, null, 'The dependency policy requires owner approval.', FixableBy::Owner, false, null, null))]);

        self::assertSame(['state' => 'failure', 'context' => 'intakt/review', 'description' => 'Intakt asks for changes on this head.'], $this->github->writes[1][1]);
        self::assertStringContainsString("\n[P1] (no file): The dependency policy requires owner approval.\n", $this->commentBody());
        self::assertStringContainsString('{"verdict":"changes","head":"'.SampleIdentity::HEAD.'","summary":"1 of 2 Code reviewers approve; findings to act on: 1.","findings":[{"id":"F1","severity":"P1","fixable_by":"owner"}],"reviewers":[{"lane":"code","tier":"standard","verdict":"changes","highest":"P1"},{"lane":"code","tier":"standard","verdict":"approve","highest":null}]}', $this->commentBody());
        self::assertSame(LoopVerdict::Changes, $this->loopReadingOfTheComment());
    }

    public function testACommentForAnApprovalThatListsAP1DeclaresTheVerdictTheLoopReads(): void
    {
        $comment = new LoopReviewComment(new CommitId(SampleIdentity::HEAD), Decision::Approve, [$this->placed('F1', Severity::P1, 'The minority reviewer found a bug.')], '2 of 3 Code reviewers approve; findings to act on: 1.');

        $reviews = new LoopReviewReader()->read('intakt', SampleIdentity::HEAD, [new PullRequestComment('intakt', SampleIdentity::HEAD, $comment->text())]);

        self::assertSame([Decision::Changes, LoopVerdict::Changes], [$comment->verdict(), $reviews->reviews[0]->verdict]);
    }

    public function testARetryAfterARefusedStatusPostsTheStatusWithoutASecondComment(): void
    {
        $roundId = $this->judgedRound(self::PULL, []);
        $this->github->refuseOnce('/statuses/'.SampleIdentity::HEAD, 502);
        $handler = $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']));
        try {
            $handler(new PublishVerdict($roundId));
            self::fail('A refused status must fail the publication.');
        } catch (ForgeWriteFailed) {
        }

        $handler(new PublishVerdict($roundId));

        self::assertSame([self::COMMENT, self::STATUS, self::STATUS], array_column($this->github->writes, 0));
    }

    public function testAHeadWithChangesGetsAFailureStatusAndOneLinePerFindingToActOn(): void
    {
        $roundId = $this->publishRoundJudgedOn(['Look at part 1.' => $this->changes(
            $this->placed('F1', Severity::P2, "The new line drops\nthe old guard."),
            $this->unplaced('F2', Severity::P1, 'The task asks for a test.'),
            new Finding('F3', Severity::P2, 'README.md', null, null, 'The guide still names the old flag.', FixableBy::Builder, false, null, null),
        )]);

        self::assertSame([
            [self::COMMENT, ['body' => implode("\n", [
                self::HEADING,
                '',
                '[P2] src/Thing.php:3: The new line drops the old guard.',
                '[P1] (no file): The task asks for a test.',
                '[P2] README.md: The guide still names the old flag.',
                '',
                '```json',
                '{"verdict":"changes","head":"'.SampleIdentity::HEAD.'","summary":"1 of 2 Code reviewers approve; findings to act on: 3.","findings":[{"id":"F1","severity":"P2","fixable_by":"developer"},{"id":"F2","severity":"P1","fixable_by":"developer"},{"id":"F3","severity":"P2","fixable_by":"developer"}],"reviewers":[{"lane":"code","tier":"standard","verdict":"changes","highest":"P1"},{"lane":"code","tier":"standard","verdict":"approve","highest":null}]}',
                '```',
                '',
                $this->marker($roundId),
            ])]],
            [self::STATUS, ['state' => 'failure', 'context' => 'intakt/review', 'description' => 'Intakt asks for changes on this head.']],
        ], $this->github->writes);
    }

    public function testTwoReviewersReportingOnePlaceArePublishedAsOneFindingToActOn(): void
    {
        $this->publishRoundJudgedOn([
            'Look at part 1.' => $this->changes($this->placed('F1', Severity::P1, 'The guard is gone.')),
            'Look at part 2.' => $this->changes($this->placed('F2', Severity::P2, 'The guard is missing.')),
        ]);

        $body = $this->github->writes[0][1]['body'];
        self::assertIsString($body);
        self::assertSame(1, substr_count($body, 'src/Thing.php:3:'));
        self::assertStringContainsString('findings to act on: 1."', $body);
    }

    public function testASplitRoundListsEachReviewersOwnVoteAndHighestSeverityInRoundOrder(): void
    {
        $this->publishRoundJudgedOn(['Look at part 2.' => $this->changes($this->placed('F1', Severity::P2, 'Fix the guard.'))]);

        self::assertSame([
            ['lane' => 'code', 'tier' => 'standard', 'verdict' => 'approve', 'highest' => null],
            ['lane' => 'code', 'tier' => 'standard', 'verdict' => 'changes', 'highest' => 'P2'],
        ], $this->verdictBlock()['reviewers']);
    }

    public function testAReviewerWhoGaveNoVerdictIsListedAsBlockedWithoutASeverity(): void
    {
        $roundId = $this->fixture->startFor(self::PULL, $this->fixture->bus, 2);
        [$given, $parked] = $this->fixture->bus->messages;
        $vendor = new VerdictPerRole(['Look at part 1.' => $this->changes($this->placed('F1', Severity::P2, 'Fix the guard.'))]);
        $this->fixture->deliver($given, $vendor);
        ($this->fixture->failedMessages())(new WorkerMessageFailedEvent(new Envelope($parked), 'async', new RuntimeException('gave up')));
        foreach ($this->fixture->judgings() as $judging) {
            $this->fixture->judge($vendor)($judging);
        }

        foreach ($this->publicationsOf($roundId) as $publication) {
            $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))($publication);
        }

        self::assertSame([
            ['lane' => 'code', 'tier' => 'standard', 'verdict' => 'changes', 'highest' => 'P2'],
            ['lane' => 'code', 'tier' => 'standard', 'verdict' => 'blocked', 'highest' => null],
        ], $this->verdictBlock()['reviewers']);
    }

    public function testAReviewersOwnP1StaysItsHighestSeverityWhenTheActListMergesItWithAnotherReviewersP2(): void
    {
        $this->publishRoundJudgedOn([
            'Look at part 1.' => $this->changes($this->placed('F1', Severity::P2, 'The guard is missing.')),
            'Look at part 2.' => $this->changes($this->placed('F2', Severity::P1, 'The guard is gone.')),
        ]);

        $block = $this->verdictBlock();
        self::assertCount(1, $block['findings'], 'The act list does not merge the two findings.');
        self::assertSame(['P2', 'P1'], array_column($block['reviewers'], 'highest'));
    }

    public function testTheLoopsReaderReadsThePublishedCommentAsTheVerdictOfThatHead(): void
    {
        $this->publishRoundJudgedOn(['Look at part 1.' => $this->changes($this->placed('F1', Severity::P2, 'The new line drops the old guard.'))]);

        $reviews = new LoopReviewReader()->read('intakt', SampleIdentity::HEAD, [new PullRequestComment('intakt', SampleIdentity::HEAD, $this->commentBody())]);

        self::assertSame(LoopVerdict::Changes, $reviews->reviews[0]->verdict);
        self::assertSame(['src/Thing.php', 3, Severity::P2], [$reviews->reviews[0]->findings[0]->file, $reviews->reviews[0]->findings[0]->line, $reviews->reviews[0]->findings[0]->severity]);
    }

    public function testAnApprovedRoundWhoseHeadLaterFailedToBootIsPublishedAsAFailureWithoutAComment(): void
    {
        $handler = $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']));
        $roundId = $this->judgedRound(self::PULL, []);
        $this->markStale($roundId);

        foreach ($this->publicationsOf($roundId) as $publication) {
            $handler($publication);
        }

        self::assertSame([[self::STATUS, self::WITHDRAWN]], array_unique($this->github->writes, SORT_REGULAR));
    }

    public function testAnApprovalAlreadyOnTheForgeIsWithdrawnOnceItsHeadFailsToBoot(): void
    {
        $roundId = $this->publishRoundJudgedOn([]);
        $alreadyHandled = count($this->publicationsOf($roundId));

        $this->markStale($roundId);
        foreach (array_slice($this->publicationsOf($roundId), $alreadyHandled) as $publication) {
            $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))($publication);
        }

        self::assertSame([self::STATUS, self::WITHDRAWN], array_last($this->github->writes));
    }

    public function testAStaleMarkThatLandsWhileTheApprovalIsOnTheWayIsWithdrawnByThatSamePublication(): void
    {
        $roundId = $this->judgedRound(self::PULL, []);
        $published = [];
        $forge = self::createStub(ForgeWrites::class);
        $forge->method('publishVerdict')->willReturnCallback(function (string $project, ChangeId $change, PublishedVerdict $verdict) use ($roundId, &$published): bool {
            // Marked here, because only a mark that commits after the verdict was decided and before its status is written forces the race.
            if ([] === $published) {
                $this->markStale($roundId);
            }

            $published[] = [$verdict->status, $verdict->description];

            return true;
        });

        $this->handlerOver($forge, new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))(new PublishVerdict($roundId));

        self::assertSame([HeadStatus::Failure, 'Intakt withdrew its review: this head failed a check after its round started (boot or CI).'], array_last($published));
    }

    public function testAReturningHeadThatFailsToBootHasItsApprovalWithdrawnThoughARoundOfAnotherHeadWasJudgedMeanwhile(): void
    {
        $first = $this->publishedRoundAt(SampleIdentity::HEAD);
        $this->publishedRoundAt(SampleIdentity::NEW_HEAD);

        $this->publishStaleMarkOf($first);

        self::assertSame(self::WITHDRAWN, array_last($this->statusesOn(SampleIdentity::HEAD)));
    }

    public function testAWithdrawalForACancelledCiRunSaysTheRunWasCancelled(): void
    {
        $round = $this->publishedRoundAt(SampleIdentity::HEAD);

        $this->publishStaleMarkOf($round, WithdrawalCause::CiCancelled);

        self::assertSame(['state' => 'failure', 'context' => 'intakt/review', 'description' => 'Intakt withdrew its review: the CI run was cancelled and no newer run replaced it.'], array_last($this->statusesOn(SampleIdentity::HEAD)));
    }

    public function testAWithdrawalWritesNothingOnceALaterRoundOfTheSameHeadWasJudged(): void
    {
        $first = $this->publishedRoundAt(SampleIdentity::HEAD);
        $this->publishedRoundAt(SampleIdentity::HEAD);
        $writes = $this->github->writes;

        $this->publishStaleMarkOf($first);

        self::assertSame($writes, $this->github->writes);
    }

    public function testAnApprovalStillOnTheWayWhenALaterRoundOfItsHeadIsJudgedAndWithdrawnLeavesTheWithdrawalAsTheLastStatus(): void
    {
        $first = $this->judgedRoundAt(SampleIdentity::HEAD);
        $raced = false;
        $busy = [];
        $published = [];
        $forge = self::createStub(ForgeWrites::class);
        $forge->method('publishVerdict')->willReturnCallback(function (string $project, ChangeId $change, PublishedVerdict $verdict) use (&$raced, &$busy, &$published, &$forge): bool {
            // Judged, marked and delivered here, because only a replacement withdrawn while the first approval is on the way forces the race.
            if (!$raced) {
                $raced = true;
                $replacement = $this->judgedRoundAt(SampleIdentity::HEAD);
                $this->markStale($replacement);
                $busy = $this->deliverEach($this->publicationsOf($replacement), $forge);
            }

            $published[] = [$verdict->status, $verdict->description];

            return true;
        });

        $this->deliverEach($this->publicationsOf($first), $forge);
        $this->deliverEach($busy, $forge);

        self::assertSame([HeadStatus::Failure, 'Intakt withdrew its review: this head failed a check after its round started (boot or CI).'], array_last($published));
        self::assertNotSame([], $busy);
    }

    public function testAPublicationOfAChangeWhoseLockIsHeldIsRefusedForMessengerToBringBack(): void
    {
        $roundId = $this->judgedRound(self::PULL, []);

        $refused = $this->refusedWhilePublishing(fn () => $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))(new PublishVerdict($roundId)));

        self::assertInstanceOf(PublicationBusy::class, $refused);
        self::assertTrue($refused->forceRetry());
        self::assertSame([], $this->github->writes);
    }

    public function testAPublicationOfAnotherChangeIsNotHeldUpByAChangeBeingPublished(): void
    {
        $roundId = $this->judgedRound(self::PULL, []);

        new ChangePublications($this->locks)->whileHeld(
            'alpha',
            'https://github.com/acme/widgets/pull/8',
            fn () => $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))(new PublishVerdict($roundId)),
        );

        self::assertSame(['success'], array_column(array_column($this->github->writes, 1), 'state'));
    }

    public function testAHeadWhoseReviewersAllBlockGetsACommentNamingTheirReasonsThenAnErrorStatus(): void
    {
        $roundId = $this->publishRoundJudgedOn(['Look at part 1.' => Verdict::cutApproval(), 'Look at part 2.' => Verdict::noTools()]);

        self::assertSame([
            [self::COMMENT, ['body' => implode("\n", [
                self::HEADING,
                '',
                'No reviewer could give a verdict on this head, so Intakt could not review it.',
                '',
                '- role-1 reviewer blocked, '.Verdict::cutApproval()->blockedReason(),
                '- role-2 reviewer blocked, '.Verdict::noTools()->blockedReason(),
                '',
                $this->marker($roundId),
            ])]],
            [self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => 'Intakt could not review this head.']],
        ], $this->github->writes);
    }

    public function testABlockedExplanationCarriesNoVerdictBlockForTheLoopToRead(): void
    {
        $this->publishRoundJudgedOn(['Look at part 1.' => Verdict::cutApproval(), 'Look at part 2.' => Verdict::noTools()]);

        $body = $this->github->writes[0][1]['body'] ?? null;

        self::assertIsString($body);
        self::assertStringNotContainsString('```json', $body);
    }

    public function testABlockedRoundWithoutARecordedReasonStillSaysNoReviewerCouldGiveAVerdict(): void
    {
        $blocked = new Verdict(Decision::Blocked, [], [], []);

        $roundId = $this->publishRoundJudgedOn(['Look at part 1.' => $blocked, 'Look at part 2.' => $blocked]);

        self::assertSame([
            [self::COMMENT, ['body' => implode("\n", [self::HEADING, '', 'No reviewer could give a verdict on this head, so Intakt could not review it.', '', $this->marker($roundId)])]],
            [self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => 'Intakt could not review this head.']],
        ], $this->github->writes);
    }

    public function testABlockedExplanationLeavesTheRoundUnpublishedAndInReview(): void
    {
        $roundId = $this->publishRoundJudgedOn(['Look at part 1.' => Verdict::cutApproval(), 'Look at part 2.' => Verdict::noTools()]);

        $this->assertStaysInReviewAfterItsErrorStatus($roundId);
    }

    public function testARetriedBlockedExplanationPostsItsCommentOnce(): void
    {
        $roundId = $this->publishRoundJudgedOn(['Look at part 1.' => Verdict::cutApproval(), 'Look at part 2.' => Verdict::noTools()]);

        $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))(new PublishVerdict($roundId));

        self::assertCount(1, array_filter($this->github->writes, static fn (array $write): bool => self::COMMENT === $write[0]));
    }

    public function testARoundWithAnApprovalButNoQuorumGetsTheErrorStatusAndNoComment(): void
    {
        $this->publishRoundJudgedOn(['Look at part 1.' => Verdict::noTools()]);

        self::assertSame([[self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => 'Intakt could not review this head.']]], $this->github->writes);
    }

    public function testARoundWhoseFindingsWereAllDroppedNamesEachWithItsReasonThenPostsAnErrorStatus(): void
    {
        $roundId = $this->publishRoundJudgedOn([
            'Look at part 1.' => $this->changes($this->placed('F1', Severity::P1, '`missingProbeSymbol` runs without a guard.'), $this->unplaced('F2', Severity::P2, '`absentProbeName` and `absentProbeCall` are never tested.')),
            'Look at part 2.' => $this->changes($this->placed('F1', Severity::P3, 'Rename `strayProbeLabel`.')),
        ]);

        self::assertSame([
            [self::COMMENT, ['body' => implode("\n", [
                self::HEADING,
                '',
                self::ALL_DROPPED,
                '',
                '- [P1] src/Thing.php:3: `missingProbeSymbol` runs without a guard.',
                '  - Dropped: none of its 1 quoted code fragments is in the change',
                '- [P2] (no file): `absentProbeName` and `absentProbeCall` are never tested.',
                '  - Dropped: none of its 2 quoted code fragments is in the change',
                '- [P3] src/Thing.php:3: Rename `strayProbeLabel`.',
                '  - Dropped: none of its 1 quoted code fragments is in the change',
                '',
                $this->marker($roundId),
            ])]],
            [self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => 'Intakt could not review this head.']],
        ], $this->github->writes);
    }

    public function testADroppedFindingThatLeavesAnApprovalShortOfItsQuorumIsNamedInTheErrorComment(): void
    {
        $this->publishRoundJudgedOn(['Look at part 1.' => $this->changes($this->placed('F1', Severity::P1, '`missingProbeSymbol` runs without a guard.'))]);

        self::assertStringContainsString(self::ALL_DROPPED."\n\n- [P1] src/Thing.php:3: `missingProbeSymbol` runs without a guard.\n  - Dropped: none of its 1 quoted code fragments is in the change\n\n<!-- ", $this->commentBody());
    }

    public function testADroppedFindingBesideAFailedReviewerIsNamedWithThatReviewersReason(): void
    {
        $this->publishRoundJudgedOn([
            'Look at part 1.' => $this->changes($this->placed('F1', Severity::P1, '`missingProbeSymbol` runs without a guard.')),
            'Look at part 2.' => Verdict::noTools(),
        ]);

        self::assertStringContainsString("is in the change\n\nReviewers without a verdict:\n\n- role-2 reviewer blocked, ".Verdict::noTools()->blockedReason()."\n\n<!-- ", $this->commentBody());
    }

    public function testAnAllDroppedExplanationIsPostedOnceWithoutAVerdictBlockAndLeavesTheRoundUnpublished(): void
    {
        $roundId = $this->publishRoundJudgedOn(['Look at part 1.' => $this->changes($this->placed('F1', Severity::P1, '`missingProbeSymbol` runs without a guard.'))]);

        $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))(new PublishVerdict($roundId));

        self::assertCount(1, array_filter($this->github->writes, static fn (array $write): bool => self::COMMENT === $write[0]));
        self::assertSame(LoopVerdict::Unreadable, $this->loopReadingOfTheComment());
        $this->assertStaysInReviewAfterItsErrorStatus($roundId);
    }

    /**
     * @return iterable<string, array{Verdict}>
     */
    public static function failedReviews(): iterable
    {
        yield 'a reviewer without tools' => [Verdict::noTools()];
        yield 'a request for changes under a reserved failure id' => [new Verdict(Decision::Changes, Verdict::noTools()->findings, [], [])];
    }

    // The approval stands although its own note was dropped, so the failed review alone is why the round has no verdict.
    #[DataProvider('failedReviews')]
    public function testADroppedFindingOfAnApprovalIsNotBlamedForARoundAFailedReviewLeftWithoutAVerdict(Verdict $failed): void
    {
        $this->publishRoundJudgedOn([
            'Look at part 1.' => $failed,
            'Look at part 2.' => $this->approval($this->placed('F1', Severity::P3, 'Rename `strayProbeLabel`.')),
        ]);

        self::assertSame([[self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => 'Intakt could not review this head.']]], $this->github->writes);
    }

    public function testARequestForChangesWithARefutedAndAQuoteDroppedFindingNamesBothWithTheirReasons(): void
    {
        $this->publishRoundJudgedOn(['Look at part 1.' => $this->changes(
            $this->refutedByTheHead('F1'),
            $this->placed('F2', Severity::P1, '`missingProbeSymbol` runs without a guard.'),
        )]);

        self::assertStringContainsString(implode("\n", [
            self::ALL_DROPPED,
            '',
            '- [P1] src/Thing.php:3: The file `RecordingBus.php` does not exist.',
            '  - Dropped: the head contains the file `RecordingBus.php` that the finding says is missing',
            '- [P1] src/Thing.php:3: `missingProbeSymbol` runs without a guard.',
            '  - Dropped: none of its 1 quoted code fragments is in the change',
            '',
            '<!-- ',
        ]), $this->commentBody());
    }

    // A request for changes whose every finding the head refuted counts as an approval, so the failed review alone is why the round has no verdict.
    public function testDroppedRefutedFindingsAreNotBlamedForARoundAFailedReviewerLeftWithoutAVerdict(): void
    {
        $this->publishRoundJudgedOn([
            'Look at part 1.' => $this->changes($this->refutedByTheHead('F1')),
            'Look at part 2.' => Verdict::noTools(),
        ]);

        self::assertSame([[self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => 'Intakt could not review this head.']]], $this->github->writes);
    }

    public function testABlockedRoundWithAFindingThatWasKeptDoesNotSayEveryFindingWasDropped(): void
    {
        $this->publishRoundJudgedOn([
            'Look at part 1.' => $this->changes($this->placed('F1', Severity::P1, '`missingProbeSymbol` runs without a guard.')),
            'Look at part 2.' => $this->changes($this->placed('F1', Severity::P3, 'The name reads oddly.')),
        ]);

        self::assertStringNotContainsString('dropped', $this->commentBody());
        self::assertStringNotContainsString('missingProbeSymbol', $this->commentBody());
    }

    public function testAFindingToActOnBesideADroppedOneIsPublishedAsChangesWithoutTheDroppedOne(): void
    {
        $this->publishRoundJudgedOn(['Look at part 1.' => $this->changes(
            $this->placed('F1', Severity::P1, '`missingProbeSymbol` runs without a guard.'),
            $this->placed('F2', Severity::P2, 'The thing breaks.'),
        )]);

        self::assertSame(LoopVerdict::Changes, $this->loopReadingOfTheComment());
        self::assertStringNotContainsString('missingProbeSymbol', $this->commentBody());
    }

    public function testARoundWhoseJudgingFailedForGoodGetsAnErrorStatusAndNoComment(): void
    {
        $roundId = $this->reviewedRound(self::PULL, []);

        $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))(new PublishVerdict($roundId));

        self::assertSame([[self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => 'Intakt could not review this head.']]], $this->github->writes);
    }

    public function testARoundWhoseReviewerMessagesWereAllParkedNamesTheirFailuresInTheErrorComment(): void
    {
        $roundId = $this->fixture->startFor(self::PULL, $this->fixture->bus, 2);
        foreach ($this->fixture->bus->messages as $message) {
            ($this->fixture->failedMessages())(new WorkerMessageFailedEvent(new Envelope($message), 'async', new RuntimeException('gave up')));
        }

        foreach ($this->fixture->judgings() as $judging) {
            $this->fixture->judge(new VerdictPerRole([]))($judging);
        }

        foreach ($this->publicationsOf($roundId) as $publication) {
            $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))($publication);
        }

        self::assertSame([
            [self::COMMENT, ['body' => implode("\n", [
                self::HEADING,
                '',
                'No reviewer could give a verdict on this head, so Intakt could not review it.',
                '',
                '- role-1 reviewer blocked, the review message failed for good',
                '- role-2 reviewer blocked, the review message failed for good',
                '',
                $this->marker($roundId),
            ])]],
            [self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => 'Intakt could not review this head.']],
        ], $this->github->writes);
    }

    public function testACommentThatStillHoldsASecretAfterRedactionPublishesOnlyAnErrorStatus(): void
    {
        $this->publishRoundJudgedOn(['Look at part 1.' => $this->changes($this->placed('F1', Severity::P1, 'The fixture holds a key: sk_live_'.str_repeat('4eC39HqLyjWDarjtT1zdp7dc', 2)))]);

        self::assertSame([[self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => 'Intakt could not publish its review of this head.']]], $this->github->writes);
    }

    public function testAnUnclosedCredentialListInAFindingIsRedactedOnItsLineAndTheVerdictBlockIsPublished(): void
    {
        $roundId = $this->publishRoundJudgedOn(['Look at part 1.' => $this->changes($this->placed('F1', Severity::P2, 'The test sends Authorization: [ without closing it.'))]);

        self::assertSame([
            [self::COMMENT, ['body' => implode("\n", [
                self::HEADING,
                '',
                '[P2] src/Thing.php:3: The test sends Authorization: [redacted]',
                '',
                '```json',
                '{"verdict":"changes","head":"'.SampleIdentity::HEAD.'","summary":"1 of 2 Code reviewers approve; findings to act on: 1.","findings":[{"id":"F1","severity":"P2","fixable_by":"developer"}],"reviewers":[{"lane":"code","tier":"standard","verdict":"changes","highest":"P2"},{"lane":"code","tier":"standard","verdict":"approve","highest":null}]}',
                '```',
                '',
                $this->marker($roundId),
            ])]],
            [self::STATUS, ['state' => 'failure', 'context' => 'intakt/review', 'description' => 'Intakt asks for changes on this head.']],
        ], $this->github->writes);
    }

    public function testAnApprovedRoundOfAReplayProjectGetsAnErrorStatusAndNoComment(): void
    {
        new FlagProjectAsReplayHandler($this->fixture->entities)(new FlagProjectAsReplay('alpha'));

        $this->publishRoundJudgedOn([]);

        self::assertSame([[self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => 'Intakt does not count a replay as a review of this head.']]], $this->github->writes);
    }

    // A replay was never published as a review, so it has nothing to withdraw and keeps the one status every replay gets.
    public function testAStaleRoundOfAReplayProjectGetsTheReplayErrorStatusAndNoComment(): void
    {
        new FlagProjectAsReplayHandler($this->fixture->entities)(new FlagProjectAsReplay('alpha'));
        $handler = $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']));
        $roundId = $this->judgedRound(self::PULL, []);
        $this->markStale($roundId);

        foreach ($this->publicationsOf($roundId) as $publication) {
            $handler($publication);
        }

        self::assertSame([[self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => 'Intakt does not count a replay as a review of this head.']]], array_unique($this->github->writes, SORT_REGULAR));
    }

    public function testALiveProjectsJudgedRoundPublishesNothing(): void
    {
        $this->publishRoundJudgedOn([], new ConfiguredProjectModes([]));

        self::assertSame([], $this->github->writes);
    }

    public function testARoundReviewedInLiveModeIsPublishedAsItsVerdictAfterTheProjectSwitchesToReviewerForLoop(): void
    {
        $this->fixture = new RoundFixture(self::getContainer(), new ConfiguredProjectModes([]));
        $roundId = $this->judgedRound(self::PULL, []);

        $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))(new PublishVerdict($roundId));

        self::assertSame(['success'], array_column(array_column($this->github->writes, 1), 'state'));
    }

    public function testARoundReviewedForTheLoopIsStillPublishedAsItsVerdict(): void
    {
        $roundId = $this->judgedRound(self::PULL, []);

        $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))(new PublishVerdict($roundId));

        self::assertSame(['success'], array_column(array_column($this->github->writes, 1), 'state'));
    }

    public function testAJudgedRoundIsQueuedForPublicationOnceEvenWhenItsJudgingIsDeliveredAgain(): void
    {
        $roundId = $this->judgedRound(self::PULL, []);

        $this->fixture->judge(new VerdictPerRole([]))($this->fixture->judgings()[0]);

        self::assertEquals([new PublishVerdict($roundId)], $this->publicationsOf($roundId));
    }

    public function testARoundOfALocalBranchPublishesNothingAndSaysWhy(): void
    {
        $roundId = $this->judgedRound(RoundFixture::CHANGE, []);

        $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))(new PublishVerdict($roundId));

        self::assertSame([], $this->github->writes);
        self::assertSame(['warning'], array_column($this->fixture->log->cleanLogs(), 0));
    }

    public function testAStatusGitHubRefusesFailsThePublicationForMessengerToRetry(): void
    {
        $roundId = $this->judgedRound(self::PULL, []);
        $this->github->refuseOnce('/statuses/'.SampleIdentity::HEAD, 422);

        $this->expectExceptionObject(new ForgeWriteFailed('GitHub answered 422 to a write.'));

        $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))(new PublishVerdict($roundId));
    }

    public function testASecondReviewedHeadWithASplitVotePublishesItsApprovalAndOpenP2sInThePullRequestText(): void
    {
        $this->github->pull = $this->pullAt(SampleIdentity::NEW_HEAD);

        $this->publishedRoundAt(SampleIdentity::HEAD, $this->split('The total ignores the discount.'));
        $this->publishedRoundAt(SampleIdentity::NEW_HEAD, $this->split('The total rounds the discount down.'));

        self::assertSame(['failure', 'success'], array_column([...$this->statusesOn(SampleIdentity::HEAD), ...$this->statusesOn(SampleIdentity::NEW_HEAD)], 'state'));
        self::assertSame("Adds the thing.\n\n".$this->openP2Section('- [P2] src/Thing.php:3: The total rounds the discount down.'), $this->github->changeTexts()->publishedOf('alpha', new ChangeId(self::PULL))->body);
    }

    public function testASplitVoteOnTheFirstReviewedHeadAsksForChangesAndLeavesThePullRequestText(): void
    {
        $this->github->pull = $this->pullAt(SampleIdentity::HEAD);

        $this->publishedRoundAt(SampleIdentity::HEAD, $this->split('The total ignores the discount.'));

        self::assertSame(['failure'], array_column($this->statusesOn(SampleIdentity::HEAD), 'state'));
        self::assertSame('Adds the thing.', $this->github->changeTexts()->publishedOf('alpha', new ChangeId(self::PULL))->body);
    }

    public function testASecondRoundOnTheSameHeadIsNoSecondReviewedHeadForTheSplit(): void
    {
        $this->github->pull = $this->pullAt(SampleIdentity::HEAD);

        $this->publishedRoundAt(SampleIdentity::HEAD, $this->split('The total ignores the discount.'));
        $this->publishedRoundAt(SampleIdentity::HEAD, $this->split('The total rounds the discount down.'));

        self::assertSame(['failure', 'failure'], array_column($this->statusesOn(SampleIdentity::HEAD), 'state'));
        self::assertSame('Adds the thing.', $this->github->changeTexts()->publishedOf('alpha', new ChangeId(self::PULL))->body);
    }

    public function testAHeadOnWhichEveryCodeReviewerFailedIsNoReviewedHeadForTheSplit(): void
    {
        $this->github->pull = $this->pullAt(SampleIdentity::NEW_HEAD);

        $this->publishedRoundAt(SampleIdentity::HEAD, ['Look at part 1.' => Verdict::unreadApproval(), 'Look at part 2.' => Verdict::unreadApproval()]);
        $this->publishedRoundAt(SampleIdentity::NEW_HEAD, $this->split('The total rounds the discount down.'));

        self::assertSame(['failure'], array_column($this->statusesOn(SampleIdentity::NEW_HEAD), 'state'));
        self::assertSame('Adds the thing.', $this->github->changeTexts()->publishedOf('alpha', new ChangeId(self::PULL))->body);
    }

    public function testTwoOpenP2sAtOnePlaceShowAsTheirOneActEntryInThePullRequestText(): void
    {
        $this->github->pull = $this->pullAt(SampleIdentity::NEW_HEAD);
        $first = new Finding('N2', Severity::P2, 'src/Thing.php', 3, null, 'The total is not named.', FixableBy::Developer, false, 'The task asks for the discount.', null);
        $second = new Finding('N3', Severity::P2, 'src/Thing.php', 3, null, 'The total rounds the discount down.', FixableBy::Developer, false, 'The task asks for the discount.', null);

        $this->publishedRoundAt(SampleIdentity::HEAD, $this->split('The total ignores the discount.'));
        $this->publishedRoundAt(SampleIdentity::NEW_HEAD, ['Look at part 2.' => $this->changes($first, $second)->provedBy(ApprovalProof::CheckoutRead)]);

        self::assertSame(['success'], array_column($this->statusesOn(SampleIdentity::NEW_HEAD), 'state'));
        self::assertSame("Adds the thing.\n\n".$this->openP2Section('- [P2] src/Thing.php:3: The total is not named.'), $this->github->changeTexts()->publishedOf('alpha', new ChangeId(self::PULL))->body);
    }

    public function testAnOpenP2ReportedAfterAP3AtItsPlaceKeepsItsTextInThePullRequestText(): void
    {
        $this->github->pull = $this->pullAt(SampleIdentity::NEW_HEAD);
        $p3 = new Finding('N2', Severity::P3, 'src/Thing.php', 3, null, 'Name the total.', FixableBy::Developer, false, null, null);
        $p2 = new Finding('N3', Severity::P2, 'src/Thing.php', 3, null, 'The total rounds the discount down.', FixableBy::Developer, false, 'The task asks for the discount.', null);

        $this->publishedRoundAt(SampleIdentity::HEAD, $this->split('The total ignores the discount.'));
        $this->publishedRoundAt(SampleIdentity::NEW_HEAD, ['Look at part 2.' => $this->changes($p3, $p2)->provedBy(ApprovalProof::CheckoutRead)]);

        self::assertSame(['success'], array_column($this->statusesOn(SampleIdentity::NEW_HEAD), 'state'));
        self::assertSame("Adds the thing.\n\n".$this->openP2Section('- [P2] src/Thing.php:3: The total rounds the discount down.'), $this->github->changeTexts()->publishedOf('alpha', new ChangeId(self::PULL))->body);
        self::assertStringNotContainsString('Name the total.', $this->commentBody());
    }

    public function testAnUnprovenDissentOnTheSecondReviewedHeadAsksForChanges(): void
    {
        $this->github->pull = $this->pullAt(SampleIdentity::NEW_HEAD);

        $this->publishedRoundAt(SampleIdentity::HEAD, $this->split('The total ignores the discount.'));
        $this->publishedRoundAt(SampleIdentity::NEW_HEAD, ['Look at part 2.' => $this->changes(new Finding('N1', Severity::P2, 'src/Thing.php', 3, null, 'The total rounds the discount down.', FixableBy::Developer, false, 'The task asks for the discount.', null))]);

        self::assertSame(['failure'], array_column($this->statusesOn(SampleIdentity::NEW_HEAD), 'state'));
        self::assertSame('Adds the thing.', $this->github->changeTexts()->publishedOf('alpha', new ChangeId(self::PULL))->body);
    }

    public function testARetriedSplitApprovalReplacesItsSectionAndKeepsThePersonsEditsAroundIt(): void
    {
        $this->github->pull = $this->pullAt(SampleIdentity::NEW_HEAD);
        $this->publishedRoundAt(SampleIdentity::HEAD, $this->split('The total ignores the discount.'));
        $roundId = $this->publishedRoundAt(SampleIdentity::NEW_HEAD, $this->split('The total rounds the discount down.'));
        $section = $this->openP2Section('- [P2] src/Thing.php:3: The total rounds the discount down.');
        $older = '<!-- intakt-open-findings -->'."\nAn older list.\n".'<!-- /intakt-open-findings -->';
        $this->github->pull['body'] = "Edited by a person.\n\n".str_replace($section, $older, $this->github->changeTexts()->publishedOf('alpha', new ChangeId(self::PULL))->body)."\n\nSigned off.";

        $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))($this->publicationsOf($roundId)[0]);

        self::assertSame("Edited by a person.\n\nAdds the thing.\n\n".$section."\n\nSigned off.", $this->github->changeTexts()->publishedOf('alpha', new ChangeId(self::PULL))->body);
    }

    public function testASplitApprovalOfAHeadThePullRequestMovedPastLeavesItsTextAlone(): void
    {
        $this->github->pull = $this->pullAt(str_repeat('d', 40));

        $this->publishedRoundAt(SampleIdentity::HEAD, $this->split('The total ignores the discount.'));
        $this->publishedRoundAt(SampleIdentity::NEW_HEAD, $this->split('The total rounds the discount down.'));

        self::assertSame(['success'], array_column($this->statusesOn(SampleIdentity::NEW_HEAD), 'state'));
        self::assertSame('Adds the thing.', $this->github->changeTexts()->publishedOf('alpha', new ChangeId(self::PULL))->body);
        self::assertSame([], array_filter($this->github->writes, static fn (array $write): bool => str_starts_with($write[0], 'PATCH ')));
    }

    // The status is read while the announcement is dispatched, so a board that reads it then already finds the owner ask stored.
    public function testARecordedOwnerAskIsAnnouncedWithItsRoundOnceItsStatusIsStored(): void
    {
        $announced = [];
        $this->events->addListener(VerdictPublished::class, function (VerdictPublished $published) use (&$announced): void {
            $announced[] = [$published->roundId, $this->fixture->latestStatus()->of('alpha', self::PULL)];
        });
        $this->handOver('alpha', self::PULL);
        $this->protectedChanges = ProtectedChanges::touching(new Paths('bin/check'));
        $this->listTheHead();
        $roundId = $this->judgedRound(self::PULL, []);

        $this->handler(new ConfiguredProjectModes([]))(new PublishVerdict($roundId));

        self::assertSame([[$roundId, ReviewStatus::WaitingOnYou]], $announced);
    }

    public function testAPublicationTheForgeIsNeverAskedForAnnouncesNothing(): void
    {
        $announced = 0;
        $this->events->addListener(VerdictPublished::class, static function () use (&$announced): void {
            ++$announced;
        });
        $this->handOver('beta', self::PULL);

        $this->publishRoundJudgedOn([], new ConfiguredProjectModes([]));

        self::assertSame([[], 0], [$this->github->writes, $announced]);
    }

    public function testASplitApprovalThatLeavesAnOwnerOnlyP2OpenRecordsOpenOwnerFindingsWithItsSuccess(): void
    {
        $roundId = $this->splitApprovalLeavingAnOwnerP2Open();

        self::assertSame([HeadStatus::Success, OwnerFindings::Open], $this->recordedPublication($roundId));
    }

    // Written for the builder, as a reviewer may, so the owner routing the reviewer step gives it decides what the publication records.
    public function testAFindingThatNeedsTheOwnerRecordsOpenOwnerFindingsSoTheHeadWaitsOnTheOwner(): void
    {
        $roundId = $this->publishRoundJudgedOn(['Look at part 1.' => $this->changes(new Finding('O1', Severity::P2, 'PR.md', 1, null, 'E2 is not proved.', FixableBy::Developer, false, Finding::NEEDS_THE_OWNER.' E2', null))]);

        self::assertSame([HeadStatus::Failure, OwnerFindings::Open], $this->recordedPublication($roundId));
    }

    /**
     * @param Closure(self, string): void $upgrade
     */
    #[DataProvider('publishedRoundKinds')]
    public function testAPublishedOwnerP1RecordsOpenOwnerFindingsWithItsFailure(Closure $upgrade): void
    {
        $roundId = $this->publishRoundJudgedOn(['Look at part 1.' => $this->changes($this->forTheOwner(Severity::P1))]);
        $upgrade($this, $roundId);

        self::assertSame([HeadStatus::Failure, OwnerFindings::Open], $this->recordedPublication($roundId));
    }

    /**
     * @param Closure(self, string): void $upgrade
     */
    #[DataProvider('publishedRoundKinds')]
    public function testAPublishedOwnerP3AloneRecordsNoOpenOwnerFindings(Closure $upgrade): void
    {
        $verdicts = ['Look at part 1.' => $this->approval($this->forTheOwner(Severity::P3))];
        $roundId = $this->reviewedRound(self::PULL, $verdicts);
        foreach ($this->fixture->judgings() as $judging) {
            $this->fixture->judge(new ActOnEveryFindingStep(new VerdictPerRole($verdicts)))($judging);
        }
        foreach ($this->publicationsOf($roundId) as $publication) {
            $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))($publication);
        }
        $upgrade($this, $roundId);

        self::assertStringContainsString('"findings":[{"id":"F1","severity":"P3","fixable_by":"owner"}]', $this->commentBody());
        self::assertSame([HeadStatus::Success, OwnerFindings::None], $this->recordedPublication($roundId));
    }

    /**
     * @param Closure(self, string): void $upgrade
     */
    #[DataProvider('publishedRoundKinds')]
    public function testAPublishedDeveloperP1RecordsNoOpenOwnerFindings(Closure $upgrade): void
    {
        $roundId = $this->publishRoundJudgedOn(['Look at part 1.' => $this->changes($this->placed('F1', Severity::P1, 'The thing breaks.'))]);
        $upgrade($this, $roundId);

        self::assertSame([HeadStatus::Failure, OwnerFindings::None], $this->recordedPublication($roundId));
    }

    // In the order the issue names (publication, stale mark, refused withdrawal, accepted withdrawal), each read back from the database, so only the write the forge took clears what the pull request showed, for a round published before the owner-findings column as for one stored with it.
    /**
     * @param Closure(self, string): void $upgrade
     */
    #[DataProvider('publishedRoundKinds')]
    public function testAPublishedRoundKeepsItsOpenOwnerFindingsUntilTheForgeTakesItsWithdrawal(Closure $upgrade): void
    {
        $roundId = $this->splitApprovalLeavingAnOwnerP2Open();
        $alreadyHandled = count($this->publicationsOf($roundId));
        $upgrade($this, $roundId);
        $beforeTheMark = $this->recordedPublication($roundId);

        $this->markStale($roundId);
        $afterTheMark = $this->recordedPublication($roundId);
        $withdrawal = array_first(array_slice($this->publicationsOf($roundId), $alreadyHandled)) ?? self::fail('The stale mark queued no withdrawal.');

        $this->github->refuseOnce('/statuses/'.SampleIdentity::NEW_HEAD, 422);
        try {
            $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))($withdrawal);
            self::fail('The refused withdrawal was not reported.');
        } catch (ForgeWriteFailed) {
            $afterTheRefusal = $this->recordedPublication($roundId);
        }

        $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))($withdrawal);

        self::assertSame(
            [[HeadStatus::Success, OwnerFindings::Open], [HeadStatus::Success, OwnerFindings::Open], [HeadStatus::Success, OwnerFindings::Open], [HeadStatus::Failure, OwnerFindings::None]],
            [$beforeTheMark, $afterTheMark, $afterTheRefusal, $this->recordedPublication($roundId)],
        );
    }

    // Recovered after the stale mark committed, as an upgrade can find a round, so the mark alone never empties what the pull request still shows.
    public function testTheRecoveryKeepsTheOpenOwnerFindingsOfAStaleRoundUntilItsWithdrawalIsTaken(): void
    {
        $roundId = $this->splitApprovalLeavingAnOwnerP2Open();
        $this->forgetOwnerFindings($roundId);
        $this->markStale($roundId);

        self::assertSame([1, [HeadStatus::Success, OwnerFindings::Open]], [$this->recovery()->recover(), $this->recordedPublication($roundId)]);
    }

    // A later status time alone, because the release before writes it, and not the owner findings, when it publishes the round again after a rollback; recovering from the act list then would tell the owner what that release's write may have withdrawn.
    public function testOwnerFindingsAnOlderReleasePublishedOverStayUnknown(): void
    {
        $roundId = $this->splitApprovalLeavingAnOwnerP2Open();

        $this->publicationColumns($roundId, 'r.publication.statusAt = :later', ['later' => new DateTimeImmutable('2026-10-30 12:00:01')]);

        self::assertSame([0, null], [$this->recovery()->recover(), $this->fixture->transactions()->stored($roundId)->publishedOwnerFindings()]);
    }

    // A status time in whole seconds before and after the recovery, because the release before writes it so, and its clock may read the same second again after another rollback.
    public function testRecoveredOwnerFindingsAnOlderReleasePublishedOverInTheSameSecondStayUnknown(): void
    {
        $roundId = $this->splitApprovalLeavingAnOwnerP2Open();
        $wholeSecond = ['wholeSecond' => new DateTimeImmutable('2026-10-30 12:00:00')];
        $this->publicationColumns($roundId, 'r.publication.ownerFindings = NULL, r.publication.ownerFindingsAt = NULL, r.publication.statusAt = :wholeSecond', $wholeSecond);
        $recovered = $this->recovery()->recover();

        $this->publicationColumns($roundId, 'r.publication.status = :failure, r.publication.statusAt = :wholeSecond', ['failure' => HeadStatus::Failure, ...$wholeSecond]);

        self::assertSame([1, null], [$recovered, $this->fixture->transactions()->stored($roundId)->publishedOwnerFindings()]);
    }

    public function testARoundTheForgeNeverTookHasNoOwnerFindingsToRecover(): void
    {
        $roundId = $this->judgedRound(self::PULL, ['Look at part 1.' => $this->changes($this->forTheOwner(Severity::P1))]);

        self::assertSame([0, null], [$this->recovery()->recover(), $this->fixture->transactions()->stored($roundId)->publishedOwnerFindings()]);
    }

    // The order a recovery can meet: it read the upgraded round, then the forge took the withdrawal and its record committed before the recovery's write, which must then leave the withdrawal's none.
    public function testARecoveryThatReadTheRoundBeforeItsWithdrawalWasRecordedLeavesTheWithdrawal(): void
    {
        $roundId = $this->splitApprovalLeavingAnOwnerP2Open();
        $alreadyHandled = count($this->publicationsOf($roundId));
        $this->forgetOwnerFindings($roundId);
        $found = $this->verdicts()->recoveredOwnerFindingsOf($this->fixture->transactions()->stored($roundId));
        $this->markStale($roundId);
        $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))(array_first(array_slice($this->publicationsOf($roundId), $alreadyHandled)) ?? self::fail('The stale mark queued no withdrawal.'));

        self::assertSame(
            [OwnerFindings::Open, false, [HeadStatus::Failure, OwnerFindings::None]],
            [$found, $this->fixture->transactions()->recoverOwnerFindings(Uuid::fromString($roundId), $found), $this->recordedPublication($roundId)],
        );
    }

    public function testARoundRecoveredOnceIsNotRecoveredAgain(): void
    {
        $roundId = $this->splitApprovalLeavingAnOwnerP2Open();
        $this->forgetOwnerFindings($roundId);

        self::assertSame([1, 0], [$this->recovery()->recover(), $this->recovery()->recover()]);
    }

    // Run while a publication of the change holds its lock, because that forces the order in which another round's publication would commit between the recovery's check for a later publication and its ledger line.
    public function testARecoveryDuringAPublicationOfTheChangeRecordsNothingAndIsLeftForTheNextRun(): void
    {
        $roundId = $this->splitApprovalLeavingAnOwnerP2Open();
        $this->forgetOwnerFindings($roundId);

        self::assertInstanceOf(PublicationBusy::class, $this->refusedWhilePublishing($this->recovery()->recover(...)));
        self::assertNull($this->fixture->transactions()->stored($roundId)->publishedOwnerFindings());
        self::assertSame([1, [HeadStatus::Success, OwnerFindings::Open]], [$this->recovery()->recover(), $this->recordedPublication($roundId)]);
    }

    public function testOpenOwnerFindingsAnEarlierReleasePublishedGetTheirLedgerLineOnce(): void
    {
        $roundId = $this->publishedWithoutALedgerLine(self::PULL, 'open');

        self::assertSame([1, 0, [$roundId]], [$this->recovery()->listUnlisted(), $this->recovery()->listUnlisted(), $this->roundsWithAnOwnerFindingsLine()]);
    }

    public function testNoOwnerFindingsAnEarlierReleasePublishedGetNoLedgerLine(): void
    {
        $this->publishedWithoutALedgerLine(self::PULL, 'none');

        self::assertSame([0, []], [$this->recovery()->listUnlisted(), $this->roundsWithAnOwnerFindingsLine()]);
    }

    public function testAnUnlistedRoundIsNotListedAfterALaterPublicationOfItsHead(): void
    {
        $older = $this->publishedWithoutALedgerLine(self::PULL, 'open');
        $newer = $this->judgedRound(self::PULL, []);
        $this->fixture->transactions()->recordPublication($this->fixture->transactions()->stored($newer), HeadStatus::Success, OwnerFindings::None);

        self::assertSame([0, [$newer]], [$this->recovery()->listUnlisted(), $this->roundsWithAnOwnerFindingsLine()]);
        self::assertNotSame($older, $newer);
    }

    public function testListingDuringAPublicationOfTheChangeWritesNoLine(): void
    {
        $this->publishedWithoutALedgerLine(self::PULL, 'open');

        self::assertInstanceOf(PublicationBusy::class, $this->refusedWhilePublishing($this->recovery()->listUnlisted(...)));
        self::assertSame([], $this->roundsWithAnOwnerFindingsLine());
    }

    public function testTheRecoveryCommandReportsTheRoundsItRecovered(): void
    {
        $roundId = $this->splitApprovalLeavingAnOwnerP2Open();
        $this->forgetOwnerFindings($roundId);
        $application = new Application();
        $application->addCommand(new RecoverOwnerFindingsCommand($this->recovery()));
        $tester = new CommandTester($application->find('intakt:review:recover-owner-findings'));

        $tester->execute([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertThat($tester->getDisplay(), ConsoleDisplay::shows('Published rounds whose owner findings were recovered: 1.'));
        self::assertThat($tester->getDisplay(), ConsoleDisplay::shows('Published rounds with open owner findings whose ledger line was written: 0.'));
        self::assertSame([HeadStatus::Success, OwnerFindings::Open], $this->recordedPublication($roundId));
    }

    public function testAHeadHandedOverForItsSizePutBackAndApprovedEndsWithASuccessStatus(): void
    {
        $row = json_encode(['project' => 'alpha', 'change' => self::PULL, 'head' => SampleIdentity::HEAD, 'characters' => 216370, 'limit' => 200000], JSON_THROW_ON_ERROR);
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::HeadSplitRequested, $row, 'alpha'))->succeeded());
        $this->deliverSizeHandOver();
        $this->fixture->clock->modify('+1 hour');

        $this->publishRoundJudgedOn([]);
        $this->deliverSizeHandOver();

        self::assertSame([self::COMMENT, self::STATUS, self::COMMENT, self::STATUS], $this->github->stored);
        self::assertSame(['error', 'success'], array_column(array_column($this->github->writes, 1), 'state'));
    }

    // The stored columns read for both kinds, so the upgraded row reads only what the recovery wrote into them, as every later reader will.
    /**
     * @return iterable<string, array{Closure(self, string): void}>
     */
    public static function publishedRoundKinds(): iterable
    {
        yield 'a round stored with its owner findings' => [static function (): void {}];
        yield 'a round published before the owner-findings column' => [static fn (self $test, string $roundId) => $test->upgrade($roundId)];
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer(), new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']));
        $this->github = new ScriptedGitHub();
        $this->github->pullHead = SampleIdentity::HEAD;
        $this->readiness = new ReadinessWorld();
        $this->locks = new LockFactory(new InMemoryStore());
        $this->protectedChanges = ProtectedChanges::touching(new Paths());
        $this->labels = new RecordingStatusLabels(['status:in-review']);
        $this->events = new EventDispatcher();
    }

    protected function tearDown(): void
    {
        $this->checkout?->remove();
        parent::tearDown();
    }

    private function deliverSizeHandOver(): void
    {
        new SizeHandOverDelivery($this->github, $this->fixture->ledger(), $this->fixture->transactions(), $this->locks, $this->fixture->log)->deliver(new PublishSizeHandOver('alpha', self::PULL, SampleIdentity::HEAD));
    }

    // The application's command bus, so the publication the mark queues lands on the application's queue.
    private function markStale(string $roundId, WithdrawalCause $cause = WithdrawalCause::FailedCheck): void
    {
        $commands = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $commands);

        new MarkVerdictsStaleHandler($this->fixture->transactions(), $commands)(new MarkVerdictsStale($roundId, $cause));
    }

    // The error status is asserted too, so the round is known to be unpublished although the forge took a write for it.
    private function assertStaysInReviewAfterItsErrorStatus(string $roundId): void
    {
        $round = $this->fixture->transactions()->stored($roundId);

        self::assertSame(['error'], array_slice(array_column(array_column($this->github->writes, 1), 'state'), -1));
        self::assertNull($round->publishedAt());
        self::assertSame(ReviewStatus::InReview, $this->fixture->latestStatus()->of($round->project(), $round->change()));
    }

    /**
     * @param array<string, Verdict> $verdicts
     */
    private function publishedRoundAt(string $head, array $verdicts = []): string
    {
        $roundId = $this->judgedRoundAt($head, self::PULL, $verdicts);
        foreach ($this->publicationsOf($roundId) as $publication) {
            $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))($publication);
        }

        return $roundId;
    }

    // Only the messages of this round, so an earlier round of the change is not delivered or judged again; every reviewer approves unless the test names its verdict.
    /**
     * @param array<string, Verdict> $verdicts
     */
    private function judgedRoundAt(string $head, string $change = self::PULL, array $verdicts = []): string
    {
        $vendor = new VerdictPerRole($verdicts);
        $sent = count($this->fixture->bus->messages);
        $judged = count($this->fixture->judgings());
        $roundId = $this->fixture->startAtHead($change, $head);
        foreach (array_slice($this->fixture->bus->messages, $sent) as $message) {
            $this->fixture->deliver($message, $vendor);
        }
        foreach (array_slice($this->fixture->judgings(), $judged) as $judging) {
            $this->fixture->judge($vendor)($judging);
        }

        return $roundId;
    }

    // A refused delivery is kept, as Messenger keeps a message whose handler threw a recoverable failure, so the test brings it back when the race allows.
    /**
     * @param list<PublishVerdict> $publications
     *
     * @return list<PublishVerdict>
     */
    private function deliverEach(array $publications, ForgeWrites $forge): array
    {
        $handler = $this->handlerOver($forge, new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']));
        $refused = [];

        foreach ($publications as $publication) {
            try {
                $handler($publication);
            } catch (PublicationBusy) {
                $refused[] = $publication;
            }
        }

        return $refused;
    }

    private function publishStaleMarkOf(string $roundId, WithdrawalCause $cause = WithdrawalCause::FailedCheck): void
    {
        $alreadyHandled = count($this->publicationsOf($roundId));
        $this->markStale($roundId, $cause);

        foreach (array_slice($this->publicationsOf($roundId), $alreadyHandled) as $publication) {
            $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))($publication);
        }
    }

    /**
     * @return list<array<mixed>>
     */
    private function statusesOn(string $head): array
    {
        $statuses = array_filter($this->github->writes, static fn (array $write): bool => 'POST '.self::API.'/statuses/'.$head === $write[0]);

        return array_column($statuses, 1);
    }

    /**
     * @param array<string, Verdict> $verdicts
     */
    private function judgedRound(string $change, array $verdicts): string
    {
        $vendor = new VerdictPerRole($verdicts);
        $roundId = $this->reviewedRound($change, $verdicts);
        foreach ($this->fixture->judgings() as $judging) {
            $this->fixture->judge($vendor)($judging);
        }

        return $roundId;
    }

    /**
     * @param array<string, Verdict> $verdicts
     */
    private function reviewedRound(string $change, array $verdicts): string
    {
        $vendor = new VerdictPerRole($verdicts);
        $roundId = $this->fixture->startFor($change, $this->fixture->bus, 2);
        foreach ($this->fixture->bus->messages as $message) {
            $this->fixture->deliver($message, $vendor);
        }

        return $roundId;
    }

    private function handler(ConfiguredProjectModes $modes, ?Ledger $askLedger = null): PublishVerdictHandler
    {
        return $this->handlerOver($this->github->forge(), $modes, $askLedger);
    }

    private function handlerOver(ForgeWrites $forge, ConfiguredProjectModes $modes, ?Ledger $askLedger = null): PublishVerdictHandler
    {
        $handed = new HandedOverChanges($this->fixture->ledger());
        $asks = $this->readiness->asks($this->fixture, $this->protectedHeads(), $askLedger);

        return new PublishVerdictHandler($this->fixture->transactions(), new PublishedReviews($modes, $handed), $this->verdicts(), $asks, $forge, new ChangePublications($this->locks), $this->mirror(), $this->fixture->log, $this->events, new ListedHeads(self::getContainer()->get(EntityManagerInterface::class)));
    }

    private function protectedHeads(): ProtectedHeads
    {
        $heads = self::createStub(ProtectedHeads::class);
        $heads->method('of')->willReturnCallback(fn (string $project, string $head): ProtectedChanges => $this->protectedChanges);

        return $heads;
    }

    private function handOver(string $project, string $change): void
    {
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::ChangeHandedToIntakt, json_encode(['project' => $project, 'change' => $change, 'head' => SampleIdentity::HEAD], JSON_THROW_ON_ERROR)))->succeeded());
    }

    // As the watcher's listing holds it, because the status of a protected head reads its ask for the listed head.
    private function listTheHead(): void
    {
        $entities = self::getContainer()->get(EntityManagerInterface::class);
        $entities->persist(new SeenChange('alpha', self::PULL, new OpenChange(new ChangeId(self::PULL), new CommitId(SampleIdentity::HEAD), $this->fixture->clock->now())));
        $entities->flush();
    }

    private function publishOwnerAsk(): void
    {
        $this->handOver('alpha', self::PULL);
        $this->protectedChanges = ProtectedChanges::touching(new Paths('bin/check'));
        $this->listTheHead();
        $roundId = $this->judgedRound(self::PULL, []);

        $this->handler(new ConfiguredProjectModes([]))(new PublishVerdict($roundId));
    }

    /**
     * @param array<string, Verdict> $verdicts
     */
    private function publishRoundJudgedOn(array $verdicts, ?ConfiguredProjectModes $modes = null): string
    {
        $handler = $this->handler($modes ?? new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']));
        $roundId = $this->judgedRound(self::PULL, $verdicts);

        foreach ($this->publicationsOf($roundId) as $publication) {
            $handler($publication);
        }

        return $roundId;
    }

    private function marker(string $roundId): string
    {
        return '<!-- intakt-verdict: '.$roundId.' -->';
    }

    /**
     * @return list<array<mixed>>
     */
    private function ownerAsks(): array
    {
        $payloads = array_map(static fn (RecordedEvent $recorded): mixed => json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR), iterator_to_array($this->fixture->ledger()->readOfKind(LedgerEventKind::OwnerAsked), false));

        return array_values(array_filter($payloads, is_array(...)));
    }

    private function ask(string ...$lines): string
    {
        return implode("\n", ['**Waiting for the owner** (head '.SampleIdentity::HEAD.')', '', 'This head touches protected paths, so it merges only once the owner has approved this head.', '', ...$lines]);
    }

    /**
     * @return list<string>
     */
    private function askBodies(): array
    {
        $bodies = array_column(array_column($this->github->writes, 1), 'body');

        return array_values(array_filter($bodies, static fn (mixed $body): bool => is_string($body) && str_contains($body, '<!-- intakt-owner-ask: ')));
    }

    /**
     * @return list<string>
     */
    private function listedPaths(): array
    {
        return array_merge([], ...array_map($this->listedPathsIn(...), $this->askBodies()));
    }

    /**
     * @return list<string>
     */
    private function listedPathsIn(string $body): array
    {
        preg_match_all('~^- <code>(.*)</code>$~m', $body, $paths);

        return $paths[1];
    }

    // Sized from the ask's own lines, because the boundary tests need a first part that ends exactly $over bytes past its limit.
    private function pathFillingThePartWith(int $over): string
    {
        return str_repeat('p', 60000 - strlen($this->ask('Protected paths:')) - 1 - strlen('- <code>bin/a</code>') - 1 - strlen('- <code></code>') + $over);
    }

    // The lookup handled apart from the recognition, because the queue hands it to a worker only once the tick has committed.
    private function recognize(string $change, string $head): void
    {
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::ChangeOpened, json_encode(['project' => 'alpha', 'change' => self::PULL, 'opening' => 'created'], JSON_THROW_ON_ERROR)))->succeeded());
        $this->recognizer()->recognizeAmong('alpha', [new OpenChange(new ChangeId($change), new CommitId($head), $this->fixture->clock->now())]);

        $commands = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $commands);
        $lookup = new PublishHandedOverChangeHandler($this->fixture->transactions(), $commands);
        foreach ($this->queuedHandOvers() as $handOver) {
            $lookup($handOver);
        }
    }

    // The application's queue, because the judge transition of the application's workflow queues the publication.
    /**
     * @return list<PublishVerdict>
     */
    private function publicationsOf(string $roundId): array
    {
        $queue = self::getContainer()->get('messenger.transport.async');
        assert($queue instanceof InMemoryTransport);
        $sent = array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $queue->getSent());

        return array_values(array_filter($sent, static fn (object $message): bool => $message instanceof PublishVerdict && $roundId === $message->roundId));
    }

    private function mirror(): RoundStatusMirror
    {
        return new RoundStatusMirror($this->fixture->latestStatus(), $this->locks, new NullLogger(), $this->labels);
    }

    private function recognizer(): ChangesHandedToIntakt
    {
        $commands = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $commands);

        return new ChangesHandedToIntakt($this->fixture->ledger(), new WatcherLedger($this->fixture->ledger()), self::createStub(ChangeAuthorship::class), $this->fixture->log, $commands);
    }

    /**
     * @return list<PublishHandedOverChange>
     */
    private function queuedHandOvers(): array
    {
        $queue = self::getContainer()->get('messenger.transport.async');
        assert($queue instanceof InMemoryTransport);
        $sent = array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $queue->getSent());

        return array_values(array_filter($sent, static fn (object $message): bool => $message instanceof PublishHandedOverChange));
    }

    private function approvedComment(string $roundId): string
    {
        return self::HEADING."\n\n```json\n".'{"verdict":"approve","head":"'.SampleIdentity::HEAD.'","summary":"2 of 2 Code reviewers approve; findings to act on: 0.","findings":[],"reviewers":[{"lane":"code","tier":"standard","verdict":"approve","highest":null},{"lane":"code","tier":"standard","verdict":"approve","highest":null}]}'."\n```\n\n".$this->marker($roundId);
    }

    /**
     * @return non-empty-string
     */
    private function askMarker(int $part): string
    {
        return '<!-- intakt-owner-ask: '.SampleIdentity::HEAD.' part '.$part.' -->';
    }

    // Through DQL, so the update reaches the round's row on every database the persistence group runs on.
    /**
     * @param array<string, mixed> $values
     */
    private function publicationColumns(string $roundId, string $assignments, array $values = []): void
    {
        $update = $this->fixture->entities->createQuery('UPDATE '.ReviewRound::class.' r SET '.$assignments.' WHERE r.id = :id')->setParameter('id', Uuid::fromString($roundId), UuidType::NAME);
        foreach ($values as $name => $value) {
            $update->setParameter($name, $value);
        }

        self::assertSame(1, $update->execute());
    }

    private function verdicts(): VerdictForTheLoop
    {
        $ledger = new RoundLedgerReading($this->fixture->ledger(), $this->fixture->ledgerPayloads(), new ConfiguredPrices([]));

        return new VerdictForTheLoop(new StoredVerdicts(self::getContainer()->get('serializer.stored')), $this->fixture->findingStore(), $ledger, new ChangeDecision());
    }

    private function approval(Finding ...$findings): Verdict
    {
        return new Verdict(Decision::Approve, array_values($findings), [], []);
    }

    private function loopReadingOfTheComment(): LoopVerdict
    {
        return new LoopReviewReader()->read('intakt', SampleIdentity::HEAD, [new PullRequestComment('intakt', SampleIdentity::HEAD, $this->commentBody())])->reviews[0]->verdict;
    }

    private function placed(string $id, Severity $severity, string $text): Finding
    {
        return new Finding($id, $severity, 'src/Thing.php', 3, null, $text, FixableBy::Builder, false, null, null);
    }

    private function changes(Finding ...$findings): Verdict
    {
        return new Verdict(Decision::Changes, array_values($findings), [], []);
    }

    private function commentBody(): string
    {
        $body = $this->github->writes[0][1]['body'] ?? null;

        return is_string($body) ? $body : self::fail('No comment was posted.');
    }

    /**
     * @return array{findings: list<mixed>, reviewers: list<mixed>}
     */
    private function verdictBlock(): array
    {
        preg_match('/^```json\n(.+)\n```$/m', $this->commentBody(), $match);
        $block = json_decode($match[1] ?? self::fail('The comment holds no verdict block.'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($block);
        self::assertIsList($block['findings'] ?? null);
        self::assertIsList($block['reviewers'] ?? null);

        return ['findings' => $block['findings'], 'reviewers' => $block['reviewers']];
    }

    private function unplaced(string $id, Severity $severity, string $text): Finding
    {
        return new Finding($id, $severity, null, null, null, $text, FixableBy::Builder, false, null, null);
    }

    // RecordingBus.php is a file of the fixture's checkout, so the declaration check refutes the claim.
    private function refutedByTheHead(string $id): Finding
    {
        return new Finding($id, Severity::P1, 'src/Thing.php', 3, null, 'The file `RecordingBus.php` does not exist.', FixableBy::Builder, false, null, null, search_target: new SearchTarget(SearchTargetKind::File, 'RecordingBus.php'));
    }

    /**
     * @param array<string, Verdict> $verdicts
     */
    private function publishRoundDeferringEveryP3On(array $verdicts): string
    {
        $roundId = $this->reviewedRound(self::PULL, $verdicts);
        foreach ($this->fixture->judgings() as $judging) {
            $this->fixture->judge(new DeferringVerdictStep(new VerdictPerRole($verdicts)))($judging);
        }

        foreach ($this->publicationsOf($roundId) as $publication) {
            $this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']))($publication);
        }

        return $roundId;
    }

    /**
     * @return array<string, mixed>
     */
    private function pullAt(string $head): array
    {
        return ['title' => 'Add the thing', 'body' => 'Adds the thing.', 'head' => ['sha' => $head]];
    }

    // The first reviewer approves and the second asks for one P2 that cites a requirement, so the goalpost rule keeps it a P2 on a later head.
    /**
     * @return array<string, Verdict>
     */
    private function split(string $p2): array
    {
        return ['Look at part 2.' => $this->changes(new Finding('N1', Severity::P2, 'src/Thing.php', 3, null, $p2, FixableBy::Developer, false, 'The task asks for the discount.', null))->provedBy(ApprovalProof::CheckoutRead)];
    }

    private function openP2Section(string ...$lines): string
    {
        return implode("\n", ['<!-- intakt-open-findings -->', '**Open P2 findings** (head cccccccccccc)', '', 'The Code reviewers approved this head on a split vote: one of them asked for changes with only these P2 findings, so they are still open.', '', ...$lines, '<!-- /intakt-open-findings -->']);
    }

    // A second reviewed head, because only there does a split vote approve; its dissent is the owner's P2.
    private function splitApprovalLeavingAnOwnerP2Open(): string
    {
        $this->github->pull = $this->pullAt(SampleIdentity::NEW_HEAD);
        $this->publishedRoundAt(SampleIdentity::HEAD, $this->split('The total ignores the discount.'));

        return $this->publishedRoundAt(SampleIdentity::NEW_HEAD, ['Look at part 2.' => $this->changes($this->forTheOwner(Severity::P2))->provedBy(ApprovalProof::CheckoutRead)]);
    }

    private function forTheOwner(Severity $severity): Finding
    {
        return new Finding('O1', $severity, 'src/Thing.php', 3, null, 'The dependency policy requires owner approval.', FixableBy::Owner, false, 'The task asks for the discount.', null);
    }

    /**
     * @return array{?HeadStatus, ?OwnerFindings}
     */
    private function recordedPublication(string $roundId): array
    {
        return [$this->fixture->transactions()->latestPublicationOf('alpha', self::PULL)['published'] ?? null, $this->fixture->transactions()->stored($roundId)->publishedOwnerFindings()];
    }

    // Emptied first, because that is how the release before leaves the row, and recovered by the service the upgrade's command runs, so the row reads what an upgraded install reads.
    private function upgrade(string $roundId): void
    {
        $this->forgetOwnerFindings($roundId);

        self::assertSame(1, $this->recovery()->recover());
    }

    // Both columns emptied, because that is how a round published before migration Version20261213100000 holds them.
    private function forgetOwnerFindings(string $roundId): void
    {
        $this->publicationColumns($roundId, 'r.publication.ownerFindings = NULL, r.publication.ownerFindingsAt = NULL');
    }

    // Under the change's publication lock, because that is how a publication on the way looks to every other writer of the change.
    private function refusedWhilePublishing(Closure $work): ?PublicationBusy
    {
        $lock = new ChangePublications($this->locks)->tryToHold('alpha', self::PULL) ?? self::fail('The publication lock was held already.');

        try {
            $work();

            return null;
        } catch (PublicationBusy $busy) {
            return $busy;
        } finally {
            $lock->release();
        }
    }

    // In the columns alone, because the release before the owner_findings_published line stored a publication without one.
    private function publishedWithoutALedgerLine(string $change, string $ownerFindings): string
    {
        $roundId = $this->judgedRound($change, []);
        $this->publicationColumns(
            $roundId,
            'r.publication.at = :mark, r.publication.status = :status, r.publication.statusAt = :at, r.publication.ownerFindings = :ownerFindings, r.publication.ownerFindingsAt = :at',
            ['mark' => new DateTimeImmutable('1970-01-01 00:00:00'), 'status' => HeadStatus::Success, 'at' => new DateTimeImmutable('2026-10-30 12:00:00'), 'ownerFindings' => OwnerFindings::from($ownerFindings)],
        );

        return $roundId;
    }

    /**
     * @return list<?string>
     */
    private function roundsWithAnOwnerFindingsLine(): array
    {
        return array_map(static fn (RecordedEvent $line): ?string => PayloadFields::of($line)->text('round'), iterator_to_array($this->fixture->ledger()->readOfKind(LedgerEventKind::OwnerFindingsPublished), false));
    }

    private function recovery(): OwnerFindingsRecovery
    {
        return new OwnerFindingsRecovery($this->fixture->transactions(), $this->verdicts(), new ChangePublications($this->locks), $this->fixture->recordingLedger());
    }

    // Line 253 of an untouched page calls both versions pinned, because the regression needs a line only the head holds.
    /**
     * @param list<DecidedFinding> $marks
     */
    private function publishRoundAboutThePinnedVersions(Decision $second, array $marks): void
    {
        $this->checkout = new TemporaryRepository();
        $this->checkout->commitFile('docs/architecture/review-job.md', str_repeat("Text.\n", 252)."Both versions are pinned.\n");
        $this->checkout->commitFile('images/review/Dockerfile', "ARG CLI_VERSION=latest\n");
        $this->fixture = new RoundFixture(self::getContainer(), new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']), $this->checkout->path);
        $stale = new Finding('N1', Severity::P2, 'docs/architecture/review-job.md', 253, null, '`Both versions are pinned` is false now: the change installs the latest one.', FixableBy::Developer, false, 'The docs describe what the code does.', null);
        $asks = new Verdict(Decision::Changes, [$stale], [], [])->provedBy(ApprovalProof::CheckoutRead);
        $seconds = [Decision::Changes->value => $asks, Decision::Approve->value => new Verdict(Decision::Approve, [], [], [])->provedBy(ApprovalProof::CheckoutRead), Decision::Blocked->value => $asks];
        $vendor = new VerdictPerRole(['Look at part 1.' => $asks, 'Look at part 2.' => $seconds[$second->value]]);
        $roundId = $this->fixture->startWithDiffAtHead(self::PULL, SampleIdentity::HEAD, "diff --git a/images/review/Dockerfile b/images/review/Dockerfile\n--- a/images/review/Dockerfile\n+++ b/images/review/Dockerfile\n@@ -1 +1 @@\n-ARG CLI_VERSION=2.0.0\n+ARG CLI_VERSION=latest\n");
        array_map(fn (object $message) => $this->fixture->deliver($message, $vendor), $this->fixture->bus->messages);
        array_map($this->fixture->judge(new ScriptedDecision(new VerdictStepCall($marks))), $this->fixture->judgings());
        array_map($this->handler(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop'])), $this->publicationsOf($roundId));
    }
}
