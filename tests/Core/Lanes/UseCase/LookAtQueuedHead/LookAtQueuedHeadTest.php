<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Contract\HeadWait;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\MissedCiStart;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewCap;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ReviewCapAdmission;
use Intakt\Core\Lanes\UseCase\HandleMissedCiStart\HandleMissedCiStart;
use Intakt\Core\Lanes\UseCase\HandleMissedCiStart\NoRunsLook;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\SendBackRedCi;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiRuns;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Lanes\UseCase\HandleMissedCiStart\RecordedPullRequest;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

#[Group('persistence')]
#[CoversClass(LookAtQueuedHead::class)]
#[UsesClass(SendBackRedCi::class)]
#[CoversClass(HeadLook::class)]
#[CoversClass(CiState::class)]
#[UsesClass(GitHubCiRuns::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(HeadWait::class)]
#[UsesClass(ReviewCapAdmission::class)]
#[UsesClass(ReviewCap::class)]
#[UsesClass(HandleMissedCiStart::class)]
#[UsesClass(NoRunsLook::class)]
#[UsesClass(MissedCiStart::class)]
final class LookAtQueuedHeadTest extends KernelTestCase
{
    // The recorded GitHub answers' head, because the mapping keeps only the runs of the head it was asked about.
    private const string HEAD = '1111111111111111111111111111111111111111';

    private MockClock $clock;

    public function testAPendingHeadStaysInItsQueueWithItsLookAgainTimeAndHoldsNothing(): void
    {
        $this->queue();
        $this->clock->sleep(60);

        $look = $this->lookWith($this->recorded('runs_in_progress.json'))($this->queued());

        $queued = $this->queued();
        self::assertSame([HeadLook::Pending, '10:00:00', '10:01:00'], [$look, $queued->lookAgainAt->format('H:i:s'), $queued->pendingSince?->format('H:i:s')]);
        self::assertSame([0, 0], [$this->rowsIn('build_slot'), $this->rowsIn('lane_task')], 'A pending head takes no slot and starts no lane task.');
        self::assertTrue($this->heads()->takeForReview($queued), 'The pending head is still queued, not taken.');
    }

    public function testAQueuedRunCountsAsPending(): void
    {
        $this->queue();

        self::assertSame(HeadLook::Pending, $this->lookWith($this->answering(CiRunState::Queued))($this->queued()));
    }

    public function testAnUnreplacedCancelledRunFailsTheHeadAsTheWatcherMakesItRed(): void
    {
        $this->queue();

        $look = $this->lookWith($this->recorded('runs_cancelled.json'))($this->queued());

        self::assertSame([HeadLook::Failed, null], [$look, $this->queued()->pendingSince]);
    }

    public function testAQueuedRunThatANewerGreenRunOfTheSameOriginReplacedHoldsTheHeadNoLonger(): void
    {
        $this->queue();

        $look = $this->lookWith($this->recorded('runs_queued_and_newer_green.json'))($this->queued());

        self::assertSame([HeadLook::Finished, null], [$look, $this->queued()->pendingSince]);
    }

    public function testAHeadWithoutRunsKeepsItsLookAgainTimeAndGetsNoPendingSinceAlsoThirtyMinutesLater(): void
    {
        $this->queue();
        $look = $this->lookWith($this->answering())($this->queued());
        $this->clock->sleep(30 * 60);

        $later = $this->lookWith($this->answering())($this->queued());

        $queued = $this->queued();
        self::assertSame([HeadLook::NoRuns, HeadLook::NoRuns, '10:00:00', null], [$look, $later, $queued->lookAgainAt->format('H:i:s'), $queued->pendingSince]);
    }

    // Both turns read the row before either wrote, because that is the order in which a failed read could clear the other turn's pending read.
    public function testAFailedCiReadKeepsThePendingSinceAnotherTurnRecorded(): void
    {
        $this->queue();
        $readByA = $this->queued();
        $readByB = $this->queued();
        $this->lookWith($this->answering(CiRunState::Unfinished))($readByA);
        $this->clock->sleep(60);

        $look = $this->lookWith($this->failing())($readByB);

        $queued = $this->queued();
        self::assertSame([HeadLook::Unread, '10:00:00', '10:00:00'], [$look, $queued->pendingSince?->format('H:i:s'), $queued->lookAgainAt->format('H:i:s')]);
    }

