<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\UseCase\HandReadyHead;

use DateTimeImmutable;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Merge\Contract\LandingNotChanged;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Contract\PushedCommit;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingSlot;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingNotRecorded;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Merge\UseCase\HandReadyHead\HandReadyHead;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Merge\UseCase\Land\LandHandler;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(HandReadyHead::class)]
#[CoversClass(LandingTurns::class)]
#[CoversClass(LandingSlots::class)]
#[CoversClass(LandingNotChanged::class)]
#[UsesClass(LandingNotRecorded::class)]
#[UsesClass(LandHandler::class)]
#[UsesClass(Land::class)]
#[UsesClass(LandingJobLocks::class)]
#[UsesClass(LandingSlot::class)]
#[UsesClass(ChangeHead::class)]
#[UsesClass(ReadyHead::class)]
#[UsesClass(LandingRelease::class)]
#[UsesClass(BranchMerge::class)]
#[UsesClass(PreparedMerge::class)]
#[UsesClass(PushedCommit::class)]
final class HandReadyHeadTest extends KernelTestCase
{
    private const string MERGED = '4444444444444444444444444444444444444444';

    private const string ROUND = '019b0000-0000-7000-8000-000000000001';

    private const string LATER_ROUND = '019b0000-0000-7000-8000-000000000002';

    private LandingRig $rig;

    public function testAReadyHeadTakesTheFreeLandingSlotAndQueuesItsLandingJob(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);

