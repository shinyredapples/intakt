<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\HandleMissedCiStart;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Contract\HeadWait;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\LookedHead;
use Intakt\Core\Lanes\Domain\MissedCiStart;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneChoice;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\HandleMissedCiStart\HandleMissedCiStart;
use Intakt\Core\Lanes\UseCase\HandleMissedCiStart\NoRunsLook;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\SendBackRedCi;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiRuns;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoBlockerDetection;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoMainConflicts;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoMainToHold;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoTransientRetries;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\UncountedFailedJobs;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

#[Group('persistence')]
#[CoversClass(HandleMissedCiStart::class)]
#[CoversClass(NoRunsLook::class)]
#[CoversClass(MissedCiStart::class)]
#[CoversClass(ReviewLaneHeads::class)]
#[UsesClass(LookAtQueuedHead::class)]
#[UsesClass(SendBackRedCi::class)]
#[UsesClass(HeadLook::class)]
#[UsesClass(CiState::class)]
#[UsesClass(GitHubCiRuns::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(HeadWait::class)]
#[UsesClass(LookedHead::class)]
#[UsesClass(ReviewLaneChoice::class)]
final class HandleMissedCiStartTest extends KernelTestCase
{
    // The recorded GitHub answers' head, because the mapping keeps only the runs of the head it was asked about.
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string CHANGE = 'https://github.com/acme/widgets/pull/7';
    private const array READ_AND_NUDGED = ['read alpha '.self::CHANGE, 'nudge alpha '.self::CHANGE];

    private MockClock $clock;
    private RecordedPullRequest $pull;
    private InMemoryLedger $ledger;

    public function testAHeadWithoutRunsForLessThanTenMinutesIsNeitherReadNorNudged(): void
    {
        $this->queue();
        $this->lookAt('runs_none.json');
        $this->clock->sleep(599);

        $this->lookAt('runs_none.json');

        self::assertSame([[], '10:00:00', null], [$this->pull->calls, $this->queued()->noRunsSince?->format('H:i:s'), $this->queued()->ciNudgedAt]);
    }

    public function testAHeadWithoutRunsForTenMinutesHasItsPullRequestReadOnceAndIsNudgedOnce(): void
    {
        $this->queue();
        $this->lookAt('runs_none.json');
        $this->clock->sleep(600);

        $this->lookAt('runs_none.json');

        self::assertSame([self::READ_AND_NUDGED, '10:10:00', 0], [$this->pull->calls, $this->queued()->ciNudgedAt?->format('H:i:s'), $this->ledger->count()]);
    }

    public function testALaterLookAfterTheNudgeNeitherReadsNorNudgesAgain(): void
    {
        $this->nudgedTenMinutesIn();
        $this->clock->sleep(599);

        $this->lookAt('runs_none.json');

        self::assertSame([self::READ_AND_NUDGED, 0], [$this->pull->calls, $this->ledger->count()]);
    }

    public function testAHeadStillWithoutRunsTenMinutesAfterTheNudgeIsHandedOverOnce(): void
    {
        $this->nudgedTenMinutesIn();
        $this->clock->sleep(600);
        $stale = $this->queued();

        $this->lookAt('runs_none.json');
        $this->lookAtThe($stale, 'runs_none.json');

        self::assertSame([LedgerEventKind::CiStartHandedOver], $this->ledger->kinds());
        self::assertSame([['project' => 'alpha', 'change' => self::CHANGE, 'head' => self::HEAD, 'cause' => HandleMissedCiStart::NOTHING_STARTED]], $this->ledger->payloads());
        self::assertSame([self::READ_AND_NUDGED, '10:20:00', [], []], [$this->pull->calls, $this->queued()->handedOverAt?->format('H:i:s'), $this->heads()->due($this->clock->now()), $this->heads()->waits()]);
    }

