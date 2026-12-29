<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\UseCase\Land;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ChangedPaths;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ListProtectedChanges;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ProtectedHeadsOfMirrors;
use Intakt\Core\Git\UseCase\PushBranch\MergeMainIntoBranch;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\QueuePushedHead\QueuePushedHead;
use Intakt\Core\Merge\Domain\LandingRefusal;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\UseCase\HandReadyHead\HandReadyHead;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Merge\UseCase\Land\LandHandler;
use Intakt\Core\Merge\UseCase\Land\LandingReadiness;
use Intakt\Core\Merge\UseCase\Land\LastMergeOfMain;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Core\Git\UseCase\PushBranch\MergeScenario;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;

// Real git on a bare remote and the project's mirror behind recorded forge answers, because only what git really fetched and merged shows that a refused landing pushed nothing (test_fixpass_git.py).
#[Group('persistence')]
#[CoversClass(LandHandler::class)]
#[CoversClass(LandingReadiness::class)]
#[CoversClass(LastMergeOfMain::class)]
#[CoversClass(LandingRefusal::class)]
#[CoversClass(HandReadyHead::class)]
#[CoversClass(LandingSlots::class)]
#[CoversClass(QueuePushedHead::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[UsesClass(MergeMainIntoBranch::class)]
#[UsesClass(BranchMerge::class)]
#[UsesClass(PreparedMerge::class)]
#[UsesClass(MainConflicts::class)]
#[UsesClass(ProtectedHeadsOfMirrors::class)]
#[UsesClass(ListProtectedChanges::class)]
#[UsesClass(ChangedPaths::class)]
#[UsesClass(ProtectedChanges::class)]
final class LandingPreparationTest extends KernelTestCase
{
    private const array PROTECTED = ['landing_slot_taken alpha 7', 'landing_refused alpha 7 protected_paths', 'landing_slot_released alpha 7 no_longer_ready'];

    private LandingRig $rig;

    private MergeScenario $scenario;

    public function testABranchThatAlreadyHoldsMainLandsWithoutAPushToTheBranch(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $this->rig->world->movingMain = fn (BranchMerge $landing): MainStanding => $this->scenario->advances()->advance($landing, $this->scenario->remote);

        $this->landTheTask($head);

        self::assertSame(['landing_slot_taken alpha 7', 'landing_attempted alpha 7', 'head_landed alpha 7', 'landing_slot_released alpha 7 merged'], $this->rig->lines());
        self::assertSame([['main' => $head, 'task' => $head], 0], [$this->tips(), $this->rig->world->publications]);
    }

    // The mirror's main ref stays behind all along, because the landing fetches main without writing a ref.
    public function testAnOrdinaryHeadThatHoldsAMainNewerThanTheMirrorsLands(): void
    {
        $this->checkProtectedPathsWithGit();
        $this->scenario->commitOn('main', 'bin/check', "changed by others\n");
        $head = $this->scenario->branch('task', 'b.txt', "two\n");

        $this->landTheTask($head);

        self::assertSame('landing_slot_released alpha 7 merged', array_last($this->rig->lines()));
    }

    public function testAHeadWithAProtectedChangeOfItsOwnIsRefusedOnAMirrorBehindMain(): void
    {
        $this->checkProtectedPathsWithGit();
        $this->scenario->commitOn('main', 'c.txt', "three\n");
        $head = $this->scenario->branch('task', 'bin/check', "mine\n");

        $this->landTheTask($head);

        self::assertSame([self::PROTECTED, []], [$this->rig->lines(), $this->rig->world->moved]);
    }

    public function testAnOrdinaryHeadBehindAProtectedChangeOfMainHasItsMergePublished(): void
    {
        $this->checkProtectedPathsWithGit();
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $this->scenario->commitOn('main', 'bin/check', "changed by others\n");
        $this->rig->hand('alpha', '7', $head);

        self::assertNotNull($this->rig->deliver(new Land('alpha', '7', $head, 1)));

        self::assertSame([['landing_slot_taken alpha 7', 'landing_merge_prepared alpha 7'], 1], [$this->rig->lines(), $this->rig->world->publications]);
    }