        self::assertSame('7', $this->rig->holderOf('alpha'));
        self::assertEquals([new Land('alpha', '7', LandingRig::FIRST, 1)], $this->rig->queued);
        self::assertSame(['landing_slot_taken alpha 7'], $this->rig->lines());
    }

    public function testASecondReadyHeadWaitsWhileTheSlotIsHeld(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);

        self::assertSame(['7', ['8']], [$this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
        self::assertCount(1, $this->rig->queued);
    }

    public function testAListedHeadIsReadyAsOfItsUpdateTimeAndNotAsOfTheHandOver(): void
    {
        $updatedAt = $this->rig->clock->now()->modify('-5 minutes');
        $listed = new OpenChange(new ChangeId('7'), new CommitId(LandingRig::FIRST), $updatedAt);

        $this->rig->queue()->handListedHead('alpha', $listed, self::ROUND);
        $this->rig->clock->modify('+1 minute');
        $this->rig->queue()->handListedHead('alpha', new OpenChange($listed->id, $listed->head, $this->rig->clock->now()), self::ROUND);

        self::assertEquals($updatedAt, $this->rig->slots()->readyAtOf('alpha', '7', LandingRig::FIRST));
        self::assertSame(['landing_slot_taken alpha 7'], $this->rig->lines());
    }

    public function testAHeadHandedOverAgainKeepsTheRoundThatSentItFirst(): void
    {
        $this->handListed(LandingRig::FIRST, self::ROUND);
        $this->handListed(LandingRig::FIRST, self::LATER_ROUND);
        $this->rig->hand('alpha', '7', LandingRig::FIRST);

        self::assertSame(self::ROUND, $this->rig->slots()->sentByRoundOf('alpha', '7', LandingRig::FIRST));
    }

    // Behind another holder, because a waiting head keeps its row when it is replaced and a holder's row is deleted first.
    public function testAReplacementNamesItsOwnRoundAndOneByAPersonNamesNone(): void
    {
        $this->rig->hand('alpha', '9', LandingRig::FIRST);
        $this->handListed(LandingRig::FIRST, self::ROUND);

        $this->handListed(LandingRig::SECOND, self::LATER_ROUND);
        self::assertSame([null, self::LATER_ROUND], [$this->rig->slots()->sentByRoundOf('alpha', '7', LandingRig::FIRST), $this->rig->slots()->sentByRoundOf('alpha', '7', LandingRig::SECOND)]);
        self::assertSame([self::LATER_ROUND], array_column($this->rig->slots()->waiting('alpha'), 'sentByRound'));
        self::assertEqualsCanonicalizing([null, self::LATER_ROUND], array_column($this->rig->slots()->boardOf('alpha')[1], 'sentByRound'));

        $this->rig->hand('alpha', '7', LandingRig::THIRD);
        self::assertSame([null], array_column($this->rig->slots()->waiting('alpha'), 'sentByRound'));
    }

    // Replaced and put back by the release before, because after a rollback it writes the head and its time and leaves the round of the first hand-over.
    public function testAHeadTheReleaseBeforePutBackNamesNoRound(): void
    {
        $this->rig->hand('alpha', '9', LandingRig::FIRST);
        $this->handListed(LandingRig::FIRST, self::ROUND);
        foreach ([[LandingRig::SECOND, '2026-12-19 10:05:00'], [LandingRig::FIRST, '2026-12-19 10:10:00']] as $replacement) {
            $this->rig->connection()->executeStatement("UPDATE landing_head SET head = ?, ready_at = ? WHERE change_id = '7'", $replacement);
        }

        self::assertNull($this->rig->slots()->sentByRoundOf('alpha', '7', LandingRig::FIRST));
        self::assertSame([null], array_column($this->rig->slots()->waiting('alpha'), 'sentByRound'));
        self::assertSame([null, null], array_column($this->rig->slots()->boardOf('alpha')[1], 'sentByRound'));
    }

    public function testTwoHeadsReadyAtOnceLandOneAfterTheOtherWithOneHandOffEach(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);

        $this->rig->runQueuedJobs();

        self::assertSame([
            'landing_slot_taken alpha 7',
            'landing_attempted alpha 7',
            'head_landed alpha 7',
            'landing_slot_released alpha 7 merged',
            'landing_slot_taken alpha 8',
            'landing_attempted alpha 8',
            'head_landed alpha 8',
            'landing_slot_released alpha 8 merged',
        ], $this->rig->lines());
        self::assertSame([null, []], [$this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
    }

    /**
     * @return iterable<string, array{LandingRelease}>
     */
    public static function releasePaths(): iterable
    {
        foreach (LandingRelease::cases() as $why) {
            yield $why->value => [$why];
        }
    }

    #[DataProvider('releasePaths')]
    public function testEachReleaseOfTheHolderHandsTheSlotToTheOldestReadyHead(LandingRelease $why): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '9', LandingRig::THIRD);
        $this->rig->clock->sleep(1);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);

        self::assertTrue($this->rig->queue()->release('alpha', new ChangeId('7'), $why));

        self::assertSame(['9', ['8']], [$this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
        self::assertSame('landing_slot_released alpha 7 '.$why->value, $this->rig->lines()[1]);
        self::assertEquals(new Land('alpha', '9', LandingRig::THIRD, 2), array_last($this->rig->queued));
    }

    // Marked after the hand-over, because the order is read when the slot frees, so a late mark still counts.
    public function testABlockerWaitsForTheHolderAndThenGoesBeforeAnOlderReadyHead(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $this->rig->clock->sleep(1);
        $this->rig->hand('alpha', '9', LandingRig::THIRD);
        $this->rig->markBlocker('alpha', '9', LandingRig::THIRD);
        $whileSevenLands = $this->rig->holderOf('alpha');

        $this->rig->queue()->release('alpha', new ChangeId('7'), LandingRelease::Merged);

        self::assertSame(['7', '9', ['8']], [$whileSevenLands, $this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
    }

    public function testAReplacementOfAMarkedHeadWaitsInTheOrdinaryOrder(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '9', LandingRig::THIRD);
        $this->rig->markBlocker('alpha', '9', LandingRig::THIRD);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $this->rig->clock->sleep(1);
        $this->rig->hand('alpha', '9', self::MERGED);

        $this->rig->queue()->release('alpha', new ChangeId('7'), LandingRelease::Merged);

        self::assertSame(['8', ['9']], [$this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
    }

    public function testAReleaseWhoseLedgerLineIsRefusedFailsAsLandingNotChangedAndLeavesTheHolder(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $refusing = self::createStub(Ledger::class);
        $refusing->method('append')->willReturn(AppendResult::failed('the ledger is full'));

        try {
            new HandReadyHead($this->rig->slots(), $this->rig->turns($refusing), $this->rig->clock)->release('alpha', new ChangeId('7'), LandingRelease::NoLongerReady);
            self::fail('The refused line must reach the caller.');
        } catch (LandingNotChanged $failure) {
            self::assertInstanceOf(LandingNotRecorded::class, $failure->getPrevious());
        }

        self::assertSame(['7', ['8']], [$this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
    }

    public function testReleasingAWaitingHeadTakesItOutOfTheQueueAndLeavesTheHolder(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);

        self::assertTrue($this->rig->queue()->release('alpha', new ChangeId('8'), LandingRelease::NoLongerReady));

        self::assertSame(['7', []], [$this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
        self::assertSame(['landing_slot_taken alpha 7'], $this->rig->lines());
    }

    public function testReleasingAChangeWithNoHeadWaitingOrLandingChangesNothing(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);

        self::assertFalse($this->rig->queue()->release('alpha', new ChangeId('8'), LandingRelease::NoLongerReady));
        self::assertSame('7', $this->rig->holderOf('alpha'));
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function mixedListings(): iterable
    {
        yield 'the holder replaced, a waiter closed' => ['7'];
        yield 'the holder closed, a waiter replaced' => ['8'];
        yield 'the holder closed, one head waiting' => [null];
    }

    #[DataProvider('mixedListings')]
    public function testClosedAndReplacedHeadsGiveUpTheirPlacesToTheListedOne(?string $replaced): void
    {
        $listed = [new OpenChange(new ChangeId('9'), new CommitId(LandingRig::THIRD), $this->rig->clock->now())];
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        if (null !== $replaced) {
            $this->rig->hand('alpha', '8', LandingRig::SECOND);
            $listed[] = new OpenChange(new ChangeId($replaced), new CommitId(str_repeat('4', 40)), $this->rig->clock->now());
        }
        $this->rig->hand('alpha', '9', LandingRig::THIRD);

        $this->rig->queue()->releaseClosed('alpha', $listed);
        $this->rig->runQueuedJobs();

        self::assertSame(['landing_slot_taken alpha 7', 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 9', 'landing_attempted alpha 9', 'head_landed alpha 9', 'landing_slot_released alpha 9 merged'], $this->rig->lines());
    }

    /**
     * @return iterable<string, array{string, string, array{bool, string, list<string>}}>
     */
    public static function pushes(): iterable
    {
        yield 'the holder\'s own commit' => ['7', LandingRig::FIRST, [false, '7', ['8']]];
        yield 'a waiting head\'s own commit' => ['8', LandingRig::SECOND, [false, '7', ['8']]];
        yield 'another commit of the holder' => ['7', LandingRig::THIRD, [true, '8', []]];
        yield 'a change with no head' => ['9', LandingRig::THIRD, [false, '7', ['8']]];
    }

    /**
     * @param array{bool, string, list<string>} $after
     */
    #[DataProvider('pushes')]
    public function testAPushReleasesOnlyAnotherCommitOfTheChange(string $change, string $pushed, array $after): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);

        $released = $this->rig->queue()->receivePush(new PushedCommit('alpha', new ChangeId($change), new CommitId($pushed)), static function (): void {});

        self::assertSame($after, [$released, $this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function preparedMergeLookups(): iterable
    {
        yield 'the prepared merge' => ['7', self::MERGED, true];
        yield 'the approved head itself' => ['7', LandingRig::FIRST, false];
        yield 'another commit of the holder' => ['7', LandingRig::THIRD, false];
        yield 'the same commit named for a waiting change' => ['8', self::MERGED, false];
    }

    #[DataProvider('preparedMergeLookups')]
    public function testOnlyTheExactCommitTheHoldersTurnPreparedIsItsPreparedMerge(string $change, string $head, bool $prepared): void
    {
        $this->prepareTheMergeOfSeven();

        self::assertSame(!$prepared, $this->reviews($change, $head));
    }

    public function testAPushOfThePreparedMergeKeepsTheHoldersTurnAndReadyTimeWithoutAReview(): void
    {
        $readyAt = $this->prepareTheMergeOfSeven();

        $released = $this->rig->queue()->receivePush(new PushedCommit('alpha', new ChangeId('7'), new CommitId(self::MERGED)), static fn (): never => self::fail('The prepared merge is no new head to review.'));

        self::assertSame([false, 1, LandingRig::FIRST, ['8']], [$released, $this->rig->slots()->holderOf('alpha')?->turn, $this->rig->slots()->queuedHeadOf('alpha', '7'), $this->rig->waitingIn('alpha')]);
        self::assertEquals($readyAt, $this->rig->slots()->readyAtOf('alpha', '7', LandingRig::FIRST));
    }

    public function testThePreparedMergeHandedAgainKeepsTheHoldersTurnAndReadyTime(): void
    {
        $readyAt = $this->prepareTheMergeOfSeven();
        $this->rig->clock->sleep(1);

        $this->rig->queue()->handReadyHead('alpha', new ChangeId('7'), new CommitId(self::MERGED));

        self::assertSame([1, LandingRig::FIRST, ['landing_slot_taken alpha 7', 'landing_merge_prepared alpha 7']], [$this->rig->slots()->holderOf('alpha')?->turn, $this->rig->slots()->queuedHeadOf('alpha', '7'), $this->rig->lines()]);
        self::assertEquals($readyAt, $this->rig->slots()->readyAtOf('alpha', '7', LandingRig::FIRST));
    }

    public function testAListingOfThePreparedMergeKeepsTheHolderAndNamesTheMerge(): void
    {
        $this->prepareTheMergeOfSeven();
        $merge = new OpenChange(new ChangeId('7'), new CommitId(self::MERGED), $this->rig->clock->now());
        $waiting = new OpenChange(new ChangeId('8'), new CommitId(LandingRig::SECOND), $this->rig->clock->now());

        $kept = $this->rig->queue()->releaseClosed('alpha', [$merge, $waiting]);

        self::assertSame([[$merge], 1, ['8']], [$kept, $this->rig->slots()->holderOf('alpha')?->turn, $this->rig->waitingIn('alpha')]);
    }

    public function testAListingOfAnotherCommitOfTheHolderReleasesItAndNamesNoMerge(): void
    {
        $this->prepareTheMergeOfSeven();
        $replacement = new OpenChange(new ChangeId('7'), new CommitId(LandingRig::THIRD), $this->rig->clock->now());
        $waiting = new OpenChange(new ChangeId('8'), new CommitId(LandingRig::SECOND), $this->rig->clock->now());

        $kept = $this->rig->queue()->releaseClosed('alpha', [$replacement, $waiting]);

        self::assertSame([[], '8', null], [$kept, $this->rig->holderOf('alpha'), $this->rig->slots()->holderOf('alpha')?->merged]);
        self::assertSame('landing_slot_released alpha 7 no_longer_ready', $this->rig->lines()[2]);
    }

    public function testAMergeAnEarlierTurnPreparedIsNotTheNextTurnsMerge(): void
    {
        $this->prepareTheMergeOfSeven();
        $this->rig->queue()->release('alpha', new ChangeId('8'), LandingRelease::NoLongerReady);
        $this->rig->turns()->releaseTurn($this->rig->slots()->holderOf('alpha') ?? self::fail('held'), LandingRelease::WaitCeiling);
        $this->rig->hand('alpha', '7', LandingRig::FIRST);

        self::assertSame([2, true], [$this->rig->slots()->holderOf('alpha')?->turn, $this->reviews('7', self::MERGED)]);
    }

    // The release before knows no merge column, so after a rollback its free and take leave the merge of turn 1 in the row of turn 2.
    public function testAMergeTheReleaseBeforeLeftInTheRowIsNotTheNextTurnsMerge(): void
    {
        $this->prepareTheMergeOfSeven();
        $this->rig->slots()->inTurnOf('alpha', function (): void {
            $this->rig->connection()->executeStatement("UPDATE landing_slot SET change_id = NULL, head = NULL, taken_at = NULL, job_started_at = NULL WHERE project = 'alpha'");
            $this->rig->connection()->executeStatement("UPDATE landing_slot SET change_id = '7', head = ?, turn = turn + 1 WHERE project = 'alpha' AND change_id IS NULL", [LandingRig::FIRST]);
        });

        $holder = $this->rig->slots()->holderOf('alpha') ?? self::fail('held');

        self::assertSame([2, self::MERGED, null, true, true], [$holder->turn, $holder->merged, $holder->mergeOfThisTurn(), $this->rig->slots()->keepPreparedMerge('alpha', 2, LandingRig::THIRD), $this->reviews('7', self::MERGED)]);
    }

    public function testANewerHeadOfTheHoldingChangeGivesTheSlotBackAsNoLongerReady(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $this->rig->clock->sleep(1);

        $this->rig->hand('alpha', '7', LandingRig::THIRD);

        self::assertSame(['8', ['7']], [$this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
        self::assertSame('landing_slot_released alpha 7 no_longer_ready', $this->rig->lines()[1]);
    }

    public function testTheSameHeadHandedAgainKeepsItsPlaceInTheQueue(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $this->rig->clock->sleep(1);
        $this->rig->hand('alpha', '9', LandingRig::THIRD);
        $this->rig->clock->sleep(1);

        $this->rig->hand('alpha', '8', LandingRig::SECOND);

        self::assertSame(['8', '9'], $this->rig->waitingIn('alpha'));
    }

    public function testTheSlotsOfTwoProjectsDoNotBlockEachOther(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('beta', '7', LandingRig::SECOND);

        self::assertSame(['7', '7'], [$this->rig->holderOf('alpha'), $this->rig->holderOf('beta')]);
        self::assertCount(2, $this->rig->queued);
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
    }

    private function handListed(string $head, string $round): void
    {
        $this->rig->queue()->handListedHead('alpha', new OpenChange(new ChangeId('7'), new CommitId($head), $this->rig->clock->now()), $round);
    }

    // Through the landing step itself, so the turn records its merge as production does; change 8 waits behind it.
    private function prepareTheMergeOfSeven(): DateTimeImmutable
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $this->rig->world->preparing = static fn (BranchMerge $merge): PreparedMerge => new PreparedMerge($merge->project, $merge->branch, $merge->head, self::MERGED);
        self::assertNotNull($this->rig->deliver(new Land('alpha', '7', LandingRig::FIRST, 1)));

        return $this->rig->slots()->readyAtOf('alpha', '7', LandingRig::FIRST) ?? self::fail('The approved head is ready.');
    }

    private function reviews(string $change, string $pushed): bool
    {
        $reviewed = false;
        $this->rig->queue()->receivePush(new PushedCommit('alpha', new ChangeId($change), new CommitId($pushed)), static function () use (&$reviewed): void {
            $reviewed = true;
        });

        return $reviewed;
    }
}