    public function testAHeadWhoseCiStartedAfterTheNudgeIsNeitherHandedOverNorNudgedAgain(): void
    {
        $this->nudgedTenMinutesIn();
        $this->clock->sleep(20 * 60);

        $look = $this->lookAt('runs_in_progress.json');

        self::assertSame([HeadLook::Pending, self::READ_AND_NUDGED, 0, null], [$look, $this->pull->calls, $this->ledger->count(), $this->queued()->handedOverAt]);
        self::assertCount(1, $this->heads()->due($this->clock->now()));
    }

    #[TestWith([BranchChangeState::Merged, 'merged'])]
    #[TestWith([BranchChangeState::ClosedUnmerged, 'closed-unmerged'])]
    public function testAHeadWhosePullRequestIsClosedOrMergedLeavesTheQueueForTheMaintainerWithoutANudge(BranchChangeState $state, string $cause): void
    {
        $this->pull->state = $state;
        $this->queue();
        $this->lookAt('runs_none.json');
        $this->clock->sleep(600);

        $this->lookAt('runs_none.json');

        self::assertSame([['read alpha '.self::CHANGE], [$cause], []], [$this->pull->calls, array_column($this->ledger->payloads(), 'cause'), $this->heads()->due($this->clock->now())]);
    }

    public function testAPullRequestThatCannotBeReadIsNeitherNudgedNorHandedOverAndIsReadAgainOnTheNextLook(): void
    {
        $this->queue();
        $this->lookAt('runs_none.json');
        $this->clock->sleep(600);
        $this->pull->readFails = true;
        $this->lookAt('runs_none.json');
        $unread = $this->queued()->ciNudgedAt;
        $this->pull->readFails = false;
        $this->clock->sleep(60);

        $this->lookAt('runs_none.json');

        self::assertSame([null, ['read alpha '.self::CHANGE, ...self::READ_AND_NUDGED], 0], [$unread, $this->pull->calls, $this->ledger->count()]);
    }

    public function testAFailedNudgeStillCountsAsTheOneNudgeAndTheHeadIsHandedOverOnItsTime(): void
    {
        $this->pull->nudgeFails = true;
        $this->nudgedTenMinutesIn();
        $this->clock->sleep(600);

        $this->lookAt('runs_none.json');

        self::assertSame([self::READ_AND_NUDGED, [LedgerEventKind::CiStartHandedOver]], [$this->pull->calls, $this->ledger->kinds()]);
    }

    public function testAHandOverTheLedgerRefusesStaysQueuedAndIsHandedOverOnTheNextLook(): void
    {
        $this->nudgedTenMinutesIn();
        $this->clock->sleep(600);
        $this->ledger = new InMemoryLedger(0);
        $this->lookAt('runs_none.json');
        $refused = $this->queued()->handedOverAt;
        $this->ledger = new InMemoryLedger();
        $this->clock->sleep(60);

        $this->lookAt('runs_none.json');

        self::assertSame([null, [LedgerEventKind::CiStartHandedOver], '10:21:00'], [$refused, $this->ledger->kinds(), $this->queued()->handedOverAt?->format('H:i:s')]);
    }

    public function testAMergedPullRequestWhoseHandOverTheLedgerRefusedIsHandedOverAsMergedOnTheNextLook(): void
    {
        $this->pull->state = BranchChangeState::Merged;
        $this->queue();
        $this->lookAt('runs_none.json');
        $this->clock->sleep(600);
        $this->ledger = new InMemoryLedger(0);
        $this->lookAt('runs_none.json');
        $this->ledger = new InMemoryLedger();
        $this->clock->sleep(60);

        $this->lookAt('runs_none.json');

        self::assertSame([['merged'], '10:11:00'], [array_column($this->ledger->payloads(), 'cause'), $this->queued()->handedOverAt?->format('H:i:s')]);
    }

