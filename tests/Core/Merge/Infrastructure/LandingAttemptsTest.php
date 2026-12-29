<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Merge\Contract\ChangeLanded;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingAttempt;
use Intakt\Core\Merge\Domain\LandingIdentity;
use Intakt\Core\Merge\Infrastructure\AttemptRecords;
use Intakt\Core\Merge\Infrastructure\LandingAttempts;
use Intakt\Core\Merge\UseCase\FinishLanding\FinishLanding;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Core\Merge\LandingWorld;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;

// One head pushed onto one main in two turns, because only the second turn shows what the outcome of the first leaves of the attempt.
#[Group('persistence')]
#[CoversClass(LandingAttempts::class)]
#[CoversClass(AttemptRecords::class)]
#[CoversClass(LandingAttempt::class)]
#[UsesClass(FinishLanding::class)]
final class LandingAttemptsTest extends KernelTestCase
{
    private const string ROUND = '019b0000-0000-7000-8000-000000000001';

    private const string LATER_ROUND = '019b0000-0000-7000-8000-000000000002';

    private LandingRig $rig;

    public function testAnAttemptIsStoredWithItsLedgerLineAndTheJobThatFinishesIt(): void
    {
        self::assertTrue($this->openInTurn(1, 'task'));

        self::assertEquals(new BranchMerge('alpha', 'task', LandingRig::FIRST, 'main', LandingWorld::MAIN), $this->stored()->landing());
        self::assertSame('landing_attempted alpha 7', array_last($this->rig->lines()));
        self::assertEquals([new FinishLanding('alpha', '7', LandingRig::FIRST, LandingWorld::MAIN)], $this->rig->finishing);
    }

    /**
     * @return iterable<string, array{MainStanding}>
     */
    public static function endsWithNothingLeftToArrive(): iterable
    {
        yield 'a refusal' => [MainStanding::PushRefused];
        yield 'a push that never ran' => [MainStanding::NotPushed];
        yield 'a main that moved elsewhere' => [MainStanding::Moved];
    }

    #[DataProvider('endsWithNothingLeftToArrive')]
    public function testAnAttemptWhosePushCannotArriveStartsAgainWithTheBranchOfTheNewTurn(MainStanding $end): void
    {
        $this->openInTurn(1, 'task');
        $this->settle($end);

        self::assertTrue($this->openInTurn(2, 'renamed'));

        $again = $this->stored();
        self::assertSame([2, 'renamed', null, null], [$again->turn, $again->branch, $again->outcome, $again->settledAt]);
        self::assertCount(2, $this->rig->finishing);
    }

    // Counted as the same push in the ledger, because its answer has to be read back before a refusal of the second one means anything; an hour and a job of its own, because the first job may have given up already.
    public function testANewTurnOnAnOpenAttemptRenewsItsHourAndQueuesOneMoreJob(): void
    {
        $this->openInTurn(1, 'task');
        $this->rig->clock->sleep(2 * 60 * 60);

        self::assertFalse($this->openInTurn(2, 'renamed'));

        self::assertEquals([2, 'renamed', null, $this->rig->clock->now()], [$this->stored()->turn, $this->stored()->branch, $this->stored()->outcome, $this->stored()->recordedAt]);
        self::assertCount(2, $this->rig->finishing);
        self::assertSame(['landing_slot_taken alpha 7', 'landing_attempted alpha 7'], $this->rig->lines());
    }

    // The landing job opens its attempt on each delivery, so an hour renewed every time would never end.
    public function testASecondCallOfTheSameTurnKeepsTheHourAndQueuesNoJob(): void
    {
        $this->openInTurn(1, 'task');
        $this->rig->clock->sleep(60);
        $this->openInTurn(2, 'task');
        $renewed = $this->rig->clock->now();
        $this->rig->clock->sleep(60);

        self::assertFalse($this->openInTurn(2, 'task'));

        self::assertEquals($renewed, $this->stored()->recordedAt);
        self::assertCount(2, $this->rig->finishing);
    }

    // Main moved between two deliveries of one turn, and the older attempt is written last, so neither the row order nor the last write can stand in for the newest push.
    public function testATurnWithAnAttemptPerMainAnswersTheNewest(): void
    {
        $older = $this->rig->clock->now();
        $this->rig->clock->sleep(60);
        $this->rig->attempts()->open($this->attemptOnto(LandingRig::THIRD, $this->rig->clock->now()));
        $this->rig->attempts()->open($this->attemptOnto(LandingWorld::MAIN, $older));

        self::assertSame(LandingRig::THIRD, $this->rig->attempts()->ofTurn('alpha', 1)?->main);
        self::assertNull($this->rig->attempts()->ofTurn('alpha', 2));
        self::assertNull($this->rig->attempts()->ofTurn('beta', 1));
    }

    public function testALandedAttemptKeepsItsOutcomeAndTheBranchThatLanded(): void
    {
        $this->openInTurn(1, 'task');
        $this->settle(MainStanding::Landed);

        self::assertFalse($this->openInTurn(2, 'renamed'));

        self::assertSame([2, 'task', MainStanding::Landed], [$this->stored()->turn, $this->stored()->branch, $this->stored()->outcome]);
    }

    // Null is a person's hand-over, which keeps the round because the push that round sent may still arrive.
    #[TestWith([null, self::ROUND])]
    #[TestWith([self::LATER_ROUND, self::LATER_ROUND])]
    public function testAnOpenAttemptTakesTheRoundOfANewTurnAndKeepsItsOwnWhenThatTurnHasNone(?string $sentAgainBy, string $named): void
    {
        $this->sendBy(self::ROUND);
        $this->openInTurn(1, 'task');
        $this->sendBy($sentAgainBy);

        self::assertFalse($this->openInTurn(2, 'task'));

        self::assertSame($named, $this->stored()->sentByRound);
    }