    // Main changes the protected file twice, because an earlier landing whose merged head failed CI leaves its merge of main on the branch.
    public function testAnOrdinaryHeadThatMergedAnEarlierMainHasItsMergePublished(): void
    {
        $this->checkProtectedPathsWithGit();
        $this->scenario->branch('task', 'b.txt', "two\n");
        $this->scenario->commitOn('main', 'bin/check', "changed by others\n");
        $this->scenario->mergeMainOn('task');
        $head = $this->scenario->commitOn('task', 'b.txt', "three\n");
        $this->scenario->commitOn('main', 'bin/check', "changed by others again\n");
        $this->rig->hand('alpha', '7', $head);

        self::assertNotNull($this->rig->deliver(new Land('alpha', '7', $head, 1)));

        self::assertSame([['landing_slot_taken alpha 7', 'landing_merge_prepared alpha 7'], 1], [$this->rig->lines(), $this->rig->world->publications]);
    }

    // Main renamed the file the head edits into a protected folder, because git's clean merge then carries the edit there although the head itself touches no protected path.
    public function testAnEditTheMergeCarriesIntoAProtectedPathIsRefused(): void
    {
        $lines = "one\ntwo\nthree\nfour\nfive\nsix\nseven\neight\n";
        $this->scenario->commitOn('main', 'tools/check', $lines);
        $head = $this->scenario->branch('task', 'tools/check', $lines."nine\n");
        $this->scenario->work->removeFile('tools/check');
        $main = $this->scenario->commitOn('main', 'bin/check', $lines);
        $this->checkProtectedPathsWithGit();
        $tips = $this->tips();

        $this->landTheTask($head);

        $prepared = $this->scenario->merges()->prepare($this->scenario->request('task', $head), $this->scenario->remote);
        self::assertInstanceOf(PreparedMerge::class, $prepared);
        self::assertFalse($this->protectedHeads()->ofLanding($this->scenario->request('task', $head))->touchesProtectedPaths());
        self::assertSame(['bin/check'], [...$this->protectedHeads()->ofLanding(new BranchMerge('alpha', 'task', $prepared->merged, 'main', $main))->paths]);
        self::assertSame([self::PROTECTED, $tips, 0], [$this->rig->lines(), $this->tips(), $this->rig->world->publications]);
    }

    public function testThePreparedMergePushedAndListedKeepsTheApprovedHeadsTurnAndReadyTimeAndIsNotReviewedAgain(): void
    {
        $readyAt = $this->landACleanMergeWithChangeEightWaiting();
        $merged = new CommitId((string) $this->rig->slots()->holderOf('alpha')?->merged);

        $this->lane()->queue('alpha', new ChangeId('7'), $merged);
        $kept = $this->lane()->releaseClosed('alpha', [$this->listed('7', $merged->hash), $this->listed('8', LandingRig::SECOND)]);

        self::assertEquals([$this->listed('7', $merged->hash)], $kept);
        self::assertSame(['7', 1, $merged->hash, ['8']], [$this->rig->holderOf('alpha'), $this->rig->slots()->holderOf('alpha')?->turn, $this->rig->slots()->holderOf('alpha')?->merged, $this->rig->waitingIn('alpha')]);
        self::assertEquals($readyAt, $this->rig->slots()->readyAtOf('alpha', '7', (string) $this->rig->slots()->holderOf('alpha')?->head));
        self::assertNull($this->laneHeads()->queued('alpha', new ChangeId('7')));
        self::assertSame(['landing_slot_taken alpha 7', 'landing_merge_prepared alpha 7'], $this->rig->lines());
    }