    public function testAHandOverCutOffBeforeItsRecordLeavesTheHeadDue(): void
    {
        $this->nudgedTenMinutesIn();
        $this->clock->sleep(600);
        $head = $this->queued();
        $number = $this->heads()->startLook($head);
        self::assertIsInt($number);
        $interrupted = new RuntimeException('Interrupted before the ledger insert.');
        $ledger = self::createStub(Ledger::class);
        $ledger->method('append')->willThrowException($interrupted);

        try {
            new HandleMissedCiStart($this->pull, $this->heads(), $ledger, new NullLogger())(new NoRunsLook($head, $number, $this->clock->now()));
            self::fail('The interruption was swallowed.');
        } catch (RuntimeException $failure) {
            self::assertSame($interrupted, $failure);
        }

        self::assertSame([null, 1], [$this->queued()->handedOverAt, count($this->heads()->due($this->clock->now()))]);
    }

    public function testAMergedHandOverCutOffBeforeItsRecordIsHandedOverAsMergedOnTheNextLook(): void
    {
        $this->pull->state = BranchChangeState::Merged;
        $this->queue();
        $this->lookAt('runs_none.json');
        $this->clock->sleep(600);
        $head = $this->queued();
        $number = $this->heads()->startLook($head);
        self::assertIsInt($number);
        $ledger = self::createStub(Ledger::class);
        $ledger->method('append')->willThrowException(new RuntimeException('Interrupted before the ledger insert.'));

        try {
            new HandleMissedCiStart($this->pull, $this->heads(), $ledger, new NullLogger())(new NoRunsLook($head, $number, $this->clock->now()));
            self::fail('The interruption was swallowed.');
        } catch (RuntimeException) {
            $cutOff = $this->queued()->ciNudgedAt;
        }

        $this->clock->sleep(60);
        $this->lookAt('runs_none.json');

        self::assertSame([null, ['merged'], '10:11:00'], [$cutOff, array_column($this->ledger->payloads(), 'cause'), $this->queued()->handedOverAt?->format('H:i:s')]);
    }

    // The newer look runs whole inside the older look's read of the pull request, after the older look claimed the read, because that is the order in which the older look could close and reopen a pull request whose run the newer look saw.
    public function testAnOlderLookDoesNotNudgeWhenALaterLookFoundPendingWhileItReadThePullRequest(): void
    {
        $this->queue();
        $this->lookAt('runs_none.json');
        $this->clock->sleep(600);
        $read = $this->queued();
        $this->pull->duringRead = function () use ($read): void {
            $this->lookAtThe($read, 'runs_in_progress.json');
        };

        $look = $this->lookAtThe($read, 'runs_none.json');

        self::assertSame([HeadLook::NoRuns, ['read alpha '.self::CHANGE], null, 0], [$look, $this->pull->calls, $this->queued()->ciNudgedAt, $this->ledger->count()]);
    }

    // An earlier look already found CI pending, so the newer pending look inside the older look's read leaves pending_since as it was, and only the look number it stores tells the older look that a run was seen.
    public function testAnOlderLookDoesNotNudgeWhenALaterLookFoundPendingAgainWhileItReadThePullRequest(): void
    {
        $this->queue();
        $this->lookAt('runs_in_progress.json');
        $this->lookAt('runs_none.json');
        $this->clock->sleep(600);
        $read = $this->queued();
        $this->pull->duringRead = function () use ($read): void {
            $this->lookAtThe($read, 'runs_in_progress.json');
        };

        $look = $this->lookAtThe($read, 'runs_none.json');

        self::assertSame([HeadLook::NoRuns, ['read alpha '.self::CHANGE], null, 0, '10:00:00'], [$look, $this->pull->calls, $this->queued()->ciNudgedAt, $this->ledger->count(), $this->queued()->pendingSince?->format('H:i:s')]);
    }

