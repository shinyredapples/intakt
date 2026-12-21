<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\UseCase\Land;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Merge\Domain\LandingRefusal;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Merge\UseCase\Land\LandHandler;
use Intakt\Core\Merge\UseCase\Land\LandingReadiness;
use Intakt\Core\Git\UseCase\PushBranch\MergeMainIntoBranch;
use Intakt\Tests\Core\Git\UseCase\PushBranch\MergeScenario;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

// Real git on a bare remote and the project's mirror behind recorded forge answers, because only what git really fetched and merged shows that a refused landing pushed nothing (test_fixpass_git.py).
#[Group('persistence')]
#[CoversClass(LandHandler::class)]
#[CoversClass(LandingReadiness::class)]
#[CoversClass(LandingRefusal::class)]
#[UsesClass(MergeMainIntoBranch::class)]
#[UsesClass(BranchMerge::class)]
#[UsesClass(PreparedMerge::class)]
#[UsesClass(MainConflicts::class)]
final class LandingPreparationTest extends KernelTestCase
{
    private LandingRig $rig;

    private MergeScenario $scenario;

    public function testABranchThatAlreadyHoldsMainIsHandedOffWithoutMovingEitherBranch(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $tips = $this->tips();

        $this->landTheTask($head);

        self::assertSame(['landing_slot_taken alpha 7', 'landing_handed_off alpha 7', 'landing_slot_released alpha 7 merged'], $this->rig->lines());
        self::assertSame($tips, $this->tips());
    }

    // Publishing the merge, CI on it and the fast-forward arrive with part 4 of #5315, so an unpublished merge never counts as landed.
    public function testABranchBehindMainThatMergesCleanlyIsRefusedWithoutAPush(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $this->scenario->commitOn('main', 'c.txt', "three\n");
        $tips = $this->tips();

        $this->landTheTask($head);

        self::assertSame(['landing_slot_taken alpha 7', 'landing_refused alpha 7 merge_needs_publication', 'landing_slot_released alpha 7 no_longer_ready'], $this->rig->lines());
        self::assertSame($tips, $this->tips());
    }

    // No registry list is configured yet, so a conflict in any file is one that reaches beyond registry files.
    public function testAConflictWithMainRefusesTheHeadAndPromotesTheNextWithoutAPush(): void
    {
        $head = $this->scenario->branch('task', 'a.txt', "two\n");
        $this->scenario->commitOn('main', 'a.txt', "three\n");
        $tips = $this->tips();
        $this->rig->hand('alpha', '7', $head);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);

        $this->rig->land()(new Land('alpha', '7', $head, 1));

        self::assertSame(['8', ['landing_slot_taken alpha 7', 'landing_refused alpha 7 main_conflicts', 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 8']], [$this->rig->holderOf('alpha'), $this->rig->lines()]);
        self::assertSame($tips, $this->tips());
    }

    public function testABranchNameTheMergeChecksRefuseIsRefusedWithoutAPush(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $tips = $this->tips();
        $this->rig->world->pullBranch = 'task..moved';

        $this->landTheTask($head);

        self::assertSame(['landing_slot_taken alpha 7', 'landing_refused alpha 7 merge_not_prepared', 'landing_slot_released alpha 7 no_longer_ready'], $this->rig->lines());
        self::assertSame($tips, $this->tips());
    }

    // Main moved forward onto the head's own first commit, because a fast-forward check alone would let the head land on a main it was never checked against.
    public function testMainMovedAfterTheReReadsToAnAncestorOfTheHeadStopsTheHandOff(): void
    {
        $first = $this->scenario->branch('task', 'b.txt', "two\n");
        $head = $this->scenario->commitOn('task', 'c.txt', "three\n");
        $preparing = $this->rig->world->preparing;
        $this->rig->world->preparing = function (BranchMerge $merge) use ($first, $preparing): PreparedMerge|MainConflicts {
            $this->scenario->move('main', $first);

            return $preparing($merge);
        };

        $this->landTheTask($head);

        self::assertSame(['landing_slot_taken alpha 7', 'landing_refused alpha 7 merge_not_prepared', 'landing_slot_released alpha 7 no_longer_ready'], $this->rig->lines());
        self::assertSame(['main' => $first, 'task' => $head], $this->tips());
    }

    public function testMainMovedDuringTheFetchStopsTheHandOff(): void
    {
        $first = $this->scenario->branch('task', 'b.txt', "two\n");
        $head = $this->scenario->commitOn('task', 'c.txt', "three\n");
        $this->scenario->moveDuringTheFetch('main', $first);

        $this->landTheTask($head);

        self::assertSame(['landing_slot_taken alpha 7', 'landing_refused alpha 7 merge_not_prepared', 'landing_slot_released alpha 7 no_longer_ready'], $this->rig->lines());
        self::assertSame(['main' => $first, 'task' => $head], $this->tips());
    }

    // Forced inside the merge, because the turn check before it cannot see a turn that ends while git runs.
    public function testATurnThatEndsWhileMainIsMergedInLeavesTheNextHeadHoldingTheSlot(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $tips = $this->tips();
        $this->rig->hand('alpha', '7', $head);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $preparing = $this->rig->world->preparing;
        $this->rig->world->preparing = function (BranchMerge $merge) use ($preparing): PreparedMerge|MainConflicts {
            $this->rig->clock->sleep(20 * 60);
            $this->rig->check()();

            return $preparing($merge);
        };

        $this->rig->land()(new Land('alpha', '7', $head, 1));

        self::assertSame(['8', 2], [$this->rig->holderOf('alpha'), $this->rig->slots()->holderOf('alpha')?->turn]);
        self::assertSame(['landing_slot_taken alpha 7', 'landing_slot_released alpha 7 wait_ceiling', 'landing_slot_taken alpha 8'], $this->rig->lines());
        self::assertSame($tips, $this->tips());
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
        $this->scenario = new MergeScenario();
        $this->rig->world->mainTip = fn (): string => $this->scenario->tipOf('main');
        $this->rig->world->preparing = fn (BranchMerge $merge): PreparedMerge|MainConflicts => $this->scenario->merges()->prepare($merge, $this->scenario->remote);
    }

    protected function tearDown(): void
    {
        $this->scenario->remove();
        parent::tearDown();
    }

    private function landTheTask(string $head): void
    {
        $this->rig->hand('alpha', '7', $head);

        $this->rig->land()(new Land('alpha', '7', $head, 1));
    }

    /**
     * @return array{main: string, task: string}
     */
    private function tips(): array
    {
        return ['main' => $this->scenario->tipOf('main'), 'task' => $this->scenario->tipOf('task')];
    }
}
