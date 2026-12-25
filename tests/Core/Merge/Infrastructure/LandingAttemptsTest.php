<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\Infrastructure;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingAttempt;
use Intakt\Core\Merge\Infrastructure\AttemptRecords;
use Intakt\Core\Merge\Infrastructure\LandingAttempts;
use Intakt\Core\Merge\UseCase\FinishLanding\FinishLanding;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Core\Merge\LandingWorld;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

// One head pushed onto one main in two turns, because only the second turn shows what the outcome of the first leaves of the attempt.
#[Group('persistence')]
#[CoversClass(LandingAttempts::class)]
#[CoversClass(AttemptRecords::class)]
#[CoversClass(LandingAttempt::class)]
#[UsesClass(FinishLanding::class)]
final class LandingAttemptsTest extends KernelTestCase
{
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

    // Counted as the same push, because its answer has to be read back before a refusal of the second one means anything.
    public function testAnAttemptWhosePushMayStillArriveStaysOpenAndNeedsNoSecondJob(): void
    {
        $this->openInTurn(1, 'task');

        self::assertFalse($this->openInTurn(2, 'renamed'));

        self::assertSame([2, 'renamed', null], [$this->stored()->turn, $this->stored()->branch, $this->stored()->outcome]);
        self::assertCount(1, $this->rig->finishing);
    }

    public function testALandedAttemptKeepsItsOutcomeAndTheBranchThatLanded(): void
    {
        $this->openInTurn(1, 'task');
        $this->settle(MainStanding::Landed);

        self::assertFalse($this->openInTurn(2, 'renamed'));

        self::assertSame([2, 'task', MainStanding::Landed], [$this->stored()->turn, $this->stored()->branch, $this->stored()->outcome]);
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