    public function testAPullRequestUnreadForThirtyMinutesWithoutRunsIsHandedOverAsUnread(): void
    {
        $this->queue();
        $this->lookAt('runs_none.json');
        $this->pull->readFails = true;
        $this->clock->sleep(600);
        $this->lookAt('runs_none.json');
        $this->clock->sleep(1200);

        $this->lookAt('runs_none.json');

        self::assertSame([[HandleMissedCiStart::UNREAD], [], []], [array_column($this->ledger->payloads(), 'cause'), $this->heads()->due($this->clock->now()), array_filter($this->pull->calls, static fn (string $call): bool => str_starts_with($call, 'nudge'))]);
    }

    public function testAHandOverCommitsWithItsRecordInTheInstallsLedger(): void
    {
        $this->nudgedTenMinutesIn();
        $this->clock->sleep(600);
        $head = $this->queued();
        $number = $this->heads()->startLook($head);
        self::assertIsInt($number);
        $ledger = self::getContainer()->get(Ledger::class);

        new HandleMissedCiStart($this->pull, $this->heads(), $ledger, new NullLogger())(new NoRunsLook($head, $number, $this->clock->now()));

        self::assertSame(['10:20:00', false], [$this->queued()->handedOverAt?->format('H:i:s'), $this->manager()->getConnection()->isTransactionActive()]);
        self::assertNotNull($ledger->newestOfKind(LedgerEventKind::CiStartHandedOver));
    }

    public function testAPullRequestUnreadForJustUnderThirtyMinutesWithoutRunsIsReadAgainAndNotHandedOver(): void
    {
        $this->queue();
        $this->lookAt('runs_none.json');
        $this->pull->readFails = true;
        $this->clock->sleep(1799);

        $this->lookAt('runs_none.json');

        self::assertSame([0, null, 1], [$this->ledger->count(), $this->queued()->ciNudgedAt, count($this->heads()->due($this->clock->now()))]);
    }

    // The newer look runs whole inside the older look's read, because that is the order in which the older look could close and reopen a pull request whose run the newer look saw.
    public function testAnOlderLookThatFoundNoRunsNeitherReadsNorNudgesAfterALaterLookFoundPending(): void
    {
        $this->queue();
        $this->lookAt('runs_none.json');
        $this->clock->sleep(600);
        $read = $this->queued();
        $newer = $this->looking($this->recorded('runs_in_progress.json'));
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(function () use ($newer, $read): CiState {
            $newer($read);

            return $this->recorded('runs_none.json')->ciStateOf('alpha', new CommitId(self::HEAD));
        });

        $look = $this->looking($forge)($read);

        self::assertSame([HeadLook::NoRuns, [], null], [$look, $this->pull->calls, $this->queued()->ciNudgedAt]);
    }

    public function testAHeadHandedOverAfterTheAdmissionReadItIsNotChosenForReview(): void
    {
        $this->nudgedTenMinutesIn();
        $read = $this->queued();
        $this->clock->sleep(600);
        $this->lookAt('runs_none.json');

        $taken = $this->heads()->chooseAllForReview(new ReviewLaneChoice([new LookedHead($read, HeadLook::Pending)], [], []), $this->clock->now());

        self::assertSame([[], '10:20:00'], [$taken, $this->queued()->handedOverAt?->format('H:i:s')]);
    }

    public function testAHeadHandedOverAfterAReviewReadItIsNotTakenAlone(): void
    {
        $this->nudgedTenMinutesIn();
        $read = $this->queued();
        $this->clock->sleep(600);
        $this->lookAt('runs_none.json');

        self::assertFalse($this->heads()->takeForReview($read));
    }

    // Both turns read the entry before either wrote, because that is the order in which both would read and nudge.
    public function testOfTwoTurnsThatBothFoundNoRunsOnlyOneReadsAndNudges(): void
    {
        $this->queue();
        $this->lookAt('runs_none.json');
        $this->clock->sleep(600);
        $read = $this->queued();

        $this->lookAtThe($read, 'runs_none.json');
        $this->lookAtThe($read, 'runs_none.json');

        self::assertSame(self::READ_AND_NUDGED, $this->pull->calls);
    }

