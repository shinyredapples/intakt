<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\UseCase\HandReadyHead;

use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Merge\Contract\LandingNotChanged;
use Intakt\Core\Merge\Contract\LandingRelease;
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
final class HandReadyHeadTest extends KernelTestCase
{
    private const string FIRST = '1111111111111111111111111111111111111111';
    private const string SECOND = '2222222222222222222222222222222222222222';
    private const string THIRD = '3333333333333333333333333333333333333333';

    private LandingRig $rig;

    public function testAReadyHeadTakesTheFreeLandingSlotAndQueuesItsLandingJob(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);

        self::assertSame('7', $this->rig->holderOf('alpha'));
        self::assertEquals([new Land('alpha', '7', self::FIRST, 1)], $this->rig->queued);
        self::assertSame(['landing_slot_taken alpha 7'], $this->rig->lines());
    }

    public function testASecondReadyHeadWaitsWhileTheSlotIsHeld(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->hand('alpha', '8', self::SECOND);

        self::assertSame(['7', ['8']], [$this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
        self::assertCount(1, $this->rig->queued);
    }

    public function testTwoHeadsReadyAtOnceLandOneAfterTheOtherWithOneHandOffEach(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->hand('alpha', '8', self::SECOND);

        $this->rig->runQueuedJobs();

        self::assertSame([
            'landing_slot_taken alpha 7',
            'landing_handed_off alpha 7',
            'landing_slot_released alpha 7 merged',
            'landing_slot_taken alpha 8',
            'landing_handed_off alpha 8',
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
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->hand('alpha', '9', self::THIRD);
        $this->rig->clock->sleep(1);
        $this->rig->hand('alpha', '8', self::SECOND);

        self::assertTrue($this->rig->queue()->release('alpha', new ChangeId('7'), $why));

        self::assertSame(['9', ['8']], [$this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
        self::assertSame('landing_slot_released alpha 7 '.$why->value, $this->rig->lines()[1]);
        self::assertEquals(new Land('alpha', '9', self::THIRD, 2), array_last($this->rig->queued));
    }

    public function testAReleaseWhoseLedgerLineIsRefusedFailsAsLandingNotChangedAndLeavesTheHolder(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->hand('alpha', '8', self::SECOND);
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
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->hand('alpha', '8', self::SECOND);

        self::assertTrue($this->rig->queue()->release('alpha', new ChangeId('8'), LandingRelease::NoLongerReady));

        self::assertSame(['7', []], [$this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
        self::assertSame(['landing_slot_taken alpha 7'], $this->rig->lines());
    }

    public function testReleasingAChangeWithNoHeadWaitingOrLandingChangesNothing(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);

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
        $listed = [new OpenChange(new ChangeId('9'), new CommitId(self::THIRD), $this->rig->clock->now())];
        $this->rig->hand('alpha', '7', self::FIRST);
        if (null !== $replaced) {
            $this->rig->hand('alpha', '8', self::SECOND);
            $listed[] = new OpenChange(new ChangeId($replaced), new CommitId(str_repeat('4', 40)), $this->rig->clock->now());
        }
        $this->rig->hand('alpha', '9', self::THIRD);

        $this->rig->queue()->releaseClosed('alpha', $listed);
        $this->rig->runQueuedJobs();

        self::assertSame(['landing_slot_taken alpha 7', 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 9', 'landing_handed_off alpha 9', 'landing_slot_released alpha 9 merged'], $this->rig->lines());
    }

    /**
     * @return iterable<string, array{string, string, array{bool, string, list<string>}}>
     */
    public static function pushes(): iterable
    {
        yield 'the holder\'s own commit' => ['7', self::FIRST, [false, '7', ['8']]];
        yield 'a waiting head\'s own commit' => ['8', self::SECOND, [false, '7', ['8']]];
        yield 'another commit of the holder' => ['7', self::THIRD, [true, '8', []]];
        yield 'a change with no head' => ['9', self::THIRD, [false, '7', ['8']]];
    }

    /**
     * @param array{bool, string, list<string>} $after
     */
    #[DataProvider('pushes')]
    public function testAPushReleasesOnlyAnotherCommitOfTheChange(string $change, string $pushed, array $after): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->hand('alpha', '8', self::SECOND);

        $released = $this->rig->queue()->releaseOnPush('alpha', new ChangeId($change), new CommitId($pushed));

        self::assertSame($after, [$released, $this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
    }

    public function testANewerHeadOfTheHoldingChangeGivesTheSlotBackAsNoLongerReady(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->hand('alpha', '8', self::SECOND);
        $this->rig->clock->sleep(1);

        $this->rig->hand('alpha', '7', self::THIRD);

        self::assertSame(['8', ['7']], [$this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
        self::assertSame('landing_slot_released alpha 7 no_longer_ready', $this->rig->lines()[1]);
    }

    public function testTheSameHeadHandedAgainKeepsItsPlaceInTheQueue(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->hand('alpha', '8', self::SECOND);
        $this->rig->clock->sleep(1);
        $this->rig->hand('alpha', '9', self::THIRD);
        $this->rig->clock->sleep(1);

        $this->rig->hand('alpha', '8', self::SECOND);

        self::assertSame(['8', '9'], $this->rig->waitingIn('alpha'));
    }

    public function testTheSlotsOfTwoProjectsDoNotBlockEachOther(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->hand('beta', '7', self::SECOND);

        self::assertSame(['7', '7'], [$this->rig->holderOf('alpha'), $this->rig->holderOf('beta')]);
        self::assertCount(2, $this->rig->queued);
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
    }
}