    // Same parents on purpose, because only the exact commit the turn recorded may keep the verdicts.
    public function testAnotherMergeOfMainWithTheSameParentsLosesTheTurnAndIsQueuedForReview(): void
    {
        $this->landACleanMergeWithChangeEightWaiting();
        $head = $this->rig->slots()->holderOf('alpha')?->head;
        $other = $this->scenario->mergeMainOn('task');

        $this->lane()->queue('alpha', new ChangeId('7'), new CommitId($other));

        self::assertSame([$head, $this->scenario->tipOf('main')], $this->scenario->parentsOf($other));
        self::assertSame(['8', null], [$this->rig->holderOf('alpha'), $this->rig->slots()->queuedHeadOf('alpha', '7')]);
        self::assertSame(['landing_slot_taken alpha 7', 'landing_merge_prepared alpha 7', 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 8'], $this->rig->lines());
        self::assertSame($other, $this->laneHeads()->queued('alpha', new ChangeId('7'))?->head);
    }

    /**
     * @return iterable<string, array{Closure(self): void}>
     */
    public static function replacementsSeenWhileMerging(): iterable
    {
        yield 'a push' => [static function (self $test): void {
            $test->lane()->queue('alpha', new ChangeId('7'), new CommitId(LandingRig::THIRD));
        }];
        yield 'a listing' => [static function (self $test): void {
            $test->lane()->releaseClosed('alpha', [$test->listed('7', LandingRig::THIRD), $test->listed('8', LandingRig::SECOND)]);
        }];
    }

    // Forced after git merged and before the record, because only that order shows the late result cannot win the slot back.
    /**
     * @param Closure(self): void $observe
     */
    #[DataProvider('replacementsSeenWhileMerging')]
    public function testAReplacementSeenWhileMainIsMergedInEndsTheTurnAndTheLateMergeIsNotKept(Closure $observe): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $this->scenario->commitOn('main', 'c.txt', "three\n");
        $this->rig->hand('alpha', '7', $head);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $preparing = $this->rig->world->preparing;
        $this->rig->world->preparing = function (BranchMerge $merge) use ($preparing, $observe): PreparedMerge|MainConflicts {
            $prepared = $preparing($merge);
            $observe($this);

            return $prepared;
        };

        $this->rig->land()(new Land('alpha', '7', $head, 1));

        self::assertSame(['8', 2, null], [$this->rig->holderOf('alpha'), $this->rig->slots()->holderOf('alpha')?->turn, $this->rig->slots()->holderOf('alpha')?->merged]);
        self::assertSame(['landing_slot_taken alpha 7', 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 8'], $this->rig->lines());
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

    // Production classes on both sides, because recognition must hold on the path a push and a listing really take.
    public function lane(): QueuePushedHead
    {
        return new QueuePushedHead($this->laneHeads(), $this->rig->clock, new NullLogger(), $this->rig->queue());
    }

    public function listed(string $change, string $head): OpenChange
    {
        return new OpenChange(new ChangeId($change), new CommitId($head), new DateTimeImmutable('2026-12-19T10:00:00+00:00'));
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

    private function checkProtectedPathsWithGit(): void
    {
        $this->rig->world->protecting = fn (BranchMerge $landing): ProtectedChanges => $this->protectedHeads()->ofLanding($landing);
    }

    private function protectedHeads(): ProtectedHeadsOfMirrors
    {
        return new ProtectedHeadsOfMirrors(new ListProtectedChanges(new ChangedPaths(new HardenedGit())), $this->scenario->mirrors(), ['alpha' => ['bin/']]);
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

    private function landACleanMergeWithChangeEightWaiting(): DateTimeImmutable
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $this->scenario->commitOn('main', 'c.txt', "three\n");
        $this->rig->hand('alpha', '7', $head);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);

        self::assertNotNull($this->rig->deliver(new Land('alpha', '7', $head, 1)));

        return $this->rig->slots()->readyAtOf('alpha', '7', $head) ?? self::fail('The approved head is ready.');
    }

    private function laneHeads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads(self::getContainer()->get(EntityManagerInterface::class));
    }
}