    // The newer look runs whole inside the older look's read, because that is the order in which the older look could hand over a head whose run the newer look saw start.
    public function testAnOlderLookThatFoundNoRunsDoesNotHandOverAHeadALaterLookFoundPending(): void
    {
        $this->nudgedTenMinutesIn();
        $this->clock->sleep(600);
        $read = $this->queued();
        $newer = $this->looking($this->recorded('runs_in_progress.json'));
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(function () use ($newer, $read): CiState {
            $newer($read);

            return $this->recorded('runs_none.json')->ciStateOf('alpha', new CommitId(self::HEAD));
        });

        $look = $this->looking($forge)($read);

        self::assertSame([HeadLook::NoRuns, 0, null], [$look, $this->ledger->count(), $this->queued()->handedOverAt]);
    }

    // The turn claimed the read and died before the forge answered, because that is the claim no finally gives back.
    public function testATurnThatDiedWhileReadingIsNotTakenForANudgeAndTheReadIsTakenAgainOnceItsClaimLapsed(): void
    {
        $this->queue();
        $this->lookAt('runs_none.json');
        $this->clock->sleep(600);
        $died = $this->queued();
        $number = $this->heads()->startLook($died);
        self::assertIsInt($number);
        self::assertTrue($this->heads()->claimRead($died, $number, $this->clock->now()));
        $this->clock->sleep(599);
        $this->lookAt('runs_none.json');
        $held = $this->pull->calls;
        $this->clock->sleep(1);

        $this->lookAt('runs_none.json');
        $this->clock->sleep(599);
        $this->lookAt('runs_none.json');

        self::assertSame([[], self::READ_AND_NUDGED, '10:20:00', 0], [$held, $this->pull->calls, $this->queued()->ciNudgedAt?->format('H:i:s'), $this->ledger->count()]);
    }

    // The newer look runs whole inside the older look's read, after the older look claimed it, because that is the order in which the newer look could take the older look's read away.
    public function testAnOlderLookStillNudgesWhenALaterLookAlsoFoundNoRunsWhileItReadThePullRequest(): void
    {
        $this->queue();
        $this->lookAt('runs_none.json');
        $this->clock->sleep(600);
        $read = $this->queued();
        $this->pull->duringRead = function () use ($read): void {
            $this->lookAtThe($read, 'runs_none.json');
        };

        $this->lookAtThe($read, 'runs_none.json');
        $this->clock->sleep(60);
        $this->lookAt('runs_none.json');

        self::assertSame([self::READ_AND_NUDGED, '10:10:00'], [$this->pull->calls, $this->queued()->ciNudgedAt?->format('H:i:s')]);
    }

    // The stale entry was read before the hand-over, because a turn holding it could otherwise hand the returned head over again from its old nudge time.
    public function testAnEntryReadBeforeTheHandOverDoesNotHandTheReturnedHeadOverAgain(): void
    {
        $this->nudgedTenMinutesIn();
        $this->clock->sleep(600);
        $stale = $this->queued();
        $this->lookAt('runs_none.json');
        $this->heads()->returnHandedOver('alpha', new ChangeId(self::CHANGE), $this->clock->now());

        $look = $this->lookAtThe($stale, 'runs_none.json');

        self::assertSame([HeadLook::NoRuns, null, 1], [$look, $this->queued()->handedOverAt, $this->ledger->count()]);
    }