    public function testACiReadTheForgePauseRefusedCountsAsNoReadAndLeavesTheHeadDue(): void
    {
        $this->queue();
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willThrowException(new ForgeRateLimited($this->clock->now()->modify('+30 minutes')));

        $look = $this->lookWith($forge)($this->queued());

        self::assertSame([HeadLook::Unread, '10:00:00', null], [$look, $this->queued()->lookAgainAt->format('H:i:s'), $this->queued()->pendingSince]);
    }

    public function testAFailedCiReadOfAFreshHeadLeavesPendingSinceEmpty(): void
    {
        $this->queue();

        $this->lookWith($this->failing())($this->queued());

        self::assertSame(['10:00:00', null], [$this->queued()->lookAgainAt->format('H:i:s'), $this->queued()->pendingSince]);
    }

    public function testAnAnswerAboutAnotherHeadCountsAsNoRead(): void
    {
        $this->queue();
        $other = new CiState(new CommitId('bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'), [$this->ciRun(CiRunState::Unfinished)]);
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturn($other);

        $look = $this->lookWith($forge)($this->queued());

        self::assertSame([HeadLook::Unread, null], [$look, $this->queued()->pendingSince]);
    }

    public function testAHeadWithFinishedCiKeepsItsTimes(): void
    {
        $this->queue();

        $look = $this->lookWith($this->answering(CiRunState::Succeeded))($this->queued());

        self::assertSame([HeadLook::Finished, '10:00:00', null], [$look, $this->queued()->lookAgainAt->format('H:i:s'), $this->queued()->pendingSince]);
    }

    public function testALookThatFindsCiFinishedRecordsWhenSoTheHeadWaitsForAReviewer(): void
    {
        $this->queue();

        $this->lookWith($this->answering(CiRunState::Succeeded))($this->queued());

        self::assertSame(['10:00:00', [HeadWait::ForReviewer]], [$this->queued()->ciFinishedAt?->format('H:i:s'), $this->heads()->waits()]);
    }

    public function testALookThatFindsCiPendingLeavesTheHeadWaitingForCi(): void
    {
        $this->queue();

        $this->lookWith($this->answering(CiRunState::Unfinished))($this->queued());

        self::assertSame([null, [HeadWait::ForCi]], [$this->queued()->ciFinishedAt, $this->heads()->waits()]);
    }

    public function testAFailedRunFailsTheHeadWhileAnotherStillRuns(): void
    {
        $this->queue();

        self::assertSame(HeadLook::Failed, $this->lookWith($this->answering(CiRunState::Failed, CiRunState::Unfinished))($this->queued()));
    }

    public function testALookThatFindsCiFailedLeavesTheHeadOutOfTheReviewCap(): void
    {
        $this->queue();

        $this->lookWith($this->answering(CiRunState::Failed))($this->queued());

        self::assertTrue(new ReviewCapAdmission($this->heads(), 1, new NullLogger())->isWithinTheCap());
    }

    public function testALookThatFindsCiFailedRecordsNoFinishedCiAndNoLookAgainTime(): void
    {
        $this->queue();

        $this->lookWith($this->answering(CiRunState::Succeeded, CiRunState::Failed))($this->queued());

        self::assertSame([null, null, '10:00:00', [HeadWait::ForCi]], [$this->queued()->ciFinishedAt, $this->queued()->pendingSince, $this->queued()->lookAgainAt->format('H:i:s'), $this->heads()->waits()]);
    }

    // The red run is another workflow's, because a late workflow turns a green head red just as a rerun does.
    public function testAGreenHeadWhoseLaterLookFindsRedCiLeavesTheReviewCap(): void
    {
        $this->queue();
        $green = $this->ciRun(CiRunState::Succeeded);
        $red = new CiRun(new CiRunOrigin('late', 'pull_request', new ChangeId('7')), CiRunState::Failed, $this->clock->now());
        $look = $this->lookWith($this->answeringInTurn([$green], [$green, $red]));
        $admission = new ReviewCapAdmission($this->heads(), 1, new NullLogger());
        $first = $look($this->queued());
        $refused = !$admission->isWithinTheCap();

        $second = $look($this->queued());

        self::assertSame([HeadLook::Finished, true, HeadLook::Failed, null, [HeadWait::ForCi]], [$first, $refused, $second, $this->queued()->ciFinishedAt, $this->heads()->waits()]);
        self::assertTrue($admission->isWithinTheCap());
    }