    public function testAnAttemptThatStartsAgainNamesOnlyTheRoundOfItsNewTurn(): void
    {
        $this->sendBy(self::ROUND);
        $this->openInTurn(1, 'task');
        $this->settle(MainStanding::PushRefused);
        $this->sendBy(null);

        self::assertTrue($this->openInTurn(2, 'task'));

        self::assertNull($this->stored()->sentByRound);
    }

    // Statements of the release before, because after a rollback it starts the attempt again and knows nothing of the round stored beside it.
    public function testARoundLeftOnAnAttemptTheReleaseBeforeStartedAgainIsNotAnnounced(): void
    {
        $this->refusedForTheRound();
        $this->startedAgainByTheReleaseBefore(2);

        $this->settle(MainStanding::Landed);

        self::assertEquals(new ChangeLanded('alpha', '7', LandingRig::FIRST, $this->rig->clock->now()), array_last($this->rig->dispatched));
    }

    public function testATurnWithoutARoundDoesNotBringBackTheOneTheReleaseBeforeLeft(): void
    {
        $this->refusedForTheRound();
        $this->startedAgainByTheReleaseBefore(2);
        $this->sendBy(null);

        self::assertFalse($this->openInTurn(3, 'task'));

        self::assertNull($this->stored()->sentByRound);
    }

    // Kept, because a job the release before delivers again opens its attempt too and is still the turn the round sent.
    public function testTheRoundStaysWhenTheReleaseBeforeOpensTheAttemptOfTheSameTurn(): void
    {
        $this->refusedForTheRound();
        $this->startedAgainByTheReleaseBefore(1);

        self::assertSame(self::ROUND, $this->stored()->sentByRound);
    }

    // Released first, because main can answer after the slot and the queued head are gone, and only the attempt still knows the round then.
    public function testALandingThatSettlesAfterItsHeadLeftTheQueueStillNamesItsRound(): void
    {
        $this->sendBy(self::ROUND);
        $this->openInTurn(1, 'task');
        $this->rig->queue()->release('alpha', new ChangeId('7'), LandingRelease::NoLongerReady);

        $this->settle(MainStanding::Landed);

        self::assertNull($this->rig->slots()->sentByRoundOf('alpha', '7', LandingRig::FIRST));
        self::assertEquals(new ChangeLanded('alpha', '7', LandingRig::FIRST, $this->rig->clock->now(), self::ROUND), array_last($this->rig->dispatched));
    }

    // The landing job and the finishing job can both read the same answer, so the second one must record nothing.
    public function testOnlyTheFirstOutcomeOfAnAttemptCountsAndIsRecordedOnce(): void
    {
        $this->openInTurn(1, 'task');
        $open = $this->stored();
        $this->rig->slots()->inTurnOf('alpha', function () use ($open): void {
            $this->rig->records()->settle($open, MainStanding::Landed);
            $this->rig->records()->settle($open, MainStanding::Landed);
            $this->rig->records()->settle($open, MainStanding::Moved);
        });

        self::assertSame(MainStanding::Landed, $this->stored()->outcome);
        self::assertSame(['landing_slot_taken alpha 7', 'landing_attempted alpha 7', 'head_landed alpha 7'], $this->rig->lines());
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
    }

    private function attemptOnto(string $main, DateTimeImmutable $recordedAt): LandingAttempt
    {
        return new LandingAttempt('alpha', '7', LandingRig::FIRST, $main, 'task', 'main', LandingIdentity::App, 1, $recordedAt);
    }

    private function sendBy(?string $round): void
    {
        $this->rig->queue()->release('alpha', new ChangeId('7'), LandingRelease::NoLongerReady);
        if (null === $round) {
            $this->rig->hand('alpha', '7', LandingRig::FIRST);

            return;
        }

        $this->rig->queue()->handListedHead('alpha', new OpenChange(new ChangeId('7'), new CommitId(LandingRig::FIRST), $this->rig->clock->now()), $round);
    }

    private function refusedForTheRound(): void
    {
        $this->sendBy(self::ROUND);
        $this->openInTurn(1, 'task');
        $this->settle(MainStanding::PushRefused);
    }

    private function startedAgainByTheReleaseBefore(int $turn): void
    {
        self::assertSame(1, $this->rig->connection()->executeStatement("UPDATE landing_attempt SET turn = ?, branch = 'task', main_branch = 'main', outcome = NULL, settled_at = NULL", [$turn]));
    }

    private function openInTurn(int $turn, string $branch): bool
    {
        return $this->rig->slots()->inTurnOf('alpha', fn (): bool => $this->rig->records()->open(new Land('alpha', '7', LandingRig::FIRST, $turn), new BranchMerge('alpha', $branch, LandingRig::FIRST, 'main', LandingWorld::MAIN)));
    }

    private function stored(): LandingAttempt
    {
        $attempt = $this->rig->attempts()->of(new ChangeHead('alpha', '7', LandingRig::FIRST), LandingWorld::MAIN);
        self::assertNotNull($attempt);

        return $attempt;
    }

    private function settle(MainStanding $outcome): void
    {
        $open = $this->stored();
        $this->rig->slots()->inTurnOf('alpha', fn () => $this->rig->records()->settle($open, $outcome));
    }
}