    // The stale entry was read before the hand-over and its read claim lapsed, because a turn holding it could otherwise read and nudge a pull request reopened after it was handed over.
    public function testAnEntryReadBeforeTheHandOverNeitherReadsNorNudgesThePullRequestOnceItReopens(): void
    {
        $this->queue();
        $this->lookAt('runs_none.json');
        $this->clock->sleep(600);
        $stale = $this->queued();
        $this->pull->state = BranchChangeState::ClosedUnmerged;
        $this->lookAt('runs_none.json');
        $this->clock->sleep(MissedCiStart::READ_CLAIM_LAPSES_AFTER_SECONDS + 1);
        $this->pull->state = BranchChangeState::Open;

        $this->lookAtThe($stale, 'runs_none.json');

        self::assertSame([['read alpha '.self::CHANGE], ['closed-unmerged']], [$this->pull->calls, array_column($this->ledger->payloads(), 'cause')]);
        self::assertNotNull($this->queued()->handedOverAt);
    }

    public function testANewHeadForAHandedOverChangeIsQueuedAfreshWithoutItsMissedStartTimes(): void
    {
        $this->nudgedTenMinutesIn();
        $this->clock->sleep(600);
        $this->lookAt('runs_none.json');

        $this->heads()->queue(new PushedHead('alpha', new ChangeId(self::CHANGE), new CommitId(str_repeat('2', 40))), $this->clock->now());

        $queued = $this->queued();
        self::assertSame([null, null, null], [$queued->noRunsSince, $queued->ciNudgedAt, $queued->handedOverAt]);
        self::assertCount(1, $this->heads()->due($this->clock->now()));
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->clock = new MockClock('2026-12-07 10:00:00 UTC');
        $this->pull = new RecordedPullRequest();
        $this->ledger = new InMemoryLedger();
    }

    private function queue(): void
    {
        $this->heads()->queue(new PushedHead('alpha', new ChangeId(self::CHANGE), new CommitId(self::HEAD)), $this->clock->now());
    }

    private function lookAt(string $runs): HeadLook
    {
        return $this->lookAtThe($this->queued(), $runs);
    }

    private function queued(): ReviewLaneHead
    {
        $queued = $this->heads()->queued('alpha', new ChangeId(self::CHANGE));
        self::assertInstanceOf(ReviewLaneHead::class, $queued);

        return $queued;
    }

    private function nudgedTenMinutesIn(): void
    {
        $this->queue();
        $this->lookAt('runs_none.json');
        $this->clock->sleep(600);
        $this->lookAt('runs_none.json');
    }

    private function lookAtThe(ReviewLaneHead $read, string $runs): HeadLook
    {
        return $this->looking($this->recorded($runs))($read);
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads($this->manager());
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    // Replays what GitHub answered through the real mapping, so the fold sees the runs a live read would give.
    private function recorded(string $runs): HeadChecks
    {
        $head = new CommitId(self::HEAD);
        $answers = ['workflow_runs' => $this->fixture($runs), 'check_suites' => $this->fixture('suites_none.json')];
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturn(new CiState($head, new GitHubCiRuns(new GitHubMoments(), new MockClock('2026-11-25 10:00:00 UTC'))->ofHead(new RepositoryAddress('acme', 'widgets'), $head, $answers)));

        return $forge;
    }

    /**
     * @return array<mixed>
     */
    private function fixture(string $name): array
    {
        $content = file_get_contents(dirname(__DIR__, 4).'/Plugin/GitHubForge/Fixtures/'.$name);
        self::assertIsString($content);
        $answer = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        return $answer;
    }

    private function looking(HeadChecks $forge): LookAtQueuedHead
    {
        return new LookAtQueuedHead($forge, $this->heads(), $this->clock, new NullLogger(), new HandleMissedCiStart($this->pull, $this->heads(), $this->ledger, new NullLogger()), new SendBackRedCi(new UncountedFailedJobs(), $this->heads(), $this->ledger, self::createStub(ChangeRequests::class), self::createStub(PublicationHolds::class), StoredSerializerFactory::create(), new NullLogger(), NoTransientRetries::create($this->manager()), NoMainToHold::create()), self::createStub(ChangeHeads::class), NoBlockerDetection::create(), NoBlockerDetection::holding(), NoMainConflicts::create($this->heads()));
    }
}