    public function testAGreenHeadWhoseLaterLookFindsARunningRerunKeepsHoldingTheReviewCap(): void
    {
        $this->queue();
        $look = $this->lookWith($this->answeringInTurn([$this->ciRun(CiRunState::Succeeded)], [$this->ciRun(CiRunState::Succeeded), $this->ciRun(CiRunState::Unfinished)]));
        $look($this->queued());

        $later = $look($this->queued());

        self::assertSame([HeadLook::Pending, '10:00:00', [HeadWait::ForReviewer]], [$later, $this->queued()->ciFinishedAt?->format('H:i:s'), $this->heads()->waits()]);
    }

    public function testAGreenHeadWhoseLaterLookFindsNoRunsKeepsHoldingTheReviewCap(): void
    {
        $this->queue();
        $look = $this->lookWith($this->answeringInTurn([$this->ciRun(CiRunState::Succeeded)], []));
        $look($this->queued());

        $later = $look($this->queued());

        self::assertSame([HeadLook::NoRuns, [HeadWait::ForReviewer]], [$later, $this->heads()->waits()]);
    }

    public function testAGreenHeadWhoseLaterCiReadFailsKeepsHoldingTheReviewCap(): void
    {
        $this->queue();
        $this->lookWith($this->answering(CiRunState::Succeeded))($this->queued());

        $later = $this->lookWith($this->failing())($this->queued());

        self::assertSame([HeadLook::Unread, [HeadWait::ForReviewer]], [$later, $this->heads()->waits()]);
    }

    public function testAHeadThatTurnedRedHoldsTheReviewCapAgainOnceALookFindsItGreen(): void
    {
        $this->queue();
        $look = $this->lookWith($this->answeringInTurn([$this->ciRun(CiRunState::Succeeded)], [$this->ciRun(CiRunState::Failed)], [$this->ciRun(CiRunState::Succeeded)]));
        $look($this->queued());
        $look($this->queued());
        $this->clock->sleep(60);

        $look($this->queued());

        self::assertSame(['10:01:00', [HeadWait::ForReviewer]], [$this->queued()->ciFinishedAt?->format('H:i:s'), $this->heads()->waits()]);
    }

    // The newer turn runs whole inside the older turn's read, because that is the order in which the older red read could erase the newer green one; the re-run keeps the red run's start time and number, as a re-run on GitHub does.
    public function testAnOlderRedReadWrittenAfterANewerGreenReRunLeavesTheHeadHoldingTheReviewCap(): void
    {
        $this->queue();
        $red = $this->ciRun(CiRunState::Failed);
        $rerun = new CiRun($red->origin, CiRunState::Succeeded, $red->startedAt, $red->number);
        $newer = $this->lookWith($this->answeringInTurn([$rerun]));
        $older = $this->lookWith($this->answeringAfter($newer, $this->queued(), [$red]));

        $look = $older($this->queued());

        self::assertSame([HeadLook::Failed, '10:00:01', [HeadWait::ForReviewer]], [$look, $this->queued()->ciFinishedAt?->format('H:i:s'), $this->heads()->waits()]);
        self::assertFalse(new ReviewCapAdmission($this->heads(), 1, new NullLogger())->isWithinTheCap());
    }

    // Another check's unchanged run is in both reads, because a newest-run order key would let it hide which read is newer.
    public function testAnOlderGreenReadWrittenAfterANewerRedReadLeavesTheHeadOutOfTheReviewCap(): void
    {
        $this->queue();
        $green = $this->ciRun(CiRunState::Succeeded);
        $other = new CiRun(new CiRunOrigin('other', 'pull_request', new ChangeId('7')), CiRunState::Succeeded, $this->clock->now());
        $red = new CiRun($green->origin, CiRunState::Failed, $green->startedAt);
        $newer = $this->lookWith($this->answeringInTurn([$red, $other]));
        $older = $this->lookWith($this->answeringAfter($newer, $this->queued(), [$green, $other]));

        $look = $older($this->queued());

        self::assertSame([HeadLook::Finished, null, [HeadWait::ForCi]], [$look, $this->queued()->ciFinishedAt, $this->heads()->waits()]);
    }

    public function testAnAcceptedGreenLookReportsTheFirstGreenMomentItSets(): void
    {
        $this->queue();

        $looked = $this->lookWith($this->answering(CiRunState::Succeeded))->lookedAt($this->queued());

        self::assertSame([HeadLook::Finished, '10:00:00', '10:00:00'], [$looked->look, $looked->firstGreenAt?->format('H:i:s'), $this->queued()->ciFinishedAt?->format('H:i:s')]);
    }

    public function testASecondGreenLookReportsNoFirstGreenAndKeepsTheFirstMoment(): void
    {
        $this->queue();
        $look = $this->lookWith($this->answering(CiRunState::Succeeded, CiRunState::Succeeded));
        $look->lookedAt($this->queued());
        $this->clock->sleep(60);

        $second = $look->lookedAt($this->queued());

        self::assertSame([HeadLook::Finished, null, '10:00:00'], [$second->look, $second->firstGreenAt, $this->queued()->ciFinishedAt?->format('H:i:s')]);
    }

    public function testAGreenLookOutrunByANewerRedLookReportsNoFirstGreen(): void
    {
        $this->queue();
        $green = $this->ciRun(CiRunState::Succeeded);
        $red = new CiRun($green->origin, CiRunState::Failed, $green->startedAt);
        $newer = $this->lookWith($this->answeringInTurn([$red]));
        $older = $this->lookWith($this->answeringAfter($newer, $this->queued(), [$green]));

        $looked = $older->lookedAt($this->queued());

        self::assertSame([HeadLook::Finished, null, null, [HeadWait::ForCi]], [$looked->look, $looked->firstGreenAt, $this->queued()->ciFinishedAt, $this->heads()->waits()]);
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->clock = new MockClock('2026-12-06 10:00:00 UTC');
    }

    private function queue(): void
    {
        $this->heads()->queue(new PushedHead('alpha', new ChangeId('7'), new CommitId(self::HEAD)), $this->clock->now());
    }

    private function answering(CiRunState ...$states): HeadChecks
    {
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturn(new CiState(new CommitId(self::HEAD), array_values(array_map($this->ciRun(...), $states))));

        return $forge;
    }

    /**
     * @param list<CiRun> ...$looks
     */
    private function answeringInTurn(array ...$looks): HeadChecks
    {
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturn(...array_map(static fn (array $runs): CiState => new CiState(new CommitId(self::HEAD), $runs), array_values($looks)));

        return $forge;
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

    private function ciRun(CiRunState $state): CiRun
    {
        $startedAt = DateTimeImmutable::createFromFormat('!Y-m-d H:i', '2026-12-06 09:59', new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $startedAt);

        return new CiRun(new CiRunOrigin('tests', 'pull_request', new ChangeId('7')), $state, $startedAt);
    }

    private function lookWith(HeadChecks $forge): LookAtQueuedHead
    {
        return new LookAtQueuedHead($forge, $this->heads(), $this->clock, new NullLogger(), new HandleMissedCiStart(new RecordedPullRequest(), $this->heads(), self::createStub(Ledger::class), new NullLogger()), new SendBackRedCi(new UncountedFailedJobs(), $this->heads(), self::createStub(Ledger::class), self::createStub(ChangeRequests::class), self::createStub(PublicationHolds::class), StoredSerializerFactory::create(), new NullLogger(), NoTransientRetries::create($this->manager()), NoMainToHold::create()), $this->listingTheHead(), NoBlockerDetection::create(), NoBlockerDetection::holding(), NoMainConflicts::create($this->heads()));
    }

    private function listingTheHead(): ChangeHeads
    {
        $changes = self::createStub(ChangeHeads::class);
        $changes->method('isHeadOf')->willReturnCallback(static fn (string $project, ChangeId $change, CommitId $head): bool => '7' === $change->value && $head->equals(new CommitId(self::HEAD)));

        return $changes;
    }

    // A second later, so the newer look's finished moment shows which look set the mark; the order itself comes from the looks' numbers.
    /**
     * @param list<CiRun> $runs
     */
    private function answeringAfter(LookAtQueuedHead $newer, ReviewLaneHead $read, array $runs): HeadChecks
    {
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(function () use ($newer, $read, $runs): CiState {
            $this->clock->sleep(1);
            $newer($read);

            return new CiState(new CommitId(self::HEAD), $runs);
        });

        return $forge;
    }

    private function queued(): ReviewLaneHead
    {
        $queued = $this->heads()->queued('alpha', new ChangeId('7'));
        self::assertInstanceOf(ReviewLaneHead::class, $queued);

        return $queued;
    }

    private function rowsIn(string $table): int
    {
        $rows = $this->manager()->getConnection()->fetchOne(sprintf('SELECT COUNT(*) FROM %s', $table));
        self::assertIsNumeric($rows);

        return (int) $rows;
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads($this->manager());
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function failing(): HeadChecks
    {
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willThrowException(new ForgeReadFailed('The forge did not answer.'));

        return $forge;
    }
}
